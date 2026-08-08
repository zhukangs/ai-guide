<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { Message } from "@arco-design/web-vue";
import { Save, AlertTriangle } from "lucide-vue-next";
import { request } from "../api";

const loading = ref(false);
const form = reactive({
  model: "",
  protocol: "openai",
  base_url: "",
  api_key: "",
  api_key_masked: "未配置",
  thinking_enabled: false,
  max_tool_turns: 2,
  max_tokens: 4096,
  temperature: 0.7,
});

async function load() {
  const d = await request<{ groups: any }>("/config");
  const m = d.groups.model || {};
  form.model = m.model ?? "";
  form.protocol = m.protocol ?? "openai";
  form.base_url = m.base_url ?? "";
  form.api_key_masked = m.api_key_masked ?? "未配置";
  form.thinking_enabled = m.thinking_enabled ?? false;
  form.max_tool_turns = m.max_tool_turns ?? 2;
  form.max_tokens = m.max_tokens ?? 4096;
  form.temperature = m.temperature ?? 0.7;
  form.api_key = "";
}

async function save() {
  loading.value = true;
  try {
    await request("/config/model", {
      method: "PUT",
      body: JSON.stringify({
        values: {
          thinking_enabled: form.thinking_enabled,
          max_tool_turns: form.max_tool_turns,
          max_tokens: form.max_tokens,
          temperature: form.temperature,
          model: form.model,
          protocol: form.protocol,
          base_url: form.base_url,
          api_key: form.api_key,
        },
      }),
    });
    if (form.api_key !== "") form.api_key_masked = "已配置（数据库加密）";
    form.api_key = "";
    Message.success("模型配置已保存");
  } finally {
    loading.value = false;
  }
}
onMounted(load);
</script>
<template>
  <div>
    <div class="page-tools">
      <div>
        <b>模型配置</b><span>模型服务连接与生成参数，影响所有 AI 会话</span>
      </div>
      <button class="primary-button" :disabled="loading" @click="save">
        <Save :size="17" />保存
      </button>
    </div>

    <section class="panel settings-section config-tab-panel">
      <header>
        <div>
          <h3>模型参数</h3>
          <p>修改后会影响所有 AI 会话，请确认协议、地址和密钥匹配</p>
        </div>
        <span class="config-risk-badge"><AlertTriangle :size="14" />高影响配置</span>
      </header>
      <a-form :model="form" layout="vertical" class="model-config-form"
        ><a-form-item label="模型名称"><a-input v-model="form.model" placeholder="例如 qwen3.6-plus" /></a-form-item
        ><a-form-item label="调用协议"><a-select v-model="form.protocol"><a-option value="anthropic">Anthropic</a-option><a-option value="openai">OpenAI Compatible</a-option></a-select></a-form-item
        ><a-form-item label="模型服务地址"><a-input v-model="form.base_url" placeholder="https://..." /><span class="field-help block">切换协议时请确认服务地址与协议匹配</span></a-form-item
        ><a-form-item label="模型 Key"><a-input-password v-model="form.api_key" :placeholder="form.api_key_masked || '留空保持现有 Key'" /><span class="field-help block">留空不会覆盖现有 Key；新 Key 将加密保存</span></a-form-item
        ><a-form-item label="深度思考"
          ><a-switch v-model="form.thinking_enabled" /><span class="field-help">开启后，AI 思考过程将在 H5 对话中流式展示（可能增加首字延迟）</span></a-form-item
        ><a-form-item label="最大工具调用轮次"><a-input-number v-model="form.max_tool_turns" :min="1" :max="6" /></a-form-item
        ><a-form-item label="最大输出 Token"
          ><a-input-number v-model="form.max_tokens" :min="256" :max="8192" :step="256" /><span class="field-help">控制单次模型回复的最大长度。租金试算/商品对比等场景需要更大值（建议 3000+），普通对话 1200 足够</span></a-form-item
        ><a-form-item label="温度"
          ><a-input-number v-model="form.temperature" :min="0" :max="2" :step="0.1" :precision="1" /><span class="field-help">值越低输出越稳定准确（对比/试算建议 0.3-0.5），越高越有创意（推荐建议 0.7）</span></a-form-item
      ></a-form>
    </section>
  </div>
</template>
