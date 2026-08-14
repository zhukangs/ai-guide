<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { useRouter } from "vue-router";
import { BellRing, CheckCheck, ExternalLink, MessageSquareText, RotateCcw, Search, ThumbsDown, ThumbsUp } from "lucide-vue-next";
import { Message } from "@arco-design/web-vue";
import { request } from "../api";
import ConversationMessageContent from "../components/ConversationMessageContent.vue";
const router = useRouter();

type FeedbackItem = {
  id: number;
  feedback_type: "service" | "message";
  rating: string;
  comment?: string | null;
  message_excerpt?: string | null;
  session_id?: string | null;
  tags_json?: string | null;
  created_at: string;
  read_at?: string | null;
  user_nickname: string;
  user_phone: string;
  conversation_title: string;
  conversation_db_id: number;
  related_message?: {
    content: string;
    content_format: string;
    products?: Array<{ item_id: string | number; title: string; image_url?: string; daily_price?: string; tags?: string[] }>;
  } | null;
};

const items = ref<FeedbackItem[]>([]);
const loading = ref(false);
const unreadCount = ref(0);
const detailOpen = ref(false);
const selected = ref<FeedbackItem | null>(null);
const filters = reactive({ keyword: "", status: "", type: "" });
const pagination = reactive({ page: 1, per_page: 20, total: 0 });
const query = computed(() => {
  const params = new URLSearchParams({
    page: String(pagination.page),
    limit: String(pagination.per_page),
  });
  Object.entries(filters).forEach(([key, value]) => value && params.set(key, value));
  return params.toString();
});

function label(item: FeedbackItem) {
  if (item.feedback_type === "service") return item.rating === "satisfied" ? "服务评价：满意" : "服务评价：不满意";
  return item.rating === "like" ? "AI 回复获得点赞" : "AI 回复收到点踩";
}
function summary(item: FeedbackItem) {
  return item.comment || item.message_excerpt || "用户未填写补充说明";
}
function icon(item: FeedbackItem) {
  if (item.feedback_type === "service") return MessageSquareText;
  return item.rating === "like" ? ThumbsUp : ThumbsDown;
}
function tone(item: FeedbackItem) {
  return item.rating === "like" || item.rating === "satisfied" ? "positive" : "negative";
}
function tags(item: FeedbackItem): string[] {
  if (!item.tags_json) return [];
  try {
    const value = JSON.parse(item.tags_json);
    return Array.isArray(value) ? value.map(String) : [];
  } catch {
    return [];
  }
}
async function load() {
  loading.value = true;
  try {
    const data = await request<{ items: FeedbackItem[]; unread_count: number; pagination: typeof pagination }>(`/feedback?${query.value}`);
    items.value = data.items;
    unreadCount.value = data.unread_count;
    Object.assign(pagination, data.pagination);
  } finally {
    loading.value = false;
  }
}
function search() {
  pagination.page = 1;
  load();
}
function reset() {
  Object.assign(filters, { keyword: "", status: "", type: "" });
  pagination.page = 1;
  load();
}
async function openDetail(item: FeedbackItem) {
  selected.value = item;
  detailOpen.value = true;
  if (!item.read_at) {
    await request(`/feedback/${item.id}/read`, { method: "POST" });
    item.read_at = new Date().toISOString();
    unreadCount.value = Math.max(0, unreadCount.value - 1);
  }
}
function goConversation() {
  if (selected.value?.conversation_db_id) {
    router.push(`/conversations?open=${selected.value.conversation_db_id}`);
  }
}
async function readAll() {
  await request("/feedback/read-all", { method: "POST" });
  items.value.forEach((item) => (item.read_at ||= new Date().toISOString()));
  unreadCount.value = 0;
  Message.success("已将全部消息标记为已读");
}
function pageChange(page: number) {
  pagination.page = page;
  load();
}
onMounted(load);
</script>

<template>
  <div class="notifications-page">
    <div class="page-tools notification-page-head">
      <div><b>消息通知</b><span>集中查看用户评价、AI 回复反馈与待处理问题</span></div>
      <button class="secondary-button" :disabled="!unreadCount" @click="readAll"><CheckCheck :size="16" />全部已读</button>
    </div>

    <section class="notification-summary">
      <article><span class="notification-summary-icon"><BellRing :size="20" /></span><div><small>未读消息</small><strong>{{ unreadCount }}</strong></div></article>
      <p>点击消息可查看完整内容并自动标记为已读</p>
    </section>

    <section class="notification-filters">
      <a-input v-model="filters.keyword" allow-clear placeholder="按用户昵称 / 手机号筛选" @press-enter="search"><template #prefix><Search :size="15" /></template></a-input>
      <a-select v-model="filters.status" allow-clear placeholder="阅读状态"><a-option value="unread">未读</a-option><a-option value="read">已读</a-option></a-select>
      <a-select v-model="filters.type" allow-clear placeholder="消息类型"><a-option value="service">服务评价</a-option><a-option value="message">AI 回复反馈</a-option></a-select>
      <button class="primary-button" @click="search"><Search :size="16" />查询</button>
      <button class="secondary-button" @click="reset"><RotateCcw :size="16" />重置</button>
    </section>

    <section class="notification-page-list" :class="{ loading }">
      <button v-for="item in items" :key="item.id" type="button" :class="{ unread: !item.read_at }" @click="openDetail(item)">
        <span :class="['notification-type-icon', tone(item)]"><component :is="icon(item)" :size="18" /></span>
        <span class="notification-page-main"><span><b>{{ label(item) }}</b><i v-if="!item.read_at">未读</i></span><p>{{ summary(item) }}</p><small v-if="item.user_nickname || item.user_phone">用户：{{ item.user_nickname || '未设置昵称' }} · {{ item.user_phone || '—' }}</small><small v-if="item.session_id">Session：{{ item.session_id }}</small></span>
        <time>{{ item.created_at }}</time>
      </button>
      <div v-if="!loading && !items.length" class="notification-page-empty"><BellRing :size="30" /><b>暂无符合条件的消息</b><span>调整筛选条件后再试试</span></div>
    </section>

    <div v-if="pagination.total > pagination.per_page" class="table-pagination">
      <a-pagination :current="pagination.page" :page-size="pagination.per_page" :total="pagination.total" @change="pageChange" />
    </div>

    <a-drawer v-model:visible="detailOpen" width="760px" :footer="false" unmount-on-close>
      <template #title>{{ selected ? label(selected) : "消息详情" }}</template>
      <div v-if="selected" class="notification-detail">
        <div class="notification-detail-meta"><span :class="['status-chip', selected.read_at ? 'neutral' : 'success']">{{ selected.read_at ? "已读" : "未读" }}</span><time>{{ selected.created_at }}</time></div>
        <section class="notification-meta-card">
          <h3>消息信息</h3>
          <div class="notification-meta-grid">
            <div class="notification-meta-item"><dt>用户昵称</dt><dd>{{ selected.user_nickname || '未设置' }}</dd></div>
            <div class="notification-meta-item"><dt>手机号</dt><dd>{{ selected.user_phone || '—' }}</dd></div>
            <div class="notification-meta-item wide">
              <dt>关联会话</dt>
              <dd class="conversation-ref">
                <span class="conversation-ref-title" :title="selected.conversation_title || '暂无会话标题'">{{ selected.conversation_title || '—' }}</span>
                <button v-if="selected.conversation_db_id" type="button" class="meta-action" title="查看会话记录" @click="goConversation"><ExternalLink :size="13" /></button>
              </dd>
            </div>
          </div>
        </section>
        <section><h3>用户反馈</h3><p>{{ selected.comment || "用户未填写补充说明" }}</p></section>
        <section v-if="selected.related_message || selected.message_excerpt" class="notification-ai-reply">
          <h3>相关 AI 回复</h3>
          <ConversationMessageContent
            v-if="selected.related_message"
            :content="selected.related_message.content"
            :content-format="selected.related_message.content_format"
            role="assistant"
            :products="selected.related_message.products"
          />
          <p v-else>{{ selected.message_excerpt }}</p>
        </section>
        <section v-if="tags(selected).length"><h3>反馈标签</h3><div class="notification-tags"><span v-for="tag in tags(selected)" :key="tag">{{ tag }}</span></div></section>
      </div>
    </a-drawer>
  </div>
</template>
