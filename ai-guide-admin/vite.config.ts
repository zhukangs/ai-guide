import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import Components from 'unplugin-vue-components/vite'
import { ArcoResolver } from 'unplugin-vue-components/resolvers'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const port = Number(env.VITE_PORT) || 5511

  return {
    plugins: [vue(), Components({ resolvers: [ArcoResolver({ sideEffect: false })] })],
    server: {
      port,
      proxy: {
        '/ai': { target: env.VITE_DEV_PROXY_TARGET || 'http://ai-guide.test', changeOrigin: true },
      },
    },
  }
})
