<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import type { Host } from '@/api/types'
import { ago, duration } from '@/lib/format'
import { useNow } from '@/lib/now'
import type { CpuHistory } from '@/stores/dashboard'
import CpuSparkline from './CpuSparkline.vue'
import HostChips from './HostChips.vue'
import HostStatus from './HostStatus.vue'
import UsageBars from './UsageBars.vue'

const props = defineProps<{ host: Host; history: CpuHistory | undefined }>()
const now = useNow(5000)

const up = computed(() => props.host.status === 'up')
const running = computed(() => props.host.containers.filter((container) => container.status === 'running').length)
</script>

<template>
  <RouterLink :to="{ name: 'host', params: { id: host.id } }" class="card tile">
    <div class="head">
      <div class="title">
        <span class="mono name">{{ host.name }}</span>
        <span class="muted os">{{ host.os ?? 'No report yet' }}</span>
      </div>
      <HostStatus :host="host" />
    </div>
    <UsageBars :host="host" compact />
    <div class="plot">
      <CpuSparkline v-if="up" :history="history" :height="40" :label="`CPU load of ${host.name}`" />
      <div v-else class="offline">No data · last seen {{ ago(host.last_seen_at, now) }}</div>
    </div>
    <div class="foot">
      <span class="muted">Uptime <span class="strong">{{ up && host.state ? duration(host.state.uptime_sec) : '—' }}</span></span>
      <span class="muted">· Containers <span class="strong">{{ up ? `${running} / ${host.containers.length}` : `${host.containers.length} (unknown)` }}</span></span>
      <span class="spacer"></span>
      <HostChips :host="host" />
    </div>
  </RouterLink>
</template>

<style scoped>
.tile {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
  color: var(--text);
  min-width: 0;
}
.tile:hover {
  border-color: var(--border-active);
  color: var(--text);
}
.head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
}
.title {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.name {
  font-size: 15px;
}
.os {
  font-size: 12px;
}
.plot {
  height: 40px;
}
.offline {
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px dashed var(--border-strong);
  border-radius: 8px;
  color: var(--muted);
  font-size: 12px;
}
.foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  padding-top: 12px;
  border-top: 1px solid var(--border);
  font-size: 12px;
}
.strong {
  color: var(--text);
}
.spacer {
  flex: 1 1 auto;
}
</style>
