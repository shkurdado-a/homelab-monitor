<script setup lang="ts">
import { computed } from 'vue'
import type { Command } from '@/api/types'
import { ago } from '@/lib/format'
import { useNow } from '@/lib/now'
import { COMMAND_STATUS, commandTitle, isActive } from '@/lib/updates'

// One update or rollback: what it is, how it went, and the agent's log.
const props = defineProps<{ command: Command; collapsed?: boolean }>()
const now = useNow(5000)

const status = computed(() => COMMAND_STATUS[props.command.status])
const when = computed(() =>
  isActive(props.command) ? `requested ${ago(props.command.created_at, now.value)}` : ago(props.command.finished_at, now.value),
)
</script>

<template>
  <div class="command">
    <div class="line">
      <span class="chip" :class="status.tone" role="status">{{ status.text }}{{ isActive(command) ? '…' : '' }}</span>
      <span class="what">{{ commandTitle(command) }}</span>
      <span class="muted when">{{ when }}</span>
    </div>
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
