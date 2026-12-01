<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, ApiError } from '@/api/client'
import type { Host, MetricSeries } from '@/api/types'
import AppHeader from '@/components/AppHeader.vue'
import ContainersTable from '@/components/ContainersTable.vue'
import HostChips from '@/components/HostChips.vue'
import HostStatus from '@/components/HostStatus.vue'
import MetricChart from '@/components/MetricChart.vue'
import { ago, duration } from '@/lib/format'
import { useNow, usePolling } from '@/lib/now'
import { RANGES, rangeBounds, type RangeKey } from '@/lib/ranges'
import { useDashboardStore } from '@/stores/dashboard'

const props = defineProps<{ id: string }>()
const dashboard = useDashboardStore()
const now = useNow(5000)

const CHARTS = [
  { metric: 'cpu.usage_pct', title: 'CPU usage', unit: '%', max: 100 },
  { metric: 'mem.used_pct', title: 'Memory used', unit: '%', max: 100 },
  { metric: 'disk.used_pct', title: 'Disk used, by mount point', unit: '%', max: 100 },
  { metric: 'cpu.temp_c', title: 'CPU temperature', unit: '°C', max: undefined },
  { metric: 'container.cpu_pct', title: 'Container CPU (100 % is one core)', unit: '%', max: undefined },
  { metric: 'container.mem_mb', title: 'Container memory', unit: 'MB', max: undefined },
] as const

const host = ref<Host | null>(null)
const charts = ref<Record<string, MetricSeries | null>>({})
const range = ref<RangeKey>('1h')
const error = ref<string | null>(null)
const missing = ref(false)

async function load(): Promise<void> {
  const id = Number(props.id)
  try {
    host.value = await api.host(id)
    error.value = null
    // The header's "Live" indicator follows the dashboard store.
    dashboard.loadedAt = Date.now()
    dashboard.error = null
  } catch (caught) {
    missing.value = caught instanceof ApiError && caught.status === 404
    error.value = caught instanceof ApiError ? caught.message : 'Unexpected error.'
    return
  }

  const { from, to } = rangeBounds(range.value)
  const results = await Promise.all(
    CHARTS.map((chart) => api.metrics(id, chart.metric, from, to).catch(() => null)),
  )
  charts.value = Object.fromEntries(CHARTS.map((chart, index) => [chart.metric, results[index] ?? null]))
}

usePolling(load, 30_000)
watch([range, () => props.id], load)

const facts = computed(() => {
  const current = host.value
  if (current === null) return ''
  const state = current.state
  if (current.status !== 'up' || state === null) return [current.os, `last seen ${ago(current.last_seen_at, now.value)}`].filter(Boolean).join(' · ')
  return [current.os, `up ${duration(state.uptime_sec)}`, `load ${state.load.map((value) => value.toFixed(2)).join(' · ')}`]
    .filter(Boolean)
    .join(' · ')
})

// A machine without a temperature sensor has no such series at all.
const visibleCharts = computed(() =>
  CHARTS.filter((chart) => chart.metric !== 'cpu.temp_c' || (charts.value[chart.metric]?.series.length ?? 0) > 0),
)
</script>

<template>
  <div class="page">
    <AppHeader />

    <div v-if="missing" class="card missing">
      <h1>Host not found</h1>
      <RouterLink :to="{ name: 'dashboard' }">← Back to the dashboard</RouterLink>
    </div>

    <template v-else>
      <div class="page-head">
        <div>
          <RouterLink :to="{ name: 'dashboard' }" class="back">← Dashboard</RouterLink>
          <div class="title">
            <h1 class="mono">{{ host?.name ?? '…' }}</h1>
            <HostStatus v-if="host" :host="host" />
          </div>
          <p class="muted">{{ facts }}</p>
        </div>
        <div class="actions">
          <HostChips v-if="host" :host="host" interactive />
          <div class="ranges" role="group" aria-label="Time range">
            <button v-for="(item, key) in RANGES" :key="key" type="button" class="toggle" :aria-pressed="range === key" @click="range = key">
              {{ item.short }}
            </button>
          </div>
        </div>
      </div>

      <p v-if="error" class="banner" role="alert">Could not refresh: {{ error }}</p>

      <div class="charts">
        <MetricChart
          v-for="chart in visibleCharts"
          :key="chart.metric"
          :title="chart.title"
          :unit="chart.unit"
          :max="chart.max"
          :data="charts[chart.metric] ?? null"
        />
      </div>

      <ContainersTable v-if="host" :hosts="[host]" @changed="load" />
    </template>
  </div>
</template>

<style scoped>
.back {
  font-size: 13px;
}
.title {
  display: flex;
  align-items: center;
  gap: 12px;
  margin: 4px 0;
}
.ranges {
  display: flex;
  gap: 6px;
  margin-left: 8px;
}
.charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 520px), 1fr));
  gap: 16px;
}
.missing {
  padding: 32px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
</style>
