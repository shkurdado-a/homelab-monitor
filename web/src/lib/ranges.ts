export type RangeKey = '1h' | '24h' | '7d'

export const RANGES: Record<RangeKey, { label: string; short: string; seconds: number }> = {
  '1h': { label: 'Last 1 hour', short: '1 h', seconds: 3600 },
  '24h': { label: 'Last 24 hours', short: '24 h', seconds: 86400 },
  '7d': { label: 'Last 7 days', short: '7 d', seconds: 604800 },
}

export function rangeBounds(key: RangeKey, now = Date.now()): { from: Date; to: Date } {
  return { from: new Date(now - RANGES[key].seconds * 1000), to: new Date(now) }
}
