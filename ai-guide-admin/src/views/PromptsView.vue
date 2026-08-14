<script setup lang="ts">
import { computed, onMounted, reactive, ref } from "vue";
import { Message, Modal } from "@arco-design/web-vue";
import { Archive, Eye, Pencil, Plus, Send, Sparkles, Trash2 } from "lucide-vue-next";
import { marked } from "marked";
import DOMPurify from "dompurify";
import { request } from "../api";

type Prompt = {
  id: number;
  name: string;
  content: string;
  version: number;
  status: string;
  release_note?: string | null;
  created_by: string;
  created_by_name?: string | null;
  published_by_name?: string | null;
  created_at: string;
};

const items = ref<Prompt[]>([]),
  editorOpen = ref(false),
  previewOpen = ref(false),
  editing = ref<Prompt | null>(null),
  previewing = ref<Prompt | null>(null);
const form = reactive({
  name: "",
  content: "",
  release_note: "",
});
const generating = ref(false);
const rendered = computed(() =>
  DOMPurify.sanitize(marked.parse(previewing.value?.content || "") as string),
);

async function load() {
  items.value = (await request<{ prompts: Prompt[] }>("/prompts")).prompts;
}
function statusLabel(s: string) {
  return s === "published" ? "已上架" : s === "draft" ? "草稿" : "已下架";
}
function statusClass(s: string) {
  return s === "published" ? "success" : s === "draft" ? "neutral" : "warning";
}
function edit(prompt?: Prompt) {
  editing.value = prompt || null;
  Object.assign(form, {
    name: prompt?.name || "",
    content: prompt?.content || "",
    release_note: prompt?.release_note || "",
  });
  editorOpen.value = true;
}
async function save() {
  await request(editing.value ? `/prompts/${editing.value.id}` : "/prompts", {
    method: editing.value ? "PUT" : "POST",
    body: JSON.stringify(form),
  });
  Message.success(editing.value ? "提示词已保存" : "已创建（草稿），可上架发布");
  editorOpen.value = false;
  load();
}
async function generatePrompt() {
  if (!form.name.trim() || generating.value) {
    if (!form.name.trim()) Message.warning("请先输入提示词名称");
    return;
  }
  generating.value = true;
  try {
    const result = await request<{ content: string; source: string }>("/prompts/generate", {
      method: "POST",
      body: JSON.stringify({ name: form.name, description: form.release_note }),
    });
    form.content = result.content;
    Message.success(result.source === "ai" ? "提示词内容已生成" : "已生成可编辑的基础模板");
  } catch (error) {
    Message.error(error instanceof Error ? error.message : "提示词生成失败，请稍后重试");
  } finally {
    generating.value = false;
  }
}
function preview(p: Prompt) {
  previewing.value = p;
  previewOpen.value = true;
}
function publish(p: Prompt) {
  Modal.warning({
    title: "上架提示词",
    content: `确认上架「${p.name}」？上架后将作为线上提示词生效，可随时下架。`,
    hideCancel: false,
    onOk: async () => {
      await request(`/prompts/${p.id}/publish`, { method: "POST" });
      Message.success("已上架");
      load();
    },
  });
}
function archivePrompt(p: Prompt) {
  Modal.warning({
    title: "下架提示词",
    content: `确认下架「${p.name}」？下架后主聊天将回退到后端默认提示词，可随时重新上架。`,
    hideCancel: false,
    onOk: async () => {
      await request(`/prompts/${p.id}/archive`, { method: "POST" });
      Message.success("已下架");
      load();
    },
  });
}
function removeDraft(p: Prompt) {
  Modal.warning({
    title: "删除提示词",
    content: `确认永久删除「${p.name}」草稿？此操作不可恢复。`,
    hideCancel: false,
    onOk: async () => {
      await request(`/prompts/${p.id}`, { method: "DELETE" });
      Message.success("已删除");
      load();
    },
  });
}
onMounted(load);
</script>
<template>
  <div>
    <div class="page-tools">
      <div>
        <b>提示词库</b><span>新增、编辑、上架·下架与预览</span>
      </div>
      <button class="primary-button" @click="edit()">
        <Plus :size="17" />新建提示词
      </button>
    </div>
    <div class="table-panel">
      <a-table :data="items" row-key="id">
        <template #columns>
          <a-table-column title="名称" data-index="name" />
          <a-table-column title="说明" data-index="release_note" ellipsis tooltip />
          <a-table-column title="状态" :width="100">
            <template #cell="{ record }">
              <span :class="['status-chip', statusClass(record.status)]">{{ statusLabel(record.status) }}</span>
            </template>
          </a-table-column>
          <a-table-column title="创建人" :width="120">
            <template #cell="{ record }">{{ record.created_by_name || record.created_by }}</template>
          </a-table-column>
          <a-table-column title="操作" :width="210">
            <template #cell="{ record }">
              <button class="table-action" title="预览" @click="preview(record)">
                <Eye :size="16" />
              </button>
              <button class="table-action" title="编辑" @click="edit(record)">
                <Pencil :size="16" />
              </button>
              <button v-if="record.status !== 'published'" class="table-action" title="上架" @click="publish(record)">
                <Send :size="16" />
              </button>
              <button v-if="record.status === 'published'" class="table-action danger" title="下架" @click="archivePrompt(record)">
                <Archive :size="16" />
              </button>
              <button v-if="record.status === 'draft'" class="table-action danger" title="删除" @click="removeDraft(record)">
                <Trash2 :size="16" />
              </button>
            </template>
          </a-table-column>
        </template>
      </a-table>
    </div>
    <a-modal
      v-model:visible="editorOpen"
      :title="editing ? `编辑提示词：${editing.name}` : '新建提示词'"
      width="760px"
      @ok="save"
    >
      <a-form :model="form" layout="vertical">
        <a-form-item label="提示词名称">
          <a-input v-model="form.name" placeholder="如：智能导购系统提示词" />
          <span class="field-help">改名后该提示词使用新名称；若为线上提示词会同步更新线上配置</span>
        </a-form-item>
        <a-form-item label="说明">
          <a-input v-model="form.release_note" placeholder="一句话描述用途，可不填" />
        </a-form-item>
        <a-form-item label="提示词内容">
          <div class="prompt-content-toolbar">
            <span>生成结果可继续编辑</span>
            <button type="button" class="secondary-button" :disabled="generating" @click="generatePrompt">
              <Sparkles :size="15" />{{ generating ? "生成中" : "根据名称+说明 AI 生成" }}
            </button>
          </div>
          <a-textarea v-model="form.content" :auto-size="{ minRows: 12, maxRows: 18 }" />
        </a-form-item>
      </a-form>
    </a-modal>
    <a-modal
      v-model:visible="previewOpen"
      :title="`${previewing?.name || ''} 预览`"
      width="800px"
      :footer="false"
    >
      <div class="markdown-preview" v-html="rendered"></div>
    </a-modal>
  </div>
</template>
