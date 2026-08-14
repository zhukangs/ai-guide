import type { ChatMessage, Product } from '../types/chat'

export type MessageSegment =
  | { key: string; type: 'markdown'; content: string }
  | { key: string; type: 'product'; product: Product }
  | { key: string; type: 'compare' }

const PRODUCT_MARKER = /`?\[\[PRODUCT:([^\]\r\n]+)\]\]`?/g
const GENERIC_HEADING = /(?:选择建议|总结|简单总结|下单提醒|推荐理由|商品信息|整体来看|怎么选|结论)/i

function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')
}

/**
 * 流式阶段模型可能把所有 PRODUCT 标记延迟到文末。当下一个商品标题已出现时，
 * 上一个商品段已经完整，可按工具结果顺序在前端临时补标，让卡片紧跟段落出现。
 * 最终 result.reply 仍由后端统一校准，临时补标不会写入会话。
 */
function withStreamingProductMarkers(content: string, products: Product[]): string {
  if (!products.length) return content
  // 兼容模型常见的商品标题格式：Markdown 标题、数字/中文编号、
  // “推荐二：”以及单独一行的加粗标题。小节标题通过 GENERIC_HEADING 排除。
  const headings = [...content.matchAll(/^[ \t]*(?:(?:#{1,6}\s+|\d+[.、)]\s*|第?[一二三四五1-5]款?[.、：:)\s]+|推荐[一二三四五1-5]?[.、：:)\s]+).+|\*\*[^\n]+\*\*)[ \t]*$/gm)]
  const productHeadings = headings.filter((heading) => !GENERIC_HEADING.test(heading[0]))
  if (productHeadings.length < 2) return content

  const insertions: Array<{ offset: number; marker: string }> = []
  const maxCompletedSections = Math.min(productHeadings.length - 1, products.length, 3)
  for (let index = 0; index < maxCompletedSections; index += 1) {
    const start = productHeadings[index].index ?? 0
    const end = productHeadings[index + 1].index ?? content.length
    const section = content.slice(start, end)
    if (/\[\[PRODUCT:[^\]]+\]\]/.test(section)) continue
    insertions.push({ offset: end, marker: `\n\n[[PRODUCT:${String(products[index].item_id)}]]\n\n` })
  }
  return insertions.sort((a, b) => b.offset - a.offset).reduce(
    (result, insertion) => result.slice(0, insertion.offset) + insertion.marker + result.slice(insertion.offset),
    content,
  )
}

/**
 * 根据商品标题段落重新分配卡片位置，让卡片紧跟对应商品的分析文案。
 * 覆盖三种场景：① 全部标记堆在文末；② 部分标记 inline、部分在末尾；
 * ③ 全部标记 inline。只要每个商品标题能在正文中匹配到标题行就重新分配，
 * 匹配不到则回退到 inline 逐标记渲染。
 */
function buildClusteredProductSegments(content: string, productsById: Map<string, Product>): MessageSegment[] | null {
  const markerMatches = [...content.matchAll(/`?\[\[PRODUCT:([^\]\r\n]+)\]\]`?/g)]
  if (markerMatches.length < 2) return null

  // 不再要求所有标记都聚集在文末——混合场景（部分 inline、部分在末尾）同样需要重新分配。
  // 只要每个商品标题能在正文中匹配到标题行，就把卡片放到对应标题后面；匹配不到则回退到 inline 渲染。

  // 去重：同一 item_id 只保留第一次出现的标记，防止重复卡片和 Vue :key 冲突
  const seenIds = new Set<string>()
  const uniqueMatches = markerMatches.filter((match) => {
    const id = match[1].trim()
    if (seenIds.has(id)) return false
    seenIds.add(id)
    return true
  })

  const markedProducts = uniqueMatches
    .map((match) => productsById.get(match[1].trim()))
    .filter((product): product is Product => Boolean(product))
  if (markedProducts.length !== uniqueMatches.length) return null

  // item_id 才是商品唯一标识。不同上架商品可能同名（例如都叫“便携本”），
  // 不能按标题去重，否则会吞掉其中一张卡片和下单入口。
  const uniqueProducts = markedProducts.slice(0, 3)

  const cleanContent = content.replace(/`?\[\[PRODUCT:[^\]\r\n]+\]\]`?/g, '').trim()

  // 按标题长度降序匹配：避免短标题（如"MacBook"）误匹配到长标题行（如"MacBook Pro"）
  const sortedMarked = [...uniqueProducts].sort((a, b) => b.title.length - a.title.length)
  const usedHeadings = new Set<number>()
  const located = sortedMarked.map((product) => {
    // 匹配策略：行首可选 markdown 标题/编号/加粗，后跟商品标题
    // 不要求整行只有标题——允许标题后有描述文字（如"**商品A** - 描述..."或"1. 商品A：描述"）
    const titlePattern = new RegExp(
      `^[ \\t]*(?:#{1,6}\\s+)?(?:\\d+[.、)]\\s*)?(?:\\*\\*)?${escapeRegExp(product.title)}`,
      'gim',
    )
    let match: RegExpExecArray | null
    let foundIndex = -1
    while ((match = titlePattern.exec(cleanContent)) !== null) {
      if (!usedHeadings.has(match.index)) {
        usedHeadings.add(match.index)
        foundIndex = match.index
        break
      }
    }
    return { product, index: foundIndex }
  })
  if (located.some((item) => item.index < 0)) return null

  // 按位置排序，正确分配每段正文 + 商品卡
  located.sort((a, b) => a.index - b.index)

  const segments: MessageSegment[] = []
  let cursor = 0
  located.forEach((item, index) => {
    let end = located[index + 1]?.index ?? cleanContent.length
    let trailing = ''
    if (index === located.length - 1) {
      const finalSection = /\n\s*(?:#{1,6}\s+)?(?:\*\*)?(?:💡\s*)?(?:下单提醒|选择建议|总结|简单总结|简单说|简单来说|这几款|整体来看)(?:\*\*)?[：:\s里，,]/i.exec(cleanContent.slice(item.index))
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
  let content = openMarkerAt >= 0 && sourceContent.indexOf(']]', openMarkerAt) < 0
    ? sourceContent.slice(0, openMarkerAt)
    : sourceContent

  // 统一剔除结构化分析标记：任何场景都不向用户展示 [[COMPARE_ANALYSIS]]...[[/COMPARE_ANALYSIS]]
  // （普通对话里模型可能模仿历史上下文输出这些私有标记）
  // 流式阶段 [[/COMPARE_ANALYSIS]] 可能还没到达，直接截断 [[COMPARE_ANALYSIS]] 及之后所有内容
  const analysisStart = content.indexOf('[[COMPARE_ANALYSIS]]')
  if (analysisStart >= 0) {
    content = content.slice(0, analysisStart).trim()
  }

  // 非对比场景：剔除 [[COMPARE_CARD]]（对比场景在下方分支中用它定位对比卡位置）
  if (!message.compare) {
    content = content.replace(/`?\[\[COMPARE_CARD\]\]`?/g, '').trim()
  }

  // 对比场景：既要 ComparisonView 左右双栏对比卡（由 [[COMPARE_CARD]] 标记触发），
  // 也要每款商品介绍后的独立 ProductCard（由 [[PRODUCT:id]] 标记触发）。
  // 先按 [[COMPARE_CARD]] 拆分，每个 markdown 段内部再按 [[PRODUCT:id]] 拆出 ProductCard。
  if (message.compare) {
    const products = message.products ?? []
    const productsById = new Map(products.map((product) => [String(product.item_id), product]))
    const renderedIds = new Set<string>()
    const segments: MessageSegment[] = []

    // 把内容按 [[COMPARE_CARD]] 拆成块，标记位置插入 compare 类型 segment
    const parts = content.split(/`?\[\[COMPARE_CARD\]\]`?/g)
    parts.forEach((part, index) => {
      const blockContent = part.trim()
      if (blockContent) {
        // 块内按 [[PRODUCT:id]] 拆出 ProductCard
        let cursor = 0
        let match: RegExpExecArray | null
        const localMarker = /`?\[\[PRODUCT:([^\]\r\n]+)\]\]`?/g
        while ((match = localMarker.exec(blockContent)) !== null) {
          const markdown = blockContent.slice(cursor, match.index).trim()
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
        const remaining = blockContent.slice(cursor).trim()
        if (remaining) {
          segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: remaining })
        }
      }
      // 在每个块之后插入对比卡（除了最后一个块之后），形成"正文 -> 对比卡 -> 正文"的结构
      if (index < parts.length - 1) {
        segments.push({ key: `compare-card-${index}`, type: 'compare' })
      }
    })

    // 流式阶段：模型还在输出，只展示已有正文和标记产生的 segment，不兜底补卡片。
    if (message.streamStage && message.streamStage !== 'completed') {
      return segments
    }
    // 完成后兜底：若没有 ProductCard，先用选中的两款商品补（对比卡始终放最后）
    if (!segments.some((s) => s.type === 'product')) {
      for (const product of productsById.values()) {
        const id = String(product.item_id)
        if (!renderedIds.has(id)) {
          segments.push({ key: `product-${id}`, type: 'product', product })
          renderedIds.add(id)
        }
      }
    }
    // 完成后兜底：确保末尾有对比卡
    if (!segments.some((s) => s.type === 'compare')) {
      segments.push({ key: 'compare-card-fallback', type: 'compare' })
    }
    return segments
  }

  const products = message.products ?? []
  if (message.streamStage && message.streamStage !== 'completed') {
    content = withStreamingProductMarkers(content, products)
  }
  const productsById = new Map(products.map((product) => [String(product.item_id), product]))
  const relocatedSegments = buildClusteredProductSegments(content, productsById)
  if (relocatedSegments) return relocatedSegments
  const renderedIds = new Set<string>()
  const maxProductCards = 3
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
    if (product && renderedIds.size < maxProductCards && !renderedIds.has(itemId)) {
      segments.push({ key: `product-${itemId}`, type: 'product', product })
      renderedIds.add(itemId)
    }
    cursor = match.index + match[0].length
  }

  const remainingMarkdown = content.slice(cursor).trim()
  if (remainingMarkdown) {
    segments.push({ key: `markdown-${segments.length}`, type: 'markdown', content: remainingMarkdown })
  }

  // 不再做前端兜底补卡片：仅被模型提及但未推荐的商品（如"我也看了 X，但续航较短"）
  // 不应出现卡片。模型输出的 [[PRODUCT:]] 标记是推荐意图的唯一来源，后端 ensureProductMarkers
  // 已对有独立标题段落的商品做兜底，前端只需忠于标记渲染即可。

  return segments
}
