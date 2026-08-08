const API_BASE = import.meta.env.VITE_API_BASE_URL ?? ''

export type PublicShortcut = {
  id: number
  name: string
  icon: string
  action_type: 'chat' | 'panel' | 'url'
  action_value: string | null
  sort: number
}

export type PublicConfig = {
  welcome: { title: string; copy: string }
  customer_service_url?: string
  thinking_enabled: boolean
  quick_questions: string[]
  quick_questions_display_count: number
  guide_section_enabled: boolean
  guide_section_title: string
  guide_tags: string[]
  banners_enabled: boolean
  banners: Array<{ title?: string; image_url: string; link_url?: string; enabled?: boolean }>
  shortcuts: PublicShortcut[]
}

export async function getPublicConfig(): Promise<PublicConfig> {
  const response = await fetch(`${API_BASE}/ai/v1/config`, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error('导购配置加载失败')
  return response.json()
}
