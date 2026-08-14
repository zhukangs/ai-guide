<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiGuideShortcut;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use App\Services\AiGuide\RuntimeConfigService;
use App\Services\AiGuide\AdminAiGenerator;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    private const SUMMARY_REDIS_KEY = 'ai_guide_dashboard_ai_summary';

    public function aiSummary(Request $request,AdminAiGenerator $ai)
    {
        $data=(array)$request->input('data',[]);$conversations=(int)($data['conversation_count']??0);$requests=(int)($data['request_count']??0);$success=$data['success_rate']??null;$first=$data['first_token_ms']??null;$tokens=(int)($data['total_tokens']??0);$tool=$data['tool_success_rate']??null;
        $fallback="最近24小时共有 {$conversations} 个会话、{$requests} 次请求，累计消耗 {$tokens} Token。".($success!==null?"请求成功率为 {$success}%。":'成功率数据仍在采集中。').($first!==null?"平均首字响应约 {$first}ms。":'首字延迟暂无数据。').($tool===null?'当前工具调用样本不足，建议继续观察商品检索链路。':'工具成功率为 '.$tool.'%。');
        $result=$ai->generate('根据以下最近24小时运营指标，用中文输出一段150字以内的运营摘要，必须指出表现、风险和一个行动建议：'.json_encode($data,JSON_UNESCAPED_UNICODE),$fallback,260);
        // 持久化：下一次生成前，首页始终展示上一次的摘要与生成时间
        $payload=['content'=>(string)($result['content']??''),'source'=>(string)($result['source']??''),'created_at'=>now()->toDateTimeString()];
        try {
            Redis::set(self::SUMMARY_REDIS_KEY, json_encode($payload, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // Redis 不可用时仅本次返回，不影响接口
        }
        $result['created_at']=$payload['created_at'];
        return response()->json($result);
    }

    /**
     * 读取上次生成的运营摘要（可能为 null）
     */
    private function lastAiSummary(): ?array
    {
        try {
            $raw = Redis::get(self::SUMMARY_REDIS_KEY);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_string($raw) || $raw === '') return null;
        $payload = json_decode($raw, true);
        if (!is_array($payload) || empty($payload['content'])) return null;
        return [
            'content' => (string) $payload['content'],
            'source' => (string) ($payload['source'] ?? ''),
            'created_at' => (string) ($payload['created_at'] ?? ''),
        ];
    }
    public function index(RuntimeConfigService $runtimeConfig)
    {
        $redisHealthy = false;
        try {
            $redisHealthy = Redis::connection('default')->ping() !== false;
        } catch (\Throwable $e) {
            $redisHealthy = false;
        }

        $activePrompt = $runtimeConfig->all()['prompt'] ?? null;
        $modelConnection = $runtimeConfig->modelConnection();
        $release = DB::table('ai_guide_config_releases')->orderByDesc('release_version')->first();
        $audits = DB::table('ai_guide_admin_audit_logs')->orderByDesc('id')->limit(6)->get();

        $since = now()->subDay();
        $requests = DB::table('ai_guide_conversation_requests')->where('created_at', '>=', $since);
        $summary = (clone $requests)->selectRaw('COUNT(*) total, COUNT(DISTINCT conversation_id) conversations, SUM(success) successful, AVG(first_token_ms) avg_first_token_ms, AVG(duration_ms) avg_duration_ms, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read_tokens, SUM(cache_creation_tokens) cache_creation_tokens, SUM(total_tokens) total_tokens')->first();
        $trends = (clone $requests)->selectRaw("DATE_FORMAT(created_at, '%H:00') label, COUNT(*) value, COUNT(DISTINCT conversation_id) conversations")->groupBy('label')->orderBy('label')->get();
        $tokenTrends = (clone $requests)->selectRaw("DATE_FORMAT(created_at, '%H:00') label, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read_tokens, SUM(cache_creation_tokens) cache_creation_tokens")->groupBy('label')->orderBy('label')->get();
        $toolSummary = DB::table('ai_guide_tool_calls')->where('created_at','>=',$since)->selectRaw('COUNT(*) total, SUM(success) successful')->first();
        $total = (int) ($summary->total ?? 0);
        $successful = (int) ($summary->successful ?? 0);
        $toolCalls = (int) ($toolSummary->total ?? 0);
        $toolSuccesses = (int) ($toolSummary->successful ?? 0);

        return response()->json([
            'period' => '最近 24 小时',
            'collection_status' => $total > 0 ? 'active' : 'initializing',
            'ai_summary' => $this->lastAiSummary(),
            'kpis' => [
                'conversation_count' => (int)($summary->conversations ?? 0) ?: null,
                'request_count' => $total ?: null,
                'success_rate' => $total ? round($successful * 100 / $total, 1) : null,
                'first_token_ms' => $summary->avg_first_token_ms !== null ? (int) round($summary->avg_first_token_ms) : null,
                'tool_success_rate' => $toolCalls ? round($toolSuccesses * 100 / $toolCalls, 1) : null,
                'total_tokens' => (int)($summary->total_tokens ?? 0) ?: null,
                'avg_duration_ms' => $summary->avg_duration_ms !== null ? (int)round($summary->avg_duration_ms) : null,
                'estimated_cost' => null,
            ],
            'trends' => $trends,
            'token_trends' => $tokenTrends,
            'usage' => ['input_tokens'=>(int)($summary->input_tokens??0),'output_tokens'=>(int)($summary->output_tokens??0),'cache_read_tokens'=>(int)($summary->cache_read_tokens??0),'cache_creation_tokens'=>(int)($summary->cache_creation_tokens??0),'total_tokens'=>(int)($summary->total_tokens??0)],
            'demand_categories' => [],
            'funnel' => [],
            'runtime' => [
                'model' => $modelConnection['model'],
                'protocol' => $modelConnection['protocol'],
                'max_tokens' => $modelConnection['max_tokens'] ?? null,
                'temperature' => $modelConnection['temperature'] ?? null,
                'thinking_enabled' => (bool) ($modelConnection['thinking_enabled'] ?? false),
                'prompt_version' => $activePrompt['version'] ?? null,
                'release_version' => $release ? $release->release_version : null,
                'enabled_shortcuts' => AiGuideShortcut::where('enabled', true)->count(),
            ],
            'services' => [
                ['name' => 'MySQL', 'status' => 'healthy'],
                ['name' => 'Redis', 'status' => $redisHealthy ? 'healthy' : 'error'],
                ['name' => 'Qwen', 'status' => $modelConnection['api_key'] ? 'configured' : 'error'],
                ['name' => 'jt-cloud-api', 'status' => config('ai_guide.business_api_host') ? 'configured' : 'error'],
            ],
            'recent_audits' => $audits,
        ]);
    }
}
