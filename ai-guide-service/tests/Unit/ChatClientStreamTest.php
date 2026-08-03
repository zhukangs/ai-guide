<?php

namespace Tests\Unit;

use App\Services\AiGuide\ModelClients\ChatClient;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class ChatClientStreamTest extends TestCase
{
    public function test_sse_parser_dispatches_lf_and_crlf_events_in_order(): void
    {
        $buffer = implode('', [
            "event: content_block_delta\n",
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"你"}}' . "\n\n",
            "event: content_block_delta\r\n",
            'data: {"type":"content_block_delta","index":0,"delta":{"type":"text_delta","text":"好"}}' . "\r\n\r\n",
        ]);
        $client = new ChatClient(new Client(), 'test-key', 'https://example.test', 'test-model');
        $method = new \ReflectionMethod($client, 'drainSseBuffer');
        $method->setAccessible(true);
        $events = [];
        $method->invokeArgs($client, [&$buffer, function (string $event, string $data) use (&$events): void {
            $events[] = [$event, $data];
        }]);

        $this->assertCount(2, $events);
        $this->assertSame('content_block_delta', $events[0][0]);
        $this->assertStringContainsString('"text":"你"', $events[0][1]);
        $this->assertStringContainsString('"text":"好"', $events[1][1]);
        $this->assertSame('', $buffer);
    }
}
