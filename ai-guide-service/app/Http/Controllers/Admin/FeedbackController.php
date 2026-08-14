<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FeedbackController extends Controller
{
    public function index(Request $request)
    {
        $limit = min(100, max(10, (int) $request->query('limit', 30)));
        $page = max(1, (int) $request->query('page', 1));
        $query = DB::table('ai_guide_feedback')
            ->leftJoin('ai_guide_users', 'ai_guide_users.client_id', '=', 'ai_guide_feedback.client_id')
            ->leftJoin('ai_guide_conversations', 'ai_guide_conversations.session_id', '=', 'ai_guide_feedback.session_id')
            ->select(
                'ai_guide_feedback.*',
                'ai_guide_users.nickname as user_nickname',
                'ai_guide_users.phone as user_phone',
                'ai_guide_conversations.title as conversation_title',
                'ai_guide_conversations.id as conversation_db_id'
            );

        if ($request->query('status') === 'unread') {
            $query->whereNull('ai_guide_feedback.read_at');
        } elseif ($request->query('status') === 'read') {
            $query->whereNotNull('ai_guide_feedback.read_at');
        }

        $type = trim((string) $request->query('type', ''));
        if (in_array($type, ['service', 'message'], true)) {
            $query->where('ai_guide_feedback.feedback_type', $type);
        }

        $keyword = trim((string) $request->query('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword) {
                $builder->where('ai_guide_users.nickname', 'like', '%' . $keyword . '%')
                    ->orWhere('ai_guide_users.phone', 'like', '%' . $keyword . '%');
            });
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('ai_guide_feedback.id')->forPage($page, $limit)->get();
        foreach ($items as $item) {
            $item->user_nickname = (string) ($item->user_nickname ?? '');
            $item->user_phone = $this->maskPhone((string) ($item->user_phone ?? ''));
            $item->conversation_title = (string) ($item->conversation_title ?? '');
            $item->conversation_db_id = (int) ($item->conversation_db_id ?? 0);
            $item->related_message = null;
            if ($item->feedback_type !== 'message' || !$item->session_id) continue;
            $conversationId = DB::table('ai_guide_conversations')
                ->where('session_id', $item->session_id)
                ->value('id');
            if (!$conversationId) continue;
            $message = DB::table('ai_guide_conversation_messages')
                ->where('conversation_id', $conversationId)
                ->where('role', 'assistant')
                ->where('created_at', '<=', $item->created_at)
                ->orderByDesc('sequence')
                ->first();
            if (!$message) continue;
            $products = json_decode((string) ($message->products_json ?? ''), true);
            $item->related_message = [
                'content' => (string) $message->content,
                'content_format' => (string) ($message->content_format ?: 'markdown'),
                'products' => is_array($products) ? array_values($products) : [],
            ];
        }
        return response()->json([
            'unread_count' => DB::table('ai_guide_feedback')->whereNull('read_at')->count(),
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'per_page' => $limit,
                'total' => $total,
            ],
        ]);
    }
    public function read(int $feedback){$updated=DB::table('ai_guide_feedback')->where('id',$feedback)->whereNull('read_at')->update(['read_at'=>now()]);return response()->json(['read'=>$updated>0]);}
    public function readAll(){DB::table('ai_guide_feedback')->whereNull('read_at')->update(['read_at'=>now()]);return response()->json(['read'=>true]);}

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
}
