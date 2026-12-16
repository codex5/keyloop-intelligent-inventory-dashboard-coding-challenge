<script setup>
import { ref } from 'vue'
import { api, tokenStore } from '../api'

defineProps({ message: { type: String, default: '' } })
const emit = defineEmits(['signed-in'])

const DEMO_PASSWORD = 'demo-password-123'
const demoUsers = [
  { email: 'manager@northside.example', label: 'Northside manager' },
  { email: 'manager@riverside.example', label: 'Riverside manager' },
  { email: 'admin@group.example', label: 'Group admin (all dealerships)' },
]

const email = ref('')
const password = ref('')
const error = ref('')
const busy = ref(false)

async function submit() {
  error.value = ''
  busy.value = true
  try {
    const res = await api.login(email.value, password.value)
    tokenStore.set(res.access_token)
    emit('signed-in', res.user)
  } catch (e) {
    error.value = e.message
    password.value = ''
  } finally {
    busy.value = false
  }
}

function useDemo(u) {
  email.value = u.email
  password.value = DEMO_PASSWORD
}
</script>

<template>
  <section class="login-page">
    <form class="card login" @submit.prevent="submit">
      <h1>Smart Inventory</h1>
      <span class="note">Sign in to see your dealership's stock.</span>
      <p v-if="message" class="note info" data-test="message">{{ message }}</p>
      <label>Email <input v-model="email" type="email" autocomplete="username" required data-test="email" /></label>
      <label>Password <input v-model="password" type="password" autocomplete="current-password" required data-test="password" /></label>
      <div class="err" data-test="error">{{ error }}</div>
      <button class="primary" :disabled="busy" data-test="submit">Sign in</button>
      <div class="demo">
        Demo users (local seed data, password <code>{{ DEMO_PASSWORD }}</code>):<br />
        <button v-for="u in demoUsers" :key="u.email" type="button" @click="useDemo(u)">{{ u.label }}</button>
      </div>
    </form>
  </section>
</template>

<style scoped>
.login-page { min-height:100vh; display:flex; align-items:center; justify-content:center; }
.login { padding:28px; width:min(380px, 92vw); display:flex; flex-direction:column; gap:12px; border-radius:12px; }
.login h1 { margin:0; font-size:20px; }
.info { margin:0; }
.demo { font-size:12px; color:var(--muted); border-top:1px solid var(--line); padding-top:10px; }
.demo button { font-size:12px; padding:2px 6px; margin:2px 4px 2px 0; }
</style>
