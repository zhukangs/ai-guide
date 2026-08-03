<?php

namespace App\Services\AiGuide\Tools;

class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private $tools = [];

    public function register(ToolInterface $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    /**
     * 输出给 LLM 的 tools schema 列表(OpenAI function-calling 格式)
     */
    public function schemas(): array
    {
        return $this->schemasFor('openai');
    }

    /**
     * 按协议输出 tools schema
     *
     * openai:     [{type: function, function: {name, description, parameters}}]
     * anthropic:  [{name, description, input_schema}]
     */
    public function schemasFor(string $protocol): array
    {
        return array_values(array_map(function (ToolInterface $tool) use ($protocol) {
            if ($protocol === 'anthropic') {
                return [
                    'name'         => $tool->name(),
                    'description'  => $tool->description(),
                    'input_schema' => $tool->parameters(),
                ];
            }
            return [
                'type'     => 'function',
                'function' => [
                    'name'        => $tool->name(),
                    'description' => $tool->description(),
                    'parameters'  => $tool->parameters(),
                ],
            ];
        }, $this->tools));
    }

    /**
     * 调用工具，工具不存在或抛异常时返回结构化错误，让 LLM 知道失败原因
     */
    public function invoke(string $name, array $args): array
    {
        if (!isset($this->tools[$name])) {
            return [
                'success' => false,
                'data'    => [],
                'message' => "工具 '{$name}' 不存在",
            ];
        }

        try {
            return $this->tools[$name]->invoke($args);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'data'    => [],
                'message' => '工具执行失败：' . $e->getMessage(),
            ];
        }
    }
}
