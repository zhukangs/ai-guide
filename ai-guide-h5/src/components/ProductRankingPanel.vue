<script setup lang="ts">
import { Maximize2, Minimize2, Search, X } from '@lucide/vue'
import { onMounted, ref } from 'vue'
import { getProductHistory } from '../api/profile'
import type { Product } from '../types/chat'

const props = defineProps<{ clientId: string }>()
const emit = defineEmits<{ close: []; open: [product: Product] }>()

const bannerImages = [
  '/banners/camera-rental.jpg',
  '/banners/laptop-rental.jpg',
  '/banners/phone-rental.jpg',
]
const headerBg = bannerImages[Math.floor(Math.random() * bannerImages.length)]

const allProducts = ref<Product[]>([])
const ranking = ref<Product[]>([])
const loading = ref(true)
const error = ref('')
const fullscreen = ref(false)

const rankBadges = ['🥇', '🥈', '🥉']

function getRankBadge(index: number): string {
  if (index < 3) return rankBadges[index]
  return String(index + 1)
}

async function loadRanking() {
  loading.value = true
  error.value = ''
  try {
    const history = await getProductHistory(props.clientId)
    allProducts.value = history
    shuffleRanking()
  } catch (e) {
    error.value = e instanceof Error ? e.message : '加载失败'
  } finally {
    loading.value = false
  }
}

function shuffleRanking() {
  if (allProducts.value.length === 0) return
  ranking.value = [...allProducts.value]
    .sort(() => Math.random() - 0.5)
    .slice(0, 10)
}

onMounted(loadRanking)
</script>

<template>
  <div class="ranking-layer" @click.self="emit('close')">
    <section class="ranking-panel" :class="{ 'ranking-panel-fullscreen': fullscreen }">
      <!-- 头部：背景图片 + 模糊 + 渐变遮罩 -->
      <header class="ranking-header">
        <div class="ranking-header-bg" :style="{ backgroundImage: `url(${headerBg})` }"></div>
        <div class="ranking-header-overlay"></div>
        <div class="ranking-header-content">
          <div class="ranking-header-top">
            <div>
              <h2>商品榜单</h2>
              <p>基于你的浏览记录生成</p>
            </div>
            <div class="ranking-header-btns">
              <button class="ranking-icon-btn" type="button" :aria-label="fullscreen ? '收起' : '全屏'" :title="fullscreen ? '收起' : '全屏'" @click="fullscreen = !fullscreen">
                <Minimize2 v-if="fullscreen" :size="20" />
                <Maximize2 v-else :size="20" />
              </button>
              <button class="ranking-icon-btn" type="button" aria-label="关闭" title="关闭" @click="emit('close')">
                <X :size="22" />
              </button>
            </div>
          </div>
        </div>
      </header>

      <!-- 列表 -->
      <div class="ranking-body">
        <div v-if="loading" class="ranking-state">
          <span class="ranking-spinner"></span>
          正在生成榜单...
        </div>
        <div v-else-if="error" class="ranking-state error">{{ error }}</div>
        <div v-else-if="ranking.length === 0" class="ranking-empty">
          <Search :size="40" />
          <p>暂无浏览记录</p>
          <small>去浏览几款商品，回来就能看到你的专属榜单了</small>
          <button type="button" @click="emit('close')">去逛逛</button>
        </div>
        <div v-else class="ranking-list">
          <button
            v-for="(product, index) in ranking"
            :key="product.item_id"
            class="ranking-item"
            type="button"
            @click="emit('open', product)"
          >
            <span class="ranking-badge" :class="{ top: index < 3 }">{{ getRankBadge(index) }}</span>
            <img v-if="product.image_url" :src="product.image_url" :alt="product.title" />
            <span v-else class="ranking-image-empty"><Search :size="18" /></span>
            <span class="ranking-info">
              <strong>{{ product.title }}</strong>
              <span class="ranking-tags">
                <i v-if="product.rent_period_text">{{ product.rent_period_text }}</i>
                <i v-for="tag in (product.tags || []).slice(0, 2)" :key="tag">{{ tag }}</i>
              </span>
              <span v-if="product.daily_price && product.daily_price !== '0'" class="ranking-price">
                ¥{{ product.daily_price }}<small>/天</small>
              </span>
              <span v-else class="ranking-price-pending">点击查看详情</span>
            </span>
          </button>
        </div>
      </div>
    </section>
  </div>
</template>
