<script setup>
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { api } from '../api'
import SummaryTiles from './SummaryTiles.vue'
import FiltersBar from './FiltersBar.vue'
import VehicleTable from './VehicleTable.vue'
import ActionDialog from './ActionDialog.vue'

const props = defineProps({ user: { type: Object, required: true } })
const emit = defineEmits(['logout'])

const PAGE_SIZE = 15
// Auto-refresh choices, in seconds (0 = off). The choice is remembered in this browser.
const REFRESH_OPTIONS = [
  { value: 0, label: 'Off' },
  { value: 5, label: '5s' },
  { value: 10, label: '10s' },
  { value: 20, label: '20s' },
  { value: 60, label: 'Every minute' },
  { value: 600, label: 'Every 10 minutes' },
]
const REFRESH_KEY = 'smart-inventory.refresh-seconds'
const storedRefresh = () => {
  const n = Number(localStorage.getItem(REFRESH_KEY))
  return REFRESH_OPTIONS.some((o) => o.value === n) ? n : 0
}
const blankFilters = () => ({ make: '', model: '', min_age_days: '', max_age_days: '', action_status: '', sort: 'age_desc', aging: false })

const dealerships = ref([])
const dealershipId = ref(null)
const summary = ref(null)
const facets = ref([])
const filters = ref(blankFilters()) // what the filter bar shows, edited live
const applied = ref(blankFilters()) // what was last applied; every load uses this
const page = ref(1)
const result = ref({ items: [], total: 0, page: 1, page_size: PAGE_SIZE })
const error = ref('')
const selected = ref(null)
const applying = ref(false)
const refreshSeconds = ref(storedRefresh())
const lastUpdated = ref(null)
let refreshing = false
let timer = null

// The filters alone: the summary tiles use these, so they match the filtered list.
function filterParams() {
  const q = {}
  for (const k of ['make', 'model', 'min_age_days', 'max_age_days', 'action_status']) {
    if (applied.value[k] !== '' && applied.value[k] !== null) q[k] = applied.value[k]
  }
  if (applied.value.aging) q.aging = 'true'
  return q
}

function queryParams() {
  return { page: page.value, page_size: PAGE_SIZE, sort: applied.value.sort, ...filterParams() }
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

// Make/model counts in the filter bar; reloaded with the tiles so the numbers agree.
async function loadFacets() {
  try {
    facets.value = await api.facets(dealershipId.value)
  } catch (e) {
    error.value = e.message
  }
}

async function reload() {
  await Promise.all([loadFacets(), loadSummary(), loadVehicles()])
  lastUpdated.value = new Date()
}

async function loadDealership() {
  filters.value = blankFilters()
  applied.value = blankFilters()
  page.value = 1
  await reload()
}

// One auto-refresh tick: reloads the tiles and the current page with the applied filters.
// Skipped while the tab is hidden or another load is still running.
async function refresh() {
  if (refreshing || applying.value || !dealershipId.value || document.hidden) return
  refreshing = true
  try {
    await reload()
  } finally {
    refreshing = false
  }
}

function schedule(seconds) {
  clearInterval(timer)
  timer = seconds > 0 ? setInterval(refresh, seconds * 1000) : null
}
watch(refreshSeconds, (s) => {
  localStorage.setItem(REFRESH_KEY, String(s))
  schedule(s)
}, { immediate: true })
onUnmounted(() => clearInterval(timer))

const timeOf = (d) => d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })

onMounted(async () => {
  dealerships.value = await api.dealerships()
  dealershipId.value = dealerships.value[0]?.id ?? null
})
watch(dealershipId, (id) => id && loadDealership())

async function apply() {
  page.value = 1
  applied.value = { ...filters.value }
  applying.value = true
  try {
    await reload()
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
  await reload()
}
const pages = () => Math.max(1, Math.ceil(result.value.total / result.value.page_size))
</script>

<template>
  <header>
    <h1>Smart Inventory</h1>
    <label v-if="dealerships.length > 1" class="inline-field dealer-picker" data-test="dealership-picker">Dealership
      <select v-model.number="dealershipId" data-test="dealership">
        <option v-for="d in dealerships" :key="d.id" :value="d.id">{{ d.name }}</option>
      </select>
    </label>
    <label class="inline-field" data-test="refresh-picker">Auto-refresh
      <select v-model.number="refreshSeconds" data-test="refresh">
        <option v-for="o in REFRESH_OPTIONS" :key="o.value" :value="o.value">{{ o.label }}</option>
      </select>
    </label>
    <span v-if="lastUpdated" class="note" data-test="last-updated">Updated {{ timeOf(lastUpdated) }}</span>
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
.inline-field { flex-direction:row; align-items:center; gap:8px; font-size:14px; }
.pager { display:flex; gap:8px; align-items:center; margin-top:10px; }
</style>
