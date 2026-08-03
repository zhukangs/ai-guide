<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { Message } from "@arco-design/web-vue";
import { Pencil, Plus, ShieldCheck } from "lucide-vue-next";
import { request } from "../api";
type AdminUser = {
  id?: number;
  username: string;
  display_name: string;
  role: string;
  permissions: string[];
  enabled: boolean;
  password?: string;
  last_login_at?: string | null;
};
const items = ref<AdminUser[]>([]),
  permissions = ref<string[]>([]),
  visible = ref(false),
  editing = ref<number>();
const labels: Record<string, string> = {
  "dashboard.view": "查看看板",
  "config.view": "查看配置",
  "config.update": "修改配置",
  "shortcut.manage": "管理快捷入口",
  "prompt.manage": "管理 Prompt",
  "prompt.publish": "发布 Prompt",
  "conversation.view": "查看会话",
  "metrics.view": "查看指标",
  "audit.view": "查看审计",
  "admin.manage": "管理账号",
};
const form = reactive<AdminUser>({
  username: "",
  display_name: "",
  role: "operator",
  permissions: ["dashboard.view"],
  enabled: true,
  password: "",
});
async function load() {
  const d = await request<{
    admins: AdminUser[];
    available_permissions: string[];
  }>("/admins");
  items.value = d.admins;
  permissions.value = d.available_permissions;
}
function open(item?: AdminUser) {
  editing.value = item?.id;
  Object.assign(
    form,
    item
      ? { ...item, password: "" }
      : {
          username: "",
          display_name: "",
          role: "operator",
          permissions: ["dashboard.view"],
          enabled: true,
          password: "",
        },
  );
  visible.value = true;
}
async function save() {
  await request(editing.value ? `/admins/${editing.value}` : "/admins", {
    method: editing.value ? "PUT" : "POST",
    body: JSON.stringify(form),
  });
  Message.success("管理员信息已保存");
  visible.value = false;
  load();
}
onMounted(load);
</script>
<template>
  <div>
    <div class="page-tools">
      <div><b>管理员账号</b><span>管理后台登录账号、状态与接口权限</span></div>
      <button class="primary-button" @click="open()">
        <Plus :size="17" />新增管理员
      </button>
    </div>
    <div class="table-panel">
      <a-table :data="items" row-key="id"
        ><template #columns
          ><a-table-column title="账号" data-index="username" /><a-table-column
            title="显示名称"
            data-index="display_name" /><a-table-column
            title="角色"
            :width="130"
            ><template #cell="{ record }"
              ><span class="status-chip neutral"
                ><ShieldCheck :size="12" />{{ record.role }}</span
              ></template
            ></a-table-column
          ><a-table-column title="权限数" :width="100"
            ><template #cell="{ record }">{{
              record.permissions.length
            }}</template></a-table-column
          ><a-table-column title="状态" :width="100"
            ><template #cell="{ record }"
              ><span
                :class="['status-chip', record.enabled ? 'success' : 'neutral']"
                >{{ record.enabled ? "启用" : "停用" }}</span
              ></template
            ></a-table-column
          ><a-table-column
            title="最后登录"
            data-index="last_login_at"
            :width="210" /><a-table-column title="操作" :width="90"
            ><template #cell="{ record }"
              ><button class="table-action" title="编辑" @click="open(record)">
                <Pencil
                  :size="16"
                /></button></template></a-table-column></template
      ></a-table>
    </div>
    <a-modal
      v-model:visible="visible"
      :title="editing ? '编辑管理员' : '新增管理员'"
      width="680px"
      @ok="save"
      ><a-form :model="form" layout="vertical"
        ><div class="form-row">
          <a-form-item label="登录账号"
            ><a-input
              v-model="form.username"
              :disabled="!!editing" /></a-form-item
          ><a-form-item label="显示名称"
            ><a-input v-model="form.display_name"
          /></a-form-item>
        </div>
        <div class="form-row">
          <a-form-item label="角色"
            ><a-select v-model="form.role"
              ><a-option value="operator">运营人员</a-option
              ><a-option value="super_admin">超级管理员</a-option></a-select
            ></a-form-item
          ><a-form-item :label="editing ? '重置密码（留空不修改）' : '初始密码'"
            ><a-input-password v-model="form.password"
          /></a-form-item>
        </div>
        <a-form-item label="权限"
          ><a-checkbox-group v-model="form.permissions" class="permission-grid"
            ><a-checkbox
              v-for="permission in permissions"
              :key="permission"
              :value="permission"
              >{{ labels[permission] || permission }}</a-checkbox
            ></a-checkbox-group
          ></a-form-item
        ><a-form-item label="账号状态"
          ><a-switch v-model="form.enabled" /></a-form-item></a-form
    ></a-modal>
  </div>
</template>
