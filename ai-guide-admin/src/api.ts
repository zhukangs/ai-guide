export type Admin = { id: number; username: string; display_name: string; role: string; permissions: string[] }

const TOKEN_KEY = 'ai-guide-admin-token'
export const token = { get: () => localStorage.getItem(TOKEN_KEY), set: (value: string) => localStorage.setItem(TOKEN_KEY, value), clear: () => localStorage.removeItem(TOKEN_KEY) }

export async function request<T>(path: string, options: RequestInit = {}): Promise<T> {
  const response = await fetch(`/ai/admin/v1${path}`, {
    ...options,
    headers: { 'Content-Type': 'application/json', ...(token.get() ? { Authorization: `Bearer ${token.get()}` } : {}), ...options.headers },
  })
  const data = await response.json().catch(() => ({}))
  if (response.status === 401) {
    token.clear()
    if (!location.pathname.endsWith('/login')) location.href = '/login'
  }
  if (!response.ok) {
    const error = new Error(data.message || '请求失败，请稍后重试') as Error & { detail?: string; code?: string }
    error.detail = typeof data.detail === 'string' ? data.detail : undefined
    error.code = typeof data.code === 'string' ? data.code : undefined
    throw error
  }
  return data as T
}
