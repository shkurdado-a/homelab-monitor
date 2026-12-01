// A deliberately small markdown renderer for release notes, which are text
// written by strangers. The whole input is escaped before anything else, so
// from then on the only tags in the string are the ones added here.

function escapeHtml(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
}

function link(url: string, text: string): string {
  return `<a href="${url}" target="_blank" rel="noopener noreferrer">${text}</a>`
}

// One pass over (already escaped) text, so that the output of one rule is
// never read by another: `code`, a raw HTML tag, [text](url), **bold**, or a
// bare URL, which ends at whitespace or at an escaped quote or bracket.
const INLINE =
  /`([^`]+)`|&lt;\/?[a-z](?:(?!&gt;).)*&gt;|\[([^\]]+)\]\(([^)\s]+)\)|\*\*(.+?)\*\*|https:\/\/(?:(?!&quot;|&lt;|&gt;)\S)+/gi

function inline(text: string): string {
  return text.replace(INLINE, (match, code?: string, label?: string, url?: string, bold?: string) => {
    if (code !== undefined) return `<code>${code}</code>`
    // Any other scheme (javascript:, data:) leaves the label as plain text.
    if (label !== undefined && url !== undefined) return /^https?:\/\//i.test(url) ? link(url, inline(label)) : inline(label)
    if (bold !== undefined) return `<strong>${inline(bold)}</strong>`
    // Raw HTML (<img>, <details>) is dropped: it would only show as noise.
    if (match.startsWith('&lt;')) return ''
    // Punctuation after a URL belongs to the sentence, not to the address.
    const tail = /[.,:!?)]+$/.exec(match)?.[0] ?? ''
    const address = match.slice(0, match.length - tail.length)
    return link(address, address) + tail
  })
}

/**
 * Renders headings, unordered lists, bold, inline code, fenced code, links
 * and paragraphs. Everything else stays text. The result is safe for v-html.
 */
export function renderMarkdown(source: string): string {
  const lines = escapeHtml(source)
    .replace(/&lt;!--[\s\S]*?--&gt;/g, '')
    .split(/\r?\n/)
  const html: string[] = []
  let paragraph: string[] = []
  let items: string[] = []
  let code: string[] | null = null

  const flush = () => {
    if (paragraph.length > 0) html.push(`<p>${paragraph.join('<br>')}</p>`)
    if (items.length > 0) html.push(`<ul>${items.map((item) => `<li>${item}</li>`).join('')}</ul>`)
    paragraph = []
    items = []
  }

  for (const line of lines) {
    if (/^\s*```/.test(line)) {
      flush()
      if (code !== null) html.push(`<pre><code>${code.join('\n')}</code></pre>`)
      code = code === null ? [] : null
      continue
    }
    if (code !== null) {
      code.push(line)
      continue
    }

    const heading = /^(#{1,6})\s+(.+)$/.exec(line)
    const item = /^\s*[-*]\s+(.+)$/.exec(line)
    if (heading) {
      flush()
      // The dialog already uses h2 and h3, so "#" starts at h4.
      const level = Math.min(6, heading[1]!.length + 3)
      html.push(`<h${level}>${inline(heading[2]!)}</h${level}>`)
    } else if (item) {
      if (paragraph.length > 0) flush()
      items.push(inline(item[1]!))
    } else {
      const text = inline(line.trim())
      if (text === '' || items.length > 0) flush()
      if (text !== '') paragraph.push(text)
    }
  }

  // A fence that was never closed still shows its content.
  if (code !== null) html.push(`<pre><code>${code.join('\n')}</code></pre>`)
  flush()
  return html.join('')
}
