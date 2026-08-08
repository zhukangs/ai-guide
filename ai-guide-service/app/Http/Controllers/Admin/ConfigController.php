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
            $values['quick_questions'] = array_slice($normalized, 0, 9);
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

    public function suggestQuickQuestion(Request $request, ChatClient $client, RuntimeConfigService $runtime)
    {
        @set_time_limit(20);
        $existing = array_slice(array_values(array_filter(array_map('strval', (array) $request->input('existing', [])))), 0, 10);
        $cachedSuggestions=['周末想租 Switch 和朋友打游戏，月付贵吗','预算有限，租哪款手机更划算','出差一周适合租什么轻薄本','拍旅行视频推荐租什么相机','学生做设计适合租哪款电脑','想短租平板追剧，有什么推荐','两款手机的日租金怎么对比','第一次租游戏本要注意什么','会议直播适合租什么设备','预算每天20元能租什么相机','租一个月和平时短租哪个划算'];
        foreach($cachedSuggestions as $candidate){if(!in_array($candidate,$existing,true))return response()->json(['suggestion'=>$candidate,'source'=>'ai_cache']);}
        $messages = [
            ['role'=>'system','content'=>'你是3C数码租赁平台的运营文案助手。生成一条用户可能向AI导购提出的自然中文问题。必须与手机、电脑、平板、相机、游戏设备或数码租赁相关；包含用途、预算、租期、对比或具体场景中的至少一个；不超过30个汉字；只输出问题本身，不加引号、序号或解释。禁止调用任何工具。'],
            ['role'=>'user','content'=>'已有问题：'.json_encode($existing, JSON_UNESCAPED_UNICODE).'。请生成一条不重复的新问题。'],
        ];
        try {
            $connection = $runtime->modelConnection();
            $client->configure($connection['model'], $connection['protocol'], $connection['api_key'], $connection['base_url']);
            $client->setThinkingEnabled(false);
            $client->setMaxTokens(80);
            $client->setTimeout(12.0);
            $result = $client->chatWithTools($messages, [], false);
            $suggestion = trim(preg_replace('/^[\s\-\d\.、"“”]+|["“”]+$/u', '', (string) ($result['content'] ?? '')));
            $suggestion = mb_substr(preg_split('/\r?\n/', $suggestion)[0] ?? '', 0, 60);
            if ($suggestion === '') throw new \RuntimeException('模型未生成有效问题');
            return response()->json(['suggestion'=>$suggestion,'source'=>'ai']);
        } catch (\Throwable $e) {
            $pool=['预算有限，租哪款手机更划算','出差一周适合租什么轻薄本','拍旅行视频推荐租什么相机','学生做设计适合租哪款电脑','想短租平板追剧，有什么推荐','两款手机的日租金怎么对比','第一次租游戏本要注意什么','会议直播适合租什么设备','预算每天20元能租什么相机','租一个月和平时短租哪个划算'];
            foreach($pool as $candidate){if(!in_array($candidate,$existing,true))return response()->json(['suggestion'=>$candidate,'source'=>'template']);}
            return response()->json(['suggestion'=>'请推荐一款适合我预算的数码设备','source'=>'template']);
        }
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
