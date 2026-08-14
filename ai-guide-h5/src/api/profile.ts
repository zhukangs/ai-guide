import type { Product } from '../types/chat'

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? ''

export interface UserProfile {
  nickname?: string | null
  phone?: string | null
  avatar?: string | null
}

export async function getProfile(clientId: string): Promise<UserProfile> {
  const response = await fetch(`${API_BASE}/ai/v1/profile?client_id=${encodeURIComponent(clientId)}`)
  if (!response.ok) throw new Error('用户资料加载失败')
  return response.json() as Promise<UserProfile>
}

export async function updateProfile(clientId: string, payload: { nickname?: string; phone?: string }): Promise<UserProfile> {
  const response = await fetch(`${API_BASE}/ai/v1/profile`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ client_id: clientId, ...payload }),
  })
  const data = await response.json().catch(() => null)
  if (!response.ok) {
    const message = data && typeof data === 'object' && 'message' in data ? (data as { message: string }).message : '保存失败'
    throw new Error(message)
  }
  return data as UserProfile
}

export async function getProductHistory(clientId: string): Promise<Product[]> {
  const response = await fetch(`${API_BASE}/ai/v1/products/history?client_id=${encodeURIComponent(clientId)}`)
  if (!response.ok) throw new Error('推荐记录加载失败')
  const data = await response.json() as { products?: Product[] }
  return data.products ?? []
}
