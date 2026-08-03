import { createRouter, createWebHistory } from 'vue-router'
import { token } from './api'

const router = createRouter({ history: createWebHistory(), routes: [
  { path: '/login', component: () => import('./views/LoginView.vue'), meta: { public: true } },
  { path: '/', component: () => import('./layouts/AdminLayout.vue'), children: [
    { path: '', redirect: '/dashboard' },
    { path: 'dashboard', component: () => import('./views/DashboardView.vue'), meta: { title: '运营看板' } },
    { path: 'conversations', component: () => import('./views/ConversationsView.vue'), meta: { title: '会话记录' } },
    { path: 'notifications', component: () => import('./views/NotificationsView.vue'), meta: { title: '消息通知' } },
    { path: 'shortcuts', component: () => import('./views/ShortcutsView.vue'), meta: { title: '快捷入口' } },
    { path: 'prompts', component: () => import('./views/PromptsView.vue'), meta: { title: '提示词库' } },
    { path: 'config', component: () => import('./views/ConfigView.vue'), meta: { title: '运行配置' } },
    { path: 'model-config', component: () => import('./views/ModelConfigView.vue'), meta: { title: '模型配置' } },
    { path: 'admins', component: () => import('./views/AdminUsersView.vue'), meta: { title: '管理员' } },
  ]},
] })
router.beforeEach(to => !to.meta.public && !token.get() ? '/login' : to.path === '/login' && token.get() ? '/dashboard' : true)
export default router
