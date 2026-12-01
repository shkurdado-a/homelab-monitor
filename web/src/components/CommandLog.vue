<script setup lang="ts">
import { computed } from 'vue'
import type { Command } from '@/api/types'
import { ago } from '@/lib/format'
import { useNow } from '@/lib/now'
import { COMMAND_STATUS, commandProgress, commandTitle, isActive } from '@/lib/updates'

// One update or rollback: what it is, how it went, and the agent's log.
const props = defineProps<{ command: Command; collapsed?: boolean }>()
const now = useNow(1000)

const status = computed(() => COMMAND_STATUS[props.command.status])
const progress = computed(() => commandProgress(props.command, now.value))
const when = computed(() => (isActive(props.command) ? '' : ago(props.command.finished_at, now.value)))
// A failed command keeps the step it stopped at.
const failedAt = computed(() => (props.command.status === 'failed' && props.command.step ? `Stopped at: ${props.command.step}` : null))
</script>

<template>
  <div class="command">
    <div class="line">
      <span class="chip" :class="status.tone" role="status">{{ status.text }}{{ isActive(command) ? '…' : '' }}</span>
      <span class="what">{{ commandTitle(command) }}</span>
      <span class="muted when">{{ when }}</span>
    </div>
    <div v-if="progress" class="progress">
      <span class="bar" :class="{ stalled: progress.silent }" aria-hidden="true"></span>
      <span>{{ progress.text }}</span>
      <span v-if="progress.silent" class="problem">{{ progress.silent }}</span>
    </div>
    <p v-else-if="failedAt" class="muted stopped">{{ failedAt }}</p>
    <details v-if="command.output" :open="!collapsed">
      <summary>Log</summary>
      <pre class="mono">{{ command.output }}</pre>
    </details>
  </div>
</template>

<style scoped>
.command {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px 10px;
}
.what {
  font-weight: 500;
  overflow-wrap: anywhere;
}
.when {
  font-size: 12px;
}
.progress {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
}
.stopped {
  margin: 0;
  font-size: 13px;
}
.problem {
  color: var(--crit);
}
/* Indeterminate: the agent reports steps, not percentages. */
.bar {
  position: relative;
  height: 3px;
  overflow: hidden;
  background: var(--inset);
  border-radius: 2px;
}
.bar::after {
  content: '';
  position: absolute;
  inset: 0 70% 0 0;
  background: var(--accent);
  border-radius: 2px;
  animation: slide 1.4s ease-in-out infinite alternate;
}
.bar.stalled::after {
  background: var(--warn);
  animation: none;
}
@keyframes slide {
  to {
    transform: translateX(233%);
  }
}
@media (prefers-reduced-motion: reduce) {
  .bar::after {
    animation: none;
  }
}
summary {
  width: fit-content;
  color: var(--muted);
  font-size: 13px;
  cursor: pointer;
}
pre {
  margin: 8px 0 0;
  padding: 12px 14px;
  max-height: 260px;
  overflow: auto;
  background: var(--inset);
  border-radius: 8px;
  font-size: 12px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
