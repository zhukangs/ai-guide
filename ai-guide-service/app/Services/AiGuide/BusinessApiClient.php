<?php

namespace App\Services\AiGuide;

use GuzzleHttp\Client;
use RuntimeException;

class BusinessApiClient
{
    private $http;
    private $baseUrl;
    private $token;
    private $tokenType;
    private $tenantId;

    public function __construct(
        Client $http,
        string $baseUrl,
        string $token = '',
        string $tokenType = 'Bearer',
        int $tenantId = 1
    ) {
        $this->http = $http;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->token = trim($token);
        $this->tokenType = trim($tokenType);
        $this->tenantId = $tenantId;
    }

    public function categories(int $parentId = 0, string $authorization = ''): array
    {
        return $this->get(
            '/goods/api/v3/front_category/pid',
            ['parent_id' => max(0, $parentId)],
            $authorization,
            [],
            false
        );
    }

    public function compareProducts(
        string $source = 'recommend',
        string $keyword = '',
        int $categoryId = 0,
        int $page = 1,
        int $limit = 12,
        string $authorization = ''
    ): array
    {
        $page = max(1, $page);
        $limit = max(1, min(20, $limit));

        if ($source === 'search') {
            // 搜索路径走配置：默认 ES 索引接口（goods_search_es/keyword），可经 AI_GUIDE_GOODS_SEARCH_PATH 回退
            $searchPath = '/goods/api/v2/' . config('ai_guide.goods_search_path', 'goods_search_es/keyword');
            return $this->get($searchPath, [
                'keyword' => trim($keyword),
                'page' => $page,
                'limit' => $limit,
                'order_by_type' => 0,
                'rent_number' => 0,
            ], $authorization, [], false);
        }

        if ($source === 'similar') {
            return $this->get('/goods/api/v2/rent_compare_search', [
                'keyword' => trim($keyword),
                'page' => $page,
                'limit' => $limit,
            ], $authorization, [], false);
        }

        if ($source === 'category') {
            return $this->get('/goods/api/v3/front_category/items', [
                'id' => max(0, $categoryId),
                'page' => $page,
                'limit' => $limit,
                'order_by_type' => -1,
            ], $authorization, [], false);
        }

        return $this->get('/goods/api/v3/cid', [
            'category_id' => 116,
            'is_recommend' => 1,
            'page' => $page,
            'limit' => $limit,
            'version' => 1,
        ], $authorization, [], false);
    }

    public function orders(
        int $page = 1,
        int $limit = 20,
        int $orderState = 1
    ): array
    {
        return $this->get('/order/api/order_list', [
            'limit' => max(1, min(50, $limit)),
            'order_state' => $orderState,
            'order_source' => 0,
            'page' => max(1, $page),
        ], '', ['Version' => 'V1']);
    }

    public function couponCenter(string $authorization = ''): array
    {
        return $this->get('/coupon/api/v2/coupon/center', [], $authorization);
    }

    public function myCoupons(int $status = 1, string $authorization = ''): array
    {
        return $this->get('/coupon/api/v2/coupon/my', [
            'status' => max(0, min(3, $status)),
        ], $authorization);
    }

    public function receiveCoupon(int $activityId, int $couponId, string $authorization = ''): array
    {
        return $this->post('/coupon/api/v2/coupon/receive', [
            'activity_id' => max(0, $activityId),
            'coupon_id' => max(0, $couponId),
        ], $authorization);
    }

    public function couponProducts(
        int $couponId,
        int $page = 1,
        int $limit = 20,
        string $authorization = ''
    ): array {
        return $this->get('/goods/api/v2/for_coupon', [
            'coupon_id' => max(0, $couponId),
            'page' => max(1, $page),
            'limit' => max(1, min(50, $limit)),
        ], $authorization);
    }

    /**
     * 按分类拉取推荐商品（租金试算等场景的固定推荐位）。
     * 对接 /goods/api/v3/cid?category_id=X&is_recommend=1。
     */
    public function recommendProducts(
        int $categoryId,
        int $page = 1,
        int $limit = 12,
        string $authorization = ''
    ): array {
        return $this->get('/goods/api/v3/cid', [
            'category_id' => max(0, $categoryId),
            'is_recommend' => 1,
            'page' => max(1, $page),
            'limit' => max(1, min(20, $limit)),
            'version' => 1,
        ], $authorization, [], false);
    }

    private function get(
        string $path,
        array $query,
        string $authorization,
        array $headers = [],
        bool $useConfiguredToken = true
    ): array
    {
        $authorization = trim($authorization);
        if ($authorization === '' && $useConfiguredToken && $this->token !== '') {
            $authorization = stripos($this->token, 'Bearer ') === 0 || $this->tokenType === ''
                ? $this->token
                : $this->tokenType . ' ' . $this->token;
        }

        $headers = array_merge([
            'Accept' => 'application/json',
            'TenantId' => (string) $this->tenantId,
            'AppSource' => '0',
        ], $headers);
        if ($authorization !== '') {
            $headers['Authorization'] = $authorization;
        }

        try {
            $response = $this->http->get($this->baseUrl . $path, [
                'query' => $query,
                'headers' => $headers,
                'http_errors' => false,
                'timeout' => 15.0,
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('业务接口请求失败：' . $e->getMessage(), 0, $e);
        }

        $body = json_decode((string) $response->getBody(), true);
        return [
            'status' => $response->getStatusCode(),
            'body' => is_array($body) ? $body : ['message' => '业务接口返回非 JSON'],
        ];
    }

    private function post(string $path, array $data, string $authorization): array
    {
        $authorization = trim($authorization);
        if ($authorization === '' && $this->token !== '') {
            $authorization = stripos($this->token, 'Bearer ') === 0 || $this->tokenType === ''
                ? $this->token
                : $this->tokenType . ' ' . $this->token;
        }
        $headers = [
            'Accept' => 'application/json',
            'TenantId' => (string) $this->tenantId,
            'AppSource' => '0',
        ];
        if ($authorization !== '') $headers['Authorization'] = $authorization;
        try {
            $response = $this->http->post($this->baseUrl . $path, [
                'json' => $data,
                'headers' => $headers,
                'http_errors' => false,
                'timeout' => 15.0,
            ]);
        } catch (\Throwable $e) {
            throw new RuntimeException('业务接口请求失败：' . $e->getMessage(), 0, $e);
        }
        $body = json_decode((string) $response->getBody(), true);
        return ['status'=>$response->getStatusCode(),'body'=>is_array($body)?$body:['message'=>'业务接口返回非 JSON']];
    }
}
