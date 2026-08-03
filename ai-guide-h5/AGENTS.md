# Repository Guidelines

## 项目结构与模块组织

本项目是 AI 导购系统的 Vue 3 移动端 H5，与 `ai-guide-service` 和 `ai-guide-admin` 配套使用。业务组件放在 `src/components/`，接口封装位于 `src/api/`，共享类型位于 `src/types/`，通用工具位于 `src/utils/`，图片等资源位于 `src/assets/`。应用入口为 `src/main.ts`，主页面编排位于 `src/App.vue`，全局样式位于 `src/style.css`。不要直接修改 `dist/` 或 `node_modules/`。

## 构建、测试与本地开发

- `npm install`：安装依赖。
- `npm run dev`：启动 Vite 开发服务器。
- `npm run build`：运行 `vue-tsc` 类型检查并构建生产包。
- `npm run preview`：预览构建结果。

开发环境将 `/ai` 代理到 `VITE_DEV_PROXY_TARGET`，未配置时使用 `http://ai-guide.test`。

## 编码风格与命名约定

使用 Vue 3 Composition API、`<script setup lang="ts">` 和 2 空格缩进。组件文件使用 `PascalCase.vue`，组合状态、方法和接口字段映射使用 `camelCase`，类型使用 `PascalCase`。所有后端访问应集中到 `src/api/`；组件负责交互和展示，不应自行拼装鉴权逻辑。CSS 类名使用模块语义前缀，如 `.business-*`、`.category-*`，避免无范围的通用选择器。

## 测试与验证

当前未配置自动化测试，每次修改必须运行 `npm run build`。聊天相关改动需验证 SSE 是逐段更新而非一次性返回，并覆盖中断、重试和错误提示。业务快捷入口需验证加载态、空数据、登录失效、长文本及窄屏布局。UI 改动应在移动端尺寸和桌面预览中检查，并附截图。后续新增测试建议使用 Vitest，文件命名为 `*.spec.ts`。

## 提交与合并请求

建议使用 Conventional Commits，例如 `feat: 增加订单快捷咨询`、`fix: 修复流式消息响应性`。一个提交只处理一个主题。合并请求需描述用户场景、关联的 `ai-guide-service` 接口、验证命令及视觉变化。

## 安全与系统协作

禁止提交 Token、真实订单号和用户信息。商品、分类、订单及聊天数据均以服务端响应为准，不在前端硬编码业务结果。修改管理端可配置内容时，应同时确认 `ai-guide-admin` 的配置字段与服务端公开配置接口保持一致。
