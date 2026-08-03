import { defineStore } from 'pinia'
import { request, token, type Admin } from '../api'

export const useAuthStore = defineStore('auth', {
  state: () => ({ admin: null as Admin | null }),
  actions: {
    async login(username: string, password: string) {
      const data = await request<{ access_token: string; admin: Admin }>('/auth/login', { method: 'POST', body: JSON.stringify({ username, password }) })
      token.set(data.access_token); this.admin = data.admin
    },
    async restore() {
      if (!token.get()) return false
      try { this.admin = (await request<{ admin: Admin }>('/auth/me')).admin; return true } catch { return false }
    },
    logout() { token.clear(); this.admin = null },
  },
})

