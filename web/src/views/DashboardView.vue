<script setup lang="ts">
import { computed } from 'vue'
import AppHeader from '@/components/AppHeader.vue'
import AttentionList from '@/components/AttentionList.vue'
import ContainersTable from '@/components/ContainersTable.vue'
import HostHero from '@/components/HostHero.vue'
import HostTile from '@/components/HostTile.vue'
import KpiTile from '@/components/KpiTile.vue'
import { plural } from '@/lib/format'
import { usePolling } from '@/lib/now'
import { RANGES, type RangeKey } from '@/lib/ranges'
import { useDashboardStore } from '@/stores/dashboard'

const store = useDashboardStore()
usePolling(store.refresh, 30_000)

const multi = computed(() => store.hosts.length > 1)

const subtitle = computed(() => {
  const summary = store.summary
  if (summary === null) return 'Loading…'
  if (summary.hosts.total === 0) return 'No hosts yet'
  const who = multi.value ? plural(summary.hosts.total, 'host') : (store.hosts[0]?.name ?? '')
  return `${who} · ${plural(summary.containers.total, 'container')} · what to update, what to reboot, where the load is`
})

const kpis = computed(() => {
  const s = store.summary
  if (s === null) return []

  const notRunning = Object.entries(s.containers.by_status)
    .filter(([status]) => status !== 'running')
    .map(([status, count]) => `${count} ${status}`)
    .join(' · ')
  const severities = (['critical', 'warning', 'info'] as const)
    .filter((severity) => (s.alerts.by_severity[severity] ?? 0) > 0)
    .map((severity) => `${s.alerts.by_severity[severity]} ${severity}`)
    .join(' · ')

  const containers = { label: 'Containers running', value: `${s.containers.running} / ${s.containers.total}`, sub: notRunning || 'all running', color: 'var(--accent)' }
  const alerts = { label: 'Active alerts', value: String(s.alerts.firing), sub: severities || 'all clear', color: 'var(--crit)' }

  if (multi.value) {
    return [
      { label: 'Hosts online', value: `${s.hosts.up} / ${s.hosts.total}`, sub: s.hosts.down.map((name) => `${name} offline`).join(', ') || 'all online', color: 'var(--ok)' },
      containers,
      { label: 'Updates', value: String(s.package_updates.total), sub: `packages on ${plural(s.package_updates.hosts.length, 'host')} · ${plural(s.image_updates.total, 'image')}`, color: 'var(--warn)' },
      { label: 'Reboot required', value: String(s.reboot_required.length), sub: s.reboot_required.join(', ') || 'none', color: 'var(--warn)' },
      alerts,
    ]
  }
  return [
    containers,
    { label: 'Package updates', value: String(s.package_updates.total), sub: s.reboot_required.length > 0 ? 'reboot required' : 'no reboot needed', color: 'var(--warn)' },
    { label: 'Image updates', value: String(s.image_updates.total), sub: s.image_updates.containers.join(', ') || 'all checked images current', color: 'var(--warn)' },
    alerts,
  ]
})

function onRange(event: Event): void {
  void store.setRange((event.target as HTMLSelectElement).value as RangeKey)
}
</script>

<template>
  <div class="page">
    <AppHeader />

    <div class="page-head">
      <div>
        <h1>Dashboard</h1>
        <p class="muted">{{ subtitle }}</p>
      </div>
      <div class="actions">
        <label for="range" class="sr-only">Time range of the CPU history</label>
        <select id="range" class="control" :value="store.range" @change="onRange">
          <option v-for="(range, key) in RANGES" :key="key" :value="key">{{ range.label }}</option>
        </select>
        <button type="button" class="control" :disabled="store.loading" @click="store.refresh">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M20 11a8 8 0 1 0-2.3 5.7" />
            <path d="M20 4v7h-7" />
          </svg>
          Refresh
        </button>
      </div>
    </div>

    <p v-if="store.error" class="banner" role="alert">Could not refresh: {{ store.error }} Showing the last data received.</p>

    <template v-if="store.summary !== null">
      <section class="kpis" aria-label="Summary">
        <KpiTile v-for="kpi in kpis" :key="kpi.label" v-bind="kpi" />
      </section>

      <div v-if="store.hosts.length === 0" class="card onboarding">
        <h2>No hosts yet</h2>
        <p class="muted">Register one and start the agent on it:</p>
        <pre class="mono">php artisan host:create pi</pre>
      </div>

      <HostHero v-else-if="!multi" :host="store.hosts[0]!" :history="store.cpu[store.hosts[0]!.id]" :range="store.range" />

      <div class="split">
        <AttentionList class="attention" :items="store.summary.attention" :show-host="multi" />
        <section v-if="multi" class="hosts" aria-labelledby="hosts-title">
          <div class="hosts-head">
            <h2 id="hosts-title">Hosts and load</h2>
            <span class="muted">CPU over the last {{ RANGES[store.range].short }}</span>
          </div>
          <div class="tiles">
            <HostTile v-for="host in store.hosts" :key="host.id" :host="host" :history="store.cpu[host.id]" />
          </div>
        </section>
      </div>

      <ContainersTable :hosts="store.hosts" @changed="store.refresh" />
    </template>
  </div>
</template>

<style scoped>
.kpis {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 16px;
}
.split {
  display: flex;
  flex-wrap: wrap;
  gap: 24px;
  align-items: flex-start;
}
.attention {
  flex: 1 1 380px;
  min-width: 0;
}
.hosts {
  flex: 999 1 640px;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.hosts-head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
  font-size: 13px;
}
h2 {
  font-size: 16px;
  font-weight: 600;
}
.tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
  gap: 16px;
}
.onboarding {
  padding: 24px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
pre {
  margin: 0;
  padding: 12px 14px;
  background: var(--inset);
  border-radius: 8px;
  font-size: 13px;
  overflow-x: auto;
}
</style>
