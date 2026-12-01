import { defineStore } from 'pinia'
import { ref } from 'vue'
import { api, ApiError } from '@/api/client'
import type { User } from '@/api/types'

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  /** false until the first "who am I" request has been answered. */
  const checked = ref(false)

  async function check(): Promise<void> {
    if (checked.value) return
    try {
      user.value = await api.me()
    } catch (error) {
      // 401 is the normal answer for a visitor; anything else (the API is
      // down) also ends at the login page, which will show the real error.
      if (!(error instanceof ApiError)) throw error
      user.value = null
    }
    checked.value = true
  }

  async function login(email: string, password: string): Promise<void> {
    user.value = await api.login(email, password)
    checked.value = true
  }

  async function logout(): Promise<void> {
    await api.logout().catch(() => undefined)
    user.value = null
  }

  function expire(): void {
    user.value = null
  }

  return { user, checked, check, login, logout, expire }
})
