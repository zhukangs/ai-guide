import { ref } from 'vue'

export type ThemeMode = 'light' | 'dark'
const STORAGE_KEY = 'ai-guide-admin-theme'
const saved = localStorage.getItem(STORAGE_KEY) as ThemeMode | null
const initial: ThemeMode = saved === 'light' || saved === 'dark'
  ? saved
  : window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'

export const themeMode = ref<ThemeMode>(initial)

export function applyTheme(mode: ThemeMode) {
  themeMode.value = mode
  document.documentElement.dataset.theme = mode
  document.body.setAttribute('arco-theme', mode)
  document.documentElement.style.colorScheme = mode
  localStorage.setItem(STORAGE_KEY, mode)
}

export function toggleTheme() {
  applyTheme(themeMode.value === 'dark' ? 'light' : 'dark')
}

applyTheme(initial)

