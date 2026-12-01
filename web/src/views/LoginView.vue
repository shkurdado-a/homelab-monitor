<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()

const email = ref('')
const password = ref('')
const error = ref<string | null>(null)
const busy = ref(false)

async function submit(): Promise<void> {
  busy.value = true
  error.value = null
  try {
    await auth.login(email.value, password.value)
    // Only a path inside this application: never a URL from the query string.
    const next = typeof route.query.next === 'string' && route.query.next.startsWith('/') && !route.query.next.startsWith('//') ? route.query.next : '/'
    await router.replace(next)
  } catch (caught) {
    if (caught instanceof ApiError) {
      error.value =
        caught.status === 429
          ? 'Too many attempts. Wait a minute and try again.'
          : (caught.errors.email?.[0] ?? caught.errors.password?.[0] ?? caught.message)
    } else {
      error.value = 'Unexpected error.'
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="wrap">
    <form class="card form" @submit.prevent="submit">
      <div class="brand">
        <svg width="32" height="32" viewBox="0 0 28 28" fill="none" aria-hidden="true">
          <rect x="1" y="1" width="26" height="26" rx="7" stroke="#6AA8FF" stroke-width="1.5" />
          <polyline points="6,15 10,15 12,9 16,19 18,13 22,13" stroke="#6AA8FF" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        <h1>Homelab Monitor</h1>
      </div>
      <div class="field">
        <label for="email">Email</label>
        <input id="email" v-model="email" type="email" class="control" autocomplete="username" required autofocus />
      </div>
      <div class="field">
        <label for="password">Password</label>
        <input id="password" v-model="password" type="password" class="control" autocomplete="current-password" required />
      </div>
      <p v-if="error" class="banner" role="alert">{{ error }}</p>
      <button type="submit" class="submit" :disabled="busy">{{ busy ? 'Signing in…' : 'Sign in' }}</button>
    </form>
  </main>
</template>

<style scoped>
.wrap {
  min-height: 100vh;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.form {
  width: 100%;
  max-width: 380px;
  padding: 28px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}
.brand {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 4px;
}
h1 {
  font-size: 20px;
  font-weight: 600;
  letter-spacing: -0.01em;
}
.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
label {
  color: var(--muted);
  font-size: 13px;
}
.control {
  height: 44px;
  background: var(--bg);
}
.submit {
  height: 44px;
  border: 0;
  border-radius: 8px;
  background: var(--accent);
  color: #0b1220;
  font-weight: 600;
  cursor: pointer;
}
.submit:disabled {
  opacity: 0.6;
  cursor: default;
}
</style>
