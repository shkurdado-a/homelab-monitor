import type { Point } from '@/api/types'

/**
 * Points of an SVG polyline for a 0..100 % series, in a `width` x `height`
 * viewBox. Time is mapped to x, so a gap in the data stays a gap in the line
 * instead of being squeezed out.
 */
export function sparklinePoints(points: Point[], from: number, to: number, width: number, height: number): string {
  const span = Math.max(1, to - from)
  return points
    .map(([t, value]) => {
      const x = ((t - from) / span) * width
      const y = height - 2 - (Math.min(100, Math.max(0, value)) / 100) * (height - 4)
      return `${x.toFixed(1)},${y.toFixed(1)}`
    })
    .join(' ')
}

export function peak(points: Point[]): number | null {
  return points.length === 0 ? null : Math.max(...points.map(([, , max]) => max))
}
