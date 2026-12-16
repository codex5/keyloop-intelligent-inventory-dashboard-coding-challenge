<script setup>
import { onMounted, ref } from 'vue'
import { api, setUnauthorizedHandler, tokenStore } from './api'
import LoginView from './components/LoginView.vue'
import DashboardView from './components/DashboardView.vue'

const user = ref(null)
const loginMessage = ref('')
const ready = ref(false)

function signedOut(message) {
  tokenStore.clear()
  user.value = null
  loginMessage.value = message
}

setUnauthorizedHandler(() => signedOut('Your session has ended. Please sign in again.'))

onMounted(async () => {
  if (tokenStore.get()) {
    try {
      user.value = await api.me()
    } catch {
      /* handled by the 401 handler */
    }
  }
  ready.value = true
})

async function logout() {
  try {
    await api.logout()
  } catch {
    /* already signed out on the server */
  }
  signedOut('You have been logged out.')
}
</script>

<template>
  <template v-if="ready">
    <DashboardView v-if="user" :user="user" @logout="logout" />
    <LoginView v-else :message="loginMessage" @signed-in="(u) => { user = u; loginMessage = '' }" />
  </template>
</template>
