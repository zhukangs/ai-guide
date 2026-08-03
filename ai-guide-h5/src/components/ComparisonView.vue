<script setup lang="ts">
import { computed } from 'vue'
import type { BusinessProduct } from '../api/business'
import type { CompareAnalysis } from '../types/chat'

const props = defineProps<{ a: BusinessProduct; b: BusinessProduct; analysis?: CompareAnalysis; loading?: boolean }>()

interface CompareRow {
  key: string
  label: string
  a: string
  b: string
  /** A 在该维度更优（更低/更高），绿色高亮。 */
  aWin: boolean
  /** B 在该维度更优。 */
  bWin: boolean
  /** 仅有差异、无优劣之分（如内存、颜色），两端轻量提示。 */
  diff: boolean
  /** 两端一致。 */
  tie: boolean
}

/** 成色排名：全新 100，X成新 归一为百分位，缺省 0。 */
function conditionRank(condition: string): number {
  if (!condition) return 0
  if (condition.includes('全新')) return 100
  const matched = condition.match(/(\d+(?:\.\d+)?)\s*成新/)
  if (!matched) return condition.includes('二手') ? 50 : 0
  let value = parseFloat(matched[1])
  if (value < 10) value *= 10
  return value
}

function priceValue(price: string): string {
  return price && price !== '0' ? `¥${price}/天` : '暂无报价'
}

function rentValue(rentCount: string): string {
  return rentCount ? `${rentCount}人租过` : '暂无数据'
}

function tagsText(product: BusinessProduct): string {
  return product.tags.filter(Boolean).join(' · ')
}

const rows = computed<CompareRow[]>(() => {
  const { a, b } = props
  // 日租金：越低越优
  const aPrice = parseFloat(a.dailyPrice)
  const bPrice = parseFloat(b.dailyPrice)
  const aHasPrice = Number.isFinite(aPrice) && aPrice > 0
  const bHasPrice = Number.isFinite(bPrice) && bPrice > 0
  const priceTie = aHasPrice && bHasPrice && aPrice === bPrice

  // 成色：越高越优
  const aRank = conditionRank(a.condition)
  const bRank = conditionRank(b.condition)
  const condTie = aRank > 0 && bRank > 0 && aRank === bRank

  // 热门度：越高越优
  const aRent = parseInt(a.rentCount, 10)
  const bRent = parseInt(b.rentCount, 10)
  const aHasRent = Number.isFinite(aRent) && aRent > 0
  const bHasRent = Number.isFinite(bRent) && bRent > 0
  const rentTie = aHasRent && bHasRent && aRent === bRent

  const aTags = tagsText(a)
  const bTags = tagsText(b)

  return [
    {
      key: 'price',
      label: '日租金',
      a: priceValue(a.dailyPrice),
      b: priceValue(b.dailyPrice),
      aWin: aHasPrice && bHasPrice && aPrice < bPrice,
      bWin: aHasPrice && bHasPrice && bPrice < aPrice,
      diff: false,
      tie: priceTie,
    },
    {
      key: 'condition',
      label: '成色',
      a: a.condition || '—',
      b: b.condition || '—',
      aWin: aRank > 0 && bRank > 0 && aRank > bRank,
      bWin: aRank > 0 && bRank > 0 && bRank > aRank,
      diff: false,
      tie: condTie,
    },
    {
      key: 'memory',
      label: '内存',
      a: a.memory || '—',
      b: b.memory || '—',
      aWin: false,
      bWin: false,
      diff: Boolean(a.memory) && Boolean(b.memory) && a.memory !== b.memory,
      tie: Boolean(a.memory) && a.memory === b.memory,
    },
    {
      key: 'color',
      label: '颜色',
      a: a.color || '—',
      b: b.color || '—',
      aWin: false,
      bWin: false,
      diff: Boolean(a.color) && Boolean(b.color) && a.color !== b.color,
      tie: Boolean(a.color) && a.color === b.color,
    },
    {
      key: 'tags',
      label: '标签',
      a: aTags || '—',
      b: bTags || '—',
      aWin: false,
      bWin: false,
      diff: Boolean(aTags) && Boolean(bTags) && aTags !== bTags,
      tie: Boolean(aTags) && aTags === bTags,
    },
    {
      key: 'rent',
      label: '热门度',
      a: rentValue(a.rentCount),
      b: rentValue(b.rentCount),
      aWin: aHasRent && bHasRent && aRent > bRent,
      bWin: aHasRent && bHasRent && bRent > aRent,
      diff: false,
      tie: rentTie,
    },
  ].filter((row) => !(row.a === '—' && row.b === '—'))
})

const winnerA = computed(() => props.analysis?.winner === 'a')
const winnerB = computed(() => props.analysis?.winner === 'b')
</script>

<template>
  <div class="compare-view">
    <div class="compare-head">
      <div class="compare-card" :class="{ winner: winnerA }">
        <span v-if="winnerA" class="compare-badge">综合更优</span>
        <div class="compare-card-media">
          <img v-if="a.image" :src="a.image" :alt="a.title" />
          <span v-else class="compare-card-empty">无图</span>
        </div>
        <strong class="compare-card-title">{{ a.title }}</strong>
        <span class="compare-card-price">{{ priceValue(a.dailyPrice) }}</span>
      </div>
      <div class="compare-vs">VS</div>
      <div class="compare-card" :class="{ winner: winnerB }">
        <span v-if="winnerB" class="compare-badge">综合更优</span>
        <div class="compare-card-media">
          <img v-if="b.image" :src="b.image" :alt="b.title" />
          <span v-else class="compare-card-empty">无图</span>
        </div>
        <strong class="compare-card-title">{{ b.title }}</strong>
        <span class="compare-card-price">{{ priceValue(b.dailyPrice) }}</span>
      </div>
    </div>

    <div class="compare-rows">
      <div v-for="row in rows" :key="row.key" class="compare-row">
        <div class="compare-cell" :class="{ win: row.aWin, diff: row.diff }">
          <span>{{ row.a }}</span>
          <i v-if="row.aWin" class="compare-flag">更优</i>
          <i v-else-if="row.diff" class="compare-flag muted">不同</i>
          <i v-else-if="row.tie" class="compare-flag muted">相同</i>
        </div>
        <div class="compare-label">{{ row.label }}</div>
        <div class="compare-cell right" :class="{ win: row.bWin, diff: row.diff }">
          <i v-if="row.bWin" class="compare-flag">更优</i>
          <i v-else-if="row.diff" class="compare-flag muted">不同</i>
          <i v-else-if="row.tie" class="compare-flag muted">相同</i>
          <span>{{ row.b }}</span>
        </div>
      </div>
    </div>

    <section class="compare-ai">
      <div class="compare-ai-title">
        <strong>AI 对比建议</strong>
        <span v-if="loading">分析中</span>
        <span v-else-if="analysis">已生成</span>
        <span v-else>暂未生成</span>
      </div>
      <div v-if="loading" class="compare-ai-loading">
        <i></i><i></i><i></i>
      </div>
      <template v-else-if="analysis">
        <p v-if="analysis.verdict" class="compare-verdict">{{ analysis.verdict }}</p>
        <div class="compare-fit">
          <div><b>{{ a.title }}</b><span>{{ analysis.aBestFor || '信息不足' }}</span></div>
          <div><b>{{ b.title }}</b><span>{{ analysis.bBestFor || '信息不足' }}</span></div>
        </div>
        <div v-if="analysis.aHighlights.length || analysis.bHighlights.length" class="compare-highlights">
          <div><span v-for="item in analysis.aHighlights" :key="item">{{ item }}</span></div>
          <div><span v-for="item in analysis.bHighlights" :key="item">{{ item }}</span></div>
        </div>
        <div v-if="analysis.dimensions.length" class="compare-ai-rows">
          <div v-for="row in analysis.dimensions" :key="row.label" class="compare-ai-row">
            <span :class="{ win: row.winner === 'a' }">{{ row.a || '信息不足' }}</span>
            <b>{{ row.label }}</b>
            <span :class="{ win: row.winner === 'b' }">{{ row.b || '信息不足' }}</span>
          </div>
        </div>
      </template>
      <p v-else class="compare-ai-empty">本次回复未生成结构化结论，请参考下方文字分析。</p>
    </section>
  </div>
</template>
