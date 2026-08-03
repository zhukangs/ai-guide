<?php

namespace App\Services\AiGuide\Tools;

use GuzzleHttp\Client;
use RuntimeException;

class GoodsSearchTool implements ToolInterface
{
    private $http;
    private $businessApiHost;
    private $defaultTenant;

    public function __construct(Client $http, string $businessApiHost, int $defaultTenant)
    {
        $this->http = $http;
        $this->businessApiHost = rtrim($businessApiHost, '/');
        $this->defaultTenant = $defaultTenant;
    }

    public function name(): string
    {
        return 'goods_search';
    }

    public function description(): string
    {
        return '通过关键词搜索可租赁的 3C 数码商品。用户给出模糊需求（如"适合办公的轻薄本""能拍 vlog 的手机"）时使用。';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'keyword' => [
                    'type'        => 'string',
                    'description' => '搜索关键词，从用户消息中提取核心商品词，如"轻薄本""iPhone 15"。',
                ],
                'page' => [
                    'type'    => 'integer',
                    'default' => 1,
                    'description' => '页码，默认第 1 页',
                ],
                'limit' => [
                    'type'    => 'integer',
                    'default' => 5,
                    'maximum' => 20,
                    'description' => '每页数量，默认 5，最多 20',
                ],
            ],
            'required' => ['keyword'],
        ];
    }

    public function invoke(array $args): array
    {
        $keyword = trim((string) ($args['keyword'] ?? ''));
        if ($keyword === '') {
            return [
                'success' => false,
                'data'    => [],
                'message' => '参数 keyword 不能为空',
            ];
        }

        $page  = max(1, (int) ($args['page'] ?? 1));
        $limit = min(20, max(1, (int) ($args['limit'] ?? 5)));

        $url = $this->businessApiHost . '/goods/api/v2/goods_search/keyword';

        try {
            $resp = $this->http->get($url, [
                'query' => [
                    'keyword'   => $keyword,
                    'page'      => $page,
                    'limit'     => $limit,
                    'order_by_type' => 0,
                    'rent_number' => 0,
                ],
                'headers' => [
                    'TenantId' => (string) $this->defaultTenant,
                    'AppSource' => '0',
                ],
                'timeout' => 10.0,
            ]);
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'data'    => [],
                'message' => '调用 jt-cloud-api 商品搜索超时或失败：' . $e->getMessage(),
            ];
        }

        $body = json_decode((string) $resp->getBody(), true);
        if (!is_array($body)) {
            return [
                'success' => false,
                'data'    => [],
                'message' => 'jt-cloud-api 返回非 JSON',
            ];
        }

        $payload = $body['data'] ?? [];
        $list = $payload['data']['goods_data'] ?? $payload['goods_data'] ?? [];
        $total = $payload['goods_count'] ?? count($list);

        if (!is_array($list) || empty($list)) {
            return [
                'success' => true,
                'data'    => [],
                'total'   => 0,
                'message' => sprintf('未找到与"%s"相关的商品，建议换一个关键词', $keyword),
            ];
        }

        $simplified = array_map(function ($item) {
            $price = $item['price_info'] ?? [];
            $labels = $item['goods_label'] ?? [];
            if (!is_array($labels)) {
                $labels = $labels === '' ? [] : [$labels];
            }
            return [
                'item_id'       => $item['id'] ?? 0,
                'item_no'       => $item['item_no'] ?? 0,
                'title'         => $item['title'] ?? '',
                'sub_title'     => $item['title'] ?? '',
                'brand'         => $item['brand_pavilion'] ?? '',
                'daily_price'   => (float) ($price['day_price'] ?? $price['sale_price'] ?? $price['origin_price'] ?? 0),
                'main_pic'      => $item['main_pic'] ?? '',
                'rent_plans'    => array_values(array_filter(array_merge(
                    $labels,
                    isset($price['rent_number']) ? [sprintf('%s期', $price['rent_number'])] : []
                ))),
            ];
        }, array_slice($list, 0, $limit));

//        dd([
//            'success' => true,
//            'data'    => $simplified,
//            'total'   => (int) $total,
//            'message' => sprintf('找到 %d 款相关商品，已返回前 %d 款', $total, count($simplified)),
//        ]);

        return [
            'success' => true,
            'data'    => $simplified,
            'total'   => (int) $total,
            'message' => sprintf('找到 %d 款相关商品，已返回前 %d 款', $total, count($simplified)),
        ];
    }

    /**
     * rent_attr 是 JSON 字符串，结构形如
     * [{"rent_mode":"1","rent_choice":[{"rent_number":12,"rent_scheme_name":"到期归还/可续租"}, ...]}, ...]
     * 抽取成简洁中文摘要，去重后返回，如 ["到期归还/可续租(12期)", "随租随还(6个月起)"]。
     */
    private function extractRentPlans($rentAttr): array
    {
        if (!is_string($rentAttr) || $rentAttr === '') {
            return [];
        }
        $parsed = json_decode($rentAttr, true);
        if (!is_array($parsed)) {
            return [];
        }

        $plans = [];
        $seen  = [];
        foreach ($parsed as $group) {
            $choices = $group['rent_choice'] ?? [];
            if (!is_array($choices)) {
                continue;
            }
            foreach ($choices as $choice) {
                $scheme = $choice['rent_scheme_name'] ?? null;
                $number = $choice['rent_number'] ?? null;
                if ($scheme === null) {
                    continue;
                }
                $key = $scheme . '|' . $number;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $plans[] = $number !== null
                    ? sprintf('%s(%s期)', $scheme, $number)
                    : $scheme;
            }
        }

        return array_values($plans);
    }
}
