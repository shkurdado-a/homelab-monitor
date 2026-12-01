import { describe, expect, it } from 'vitest'
import { renderMarkdown } from './markdown'

const anchor = (url: string, text = url) => `<a href="${url}" target="_blank" rel="noopener noreferrer">${text}</a>`

describe('renderMarkdown', () => {
  it('renders headings below the levels the dialog uses', () => {
    expect(renderMarkdown('# One\n## Two\n###### Six')).toBe('<h4>One</h4><h5>Two</h5><h6>Six</h6>')
  })

  it('renders lists, paragraphs and line breaks', () => {
    expect(renderMarkdown('Fixes:\n- one\n* two\n\nFirst line\nsecond line')).toBe(
      '<p>Fixes:</p><ul><li>one</li><li>two</li></ul><p>First line<br>second line</p>',
    )
  })

  it('renders bold and inline code', () => {
    expect(renderMarkdown('**Breaking:** set `mode: strict` now')).toBe(
      '<p><strong>Breaking:</strong> set <code>mode: strict</code> now</p>',
    )
    expect(renderMarkdown('`**not bold**`')).toBe('<p><code>**not bold**</code></p>')
  })

  it('keeps fenced code verbatim, closed or not', () => {
    expect(renderMarkdown('```yaml\n- **a**: <b>\n```\nafter')).toBe(
      '<pre><code>- **a**: &lt;b&gt;</code></pre><p>after</p>',
    )
    expect(renderMarkdown('```\nopen')).toBe('<pre><code>open</code></pre>')
  })

  it('links http and https addresses only', () => {
    expect(renderMarkdown('[notes](https://example.com/a?b=1&c=2)')).toBe(
      `<p>${anchor('https://example.com/a?b=1&amp;c=2', 'notes')}</p>`,
    )
    expect(renderMarkdown('[old](http://example.com)')).toBe(`<p>${anchor('http://example.com', 'old')}</p>`)
    expect(renderMarkdown('[x](ftp://example.com) [y](/relative)')).toBe('<p>x y</p>')
  })

  it('links a bare https address without the punctuation after it', () => {
    expect(renderMarkdown('See https://example.com/pull/1. Done')).toBe(
      `<p>See ${anchor('https://example.com/pull/1')}. Done</p>`,
    )
    expect(renderMarkdown('by @someone in https://example.com/pull/2 (#123)')).toBe(
      `<p>by @someone in ${anchor('https://example.com/pull/2')} (#123)</p>`,
    )
  })

  it('never lets HTML or script URLs through', () => {
    const html = renderMarkdown(
      [
        '<script>alert(1)</script>',
        '<img src=x onerror="alert(1)">',
        '[x](javascript:alert(1))',
        '[y](https://example.com/"onmouseover="alert(1))',
        'https://example.com/"><script>alert(1)</script>',
        '`<script>alert(1)</script>`',
        '<!-- hidden\ncomment -->',
        '<details><summary>More</summary>',
      ].join('\n'),
    )

    // Whatever was written, the only tags left are the renderer's own.
    expect(html.replace(/<\/?(p|br|code)>|<a href="https:\/\/[^"<>]*" target="_blank" rel="noopener noreferrer">|<\/a>/g, '')).not.toMatch(/[<>]/)
    expect(html).not.toContain('javascript:')
    expect(html).not.toContain('hidden')
    expect(html).toContain('<code>&lt;script&gt;alert(1)&lt;/script&gt;</code>')
    expect(html).toContain('<p>alert(1)</p><p>x)<br>')
    expect(html).toContain('More')
  })
})
