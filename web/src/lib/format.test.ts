import { describe, expect, it } from 'vitest'
import { ago, duration, megabytes, percent, plural, shortImage, since } from './format'

const NOW = Date.parse('2026-12-01T12:00:00Z')

describe('duration', () => {
  it('uses the largest whole unit', () => {
    expect(duration(777600)).toBe('9 d')
    expect(duration(5400)).toBe('1 h')
    expect(duration(119)).toBe('1 min')
    expect(duration(42)).toBe('42 s')
    expect(duration(-3)).toBe('0 s')
  })
})

describe('ago and since', () => {
  it('describes a moment relative to now', () => {
    expect(ago('2026-12-01T11:59:48Z', NOW)).toBe('12 s ago')
    expect(ago('2026-12-01T11:59:58Z', NOW)).toBe('just now')
    expect(ago(null, NOW)).toBe('never')
    expect(since('2026-11-22T12:00:00Z', NOW)).toBe('9 d')
    expect(since(null, NOW)).toBe('—')
  })
})

describe('numbers', () => {
  it('shows a dash for unknown values, never a zero', () => {
    expect(percent(null)).toBe('—')
    expect(megabytes(null)).toBe('—')
  })

  it('formats known values', () => {
    expect(percent(31.4)).toBe('31%')
    expect(percent(6.84, 1)).toBe('6.8%')
    expect(megabytes(820)).toBe('820 MB')
    expect(megabytes(1126)).toBe('1.1 GB')
    expect(plural(1, 'problem')).toBe('1 problem')
    expect(plural(3, 'problem')).toBe('3 problems')
  })
})

describe('shortImage', () => {
  it('shortens a digest and leaves a tag alone', () => {
    expect(shortImage('nginx:1.29-alpine')).toBe('nginx:1.29-alpine')
    expect(shortImage(`redis@sha256:${'ab'.repeat(32)}`)).toBe('redis@sha256:abababababab…')
  })
})
