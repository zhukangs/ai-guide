<script setup lang="ts">
import {
  ArrowUp,
  BarChart3,
  Brain,
  Calculator,
  Check,
  ChevronDown,
  ChevronRight,
  CircleHelp,
  Headphones,
  Heart,
  History,
  PackageSearch,
  Plus,
  RefreshCw,
  Search,
  ShoppingBag,
  Sparkles,
  Square,
  SquarePen,
  Trash2,
  X,
  UserRound,
  ThumbsUp,
  ThumbsDown,
  Star,
  ShieldCheck,
  TicketPercent,
} from '@lucide/vue'
import { computed, nextTick, onMounted, onUnmounted, reactive, ref } from 'vue'
import { deleteChatSession, getChatSession, listChatSessions, streamChatMessage } from './api/chat'
import { getPublicConfig, type PublicShortcut } from './api/config'
import { submitFeedback } from './api/feedback'
import { getProfile, updateProfile, getProductHistory, type UserProfile } from './api/profile'
import type { BusinessProduct } from './api/business'
import ProductCard from './components/ProductCard.vue'
import ComparisonView from './components/ComparisonView.vue'
import BusinessPanel from './components/BusinessPanel.vue'
import RecommendationGuide from './components/RecommendationGuide.vue'
import CouponCards from './components/CouponCards.vue'
import ProductHistory from './components/ProductHistory.vue'
import ProductRankingPanel from './components/ProductRankingPanel.vue'
import WebviewPanel from './components/WebviewPanel.vue'
import logoUrl from './assets/logo.png'
import aiGuideIpUrl from './assets/ai-guide-ip.webp'
import type { AttachedProduct, ChatMessage, ChatResponse, CompareAnalysis, ComparePair, HistorySession, Product } from './types/chat'
import { renderMarkdown } from './utils/markdown'
import { buildMessageSegments } from './utils/messageSegments'

const SESSION_KEY = 'ai-guide-session-id'
const CLIENT_KEY = 'ai-guide-client-id'
const CUSTOMER_SERVICE_URL = import.meta.env.VITE_CUSTOMER_SERVICE_URL ?? ''
// 人工客服链接：后台配置优先（/ai/v1/config 的 customer_service_url），未配置时回退环境变量
const customerServiceUrl = ref(CUSTOMER_SERVICE_URL)

function createClientId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  const bytes = new Uint8Array(16)
  if (typeof crypto !== 'undefined' && typeof crypto.getRandomValues === 'function') {
    crypto.getRandomValues(bytes)
  } else {
    for (let index = 0; index < bytes.length; index += 1) {
      bytes[index] = Math.floor(Math.random() * 256)
    }
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x40
  bytes[8] = (bytes[8] & 0x3f) | 0x80
  const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

const quickQuestions = ref([
  '想租一台适合办公的轻薄本',
  '学生党打游戏，预算每天 10 元',
  '推荐一部拍 vlog 清晰的手机',
  '对比两款商品的租金和租期',
])
const QUESTION_DISPLAY_COUNT = 3
const QUESTION_PAGE_COUNT = 3 // 一共只展示 3 页（9 条），其余通过换一换随机换入
const questionPage=ref(0)
const questionScroller=ref<HTMLElement|null>(null)
const shortcutBar=ref<HTMLElement|null>(null)
const questionPages=ref<string[][]>([])
function buildQuestionPages(){
  const visible=quickQuestions.value.slice(0,QUESTION_DISPLAY_COUNT*QUESTION_PAGE_COUNT)
  const pages:string[][]=[]
  for(let index=0;index<visible.length;index+=QUESTION_DISPLAY_COUNT)pages.push(visible.slice(index,index+QUESTION_DISPLAY_COUNT))
  questionPages.value=pages
}
async function rotateQuestions(){
  const scroller=questionScroller.value
  const pages=questionPages.value
  if(!scroller||pages.length<2)return
  // 换一换：从全部问题池随机取 3 条替换当前页（保证与当前页不完全重复）
  const pool=quickQuestions.value
  const current=pages[questionPage.value]||[]
  let picked:string[]
  do{
    picked=[...pool].sort(()=>Math.random()-0.5).slice(0,QUESTION_DISPLAY_COUNT)
  }while(picked.every(q=>current.includes(q)))
  pages[questionPage.value]=picked
}
function syncQuestionPage(){const scroller=questionScroller.value;if(!scroller)return;const pages=Array.from(scroller.children) as HTMLElement[];let nearest=0,distance=Number.POSITIVE_INFINITY;pages.forEach((page,index)=>{const current=Math.abs((page.offsetLeft-scroller.offsetLeft)-scroller.scrollLeft);if(current<distance){distance=current;nearest=index}});questionPage.value=nearest}
buildQuestionPages()
type BannerView={title?:string;image_url:string;link_url?:string;enabled?:boolean}
const banners=ref<BannerView[]>([]),bannersEnabled=ref(false),bannerIndex=ref(0)
let bannerTimer:number|undefined
const guideSectionEnabled=ref(true)
const guideSectionTitle=ref('AI 帮你选')
const thinkingEnabled=ref(false)
const guideTags=ref(['商务办公','旅行拍摄','日常通勤','游戏娱乐','学生学习','直播设备','短期出差','家庭娱乐'])

type ShortcutView = PublicShortcut & { iconComponent: typeof Sparkles }
const iconMap: Record<string, typeof Sparkles> = { BarChart3, PackageSearch, CircleHelp, Headphones, ShoppingBag, Heart, Sparkles, Star, Search, TicketPercent, Calculator }
const defaultShortcuts: ShortcutView[] = [
  { id: 1, name: '商品榜单', icon: 'BarChart3', iconComponent: BarChart3, action_type: 'panel', action_value: 'product-ranking', sort: 1 },
  { id: 2, name: '商品推荐', icon: 'PackageSearch', iconComponent: PackageSearch, action_type: 'panel', action_value: 'select', sort: 2 },
  { id: 3, name: '商品对比', icon: 'CircleHelp', iconComponent: CircleHelp, action_type: 'panel', action_value: 'compare', sort: 3 },
  { id: 4, name: '商品咨询', icon: 'Search', iconComponent: Search, action_type: 'panel', action_value: 'consult', sort: 4 },
  { id: 5, name: '优惠活动', icon: 'TicketPercent', iconComponent: TicketPercent, action_type: 'chat', action_value: 'coupons', sort: 5 },
  { id: 6, name: '联系客服', icon: 'Headphones', iconComponent: Headphones, action_type: 'chat', action_value: '联系客服', sort: 6 },
  { id: 7, name: '订单咨询', icon: 'ShoppingBag', iconComponent: ShoppingBag, action_type: 'panel', action_value: 'orders', sort: 7 },
  { id: 8, name: '猜你喜欢', icon: 'Heart', iconComponent: Heart, action_type: 'chat', action_value: '猜你喜欢', sort: 8 },
  { id: 9, name: '服务评价', icon: 'Star', iconComponent: Star, action_type: 'panel', action_value: 'feedback', sort: 9 },
  { id: 10, name: '租金试算', icon: 'Calculator', iconComponent: Calculator, action_type: 'panel', action_value: 'rent-calculator', sort: 10 },
]
const shortcuts = ref<ShortcutView[]>(defaultShortcuts)
const welcomeTitle = ref('你好，我是机汤 AI')
const welcomeCopy = ref('说说用途、预算和租期，我会从真实商品中帮你挑选。')

const input = ref('')
const selectedGuideTags = ref<string[]>([])
const guideDraft = ref('')
const sessionId = ref(localStorage.getItem(SESSION_KEY) ?? '')
const clientId = ref(localStorage.getItem(CLIENT_KEY) ?? createClientId())
const messages = ref<ChatMessage[]>([])
const isSending = ref(false)
const userScrolledUp = ref(false)
const errorMessage = ref('')
const lastQuestion = ref('')
const abortController = ref<AbortController | null>(null)
const messageList = ref<HTMLElement | null>(null)
const composerInput = ref<HTMLTextAreaElement | null>(null)
const attachedScroller = ref<HTMLElement | null>(null)
let attachedTouchStartX = 0
let attachedTouchScrollLeft = 0
const historyOpen = ref(false)
const profileOpen = ref(false)
const profileInfo = ref<'help'|'privacy'|null>(null)
const userProfile = ref<UserProfile>({})
const profileEditing = ref(false)
const nicknameInput = ref('')
const phoneInput = ref('')
const profileSaving = ref(false)
const profileTab = ref<'profile'|'products'>('profile')
const productHistory = ref<Product[]>([])
const productHistoryLoading = ref(false)
const productActionProduct = ref<Product | null>(null)
const evaluationOpen = ref(false)
const customerServiceOpen = ref(false)
const evaluationDone = ref(false)
let evalDoneTimer: number | undefined
const feedbackTimers = new Map<string, number>()
const evaluationRating = ref<'satisfied'|'unsatisfied'|''>('')
const evaluationTags = ref<string[]>([])
const evaluationComment = ref('')
const feedbackSubmitting = ref(false)
const historyLoading = ref(false)
const historyError = ref('')
const historySessions = ref<HistorySession[]>([])
const businessPanel = ref<'compare' | 'select' | 'orders' | 'consult' | 'rent' | null>(null)
const productRankingOpen = ref(false)
const webviewUrl = ref('')
const webviewTitle = ref('')
const attachedProducts = ref<AttachedProduct[]>([])
const recommendationActive = ref(false)

const hasConversation = computed(() => messages.value.length > 0)
const canSend = computed(() => input.value.trim().length > 0 && !isSending.value)

function startAttachedScroll(event: TouchEvent) {
  const touch = event.touches[0]
  if (!touch || !attachedScroller.value) return
  attachedTouchStartX = touch.clientX
  attachedTouchScrollLeft = attachedScroller.value.scrollLeft
}

function moveAttachedScroll(event: TouchEvent) {
  const touch = event.touches[0]
  const scroller = attachedScroller.value
  if (!touch || !scroller) return
  scroller.scrollLeft = attachedTouchScrollLeft + attachedTouchStartX - touch.clientX
}

async function toggleGuideTag(tag: string) {
  selectedGuideTags.value = selectedGuideTags.value.includes(tag)
    ? selectedGuideTags.value.filter((item) => item !== tag)
    : [...selectedGuideTags.value, tag]
  const nextDraft = selectedGuideTags.value.length
    ? `我想租适合${selectedGuideTags.value.join('、')}的商品，请帮我推荐`
    : ''
  let customText = input.value
  if (guideDraft.value && customText.includes(guideDraft.value)) {
    customText = customText.replace(guideDraft.value, '').replace(/^[；\s]+|[；\s]+$/g, '')
  }
  input.value = [customText, nextDraft].filter(Boolean).join('；')
  guideDraft.value = nextDraft
  await nextTick()
  composerInput.value?.focus()
}

onMounted(async () => {
  if (typeof history !== 'undefined' && 'scrollRestoration' in history) history.scrollRestoration = 'manual'
  updateAppHeight()
  window.addEventListener('resize', updateAppHeight)
  localStorage.setItem(CLIENT_KEY, clientId.value)
  // 加载用户资料（昵称/手机号），失败时静默保持匿名
  getProfile(clientId.value).then((profile) => {
    userProfile.value = profile
    nicknameInput.value = profile.nickname ?? ''
    phoneInput.value = profile.phone ?? ''
  }).catch(() => {})
  try {
    const config = await getPublicConfig()
    welcomeTitle.value = config.welcome.title
    welcomeCopy.value = config.welcome.copy
    if (config.customer_service_url) customerServiceUrl.value = config.customer_service_url
    if(config.quick_questions?.length){quickQuestions.value=config.quick_questions.slice(0,15);buildQuestionPages()}
    guideSectionEnabled.value=config.guide_section_enabled!==false
    guideSectionTitle.value=config.guide_section_title||'AI 帮你选'
    thinkingEnabled.value=Boolean(config.thinking_enabled)
    if(config.guide_tags?.length)guideTags.value=config.guide_tags
    bannersEnabled.value=Boolean(config.banners_enabled)
    banners.value=(config.banners||[]).filter(item=>item.enabled!==false&&item.image_url)
    if(bannersEnabled.value&&banners.value.length>1)bannerTimer=window.setInterval(()=>bannerIndex.value=(bannerIndex.value+1)%banners.value.length,4500)
    shortcuts.value = config.shortcuts.map((shortcut) => ({
      ...shortcut,
      name: shortcut.action_value === 'select' ? '商品推荐' : shortcut.name,
      iconComponent: iconMap[shortcut.icon] ?? Sparkles,
    }))
  } catch {
    // Keep local defaults so a temporary configuration outage never blocks chat.
  }
  if (sessionId.value) {
    try {
      await restoreSession(sessionId.value)
    } catch {
      sessionId.value = ''
      localStorage.removeItem(SESSION_KEY)
    }
  }
  // 快捷入口每次进页面都从最左开始，覆盖浏览器恢复的上次横向滚动位置
  await nextTick()
  resetShortcutBar()
  window.addEventListener('load', resetShortcutBar, { once: true })
})
onUnmounted(()=>{if(bannerTimer)window.clearInterval(bannerTimer);window.removeEventListener('resize',updateAppHeight)})

function updateAppHeight(){document.documentElement.style.setProperty('--app-height',`${window.innerHeight}px`)}

async function scrollToLatest(behavior: ScrollBehavior = 'smooth', force = false) {
  if (!force && userScrolledUp.value) return
  await nextTick()
  const list = messageList.value
  if (!list) return
  list.scrollTo({ top: list.scrollHeight, behavior })
}

// 流式输出期间跟踪用户是否停留在底部附近；上滑后不再自动跟随，结束时再拉回
function onMessageListScroll() {
  if (!isSending.value) return
  const list = messageList.value
  if (!list) return
  const distanceFromBottom = list.scrollHeight - list.scrollTop - list.clientHeight
  userScrolledUp.value = distanceFromBottom > 80
}

function resetShortcutBar(){const el=shortcutBar.value;if(el&&el.scrollLeft>0)el.scrollLeft=0}

function createStreamRenderer(append: (chunk: string) => void) {
  const queue: string[] = []
  let timer: number | null = null
  let finished = false
  let resolveFinished: (() => void) | null = null
  let finishPromise: Promise<void> | null = null

  const stopTimer = () => {
    if (timer !== null) window.clearInterval(timer)
    timer = null
  }
  const completeIfDrained = () => {
    if (!finished || queue.length) return
    stopTimer()
    resolveFinished?.()
    resolveFinished = null
  }
  const start = () => {
    if (timer !== null) return
    timer = window.setInterval(() => {
      if (!queue.length) {
        completeIfDrained()
        return
      }
      const batchSize = queue.length > 120 ? 4 : 2
      append(queue.splice(0, batchSize).join(''))
      completeIfDrained()
    }, 24)
  }

  return {
    enqueue(chunk: string) {
      // 新内容在 finish() 后到达（多轮思考场景：turn0 思考 → 搜索 → turn1 思考）：
      // 重置 finish 状态，让后续 finish() 能创建新的 Promise 等待新内容渲染完毕
      if (finished && finishPromise) {
        finished = false
        finishPromise = null
        resolveFinished = null
      }
      queue.push(...Array.from(chunk))
      start()
    },
    finish() {
      // 缓存 promise：多次调用 finish() 返回同一个 Promise，
      // 所有 .then() 回调都会在队列排空后触发，避免 resolver 被覆盖丢失
      if (finishPromise) return finishPromise
      finished = true
      if (!queue.length) {
        stopTimer()
        finishPromise = Promise.resolve()
        return finishPromise
      }
      finishPromise = new Promise<void>((resolve) => {
        resolveFinished = resolve
        start()
      })
      return finishPromise
    },
    cancel() {
      queue.length = 0
      finished = true
      stopTimer()
      resolveFinished?.()
      resolveFinished = null
      finishPromise = null
    },
  }
}

async function submit(
  question = input.value,
  compare?: ComparePair,
  options?: { promptName?: string; interactionType?: 'recommendation' | 'consult'; recommendationGuide?: boolean; silentAttached?: boolean },
) {
  const content = question.trim()
  if (!content || isSending.value) return
  const attached = attachedProducts.value
  const compareAttached = compare ? [compare.a, compare.b].map(businessProductToAttached) : []
  attachedProducts.value = []
  // 商品咨询：携带商品列表；商品对比：用选中的两件商品作为卡片种子，让 [[PRODUCT:]] 标记能在回复里渲染
  // silentAttached：猜你喜欢等场景下只把商品作为上下文发给 AI，不在用户消息中渲染商品卡片
  const seedProducts: Product[] | undefined = (attached.length && !options?.silentAttached)
    ? attached
    : compare
      ? [compare.a, compare.b].map(businessProductToProduct)
      : undefined
  input.value = ''
  selectedGuideTags.value = []
  guideDraft.value = ''
  lastQuestion.value = content
  errorMessage.value = ''
  messages.value.push({ id: createClientId(), role: 'user', content, products: seedProducts })
  const assistantMessage = reactive<ChatMessage>({
    id: createClientId(),
    role: 'assistant',
    content: '',
    contentFormat: 'markdown',
    streamStage: 'analyzing',
    elapsedSeconds: 0,
    usedProductSearch: false,
    products: seedProducts,
    compare,
    reasoning: '',
    reasoningCollapsed: true,
    recommendationGuide: options?.recommendationGuide,
  })
  messages.value.push(assistantMessage)
  isSending.value = true
  userScrolledUp.value = false
  abortController.value = new AbortController()
  let lastStreamScrollAt = 0
  let rawAssistantContent = ''
  const requestStartedAt = Date.now()
  const elapsedTimer = window.setInterval(() => {
    assistantMessage.elapsedSeconds = Math.floor((Date.now() - requestStartedAt) / 1000)
  }, 1000)
  let firstDeltaFired = false
  const streamRenderer = createStreamRenderer((chunk) => {
    rawAssistantContent += chunk
    // 所有场景都做清理：剥离 [[COMPARE_ANALYSIS]]、末尾 JSON 代码块等私有/结构化标记
    assistantMessage.content = visibleCompareReply(rawAssistantContent)
    const now = Date.now()
    if (now - lastStreamScrollAt >= 120) {
      lastStreamScrollAt = now
      void scrollToLatest()
    }
  })
  // 思考过程同样是逐 token 小 chunk 下发，走打字机渲染队列平滑输出，避免逐 chunk 触发响应式更新导致的卡顿突变
  const reasoningRenderer = createStreamRenderer((chunk) => {
    assistantMessage.reasoning = (assistantMessage.reasoning ?? '') + chunk
    const now = Date.now()
    if (now - lastStreamScrollAt >= 120) {
      lastStreamScrollAt = now
      void scrollToLatest()
    }
  })
  const finalResponse = ref<ChatResponse | null>(null)
  let streamCompleted = false
  // 思考停止防抖：模型多轮思考（turn0 思考 → 搜索 → turn1 思考）时，
  // turn0 的 onThinkingDone 不能立即停转圈——要等 800ms 确认没有新一轮思考。
  // 搜索阶段显式取消计时器（模型搜索后大概率继续思考），onThinking 也取消（重启转圈）。
  let reasoningStopTimer: number | null = null
  const scheduleReasoningStop = () => {
    if (reasoningStopTimer !== null) window.clearTimeout(reasoningStopTimer)
    reasoningStopTimer = window.setTimeout(() => {
      reasoningStopTimer = null
      void reasoningRenderer.finish().then(() => {
        assistantMessage.reasoningDone = true
      })
    }, 800)
  }
  const cancelReasoningStop = () => {
    if (reasoningStopTimer !== null) {
      window.clearTimeout(reasoningStopTimer)
      reasoningStopTimer = null
    }
  }
  await scrollToLatest()

  try {
    await streamChatMessage(
      {
        message: content,
        session_id: sessionId.value || undefined,
        client_id: clientId.value,
        ...(compare
          ? { attached_product: compareAttached, prompt_name: '商品对比', interaction_type: 'compare' as const }
          : attached.length
          ? {
              attached_product: attached,
              prompt_name: options?.promptName || '商品咨询',
              interaction_type: (options?.interactionType || 'consult') as 'consult',
            }
          : options?.promptName || recommendationActive.value
          ? {
              prompt_name: options?.promptName || '商品推荐',
              ...(options?.interactionType ? { interaction_type: options.interactionType } : {}),
            }
          : {}),
      },
      {
        onSession: (id) => {
          sessionId.value = id
          localStorage.setItem(SESSION_KEY, id)
        },
        onStage: (stage) => {
          if (stage === 'completed') streamCompleted = true
          else assistantMessage.streamStage = stage
          if (stage === 'searching') {
            assistantMessage.usedProductSearch = true
            // 搜索商品阶段：模型搜索后大概率继续思考，取消停止计时器
            cancelReasoningStop()
          }
          // composing/completed：模型在生成正文，思考大概率已结束
          if (stage === 'composing') {
            scheduleReasoningStop()
          }
          if (stage === 'completed') {
            // 流结束：等打字机渲染完即停
            void reasoningRenderer.finish().then(() => {
              assistantMessage.reasoningDone = true
            })
          }
          void scrollToLatest()
        },
        onThinking: (chunk) => {
          // 新一轮思考内容到达：取消待停止计时器，重启转圈
          cancelReasoningStop()
          if (assistantMessage.reasoningDone) {
            assistantMessage.reasoningDone = false
          }
          reasoningRenderer.enqueue(chunk)
        },
        onThinkingDone: () => {
          // 后端信号：模型从 thinking 切到正文/工具。但不立即停转圈——
          // 模型可能在工具调用后继续思考，用 800ms 防抖确认无新一轮思考
          scheduleReasoningStop()
        },
        onDelta: (chunk) => {
          // 兜底：首个正文 chunk 到达，思考大概率已结束，用防抖确认
          if (!firstDeltaFired) {
            firstDeltaFired = true
            scheduleReasoningStop()
          }
          streamRenderer.enqueue(chunk)
        },
        onProducts: (products) => {
          const existing = assistantMessage.products ?? []
          const seen = new Set(existing.map((product) => String(product.item_id)))
          const merged = [...existing, ...products.filter((product) => !seen.has(String(product.item_id)))]
          // 不再截断：保留全部搜索结果，由 [[PRODUCT:]] 标记决定渲染哪些卡片。
          // 之前 slice(0,3) 按到达顺序截断，会丢掉模型实际推荐但排在后面的商品，
          // 导致其标记无法匹配到 product 对象、卡片不渲染。
          assistantMessage.products = merged
        },
        onResult: (response) => {
          finalResponse.value = response
        },
      },
      abortController.value.signal,
    )
    await streamRenderer.finish()
    await reasoningRenderer.finish()
    // 兜底：流正常结束后确保思考过程标记完成（thinking_done/delta/stage 任意信号未到达时）
    // 先完成所有数据设置（suggestions/coupons/streamStage），再做最终滚动，
    // 避免滚动后 DOM 变化导致 distFromBottom 偏移
    assistantMessage.reasoningDone = true
    if (compare) {
      assistantMessage.compareAnalysis = parseCompareAnalysis(rawAssistantContent)
      assistantMessage.content = visibleCompareReply(rawAssistantContent)
    }
    if (streamCompleted) assistantMessage.streamStage = 'completed'
    if (finalResponse.value) {
      if (compare && finalResponse.value.compare_analysis) {
        assistantMessage.compareAnalysis = finalResponse.value.compare_analysis
      }
      const toolProducts = finalResponse.value.products ?? []
      const existing = assistantMessage.products ?? []
      const seen = new Set(existing.map((p) => String(p.item_id)))
      const merged = [...existing, ...toolProducts.filter((p) => !seen.has(String(p.item_id)))]
      // 不截断：保留全部商品，由 [[PRODUCT:]] 标记决定渲染哪些卡片
      assistantMessage.products = merged.length ? merged : undefined
      assistantMessage.suggestions = finalResponse.value.suggestions
      assistantMessage.coupons = finalResponse.value.coupons
      // 使用后端修补后的 reply 覆盖流式内容：后端 ensureProductMarkers 已补全缺失的
      // [[PRODUCT:]] 标记，覆盖后可确保每个推荐商品都有对应的商品卡片
      if (finalResponse.value.reply) {
        rawAssistantContent = finalResponse.value.reply
        assistantMessage.content = visibleCompareReply(rawAssistantContent)
      }
    }
    if (!assistantMessage.content) assistantMessage.content = '暂时没有生成有效回答。'
    await scrollToLatest('auto', true)
  } catch (error) {
    streamRenderer.cancel()
    reasoningRenderer.cancel()
    cancelReasoningStop()
    // 出错/中断时停止思考 spinner，避免一直转
    assistantMessage.reasoningDone = true
    if (error instanceof DOMException && error.name === 'AbortError') {
      assistantMessage.streamStage = undefined
      if (!assistantMessage.content) {
        messages.value = messages.value.filter((message) => message.id !== assistantMessage.id)
      }
      return
    }
    if (!assistantMessage.content) {
      messages.value = messages.value.filter((message) => message.id !== assistantMessage.id)
    }
    errorMessage.value = error instanceof Error ? error.message : '网络开小差了，请稍后重试。'
  } finally {
    window.clearInterval(elapsedTimer)
    streamRenderer.cancel()
    reasoningRenderer.cancel()
    cancelReasoningStop()
    // 终极兜底：无论如何离开 submit，思考 spinner 都应停止
    assistantMessage.reasoningDone = true
    // 先强制拉回底部（用 auto 瞬时滚动，避免 smooth 动画过程中 onMessageListScroll
    // 误判为用户上滑），再解除 isSending 和 userScrolledUp
    await scrollToLatest('auto', true)
    userScrolledUp.value = false
    isSending.value = false
    abortController.value = null
  }
}

function stopGenerating() {
  abortController.value?.abort()
  isSending.value = false
}

async function startNewChat() {
  abortController.value?.abort()
  sessionId.value = ''
  localStorage.removeItem(SESSION_KEY)
  messages.value = []
  attachedProducts.value = []
  input.value = ''
  selectedGuideTags.value = []
  guideDraft.value = ''
  recommendationActive.value = false
  input.value = ''
  errorMessage.value = ''
  historyOpen.value = false
}

async function openHistory() {
  historyOpen.value = true
  historyLoading.value = true
  historyError.value = ''
  try {
    historySessions.value = await listChatSessions(clientId.value)
  } catch (error) {
    historyError.value = error instanceof Error ? error.message : '历史会话加载失败'
  } finally {
    historyLoading.value = false
  }
}

async function restoreSession(id: string) {
  const detail = await getChatSession(id, clientId.value)
  sessionId.value = detail.session_id
  localStorage.setItem(SESSION_KEY, detail.session_id)
  messages.value = detail.messages.map((message) => ({
    id: message.id,
    role: message.role,
    content: message.content,
    contentFormat: message.content_format === 'markdown' ? 'markdown' : 'plain_text',
    products: message.products,
    compare: message.compare,
    compareAnalysis: message.compare_analysis,
    recommendationGuide: message.recommendation_guide,
    suggestions: message.suggestions,
    coupons: message.coupons,
  }))
  recommendationActive.value = messages.value.some((message) => message.recommendationGuide)
  errorMessage.value = ''
  historyOpen.value = false
  // 恢复长会话时直接定位到底部，避免从第一条消息逐屏播放滚动动画。
  await scrollToLatest('auto')
}

async function removeSession(id: string) {
  await deleteChatSession(id, clientId.value)
  historySessions.value = historySessions.value.filter((session) => session.session_id !== id)
  if (sessionId.value === id) await startNewChat()
}

function handleShortcut(shortcut: ShortcutView) {
  if (shortcut.action_value === 'product-ranking') {
    productRankingOpen.value = true
    return
  }
  if (shortcut.action_type === 'url' && shortcut.action_value) {
    webviewUrl.value = shortcut.action_value
    webviewTitle.value = shortcut.name
    return
  }
  if (shortcut.action_value === 'select') {
    recommendationActive.value = true
    void submit(
      '帮我推荐商品',
      undefined,
      { promptName: '商品推荐', interactionType: 'recommendation', recommendationGuide: true },
    )
    return
  }
  if (shortcut.action_value === 'coupons') {
    void submit('帮我看看当前有哪些值得关注的平台优惠活动', undefined, { promptName: '优惠活动' })
    return
  }
  if (shortcut.action_value === 'rent-calculator') {
    businessPanel.value = 'rent'
    return
  }
  if (shortcut.action_type === 'panel' && ['select', 'compare', 'consult', 'orders', 'rent'].includes(shortcut.action_value ?? '')) {
    businessPanel.value = shortcut.action_value as 'select' | 'compare' | 'consult' | 'orders' | 'rent'
    return
  }
  if(shortcut.action_type==='panel'&&shortcut.action_value==='feedback'){openEvaluation();return}
  if (shortcut.action_value === '猜你喜欢') {
    if (isSending.value) return
    void (async () => {
      try {
        const history = await getProductHistory(clientId.value)
        if (history.length >= 1) {
          const shuffled = [...history].sort(() => Math.random() - 0.5).slice(0, 3)
          attachedProducts.value = shuffled.map(productToAttached)
          void submit('根据我浏览过的这几款商品，帮我推荐我可能喜欢的商品', undefined, { promptName: '猜你喜欢', interactionType: 'consult', silentAttached: true })
        } else {
          void submit('猜你喜欢')
        }
      } catch {
        void submit('猜你喜欢')
      }
    })()
    return
  }
  if (shortcut.action_value === '联系客服') {
    customerServiceOpen.value = true
    return
  }
  if (shortcut.action_type === 'chat') void submit(shortcut.action_value || shortcut.name)
}

function submitRecommendation(message: string) {
  recommendationActive.value = true
  void submit(message, undefined, { promptName: '商品推荐' })
}

async function focusRecommendationInput() {
  await nextTick()
  composerInput.value?.focus()
}

function submitFromBusinessPanel(message: string, payload?: { compare?: ComparePair }) {
  businessPanel.value = null
  void submit(message, payload?.compare)
}

function consultFromBusinessPanel(products: BusinessProduct[]) {
  attachedProducts.value = products.map((product) => ({
    item_id: String(product.id),
    title: product.title,
    image_url: product.image,
    daily_price: product.dailyPrice,
    rent_period_text: product.tags?.[0],
    tags: product.tags,
    item_no: product.itemNo,
  }) as AttachedProduct)
  businessPanel.value = null
}

function rentFromBusinessPanel(product: BusinessProduct) {
  consultFromBusinessPanel([product])
  businessPanel.value = null
  void submit('帮我试算这款商品不同租期的总租金', undefined, { promptName: '租金试算', interactionType: 'consult' })
}

function removeAttachedProduct(itemId: string | number) {
  attachedProducts.value = attachedProducts.value.filter((product) => String(product.item_id) !== String(itemId))
}

/** 把业务侧商品转成消息里通用的 Product，用于商品对比等场景的卡片种子 */
function businessProductToProduct(product: BusinessProduct): Product {
  return {
    item_id: String(product.id),
    title: product.title,
    image_url: product.image,
    daily_price: product.dailyPrice,
    rent_period_text: product.tags?.[0],
    tags: product.tags,
  }
}

function businessProductToAttached(product: BusinessProduct): AttachedProduct {
  return {
    ...businessProductToProduct(product),
    condition: product.condition,
    memory: product.memory,
    color: product.color,
    rent_count: product.rentCount,
    item_no: product.itemNo,
  } as AttachedProduct
}

function visibleCompareReply(content: string): string {
  // 截断 [[COMPARE_ANALYSIS]] 及之后的结构化分析标记
  const markerIndex = content.indexOf('[[COMPARE_ANALYSIS]]')
  let visible = markerIndex >= 0 ? content.slice(0, markerIndex) : content
  // 剥离末尾的结构化 JSON 代码块（模型偶尔以 ```json 输出商品数据而非用协议标记）
  visible = visible.replace(/\n*```(?:json)?\s*\{[\s\S]*?\}\s*```\s*$/, '')
  return visible.trimEnd()
}

function parseCompareAnalysis(content: string): CompareAnalysis | undefined {
  const matched = content.match(/\[\[COMPARE_ANALYSIS\]\]([\s\S]*?)\[\[\/COMPARE_ANALYSIS\]\]/)
  if (!matched) return undefined
  try {
    const raw = JSON.parse(matched[1].trim()) as Record<string, unknown>
    const side = (value: unknown): 'a' | 'b' | 'tie' => value === 'a' || value === 'b' ? value : 'tie'
    const short = (value: unknown, max = 80) => String(value ?? '').trim().slice(0, max)
    const list = (value: unknown) => Array.isArray(value)
      ? value.map((item) => short(item, 32)).filter(Boolean).slice(0, 3)
      : []
    const dimensions = Array.isArray(raw.dimensions)
      ? raw.dimensions.slice(0, 4).map((item) => {
          const row = item && typeof item === 'object' ? item as Record<string, unknown> : {}
          return { label: short(row.label, 12), a: short(row.a, 36), b: short(row.b, 36), winner: side(row.winner) }
        }).filter((row) => row.label && (row.a || row.b))
      : []
    return {
      winner: side(raw.winner),
      verdict: short(raw.verdict, 100),
      aBestFor: short(raw.a_best_for, 60),
      bBestFor: short(raw.b_best_for, 60),
      aHighlights: list(raw.a_highlights),
      bHighlights: list(raw.b_highlights),
      dimensions,
    }
  } catch {
    return undefined
  }
}

function formatHistoryTime(timestamp: number) {
  return new Intl.DateTimeFormat('zh-CN', { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' })
    .format(new Date(timestamp * 1000))
}

function openProduct(product: Product) {
  if (product.detail_url) {
    window.location.href = product.detail_url
  }
}

// 商品记录点击：弹出操作选择（商品咨询 / 租金试算）
function openProductAction(product: Product) {
  productActionProduct.value = product
}

// 商品榜单点击：关闭榜单弹窗，弹出操作选择（商品咨询 / 租金试算）
function openRankingProduct(product: Product) {
  productRankingOpen.value = false
  productActionProduct.value = product
}

function productToAttached(product: Product): AttachedProduct {
  return {
    ...product,
    item_id: String(product.item_id),
    context: [
      `商品：${product.title}`,
      `商品ID：${product.item_id}`,
      product.daily_price && product.daily_price !== '0' ? `日租金：${product.daily_price}元` : '',
    ].filter(Boolean).join('；'),
  }
}

function handleProductAction(action: 'consult' | 'rent') {
  const product = productActionProduct.value
  if (!product) return
  productActionProduct.value = null
  profileOpen.value = false
  const attached = productToAttached(product)
  if (action === 'consult') {
    attachedProducts.value = [attached]
  } else {
    attachedProducts.value = [attached]
    void submit('帮我试算这款商品不同租期的总租金', undefined, { promptName: '租金试算', interactionType: 'consult' })
  }
}

// "我的"面板：打开时加载用户资料 + 商品记录
function openProfile() {
  profileOpen.value = true
  void loadProductHistory()
}

async function loadProductHistory() {
  productHistoryLoading.value = true
  try {
    productHistory.value = await getProductHistory(clientId.value)
  } catch {
    productHistory.value = []
  } finally {
    productHistoryLoading.value = false
  }
}

async function saveProfile() {
  const nickname = nicknameInput.value.trim()
  const phone = phoneInput.value.trim()
  profileSaving.value = true
  try {
    const updated = await updateProfile(clientId.value, {
      nickname: nickname || undefined,
      phone: phone || undefined,
    })
    userProfile.value = updated
    profileEditing.value = false
  } catch (e) {
    errorMessage.value = e instanceof Error ? e.message : '保存失败，请稍后重试。'
  } finally {
    profileSaving.value = false
  }
}

function maskPhone(phone: string): string {
  if (phone.length === 11) return phone.slice(0, 3) + '****' + phone.slice(7)
  return phone
}

async function rateMessage(message:ChatMessage,rating:'like'|'dislike'){
  if(message.feedback===rating)return
  try{await submitFeedback({feedback_type:'message',session_id:sessionId.value,client_id:clientId.value,message_ref:message.id,rating,message_excerpt:message.content});message.feedback=rating;flashFeedback(message,'感谢反馈')}catch{errorMessage.value='评价提交失败，请稍后重试。'}
}
function flashFeedback(message:ChatMessage,text:string){
  message.feedbackToast=text
  window.clearTimeout(feedbackTimers.get(message.id))
  feedbackTimers.set(message.id,window.setTimeout(()=>{message.feedbackToast=undefined;feedbackTimers.delete(message.id)},1600))
}
function openEvaluation(){evaluationDone.value=false;evaluationOpen.value=true}
function closeEvaluation(){window.clearTimeout(evalDoneTimer);evaluationOpen.value=false;evaluationDone.value=false;evaluationRating.value='';evaluationTags.value=[];evaluationComment.value=''}
async function submitServiceEvaluation(){if(!evaluationRating.value)return;feedbackSubmitting.value=true;try{await submitFeedback({feedback_type:'service',session_id:sessionId.value,client_id:clientId.value,rating:evaluationRating.value,tags:evaluationTags.value,comment:evaluationComment.value});evaluationDone.value=true;window.clearTimeout(evalDoneTimer);evalDoneTimer=window.setTimeout(closeEvaluation,1500)}catch{errorMessage.value='评价提交失败，请稍后重试。'}finally{feedbackSubmitting.value=false}}
function toggleTag(tag:string){evaluationTags.value=evaluationTags.value.includes(tag)?evaluationTags.value.filter(x=>x!==tag):[...evaluationTags.value,tag]}
function openBanner(banner:BannerView){if(banner.link_url)window.location.href=banner.link_url}

function toggleProgress(message: ChatMessage) {
  message.progressCollapsed = !message.progressCollapsed
}

function toggleReasoning(message: ChatMessage) {
  message.reasoningCollapsed = !message.reasoningCollapsed
}

function progressStatus(message: ChatMessage): string {
  if (message.streamStage === 'completed') return '回答已整理完成'
  if (message.streamStage === 'searching') return '正在查询真实商品数据，请稍候'
  if (message.streamStage === 'composing') return '信息已准备好，正在组织回答'
  const seconds = message.elapsedSeconds ?? 0
  if (seconds >= 20) return '问题需要更多分析，仍在持续处理中'
  if (seconds >= 8) return '正在深入理解需求并核对关键信息'
  return '正在理解你的问题'
}
</script>

<template>
  <main class="app-shell" :class="{ 'has-conversation': hasConversation }">
    <header class="topbar">
      <button class="icon-button" type="button" aria-label="个人设置" title="个人设置" @click="openProfile()">
        <UserRound :size="21" />
      </button>
      <div class="brand-lockup">
        <span class="brand-mark"><img :src="logoUrl" class="brand-logo" alt="机汤 AI" /></span>
        <span>机汤 AI 导购</span>
      </div>
      <div class="topbar-actions">
        <button class="icon-button" type="button" aria-label="新建会话" title="新建会话" @click="startNewChat">
          <SquarePen :size="20" />
        </button>
        <button class="icon-button" type="button" aria-label="历史会话" title="历史会话" @click="openHistory">
          <History :size="20" />
        </button>
      </div>
    </header>

    <section v-if="!hasConversation" class="welcome" aria-labelledby="welcome-title">
      <div class="home-hero">
        <div class="home-hero-copy">
          <p class="eyebrow"><Sparkles :size="13" />智能租赁顾问</p>
          <h1 id="welcome-title">{{ welcomeTitle }}</h1>
          <p class="welcome-copy">{{ welcomeCopy }}</p>
        </div>
        <img :src="aiGuideIpUrl" class="home-ip" alt="机汤 AI 租赁顾问" />
      </div>

      <div class="discovery-panel"><div class="question-panel">
        <h2><span><Sparkles :size="17" />试试这样问我</span><button v-if="questionPages.length>1" type="button" @click="rotateQuestions"><RefreshCw :size="13"/>换一换</button></h2>
        <div ref="questionScroller" class="question-scroller" @scroll.passive="syncQuestionPage">
          <div v-for="(page,pageIndex) in questionPages" :key="pageIndex" class="question-page">
            <button
              v-for="question in page"
              :key="question"
              class="question-row"
              type="button"
              @click="submit(question)"
            >
              <span class="question-icon"><Sparkles :size="14" /></span>
              <span>{{ question }}</span>
              <ChevronRight :size="17" aria-hidden="true" />
            </button>
          </div>
        </div>
        <div v-if="questionPages.length>1" class="question-dots" aria-hidden="true"><i v-for="(_,index) in questionPages" :key="index" :class="{active:index===questionPage}"></i></div>
      </div>
      <section v-if="guideSectionEnabled&&guideTags.length" class="guide-section">
        <h2>{{ guideSectionTitle }}</h2>
        <div class="guide-tags">
          <button v-for="tag in guideTags" :key="tag" type="button" :class="{ active: selectedGuideTags.includes(tag) }" @click="toggleGuideTag(tag)">
            <Check v-if="selectedGuideTags.includes(tag)" :size="13" />{{ tag }}
          </button>
        </div>
      </section>
      </div>
      <div v-if="bannersEnabled&&banners.length" class="banner-carousel"><button v-for="(banner,index) in banners" v-show="index===bannerIndex" :key="banner.image_url" type="button" @click="openBanner(banner)"><img :src="banner.image_url" :alt="banner.title||'活动海报'"><span v-if="banner.title">{{banner.title}}</span></button><div v-if="banners.length>1" class="banner-dots"><i v-for="(_,index) in banners" :key="index" :class="{active:index===bannerIndex}" @click="bannerIndex=index"></i></div></div>
    </section>

    <section v-else ref="messageList" class="message-list" aria-live="polite" @scroll.passive="onMessageListScroll">
      <template v-for="message in messages" :key="message.id">
      <article
        class="message"
        :class="[
          message.role,
          {
            'has-product-list': message.role === 'user' && Boolean(message.products?.length),
            'single-product': message.role === 'user' && message.products?.length === 1,
          },
        ]"
      >
        <div v-if="message.role === 'assistant'" class="assistant-label">
          <span class="mini-mark"><Sparkles :size="14" /></span>
          机汤 AI
        </div>
        <div v-if="message.streamStage" class="stream-progress" :class="{ collapsed: message.progressCollapsed }">
          <button
            class="progress-heading progress-toggle"
            type="button"
            :aria-expanded="!message.progressCollapsed"
            :aria-label="message.progressCollapsed ? '展开回答过程' : '收起回答过程'"
            @click="toggleProgress(message)"
          >
            <span class="progress-heading-copy">
              <strong>{{ progressStatus(message) }}</strong>
              <small v-if="message.streamStage !== 'completed'">已处理 {{ message.elapsedSeconds ?? 0 }} 秒，内容生成后会立即显示</small>
            </span>
            <ChevronDown :size="18" :class="{ collapsed: message.progressCollapsed }" />
          </button>
          <div v-show="!message.progressCollapsed" class="progress-details">
            <div v-if="message.streamStage !== 'completed'" class="progress-live-status" aria-live="polite">
              <span class="progress-live-brain" aria-hidden="true"><Brain :size="16" :stroke-width="2" /></span>
              <span>{{ progressStatus(message) }}</span>
              <button v-if="(message.elapsedSeconds ?? 0) >= 15" type="button" @click.stop="stopGenerating">停止等待</button>
            </div>
            <div class="progress-track"><span :style="{ width: message.streamStage === 'analyzing' ? '25%' : message.streamStage === 'searching' ? '55%' : message.streamStage === 'composing' ? '82%' : '100%' }"></span></div>
            <div class="progress-line" :class="{ active: message.streamStage === 'analyzing' }">
              <RefreshCw v-if="message.streamStage === 'analyzing'" :size="16" />
              <Check v-else :size="16" />
              分析你的需求
              <button
                v-if="thinkingEnabled"
                class="reasoning-inline-toggle"
                type="button"
                :aria-expanded="!message.reasoningCollapsed"
                @click="toggleReasoning(message)"
              >
                <RefreshCw v-if="!message.reasoningDone" :size="13" class="spin" />
                <Check v-else :size="13" />
                {{ message.reasoningDone ? '思考过程' : '正在思考' }}
                <ChevronDown :size="14" :class="{ collapsed: message.reasoningCollapsed }" />
              </button>
            </div>
            <div
              v-if="message.reasoning || !message.reasoningDone"
              class="reasoning-inline"
              :class="{ collapsed: message.reasoningCollapsed }"
            >
              <div v-show="!message.reasoningCollapsed" class="reasoning-inline-content">
                <template v-if="message.reasoning">{{ message.reasoning }}</template>
                <span v-else class="reasoning-placeholder">正在思考...</span>
              </div>
            </div>
            <div v-if="message.usedProductSearch" class="progress-line" :class="{ active: message.streamStage === 'searching' }">
              <RefreshCw v-if="message.streamStage === 'searching'" :size="16" />
              <Check v-else-if="message.streamStage === 'composing' || message.streamStage === 'completed'" :size="16" />
              <span v-else class="progress-dot"></span>
              搜索匹配商品
            </div>
            <div class="progress-line" :class="{ active: message.streamStage === 'composing' }">
              <RefreshCw v-if="message.streamStage === 'composing'" :size="16" />
              <Check v-else-if="message.streamStage === 'completed'" :size="16" />
              <span v-else class="progress-dot"></span>
              整理内容开始回答
            </div>
          </div>
        </div>
        <div
          v-if="message.role === 'assistant' && message.contentFormat === 'markdown'"
          class="message-content content-flow"
        >
          <template v-for="segment in buildMessageSegments(message)" :key="segment.key">
            <div
              v-if="segment.type === 'markdown'"
              class="markdown-body"
              v-html="renderMarkdown(segment.content)"
            ></div>
            <ProductCard v-else-if="segment.type === 'product'" :product="segment.product" @open="openProduct" />
            <ComparisonView
              v-else-if="segment.type === 'compare'"
              :a="message.compare!.a"
              :b="message.compare!.b"
              :analysis="message.compareAnalysis"
              :loading="Boolean(message.streamStage && message.streamStage !== 'completed')"
            />
          </template>
        </div>
        <div v-else class="message-content">{{ message.content }}</div>

        <RecommendationGuide
          v-if="message.role === 'assistant' && message.recommendationGuide && (!message.streamStage || message.streamStage === 'completed')"
          @submit="submitRecommendation"
          @describe="focusRecommendationInput"
        />
        <CouponCards v-if="message.role==='assistant'&&message.coupons?.length" :coupons="message.coupons" />

        <div
          v-if="message.role === 'user' && message.products?.length"
          class="consult-cards"
          :class="{ 'is-single': message.products.length === 1 }"
        >
          <button
            v-for="product in message.products"
            :key="product.item_id"
            type="button"
            class="consult-card"
            :class="{ 'is-disabled': !product.detail_url }"
            :aria-disabled="!product.detail_url"
            @click="openProduct(product)"
          >
            <img v-if="product.image_url" :src="product.image_url" :alt="product.title" />
            <span v-else class="consult-card-placeholder"><Search :size="16" /></span>
            <span class="consult-card-main">
              <strong>{{ product.title }}</strong>
              <span v-if="product.daily_price && product.daily_price !== '0'" class="consult-card-price">¥{{ product.daily_price }}<small>/天</small></span>
            </span>
          </button>
        </div>

        <div v-if="message.role==='assistant'&&(!message.streamStage||message.streamStage==='completed')&&message.content" class="message-feedback"><span>这条回答有帮助吗？</span><button type="button" :class="{active:message.feedback==='like'}" aria-label="点赞" @click="rateMessage(message,'like')"><ThumbsUp :size="16"/></button><button type="button" :class="{active:message.feedback==='dislike'}" aria-label="点踩" @click="rateMessage(message,'dislike')"><ThumbsDown :size="16"/></button><Transition name="fb-toast"><span v-if="message.feedbackToast" class="fb-toast"><Check :size="13"/>{{message.feedbackToast}}</span></Transition></div>
      </article>
      <section v-if="message.role === 'assistant' && message.suggestions?.length" class="follow-ups" aria-label="你可以继续问">
        <strong>你可以继续问</strong>
        <div>
          <button v-for="suggestion in message.suggestions" :key="suggestion" type="button" @click="submit(suggestion)">
            <Sparkles :size="14" />{{ suggestion }}
          </button>
        </div>
      </section>
      </template>

      <article v-if="errorMessage" class="error-panel" role="alert">
        <strong>这次没有成功完成</strong>
        <p>{{ errorMessage }}</p>
        <button type="button" @click="submit(lastQuestion)"><RefreshCw :size="15" />重新尝试</button>
      </article>
    </section>

    <footer class="composer-area">
      <nav ref="shortcutBar" class="shortcut-bar" aria-label="快捷功能">
        <button v-for="shortcut in shortcuts" :key="shortcut.id" type="button" @click="handleShortcut(shortcut)">
          <component :is="shortcut.iconComponent" :size="18" />
          <span>{{ shortcut.name }}</span>
        </button>
      </nav>
      <div
        v-if="attachedProducts.length"
        ref="attachedScroller"
        class="consult-cards consult-cards--composer"
        @touchstart="startAttachedScroll"
        @touchmove.prevent="moveAttachedScroll"
      >
        <div
          v-for="product in attachedProducts"
          :key="product.item_id"
          class="consult-card consult-card--removable"
        >
          <img v-if="product.image_url" :src="product.image_url" :alt="product.title" />
          <span v-else class="consult-card-placeholder"><Search :size="16" /></span>
          <span class="consult-card-main">
            <strong>{{ product.title }}</strong>
            <span v-if="product.daily_price && product.daily_price !== '0'" class="consult-card-price">¥{{ product.daily_price }}<small>/天</small></span>
          </span>
          <button type="button" class="consult-card-remove" aria-label="移除咨询商品" title="移除" @click="removeAttachedProduct(product.item_id)">
            <X :size="16" />
          </button>
        </div>
      </div>
      <form class="composer" @submit.prevent="submit()">
        <button class="add-button" type="button" aria-label="更多功能" title="更多功能">
          <Plus :size="21" />
        </button>
        <textarea
          ref="composerInput"
          v-model="input"
          rows="1"
          maxlength="500"
          enterkeyhint="send"
          placeholder="描述你想租的商品和使用场景"
          aria-label="输入消息"
          @keydown.enter.exact.prevent="submit()"
        ></textarea>
        <button
          v-if="isSending"
          class="send-button stop"
          type="button"
          aria-label="停止生成"
          title="停止生成"
          @click="stopGenerating"
        >
          <Square :size="14" fill="currentColor" />
        </button>
        <button v-else class="send-button" type="submit" :disabled="!canSend" aria-label="发送" title="发送">
          <ArrowUp :size="20" />
        </button>
      </form>
      <p class="ai-notice">内容由 AI 生成，商品信息以详情页为准</p>
    </footer>

    <div v-if="historyOpen" class="history-layer" @click.self="historyOpen = false">
      <aside class="history-drawer" aria-label="历史会话">
        <header class="history-header">
          <div>
            <span>最近 30 天</span>
            <strong>历史会话</strong>
          </div>
          <button class="icon-button" type="button" aria-label="关闭历史会话" title="关闭" @click="historyOpen = false">
            <X :size="21" />
          </button>
        </header>
        <div class="history-list">
          <p v-if="historyLoading" class="history-state">正在加载...</p>
          <p v-else-if="historyError" class="history-state error">{{ historyError }}</p>
          <p v-else-if="!historySessions.length" class="history-state">还没有历史会话</p>
          <template v-else>
            <div v-for="session in historySessions" :key="session.session_id" class="history-row" :class="{ active: session.session_id === sessionId }">
              <button class="history-main" type="button" @click="restoreSession(session.session_id)">
                <strong>{{ session.title }}</strong>
                <span>{{ formatHistoryTime(session.updated_at) }}</span>
              </button>
              <button class="history-delete" type="button" aria-label="删除会话" title="删除会话" @click="removeSession(session.session_id)">
                <Trash2 :size="17" />
              </button>
            </div>
          </template>
        </div>
        <button class="history-new" type="button" @click="startNewChat">
          <SquarePen :size="18" />创建新会话
        </button>
      </aside>
    </div>
    <div v-if="profileOpen" class="history-layer profile-layer" @click.self="profileOpen=false">
      <aside class="history-drawer profile-drawer">
        <header class="history-header">
          <div>
            <span>{{ userProfile.nickname || '匿名访客' }}</span>
            <strong>我的</strong>
          </div>
          <button class="icon-button" type="button" title="关闭" @click="profileOpen=false">
            <X :size="21"/>
          </button>
        </header>

        <!-- 用户资料卡 -->
        <div class="profile-card">
          <div class="profile-avatar">{{ (userProfile.nickname || '访')[0] }}</div>
          <div class="profile-card-info">
            <strong>{{ userProfile.nickname || '匿名访客' }}</strong>
            <small v-if="userProfile.phone">{{ maskPhone(userProfile.phone) }}</small>
            <small v-else>未绑定手机号</small>
          </div>
          <button v-if="!profileEditing" type="button" class="profile-edit-btn" @click="profileEditing=true">编辑</button>
        </div>

        <!-- 编辑态 -->
        <div v-if="profileEditing" class="profile-edit">
          <label class="profile-edit-field">
            <span>昵称</span>
            <input v-model="nicknameInput" maxlength="32" placeholder="设置你的昵称" />
          </label>
          <label class="profile-edit-field">
            <span>手机号</span>
            <input v-model="phoneInput" maxlength="11" placeholder="绑定手机号" type="tel" inputmode="numeric" />
          </label>
          <div class="profile-edit-actions">
            <button type="button" @click="profileEditing=false">取消</button>
            <button type="button" :disabled="profileSaving" @click="saveProfile">{{ profileSaving ? '保存中...' : '保存' }}</button>
          </div>
        </div>

        <!-- Tab 切换 -->
        <div class="profile-tabs">
          <button type="button" :class="{active:profileTab==='profile'}" @click="profileTab='profile'">功能</button>
          <button type="button" :class="{active:profileTab==='products'}" @click="profileTab='products'">推荐记录</button>
        </div>

        <!-- Tab: 功能 -->
        <div v-if="profileTab==='profile'" class="profile-menu">
          <button type="button" @click="profileOpen=false;openEvaluation()">
            <Star :size="19"/><span><b>服务评价</b><small>告诉我们本次体验如何</small></span><ChevronRight :size="18"/>
          </button>
          <button type="button" @click="profileInfo=profileInfo==='help'?null:'help'">
            <CircleHelp :size="19"/><span><b>使用帮助</b><small>了解 AI 导购可以做什么</small></span><ChevronDown :size="18"/>
          </button>
          <div v-if="profileInfo==='help'" class="profile-info">
            <p>描述商品品类、用途、预算和租期，我会基于真实商品数据进行推荐。商品价格与库存请以详情页为准。</p>
          </div>
          <button type="button" @click="profileInfo=profileInfo==='privacy'?null:'privacy'">
            <ShieldCheck :size="19"/><span><b>隐私与数据</b><small>了解会话和评价数据用途</small></span><ChevronDown :size="18"/>
          </button>
          <div v-if="profileInfo==='privacy'" class="profile-info">
            <p>会话用于连续对话和服务质量分析；评价用于改进推荐效果。请勿在对话中发送身份证、银行卡等敏感信息。</p>
          </div>
        </div>

        <!-- Tab: 推荐记录 -->
        <div v-if="profileTab==='products'" class="profile-products">
          <ProductHistory :products="productHistory" :loading="productHistoryLoading" @open="openProductAction" />
        </div>

        <div class="client-code">匿名访客标识 {{clientId.slice(0,8)}}</div>
      </aside>

      <!-- 商品操作选择：商品咨询 / 租金试算 -->
      <Transition name="product-action">
        <div v-if="productActionProduct" class="product-action-layer" @click.self="productActionProduct=null">
          <div class="product-action-sheet">
            <div class="product-action-header">
              <img v-if="productActionProduct.image_url" :src="productActionProduct.image_url" :alt="productActionProduct.title" />
              <span v-else class="product-action-placeholder"><Search :size="20" /></span>
              <div class="product-action-info">
                <strong>{{ productActionProduct.title }}</strong>
                <small v-if="productActionProduct.daily_price && productActionProduct.daily_price !== '0'">¥{{ productActionProduct.daily_price }}/天</small>
              </div>
            </div>
            <div class="product-action-buttons">
              <button type="button" @click="handleProductAction('consult')">
                <Search :size="20" />
                <span>商品咨询</span>
              </button>
              <button type="button" @click="handleProductAction('rent')">
                <Calculator :size="20" />
                <span>租金试算</span>
              </button>
            </div>
            <button type="button" class="product-action-cancel" @click="productActionProduct=null">取消</button>
          </div>
        </div>
      </Transition>
    </div>
    <Transition name="eval-fade">
      <div v-if="evaluationOpen" class="modal-layer" @click.self="closeEvaluation()">
        <section class="evaluation-modal">
          <header>
            <div><span>服务评价</span><h2>你对机汤 AI 的服务满意吗？</h2></div>
            <button class="icon-button" type="button" title="关闭" @click="closeEvaluation()"><X :size="21"/></button>
          </header>
          <div class="rating-options">
            <button type="button" :class="{active:evaluationRating==='satisfied'}" @click="evaluationRating='satisfied'"><ThumbsUp :size="25"/><span>满意</span></button>
            <button type="button" :class="{active:evaluationRating==='unsatisfied'}" @click="evaluationRating='unsatisfied'"><ThumbsDown :size="25"/><span>不满意</span></button>
          </div>
          <div v-if="evaluationRating" class="evaluation-extra">
            <p>哪些方面可以做得更好？</p>
            <div class="tag-options">
              <button v-for="tag in ['推荐不准确','回复太慢','商品信息不清楚','没有解决问题','交互体验不好']" :key="tag" type="button" :class="{active:evaluationTags.includes(tag)}" @click="toggleTag(tag)">{{tag}}</button>
            </div>
            <textarea v-model="evaluationComment" maxlength="1000" placeholder="欢迎补充更多意见（选填）"></textarea>
          </div>
          <button class="evaluation-submit" type="button" :disabled="!evaluationRating||feedbackSubmitting||evaluationDone" @click="submitServiceEvaluation">{{feedbackSubmitting?'正在提交...':'提交评价'}}</button>
          <Transition name="eval-success">
            <div v-if="evaluationDone" class="evaluation-success">
              <span class="success-check"><Check :size="30"/></span>
              <p>评价已提交</p>
              <small>感谢你的反馈</small>
            </div>
          </Transition>
        </section>
      </div>
    </Transition>
    <Transition name="product-action">
      <div v-if="customerServiceOpen" class="modal-layer" @click.self="customerServiceOpen = false">
        <section class="customer-service-modal">
          <header>
            <h2>联系客服</h2>
            <button class="icon-button" type="button" title="关闭" @click="customerServiceOpen = false"><X :size="21"/></button>
          </header>
          <div class="customer-service-body">
            <p>您好！我是机汤 AI 智能客服，7×24 小时在线，可以为您解答 <b>商品咨询</b>、<b>租金试算</b>、<b>优惠活动</b>、<b>订单问题</b> 等。</p>
            <p v-if="customerServiceUrl">如需人工服务，请<a :href="customerServiceUrl" target="_blank" rel="noopener">点击这里联系在线客服</a>。</p>
            <p v-else>如需人工服务，人工客服功能即将上线，敬请期待。</p>
            <p class="customer-service-hint">您也可以直接在对话框中描述您的问题，我来为您解答。</p>
          </div>
          <button class="customer-service-submit" type="button" @click="customerServiceOpen = false; submit('联系客服')">继续与 AI 对话</button>
        </section>
      </div>
    </Transition>
    <BusinessPanel
      v-if="businessPanel"
      :mode="businessPanel"
      :client-id="clientId"
      @close="businessPanel = null"
      @submit="submitFromBusinessPanel"
      @consult="consultFromBusinessPanel"
      @rent="rentFromBusinessPanel"
    />
    <Transition name="ranking">
      <ProductRankingPanel
        v-if="productRankingOpen"
        :client-id="clientId"
        @close="productRankingOpen = false"
        @open="openRankingProduct"
      />
    </Transition>
    <Transition name="webview">
      <WebviewPanel
        v-if="webviewUrl"
        :url="webviewUrl"
        :title="webviewTitle"
        @close="webviewUrl = ''"
      />
    </Transition>
  </main>
</template>
