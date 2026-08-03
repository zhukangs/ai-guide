<?php

namespace App\Services\AiGuide;

use Illuminate\Support\Facades\DB;

class ChatMetricService
{
    public function record(array $data): void
    {
        try {
            DB::table('ai_guide_chat_metrics')->insert([
                'session_id' => (string) $data['session_id'],
                'client_id' => $data['client_id'] ?: null,
                'mode' => (string) $data['mode'],
                'success' => !empty($data['success']),
                'first_token_ms' => $data['first_token_ms'] ?? null,
                'duration_ms' => max(0, (int) $data['duration_ms']),
                'tool_call_count' => max(0, (int) ($data['tool_call_count'] ?? 0)),
                'tool_success_count' => max(0, (int) ($data['tool_success_count'] ?? 0)),
                'turns' => max(0, (int) ($data['turns'] ?? 0)),
                'input_length' => mb_strlen((string) ($data['input'] ?? '')),
                'output_length' => mb_strlen((string) ($data['output'] ?? '')),
                'error_message' => isset($data['error_message']) ? mb_substr((string) $data['error_message'], 0, 1000) : null,
                'created_at' => $data['created_at'] ?? now(),
            ]);
        } catch (\Throwable $e) {
            // Metrics must never break the user-facing chat flow.
        }
    }
}
