<script setup lang="ts">
import { computed, onMounted, ref } from "vue";
import { useRoute, useRouter } from "vue-router";
import {
  LayoutDashboard,
  Settings2,
  Cpu,
  Sparkles,
  Zap,
  LogOut,
  Bell,
  PanelLeftClose,
  Users,
  Moon,
  Sun,
  MessagesSquare,
  BellRing,
} from "lucide-vue-next";
import { useAuthStore } from "../stores/auth";
import { themeMode, toggleTheme } from "../theme";
import { request } from "../api";
const route = useRoute(),
  router = useRouter(),
  auth = useAuthStore();
const title = computed(() => route.meta.title || "AI 导购后台");
const feedbackOpen = ref(false),
  feedbackItems = ref<any[]>([]),
  unreadCount = ref(0);
async function loadFeedback() {
  const data = await request<{ items: any[]; unread_count: number }>(
    "/feedback?limit=20",
  );
  feedbackItems.value = data.items;
  unreadCount.value = data.unread_count;
}
async function toggleFeedback() {
  feedbackOpen.value = !feedbackOpen.value;
  if (feedbackOpen.value) await loadFeedback();
}
async function readFeedback(item: any) {
  if (!item.read_at) {
    await request(`/feedback/${item.id}/read`, { method: "POST" });
    item.read_at = new Date().toISOString();
    unreadCount.value = Math.max(0, unreadCount.value - 1);
  }
}
async function readAll() {
  await request("/feedback/read-all", { method: "POST" });
  feedbackItems.value.forEach(
    (x) => (x.read_at = x.read_at || new Date().toISOString()),
  );
  unreadCount.value = 0;
}
function feedbackLabel(item: any) {
  if (item.feedback_type === "service")
    return item.rating === "satisfied" ? "服务评价：满意" : "服务评价：不满意";
  return item.rating === "like" ? "AI 回复获得点赞" : "AI 回复收到点踩";
}
onMounted(async () => {
  await auth.restore();
  if (
    auth.admin?.permissions.includes("conversation.view") ||
    auth.admin?.role === "super_admin"
  )
    loadFeedback();
});
function logout() {
  auth.logout();
  router.replace("/login");
}
const menus = [
  { path: "/dashboard", label: "运营看板", icon: LayoutDashboard },
  { path: "/conversations", label: "会话记录", icon: MessagesSquare },
  { path: "/notifications", label: "消息通知", icon: BellRing },
  { path: "/shortcuts", label: "快捷入口", icon: Zap },
  { path: "/prompts", label: "提示词库", icon: Sparkles },
  { path: "/config", label: "运行配置", icon: Settings2 },
  { path: "/model-config", label: "模型配置", icon: Cpu },
  { path: "/admins", label: "管理员", icon: Users },
];
</script>
<template>
  <div class="shell">
    <aside class="sidebar">
      <div class="brand">
        <span class="brand-mark">AI</span>
        <div><strong>智能导购</strong><small>运营管理后台</small></div>
      </div>
      <nav>
        <router-link v-for="item in menus" :key="item.path" :to="item.path"
          ><component :is="item.icon" :size="18" />{{ item.label }}</router-link
        >
      </nav>
      <div class="sidebar-foot">
        <div class="environment"><i></i><span>本地开发环境</span></div>
        <button title="收起侧栏"><PanelLeftClose :size="18" /></button>
      </div>
    </aside>
    <main class="main">
      <header class="topbar">
        <div>
          <h1>{{ title }}</h1>
          <p>AI 导购业务运行与内容管理</p>
        </div>
        <div class="top-actions">
          <button
            class="icon-button"
            :title="themeMode === 'dark' ? '切换为浅色模式' : '切换为深色模式'"
            @click="toggleTheme"
          >
            <Sun v-if="themeMode === 'dark'" :size="19" /><Moon
              v-else
              :size="19"
            />
          </button>
          <div class="notification-wrap">
            <button
              class="icon-button"
              title="反馈通知"
              aria-label="反馈通知"
              @click="toggleFeedback"
            >
              <Bell :size="19" /><i v-if="unreadCount">{{
                unreadCount > 99 ? "99+" : unreadCount
              }}</i>
            </button>
            <section v-if="feedbackOpen" class="notification-popover">
              <header>
                <div>
                  <b>反馈通知</b><span>{{ unreadCount }} 条未读</span>
                </div>
                <button v-if="unreadCount" @click="readAll">全部已读</button>
              </header>
              <div class="notification-list">
                <button
                  v-for="item in feedbackItems"
                  :key="item.id"
                  :class="{ unread: !item.read_at }"
                  @click="readFeedback(item)"
                >
                  <span class="notice-dot"></span>
                  <div>
                    <b>{{ feedbackLabel(item) }}</b>
                    <p>
                      {{
                        item.comment ||
                        item.message_excerpt ||
                        "用户未填写补充说明"
                      }}
                    </p>
                    <time>{{ item.created_at }}</time>
                  </div>
                </button>
                <p v-if="!feedbackItems.length" class="notice-empty">
                  暂无用户反馈
                </p>
              </div>
              <footer class="notification-footer">
                <router-link to="/notifications" @click="feedbackOpen = false">查看全部消息</router-link>
              </footer>
            </section>
          </div>
          <div class="profile">
            <span>{{ auth.admin?.display_name?.slice(0, 1) || "管" }}</span>
            <div>
              <b>{{ auth.admin?.display_name || "管理员" }}</b
              ><small>{{ auth.admin?.role || "加载中" }}</small>
            </div>
          </div>
          <button class="icon-button" title="退出登录" @click="logout">
            <LogOut :size="19" />
          </button>
        </div>
      </header>
      <div class="content"><router-view /></div>
    </main>
  </div>
</template>
