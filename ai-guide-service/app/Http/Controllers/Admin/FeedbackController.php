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
        $query = DB::table('ai_guide_feedback');

        if ($request->query('status') === 'unread') {
            $query->whereNull('read_at');
        } elseif ($request->query('status') === 'read') {
            $query->whereNotNull('read_at');
        }

        $type = trim((string) $request->query('type', ''));
        if (in_array($type, ['service', 'message'], true)) {
            $query->where('feedback_type', $type);
        }

        $keyword = trim((string) $request->query('keyword', ''));
        if ($keyword !== '') {
            $query->where(function ($builder) use ($keyword) {
                $builder->where('comment', 'like', '%' . $keyword . '%')
                    ->orWhere('message_excerpt', 'like', '%' . $keyword . '%')
                    ->orWhere('session_id', 'like', '%' . $keyword . '%');
            });
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $limit)->get();
        foreach ($items as $item) {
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
}
