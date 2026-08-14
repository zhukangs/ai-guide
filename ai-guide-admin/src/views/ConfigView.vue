<script setup lang="ts">
import { onMounted, reactive, ref } from "vue";
import { Message } from "@arco-design/web-vue";
import { Save, Plus, Trash2, RefreshCw, Sparkles, Image, AlertTriangle } from "lucide-vue-next";
import { request } from "../api";
type Banner = {
  title: string;
  image_url: string;
  link_url: string;
  enabled: boolean;
};
type QuickQuestion = { text: string; enabled: boolean; sort: number };
const H5_BASE_URL = (import.meta.env.VITE_H5_BASE_URL || '').replace(/\/$/, '');
type ConfigTab = 'welcome' | 'questions' | 'guide' | 'banners';
const activeTab = ref<ConfigTab>('welcome');
const tabs: Array<{ key: ConfigTab; label: string; description: string; risk?: boolean }> = [
  { key: 'welcome', label: '欢迎内容', description: 'H5 新会话首页文案' },
  { key: 'questions', label: '示例问题', description: '首页推荐问题与换一换' },
  { key: 'guide', label: '场景标签', description: 'AI 帮你选快捷场景' },
  { key: 'banners', label: '轮播海报', description: '首页运营海报与跳转' },
];
const loading = ref(false), generatingQuestion = ref(false), generatingTag = ref(false), aiGenerating=ref(''), contentTarget=ref<Banner|null>(null), imageGenerating=ref<Banner|null>(null),
  form = reactive({
    welcome_title: "",
    welcome_copy: "",
    customer_service_url: "",
    quick_questions: [] as QuickQuestion[],
    quick_questions_display_count: 3,
    guide_section_enabled: true,
    guide_section_title: "AI 帮你选",
    guide_tags: [] as string[],
    banners_enabled: false,
    banners: [] as Banner[],
  });
async function load() {
  const d = await request<{ groups: any }>("/config");
  Object.assign(form, d.groups.h5 || {});
  form.customer_service_url = d.groups.h5?.customer_service_url || "";
  form.quick_questions = Array.isArray(d.groups.h5?.quick_questions) ? d.groups.h5.quick_questions.slice(0,15).map((item:any,index:number)=>typeof item==='string'?{text:item,enabled:true,sort:index+1}:{text:item.text||'',enabled:item.enabled!==false,sort:item.sort||index+1}) : [];
  form.quick_questions_display_count=3;
  form.guide_section_enabled=d.groups.h5?.guide_section_enabled!==false;
  form.guide_section_title=d.groups.h5?.guide_section_title||"AI 帮你选";
  form.guide_tags=Array.isArray(d.groups.h5?.guide_tags)&&d.groups.h5.guide_tags.length?d.groups.h5.guide_tags.slice(0,20).map(String):['商务办公','旅行拍摄','日常通勤','游戏娱乐','学生学习','直播设备','短期出差','家庭娱乐','摄影创作','视频剪辑','线上会议','移动办公','居家学习','户外露营','聚会娱乐','毕业设计','临时备用','新品体验','婚礼拍摄','赛事观影'];
  form.banners = Array.isArray(d.groups.h5?.banners) ? d.groups.h5.banners : [];
}
async function addQuestion() {
  if (form.quick_questions.length >= 15 || generatingQuestion.value) return;
  generatingQuestion.value = true;
  try {
    const data = await request<{ suggestion: string; source: 'ai'|'ai_cache'|'template' }>("/config/quick-question/suggest", { method: "POST", body: JSON.stringify({ existing: form.quick_questions.map(item=>item.text) }) });
    form.quick_questions.push({text:data.suggestion,enabled:true,sort:form.quick_questions.length+1});
    if(data.source==='ai'||data.source==='ai_cache')Message.success("AI 已生成一条问题，可继续修改");else Message.warning("AI 暂时响应较慢，已使用推荐模板，可继续修改");
  } catch {
    form.quick_questions.push({text:"",enabled:true,sort:form.quick_questions.length+1});
    Message.warning("AI 生成失败，请手动填写");
  } finally {
    generatingQuestion.value = false;
  }
}
function addBanner() {
  form.banners.push({ title: "", image_url: "", link_url: "", enabled: true });
}
async function addGuideTagByAI() {
  if (form.guide_tags.length >= 20 || generatingTag.value) return;
  generatingTag.value = true;
  try {
    const data = await request<{ suggestion: string; source: 'ai'|'ai_cache'|'template' }>("/config/guide-tag/suggest", { method: "POST", body: JSON.stringify({ existing: form.guide_tags.map(tag=>tag.trim()).filter(Boolean) }) });
    const emptyIndex = form.guide_tags.findIndex(tag => !tag.trim());
    if (emptyIndex >= 0) form.guide_tags[emptyIndex] = data.suggestion;
    else if (form.guide_tags.length < 20) form.guide_tags.push(data.suggestion);
    if (data.source === 'ai' || data.source === 'ai_cache') Message.success("AI 已生成一个场景标签，可继续修改"); else Message.warning("AI 暂时响应较慢，已使用推荐标签，可继续修改");
  } catch {
    if (form.guide_tags.length < 20) form.guide_tags.push("");
    Message.warning("AI 生成失败，请手动填写");
  } finally {
    generatingTag.value = false;
  }
}
async function generateContent(type:'welcome_title'|'welcome_copy'|'banner_title',target?:Banner){
  if(aiGenerating.value)return;
  aiGenerating.value=type;
  contentTarget.value=target||null;
  try{
    const data=await request<{content:string;source:string}>('/config/ai-generate',{method:'POST',body:JSON.stringify({type,context:target?.title||''})});
    if(type==='welcome_title')form.welcome_title=data.content;
    else if(type==='welcome_copy')form.welcome_copy=data.content;
    else if(target)target.title=data.content;
    Message.success(data.source==='ai'?'AI 生成完成':'模型响应超时，已使用推荐模板，可继续修改');
  }catch(error){
    Message.error(error instanceof Error?error.message:'AI 生成失败，请稍后重试');
  }finally{aiGenerating.value='';contentTarget.value=null}
}
async function suggestImage(banner:Banner){
  if(imageGenerating.value)return;
  imageGenerating.value=banner;
  try{
    const data=await request<{image_url:string}>('/config/banner-image/suggest',{method:'POST',body:JSON.stringify({title:banner.title,current_image_url:banner.image_url})});
    banner.image_url=data.image_url;
    Message.success('已根据标题匹配海报素材');
  }catch(error){
    Message.error(error instanceof Error?error.message:'海报选图失败，请稍后重试');
  }finally{imageGenerating.value=null}
}
const legacyBannerUrls:Record<string,string>={
  '/banners/laptop-rental.jpg':'https://qiniucdn.jitangcn.com/20250619141907954.jpg',
  '/banners/phone-rental.jpg':'https://qiniucdn.jitangcn.com/20250613144030035.png',
  '/banners/camera-rental.jpg':'https://qiniucdn.jitangcn.com/20250613144025235.png',
};
function bannerPreviewUrl(url:string){return legacyBannerUrls[url]||(url.startsWith('/')&&H5_BASE_URL?`${H5_BASE_URL}${url}`:url)}
async function save() {
  loading.value = true;
  try {
    const values = activeTab.value === 'welcome'
      ? { welcome_title: form.welcome_title, welcome_copy: form.welcome_copy, customer_service_url: form.customer_service_url.trim() }
      : activeTab.value === 'questions'
        ? {
            quick_questions: form.quick_questions.filter(item=>item.text.trim()).slice(0,15).map((item,index)=>({...item,text:item.text.trim(),sort:index+1})),
            quick_questions_display_count: form.quick_questions_display_count,
          }
        : activeTab.value === 'guide'
          ? {
              guide_section_enabled: form.guide_section_enabled,
              guide_section_title: form.guide_section_title.trim(),
              guide_tags: form.guide_tags.map(tag=>tag.trim()).filter(Boolean).slice(0,20),
            }
        : {
            banners_enabled: form.banners_enabled,
            banners: form.banners.filter((x) => x.image_url.trim()),
          };
    await request("/config/h5", {
      method: "PUT",
      body: JSON.stringify({ values }),
    });
    Message.success(`${tabs.find(tab => tab.key === activeTab.value)?.label || '运行配置'}已保存`);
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
        <b>运行配置</b><span>管理 H5 欢迎内容、示例问题、场景与海报</span>
      </div>
      <button class="primary-button" :disabled="loading || !!aiGenerating || !!imageGenerating || generatingQuestion" @click="save">
        <Save :size="17" />保存当前模块
      </button>
    </div>

    <nav class="config-tabs" aria-label="运行配置模块">
      <button v-for="tab in tabs" :key="tab.key" type="button" :class="{ active: activeTab === tab.key }" @click="activeTab = tab.key">
        <span><b>{{ tab.label }}</b><i v-if="tab.risk"><AlertTriangle :size="12" />谨慎修改</i></span>
        <small>{{ tab.description }}</small>
      </button>
    </nav>

    <section v-if="activeTab === 'welcome'" class="panel settings-section config-tab-panel">
        <header>
          <div>
            <h3>H5 欢迎内容</h3>
            <p>新会话首页展示的信息</p>
          </div>
        </header>
        <a-form :model="form" layout="vertical"
          ><a-form-item label="欢迎标题"
            ><div class="ai-input-row"><a-input v-model="form.welcome_title"/><button type="button" :disabled="!!aiGenerating" @click="generateContent('welcome_title')"><RefreshCw v-if="aiGenerating==='welcome_title'" :size="15" class="spin"/><Sparkles v-else :size="15"/>{{aiGenerating==='welcome_title'?'生成中…':'AI 生成'}}</button></div></a-form-item
          ><a-form-item label="欢迎说明"
            ><a-textarea
              v-model="form.welcome_copy"
              :auto-size="{ minRows: 3, maxRows: 5 }" /><button class="ai-inline-button" type="button" :disabled="!!aiGenerating" @click="generateContent('welcome_copy')"><RefreshCw v-if="aiGenerating==='welcome_copy'" :size="15" class="spin"/><Sparkles v-else :size="15"/>{{aiGenerating==='welcome_copy'?'正在生成欢迎说明…':'AI 生成欢迎说明'}}</button></a-form-item
          ><a-form-item label="人工客服链接"><a-input v-model="form.customer_service_url" placeholder="https://h5.jitangcn.com/...（留空则显示“即将上线”）"/></a-form-item
        ></a-form>
    </section>
    <section v-else-if="activeTab === 'questions'" class="panel config-list-panel config-tab-panel">
      <header>
        <div>
          <h3>你可以这样问</h3>
          <p>最多配置 15 条；每页展示 3 条，只有启用的问题会参与“换一换”</p>
        </div>
        <div class="question-toolbar"><label>H5 每页固定展示 3 条</label>
        <button class="secondary-button" :disabled="form.quick_questions.length >= 15 || generatingQuestion" @click="addQuestion">
          <RefreshCw v-if="generatingQuestion" :size="16" class="spin"/><Plus v-else :size="16" />{{ generatingQuestion ? 'AI 生成中' : 'AI 添加问题' }}
        </button></div>
      </header>
      <div class="config-rows">
        <div
          v-for="(_, index) in form.quick_questions"
          :key="index"
          class="config-row"
        >
          <span>问题 {{ index + 1 }}</span
          ><a-input
            :model-value="form.quick_questions[index].text"
            :placeholder="`例如：${index === 0 ? '预算每天 10 元，推荐办公本' : index === 1 ? '想租一台拍 vlog 的手机' : '帮我对比两款平板'}`"
            @update:model-value="(value) => form.quick_questions[index].text = value"
          /><a-switch v-model="form.quick_questions[index].enabled" checked-text="启用" unchecked-text="停用"/><button
            class="table-action danger"
            title="删除"
            @click="form.quick_questions.splice(index, 1)"
          >
            <Trash2 :size="16" />
          </button>
        </div>
      </div>
    </section>
    <section v-else-if="activeTab === 'guide'" class="panel config-list-panel config-tab-panel">
      <header>
        <div>
          <h3>AI 帮你选</h3>
          <p>配置首页场景标签，用户点击后直接发起对应的商品推荐</p>
        </div>
        <div class="banner-actions">
          <a-switch v-model="form.guide_section_enabled" checked-text="展示" unchecked-text="隐藏" />
          <button class="secondary-button" :disabled="form.guide_tags.length >= 20 || generatingTag" @click="addGuideTagByAI">
            <RefreshCw v-if="generatingTag" :size="16" class="spin"/><Sparkles v-else :size="16" />{{ generatingTag ? 'AI 生成中' : 'AI 添加标签' }}
          </button>
        </div>
      </header>
      <a-form :model="form" layout="vertical" class="guide-config-form">
        <a-form-item label="区块标题"><a-input v-model="form.guide_section_title" :max-length="20" show-word-limit placeholder="AI 帮你选" /></a-form-item>
      </a-form>
      <div class="guide-config-grid">
        <div v-for="(_, index) in form.guide_tags" :key="index" class="guide-config-row">
          <span>{{ index + 1 }}</span>
          <a-input v-model="form.guide_tags[index]" :max-length="20" placeholder="例如：商务办公" />
          <button class="table-action danger" title="删除" @click="form.guide_tags.splice(index,1)"><Trash2 :size="16" /></button>
        </div>
        <div v-if="!form.guide_tags.length" class="empty-state">暂无场景标签，点击右上角 AI 添加标签</div>
      </div>
    </section>
    <section v-else class="panel config-list-panel config-tab-panel">
      <header>
        <div>
          <h3>首页轮播海报</h3>
          <p>位于示例问题下方，支持点击跳转</p>
        </div>
        <div class="banner-actions">
          <a-switch v-model="form.banners_enabled" /><button
            class="secondary-button"
            @click="addBanner"
          >
            <Plus :size="16" />添加海报
          </button>
        </div>
      </header>
      <div class="banner-config-list">
        <div
          v-for="(banner, index) in form.banners"
          :key="index"
          class="banner-config-row"
        >
          <div class="banner-preview">
            <img v-if="banner.image_url" :src="bannerPreviewUrl(banner.image_url)" :alt="banner.title || '海报预览'" /><span
              v-else
              >暂无图片</span
            >
          </div>
          <div class="banner-fields">
            <a-input
              v-model="banner.title"
              placeholder="海报标题（可选）"/><button class="ai-inline-button" type="button" :disabled="!!aiGenerating" @click="generateContent('banner_title',banner)"><RefreshCw v-if="aiGenerating==='banner_title'&&contentTarget===banner" :size="14" class="spin"/><Sparkles v-else :size="14"/>{{aiGenerating==='banner_title'&&contentTarget===banner?'标题生成中…':'AI 生成标题'}}</button
            /><a-input
              v-model="banner.image_url"
              placeholder="图片 URL"/><button class="ai-inline-button" type="button" :disabled="!!imageGenerating" @click="suggestImage(banner)"><RefreshCw v-if="imageGenerating===banner" :size="14" class="spin"/><Image v-else :size="14"/>{{imageGenerating===banner?'选图中…':'AI 智能选图'}}</button
            /><a-input v-model="banner.link_url" placeholder="点击跳转 URL" />
          </div>
          <a-switch v-model="banner.enabled" /><button
            class="table-action danger"
            title="删除"
            @click="form.banners.splice(index, 1)"
          >
            <Trash2 :size="16" />
          </button>
        </div>
        <div v-if="!form.banners.length" class="empty-state">
          暂无海报，关闭时 H5 不占用空间
        </div>
      </div>
    </section>
  </div>
</template>
