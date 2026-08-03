import MarkdownIt from 'markdown-it'

const markdown = new MarkdownIt({
  html: false,
  breaks: true,
  linkify: false,
  typographer: false,
})

export function renderMarkdown(content: string): string {
  // 模型偶尔会把商品卡片标记包进加粗语法，分段后残留独立的 **。
  // 独立星号行没有语义，渲染前清理，避免把 Markdown 控制符展示给用户。
  const normalized = content.replace(/^\s*\*{1,3}\s*$/gm, '').replace(/\n{3,}/g, '\n\n')
  return markdown.render(normalized)
}
