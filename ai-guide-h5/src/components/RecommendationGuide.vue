<script setup lang="ts">
import { ArrowRight, Check, PencilLine, Sparkles } from '@lucide/vue'
import { computed, ref } from 'vue'

const emit = defineEmits<{ submit: [message: string]; describe: [] }>()

const groups = [
  { key: 'scene', title: '使用场景', options: ['商务办公', '旅行拍摄', '游戏娱乐', '学习网课', '直播创作', '家庭娱乐'] },
  { key: 'category', title: '商品类型', options: ['手机', '笔记本电脑', '平板', '相机', '游戏设备', '其他'] },
  { key: 'period', title: '使用周期', options: ['3天内', '一周左右', '一个月', '长期租用'] },
] as const

const selected = ref<Record<string, string>>({})
const canSubmit = computed(() => Object.values(selected.value).some(Boolean))
const selectedCount = computed(() => Object.values(selected.value).filter(Boolean).length)

function choose(key: string, value: string) {
  selected.value = { ...selected.value, [key]: selected.value[key] === value ? '' : value }
}

function submit() {
  const parts = groups
    .map((group) => selected.value[group.key] ? `${group.title}：${selected.value[group.key]}` : '')
    .filter(Boolean)
  if (!parts.length) return
  emit('submit', `我的推荐需求：${parts.join('；')}`)
}
</script>

<template>
  <section class="recommend-guide" aria-label="补充推荐需求">
    <header>
      <div class="recommend-title">
        <span class="recommend-ai-icon"><Sparkles :size="16" /></span>
        <div><strong>告诉我你的租赁需求</strong><span>选得越具体，推荐越准确</span></div>
        <i>AI 匹配</i>
      </div>
    </header>
    <div v-for="group in groups" :key="group.key" class="recommend-group">
      <h3>{{ group.title }}<small>{{ selected[group.key] ? `已选：${selected[group.key]}` : '滑动查看更多' }}</small></h3>
      <div class="recommend-options-wrap">
        <div class="recommend-options">
        <button
          v-for="option in group.options"
          :key="option"
          type="button"
          :class="{ active: selected[group.key] === option }"
          @click="choose(group.key, option)"
        >
          <Check v-if="selected[group.key] === option" :size="13" />{{ option }}
        </button>
        </div>
      </div>
    </div>
    <div class="recommend-actions">
      <button class="recommend-submit" type="button" :disabled="!canSubmit" @click="submit">
        <Sparkles :size="15" />{{ canSubmit ? `按 ${selectedCount} 项条件智能推荐` : '选择条件后开始推荐' }}<ArrowRight v-if="canSubmit" :size="16" />
      </button>
      <button class="recommend-describe" type="button" @click="emit('describe')">
        <PencilLine :size="14" /><span><b>想法比较具体？</b>直接描述你的需求</span><ArrowRight :size="15" />
      </button>
    </div>
  </section>
</template>
