<script setup>
import { onMounted, ref, watch } from 'vue'
import { api } from '../api'
import SummaryTiles from './SummaryTiles.vue'
import FiltersBar from './FiltersBar.vue'
import VehicleTable from './VehicleTable.vue'
import ActionDialog from './ActionDialog.vue'

const props = defineProps({ user: { type: Object, required: true } })
const emit = defineEmits(['logout'])

const PAGE_SIZE = 15
const blankFilters = () => ({ make: '', model: '', min_age_days: '', max_age_days: '', action_status: '', sort: 'age_desc', aging: false })

const dealerships = ref([])
const dealershipId = ref(null)
const summary = ref(null)
const facets = ref([])
const filters = ref(blankFilters())
const page = ref(1)
const result = ref({ items: [], total: 0, page: 1, page_size: PAGE_SIZE })
const error = ref('')
const selected = ref(null)
const applying = ref(false)

// The filters alone: the summary tiles use these, so they match the filtered list.
function filterParams() {
  const q = {}
  for (const k of ['make', 'model', 'min_age_days', 'max_age_days', 'action_status']) {
    if (filters.value[k] !== '' && filters.value[k] !== null) q[k] = filters.value[k]
  }
  if (filters.value.aging) q.aging = 'true'
  return q
}

function queryParams() {
  return { page: page.value, page_size: PAGE_SIZE, sort: filters.value.sort, ...filterParams() }
}

async function loadVehicles() {
  error.value = ''
  try {
    result.value = await api.vehicles(dealershipId.value, queryParams())
  } catch (e) {
    error.value = e.message
  }
}

async function loadSummary() {
  try {
    summary.value = await api.summary(dealershipId.value, filterParams())
  } catch (e) {
    error.value = e.message
  }
}

async function loadDealership() {
  filters.value = blankFilters()
  page.value = 1
  facets.value = await api.facets(dealershipId.value)
  await Promise.all([loadSummary(), loadVehicles()])
}

onMounted(async () => {
  dealerships.value = await api.dealerships()
  dealershipId.value = dealerships.value[0]?.id ?? null
})
watch(dealershipId, (id) => id && loadDealership())

async function apply() {
  page.value = 1
  applying.value = true
  try {
    await Promise.all([loadSummary(), loadVehicles()])
  } finally {
    applying.value = false
  }
}
function go(delta) {
  page.value += delta
  loadVehicles()
}
async function saved() {
  selected.value = null
  await Promise.all([loadSummary(), loadVehicles()])
}
const pages = () => Math.max(1, Math.ceil(result.value.total / result.value.page_size))
</script>

<template>
  <header>
    <h1>Smart Inventory</h1>
    <label v-if="dealerships.length > 1" class="dealer-picker" data-test="dealership-picker">Dealership
      <select v-model.number="dealershipId" data-test="dealership">
        <option v-for="d in dealerships" :key="d.id" :value="d.id">{{ d.name }}</option>
      </select>
    </label>
    <span class="note" data-test="who">{{ user.display_name }} ({{ user.role === 'GROUP_ADMIN' ? 'group admin' : 'manager' }})</span>
    <button data-test="logout" @click="emit('logout')">Log out</button>
  </header>
  <main>
    <p v-if="!dealerships.length" class="note">You have no dealerships assigned.</p>
    <template v-else>
      <SummaryTiles v-if="summary" :summary="summary" />
      <FiltersBar v-model="filters" :facets="facets" :loading="applying" @apply="apply" />
      <p v-if="error" class="err">{{ error }}</p>
      <VehicleTable :vehicles="result.items" @log-action="(v) => (selected = v)" />
      <div class="pager">
        <button :disabled="page <= 1" @click="go(-1)">Previous</button>
        <span>Page {{ result.page }} of {{ pages() }} ({{ result.total }} vehicles)</span>
        <button :disabled="page >= pages()" @click="go(1)">Next</button>
      </div>
    </template>
  </main>
  <ActionDialog v-if="selected" :dealership-id="dealershipId" :vehicle="selected" :user="props.user" @close="selected = null" @saved="saved" />
</template>

<style scoped>
.dealer-picker { flex-direction:row; align-items:center; gap:8px; font-size:14px; }
.pager { display:flex; gap:8px; align-items:center; margin-top:10px; }
</style>
