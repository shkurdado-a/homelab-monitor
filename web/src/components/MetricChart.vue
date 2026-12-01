<script setup lang="ts">
import { LineChart } from 'echarts/charts'
import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components'
import { init, use, type EChartsType } from 'echarts/core'
import { CanvasRenderer } from 'echarts/renderers'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import type { MetricSeries } from '@/api/types'

// Only what a line chart needs; the full ECharts bundle is three times larger.
use([LineChart, GridComponent, TooltipComponent, LegendComponent, CanvasRenderer])

const props = defineProps<{
  title: string
  data: MetricSeries | null
  unit: string
  /** Fixed top of the axis, e.g. 100 for percentages. */
  max?: number
  /** Name for the single unlabelled series of a host-wide metric. */
  seriesName?: string
}>()

// Distinguishable on the dark surface and from each other in lightness, not
// only in hue.
const PALETTE = ['#6AA8FF', '#F5A524', '#3DD68C', '#F38BC9', '#B69CFF', '#4FD1C5', '#FF9A9E', '#C6CBD3']

const element = ref<HTMLDivElement | null>(null)
let chart: EChartsType | null = null
let observer: ResizeObserver | null = null

const series = computed(() => props.data?.series ?? [])
const empty = computed(() => series.value.every((item) => item.points.length === 0))

/**
 * A missing bucket becomes a null, so the line breaks where the host was
 * silent instead of drawing a straight segment over the outage.
 */
function withGaps(points: [number, number, number][], stepSec: number): [number, number | null][] {
  const result: [number, number | null][] = []
  let previous: number | null = null
  for (const [t, value] of points) {
    if (previous !== null && t - previous > stepSec * 1.5) result.push([(previous + stepSec) * 1000, null])
    result.push([t * 1000, value])
    previous = t
  }
  return result
}

function render(): void {
  if (chart === null || props.data === null) return
  const data = props.data
  const many = series.value.length > 1

  chart.setOption(
    {
      color: PALETTE,
      animation: false,
      textStyle: { fontFamily: 'Inter Variable, Inter, system-ui, sans-serif' },
      grid: { left: 8, right: 16, top: 16, bottom: many ? 36 : 8, containLabel: true },
      tooltip: {
        trigger: 'axis',
        backgroundColor: '#1B2029',
        borderColor: '#2D3441',
        textStyle: { color: '#E6E8EC', fontSize: 12 },
        valueFormatter: (value: unknown) => (typeof value === 'number' ? `${value.toFixed(1)} ${props.unit}` : '—'),
      },
      legend: many
        ? { type: 'scroll', bottom: 0, icon: 'roundRect', itemWidth: 10, itemHeight: 10, textStyle: { color: '#9BA3AF', fontSize: 12 }, pageTextStyle: { color: '#9BA3AF' }, pageIconColor: '#9BA3AF' }
        : undefined,
      xAxis: {
        type: 'time',
        min: Date.parse(data.from),
        max: Date.parse(data.to),
        axisLine: { lineStyle: { color: '#2D3441' } },
        axisLabel: { color: '#8C94A3', fontSize: 11, hideOverlap: true },
        splitLine: { show: false },
      },
      yAxis: {
        type: 'value',
        min: 0,
        max: props.max,
        axisLabel: { color: '#8C94A3', fontSize: 11, formatter: (value: number) => `${value} ${props.unit}` },
        splitLine: { lineStyle: { color: '#242A35' } },
      },
      series: series.value.map((item) => ({
        type: 'line',
        name: item.target === '' ? (props.seriesName ?? props.title) : item.target,
        data: withGaps(item.points, data.step_sec),
        showSymbol: false,
        connectNulls: false,
        lineStyle: { width: 1.6 },
        areaStyle: many ? undefined : { opacity: 0.08 },
        emphasis: { focus: 'series' },
      })),
    },
    { notMerge: true },
  )
}

onMounted(() => {
  if (element.value === null) return
  chart = init(element.value)
  observer = new ResizeObserver(() => chart?.resize())
  observer.observe(element.value)
  render()
})

watch(() => props.data, render)

onBeforeUnmount(() => {
  observer?.disconnect()
  chart?.dispose()
})
</script>

<template>
  <section class="card chart">
    <h2>{{ title }}</h2>
    <div class="plot">
      <div ref="element" class="canvas" role="img" :aria-label="title"></div>
      <div v-if="data !== null && empty" class="empty">No data for this period</div>
    </div>
  </section>
</template>

<style scoped>
.chart {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
}
h2 {
  font-size: 14px;
  font-weight: 600;
}
.plot {
  position: relative;
  height: 240px;
}
.canvas {
  width: 100%;
  height: 100%;
}
.empty {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--muted);
  font-size: 13px;
  background: var(--surface);
}
</style>
