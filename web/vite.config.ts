import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
  plugins: [vue()],
  resolve: {
    alias: { '@': new URL('./src', import.meta.url).pathname },
  },
  server: {
    // Development runs in a container behind nginx: the browser talks to
    // nginx, which proxies / here and /api to Laravel. One origin, so the
    // session cookie works exactly as it does in production.
    host: true,
    port: 5173,
    strictPort: true,
    // Reached by whatever name the machine has on the tailnet.
    allowedHosts: true,
  },
  build: {
    // The ECharts chunk is about 510 kB (170 kB gzipped) and loads only on
    // the host page.
    chunkSizeWarningLimit: 600,
    rollupOptions: {
      output: {
        // ECharts is most of the bundle and changes rarely: its own chunk
        // stays cached across releases of the application code.
        manualChunks: (id) => (id.includes('node_modules/echarts') || id.includes('node_modules/zrender') ? 'echarts' : undefined),
      },
    },
  },
  test: {
    environment: 'node',
    include: ['src/**/*.test.ts'],
  },
})
