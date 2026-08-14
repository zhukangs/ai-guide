<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGuideConfig;
use App\Services\AiGuide\AdminAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\AiGuide\RuntimeConfigService;
use App\Services\AiGuide\ModelClients\ChatClient;
use Illuminate\Support\Facades\Crypt;
use App\Services\AiGuide\AdminAiGenerator;

class ConfigController extends Controller
{
    private $audit;

    public function __construct(AdminAuditService $audit)
    {
        $this->audit = $audit;
    }

    public function index()
    {
        $groups = [];
        foreach (AiGuideConfig::orderBy('config_group')->orderBy('config_key')->get() as $config) {
            $groups[$config->config_group][$config->config_key] = json_decode($config->config_value_json, true);
        }
        $groups['model']['model']=$groups['model']['model']??config('ai_guide.qwen.model','');
        $groups['model']['protocol']=$groups['model']['protocol']??config('ai_guide.qwen.protocol','openai');
        $groups['model']['base_url']=$groups['model']['base_url']??config('ai_guide.qwen.base_url','');
        $groups['model']['max_tokens']=$groups['model']['max_tokens']??(int)config('ai_guide.qwen.max_tokens',4096);
        $groups['model']['temperature']=$groups['model']['temperature']??(float)config('ai_guide.qwen.temperature',0.7);
        if (!empty($groups['model']['connections']) && is_array($groups['model']['connections'])) {
            $groups['model']['connections'] = array_map(function (array $connection): array {
                $connection['api_key_masked'] = !empty($connection['api_key_encrypted']) ? '已配置（数据库加密）' : '未配置';
                unset($connection['api_key_encrypted']);
                return $connection;
            }, $groups['model']['connections']);
        }
        $hasDbKey=!empty($groups['model']['api_key_encrypted']);unset($groups['model']['api_key_encrypted']);
        $groups['model']['api_key_masked']=$hasDbKey?'已配置（数据库加密）':(config('ai_guide.qwen.api_key')?'已配置（环境变量）':'未配置');
        return response()->json(['groups' => $groups]);
    }

    public function update(Request $request, string $group, RuntimeConfigService $runtime)
    {
        $values = $request->input('values');
        if (!is_array($values) || !preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $group)) {
            return response()->json(['message' => '配置参数不合法'], 422);
        }
        $operator = (string) $request->attributes->get('admin_operator', 'local-admin');

        if ($group === 'h5' && isset($values['quick_questions'])) {
            $normalized = [];
            foreach ((array) $values['quick_questions'] as $index => $item) {
                $text = is_array($item) ? trim((string) ($item['text'] ?? '')) : trim((string) $item);
                if ($text === '') continue;
                $normalized[] = ['text'=>mb_substr($text,0,60),'enabled'=>is_array($item)?filter_var($item['enabled']??true,FILTER_VALIDATE_BOOLEAN):true,'sort'=>count($normalized)+1];
            }
            $values['quick_questions'] = array_slice($normalized, 0, 15);
        }
        if ($group === 'h5' && isset($values['quick_questions_display_count'])) $values['quick_questions_display_count'] = max(1,min(10,(int)$values['quick_questions_display_count']));
        if ($group === 'h5' && isset($values['guide_section_title'])) {
            $values['guide_section_title'] = mb_substr(trim((string) $values['guide_section_title']), 0, 20);
        }
        if ($group === 'h5' && isset($values['guide_tags'])) {
            $values['guide_tags'] = array_slice(array_values(array_filter(array_map(function ($item) {
                return mb_substr(trim((string) $item), 0, 20);
            }, (array) $values['guide_tags']))), 0, 20);
        }
        if($group==='model'){
            if (isset($values['connections'])) {
                $existing = (array) $runtime->value('model', 'connections', []);
                $existingById = [];
                foreach ($existing as $item) if (is_array($item)) $existingById[(string) ($item['id'] ?? '')] = $item;
                // 兼容旧版单模型配置：首次迁移为 connections 时，沿用旧的加密 Key，
                // 避免管理端显示“已配置”但保存后实际把 Key 清空。
                $legacyEncryptedKey = (string) $runtime->value('model', 'api_key_encrypted', '');
                $normalized = [];
                foreach (array_slice((array) $values['connections'], 0, 20) as $item) {
                    if (!is_array($item)) continue;
                    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($item['id'] ?? '')) ?: (string) \Illuminate\Support\Str::uuid();
                    $protocol = (string) ($item['protocol'] ?? 'openai');
                    $baseUrl = rtrim(trim((string) ($item['base_url'] ?? '')), '/');
                    if (!in_array($protocol, ['openai', 'anthropic'], true)) return response()->json(['message'=>'模型协议不合法'],422);
                    if ($baseUrl === '' || !filter_var($baseUrl, FILTER_VALIDATE_URL)) return response()->json(['message'=>'模型服务地址不合法'],422);
                    $maxTokens = (int) ($item['max_tokens'] ?? 4096);
                    $temperature = (float) ($item['temperature'] ?? .7);
                    if ($maxTokens < 256 || $maxTokens > 8192) return response()->json(['message'=>'最大输出 Token 须在 256-8192 之间'],422);
                    if ($temperature < 0 || $temperature > 2) return response()->json(['message'=>'温度须在 0-2 之间'],422);
                    $encrypted = (string) ($existingById[$id]['api_key_encrypted'] ?? '');
                    if ($encrypted === '' && empty($existing) && empty($normalized)) $encrypted = $legacyEncryptedKey;
                    $plainKey = trim((string) ($item['api_key'] ?? ''));
                    if ($plainKey !== '') $encrypted = Crypt::encryptString($plainKey);
                    $normalized[] = [
                        'id'=>$id, 'name'=>mb_substr(trim((string)($item['name']??'未命名连接')),0,40),
                        'model'=>mb_substr(trim((string)($item['model']??'')),0,64), 'protocol'=>$protocol,
                        'base_url'=>mb_substr($baseUrl,0,255), 'api_key_encrypted'=>$encrypted,
                        'thinking_enabled'=>(bool)($item['thinking_enabled']??false), 'max_tokens'=>$maxTokens,
                        'temperature'=>round($temperature,2),
                    ];
                }
                if (empty($normalized)) return response()->json(['message'=>'至少保留一个模型连接'],422);
                $ids = array_column($normalized, 'id');
                $activeId = (string) ($values['active_connection_id'] ?? '');
                if (!in_array($activeId, $ids, true)) return response()->json(['message'=>'请选择一个启用的模型连接'],422);
                $values = array_merge(array_intersect_key($values, array_flip(['thinking_enabled','max_tool_turns'])), [
                    'connections'=>$normalized, 'active_connection_id'=>$activeId,
                    'thinking_enabled'=>(bool)($normalized[array_search($activeId,$ids,true)]['thinking_enabled']??false),
                ]);
            }
            $model=trim((string)($values['model']??''));if($model!=='')$values['model']=mb_substr($model,0,64);
            $protocol=(string)($values['protocol']??'');if($protocol!==''&&!in_array($protocol,['openai','anthropic'],true))return response()->json(['message'=>'模型协议不合法'],422);
            $baseUrl=trim((string)($values['base_url']??''));if($baseUrl!==''&&!filter_var($baseUrl,FILTER_VALIDATE_URL))return response()->json(['message'=>'模型服务地址不合法'],422);if($baseUrl!=='')$values['base_url']=rtrim(mb_substr($baseUrl,0,255),'/');
            $apiKey=trim((string)($values['api_key']??''));unset($values['api_key']);if($apiKey!=='')$values['api_key_encrypted']=Crypt::encryptString($apiKey);
            // max_tokens：256-8192 整数
            if(isset($values['max_tokens'])){
                $mt=(int)$values['max_tokens'];
                if($mt<256||$mt>8192)return response()->json(['message'=>'最大输出 Token 须在 256-8192 之间'],422);
                $values['max_tokens']=$mt;
            }
            // temperature：0-2 浮点
            if(isset($values['temperature'])){
                $tp=(float)$values['temperature'];
                if($tp<0||$tp>2)return response()->json(['message'=>'温度须在 0-2 之间'],422);
                $values['temperature']=round($tp,2);
            }
        }

        DB::transaction(function () use ($values, $group, $operator, $request) {
            foreach ($values as $key => $value) {
                if (!preg_match('/^[a-z][a-z0-9_.-]{1,127}$/', (string) $key)) continue;
                $config = AiGuideConfig::firstOrNew(['config_group' => $group, 'config_key' => $key]);
                $before = $config->exists ? $config->toArray() : null;
                $config->config_value_json = json_encode($value, JSON_UNESCAPED_UNICODE);
                $config->status = 'published';
                $config->version = $config->exists ? $config->version + 1 : 1;
                $config->created_by = $config->exists ? $config->created_by : $operator;
                $config->updated_by = $operator;
                $config->save();
                $this->audit->record($request, 'config.update', 'config', $config->id, $before, $config->toArray());
            }
        });

        $runtime->clear();

        return response()->json(['message' => '配置已保存']);
    }

    public function testModelConnection(Request $request, ChatClient $client, RuntimeConfigService $runtime)
    {
        @set_time_limit(15);
        $connection = (array) $request->input('connection', []);
        $model = trim((string) ($connection['model'] ?? ''));
        $protocol = (string) ($connection['protocol'] ?? 'openai');
        $baseUrl = rtrim(trim((string) ($connection['base_url'] ?? '')), '/');
        if ($model === '' || !in_array($protocol, ['openai','anthropic'], true) || !filter_var($baseUrl, FILTER_VALIDATE_URL)) {
            return response()->json(['message'=>'请完整填写模型、协议和服务地址'],422);
        }
        $key = trim((string) ($connection['api_key'] ?? ''));
        if ($key === '') {
            $id = (string) ($connection['id'] ?? '');
            foreach ((array) $runtime->value('model','connections',[]) as $saved) {
                if (!is_array($saved) || (string)($saved['id']??'') !== $id) continue;
                try { $key = Crypt::decryptString((string)($saved['api_key_encrypted']??'')); } catch (\Throwable $e) { $key = ''; }
            }
        }
        // 尚未保存过的新 connections（由旧版单模型配置在前端临时转换）没有可匹配的 ID，
        // 此时安全复用当前运行配置中的 Key，保证“已配置”的模型可以直接测试。
        if ($key === '') {
            $current = $runtime->modelConnection();
            $sameLegacyConnection = empty((array) $runtime->value('model','connections', []))
                && (string) ($current['model'] ?? '') === $model
                && (string) ($current['protocol'] ?? '') === $protocol
                && rtrim((string) ($current['base_url'] ?? ''), '/') === $baseUrl;
            if ($sameLegacyConnection) $key = (string) ($current['api_key'] ?? '');
        }
        // 多连接中尚未写入独立 Key 的迁移记录，沿用旧数据库 Key或环境变量 Key。
        if ($key === '') {
            $legacyEncrypted = (string) $runtime->value('model', 'api_key_encrypted', '');
            if ($legacyEncrypted !== '') {
                try { $key = Crypt::decryptString($legacyEncrypted); } catch (\Throwable $e) { $key = ''; }
            }
        }
        if ($key === '') $key = (string) config('ai_guide.qwen.api_key', '');
        if ($key === '') return response()->json(['message'=>'请填写模型 Key 后再测试'],422);
        $started = microtime(true);
        try {
            $client->configure($model,$protocol,$key,$baseUrl);
            $client->setThinkingEnabled(false); $client->setMaxTokens(16); $client->setTimeout(10.0);
            $result=$client->chatWithTools([['role'=>'user','content'=>'只回复：连接成功']],[],false);
            if (trim((string)($result['content']??'')) === '') throw new \RuntimeException('模型返回空内容');
            return response()->json(['ok'=>true,'message'=>'连接成功','latency_ms'=>(int)round((microtime(true)-$started)*1000)]);
        } catch (\Throwable $e) {
            $raw = $e->getMessage();
            if (stripos($raw, '429') !== false || stripos($raw, 'quota') !== false || stripos($raw, 'throttling') !== false) {
                $message = '连接已建立，但服务商额度已耗尽或请求受限，请检查账户额度后重试';
                $code = 'quota_exhausted';
            } elseif (stripos($raw, '401') !== false || stripos($raw, 'unauthorized') !== false || stripos($raw, 'invalid api') !== false) {
                $message = '认证失败，请检查模型 Key 是否正确或是否有该模型权限';
                $code = 'unauthorized';
            } elseif (stripos($raw, 'timed out') !== false || stripos($raw, 'timeout') !== false) {
                $message = '连接超时，请检查服务地址或网络状态';
                $code = 'timeout';
            } elseif (stripos($raw, '404') !== false) {
                $message = '接口或模型不存在，请检查服务地址、协议和模型名称';
                $code = 'not_found';
            } else {
                $message = '连接测试失败，请检查协议、地址和模型配置';
                $code = 'connection_failed';
            }
            return response()->json(['ok'=>false,'message'=>$message,'code'=>$code,'detail'=>mb_substr($raw,0,500)],422);
        }
    }

    public function suggestQuickQuestion(Request $request, ChatClient $client, RuntimeConfigService $runtime)
    {
        @set_time_limit(20);
        $existing = array_slice(array_values(array_filter(array_map('strval', (array) $request->input('existing', [])))), 0, 10);
        $messages = [
            ['role'=>'system','content'=>'你是3C数码租赁平台的运营文案助手。生成一条用户可能向AI导购提出的自然中文问题。必须与手机、电脑、平板、相机、游戏设备或数码租赁相关；包含用途、预算、租期、对比或具体场景中的至少一个；不超过30个汉字；只输出问题本身，不加引号、序号或解释。禁止调用任何工具。'],
            ['role'=>'user','content'=>'已有问题：'.json_encode($existing, JSON_UNESCAPED_UNICODE).'。请生成一条与上述都不重复的新问题。'],
        ];
        $attempt = function () use ($client, $runtime, $messages, $existing) {
            $connection = $runtime->modelConnection();
            $client->configure($connection['model'], $connection['protocol'], $connection['api_key'], $connection['base_url']);
            $client->setThinkingEnabled(false);
            $client->setMaxTokens(80);
            $client->setTimeout(12.0);
            $result = $client->chatWithTools($messages, [], false);
            $suggestion = trim(preg_replace('/^[\s\-\d\.、"“”]+|["“”]+$/u', '', (string) ($result['content'] ?? '')));
            $suggestion = mb_substr(preg_split('/\r?\n/', $suggestion)[0] ?? '', 0, 60);
            if ($suggestion === '' || in_array($suggestion, $existing, true)) throw new \RuntimeException('模型未生成有效问题');
            return $suggestion;
        };
        for ($i = 0; $i < 2; $i++) {
            try {
                return response()->json(['suggestion' => $attempt(), 'source' => 'ai']);
            } catch (\Throwable $e) {
                if ($i === 0) usleep(400000);
            }
        }
        $pool=['预算有限，租哪款手机更划算','出差一周适合租什么轻薄本','拍旅行视频推荐租什么相机','学生做设计适合租哪款电脑','想短租平板追剧，有什么推荐','两款手机的日租金怎么对比','第一次租游戏本要注意什么','会议直播适合租什么设备','预算每天20元能租什么相机','租一个月和平时短租哪个划算'];
        foreach($pool as $candidate){if(!in_array($candidate,$existing,true))return response()->json(['suggestion'=>$candidate,'source'=>'template']);}
        return response()->json(['suggestion'=>'请推荐一款适合我预算的数码设备','source'=>'template']);
    }
    public function suggestGuideTag(Request $request, ChatClient $client, RuntimeConfigService $runtime)
    {
        @set_time_limit(20);
        $existing = array_slice(array_values(array_filter(array_map('strval', (array) $request->input('existing', [])))), 0, 20);
        $messages = [
            ['role' => 'system', 'content' => '你是3C数码租赁平台的运营文案助手。生成一个首页"AI 帮你选"快捷场景标签。标签必须是使用场景或商品类型的简短描述（如"商务办公""旅行拍摄""游戏娱乐"），不超过8个汉字，不包含标点和符号，只输出标签本身，不加引号、序号或解释。禁止调用任何工具。'],
            ['role' => 'user', 'content' => '已有标签：' . json_encode($existing, JSON_UNESCAPED_UNICODE) . '。请生成一个与上述都不重复的新标签。'],
        ];
        $attempt = function () use ($client, $runtime, $messages, $existing) {
            $connection = $runtime->modelConnection();
            $client->configure($connection['model'], $connection['protocol'], $connection['api_key'], $connection['base_url']);
            $client->setThinkingEnabled(false);
            $client->setMaxTokens(30);
            $client->setTimeout(12.0);
            $result = $client->chatWithTools($messages, [], false);
            $suggestion = trim(preg_replace('/^[\s\-\d\.、"“”]+|["“”]+$/u', '', (string) ($result['content'] ?? '')));
            $suggestion = mb_substr(preg_split('/\r?\n/', $suggestion)[0] ?? '', 0, 8);
            if ($suggestion === '' || in_array($suggestion, $existing, true)) throw new \RuntimeException('模型未生成有效标签');
            return $suggestion;
        };
        for ($i = 0; $i < 2; $i++) {
            try {
                return response()->json(['suggestion' => $attempt(), 'source' => 'ai']);
            } catch (\Throwable $e) {
                if ($i === 0) usleep(400000);
            }
        }
        $pool = ['通勤办公','户外拍摄','电竞娱乐','网课学习','视频剪辑','直播带货','家庭影院','商务出差','设计创作','展会租赁','旅行打卡','亲子娱乐','户外运动','临时办公','新品体验','聚会轰趴'];
        foreach ($pool as $candidate) {
            if (!in_array($candidate, $existing, true)) return response()->json(['suggestion' => $candidate, 'source' => 'template']);
        }
        return response()->json(['suggestion' => '数码好物推荐', 'source' => 'template']);
    }
    public function generateContent(Request $request,AdminAiGenerator $ai)
    {
        $type=(string)$request->input('type','');$context=trim((string)$request->input('context',''));
        $map=['welcome_title'=>['生成一个不超过14字的AI数码租赁导购欢迎标题，只输出标题','你好，我是机汤 AI',60],'welcome_copy'=>['生成一句不超过45字的AI数码租赁导购欢迎说明，只输出说明','告诉我用途、预算和租期，我会从真实商品中帮你挑选。',100],'banner_title'=>['生成一个不超过16字的3C数码租赁活动海报标题，只输出标题','热门数码设备，按需灵活租',60]];
        if(!isset($map[$type]))return response()->json(['message'=>'生成类型不支持'],422);[$prompt,$fallback,$tokens]=$map[$type];return response()->json($ai->generate($prompt.($context!==''?'，参考信息：'.$context:''),$fallback,$tokens));
    }
    public function suggestBannerImage(Request $request)
    {
        $title = mb_strtolower(trim((string) $request->input('title', '')));
        $currentImage = trim((string) $request->input('current_image_url', ''));
        $images = [
            'laptop' => [
                'https://images.unsplash.com/photo-1688561807381-05137151978f?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1496181133206-80ce9b88a853?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1517336714731-489689fd1ca8?auto=format&fit=crop&w=1600&h=600&q=82',
            ],
            'phone' => [
                'https://images.unsplash.com/photo-1592890288564-76628a30a657?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1511707171634-5f897ff02aa9?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1512941937669-90a1b58e7e9c?auto=format&fit=crop&w=1600&h=600&q=82',
            ],
            'camera' => [
                'https://images.unsplash.com/photo-1516035069371-29a1b244cc32?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1502920917128-1aa500764cbd?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1452780212940-6f5c0d14d848?auto=format&fit=crop&w=1600&h=600&q=82',
            ],
            'gaming' => [
                'https://images.unsplash.com/photo-1542751371-adc38448a05e?auto=format&fit=crop&w=1600&h=600&q=82',
                'https://images.unsplash.com/photo-1598550476439-6847785fcea6?auto=format&fit=crop&w=1600&h=600&q=82',
            ],
        ];
        if (preg_match('/手机|平板|通勤|新品/u', $title)) {
            $type = 'phone';
        } elseif (preg_match('/相机|拍|影像|旅行|直播|摄影/u', $title)) {
            $type = 'camera';
        } elseif (preg_match('/游戏|电竞|主机|vr|掌机/u', $title)) {
            $type = 'gaming';
        } elseif (preg_match('/电脑|笔记本|办公|学习|设计|会议/u', $title)) {
            $type = 'laptop';
        } else {
            $type = 'all';
        }
        $pool = $type === 'all' ? array_merge(...array_values($images)) : $images[$type];
        $candidates = array_values(array_filter($pool, function ($url) use ($currentImage) {
            return $url !== $currentImage;
        }));
        if (!$candidates) {
            $candidates = $pool;
        }
        $image = $candidates[random_int(0, count($candidates) - 1)];

        return response()->json([
            'image_url' => $image,
            'source' => 'unsplash_demo',
            'category' => $type,
        ]);
    }
}
