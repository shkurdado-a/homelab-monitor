<script setup lang="ts">
import type { Host } from '@/api/types'

defineProps<{ host: Host }>()

const LABEL = { up: 'Online', down: 'Offline', pending: 'Waiting for agent' } as const
const TONE = { up: 'ok', down: 'crit', pending: 'quiet' } as const
</script>

<template>
  <span class="chip" :class="TONE[host.status]">{{ LABEL[host.status] }}</span>
</template>
