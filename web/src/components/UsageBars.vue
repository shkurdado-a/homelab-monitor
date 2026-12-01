<script setup lang="ts">
import { computed } from 'vue'
import type { Host } from '@/api/types'
import { loadColor, tempColor } from '@/lib/format'

const props = defineProps<{ host: Host; compact?: boolean }>()

interface Bar {
  label: string
  short: string
  width: string
  color: string
  text: string
}

const bars = computed<Bar[]>(() => {
  const state = props.host.status === 'up' ? props.host.state : null
  const pct = (label: string, short: string, value: number | null | undefined): Bar =>
    value === null || value === undefined
      ? { label, short, width: '0%', color: 'var(--border)', text: '—' }
      : { label, short, width: `${Math.min(100, value)}%`, color: loadColor(value), text: `${Math.round(value)}%` }

  // The fullest disk is the one that matters; the host page shows them all.
  const disk = state?.disks.reduce<{ mount: string; used_pct: number } | null>(
    (worst, candidate) => (worst === null || candidate.used_pct > worst.used_pct ? candidate : worst),
    null,
  )
  const temp = state?.cpu_temp_c ?? null

  const list = [
    pct('CPU', 'CPU', state?.cpu_pct),
    pct('Memory', 'RAM', state?.mem_pct),
    pct(disk ? `Disk ${disk.mount}` : 'Disk', 'Disk', disk?.used_pct),
  ]
  // Many machines (VMs, most x86 desktops in a container) expose no sensor.
  if (temp !== null || state === null) {
    list.push(
      temp === null
        ? { label: 'Temperature', short: 'Temp', width: '0%', color: 'var(--border)', text: '—' }
        : { label: 'Temperature', short: 'Temp', width: `${Math.min(100, temp)}%`, color: tempColor(temp), text: `${Math.round(temp)} °C` },
    )
  }
  return list
})
</script>

<template>
  <div class="bars" :class="{ compact }">
    <div v-for="bar in bars" :key="bar.short" class="row">
      <span class="label" :title="bar.label">{{ compact ? bar.short : bar.label }}</span>
      <div class="track"><div class="fill" :style="{ width: bar.width, background: bar.color }"></div></div>
      <span class="text mono">{{ bar.text }}</span>
    </div>
  </div>
</template>

<style scoped>
.bars {
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.row {
  display: grid;
  grid-template-columns: 96px minmax(0, 1fr) 64px;
  align-items: center;
  gap: 12px;
}
.label {
  color: var(--muted);
  font-size: 13px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.track {
  height: 8px;
  background: var(--border);
  border-radius: 4px;
  overflow: hidden;
}
.fill {
  height: 100%;
  border-radius: 4px;
  transition: width 0.3s;
}
.text {
  text-align: right;
  font-size: 13px;
}
.compact {
  gap: 10px;
}
.compact .row {
  grid-template-columns: 44px minmax(0, 1fr) 56px;
  gap: 10px;
}
.compact .label,
.compact .text {
  font-size: 12px;
}
.compact .track {
  height: 6px;
}
</style>
