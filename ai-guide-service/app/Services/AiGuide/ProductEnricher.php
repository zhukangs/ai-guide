<?php

namespace App\Services\AiGuide;

use GuzzleHttp\Client;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use RuntimeException;

/**
 * 商品数据增强层
 *
 * 单数据源：business_api_host /goods/api/v2/sku（need_item=1）
 * 一次请求拿全：商品基础信息（item_info）+ 完整规格选项 + 完整租期方案 + 优惠后价格体系。
 *
 * 统一预处理后重建 context 字符串，供商品咨询、商品对比、租金试算共用。
 * 数据走 Redis 长缓存（默认 1 小时），enrich 失败时降级为前端原始数据。
 */
class ProductEnricher
{
    /** @var Client */
    private $http;

    /** @var RedisConnection */
    private $redis;

    private $businessApiHost;
    private $tenantId;
    private $cacheTtl;
    private $cachePrefix = 'ai_guide:product_sku:';

    public function __construct(
        Client $http,
        RedisConnection $redis,
        string $businessApiHost,
        int $tenantId = 1,
        int $cacheTtl = 3600
    ) {
        $this->http = $http;
        $this->redis = $redis;
        $this->businessApiHost = rtrim($businessApiHost, '/');
        $this->tenantId = $tenantId;
        $this->cacheTtl = $cacheTtl;
    }

    /**
     * 批量增强 attached_product 列表。
     *
     * 对每个有 item_no 的商品：批量并发调 /goods/api/v2/sku 拿完整数据，重建 context + 回填规格字段。
     * 失败时降级：保留前端传入的原始数据，不阻断对话。
     *
     * @param array  $attachedProducts normalizeAttachedProducts 归一化后的商品数组
     * @param string $interactionType  consult | compare | rent | ''
     * @return array 增强后的商品数组（顺序不变）
     */
    public function enrichBatch(array $attachedProducts, string $interactionType): array
    {
        if (empty($attachedProducts)) {
            return $attachedProducts;
        }

        // 1. 收集需要 enrich 的 item_no（保持索引关联）
        $result = [];
        $needEnrich = []; // [index => itemNo]
        foreach ($attachedProducts as $i => $product) {
            if (!is_array($product)) {
                $result[$i] = $product;
                continue;
            }
            $itemNo = trim((string) ($product['item_no'] ?? ''));
            if ($itemNo === '') {
                $result[$i] = $product;
                continue;
            }
            $needEnrich[$i] = $itemNo;
        }

        if (empty($needEnrich)) {
            return $result;
        }

        // 2. 批量并发抓取 + 解析（总耗时 ≈ 单次请求而非 N 次）
        $parsedMap = $this->enrichItemBatch(array_values($needEnrich));

        // 3. 按原顺序回填
        foreach ($needEnrich as $i => $itemNo) {
            $parsed = $parsedMap[$itemNo] ?? null;
            if ($parsed === null) {
                // 降级：保留前端原始数据
                $result[$i] = $attachedProducts[$i];
            } else {
                $result[$i] = $this->applyDetail($attachedProducts[$i], $parsed, $interactionType);
            }
        }
        return $result;
    }

    /**
     * 按 item_no 拉取 /goods/api/v2/sku 并返回标准化结构化数据（含基础信息 + 完整规格/租期/价格）。
     * 供 goods_search 等工具场景使用，AI 自行组织推荐语。
     * 失败时返回 null。
     */
    public function enrichItem(string $itemNo): ?array
    {
        $itemNo = trim($itemNo);
        if ($itemNo === '') {
            return null;
        }
        $skuInfo = $this->fetchSkuInfo($itemNo);
        if ($skuInfo === null) {
            return null;
        }
        return $this->parseDetail($skuInfo);
    }

    /**
     * 批量并发 enrich 多个商品，返回 [itemNo => ?parsed] 的 map。
     * 内部用 Guzzle Pool 并发拉取，总耗时 ≈ 单次请求而非 N 次。
     * 供 GoodsSearchTool 等批量场景使用。
     *
     * @param array $itemNos  item_no 列表
     * @return array  [itemNo => parsedArray|null]
     */
    public function enrichItemBatch(array $itemNos): array
    {
        $itemNos = array_values(array_filter(array_map('trim', $itemNos), function ($n) {
            return $n !== '';
        }));
        if (empty($itemNos)) {
            return [];
        }

        // 去重，避免重复请求
        $uniqueNos = array_values(array_unique($itemNos));

        $skuMap = $this->fetchSkuInfoBatch($uniqueNos);

        $results = [];
        foreach ($itemNos as $no) {
            $skuInfo = $skuMap[$no] ?? null;
            $results[$no] = $skuInfo !== null ? $this->parseDetail($skuInfo) : null;
        }
        return $results;
    }

    /**
     * 调 business_api_host /goods/api/v2/sku（need_item=1）拿完整 SKU 数据
     * （含基础信息 item_info + 优惠后价格/规格/租期，带缓存）。返回 data 对象或 null。
     */
    private function fetchSkuInfo(string $itemNo): ?array
    {
        return $this->fetchCached(
            $this->cachePrefix . $itemNo,
            $this->businessApiHost . '/goods/api/v2/sku',
            ['id' => $itemNo, 'need_item' => 1]
        );
    }

    /**
     * 批量并发拉取多个商品的 sku 数据（Guzzle Pool）。
     * 先读缓存命中，未命中的用 Pool 并发请求，总耗时 ≈ 单次请求而非 N 次。
     *
     * @param array $itemNos  去重后的 item_no 列表
     * @return array  [itemNo => ?data]  data 为 sku 接口的 data 对象，失败为 null
     */
    private function fetchSkuInfoBatch(array $itemNos): array
    {
        $results = [];
        $needFetch = [];

        // 1. 先读缓存，命中的直接入结果
        foreach ($itemNos as $no) {
            try {
                $cached = $this->redis->get($this->cachePrefix . $no);
                if (is_string($cached) && $cached !== '') {
                    $decoded = json_decode($cached, true);
                    if (is_array($decoded)) {
                        $results[$no] = $decoded;
                        continue;
                    }
                }
            } catch (\Throwable $e) {
                // 缓存读失败不影响主流程
            }
            $needFetch[] = $no;
        }

        // 2. 全命中，直接返回
        if (empty($needFetch)) {
            return $results;
        }

        // 3. 未命中的用 Guzzle Pool 并发请求
        $client = $this->http;
        $url = $this->businessApiHost . '/goods/api/v2/sku';
        $headers = [
            'Accept' => 'application/json',
            'TenantId' => (string) $this->tenantId,
            'AppSource' => '0',
        ];

        $requests = function () use ($client, $url, $headers, $needFetch) {
            foreach ($needFetch as $no) {
                yield $no => function () use ($client, $url, $headers, $no) {
                    return $client->getAsync($url, [
                        'query' => ['id' => $no, 'need_item' => 1],
                        'headers' => $headers,
                        'http_errors' => false,
                        'timeout' => 8.0,
                    ]);
                };
            }
        };

        $batchResults = [];
        $pool = new \GuzzleHttp\Pool($client, $requests(), [
            'concurrency' => 6,
            'fulfilled' => function ($resp, $no) use (&$batchResults) {
                $data = $this->parseSkuResponse($resp);
                $batchResults[$no] = $data;
                if ($data !== null) {
                    $this->cacheSkuInfo($this->cachePrefix . $no, $data);
                }
            },
            'rejected' => function ($e, $no) use (&$batchResults) {
                $batchResults[$no] = null;
            },
        ]);
        $pool->promise()->wait();

        // 4. 合并结果
        foreach ($needFetch as $no) {
            $results[$no] = $batchResults[$no] ?? null;
        }
        return $results;
    }

    /**
     * 通用缓存 + HTTP GET 请求（成功 code 固定 200）。
     *
     * @param string $cacheKey
     * @param string $url
     * @param array  $query
     */
    private function fetchCached(string $cacheKey, string $url, array $query): ?array
    {
        // 读缓存
        try {
            $cached = $this->redis->get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                $decoded = json_decode($cached, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (\Throwable $e) {
            // 缓存读失败不影响主流程
        }

        // HTTP 请求
        try {
            $resp = $this->http->get($url, [
                'query' => $query,
                'headers' => [
                    'Accept' => 'application/json',
                    'TenantId' => (string) $this->tenantId,
                    'AppSource' => '0',
                ],
                'http_errors' => false,
                'timeout' => 8.0,
            ]);
        } catch (\Throwable $e) {
            return null;
        }

        $data = $this->parseSkuResponse($resp);
        if ($data === null) {
            return null;
        }

        // 写缓存
        $this->cacheSkuInfo($cacheKey, $data);
        return $data;
    }

    /**
     * 解析 sku 接口的 HTTP 响应，校验 code 并提取 data。
     * 供同步（fetchCached）和并发（Pool）路径共用。
     *
     * @param \Psr\Http\Message\ResponseInterface $resp
     * @return array|null  data 对象或 null
     */
    private function parseSkuResponse($resp): ?array
    {
        if ($resp->getStatusCode() !== 200) {
            return null;
        }
        $body = json_decode((string) $resp->getBody(), true);
        if (!is_array($body) || ($body['code'] ?? -1) !== 200) {
            return null;
        }
        $data = $body['data'] ?? null;
        if (!is_array($data) || empty($data)) {
            return null;
        }
        return $data;
    }

    /**
     * 写入 sku 缓存（异常吞掉，不影响主流程）。
     */
    private function cacheSkuInfo(string $cacheKey, array $data): void
    {
        try {
            $this->redis->setex($cacheKey, $this->cacheTtl, json_encode($data, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // 缓存写失败不影响主流程
        }
    }

    /**
     * 把解析结果应用到单个 attached_product，重建 context + 回填字段。
     * 接口拿到的完整数据覆盖前端透传的薄数据。
     */
    private function applyDetail(array $product, array $p, string $interactionType): array
    {
        // 基础信息：接口数据优先，前端透传兜底
        if (!empty($p['title'])) {
            $product['title'] = $p['title'];
        } else {
            $p['title'] = (string) ($product['title'] ?? '');
        }
        if (!empty($p['sub_title'])) {
            $product['sub_title'] = $p['sub_title'];
        } else {
            $p['sub_title'] = (string) ($product['sub_title'] ?? '');
        }
        if (!empty($p['main_pic'])) {
            $product['image_url'] = $p['main_pic'];
        }
        if (!empty($p['item_no'])) {
            $product['item_no'] = $p['item_no'];
        } else {
            $p['item_no'] = (string) ($product['item_no'] ?? '');
        }
        if (!empty($p['item_id'])) {
            // item_id 从 product 透传也可用
        } else {
            $p['item_id'] = (string) ($product['item_id'] ?? '');
        }

        // 价格字段
        if (!empty($p['daily_price']) && $p['daily_price'] !== '0') {
            $product['daily_price'] = $p['daily_price'];
        }
        if (!empty($p['period_price']) && $p['period_price'] !== '0') {
            $product['period_price'] = $p['period_price'];
        }
        if (!empty($p['official_price']) && $p['official_price'] !== '0') {
            $product['official_price'] = $p['official_price'];
        }
        if (!empty($p['insurance_price']) && $p['insurance_price'] !== '0') {
            $product['insurance_price'] = $p['insurance_price'];
        }
        if (!empty($p['buyout_price']) && $p['buyout_price'] !== '0') {
            $product['buyout_price'] = $p['buyout_price'];
        }

        // 回填规格字段（对比卡片 historyComparePair 渲染需要）
        $product['condition'] = $p['condition'];
        $product['memory'] = $p['memory'];
        $product['color'] = $p['color'];
        $product['rent_count'] = $p['rent_count'];
        if (!empty($p['tags'])) {
            $product['tags'] = $p['tags'];
            $product['rent_period_text'] = $p['tags'][0] ?? ($product['rent_period_text'] ?? '');
        }

        // 重建 context
        $product['context'] = $this->buildContext($p, $interactionType);

        return $product;
    }

    /**
     * 从 /goods/api/v2/sku 的 data 解析出标准化结构。
     *
     * @param array $skuInfo  sku 接口的 data 对象（含 item_info / sales_info / mode_info / sku_info）
     */
    private function parseDetail(array $skuInfo): ?array
    {
        // ---- 从 skuInfo 解析规格/租期/价格 ----
        $skuData = $skuInfo['sku_info'] ?? [];
        if (!is_array($skuData) || empty($skuData)) {
            return null;
        }

        // 1. 完整规格（sales_info）
        $specOptions = [];
        $defaultNetwork = '';
        $defaultMemory = '';
        $defaultColor = '';
        $salesInfo = $skuInfo['sales_info'] ?? [];
        if (is_array($salesInfo)) {
            foreach ($salesInfo as $attr) {
                $attrName = (string) ($attr['attr_name'] ?? '');
                $legacyType = (string) ($attr['legacy_attr_type'] ?? '');
                $options = $attr['options'] ?? [];
                if (!is_array($options) || empty($options) || $attrName === '') {
                    continue;
                }
                $values = [];
                $defaultValue = '';
                foreach ($options as $opt) {
                    $name = (string) ($opt['name'] ?? '');
                    $label = (string) ($opt['label'] ?? '');
                    $isSelected = (int) ($opt['is_selected'] ?? 0) === 1;
                    if ($name === '') {
                        continue;
                    }
                    $values[] = [
                        'name' => $name,
                        'label' => $label,
                        'is_selected' => $isSelected,
                    ];
                    if ($isSelected) {
                        $defaultValue = $name;
                    }
                }
                $specOptions[] = [
                    'attr_name' => $attrName,
                    'legacy_type' => $legacyType,
                    'values' => $values,
                    'default' => $defaultValue,
                ];
                if ($legacyType === 'memory' || stripos($attrName, '内存') !== false) {
                    $defaultMemory = $defaultValue;
                } elseif ($legacyType === 'color' || stripos($attrName, '颜色') !== false) {
                    $defaultColor = $defaultValue;
                } elseif ($legacyType === 'network' || stripos($attrName, '网络') !== false) {
                    $defaultNetwork = $defaultValue;
                }
            }
        }

        // 2. 完整租期方案（mode_info）
        $rentOptions = [];
        $defaultRentNumber = '';
        $defaultRentUnit = '';
        $defaultRentDesc = '';
        $defaultRentNumberDay = '';
        $defaultRentModeName = '';
        $modeInfo = $skuInfo['mode_info'] ?? [];
        if (is_array($modeInfo)) {
            foreach ($modeInfo as $mode) {
                $modeName = (string) ($mode['rent_mode_name'] ?? '');
                $rentUnit = (string) ($mode['rent_unit'] ?? '');
                $options = $mode['options'] ?? [];
                if (!is_array($options) || empty($options)) {
                    continue;
                }
                foreach ($options as $opt) {
                    $rentNumber = (string) ($opt['rent_number'] ?? '');
                    $rentNumberDay = (string) ($opt['rent_number_day'] ?? '');
                    $rentDesc = (string) ($opt['rent_desc'] ?? '');
                    $isSelected = (int) ($opt['is_selected'] ?? 0) === 1;
                    if ($rentNumber === '') {
                        continue;
                    }
                    $rentOptions[] = [
                        'mode_name' => $modeName,
                        'rent_number' => $rentNumber,
                        'rent_number_day' => $rentNumberDay,
                        'rent_desc' => $rentDesc,
                        'rent_unit' => $rentUnit,
                        'is_selected' => $isSelected,
                    ];
                    if ($isSelected && $defaultRentNumber === '') {
                        $defaultRentNumber = $rentNumber;
                        $defaultRentUnit = $rentUnit;
                        $defaultRentDesc = $rentDesc;
                        $defaultRentNumberDay = $rentNumberDay;
                        $defaultRentModeName = $modeName;
                    }
                }
            }
        }
        // 兜底：没有 is_selected=1，取第一个
        if ($defaultRentNumber === '' && !empty($rentOptions)) {
            $first = $rentOptions[0];
            $defaultRentNumber = $first['rent_number'];
            $defaultRentUnit = $first['rent_unit'];
            $defaultRentDesc = $first['rent_desc'];
            $defaultRentNumberDay = $first['rent_number_day'];
            $defaultRentModeName = $first['mode_name'];
            $rentOptions[0]['is_selected'] = true;
        }

        // 3. 默认 SKU 价格
        $sku = $skuData[0];
        $dayPrice = (string) ($sku['day_price'] ?? '');
        $salePrice = (string) ($sku['sale_price'] ?? '');
        $periodPrice = (string) ($sku['period_price'] ?? '');
        $discountTotalRent = (string) ($sku['discount_total_rent'] ?? '');
        $officialPrice = (string) ($sku['official_price'] ?? '');
        $insurancePrice = (string) ($sku['insurance_price'] ?? '');
        $buyoutPrice = (string) ($sku['buyout_price'] ?? '');
        $stockNum = (string) ($sku['stock_num'] ?? '');
        $dailyPrice = ($salePrice !== '' && $salePrice !== '0') ? $salePrice : $dayPrice;

        // sku 接口的标签（mode_info label）
        $skuTags = [];
        if (is_array($modeInfo)) {
            foreach ($modeInfo as $mode) {
                $label = trim((string) ($mode['label'] ?? ''));
                if ($label !== '') {
                    $skuTags[] = $label;
                }
            }
        }

        // ---- 基础信息：从 item_info 取（sku 接口 need_item=1 返回） ----
        $itemInfo = $skuInfo['item_info'] ?? [];
        if (!is_array($itemInfo)) {
            $itemInfo = [];
        }
        $sku0 = $skuData[0];

        $itemId = (string) ($itemInfo['id'] ?? '');
        $itemNo = (string) ($itemInfo['item_no'] ?? '');
        $title = (string) ($itemInfo['title'] ?? '');
        $subTitle = (string) ($itemInfo['sub_title'] ?? '');
        $brandName = (string) ($itemInfo['brand_name'] ?? '');
        $rentCount = (string) ($itemInfo['virtual_sale_num'] ?? '');
        $mainPic = (string) ($itemInfo['main_pic'] ?: ($sku0['main_pic'] ?? ''));

        // 成色
        $condition = '';
        $brandNewState = (string) ($itemInfo['brand_new_state'] ?? '');
        $brandNewPercent = (string) ($itemInfo['brand_new_percent'] ?? '');
        if ($brandNewState === '1') {
            $condition = '全新';
        } elseif ($brandNewState === '0') {
            $condition = $brandNewPercent !== '' ? '二手 · ' . $brandNewPercent . '成新' : '二手';
        }

        // 标签：item_info.search_tags（逗号分隔）+ sku 接口 mode_info label
        $tags = [];
        if (!empty($itemInfo['search_tags']) && is_string($itemInfo['search_tags'])) {
            foreach (explode(',', $itemInfo['search_tags']) as $tag) {
                $tag = trim($tag);
                if ($tag !== '') {
                    $tags[] = $tag;
                }
            }
        }
        $tags = array_values(array_unique(array_merge($tags, $skuTags)));

        return [
            // 基础信息（来自 item_info）
            'item_id'                => $itemId,
            'item_no'                => $itemNo,
            'title'                  => $title,
            'sub_title'              => $subTitle,
            'brand_name'             => $brandName,
            'main_pic'               => $mainPic,
            'condition'              => $condition,
            'rent_count'             => $rentCount,
            // 默认规格
            'memory'                 => $defaultMemory,
            'color'                  => $defaultColor,
            'network'                => $defaultNetwork,
            // 完整规格选项
            'spec_options'           => $specOptions,
            // 默认租期
            'rent_number'            => $defaultRentNumber,
            'rent_unit'              => $defaultRentUnit,
            'rent_desc'              => $defaultRentDesc,
            'rent_number_day'        => $defaultRentNumberDay,
            'rent_mode_name'         => $defaultRentModeName,
            // 完整租期方案
            'rent_options'           => $rentOptions,
            // 默认价格（来自 sku 接口）
            'daily_price'            => $dailyPrice,
            'day_price'              => $dayPrice,
            'period_price'           => $periodPrice,
            'discount_total_rent'    => $discountTotalRent,
            'official_price'         => $officialPrice,
            'insurance_price'        => $insurancePrice,
            'buyout_price'           => $buyoutPrice,
            'stock_num'              => $stockNum,
            'tags'                   => $tags,
        ];
    }

    /**
     * 根据交互类型重建 context 字符串。
     *
     * @param array  $p              parseDetail 解析出的完整数据
     * @param string $interactionType
     */
    private function buildContext(array $p, string $interactionType): string
    {
        $lines = [];

        // 商品名 + 副标题
        $titleLine = '商品：' . $p['title'];
        if ($p['sub_title'] !== '' && $p['sub_title'] !== $p['title']) {
            $titleLine .= '（' . $p['sub_title'] . '）';
        }
        $lines[] = $titleLine;

        if ($p['item_id'] !== '') {
            $lines[] = '商品ID：' . $p['item_id'];
        }
        if ($p['item_no'] !== '') {
            $lines[] = '货号：' . $p['item_no'];
        }
        if ($p['brand_name'] !== '') {
            $lines[] = '品牌：' . $p['brand_name'];
        }
        if ($p['condition'] !== '') {
            $lines[] = '成色：' . $p['condition'];
        }

        // 完整规格
        $specLine = $this->buildSpecLine($p['spec_options'] ?? []);
        if ($specLine !== '') {
            $lines[] = $specLine;
        }

        // 完整租期方案
        $rentLine = $this->buildRentLine($p['rent_options'] ?? []);
        if ($rentLine !== '') {
            $lines[] = $rentLine;
        }

        // 价格体系
        $priceLines = [];
        if ($p['daily_price'] !== '' && $p['daily_price'] !== '0') {
            $priceParts = '日租金' . $p['daily_price'] . '元/天';
            if ($p['day_price'] !== '' && $p['day_price'] !== '0'
                && (float) $p['day_price'] !== (float) $p['daily_price']) {
                $priceParts .= '（标价' . $p['day_price'] . '元）';
            }
            $priceLines[] = $priceParts;
        }
        if ($p['period_price'] !== '' && $p['period_price'] !== '0' && $p['rent_number'] !== '') {
            $priceLines[] = '每期' . $p['period_price'] . '元（' . $p['rent_number'] . '期）';
        }
        if ($p['discount_total_rent'] !== '' && $p['discount_total_rent'] !== '0') {
            $priceLines[] = '总租金' . $p['discount_total_rent'] . '元';
        }
        if ($p['official_price'] !== '' && $p['official_price'] !== '0') {
            $discount = '';
            if ($p['daily_price'] !== '' && $p['daily_price'] !== '0' && (float) $p['official_price'] > 0) {
                $ratio = round((float) $p['daily_price'] * 30 / (float) $p['official_price'] * 10, 1);
                if ($ratio > 0 && $ratio < 10) {
                    $discount = '（日租金约为官方售价的' . $ratio . '折）';
                }
            }
            $priceLines[] = '官方售价' . $p['official_price'] . '元' . $discount;
        }
        if ($p['insurance_price'] !== '' && $p['insurance_price'] !== '0') {
            $priceLines[] = '保险费' . $p['insurance_price'] . '元';
        }
        if ($p['buyout_price'] !== '' && $p['buyout_price'] !== '0') {
            $priceLines[] = '买断价' . $p['buyout_price'] . '元';
        }
        if (!empty($priceLines)) {
            $lines[] = '价格：' . implode('，', $priceLines);
        }

        // 热度
        if ($p['rent_count'] !== '' && $p['rent_count'] !== '0') {
            $lines[] = '热度：' . $p['rent_count'] . '人租赁';
        }
        // 库存
        if ($p['stock_num'] !== '' && $p['stock_num'] !== '0') {
            $lines[] = '库存：' . $p['stock_num'] . '件';
        }

        // 标签
        if (!empty($p['tags'])) {
            $lines[] = '标签：' . implode('、', $p['tags']);
        }

        return implode('；', $lines);
    }

    /**
     * 构建完整规格行：列出每个维度的所有可选项，标注默认选中值。
     */
    private function buildSpecLine(array $specOptions): string
    {
        if (empty($specOptions)) {
            return '';
        }
        $parts = [];
        foreach ($specOptions as $spec) {
            $attrName = $spec['attr_name'] ?? '';
            $values = $spec['values'] ?? [];
            if (empty($values)) {
                continue;
            }
            $defaultName = $spec['default'] ?? '';
            $allNames = [];
            foreach ($values as $v) {
                $name = $v['name'];
                $label = $v['label'] ?? '';
                $display = $name;
                if ($label !== '') {
                    $display .= '(' . $label . ')';
                }
                $allNames[] = $display;
            }
            $parts[] = $attrName . ' ' . ($defaultName !== '' ? $defaultName . '(默认)，' : '')
                . '可选 ' . implode('/', $allNames);
        }
        if (empty($parts)) {
            return '';
        }
        return '规格：' . implode('；', $parts);
    }

    /**
     * 构建完整租期方案行：列出每个模式的所有可选期数，标注默认选中。
     */
    private function buildRentLine(array $rentOptions): string
    {
        if (empty($rentOptions)) {
            return '';
        }
        $groups = [];
        foreach ($rentOptions as $opt) {
            $modeName = $opt['mode_name'] !== '' ? $opt['mode_name'] : '租赁';
            if (!isset($groups[$modeName])) {
                $groups[$modeName] = [];
            }
            $groups[$modeName][] = $opt;
        }
        $parts = [];
        foreach ($groups as $modeName => $opts) {
            $optParts = [];
            $defaultStr = '';
            foreach ($opts as $opt) {
                $num = $opt['rent_number'];
                $day = $opt['rent_number_day'];
                $desc = $opt['rent_desc'];
                $unit = $opt['rent_unit'];
                $display = $num . '期';
                if ($day !== '' && $day !== '0') {
                    $display .= '(共' . $day . '天)';
                } elseif ($unit === '2') {
                    $calcDay = (int) $num * 30;
                    $display .= '(共' . $calcDay . '天)';
                }
                if ($desc !== '') {
                    $display .= '(' . $desc . ')';
                }
                if ($opt['is_selected']) {
                    $defaultStr = $modeName . ' ' . $display . '(默认)';
                } else {
                    $optParts[] = $display;
                }
            }
            if ($defaultStr !== '') {
                $parts[] = $defaultStr . (!empty($optParts) ? '，可选 ' . implode('/', $optParts) : '');
            } else {
                $parts[] = $modeName . ' 可选 ' . implode('/', $optParts);
            }
        }
        if (empty($parts)) {
            return '';
        }
        return '租期方案：' . implode('；', $parts);
    }
}
