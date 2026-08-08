<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiGuide\ChatOrchestrator;
use App\Services\AiGuide\Tools\ToolRegistry;
use App\Services\AiGuide\ProductEnricher;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use App\Services\AiGuide\ChatMetricService;
use App\Services\AiGuide\ConversationRecordService;

class ChatController extends Controller
{
    /** @var ChatOrchestrator */
    private $orchestrator;

    /** @var ToolRegistry */
    private $toolRegistry;
    private $metrics;
    private $records;
    private $productEnricher;

    public function __construct(ChatOrchestrator $orchestrator, ToolRegistry $toolRegistry, ChatMetricService $metrics, ConversationRecordService $records, ProductEnricher $productEnricher)
    {
        $this->orchestrator  = $orchestrator;
        $this->toolRegistry  = $toolRegistry;
        $this->metrics = $metrics;
        $this->records = $records;
        $this->productEnricher = $productEnricher;
    }

    /**
     * POST /ai/v1/chat
     *
     * 入参：
     *   - message: string (必填)
     *   - session_id: string (可选,缺省自动生成)
     *
     * 出参：
     *   - session_id, reply, content_format, tool_calls, turns
     */
    public function chat(Request $request)
    {
        // AI 请求包含模型决策、Tool 和模型总结，单独放宽执行时间，不修改 PHP 全局配置。
        @set_time_limit((int) config('ai_guide.chat.request_timeout', 55));

        $validated = $this->validateMessage($request);
        $sessionId = $validated['session_id'];
        $message   = $validated['message'];
        $clientId  = $validated['client_id'];
        $startedAt = microtime(true);
        $requestId = (string) Str::uuid();
        $attachedProduct = $this->enrichProducts($validated['attached_product'], $validated['interaction_type']);

        try {
            $result = $this->orchestrator->chat($sessionId, $message, null, null, $clientId, $validated['prompt_name'] ?: null, $attachedProduct, $validated['interaction_type']);
        } catch (RuntimeException $e) {
            $this->records->record(['session_id'=>$sessionId,'client_id'=>$clientId,'request_id'=>$requestId,'mode'=>'sync','success'=>false,'duration_ms'=>(microtime(true)-$startedAt)*1000,'input'=>$message,'error_message'=>$e->getMessage(),'result'=>[]]);
            $this->metrics->record(['session_id' => $sessionId, 'client_id' => $clientId, 'mode' => 'sync', 'success' => false, 'duration_ms' => (microtime(true) - $startedAt) * 1000, 'input' => $message, 'error_message' => $e->getMessage()]);
            return response()->json([
                'session_id' => $sessionId,
                'reply'      => '服务暂不可用：' . $e->getMessage(),
                'content_format' => 'plain_text',
                'tool_calls' => [],
                'turns'      => 0,
                'error'      => true,
            ], 503);
        }

        $this->metrics->record(['session_id' => $sessionId, 'client_id' => $clientId, 'mode' => 'sync', 'success' => true, 'duration_ms' => (microtime(true) - $startedAt) * 1000, 'tool_call_count' => count($result['tool_calls']), 'tool_success_count' => $result['tool_success_count'], 'turns' => $result['turns'], 'input' => $message, 'output' => $result['reply']]);
        $this->records->record(['session_id'=>$sessionId,'client_id'=>$clientId,'request_id'=>$requestId,'mode'=>'sync','success'=>true,'duration_ms'=>(microtime(true)-$startedAt)*1000,'input'=>$message,'attached_products'=>$validated['attached_product'],'result'=>$result]);

        return response()->json([
            'session_id' => $sessionId,
            'reply'      => $result['reply'],
            'content_format' => 'markdown',
            'tool_calls' => $result['tool_calls'],
            'turns'      => $result['turns'],
            'compare_analysis' => $result['compare_analysis'] ?? null,
            'suggestions' => $result['suggestions'] ?? [],
            'coupons' => $result['coupons'] ?? [],
        ]);
    }

    /**
     * POST /ai/v1/chat/stream
     *
     * 使用 SSE 发送编排阶段、Markdown 增量文本和最终结构化商品数据。
     */
    public function stream(Request $request)
    {
        @set_time_limit((int) config('ai_guide.chat.request_timeout', 55));

        $validated = $this->validateMessage($request);
        $sessionId = $validated['session_id'];
        $message   = $validated['message'];
        $clientId  = $validated['client_id'];
        $promptName = $validated['prompt_name'] ?: null;
        $attachedProduct = $this->enrichProducts($validated['attached_product'], $validated['interaction_type']);
        $interactionType = $validated['interaction_type'];
        $requestId = (string) Str::uuid();

        return response()->stream(function () use ($sessionId, $message, $clientId, $promptName, $attachedProduct, $interactionType, $requestId) {
            $startedAt = microtime(true);
            $firstTokenMs = null;
            $send = function (string $event, array $data): void {
                echo 'event: ' . $event . "\n";
                echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };

            $send('meta', ['session_id' => $sessionId]);

            try {
                $result = $this->orchestrator->chat(
                    $sessionId,
                    $message,
                    function (string $stage, array $data = []) use ($send): void {
                        $send('stage', array_merge(['stage' => $stage], $data));
                    },
                    function (string $chunk) use ($send, $startedAt, &$firstTokenMs): void {
                        if ($firstTokenMs === null && $chunk !== '') $firstTokenMs = (int) round((microtime(true) - $startedAt) * 1000);
                        $send('delta', ['content' => $chunk]);
                    },
                    $clientId,
                    $promptName,
                    $attachedProduct,
                    $interactionType,
                    function (array $products) use ($send): void {
                        $send('products', ['products' => array_values($products)]);
                    },
                    function (string $chunk) use ($send): void {
                        $send('thinking', ['content' => $chunk]);
                    },
                    function () use ($send): void {
                        $send('thinking_done', []);
                    }
                );

                $send('stage', ['stage' => 'completed']);
                $send('result', [
                    'session_id'    => $sessionId,
                    'content_format' => 'markdown',
                    'reply'         => $result['reply'],
                    'tool_calls'    => $result['tool_calls'],
                    'turns'         => $result['turns'],
                    'compare_analysis' => $result['compare_analysis'] ?? null,
                    'suggestions' => $result['suggestions'] ?? [],
                    'coupons' => $result['coupons'] ?? [],
                ]);
                $send('done', ['ok' => true]);
                $this->metrics->record(['session_id' => $sessionId, 'client_id' => $clientId, 'mode' => 'stream', 'success' => true, 'first_token_ms' => $firstTokenMs, 'duration_ms' => (microtime(true) - $startedAt) * 1000, 'tool_call_count' => count($result['tool_calls']), 'tool_success_count' => $result['tool_success_count'], 'turns' => $result['turns'], 'input' => $message, 'output' => $result['reply']]);
                $this->records->record(['session_id'=>$sessionId,'client_id'=>$clientId,'request_id'=>$requestId,'mode'=>'stream','success'=>true,'first_token_ms'=>$firstTokenMs,'duration_ms'=>(microtime(true)-$startedAt)*1000,'input'=>$message,'attached_products'=>$attachedProduct,'result'=>$result]);
            } catch (RuntimeException $e) {
                $this->records->record(['session_id'=>$sessionId,'client_id'=>$clientId,'request_id'=>$requestId,'mode'=>'stream','success'=>false,'first_token_ms'=>$firstTokenMs,'duration_ms'=>(microtime(true)-$startedAt)*1000,'input'=>$message,'error_message'=>$e->getMessage(),'result'=>[]]);
                $this->metrics->record(['session_id' => $sessionId, 'client_id' => $clientId, 'mode' => 'stream', 'success' => false, 'first_token_ms' => $firstTokenMs, 'duration_ms' => (microtime(true) - $startedAt) * 1000, 'input' => $message, 'error_message' => $e->getMessage()]);
                $send('error', ['message' => '服务暂不可用：' . $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->records->record(['session_id'=>$sessionId,'client_id'=>$clientId,'request_id'=>$requestId,'mode'=>'stream','success'=>false,'first_token_ms'=>$firstTokenMs,'duration_ms'=>(microtime(true)-$startedAt)*1000,'input'=>$message,'error_message'=>$e->getMessage(),'result'=>[]]);
                $this->metrics->record(['session_id' => $sessionId, 'client_id' => $clientId, 'mode' => 'stream', 'success' => false, 'first_token_ms' => $firstTokenMs, 'duration_ms' => (microtime(true) - $startedAt) * 1000, 'input' => $message, 'error_message' => $e->getMessage()]);
                $send('error', ['message' => '服务暂不可用，请稍后重试。']);
            }
        }, 200, [
            'Content-Type'      => 'text/event-stream; charset=UTF-8',
            'Cache-Control'     => 'no-cache, no-transform',
            'Connection'        => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * GET /ai/v1/tools
     * 列出已注册的 Tool schema,方便前端/调试查看
     */
    public function tools()
    {
        return response()->json([
            'tools' => $this->toolRegistry->schemas(),
        ]);
    }

    /**
     * DELETE /ai/v1/session/{session_id}
     * 清除某个会话的上下文
     */
    public function resetSession(Request $request, string $sessionId)
    {
        $rawClientId = trim((string) $request->input('client_id', ''));
        $clientId = $rawClientId === '' ? '' : $this->validateClientId($rawClientId);
        $cleared = $this->orchestrator->clearSession($sessionId, $clientId);
        return response()->json([
            'session_id' => $sessionId,
            'cleared'    => $cleared,
        ]);
    }

    public function sessions(Request $request)
    {
        $clientId = $this->validateClientId((string) $request->query('client_id', ''));
        return response()->json(['sessions' => $this->orchestrator->listSessions($clientId)]);
    }

    public function session(Request $request, string $sessionId)
    {
        $clientId = $this->validateClientId((string) $request->query('client_id', ''));
        $session = $this->orchestrator->getSession($clientId, $sessionId);
        if ($session === null) {
            return response()->json(['error' => '会话不存在'], 404);
        }
        return response()->json($session);
    }

    private function validateMessage(Request $request): array
    {
        $message = trim((string) $request->input('message', ''));
        if ($message === '') {
            response()->json(['error' => '参数 message 不能为空'], 422)->send();
            exit;
        }
        if (mb_strlen($message) > 500) {
            response()->json(['error' => '单条消息不能超过 500 字'], 422)->send();
            exit;
        }

        $sessionId = trim((string) $request->input('session_id', ''));
        if ($sessionId === '') {
            $sessionId = (string) Str::uuid();
        }

        $rawClientId = trim((string) $request->input('client_id', ''));
        $clientId = $rawClientId === '' ? '' : $this->validateClientId($rawClientId);

        // 快捷入口（如商品咨询）可选携带专用提示词名与选中商品上下文（支持一次多个）
        $promptName = mb_substr(trim((string) $request->input('prompt_name', '')), 0, 128);
        $attachedProduct = $this->normalizeAttachedProducts($request->input('attached_product'));
        $interactionType = trim((string) $request->input('interaction_type', ''));
        if (!in_array($interactionType, ['', 'consult', 'compare', 'recommendation'], true)) {
            $interactionType = '';
        }

        return ['session_id' => $sessionId, 'message' => $message, 'client_id' => $clientId, 'prompt_name' => $promptName, 'attached_product' => $attachedProduct, 'interaction_type' => $interactionType];
    }

    /**
     * 把请求里的 attached_product 归一为商品列表。
     * 兼容旧的单对象形式 {[item_id,title,...]} 与新的对象数组形式 [[...],[...]]，
     * 每条需有 item_id 与 title，最多保留 6 条，返回的永远是数组（可能为空）。
     */
    private function normalizeAttachedProducts($input): array
    {
        if (!is_array($input) || empty($input)) {
            return [];
        }
        // 列表的键为 0..n-1，否则视为单对象
        $keys = array_keys($input);
        $items = ($keys === range(0, count($input) - 1)) ? array_values($input) : [$input];

        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemId = trim((string) ($item['item_id'] ?? ''));
            $title  = trim((string) ($item['title'] ?? ''));
            if ($itemId === '' || $title === '') {
                continue;
            }
            $entry = ['item_id' => $itemId, 'title' => $title];
            $context = trim((string) ($item['context'] ?? ''));
            if ($context !== '') {
                $entry['context'] = $context;
            }
            foreach (['image_url', 'daily_price', 'currency', 'rent_period_text', 'detail_url', 'reason', 'tags', 'condition', 'memory', 'color', 'rent_count', 'item_no'] as $field) {
                if (array_key_exists($field, $item)) {
                    $entry[$field] = $item[$field];
                }
            }
            $normalized[] = $entry;
            if (count($normalized) >= 6) {
                break;
            }
        }
        return $normalized;
    }

    /**
     * 商品数据增强：用 item_no 调 goods-service 详情接口，重建 context + 补全规格字段。
     * 失败时降级为前端原始数据，不阻断对话。
     */
    private function enrichProducts(array $attachedProducts, string $interactionType): array
    {
        if (empty($attachedProducts) || $interactionType === 'recommendation') {
            return $attachedProducts;
        }
        return $this->productEnricher->enrichBatch($attachedProducts, $interactionType);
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
