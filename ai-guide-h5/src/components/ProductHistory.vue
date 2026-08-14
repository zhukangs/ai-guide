<script setup lang="ts">
import { ChevronRight, Search, PackageOpen } from '@lucide/vue'
import type { Product } from '../types/chat'

defineProps<{ products: Product[]; loading?: boolean }>()
const emit = defineEmits<{ open: [product: Product] }>()
</script>

<template>
  <div class="product-history">
    <!-- 加载态 -->
    <div v-if="loading" class="product-history-loading">
      <div v-for="i in 3" :key="i" class="product-history-skeleton" />
    </div>

    <!-- 空态 -->
    <div v-else-if="!products.length" class="product-history-empty">
      <PackageOpen :size="36" />
      <p>还没有推荐记录</p>
      <small>和 AI 聊聊商品，这里会保存曾为你推荐的商品</small>
    </div>

    <!-- 商品列表 -->
    <div v-else class="product-history-list">
      <button
        v-for="product in products"
        :key="product.item_id"
        type="button"
        class="product-history-item"
        @click="emit('open', product)"
      >
        <img v-if="product.image_url" :src="product.image_url" :alt="product.title" />
        <span v-else class="product-history-placeholder"><Search :size="20" /></span>
        <span class="product-history-main">
          <strong>{{ product.title }}</strong>
          <span v-if="product.tags?.length" class="product-history-tags">
            <span v-for="tag in product.tags.slice(0, 3)" :key="tag">{{ tag }}</span>
          </span>
          <span class="product-history-meta">
            <span v-if="product.daily_price && product.daily_price !== '0'" class="product-history-price">
              <small>¥</small>{{ product.daily_price }}<small>/天</small>
            </span>
            <span v-if="product.rent_period_text">{{ product.rent_period_text }}</span>
          </span>
        </span>
        <ChevronRight :size="16" class="product-history-arrow" />
      </button>
    </div>
  </div>
</template>
