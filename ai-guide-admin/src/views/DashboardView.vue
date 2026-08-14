<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from "vue";
import * as echarts from "echarts/core";
import { LineChart } from "echarts/charts";
import { GridComponent, TooltipComponent } from "echarts/components";
import { CanvasRenderer } from "echarts/renderers";
import {
  Activity,
  Bot,
  Clock3,
  Cpu,
  MousePointerClick,
  RefreshCw,
  Server,
  Zap,
  Wrench,
  Sparkles,
} from "lucide-vue-next";
import { request } from "../api";
import { Message } from "@arco-design/web-vue";
import { themeMode } from "../theme";
import { useRouter } from "vue-router";
type Dashboard = {
  period: string;
  collection_status: string;
  ai_summary: { content: string; source: string; created_at: string } | null;
  kpis: Record<string, number | null>;
  trends: any[];
  token_trends: any[];
  usage: Record<string, number>;
  runtime: Record<string, any>;
  services: { name: string; status: string }[];
  recent_audits: any[];
};
const data = ref<Dashboard | null>(null),
  loading = ref(true),
  summaryLoading = ref(false),
  aiSummary = ref(""),
  summarySource = ref(""),
  summaryCreatedAt = ref(""),
  chartEl = ref<HTMLElement>(),
  chart = ref<echarts.ECharts>(),
  tokenChartEl = ref<HTMLElement>(),
  tokenChart = ref<echarts.ECharts>();
echarts.use([LineChart, GridComponent, TooltipComponent, CanvasRenderer]);
const router = useRouter();
const kpis = computed(() => [
  {
    label: "会话量",
    value: data.value?.kpis.conversation_count,
    unit: "次",
    icon: MousePointerClick,
    tone: "blue",
  },
  {
    label: "请求轮次",
    value: data.value?.kpis.request_count,
    unit: "次",
    icon: Zap,
    tone: "cyan",
  },
  {
    label: "请求成功率",
    value: data.value?.kpis.success_rate,
    unit: "%",
    icon: Activity,
    tone: "green",
  },
  {
    label: "首字响应",
    value: data.value?.kpis.first_token_ms,
    unit: "ms",
    icon: Clock3,
    tone: "orange",
  },
  {
    label: "工具成功率",
    value: data.value?.kpis.tool_success_rate,
    unit: "%",
    icon: Wrench,
    tone: "orange",
  },
  {
    label: "总 Token",
    value: data.value?.kpis.total_tokens,
    unit: "",
    icon: Cpu,
    tone: "blue",
  },
]);
async function load() {
  loading.value = true;
  try {
    data.value = await request("/dashboard");
    // 恢复上次生成的运营摘要：在下一次生成前一直展示
    const saved = data.value?.ai_summary;
    if (saved?.content) {
      aiSummary.value = saved.content;
      summarySource.value = saved.source || "";
      summaryCreatedAt.value = saved.created_at || "";
    }
  } finally {
    loading.value = false;
    setTimeout(renderChart);
    setTimeout(renderTokenChart);
  }
}
async function generateSummary() {
  if (!data.value || summaryLoading.value) return;
  summaryLoading.value = true;
  try {
    const result = await request<{ content: string; source: string; created_at?: string }>("/dashboard/ai-summary", {
      method: "POST",
      body: JSON.stringify({ data: data.value.kpis }),
    });
    aiSummary.value = result.content;
    summarySource.value = result.source;
    summaryCreatedAt.value = result.created_at || new Date().toISOString();
    Message.success(result.source === "ai" ? "AI 运营摘要已生成" : "模型响应超时，已生成规则摘要");
  } catch (error) {
    Message.error(error instanceof Error ? error.message : "AI 运营摘要生成失败");
  } finally {
    summaryLoading.value = false;
  }
}
function renderTokenChart() {
  if (!tokenChartEl.value) return;
  const trends = data.value?.token_trends || [];
  const dark = themeMode.value === "dark";
  tokenChart.value ||= echarts.init(tokenChartEl.value);
  tokenChart.value.setOption({grid:{left:54,right:20,top:26,bottom:32},tooltip:{trigger:"axis",backgroundColor:dark?"#252b32":"#fff",borderColor:dark?"#3b434d":"#dce3ec",textStyle:{color:dark?"#e8edf4":"#172031"}},xAxis:{type:"category",data:trends.map(i=>i.label),axisLine:{lineStyle:{color:dark?"#46505c":"#dce3ec"}},axisLabel:{color:dark?"#9da8b5":"#7b8798"}},yAxis:{type:"value",axisLabel:{color:dark?"#9da8b5":"#7b8798"},splitLine:{lineStyle:{color:dark?"#30363e":"#edf1f6"}}},series:[{name:"输入",type:"line",smooth:true,data:trends.map(i=>i.input_tokens),lineStyle:{color:"#1677ff"}},{name:"输出",type:"line",smooth:true,data:trends.map(i=>i.output_tokens),lineStyle:{color:"#16a36a"}},{name:"缓存读取",type:"line",smooth:true,data:trends.map(i=>i.cache_read_tokens),lineStyle:{color:"#0891b2"}},{name:"缓存创建",type:"line",smooth:true,data:trends.map(i=>i.cache_creation_tokens),lineStyle:{color:"#e98a15"}}]});
}
function renderChart() {
  if (!chartEl.value) return;
  const trends = data.value?.trends || [];
  const dark = themeMode.value === "dark";
  chart.value ||= echarts.init(chartEl.value);
  chart.value.setOption({
    grid: { left: 44, right: 20, top: 26, bottom: 32 },
    tooltip: { trigger: "axis", backgroundColor: dark ? "#252b32" : "#fff", borderColor: dark ? "#3b434d" : "#dce3ec", textStyle: { color: dark ? "#e8edf4" : "#172031" } },
    xAxis: {
      type: "category",
      data: trends.length
        ? trends.map((item) => item.label)
        : ["00:00", "04:00", "08:00", "12:00", "16:00", "20:00", "24:00"],
      axisLine: { lineStyle: { color: dark ? "#46505c" : "#dce3ec" } },
      axisLabel: { color: dark ? "#9da8b5" : "#7b8798" },
    },
    yAxis: {
      type: "value",
      minInterval: 1,
      axisLabel: { color: dark ? "#9da8b5" : "#7b8798" },
      splitLine: { lineStyle: { color: dark ? "#30363e" : "#edf1f6" } },
    },
    series: [
      {
        type: "line",
        smooth: true,
        symbol: trends.length ? "circle" : "none",
        data: trends.length
          ? trends.map((item) => item.value)
          : [null, null, null, null, null, null, null],
        lineStyle: { color: "#1677ff", width: 3 },
        areaStyle: { color: "rgba(22,119,255,.08)" },
      },
    ],
  });
}
const resize = () => { chart.value?.resize(); tokenChart.value?.resize(); };
watch(themeMode, () => { renderChart(); renderTokenChart(); });
onMounted(() => {
  load();
  addEventListener("resize", resize);
});
onUnmounted(() => removeEventListener("resize", resize));
</script>
<template>
  <div class="dashboard">
    <div class="page-tools">
      <div>
        <b>业务概览</b
        ><span
          >{{ data?.period || "最近 24 小时" }} · 数据采集状态：{{
            !data
              ? "加载中"
              : data.collection_status === "initializing"
                ? "等待首条数据"
                : "正常"
          }}</span
        >
      </div>
      <button class="secondary-button" @click="load">
        <RefreshCw :size="16" :class="{ spin: loading }" />刷新数据
      </button>
    </div>
    <section class="kpi-grid">
      <article v-for="item in kpis" :key="item.label" class="kpi-card drillable" title="查看会话记录" @click="router.push('/conversations')">
        <div :class="['kpi-icon', item.tone]">
          <component :is="item.icon" :size="20" />
        </div>
        <div>
          <span>{{ item.label }}</span
          ><strong v-if="item.value !== null && item.value !== undefined"
            >{{ item.value }}<small>{{ item.unit }}</small></strong
          ><strong v-else class="pending">--<small>待采集</small></strong>
          <p>指标采集接入后自动更新</p>
        </div>
      </article>
    </section>
    <section class="panel ai-summary-panel">
      <header>
        <div><h3>AI 运营摘要</h3><p>汇总最近 24 小时核心指标、风险与建议</p></div>
        <button class="secondary-button" :disabled="loading || summaryLoading" @click="generateSummary">
          <RefreshCw v-if="summaryLoading" :size="16" class="spin" />
          <Sparkles v-else :size="16" />{{ aiSummary ? "重新汇总" : "生成汇总" }}
        </button>
      </header>
      <p v-if="aiSummary" class="ai-summary-content">{{ aiSummary }}</p>
      <div v-else class="empty-state">点击“生成汇总”，无需逐个查看指标模块</div>
      <small v-if="aiSummary && summaryCreatedAt" class="summary-note">
        上次生成：{{ summaryCreatedAt.replace('T', ' ').slice(0, 19) }}
        <template v-if="summarySource === 'template'"> · 模型暂不可用，本次展示基于实时指标生成的规则摘要</template>
      </small>
      <small v-else-if="summarySource === 'template'" class="summary-note">模型暂不可用，本次展示基于实时指标生成的规则摘要</small>
    </section>
    <section class="dashboard-grid">
      <article class="panel trend-panel drillable" title="查看会话记录" @click="router.push('/conversations')">
        <header>
          <div>
            <h3>会话趋势</h3>
            <p>各时段用户会话与推荐完成情况</p>
          </div>
          <span class="status-chip neutral">{{ data?.trends.length ? "实时数据" : "暂无数据" }}</span>
        </header>
        <div ref="chartEl" class="chart"></div>
        <div v-if="!data?.trends.length" class="empty-overlay">暂无会话指标</div>
      </article>
      <article class="panel runtime-panel">
        <header>
          <div>
            <h3>运行配置</h3>
            <p>当前线上生效状态</p>
          </div>
          <Bot :size="20" />
        </header>
        <dl>
          <div>
            <dt>模型</dt>
            <dd>{{ data?.runtime.model || "--" }}</dd>
          </div>
          <div>
            <dt>协议</dt>
            <dd>{{ data?.runtime.protocol || "--" }}</dd>
          </div>
          <div>
            <dt>深度思考</dt>
            <dd>
              <span
                :class="[
                  'status-dot',
                  data?.runtime.thinking_enabled ? 'warning' : 'healthy',
                ]"
              ></span
              >{{ data?.runtime.thinking_enabled ? "已开启" : "已关闭" }}
            </dd>
          </div>
          <div>
            <dt>Prompt 版本</dt>
            <dd>
              {{
                data?.runtime.prompt_version
                  ? `v${data.runtime.prompt_version}`
                  : "未发布"
              }}
            </dd>
          </div>
          <div>
            <dt>启用快捷入口</dt>
            <dd>{{ data?.runtime.enabled_shortcuts ?? "--" }} 个</dd>
          </div>
        </dl>
      </article>
      <article class="panel services-panel">
        <header>
          <div>
            <h3>服务健康状态</h3>
            <p>核心依赖实时检查</p>
          </div>
          <Server :size="20" />
        </header>
        <div class="service-list">
          <div v-for="service in data?.services" :key="service.name">
            <span><i :class="service.status"></i>{{ service.name }}</span
            ><b :class="service.status">{{
              service.status === "healthy"
                ? "运行正常"
                : service.status === "configured"
                  ? "已配置"
                  : "异常"
            }}</b>
          </div>
        </div>
      </article>
      <article class="panel audit-panel">
        <header>
          <div>
            <h3>最近操作</h3>
            <p>后台关键配置变更记录</p>
          </div>
        </header>
        <div v-if="!data?.recent_audits.length" class="empty-state">
          暂无操作记录
        </div>
        <div v-else class="audit-list">
          <div v-for="log in data.recent_audits" :key="log.id">
            <i></i><span>{{ log.operator_name || log.operator_id }} · {{ log.action }}</span
            ><time>{{ log.created_at }}</time>
          </div>
        </div>
      </article>
    </section>
    <section class="panel token-trend-panel">
      <header><div><h3>Token 使用趋势</h3><p>输入、输出与缓存 Token，最近 24 小时</p></div><div class="token-legend"><span class="input">输入 {{ data?.usage.input_tokens || 0 }}</span><span class="output">输出 {{ data?.usage.output_tokens || 0 }}</span><span class="cache">缓存 {{ (data?.usage.cache_read_tokens || 0) + (data?.usage.cache_creation_tokens || 0) }}</span></div></header>
      <div ref="tokenChartEl" class="token-chart"></div>
      <div v-if="!data?.token_trends.length" class="empty-state">暂无 Token 指标</div>
    </section>
  </div>
</template>
