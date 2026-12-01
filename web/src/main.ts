import { createPinia } from 'pinia'
import { createApp } from 'vue'
import { setUnauthorizedHandler } from '@/api/client'
import App from './App.vue'
import { router } from './router'
import { useAuthStore } from './stores/auth'
import './styles.css'

const app = createApp(App)
app.use(createPinia())
app.use(router)

// The session ended while the page was open: back to the login form, and
// then to where the user was.
setUnauthorizedHandler(() => {
  useAuthStore().expire()
  const current = router.currentRoute.value
  if (current.name !== 'login') {
    void router.replace({ name: 'login', query: current.fullPath === '/' ? {} : { next: current.fullPath } })
  }
})

app.mount('#app')
