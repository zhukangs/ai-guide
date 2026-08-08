<script setup lang="ts">
import { LoaderCircle, Maximize2, Minimize2, X } from '@lucide/vue'
import { onMounted, onUnmounted, ref } from 'vue'

const props = defineProps<{ url: string; title: string }>()
const emit = defineEmits<{ close: [] }>()

const loading = ref(true)
const fullscreen = ref(false)
let timeoutId: number | undefined

onMounted(() => {
  // 安全兜底：iframe 8 秒仍未触发 onload 时隐藏加载态（跨域拒绝嵌入时 onload 可能不触发）
  timeoutId = window.setTimeout(() => {
    loading.value = false
  }, 8000)
})

onUnmounted(() => {
  if (timeoutId) window.clearTimeout(timeoutId)
})

function onIframeLoad() {
  loading.value = false
  if (timeoutId) {
    window.clearTimeout(timeoutId)
    timeoutId = undefined
  }
}

function openExternal() {
  window.open(props.url, '_blank', 'noopener')
}
</script>

<template>
  <div class="webview-layer" @click.self="emit('close')">
    <section class="webview-panel" :class="{ 'webview-panel-fullscreen': fullscreen }">
      <header class="webview-header">
        <h2>{{ title }}</h2>
        <div class="webview-header-actions">
          <button class="webview-icon-btn" type="button" :aria-label="fullscreen ? '收起' : '全屏'" :title="fullscreen ? '收起' : '全屏'" @click="fullscreen = !fullscreen">
            <Minimize2 v-if="fullscreen" :size="18" />
            <Maximize2 v-else :size="18" />
          </button>
          <button class="webview-icon-btn" type="button" aria-label="关闭" title="关闭" @click="emit('close')">
            <X :size="22" />
          </button>
        </div>
      </header>
      <div class="webview-body">
        <div v-if="loading" class="webview-loading">
          <LoaderCircle :size="28" />
          <span>加载中...</span>
        </div>
        <iframe :src="url" class="webview-iframe" title="webview-content" @load="onIframeLoad" />
      </div>
    </section>
  </div>
</template>
