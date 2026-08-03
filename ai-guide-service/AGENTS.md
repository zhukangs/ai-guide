# Repository Guidelines

## 项目结构与模块组织

本项目是 Laravel 6 的 AI 导购服务。业务代码位于 `app/`：HTTP 控制器放在 `app/Http/Controllers/`，AI 编排、模型客户端和业务工具放在 `app/Services/AiGuide/`，依赖绑定位于 `app/Providers/`。接口路由集中在 `routes/`，其中用户端、管理端路由分别维护，新增接口时应沿用现有版本前缀。配置放在 `config/`，数据库迁移位于 `database/migrations/`，设计说明放在 `docs/`。测试按类型分为 `tests/Unit/` 和 `tests/Feature/`；公开静态资源位于 `public/`。

## 系统协作关系

本仓库是三项目的后端与配置中心：

- `ai-guide-h5`：用户端 AI 导购，通过 `/ai/v1` 使用聊天、商品、订单和公开配置接口。
- `ai-guide-admin`：运营后台，通过 `/ai/admin/v1` 管理 Prompt、快捷入口、运行配置、会话和反馈。
- `ai-guide-service`：负责鉴权、AI 编排、SSE 输出、数据存储，并代理 `jt-cloud-api`。

修改接口路径、请求字段、响应结构或配置键时，必须同步检查两个前端项目。修改 SSE 时需在 H5 验证逐段渲染；修改管理配置时需同时验证 Admin 的保存行为和 H5 的实际展示。

## 构建、测试与本地开发

- `composer install`：安装 PHP 依赖。
- `cp .env.example .env && php artisan key:generate`：初始化本地配置。
- `php artisan serve`：启动本地 HTTP 服务。
- `php artisan migrate`：执行数据库迁移。
- `vendor/bin/phpunit`：运行全部单元和功能测试。
- `vendor/bin/phpunit --filter ChatClientStreamTest`：只运行指定测试。
- `php -l app/Path/File.php`：快速检查修改文件的 PHP 语法。

项目未注册 `php artisan test`，请直接使用 PHPUnit。

## 编码风格与命名约定

遵循 PSR-12：使用 4 空格缩进、类名采用 `PascalCase`、方法和变量采用 `camelCase`、常量采用 `UPPER_SNAKE_CASE`。类应遵循 PSR-4，与文件路径一致，例如 `App\Services\AiGuide\BusinessApiClient`。控制器只负责参数校验和响应转换，外部 API 调用及业务逻辑应放入 Service。新增配置必须通过 `config/*.php` 读取，禁止在代码中硬编码 Token、地址或租户信息。

## 测试规范

使用 PHPUnit，测试文件以 `Test.php` 结尾，测试类与目标类对应。纯数据转换、流解析和异常处理放在 Unit 测试；路由、鉴权、数据库交互放在 Feature 测试。修复缺陷时应补充可复现该问题的回归测试。测试环境默认使用 SQLite 内存数据库、同步队列和数组缓存。

## 提交与合并请求

当前工作区无法确认既有提交格式，建议使用简短的 Conventional Commits，例如 `fix: 修复 SSE 分片解析`、`feat: 增加订单咨询接口`。一个提交只处理一个主题。合并请求应说明背景、主要改动、配置或迁移影响及验证命令；涉及接口时附请求/响应示例，涉及管理端或 H5 时附截图。

## 安全与配置

`.env`、API Key、JWT 和用户订单数据不得提交。日志和测试输出需脱敏。代理 `jt-cloud-api` 时应明确 Token 来源，并保持超时、错误码和非 JSON 响应处理。
