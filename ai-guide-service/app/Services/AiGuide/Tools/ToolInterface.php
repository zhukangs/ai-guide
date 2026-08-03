<?php

namespace App\Services\AiGuide\Tools;

interface ToolInterface
{
    /**
     * 工具唯一标识，供 LLM function calling 使用
     */
    public function name(): string;

    /**
     * 给 LLM 看的功能描述，决定 LLM 何时选择此工具
     */
    public function description(): string;

    /**
     * 入参 JSON Schema
     * @see https://platform.openai.com/docs/guides/function-calling
     */
    public function parameters(): array;

    /**
     * 实际执行工具，返回 LLM 可读的结构化结果
     *
     * @param array $args LLM 给出的入参（已从 JSON 解析）
     * @return array{success: bool, data: array, message: string}
     */
    public function invoke(array $args): array;
}
