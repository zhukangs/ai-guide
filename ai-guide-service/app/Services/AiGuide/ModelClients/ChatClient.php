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
        $this->maxTokens = max(32, min(2048, $maxTokens));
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
            'content'       => $message['content'] ?? '',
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
            'model'      => $this->model,
            'max_tokens' => $this->maxTokens,
            'messages'   => $anthropicMessages,
        ];
        if ($this->thinkingEnabled) {
            $payload['thinking'] = [
                'type' => 'enabled',
                'budget_tokens' => min($this->thinkingBudget, max(256, $this->maxTokens - 1)),
            ];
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
        foreach ($contentBlocks as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'] ?? '';
            } elseif (($block['type'] ?? '') === 'thinking') {
                $reasoning .= (string) ($block['thinking'] ?? '');
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $input = $block['input'] ?? [];
                $toolCalls[] = [
                    'id'        => $block['id'] ?? '',
                    'name'      => $block['name'] ?? '',
                    'arguments' => is_array($input) ? $input : [],
                ];
            }
        }

        return [
            'content'       => $text,
            'reasoning'     => $reasoning,
            'tool_calls'    => $toolCalls,
            'finish_reason' => $resp['stop_reason'] ?? '',
            'raw'           => $resp,
            'usage'         => $this->normalizeUsage($resp['usage'] ?? []),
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

        $this->postSse($this->baseUrl . '/chat/completions', [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'Accept'        => 'text/event-stream',
        ], $payload, function (string $event, string $data) use (&$text, &$reasoning, &$finishReason, &$toolCalls, &$usage, &$reasoningActive, $onDelta, $onThinking, $onThinkingDone): void {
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
                if ($onDelta !== null) {
                    $onDelta($content);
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
            'model'      => $this->model,
            'max_tokens' => $this->maxTokens,
            'messages'   => $anthropicMessages,
            'stream'     => true,
        ];
        if ($this->thinkingEnabled) {
            $payload['thinking'] = [
                'type' => 'enabled',
                'budget_tokens' => min($this->thinkingBudget, max(256, $this->maxTokens - 1)),
            ];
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

        $this->postSse($this->baseUrl . '/v1/messages', [
            'x-api-key'         => $this->apiKey,
            'anthropic-version' => '2023-06-01',
            'Content-Type'      => 'application/json',
            'Accept'            => 'text/event-stream',
        ], $payload, function (string $event, string $data) use (&$text, &$reasoning, &$finishReason, &$toolCalls, &$usage, &$reasoningActive, $onDelta, $onThinking, $onThinkingDone): void {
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
                        if ($onDelta !== null) {
                            $onDelta($chunk);
                        }
                    }
                } elseif (($delta['type'] ?? '') === 'thinking_delta') {
                    // 思考过程增量（thinking 开启时 Anthropic 协议返回）
                    $chunk = (string) ($delta['thinking'] ?? '');
                    if ($chunk !== '') {
                        $reasoning .= $chunk;
                        if ($onThinking !== null) {
                            $onThinking($chunk);
                        }
                    }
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
        return [
            'content'       => $text,
            'reasoning'     => $reasoning,
            'tool_calls'    => array_values(array_map([$this, 'normalizeStreamToolCall'], $toolCalls)),
            'finish_reason' => $finishReason,
            'raw'           => [],
            'usage'         => $this->normalizeUsage($usage),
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
}
