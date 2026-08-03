<?php

namespace App\Services\AiGuide\Tools;

use App\Services\AiGuide\BusinessApiClient;

class CouponRecommendationTool implements ToolInterface
{
    private $client;

    public function __construct(BusinessApiClient $client)
    {
        $this->client = $client;
    }

    public function name(): string
    {
        return 'coupon_recommendation';
    }

    public function description(): string
    {
        return '查询平台领券中心活动和当前用户已领取且未使用的优惠券，用于推荐真实可领取、可使用的优惠活动。';
    }

    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => [
                    'type' => 'string',
                    'enum' => ['all', 'available', 'owned'],
                    'default' => 'all',
                    'description' => 'all 同时查询；available 仅查领券中心；owned 仅查用户已有未使用券。',
                ],
            ],
        ];
    }

    public function invoke(array $args): array
    {
        $scope = (string) ($args['scope'] ?? 'all');
        if (!in_array($scope, ['all', 'available', 'owned'], true)) $scope = 'all';

        $available = [];
        $owned = [];
        $errors = [];
        $authorization = (string) request()->header('Authorization', '');
        if ($scope !== 'owned') {
            $result = $this->client->couponCenter($authorization);
            $available = $this->coupons($result, 'available', $errors);
        }
        if ($scope !== 'available') {
            $result = $this->client->myCoupons(1, $authorization);
            $owned = $this->coupons($result, 'owned', $errors);
        }

        return [
            'success' => empty($errors) || !empty($available) || !empty($owned),
            'data' => [
                'available' => array_slice($available, 0, 3),
                'owned' => array_slice($owned, 0, 2),
            ],
            'total' => count($available) + count($owned),
            'message' => empty($errors)
                ? sprintf('查询到 %d 个可领取活动、%d 张未使用优惠券', count($available), count($owned))
                : implode('；', $errors),
        ];
    }

    private function coupons(array $response, string $source, array &$errors): array
    {
        $status = (int) ($response['status'] ?? 500);
        $body = is_array($response['body'] ?? null) ? $response['body'] : [];
        $code = isset($body['code']) ? (int) $body['code'] : 0;
        if ($status < 200 || $status >= 300 || !in_array($code, [0, 10000], true)) {
            $errors[] = ($source === 'available' ? '领券中心' : '我的优惠券') . '查询失败：' . (string) ($body['message'] ?? "HTTP {$status}");
            return [];
        }
        $items = $body['data'] ?? [];
        if (!is_array($items)) return [];

        $coupons = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $id = (string) ($item['couponId'] ?? $item['id'] ?? '');
            $name = trim((string) ($item['name'] ?? $item['couponName'] ?? $item['title'] ?? ''));
            if ($id === '' && $name === '') continue;
            $coupons[] = [
                'coupon_id' => $id,
                'activity_id' => (string) ($item['activityId'] ?? ''),
                'name' => $name !== '' ? $name : '平台优惠券',
                'source' => $source,
                'coupon_type' => (string) ($item['couponTypeName'] ?? ''),
                'threshold' => $item['totalPriceOver'] ?? null,
                'discount_amount' => $item['preferentialAmount'] ?? null,
                'discount_percent' => $item['preferentialPercent'] ?? null,
                'special_price' => $item['preferentialLock'] ?? null,
                'bill_scope' => (string) ($item['billTypeExplain'] ?? ''),
                'explain' => (string) ($item['explain'] ?? ''),
                'valid_from' => (string) ($item['couponBegin'] ?? ''),
                'valid_to' => (string) ($item['couponEnd'] ?? ''),
                'valid_days' => $item['validDay'] ?? null,
            ];
        }
        return $coupons;
    }
}
