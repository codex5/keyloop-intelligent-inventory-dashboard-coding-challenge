<script setup>
import { label, money } from '../format'

defineProps({ vehicles: { type: Array, required: true } })
const emit = defineEmits(['log-action'])
</script>

<template>
  <table class="card">
    <thead>
      <tr><th>Vehicle</th><th>VIN</th><th>Price</th><th>Stocked</th><th>Days in stock</th><th>Status</th><th>Current action</th><th></th></tr>
    </thead>
    <tbody>
      <tr v-for="v in vehicles" :key="v.id" :class="{ aging: v.is_aging }" data-test="row">
        <td>{{ v.year }} {{ v.make }} {{ v.model }} <span class="note">{{ v.trim }}</span></td>
        <td><code>{{ v.vin }}</code></td>
        <td>{{ money(v.list_price) }}</td>
        <td>{{ v.stocked_on }}</td>
        <td>{{ v.days_in_stock }} <span v-if="v.is_aging" class="badge aging" data-test="aging-badge">Aging</span></td>
        <td><span class="badge">{{ label(v.status) }}</span></td>
        <td>
          <template v-if="v.current_action">{{ label(v.current_action.status) }}</template>
          <span v-else-if="v.is_aging" class="note">None yet</span>
        </td>
        <td><button v-if="v.is_aging" data-test="log" @click="emit('log-action', v)">Log action</button></td>
      </tr>
      <tr v-if="!vehicles.length"><td colspan="8">No vehicles match.</td></tr>
    </tbody>
  </table>
</template>

<style scoped>
table { width:100%; border-collapse:collapse; overflow:hidden; }
th, td { padding:8px 10px; border-bottom:1px solid var(--line); text-align:left; white-space:nowrap; }
th { font-size:12px; color:var(--muted); font-weight:600; background:#fafbfc; }
tr.aging td { background:var(--warnbg); }
.badge { display:inline-block; padding:1px 8px; border-radius:10px; font-size:12px; background:#eef2f6; }
.badge.aging { background:#fdead7; color:var(--warn); font-weight:600; }
</style>
