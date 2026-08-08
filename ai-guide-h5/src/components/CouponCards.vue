<script setup lang="ts">
import { CalendarDays, Check, CircleAlert, LoaderCircle, PackageOpen, TicketPercent, X } from '@lucide/vue'
import { ref } from 'vue'
import { fetchCouponProducts, type BusinessProduct } from '../api/business'
import { receiveCoupon } from '../api/coupon'
import type { Coupon } from '../types/chat'

const props = defineProps<{ coupons: Coupon[] }>()
const receiving = ref('')
const received = ref(new Set<string>())
const error = ref('')
const productLoading = ref(false)
const productError = ref('')
const products = ref<BusinessProduct[]>([])
const activeCoupon = ref<Coupon | null>(null)

function value(coupon: Coupon) {
  if (Number(coupon.discount_amount) > 0) return `¥${coupon.discount_amount}`
  if (Number(coupon.discount_percent) > 0) return `${coupon.discount_percent}折`
  if (Number(coupon.special_price) > 0) return `¥${coupon.special_price}`
  return coupon.coupon_type || '优惠'
}
function threshold(coupon: Coupon) {
  return Number(coupon.threshold) > 0 ? `满 ${coupon.threshold} 可用` : '具体门槛见规则'
}
function validity(coupon: Coupon) {
  if (coupon.valid_from && coupon.valid_to) return `${coupon.valid_from.slice(0, 10)} 至 ${coupon.valid_to.slice(0, 10)}`
  if (Number(coupon.valid_days) > 0) return `领取后 ${coupon.valid_days} 天内有效`
  return '有效期以领券中心为准'
}
function isOwned(coupon: Coupon) {
  return coupon.source === 'owned' || received.value.has(String(coupon.coupon_id))
}
async function showProducts(coupon: Coupon) {
  activeCoupon.value = coupon
  products.value = []
  productError.value = ''
  productLoading.value = true
  try {
    products.value = await fetchCouponProducts(coupon.coupon_id)
  } catch (cause) {
    productError.value = cause instanceof Error ? cause.message : '适用商品加载失败'
  } finally {
    productLoading.value = false
  }
}
function closeProducts() {
  activeCoupon.value = null
  products.value = []
  productError.value = ''
}
async function action(coupon: Coupon) {
  if (isOwned(coupon)) {
    await showProducts(coupon)
    return
  }
  receiving.value = String(coupon.coupon_id)
  error.value = ''
  try {
    await receiveCoupon(String(coupon.activity_id || ''), String(coupon.coupon_id))
    received.value = new Set([...received.value, String(coupon.coupon_id)])
  } catch (cause) {
    error.value = cause instanceof Error ? cause.message : '优惠券领取失败'
  } finally {
    receiving.value = ''
  }
}
</script>

<template>
  <section class="coupon-cards" aria-label="优惠券推荐">
    <article v-for="coupon in props.coupons" :key="`${coupon.source}-${coupon.coupon_id}`" class="coupon-card" :class="{ owned: isOwned(coupon) }">
      <div class="coupon-value"><strong>{{ value(coupon) }}</strong><span>{{ coupon.coupon_type || '平台优惠' }}</span></div>
      <div class="coupon-main">
        <span class="coupon-source"><Check v-if="isOwned(coupon)" :size="12" /><TicketPercent v-else :size="12" />{{ isOwned(coupon) ? '已领取' : '可领取' }}</span>
        <strong>{{ coupon.name }}</strong><span>{{ threshold(coupon) }}</span>
        <small><CalendarDays :size="12" />{{ validity(coupon) }}</small>
      </div>
      <button type="button" :disabled="receiving === String(coupon.coupon_id)" @click="action(coupon)">{{ receiving === String(coupon.coupon_id) ? '领取中' : isOwned(coupon) ? '去使用' : '立即领取' }}</button>
    </article>
    <p v-if="error" class="coupon-error"><CircleAlert :size="14" />{{ error }}</p>
    <p class="coupon-note">实际可用范围、叠加规则及核销结果以结算页为准</p>
  </section>

  <Teleport to="body">
    <div v-if="activeCoupon" class="coupon-product-mask" @click.self="closeProducts">
      <section class="coupon-product-panel">
        <header>
          <h2>优惠券适用商品</h2>
          <button type="button" aria-label="关闭" @click="closeProducts"><X :size="24" /></button>
        </header>
        <div class="coupon-product-content">
          <div v-if="productLoading" class="coupon-product-state"><LoaderCircle :size="24" />正在加载适用商品</div>
          <div v-else-if="productError" class="coupon-product-state error"><CircleAlert :size="24" />{{ productError }}<button type="button" @click="showProducts(activeCoupon)">重新加载</button></div>
          <div v-else-if="!products.length" class="coupon-product-state"><PackageOpen :size="30" />暂无可用商品</div>
          <div v-else class="coupon-product-list">
            <article v-for="product in products" :key="product.id" class="coupon-product-item">
              <img v-if="product.image" :src="product.image" :alt="product.title" />
              <span v-else class="coupon-image-empty"></span>
              <div class="coupon-product-info">
                <strong>{{ product.title }}</strong>
                <span v-if="product.condition || product.memory || product.color || product.tags.length" class="coupon-product-tags">
                  <i v-if="product.condition">{{ product.condition }}</i>
                  <i v-if="product.memory">{{ product.memory }}</i>
                  <i v-if="product.color">{{ product.color }}</i>
                  <i v-for="tag in product.tags" :key="tag">{{ tag }}</i>
                </span>
                <span v-if="product.dailyPrice !== '0'" class="coupon-product-price">¥{{ product.dailyPrice }}<small>/天</small><em v-if="product.rentCount">{{ product.rentCount }}人租过</em></span>
              </div>
            </article>
          </div>
        </div>
      </section>
    </div>
  </Teleport>
</template>
