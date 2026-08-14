<?php

namespace App\Services\AiGuide;

use App\Models\AiGuidePromptVersion;
use App\Services\AiGuide\ModelClients\ChatClient;
use App\Services\AiGuide\Tools\ToolRegistry;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use RuntimeException;

/**
 * 对话编排核心
 *
 * - 上下文存 Redis（key: ai_guide:session:{session_id}, TTL 7 天, 最多 30 条）
 * - 单轮最多调用工具 max_tool_turns 次（默认 2），避免死循环、超时与成本失控
 * - 调用链：loadHistory → 追加 user → 循环(LM 生成 → 有 tool_calls 则执行并回填) → saveHistory
 */
class ChatOrchestrator
{
    /** @var ChatClient */
    private $qwen;

    /** @var ToolRegistry */
    private $toolRegistry;

    /** @var RedisConnection */
    private $redis;

    private $systemPrompt;
    private $maxToolTurns;
    private $sessionTtl;
    private $historyLimit;
    private $redisPrefix;
    private $runtimeConfig;

    public function __construct(
        ChatClient $qwen,
        ToolRegistry $toolRegistry,
        RedisConnection $redis,
        string $systemPrompt,
        int $maxToolTurns = 5,
        int $sessionTtl = 604800,
        int $historyLimit = 30,
        string $redisPrefix = 'ai_guide:session:',
        RuntimeConfigService $runtimeConfig = null
    ) {
        $this->qwen          = $qwen;
        $this->toolRegistry   = $toolRegistry;
        $this->redis         = $redis;
        $this->systemPrompt  = $systemPrompt;
        $this->maxToolTurns  = $maxToolTurns;
        $this->sessionTtl    = $sessionTtl;
        $this->historyLimit  = $historyLimit;
        $this->redisPrefix   = $redisPrefix;
        $this->runtimeConfig = $runtimeConfig;
    }

    /**
     * 主入口
     *
     * @param string $sessionId
     * @param string $userMessage
     * @return array{reply: string, tool_calls: array, turns: int}
     */
    public function chat(
        string $sessionId,
        string $userMessage,
        callable $onProgress = null,
        callable $onDelta = null,
        string $clientId = '',
        ?string $promptName = null,
        ?array $attachedProduct = null,
        string $interactionType = '',
        callable $onProducts = null,
        callable $onThinking = null,
        callable $onThinkingDone = null
    ): array
    {
        $emitProgress = function (string $stage, array $data = []) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($stage, $data);
            }
        };

        $emitProgress('analyzing');

        // 读取「深度思考」开关：关闭时不向模型请求 thinking，也不向前端下发思考过程。
        // 注意 glm-5.2 等模型即便请求未带 thinking 参数也会默认返回 thinking 内容，
        // 因此开关关闭时 $streamThinking 必须为 null，从源头阻断下发。
        $thinkingEnabled = false;
        if ($this->runtimeConfig) {
            $connection = $this->runtimeConfig->modelConnection();
            $thinkingEnabled = (bool) ($connection['thinking_enabled'] ?? false);
            $this->qwen->configure($connection['model'], $connection['protocol'], $connection['api_key'], $connection['base_url']);
            $this->qwen->setThinkingEnabled($thinkingEnabled);
            // 应用后台可调的生成参数（max_tokens / temperature），覆盖 .env 默认值
            $this->qwen->setMaxTokens($connection['max_tokens'] ?? 4096);
            $this->qwen->setTemperature($connection['temperature'] ?? 0.7);
        }

        // 思考过程过滤：模型 reasoning 偶尔会逐字复述系统提示词，直接透传会泄露运营资产。
        // 但 goods_search、[[PRODUCT]]、机汤AI、item_id 等是模型正常推理也会提到的词
        // （它在规划要不要调工具、要不要写商品占位符、自己的身份），用它们做关键词会
        // 误伤正常思考、导致输出不完整。真正只在「逐字复述提示词」时才出现的是提示词的
        // 结构化小节标题（带【】的骨架），正常推理不会写出这种带方括号的标题。因此只匹配
        // 这些标题：命中说明模型在背提示词，停止下发；其余内容实时全量透传，不缓冲不丢弃。
        $streamThinking = null;
        if ($thinkingEnabled && $onThinking !== null) {
            $thinkingBuffer = '';   // 累积全文，仅用于跨 chunk 关键词检测，不用于截断下发
            $thinkingEmitted = false; // 命中提示词复述，已停止下发
            // 仅提示词结构化小节标题：正常推理不会原样写出，逐字复述提示词才会出现
            $thinkingKeywords = ['【能力边界】', '【行为准则】', '【输出格式】', '【思考语言】'];
            $streamThinking = function (string $chunk) use (
                $onThinking,
                &$thinkingBuffer,
                &$thinkingEmitted,
                $thinkingKeywords
            ): void {
                if ($thinkingEmitted) {
                    return; // 已确认在复述提示词，停止下发
                }
                $thinkingBuffer .= $chunk;
                // 跨 chunk 检测：在累积内容里查小节标题，命中即停
                foreach ($thinkingKeywords as $keyword) {
                    if (mb_stripos($thinkingBuffer, $keyword) !== false) {
                        $thinkingEmitted = true;
                        return;
                    }
                }
                // 未命中：实时透传当前 chunk，不缓冲不丢弃
                $onThinking($chunk);
            };
        }
        $systemPrompt = $this->runtimeConfig ? $this->runtimeConfig->systemPrompt($this->systemPrompt) : $this->systemPrompt;
        // 快捷入口（如商品咨询）按名取专用提示词覆盖本轮系统提示词；取不到回退默认线上提示词
        if ($promptName !== null && $promptName !== '') {
            $named = AiGuidePromptVersion::where('name', $promptName)
                ->where('status', 'published')
                ->orderByDesc('published_at')
                ->orderByDesc('id')
                ->first();
            if ($named && trim((string) $named->content) !== '') {
                $systemPrompt = (string) $named->content;
            }
        }
        $visibleUserMessage = $userMessage;
        $messageMetadata = [];
        // 商品咨询、对比、租金试算场景：模型读取完整上下文，历史页面只展示用户可见问题。
        if (is_array($attachedProduct) && !empty($attachedProduct)) {
            $contexts = [];
            foreach ($attachedProduct as $ap) {
                if (!is_array($ap)) {
                    continue;
                }
                $ctx = trim((string) ($ap['context'] ?? ''));
                if ($ctx !== '') {
                    $contexts[] = $ctx;
                } else {
                    // 兜底：enricher 未构建 context 或前端未传时，用基础字段拼一个
                    // 避免商品信息对模型完全不可见（如租金试算追问"是哪款商品"）
                    $fallback = [];
                    $title = trim((string) ($ap['title'] ?? ''));
                    if ($title !== '') {
                        $fallback[] = '商品：' . $title;
                    }
                    $itemId = trim((string) ($ap['item_id'] ?? ''));
                    if ($itemId !== '') {
                        $fallback[] = '商品ID：' . $itemId;
                    }
                    $itemNo = trim((string) ($ap['item_no'] ?? ''));
                    if ($itemNo !== '') {
                        $fallback[] = '商品编号：' . $itemNo;
                    }
                    $dailyPrice = trim((string) ($ap['daily_price'] ?? ''));
                    if ($dailyPrice !== '' && $dailyPrice !== '0') {
                        $fallback[] = '日租金：' . $dailyPrice . '元';
                    }
                    $rentPeriod = trim((string) ($ap['rent_period_text'] ?? ''));
                    if ($rentPeriod !== '') {
                        $fallback[] = '租赁期：' . $rentPeriod;
                    }
                    if (!empty($fallback)) {
                        $contexts[] = implode('；', $fallback);
                    }
                }
            }
            if (!empty($contexts)) {
                if ($interactionType === 'compare') {
                    $contextTitle = '【对比商品】';
                } elseif ($promptName === '租金试算') {
                    $contextTitle = '【租金试算商品】';
                } else {
                    $contextTitle = '【咨询商品】';
                }
                $userMessage = $contextTitle . implode("\n\n", $contexts) . "\n\n" . $visibleUserMessage;
                $messageMetadata = [
                    'interaction_type' => $interactionType ?: 'consult',
                    'products' => array_values($attachedProduct),
                ];
            }
        }
        if ($interactionType === 'recommendation') {
            $messageMetadata = ['interaction_type' => 'recommendation'];
        }
        // 思考开启时引导模型用中文思考，避免思考过程输出英文
        if ($thinkingEnabled) {
            $systemPrompt .= "\n\n【思考语言】\n请始终使用简体中文进行思考过程。";
        }
        // 协议标记强化提醒：模型偶尔漏输出最后一款商品的 [[PRODUCT:]] 标记，
        // 在系统提示词末尾追加一条强制约束，降低漏标概率（后端/前端另有兜底）。
        if ($promptName === '商品推荐' || $promptName === '商品对比' || $promptName === '猜你喜欢') {
            $systemPrompt .= "\n\n【重要：协议标记】\n";
            if ($promptName === '商品推荐' || $promptName === '猜你喜欢') {
                $systemPrompt .= "整轮最多推荐 3 款商品；即使多次搜索也必须从所有结果中精选最多 3 款。搜索过但未入选的商品不得写入正文，也不得输出 `[[PRODUCT:{item_id}]]`。\n";
            }
            $systemPrompt .= "你介绍过的每一款商品（包括最后一款），都必须在该商品信息段末尾单独一行输出 `[[PRODUCT:{item_id}]]`，不得遗漏。\n";
            $systemPrompt .= "注意：标记必须放在商品段落之后，不要放在段落开头或标题前面；每款商品只输出一个标记，不要在文末重复输出。";
            $systemPrompt .= "如果是商品对比，还必须在正文结束后依次输出 `[[COMPARE_CARD]]` 和 `[[COMPARE_ANALYSIS]]` JSON 块。";
        }
        $systemPrompt .= "\n\n【商品推荐视觉层级】\n";
        $systemPrompt .= "当本轮需要调用 goods_search 并介绍商品时，每个商品二级标题前最多使用一个与品类或定位相符的简洁 emoji（如手机用 📱、性价比用 ⚖️、轻便用 🪶）；不得使用泛化的 📦，不得在同一标题里连续使用两个或以上 emoji。\n";
        $systemPrompt .= "“推荐理由”前统一只使用一个 ✨；如果标题或小节已有 emoji，不得再添加第二个。\n";
        $systemPrompt .= "不同 item_id 即使商品标题相同也是不同上架商品；每个实际介绍的商品都必须输出自己的 `[[PRODUCT:{item_id}]]` 以保留下单入口。";
        // 租金试算：用户已通过【租金试算商品】指定商品，模型不应再追问"是哪款商品"
        if ($promptName === '租金试算' && is_array($attachedProduct) && !empty($attachedProduct)) {
            $systemPrompt .= "\n\n【重要：已指定商品】\n";
            $systemPrompt .= "用户已在消息中通过【租金试算商品】附带了指定商品信息，请直接基于该商品试算不同租期的总租金，不要再追问用户是哪款商品，也不要搜索其他商品。\n";
            $systemPrompt .= "优先使用附带数据中的租期方案及对应金额；只有日租金时，至少按 7 天、30 天、90 天计算，公式为总租金=日租金×租用天数。不得虚构优惠、押金或服务费；缺失费用需明确标注未计入。";
        }
        // 商品对比：ProductEnricher 已注入完整商品数据，模型无需再搜索补全
        if ($promptName === '商品对比' && is_array($attachedProduct) && !empty($attachedProduct)) {
            $systemPrompt .= "\n\n【重要：已注入对比商品数据】\n";
            $systemPrompt .= "用户消息已通过【对比商品】附带两款商品的完整数据（日租金/每期租金/官方售价/保险费/买断价/成色/规格/租期方案/热度/库存），直接引用即可。\n";
            $systemPrompt .= "商品亮点用该型号的公开通用卖点撰写，本轮不需要调用 goods_search 工具。";
        }
        // 猜你喜欢：用户浏览过的商品记录已注入为【咨询商品】，作为兴趣偏好信号
        if ($promptName === '猜你喜欢' && is_array($attachedProduct) && !empty($attachedProduct)) {
            $systemPrompt .= "\n\n【重要：用户浏览历史】\n";
            $systemPrompt .= "用户提供的【咨询商品】是用户之前浏览过的商品记录，反映用户的兴趣偏好。\n";
            $systemPrompt .= "请基于这些商品的品类、价位、特征，调用 goods_search 搜索并推荐用户可能喜欢的其他商品。\n";
            $systemPrompt .= "不要推荐用户已浏览过的商品，要推荐新的、相似的商品。\n";
            $systemPrompt .= "搜索关键词必须与用户浏览商品的品类高度相关，严禁跨品类推荐（如用户浏览的是数码/电器，不得推荐箱包、服饰、美妆等无关品类）。\n";
            $systemPrompt .= "推荐商品应与用户浏览商品属于相同或相近品类，价位区间也要参考用户浏览记录。\n";
            $systemPrompt .= "每个推荐商品必须单独一行输出 [[PRODUCT:{item_id}]] 标记。";
        }
        $maxToolTurns = $this->runtimeConfig ? (int) $this->runtimeConfig->value('model', 'max_tool_turns', $this->maxToolTurns) : $this->maxToolTurns;
        $maxToolTurns = max(1, min(6, $maxToolTurns));
        $history = $this->loadHistory($sessionId);

        // 始终使用当前配置，避免历史会话长期沿用已经下线的输出协议。
        if (isset($history[0]['role']) && $history[0]['role'] === 'system') {
            $history[0]['content'] = $systemPrompt;
        } else {
            array_unshift($history, [
                'role'    => 'system',
                'content' => $systemPrompt,
            ]);
        }

        $history[] = array_filter([
            'role' => 'user',
            'content' => $visibleUserMessage,
            'model_content' => $userMessage,
            'metadata' => $messageMetadata ?: null,
        ], function ($value) { return $value !== null; });

        $tools   = $this->toolRegistry->schemas();
        // 商品对比和已指定商品的租金试算：数据已由 ProductEnricher 注入，
        // 禁止再次调用工具，避免模型重复搜索直至耗尽工具轮次后落入空回复兜底。
        if ($promptName === '租金试算' && is_array($attachedProduct) && !empty($attachedProduct)) {
            $tools = [];
        } elseif ($promptName === '商品对比') {
            $tools = array_values(array_filter($tools, function (array $t): bool {
                return ($t['function']['name'] ?? '') !== 'goods_search';
            }));
        }
        $allToolCalls = [];
        $toolSuccessCount = 0;
        $modelCalls = [];
        $reply   = '';
        $turns   = 0;
        $hasEmittedText = false;
        $productSearchResultCount = 0;
        $productSearchCompleted = false;

        // max_tool_turns 限制的是“允许执行工具”的轮数；额外保留一轮禁用工具的模型调用，
        // 让模型基于最后一次工具结果生成正文，避免工具刚执行完就因达到上限而返回空回答。
        for ($turn = 0; $turn <= $maxToolTurns; $turn++) {
            $turns++;
            if ($turn > 0) {
                $emitProgress('composing');
            }
            $streamDelta = null;
            if ($onDelta !== null) {
                $streamDelta = function (string $chunk) use (
                    $onDelta,
                    $emitProgress,
                    $turn,
                    &$hasEmittedText
                ): void {
                    if (!$hasEmittedText && $turn === 0) {
                        $emitProgress('composing', ['mode' => 'direct']);
                    }
                    $hasEmittedText = true;
                    $onDelta($chunk);
                };
            }
            $modelStartedAt = microtime(true);
            $availableTools = $turn < $maxToolTurns ? $tools : [];
            // 推荐结果已拿满后禁止继续搜索，让下一轮模型直接基于已有 3 款生成正文。
            // 否则模型可能反复调用 goods_search，直到耗尽工具轮次并触发空回复兜底。
            if ($productSearchCompleted) {
                $availableTools = array_values(array_filter($availableTools, function (array $tool): bool {
                    return ($tool['function']['name'] ?? '') !== 'goods_search';
                }));
            }
            // 思考过程仅在 turn 0（分析阶段）下发；后续工具轮的内部思考不向用户展示
            $turnOnThinkingDone = ($turn === 0 && $onThinkingDone !== null) ? $onThinkingDone : null;
            $response = $this->qwen->chatWithTools(
                $this->modelHistory($history),
                $availableTools,
                $onDelta !== null,
                $streamDelta,
                $streamThinking,
                $turnOnThinkingDone
            );
            $metadata = $this->qwen->metadata();
            $usage = $response['usage'] ?? [];
            $tokenSource = empty($usage) ? 'estimated' : 'upstream';
            if (empty($usage)) {
                $usage = [
                    'input_tokens' => $this->estimateTokens(json_encode($history, JSON_UNESCAPED_UNICODE)),
                    'output_tokens' => $this->estimateTokens((string) ($response['content'] ?? '')),
                    'cache_read_tokens' => 0,
                    'cache_creation_tokens' => 0,
                ];
                $usage['total_tokens'] = $usage['input_tokens'] + $usage['output_tokens'];
            }
            $modelCalls[] = array_merge($metadata, $usage, [
                'call_index' => $turns,
                'stream' => $onDelta !== null,
                'token_source' => $tokenSource,
                'duration_ms' => (int) round((microtime(true) - $modelStartedAt) * 1000),
                'finish_reason' => (string) ($response['finish_reason'] ?? ''),
                'success' => true,
            ]);

            if (empty($response['tool_calls'])) {
                if ($turn === 0 && !$hasEmittedText) {
                    $emitProgress('composing', ['mode' => 'direct']);
                }
                $reply = $response['content'];
                $assistantEntry = ['role' => 'assistant', 'content' => $response['content']];
                // thinking 开启时，thinking block（含 signature）需存入历史，后续轮次回传给 API
                if (!empty($response['thinking_blocks'])) {
                    $assistantEntry['thinking_blocks'] = $response['thinking_blocks'];
                }
                $history[] = $assistantEntry;
                break;
            }

            // 商品推荐只取匹配度最高的 3 款，控制回复长度并保持正文与商品卡片一致。
            // 商品对比同样限制返回数量，减少 token 消耗，降低多轮调用超时风险。
            if ($promptName === '商品推荐' || $promptName === '商品对比') {
                foreach ($response['tool_calls'] as &$toolCall) {
                    if (($toolCall['name'] ?? '') === 'goods_search') {
                        if (!is_array($toolCall['arguments'] ?? null)) {
                            $toolCall['arguments'] = [];
                        }
                        $toolCall['arguments']['page'] = 1;
                        $toolCall['arguments']['limit'] = 3;
                    }
                }
                unset($toolCall);
            }

            // 推荐场景一轮只允许一个商品搜索。模型偶尔会在同一次响应中
            // 并行发出多个关键词搜索，全部执行会突破 3 款限制并让后续上下文混乱。
            $goodsSearchKept = false;
            $response['tool_calls'] = array_values(array_filter($response['tool_calls'], function (array $toolCall) use (&$goodsSearchKept): bool {
                if (($toolCall['name'] ?? '') !== 'goods_search') return true;
                if ($goodsSearchKept) return false;
                $goodsSearchKept = true;
                return true;
            }));

            // 模型选择调用工具：先把 assistant 的 tool_calls 写入历史
            $assistantMsg = [
                'role'      => 'assistant',
                'content'   => $response['content'] ?? '',
                'tool_calls' => array_map(function ($tc) {
                    return [
                        'id'       => $tc['id'],
                        'type'     => 'function',
                        'function' => [
                            'name'      => $tc['name'],
                            'arguments' => json_encode($tc['arguments'], JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                }, $response['tool_calls']),
            ];
            // thinking 开启时，thinking block（含 signature）需存入历史，后续轮次回传给 API
            if (!empty($response['thinking_blocks'])) {
                $assistantMsg['thinking_blocks'] = $response['thinking_blocks'];
            }
            $history[] = $assistantMsg;

            // 依次执行每个工具调用,把结果以 role=tool 回填
            $emitProgress('searching', ['tool_count' => count($response['tool_calls'])]);
            foreach ($response['tool_calls'] as $tc) {
                $toolStartedAt = microtime(true);
                if ($tc['name'] === 'goods_search') {
                    $remaining = max(0, 3 - $productSearchResultCount);
                    $tc['arguments']['page'] = 1;
                    $tc['arguments']['limit'] = $remaining;
                    $result = $remaining > 0
                        ? $this->toolRegistry->invoke($tc['name'], $tc['arguments'])
                        : ['success' => true, 'data' => [], 'message' => '已获取 3 款商品，请基于已有结果生成推荐，不要继续搜索。'];
                    $result['data'] = array_slice((array) ($result['data'] ?? []), 0, $remaining);
                    $productSearchResultCount += count($result['data']);
                    $productSearchCompleted = true;
                } else {
                    $result = $this->toolRegistry->invoke($tc['name'], $tc['arguments']);
                }
                if ($onProducts !== null && $tc['name'] === 'goods_search') {
                    $products = $this->historyProducts((array) ($result['data'] ?? []));
                    if (!empty($products)) {
                        $onProducts($products);
                    }
                }
                $allToolCalls[] = [
                    'name'      => $tc['name'],
                    'arguments' => $tc['arguments'],
                    'result'    => $result,
                    'duration_ms' => (int) round((microtime(true) - $toolStartedAt) * 1000),
                ];
                if (($result['success'] ?? true) !== false) $toolSuccessCount++;
                $history[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tc['id'],
                    'content'      => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
            // 进入下一轮,让模型看到工具结果后再生成
        }

        // 达到上限仍未收敛,补一个兜底回复
        if ($reply === '') {
            $reply = $promptName === '租金试算' && is_array($attachedProduct) && !empty($attachedProduct)
                ? $this->rentCalculationFallback($attachedProduct)
                : '抱歉,我反复调用工具仍未得出结论,请换一种描述再试一次。';
            $history[] = ['role' => 'assistant', 'content' => $reply];
            if ($onDelta !== null) {
                $onDelta($reply);
            }
        }

        $coupons = $this->couponCards($allToolCalls);

        // 后端兜底：模型偶尔漏输出 [[PRODUCT:]] 标记，从工具结果补标记到存储回复（影响刷新/历史查看）
        $replyPatched = $this->ensureProductMarkers($reply, $allToolCalls, $promptName);
        if ($replyPatched !== $reply) {
            $reply = $replyPatched;
            for ($index = count($history) - 1; $index >= 0; $index--) {
                if (($history[$index]['role'] ?? '') === 'assistant' && empty($history[$index]['tool_calls'])) {
                    $history[$index]['content'] = $reply;
                    break;
                }
            }
        }

        // 历史商品兜底：follow-up 回复常直接引用历史商品而不重新搜索（本轮无 goods_search 结果）。
        // 只要回复中出现商品标题，就补 [[PRODUCT:]] 标记到文末，并把商品数据推给前端渲染卡片，
        // 保证"回复里出现商品 → 底部有对应卡片（下单入口）"。
        $hasCurrentGoodsSearch = !empty(array_filter($allToolCalls, function (array $call): bool {
            return ($call['name'] ?? '') === 'goods_search';
        }));
        $historyProductPool = $hasCurrentGoodsSearch ? [] : $this->historyProductPool($history);
        if (!empty($historyProductPool)) {
            list($replyWithHistory, $matchedHistoryProducts) = $this->ensureHistoryProductMarkers($reply, $historyProductPool);
            if ($replyWithHistory !== $reply) {
                $reply = $replyWithHistory;
                for ($index = count($history) - 1; $index >= 0; $index--) {
                    if (($history[$index]['role'] ?? '') === 'assistant' && empty($history[$index]['tool_calls'])) {
                        $history[$index]['content'] = $reply;
                        break;
                    }
                }
            }
            // 只要回复引用了历史商品（无论是否补了新标记），都推送商品数据，
            // 否则前端 products 为空、reply 里的标记匹配不到商品对象、卡片不渲染。
            if ($onProducts !== null && !empty($matchedHistoryProducts)) {
                $onProducts($matchedHistoryProducts);
            }
        }

        // 等商品标记和历史商品校准完成后，再根据最终回复与实际商品生成下一步问题。
        $suggestions = $this->followUpSuggestions($promptName, $interactionType, $visibleUserMessage, $reply, $attachedProduct, $allToolCalls);

        if (!empty($suggestions) || !empty($coupons)) {
            for ($index = count($history) - 1; $index >= 0; $index--) {
                if (($history[$index]['role'] ?? '') === 'assistant' && empty($history[$index]['tool_calls'])) {
                    $history[$index]['metadata'] = array_merge(
                        is_array($history[$index]['metadata'] ?? null) ? $history[$index]['metadata'] : [],
                        array_filter([
                            'suggestions' => $suggestions ?: null,
                            'coupons' => $coupons ?: null,
                        ])
                    );
                    break;
                }
            }
        }
        $this->saveHistory($sessionId, $history);
        if ($clientId !== '') {
            $this->indexSession($clientId, $sessionId);
        }

        $compareAnalysis = $this->parseCompareAnalysis($reply);
        if ($compareAnalysis === null && $interactionType === 'compare') {
            $compareAnalysis = $this->generateCompareAnalysisFallback($attachedProduct, $allToolCalls);
        }

        return [
            'reply'      => $this->visibleCompareReply($reply),
            'compare_analysis' => $compareAnalysis,
            'suggestions' => $suggestions,
            'coupons' => $coupons,
            'tool_calls' => $allToolCalls,
            'turns'      => $turns,
            'tool_success_count' => $toolSuccessCount,
            'model_calls' => $modelCalls,
            'prompt_version' => (int) (($this->runtimeConfig->all()['prompt']['version'] ?? 0)),
        ];
    }

    /**
     * 租金试算确定性兜底：模型偶发空响应时，直接用已选商品的真实日租金计算，
     * 避免把无工具调用误报成“反复调用工具”。
     */
    private function rentCalculationFallback(array $attachedProducts): string
    {
        $product = is_array($attachedProducts[0] ?? null) ? $attachedProducts[0] : [];
        $title = trim((string) ($product['title'] ?? '所选商品')) ?: '所选商品';
        $rawPrice = trim((string) ($product['daily_price'] ?? ''));
        $dailyPrice = is_numeric($rawPrice) ? (float) $rawPrice : 0.0;

        if ($dailyPrice <= 0) {
            return "暂时无法准确试算 **{$title}**：当前商品数据没有有效日租金。请切换该商品的具体规格或租期后再试，我不会用 0 元或猜测价格计算。";
        }

        $money = function (float $amount): string {
            return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
        };
        $daily = $money($dailyPrice);
        $lines = [];
        foreach ([7, 30, 90] as $days) {
            $lines[] = "- **{$days} 天**：¥" . $money($dailyPrice * $days) . "（¥{$daily}/天 × {$days} 天）";
        }

        return "### {$title} 租金试算\n\n" . implode("\n", $lines)
            . "\n\n以上按当前日租金 **¥{$daily}/天** 直接计算，仅包含基础租金；押金、保险、优惠券及服务费因当前数据未提供，未计入结果。实际金额以下单页为准。";
    }

    private function modelHistory(array $history): array
    {
        return array_map(function (array $message): array {
            if (isset($message['model_content'])) {
                $message['content'] = (string) $message['model_content'];
            }
            unset($message['model_content'], $message['metadata']);
            return $message;
        }, $history);
    }

    private function estimateTokens(string $content): int
    {
        if ($content === '') return 0;
        $length = mb_strlen($content);
        $asciiLength = strlen(preg_replace('/[^\x00-\x7F]/', '', $content));
        $nonAsciiLength = max(0, $length - $asciiLength);
        return max(1, (int) ceil($asciiLength / 4) + (int) ceil($nonAsciiLength * 0.75));
    }

    private function loadHistory(string $sessionId): array
    {
        $key = $this->redisPrefix . $sessionId;
        $raw = $this->redis->get($key);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $history = json_decode($raw, true);
        if (!is_array($history)) {
            return [];
        }
        // 防御性清理：历史可能因旧版截断逻辑遗留孤立的 tool 消息（无前置 tool_use），
        // 导致 API 返回 400。加载时也做一次清理，确保已损坏的会话能自愈。
        $system = $history[0] ?? null;
        if ($system !== null && ($system['role'] ?? '') === 'system') {
            $rest = array_slice($history, 1);
            $rest = $this->trimBrokenToolPairs($rest);
            $history = array_merge([$system], $rest);
        } else {
            $history = $this->trimBrokenToolPairs($history);
        }
        return $history;
    }

    private function saveHistory(string $sessionId, array $history): void
    {
        // 超过 history_limit 条时,丢掉最早的 user/assistant 对（保留 system prompt）
        if (count($history) > $this->historyLimit) {
            $system = $history[0] ?? null;
            $rest   = array_slice($history, 1);
            $rest   = array_slice($rest, count($rest) - ($this->historyLimit - 1));
            // 修复：固定窗口截断可能切断 assistant(tool_calls) → tool(result) 配对，
            // 导致孤立的 tool_result 没有对应的 tool_use，API 返回 400。
            // 截断后清理头部不完整的消息组：
            $rest = $this->trimBrokenToolPairs($rest);
            $history = $system ? array_merge([$system], $rest) : $rest;
        }

        $key = $this->redisPrefix . $sessionId;
        $this->redis->set($key, json_encode($history, JSON_UNESCAPED_UNICODE));
        $this->redis->expire($key, $this->sessionTtl);
    }

    /**
     * 清理截断后头部不完整的工具调用配对。
     * - 移除开头没有前置 assistant(tool_use) 的 tool 消息
     * - 移除开头 assistant 消息中 tool_calls 没有后续 tool 结果的部分
     */
    private function trimBrokenToolPairs(array $messages): array
    {
        // 移除开头连续的 tool 消息（它们的 assistant(tool_calls) 已被截断丢弃）
        while (!empty($messages) && ($messages[0]['role'] ?? '') === 'tool') {
            array_shift($messages);
        }
        // 检查开头的 assistant 是否有 tool_calls 但缺少后续 tool 结果
        if (!empty($messages)
            && ($messages[0]['role'] ?? '') === 'assistant'
            && !empty($messages[0]['tool_calls'])
        ) {
            $toolIds = array_column(array_map(function ($tc) {
                return ['id' => $tc['id'] ?? ''];
            }, $messages[0]['tool_calls']), 'id');
            $hasAllResults = true;
            for ($i = 1; $i < count($messages); $i++) {
                if (($messages[$i]['role'] ?? '') === 'tool') {
                    $tid = $messages[$i]['tool_call_id'] ?? '';
                    $idx = array_search($tid, $toolIds);
                    if ($idx !== false) {
                        $toolIds[$idx] = null; // 标记已找到
                    }
                } else {
                    break; // 遇到非 tool 消息，停止检查
                }
            }
            $missing = array_filter($toolIds, function ($id) { return $id !== null; });
            if (!empty($missing)) {
                // 该 assistant 的部分 tool_calls 没有对应的 tool 结果，
                // 移除这些无结果的 tool_calls，只保留文本和有结果的调用
                $messages[0]['tool_calls'] = array_values(array_filter(
                    $messages[0]['tool_calls'],
                    function ($tc) use ($missing) { return !in_array($tc['id'] ?? '', $missing); }
                ));
                // 如果所有 tool_calls 都没有结果，整个 assistant 消息可能只剩文本
                if (empty($messages[0]['tool_calls'])) {
                    unset($messages[0]['tool_calls']);
                }
            }
        }
        return $messages;
    }

    /**
     * 清除某个 session 的历史（供调试或主动重置用）
     */
    public function clearSession(string $sessionId, string $clientId = ''): bool
    {
        $key = $this->redisPrefix . $sessionId;
        $deleted = $this->redis->del($key);
        if ($clientId !== '') {
            $this->redis->zrem($this->clientSessionsKey($clientId), $sessionId);
        }
        return (int) $deleted > 0;
    }

    public function listSessions(string $clientId): array
    {
        $key = $this->clientSessionsKey($clientId);
        $indexed = $this->redis->zrevrange($key, 0, 49, true);
        if (!is_array($indexed)) {
            return [];
        }

        $cutoff = time() - (30 * 24 * 3600);
        $sessions = [];
        foreach ($indexed as $sessionId => $updatedAt) {
            if ((int) $updatedAt < $cutoff) {
                $this->redis->zrem($key, $sessionId);
                continue;
            }
            $history = $this->loadHistory((string) $sessionId);
            if (empty($history)) {
                $this->redis->zrem($key, $sessionId);
                continue;
            }
            $sessions[] = [
                'session_id' => (string) $sessionId,
                'title' => $this->sessionTitle($history),
                'updated_at' => (int) $updatedAt,
            ];
        }
        return $sessions;
    }

    public function getSession(string $clientId, string $sessionId): ?array
    {
        $score = $this->redis->zscore($this->clientSessionsKey($clientId), $sessionId);
        if ($score === false || $score === null) {
            return null;
        }
        $history = $this->loadHistory($sessionId);
        if (empty($history)) {
            return null;
        }

        $messages = [];
        $pendingCompare = null;
        $pendingRecommendationGuide = false;
        $pendingProducts = [];
        $pendingToolProducts = [];
        foreach ($history as $index => $message) {
            $role = $message['role'] ?? '';
            $content = trim((string) ($message['content'] ?? ''));
            if ($role === 'tool') {
                $toolResult = json_decode($content, true);
                if (is_array($toolResult)) {
                    $pendingToolProducts = $this->mergeHistoryProducts(
                        $pendingToolProducts,
                        $this->historyProducts((array) ($toolResult['data'] ?? []))
                    );
                }
                continue;
            }
            // 带工具调用的 assistant 是模型内部过渡消息，不作为用户可见回答恢复。
            if ($role === 'assistant' && !empty($message['tool_calls'])) {
                continue;
            }
            if (!in_array($role, ['user', 'assistant'], true) || $content === '') {
                continue;
            }
            $metadata = is_array($message['metadata'] ?? null) ? $message['metadata'] : [];
            if ($role === 'user') {
                $metadataProducts = $this->historyProducts((array) ($metadata['products'] ?? []));
                if (!empty($metadataProducts)) {
                    $pendingProducts = $metadataProducts;
                }
                if (($metadata['interaction_type'] ?? '') === 'compare') {
                    $pendingCompare = $this->historyComparePair((array) ($metadata['products'] ?? []));
                } elseif (($metadata['interaction_type'] ?? '') === 'recommendation') {
                    $pendingRecommendationGuide = true;
                    $content = $this->visibleRecommendationMessage($content);
                } else {
                    $legacy = $this->legacyCompareMessage($content);
                    if ($legacy !== null) {
                        $content = $legacy['content'];
                        $pendingCompare = $legacy['compare'];
                    }
                }
            }
            $entry = [
                'id' => $sessionId . '-' . $index,
                'role' => $role,
                'content' => $role === 'assistant' ? $this->visibleCompareReply($content) : $content,
                'content_format' => $role === 'assistant' ? 'markdown' : 'plain_text',
            ];
            if ($role === 'user' && (!empty($pendingProducts) || $pendingCompare !== null)) {
                $entry['products'] = !empty($pendingProducts)
                    ? $pendingProducts
                    : array_map(function (array $product): array {
                        return [
                            'item_id'=>$product['id'],'title'=>$product['title'],'image_url'=>$product['image'],
                            'daily_price'=>$product['dailyPrice'],'tags'=>$product['tags'],
                        ];
                    }, [$pendingCompare['a'], $pendingCompare['b']]);
            }
            if ($role === 'assistant' && $pendingCompare !== null) {
                $entry['compare'] = $pendingCompare;
                if (empty($pendingProducts)) {
                    $pendingProducts = array_map(function (array $product): array {
                    return [
                        'item_id'=>$product['id'],'title'=>$product['title'],'image_url'=>$product['image'],
                        'daily_price'=>$product['dailyPrice'],'tags'=>$product['tags'],
                    ];
                    }, [$pendingCompare['a'], $pendingCompare['b']]);
                }
                $analysis = $this->parseCompareAnalysis($content);
                if ($analysis !== null) {
                    $entry['compare_analysis'] = $analysis;
                }
                $pendingCompare = null;
            }
            if ($role === 'assistant' && $pendingRecommendationGuide) {
                $entry['recommendation_guide'] = true;
                $pendingRecommendationGuide = false;
            }
            if ($role === 'assistant' && !empty($metadata['suggestions']) && is_array($metadata['suggestions'])) {
                $entry['suggestions'] = array_slice(array_values(array_filter(array_map('strval', $metadata['suggestions']))), 0, 3);
            }
            if ($role === 'assistant' && !empty($metadata['coupons']) && is_array($metadata['coupons'])) {
                $entry['coupons'] = array_slice(array_values($metadata['coupons']), 0, 5);
            }
            if ($role === 'assistant') {
                $assistantProducts = $this->mergeHistoryProducts($pendingProducts, $pendingToolProducts);
                if (!empty($assistantProducts)) {
                    $entry['products'] = $assistantProducts;
                }
                $pendingProducts = [];
                $pendingToolProducts = [];
            }
            $messages[] = $entry;
        }

        return [
            'session_id' => $sessionId,
            'title' => $this->sessionTitle($history),
            'updated_at' => (int) $score,
            'messages' => $messages,
        ];
    }

    private function visibleRecommendationMessage(string $content): string
    {
        if (mb_strpos($content, '请先询问我的使用场景') !== false) {
            return '帮我推荐商品';
        }
        $content = preg_replace('/。?如果信息还不够，?请继续询问.*$/u', '', $content) ?: $content;
        return trim($content);
    }

    private function followUpSuggestions(?string $promptName, string $interactionType, string $message, string $reply, ?array $attachedProduct, array $toolCalls): array
    {
        if ($promptName === '优惠活动') {
            return ['哪些优惠更适合短期租用？', '我已经领取了哪些优惠券？', '使用优惠券要注意什么？'];
        }
        if ($promptName === '租金试算') {
            return ['换一款商品试算', '对比不同租期的总租金', '帮我看看有没有更便宜的同类型商品'];
        }
        if ($promptName === '商品对比' || $interactionType === 'compare') {
            return ['哪款更适合长期租用？', '如果优先考虑租金怎么选？', '总结一下两款的适用人群'];
        }
        if ($promptName === '商品咨询' || $interactionType === 'consult') {
            $count = count((array) $attachedProduct);
            return $count > 1
                ? ['按租金和使用周期怎么选？', '这些商品分别更适合谁？', '下单前需要确认哪些信息？']
                : ['这款适合短期租用吗？', '租赁时要注意哪些信息？', '还有相似商品可以推荐吗？'];
        }
        $products = [];
        foreach ($toolCalls as $call) {
            if (($call['name'] ?? '') !== 'goods_search') continue;
            foreach ((array) ($call['result']['data'] ?? []) as $item) {
                if (!is_array($item)) continue;
                $id = trim((string) ($item['item_id'] ?? ''));
                $title = trim((string) ($item['title'] ?? ''));
                if ($id !== '' && $title !== '' && !isset($products[$id])) $products[$id] = $title;
            }
        }
        foreach ((array) $attachedProduct as $item) {
            if (!is_array($item)) continue;
            $id = trim((string) ($item['item_id'] ?? $item['id'] ?? ''));
            $title = trim((string) ($item['title'] ?? ''));
            if ($id !== '' && $title !== '' && !isset($products[$id])) $products[$id] = $title;
        }
        if (!empty($products) || $promptName === '猜你喜欢' || $promptName === '商品推荐') {
            $titles = array_values($products);
            $count = count($titles);
            $suggestions = [];

            // 优先承接回复中已经提出的关键选择，让用户一键表态。
            if (mb_strpos($reply, '手机替代') !== false && mb_strpos($reply, '独立相机') !== false) {
                $suggestions[] = '我接受用影像旗舰手机替代相机';
                $suggestions[] = '只推荐适合旅行的独立相机';
            } elseif (preg_match('/(?:预算|每天).{0,8}(\d+(?:\.\d+)?)\s*元/u', $message, $budget)) {
                $suggestions[] = '只看每天 ' . $budget[1] . ' 元以内的商品';
            } else {
                $suggestions[] = '按性价比帮我选出最合适的一款';
            }

            if ($count >= 2) {
                $a = mb_substr($titles[0], 0, 14);
                $b = mb_substr($titles[1], 0, 14);
                $suggestions[] = $a === $b ? '帮我对比前两款的租金和配置' : '对比' . $a . '和' . $b;
            } elseif ($count === 1) {
                $suggestions[] = '这款更适合短租还是长租？';
            }

            if (mb_strpos($reply, '旅行') !== false) {
                $suggestions[] = '按租用 7 天帮我计算费用';
            } else {
                $suggestions[] = '按短租和长租分别给我建议';
            }
            $suggestions[] = '换一批同类商品';
            return array_slice(array_values(array_unique($suggestions)), 0, 3);
        }
        if (mb_strpos($message, '订单') !== false) {
            return ['这个订单当前是什么状态？', '租金和账单怎么查看？', '归还或续租需要注意什么？'];
        }
        return ['可以按预算帮我推荐吗？', '短期租用应该怎么选？', '还有哪些需要注意？'];
    }

    private function couponCards(array $toolCalls): array
    {
        foreach (array_reverse($toolCalls) as $call) {
            if (($call['name'] ?? '') !== 'coupon_recommendation') continue;
            $data = (array) (($call['result']['data'] ?? []));
            $available = array_slice(array_values((array) ($data['available'] ?? [])), 0, 3);
            $owned = array_slice(array_values((array) ($data['owned'] ?? [])), 0, 2);
            return array_values(array_filter(array_merge($available, $owned), function ($coupon) {
                return is_array($coupon) && !empty($coupon['coupon_id']);
            }));
        }
        return [];
    }

    private function historyProducts(array $items): array
    {
        $products = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $itemId = trim((string) ($item['item_id'] ?? ''));
            $title = trim((string) ($item['title'] ?? ''));
            if ($itemId === '' || $title === '') continue;
            $products[] = [
                'item_id' => $itemId,
                'title' => $title,
                'image_url' => (string) ($item['image_url'] ?? $item['main_pic'] ?? ''),
                'daily_price' => (string) ($item['daily_price'] ?? '0'),
                'currency' => (string) ($item['currency'] ?? 'CNY'),
                'rent_period_text' => (string) ($item['rent_period_text'] ?? ''),
                'tags' => $this->normalizeProductTags($item['tags'] ?? $item['rent_plans'] ?? []),
                'detail_url' => (string) ($item['detail_url'] ?? ''),
            ];
        }
        return $products;
    }

    private function mergeHistoryProducts(array ...$groups): array
    {
        $merged = [];
        foreach ($groups as $group) {
            foreach ($group as $product) {
                $itemId = (string) ($product['item_id'] ?? '');
                if ($itemId !== '') $merged[$itemId] = $product;
            }
        }
        return array_values($merged);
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

    private function historyComparePair(array $products): ?array
    {
        if (count($products) < 2) return null;
        $map = function (array $product): array {
            return [
                'id' => (string) ($product['item_id'] ?? ''),
                'itemNo' => (string) ($product['item_no'] ?? ''),
                'title' => (string) ($product['title'] ?? ''),
                'image' => (string) ($product['image_url'] ?? ''),
                'dailyPrice' => (string) ($product['daily_price'] ?? '0'),
                'condition' => (string) ($product['condition'] ?? ''),
                'memory' => (string) ($product['memory'] ?? ''),
                'color' => (string) ($product['color'] ?? ''),
                'rentCount' => (string) ($product['rent_count'] ?? ''),
                'tags' => array_values(array_filter(array_map('strval', (array) ($product['tags'] ?? [])))),
            ];
        };
        return ['a' => $map((array) $products[0]), 'b' => $map((array) $products[1])];
    }

    private function legacyCompareMessage(string $content): ?array
    {
        $pattern = '/商品1：(.+?)（商品ID：([^，）]+)(?:，日租金：([^元，）]+)元)?(?:，([^）]+))?）；商品2：(.+?)（商品ID：([^，）]+)(?:，日租金：([^元，）]+)元)?(?:，([^）]+))?）/u';
        if (!preg_match($pattern, $content, $matched)) return null;
        $product = function (int $offset) use ($matched): array {
            return [
                'id' => trim((string) ($matched[$offset + 1] ?? '')),
                'itemNo' => '',
                'title' => trim((string) ($matched[$offset] ?? '')),
                'image' => '',
                'dailyPrice' => trim((string) ($matched[$offset + 2] ?? '0')),
                'condition' => trim((string) ($matched[$offset + 3] ?? '')),
                'memory' => '',
                'color' => '',
                'rentCount' => '',
                'tags' => [],
            ];
        };
        $visible = trim((string) strstr($content, '。商品1：', true));
        return ['content' => $visible !== '' ? $visible : '请对比以下两款商品', 'compare' => ['a' => $product(1), 'b' => $product(5)]];
    }

    private function visibleCompareReply(string $content): string
    {
        // 截断 [[COMPARE_ANALYSIS]] 及之后的结构化分析标记
        $position = strpos($content, '[[COMPARE_ANALYSIS]]');
        $visible = $position === false ? $content : substr($content, 0, $position);
        // 统一剔除所有私有协议标记，防止任何场景下原文泄露给用户
        // （普通对话里模型可能模仿历史上下文输出这些标记）
        $visible = preg_replace('/`?\[\[COMPARE_CARD\]\]`?/', '', $visible);
        $visible = preg_replace('/`?\[\[COMPARE_ANALYSIS\]\][\s\S]*?\[\[\/COMPARE_ANALYSIS\]\]`?/', '', $visible);
        // 剥离末尾的结构化 JSON 代码块：模型偶尔以 ```json 格式输出商品结构化数据
        // （product_ids/product_names/daily_prices 等），而非使用协议标记
        $visible = preg_replace('/\n*```(?:json)?\s*\{[\s\S]*?\}\s*```\s*$/', '', $visible);
        return trim($visible);
    }

    private function parseCompareAnalysis(string $content): ?array
    {
        if (!preg_match('/\[\[COMPARE_ANALYSIS\]\]([\s\S]*?)\[\[\/COMPARE_ANALYSIS\]\]/', $content, $matched)) return null;
        $raw = json_decode(trim($matched[1]), true);
        if (!is_array($raw)) return null;
        $side = function ($value): string { return in_array($value, ['a', 'b'], true) ? $value : 'tie'; };
        $short = function ($value, int $length): string { return mb_substr(trim((string) $value), 0, $length); };
        $list = function ($value) use ($short): array {
            if (!is_array($value)) return [];
            return array_slice(array_values(array_filter(array_map(function ($item) use ($short) { return $short($item, 32); }, $value))), 0, 3);
        };
        $dimensions = [];
        foreach (array_slice((array) ($raw['dimensions'] ?? []), 0, 4) as $row) {
            if (!is_array($row)) continue;
            $label = $short($row['label'] ?? '', 12);
            if ($label === '') continue;
            $dimensions[] = ['label'=>$label,'a'=>$short($row['a']??'',36),'b'=>$short($row['b']??'',36),'winner'=>$side($row['winner']??'tie')];
        }
        return [
            'winner'=>$side($raw['winner']??'tie'),
            'verdict'=>$short($raw['verdict']??'',100),
            'aBestFor'=>$short($raw['a_best_for']??'',60),
            'bBestFor'=>$short($raw['b_best_for']??'',60),
            'aHighlights'=>$list($raw['a_highlights']??[]),
            'bHighlights'=>$list($raw['b_highlights']??[]),
            'dimensions'=>$dimensions,
        ];
    }

    /**
     * 后端兜底：模型偶尔漏输出 [[PRODUCT:]] 标记，从工具结果补标记到存储回复。
     * 按 ## 标题段落匹配商品标题，仅在匹配到的推荐段落末尾插入标记。
     */
    private function ensureProductMarkers(string $reply, array $allToolCalls, ?string $promptName = null): string
    {
        // 去重：模型可能对同一商品输出多个 [[PRODUCT:]] 标记，只保留第一次出现的
        $reply = $this->dedupProductMarkers($reply, 3);

        // 从 goods_search 工具结果收集 item_id => title
        $products = [];
        foreach ($allToolCalls as $call) {
            if (($call['name'] ?? '') !== 'goods_search') continue;
            $items = (array) ($call['result']['data'] ?? []);
            foreach ($items as $item) {
                if (!is_array($item)) continue;
                $itemId = trim((string) ($item['item_id'] ?? ''));
                $title  = trim((string) ($item['title'] ?? ''));
                if ($itemId !== '' && $title !== '' && !isset($products[$itemId])) {
                    $products[$itemId] = $title;
                }
            }
        }
        if (empty($products)) return $reply;

        // 只保留本轮搜索结果中的有效标记，避免模型编造/复制的 ID 占用 3 个卡片名额。
        $reply = preg_replace_callback('/`?\[\[PRODUCT:([^\]]+)\]\]`?/', function ($match) use ($products) {
            return isset($products[trim($match[1])]) ? $match[0] : '';
        }, $reply);
        $reply = $this->dedupProductMarkers($reply, 3);

        // 已有标记的 item_id
        $existing = [];
        if (preg_match_all('/\[\[PRODUCT:([^\]]+)\]\]/', $reply, $matches)) {
            foreach ($matches[1] as $id) {
                $existing[trim($id)] = true;
            }
        }

        // 收集所有商品段落标题位置（字节偏移）：
        // ## 标题（标准 markdown）、行首数字编号项（1. 或 1、）
        // 这些是模型为商品写独立推荐段落的信号；不匹配 **加粗**（那是段内子标题如"推荐理由"）
        preg_match_all('/^(?:##\s+.+|\d+[.、]\s+.+)$/m', $reply, $headingMatches, PREG_OFFSET_CAPTURE);
        $headings = $headingMatches[0];
        $genericHeadingPattern = '/(?:选择建议|总结|简单总结|下单提醒|推荐理由|商品信息|整体来看|怎么选|结论)/u';
        $productHeadingIndexes = [];
        foreach ($headings as $i => $heading) {
            if (!preg_match($genericHeadingPattern, $heading[0])) $productHeadingIndexes[] = $i;
        }

        // 需要插入的标记，记录字节偏移
        $usedHeadings = [];
        $insertions = [];
        foreach ($products as $itemId => $title) {
            if (isset($existing[$itemId])) continue;

            // 匹配策略：先全标题匹配，再退化到前 4 字符前缀
            // 已使用的标题不再重复匹配，防止多商品匹配到同一段落
            $sectionEnd = null;

            // 第一轮：全标题匹配
            foreach ($headings as $i => $heading) {
                if (isset($usedHeadings[$i])) continue;
                if (mb_strpos($heading[0], $title) !== false) {
                    $usedHeadings[$i] = true;
                    $sectionEnd = isset($headings[$i + 1]) ? $headings[$i + 1][1] : strlen($reply);
                    break;
                }
            }

            // 第二轮：退化到前 4 字符前缀（处理模型缩写/截断标题的情况）
            if ($sectionEnd === null) {
                $titleSlice = mb_substr($title, 0, 4);
                if (mb_strlen($titleSlice) >= 2) {
                    foreach ($headings as $i => $heading) {
                        if (isset($usedHeadings[$i])) continue;
                        if (mb_strpos($heading[0], $titleSlice) !== false) {
                            $usedHeadings[$i] = true;
                            $sectionEnd = isset($headings[$i + 1]) ? $headings[$i + 1][1] : strlen($reply);
                            break;
                        }
                    }
                }
            }

            // 只为正文中确实有独立推荐段落的商品补标记。
            // 搜索过但未被模型入选的商品不应在文末生成额外卡片。
            if ($sectionEnd === null) {
                // 标题被模型缩写/改写时，按工具结果顺序分配下一个未使用的商品标题段。
                // 只使用排除了“选择建议/总结”等的标题，避免把卡片补到普通小节。
                // 只有商品标题段数足以与本轮商品一一对应时才做顺序兜底，
                // 否则正文可能只精选了部分商品，不能把未推荐商品强行补进来。
                if (count($productHeadingIndexes) >= count($products)) {
                    foreach ($productHeadingIndexes as $headingIndex) {
                        if (isset($usedHeadings[$headingIndex])) continue;
                        $usedHeadings[$headingIndex] = true;
                        $sectionEnd = isset($headings[$headingIndex + 1]) ? $headings[$headingIndex + 1][1] : strlen($reply);
                        break;
                    }
                }
                if ($sectionEnd === null) continue;
            }
            $prefix = $sectionEnd > 0 && substr($reply, $sectionEnd - 1, 1) === "\n" ? '' : "\n\n";
            $suffix = $sectionEnd < strlen($reply) ? "\n\n" : '';
            $insertions[] = ['offset' => (int) $sectionEnd, 'marker' => "{$prefix}[[PRODUCT:{$itemId}]]{$suffix}"];
        }

        if (empty($insertions)) return $reply;

        // 按偏移降序插入，避免位置偏移
        usort($insertions, function ($a, $b) { return $b['offset'] <=> $a['offset']; });
        foreach ($insertions as $ins) {
            $reply = substr($reply, 0, $ins['offset']) . $ins['marker'] . substr($reply, $ins['offset']);
        }

        return $reply;
    }

    /**
     * 从历史 tool 消息中收集全部商品数据（含图片/价格），供 follow-up 引用兜底。
     */
    private function historyProductPool(array $history): array
    {
        $pool = [];
        foreach ($history as $message) {
            if (($message['role'] ?? '') !== 'tool') continue;
            $toolResult = json_decode((string) ($message['content'] ?? ''), true);
            if (!is_array($toolResult)) continue;
            foreach ($this->historyProducts((array) ($toolResult['data'] ?? [])) as $product) {
                $itemId = (string) ($product['item_id'] ?? '');
                if ($itemId !== '') {
                    $pool[$itemId] = $product;
                }
            }
        }
        return array_values($pool);
    }

    /**
     * 历史商品兜底：follow-up 回复常直接引用历史商品而不重新搜索（本轮 tool_calls 为空），
     * 此时回复中出现商品标题却无 [[PRODUCT:]] 标记、前端也就拿不到商品数据渲染卡片。
     * 仅按完整商品标题匹配本次回复；未被正文明确点名的历史商品标记会被移除。
     */
    private function ensureHistoryProductMarkers(string $reply, array $pool): array
    {
        $existing = [];
        if (preg_match_all('/\[\[PRODUCT:([^\]]+)\]\]/', $reply, $matches)) {
            foreach ($matches[1] as $id) {
                $existing[trim($id)] = true;
            }
        }
        $matchedProducts = [];
        $usedTitles = [];
        $matchedIds = [];
        foreach ($pool as $product) {
            $itemId = trim((string) ($product['item_id'] ?? ''));
            $title = trim((string) ($product['title'] ?? ''));
            if ($itemId === '' || $title === '') continue;
            if (isset($usedTitles[$title])) continue; // 同标题（重复上架）只处理一次
            $replyWithoutMarkers = preg_replace('/`?\[\[PRODUCT:[^\]]+\]\]`?/', '', $reply);
            $hit = mb_strpos($replyWithoutMarkers, $title) !== false;
            if ($hit) {
                $usedTitles[$title] = true;
                $matchedIds[$itemId] = true;
                $matchedProducts[] = $product;
                if (!isset($existing[$itemId])) {
                    $existing[$itemId] = true;
                    $reply .= "\n\n[[PRODUCT:{$itemId}]]";
                }
            }
        }
        // 模型可能从上一轮复制多个商品标记。本次正文没有完整点名的商品不应显示卡片。
        $poolIds = [];
        foreach ($pool as $product) {
            $poolIds[trim((string) ($product['item_id'] ?? ''))] = true;
        }
        $reply = preg_replace_callback('/`?\[\[PRODUCT:([^\]]+)\]\]`?/', function ($match) use ($poolIds, $matchedIds) {
            $id = trim($match[1]);
            return isset($poolIds[$id]) && !isset($matchedIds[$id]) ? '' : $match[0];
        }, $reply);
        $reply = preg_replace('/\n{3,}/', "\n\n", $reply);
        return [$reply, $matchedProducts];
    }

    /**
     * 去重：模型可能对同一商品输出多个 [[PRODUCT:]] 标记。
     * 只保留每个 item_id 第一次出现的标记，防止前端渲染重复商品卡片。
     */
    private function dedupProductMarkers(string $reply, ?int $limit = null): string
    {
        $seen = [];
        $kept = 0;
        $reply = preg_replace_callback('/`?\[\[PRODUCT:([^\]]+)\]\]`?/', function ($m) use (&$seen, &$kept, $limit) {
            $id = trim($m[1]);
            if (isset($seen[$id]) || ($limit !== null && $kept >= $limit)) {
                return '';  // 删除重复标记
            }
            $seen[$id] = true;
            $kept++;
            return $m[0];  // 保留第一次出现的标记
        }, $reply);
        // 清理删除后可能残留的多余空行
        return preg_replace('/\n{3,}/', "\n\n", $reply);
    }

    /**
     * 对比场景兜底：模型未输出 [[COMPARE_ANALYSIS]] JSON 时，从已增强的 attachedProduct
     * 或 goods_search 工具结果构造基础对比分析，保证前端 ComparisonView 有数据可渲染。
     */
    private function generateCompareAnalysisFallback(?array $attachedProduct, array $allToolCalls): ?array
    {
        // 优先用已增强的 attachedProduct（含 condition/memory/color 等规格字段）
        $products = [];
        if (is_array($attachedProduct)) {
            foreach ($attachedProduct as $ap) {
                if (is_array($ap)) $products[] = $ap;
            }
        }

        // 降级：从 goods_search 工具结果取
        if (count($products) < 2) {
            $products = [];
            foreach ($allToolCalls as $call) {
                if (($call['name'] ?? '') !== 'goods_search') continue;
                $items = (array) ($call['result']['data'] ?? []);
                foreach ($items as $item) {
                    if (is_array($item) && count($products) < 2) {
                        $products[] = $item;
                    }
                }
                if (count($products) >= 2) break;
            }
        }

        if (count($products) < 2) return null;

        $a = $products[0];
        $b = $products[1];

        $priceA = (float) ($a['daily_price'] ?? 0);
        $priceB = (float) ($b['daily_price'] ?? 0);

        // 判定胜出方（以日租金为核心指标，低价胜出）
        $winner = 'tie';
        if ($priceA > 0 && $priceB > 0) {
            if ($priceA < $priceB) $winner = 'a';
            elseif ($priceB < $priceA) $winner = 'b';
        }

        $titleA = (string) ($a['title'] ?? '商品A');
        $titleB = (string) ($b['title'] ?? '商品B');

        // 维度对比
        $dimensions = [];
        $side = function ($value): string { return in_array($value, ['a', 'b'], true) ? $value : 'tie'; };

        // 日租金
        $dimensions[] = [
            'label'  => '日租金',
            'a'      => $priceA > 0 ? "¥{$priceA}/天" : '-',
            'b'      => $priceB > 0 ? "¥{$priceB}/天" : '-',
            'winner' => ($priceA > 0 && $priceB > 0) ? $side($priceA <= $priceB ? 'a' : 'b') : 'tie',
        ];

        // 成色
        $condA = (string) ($a['condition'] ?? '');
        $condB = (string) ($b['condition'] ?? '');
        if ($condA !== '' || $condB !== '') {
            $dimensions[] = [
                'label'  => '成色',
                'a'      => $condA !== '' ? $condA : '-',
                'b'      => $condB !== '' ? $condB : '-',
                'winner' => $this->compareConditionRank($condA, $condB),
            ];
        }

        // 存储
        $memA = (string) ($a['memory'] ?? '');
        $memB = (string) ($b['memory'] ?? '');
        if ($memA !== '' || $memB !== '') {
            $dimensions[] = [
                'label'  => '存储',
                'a'      => $memA !== '' ? $memA : '-',
                'b'      => $memB !== '' ? $memB : '-',
                'winner' => 'tie',
            ];
        }

        // 颜色
        $colorA = (string) ($a['color'] ?? '');
        $colorB = (string) ($b['color'] ?? '');
        if ($colorA !== '' || $colorB !== '') {
            $dimensions[] = [
                'label'  => '颜色',
                'a'      => $colorA !== '' ? $colorA : '-',
                'b'      => $colorB !== '' ? $colorB : '-',
                'winner' => 'tie',
            ];
        }

        // 亮点摘要
        $aHighlights = [];
        if ($priceA > 0 && ($priceB == 0 || $priceA <= $priceB)) $aHighlights[] = '日租金更低';
        if ($condA !== '' && $condA !== $condB) $aHighlights[] = '成色' . $condA;
        if ($memA !== '') $aHighlights[] = $memA . '存储';

        $bHighlights = [];
        if ($priceB > 0 && ($priceA == 0 || $priceB <= $priceA)) $bHighlights[] = '日租金更低';
        if ($condB !== '' && $condB !== $condA) $bHighlights[] = '成色' . $condB;
        if ($memB !== '') $bHighlights[] = $memB . '存储';

        // 结论
        $verdict = $winner === 'a'
            ? $titleA . '日租金更低，性价比更优'
            : ($winner === 'b' ? $titleB . '日租金更低，性价比更优' : '两款商品各有优势，建议根据预算与需求选择');

        $aBestFor = $winner === 'a' ? '追求性价比的用户' : '偏好特定规格的用户';
        $bBestFor = $winner === 'b' ? '追求性价比的用户' : '偏好特定规格的用户';

        $short = function ($value, int $length): string { return mb_substr(trim((string) $value), 0, $length); };

        return [
            'winner'       => $winner,
            'verdict'      => $short($verdict, 100),
            'aBestFor'     => $short($aBestFor, 60),
            'bBestFor'     => $short($bBestFor, 60),
            'aHighlights'  => array_slice($aHighlights, 0, 3),
            'bHighlights'  => array_slice($bHighlights, 0, 3),
            'dimensions'   => array_slice($dimensions, 0, 4),
        ];
    }

    /**
     * 成色排序：全新 > X成新（数字越大越好）> 其他。
     */
    private function compareConditionRank(string $a, string $b): string
    {
        if ($a === '' || $b === '') return 'tie';
        if ($a === $b) return 'tie';
        $score = function (string $cond): int {
            if ($cond === '全新') return 100;
            if (preg_match('/(\d+)\s*成新/u', $cond, $m)) return (int) $m[1];
            if (mb_strpos($cond, '全新') !== false) return 100;
            return 0;
        };
        $sa = $score($a);
        $sb = $score($b);
        if ($sa > $sb) return 'a';
        if ($sb > $sa) return 'b';
        return 'tie';
    }

    private function indexSession(string $clientId, string $sessionId): void
    {
        $key = $this->clientSessionsKey($clientId);
        $this->redis->zadd($key, time(), $sessionId);
        $this->redis->expire($key, $this->sessionTtl);
    }

    private function clientSessionsKey(string $clientId): string
    {
        return $this->redisPrefix . 'client:' . $clientId . ':sessions';
    }

    private function sessionTitle(array $history): string
    {
        foreach ($history as $message) {
            if (($message['role'] ?? '') === 'user') {
                $title = trim((string) ($message['content'] ?? ''));
                return mb_strlen($title) > 24 ? mb_substr($title, 0, 24) . '...' : $title;
            }
        }
        return '新会话';
    }
}
