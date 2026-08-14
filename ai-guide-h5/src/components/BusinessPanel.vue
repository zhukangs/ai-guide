<script setup lang="ts">
import { Check, LoaderCircle, Search, X } from '@lucide/vue'
import { computed, onMounted, ref } from 'vue'
import {
  fetchCategories,
  fetchCompareProducts,
  fetchOrders,
  fetchRecommendProducts,
  type CompareProductSource,
  type BusinessCategory,
  type BusinessOrder,
  type BusinessProduct,
} from '../api/business'
import { getProductHistory } from '../api/profile'
import type { Product } from '../types/chat'
import type { ComparePair } from '../types/chat'

const props = defineProps<{ mode: 'compare' | 'select' | 'orders' | 'consult' | 'rent'; clientId?: string }>()
const emit = defineEmits<{ close: []; submit: [message: string, payload?: { compare?: ComparePair }]; consult: [products: BusinessProduct[]]; rent: [product: BusinessProduct] }>()

// 租金试算的固定推荐位：4 个分类来源，每个带一个营销标签
const rentSources: Array<{ key: string; name: string; categoryId: number; tag: string }> = [
  { key: 'hot', name: '爆款机型', categoryId: 116, tag: '口碑推荐' },
  { key: 'secondhand', name: '二手严选', categoryId: 117, tag: '限时特惠' },
  { key: 'home', name: '宅家娱乐', categoryId: 118, tag: '限时五折' },
  { key: 'travel', name: '出游神器', categoryId: 119, tag: '短租推荐' },
]
const activeRentSource = ref('history')

const loading = ref(true)
const error = ref('')
const products = ref<BusinessProduct[]>([])
const rootCategories = ref<BusinessCategory[]>([])
const secondCategories = ref<BusinessCategory[]>([])
const thirdCategoriesByParent = ref<Record<string, BusinessCategory[]>>({})
const selectedRoot = ref<BusinessCategory | null>(null)
const selectedSecond = ref<BusinessCategory | null>(null)
const categoryLoadingLevel = ref<0 | 1 | 2 | 3>(0)
const categoryError = ref('')
const categoryCache = new Map<string, BusinessCategory[]>()
let categoryRequestId = 0
const orders = ref<BusinessOrder[]>([])
const selectedOrder = ref<BusinessOrder | null>(null)
const orderKeyword = ref('')
const orderFilter = ref<'all' | 'active' | 'finished'>('all')
const orderFilters: Array<{ key: 'all' | 'active' | 'finished'; label: string }> = [
  { key: 'all', label: '全部' },
  { key: 'active', label: '进行中' },
  { key: 'finished', label: '已结束' },
]
const finishedStatusPattern = /已取消|已完结|已完成|审核拒绝|已买断/
const filteredOrders = computed(() => {
  const keyword = orderKeyword.value.trim().toLowerCase()
  return orders.value.filter((order) => {
    const matchesKeyword = !keyword || `${order.title} ${order.id}`.toLowerCase().includes(keyword)
    const finished = finishedStatusPattern.test(order.status)
    const matchesStatus = orderFilter.value === 'all' || (orderFilter.value === 'finished' ? finished : !finished)
    return matchesKeyword && matchesStatus
  })
})
const selectedCompareProducts = ref<BusinessProduct[]>([])
const selectedIds = computed(() => selectedCompareProducts.value.map((product) => product.id))
const selectedConsultProducts = ref<BusinessProduct[]>([])
const selectedConsultIds = computed(() => selectedConsultProducts.value.map((product) => product.id))
const selectedConsultCategoryPath = ref('')
const selectedRentProduct = ref<BusinessProduct | null>(null)
const categorySource = ref<'history' | 'category'>('history')

// 商品列表分页：记录当前查询参数，支持滚动到底部加载下一页
const PAGE_SIZE = 10
const productPage = ref(1)
const productHasMore = ref(true)
const loadingMore = ref(false)
// 当前查询描述：compare 走 fetchCompareProducts，rent 走 fetchRecommendProducts
const currentProductQuery = ref<
  | { kind: 'compare'; source: CompareProductSource; keyword?: string; categoryId?: string }
  | { kind: 'rent'; categoryId: number }
  | null
>(null)
type ComparePanelSource = CompareProductSource | 'recommendation-history'
const compareSource = ref<ComparePanelSource>('recommendation-history')
const compareLoading = ref(false)
const compareError = ref('')
const compareKeyword = ref('')

const title = computed(() => props.mode === 'compare' ? '请选择要对比的商品' : props.mode === 'select' ? '选择想租的商品分类' : props.mode === 'consult' ? '选择想咨询的商品' : props.mode === 'rent' ? '选择要试算租金的商品' : '请选择想要咨询的订单')

onMounted(async () => {
  try {
    if (['compare', 'consult', 'rent', 'select'].includes(props.mode)) {
      await loadHistoryProducts()
    }
    if (props.mode === 'consult' || props.mode === 'select') {
      rootCategories.value = await loadCategories('0')
    }
    else if (props.mode === 'orders') orders.value = await fetchOrders()
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : '数据加载失败'
  } finally {
    loading.value = false
  }
})

async function loadCategories(parentId: string): Promise<BusinessCategory[]> {
  const cached = categoryCache.get(parentId)
  if (cached) return cached
  const items = await fetchCategories(parentId)
  categoryCache.set(parentId, items)
  return items
}

async function chooseRoot(category: BusinessCategory) {
  if (category.isLeaf) {
    submitCategory(category)
    return
  }
  selectedRoot.value = category
  selectedSecond.value = null
  secondCategories.value = []
  thirdCategoriesByParent.value = {}
  categoryError.value = ''
  const requestId = ++categoryRequestId
  categoryLoadingLevel.value = 2
  try {
    const items = await loadCategories(category.id)
    if (requestId !== categoryRequestId) return
    secondCategories.value = items
    if (!items.length) submitCategory(category)
    const childEntries = await Promise.all(items.filter((item) => !item.isLeaf).map(async (item) => {
      const children = item.children.length ? item.children : await loadCategories(item.id)
      return [item.id, children] as const
    }))
    if (requestId !== categoryRequestId) return
    thirdCategoriesByParent.value = Object.fromEntries(childEntries)
  } catch (cause) {
    if (requestId === categoryRequestId) categoryError.value = cause instanceof Error ? cause.message : '分类加载失败'
  } finally {
    if (requestId === categoryRequestId) categoryLoadingLevel.value = 0
  }
}

function submitChild(category: BusinessCategory, parent: BusinessCategory) {
  selectedSecond.value = parent
  submitCategory(category)
}

async function submitCategory(category: BusinessCategory) {
  const parents = [selectedRoot.value, selectedSecond.value]
    .filter((item): item is BusinessCategory => Boolean(item) && item?.id !== category.id)
    .map((item) => item.name)
  const context = parents.length ? `（${parents.join(' > ')}）` : ''
  if (props.mode === 'consult') {
    selectedConsultCategoryPath.value = [...parents, category.name].join(' > ')
    await loadCompareProducts({ source: 'category', categoryId: category.id })
    return
  }
  emit('submit', `我想租${category.name}${context}，请帮我推荐`)
}

function resetConsultCategory() {
  selectedConsultCategoryPath.value = ''
  products.value = []
  compareError.value = ''
  selectedSecond.value = null
  currentProductQuery.value = null
  productHasMore.value = false
}

async function showCompareSource(source: ComparePanelSource) {
  if (source === 'recommendation-history') {
    compareSource.value = source
    await loadHistoryProducts()
    return
  }
  if (source === 'search') {
    compareSource.value = source
    return
  }
  if (source === 'similar') {
    const first = selectedCompareProducts.value[0]
    if (!first) return
    compareSource.value = source
    await loadCompareProducts({ source, keyword: first.title })
    return
  }
  compareSource.value = source
  await loadCompareProducts({ source })
}

async function showCategorySource(source: 'history' | 'category') {
  categorySource.value = source
  products.value = []
  compareError.value = ''
  if (source === 'history') {
    await loadHistoryProducts()
    return
  }
  if (rootCategories.value[0] && !selectedRoot.value) {
    void chooseRoot(rootCategories.value[0])
  }
}

const recommendationHistoryActive = computed(() => {
  if (props.mode === 'compare') return compareSource.value === 'recommendation-history'
  if (props.mode === 'rent') return activeRentSource.value === 'history'
  return (props.mode === 'consult' || props.mode === 'select') && categorySource.value === 'history'
})

// 历史记录来源：把 Product（商品记录）转成 BusinessProduct 供对比选择复用
function productToBusinessProduct(item: Product): BusinessProduct {
  return {
    id: String(item.item_id),
    itemNo: '',
    title: item.title,
    image: item.image_url,
    dailyPrice: item.daily_price ?? '0',
    tags: [...new Set((item.tags ?? []).filter((tag) => typeof tag === 'string' && tag.trim() && tag.length <= 24))].slice(0, 4),
    rentCount: '',
    condition: '',
    memory: '',
    color: '',
  }
}

async function loadHistoryProducts() {
  compareLoading.value = true
  compareError.value = ''
  currentProductQuery.value = null
  productHasMore.value = false
  try {
    const history = await getProductHistory(props.clientId ?? '')
    products.value = history.map(productToBusinessProduct)
  } catch (cause) {
    compareError.value = cause instanceof Error ? cause.message : '历史记录加载失败'
    products.value = []
  } finally {
    compareLoading.value = false
  }
}

function chooseHistoryProduct(product: BusinessProduct) {
  if (props.mode === 'compare') toggleProduct(product)
  else if (props.mode === 'consult') toggleConsultProduct(product)
  else if (props.mode === 'rent') toggleRentProduct(product)
  else emit('submit', `我对${product.title}感兴趣，请基于这款商品给我推荐建议`)
}

async function loadCompareProducts(params: {
  source: CompareProductSource
  keyword?: string
  categoryId?: string
}) {
  compareLoading.value = true
  compareError.value = ''
  productPage.value = 1
  productHasMore.value = true
  currentProductQuery.value = { kind: 'compare', ...params }
  try {
    products.value = await fetchCompareProducts({ ...params, page: 1, limit: PAGE_SIZE })
    productHasMore.value = products.value.length >= PAGE_SIZE
  } catch (cause) {
    compareError.value = cause instanceof Error ? cause.message : '商品加载失败'
    products.value = []
    productHasMore.value = false
  } finally {
    compareLoading.value = false
  }
}

async function loadRentProducts(sourceKey: string) {
  const source = rentSources.find((item) => item.key === sourceKey)
  if (!source) return
  activeRentSource.value = sourceKey
  selectedRentProduct.value = null
  compareLoading.value = true
  compareError.value = ''
  productPage.value = 1
  productHasMore.value = true
  currentProductQuery.value = { kind: 'rent', categoryId: source.categoryId }
  try {
    products.value = await fetchRecommendProducts(source.categoryId, 1, PAGE_SIZE)
    productHasMore.value = products.value.length >= PAGE_SIZE
  } catch (cause) {
    compareError.value = cause instanceof Error ? cause.message : '商品加载失败'
    products.value = []
    productHasMore.value = false
  } finally {
    compareLoading.value = false
  }
}

async function showRentSource(sourceKey: string) {
  if (sourceKey === 'history') {
    activeRentSource.value = sourceKey
    selectedRentProduct.value = null
    await loadHistoryProducts()
    return
  }
  await loadRentProducts(sourceKey)
}

// 滚动到底部加载下一页
async function loadMoreProducts() {
  if (loadingMore.value || compareLoading.value || !productHasMore.value) return
  const query = currentProductQuery.value
  if (!query) return
  loadingMore.value = true
  const nextPage = productPage.value + 1
  try {
    let next: BusinessProduct[] = []
    if (query.kind === 'compare') {
      next = await fetchCompareProducts({ source: query.source, keyword: query.keyword, categoryId: query.categoryId, page: nextPage, limit: PAGE_SIZE })
    } else {
      next = await fetchRecommendProducts(query.categoryId, nextPage, PAGE_SIZE)
    }
    if (next.length) {
      // 去重：避免跨页重复
      const seen = new Set(products.value.map((item) => item.id))
      products.value = [...products.value, ...next.filter((item) => !seen.has(item.id))]
      productPage.value = nextPage
      productHasMore.value = next.length >= PAGE_SIZE
    } else {
      productHasMore.value = false
    }
  } catch {
    // 加载更多失败不打断已有列表
    productHasMore.value = false
  } finally {
    loadingMore.value = false
  }
}

function onProductListScroll(event: Event) {
  const el = event.target as HTMLElement
  if (el.scrollHeight - el.scrollTop - el.clientHeight < 60) {
    void loadMoreProducts()
  }
}

async function searchCompareProducts() {
  const keyword = compareKeyword.value.trim()
  if (!keyword) return
  await loadCompareProducts({ source: 'search', keyword })
}

function toggleProduct(product: BusinessProduct) {
  if (selectedIds.value.includes(product.id)) {
    selectedCompareProducts.value = selectedCompareProducts.value.filter((selected) => selected.id !== product.id)
  } else if (selectedCompareProducts.value.length < 2) {
    selectedCompareProducts.value.push(product)
  }
}

function removeCompareProduct(id: string) {
  selectedCompareProducts.value = selectedCompareProducts.value.filter((product) => product.id !== id)
}

function compareSelected() {
  const selected = selectedCompareProducts.value
  if (selected.length !== 2) return
  const [a, b] = selected
  // 气泡只显示「请对比以下两款商品」+ 两张卡片；两款商品明细由 App.vue 拼进发往后端的消息，供 AI 取用
  emit('submit', '请对比以下两款商品', { compare: { a, b } })
}

function toggleConsultProduct(product: BusinessProduct) {
  if (selectedConsultIds.value.includes(product.id)) {
    selectedConsultProducts.value = selectedConsultProducts.value.filter((selected) => selected.id !== product.id)
  } else if (selectedConsultProducts.value.length < 6) {
    selectedConsultProducts.value.push(product)
  }
}

function removeConsultProduct(id: string) {
  selectedConsultProducts.value = selectedConsultProducts.value.filter((product) => product.id !== id)
}

function consultSelected() {
  if (!selectedConsultProducts.value.length) return
  emit('consult', [...selectedConsultProducts.value])
  selectedConsultProducts.value = []
}

function toggleRentProduct(product: BusinessProduct) {
  selectedRentProduct.value = selectedRentProduct.value?.id === product.id ? null : product
}

function rentSelected() {
  if (!selectedRentProduct.value) return
  emit('rent', selectedRentProduct.value)
  selectedRentProduct.value = null
}

function consultOrder(topic: string) {
  const order = selectedOrder.value
  if (!order) return
  const capabilities = [
    order.canRelet ? '可续租' : '',
    order.canReturn ? '可归还' : '',
    order.canBuyout ? '可买断' : '',
    order.hasAfterSale ? '有售后工单' : '',
  ].filter(Boolean)
  const details = [
    `订单号：${order.id}`,
    `商品：${order.title}`,
    order.status ? `当前状态：${order.status}` : '',
    order.specification ? `规格/租期：${order.specification}` : '',
    order.rentalAmount ? `总租金：${order.rentalAmount}元` : '',
    order.unpaidBillCount ? `未支付账单：${order.unpaidBillCount}期` : '',
    order.itemNo ? `商品编号：${order.itemNo}` : '',
    order.createdAt ? `下单时间：${order.createdAt}` : '',
    capabilities.length ? `支持的操作：${capabilities.join('、')}` : '',
  ].filter(Boolean).join('；')
  emit('submit', `我想咨询"${topic}"。${details}。请基于以上订单信息回答；缺少的信息请明确说明，不要猜测。`)
}

function orderStatusClass(status: string): string {
  if (/已取消|审核拒绝/.test(status)) return 'status-error'
  if (/已完结|已完成|已买断/.test(status)) return 'status-finished'
  if (/售后|维修/.test(status)) return 'status-warning'
  return 'status-active'
}

function analyzeSelectedOrder() {
  const order = selectedOrder.value
  if (!order) return
  const capabilities = [
    order.canRelet ? '可续租' : '',
    order.canReturn ? '可归还' : '',
    order.canBuyout ? '可买断' : '',
    order.hasAfterSale ? '有售后工单' : '',
  ].filter(Boolean)
  const details = [
    `订单号：${order.id}`,
    `商品：${order.title}`,
    order.status ? `当前状态：${order.status}` : '',
    order.specification ? `规格/租期：${order.specification}` : '',
    order.rentalAmount ? `总租金：${order.rentalAmount}元` : '',
    order.unpaidBillCount ? `未支付账单：${order.unpaidBillCount}期` : '',
    order.itemNo ? `商品编号：${order.itemNo}` : '',
    order.createdAt ? `下单时间：${order.createdAt}` : '',
    capabilities.length ? `支持的操作：${capabilities.join('、')}` : '',
  ].filter(Boolean).join('；')
  emit('submit', `帮我综合分析这笔订单。${details}。请分析：当前状态是否正常？有没有需要尽快处理的（如未支付账单、即将到期）？有什么注意事项或建议？`)
}

function goToLogin() {
  window.location.href = window.location.origin + window.location.pathname
}
</script>

<template>
  <div class="business-layer" @click.self="emit('close')">
    <section class="business-panel" :class="`mode-${mode}`" :aria-label="title">
      <header class="business-header">
        <h2>{{ title }}</h2>
        <button type="button" aria-label="关闭" title="关闭" @click="emit('close')"><X :size="24" /></button>
      </header>

      <div v-if="loading" class="business-state"><LoaderCircle :size="24" />正在加载...</div>
      <div v-else-if="error" class="business-state error">
        <p>{{ error }}</p>
        <button v-if="/登录/.test(error)" type="button" class="business-state-cta" @click="goToLogin">去登录</button>
      </div>

      <div v-if="!loading && !error && mode === 'compare'" class="compare-source-tabs" role="tablist" aria-label="商品来源">
        <button type="button" :class="{ active: compareSource === 'recommendation-history' }" @click="showCompareSource('recommendation-history')">推荐记录</button>
        <button type="button" :class="{ active: compareSource === 'recommend' }" @click="showCompareSource('recommend')">推荐</button>
        <button type="button" :class="{ active: compareSource === 'search' }" @click="showCompareSource('search')">搜索</button>
        <button type="button" :disabled="!selectedCompareProducts.length" :class="{ active: compareSource === 'similar' }" @click="showCompareSource('similar')">找同款</button>
      </div>

      <div v-else-if="!loading && !error && mode === 'rent'" class="rent-source-tabs" role="tablist" aria-label="商品来源">
        <button type="button" :class="{ active: activeRentSource === 'history' }" @click="showRentSource('history')"><strong>推荐记录</strong><small>最近推荐</small></button>
        <button v-for="source in rentSources" :key="source.key" type="button" :class="{ active: activeRentSource === source.key }" @click="showRentSource(source.key)">
          <strong>{{ source.name }}</strong><small>{{ source.tag }}</small>
        </button>
      </div>

      <div v-else-if="!loading && !error && (mode === 'consult' || mode === 'select')" class="category-source-tabs" role="tablist" aria-label="商品来源">
        <button type="button" :class="{ active: categorySource === 'history' }" @click="showCategorySource('history')">推荐记录</button>
        <button type="button" :class="{ active: categorySource === 'category' }" @click="showCategorySource('category')">商品分类</button>
      </div>

      <div v-if="!loading && !error && recommendationHistoryActive" class="history-workspace">
        <p class="compare-source-tip">优先展示 AI 曾为你推荐或聊到的商品</p>
        <div v-if="compareLoading" class="business-state compare-state"><LoaderCircle :size="22" />推荐记录加载中...</div>
        <div v-else-if="compareError" class="business-state error compare-state">{{ compareError }}</div>
        <div v-else class="business-list compare-list">
          <button v-for="product in products" :key="product.id" class="business-product" type="button" @click="chooseHistoryProduct(product)">
            <img v-if="product.image" :src="product.image" :alt="product.title" />
            <span v-else class="business-image-empty"></span>
            <span class="business-product-main">
              <strong>{{ product.title }}</strong>
              <span class="business-tags"><i v-for="tag in product.tags" :key="tag">{{ tag }}</i></span>
              <span v-if="product.dailyPrice !== '0'" class="business-price">¥{{ product.dailyPrice }}<small>/天</small></span>
            </span>
            <span v-if="mode !== 'select'" class="business-check" :class="{ selected: mode === 'compare' ? selectedIds.includes(product.id) : mode === 'consult' ? selectedConsultIds.includes(product.id) : selectedRentProduct?.id === product.id }">
              <Check v-if="mode === 'compare' ? selectedIds.includes(product.id) : mode === 'consult' ? selectedConsultIds.includes(product.id) : selectedRentProduct?.id === product.id" :size="18" />
            </span>
          </button>
          <p v-if="!products.length" class="business-empty">暂无推荐记录，先和 AI 聊聊想租的商品吧</p>
        </div>
      </div>

      <div v-else-if="!loading && !error && categorySource === 'category' && (mode === 'select' || (mode === 'consult' && !selectedConsultCategoryPath))" class="category-cascade">
        <p class="category-hint">{{ mode === 'consult' ? '先选择具体分类，再挑选需要咨询的商品' : '选择具体分类，为你匹配更合适的租赁商品' }}</p>
        <div class="category-browser">
          <nav class="category-nav" aria-label="一级分类">
            <button
              v-for="category in rootCategories"
              :key="category.id"
              type="button"
              :class="{ active: selectedRoot?.id === category.id }"
              @click="chooseRoot(category)"
            >
              {{ category.name }}
            </button>
          </nav>

          <section class="category-content" aria-label="具体分类">
            <header v-if="selectedRoot" class="category-content-header">
              <strong>{{ selectedRoot.name }}</strong>
              <span>请选择具体分类</span>
            </header>
            <div v-if="categoryLoadingLevel === 2" class="category-loading">
              <LoaderCircle :size="20" />分类加载中
            </div>
            <div v-else-if="selectedRoot" class="category-groups">
              <article v-for="category in secondCategories" :key="category.id" class="category-group">
                <h3>{{ category.name }}</h3>
                <div v-if="category.isLeaf" class="category-card-grid">
                  <button type="button" @click="submitCategory(category)">
                    <span class="category-image-placeholder">{{ category.name.slice(0, 1) }}</span>
                    <span>{{ category.name }}</span>
                  </button>
                </div>
                <div v-else class="category-card-grid">
                  <button
                    v-for="child in thirdCategoriesByParent[category.id] ?? []"
                    :key="child.id"
                    type="button"
                    @click="submitChild(child, category)"
                  >
                    <img v-if="child.imageUrl" :src="child.imageUrl" alt="" />
                    <span v-else class="category-image-placeholder">{{ child.name.slice(0, 1) }}</span>
                    <span>{{ child.name }}</span>
                  </button>
                  <p v-if="!(thirdCategoriesByParent[category.id] ?? []).length" class="category-group-empty">
                    暂无分类
                  </p>
                </div>
              </article>
              <p v-if="!secondCategories.length" class="category-placeholder">该分类下暂无更多分类</p>
            </div>
            <p v-else class="category-placeholder">请选择左侧分类</p>
          </section>
        </div>
        <p v-if="categoryError" class="category-error">{{ categoryError }}</p>
        <p v-if="!rootCategories.length" class="business-empty">暂无可选分类</p>
      </div>

      <div v-else-if="!loading && !error && mode === 'compare'" class="compare-workspace">
        <form v-if="compareSource === 'search'" class="compare-search" @submit.prevent="searchCompareProducts">
          <label><Search :size="17" /><input v-model="compareKeyword" type="search" placeholder="输入品牌或商品名，如小米15" /></label>
          <button type="submit" :disabled="!compareKeyword.trim()">搜索</button>
        </form>

        <p v-else-if="compareSource === 'recommend'" class="compare-source-tip">从当前推荐商品中选择两款进行对比</p>
        <p v-else class="compare-source-tip">根据第一款商品查找同系列、不同规格或成色</p>

        <div v-if="compareLoading" class="business-state compare-state"><LoaderCircle :size="22" />商品加载中...</div>
        <div v-else-if="compareError" class="business-state error compare-state">{{ compareError }}</div>
        <div v-else class="business-list compare-list" @scroll="onProductListScroll">
          <button v-for="product in products" :key="product.id" class="business-product" type="button" @click="toggleProduct(product)">
            <img v-if="product.image" :src="product.image" :alt="product.title" />
            <span v-else class="business-image-empty"></span>
            <span class="business-product-main">
              <strong>{{ product.title }}</strong>
              <span class="business-tags">
                <i v-if="product.condition">{{ product.condition }}</i>
                <i v-if="product.memory">{{ product.memory }}</i>
                <i v-if="product.color">{{ product.color }}</i>
                <i v-for="tag in product.tags" :key="tag">{{ tag }}</i>
              </span>
              <span v-if="product.dailyPrice !== '0'" class="business-price">¥{{ product.dailyPrice }}<small>/天</small><em v-if="product.rentCount">{{ product.rentCount }}人租过</em></span>
              <span v-else class="business-price-pending">选择后由 AI 补充租金对比</span>
            </span>
            <span class="business-check" :class="{ selected: selectedIds.includes(product.id) }"><Check v-if="selectedIds.includes(product.id)" :size="18" /></span>
          </button>
          <p v-if="!products.length" class="business-empty">当前来源暂无可对比商品，请尝试搜索其他关键词</p>
          <p v-else-if="loadingMore" class="load-more-tip">加载中...</p>
          <p v-else-if="!productHasMore" class="load-more-tip">没有更多了</p>
        </div>
      </div>

      <div v-else-if="!loading && !error && categorySource === 'category' && mode === 'consult'" class="consult-workspace">
        <div class="consult-category-heading">
          <span><small>当前分类</small><strong>{{ selectedConsultCategoryPath }}</strong></span>
          <button type="button" @click="resetConsultCategory">重选分类</button>
        </div>
        <p class="compare-source-tip">可选择多个商品一起咨询，最多 6 款</p>

        <div v-if="compareLoading" class="business-state compare-state"><LoaderCircle :size="22" />商品加载中...</div>
        <div v-else-if="compareError" class="business-state error compare-state">{{ compareError }}</div>
        <div v-else class="business-list compare-list" @scroll="onProductListScroll">
          <button v-for="product in products" :key="product.id" class="business-product" type="button" @click="toggleConsultProduct(product)">
            <img v-if="product.image" :src="product.image" :alt="product.title" />
            <span v-else class="business-image-empty"></span>
            <span class="business-product-main">
              <strong>{{ product.title }}</strong>
              <span class="business-tags">
                <i v-if="product.condition">{{ product.condition }}</i>
                <i v-if="product.memory">{{ product.memory }}</i>
                <i v-if="product.color">{{ product.color }}</i>
                <i v-for="tag in product.tags" :key="tag">{{ tag }}</i>
              </span>
              <span v-if="product.dailyPrice !== '0'" class="business-price">¥{{ product.dailyPrice }}<small>/天</small><em v-if="product.rentCount">{{ product.rentCount }}人租过</em></span>
              <span v-else class="business-price-pending">选择后由 AI 补充租金</span>
            </span>
            <span class="business-check" :class="{ selected: selectedConsultIds.includes(product.id) }"><Check v-if="selectedConsultIds.includes(product.id)" :size="18" /></span>
          </button>
          <p v-if="!products.length" class="business-empty">该分类下暂无可咨询商品，请重新选择其他分类</p>
          <p v-else-if="loadingMore" class="load-more-tip">加载中...</p>
          <p v-else-if="!productHasMore" class="load-more-tip">没有更多了</p>
        </div>
      </div>

      <div v-else-if="!loading && !error && mode === 'rent'" class="rent-workspace">
        <p class="compare-source-tip">选择一款商品，由 AI 帮你试算不同租期的总租金</p>

        <div v-if="compareLoading" class="business-state compare-state"><LoaderCircle :size="22" />商品加载中...</div>
        <div v-else-if="compareError" class="business-state error compare-state">{{ compareError }}</div>
        <div v-else class="business-list compare-list" @scroll="onProductListScroll">
          <button v-for="product in products" :key="product.id" class="business-product" type="button" @click="toggleRentProduct(product)">
            <img v-if="product.image" :src="product.image" :alt="product.title" />
            <span v-else class="business-image-empty"></span>
            <span class="business-product-main">
              <strong>{{ product.title }}</strong>
              <span class="business-tags">
                <i v-if="product.condition">{{ product.condition }}</i>
                <i v-if="product.memory">{{ product.memory }}</i>
                <i v-if="product.color">{{ product.color }}</i>
                <i v-for="tag in product.tags" :key="tag">{{ tag }}</i>
              </span>
              <span v-if="product.dailyPrice !== '0'" class="business-price">¥{{ product.dailyPrice }}<small>/天</small><em v-if="product.rentCount">{{ product.rentCount }}人租过</em></span>
              <span v-else class="business-price-pending">选择后由 AI 补充租金</span>
            </span>
            <span class="business-check" :class="{ selected: selectedRentProduct?.id === product.id }"><Check v-if="selectedRentProduct?.id === product.id" :size="18" /></span>
          </button>
          <p v-if="!products.length" class="business-empty">该来源下暂无可试算商品，请尝试其他来源</p>
          <p v-else-if="loadingMore" class="load-more-tip">加载中...</p>
          <p v-else-if="!productHasMore" class="load-more-tip">没有更多了</p>
        </div>
      </div>

      <div v-else-if="!loading && !error && mode === 'orders'" class="orders-workspace">
        <div class="order-toolbar">
          <label><Search :size="16" /><input v-model="orderKeyword" type="search" placeholder="搜索商品或订单号" /></label>
          <div class="order-filter" role="tablist" aria-label="订单状态">
            <button v-for="filter in orderFilters" :key="filter.key" type="button" :class="{ active: orderFilter === filter.key }" @click="orderFilter = filter.key">
              {{ filter.label }}
            </button>
          </div>
        </div>

        <div class="business-list order-list">
          <button v-for="order in filteredOrders" :key="order.id" class="business-order" :class="{ selected: selectedOrder?.id === order.id }" type="button" @click="selectedOrder = order">
            <img v-if="order.image" :src="order.image" :alt="order.title" />
            <span v-else class="business-image-empty"></span>
            <span class="order-main">
              <strong>{{ order.title }}</strong>
              <small>{{ order.specification || `订单号：${order.id}` }}</small>
              <span class="order-meta"><b v-if="order.rentalAmount">总租金 ¥{{ order.rentalAmount }}</b><i>尾号 {{ order.id.slice(-6) }}</i></span>
            </span>
            <span class="order-status" :class="orderStatusClass(order.status)">{{ order.status }}</span>
          </button>
          <div v-if="!filteredOrders.length" class="business-empty-rich">
            <p>{{ orders.length ? '没有符合条件的订单' : '暂无租赁订单' }}</p>
            <button v-if="!orders.length" type="button" class="business-empty-cta" @click="emit('close')">去逛逛商品</button>
          </div>
        </div>

        <footer v-if="selectedOrder" class="order-actions">
          <div class="order-actions-heading">
            <span>咨询「{{ selectedOrder.title }}」</span>
            <button type="button" aria-label="取消选择" @click="selectedOrder = null"><X :size="16" /></button>
          </div>
          <div class="order-action-grid">
            <button type="button" @click="consultOrder('查询订单进度')"><strong>订单进度</strong><small>审核、发货与收货</small></button>
            <button type="button" @click="consultOrder('租金与账单')"><strong>租金账单</strong><small>{{ selectedOrder.unpaidBillCount ? `有 ${selectedOrder.unpaidBillCount} 期未支付` : '费用与还款问题' }}</small></button>
            <button v-if="selectedOrder.canRelet" type="button" @click="consultOrder('如何续租')"><strong>申请续租</strong><small>了解续租条件和费用</small></button>
            <button v-if="selectedOrder.canReturn" type="button" @click="consultOrder('如何归还商品')"><strong>归还商品</strong><small>归还流程与物流</small></button>
            <button v-if="selectedOrder.canBuyout" type="button" @click="consultOrder('如何买断商品')"><strong>申请买断</strong><small>查看买断条件</small></button>
            <button type="button" @click="consultOrder('售后与订单异常')"><strong>{{ selectedOrder.hasAfterSale ? '查看售后' : '售后问题' }}</strong><small>异常、维修与客服</small></button>
            <button type="button" class="order-action-full" @click="analyzeSelectedOrder"><strong>综合分析</strong><small>智能分析订单状况</small></button>
          </div>
        </footer>
      </div>

      <footer v-if="!loading && !error && mode === 'compare'" class="compare-footer">
        <div class="compare-slots">
          <div v-for="slot in 2" :key="slot" class="compare-slot" :class="{ filled: selectedCompareProducts[slot - 1] }">
            <template v-if="selectedCompareProducts[slot - 1]">
              <img :src="selectedCompareProducts[slot - 1].image" alt="" />
              <span>{{ selectedCompareProducts[slot - 1].title }}</span>
              <button type="button" aria-label="移除对比商品" @click="removeCompareProduct(selectedCompareProducts[slot - 1].id)"><X :size="12" /></button>
            </template>
            <template v-else><b>+</b><span>选择商品{{ slot }}</span></template>
          </div>
        </div>
        <button class="compare-submit" type="button" :disabled="selectedIds.length !== 2" @click="compareSelected">开始对比</button>
      </footer>
      <footer v-if="!loading && !error && mode === 'consult'" class="compare-footer">
        <div v-if="selectedConsultProducts.length" class="consult-slots">
          <div v-for="product in selectedConsultProducts" :key="product.id" class="compare-slot filled">
            <img :src="product.image" alt="" />
            <span>{{ product.title }}</span>
            <button type="button" aria-label="移除咨询商品" @click="removeConsultProduct(product.id)"><X :size="12" /></button>
          </div>
        </div>
        <div v-else class="compare-slot">
          <b>?</b><span>选择商品进行咨询（可多选，最多 6 款）</span>
        </div>
        <button class="compare-submit" type="button" :disabled="!selectedConsultProducts.length" @click="consultSelected">咨询{{ selectedConsultProducts.length || '' }}个商品</button>
      </footer>
      <footer v-if="!loading && !error && mode === 'rent'" class="compare-footer">
        <div v-if="selectedRentProduct" class="consult-slots">
          <div class="compare-slot filled">
            <img :src="selectedRentProduct.image" alt="" />
            <span>{{ selectedRentProduct.title }}</span>
            <button type="button" aria-label="移除试算商品" @click="selectedRentProduct = null"><X :size="12" /></button>
          </div>
        </div>
        <div v-else class="compare-slot">
          <b>?</b><span>选择一款商品进行租金试算</span>
        </div>
        <button class="compare-submit" type="button" :disabled="!selectedRentProduct" @click="rentSelected">开始试算</button>
      </footer>
    </section>
  </div>
</template>
