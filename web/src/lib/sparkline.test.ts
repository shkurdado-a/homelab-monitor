import { describe, expect, it } from 'vitest'
import { peak, sparklinePoints } from './sparkline'

describe('sparklinePoints', () => {
  it('maps time to x and percent to y', () => {
    expect(sparklinePoints([[0, 0, 0], [50, 50, 60], [100, 100, 100]], 0, 100, 240, 60)).toBe('0.0,58.0 120.0,30.0 240.0,2.0')
  })

  it('keeps a gap in time as a gap on the axis', () => {
    expect(sparklinePoints([[90, 10, 10]], 0, 100, 240, 60).startsWith('216.0,')).toBe(true)
  })

  it('clamps values outside 0..100', () => {
    expect(sparklinePoints([[0, 250, 250]], 0, 100, 240, 60)).toBe('0.0,2.0')
  })
})

describe('peak', () => {
  it('is the highest maximum, or null without data', () => {
    expect(peak([[0, 10, 30], [60, 20, 25]])).toBe(30)
    expect(peak([])).toBeNull()
  })
})
