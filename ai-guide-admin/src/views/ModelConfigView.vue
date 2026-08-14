<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { Message } from "@arco-design/web-vue";
import { Save, AlertTriangle, Plus, Trash2, PlugZap, Pencil, Play, Cpu, CheckCircle2 } from "lucide-vue-next";
import { request } from "../api";

type Connection={id:string;name:string;model:string;protocol:'openai'|'anthropic';base_url:string;api_key:string;api_key_masked:string;thinking_enabled:boolean;max_tokens:number;temperature:number}
type TestResult={status:'success'|'error';message:string;latency?:number;detail?:string}
const loading=ref(false),testingId=ref(''),editingId=ref('');
const testResults=reactive<Record<string,TestResult>>({});
const state=reactive<{connections:Connection[];active_connection_id:string;max_tool_turns:number}>({connections:[],active_connection_id:'',max_tool_turns:2});
const makeConnection=():Connection=>({id:crypto.randomUUID(),name:'新模型连接',model:'',protocol:'openai',base_url:'https://dashscope.aliyuncs.com/compatible-mode/v1',api_key:'',api_key_masked:'未配置',thinking_enabled:false,max_tokens:4096,temperature:.7});
function add(){const connection=makeConnection();state.connections.push(connection);editingId.value=connection.id}
function remove(id:string){if(state.connections.length<=1)return Message.warning('至少保留一个模型连接');state.connections=state.connections.filter(x=>x.id!==id);if(state.active_connection_id===id)state.active_connection_id=state.connections[0]?.id||''}
async function load(){const d=await request<{groups:any}>('/config');const m=d.groups.model||{};state.max_tool_turns=m.max_tool_turns??2;if(m.connections?.length){state.connections=m.connections.map((x:any)=>({...x,api_key:'',api_key_masked:x.api_key_masked||'未配置'}));state.active_connection_id=m.active_connection_id||state.connections[0].id}else{const legacy=makeConnection();Object.assign(legacy,{name:'默认模型',model:m.model||'',protocol:m.protocol||'openai',base_url:m.base_url||legacy.base_url,api_key_masked:m.api_key_masked||'未配置',thinking_enabled:m.thinking_enabled??false,max_tokens:m.max_tokens??4096,temperature:m.temperature??.7});state.connections=[legacy];state.active_connection_id=legacy.id}}
async function persist(message:string){await request('/config/model',{method:'PUT',body:JSON.stringify({values:{connections:state.connections,active_connection_id:state.active_connection_id,max_tool_turns:state.max_tool_turns}})});state.connections.forEach(x=>{if(x.api_key)x.api_key_masked='已配置（数据库加密）';x.api_key=''});Message.success(message)}
async function saveGlobal(){loading.value=true;try{await persist('全局工具策略已保存')}finally{loading.value=false}}
async function saveConnection(connection:Connection){loading.value=true;try{await persist(`${connection.name||connection.model} 已保存`);editingId.value=''}finally{loading.value=false}}
async function test(connection:Connection){
  if(testingId.value)return;
  testingId.value=connection.id;delete testResults[connection.id];
  try{
    const d=await request<{message:string;latency_ms:number}>('/config/model/test',{method:'POST',body:JSON.stringify({connection})});
    testResults[connection.id]={status:'success',message:d.message,latency:d.latency_ms};
    Message.success(`${d.message}，耗时 ${d.latency_ms}ms`);
  }catch(error){
    const typed=error as Error&{detail?:string};const message=typed instanceof Error?typed.message:'连接测试失败';
    testResults[connection.id]={status:'error',message,detail:typed.detail};
    Message.error(message);
  }finally{testingId.value=''}
}
async function activate(connection:Connection){const previous=state.active_connection_id;state.active_connection_id=connection.id;loading.value=true;try{await persist(`${connection.name||connection.model} 已启用并开始生效`)}catch(error){state.active_connection_id=previous;throw error}finally{loading.value=false}}
onMounted(load);
</script>

<template><div><div class="page-tools"><div><b>模型配置</b><span>可维护多个连接，但同时只能启用一个</span></div><div class="model-page-actions"><button class="primary-button" @click="add"><Plus :size="16"/>新增连接</button></div></div>
<section class="panel settings-section config-tab-panel"><header><div><h3>模型连接</h3><p>启用新连接会自动停用其他连接；测试连接不会修改线上生效配置</p></div><span class="config-risk-badge"><AlertTriangle :size="14"/>高影响配置</span></header>
<div class="model-global"><div><b>全局工具策略</b><small>对所有模型统一生效，控制单轮最多连续调用工具的次数</small></div><label>最大工具调用轮次<a-input-number v-model="state.max_tool_turns" :min="1" :max="6"/></label><button class="secondary-button" :disabled="loading" @click="saveGlobal"><Save :size="15"/>保存策略</button></div>
<div class="model-connection-list"><article v-for="(connection,index) in state.connections" :key="connection.id" class="model-connection-card" :class="{active:state.active_connection_id===connection.id,expanded:editingId===connection.id}"><header><div class="connection-summary"><span class="connection-logo"><Cpu :size="20"/></span><div class="connection-info"><div class="connection-name"><b>{{connection.name||`模型连接 ${index+1}`}}</b><i v-if="state.active_connection_id===connection.id" class="running-tag"><CheckCircle2 :size="12"/>运行中</i></div><div class="connection-tags"><i class="protocol-tag">{{connection.protocol==='anthropic'?'Anthropic':'OpenAI'}}</i><i class="model-tag">{{connection.model||'未填写模型'}}</i></div><em v-if="testResults[connection.id]" :class="testResults[connection.id].status" :title="testResults[connection.id].detail">{{testResults[connection.id].status==='success'?`连接正常 · ${testResults[connection.id].latency}ms`:testResults[connection.id].message}}</em></div></div><div class="connection-actions"><button v-if="state.active_connection_id!==connection.id" class="activate" @click="activate(connection)"><Play :size="15"/>启用</button><button :disabled="Boolean(testingId)" @click="test(connection)"><PlugZap :size="15" :class="{spin:testingId===connection.id}"/>{{testingId===connection.id?'测试中...':'测试连接'}}</button><button @click="editingId=editingId===connection.id?'':connection.id"><Pencil :size="15"/>{{editingId===connection.id?'收起':'编辑'}}</button><button class="danger" @click="remove(connection.id)"><Trash2 :size="15"/></button></div></header>
<div v-if="editingId===connection.id" class="connection-editor"><a-form :model="connection" layout="vertical" class="model-config-form"><a-form-item label="连接名称"><a-input v-model="connection.name" placeholder="例如：通义生产环境"/></a-form-item><a-form-item label="模型名称"><a-input v-model="connection.model" placeholder="例如 qwen3.6-plus"/></a-form-item><a-form-item label="调用协议"><a-select v-model="connection.protocol"><a-option value="anthropic">Anthropic</a-option><a-option value="openai">OpenAI Compatible</a-option></a-select></a-form-item><a-form-item label="模型服务地址"><a-input v-model="connection.base_url" placeholder="https://..."/></a-form-item><a-form-item label="模型 Key"><a-input-password v-model="connection.api_key" :placeholder="connection.api_key_masked||'留空保持现有 Key'"/></a-form-item><a-form-item label="深度思考"><a-switch v-model="connection.thinking_enabled"/></a-form-item><a-form-item label="最大输出 Token"><a-input-number v-model="connection.max_tokens" :min="256" :max="8192" :step="256"/></a-form-item><a-form-item label="温度"><a-input-number v-model="connection.temperature" :min="0" :max="2" :step=".1" :precision="1"/></a-form-item></a-form><footer><button class="primary-button" :disabled="loading" @click="saveConnection(connection)"><Save :size="15"/>保存此模型</button></footer></div></article></div></section></div></template>

<style scoped>
.model-page-actions,.connection-actions,.connection-title{display:flex;align-items:center;gap:10px}
.secondary-button,.connection-actions button{display:flex;align-items:center;gap:6px}
.model-global{display:grid;grid-template-columns:minmax(260px,1fr) 280px auto;align-items:center;gap:18px;margin:18px 0;padding:14px 16px;border:1px solid #e4e9f1;border-radius:9px;background:#f7f9fc}
.model-global>div{display:grid;gap:4px}.model-global>div b{font-size:13px}.model-global>div small{color:#8a94a6;font-size:11px}.model-global label{display:flex;align-items:center;gap:12px;font-size:12px;font-weight:600;white-space:nowrap}.model-global label .arco-input-number{width:84px}
.model-connection-list{display:grid;gap:16px}
.model-connection-card{padding:0 18px;border:1px solid #e4e9f1;border-radius:12px;background:#fbfcfe;color:#172031;transition:border-color .18s ease,box-shadow .18s ease}
.model-connection-card.active{position:relative;border-color:#2885f6;box-shadow:0 0 0 2px rgba(40,133,246,.16),0 8px 24px rgba(22,119,255,.08)}
.model-connection-card.active::before{position:absolute;inset:10px auto 10px 0;width:4px;border-radius:0 4px 4px 0;background:#2684ff;content:""}
.model-connection-card>header{min-height:82px;display:flex;justify-content:space-between;align-items:center;gap:18px}
.connection-summary{min-width:0;display:flex;align-items:center;gap:14px}.connection-logo{width:44px;height:44px;display:grid;place-items:center;flex:0 0 auto;color:#78a9ff;border:1px solid #3b4655;border-radius:11px;background:#282e38}.connection-info{min-width:0;display:grid;gap:6px}.connection-name{display:flex;align-items:center;gap:9px}.connection-name b{overflow:hidden;white-space:nowrap;text-overflow:ellipsis;font-size:15px}.connection-tags{display:flex;align-items:center;gap:6px}.connection-tags i{max-width:220px;padding:3px 8px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;border-radius:10px;font-size:10px;font-style:normal;font-weight:600}.protocol-tag{color:#647185;background:#eef1f5}.model-tag{color:#176bd5;background:#e8f2ff}.connection-name .running-tag{padding:4px 8px;display:inline-flex;align-items:center;gap:4px;color:#168759;border:1px solid #a9dfc7;border-radius:10px;background:#e9f8f1;font-size:10px;font-style:normal;font-weight:700;white-space:nowrap}
.connection-info em{max-width:520px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;font-size:11px;font-style:normal}.connection-info em.success{color:#20a66a}.connection-info em.error{color:#e05b5b}
.connection-actions button{padding:7px 10px;border:1px solid #dce3ee;border-radius:7px;background:#fff;color:#4d5b70}
.connection-actions .activate{color:#fff;border-color:#1677ff;background:#1677ff}
.connection-actions .danger{color:#d64b4b}
.connection-editor{padding:18px 0 14px;border-top:1px solid #e4e9f1}.model-config-form{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:0 16px;margin-top:0!important}.connection-editor footer{display:flex;justify-content:flex-end;padding-top:2px}
@media(max-width:1300px){.model-config-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:760px){.model-config-form{grid-template-columns:1fr}.model-connection-card>header{align-items:flex-start;gap:12px}.connection-actions button:not(.danger){font-size:0}}
</style>
