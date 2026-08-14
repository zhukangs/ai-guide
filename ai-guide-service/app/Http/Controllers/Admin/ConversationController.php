<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AiGuide\ChatOrchestrator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConversationController extends Controller
{
    private $orchestrator;

    public function __construct(ChatOrchestrator $orchestrator)
    {
        $this->orchestrator = $orchestrator;
    }

    public function index(Request $request)
    {
        $query = DB::table('ai_guide_conversations')
            ->leftJoin('ai_guide_users', 'ai_guide_users.client_id', '=', 'ai_guide_conversations.client_id')
            ->select('ai_guide_conversations.*', 'ai_guide_users.nickname as user_nickname', 'ai_guide_users.phone as user_phone', 'ai_guide_users.avatar as user_avatar');
        $this->filters($query, $request);
        $perPage = min(100, max(10, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));
        $total = (clone $query)->count();
        $items = $query->orderByDesc('ai_guide_conversations.last_message_at')->forPage($page, $perPage)->get();
        foreach ($items as $item) {
            $item->user_nickname = (string) ($item->user_nickname ?? '');
            $item->user_phone = $this->maskPhone((string) ($item->user_phone ?? ''));
        }
        return response()->json(['items'=>$items,'pagination'=>['page'=>$page,'per_page'=>$perPage,'total'=>$total,'last_page'=>(int)ceil($total/$perPage)]]);
    }

    public function summary(Request $request)
    {
        $query = DB::table('ai_guide_conversations');
        $this->filters($query, $request);
        $summary = $query->selectRaw('COUNT(*) conversations, SUM(request_count) requests, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read_tokens, SUM(cache_creation_tokens) cache_creation_tokens, SUM(total_tokens) total_tokens, AVG(first_token_ms) avg_first_token_ms, AVG(CASE WHEN request_count > 0 THEN total_duration_ms / request_count END) avg_duration_ms')->first();
        return response()->json($summary);
    }

    public function show(int $conversation)
    {
        $item = DB::table('ai_guide_conversations')
            ->leftJoin('ai_guide_users', 'ai_guide_users.client_id', '=', 'ai_guide_conversations.client_id')
            ->select('ai_guide_conversations.*', 'ai_guide_users.nickname as user_nickname', 'ai_guide_users.phone as user_phone', 'ai_guide_users.avatar as user_avatar')
            ->where('ai_guide_conversations.id', $conversation)
            ->first();
        if (!$item) return response()->json(['message'=>'会话不存在'],404);
        $item->user_nickname = (string) ($item->user_nickname ?? '');
        $item->user_phone = $this->maskPhone((string) ($item->user_phone ?? ''));
        $messages = DB::table('ai_guide_conversation_messages')->where('conversation_id',$conversation)->orderBy('sequence')->get();
        foreach ($messages as $message) {
            $decoded = json_decode((string) ($message->products_json ?? ''), true);
            $message->products = is_array($decoded) ? array_values($decoded) : [];
            unset($message->products_json);
        }
        // 兼容迁移前的近期会话：优先从 Redis 会话历史补回商品卡片数据。
        if ((string) ($item->client_id ?? '') !== '') {
            $session = $this->orchestrator->getSession((string) $item->client_id, (string) $item->session_id);
            $sessionMessages = is_array($session['messages'] ?? null) ? array_values($session['messages']) : [];
            $roleOffsets = ['user'=>0, 'assistant'=>0];
            $byRole = ['user'=>[], 'assistant'=>[]];
            foreach ($sessionMessages as $sessionMessage) {
                $role = (string) ($sessionMessage['role'] ?? '');
                if (isset($byRole[$role])) $byRole[$role][] = $sessionMessage;
            }
            foreach ($messages as $message) {
                $role = (string) $message->role;
                if (!isset($byRole[$role])) continue;
                $sessionMessage = $byRole[$role][$roleOffsets[$role]++] ?? [];
                if (empty($message->products) && !empty($sessionMessage['products'])) {
                    $message->products = array_values((array) $sessionMessage['products']);
                }
            }
        }
        $requests = DB::table('ai_guide_conversation_requests')->where('conversation_id',$conversation)->orderBy('id')->get();
        $models = DB::table('ai_guide_model_calls')->where('conversation_id',$conversation)->orderBy('id')->get()->groupBy('request_record_id');
        $tools = DB::table('ai_guide_tool_calls')->where('conversation_id',$conversation)->orderBy('id')->get()->groupBy('request_record_id');
        foreach ($requests as $request) {
            $request->model_calls = array_values(($models[$request->id] ?? collect())->toArray());
            $request->tool_calls = array_values(($tools[$request->id] ?? collect())->toArray());
        }
        return response()->json(['conversation'=>$item,'messages'=>$messages,'requests'=>$requests]);
    }

    /**
     * 手机号脱敏：138****1234；非 11 位手机号原样返回
     */
    private function maskPhone(string $phone): string
    {
        if ($phone === '' || !preg_match('/^(\d{3})\d{4}(\d{4})$/', $phone, $m)) {
            return $phone;
        }
        return $m[1] . '****' . $m[2];
    }

    private function filters($query, Request $request): void
    {
        $keyword=trim((string)$request->query('keyword',''));if($keyword!=='')$query->where(function($q)use($keyword){$q->where('ai_guide_users.nickname','like','%'.$keyword.'%')->orWhere('ai_guide_users.phone','like','%'.$keyword.'%');});
        $status=(string)$request->query('status','');if(in_array($status,['active','completed','failed'],true))$query->where('status',$status);
        $from=(string)$request->query('from','');if($from!=='')$query->where('last_message_at','>=',$from);
        $to=(string)$request->query('to','');if($to!=='')$query->where('last_message_at','<=',$to);
        $tokenSource=(string)$request->query('token_source','');if(in_array($tokenSource,['upstream','estimated','unavailable'],true))$query->whereExists(function($q)use($tokenSource){$q->select(DB::raw(1))->from('ai_guide_conversation_requests as r')->whereRaw('r.conversation_id = ai_guide_conversations.id')->where('r.token_source',$tokenSource);});
    }
}
