import type { ChatMessage, Product } from '../types/chat'

export type MessageSegment =
  | { key: string; type: 'markdown'; content: string }
  | { key: string; type: 'product'; product: Product }
  | { key: string; type: 'compare' }

const PRODUCT_MARKER = /`?\[\[PRODUCT:([^\]\r\n]+)\]\]`?/g

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * 模型偶尔会把多个商品标记统一堆在回答末尾。此时根据商品标题段落重新分配卡片，
 * 让历史消息和流式结果都能保持“一段分析 + 对应商品卡”的阅读顺序。
 */
function buildClusteredProductSegments(content: string, productsById: Map<string, Product>): MessageSegment[] | null {
  const markerMatches = [...content.matchAll(/`?\[\[PRODUCT:([^\]\r\n]+)\]\]`?/g)]
  if (markerMatches.length < 2) return null
  const firstMarkerAt = markerMatches[0].index ?? -1
  if (firstMarkerAt < 0) return null
  const markerTail = content.slice(firstMarkerAt).replace(/`?\[\[PRODUCT:[^\]\r\n]+\]\]`?/g, '').replace(/[\s*_-]/g, '')
  if (markerTail) return null

  const markedProducts = markerMatches
    .map((match) => productsById.get(match[1].trim()))
    .filter((product): product is Product => Boolean(product))
  if (markedProducts.length !== markerMatches.length) return null

  const cleanContent = content.replace(/`?\[\[PRODUCT:[^\]\r\n]+\]\]`?/g, '').trim()
  const located = markedProducts.map((product) => {
    const titlePattern = new RegExp(
      `^\\s*(?:#{1,6}\\s+)?(?:\\d+[.、]\\s*)?(?:\\*\\*)?${escapeRegExp(product.title)}(?:\\*\\*)?\\s*$`,
      'im',
    )
    const match = titlePattern.exec(cleanContent)
    return { product, index: match?.index ?? -1 }
  })
  if (located.some((item) => item.index < 0)) return null
  located.sort((a, b) => a.index - b.index)

  const segments: MessageSegment[] = []
  let cursor = 0
  located.forEach((item, index) => {
    let end = located[index + 1]?.index ?? cleanContent.length
    let trailing = ''
    if (index === located.length - 1) {
      const finalSection = /\n\s*(?:#{1,6}\s+)?(?:\*\*)?(?:💡\s*)?(?:下单提醒|选择建议|总结)(?:\*\*)?[：:\s]/i.exec(cleanContent.slice(item.index))
      if (finalSection?.index != null) {
        end = item.index + finalSection.index
        trailing = cleanContent.slice(end).trim()
      }
    }
    const markdown = cleanContent.slice(cursor, end).trim()
    if (markdown) segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: markdown })
    segments.push({ key: `product-${String(item.product.item_id)}`, type: 'product', product: item.product })
    if (trailing) segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: trailing })
    cursor = located[index + 1]?.index ?? cleanContent.length
  })
  return segments
}

export function buildMessageSegments(message: ChatMessage): MessageSegment[] {
  // SSE may split the private marker across chunks. Hide the unfinished suffix
  // so users never see fragments such as "[[PROD" while text is arriving.
  const sourceContent = message.content.endsWith('[') ? message.content.slice(0, -1) : message.content
  const openMarkerAt = sourceContent.lastIndexOf('[[')
  const content = openMarkerAt >= 0 && sourceContent.indexOf(']]', openMarkerAt) < 0
    ? sourceContent.slice(0, openMarkerAt)
    : sourceContent

  if (message.compare) {
    const compareMarker = /`?\[\[COMPARE_CARD\]\]`?/
    const cleanContent = content.replace(compareMarker, '').trim()
    const paragraphBreaks = [...cleanContent.matchAll(/\n\s*\n/g)]
    // 常见回复以 Markdown 标题开头，此时第二个段落分隔才是“概览正文”结束位置。
    const breakMatch = /^\s*#{1,6}\s/.test(cleanContent) ? paragraphBreaks[1] : paragraphBreaks[0]
    if (breakMatch?.index != null) {
      const splitAt = breakMatch.index + breakMatch[0].length
      const before = cleanContent.slice(0, splitAt).trim()
      const after = cleanContent.slice(splitAt).trim()
      return [
        ...(before ? [{ key: 'markdown-before-compare', type: 'markdown' as const, content: before }] : []),
        { key: 'compare-card', type: 'compare' as const },
        ...(after ? [{ key: 'markdown-after-compare', type: 'markdown' as const, content: after }] : []),
      ]
    }

    // 新回复在模型输出私有标记前只展示流式正文；历史消息及遗漏标记的回复仍保留卡片兜底。
    if (message.streamStage && message.streamStage !== 'completed') {
      return cleanContent ? [{ key: 'markdown-compare-stream', type: 'markdown', content: cleanContent }] : []
    }
    return [
      { key: 'compare-card', type: 'compare' },
      ...(cleanContent ? [{ key: 'markdown-compare-fallback', type: 'markdown' as const, content: cleanContent }] : []),
    ]
  }

  const products = message.products ?? []
  const productsById = new Map(products.map((product) => [String(product.item_id), product]))
  const relocatedSegments = buildClusteredProductSegments(content, productsById)
  if (relocatedSegments) return relocatedSegments
  const renderedIds = new Set<string>()
  const segments: MessageSegment[] = []
  let cursor = 0
  let match: RegExpExecArray | null

  while ((match = PRODUCT_MARKER.exec(content)) !== null) {
    const markdown = content.slice(cursor, match.index).trim()
    if (markdown) {
      segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: markdown })
    }

    const itemId = match[1].trim()
    const product = productsById.get(itemId)
    if (product && !renderedIds.has(itemId)) {
      segments.push({ key: `product-${itemId}`, type: 'product', product })
      renderedIds.add(itemId)
    }
    cursor = match.index + match[0].length
  }

  const remainingMarkdown = content.slice(cursor).trim()
  if (remainingMarkdown) {
    segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: remainingMarkdown })
  }

  // 只渲染模型在内联用 [[PRODUCT:id]] 标记的商品；未被标记的商品不在底部集中罗列，
  // 避免正文里已有的卡片在底部重复出现一遍。
  return segments
}
