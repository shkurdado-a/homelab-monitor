<script setup lang="ts">
import type { AttentionItem, Severity } from '@/api/types'
import { ago, plural } from '@/lib/format'
import { useNow } from '@/lib/now'

defineProps<{ items: AttentionItem[]; showHost: boolean }>()
const now = useNow(5000)

const LABEL: Record<Severity, string> = { critical: 'Critical', warning: 'Warning', info: 'Info' }
const TONE: Record<Severity, string> = { critical: 'crit', warning: 'warn', info: 'info' }
</script>

<template>
  <section class="card list" aria-labelledby="attn-title">
    <div class="head">
      <h2 id="attn-title">Needs attention</h2>
      <span class="muted count">{{ plural(items.length, 'item') }}</span>
    </div>
    <ul v-if="items.length > 0">
      <li v-for="(item, index) in items" :key="index">
        <span class="chip" :class="TONE[item.severity]">{{ LABEL[item.severity] }}</span>
        <div class="what">
          <div class="title">{{ item.title }}</div>
          <div class="muted detail">{{ item.detail }}</div>
        </div>
        <div class="where">
          <span v-if="showHost" class="mono host">{{ item.host }}</span>
          <span v-if="item.since" class="muted">{{ ago(item.since, now) }}</span>
        </div>
      </li>
    </ul>
    <p v-else class="muted clear">Nothing. Every host reports, no alert is firing, nothing waits for an update.</p>
  </section>
</template>

<style scoped>
.list {
  padding: 20px;
  display: flex;
  flex-direction: column;
  gap: 14px;
}
.head {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 12px;
}
h2 {
  font-size: 16px;
  font-weight: 600;
}
.count {
  font-size: 13px;
}
ul {
  list-style: none;
  margin: 0;
  padding: 0;
}
li {
  display: flex;
  gap: 12px;
  padding: 14px 0;
  border-top: 1px solid var(--border);
}
li:last-child {
  padding-bottom: 0;
}
.chip {
  flex: none;
  align-self: flex-start;
}
.what {
  flex: 1 1 auto;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.title {
  font-weight: 500;
}
.detail {
  font-size: 13px;
  overflow-wrap: anywhere;
}
.where {
  flex: none;
  text-align: right;
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 12px;
}
.host {
  color: var(--text-2);
}
.clear {
  padding-top: 14px;
  border-top: 1px solid var(--border);
}
</style>
