<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddOperatorNamesToAiGuidePromptVersions extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('ai_guide_prompt_versions', 'created_by_name')) {
            Schema::table('ai_guide_prompt_versions', function (Blueprint $table) { $table->string('created_by_name', 64)->nullable()->after('created_by')->comment('创建版本时的管理员名称快照'); });
        }
        if (!Schema::hasColumn('ai_guide_prompt_versions', 'published_by_name')) {
            Schema::table('ai_guide_prompt_versions', function (Blueprint $table) { $table->string('published_by_name', 64)->nullable()->after('published_by')->comment('发布版本时的管理员名称快照'); });
        }
        DB::statement("UPDATE ai_guide_prompt_versions p LEFT JOIN ai_guide_admin_users u ON u.id = CAST(CASE WHEN p.created_by REGEXP '^[0-9]+$' THEN p.created_by ELSE NULL END AS UNSIGNED) SET p.created_by_name = CASE WHEN p.created_by = 'seeder' THEN '系统初始化' ELSE COALESCE(u.display_name, u.username, p.created_by) END WHERE p.created_by_name IS NULL");
        DB::statement("UPDATE ai_guide_prompt_versions p LEFT JOIN ai_guide_admin_users u ON u.id = CAST(CASE WHEN p.published_by REGEXP '^[0-9]+$' THEN p.published_by ELSE NULL END AS UNSIGNED) SET p.published_by_name = CASE WHEN p.published_by = 'seeder' THEN '系统初始化' ELSE COALESCE(u.display_name, u.username, p.published_by) END WHERE p.published_by IS NOT NULL AND p.published_by_name IS NULL");
    }

    public function down()
    {
        Schema::table('ai_guide_prompt_versions', function (Blueprint $table) {
            $table->dropColumn(['created_by_name', 'published_by_name']);
        });
    }
}
