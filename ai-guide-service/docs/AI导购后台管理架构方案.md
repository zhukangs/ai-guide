# AI 导购后台管理架构方案

更新时间：2026-07-18  
状态：建议采用  
适用项目：机汤 AI 智能导购

UI 风格决策：方案 A，明亮 AI 运营控制台。

## 1. 架构决策

当前阶段推荐采用“三仓库、一个后端服务”的方案：

```text
ai-guide-service   AI 导购后端，同时提供用户 API 和管理 API
ai-guide-h5        面向消费者的移动端 H5
ai-guide-admin     面向运营、产品和开发人员的管理后台
```

建议目录位置：

```text
/Users/zhukang/code/php/ai-guide-service
/Users/zhukang/code/web/ai-guide-h5
/Users/zhukang/code/web/ai-guide-admin
```

当前不新建 `ai-guide-admin-service`，也不修改 `ai-guide-h5` 的仓库名称。

## 2. 为什么这是当前最合适的方案

### 2.1 H5 和管理后台必须分仓库

两者的用户、交互方式、依赖和发布节奏不同。

`ai-guide-h5` 的特点：

- 面向租赁用户；
- 以移动端和对话体验为主；
- 强调首屏速度、流式回答、商品选择和订单咨询；
- 应保持依赖轻量，避免引入大型后台组件库。

`ai-guide-admin` 的特点：

- 面向运营、产品和开发人员；
- 以桌面端表格、表单、权限和审计为主；
- 需要配置草稿、发布、回滚和操作记录；
- 通常接入公司内部账号和权限体系。

如果将两者放在一个仓库，会增加构建、路由、权限和依赖管理复杂度，也容易让后台组件库进入 H5 构建链路。因此应新建独立的 `ai-guide-admin` 前端仓库。

### 2.2 管理 API 暂时不需要独立后端仓库

当前后台管理的内容都属于 AI 导购领域：

- H5 快捷入口；
- 商品榜单活动地址；
- 欢迎语和示例问题；
- Prompt 版本；
- 模型参数和深度思考开关；
- Tool 开关和超时；
- 商品推荐规则；
- 会话记录和运行指标。

这些配置最终都由 `ai-guide-service` 读取和执行。若现在增加独立管理后端，会额外引入服务间鉴权、配置同步、缓存一致性、重复 DTO、两套部署和两套日志，但没有形成足够的独立业务价值。

因此管理接口应先放在 `ai-guide-service`，但必须使用独立模块、路由和认证边界。

## 3. 总体架构

```mermaid
flowchart LR
    H5["ai-guide-h5\n消费者移动端"] --> PublicAPI["/ai/v1/*"]
    Admin["ai-guide-admin\n运营管理后台"] --> AdminAPI["/ai/admin/v1/*"]
    PublicAPI --> Service["ai-guide-service"]
    AdminAPI --> Service
    Service --> DB["MySQL\n配置与发布记录"]
    Service --> Redis["Redis\n会话与运行时配置缓存"]
    Service --> Model["Qwen\n模型服务"]
    Service --> Business["jt-cloud-api\n商品与订单"]
```

建议通过不同域名或网关策略暴露接口：

```text
用户端：ai.example.com/ai/v1/*
管理端：ai-admin-api.internal.example.com/ai/admin/v1/*
```

代码可以位于同一 Laravel 仓库，部署实例可以根据流量和安全要求分开。

## 4. 仓库职责

### 4.1 ai-guide-service

负责：

- 对话编排；
- 模型原生流式调用；
- Tool Calling；
- 商品和订单业务代理；
- 用户会话；
- 运营配置读写；
- Prompt 发布和回滚；
- 管理权限和操作审计；
- 运行指标采集。

不负责：

- 管理后台页面渲染；
- 在数据库中明文保存第三方 Secret；
- 直接修改 H5 构建产物。

### 4.2 ai-guide-h5

负责：

- 用户聊天界面；
- SSE 流式内容展示；
- 商品选择、商品对比和订单咨询；
- 历史会话；
- 消费后台发布后的公开配置。

H5 只访问 `/ai/v1/*`，不能访问 `/ai/admin/v1/*`。

### 4.3 ai-guide-admin

负责：

- 管理员登录；
- H5 展示配置；
- 快捷入口管理；
- Prompt 版本管理；
- 模型和 Tool 策略；
- 配置发布与回滚；
- 会话监控；
- 运行指标；
- 操作审计。

建议技术栈：

```text
Vue 3
TypeScript
Vite
Vue Router
Pinia
Element Plus 或 Naive UI
```

## 5. 后端模块划分

建议在现有 Laravel 项目中按用户接口和管理接口拆分：

```text
app/
├── Http/
│   ├── Controllers/
│   │   ├── Api/
│   │   │   ├── ChatController.php
│   │   │   └── BusinessController.php
│   │   └── Admin/
│   │       ├── ConfigController.php
│   │       ├── ShortcutController.php
│   │       ├── PromptController.php
│   │       ├── ConversationController.php
│   │       └── MetricController.php
│   ├── Middleware/
│   │   ├── UserApiAuth.php
│   │   └── AdminAuth.php
│   └── Requests/
│       ├── Api/
│       └── Admin/
├── Models/
│   └── AiGuide/
├── Policies/
└── Services/
    └── AiGuide/
        ├── Chat/
        ├── Config/
        ├── Prompt/
        ├── Monitoring/
        └── Tools/
```

路由文件建议拆分：

```text
routes/ai.php          用户端 API
routes/ai_admin.php    管理端 API
```

## 6. API 命名空间

### 6.1 用户端 API

```http
POST   /ai/v1/chat/stream
POST   /ai/v1/chat
GET    /ai/v1/sessions
GET    /ai/v1/session/{session_id}
DELETE /ai/v1/session/{session_id}
GET    /ai/v1/business/categories
GET    /ai/v1/business/compare-products
GET    /ai/v1/business/orders
GET    /ai/v1/public-config
```

`public-config` 用于 H5 获取已发布且允许公开的配置，例如：

- 欢迎语；
- 示例问题；
- 快捷入口；
- 商品榜单 URL；
- 功能开关。

该接口不能返回模型密钥、业务 token、内部 Prompt 或管理配置草稿。

### 6.2 管理端 API

```http
GET    /ai/admin/v1/config
PUT    /ai/admin/v1/config/h5
PUT    /ai/admin/v1/config/model
GET    /ai/admin/v1/shortcuts
POST   /ai/admin/v1/shortcuts
PUT    /ai/admin/v1/shortcuts/{id}
DELETE /ai/admin/v1/shortcuts/{id}
GET    /ai/admin/v1/prompts
POST   /ai/admin/v1/prompts
POST   /ai/admin/v1/prompts/{id}/publish
POST   /ai/admin/v1/prompts/{id}/rollback
GET    /ai/admin/v1/conversations
GET    /ai/admin/v1/metrics
GET    /ai/admin/v1/audit-logs
```

## 7. 配置分层

配置必须分为部署级配置和运营级配置。

### 7.1 部署级配置

继续存放在服务端 `.env` 或密钥管理系统：

```text
QWEN_API_KEY
JT_CLOUD_API_TOKEN
数据库密码
Redis 密码
JWT 签名密钥
第三方服务 Secret
服务端内部地址
```

管理后台只能展示“已配置、未配置、即将过期”等状态，不能读取完整值。

后台不得直接修改服务器 `.env` 文件。

### 7.2 运营级配置

存入 MySQL，并由 Redis 缓存：

```text
欢迎语和示例问题
快捷入口名称、图标、顺序和启停
商品榜单活动 URL
功能开关
Prompt 草稿和发布版本
模型名称、温度和最大输出长度
深度思考开关
Tool 启停、超时和调用上限
商品对比默认分类
推荐商品数量
```

管理后台修改运营配置时，应执行“保存草稿 -> 校验 -> 发布”，而不是输入时立即影响线上。

## 8. 数据表建议

第一阶段建议建立以下表：

### 8.1 ai_guide_configs

保存通用配置项：

```text
id
config_group
config_key
config_value_json
status
version
created_by
updated_by
created_at
updated_at
```

### 8.2 ai_guide_shortcuts

```text
id
name
icon
action_type       chat | url | panel
action_value
sort
enabled
created_by
updated_by
created_at
updated_at
```

### 8.3 ai_guide_prompt_versions

```text
id
name
content
version
status            draft | published | archived
published_at
published_by
created_by
created_at
```

### 8.4 ai_guide_config_releases

记录每次配置发布和回滚：

```text
id
release_version
snapshot_json
action            publish | rollback
operator_id
created_at
```

### 8.5 ai_guide_admin_audit_logs

```text
id
operator_id
action
resource_type
resource_id
before_json
after_json
ip
user_agent
created_at
```

## 9. 配置发布流程

```mermaid
flowchart TD
    Edit["后台编辑草稿"] --> Validate["后端校验"]
    Validate -->|失败| Edit
    Validate -->|通过| Publish["发布新版本"]
    Publish --> DB["写入数据库和发布快照"]
    DB --> Cache["刷新 Redis 配置缓存"]
    Cache --> Runtime["ai-guide-service 使用新版本"]
    Runtime --> Observe["监控错误率和响应耗时"]
    Observe -->|异常| Rollback["回滚到上一版本"]
    Rollback --> Cache
```

必须保证：

- 发布操作具备事务边界；
- 发布前完成结构校验；
- Redis 缓存失效时可以从数据库恢复；
- 每次发布保存完整快照；
- 回滚也是一次新的发布记录；
- 所有管理操作写入审计日志。

## 10. 认证与权限

用户端和管理端必须使用不同的认证与权限体系。

### 10.1 用户端

- 普通用户 token；
- 匿名设备 `client_id`；
- 会话归属校验；
- 订单归属校验；
- 用户级限流。

### 10.2 管理端

- 管理员 token；
- RBAC 权限；
- 内网、VPN 或网关访问限制；
- 敏感操作二次确认；
- 管理接口独立限流；
- 完整审计日志。

建议权限点：

```text
ai-guide.config.read
ai-guide.config.write
ai-guide.config.publish
ai-guide.prompt.read
ai-guide.prompt.write
ai-guide.prompt.publish
ai-guide.prompt.rollback
ai-guide.conversation.read
ai-guide.metrics.read
ai-guide.audit.read
```

## 11. 部署方案

第一阶段可以使用一套 `ai-guide-service` 部署，同时通过路由和认证隔离用户接口与管理接口。

如果后续需要隔离资源，可使用同一仓库构建两个部署实例：

```text
chat deployment
    只通过网关开放 /ai/v1/*

admin deployment
    只通过内网开放 /ai/admin/v1/*
```

这样可以独立扩容、限流和发布，而无需立即维护第二套后端代码仓库。

## 12. 什么时候再拆独立管理后端

满足以下多项条件时，再考虑从 `ai-guide-service` 提取独立的 `ai-guide-control-plane`：

1. 后台开始统一管理多个 AI 产品，而不只是 AI 导购；
2. 管理端和在线聊天由不同团队负责；
3. 管理后台需要独立数据库和组织权限体系；
4. 报表、批量任务和审批流程明显影响聊天服务；
5. 管理服务必须只部署在内网；
6. 管理端和聊天端需要完全不同的扩缩容策略；
7. 配置发布需要跨多个服务协调。

拆分后建议命名：

```text
ai-guide-service         在线聊天和 Tool 执行，也就是数据面
ai-guide-control-plane   配置、发布、审计和运营，也就是控制面
```

在此之前，不建议建立含糊的 `ai-guide-admin-service`。

## 13. 分阶段实施计划

### 第一阶段：最小可用后台

目标：替代高频代码和 `.env` 修改。

- 新建 `ai-guide-admin`；
- 接入管理员认证；
- 快捷入口管理；
- 商品榜单 URL；
- H5 欢迎语和示例问题；
- 模型参数和深度思考开关；
- Prompt 草稿与发布；
- 基础功能开关；
- 操作审计。

### 第二阶段：配置治理

- 发布版本；
- 完整快照；
- 配置校验；
- 一键回滚；
- Redis 缓存刷新；
- 分环境配置；
- 操作审批。

### 第三阶段：运营和监控

- 会话列表和脱敏详情；
- 首 token 时间；
- 总响应时间；
- 模型成功率；
- Tool 调用成功率；
- 上游错误分类；
- token 用量和成本统计；
- 告警规则。

## 14. 第一阶段验收标准

- H5 和管理后台独立构建、独立部署；
- 管理接口不能被匿名 H5 用户调用；
- 快捷入口可以新增、排序、停用和发布；
- 商品榜单 URL 修改后无需重新构建 H5；
- Prompt 支持草稿、发布和历史版本；
- 模型开关修改有校验和审计；
- 密钥不会通过任何管理接口返回；
- 发布后 `ai-guide-service` 能刷新 Redis 并读取新配置；
- 配置异常时可以回滚；
- 所有管理操作有操作人和变更前后内容。

## 15. 架构结论

当前采用：

```text
保留 ai-guide-service
保留 ai-guide-h5，不改名
新建 ai-guide-admin 独立前端仓库
管理 API 放在 ai-guide-service 的独立 Admin 模块
运营配置进入 MySQL，并缓存到 Redis
密钥保留在服务端 .env 或密钥系统
用户接口与管理接口使用独立认证和路由
```

当前不采用：

```text
把后台页面放进 ai-guide-h5
把 H5 重命名为 ai-guide-web
新建 ai-guide-admin-service
让管理后台修改服务器 .env
把第三方 token 放入数据库明文或 VITE_* 环境变量
```

该方案能以最少的服务拆分成本建立清晰边界，并为未来提取独立控制面保留迁移路径。

## 16. 管理后台 UI 风格规范

### 16.1 已选方案

管理后台采用“明亮 AI 运营控制台”，面向运营、产品和开发人员的高频日常使用场景。

不采用以下方向作为默认界面：

- 全屏深色监控墙；
- 大面积蓝紫渐变；
- 发光边框和装饰性数据大屏；
- 大量悬浮卡片；
- 营销官网式 Hero 布局；
- 低信息密度的大字号排版。

深色界面后续只能作为独立的只读“大屏模式”，不能替代日常管理后台。

### 16.2 视觉定位

关键词：

```text
明亮
安静
专业
高信息密度
便于扫描
适合长期使用
突出运行状态而非装饰
```

AI 产品特征通过真实业务内容表达：

- 模型状态；
- 首 token 时间；
- Tool 调用链路；
- Prompt 发布版本；
- 商品搜索成功率；
- 对话漏斗；
- 实时异常。

不通过满屏渐变、光效和抽象装饰表达 AI 感。

### 16.3 色彩规范

```text
页面背景       #F4F7FB
主内容背景     #FFFFFF
主文字         #172031
次级文字       #758198
主操作蓝       #1677FF
品牌强调蓝     #4263EB
健康绿         #16A36A
告警橙         #E98A15
错误红         #D94B4B
边框           #E5EAF2
浅色选中背景   #EEF5FF
```

使用原则：

- 蓝色只用于主要操作、链接、选中状态和核心趋势；
- 绿色只表示健康或成功；
- 橙色只表示风险和需要关注；
- 红色只表示错误、失败和危险操作；
- 图表不能只使用同一蓝色的明暗变化，应使用有语义的多色分类；
- 默认不使用大面积渐变背景。

### 16.4 页面骨架

桌面端采用固定侧边导航、顶部工具栏和主内容区：

```text
┌──────────────┬───────────────────────────────────────────────┐
│ 品牌与环境   │ 页面标题              时间范围  环境  管理员 │
├──────────────┼───────────────────────────────────────────────┤
│ 总览         │                                               │
│ 对话运营     │ 主内容区                                      │
│ 商品推荐     │                                               │
│ Prompt 管理  │ 最大内容宽度不做过窄限制                      │
│ 模型与 Tool  │ 表格、图表和筛选器以扫描效率优先              │
│ H5 配置      │                                               │
│ 快捷入口     │                                               │
│ 配置发布     │                                               │
│ 运行监控     │                                               │
│ 操作审计     │                                               │
└──────────────┴───────────────────────────────────────────────┘
```

建议尺寸：

```text
侧边导航展开宽度   224px
侧边导航收起宽度    64px
顶部栏高度          56px
页面内容间距        20px
区块间距            16px
卡片圆角             6px
控件高度            32px 或 36px
```

### 16.5 首页大看板

首页是运营概览，不放复杂配置表单。推荐结构：

```text
┌─────────────────────────────────────────────────────────────┐
│ AI 导购运营中心                生产环境    最近24小时       │
├──────────┬──────────┬──────────┬──────────┬───────────────┤
│ 对话量   │ 成功率   │ 首字耗时 │ Tool成功率│ 今日模型成本  │
├──────────────────────────────┬──────────────────────────────┤
│ 对话趋势                     │ 响应耗时 P50 / P95 / P99    │
├──────────────────────────────┼──────────────────────────────┤
│ 用户需求分类                 │ 推荐漏斗                    │
├──────────────────────────────┼──────────────────────────────┤
│ 实时异常                     │ 当前运行配置                │
└──────────────────────────────┴──────────────────────────────┘
```

第一版核心指标：

1. 今日对话量；
2. 对话成功率；
3. 平均首 token 时间；
4. 完整回答平均耗时；
5. 商品搜索成功率；
6. Tool 调用成功率；
7. 商品卡点击率；
8. token 用量和估算成本；
9. 最近 24 小时对话趋势；
10. 当前模型、Prompt 和配置版本；
11. 最近发布人和发布时间；
12. 实时错误和上游服务健康状态。

### 16.6 组件使用原则

- KPI 可以使用紧凑统计卡，但同一行控制在 4 至 6 个；
- 页面区块使用自然布局，不把所有内容包装成悬浮卡片；
- 表格用于对话、Prompt 版本、发布记录和审计日志；
- 折线图用于趋势和耗时；
- 柱状图用于分类对比；
- 漏斗图用于意图识别、商品搜索、推荐展示和商品点击；
- 状态使用带图标的文本或小型状态标签；
- 二元设置使用开关；
- 模型、环境和版本选择使用下拉框；
- 图标按钮必须提供 tooltip；
- 删除、回滚和发布等操作必须有确认步骤；
- 不允许卡片嵌套卡片；
- 表格筛选器保持单行或可折叠，避免占用过多首屏高度。

### 16.7 字体与密度

```text
页面标题       20px / 600
区块标题       15px / 600
正文           14px / 400
表格正文       13px / 400
辅助信息       12px / 400
核心 KPI       26px / 650
```

- 字间距保持 0；
- 不随视口宽度缩放字号；
- 标题只在真正的页面层级使用大字号；
- 数据表格默认采用中等或紧凑密度；
- 中文、数字和英文混排时保持统一基线。

### 16.8 前端技术选型

推荐：

```text
Vue 3
TypeScript
Vite
Vue Router
Pinia
Arco Design Vue
ECharts
```

优先采用 Arco Design Vue 的：

- Layout；
- Menu；
- Table；
- Form；
- Drawer；
- Modal；
- Statistic；
- Tabs；
- DatePicker；
- Select；
- Switch；
- Message 和 Notification。

图表统一通过项目级 ECharts 封装，统一处理主题色、空数据、加载、错误、响应式尺寸和 tooltip。

### 16.9 响应式策略

管理后台以桌面端为主：

```text
推荐设计宽度      1440px
最低可用宽度      1024px
重点验证宽度      1280px、1440px、1920px
```

小于 1024px 时：

- 侧边栏自动收起；
- KPI 自动换成两列；
- 图表上下排列；
- 表格保留横向滚动；
- 不强行把所有桌面功能改成移动端卡片。

后台不作为主要移动端产品，但关键的查看、发布确认和告警处理应能在平板上使用。

### 16.10 首页验收标准

- 1440px 首屏能够看到核心 KPI、至少一张趋势图和异常摘要；
- 1024px 不出现页面级横向溢出；
- 图表有加载、空数据、错误和正常状态；
- 状态颜色符合语义且不只依赖颜色传达；
- 所有数据均标明时间范围；
- 成本和成功率能够查看指标口径；
- 当前环境和配置版本在首屏可见；
- 大看板不包含直接编辑 Prompt 等高风险表单；
- 主要操作支持键盘访问；
- 深色大屏模式不属于第一阶段范围。

## 17. 当前实现状态（2026-07-18）

第一阶段管理闭环已经落地：

- 独立 Admin JWT 登录、登录状态校验和接口级 RBAC；
- 管理员账号创建、启停、角色权限修改和密码重置；
- H5 欢迎内容与快捷入口由已发布数据库配置动态驱动；
- 聊天请求动态读取已发布 Prompt、深度思考和最大工具轮次；
- 运行配置使用 30 秒缓存，后台变更主动清缓存，数据库异常时回退 `.env`；
- Prompt 支持草稿创建与编辑、Markdown 预览、版本对比、发布和可追溯回滚；
- 聊天指标记录会话、成功状态、总耗时、首字延迟、模型轮次与工具调用数；
- 运营看板展示最近 24 小时真实 KPI 与小时趋势，不生成模拟数据；
- 所有后台配置和账号变更写入审计日志；
- Admin 使用路由懒加载、Arco 组件按需加载和 ECharts 按需加载。

当前仍保留为后续工作的指标：

- 工具成功率：已按 Tool 的统一 `success` 字段采集；没有工具调用时显示待采集，后续可增加分工具耗时；
- 模型成本：需要 ChatClient 统一提取上游 token usage，并维护模型单价；
- 推荐成功率：当前暂以请求成功率展示，后续应定义“展示商品/用户点击/下单”的业务口径；
- 会话与审计独立查询页：当前看板只展示汇总和最近操作。

新增公开接口：

```text
GET /ai/v1/config
```

该接口只返回 H5 欢迎内容和启用的快捷入口，不返回模型密钥、JWT 密钥、
业务 Token 或内部 Prompt。

## 18. 会话明细与 Token 统计（2026-07-19）

后台已新增“会话记录”模块，并保留、升级运营看板：

- Redis 继续保存实时对话上下文；
- MySQL 长期保存会话、消息、请求轮次、模型调用和工具调用；
- 同步与流式 OpenAI/Anthropic 协议均尝试提取上游 usage；
- 上游未返回 usage 时使用本地保守估算，并明确标记 `estimated`；
- 会话详情展示完整用户/助手消息、Prompt 版本、模型调用、Token、首字和总耗时；
- 工具调用保存脱敏参数、结果摘要、成功状态和耗时，不保存第三方 Token；
- 运营看板从相同明细表聚合会话、请求和 Token 趋势；
- 点击看板 KPI 或会话趋势可以下钻到会话记录。

新增数据表：

```text
ai_guide_conversations
ai_guide_conversation_messages
ai_guide_conversation_requests
ai_guide_model_calls
ai_guide_tool_calls
```

Token 来源口径：

```text
upstream     Qwen 上游返回的精确 usage
estimated    上游未返回 usage，由服务端估算
unavailable  调用失败且无法估算
```

新增 Admin 接口：

```text
GET /ai/admin/v1/conversations
GET /ai/admin/v1/conversations/summary
GET /ai/admin/v1/conversations/{id}
```

以上接口统一要求 `conversation.view` 权限。完整消息内容属于敏感运营数据，
生产环境应结合数据脱敏、保留周期和访问审计继续完善。
