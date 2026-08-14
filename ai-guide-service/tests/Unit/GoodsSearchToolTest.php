<?php

namespace Tests\Unit;

use App\Services\AiGuide\Tools\GoodsSearchTool;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use PHPUnit\Framework\TestCase;

class GoodsSearchToolTest extends TestCase
{
    public function test_it_accepts_a_keyword_array_without_array_to_string_warning(): void
    {
        $container = new Container();
        $config = $this->createMock(ConfigRepository::class);
        $config->method('get')->willReturn('goods_search/keyword');
        $container->instance('config', $config);
        Container::setInstance($container);
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'data' => ['goods_data' => [[
                    'id' => 1,
                'item_no' => 'phone-1',
                'title' => '拍照手机',
                'brand_pavilion' => ['isBrandPavilion' => 0, 'brand' => '', 'brandName' => '测试品牌'],
                'goods_label' => [['label' => '短租'], '热门'],
                'price_info' => ['day_price' => '9.9'],
                ]]],
            ], JSON_UNESCAPED_UNICODE)),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $tool = new GoodsSearchTool($client, 'http://goods.test', 1);

        $result = $tool->invoke(['keyword' => ['拍照手机'], 'limit' => 3]);

        $this->assertTrue($result['success']);
        $this->assertSame('拍照手机', $result['data'][0]['title']);
        $this->assertSame('测试品牌', $result['data'][0]['brand']);
        $this->assertSame(['短租', '热门'], array_slice($result['data'][0]['rent_plans'], 0, 2));
        Container::setInstance(null);
    }

    public function test_it_rejects_a_non_scalar_keyword_cleanly(): void
    {
        $tool = new GoodsSearchTool(new Client(), 'http://goods.test', 1);

        $result = $tool->invoke(['keyword' => [['invalid']]]);

        $this->assertFalse($result['success']);
        $this->assertSame('参数 keyword 不能为空', $result['message']);
    }

    public function test_it_falls_back_to_the_explicit_category_when_a_scenario_keyword_has_no_results(): void
    {
        $container = new Container();
        $config = $this->createMock(ConfigRepository::class);
        $config->method('get')->willReturn('goods_search/keyword');
        $container->instance('config', $config);
        Container::setInstance($container);
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode(['data' => ['goods_count' => 0, 'goods_data' => []]])),
            new Response(200, [], json_encode(['data' => ['goods_count' => 1, 'goods_data' => [[
                'id' => 2,
                'item_no' => 'phone-2',
                'title' => '录像手机',
                'price_info' => ['day_price' => '12.8'],
            ]]]], JSON_UNESCAPED_UNICODE)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $tool = new GoodsSearchTool(new Client(['handler' => $stack]), 'http://goods.test', 1);

        $result = $tool->invoke(['keyword' => 'vlog 手机', 'limit' => 3]);

        $this->assertTrue($result['success']);
        $this->assertSame('手机', $result['fallback_keyword']);
        $this->assertSame('录像手机', $result['data'][0]['title']);
        parse_str((string) $history[0]['request']->getUri()->getQuery(), $firstQuery);
        parse_str((string) $history[1]['request']->getUri()->getQuery(), $secondQuery);
        $this->assertSame('vlog 手机', $firstQuery['keyword']);
        $this->assertSame('手机', $secondQuery['keyword']);
        Container::setInstance(null);
    }

    public function test_it_requests_five_candidates_and_returns_three_random_products(): void
    {
        $container = new Container();
        $config = $this->createMock(ConfigRepository::class);
        $config->method('get')->willReturn('goods_search/keyword');
        $container->instance('config', $config);
        Container::setInstance($container);
        $history = [];
        $goods = [];
        for ($i = 1; $i <= 5; $i++) {
            $goods[] = ['id' => $i, 'item_no' => 'phone-' . $i, 'title' => '手机' . $i, 'price_info' => []];
        }
        $mock = new MockHandler([new Response(200, [], json_encode(['data' => ['goods_count' => 5, 'goods_data' => $goods]], JSON_UNESCAPED_UNICODE))]);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $tool = new GoodsSearchTool(new Client(['handler' => $stack]), 'http://goods.test', 1);

        $result = $tool->invoke(['keyword' => '手机', 'limit' => 5]);

        parse_str((string) $history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame('5', $query['limit']);
        $this->assertCount(3, $result['data']);
        $this->assertEmpty(array_diff(array_column($result['data'], 'item_id'), [1, 2, 3, 4, 5]));
        Container::setInstance(null);
    }
}
