import type { ChatRequest, ChatResponse, ChatStreamHandlers, HistorySession, Product, SessionDetail } from '../types/chat'
import { authorizationHeader } from './business'

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? ''

function normalizeProducts(response: ChatResponse): Product[] {
  if (response.products?.length) return response.products

  const seen = new Set<string>()
  return (response.tool_calls ?? []).flatMap((call) => call.result?.data ?? []).flatMap((item) => {
    if (item.item_id == null || !item.title) return []
    const id = String(item.item_id)
    if (seen.has(id)) return []
    seen.add(id)
    return [{
      item_id: item.item_id,
      title: item.title,
      image_url: item.image_url ?? item.main_pic ?? '',
      daily_price: Number(item.daily_price ?? 0).toFixed(2),
      rent_period_text: item.rent_plans?.[0],
      tags: item.rent_plans?.slice(0, 3) ?? [],
      detail_url: item.detail_url,
    }]
  })
}

export async function sendChatMessage(payload: ChatRequest, signal?: AbortSignal): Promise<ChatResponse> {
  const authorization = authorizationHeader()
  const response = await fetch(`${API_BASE}/ai/v1/chat`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(authorization ? { Authorization: authorization } : {}) },
    body: JSON.stringify(payload),
    signal,
  })

  const data = await response.json().catch(() => null) as ChatResponse | null
  if (!response.ok || !data) {
    const serverMessage = data && typeof data.error === 'object' ? data.error?.message : undefined
    throw new Error(serverMessage ?? (response.status === 429 ? '请求太频繁，请稍后再试。' : '服务暂时不可用，请稍后重试。'))
  }

  return { ...data, products: normalizeProducts(data) }
}

export async function streamChatMessage(
  payload: ChatRequest,
  handlers: ChatStreamHandlers,
  signal?: AbortSignal,
): Promise<void> {
  const authorization = authorizationHeader()
  const response = await fetch(`${API_BASE}/ai/v1/chat/stream`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream', ...(authorization ? { Authorization: authorization } : {}) },
    body: JSON.stringify(payload),
    signal,
  })

  if (!response.ok || !response.body) {
    throw new Error(response.status === 429 ? '请求太频繁，请稍后再试。' : '服务暂时不可用，请稍后重试。')
  }

  const reader = response.body.getReader()
  const decoder = new TextDecoder()
  let buffer = ''
  let finalResponse: ChatResponse = { session_id: payload.session_id ?? '' }

  const dispatch = (block: string) => {
    let event = 'message'
    const dataLines: string[] = []
    for (const line of block.split('\n')) {
      if (line.startsWith('event:')) event = line.slice(6).trim()
      if (line.startsWith('data:')) dataLines.push(line.slice(5).trimStart())
    }
    if (!dataLines.length) return

    const data = JSON.parse(dataLines.join('\n')) as Record<string, unknown>
    if (event === 'meta' && typeof data.session_id === 'string') {
      finalResponse.session_id = data.session_id
      handlers.onSession?.(data.session_id)
    } else if (event === 'stage' && typeof data.stage === 'string') {
      handlers.onStage?.(data.stage as Parameters<NonNullable<ChatStreamHandlers['onStage']>>[0])
    } else if (event === 'delta' && typeof data.content === 'string') {
      handlers.onDelta?.(data.content)
    } else if (event === 'thinking' && typeof data.content === 'string') {
      handlers.onThinking?.(data.content)
    } else if (event === 'thinking_done') {
      handlers.onThinkingDone?.()
    } else if (event === 'products' && Array.isArray(data.products)) {
      handlers.onProducts?.(normalizeProducts({
        session_id: finalResponse.session_id,
        products: data.products as Product[],
      }))
    } else if (event === 'result') {
      finalResponse = { ...finalResponse, ...(data as unknown as ChatResponse) }
      finalResponse.products = normalizeProducts(finalResponse)
      handlers.onResult?.(finalResponse)
    } else if (event === 'error') {
      throw new Error(typeof data.message === 'string' ? data.message : '服务暂时不可用，请稍后重试。')
    }
  }

  while (true) {
    const { value, done } = await reader.read()
    buffer += decoder.decode(value, { stream: !done }).replace(/\r\n/g, '\n')
    let boundary = buffer.indexOf('\n\n')
    while (boundary >= 0) {
      dispatch(buffer.slice(0, boundary))
      buffer = buffer.slice(boundary + 2)
      boundary = buffer.indexOf('\n\n')
    }
    if (done) break
  }

  if (buffer.trim()) dispatch(buffer)
}

export async function deleteChatSession(sessionId: string, clientId: string): Promise<void> {
  const response = await fetch(`${API_BASE}/ai/v1/session/${encodeURIComponent(sessionId)}`, {
    method: 'DELETE',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ client_id: clientId }),
  })
  if (!response.ok && response.status !== 404) throw new Error('会话清理失败')
}

export async function listChatSessions(clientId: string): Promise<HistorySession[]> {
  const response = await fetch(`${API_BASE}/ai/v1/sessions?client_id=${encodeURIComponent(clientId)}`)
  if (!response.ok) throw new Error('历史会话加载失败')
  const data = await response.json() as { sessions?: HistorySession[] }
  return data.sessions ?? []
}

export async function getChatSession(sessionId: string, clientId: string): Promise<SessionDetail> {
  const response = await fetch(`${API_BASE}/ai/v1/session/${encodeURIComponent(sessionId)}?client_id=${encodeURIComponent(clientId)}`)
  if (!response.ok) throw new Error(response.status === 404 ? '会话已过期' : '会话内容加载失败')
  return response.json() as Promise<SessionDetail>
}
