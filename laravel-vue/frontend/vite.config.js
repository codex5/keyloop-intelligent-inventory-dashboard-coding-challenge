import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// In development the Vue dev server proxies API calls to Laravel (php artisan serve).
const api = process.env.VITE_API_PROXY ?? 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [vue()],
  server: {
    proxy: { '/api': api, '/health': api },
  },
  test: {
    environment: 'jsdom',
  },
})
