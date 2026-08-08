# 机汤AI - 技术架构文档

> 本文档详细说明机汤AI 的系统架构、核心工作流程、模型与 Service 之间的交互逻辑，以及关键技术实现细节。

---

## 一、系统总览

### 1.1 技术栈

| 层 | 技术选型 | 说明 |
|----|---------|------|
| H5 对话端 | Vue 3 + Vite + TypeScript + markdown-it 14 | 移动端单页应用，无路由无状态库 |
| 管理后台 | Vue 3 + Arco Design + Pinia + ECharts | 独立前端应用，JWT 鉴权 |
| 后端服务 | PHP 8 / Laravel 6 + Guzzle + Redis + MySQL | 单体服务，SSE 流式输出 |
| 大模型 | GLM-5.2（火山方舟 Anthropic 协议）/ 通义千问（DashScope OpenAI 协议） | 双协议热切换，运行时配置 |
| 通信 | SSE（Server-Sent Events） | 8 种事件类型，逐字推送 |

### 1.2 系统架构图

```
┌─────────────────────────────────────────────────────────────┐
│                        用户侧                                │
│  ┌──────────────────┐         ┌──────────────────┐          │
│  │   H5 对话端       │         │   管理后台        │          │
│  │   (Vue 3)        │         │   (Vue 3)        │          │
│  │  对话/租金试算/   │         │  配置/提示词/     │          │
│  │  商品记录/我的     │         │  会话/看板        │          │
│  └────────┬─────────┘         └────────┬─────────┘          │
└───────────┼────────────────────────────┼────────────────────┘
            │ /ai/v1/*                    │ /ai/admin/v1/*
            │ (SSE + REST)                │ (REST + JWT)
            ▼                             ▼
┌─────────────────────────────────────────────────────────────┐
│                  ai-guide-service (Laravel)                  │
│                                                             │
│  ┌──────────┐ ┌──────────┐ ┌──────────┐ ┌──────────────┐    │
│  │ChatCtrl  │ │Business  │ │Feedback  │ │UserProfile   │    │
│  │(SSE 流式)│ │Controller│ │Controller│ │Controller    │    │
│  └────┬─────┘ └────┬─────┘ └──────────┘ │(资料+商品记录)│    │
│       │            │                     └──────────────┘    │
│  ┌────▼────────────────────────────────────────────────┐     │
│  │              ChatOrchestrator（对话编排）             │     │
│  │  ┌─────────┐ ┌──────────┐ ┌───────────────────┐     │     │
│  │  │历史管理  │ │提示词管理 │ │ Tool-Use 循环     │     │     │
│  │  │(Redis)  │ │(DB+缓存) │ │ (max 6 轮)       │     │     │
│  │  └─────────┘ └──────────┘ └───────┬───────────┘     │     │
│  └─────────────────────────────────────┼───────────────┘     │
│         ┌──────────────────────────────┼─────────────┐      │
│  ┌──────▼──────┐              ┌────────▼───────┐             │
│  │  ChatClient  │              │  ToolRegistry   │             │
│  │  双协议适配   │              │  GoodsSearch   │             │
│  │  + Think/DSML│              │  CouponRecommend│             │
│  │  流式过滤器   │              │  Tool           │             │
│  └──────┬───────┘              └────────┬───────┘             │
│  ┌──────▼──────────────────────────────▼───────────┐          │
│  │              ProductEnricher                     │          │
│  │         商品数据增强层（Redis 缓存）              │          │
│  └──────────────────────┬──────────────────────────┘          │
│  ┌──────────────────────┴──────────────────────────┐          │
│  │     BusinessApiClient / ConversationRecordService│         │
│  │     (业务API代理 + 对话+商品记录持久化)            │         │
│  └──────────────────────┬──────────────────────────┘          │
└─────────────────────────┼─────────────────────────────────────┘
                          │
              ┌───────────▼──────────┐    ┌───────────────┐
              │     大模型 API        │    │ 公司业务 API    │
              │  GLM-5.2 / Qwen      │    │ 商品/优惠券    │
              └──────────────────────┘    └───────────────┘
```

---

## 二、核心工作流程：从用户发消息到流式输出

### 2.1 全链路时序图

```
用户          H5(Vue3)       ChatController    ChatOrchestrator    ChatClient      大模型API
 │               │                │                  │                  │               │
 │  输入消息      │                │                  │                  │               │
 │──────────────>│                │                  │                  │               │
 │               │ POST /stream   │                  │                  │               │
 │               │───────────────>│                  │                  │               │
 │               │                │ validateMessage  │                  │               │
 │               │                │ enrichProducts   │                  │               │
 │               │                │ (ProductEnricher)│                  │               │
 │               │                │                  │                  │               │
 │               │ SSE 连接建立    │                  │                  │               │
 │               │<───────────────│                  │                  │               │
 │               │ event: meta    │                  │                  │               │
 │               │ (session_id)   │                  │                  │               │
 │               │                │                  │                  │               │
 │               │                │ chat() 调用      │                  │               │
 │               │                │─────────────────>│                  │               │
 │               │                │                  │ loadHistory      │               │
 │               │                │                  │ (Redis)          │               │
 │               │                │                  │                  │               │
 │               │ event: stage   │                  │                  │               │
 │               │ (analyzing)    │<─────────────────│                  │               │
 │               │                │                  │                  │               │
 │               │                │                  │ chatWithTools()  │               │
 │               │                │                  │─────────────────>│               │
 │               │                │                  │                  │ POST (stream) │
 │               │                │                  │                  │──────────────>│
 │               │                │                  │                  │               │
 │               │                │                  │                  │  SSE stream   │
 │               │                │                  │                  │<──────────────│
 │               │                │                  │                  │               │
 │               │ event: thinking│                  │ onThinking       │               │
 │               │ (思考增量)      │<─────────────────│<─────────────────│               │
 │               │                │                  │                  │               │
 │               │ event: thinking_done              │ onThinkingDone   │               │
 │               │<─────────────────│<─────────────────│<────────────────│               │
 │               │                │                  │                  │               │
 │               │ event: stage   │                  │                  │               │
 │               │ (composing)    │                  │                  │               │
 │               │                │                  │                  │               │
 │               │ event: delta   │                  │ onDelta          │               │
 │               │ (文本增量)      │<─────────────────│<─────────────────│               │
 │               │ (逐字推送...)   │                  │                  │               │
 │               │                │                  │                  │               │
 │               │                │                  │ 有 tool_calls?   │               │
 │               │                │                  │        │         │               │
 │               │                │                  │        ▼ YES     │               │
 │               │ event: stage   │                  │ ToolRegistry     │               │
 │               │ (searching)    │<─────────────────│ .invoke()        │               │
 │               │                │                  │   │              │               │
 │               │                │                  │   ▼              │               │
 │               │                │                  │ GoodsSearchTool  │               │
 │               │                │                  │   .invoke()      │               │
 │               │                │                  │   │              │               │
 │               │                │                  │   ▼              │               │
 │               │                │                  │ ProductEnricher  │               │
 │               │                │                  │ .enrichItem()    │               │
 │               │                │                  │ (缓存/详情接口)   │               │
 │               │                │                  │   │              │               │
 │               │ event: products│                  │ onProducts       │               │
 │               │ (商品卡片)      │<─────────────────│<─┘               │               │
 │               │                │                  │                  │               │
 │               │                │                  │ 回填工具结果      │               │
 │               │                │                  │ 下一轮 chatWithTools              │
 │               │                │                  │─────────────────>│ POST (stream) │
 │               │                │                  │                  │──────────────>│
 │               │                │                  │                  │               │
 │               │ event: delta   │                  │ onDelta          │               │
 │               │ (正文逐字...)   │<─────────────────│<─────────────────│               │
 │               │                │                  │                  │               │
 │               │ event: stage   │                  │                  │               │
 │               │ (completed)    │<─────────────────│                  │               │
 │               │ event: result  │                  │                  │               │
 │               │ (结构化结果)    │<─────────────────│                  │               │
 │               │ event: done    │                  │                  │               │
 │               │<───────────────│                  │                  │               │
 │  渲染完成      │                │                  │                  │               │
 │<──────────────│                │                  │                  │               │
```

### 2.2 前端阶段：消息发送与 SSE 消费

#### 2.2.1 消息提交 (`App.vue` submit 函数)

用户点击发送后，`submit()` 执行以下流程：

```
1. 组装 payload（根据场景）：
   - 普通对话：{ message, session_id, client_id }
   - 商品咨询：{ ..., attached_product, prompt_name:'商品咨询', interaction_type:'consult' }
   - 商品对比：{ ..., attached_product:[a,b], prompt_name:'商品对比', interaction_type:'compare' }
   - 租金试算：{ ..., attached_product, prompt_name:'租金试算', interaction_type:'consult' }
   - 商品推荐：{ ..., prompt_name:'商品推荐', interaction_type:'recommendation' }
   - 优惠活动：{ ..., prompt_name:'优惠活动' }

   租金试算的两种触发路径：
   a) 快捷入口面板（rent-calculator）：
      BusinessPanel mode='rent' → 4 固定推荐位选品 → submit('帮我试算…', product, {promptName:'租金试算', interactionType:'consult'})
   b) 商品记录二次入口：
      "我的"面板 → 商品记录 tab → 点击商品 → 操作面板「租金试算」→ submit(同上)

2. 推送两条消息到 messages 数组：
   - 用户消息（不可变）：{ role:'user', content, products:seedProducts }
   - AI 消息（reactive 占位）：{ role:'assistant', content:'', streamStage:'analyzing', ... }

3. 创建打字机渲染器 createStreamRenderer()
4. 创建 AbortController
5. 调用 streamChatMessage(payload, handlers, signal)
```

**关键设计**：AI 消息使用 `reactive()` 包裹（非普通 push），因为后续流式过程中需要嵌套修改 `content`/`streamStage`/`products`/`reasoning` 等属性，必须深度响应式才能驱动模板更新。

#### 2.2.2 SSE 消费 (`chat.ts` streamChatMessage)

不使用 `EventSource`（不支持 POST body），改用 `fetch + ReadableStream`：

```typescript
const response = await fetch(`${API_BASE}/ai/v1/chat/stream`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream' },
  body: JSON.stringify(payload),
  signal,  // AbortSignal，支持用户中断
})

const reader = response.body!.getReader()
const decoder = new TextDecoder()
let buffer = ''

while (true) {
  const { value, done } = await reader.read()
  buffer += decoder.decode(value, { stream: !done }).replace(/\r\n/g, '\n')
  
  // SSE 块以 \n\n 分隔，逐块解析
  let boundary = buffer.indexOf('\n\n')
  while (boundary >= 0) {
    dispatch(buffer.slice(0, boundary))  // 解析并分发事件
    buffer = buffer.slice(boundary + 2)
    boundary = buffer.indexOf('\n\n')
  }
  if (done) break
}
```

每个 SSE 块解析为 `event:` + `data:` 两部分，按事件类型分发到对应 handler：

| 事件 | 触发的前端行为 |
|------|--------------|
| `meta` | 保存 session_id 到 localStorage |
| `stage` | 更新 `streamStage`，驱动进度条 UI（analyzing→searching→composing→completed）。`searching` 时取消思考停止定时器（模型搜索后可能继续思考）；`composing` 时调度 800ms 防抖停止；`completed` 时立即收尾 |
| `thinking` | `cancelReasoningStop()` 取消待执行的停止定时器，若 `reasoningDone` 已为 true 则重置为 false 重新启动转圈，`reasoningRenderer.enqueue(chunk)` 入思考打字机队列 |
| `thinking_done` | `scheduleReasoningStop()`：不立即收起，而是启动 800ms 防抖定时器，若期间无新 `thinking`/`searching` 事件才真正标记 `reasoningDone=true` |
| `delta` | 首次 delta 时 `scheduleReasoningStop()`（正文到达意味着思考结束），`streamRenderer.enqueue(chunk)` 入打字机队列 |
| `products` | 合并到 `assistantMessage.products`，去重，推荐场景限 3 个 |
| `result` | 暂存到 `finalResponse`，流式结束后用 `finalResponse.reply` 覆盖 `rawAssistantContent`（后端 `ensureProductMarkers()` 补的 `[[PRODUCT:]]` 标记通过此字段到达前端），再经 `visibleCompareReply()` 清理后渲染 |
| `error` | 抛出异常，进入 catch 处理 |

**思考停止防抖（Multi-round Thinking Fix）**：模型在 Tool-Use 循环中可能多轮思考（turn 0 思考 → 搜索商品 → turn 1 继续思考），但 `onThinkingDone` 仅在 turn 0 触发。若直接在 `thinking_done` 时停止转圈，turn 1 的思考增量到达时转圈已停，用户体验异常。解决方案：

```typescript
let reasoningStopTimer: number | null = null
const scheduleReasoningStop = () => {
  if (reasoningStopTimer !== null) window.clearTimeout(reasoningStopTimer)
  reasoningStopTimer = window.setTimeout(() => {
    reasoningStopTimer = null
    void reasoningRenderer.finish().then(() => { assistantMessage.reasoningDone = true })
  }, 800)  // 800ms 防抖：等待是否还有后续思考
}
const cancelReasoningStop = () => {
  if (reasoningStopTimer !== null) { window.clearTimeout(reasoningStopTimer); reasoningStopTimer = null }
}
```

三个取消时机：`onThinking`（新思考增量到达 → 重启转圈）、`onStage('searching')`（进入搜索阶段 → 模型搜索后可能继续思考）、`catch/finally`（异常或中断 → 清理定时器）。

**result 事件中的 reply 覆盖**：流式过程中，后端通过 `ensureProductMarkers()` 给存储回复补的 `[[PRODUCT:]]` 标记无法通过 `delta` 事件到达前端（delta 是模型实时输出，补标发生在流式结束后）。因此 `result` 事件携带完整 `reply` 字段，前端在流式结束后用它覆盖 `rawAssistantContent`，确保刷新页面和历史回看时商品卡片完整渲染。

#### 2.2.3 打字机渲染器 (`createStreamRenderer`)

将 SSE 到达的文本 chunk 拆分为单字符入队，以 24ms 间隔批量出队，制造平滑打字效果：

```typescript
function createStreamRenderer(append: (chunk: string) => void) {
  const queue: string[] = []
  let timer: number | null = null
  let finished = false
  let finishPromise: Promise<void> | null = null
  let resolveFinished: (() => void) | null = null

  timer = window.setInterval(() => {
    if (!queue.length) return
    const batchSize = queue.length > 120 ? 4 : 2  // 积压超 120 字符时加速
    append(queue.splice(0, batchSize).join(''))
    // 队列排空且已标记 finish → 完成 Promise
    if (finished && queue.length === 0 && resolveFinished) {
      resolveFinished()
      resolveFinished = null
    }
  }, 24)

  return {
    enqueue(chunk: string) {
      // 关键：finish 后又收到新内容（如多轮思考的 turn 1），
      // 必须重置 finish 状态，否则新内容无法触发新的 finish Promise
      if (finished && finishPromise) {
        finished = false
        finishPromise = null
        resolveFinished = null
      }
      queue.push(...Array.from(chunk))
      start()
    },
    finish(): Promise<void> {
      // 缓存 Promise：多次调用返回同一个，避免 resolveFinished 被覆盖
      if (finishPromise) return finishPromise
      finished = true
      if (!queue.length) { stopTimer(); finishPromise = Promise.resolve(); return finishPromise }
      finishPromise = new Promise<void>((resolve) => { resolveFinished = resolve; start() })
      return finishPromise
    },
    cancel() { stopTimer(); queue.length = 0; resolveFinished?.(); resolveFinished = null; finishPromise = null; finished = false },
  }
}
```

**设计要点**：
- **打字机节流**：将视觉节奏与 SSE 到达频率解耦。即使后端一次性推送 500 字，前端也以 24ms/2字符 的节奏逐字显示。积压超过 120 字符时自动加速到 4 字符/tick，避免长回复等待过久。
- **finishPromise 缓存**：多个调用方（`scheduleReasoningStop` 的 `.then()`、`onStage('completed')`）可能同时调 `finish()`，若每次都创建新 Promise，先调用的 `.then()` 永远不会触发。缓存 `finishPromise` 确保所有调用方等待同一个 Promise。
- **enqueue 后重置 finish 状态**：多轮思考场景中，turn 0 的 `finish()` 完成后，turn 1 的思考增量通过 `onThinking → enqueue` 到达。若 `finished` 仍为 true，新内容入队后无法触发新的 finish Promise，导致后续 `scheduleReasoningStop` 的 `.then()` 不触发。`enqueue` 时检测 `finished && finishPromise` 并重置，保证后续 `finish()` 能创建新 Promise。

### 2.3 后端阶段：请求接收与商品数据增强

#### 2.3.1 请求校验与归一化 (`ChatController`)

`stream()` 方法接收请求后：

```
1. set_time_limit(55)  // 低于网关 60s，给错误响应留时间
2. validateMessage():
   - message: 必填，trim，≤500 字
   - session_id: 可选，空则自动生成 UUID
   - client_id: 可选，8-64 位字母数字
   - prompt_name: 可选，trim，≤128 字
   - interaction_type: 枚举 ['','consult','compare','recommendation']
   - attached_product: normalizeAttachedProducts() 归一化
     - 兼容单对象和数组
     - 每条需有 item_id + title
     - 最多 6 条
     - 透传 context/image_url/daily_price/tags/condition/memory/color/item_no 等字段
3. enrichProducts(): 商品数据增强（见 2.3.2）
4. response()->stream(): 建立 SSE 连接
```

SSE 响应头：
```
Content-Type: text/event-stream; charset=UTF-8
Cache-Control: no-cache, no-transform
Connection: keep-alive
X-Accel-Buffering: no  // 关键：禁止 Nginx 缓冲，确保逐字推送
```

#### 2.3.2 商品数据增强 (`ProductEnricher`)

**这是系统的数据核心**。前端列表接口只返回薄数据（日租金），AI 无法做精确分析。ProductEnricher 在请求进入编排前，用 `item_no` 调商品详情接口拿完整数据：

```
enrichProducts() 调用时机：
  - interaction_type = 'consult'（商品咨询/租金试算）→ ✅ enrich
  - interaction_type = 'compare'（商品对比）         → ✅ enrich
  - interaction_type = 'recommendation'（商品推荐）  → ❌ 跳过（走工具链路）
```

**enrichBatch 流程**（咨询/对比/租金试算场景）：

```
对每个 attached_product:
  ├─ 有 item_no?
  │   ├─ YES → fetchDetail(item_no)
  │   │         ├─ 查 Redis 缓存 (key: ai_guide:product_detail:{item_no}, TTL 1h)
  │   │         ├─ 缓存命中 → 返回缓存
  │   │         └─ 缓存未命中 → GET {goods_service_host}/goods/v2/m/items/detail?item_no=X
  │   │                          └─ 缓存写入 Redis
  │   │         → parseDetail(): 从 variations[0] 提取价格体系 + 规格 + 租期
  │   │         → buildContext(): 重建 context 字符串
  │   │         → 回填 condition/memory/color/tags/daily_price 等字段
  │   │         → 覆盖 product['context']
  │   └─ NO → 降级：保留前端原始数据
  └─ enrich 失败 → 降级：保留前端原始数据（不阻断对话）
```

**enrichItem 流程**（商品推荐场景，在 GoodsSearchTool 内调用）：

搜索结果返回后，对每个商品的 `item_no` 调 `enrichItem()`，返回结构化数据（不重建 context，AI 自行组织推荐语），补充：`condition`/`specs`/`period_price`/`rent_number`/`rent_desc`/`official_price`/`insurance_price`/`buyout_price`/`stock_num`/`rent_count`。

**增强前后对比**：

| context 字段 | 增强前（前端列表接口） | 增强后（详情接口） |
|-------------|---------------------|-------------------|
| 日租金 | day_price 13.27 | sale_price_daily 13.46 |
| 每期租金 | ❌ | period_price 404 |
| 期数 | ❌ | rent_number 12 |
| 租期模式 | ❌ | rent_desc "到期归还/可续租" |
| 官方售价 | ❌ | official_price 6499 |
| 保险费 | ❌ | insurance_price 299 |
| 买断价 | ❌ | buyout_price 3500 |
| 成色 | ❌ | "全新" |
| 规格 | ❌ | "全网通、12+256G、曜石黑" |

### 2.4 编排阶段：Tool-Use 循环

#### 2.4.1 编排初始化 (`ChatOrchestrator.chat`)

```
1. 发送 stage:analyzing
2. 读取 RuntimeConfig（30s 缓存）：
   - thinking_enabled（深度思考开关）
   - model/protocol/api_key/base_url（模型连接配置）
   - max_tokens（最大输出 Token，默认 4096，范围 256-8192，后台可调）
   - temperature（温度，默认 0.7，范围 0-2，后台可调）
   - max_tool_turns（工具轮次上限，默认 2，范围 1-6）
3. 配置 ChatClient（运行时覆盖模型参数）：
   - configure(model, protocol, api_key, base_url)
   - setThinkingEnabled(thinking_enabled)
   - setMaxTokens(max_tokens) — 覆盖 .env 默认值，不同场景可精细调优
   - setTemperature(temperature) — 两种协议均生效（Anthropic 协议此前缺失，已补全）
4. 组装系统提示词：
   - RuntimeConfig.systemPrompt() → 数据库已发布的提示词版本
   - 命名提示词覆盖：若 prompt_name 指定，加载对应已发布提示词替换
   - 思考开启时追加【思考语言】引导中文思考
   - 商品推荐/对比场景追加【重要：协议标记】强制每款商品输出 [[PRODUCT:]] 标记
   - 租金试算场景追加【重要：已指定商品】避免模型追问商品
   - 商品对比场景追加【重要：已注入对比商品数据】避免重复搜索
5. 注入商品上下文：
   - 把 enrich 后的 context 前缀【咨询商品】/【对比商品】/【租金试算商品】拼到用户消息前
   - 用户可见消息（visibleUserMessage）保持不变，模型看到的是增强后的 userMessage
   - 两者分别存储：content=可见、model_content=模型实际看到
6. 加载 Redis 历史（key: ai_guide:session:{session_id}）
   - 始终替换 history[0] 的 system 消息为当前提示词（避免旧提示词残留）
   - 追加用户消息（含 model_content 和 metadata）
   - trimBrokenToolPairs()：清理截断后头部不完整的 tool_call/tool_result 配对，
     防止孤立 tool_result 触发 API 400 错误（历史会话自愈）
7. 思考安全过滤：检测提示词结构化小节标题（【能力边界】等），命中则停止下发；
   正常推理内容实时透传，不缓冲不截断
8. 商品对比场景过滤 goods_search 工具（数据已由 ProductEnricher 注入，
   避免模型浪费轮次搜索薄数据）
```

#### 2.4.2 Tool-Use 循环（核心）

```
for turn = 0 to max_tool_turns (含):
│
├─ availableTools = (turn < max_tool_turns) ? tools : []
│  └─ 最后一轮禁用工具，强制模型输出正文
│
├─ response = ChatClient.chatWithTools(
│     modelHistory,      // 历史消息（model_content 替换 content，去掉 metadata）
│     availableTools,    // 工具 schema（OpenAI 格式）
│     stream=true,       // 流式
│     onDelta,           // 文本增量回调
│     onThinking,        // 思考增量回调
│     onThinkingDone     // 思考结束回调（仅 turn 0）
│  )
│
├─ 记录模型调用（token 用量、耗时、finish_reason）
│
├─ response 有 tool_calls?
│   ├─ YES:
│   │   ├─ 追加 assistant 消息（含 tool_calls + thinking_blocks）到历史
│   │   ├─ 发送 stage:searching
│   │   ├─ 商品推荐/对比场景：强制 goods_search arguments limit=3（控制回复长度）
│   │   ├─ 对每个 tool_call:
│   │   │   ├─ ToolRegistry.invoke(name, arguments)
│   │   │   │   └─ GoodsSearchTool:
│   │   │   │       ├─ GET /goods/api/v2/goods_search/keyword
│   │   │   │       ├─ 精简结果为结构化字段
│   │   │   │       └─ ProductEnricher.enrichItem() 补全详情（缓存）
│   │   │   ├─ onProducts(products)  // 触发 SSE products 事件（仅 goods_search）
│   │   │   └─ 追加 role:tool 消息（工具结果 JSON）到历史
│   │   └─ 继续下一轮循环
│   │
│   └─ NO:
│       ├─ 追加 assistant 消息到历史（含 thinking_blocks 若开启思考）
│       └─ break（循环结束）
│
└─ 循环结束（reply 为空时发送兜底消息）
```

**关键设计**：
- `max_tool_turns=2` 时循环运行 3 次（turn 0,1,2），其中 turn 0-1 允许工具调用，turn 2 禁用工具强制输出正文。这避免了工具调用次数耗尽后模型返回空内容的问题。
- **thinking_blocks 透传**：开启深度思考时，Anthropic 协议要求后续轮次原样回传 thinking block（含 signature）。每轮 assistant 消息都携带 `thinking_blocks` 字段，`toAnthropicMessages()` 转换时重建为 Anthropic 格式。
- **goods_search 结果限量**：商品推荐/对比场景强制 `page=1, limit=3`，控制 token 消耗和回复长度，保持正文与商品卡片一致。

#### 2.4.3 流式增量转发

模型 SSE 流的每个事件通过多层过滤器链转发到前端。文本 delta 在到达 `$onDelta` 前经过两个流式过滤器：

```
大模型 SSE 流
    │
    ▼ fgets() 逐行读取（StreamHandler，非 cURL）
ChatClient.postSse()
    │
    ├─ text delta → createThinkFilter()     ← 思考标签过滤器
    │                  │  拦截 imd...if else 标签（模型可能将推理以标签
    │                  │  包裹在 text_delta 中输出）
    │                  │  ├─ 标签内内容 → 重定向到 onThinking + 触发 onThinkingDone
    │                  │  └─ 标签外文本 → 透传给下一层
    │                  ▼
    │                createDsmlFilter()     ← DSML 标记过滤器
    │                  │  拦截 <｜｜DSML｜｜tool_calls> 标记（DeepSeek 模型
    │                  │  偶尔以文本输出工具调用而非标准 tool_use 块）
    │                  │  ├─ DSML 块内容 → 缓冲，不透传
    │                  │  └─ 非 DSML 文本 → 透传给 $onDelta
    │                  ▼
    │                $onDelta(chunk)
    │                  │
    │                  ▼ orchestrator $streamDelta 包装
    │                  │  （首次文本时发送 stage:composing）
    │                  ▼
    │                  │ ChatController $send('delta', {content:chunk})
    │                  │
    │                  ▼ SSE: event: delta\ndata: {"content":"..."}
    │                  │
    │                  ▼ H5: streamRenderer.enqueue(chunk) → 打字机渲染
    │
    ├─ reasoning delta → onThinking(chunk)
    │                      │
    │                      ▼ 安全过滤（检测提示词结构化标题泄露）
    │                      ▼ ChatController $send('thinking', {content:chunk})
    │                      ▼ SSE: event: thinking
    │                      ▼ H5: reasoningRenderer.enqueue(chunk) → 思考卡渲染
    │
    ├─ thinking→text/tool_use 转换 → onThinkingDone()
    │                          ▼ SSE: event: thinking_done
    │                          ▼ H5: scheduleReasoningStop()（800ms 防抖）
    │
    └─ tool_use delta → 累积 arguments JSON
```

**流式过滤器设计要点**：

- **Think 过滤器（`createThinkFilter`）**：部分模型（如 glm-5.2）不遵循 Anthropic thinking 协议，而是将推理内容以 `imd...if else` 标签包裹在普通 `text_delta` 中输出。若不拦截，思考内容会直接出现在正文里。过滤器检测开/闭标签的跨 chunk 碎片，将标签内内容重定向到 `onThinking` 回调并触发 `onThinkingDone`，标签外文本透传给下一层。
- **DSML 过滤器（`createDsmlFilter`）**：DeepSeek 系模型偶尔不使用标准 `tool_use` 块，而是以 DSML（DeepSeek Markup Language）标记 `<｜｜DSML｜｜tool_calls>` 将工具调用输出为文本。过滤器拦截这些标记，防止原始 DSML 透传到前端。完整 DSML 块在流式结束后由 `extractDsmlToolCalls()` 从最终文本中解析为工具调用。
- **过滤器链顺序**：`text_delta → thinkFilter → dsmlFilter → onDelta`。先剥离思考标签，再过滤 DSML 标记，最后才到达前端。两层过滤器共享同一套跨 chunk 前缀碎片检测策略。
- **兜底清理**：流式过滤器可能因 `max_tokens` 截断而遗留未闭合标签。流结束后对完整文本再执行一次 `stripThinkTags()` + `extractDsmlToolCalls()`，确保最终文本干净。

**为什么用 `fgets()` 而非 cURL**：cURL 会缓冲整个响应体直到连接关闭，导致所有 delta 一次性到达。`Guzzle StreamHandler + fgets()` 逐行读取 socket，每个 SSE 事件到达即处理即转发，实现真正的逐字流式。

**HTTP 4xx/5xx 错误处理**：StreamHandler 不会因 4xx/5xx 自动抛异常（`http_errors` 中间件对自定义 handler 生效不完整）。`postSse()` 手动检查状态码 ≥400，读取错误响应体并抛出 `RuntimeException`，防止非 SSE 的 JSON 错误响应静默进入 SSE 解析导致空 content 兜底回复。

### 2.5 双协议适配

系统统一使用 OpenAI 格式的消息结构，内部根据 `protocol` 配置转换为对应协议：

#### 2.5.1 OpenAI Compatible 协议

```
请求：POST {base_url}/chat/completions
{
  model, messages, temperature, max_tokens,
  stream: true,
  enable_thinking: true/false,
  tools: [{type:'function', function:{name,description,parameters}}],
  tool_choice: 'auto'
}

SSE 事件解析：
  delta.content          → 文本增量（经 thinkFilter → dsmlFilter → onDelta）
  delta.reasoning_content → 思考增量
  delta.tool_calls[].function.arguments → 工具参数增量（累积拼接）
  finish_reason          → stop|tool_calls|length
  usage                  → token 统计
```

**思考结束信号**：正文 delta 或 tool_call delta 到达时，若此前处于 reasoning 阶段（`reasoningActive=true`），触发 `onThinkingDone()`。流结束时若仍处于 reasoning（模型只思考无输出），兜底触发。

#### 2.5.2 Anthropic Messages 协议

```
请求：POST {base_url}/messages
{
  model, max_tokens, temperature,
  system: "系统提示词",  // 提取到顶层
  messages: [...],       // 严格 user/assistant 交替
  stream: true,
  thinking: {type:'enabled', budget_tokens:N},
  tools: [{name, description, input_schema}]
}

消息格式转换：
  OpenAI role=system → Anthropic 顶层 system 字段
  OpenAI role=tool   → Anthropic role=user + tool_result content block
  OpenAI assistant tool_calls → Anthropic tool_use content block
  assistant.thinking_blocks → Anthropic thinking content block（含 signature，后续轮次回传）
  连续相同 role → 合并为单条消息的多个 content block

SSE 事件解析：
  message_start           → 捕获 usage
  content_block_start     → 检测 text/thinking/tool_use 块类型；thinking→非thinking 转换时触发 onThinkingDone
  content_block_delta     → text_delta/thinking_delta/signature_delta/input_json_delta
  message_delta           → stop_reason + 最终 usage；若仍处于 thinking 则兜底触发 onThinkingDone
```

**thinking block 签名回传**：Anthropic 协议开启思考时，每轮 thinking block 携带 `signature` 字段，后续轮次必须原样回传（否则 API 报 400）。`signature_delta` 事件增量追加签名值，流结束后组装为 `thinking_blocks` 数组存入历史，`toAnthropicMessages()` 转换时重建为标准 thinking block。

#### 2.5.3 统一返回结构

无论哪种协议，`chatWithTools()` 返回统一结构：

```php
[
  'content'         => string,        // 正文文本（已剥离 think 标签 + DSML 标记）
  'reasoning'       => string,        // 思考内容
  'thinking_blocks' => [              // Anthropic thinking 块（含 signature，回传用）
    ['type'=>'thinking', 'thinking'=>string, 'signature'=>string],
  ],
  'tool_calls'      => [              // 工具调用（含 DSML 解析出的调用）
    ['id'=>..., 'name'=>..., 'arguments'=>array],
  ],
  'finish_reason'   => string,        // stop|tool_calls|length
  'usage'           => [...],         // token 统计（统一字段名）
]
```

**生成参数（后台可调）**：

| 参数 | 方法 | 范围 | 默认值 | 说明 |
|------|------|------|--------|------|
| `max_tokens` | `setMaxTokens()` | 32-8192 | 4096 | 单次回复最大长度。租金试算/商品对比需 3000+，普通对话 1200 足够 |
| `temperature` | `setTemperature()` | 0.0-2.0 | 0.7 | 越低越稳定（对比/试算 0.3-0.5），越高越有创意（推荐 0.7） |
| `timeout` | `setTimeout()` | 2-120 | 55 | 请求超时秒数 |

两个参数均由后台管理界面配置（`RuntimeConfigService.modelConnection()` 读取），覆盖 `.env` 默认值。`temperature` 在 OpenAI 和 Anthropic 两种协议的请求体中均已包含。

### 2.6 收尾阶段

Tool-Use 循环结束后：

```
1. followUpSuggestions(): 根据场景生成 3 条追问建议
   - 商品咨询：「这款适合短期租用吗？」「租赁时要注意哪些信息？」...
   - 商品对比：「再对比一款同价位商品」「详细说说两款差异」...
   - 租金试算：「换一款商品试算」「对比不同租期的总租金」...

2. couponCards(): 提取最后的 coupon_recommendation 工具结果
   - available 切片 3 张，owned 切片 2 张

3. ensureProductMarkers(): 后端兜底补标
   - 从 goods_search 工具结果收集 item_id => title
   - 检测已有 [[PRODUCT:id]] 标记，找出缺失的
   - 按 ## 标题 + 数字编号标题（1. / 1、）匹配商品段落
   - 在段落末尾（下一标题前）插入 [[PRODUCT:id]] 标记
   - 影响存储回复（刷新/历史回看时商品卡片完整）

4. visibleCompareReply(): 去除私有标记
   - 截断 [[COMPARE_ANALYSIS]] 及之后内容
   - 剥离 [[COMPARE_CARD]] 标记
   - 剥离末尾 JSON 代码块（```json {…} ```，模型偶尔以此格式输出结构化数据）
   - 返回用户可见的纯净文本

5. parseCompareAnalysis(): 从 [[COMPARE_ANALYSIS]] JSON 块解析结构化对比数据
   - 对比场景未输出时，generateCompareAnalysisFallback() 从 attachedProduct 兜底

6. 写入历史 metadata：suggestions + coupons
   - 更新最后一条 assistant 消息的 metadata

7. saveHistory(): 保存到 Redis
   - 超过 30 条时截断（保留 system + 最近 29 条）
   - trimBrokenToolPairs(): 截断后清理头部不完整的 tool_call/tool_result 配对
   - TTL 7 天

8. indexSession(): session_id 加入客户端 ZSet（用于历史列表）

9. 返回结果：
   {
     reply: visibleCompareReply(reply),  // 去除私有标记 + JSON 代码块
     compare_analysis: parseCompareAnalysis(reply),
     suggestions, coupons,
     tool_calls, turns,
     tool_success_count,
     model_calls: [...],  // 每轮模型调用明细
     prompt_version,
   }

10. ChatController 发送：
    - SSE stage:completed
    - SSE result（含 reply 字段，前端用它覆盖流式内容以确保商品标记完整）
    - SSE done
    - 记录 ChatMetric（指标）+ ConversationRecord（持久化）
```

---

## 三、模型与 Service 的交互逻辑

### 3.1 消息历史的双轨存储

系统对用户消息维护两份内容，解决"模型需要增强上下文，但用户不应看到"的矛盾：

```
历史消息结构（Redis）:
{
  role: 'user',
  content: "帮我试算这款商品不同租期的总租金",           // 用户可见
  model_content: "【咨询商品】商品：Pura 90 Pro Max...  // 模型实际看到
                       ...帮我试算这款商品不同租期的总租金",
  metadata: {
    interaction_type: 'consult',
    products: [{item_id, title, context, ...}]
  }
}
```

- `loadHistory()` 读取完整结构
- `modelHistory()` 发送给模型前：将 `model_content` 替换 `content`，删除 `metadata`
- 前端 `getSession()` 重放历史时：只读 `content`（用户可见版本），不暴露 `model_content`

### 3.2 系统提示词的动态组装

```
提示词优先级（从高到低）:
1. 命名提示词（prompt_name 指定）
   → AiGuidePromptVersion::where('name', $promptName)->where('status','published')->latest()
   → 例：prompt_name='租金试算' → 加载租金试算专用提示词

2. 运行时配置的活跃提示词
   → RuntimeConfigService::systemPrompt()
   → 数据库 ai_guide_configs 表的 model.active_prompt_name 指定
   → 默认 '智能导购系统提示词'

3. 配置文件 fallback
   → config('ai_guide.system_prompt')
```

**所有提示词由后台管理，无代码硬编码**。运营在后台编辑发布后，30 秒内生效（RuntimeConfig 缓存 TTL）。

### 3.3 工具调用机制

#### 3.3.1 工具注册

```php
// AppServiceProvider
$registry = new ToolRegistry();
$registry->register($app->make(GoodsSearchTool::class));
$registry->register($app->make(CouponRecommendationTool::class));
```

每个工具实现 `ToolInterface`：
- `name()`: 工具标识（如 `goods_search`）
- `description()`: 告诉模型何时使用此工具
- `parameters()`: JSON Schema 参数定义
- `invoke(array $args)`: 执行逻辑，返回 `{success, data, message}`

#### 3.3.2 工具 Schema 转换

`ToolRegistry::schemasFor($protocol)` 根据协议生成不同格式：

```
OpenAI 格式:
[{type:'function', function:{name, description, parameters: {JSON Schema}}}]

Anthropic 格式:
[{name, description, input_schema: {JSON Schema}}]
```

#### 3.3.3 工具执行与结果回填

```
模型返回 tool_calls: [{id:'call_xxx', name:'goods_search', arguments:{keyword:'vlog手机'}}]
    │
    ▼
ToolRegistry.invoke('goods_search', {keyword:'vlog手机'})
    │
    ▼ GoodsSearchTool::invoke()
    ├─ GET /goods/api/v2/goods_search/keyword?keyword=vlog手机&page=1&limit=5
    ├─ 精简结果为 {item_id, item_no, title, daily_price, main_pic, ...}
    ├─ ProductEnricher.enrichItem(item_no) 补全详情
    └─ 返回 {success:true, data:[...], total:5, message:'找到 5 款相关商品'}
    │
    ▼ 追加到历史
    {role:'tool', tool_call_id:'call_xxx', content: '{success:true, data:[...],...}'}
    │
    ▼ 下一轮模型调用时，模型看到工具结果，基于真实数据生成推荐
```

**错误处理**：工具执行失败时返回 `{success:false, message:'工具执行失败：...'}`，而非抛异常。这个失败结果会回填给模型，模型可以告知用户"换一种描述再试"。

### 3.4 ProductEnricher 在两个路径的复用

```
路径 1：attached_product 增强（咨询/对比/租金试算）
  ChatController.enrichProducts()
    → ProductEnricher.enrichBatch()
      → fetchDetail() + parseDetail() + buildContext()
      → 重建 context 字符串，回填规格字段
  适用：用户主动选中商品的场景

路径 2：搜索结果增强（商品推荐）
  GoodsSearchTool.invoke()
    → ProductEnricher.enrichItem()  // 公开方法
      → fetchDetail() + parseDetail()  // 不重建 context，返回结构化数据
      → 补全 condition/specs/period_price/official_price 等字段
  适用：AI 通过工具搜索商品的场景

两条路径共享：
  - 同一个 Redis 缓存（key: ai_guide:product_detail:{item_no}）
  - 同一个 parseDetail() 解析逻辑
  - 同一个详情接口 /goods/v2/m/items/detail
```

### 3.5 用户资料与商品记录

系统基于匿名 `client_id` 构建轻量用户体系，无需注册登录即可提供资料留存和商品记录服务。

#### 3.5.1 匿名用户标识

```
客户端首次加载：
  localStorage.getItem('ai-guide-client-id')
  ├─ 有值 → 复用
  └─ 无值 → 生成 UUID → localStorage 持久化

所有请求携带 client_id（query param 或 body field）
  - 会话历史索引：ai_guide:session:client:{clientId}:sessions
  - 用户资料关联：ai_guide_users.client_id
  - 对话记录关联：ai_guide_conversations.client_id
```

`client_id` 格式：8-64 位字母数字 + 连字符（`^[A-Za-z0-9\-]{8,64}$`），不等同于账号鉴权。

#### 3.5.2 用户资料（UserProfileController）

```
GET /ai/v1/profile?client_id=xxx
  → DB::table('ai_guide_users')->where('client_id', $clientId)->first()
  → 返回 {nickname, phone, avatar}（无记录时全 null）

POST /ai/v1/profile
  入参：client_id, nickname(≤32), phone(^1[3-9]\d{9}$)
  → updateOrInsert by client_id（upsert 语义）
  → 返回 {nickname, phone, avatar:null}

表结构（ai_guide_users）：
  id, client_id(unique), nickname(≤32), phone(≤20), avatar(255, 预留), timestamps
```

H5"我的"面板展示用户卡片（头像首字 + 昵称 + 脱敏手机号），支持在线编辑昵称和手机号。手机号中间 4 位脱敏（如 `138****5678`）。

#### 3.5.3 商品记录（products_json）

```
写入时机：ConversationRecordService.record()
  - 用户消息：存储 attached_product 归一化结果
  - AI 消息：合并 attached_product + 工具返回的 products

存储位置：ai_guide_conversation_messages.products_json (LONGTEXT)
  商品字段：item_id, title, image_url, daily_price, rent_period_text, tags, detail_url

读取：GET /ai/v1/products/history?client_id=xxx
  → 查 ai_guide_conversations.client_id → 取所有 conversation_ids
  → 查 ai_guide_conversation_messages.products_json (按 created_at 倒序)
  → PHP 侧按 item_id 去重（先到先占 = 最近优先）
  → 上限 100 条
  → 返回 {products: [...]}
```

H5"我的"面板"商品记录"tab 展示为商品列表（ProductHistory 组件），点击弹出操作面板（商品咨询 / 租金试算）。BusinessPanel 对比模式的"历史"数据源也复用此接口。

#### 3.5.4 租金试算快捷入口

```
快捷入口按钮（shortcut id=10, action_type='panel', action_value='rent-calculator'）
    │
    ▼ BusinessPanel mode='rent'
    │
    │  4 固定推荐位（Tab 切换）：
    │  ┌──────────┬──────────┬──────────┬──────────┐
    │  │ 爆款机型  │ 二手严选  │ 宅家娱乐  │ 出游神器  │
    │  │ cat=116  │ cat=117  │ cat=118  │ cat=119  │
    │  │ 口碑推荐  │ 限时特惠  │ 限时五折  │ 短租推荐  │
    │  └──────────┴──────────┴──────────┴──────────┘
    │
    │  每个推荐位：GET /ai/v1/business/recommend-products?category_id=X
    │  → BusinessApiClient::recommendProducts()
    │  → GET /goods/api/v3/cid?category_id=X&is_recommend=1
    │  → 商品列表（无限滚动分页）
    │
    │  用户选一款商品 → 点击「开始试算」
    │
    ▼ submit('帮我试算这款商品不同租期的总租金', product,
            { promptName:'租金试算', interactionType:'consult' })
    │
    ▼ POST /ai/v1/chat/stream
    │
    ▼ ChatOrchestrator
    ├─ ProductEnricher.enrichBatch() → 补全价格体系
    ├─ 注入【租金试算商品】上下文
    ├─ 追加系统提示词【重要：已指定商品】→ 不再追问
    └─ AI 输出 Markdown 租金试算表格
```

商品记录二次入口：用户在"我的"面板点击历史商品 → 操作面板「租金试算」→ 复用同一 submit 流程。

---

## 四、SSE 事件协议

### 4.1 事件类型定义

| 事件 | data 结构 | 发送时机 | 前端处理 |
|------|----------|---------|---------|
| `meta` | `{session_id}` | 连接建立后立即 | 保存 session_id |
| `stage` | `{stage:'analyzing'/'searching'/'composing'/'completed'}` | 各阶段切换 | 更新进度条；`searching` 取消思考停止防抖，`composing` 调度防抖，`completed` 立即收尾 |
| `thinking` | `{content:"..."}` | 模型思考增量（含 think 标签拦截重定向的内容） | 取消防抖定时器，重启转圈（若已停），入思考打字机队列 |
| `thinking_done` | `{}` | 思考结束（turn 0 的 thinking→text/tool_use 转换时） | 启动 800ms 防抖定时器，到期后收起思考卡 |
| `delta` | `{content:"..."}` | 模型文本增量（经 think+DSML 双层过滤） | 首次 delta 调度防抖，入正文打字机队列 |
| `products` | `{products:[...]}` | goods_search 工具返回后 | 渲染商品卡片 |
| `result` | `{session_id, content_format, reply, tool_calls, turns, compare_analysis, suggestions, coupons}` | 全部完成 | 流式结束后用 `reply` 覆盖内容（含后端补的 `[[PRODUCT:]]` 标记），再经 `visibleCompareReply()` 清理 |
| `done` | `{ok:true}` | 最后 | 标记完成 |
| `error` | `{message:"..."}` | 任何异常（含 HTTP 4xx/5xx） | 显示错误 |

### 4.2 SSE 写入机制

```php
$send = function (string $event, array $data): void {
    echo 'event: ' . $event . "\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    if (ob_get_level() > 0) {
        @ob_flush();  // 清空 PHP 输出缓冲
    }
    flush();  // 刷新系统缓冲到网络
};
```

**关键**：`X-Accel-Buffering: no` 响应头禁止 Nginx 缓冲，`ob_flush() + flush()` 确保 PHP 层立即输出。三者缺一都会导致前端一次性收到所有内容而非逐字推送。

---

## 五、消息渲染机制

### 5.1 消息分段系统

AI 回复中包含私有标记（`[[PRODUCT:id]]`、`[[COMPARE_CARD]]`、`[[COMPARE_ANALYSIS]]`），需要解析为组件渲染。`buildMessageSegments()` 将 content 拆分为有序段落：

```typescript
type MessageSegment =
  | { type: 'markdown', content: string }   // Markdown 文本段
  | { type: 'product', product: Product }    // 商品卡片段
  | { type: 'compare' }                      // 对比视图段
```

**流式安全处理**：流式输出过程中，标记可能跨 SSE chunk 到达（如先收到 `[[PROD`，下一 chunk 才收到 `UCT:123]]`）。`buildMessageSegments` 检测不完整标记并截断，避免用户看到碎片：

```typescript
// 末尾有 [ 或 [[ 开头但无 ]] 闭合 → 截断
const openMarkerAt = sourceContent.lastIndexOf('[[')
if (openMarkerAt >= 0 && sourceContent.indexOf(']]', openMarkerAt) < 0) {
  content = sourceContent.slice(0, openMarkerAt)  // 隐藏未闭合标记
}
```

### 5.2 商品卡片聚簇重排

当模型将所有 `[[PRODUCT:id]]` 标记堆在文末时，`buildClusteredProductSegments` 会根据商品标题匹配段落标题，将卡片重排到对应介绍段落后：

```
原始：商品A介绍... 商品B介绍... [[PRODUCT:A]] [[PRODUCT:B]]
重排：商品A介绍... [[PRODUCT:A]] 商品B介绍... [[PRODUCT:B]]
```

### 5.3 对比场景特殊处理

对比消息通过 `message.compare`（ComparePair）携带，content 中包含 `[[COMPARE_CARD]]` 标记：

```
content: "对比表格... 介绍A... [[PRODUCT:A]] 介绍B... [[PRODUCT:B]] [[COMPARE_CARD]] 分析..."
                                        ↓ buildMessageSegments
段落: [markdown] [product A] [markdown] [product B] [compare] [markdown]
                                                          ↓
                                              ComparisonView 组件渲染
```

`[[COMPARE_ANALYSIS]]...[[/COMPARE_ANALYSIS]]` JSON 块在流式过程中被 `visibleCompareReply()` 截断（用户不可见），流式结束后由 `parseCompareAnalysis()` 解析为结构化数据。`visibleCompareReply()` 还剥离末尾的 JSON 代码块（` ```json {…} ``` `，模型偶尔以此格式输出结构化商品数据而非使用协议标记）和孤立的 `[[COMPARE_CARD]]` 标记。

---

## 六、会话管理

### 6.1 Redis 存储结构

```
Key: ai_guide:session:{session_id}
Type: String (JSON array)
Value: [
  {role:'system', content:'系统提示词'},
  {role:'user', content:'可见消息', model_content:'模型消息', metadata:{...}},
  {role:'assistant', content:'AI回复', metadata:{...}},
  {role:'user', ...},
  ...
]
TTL: 7 天 (604800 秒)
上限: 30 条（超出截断，保留 system + 最近 29 条）

Key: ai_guide:session:client:{clientId}:sessions
Type: Sorted Set
Score: timestamp
Member: session_id
用途: 客户端历史会话列表
TTL: 7 天
```

### 6.2 历史会话恢复

`getSession()` 从 Redis 读取历史，重建前端可展示的消息列表：
- `loadHistory()` 先调 `trimBrokenToolPairs()` 清理孤立 tool 消息（历史会话自愈）
- 跳过 `role=tool` 和含 `tool_calls` 的 assistant 消息（工具调用是中间过程，不展示）
- 从 `metadata.products` 恢复商品卡片
- 从 `metadata` 恢复 compare pair（对比场景取 products[0] 和 [1]）
- 应用 `visibleCompareReply()` 去除私有标记 + JSON 代码块
- 恢复 suggestions 和 coupons

### 6.3 MySQL 持久化结构

```
ai_guide_conversations
  ├─ id, client_id, session_id, title
  ├─ prompt_name (快捷入口名：商品推荐/商品对比/租金试算/...)
  ├─ interaction_type (consult/compare/recommendation)
  └─ timestamps

ai_guide_conversation_messages
  ├─ id, conversation_id, role(user/assistant/tool)
  ├─ content (可见内容), model_content (模型上下文)
  ├─ tool_calls, tool_results (JSON)
  ├─ products_json (LONGTEXT)  ← 商品快照：item_id/title/image_url/price/...
  └─ timestamps

ai_guide_users
  ├─ id, client_id(unique), nickname(≤32), phone(≤20), avatar(255)
  └─ timestamps

ai_guide_configs           ← 后台可调配置（含 max_tokens/temperature）
ai_guide_prompt_versions   ← 提示词版本管理
ai_guide_feedback          ← 用户反馈
```

### 6.4 运行时配置缓存

```
Key: ai_guide:runtime_config:v1
TTL: 30 秒
内容: {groups: {...}, prompt: {id, name, version, content}}

读取链路:
  RuntimeConfigService.all()
    → Cache::remember(key, 30, function() {
        从 ai_guide_configs 表读取所有 published 配置
        从 ai_guide_prompt_versions 表读取活跃提示词
      })

后台修改配置后:
  → RuntimeConfigService.clear() → Cache::forget(key)
  → 最多 30 秒后全系统生效
```

---

## 七、技术核心总结

### 7.1 核心技术创新

| 创新点 | 解决的问题 | 实现方式 |
|--------|----------|---------|
| **ProductEnricher 数据增强层** | AI 拿到的列表数据太薄，无法精确分析 | 4 大场景统一调详情接口，Redis 缓存，重建 context |
| **双轨消息存储** | 模型需要增强上下文，用户不应看到 | content（可见）+ model_content（模型）分离存储 |
| **双协议热切换** | 不同模型 API 协议不同，切换需改代码 | 统一 OpenAI 入参，内部自动转换 Anthropic 协议 |
| **生成参数后台可调** | max_tokens/temperature 硬编码 .env，改参需重启 | RuntimeConfig 读取 DB 配置，ChatClient 运行时覆盖，30s 缓存生效 |
| **fgets 流式读取** | cURL 缓冲导致一次性吐出 | Guzzle StreamHandler + fgets 逐行读取上游 SSE |
| **打字机节流** | SSE 到达频率不均，视觉跳跃 | 24ms 定时器 + 自适应批量 + 字符级队列 + finishPromise 缓存 |
| **流式标记安全** | 私有标记跨 chunk 到达时显示碎片 | 检测不完整 `[[ ]]` 标记并截断 |
| **思考标签流式过滤** | glm-5.2 等模型将推理以 `imd...if else` 标签包裹在 text_delta 中输出 | createThinkFilter 拦截标签，重定向到 onThinking，跨 chunk 碎片检测 |
| **DSML 流式过滤** | DeepSeek 模型偶尔以 DSML 文本标记输出工具调用 | createDsmlFilter 缓冲标记，extractDsmlToolCalls 最终解析为工具调用 |
| **思考链防泄露** | 系统提示词可能通过思考过程泄露 | 检测提示词结构化小节标题（【能力边界】等），命中停止下发 |
| **商品标记后端兜底** | 模型偶尔漏输出 `[[PRODUCT:]]` 标记，刷新后商品卡片消失 | ensureProductMarkers 按 ## 标题匹配商品段落补标，通过 result.reply 到达前端 |
| **思考停止防抖** | 多轮思考（turn 0 思考 → 搜索 → turn 1 思考）导致转圈提前停 | 800ms 防抖定时器 + 取消/重启机制 + 渲染器 enqueue 重置 finish 状态 |
| **工具配对自愈** | 历史截断切断 tool_call/tool_result 配对，API 400 | trimBrokenToolPairs 在 load/saveHistory 时清理孤立消息 |
| **HTTP 4xx/5xx 拦截** | StreamHandler 不自动抛异常，JSON 错误响应静默丢失 | postSse 手动检查状态码，抛出含错误体的 RuntimeException |
| **商品记录体系** | 用户浏览过哪些商品无从追溯，无法二次触达 | products_json (LONGTEXT) 逐条存储商品快照，GET /products/history 聚合去重，"我的"面板展示历史商品 |
| **匿名用户体系** | 传统注册登录门槛高，对话场景需零摩擦身份 | 浏览器 localStorage 生成 client_id，ai_guide_users upsert 关联昵称/手机号，无需账号体系 |
| **租金试算快捷入口** | 用户不知 AI 能算租金，需手动描述商品 | 4 固定推荐位（cat 116-119）+ 商品选择面板 → 一键 submit prompt_name='租金试算'，AI 直接输出双表格 |

### 7.2 性能优化要点

| 优化点 | 措施 | 效果 |
|--------|------|------|
| **商品详情缓存** | Redis 1 小时 TTL | 同一商品多次咨询/对比零开销 |
| **配置缓存** | RuntimeConfig 30 秒 TTL | 避免每轮对话查 DB |
| **HTTP 连接池** | Guzzle Client 单例复用 | 减少 TCP 握手开销 |
| **历史截断** | 30 条上限 | 控制单次模型请求 token 量 |
| **打字机积压加速** | 积压 >120 字符时 4 字符/tick | 长回复不卡顿 |
| **工具轮次限制** | max_tool_turns=2 | 防止死循环和超时 |

### 7.3 可靠性保障

| 保障点 | 措施 |
|--------|------|
| **enrich 降级** | 详情接口失败时保留前端原始数据，不阻断对话 |
| **工具失败降级** | 工具异常返回 `{success:false}` 给模型，不中断循环 |
| **兜底回复** | 循环结束 reply 为空时发送兜底消息 |
| **reasoningDone 防抖** | thinking_done / stage / firstDelta 触发 800ms 防抖，多轮思考时取消重启，避免提前收起 |
| **商品标记兜底** | ensureProductMarkers 从工具结果补 `[[PRODUCT:]]` 标记到存储回复，result 事件携带完整 reply 覆盖前端 |
| **对比分析兜底** | 模型未输出 [[COMPARE_ANALYSIS]] JSON 时，generateCompareAnalysisFallback 从 attachedProduct 构造基础对比数据 |
| **历史配对自愈** | trimBrokenToolPairs 在 load/saveHistory 时清理孤立 tool 消息，已损坏会话自动恢复 |
| **HTTP 错误拦截** | postSse 手动检查 4xx/5xx，抛出含错误体异常，防止静默空回复 |
| **思考标签兜底** | stripThinkTags 在流式结束后清理未闭合的 `imd` 标签（max_tokens 截断场景） |
| **AbortError 静默** | 用户主动中断时不显示错误 |
| **全量记录** | 每轮对话、模型调用、工具调用持久化到 MySQL，便于排查 |

---

## 附录：关键文件索引

### 后端 (ai-guide-service)

| 文件 | 职责 |
|------|------|
| `app/Http/Controllers/Api/ChatController.php` | 请求入口、校验、enrich 注入、SSE 发送（result 含 reply 字段） |
| `app/Http/Controllers/Api/UserProfileController.php` | 用户资料：GET/POST /ai/v1/profile（upsert by client_id）、GET /ai/v1/products/history（商品记录聚合去重） |
| `app/Http/Controllers/Api/BusinessController.php` | 业务接口：推荐商品（category_id 分类）、优惠券领取/列表 |
| `app/Http/Controllers/Api/FeedbackController.php` | 用户反馈提交 |
| `app/Http/Controllers/Admin/ConfigController.php` | 后台配置管理（含 max_tokens/temperature 校验） |
| `app/Services/AiGuide/ChatOrchestrator.php` | 对话编排核心：历史、提示词、Tool-Use 循环、ensureProductMarkers、trimBrokenToolPairs、visibleCompareReply |
| `app/Services/AiGuide/ModelClients/ChatClient.php` | 双协议适配、SSE 流式读取、createThinkFilter、createDsmlFilter、stripThinkTags、setMaxTokens/setTemperature |
| `app/Services/AiGuide/ProductEnricher.php` | 商品数据增强：详情拉取、缓存、context 重建 |
| `app/Services/AiGuide/BusinessApiClient.php` | 公司业务 API 代理（商品/优惠券/订单） |
| `app/Services/AiGuide/Tools/GoodsSearchTool.php` | 商品搜索工具（含 enrich 集成） |
| `app/Services/AiGuide/Tools/CouponRecommendationTool.php` | 优惠券推荐工具 |
| `app/Services/AiGuide/Tools/ToolRegistry.php` | 工具注册中心 |
| `app/Services/AiGuide/RuntimeConfigService.php` | 运行时配置（30s 缓存）：modelConnection 返回 max_tokens/temperature |
| `app/Services/AiGuide/ConversationRecordService.php` | 对话持久化（MySQL，products_json 商品快照写入） |
| `app/Providers/AppServiceProvider.php` | DI 容器绑定、单例注册 |

### 前端 (ai-guide-h5)

| 文件 | 职责 |
|------|------|
| `src/App.vue` | 主应用：submit 编排、打字机渲染器（finishPromise 缓存）、思考停止防抖、result.reply 覆盖、visibleCompareReply、消息渲染、快捷入口路由、租金试算 submit |
| `src/api/chat.ts` | SSE 客户端（fetch + ReadableStream）、会话 API |
| `src/api/business.ts` | 商品/分类/优惠券 API、productOf 解析 |
| `src/api/profile.ts` | 用户资料 API：getProfile/updateProfile/getProductHistory |
| `src/types/chat.ts` | 类型契约（ChatMessage/AttachedProduct/CompareAnalysis 等） |
| `src/utils/messageSegments.ts` | 消息分段：标记解析、聚簇重排、流式安全 |
| `src/utils/markdown.ts` | markdown-it 配置、内容规范化 |
| `src/components/ProductCard.vue` | 商品卡片组件 |
| `src/components/ComparisonView.vue` | 对比视图组件（双栏卡 + 结构化分析） |
| `src/components/BusinessPanel.vue` | 业务面板：对比/咨询/租金试算选品（mode='rent' 4 固定推荐位 + 无限滚动） |
| `src/components/ProductHistory.vue` | 商品记录列表（loading 骨架、空态、点击 open 事件） |
| `src/style.css` | 全局样式（含 Markdown 表格、对比卡、打字机等） |

### 管理后台 (ai-guide-admin)

| 文件 | 职责 |
|------|------|
| `src/views/ModelConfigView.vue` | 模型参数配置面板：max_tokens（256-8192）、temperature（0-2）、model/protocol/key/url |
| `src/views/PromptConfigView.vue` | 提示词版本管理（draft/publish） |
| `src/views/DashboardView.vue` | 运行时仪表盘：会话量、模型状态、max_tokens/temperature 展示 |
| `src/api/admin.ts` | 后台 REST API 封装 |
