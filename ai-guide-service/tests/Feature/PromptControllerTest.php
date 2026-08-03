<?php

namespace Tests\Feature;

use App\Models\AiGuideAdminUser;
use App\Models\AiGuideConfig;
use App\Models\AiGuidePromptVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * 提示词库扁平模型回归测试：index 每 name 一行、store 重名守卫、
 * 编辑已上架提示词就地更新（不留快照）、上架/下架生命周期、改名同步线上配置。
 *
 * 注：本测试沿用仓库既有 RefreshDatabase 约定（与 ExampleTest 一致），
 * 需在可正常 bootstrap Laravel 6 的 PHP 环境运行；本机 PHP 8.1 会触发框架 bootstrap 致命错误。
 */
class PromptControllerTest extends TestCase
{
    use RefreshDatabase;

    /** @var string */
    private $token;

    protected function setUp(): void
    {
        parent::setUp();
        // 测试环境默认未配置 JWT 密钥，这里显式注入以走真实登录链路
        config(['ai_guide.admin.jwt_secret' => 'testing-secret']);
        config(['ai_guide.admin.jwt_ttl' => 3600]);

        AiGuideAdminUser::create([
            'username' => 'tester',
            'password' => Hash::make('secret'),
            'display_name' => '测试管理员',
            'role' => 'super_admin',
            'permissions_json' => json_encode(['prompt.manage', 'prompt.publish']),
            'enabled' => true,
        ]);

        $login = $this->postJson('/ai/admin/v1/auth/login', ['username' => 'tester', 'password' => 'secret']);
        $login->assertStatus(200);
        $this->token = $login->json('access_token');
    }

    private function authHeader(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token];
    }

    public function test_index_returns_one_current_row_per_name(): void
    {
        // A：已归档快照 + 已上架 + 残留草稿 → 应展示已上架（index 折叠存量多行数据）
        AiGuidePromptVersion::create(['name' => 'A', 'content' => 'A-snapshot', 'version' => 1, 'status' => 'archived']);
        AiGuidePromptVersion::create(['name' => 'A', 'content' => 'A-live', 'version' => 2, 'status' => 'published', 'published_at' => now()]);
        AiGuidePromptVersion::create(['name' => 'A', 'content' => 'A-draft', 'version' => 3, 'status' => 'draft']);
        // B：仅有已归档（已下架）→ 展示最新已归档
        AiGuidePromptVersion::create(['name' => 'B', 'content' => 'B-offline', 'version' => 1, 'status' => 'archived']);
        // C：仅有草稿
        AiGuidePromptVersion::create(['name' => 'C', 'content' => 'C-draft', 'version' => 1, 'status' => 'draft']);

        $resp = $this->getJson('/ai/admin/v1/prompts', $this->authHeader());

        $resp->assertStatus(200);
        $prompts = collect($resp->json('prompts'));
        $this->assertEqualsCanonicalizing(['A', 'B', 'C'], $prompts->pluck('name')->all());
        $this->assertSame('A-live', $prompts->firstWhere('name', 'A')['content']);
        $this->assertSame('B-offline', $prompts->firstWhere('name', 'B')['content']);
        $this->assertSame('C-draft', $prompts->firstWhere('name', 'C')['content']);
    }

    public function test_store_rejects_duplicate_name(): void
    {
        AiGuidePromptVersion::create(['name' => 'dup', 'content' => 'x', 'version' => 1, 'status' => 'published']);

        $resp = $this->postJson('/ai/admin/v1/prompts', ['name' => 'dup', 'content' => 'y'], $this->authHeader());

        $resp->assertStatus(422);
        $this->assertSame('y', AiGuidePromptVersion::where('name', 'dup')->latest('id')->first()->content);
    }

    public function test_store_creates_draft_for_new_name(): void
    {
        $resp = $this->postJson('/ai/admin/v1/prompts', ['name' => '全新提示词', 'content' => 'hi'], $this->authHeader());

        $resp->assertStatus(201);
        $this->assertSame('draft', AiGuidePromptVersion::where('name', '全新提示词')->first()->status);
    }

    public function test_update_published_edits_in_place_without_snapshot(): void
    {
        $prompt = AiGuidePromptVersion::create([
            'name' => 'P', 'content' => 'old', 'version' => 1,
            'status' => 'published', 'published_at' => now(),
        ]);
        $countBefore = AiGuidePromptVersion::where('name', 'P')->count();

        $resp = $this->putJson("/ai/admin/v1/prompts/{$prompt->id}", ['name' => 'P', 'content' => 'new'], $this->authHeader());

        $resp->assertStatus(200);
        $this->assertSame('new', $resp->json('content'));
        // 已上架行就地更新
        $this->assertSame('new', AiGuidePromptVersion::find($prompt->id)->content);
        // 扁平模型：编辑不产生版本/快照，同名记录数不变
        $this->assertSame($countBefore, AiGuidePromptVersion::where('name', 'P')->count());
        $this->assertSame(0, AiGuidePromptVersion::where('name', 'P')->where('status', 'archived')->count());
    }

    public function test_publish_then_archive_lifecycle(): void
    {
        $draft = AiGuidePromptVersion::create(['name' => 'L', 'content' => 'live', 'version' => 1, 'status' => 'draft']);

        $publish = $this->postJson("/ai/admin/v1/prompts/{$draft->id}/publish", [], $this->authHeader());
        $publish->assertStatus(200);
        $this->assertSame('published', AiGuidePromptVersion::find($draft->id)->status);

        $archive = $this->postJson("/ai/admin/v1/prompts/{$draft->id}/archive", [], $this->authHeader());
        $archive->assertStatus(200);
        $this->assertSame('archived', AiGuidePromptVersion::find($draft->id)->status);

        // 下架后可重新上架
        $republish = $this->postJson("/ai/admin/v1/prompts/{$draft->id}/publish", [], $this->authHeader());
        $republish->assertStatus(200);
        $this->assertSame('published', AiGuidePromptVersion::find($draft->id)->status);
    }

    public function test_rename_published_active_prompt_syncs_config(): void
    {
        // 默认 active 名称「智能导购系统提示词」对应一条已上架提示词
        $prompt = AiGuidePromptVersion::create([
            'name' => '智能导购系统提示词', 'content' => 'c', 'version' => 1,
            'status' => 'published', 'published_at' => now(),
        ]);

        // 改名（内容不变）
        $resp = $this->putJson("/ai/admin/v1/prompts/{$prompt->id}", ['name' => '导购主提示词', 'content' => 'c'], $this->authHeader());

        $resp->assertStatus(200);
        $this->assertSame('导购主提示词', $resp->json('name'));
        // 身份重命名：该行已改新名
        $this->assertSame('导购主提示词', AiGuidePromptVersion::find($prompt->id)->name);
        // active_prompt_name 配置已同步（测试库默认无此行 → 新建）
        $cfg = AiGuideConfig::where('config_group', 'model')->where('config_key', 'active_prompt_name')->first();
        $this->assertNotNull($cfg);
        $this->assertSame('导购主提示词', json_decode($cfg->config_value_json, true));
        // 扁平模型：改名不产生快照
        $this->assertSame(0, AiGuidePromptVersion::where('name', '导购主提示词')->where('status', 'archived')->count());
    }

    public function test_rename_rejects_duplicate_name(): void
    {
        AiGuidePromptVersion::create(['name' => '已存在', 'content' => 'x', 'version' => 1, 'status' => 'draft']);
        $prompt = AiGuidePromptVersion::create(['name' => '待改名', 'content' => 'y', 'version' => 1, 'status' => 'draft']);

        $resp = $this->putJson("/ai/admin/v1/prompts/{$prompt->id}", ['name' => '已存在', 'content' => 'y'], $this->authHeader());

        $resp->assertStatus(422);
        $this->assertSame('待改名', AiGuidePromptVersion::find($prompt->id)->name);
    }
}
