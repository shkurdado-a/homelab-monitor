<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { ago } from '@/lib/format'
import { useNow } from '@/lib/now'
import { useAuthStore } from '@/stores/auth'
import { useDashboardStore } from '@/stores/dashboard'

const auth = useAuthStore()
const dashboard = useDashboardStore()
const router = useRouter()
const now = useNow()

// "Live" only while refreshes succeed and the data is fresher than two
// refresh periods.
const live = computed(
  () => dashboard.error === null && dashboard.loadedAt !== null && now.value - dashboard.loadedAt < 75_000,
)
const updated = computed(() =>
  dashboard.loadedAt === null ? 'loading…' : `updated ${ago(new Date(dashboard.loadedAt).toISOString(), now.value)}`,
)

async function signOut(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <header class="bar">
    <div class="left">
      <RouterLink :to="{ name: 'dashboard' }" class="brand">
        <svg width="28" height="28" viewBox="0 0 28 28" fill="none" aria-hidden="true">
          <rect x="1" y="1" width="26" height="26" rx="7" stroke="#6AA8FF" stroke-width="1.5" />
          <polyline points="6,15 10,15 12,9 16,19 18,13 22,13" stroke="#6AA8FF" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <span>Homelab Monitor</span>
      </RouterLink>
      <nav aria-label="Main">
        <RouterLink :to="{ name: 'dashboard' }" class="nav" exact-active-class="current">Dashboard</RouterLink>
        <!-- Other applications behind the same nginx, not routes of this one. -->
        <a class="nav" href="/grafana/">Grafana</a>
        <a class="nav" href="/horizon">Queues</a>
      </nav>
    </div>
    <div class="right">
      <span class="status" role="status">
        <span class="dot" :class="{ live }"></span>{{ live ? 'Live' : 'Stale' }} · {{ updated }}
      </span>
      <span class="muted email">{{ auth.user?.email }}</span>
      <button type="button" class="signout" @click="signOut">Sign out</button>
    </div>
  </header>
</template>

<style scoped>
.bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding-bottom: 16px;
  border-bottom: 1px solid var(--border);
}
.left,
.right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
}
.left {
  gap: 28px;
}
.right {
  gap: 16px;
  font-size: 13px;
}
.brand {
  display: flex;
  align-items: center;
  gap: 10px;
  color: var(--text);
  font-size: 16px;
  font-weight: 600;
  letter-spacing: -0.01em;
}
nav {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.nav {
  padding: 8px 12px;
  border-radius: 8px;
}
.nav.current {
  background: #1c212b;
  color: var(--text);
  font-weight: 500;
}
.status {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--muted);
}
.dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--warn);
}
.dot.live {
  background: var(--ok);
}
.signout {
  padding: 6px 10px;
  background: transparent;
  color: var(--muted);
  border: 1px solid var(--border-active);
  border-radius: 999px;
  font-size: 12px;
  cursor: pointer;
}
.signout:hover {
  color: var(--text);
}
@media (max-width: 640px) {
  .email {
    display: none;
  }
}
</style>
