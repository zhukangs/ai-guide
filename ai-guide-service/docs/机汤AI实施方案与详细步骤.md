# "机汤AI" 智能导购助手 - 实施步骤与详细方案

> 基于 `goods-service` 代码仓库（Laravel 6 + 模块化）现状调研，输出可直接落地的 MVP 实施方案。

---

## 一、总体判断与架构选型

### 1.1 现状摘要

- **技术栈**：Laravel 6.20 + `nwidart/laravel-modules`，`/goods/v{n}/m` 前台接口、`/goods/v{n}` 后台接口。
  - PHP 版本：`^7.2.5|^8.0`
  - MySQL 版本：与 goods-service 对齐（建议直接复用同一 RDS 实例或同版本部署）
  - 扩展依赖：redis、mongodb、amqp(rabbitmq)、elasticsearch、guzzle
- **鉴权**：内部服务，无统一 token，依赖 header `tenant_id`。对外通过上层网关代理。
- **搜索**：仍是 MySQL LIKE（`title/simple_title/search_tags`），ES 通路（`goods_item_search` 索引）已搭好但未上线。
- **优惠券**：本仓库无独立表，通过 `CouponService` 远程调 `cloud-api` 的 `/goods/api/v2/price_by_coupons`。

### 1.2 关键结论

> **现有接口 80% 可直接调用，无需改业务代码。** 我们只需在 goods-service 之外搭一个 AI 编排层，把现有 HTTP 接口包装成 Tool 给大模型调用。
>
> **版本对齐原则**：`ai-guide-service` 的 PHP、Laravel、Guzzle、Redis/AMQP 扩展版本必须与 goods-service 完全一致，以便复用同一套线上运行环境（PHP-FPM 镜像、MySQL 客户端、Redis 客户端、部署 CI 流程），降低运维成本与不兼容风险。

### 1.3 架构选型

推荐**独立新服务 `ai-guide-service`**，而非在 goods-service 里加模块（版本与 goods-service 完全对齐：Laravel 6.20 + PHP 7.4/8.0）：

| 维度 | 独立新服务（推荐） | 在 goods-service 加模块 |
|------|------------------|----------------------|
| 职责边界 | AI 编排与业务解耦 | 业务与 AI 混在一起 |
| 扩展性 | 易接入优惠券、订单、知识库等后续服务 | 限于 goods-service |
| 故障隔离 | AI 服务挂不影响商品交易 | 同进程互相影响 |
| 技术栈 | PHP 7.4/8.0 + Laravel 6.20（与 goods-service 一致） | 一致 |
| 部署 | 独立容器，独立扩缩容 | 随 goods-service |

**语言选择**：PHP 8 + Laravel（与 goods-service 一致，复用 CodeStyle/依赖包；通义千问、文心一言均提供 HTTP API，PHP 可直接调）。

```
┌─────────────────────────────────────────────────────────────┐
│              ai-guide-service (PHP/Laravel, 新建)           │
│  ┌──────────────────────────────────────────────────────┐  │
│  │  对话编排层 (ChatOrchestrator)                          │  │
│  │  - 意图识别 / 多轮上下文 / Tool 调度 / 结果聚合          │  │
│  └──────────────┬───────────────────────────────────────┘  │
│                 │ function calling 协议                       │
│  ┌──────────────▼───────────────────────────────┐           │
│  │  Tool 注册表 (ToolRegistry)                    │           │
│  └──┬─────┬─────┬─────┬─────┬─────┬──────────┘           │
│     │     │     │     │     │     │                          │
│  ┌──▼─┐ ┌▼───┐ ┌▼───┐ ┌▼───┐ ┌▼───┐ ┌▼────┐                │
│  │商品 │ │详情│ │分类│ │租金│ │对比│ │优惠券│               │
│  │搜索│ │查询│ │树  │ │计算│ │工具│ │筛选 │                │
│  └─┬──┘ └─┬──┘ └─┬──┘ └─┬──┘ └─┬──┘ └─┬───┘                │
│    │HTTP  │HTTP  │HTTP  │HTTP  │HTTP  │HTTP                  │
└────┼─────┼─────┼─────┼─────┼─────┼──────────────────────────┘
     ▼     ▼     ▼     ▼     ▼     ▼
  goods-service  cloud-api (优惠券)
```

---

## 二、实施步骤（8 周路线图）

### Phase 1：工具封装与可调用清单（第 1-2 周）

**目标**：把现有 HTTP 接口包装成 LLM 可调用的 Tool，输出 Tool 接口规范 + 上线至少 5 个核心 Tool。

**步骤**：

1. **新建 `ai-guide-service` 仓库**，骨架 **Laravel 6.20 + PHP 7.4/8.0**（与 goods-service 严格对齐，确保线上 PHP / MySQL / 扩展版本一致），目录结构：
   ```
   app/
   ├── Http/Controllers/Api/
   │   └── ChatController.php           # 对话入口
   ├── Services/
   │   ├── ChatOrchestrator.php         # 编排核心
   │   ├── ModelClients/
   │   │   ├── ChatClient.php           # 通用 LLM 客户端(OpenAI/Anthropic 双协议)
   │   │   └── ErnieClient.php          # 文心一言（备选）
   │   └── Tools/
   │       ├── ToolInterface.php
   │       ├── GoodsSearchTool.php
   │       ├── GoodsDetailTool.php
   │       ├── CategoryTreeTool.php
   │       ├── RentPriceTool.php
   │       ├── GoodsCompareTool.php
   │       └── CouponApplicableTool.php
   └── config/ai_guide.php              # 模型 key / goods-service base url
   ```

2. **配置 goods-service base URL**（从 `.env` 读 `GOODS_SERVICE_HOST`）。

3. **实现 Tool 接口规范**（统一 schema，方便 LLM function calling）：
   ```php
   interface ToolInterface {
       public function name(): string;           // 如 "goods_search"
       public function description(): string;     // 给 LLM 看的功能描述
       public function parameters(): array;       // JSON Schema 入参定义
       public function invoke(array $args): array; // 实际调用，返回 LLM 可读结果
   }
   ```

4. **封装第一批 Tool**（直接透传现有接口，零业务改动）：

| Tool 名 | 复用接口 | 入参（LLM 侧） | 返回精简字段 |
|--------|---------|---------------|------------|
| `goods_search` | `POST /goods/v3/m/items/search_keyword` | `keyword`, `page`, `limit` | `item_id`, `title`, `brand_name`, `sale_price_daily`(分→元), `main_pic`, `cid_path` |
| `goods_detail` | `GET /goods/v3/m/items/detail` | `item_id` | `title`, `skus`(规格+库存), `attributes`(参数), `rent_plans`, `with_insurance` |
| `category_tree` | `POST /goods/v3/m/shop_categories/by_pid` | `pid`(可选) | `id`, `name`, `children` |
| `rent_price` | `POST /goods/v2/m/items/goods_rent_prices` | `item_id` | `rent_plans`[{`period`, `daily_price`, `deposit`, `total`}] |
| `goods_compare` | `GET /goods/v2/m/items/rent_compare_search` + `POST /goods/v2/m/items/performance_goods` | `keyword` 或 `sku_no` | 同款不同成色的租金差 |
| `coupon_applicable` | `POST /goods/v2/m/items/by_coupon` | `apply_type`, `apply_range`, `page`, `limit` | 可用商品列表 |

5. **Tool 层做 3 件事**（关键设计）：
   - **字段精简投影**：现有接口返回 `basic_attr/sku_attr/rent_attr` 等 JSON，对 LLM 是噪声，Tool 层只保留必要字段（降低 token 成本、避免误导模型）。
   - **强制分页**：默认 `limit=5`，上限 `limit=20`，避免返回过长列表。
   - **价格单位归一**：goods-service 用"分"，Tool 层统一转成"元"并附带货币符号，避免 LLM 误读。
   - **失败兜底**：接口超时/空结果时返回结构化错误而非抛异常（让 LLM 知道"工具调用失败，请改述需求"）。

**产出**：6 个 Tool 上线，`POST /ai/v1/chat` 接口能回显 Tool 列表。

---

### Phase 2：大模型接入与 Tool-Use 联调（第 3-4 周）

**目标**：接入通义千问（主）+ 文心一言（备），跑通 function calling 全链路。

**步骤**：

1. **模型选型**
   - 主：通义千问 `qwen-max`（function calling 支持好、中文强）
   - 备：文心一言 `ERNIE-4.0-8K`（合规备选）
   - 开发期用 `qwen-turbo`（成本 1/10，迭代快）

2. **Prompt 工程**（系统提示词核心要素）：
   ```
   你是"机汤AI"，3C数码租赁平台的智能导购助手。
   
   你的能力边界：
   - 通过 goods_search 工具搜索商品（关键词检索）
   - 通过 goods_detail 工具查询商品详情
   - 通过 rent_price 工具查询租金与租期方案
   - 通过 goods_compare 工具对比同款不同成色的租金
   - 通过 coupon_applicable 工具查询优惠券可用商品
   
   你不能做的事：
   - 不要编造商品参数、价格、库存
   - 不知道答案时必须调用工具，不要瞎答
   - 不回答与租赁无关的问题（闲聊/政治/医疗等），礼貌引导回租赁场景
   
   推荐规范：
   - 每次推荐 3-5 款商品，按匹配度排序
   - 必须说明：租金（日/月）、租期方案、免押条件（芝麻信用 600 分以上）
   - 推荐理由要结合用户画像（用途/预算/偏好）
   ```

3. **多轮上下文管理**
   - 用 Redis 存 `session_id → message_history`（最多保留最近 10 轮）
   - 超过窗口时用 `qwen` 的 long context（128K）或主动总结

4. **Tool 调用循环**（核心代码逻辑）：
   ```php
   // 伪代码
   public function chat(string $sessionId, string $userMessage): StreamResponse {
       $history = $this->loadHistory($sessionId);
       $history[] = ['role' => 'user', 'content' => $userMessage];
       
       $maxTurns = 5;  // 单轮最多 5 次工具调用，避免死循环
       for ($turn = 0; $turn < $maxTurns; $turn++) {
           $response = $this->qwen->chatWithTools($history, $this->toolRegistry->schemas());
           
           if (!$response->hasToolCalls()) {
               $history[] = ['role' => 'assistant', 'content' => $response->content];
               break;  // 模型给出最终回答
           }
           
           foreach ($response->toolCalls as $call) {
               $result = $this->toolRegistry->invoke($call->name, $call->args);
               $history[] = ['role' => 'tool', 'tool_call_id' => $call->id, 'content' => json_encode($result, JSON_UNESCAPED_UNICODE)];
           }
       }
       
       $this->saveHistory($sessionId, $history);
       return $response->content;
   }
   ```

5. **联调验证**：准备 20 个典型 query 测试用例（见第六节），跑通"搜索→详情→租金→推荐"全链路。

**产出**：`POST /ai/v1/chat` 接口对"想租一台适合办公的笔记本"能返回 3-5 款带租金的推荐。

---

### Phase 3：MVP 上线单场景 Demo（第 5-6 周）

**目标**：单场景（笔记本用途推荐）对话 Demo 可演示。

**步骤**：

1. **前端最小化**：单页 H5，输入框 + 气泡消息流（不接 app 主流程，独立 Demo 链接）。
2. **流式输出**：用 SSE（Server-Sent Events）实现打字机效果，首字延迟控制在 1.5s 内。
3. **推荐结果卡片化**：商品 id → 卡片（图+标题+月租价+按钮"去下单"），点击跳商品详情页。
4. **埋点**：记录 `session_id`, `user_query`, `tool_calls`, `final_response`, `latency_ms`，供 Phase 4 分析。

**产出**：可演示的 Demo URL，单场景对话流畅跑通。

---

### Phase 4：数据驱动迭代与场景扩展（第 7-8 周）

**目标**：基于真实对话数据优化 prompt、补充场景、申请扩容。

**步骤**：

1. **数据分析**：
   - 统计 Tool 调用命中率、空结果率、超时率
   - 分析 LLM 误判意图的 case（应调 search 却调 detail 等）
   - 挖掘高频 query 模式，补充 prompt few-shot

2. **场景扩展**（从笔记本扩展到手机/相机/游戏机）：
   - 增加场景化 prompt 模板
   - 评估是否需要补充 Tool（如"按用途筛选"——目前 `search_keyword` 是关键词检索，不是语义检索，可能需要 Tool 层加一层同义词归一）

3. **评估指标对齐**：
   - 推荐成功率（人工标注：推荐的前 3 款中是否有用户最终下单的）
   - 首字延迟 P99 < 1.5s
   - 单次对话成本 < 0.05 元（用 turbo 模型）

**产出**：3 个品类场景上线 + 数据周报模板。

---

## 三、Tool 接口规范详细设计

### 3.1 统一 Tool Schema（给 LLM 看的 function 定义）

```json
{
  "name": "goods_search",
  "description": "通过关键词搜索可租赁的 3C 数码商品。适合用户给出模糊需求（如'适合办公的轻薄本'）时使用。",
  "parameters": {
    "type": "object",
    "properties": {
      "keyword": {
        "type": "string",
        "description": "搜索关键词，从用户消息中提取核心商品词"
      },
      "page": {
        "type": "integer",
        "default": 1,
        "description": "页码，默认第 1 页"
      },
      "limit": {
        "type": "integer",
        "default": 5,
        "maximum": 20,
        "description": "每页数量，默认 5"
      }
    },
    "required": ["keyword"]
  }
}
```

### 3.2 Tool 返回值规范

统一返回结构（避免 LLM 解析歧义）：

```json
{
  "success": true,
  "data": [...],
  "total": 128,
  "message": "找到 128 款相关商品，已返回前 5 款"
}
```

失败时：

```json
{
  "success": false,
  "data": [],
  "message": "搜索超时，请换一个关键词重试"
}
```

### 3.3 关键 Tool 实现示例（PHP）

```php
class GoodsSearchTool implements ToolInterface
{
    public function __construct(
        private HttpClient $http,
        private string $goodsServiceHost
    ) {}

    public function name(): string { return 'goods_search'; }

    public function description(): string {
        return '通过关键词搜索可租赁商品，适合用户给出模糊需求时使用';
    }

    public function parameters(): array {
        return [
            'type' => 'object',
            'properties' => [
                'keyword' => ['type' => 'string', 'description' => '搜索关键词'],
                'page'    => ['type' => 'integer', 'default' => 1],
                'limit'   => ['type' => 'integer', 'default' => 5, 'maximum' => 20],
            ],
            'required' => ['keyword'],
        ];
    }

    public function invoke(array $args): array
    {
        try {
            $resp = $this->http->post(
                $this->goodsServiceHost . '/goods/v3/m/items/search_keyword',
                [
                    'json' => [
                        'keyword'    => $args['keyword'],
                        'page'       => $args['page'] ?? 1,
                        'limit'      => min($args['limit'] ?? 5, 20),
                        'tenant_id'  => $args['tenant_id'] ?? config('ai_guide.default_tenant'),
                    ],
                    'timeout' => 3.0,
                ]
            );

            $items = $resp['data']['list'] ?? [];
            
            // 字段精简投影 + 价格分→元
            $simplified = array_map(fn($i) => [
                'item_id'      => $i['item_no'],
                'title'        => $i['title'],
                'brand'        => $i['brand_name'] ?? '',
                'daily_price'  => round(($i['sale_price_daily'] ?? 0) / 100, 2),
                'main_pic'     => $i['main_pic'] ?? '',
                'category'     => $i['cid_path'] ?? '',
            ], $items);

            return [
                'success' => true,
                'data'    => $simplified,
                'total'   => $resp['data']['total'] ?? count($simplified),
                'message' => sprintf('找到 %d 款相关商品，已返回前 %d 款', $resp['data']['total'] ?? 0, count($simplified)),
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'data'    => [],
                'message' => '商品搜索失败：' . $e->getMessage(),
            ];
        }
    }
}
```

---

## 四、对话编排层（ChatOrchestrator）关键设计

### 4.1 单轮对话上限

- 最多 5 次 Tool 调用（避免死循环 / 成本失控）
- 单次 Tool 超时 3s，整体对话超时 30s

### 4.2 上下文管理

```php
// Redis 存储结构
key: ai_guide:session:{session_id}
value: [
  ['role' => 'system', 'content' => '...'],
  ['role' => 'user', 'content' => '想租办公本'],
  ['role' => 'assistant', 'tool_calls' => [...]],
  ['role' => 'tool', 'tool_call_id' => 'xxx', 'content' => '...'],
  ['role' => 'assistant', 'content' => '为您推荐以下 3 款...'],
]
ttl: 7 days
max_length: 30 messages  // 超过则触发 summary
```

### 4.3 流式输出

用 SSE 推送三类事件：
- `tool_calling`：告诉前端"正在调用 XX 工具"
- `tool_result`：工具返回结果（前端可折叠显示）
- `token`：模型的最终回答 token 流

---

## 五、技术栈与依赖确认

### 5.1 ai-guide-service 技术选型

| 组件 | 选型 | 说明 |
|------|------|------|
| 语言/框架 | PHP 7.4 或 8.0 + Laravel 6.20 | **与 goods-service 严格对齐**：PHP 版本、MySQL 版本、扩展（redis/mongodb/amqp/elasticsearch）均保持一致，避免线上环境不兼容 |
| HTTP 客户端 | Guzzle 7（goods-service 已用 Guzzle 6/7） | 对齐版本，避免双 Guzzle 共存 |
| LLM SDK | 直接 HTTP 调用通义千问 DashScope API | 不引入第三方 SDK，规避 PHP 版本最低要求冲突 |
| 缓存/会话 | Redis（与 goods-service 同集群，predis 扩展对齐） | 存对话历史 |
| 队列 | RabbitMQ（与 goods-service 同集群，php-amqp 扩展对齐） | 异步落库对话日志 |
| 监控 | 现有日志系统 + 自建简易面板 | Phase 4 用 |

### 5.2 通义千问 API 准备清单

需要申请 / 确认：
- [ ] 阿里云账号开通 DashScope，申请 API Key
- [ ] `qwen-max` / `qwen-turbo` 模型权限（默认开通）
- [ ] 月度调用预算（初期 100 万 token，约 ¥500-1000）
- [ ] function calling 接入文档（参考 https://help.aliyun.com/zh/dashscope/developer-reference）

---

## 六、典型测试用例（20 个，Phase 2 联调用）

### 场景 1：模糊用途推荐
1. 想租一台适合办公的笔记本，预算 100 元/月
2. 想租一台能拍 vlog 的手机
3. 想租一台能跑 AI 模型的高性能笔记本
4. 学生党想租一台打游戏的本，预算 80 元/月

### 场景 2：参数对比
5. iPhone 15 Pro 和 15 Pro Max 租金差多少
6. 同款 ThinkPad X1 不同成色的租金对比
7. MacBook Air M2 vs M3 哪个划算

### 场景 3：规则咨询
8. 芝麻信用多少分可以免押
9. 续租怎么计价
10. 退租时设备有损坏怎么办

### 场景 4：优惠券场景
11. 我有一张满 100 减 20 的券，能用在哪些商品
12. 这款笔记本能用新人券吗

### 场景 5：多轮对话
13. （多轮）推荐办公本 → 预算加到 200 → 换更好的
14. （多轮）推荐 iPhone 15 → 问问免押 → 问问租期

### 场景 6：边界与拒答
15. 帮我推荐一台相机（应有商品库覆盖）
16. 帮我写一首诗（应礼貌拒答并引导回租赁）
17. 今天的新闻有哪些（应礼貌拒答）
18. 这款商品能便宜点吗（应引导至优惠券 Tool 而非自己编价格）

### 场景 7：异常处理
19. 搜一个商品库不存在的关键词（如"特斯拉"）
20. Tool 调用超时的兜底回答

---

## 七、风险与应对

| 风险 | 影响 | 应对 |
|------|------|------|
| 搜索仍是 MySQL LIKE，召回率低 | 模糊需求（"适合办公"）召回不准 | Tool 层加同义词归一映射表（"办公本" → "轻薄本/商务本"），中长期推 ES 索引上线 |
| 现有接口返回字段冗余 | token 消耗大、模型易误读 | Tool 层做字段精简投影 + 价格单位归一 |
| LLM 编造商品参数 | 用户信任度受损 | prompt 强约束 + 推荐结果必须挂 `item_id`，前端跳详情页验证 |
| Tool 调用死循环 | 成本失控 | 单轮最多 5 次调用 + 超时熔断 |
| 通义千问服务波动 | 用户体验差 | 文心一言热备切换；缓存高频 query 答案（如规则类问答） |
| 跨部门数据权限 | 阻塞进度 | 提前申请商品库只读账号 + cloud-api 优惠券查询权限 |

---

## 八、立即可执行的 Day-1 动作清单

> 看完文档就能动手的 5 件事：

1. **新建 `ai-guide-service` 仓库**，与 goods-service 严格版本对齐：
   ```bash
   # 推荐：直接 clone goods-service 的 composer.json，删掉业务模块只保留框架骨架，
   # 这样 PHP / Laravel / Guzzle / predis / php-amqp 等所有依赖版本完全一致
   composer create-project laravel/laravel ai-guide-service "6.20.*"
   # 然后从 goods-service/composer.json 复制 require 段，确保 php: ^7.2.5|^8.0
   ```
2. **配通义千问 API Key**，先用 `qwen-turbo` 跑通一个最简单的 function calling 例子（官方文档有 demo）
3. **手写 1 个 Tool（`goods_search`）**，按第 3.3 节代码模板实现，postman 直接调通 goods-service
4. **打通链路**：用 curl 调 `POST /ai/v1/chat`，问"想租办公本"，验证模型确实调用了 `goods_search` 工具
5. **把第 6 节的 20 个测试用例做成脚本**，Phase 2 联调时自动跑

---

## 九、关键文件路径参考（goods-service 侧）

调研中已确认的源码位置，封装 Tool 时直接对照：

| 用途 | 文件路径 |
|------|---------|
| 前台路由 V3 | `routes/goods_m_api_v3.php` |
| 前台路由 V2 | `routes/goods_m_api_v2.php` |
| 商品搜索实现 | `app/Services/V3/Mobile/ItemService.php` (`getGoodsByKeyword`) |
| 商品详情编排 | `app/Services/V3/Mobile/ItemDetailService.php` (`detail`) |
| 租金/性价比对比 | `app/Services/V2/Mobile/ItemService.php` (`rentCompareSearch`, `getCostPerformanceGoods`) |
| 优惠券代理 | `app/Services/V2/CouponService.php` (`getGoodsPriceByCoupon`) |
| ES 通路（待上线） | `app/Services/ElasticsearchService.php` + `Search/SearchIndexDocBuilder.php` |
| 商品模型 | `app/Models/GoodsItem.php` |

---

## 十、H5 前端落地方案

### 10.1 仓库组织结论

推荐新建独立仓库 **`ai-guide-h5`**，不要直接放进当前 `ai-guide-service/resources/js`。

| 方案 | 结论 | 原因 |
|------|------|------|
| 独立前端仓库 `ai-guide-h5` | **推荐** | 前后端可独立发布、回滚和扩容；H5 可使用 Vue 3/Vite/TypeScript 现代工具链；后续可嵌入 App、微信或支付宝 WebView；不会受 Laravel 6 + Mix 5 老构建链约束 |
| 当前仓库增加 `frontend/` | 仅适合 1-2 周一次性 Demo | 启动快，但 CI、依赖、版本和发布职责会逐渐混杂；前端改动也会触发后端仓库发布流程 |
| 直接写进 `resources/js` | 不推荐 | 当前工程只有 Laravel Mix 5 基础骨架，不适合承载独立 H5 的路由、状态管理、多环境和测试体系 |

本地开发时两个仓库放在同一个父目录即可：

```text
code/php/
├── ai-guide-service/    # Laravel API、LLM 编排、Tool 调用、会话存储
└── ai-guide-h5/         # Vue H5、交互、展示、埋点
```

生产环境保持同域访问，建议由网关/Nginx 统一暴露：

```text
https://ai.example.com/              -> ai-guide-h5 静态文件
https://ai.example.com/ai/v1/*       -> ai-guide-service
```

同域部署可以避免浏览器 CORS、Cookie 和 SSE 跨域问题。若开发环境必须跨域，由 Vite dev server 将 `/ai` 代理到 Laravel，不要把后端真实地址硬编码到业务代码。

### 10.2 推荐前端技术栈

| 类别 | 选型 | 说明 |
|------|------|------|
| 框架 | Vue 3 + Vite + TypeScript | 适合移动 H5，构建快，类型可约束接口协议 |
| 路由 | Vue Router | 首屏、对话历史等页面扩展时使用；MVP 仍可只有一个路由 |
| 状态 | Pinia | 管理 session、消息流、发送状态和推荐结果 |
| 请求 | 原生 `fetch` | JSON 和 SSE 流都能统一处理；POST 流式响应不使用原生 `EventSource` |
| 样式 | CSS Variables + scoped CSS | 先按截图实现轻量视觉规范，不必为 MVP 引入重型 UI 框架 |
| 富文本 | markdown-it，并限制允许标签 | 模型文本只负责段落、标题、列表；商品卡片必须由结构化数据渲染 |
| 图标 | lucide-vue-next | 输入、语音、返回、刷新等通用图标保持一致 |
| 测试 | Vitest + Playwright | 覆盖消息状态机、接口解析和移动端关键路径 |

若团队已有 React 技术栈，可等价替换为 React + Vite；仓库边界和接口设计不变。MVP 不建议一开始上 uni-app，除非已经明确需要同时发布原生小程序，而不是仅在小程序 WebView 中打开 H5。

### 10.3 从参考截图提炼的 MVP 页面范围

截图表达的是同一个单页应用的不同状态，而不是多个独立页面：

1. **欢迎态**：标题、助手形象、欢迎文案、3-4 个推荐问题、快捷功能入口、固定输入区。
2. **请求中**：展示“理解需求 / 搜索商品 / 生成推荐”等真实进度；只能显示后端实际发生的步骤，不能伪造“全网搜索”。
3. **回答态**：流式文字、可折叠的分析过程、商品推荐卡片、继续追问和“更多推荐”。
4. **异常态**：网络错误、服务繁忙、无商品结果、请求超时、用户主动停止，并提供重试。
5. **会话态**：刷新后恢复 `session_id`；支持新建会话。历史会话列表不作为第一版阻塞项。

底部输入栏需要处理 iOS Safe Area、软键盘顶起、长文本自动增高、发送中禁用重复提交。语音按钮第一版可以隐藏或仅做能力检测，不能放一个不可用的装饰按钮。

### 10.4 前后端职责边界

```text
H5                                  ai-guide-service
用户输入 --------------------------> 参数校验、会话与鉴权
                                     LLM 编排、Tool 调用
文字增量 <-------------------------- token/delta 事件
进度状态 <-------------------------- phase 事件
商品卡片 <-------------------------- product 结构化事件
完成/错误 <------------------------- done/error 事件
点击商品 --------------------------> 业务商品详情 H5 或 App Deeplink
```

关键原则：

- H5 不直接调用 `goods-service`，也不持有 `tenant_id`、模型 Key 或内部服务地址。
- 后端返回可展示的结构化商品字段，前端不从模型 Markdown 中用正则提取标题、价格和图片。
- `tool_calls` 是内部调试数据，生产接口默认不向普通用户暴露完整参数和原始结果。
- 商品卡片中的价格、图片、标签和跳转链接必须来自 Tool 结果；模型只生成推荐解释。
- 前端不得渲染模型返回的任意 HTML，避免 XSS。

### 10.5 接口现状与必须补齐的协议

当前已经可用：

```http
POST /ai/v1/chat
Content-Type: application/json

{"message":"想租一台办公笔记本","session_id":"可选"}
```

现有响应只有 `reply`、`tool_calls` 和 `turns`，可以先完成非流式 Demo，但不足以稳定还原截图中的商品卡片和分析进度。建议分两步演进：

**第一步：结构化 JSON（先跑通 H5）**

```json
{
  "request_id": "req_xxx",
  "session_id": "uuid",
  "message": {
    "id": "msg_xxx",
    "role": "assistant",
    "content": "根据你的办公需求，为你推荐以下商品。"
  },
  "products": [
    {
      "item_id": 123,
      "title": "商品标题",
      "image_url": "https://...",
      "daily_price": "5.55",
      "currency": "CNY",
      "rent_period_text": "180天起租",
      "tags": ["可续租", "租期质保"],
      "detail_url": "https://...",
      "reason": "适合日常办公"
    }
  ],
  "suggestions": ["预算再低一点", "对比前两款", "查看免押规则"],
  "usage": {"turns": 2},
  "error": null
}
```

**第二步：POST 流式响应（体验完善）**

新增 `POST /ai/v1/chat/stream`，响应 `Content-Type: text/event-stream`。事件协议保持稳定：

```text
event: meta
data: {"request_id":"req_xxx","session_id":"uuid","message_id":"msg_xxx"}

event: phase
data: {"code":"searching_products","label":"正在挑选合适的商品"}

event: delta
data: {"content":"根据你的需求"}

event: product
data: {"item_id":123,"title":"商品标题","daily_price":"5.55","image_url":"https://..."}

event: suggestions
data: {"items":["预算再低一点","对比前两款"]}

event: done
data: {"finish_reason":"stop"}
```

异常使用 `event: error`，同时包含稳定的业务错误码，例如 `CHAT_TIMEOUT`、`MODEL_UNAVAILABLE`、`GOODS_UNAVAILABLE`。前端按事件类型更新状态，不依赖中文文案判断流程。

说明：当前 `POST /ai/v1/chat` 是普通 JSON，并未实现 SSE；文档前文 4.3 节描述的是目标设计，不代表现有代码已经具备该能力。

### 10.6 前端建议目录

```text
ai-guide-h5/
├── src/
│   ├── api/chat.ts
│   ├── assets/
│   ├── components/
│   │   ├── ChatComposer.vue
│   │   ├── MessageList.vue
│   │   ├── ProductCard.vue
│   │   ├── ProgressPanel.vue
│   │   └── SuggestionList.vue
│   ├── composables/useChatStream.ts
│   ├── stores/chat.ts
│   ├── types/chat.ts
│   ├── views/ChatView.vue
│   ├── App.vue
│   └── main.ts
├── tests/
├── .env.development
├── .env.production
├── vite.config.ts
└── package.json
```

`session_id` 可存 `localStorage`，但用户身份和访问令牌应沿用宿主 App/平台现有鉴权方式，不能把长期敏感 Token 放在 URL 中。入口 URL 可以接受一次性业务参数，例如 `source`、`tenant`、`item_id`，由网关或后端校验后再使用。

### 10.7 可立即执行的前端步骤

1. 创建 `ai-guide-h5` 独立仓库，初始化 Vue 3 + Vite + TypeScript，确定 Node LTS 版本并提交 lockfile。
2. 先用静态数据实现欢迎态、请求中、回答态和异常态，按 375px/390px/430px 移动视口验收。
3. 封装 `POST /ai/v1/chat`，跑通真实会话；在 SSE 完成前用 loading 状态承接等待，不模拟逐字输出。
4. 后端将商品数据从调试用 `tool_calls` 提升为稳定的顶层 `products` DTO，补 `request_id`、错误码和商品跳转地址。
5. 完成 `POST /ai/v1/chat/stream` 后，前端切换到流式解析，并补充停止生成、断线提示和重试。
6. 网关配置 H5 与 `/ai/v1/*` 同域；增加限流、鉴权、请求日志和敏感信息脱敏。
7. 用 Playwright 在 iPhone SE、iPhone 14、常见 Android 尺寸验证软键盘、Safe Area、长回答滚动和固定输入栏。

### 10.8 第一版验收标准

- 首屏、回答页和商品卡片在 320-430px 宽度无横向滚动、遮挡或文字溢出。
- 用户连续点击发送不会产生重复请求；离开页面时能取消未完成请求。
- 同一 `session_id` 能连续追问，新建会话可清除上下文。
- 商品价格和跳转目标与 Tool 返回一致，前端不展示模型虚构的业务字段。
- 接口超时、模型不可用、商品为空和网络断开均有明确可恢复状态。
- 生产环境不暴露模型 Key、内部 goods-service 地址、原始 Tool 调试数据和堆栈信息。
- 埋点至少包含 `request_id`、`session_id`、首包耗时、总耗时、错误码、商品曝光和商品点击；日志不得记录用户敏感信息。
