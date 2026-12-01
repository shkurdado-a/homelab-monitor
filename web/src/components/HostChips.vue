<script setup lang="ts">
import { computed } from 'vue'
import type { Host } from '@/api/types'
import { plural } from '@/lib/format'

const props = defineProps<{ host: Host }>()

const updates = computed(() => {
  const pending = props.host.state?.pending_updates
  if (props.host.status !== 'up' || pending === null || pending === undefined) return { text: 'No data', tone: 'quiet' }
  return pending > 0 ? { text: plural(pending, 'package update'), tone: 'warn' } : { text: 'Packages up to date', tone: 'ok' }
})
</script>

<template>
  <span class="chip" :class="updates.tone">{{ updates.text }}</span>
  <span v-if="host.status === 'up' && host.state?.reboot_required" class="chip crit">Reboot required</span>
</template>
