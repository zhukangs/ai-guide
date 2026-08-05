<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiGuide\BusinessApiClient;
use Illuminate\Http\Request;
use RuntimeException;

class BusinessController extends Controller
{
    private $client;

    public function __construct(BusinessApiClient $client)
    {
        $this->client = $client;
    }

    public function categories(Request $request)
    {
        return $this->proxy(function () use ($request) {
            $parentId = max(0, (int) $request->query('parent_id', 0));
            return $this->client->categories($parentId, (string) $request->header('Authorization', ''));
        });
    }

    public function compareProducts(Request $request)
    {
        return $this->proxy(function () use ($request) {
            $source = (string) $request->query('source', 'recommend');
            if (!in_array($source, ['recommend', 'search', 'category', 'similar'], true)) {
                $source = 'recommend';
            }
            return $this->client->compareProducts(
                $source,
                (string) $request->query('keyword', ''),
                max(0, (int) $request->query('category_id', 0)),
                max(1, (int) $request->query('page', 1)),
                max(1, min(20, (int) $request->query('limit', 12))),
                (string) $request->header('Authorization', '')
            );
        });
    }

    public function orders(Request $request)
    {
        return $this->proxy(function () use ($request) {
            return $this->client->orders(
                max(1, (int) $request->query('page', 1)),
                max(1, min(50, (int) $request->query('limit', 20))),
                (int) $request->query('order_state', 1)
            );
        });
    }

    public function receiveCoupon(Request $request)
    {
        return $this->proxy(function () use ($request) {
            $activityId = max(0, (int) $request->input('activity_id', 0));
            $couponId = max(0, (int) $request->input('coupon_id', 0));
            if ($couponId === 0) {
                return ['status'=>422,'body'=>['message'=>'缺少优惠券编号']];
            }
            return $this->client->receiveCoupon(
                $activityId,
                $couponId,
                (string) $request->header('Authorization', '')
            );
        });
    }

    public function couponProducts(Request $request)
    {
        return $this->proxy(function () use ($request) {
            $couponId = max(0, (int) $request->query('coupon_id', 0));
            if ($couponId === 0) {
                return ['status' => 422, 'body' => ['message' => '缺少优惠券编号']];
            }
            return $this->client->couponProducts(
                $couponId,
                max(1, (int) $request->query('page', 1)),
                max(1, min(50, (int) $request->query('limit', 20))),
                (string) $request->header('Authorization', '')
            );
        });
    }

    public function recommendProducts(Request $request)
    {
        return $this->proxy(function () use ($request) {
            $categoryId = max(0, (int) $request->query('category_id', 0));
            if ($categoryId === 0) {
                return ['status' => 422, 'body' => ['message' => '缺少分类编号']];
            }
            return $this->client->recommendProducts(
                $categoryId,
                max(1, (int) $request->query('page', 1)),
                max(1, min(20, (int) $request->query('limit', 12))),
                (string) $request->header('Authorization', '')
            );
        });
    }

    private function proxy(callable $callback)
    {
        try {
            $result = $callback();
            return response()->json($result['body'], (int) $result['status']);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
