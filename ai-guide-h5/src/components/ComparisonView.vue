<script setup lang="ts">
import { computed } from 'vue'
import type { BusinessProduct } from '../api/business'
import type { CompareAnalysis } from '../types/chat'

const props = defineProps<{ a: BusinessProduct; b: BusinessProduct; analysis?: CompareAnalysis; loading?: boolean }>()

function priceValue(price: string): string {
  return price && price !== '0' ? `¥${price}/天` : '暂无报价'
}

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
        <div class="compare-card-info">
          <strong class="compare-card-title">{{ a.title }}</strong>
          <span class="compare-card-price">{{ priceValue(a.dailyPrice) }}</span>
        </div>
      </div>
      <div class="compare-vs">VS</div>
      <div class="compare-card" :class="{ winner: winnerB }">
        <span v-if="winnerB" class="compare-badge">综合更优</span>
        <div class="compare-card-media">
          <img v-if="b.image" :src="b.image" :alt="b.title" />
          <span v-else class="compare-card-empty">无图</span>
        </div>
        <div class="compare-card-info">
          <strong class="compare-card-title">{{ b.title }}</strong>
          <span class="compare-card-price">{{ priceValue(b.dailyPrice) }}</span>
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
