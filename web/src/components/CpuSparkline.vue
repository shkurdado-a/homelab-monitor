<script setup lang="ts">
import { computed } from 'vue'
import { sparklinePoints } from '@/lib/sparkline'
import type { CpuHistory } from '@/stores/dashboard'

const props = defineProps<{ history: CpuHistory | undefined; height: number; label: string }>()

const points = computed(() =>
  props.history ? sparklinePoints(props.history.points, props.history.from, props.history.to, 240, props.height) : '',
)
</script>

<template>
  <svg
    v-if="history && history.points.length > 1"
    :viewBox="`0 0 240 ${height}`"
    preserveAspectRatio="none"
    role="img"
    :aria-label="label"
    class="spark"
  >
    <polyline :points="points" fill="none" stroke="var(--accent)" stroke-width="1.6" vector-effect="non-scaling-stroke" />
  </svg>
  <div v-else class="empty">No history for this period yet</div>
</template>

<style scoped>
.spark {
  width: 100%;
  height: 100%;
  display: block;
}
.empty {
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px dashed var(--border-strong);
  border-radius: 8px;
  color: var(--muted);
  font-size: 12px;
}
</style>
