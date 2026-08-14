<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UserProfileController extends Controller
{
    /**
     * GET /ai/v1/profile?client_id=xxx
     *
     * 返回用户资料（昵称、手机号、头像）。无记录时返回空对象。
     */
    public function show(Request $request)
    {
        $clientId = $this->validateClientId((string) $request->query('client_id', ''));

        $user = DB::table('ai_guide_users')->where('client_id', $clientId)->first();

        if (!$user) {
            return response()->json(['nickname' => null, 'phone' => null, 'avatar' => null]);
        }

        return response()->json([
            'nickname' => $user->nickname,
            'phone'    => $user->phone,
            'avatar'   => $user->avatar,
        ]);
    }

    /**
     * POST /ai/v1/profile
     *
     * 入参：client_id（必填）、nickname（可选，≤32 字符）、phone（可选，1[3-9] 开头 11 位）
     * upsert 用户资料。
     */
    public function update(Request $request)
    {
        $clientId = $this->validateClientId((string) $request->input('client_id', ''));

        $nickname = trim((string) $request->input('nickname', ''));
        if ($nickname !== '' && mb_strlen($nickname) > 32) {
            return response()->json(['message' => '昵称不能超过 32 个字符'], 422);
        }
        if ($nickname === '') {
            $nickname = null;
        }

        $phone = trim((string) $request->input('phone', ''));
        if ($phone !== '' && !preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return response()->json(['message' => '手机号格式不正确'], 422);
        }
        if ($phone === '') {
            $phone = null;
        }

        $now = now();
        DB::table('ai_guide_users')->updateOrInsert(
            ['client_id' => $clientId],
            ['nickname' => $nickname, 'phone' => $phone, 'updated_at' => $now, 'created_at' => DB::raw('COALESCE(created_at, "' . $now . '")')]
        );

        return response()->json([
            'nickname' => $nickname,
            'phone'    => $phone,
            'avatar'   => null,
        ]);
    }

    /**
     * GET /ai/v1/products/history?client_id=xxx
     *
     * 返回该用户所有对话中出现过的商品（推荐/咨询/对比），按 item_id 去重，最近优先。
     */
    public function productHistory(Request $request)
    {
        $clientId = $this->validateClientId((string) $request->query('client_id', ''));

        $conversationIds = DB::table('ai_guide_conversations')
            ->where('client_id', $clientId)
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return response()->json(['products' => []]);
        }

        // 按 created_at 倒序拉取所有带商品的 message，PHP 侧按 item_id 去重（先到先占 = 最新）
        $rows = DB::table('ai_guide_conversation_messages')
            ->whereIn('conversation_id', $conversationIds)
            ->whereNotNull('products_json')
            ->orderByDesc('created_at')
            ->pluck('products_json');

        $seen = [];
        $products = [];
        foreach ($rows as $json) {
            $items = json_decode((string) $json, true);
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $id = trim((string) ($item['item_id'] ?? ''));
                $title = trim((string) ($item['title'] ?? ''));
                if ($id === '' || $title === '') {
                    continue;
                }
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $products[] = [
                    'item_id'          => $id,
                    'title'            => $title,
                    'image_url'        => (string) ($item['image_url'] ?? ''),
                    'daily_price'      => (string) ($item['daily_price'] ?? '0'),
                    'rent_period_text' => (string) ($item['rent_period_text'] ?? ''),
                    'tags'             => $this->normalizeProductTags($item['tags'] ?? []),
                    'detail_url'       => (string) ($item['detail_url'] ?? ''),
                ];
            }
            // 商品数量上限 100，足够展示
            if (count($products) >= 100) {
                break;
            }
        }

        return response()->json(['products' => $products]);
    }

    private function normalizeProductTags($value): array
    {
        $tags = [];
        foreach ((array) $value as $tag) {
            if (!is_scalar($tag)) continue;
            $tag = trim((string) $tag);
            if ($tag === '' || mb_strlen($tag) > 24 || isset($tags[$tag])) continue;
            $tags[$tag] = true;
            if (count($tags) >= 4) break;
        }
        return array_keys($tags);
    }

    private function validateClientId(string $clientId): string
    {
        $clientId = trim($clientId);
        if ($clientId === '' || !preg_match('/^[A-Za-z0-9\-]{8,64}$/', $clientId)) {
            response()->json(['error' => '参数 client_id 不合法'], 422)->send();
            exit;
        }
        return $clientId;
    }
}
