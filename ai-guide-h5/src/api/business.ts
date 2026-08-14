export interface BusinessProduct {
  id: string
  itemNo: string
  title: string
  image: string
  dailyPrice: string
  tags: string[]
  rentCount: string
  condition: string
  memory: string
  color: string
}

export interface BusinessCategory {
  id: string
  name: string
  parentId: string
  level: number
  isLeaf: boolean
  imageUrl: string
  children: BusinessCategory[]
}

export interface BusinessOrder {
  id: string
  title: string
  image: string
  status: string
  specification: string
  rentalAmount: string
  createdAt: string
  itemNo: string
  canRelet: boolean
  canReturn: boolean
  canBuyout: boolean
  unpaidBillCount: number
  hasAfterSale: boolean
}

export function authorizationHeader(): string {
  const query = new URLSearchParams(window.location.search)
  const rawToken = query.get('access_token')
    ?? query.get('token')
    ?? localStorage.getItem('access_token')
    ?? localStorage.getItem('token')
    ?? ''
  if (!rawToken) return ''
  return /^Bearer\s/i.test(rawToken) ? rawToken : `Bearer ${rawToken}`
}

async function getJson(path: string, authenticated = false): Promise<unknown> {
  const headers: Record<string, string> = {}
  if (authenticated) {
    headers.Version = 'V1'
    const authorization = authorizationHeader()
    if (authorization) headers.Authorization = authorization
  }
  const response = await fetch(path, {
    credentials: 'include',
    headers,
  })
  const data = await response.json().catch(() => null) as Record<string, unknown> | null
  if (!response.ok) {
    throw new Error(response.status === 401 ? '请先登录后查看订单' : '业务数据加载失败')
  }
  if (!data) throw new Error('业务接口返回格式异常')
  const code = Number(data.code)
  if (Number.isFinite(code) && code !== 0 && code !== 200 && code !== 10000) {
    const message = text(data.message)
    throw new Error(authenticated && /登录|token|认证|授权/i.test(message) ? '登录状态已失效，请重新登录后查看订单' : (message || '业务数据加载失败'))
  }
  return data
}

function payloadOf(value: unknown): unknown {
  if (!value || typeof value !== 'object') return value
  const record = value as Record<string, unknown>
  return record.data ?? record.result ?? value
}

function listOf(value: unknown): Record<string, unknown>[] {
  const payload = payloadOf(value)
  if (Array.isArray(payload)) return payload as Record<string, unknown>[]
  if (!payload || typeof payload !== 'object') return []
  const record = payload as Record<string, unknown>
  for (const candidate of [record.data, record.list, record.items, record.goods_data, record.order_list]) {
    if (Array.isArray(candidate)) return candidate as Record<string, unknown>[]
  }
  if (record.data && typeof record.data === 'object') {
    const nested = record.data as Record<string, unknown>
    for (const candidate of [nested.data, nested.list, nested.items, nested.goods_data]) {
      if (Array.isArray(candidate)) return candidate as Record<string, unknown>[]
    }
  }
  return []
}

function text(value: unknown): string {
  return value == null ? '' : String(value)
}

function productOf(item: Record<string, unknown>): BusinessProduct {
  const price = (item.price_info ?? {}) as Record<string, unknown>
  const rawTags = item.goods_label ?? item.coupon_label ?? []
  const tags = Array.isArray(rawTags)
    ? rawTags.map((tag) => typeof tag === 'object' && tag ? text((tag as Record<string, unknown>).name ?? (tag as Record<string, unknown>).label) : text(tag)).filter(Boolean)
    : [text(rawTags)].filter(Boolean)
  return {
    id: text(item.id ?? item.item_id ?? item.item_no),
    itemNo: text(item.item_no ?? item.id ?? item.item_id),
    title: text(item.title ?? item.goods_name),
    image: text(item.main_pic ?? item.image ?? item.goods_img),
    dailyPrice: text(price.day_price ?? price.sale_price ?? price.origin_price ?? item.daily_price ?? '0'),
    tags: tags.slice(0, 4),
    rentCount: text(item.rent_count ?? item.rent_num ?? ''),
    condition: text(item.brand_new_state) === '0'
      ? `二手${text(item.brand_new_percent) ? ` · ${text(item.brand_new_percent)}成新` : ''}`
      : text(item.brand_new_state) === '1' ? '全新' : '',
    memory: text(item.memory),
    color: text(item.color),
  }
}

export type CompareProductSource = 'recommend' | 'search' | 'similar' | 'history' | 'category'

export async function fetchCompareProducts(params: {
  source?: CompareProductSource
  keyword?: string
  categoryId?: string
  page?: number
  limit?: number
} = {}): Promise<BusinessProduct[]> {
  const query = new URLSearchParams({
    source: params.source ?? 'recommend',
    page: String(params.page ?? 1),
    limit: String(params.limit ?? 12),
  })
  if (params.keyword) query.set('keyword', params.keyword)
  if (params.categoryId) query.set('category_id', params.categoryId)
  const data = await getJson(`/ai/v1/business/compare-products?${query.toString()}`)
  return listOf(data).map(productOf).filter((item) => item.id && item.title)
}

export async function fetchCouponProducts(
  couponId: string | number,
  page = 1,
  limit = 20,
): Promise<BusinessProduct[]> {
  const query = new URLSearchParams({
    coupon_id: String(couponId),
    page: String(page),
    limit: String(limit),
  })
  const data = await getJson(`/ai/v1/business/coupons/products?${query.toString()}`, true)
  return listOf(data).map(productOf).filter((item) => item.id && item.title)
}

export async function fetchRecommendProducts(
  categoryId: string | number,
  page = 1,
  limit = 12,
): Promise<BusinessProduct[]> {
  const query = new URLSearchParams({
    category_id: String(categoryId),
    page: String(page),
    limit: String(limit),
  })
  const data = await getJson(`/ai/v1/business/recommend-products?${query.toString()}`)
  return listOf(data).map(productOf).filter((item) => item.id && item.title)
}

function categoryListOf(value: unknown): Record<string, unknown>[] {
  const payload = payloadOf(value)
  if (Array.isArray(payload)) return payload as Record<string, unknown>[]
  if (!payload || typeof payload !== 'object') return []
  const record = payload as Record<string, unknown>
  if (Array.isArray(record.children)) return record.children as Record<string, unknown>[]
  return listOf(value)
}

export async function fetchCategories(parentId = '0'): Promise<BusinessCategory[]> {
  const data = await getJson(`/ai/v1/business/categories?parent_id=${encodeURIComponent(parentId)}`)
  const categoryOf = (item: Record<string, unknown>): BusinessCategory => ({
    id: text(item.id ?? item.category_id),
    name: text(item.name ?? item.title ?? item.category_name),
    parentId: text(item.parent_id ?? parentId),
    level: Number(item.level ?? 0),
    isLeaf: text(item.is_leaf) === '1',
    imageUrl: text(item.image_url),
    children: Array.isArray(item.children)
      ? (item.children as Record<string, unknown>[]).map(categoryOf).filter((child) => child.id && child.name)
      : [],
  })
  return categoryListOf(data).map(categoryOf).filter((item) => item.id && item.name)
}

function flag(value: unknown): boolean {
  return value === true || value === 1 || value === '1'
}

export async function fetchOrders(params: { page?: number; limit?: number; orderState?: number } = {}): Promise<BusinessOrder[]> {
  const query = new URLSearchParams({
    page: String(params.page ?? 1),
    limit: String(params.limit ?? 20),
    order_state: String(params.orderState ?? 1),
  })
  const data = await getJson(`/ai/v1/business/orders?${query.toString()}`, true)
  return listOf(data).map((item) => ({
    id: text(item.order_id ?? item.id ?? item.order_no),
    title: text(item.goods_name ?? item.title ?? item.item_name ?? '租赁订单'),
    image: text(item.goods_image ?? item.goods_img ?? item.main_pic ?? item.image),
    status: text(item.substate_str ?? item.state_str ?? item.state_name ?? item.order_state_name ?? item.status_name ?? '处理中'),
    specification: text(item.specification ?? item.package_name ?? ''),
    rentalAmount: text(item.rental_amount ?? item.pay_amount ?? item.real_amount ?? item.rent_amount ?? ''),
    createdAt: text(item.created_at ?? item.create_time ?? ''),
    itemNo: text(item.item_no ?? ''),
    canRelet: flag(item.is_relet),
    canReturn: flag(item.is_return),
    canBuyout: flag(item.is_buyout),
    unpaidBillCount: Number(item.bill_no_pay_count ?? 0) || 0,
    hasAfterSale: flag(item.aftersale_order),
  })).filter((item) => item.id)
}
