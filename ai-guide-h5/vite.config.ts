import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const port = Number(env.VITE_PORT) || 5500

  return {
    plugins: [vue()],
    server: {
      host: '0.0.0.0',
      port,
      proxy: {
        '/ai': {
          target: env.VITE_DEV_PROXY_TARGET || 'http://ai-guide.test',
          changeOrigin: true,
        },
      },
    },
  }
})
