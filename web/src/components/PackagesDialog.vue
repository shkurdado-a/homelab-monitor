<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import type { Host, HostPackages } from '@/api/types'
import { ago, plural } from '@/lib/format'
import { useNow } from '@/lib/now'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ host: Host }>()
const emit = defineEmits<{ close: [] }>()
const now = useNow(5000)

const info = ref<HostPackages | null>(null)
const error = ref<string | null>(null)
const copied = ref(false)

const command = computed(() => (info.value?.reboot_required ? 'sudo apt full-upgrade && sudo reboot' : 'sudo apt full-upgrade'))
const subtitle = computed(() => {
  if (info.value === null) return props.host.name
  const count = info.value.packages?.length ?? info.value.pending_updates
  return [props.host.name, count === null ? null : plural(count, 'package'), `collected ${ago(info.value.collected_at, now.value)}`]
    .filter(Boolean)
    .join(' · ')
})

async function load(): Promise<void> {
  try {
    info.value = await api.packages(props.host.id)
  } catch (caught) {
    error.value = caught instanceof ApiError ? caught.message : 'Unexpected error.'
  }
}

async function copy(): Promise<void> {
  // The clipboard needs HTTPS or localhost; elsewhere the text can still be selected.
  try {
    await navigator.clipboard.writeText(command.value)
    copied.value = true
  } catch {
    // Nothing to do: the button keeps saying "Copy".
  }
}

void load()
</script>

<template>
  <ModalDialog title="Package updates" :subtitle="subtitle" @close="emit('close')">
    <p v-if="info === null" class="muted" :class="{ problem: error }">{{ error ?? 'Loading…' }}</p>

    <template v-else>
      <p v-if="info.packages === null" class="muted">
        The agent on this host is too old to list packages. Update the agent to see which ones are waiting.
      </p>
      <p v-else-if="info.packages.length === 0" class="muted">No package updates are waiting.</p>
      <div v-else class="scroll">
        <table>
          <thead>
            <tr>
              <th scope="col">Package</th>
              <th scope="col">Current</th>
              <th aria-hidden="true"></th>
              <th scope="col">New</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in info.packages" :key="item.name">
              <td class="mono name">{{ item.name }}</td>
              <td class="mono muted">{{ item.current || 'not installed' }}</td>
              <td class="muted" aria-hidden="true">→</td>
              <td class="mono">{{ item.new }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <section class="manual">
        <p class="muted">
          The monitor does not install OS packages. Run this on the host yourself{{ info.reboot_required ? '; it needs a reboot afterwards' : '' }}:
        </p>
        <div class="code">
          <code class="mono">{{ command }}</code>
          <button type="button" class="toggle" @click="copy">{{ copied ? 'Copied' : 'Copy' }}</button>
        </div>
      </section>
    </template>
  </ModalDialog>
</template>

<style scoped>
.problem {
  color: #ff9a9e;
}
.scroll {
  overflow-x: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
th,
td {
  padding: 8px 12px 8px 0;
  text-align: left;
  border-bottom: 1px solid var(--border);
}
th {
  color: var(--muted);
  font-weight: 500;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.name {
  color: var(--text);
  font-size: 13px;
}
td {
  overflow-wrap: anywhere;
}
.manual {
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 13px;
}
.code {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
  padding: 8px 8px 8px 14px;
  background: var(--inset);
  border-radius: 8px;
}
code {
  user-select: all;
  overflow-wrap: anywhere;
}
</style>
