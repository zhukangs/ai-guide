<?php

namespace App\Providers;

use App\Services\AiGuide\ChatOrchestrator;
use App\Services\AiGuide\BusinessApiClient;
use App\Services\AiGuide\AdminJwtService;
use App\Services\AiGuide\RuntimeConfigService;
use App\Services\AiGuide\ProductEnricher;
use App\Services\AiGuide\ModelClients\ChatClient;
use App\Services\AiGuide\Tools\GoodsSearchTool;
use App\Services\AiGuide\Tools\CouponRecommendationTool;
use App\Services\AiGuide\Tools\ToolRegistry;
use GuzzleHttp\Client;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register()
    {
        // 1. HTTP 客户端（单例,复用连接池）
        $this->app->singleton(Client::class, function ($app) {
            return new Client([
                'connect_timeout' => 2.0,
                'timeout'         => 30.0,
                'http_errors'     => true,
            ]);
        });

        // 2. Tool 注册表
        $this->app->singleton(ToolRegistry::class, function ($app) {
            $registry = new ToolRegistry();
            $registry->register($app->make(GoodsSearchTool::class));
            $registry->register($app->make(CouponRecommendationTool::class));
            return $registry;
        });

        $this->app->singleton(GoodsSearchTool::class, function ($app) {
            return new GoodsSearchTool(
                $app->make(Client::class),
                config('ai_guide.business_api_host', 'http://jtcloudapi.test'),
                (int) config('ai_guide.default_tenant_id', 1),
                $app->make(ProductEnricher::class)
            );
        });

        $this->app->singleton(BusinessApiClient::class, function ($app) {
            return new BusinessApiClient(
                $app->make(Client::class),
                (string) config('ai_guide.business_api_host', 'http://jtcloudapi.test'),
                (string) config('ai_guide.business_api_token', ''),
                (string) config('ai_guide.business_api_token_type', 'Bearer'),
                (int) config('ai_guide.default_tenant_id', 1)
            );
        });

        // 商品数据增强层：单数据源 jt-cloud-api /goods/api/v2/sku 拿全部数据，重建 context
        $this->app->singleton(ProductEnricher::class, function ($app) {
            return new ProductEnricher(
                $app->make(Client::class),
                $this->getRedisConnection(),
                (string) config('ai_guide.business_api_host', 'http://jtcloudapi.test'),
                (int) config('ai_guide.default_tenant_id', 1),
                (int) config('ai_guide.product_detail_cache_ttl', 3600)
            );
        });

        $this->app->singleton(AdminJwtService::class, function ($app) {
            return new AdminJwtService(
                (string) config('ai_guide.admin.jwt_secret', ''),
                (int) config('ai_guide.admin.jwt_ttl', 7200)
            );
        });

        // 3. 通义千问客户端
        $this->app->singleton(ChatClient::class, function ($app) {
            return new ChatClient(
                $app->make(Client::class),
                (string) config('ai_guide.qwen.api_key', ''),
                (string) config('ai_guide.qwen.base_url', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
                (string) config('ai_guide.qwen.model', 'qwen-turbo'),
                (float) config('ai_guide.qwen.timeout', 30.0),
                (int) config('ai_guide.qwen.max_tokens', 2048),
                (float) config('ai_guide.qwen.temperature', 0.7),
                (string) config('ai_guide.qwen.protocol', 'openai'),
                (bool) config('ai_guide.qwen.thinking_enabled', false),
                (int) config('ai_guide.qwen.thinking_budget', 1024)
            );
        });

        // 4. 对话编排
        $this->app->singleton(ChatOrchestrator::class, function ($app) {
            return new ChatOrchestrator(
                $app->make(ChatClient::class),
                $app->make(ToolRegistry::class),
                $this->getRedisConnection(),
                (string) config('ai_guide.system_prompt', ''),
                (int) config('ai_guide.chat.max_tool_turns', 2),
                (int) config('ai_guide.chat.session_ttl', 604800),
                (int) config('ai_guide.chat.history_limit', 30),
                (string) config('ai_guide.redis_prefix', 'ai_guide:session:'),
                $app->make(RuntimeConfigService::class)
            );
        });
    }

    public function boot()
    {
        //
    }

    /**
     * 兼容 predis / phpredis 两种扩展,统一返回 Redis 连接
     */
    private function getRedisConnection()
    {
        try {
            return \Illuminate\Support\Facades\Redis::connection('default');
        } catch (\Throwable $e) {
            throw new RuntimeException(
                'Redis 连接失败,请检查 REDIS_HOST/PORT 配置与扩展状态：' . $e->getMessage(),
                0,
                $e
            );
        }
    }
}
