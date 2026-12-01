<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { api, ApiError } from '@/api/client'
import type { Command, Container, ContainerUpdate } from '@/api/types'
import { ago } from '@/lib/format'
import { renderMarkdown } from '@/lib/markdown'
import { useNow } from '@/lib/now'
import { isActive, versionLabel } from '@/lib/updates'
import CommandLog from './CommandLog.vue'
import ModalDialog from './ModalDialog.vue'

const props = defineProps<{ container: Container }>()
const emit = defineEmits<{ close: []; changed: [] }>()
const now = useNow(5000)

const POLL_MS = 2000

const info = ref<ContainerUpdate | null>(null)
/** The command on screen: started here, or found running when the dialog opened. */
const command = ref<Command | null>(null)
const error = ref<string | null>(null)
const busy = ref(false)
const confirming = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let unmounted = false

const active = computed(() => command.value !== null && isActive(command.value))
const canUpdate = computed(() => info.value?.can_update === true && !active.value)
const checked = computed(() => {
  const current = info.value
  if (current === null) return ''
  const state = current.update_available === true ? null : current.update_available === false ? 'Up to date' : 'Not checked'
  return [state, current.checked_at === null ? null : `checked ${ago(current.checked_at, now.value)}`].filter(Boolean).join(' · ')
})
const note = computed(() => {
  if (info.value === null) return null
  if (confirming.value) {
    return 'This starts the previous version again. A service that keeps a copy of its data from before the update is restored from that copy: anything written since the update may be lost.'
  }
  if (active.value) {
    return command.value?.container_name === props.container.name ? null : 'Another command is running on this host. Wait until it finishes.'
  }
  return info.value.can_update ? null : info.value.blocked_by
})

/** An update recreates the container; the API answers with the one that replaced it. */
function containerId(): number {
  return info.value?.container.id ?? props.container.id
}

function message(caught: unknown): string {
  return caught instanceof ApiError ? caught.message : 'Unexpected error.'
}

async function load(): Promise<void> {
  try {
    info.value = await api.containerUpdate(containerId())
    if (info.value.active_command) track(info.value.active_command)
  } catch (caught) {
    error.value = message(caught)
  }
}

function track(next: Command): void {
  const wasActive = active.value
  command.value = next
  clearTimeout(timer)
  // Closing the dialog only stops watching: the agent carries on.
  if (unmounted) return
  if (isActive(next)) {
    timer = setTimeout(poll, POLL_MS)
  } else if (wasActive) {
    if (next.status === 'succeeded') emit('changed')
    // Versions, the rollback offer and the reasons may all have changed.
    void load()
  }
}

async function poll(): Promise<void> {
  if (command.value === null) return
  try {
    const next = await api.command(command.value.id)
    error.value = null
    track(next)
  } catch (caught) {
    // A lost request is not a lost command: keep asking.
    error.value = message(caught)
    if (!unmounted) timer = setTimeout(poll, POLL_MS)
  }
}

async function start(type: Command['type']): Promise<void> {
  busy.value = true
  error.value = null
  try {
    track(await (type === 'update' ? api.startUpdate : api.startRollback)(containerId()))
  } catch (caught) {
    error.value = message(caught)
    // A refusal usually means the state on screen is out of date.
    void load()
  } finally {
    busy.value = false
    confirming.value = false
  }
}

void load()
onBeforeUnmount(() => {
  unmounted = true
  clearTimeout(timer)
})
</script>

<template>
  <ModalDialog :title="container.name" :subtitle="container.image" @close="emit('close')">
    <p v-if="info === null" class="muted" :class="{ problem: error }">{{ error ?? 'Loading…' }}</p>

    <template v-else>
      <section class="versions" aria-label="Versions">
        <div class="version">
          <span class="label">Current version</span>
          <span class="mono value">{{ versionLabel(info.current) }}</span>
        </div>
        <span class="arrow" aria-hidden="true">→</span>
        <div class="version">
          <span class="label">New version</span>
          <span class="mono value" :class="{ fresh: info.next !== null }">{{ versionLabel(info.next) }}</span>
        </div>
        <p v-if="checked" class="muted small wide">{{ checked }}</p>
        <p v-if="info.check_error" class="problem small wide">Last check failed: {{ info.check_error }}</p>
      </section>

      <section v-if="command" aria-label="Progress">
        <CommandLog :command="command" />
      </section>
      <section v-else-if="info.last_command" class="last">
        <h3>Last time</h3>
        <CommandLog :command="info.last_command" collapsed />
      </section>

      <section v-if="info.next !== null || info.changes.releases.length > 0" class="changes">
        <div class="changes-head">
          <h3>What's new</h3>
          <a v-if="info.changes.url" :href="info.changes.url" target="_blank" rel="noopener noreferrer">All releases on GitHub →</a>
        </div>
        <p v-if="info.changes.match === 'latest'" class="hint">
          The exact versions are unknown. This is the newest release of the project; it may not be the one that will be installed.
        </p>
        <p v-if="info.changes.error" class="problem small">Release notes could not be loaded: {{ info.changes.error }}</p>
        <p v-if="info.changes.releases.length === 0" class="muted">No release notes found for this image.</p>
        <article v-for="release in info.changes.releases" :key="release.tag" class="release">
          <div class="release-head">
            <h4 class="mono">{{ release.name || release.tag }}</h4>
            <span v-if="release.published_at" class="muted small">{{ release.published_at.slice(0, 10) }}</span>
            <a :href="release.url" target="_blank" rel="noopener noreferrer">View on GitHub →</a>
          </div>
          <!-- renderMarkdown escapes all HTML before it adds its own tags, so v-html is safe here. -->
          <div class="notes" v-html="renderMarkdown(release.body)"></div>
        </article>
      </section>
    </template>

    <template #footer>
      <p v-if="note" class="note" :class="{ warn: confirming }">{{ note }}</p>
      <p v-if="error && info" class="problem note" role="alert">{{ error }}</p>
      <div class="buttons">
        <template v-if="confirming">
          <button type="button" class="control" @click="confirming = false">Keep current version</button>
          <button type="button" class="control danger" :disabled="busy" @click="start('rollback')">Roll back</button>
        </template>
        <template v-else>
          <button v-if="info?.can_rollback && !active" type="button" class="control" @click="confirming = true">
            Roll back to previous version
          </button>
          <span class="spacer"></span>
          <button type="button" class="control" @click="emit('close')">{{ command ? 'Close' : 'Cancel' }}</button>
          <button v-if="info?.update_available !== false" type="button" class="control primary" :disabled="!canUpdate || busy" @click="start('update')">
            Update
          </button>
        </template>
      </div>
    </template>
  </ModalDialog>
</template>

<style scoped>
section {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
h3 {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
}
.small {
  font-size: 12px;
}
.problem {
  color: #ff9a9e;
}
.versions {
  flex-direction: row;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
  padding: 14px 16px;
  background: var(--inset);
  border-radius: 10px;
}
.version {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}
.label {
  color: var(--muted);
  font-size: 12px;
}
.value {
  font-size: 18px;
  overflow-wrap: anywhere;
}
.value.fresh {
  color: var(--ok);
}
.arrow {
  color: var(--muted);
  font-size: 18px;
}
.wide {
  flex: 1 1 100%;
}
.changes-head,
.release-head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 4px 12px;
}
.release-head {
  justify-content: flex-start;
}
.changes-head a,
.release-head a {
  color: var(--accent);
  font-size: 13px;
}
.release-head a {
  margin-left: auto;
}
.hint {
  padding: 10px 12px;
  background: #3a2a10;
  color: #ffc266;
  border-radius: 8px;
  font-size: 13px;
}
.release {
  padding-top: 12px;
  border-top: 1px solid var(--border);
}
h4 {
  margin: 0;
  font-size: 14px;
}
.notes {
  margin-top: 8px;
  color: var(--text-2);
  font-size: 13px;
  overflow-wrap: anywhere;
}
.notes :deep(p),
.notes :deep(ul),
.notes :deep(pre) {
  margin: 0 0 8px;
}
.notes :deep(h4),
.notes :deep(h5),
.notes :deep(h6) {
  margin: 12px 0 6px;
  color: var(--text);
  font-size: 13px;
  font-weight: 600;
}
.notes :deep(ul) {
  padding-left: 20px;
}
.notes :deep(a) {
  color: var(--accent);
}
.notes :deep(code) {
  font-family: var(--mono);
  font-size: 12px;
}
.notes :deep(:not(pre) > code) {
  padding: 1px 5px;
  background: var(--inset);
  border-radius: 4px;
}
.notes :deep(pre) {
  padding: 10px 12px;
  background: var(--inset);
  border-radius: 8px;
  overflow-x: auto;
}
.note {
  margin-bottom: 12px;
  color: var(--muted);
  font-size: 13px;
}
.note.warn {
  color: #ffc266;
}
.buttons {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}
.spacer {
  flex: 1 1 auto;
}
.control.primary {
  background: var(--accent);
  border-color: var(--accent);
  color: #0b1220;
  font-weight: 600;
}
.control.danger {
  border-color: var(--crit);
  color: #ff9a9e;
}
</style>
