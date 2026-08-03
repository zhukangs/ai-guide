<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { Message } from '@arco-design/web-vue'
import { ArrowRight, LockKeyhole, ShieldCheck, UserRound } from 'lucide-vue-next'
import { useAuthStore } from '../stores/auth'
const username = ref('admin'), password = ref('AiGuide@2026'), loading = ref(false)
const auth = useAuthStore(), router = useRouter()
async function submit() { loading.value = true; try { await auth.login(username.value, password.value); Message.success('登录成功'); router.replace('/dashboard') } catch (e) { Message.error((e as Error).message) } finally { loading.value = false } }
</script>
<template><div class="login-page"><section class="login-intro"><div class="login-brand"><span class="brand-mark">AI</span><b>智能导购运营后台</b></div><div class="intro-copy"><span class="eyebrow">AI GUIDE OPERATIONS</span><h1>把导购体验，变成<br>可观察、可配置的系统</h1><p>集中管理模型运行状态、Prompt 版本与 H5 交互入口，让每次调整都有记录、有依据。</p><div class="intro-points"><span><ShieldCheck :size="18" />独立后台身份认证</span><span><ShieldCheck :size="18" />全链路操作审计</span></div></div><small>AI Guide Service · Operations Console</small></section><section class="login-panel"><form class="login-form" @submit.prevent="submit"><div class="form-head"><span>管理端登录</span><h2>欢迎回来</h2><p>请输入管理员账号进入工作台</p></div><label>管理员账号<div class="input-wrap"><UserRound :size="18" /><input v-model="username" autocomplete="username" placeholder="请输入账号"></div></label><label>登录密码<div class="input-wrap"><LockKeyhole :size="18" /><input v-model="password" type="password" autocomplete="current-password" placeholder="请输入密码"></div></label><button class="login-button" :disabled="loading"><span>{{ loading ? '正在验证...' : '登录工作台' }}</span><ArrowRight :size="18" /></button><p class="security-tip">登录即代表本次操作将被记录至安全审计日志</p></form></section></div></template>

