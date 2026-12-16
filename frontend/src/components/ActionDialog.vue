<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../api'
import { ACTION_STATUSES, label } from '../format'

const props = defineProps({
  dealershipId: { type: Number, required: true },
  vehicle: { type: Object, required: true },
  user: { type: Object, required: true },
})
const emit = defineEmits(['close', 'saved'])

const status = ref('PRICE_REDUCTION_PLANNED')
const note = ref('')
const error = ref('')
const busy = ref(false)
const history = ref([])
// One key per dialog: a double-click or a network retry cannot log the action twice.
const idempotencyKey = crypto.randomUUID()

onMounted(async () => {
  history.value = await api.actions(props.dealershipId, props.vehicle.id)
})

async function save() {
  error.value = ''
  busy.value = true
  try {
    await api.logAction(props.dealershipId, props.vehicle.id, { status: status.value, note: note.value || null }, idempotencyKey)
    emit('saved')
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="backdrop" @click.self="emit('close')">
    <form class="card dialog" @submit.prevent="save">
      <h3>{{ vehicle.year }} {{ vehicle.make }} {{ vehicle.model }}, {{ vehicle.days_in_stock }} days in stock</h3>
      <label>Action
        <select v-model="status" data-test="status">
          <option v-for="s in ACTION_STATUSES" :key="s" :value="s">{{ label(s) }}</option>
        </select>
      </label>
      <label>Note <textarea v-model="note" rows="3" maxlength="2000" data-test="note" /></label>
      <span class="note">Will be logged as {{ user.email }}</span>
      <div class="err">{{ error }}</div>
      <div class="buttons">
        <button type="button" @click="emit('close')">Cancel</button>
        <button class="primary" :disabled="busy" data-test="save">Save action</button>
      </div>
      <div class="history">
        <template v-if="history.length">
          <b>History</b>
          <div v-for="h in history" :key="h.id">
            {{ new Date(h.created_at).toLocaleString() }}: {{ label(h.status) }} by {{ h.created_by }}<template v-if="h.note">: {{ h.note }}</template>
          </div>
        </template>
        <template v-else>No actions logged yet.</template>
      </div>
    </form>
  </div>
</template>

<style scoped>
.backdrop { position:fixed; inset:0; background:rgba(16,24,40,.35); display:flex; align-items:center; justify-content:center; }
.dialog { width:min(520px, 92vw); padding:18px; display:flex; flex-direction:column; gap:10px; border-radius:10px; }
.dialog h3 { margin:0; }
.buttons { display:flex; gap:8px; justify-content:end; }
.history { max-height:180px; overflow:auto; font-size:12px; border-top:1px solid var(--line); padding-top:8px; }
</style>
