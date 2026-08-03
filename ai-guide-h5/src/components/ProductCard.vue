<script setup lang="ts">
import { ChevronRight, Search } from '@lucide/vue'
import type { Product } from '../types/chat'

defineProps<{ product: Product }>()

const emit = defineEmits<{ open: [product: Product] }>()
</script>

<template>
  <button
    class="product-card"
    type="button"
    :disabled="!product.detail_url"
    @click="emit('open', product)"
  >
    <img v-if="product.image_url" :src="product.image_url" :alt="product.title" />
    <div v-else class="product-placeholder"><Search :size="24" /></div>
    <div class="product-main">
      <strong>{{ product.title }}</strong>
      <div v-if="product.tags?.length" class="product-tags">
        <span v-for="tag in product.tags.slice(0, 3)" :key="tag">{{ tag }}</span>
      </div>
      <div class="product-meta">
        <span class="product-price"><small>¥</small>{{ product.daily_price }}<small>/天</small></span>
        <span v-if="product.rent_period_text">{{ product.rent_period_text }}</span>
      </div>
    </div>
    <ChevronRight v-if="product.detail_url" :size="18" class="product-arrow" />
  </button>
</template>
