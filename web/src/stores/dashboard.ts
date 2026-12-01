import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, ApiError } from '@/api/client'
import type { Host, Point, Summary } from '@/api/types'
import { rangeBounds, type RangeKey } from '@/lib/ranges'

export interface CpuHistory {
  points: Point[]
  /** Unix seconds: the window the points were asked for. */
  from: number
  to: number
}

export const useDashboardStore = defineStore('dashboard', () => {
  const hosts = ref<Host[]>([])
  const summary = ref<Summary | null>(null)
  const cpu = ref<Record<number, CpuHistory>>({})
  const range = ref<RangeKey>('24h')
  const loadedAt = ref<number | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  async function refresh(): Promise<void> {
    if (loading.value) return
    loading.value = true
    try {
      const [nextHosts, nextSummary] = await Promise.all([api.hosts(), api.summary()])
      hosts.value = nextHosts
      summary.value = nextSummary
      loadedAt.value = Date.now()
      error.value = null
      await loadCpu(nextHosts)
    } catch (caught) {
      // Old data stays on screen; the header says how old it is.
      error.value = caught instanceof ApiError ? caught.message : 'Unexpected error.'
    } finally {
      loading.value = false
    }
  }

  async function loadCpu(list: Host[]): Promise<void> {
    const { from, to } = rangeBounds(range.value)
    const entries = await Promise.all(
      list.map(async (host): Promise<[number, CpuHistory]> => {
        // Charts are an extra: a ClickHouse outage must not blank the page.
        const points = await api
          .metrics(host.id, 'cpu.usage_pct', from, to)
          .then((result) => result.series[0]?.points ?? [])
          .catch(() => [])
        return [host.id, { points, from: from.getTime() / 1000, to: to.getTime() / 1000 }]
      }),
    )
    cpu.value = Object.fromEntries(entries)
  }

  async function setRange(next: RangeKey): Promise<void> {
    range.value = next
    await loadCpu(hosts.value)
  }

  return { hosts, summary, cpu, range, loadedAt, loading, error, refresh, setRange }
})
