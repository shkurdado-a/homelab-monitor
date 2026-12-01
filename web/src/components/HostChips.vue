<script setup lang="ts">
import { computed, ref } from 'vue'
import type { Host } from '@/api/types'
import { plural } from '@/lib/format'
import PackagesDialog from './PackagesDialog.vue'

// `interactive` turns the pending-updates chip into a button that lists the
// packages. Not for chips inside a link, such as a host tile.
const props = defineProps<{ host: Host; interactive?: boolean }>()
const listing = ref(false)

const updates = computed(() => {
  const pending = props.host.state?.pending_updates
  if (props.host.status !== 'up' || pending === null || pending === undefined) return { text: 'No data', tone: 'quiet' }
  return pending > 0 ? { text: plural(pending, 'package update'), tone: 'warn' } : { text: 'Packages up to date', tone: 'ok' }
})
</script>

<template>
  <button v-if="interactive && updates.tone === 'warn'" type="button" class="chip warn" title="Show the packages" @click="listing = true">
    {{ updates.text }}
  </button>
  <span v-else class="chip" :class="updates.tone">{{ updates.text }}</span>
  <span v-if="host.status === 'up' && host.state?.reboot_required" class="chip crit">Reboot required</span>
  <PackagesDialog v-if="listing" :host="host" @close="listing = false" />
</template>
