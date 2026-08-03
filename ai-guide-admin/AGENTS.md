# Repository Guidelines

## 项目结构与模块组织

本项目是 AI 导购系统的 Vue 3 运营后台，与 `ai-guide-service`、`ai-guide-h5` 配套使用。页面位于 `src/views/`，公共布局位于 `src/layouts/`，可复用组件放在 `src/components/`，Pinia 状态放在 `src/stores/`。路由集中在 `src/router.ts`，后台接口统一通过 `src/api.ts` 请求。全局及模块样式位于 `src/*.css`，静态资源分别放在 `src/assets/` 和 `public/`。不要直接修改 `dist/` 或 `node_modules/`。

## 构建、测试与本地开发

- `npm install`：安装依赖。
- `npm run dev`：启动 Vite 开发服务器，默认端口 `5174`。
- `npm run build`：执行 `vue-tsc` 类型检查并生成生产包。
- `npm run preview`：本地预览生产构建。

开发代理默认将 `/ai` 转发至 `http://ai-guide.test`；可通过 `VITE_DEV_PROXY_TARGET` 覆盖。

## 编码风格与命名约定

使用 Vue 3 Composition API、`<script setup lang="ts">` 和 2 空格缩进。组件及视图文件采用 `PascalCase.vue`，变量和函数采用 `camelCase`，类型采用 `PascalCase`。接口调用必须复用 `request()`，不要在页面内重复实现 Token、错误码或登录跳转逻辑。优先复用 Arco Design 和 Lucide 图标；新增模块样式应使用明确前缀，如 `.notification-*`，并同步适配暗色主题。

## 测试与验证

当前未配置自动化前端测试。每次提交至少运行 `npm run build`。涉及页面交互时，应手工验证路由、加载态、空态、错误态、明暗主题及常见窗口宽度；视觉改动需提供截图。新增复杂数据转换时，建议引入 Vitest 并使用 `*.spec.ts` 命名。

## 提交与合并请求

建议使用 Conventional Commits，例如 `feat: 增加消息通知页面`、`fix: 修复配置页独立保存`。合并请求应说明影响的后台模块、对应 `ai-guide-service` 接口、验证步骤和配置变化；UI 改动需附前后截图。

## 安全与联调

禁止提交管理员 Token、API Key 或真实用户数据。管理端接口前缀为 `/ai/admin/v1`，鉴权和权限判断以服务端为准。修改接口字段时，必须同步检查 `ai-guide-service` 的管理端控制器和返回结构。
