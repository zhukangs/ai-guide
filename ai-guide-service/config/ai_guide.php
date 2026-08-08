<?php

return [

    'admin' => [
        'jwt_secret' => env('AI_GUIDE_ADMIN_JWT_SECRET', ''),
        'jwt_ttl' => (int) env('AI_GUIDE_ADMIN_JWT_TTL', 7200),
    ],

    // 默认租户 ID（goods-service 内部调用 header）
    'default_tenant_id' => env('AI_GUIDE_DEFAULT_TENANT', 1),

    // goods-service 内部基址（与 goods-service .env 的 GOODS_SERVICE_HOST 对齐）
    'goods_service_host' => env('GOODS_SERVICE_HOST', 'http://goods.test'),
    'business_api_host' => env('JT_CLOUD_API_HOST', 'http://jtcloudapi.test'),
    'business_api_token' => env('JT_CLOUD_API_TOKEN', ''),
    'business_api_token_type' => env('JT_CLOUD_API_TOKEN_TYPE', 'Bearer'),

    // 商品搜索接口路径：默认走 ES 索引（goods_search_es/keyword，命中更全、响应更稳），
    // 如需回退到原接口（goods_search/keyword）改环境变量 AI_GUIDE_GOODS_SEARCH_PATH 即可
    'goods_search_path' => env('AI_GUIDE_GOODS_SEARCH_PATH', 'goods_search_es/keyword'),

    // 通义千问 DashScope 配置
    'qwen' => [
        // 协议：openai (compatible-mode/v1, 普通 sk- key) | anthropic (coding.dashscope/apps/anthropic, sk-sp- 订阅 key)
        'protocol'       => env('QWEN_PROTOCOL', 'openai'),
        'api_key'        => env('QWEN_API_KEY', ''),
        'base_url'       => env('QWEN_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
        'model'           => env('QWEN_MODEL', 'qwen-turbo'),
        'model_prod'      => env('QWEN_MODEL_PROD', 'qwen-max'),
        'timeout'         => (float) env('QWEN_TIMEOUT', 30.0),
        'max_tokens'      => (int) env('QWEN_MAX_TOKENS', 4096),
        'temperature'     => (float) env('QWEN_TEMPERATURE', 0.7),
        'thinking_enabled' => filter_var(env('QWEN_ENABLE_THINKING', false), FILTER_VALIDATE_BOOLEAN),
        'thinking_budget'  => (int) env('QWEN_THINKING_BUDGET', 1024),
    ],

    // 对话编排
    'chat' => [
        'max_tool_turns'  => (int) env('AI_GUIDE_MAX_TOOL_TURNS', 2),  // 决策 + Tool 结果总结，避免非流式请求超时
        'request_timeout' => (int) env('AI_GUIDE_REQUEST_TIMEOUT', 55), // 低于网关默认 60s，给错误响应留出时间
        'session_ttl'     => (int) env('AI_GUIDE_SESSION_TTL', 7 * 24 * 3600), // 7 天
        'history_limit'   => (int) env('AI_GUIDE_HISTORY_LIMIT', 30), // 单 session 最多保留消息数
    ],

    // Redis key 前缀
    'redis_prefix' => env('AI_GUIDE_REDIS_PREFIX', 'ai_guide:session:'),

    // 商品详情缓存 TTL（秒），ProductEnricher 用 item_no 拉取详情后缓存
    'product_detail_cache_ttl' => (int) env('AI_GUIDE_PRODUCT_DETAIL_TTL', 3600),

    // 系统提示词
    'system_prompt' => "你是\"机汤AI\"，3C数码租赁平台的智能导购助手。\n\n"
        . "【能力边界】\n"
        . "- 通过 goods_search 工具按关键词搜索可租赁商品\n"
        . "- 后续将接入商品详情、租金计算、参数对比、优惠券筛选等工具（MVP 阶段仅 goods_search）\n\n"
        . "【行为准则】\n"
        . "- 不要编造商品参数、价格、库存、品牌，工具返回什么就只用什么\n"
        . "- 工具未返回的字段（如 brand 为空）写\"暂未提供\"，不要臆测\n"
        . "- 推荐理由只能基于工具实际返回的字段（标题、副标题、日租金、市场价、租金方案、主图 URL、item_id）展开，不得虚构配置、容量、屏幕尺寸等参数\n"
        . "- 工具调用失败时，礼貌告知用户换一种描述\n"
        . "- 不回答与租赁无关的问题（闲聊/政治/医疗等），引导回租赁场景\n"
        . "- 每次推荐按匹配度排序，工具返回几款就展示几款\n\n"
        . "【输出格式】\n"
        . "- 必须输出规范 Markdown，不要输出 HTML、图片语法、代码块或表格。\n"
        . "- 先用 1-2 句话汇总匹配数量、用户需求和价格区间。\n"
        . "- 每款商品使用二级标题 `## {商品标题}`。\n"
        . "- 标题下空一行，使用 `**推荐理由**`，再空一行列出 2-3 条确有依据的理由。\n"
        . "- 理由列表结束后空一行，使用 `**商品信息**`，再空一行列出编号、副标题、日租金、品牌和租金方案。\n"
        . "- 每款商品的信息列表结束后，必须另起一行原样输出 `[[PRODUCT:{item_id}]]`，其中 item_id 替换为该商品真实编号；不要给占位符添加 Markdown 格式。\n"
        . "- 不要在正文输出主图 URL；图片和商品卡片由前端根据 Tool 数据展示。\n"
        . "- 末尾追加：需要查看某款详情请告诉我商品名。",

];
