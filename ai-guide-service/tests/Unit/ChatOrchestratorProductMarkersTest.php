<?php

namespace Tests\Unit;

use App\Services\AiGuide\ChatOrchestrator;
use PHPUnit\Framework\TestCase;

class ChatOrchestratorProductMarkersTest extends TestCase
{
    public function test_it_does_not_append_cards_for_search_results_missing_from_reply(): void
    {
        $reply = "## 相机 A\n\n适合短期旅行。\n\n[[PRODUCT:1]]";
        $calls = [$this->goodsSearchCall([
            ['item_id' => '1', 'title' => '相机 A'],
            ['item_id' => '2', 'title' => '相机 B'],
            ['item_id' => '3', 'title' => '相机 C'],
        ])];

        $patched = $this->invokeEnsureProductMarkers($reply, $calls, '商品推荐');

        $this->assertSame($reply, $patched);
        $this->assertStringNotContainsString('[[PRODUCT:2]]', $patched);
        $this->assertStringNotContainsString('[[PRODUCT:3]]', $patched);
    }

    public function test_it_adds_a_missing_marker_only_to_a_matching_product_section(): void
    {
        $reply = "## 相机 A\n\n适合短期旅行。\n\n## 选择建议\n\n优先考虑重量。";
        $calls = [$this->goodsSearchCall([
            ['item_id' => '1', 'title' => '相机 A'],
            ['item_id' => '2', 'title' => '相机 B'],
        ])];

        $patched = $this->invokeEnsureProductMarkers($reply, $calls, '商品推荐');

        $this->assertStringContainsString("适合短期旅行。\n\n[[PRODUCT:1]]\n\n## 选择建议", $patched);
        $this->assertStringNotContainsString('[[PRODUCT:2]]', $patched);
    }

    public function test_recommendation_keeps_at_most_three_distinct_markers(): void
    {
        $reply = '[[PRODUCT:1]] [[PRODUCT:2]] [[PRODUCT:3]] [[PRODUCT:4]]';

        $patched = $this->invokeEnsureProductMarkers($reply, [], '商品推荐');

        $this->assertSame(3, preg_match_all('/\[\[PRODUCT:/', $patched));
        $this->assertStringNotContainsString('[[PRODUCT:4]]', $patched);
    }

    public function test_generic_chat_also_keeps_at_most_three_distinct_markers(): void
    {
        $reply = '[[PRODUCT:1]] [[PRODUCT:2]] [[PRODUCT:3]] [[PRODUCT:4]] [[PRODUCT:5]] [[PRODUCT:6]]';

        $patched = $this->invokeEnsureProductMarkers($reply, [], null);

        $this->assertSame(3, preg_match_all('/\[\[PRODUCT:/', $patched));
        $this->assertStringNotContainsString('[[PRODUCT:4]]', $patched);
        $this->assertStringNotContainsString('[[PRODUCT:6]]', $patched);
    }

    public function test_it_recovers_missing_cards_when_product_headings_are_rewritten(): void
    {
        $reply = "## 学习平板首选\n\n适合看网课。\n\n## 居家办公优选\n\n兼顾办公。\n\n## 选择建议\n\n按预算选择。";
        $calls = [$this->goodsSearchCall([
            ['item_id' => '1', 'title' => '平板电脑 A'],
            ['item_id' => '2', 'title' => '轻薄本 B'],
        ])];

        $patched = $this->invokeEnsureProductMarkers($reply, $calls, null);

        $this->assertSame(2, preg_match_all('/\[\[PRODUCT:/', $patched));
        $this->assertStringContainsString('[[PRODUCT:1]]', $patched);
        $this->assertStringContainsString('[[PRODUCT:2]]', $patched);
        $this->assertStringNotContainsString("按预算选择。\n\n[[PRODUCT:", $patched);
    }

    public function test_invalid_product_markers_do_not_consume_the_three_card_limit(): void
    {
        $reply = "## 手机 A\n[[PRODUCT:fake]]\n## 手机 B\n[[PRODUCT:2]]\n## 手机 C\n[[PRODUCT:3]]";
        $calls = [$this->goodsSearchCall([
            ['item_id' => '1', 'title' => '手机 A'],
            ['item_id' => '2', 'title' => '手机 B'],
            ['item_id' => '3', 'title' => '手机 C'],
        ])];

        $patched = $this->invokeEnsureProductMarkers($reply, $calls, null);

        $this->assertStringNotContainsString('[[PRODUCT:fake]]', $patched);
        $this->assertSame(3, preg_match_all('/\[\[PRODUCT:/', $patched));
        $this->assertStringContainsString('[[PRODUCT:1]]', $patched);
    }

    public function test_follow_up_removes_history_markers_for_products_not_named_in_the_reply(): void
    {
        $reply = "更看重性价比的话，建议选择手机 A。\n\n[[PRODUCT:1]]\n[[PRODUCT:2]]\n[[PRODUCT:3]]";
        $pool = [
            ['item_id' => '1', 'title' => '手机 A'],
            ['item_id' => '2', 'title' => '手机 B'],
            ['item_id' => '3', 'title' => '手机 C'],
        ];

        [$patched, $matched] = $this->invokeEnsureHistoryProductMarkers($reply, $pool);

        $this->assertStringContainsString('[[PRODUCT:1]]', $patched);
        $this->assertStringNotContainsString('[[PRODUCT:2]]', $patched);
        $this->assertStringNotContainsString('[[PRODUCT:3]]', $patched);
        $this->assertSame(['1'], array_column($matched, 'item_id'));
    }

    public function test_follow_up_does_not_match_a_product_by_title_prefix_only(): void
    {
        $reply = '如果更看重性价比，可以优先考虑华为手机。';
        $pool = [['item_id' => '2', 'title' => '华为手机 Mate X7 非全新']];

        [$patched, $matched] = $this->invokeEnsureHistoryProductMarkers($reply, $pool);

        $this->assertSame($reply, $patched);
        $this->assertSame([], $matched);
    }

    private function goodsSearchCall(array $items): array
    {
        return ['name' => 'goods_search', 'result' => ['data' => $items]];
    }

    private function invokeEnsureProductMarkers(string $reply, array $calls, ?string $promptName): string
    {
        $orchestrator = (new \ReflectionClass(ChatOrchestrator::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ChatOrchestrator::class, 'ensureProductMarkers');
        $method->setAccessible(true);
        return $method->invoke($orchestrator, $reply, $calls, $promptName);
    }

    private function invokeEnsureHistoryProductMarkers(string $reply, array $pool): array
    {
        $orchestrator = (new \ReflectionClass(ChatOrchestrator::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(ChatOrchestrator::class, 'ensureHistoryProductMarkers');
        $method->setAccessible(true);
        return $method->invoke($orchestrator, $reply, $pool);
    }
}
