<?php

namespace App\Services\AiGuide\ModelClients;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;
use RuntimeException;

/**
 * 通义千问 DashScope 客户端
 *
 * 支持两种协议（由 $protocol 决定）：
 *   - openai:     走 compatible-mode/v1，OpenAI function-calling 协议（普通 sk- key）
 *   - anthropic: 走 coding.dashscope.aliyuncs.com/apps/anthropic，Anthropic Messages 协议（sk-sp- 订阅 key）
 *
 * 对外输入/输出始终是 OpenAI 格式：
 *   - 入参 $messages 包含 role=system|user|assistant|tool，assistant 携带 tool_calls，tool 携带 tool_call_id
 *   - 出参 {content: string, tool_calls: [{id, name, arguments: array}], finish_reason: string, raw: array}
 * 协议转换全部在本类内部完成，调用方无需感知。
 */
class ChatClient
{
    /** @var Client */
    private $http;

    private $protocol;
    private $apiKey;
    private $baseUrl;
    private $model;
    private $timeout;
    private $maxTokens;
    private $temperature;
    private $thinkingEnabled;
    private $thinkingBudget;

    public function __construct(
        Client $http,
        string $apiKey,
        string $baseUrl,
        string $model,
        float $timeout = 30.0,
        int $maxTokens = 2048,
        float $temperature = 0.7,
        string $protocol = 'openai',
        bool $thinkingEnabled = false,
        int $thinkingBudget = 1024
    ) {
        $this->http        = $http;
        $this->apiKey      = $apiKey;
        $this->baseUrl     = rtrim($baseUrl, '/');
        $this->model       = $model;
        $this->timeout    = $timeout;
        $this->maxTokens   = $maxTokens;
        $this->temperature = $temperature;
        $this->protocol    = in_array($protocol, ['openai', 'anthropic'], true) ? $protocol : 'openai';
        $this->thinkingEnabled = $thinkingEnabled;
        $this->thinkingBudget = max(256, $thinkingBudget);
    }

    /**
     * 发起一次带 tools 的 chat completion 调用
     *
     * @param array $messages   完整对话历史（OpenAI 格式，含 system / user / assistant / tool）
     * @param array $tools      OpenAI 风格 tools schema（ToolRegistry::schemas() 输出）
     * @param bool  $stream     是否使用上游原生 SSE
     * @param callable|null $onDelta 收到模型文本增量时回调
     * @param callable|null $onThinking 收到模型思考过程增量时回调
     * @return array{content: string, tool_calls: array<int, array{id: string, name: string, arguments: array}>, finish_reason: string, raw: array}
     */
    public function chatWithTools(array $messages, array $tools = [], bool $stream = false, callable $onDelta = null, callable $onThinking = null, callable $onThinkingDone = null): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('QWEN_API_KEY 未配置，请检查 .env');
        }

        if ($stream) {
            return $this->protocol === 'anthropic'
                ? $this->callAnthropicStream($messages, $tools, $onDelta, $onThinking, $onThinkingDone)
                : $this->callOpenAIStream($messages, $tools, $onDelta, $onThinking, $onThinkingDone);
        }

        return $this->protocol === 'anthropic'
            ? $this->callAnthropic($messages, $tools, false)
            : $this->callOpenAI($messages, $tools, false);
    }

    public function setThinkingEnabled(bool $enabled): void
    {
        $this->thinkingEnabled = $enabled;
    }

    public function setMaxTokens(int $maxTokens): void
    {
        $this->maxTokens = max(32, min(8192, $maxTokens));
    }

    public function setTemperature(float $temperature): void
    {
        $this->temperature = max(0.0, min(2.0, $temperature));
    }

    public function setTimeout(float $seconds): void
    {
        $this->timeout = max(2.0, min(120.0, $seconds));
    }

    public function configure(string $model, string $protocol, string $apiKey = '', string $baseUrl = ''): void
    {
        if (trim($model) !== '') $this->model = trim($model);
        if (in_array($protocol, ['openai','anthropic'], true)) $this->protocol = $protocol;
        if ($apiKey !== '') $this->apiKey = $apiKey;
        if (trim($baseUrl) !== '') $this->baseUrl = rtrim(trim($baseUrl), '/');
    }

    public function metadata(): array
    {
        return ['model' => $this->model, 'protocol' => $this->protocol, 'base_url' => $this->baseUrl, 'thinking_enabled' => $this->thinkingEnabled];
    }

    /**
     * OpenAI 兼容协议（compatible-mode/v1）
     */
    private function callOpenAI(array $messages, array $tools, bool $stream): array
    {
        $payload = [
            'model'       => $this->model,
            'messages'    => $messages,
            'temperature' => $this->temperature,
            'max_tokens'  => $this->maxTokens,
        ];
        $payload['enable_thinking'] = $this->thinkingEnabled;
        if (!empty($tools)) {
            $payload['tools']       = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $resp = $this->postJson($this->baseUrl . '/chat/completions', [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
        ], $payload);

        $message = $resp['choices'][0]['message'] ?? null;
        if (!is_array($message)) {
            $errMsg = $resp['error']['message'] ?? 'DashScope 返回结构异常';
            throw new RuntimeException('DashScope 调用失败：' . $errMsg);
        }

        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $tc) {
            $args = $tc['function']['arguments'] ?? '{}';
            $decoded = json_decode($args, true);
            $toolCalls[] = [
                'id'        => $tc['id'] ?? '',
                'name'      => $tc['function']['name'] ?? '',
                'arguments' => is_array($decoded) ? $decoded : [],
            ];
        }

        return [
            'content'       => $this->stripThinkTags((string) ($message['content'] ?? '')),
            'reasoning'     => (string) ($message['reasoning_content'] ?? ''),
            'tool_calls'    => $toolCalls,
            'finish_reason' => $resp['choices'][0]['finish_reason'] ?? '',
            'raw'           => $resp,
            'usage'         => $this->normalizeUsage($resp['usage'] ?? []),
        ];
    }

    /**
     * Anthropic Messages 协议（coding.dashscope.aliyuncs.com/apps/anthropic）
     *
     * 入口消息是 OpenAI 格式，这里转换成 Anthropic 格式：
     *   - system 消息提取到顶层 system 字段
     *   - assistant.tool_calls → content 块里追加 {type: tool_use, id, name, input}
     *   - role=tool → 转成 role=user + content 块 {type: tool_result, tool_use_id, content}
     * 响应 content 数组里抽 text / tool_use，再统一映射回 OpenAI 形态。
     */
    private function callAnthropic(array $messages, array $tools, bool $stream): array
    {
        [$system, $anthropicMessages] = $this->toAnthropicMessages($messages);

        $payload = [
            'model'       => $this->model,
            'max_tokens'  => $this->maxTokens,
            'temperature' => $this->temperature,
            'messages'    => $anthropicMessages,
        ];
        if ($this->thinkingEnabled) {
            $payload['thinking'] = [
                'type' => 'enabled',
                'budget_tokens' => min($this->thinkingBudget, max(256, $this->maxTokens - 1)),
            ];
        } else {
            // 显式关闭思考：部分模型（如 deepseek）未指定时默认开启，会占用 max_tokens 预算导致正文截断
            $payload['thinking'] = ['type' => 'disabled'];
        }
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if (!empty($tools)) {
            // 入参是 OpenAI 格式，这里转成 Anthropic 的 input_schema 形态
            $payload['tools'] = array_map(function ($t) {
                $fn = $t['function'] ?? $t;
                return [
                    'name'         => $fn['name'] ?? '',
                    'description'  => $fn['description'] ?? '',
                    'input_schema' => $fn['parameters'] ?? new \stdClass(),
                ];
            }, $tools);
            $payload['tool_choice'] = ['type' => 'auto'];
        }

        $resp = $this->postJson($this->baseUrl . '/v1/messages', [
            'x-api-key'         => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'Content-Type'       => 'application/json',
        ], $payload);

        $contentBlocks = $resp['content'] ?? null;
        if (!is_array($contentBlocks)) {
            $errMsg = $resp['error']['message'] ?? 'Anthropic 返回结构异常';
            throw new RuntimeException('DashScope(Anthropic) 调用失败：' . $errMsg);
        }

        $text     = '';
        $reasoning = '';
        $toolCalls = [];
        $thinkingBlocks = [];
        foreach ($contentBlocks as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'] ?? '';
            } elseif (($block['type'] ?? '') === 'thinking') {
                $reasoning .= (string) ($block['thinking'] ?? '');
                $thinkingBlocks[] = [
                    'type'      => 'thinking',
                    'thinking'  => (string) ($block['thinking'] ?? ''),
                    'signature' => (string) ($block['signature'] ?? ''),
                ];
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $input = $block['input'] ?? [];
                $toolCalls[] = [
                    'id'        => $block['id'] ?? '',
                    'name'      => $block['name'] ?? '',
                    'arguments' => is_array($input) ? $input : [],
                ];
            }
        }

        // DeepSeek 模型偶尔将工具调用以 DSML 标记输出为文本，需解析并剥离
        [$text, $dsmlToolCalls] = $this->extractDsmlToolCalls($text);
        foreach ($dsmlToolCalls as $tc) {
            $toolCalls[] = $tc;
        }
        // 兜底剥离 imd 标签（模型可能将推理以标签包裹在正文文本中输出）
        $text = $this->stripThinkTags($text);

        return [
            'content'         => $text,
            'reasoning'       => $reasoning,
            'thinking_blocks' => $thinkingBlocks,
            'tool_calls'      => $toolCalls,
            'finish_reason'   => $resp['stop_reason'] ?? '',
            'raw'             => $resp,
            'usage'           => $this->normalizeUsage($resp['usage'] ?? []),
        ];
    }

    /**
     * OpenAI compatible SSE. Text is forwarded immediately; function arguments
     * are accumulated until the stream completes so Tool calls stay valid JSON.
     */
    private function callOpenAIStream(array $messages, array $tools, callable $onDelta = null, callable $onThinking = null, callable $onThinkingDone = null): array
    {
        $payload = [
            'model'       => $this->model,
            'messages'    => $messages,
            'temperature' => $this->temperature,
            'max_tokens'  => $this->maxTokens,
            'stream'      => true,
        ];
        $payload['enable_thinking'] = $this->thinkingEnabled;
        if (!empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $text = '';
        $reasoning = '';
        $finishReason = '';
        $toolCalls = [];
        $usage = [];
        $reasoningActive = false; // 是否正处于 reasoning 阶段（已收到过 reasoning_content）

        // 思考标签流式过滤器：与 Anthropic 路径一致，拦截 imd 标签
        $filteredDelta = $this->createThinkFilter($onDelta, $onThinking, $onThinkingDone);

        $this->postSse($this->baseUrl . '/chat/completions', [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'Accept'        => 'text/event-stream',
        ], $payload, function (string $event, string $data) use (&$text, &$reasoning, &$finishReason, &$toolCalls, &$usage, &$reasoningActive, $filteredDelta, $onThinking, $onThinkingDone): void {
            if ($data === '[DONE]') {
                return;
            }
            $json = json_decode($data, true);
            if (!is_array($json)) {
                return;
            }
            if (isset($json['error'])) {
                throw new RuntimeException('DashScope 流式调用失败：' . ($json['error']['message'] ?? '未知错误'));
            }
            if (!empty($json['usage']) && is_array($json['usage'])) $usage = $json['usage'];

            $choice = $json['choices'][0] ?? [];
            $delta = $choice['delta'] ?? [];
            $content = $delta['content'] ?? '';
            if (is_string($content) && $content !== '') {
                // 正文 delta 到达：若此前在 reasoning，标记思考结束（仅触发一次）
                if ($reasoningActive && $onThinkingDone !== null) {
                    $reasoningActive = false;
                    $onThinkingDone();
                }
                $text .= $content;
                if ($filteredDelta !== null) {
                    $filteredDelta($content);
                }
            }
            // 思考过程增量（enable_thinking 开启时 DashScope 返回 reasoning_content）
            $reasoningContent = $delta['reasoning_content'] ?? '';
            if (is_string($reasoningContent) && $reasoningContent !== '') {
                $reasoningActive = true;
                $reasoning .= $reasoningContent;
                if ($onThinking !== null) {
                    $onThinking($reasoningContent);
                }
            }

            foreach ($delta['tool_calls'] ?? [] as $toolDelta) {
                // 工具调用 delta 到达：若此前在 reasoning（模型思考完直接调工具，无正文），标记思考结束
                if ($reasoningActive && $onThinkingDone !== null) {
                    $reasoningActive = false;
                    $onThinkingDone();
                }
                $index = (int) ($toolDelta['index'] ?? 0);
                if (!isset($toolCalls[$index])) {
                    $toolCalls[$index] = ['id' => '', 'name' => '', 'arguments_json' => ''];
                }
                if (isset($toolDelta['id'])) {
                    $toolCalls[$index]['id'] = (string) $toolDelta['id'];
                }
                $function = $toolDelta['function'] ?? [];
                $toolCalls[$index]['name'] .= (string) ($function['name'] ?? '');
                $toolCalls[$index]['arguments_json'] .= (string) ($function['arguments'] ?? '');
            }

            if (isset($choice['finish_reason']) && $choice['finish_reason'] !== null) {
                // 流结束：若仍在 reasoning（模型只思考无输出），兜底标记结束
                if ($reasoningActive && $onThinkingDone !== null) {
                    $reasoningActive = false;
                    $onThinkingDone();
                }
                $finishReason = (string) $choice['finish_reason'];
            }
        });

        ksort($toolCalls);
        // 兜底剥离 imd 标签 + DSML 标记（流式过滤器因截断可能遗留）
        $text = $this->stripThinkTags($text);
        [$text, $dsmlToolCalls] = $this->extractDsmlToolCalls($text);
        foreach ($dsmlToolCalls as $tc) {
            $toolCalls[] = [
                'id'             => $tc['id'],
                'name'           => $tc['name'],
                'arguments_json' => json_encode($tc['arguments'], JSON_UNESCAPED_UNICODE),
            ];
        }
        return [
            'content'       => $text,
            'reasoning'     => $reasoning,
            'tool_calls'    => array_values(array_map([$this, 'normalizeStreamToolCall'], $toolCalls)),
            'finish_reason' => $finishReason,
            'raw'           => [],
            'usage'         => $this->normalizeUsage($usage),
        ];
    }

    /**
     * Anthropic Messages SSE used by the configured DashScope coding endpoint.
     */
    private function callAnthropicStream(array $messages, array $tools, callable $onDelta = null, callable $onThinking = null, callable $onThinkingDone = null): array
    {
        [$system, $anthropicMessages] = $this->toAnthropicMessages($messages);
        $payload = [
            'model'       => $this->model,
            'max_tokens'  => $this->maxTokens,
            'temperature' => $this->temperature,
            'messages'    => $anthropicMessages,
            'stream'      => true,
        ];
        if ($this->thinkingEnabled) {
            $payload['thinking'] = [
                'type' => 'enabled',
                'budget_tokens' => min($this->thinkingBudget, max(256, $this->maxTokens - 1)),
            ];
        } else {
            // 显式关闭思考：部分模型（如 deepseek）未指定时默认开启，会占用 max_tokens 预算导致正文截断
            $payload['thinking'] = ['type' => 'disabled'];
        }
        if ($system !== '') {
            $payload['system'] = $system;
        }
        if (!empty($tools)) {
            $payload['tools'] = array_map(function ($tool) {
                $function = $tool['function'] ?? $tool;
                return [
                    'name'         => $function['name'] ?? '',
                    'description'  => $function['description'] ?? '',
                    'input_schema' => $function['parameters'] ?? new \stdClass(),
                ];
            }, $tools);
            $payload['tool_choice'] = ['type' => 'auto'];
        }

        $text = '';
        $reasoning = '';
        $finishReason = '';
        $toolCalls = [];
        $usage = [];
        $reasoningActive = false; // 当前 content_block 是否为 thinking
        $thinkingBlocks = []; // index => ['thinking'=>string, 'signature'=>string]

        // DSML 流式过滤器：拦截 DeepSeek 偶尔以文本输出的 DSML 工具调用标记，
        // 防止原始标记透传到前端
        $dsmlFilteredDelta = $this->createDsmlFilter($onDelta);
        // 思考标签流式过滤器：模型（如 glm-5.2）可能将推理以 imd 标签包裹在
        // text_delta 中输出，拦截并重定向到 onThinking，避免思考内容泄露到正文
        $filteredDelta = $this->createThinkFilter($dsmlFilteredDelta, $onThinking, $onThinkingDone);

        $this->postSse($this->baseUrl . '/v1/messages', [
            'x-api-key'         => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'Content-Type'      => 'application/json',
            'Accept'            => 'text/event-stream',
        ], $payload, function (string $event, string $data) use (&$text, &$reasoning, &$finishReason, &$toolCalls, &$usage, &$reasoningActive, &$thinkingBlocks, $filteredDelta, $onThinking, $onThinkingDone): void {
            $json = json_decode($data, true);
            if (!is_array($json)) {
                return;
            }
            if (($json['type'] ?? '') === 'error') {
                throw new RuntimeException('DashScope 流式调用失败：' . ($json['error']['message'] ?? '未知错误'));
            }

            $type = $json['type'] ?? $event;
            $index = (int) ($json['index'] ?? 0);
            if ($type === 'message_start' && is_array($json['message']['usage'] ?? null)) $usage = array_merge($usage, $json['message']['usage']);
            if ($type === 'content_block_start') {
                $block = $json['content_block'] ?? [];
                $blockType = $block['type'] ?? '';
                // 进入新的 content_block：若此前在 thinking，新块非 thinking 即标记思考结束
                if ($reasoningActive && $blockType !== 'thinking' && $onThinkingDone !== null) {
                    $reasoningActive = false;
                    $onThinkingDone();
                }
                $reasoningActive = $blockType === 'thinking';
                if ($blockType === 'thinking') {
                    $thinkingBlocks[$index] = [
                        'thinking'  => (string) ($block['thinking'] ?? ''),
                        'signature' => (string) ($block['signature'] ?? ''),
                    ];
                }
                if ($blockType === 'tool_use') {
                    $input = $block['input'] ?? [];
                    $toolCalls[$index] = [
                        'id'             => (string) ($block['id'] ?? ''),
                        'name'           => (string) ($block['name'] ?? ''),
                        'arguments_json' => empty($input) ? '' : json_encode($input, JSON_UNESCAPED_UNICODE),
                    ];
                }
                return;
            }

            if ($type === 'content_block_delta') {
                $delta = $json['delta'] ?? [];
                if (($delta['type'] ?? '') === 'text_delta') {
                    $chunk = (string) ($delta['text'] ?? '');
                    if ($chunk !== '') {
                        $text .= $chunk;
                        if ($filteredDelta !== null) {
                            $filteredDelta($chunk);
                        }
                    }
                } elseif (($delta['type'] ?? '') === 'thinking_delta') {
                    // 思考过程增量（thinking 开启时 Anthropic 协议返回）
                    $chunk = (string) ($delta['thinking'] ?? '');
                    if ($chunk !== '') {
                        $reasoning .= $chunk;
                        if (!isset($thinkingBlocks[$index])) {
                            $thinkingBlocks[$index] = ['thinking' => '', 'signature' => ''];
                        }
                        $thinkingBlocks[$index]['thinking'] .= $chunk;
                        if ($onThinking !== null) {
                            $onThinking($chunk);
                        }
                    }
                } elseif (($delta['type'] ?? '') === 'signature_delta') {
                    // thinking block 的签名增量（开启 thinking 时 API 要求后续轮次回传）
                    if (!isset($thinkingBlocks[$index])) {
                        $thinkingBlocks[$index] = ['thinking' => '', 'signature' => ''];
                    }
                    $thinkingBlocks[$index]['signature'] = (string) ($delta['signature'] ?? '');
                } elseif (($delta['type'] ?? '') === 'input_json_delta') {
                    if (!isset($toolCalls[$index])) {
                        $toolCalls[$index] = ['id' => '', 'name' => '', 'arguments_json' => ''];
                    }
                    $toolCalls[$index]['arguments_json'] .= (string) ($delta['partial_json'] ?? '');
                }
                return;
            }

            if ($type === 'message_delta') {
                // 流结束：若仍在 thinking（模型只思考无后续块），兜底标记结束
                if ($reasoningActive && $onThinkingDone !== null) {
                    $reasoningActive = false;
                    $onThinkingDone();
                }
                $finishReason = (string) ($json['delta']['stop_reason'] ?? $finishReason);
                if (is_array($json['usage'] ?? null)) $usage = array_merge($usage, $json['usage']);
            }
        });

        ksort($toolCalls);
        ksort($thinkingBlocks);
        $thinkingBlocksOut = [];
        foreach ($thinkingBlocks as $tb) {
            if ($tb['signature'] !== '' || $tb['thinking'] !== '') {
                $thinkingBlocksOut[] = [
                    'type'      => 'thinking',
                    'thinking'  => $tb['thinking'],
                    'signature' => $tb['signature'],
                ];
            }
        }
        // 流式过滤器可能残留缓冲中的 DSML 片段，最终再对完整文本做一次提取
        [$text, $dsmlToolCalls] = $this->extractDsmlToolCalls($text);
        // 兜底剥离 imd 标签（流式过滤器因 max_tokens 截断可能遗留未闭合标签）
        $text = $this->stripThinkTags($text);
        foreach ($dsmlToolCalls as $i => $tc) {
            $toolCalls[] = [
                'id'             => $tc['id'],
                'name'           => $tc['name'],
                'arguments_json' => json_encode($tc['arguments'], JSON_UNESCAPED_UNICODE),
            ];
        }
        return [
            'content'         => $text,
            'reasoning'       => $reasoning,
            'thinking_blocks' => $thinkingBlocksOut,
            'tool_calls'      => array_values(array_map([$this, 'normalizeStreamToolCall'], $toolCalls)),
            'finish_reason'   => $finishReason,
            'raw'             => [],
            'usage'           => $this->normalizeUsage($usage),
        ];
    }

    private function normalizeUsage(array $usage): array
    {
        if (empty($usage)) return [];
        $input = (int) ($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? 0);
        $output = (int) ($usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0);
        $cacheRead = (int) ($usage['cache_read_input_tokens'] ?? $usage['cached_tokens'] ?? ($usage['prompt_tokens_details']['cached_tokens'] ?? 0));
        $cacheCreation = (int) ($usage['cache_creation_input_tokens'] ?? 0);
        return ['input_tokens'=>$input,'output_tokens'=>$output,'cache_read_tokens'=>$cacheRead,'cache_creation_tokens'=>$cacheCreation,'total_tokens'=>(int)($usage['total_tokens'] ?? ($input+$output+$cacheCreation))];
    }

    private function normalizeStreamToolCall(array $toolCall): array
    {
        $arguments = json_decode($toolCall['arguments_json'] ?? '', true);
        return [
            'id'        => (string) ($toolCall['id'] ?? ''),
            'name'      => (string) ($toolCall['name'] ?? ''),
            'arguments' => is_array($arguments) ? $arguments : [],
        ];
    }

    /**
     * 把 OpenAI 格式 messages 转成 Anthropic 格式
     * 返回 [system_text, anthropic_messages]
     */
    private function toAnthropicMessages(array $messages): array
    {
        $system      = '';
        $result      = [];

        foreach ($messages as $msg) {
            $role = $msg['role'] ?? '';
            if ($role === 'system') {
                $system .= ($system === '' ? '' : "\n\n") . (string) ($msg['content'] ?? '');
                continue;
            }

            if ($role === 'user') {
                $result[] = [
                    'role'    => 'user',
                    'content' => $this->stringToAnthropicContent($msg['content'] ?? ''),
                ];
                continue;
            }

            if ($role === 'assistant') {
                $blocks = [];
                // thinking 开启时，API 要求后续轮次原样回传 thinking block（含 signature）
                foreach ($msg['thinking_blocks'] ?? [] as $tb) {
                    if (!empty($tb['signature']) || !empty($tb['thinking'])) {
                        $blocks[] = [
                            'type'      => 'thinking',
                            'thinking'  => (string) ($tb['thinking'] ?? ''),
                            'signature' => (string) ($tb['signature'] ?? ''),
                        ];
                    }
                }
                $text = trim((string) ($msg['content'] ?? ''));
                if ($text !== '') {
                    $blocks[] = ['type' => 'text', 'text' => $text];
                }
                foreach ($msg['tool_calls'] ?? [] as $tc) {
                    $fn = $tc['function'] ?? $tc;
                    $argsStr = $fn['arguments'] ?? '{}';
                    $argsArray = is_string($argsStr) ? json_decode($argsStr, true) : $argsStr;
                    $blocks[] = [
                        'type'  => 'tool_use',
                        'id'    => $tc['id'] ?? '',
                        'name'  => $fn['name'] ?? '',
                        'input' => is_array($argsArray) ? $argsArray : new \stdClass(),
                    ];
                }
                if (empty($blocks)) {
                    $blocks[] = ['type' => 'text', 'text' => ''];
                }
                $result[] = ['role' => 'assistant', 'content' => $blocks];
                continue;
            }

            if ($role === 'tool') {
                // OpenAI 的 role=tool 转成 Anthropic 的 role=user + tool_result block
                $result[] = [
                    'role'    => 'user',
                    'content' => [[
                        'type'          => 'tool_result',
                        'tool_use_id'   => $msg['tool_call_id'] ?? '',
                        'content'       => (string) ($msg['content'] ?? ''),
                    ]],
                ];
                continue;
            }
        }

        // Anthropic 要求 user/assistant 严格交替，相邻同角色的合并
        $result = $this->mergeConsecutiveRoles($result);

        return [$system, $result];
    }

    /**
     * 合并相邻同 role 的消息（Anthropic 要求 user/assistant 严格交替）
     */
    private function mergeConsecutiveRoles(array $messages): array
    {
        if (empty($messages)) {
            return $messages;
        }
        $merged = [];
        foreach ($messages as $msg) {
            $lastIdx = array_key_last($merged);
            if ($lastIdx !== null && $merged[$lastIdx]['role'] === $msg['role']) {
                $merged[$lastIdx]['content'] = array_merge(
                    $this->contentToArray($merged[$lastIdx]['content']),
                    $this->contentToArray($msg['content'])
                );
            } else {
                $merged[] = $msg;
            }
        }
        return $merged;
    }

    private function contentToArray($content): array
    {
        if (is_array($content)) {
            return $content;
        }
        return $content === '' ? [] : [['type' => 'text', 'text' => (string) $content]];
    }

    private function stringToAnthropicContent($content): array
    {
        if (is_array($content)) {
            return $content;
        }
        return [['type' => 'text', 'text' => (string) $content]];
    }

    /**
     * @param array<string,string> $headers
     */
    private function postSse(string $url, array $headers, array $payload, callable $onEvent): void
    {
        $buffer = '';
        $options = [
            'headers' => $headers,
            'json'    => $payload,
            'stream'  => true,
            'timeout' => $this->timeout,
        ];

        try {
            // The default cURL handler can buffer the whole response before the
            // PSR-7 body is exposed. StreamHandler keeps the HTTP response open so
            // fgets() below receives each SSE line as the upstream sends it.
            $streamingHttp = new Client([
                'handler' => new StreamHandler(),
                'connect_timeout' => min(5.0, $this->timeout),
                'http_errors' => true,
            ]);
            $response = $streamingHttp->post($url, $options);

            // StreamHandler 不会因 4xx/5xx 抛异常（http_errors 中间件对自定义 handler 生效不完整），
            // 需要手动检查状态码。非 SSE 的 JSON 错误响应若直接进入 SSE 解析会静默丢失，
            // 导致上层收到空 content 触发"反复调用工具仍未得出结论"兜底回复。
            $statusCode = $response->getStatusCode();
            if ($statusCode >= 400) {
                $errorBody = (string) $response->getBody();
                $errorData = json_decode($errorBody, true);
                $errorMsg = is_array($errorData) ? ($errorData['error']['message'] ?? $errorBody) : $errorBody;
                throw new RuntimeException('模型服务返回错误 (HTTP ' . $statusCode . ')：' . $errorMsg);
            }

            $body = $response->getBody();
            $stream = $body->detach();
            if (!is_resource($stream)) {
                throw new RuntimeException('DashScope 流式响应不可读取');
            }

            // SSE is line-oriented. Reading a large fixed-size block here can wait
            // until the buffer is full (or the upstream closes), which makes all
            // model deltas appear at once in the H5 client. fgets() returns as soon
            // as a complete SSE line arrives, so every event can be forwarded now.
            while (($line = fgets($stream)) !== false) {
                $buffer .= str_replace("\r\n", "\n", $line);
                $this->drainSseBuffer($buffer, $onEvent);
            }
            $this->drainSseBuffer($buffer, $onEvent, true);
        } catch (GuzzleException $e) {
            throw new RuntimeException('DashScope 流式请求失败：' . $e->getMessage(), 0, $e);
        }
    }

    private function drainSseBuffer(string &$buffer, callable $onEvent, bool $flush = false): void
    {
        $buffer = str_replace("\r\n", "\n", $buffer);
        while (($boundary = strpos($buffer, "\n\n")) !== false) {
            $block = substr($buffer, 0, $boundary);
            $buffer = substr($buffer, $boundary + 2);
            $this->dispatchSseBlock($block, $onEvent);
        }
        if ($flush && trim($buffer) !== '') {
            $this->dispatchSseBlock($buffer, $onEvent);
            $buffer = '';
        }
    }

    private function dispatchSseBlock(string $block, callable $onEvent): void
    {
        $event = 'message';
        $data = [];
        foreach (explode("\n", $block) as $line) {
            if (strpos($line, 'event:') === 0) {
                $event = trim(substr($line, 6));
            } elseif (strpos($line, 'data:') === 0) {
                $data[] = ltrim(substr($line, 5));
            }
        }
        if (!empty($data)) {
            $onEvent($event, implode("\n", $data));
        }
    }

    /**
     * @param array<string,string> $headers
     */
    private function postJson(string $url, array $headers, array $payload): array
    {
        try {
            $resp = $this->http->post($url, [
                'headers' => $headers,
                'json'    => $payload,
                'timeout' => $this->timeout,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('DashScope 请求失败：' . $e->getMessage(), 0, $e);
        }

        $body = json_decode((string) $resp->getBody(), true);
        return is_array($body) ? $body : [];
    }

    /**
     * DeepSeek 模型偶尔将工具调用以原生 DSML 标记输出为文本（而非标准 tool_use 块），
     * 形如 <｜｜DSML｜｜tool_calls>...</｜｜DSML｜｜tool_calls>。
     * 此方法从文本中剥离 DSML 块，并解析其中的工具调用。
     *
     * @return array{0:string,1:array<int,array{id:string,name:string,arguments:array}>}
     *         [清洗后文本, DSML解析出的工具调用数组]
     */
    private function extractDsmlToolCalls(string $text): array
    {
        // DSML 使用全角竖线 ｜（U+FF5C），正常中文几乎不出现
        if (mb_strpos($text, '｜｜DSML') === false) {
            return [$text, []];
        }

        $toolCalls = [];
        // 匹配 <｜｜DSML｜｜invoke name="tool_name">...</｜｜DSML｜｜invoke>
        $invokePattern = '/<｜｜DSML｜｜invoke\s+name="([^"]+)">(.*?)<\/｜｜DSML｜｜invoke>/us';
        if (preg_match_all($invokePattern, $text, $invokes, PREG_SET_ORDER)) {
            foreach ($invokes as $i => $invoke) {
                $toolName = trim($invoke[1]);
                $paramsXml = $invoke[2];
                $args = [];
                // 匹配 <｜｜DSML｜｜parameter name="key" string="true|false">value</｜｜DSML｜｜parameter>
                $paramPattern = '/<｜｜DSML｜｜parameter\s+name="([^"]+)"\s+string="(true|false)">(.*?)<\/｜｜DSML｜｜parameter>/us';
                if (preg_match_all($paramPattern, $paramsXml, $params, PREG_SET_ORDER)) {
                    foreach ($params as $pm) {
                        $paramName = trim($pm[1]);
                        $isString  = $pm[2] === 'true';
                        $rawValue  = trim($pm[3]);
                        if ($isString) {
                            $args[$paramName] = $rawValue;
                        } elseif (is_numeric($rawValue)) {
                            $args[$paramName] = strpos($rawValue, '.') !== false
                                ? (float) $rawValue
                                : (int) $rawValue;
                        } else {
                            $args[$paramName] = $rawValue;
                        }
                    }
                }
                $toolCalls[] = [
                    'id'        => 'dsml_' . $i,
                    'name'      => $toolName,
                    'arguments' => $args,
                ];
            }
        }

        // 从文本中移除所有 DSML 内容
        // 先移除完整的 <｜｜DSML｜｜tool_calls>...</｜｜DSML｜｜tool_calls> 块
        $clean = preg_replace('/<｜｜DSML｜｜tool_calls>.*?<\/｜｜DSML｜｜tool_calls>/us', '', $text);
        // 移除未包裹在 tool_calls 中的完整 invoke 块（截断/无外层包裹的情况）
        $clean = preg_replace('/<｜｜DSML｜｜invoke\s+name="[^"]+">.*?<\/｜｜DSML｜｜invoke>/us', '', $clean);
        // 移除残留的 parameter 块内容（invoke 未闭合时 parameter 值仍会残留）
        $clean = preg_replace('/<｜｜DSML｜｜parameter\s+name="[^"]+"\s+string="(true|false)">.*?(<\/｜｜DSML｜｜parameter>|$)/us', '', $clean);
        // 移除残留的 DSML 标签（未闭合或截断的情况）
        $clean = preg_replace('/<\/?｜｜DSML｜｜[^>]*>/u', '', $clean);
        $clean = trim((string) $clean);

        return [$clean, $toolCalls];
    }

    /**
     * 创建 DSML 感知的流式过滤器：拦截可能包含 DSML 标记的文本块，
     * 仅将确认非 DSML 的部分透传给前端，避免用户看到原始 DSML 标记。
     */
    private function createDsmlFilter(?callable $onDelta): ?callable
    {
        if ($onDelta === null) {
            return null;
        }

        $buffer = '';
        $inDsml = false;
        $startMarker = '<｜'; // 4 字节：0x3C + ｜(U+FF5C 的 3 字节 UTF-8)
        $startMarkerLen = strlen($startMarker);
        $endTag = '</｜｜DSML｜｜tool_calls>';
        $invokeEndTag = '</｜｜DSML｜｜invoke>';

        $filter = function (string $chunk) use ($onDelta, &$buffer, &$inDsml, $startMarker, $startMarkerLen, $endTag, $invokeEndTag, &$filter): void {
            if ($inDsml) {
                $buffer .= $chunk;
                // 优先匹配完整的 tool_calls 闭合标记
                $endPos = strpos($buffer, $endTag);
                if ($endPos !== false) {
                    $after = substr($buffer, $endPos + strlen($endTag));
                    $buffer = '';
                    $inDsml = false;
                    if ($after !== '' && $after !== false) {
                        $filter($after);
                    }
                    return;
                }
                // 处理无 tool_calls 外层包裹的情况：匹配 invoke 闭合标记
                $invokeEndPos = strpos($buffer, $invokeEndTag);
                if ($invokeEndPos !== false) {
                    $after = substr($buffer, $invokeEndPos + strlen($invokeEndTag));
                    $afterTrimmed = ltrim($after);
                    if ($afterTrimmed === '') {
                        // 后续内容还未到达（或只有空白），清空缓冲区并保持 DSML 模式
                        $buffer = '';
                        return;
                    }
                    // 如果后续还有 < 开头（新 invoke 或 tool_calls 闭合），继续缓冲
                    if ($afterTrimmed[0] === '<') {
                        $posLt = strpos($after, '<');
                        $buffer = substr($after, $posLt);
                        return;
                    }
                    // 后续不再是 DSML，退出
                    $buffer = '';
                    $inDsml = false;
                    $filter($after);
                }
                return;
            }

            $buffer .= $chunk;

            // 查找完整的 DSML 起始标记 <｜
            $start = strpos($buffer, $startMarker);
            if ($start !== false) {
                if ($start > 0) {
                    $onDelta(substr($buffer, 0, $start));
                }
                $buffer = substr($buffer, $start);
                $inDsml = true;
                // 检查 DSML 块是否在同一缓冲区内已结束
                $endPos = strpos($buffer, $endTag);
                if ($endPos !== false) {
                    $after = substr($buffer, $endPos + strlen($endTag));
                    $buffer = '';
                    $inDsml = false;
                    if ($after !== '' && $after !== false) {
                        $filter($after);
                    }
                }
                return;
            }

            // 未发现完整 <｜ 标记。检查 buffer 末尾是否是 <｜ 的前缀
            // （<｜ 是 4 字节，可能被 chunk 切割，需保留不完整前缀等下一块）
            $bufLen = strlen($buffer);
            $keepLen = 0;
            for ($i = 1; $i <= min($startMarkerLen - 1, $bufLen); $i++) {
                if (substr($buffer, -$i) === substr($startMarker, 0, $i)) {
                    $keepLen = $i;
                }
            }
            if ($keepLen > 0) {
                // 末尾是 <｜ 的不完整前缀，暂存
                if ($bufLen > $keepLen) {
                    $onDelta(substr($buffer, 0, $bufLen - $keepLen));
                }
                $buffer = substr($buffer, -$keepLen);
            } else {
                // 安全透传
                $onDelta($buffer);
                $buffer = '';
            }
        };

        return $filter;
    }

    /**
     * 思考标签流式过滤器：模型（如 glm-5.2）可能将推理内容以 <think>...</think>
     * 标签包裹在普通 text_delta 中输出。本过滤器拦截这些标签：
     *   - 标签内的内容重定向到 $onThinking（而非 $onDelta），并触发 $onThinkingDone
     *   - 标签外的正常文本透传给 $next（通常是 DSML 过滤器 → $onDelta）
     *   - 处理跨 chunk 的标签前缀碎片，与 createDsmlFilter 的策略一致
     */
    private function createThinkFilter(?callable $next, ?callable $onThinking, ?callable $onThinkingDone): ?callable
    {
        if ($next === null) {
            return null;
        }

        $buffer = '';
        $inThink = false;
        $thinkDoneFired = false;
        $startTag = '<think>';
        $endTag = '</think>';
        $startTagLen = strlen($startTag); // 7
        $endTagLen = strlen($endTag);     // 8

        $filter = function (string $chunk) use ($next, $onThinking, $onThinkingDone, &$buffer, &$inThink, &$thinkDoneFired, $startTag, $endTag, $startTagLen, $endTagLen, &$filter): void {
            if ($inThink) {
                $buffer .= $chunk;
                $endPos = stripos($buffer, $endTag);
                if ($endPos !== false) {
                    $thinkContent = substr($buffer, 0, $endPos);
                    if ($thinkContent !== '' && $onThinking !== null) {
                        $onThinking($thinkContent);
                    }
                    if (!$thinkDoneFired && $onThinkingDone !== null) {
                        $thinkDoneFired = true;
                        $onThinkingDone();
                    }
                    $after = substr($buffer, $endPos + $endTagLen);
                    $buffer = '';
                    $inThink = false;
                    if ($after !== '' && $after !== false) {
                        $filter($after);
                    }
                    return;
                }
                // 未找到闭合标签：将安全部分传给 onThinking，保留可能是标签前缀的尾部
                $bufLen = strlen($buffer);
                $keepLen = 0;
                for ($i = 1; $i <= min($endTagLen - 1, $bufLen); $i++) {
                    if (strtolower(substr($buffer, -$i)) === substr($endTag, 0, $i)) {
                        $keepLen = $i;
                    }
                }
                if ($keepLen > 0) {
                    $passLen = $bufLen - $keepLen;
                    if ($passLen > 0 && $onThinking !== null) {
                        $onThinking(substr($buffer, 0, $passLen));
                    }
                    $buffer = substr($buffer, -$keepLen);
                } else {
                    if ($buffer !== '' && $onThinking !== null) {
                        $onThinking($buffer);
                    }
                    $buffer = '';
                }
                return;
            }

            // 非思考模式
            $buffer .= $chunk;
            $start = stripos($buffer, $startTag);
            if ($start !== false) {
                if ($start > 0) {
                    $next(substr($buffer, 0, $start));
                }
                $buffer = substr($buffer, $start + $startTagLen);
                $inThink = true;
                $thinkDoneFired = false;
                $endPos = stripos($buffer, $endTag);
                if ($endPos !== false) {
                    $thinkContent = substr($buffer, 0, $endPos);
                    if ($thinkContent !== '' && $onThinking !== null) {
                        $onThinking($thinkContent);
                    }
                    if (!$thinkDoneFired && $onThinkingDone !== null) {
                        $thinkDoneFired = true;
                        $onThinkingDone();
                    }
                    $after = substr($buffer, $endPos + $endTagLen);
                    $buffer = '';
                    $inThink = false;
                    if ($after !== '' && $after !== false) {
                        $filter($after);
                    }
                }
                return;
            }

            // 未找到开标签：检查尾部是否为 <think> 的前缀碎片
            $bufLen = strlen($buffer);
            $keepLen = 0;
            for ($i = 1; $i <= min($startTagLen - 1, $bufLen); $i++) {
                if (strtolower(substr($buffer, -$i)) === substr($startTag, 0, $i)) {
                    $keepLen = $i;
                }
            }
            if ($keepLen > 0) {
                if ($bufLen > $keepLen) {
                    $next(substr($buffer, 0, $bufLen - $keepLen));
                }
                $buffer = substr($buffer, -$keepLen);
            } else {
                $next($buffer);
                $buffer = '';
            }
        };

        return $filter;
    }

    /**
     * 从最终文本中剥离 <think>...</think> 标签及内容。
     * 流式过滤器可能因 max_tokens 截断而未能闭合标签，这里做最终兜底。
     */
    private function stripThinkTags(string $text): string
    {
        // 移除完整的 <think>...</think> 块
        $text = preg_replace('/<think>.*?<\/think>/uis', '', $text);
        // 移除未闭合的 <think> 及其后的所有内容（被 max_tokens 截断的情况）
        $text = preg_replace('/<think>.*$/uis', '', $text);
        // 移除孤立的 </think>（模型格式不规范时可能出现）
        $text = preg_replace('/<\/think>/ui', '', $text);
        return trim($text);
    }
}
