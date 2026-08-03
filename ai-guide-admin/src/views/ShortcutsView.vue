<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { Message, Modal } from "@arco-design/web-vue";
import { Plus, Pencil, Trash2, ArrowUp, ArrowDown } from "lucide-vue-next";
import { request } from "../api";
type Item = {
  id?: number;
  name: string;
  icon: string;
  action_type: string;
  action_value: string;
  sort: number;
  enabled: boolean;
};
const items = ref<Item[]>([]),
  visible = ref(false),
  editing = ref<number>(),
  form = reactive<Item>({
    name: "",
    icon: "Sparkles",
    action_type: "chat",
    action_value: "",
    sort: 0,
    enabled: true,
  });
async function load() {
  items.value = (await request<{ shortcuts: Item[] }>("/shortcuts")).shortcuts;
}
function open(item?: Item) {
  editing.value = item?.id;
  Object.assign(
    form,
    item || {
      name: "",
      icon: "Sparkles",
      action_type: "chat",
      action_value: "",
      sort: items.value.length + 1,
      enabled: true,
    },
  );
  visible.value = true;
}
async function save() {
  await request(editing.value ? `/shortcuts/${editing.value}` : "/shortcuts", {
    method: editing.value ? "PUT" : "POST",
    body: JSON.stringify(form),
  });
  Message.success("快捷入口已保存");
  visible.value = false;
  load();
}
async function move(item: Item, direction: -1 | 1) {
  const index = items.value.findIndex((x) => x.id === item.id),
    target = items.value[index + direction];
  if (!target) return;
  await Promise.all([
    request(`/shortcuts/${item.id}`, {
      method: "PUT",
      body: JSON.stringify({ ...item, sort: target.sort }),
    }),
    request(`/shortcuts/${target.id}`, {
      method: "PUT",
      body: JSON.stringify({ ...target, sort: item.sort }),
    }),
  ]);
  Message.success("排序已更新");
  load();
}
function remove(item: Item) {
  Modal.warning({
    title: "删除快捷入口",
    content: `确认删除“${item.name}”吗？`,
    hideCancel: false,
    onOk: async () => {
      await request(`/shortcuts/${item.id}`, { method: "DELETE" });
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
        <b>H5 快捷入口</b
        ><span>支持上移、下移和排序值调整，保存后立即生效</span>
      </div>
      <button class="primary-button" @click="open()">
        <Plus :size="17" />新增入口
      </button>
    </div>
    <div class="table-panel">
      <a-table :data="items" :pagination="false" row-key="id"
        ><template #columns
          ><a-table-column title="名称" data-index="name" /><a-table-column
            title="动作类型"
            data-index="action_type"
            ><template #cell="{ record }"
              ><span class="status-chip neutral">{{
                record.action_type
              }}</span></template
            ></a-table-column
          ><a-table-column
            title="动作参数"
            data-index="action_value"
            ellipsis
            tooltip /><a-table-column
            title="排序"
            data-index="sort"
            :width="80" /><a-table-column title="状态" :width="90"
            ><template #cell="{ record }"
              ><span
                :class="['status-chip', record.enabled ? 'success' : 'neutral']"
                >{{ record.enabled ? "启用" : "停用" }}</span
              ></template
            ></a-table-column
          ><a-table-column title="操作" :width="180"
            ><template #cell="{ record }"
              ><button
                class="table-action"
                title="上移"
                @click="move(record, -1)"
              >
                <ArrowUp :size="16" /></button
              ><button
                class="table-action"
                title="下移"
                @click="move(record, 1)"
              >
                <ArrowDown :size="16" /></button
              ><button class="table-action" title="编辑" @click="open(record)">
                <Pencil :size="16" /></button
              ><button
                class="table-action danger"
                title="删除"
                @click="remove(record)"
              >
                <Trash2
                  :size="16"
                /></button></template></a-table-column></template
      ></a-table>
    </div>
    <a-modal
      v-model:visible="visible"
      :title="editing ? '编辑快捷入口' : '新增快捷入口'"
      @ok="save"
      ><a-form :model="form" layout="vertical"
        ><a-form-item label="名称"><a-input v-model="form.name" /></a-form-item>
        <div class="form-row">
          <a-form-item label="图标"><a-input v-model="form.icon" /></a-form-item
          ><a-form-item label="动作类型"
            ><a-select v-model="form.action_type"
              ><a-option value="chat">发送消息</a-option
              ><a-option value="panel">打开面板</a-option
              ><a-option value="url">跳转链接</a-option></a-select
            ></a-form-item
          >
        </div>
        <a-form-item label="动作参数"
          ><a-select
            v-if="form.action_type === 'panel'"
            v-model="form.action_value"
            placeholder="选择面板"
          >
            <a-option value="select">商品选择</a-option>
            <a-option value="compare">商品对比</a-option>
            <a-option value="consult">商品咨询</a-option>
            <a-option value="orders">订单咨询</a-option>
            <a-option value="feedback">服务评价</a-option> </a-select
          ><a-textarea
            v-else
            v-model="form.action_value"
            :placeholder="form.action_type === 'url' ? '跳转链接' : '发送的消息文本'"
        /></a-form-item>
        <div class="form-row">
          <a-form-item label="排序"
            ><a-input-number v-model="form.sort" :min="0" /></a-form-item
          ><a-form-item label="是否启用"
            ><a-switch v-model="form.enabled"
          /></a-form-item></div></a-form
    ></a-modal>
  </div>
</template>
