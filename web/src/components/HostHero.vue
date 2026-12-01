<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import type { Host } from '@/api/types'
import { ago, duration } from '@/lib/format'
import { useNow } from '@/lib/now'
import { RANGES, type RangeKey } from '@/lib/ranges'
import { peak } from '@/lib/sparkline'
import type { CpuHistory } from '@/stores/dashboard'
import CpuSparkline from './CpuSparkline.vue'
import HostChips from './HostChips.vue'
import HostStatus from './HostStatus.vue'
import UsageBars from './UsageBars.vue'

// The single-host layout: one wide card instead of a grid of small ones.
const props = defineProps<{ host: Host; history: CpuHistory | undefined; range: RangeKey }>()
const now = useNow(5000)

const facts = computed(() => {
  const state = props.host.state
  if (props.host.status !== 'up' || state === null) {
    return [props.host.os, `last seen ${ago(props.host.last_seen_at, now.value)}`].filter(Boolean).join(' · ')
  }
  return [props.host.os, `up ${duration(state.uptime_sec)}`, `load ${state.load.map((value) => value.toFixed(2)).join(' · ')}`]
    .filter(Boolean)
    .join(' · ')
})
const running = computed(() => props.host.containers.filter((container) => container.status === 'running').length)
const top = computed(() => {
  const value = props.history ? peak(props.history.points) : null
  return value === null ? '—' : `${Math.round(value)}%`
})
</script>

<template>
  <section class="card hero" aria-labelledby="host-title">
    <div class="head">
      <div>
        <div class="name">
          <h2 id="host-title" class="mono">
            <RouterLink :to="{ name: 'host', params: { id: host.id } }">{{ host.name }}</RouterLink>
          </h2>
          <HostStatus :host="host" />
        </div>
        <span class="muted facts">{{ facts }}</span>
      </div>
      <div class="chips"><HostChips :host="host" interactive /></div>
    </div>
    <div class="body">
      <div class="left">
        <UsageBars :host="host" />
        <div class="muted containers">
          Containers
          <span class="strong">{{ host.status === 'up' ? `${running} / ${host.containers.length} running` : `${host.containers.length} (unknown)` }}</span>
        </div>
      </div>
      <div class="right">
        <div class="caption"><span>CPU, last {{ RANGES[range].short }}</span><span>peak {{ top }}</span></div>
        <div class="plot"><CpuSparkline :history="history" :height="60" :label="`CPU load of ${host.name}, last ${RANGES[range].short}`" /></div>
        <div class="axis"><span>{{ RANGES[range].short }} ago</span><span>now</span></div>
        <RouterLink :to="{ name: 'host', params: { id: host.id } }" class="more">All charts →</RouterLink>
      </div>
    </div>
  </section>
</template>

<style scoped>
.hero {
  padding: 24px;
  display: flex;
  flex-direction: column;
  gap: 20px;
}
.head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}
.name {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 4px;
}
h2 {
  font-size: 18px;
}
h2 a {
  color: var(--text);
}
h2 a:hover {
  color: var(--accent);
}
.facts {
  font-size: 13px;
}
.chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.body {
  display: flex;
  flex-wrap: wrap;
  gap: 32px;
}
.left {
  flex: 1 1 320px;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.containers {
  font-size: 13px;
  padding-top: 4px;
}
.strong {
  color: var(--text);
}
.right {
  flex: 999 1 480px;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.caption,
.axis {
  display: flex;
  justify-content: space-between;
  color: var(--muted);
  font-size: 13px;
}
.axis {
  color: var(--faint);
  font-size: 12px;
}
.plot {
  height: 120px;
  background: var(--inset);
  border-radius: 8px;
}
.more {
  align-self: flex-end;
  font-size: 13px;
  color: var(--accent);
}
</style>
