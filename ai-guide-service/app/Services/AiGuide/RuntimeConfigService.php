<?php

namespace App\Services\AiGuide;

use App\Models\AiGuideConfig;
use App\Models\AiGuidePromptVersion;
use App\Models\AiGuideShortcut;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class RuntimeConfigService
{
    const CACHE_KEY = 'ai_guide:runtime_config:v1';

    public function all(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 30, function () {
                $groups = [];
                foreach (AiGuideConfig::where('status', 'published')->get() as $config) {
                    $groups[$config->config_group][$config->config_key] = json_decode($config->config_value_json, true);
                }
                $activePromptName = (string) ($groups['model']['active_prompt_name'] ?? '智能导购系统提示词');
                $prompt = AiGuidePromptVersion::where('name', $activePromptName)->where('status', 'published')->orderByDesc('published_at')->orderByDesc('id')->first();
                return [
                    'groups' => $groups,
                    'prompt' => $prompt ? ['id' => $prompt->id, 'name' => $prompt->name, 'version' => $prompt->version, 'content' => $prompt->content] : null,
                ];
            });
        } catch (\Throwable $e) {
            return ['groups' => [], 'prompt' => null];
        }
    }

    public function value(string $group, string $key, $fallback = null)
    {
        $all = $this->all();
        return $all['groups'][$group][$key] ?? $fallback;
    }

    public function systemPrompt(string $fallback): string
    {
        $prompt = $this->all()['prompt'] ?? null;
        return is_array($prompt) && trim((string) ($prompt['content'] ?? '')) !== '' ? (string) $prompt['content'] : $fallback;
    }

    public function modelConnection(): array
    {
        $connections = (array) $this->value('model', 'connections', []);
        $activeId = (string) $this->value('model', 'active_connection_id', '');
        foreach ($connections as $connection) {
            if (!is_array($connection) || (string) ($connection['id'] ?? '') !== $activeId) continue;
            $key = '';
            $encrypted = (string) ($connection['api_key_encrypted'] ?? '');
            if ($encrypted !== '') {
                try { $key = Crypt::decryptString($encrypted); } catch (\Throwable $e) { $key = ''; }
            }
            // 兼容从旧版单连接迁移而来的记录：连接尚未单独保存 Key 时，
            // 继续使用旧数据库 Key或环境变量 Key，与线上运行时的历史行为保持一致。
            if ($key === '') {
                $legacyEncrypted = (string) $this->value('model', 'api_key_encrypted', '');
                if ($legacyEncrypted !== '') {
                    try { $key = Crypt::decryptString($legacyEncrypted); } catch (\Throwable $e) { $key = ''; }
                }
            }
            if ($key === '') $key = (string) config('ai_guide.qwen.api_key', '');
            return [
                'model' => (string) ($connection['model'] ?? ''),
                'protocol' => (string) ($connection['protocol'] ?? 'openai'),
                'base_url' => (string) ($connection['base_url'] ?? ''),
                'api_key' => $key,
                'max_tokens' => (int) ($connection['max_tokens'] ?? 4096),
                'temperature' => (float) ($connection['temperature'] ?? 0.7),
                'thinking_enabled' => (bool) ($connection['thinking_enabled'] ?? false),
            ];
        }
        $encrypted=(string)$this->value('model','api_key_encrypted','');$key='';
        if($encrypted!==''){try{$key=Crypt::decryptString($encrypted);}catch(\Throwable $e){$key='';}}
        if ($key === '') $key = (string) config('ai_guide.qwen.api_key', '');
        $protocol = (string) $this->value('model', 'protocol', config('ai_guide.qwen.protocol', 'openai'));
        $defaultBaseUrl = $protocol === 'anthropic'
            ? 'https://coding.dashscope.aliyuncs.com/apps/anthropic'
            : 'https://dashscope.aliyuncs.com/compatible-mode/v1';
        return [
            'model' => (string) $this->value('model', 'model', config('ai_guide.qwen.model', '')),
            'protocol' => $protocol,
            'base_url' => (string) $this->value('model', 'base_url', config('ai_guide.qwen.base_url', $defaultBaseUrl)),
            'api_key' => $key,
            'max_tokens' => (int) $this->value('model', 'max_tokens', config('ai_guide.qwen.max_tokens', 4096)),
            'temperature' => (float) $this->value('model', 'temperature', config('ai_guide.qwen.temperature', 0.7)),
            'thinking_enabled' => (bool) $this->value('model', 'thinking_enabled', false),
        ];
    }

    public function publicPayload(): array
    {
        $rawQuestions=(array)$this->value('h5','quick_questions',[]);$questions=[];
        foreach($rawQuestions as $index=>$item){$text=is_array($item)?trim((string)($item['text']??'')):trim((string)$item);$enabled=is_array($item)?(($item['enabled']??true)!==false):true;if($text!==''&&$enabled)$questions[]=['text'=>$text,'sort'=>(int)(is_array($item)?($item['sort']??($index+1)):($index+1))];}
        usort($questions,function($a,$b){return $a['sort']<=>$b['sort'];});
        $defaultGuideTags=[
            '商务办公', '旅行拍摄', '日常通勤', '游戏娱乐', '学生学习',
            '直播设备', '短期出差', '家庭娱乐', '摄影创作', '视频剪辑',
            '线上会议', '移动办公', '居家学习', '户外露营', '聚会娱乐',
            '毕业设计', '临时备用', '新品体验', '婚礼拍摄', '赛事观影',
        ];
        $guideTags=array_slice(array_values(array_filter(array_map('strval',(array)$this->value('h5','guide_tags',$defaultGuideTags)))),0,20);
        return [
            'welcome' => [
                'title' => (string) $this->value('h5', 'welcome_title', '你好，我是机汤 AI'),
                'copy' => (string) $this->value('h5', 'welcome_copy', '说说用途、预算和租期，我会从真实商品中帮你挑选。'),
            ],
            // 人工客服链接：后台 h5 组 customer_service_url 优先，未配置时回退环境变量
            'customer_service_url' => (string) ($this->value('h5', 'customer_service_url', '') ?: config('ai_guide.customer_service_url', '')),
            'thinking_enabled' => (bool) ($this->modelConnection()['thinking_enabled'] ?? false),
            'quick_questions' => array_slice(array_column($questions,'text'), 0, 15),
            'quick_questions_display_count' => 3,
            'guide_section_enabled' => (bool) $this->value('h5', 'guide_section_enabled', true),
            'guide_section_title' => (string) $this->value('h5', 'guide_section_title', 'AI 帮你选'),
            'guide_tags' => $guideTags,
            'banners_enabled' => (bool) $this->value('h5', 'banners_enabled', false),
            'banners' => (array) $this->value('h5', 'banners', []),
            'shortcuts' => AiGuideShortcut::where('enabled', true)->orderBy('sort')->orderBy('id')->get([
                'id', 'name', 'icon', 'action_type', 'action_value', 'sort',
            ]),
        ];
    }

    public function clear(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
