<?php

namespace App\Services\AiGuide\Tools;

use App\Services\AiGuide\ProductEnricher;
use GuzzleHttp\Client;
use RuntimeException;

class GoodsSearchTool implements ToolInterface
{
    private $http;
    private $businessApiHost;
    private $defaultTenant;
    private $enricher;

    public function __construct(Client $http, string $businessApiHost, int $defaultTenant, ProductEnricher $enricher = null)
    {
        $this->http = $http;
        $this->businessApiHost = rtrim($businessApiHost, '/');
        $this->defaultTenant = $defaultTenant;
        $this->enricher = $enricher;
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

        // 搜索路径走配置：默认 ES 索引接口（goods_search_es/keyword），可经 AI_GUIDE_GOODS_SEARCH_PATH 回退
        $url = $this->businessApiHost . '/goods/api/v2/' . config('ai_guide.goods_search_path', 'goods_search_es/keyword');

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

        // 第一步：构建所有 $row（不含 enrich）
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

        // 第二步：批量并发 enrich（缓存命中时零开销，未命中时并发请求 ≈ 单次耗时）
        if ($this->enricher !== null && !empty($simplified)) {
            $itemNos = [];
            foreach ($simplified as $row) {
                if (!empty($row['item_no'])) {
                    $itemNos[] = (string) $row['item_no'];
                }
            }
            if (!empty($itemNos)) {
                $enrichedMap = $this->enricher->enrichItemBatch($itemNos);
                foreach ($simplified as $idx => $row) {
                    $no = (string) ($row['item_no'] ?? '');
                    $enriched = $enrichedMap[$no] ?? null;
                    if ($enriched === null) {
                        continue;
                    }
                    // 基础信息（sku 接口 item_info 提供）
                    $row['sub_title'] = $enriched['sub_title'] !== '' ? $enriched['sub_title'] : $row['sub_title'];
                    $row['brand'] = $enriched['brand_name'] !== '' ? $enriched['brand_name'] : $row['brand'];
                    // 优惠后日租优先
                    $row['daily_price'] = $enriched['daily_price'] !== '' && $enriched['daily_price'] !== '0'
                        ? (float) $enriched['daily_price'] : $row['daily_price'];
                    // 默认规格拼接
                    $row['specs'] = implode('、', array_filter([
                        $enriched['network'], $enriched['memory'], $enriched['color'],
                    ]));
                    // 价格体系
                    $row['period_price'] = $enriched['period_price'];
                    $row['discount_total_rent'] = $enriched['discount_total_rent'];
                    $row['official_price'] = $enriched['official_price'];
                    $row['insurance_price'] = $enriched['insurance_price'];
                    $row['buyout_price'] = $enriched['buyout_price'];
                    $row['stock_num'] = $enriched['stock_num'];
                    $row['rent_count'] = $enriched['rent_count'];
                    // 租期信息
                    $row['rent_number'] = $enriched['rent_number'];
                    $row['rent_desc'] = $enriched['rent_desc'];
                    $row['rent_number_day'] = $enriched['rent_number_day'];
                    $row['rent_mode_name'] = $enriched['rent_mode_name'];
                    // 完整规格选项 + 完整租期方案（供 AI 组织推荐语）
                    $row['spec_options'] = $enriched['spec_options'];
                    $row['rent_options'] = $enriched['rent_options'];
                    // 从完整租期方案组装租期标签
                    $planLabels = [];
                    foreach ($enriched['rent_options'] as $ropt) {
                        $planLabels[] = sprintf('%s(%s期)', $ropt['mode_name'], $ropt['rent_number']);
                    }
                    $row['rent_plans'] = array_values(array_unique(array_merge(
                        $row['rent_plans'],
                        $enriched['tags'],
                        $planLabels
                    )));
                    $simplified[$idx] = $row;
                }
            }
        }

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
