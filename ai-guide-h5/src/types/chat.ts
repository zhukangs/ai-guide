import type { BusinessProduct } from '../api/business'

export interface Product {
  item_id: string | number
  title: string
  image_url: string
  daily_price: string
  currency?: string
  rent_period_text?: string
  tags?: string[]
  detail_url?: string
  reason?: string
}

/** 两款待对比商品，由前端选择面板携带，挂到 assistant 消息上由 ComparisonView 渲染。 */
export interface ComparePair {
  a: BusinessProduct
  b: BusinessProduct
}

export interface CompareAnalysisDimension {
  label: string
  a: string
  b: string
  winner: 'a' | 'b' | 'tie'
}

/** 模型完成回答后返回的结构化对比增强数据；基础字段仍来自商品接口。 */
export interface CompareAnalysis {
  winner: 'a' | 'b' | 'tie'
  verdict: string
  aBestFor: string
  bBestFor: string
  aHighlights: string[]
  bHighlights: string[]
  dimensions: CompareAnalysisDimension[]
}

export interface ChatMessage {
  id: string
  role: 'user' | 'assistant'
  content: string
  contentFormat?: 'markdown' | 'plain_text'
  products?: Product[]
  suggestions?: string[]
  streamStage?: ChatStage
  /** 本轮请求已等待秒数，用于在正文输出前提供真实的时间反馈。 */
  elapsedSeconds?: number
  usedProductSearch?: boolean
  progressCollapsed?: boolean
  /** AI 思考过程（深度思考开启时流式回填，仅当轮展示，不持久化）。 */
  reasoning?: string
  /** 思考过程卡片是否收起；回答开始时自动收起。 */
  reasoningCollapsed?: boolean
  /** 思考过程是否已结束（正文开始输出即标记为 true）。 */
  reasoningDone?: boolean
  feedback?: 'like' | 'dislike'
  feedbackToast?: string
  /** 商品对比：存在时由 ComparisonView 渲染左右双卡，AI 仅输出叙述。 */
  compare?: ComparePair
  /** 流式回答完成后解析得到的 AI 对比增强数据。 */
  compareAnalysis?: CompareAnalysis
  /** 商品推荐入口的需求补充卡片。 */
  recommendationGuide?: boolean
  coupons?: Coupon[]
}

export interface Coupon {
  coupon_id: string | number
  activity_id?: string | number
  name: string
  source: 'available' | 'owned'
  coupon_type?: string
  threshold?: string | number | null
  discount_amount?: string | number | null
  discount_percent?: string | number | null
  special_price?: string | number | null
  bill_scope?: string
  explain?: string
  valid_from?: string
  valid_to?: string
  valid_days?: string | number | null
}

/** 选中并悬浮在输入框的商品，咨询等场景由前端携带、后端注入【咨询商品】上下文 */
export interface AttachedProduct extends Product {
  /** 后端 ProductEnricher 重建的完整商品上下文；前端不再构建，仅作兼容 */
  context?: string
  condition?: string
  memory?: string
  color?: string
  rent_count?: string
  item_no?: string
}

export interface ChatRequest {
  message: string
  session_id?: string
  client_id?: string
  /** 商品咨询等场景：选中的商品列表（支持一次多个） */
  attached_product?: AttachedProduct[]
  /** 专用提示词名（如「商品咨询」），命中已上架提示词则覆盖本轮系统提示词 */
  prompt_name?: string
  /** 业务交互类型；后端据此注入隐藏上下文并持久化卡片元数据。 */
  interaction_type?: 'consult' | 'compare' | 'recommendation'
}

export interface HistorySession {
  session_id: string
  title: string
  updated_at: number
}

export interface SessionDetail extends HistorySession {
  messages: Array<{
    id: string
    role: 'user' | 'assistant'
    content: string
    content_format: 'markdown' | 'plain_text'
    products?: Product[]
    compare?: ComparePair
    compare_analysis?: CompareAnalysis
    recommendation_guide?: boolean
    suggestions?: string[]
    coupons?: Coupon[]
  }>
}

interface RawToolProduct {
  item_id?: string | number
  title?: string
  main_pic?: string
  image_url?: string
  daily_price?: string | number
  rent_plans?: string[]
  detail_url?: string
}

export interface ChatResponse {
  request_id?: string
  session_id: string
  reply?: string
  content_format?: 'markdown' | 'plain_text'
  message?: { id: string; role: 'assistant'; content: string }
  products?: Product[]
  suggestions?: string[]
  coupons?: Coupon[]
  compare_analysis?: CompareAnalysis
  tool_calls?: Array<{ result?: { data?: RawToolProduct[] } }>
  turns?: number
  error?: boolean | { code?: string; message?: string } | null
}

export type ChatStage = 'analyzing' | 'searching' | 'composing' | 'completed'

export interface ChatStreamHandlers {
  onSession?: (sessionId: string) => void
  onStage?: (stage: ChatStage) => void
  onProducts?: (products: Product[]) => void
  onDelta?: (content: string) => void
  onThinking?: (content: string) => void
  /** 思考过程流式结束（模型从 thinking 切到正文/工具调用时触发）。 */
  onThinkingDone?: () => void
  onResult?: (response: ChatResponse) => void
}
