<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import type { Host } from '@/api/types'
import {
  groupRows,
  isCompletedJob,
  matchesFilter,
  matchesSearch,
  sortRows,
  statusColor,
  statusLabel,
  toRows,
  type Filter,
  type Row,
} from '@/lib/containers'
import { megabytes, percent, plural, shortImage, since } from '@/lib/format'
import { iconFor } from '@/lib/icons'
import { useNow } from '@/lib/now'
import UpdateDialog from './UpdateDialog.vue'

const props = defineProps<{ hosts: Host[] }>()
/** An update or rollback succeeded: the owner of the data should reload it. */
const emit = defineEmits<{ changed: [] }>()
const now = useNow(5000)

const filter = ref<Filter>('all')
const query = ref('')
const hostFilter = ref('all')
const grouped = ref(true)
const collapsed = reactive(new Set<string>())
/** The container whose update dialog is open. */
const selected = ref<Row | null>(null)

const multi = computed(() => props.hosts.length > 1)
const scoped = computed(() =>
  toRows(props.hosts).filter((row) => !multi.value || hostFilter.value === 'all' || row.hostName === hostFilter.value),
)
const tabs = computed(() =>
  (
    [
      ['all', 'All'],
      ['running', 'Running'],
      ['problems', 'Problems'],
      ['updates', 'Update available'],
    ] as [Filter, string][]
  ).map(([id, label]) => ({ id, label, count: scoped.value.filter((row) => matchesFilter(row, id)).length })),
)
const visible = computed(() =>
  sortRows(scoped.value.filter((row) => matchesFilter(row, filter.value) && matchesSearch(row, query.value))),
)
const groups = computed(() => groupRows(visible.value, scoped.value))

function toggle(key: string): void {
  if (collapsed.has(key)) collapsed.delete(key)
  else collapsed.add(key)
}

function uptime(row: Row): string {
  if (row.stale) return '—'
  if (row.status === 'running') return since(row.started_at, now.value)
  return row.finished_at === null ? '—' : `${since(row.finished_at, now.value)} ago`
}

// null: built locally, pinned by digest, or the registry has not answered yet.
function noUpdate(row: Row): string {
  return row.update_available === false ? 'Up to date' : 'Not checked'
}
</script>

<template>
  <section class="card table" aria-labelledby="ct-title">
    <div class="toolbar">
      <div class="group">
        <h2 id="ct-title">Containers</h2>
        <div class="tabs">
          <button
            v-for="tab in tabs"
            :key="tab.id"
            type="button"
            class="toggle"
            :aria-pressed="filter === tab.id"
            @click="filter = tab.id"
          >
            {{ tab.label }} <span class="mono count">{{ tab.count }}</span>
          </button>
        </div>
      </div>
      <div class="group">
        <button type="button" class="toggle tall" :aria-pressed="grouped" @click="grouped = !grouped">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M4 5h16 M4 5v4h16V5 M7 13h13 M7 17h13 M4 13v4" />
          </svg>
          Group by project
        </button>
        <template v-if="multi">
          <label for="ct-host" class="sr-only">Filter by host</label>
          <select id="ct-host" v-model="hostFilter" class="control dark">
            <option value="all">All hosts</option>
            <option v-for="host in hosts" :key="host.id" :value="host.name">{{ host.name }}</option>
          </select>
        </template>
        <div class="search">
          <label for="ct-search" class="sr-only">Search containers</label>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#9BA3AF" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <circle cx="11" cy="11" r="7" />
            <path d="M20 20l-3.5-3.5" />
          </svg>
          <input
            id="ct-search"
            v-model="query"
            type="search"
            class="control dark"
            :placeholder="multi ? 'Search name, host, image' : 'Search name or image'"
          />
        </div>
      </div>
    </div>

    <div class="scroll">
      <div class="grid" :class="{ multi }">
        <div class="cols header">
          <span>Name</span>
          <span v-if="multi">Host</span>
          <span>Image</span>
          <span>Status</span>
          <span class="num">CPU</span>
          <span class="num">Memory</span>
          <span class="num">Uptime</span>
          <span>Image update</span>
        </div>

        <template v-for="group in grouped ? groups : [null]" :key="group?.key ?? 'flat'">
          <button
            v-if="group"
            type="button"
            class="project"
            :aria-expanded="!collapsed.has(group.key)"
            @click="toggle(group.key)"
          >
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#9BA3AF" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" class="chevron" :class="{ open: !collapsed.has(group.key) }">
              <path d="M9 6l6 6-6 6" />
            </svg>
            <span class="project-name">{{ group.project ?? 'Standalone' }}</span>
            <span class="mono how">{{ group.project ? `compose · ${group.project}` : 'docker run · no compose project' }}</span>
            <span v-if="multi" class="mono host-tag">{{ group.hostName }}</span>
            <span class="spacer"></span>
            <span class="muted">{{ group.running }} / {{ group.total }} running</span>
            <span class="mono usage">CPU {{ percent(group.cpuPct, 1) }}</span>
            <span class="mono usage">RAM {{ megabytes(group.memMb) }}</span>
            <span v-if="group.problems > 0" class="chip crit">{{ plural(group.problems, 'problem') }}</span>
            <span v-if="group.updates > 0" class="chip warn">{{ plural(group.updates, 'update') }}</span>
          </button>

          <template v-if="!group || !collapsed.has(group.key)">
            <div v-for="row in group ? group.rows : visible" :key="row.id" class="cols row" :class="{ nested: !!group, stale: row.stale }">
              <div class="name">
                <span class="icon" :style="{ background: iconFor(row.name, row.image).background, color: iconFor(row.name, row.image).color }">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path :d="iconFor(row.name, row.image).path" />
                  </svg>
                </span>
                <div class="name-text">
                  <span class="strong" :title="row.name">{{ row.service ?? row.name }}</span>
                  <span v-if="!group" class="muted small">{{ row.project ?? 'Standalone' }}</span>
                  <span v-else-if="row.service && row.service !== row.name" class="muted small" :title="row.name">{{ row.name }}</span>
                </div>
              </div>
              <span v-if="multi" class="mono small host">{{ row.hostName }}</span>
              <span class="mono small muted clip" :title="row.image">{{ shortImage(row.image) }}</span>
              <span class="status"><span class="dot" :style="{ background: statusColor(row) }"></span>{{ statusLabel(row) }}</span>
              <span class="mono small num">{{ row.stale ? '—' : percent(row.cpu_pct, 1) }}</span>
              <span class="mono small num">{{ row.stale ? '—' : megabytes(row.mem_mb) }}</span>
              <span class="mono small num muted">{{ uptime(row) }}</span>
              <span class="update">
                <!-- Also for a container that cannot be updated from here: the dialog says what is new and why not. -->
                <span v-if="isCompletedJob(row)" class="chip quiet" title="Ran once and exited; it gets a new image when its stack is deployed">One-off job</span>
                <button v-else-if="row.update_available === true" type="button" class="chip warn" :title="`What is new in ${row.name}`" @click="selected = row">
                  Update
                </button>
                <span v-else class="chip quiet">{{ noUpdate(row) }}</span>
                <button v-if="row.rollback_available" type="button" class="chip quiet" :title="`Return ${row.name} to its previous version`" @click="selected = row">
                  Roll back
                </button>
              </span>
            </div>
          </template>
        </template>

        <div v-if="visible.length === 0" class="empty">
          {{ scoped.length === 0 ? 'No containers reported yet.' : 'No containers match this filter.' }}
        </div>
      </div>
    </div>

    <UpdateDialog v-if="selected" :container="selected" @close="selected = null" @changed="emit('changed')" />
  </section>
</template>

<style scoped>
.table {
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.toolbar,
.group,
.tabs {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
}
.toolbar {
  justify-content: space-between;
  gap: 12px;
}
.group {
  gap: 8px 16px;
}
.tabs {
  gap: 6px;
}
h2 {
  font-size: 16px;
  font-weight: 600;
}
.count {
  opacity: 0.8;
}
.tall {
  height: 40px;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  border-color: var(--border-strong);
}
.dark {
  background: var(--bg);
  font-size: 13px;
}
.search {
  position: relative;
  width: 280px;
  max-width: 100%;
}
.search svg {
  position: absolute;
  left: 12px;
  top: 12px;
}
.search input {
  width: 100%;
  padding-left: 36px;
}
.scroll {
  overflow-x: auto;
}
.grid {
  min-width: 960px;
  display: flex;
  flex-direction: column;
  --cols: minmax(0, 2fr) minmax(0, 2.6fr) minmax(0, 1.4fr) 80px 96px 104px minmax(0, 1.3fr);
}
.grid.multi {
  --cols: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 2.2fr) minmax(0, 1.4fr) 80px 96px 104px minmax(0, 1.3fr);
}
.cols {
  display: grid;
  grid-template-columns: var(--cols);
  gap: 12px;
  align-items: center;
}
.header {
  padding: 0 12px 10px;
  color: var(--muted);
  font-size: 12px;
  font-weight: 500;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}
.num {
  text-align: right;
}
.project {
  width: 100%;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px 14px;
  margin-top: 12px;
  padding: 12px 14px;
  background: var(--surface-2);
  border: 1px solid #2a303c;
  border-radius: 10px;
  color: var(--text);
  text-align: left;
  cursor: pointer;
  font-size: 13px;
}
.chevron {
  flex: none;
  transition: transform 0.15s;
}
.chevron.open {
  transform: rotate(90deg);
}
.project-name {
  font-size: 15px;
  font-weight: 600;
}
.how {
  font-size: 12px;
  color: var(--muted);
}
.host-tag {
  padding: 2px 8px;
  border: 1px solid var(--border-strong);
  border-radius: 6px;
  font-size: 12px;
  color: var(--text-2);
}
.usage {
  font-size: 12px;
  color: var(--text-2);
}
.spacer {
  flex: 1 1 auto;
}
.row {
  padding: 12px;
  border-top: 1px solid var(--border);
}
.row.nested {
  padding: 10px 12px 10px 36px;
  border-top: 0;
  border-bottom: 1px solid var(--border);
}
.row.stale {
  opacity: 0.7;
}
.name {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}
.icon {
  flex: none;
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
}
.name-text {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.name-text span,
.clip {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.strong {
  font-weight: 500;
}
.small {
  font-size: 12px;
}
.host {
  color: var(--text-2);
}
.status {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
.dot {
  flex: none;
  width: 8px;
  height: 8px;
  border-radius: 50%;
}
.update {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.empty {
  padding: 32px 12px;
  border-top: 1px solid var(--border);
  color: var(--muted);
  text-align: center;
}
</style>
