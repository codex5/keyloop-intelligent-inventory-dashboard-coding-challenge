<script setup>
import { computed } from 'vue'
import { ACTION_STATUSES, label } from '../format'

const props = defineProps({
  facets: { type: Array, default: () => [] },
  modelValue: { type: Object, required: true },
  loading: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue', 'apply'])

const f = computed(() => props.modelValue)
const models = computed(() => props.facets.find((x) => x.make === f.value.make)?.models ?? [])

function set(key, value) {
  const next = { ...f.value, [key]: value }
  if (key === 'make') next.model = ''
  emit('update:modelValue', next)
}
</script>

<template>
  <form class="card filters" :aria-busy="loading" @submit.prevent="loading || emit('apply')">
    <label>Make
      <select :value="f.make" data-test="make" @change="set('make', $event.target.value)">
        <option value="">Any</option>
        <option v-for="x in facets" :key="x.make" :value="x.make">{{ x.make }} ({{ x.count }})</option>
      </select>
    </label>
    <label>Model
      <select :value="f.model" data-test="model" @change="set('model', $event.target.value)">
        <option value="">Any</option>
        <option v-for="m in models" :key="m" :value="m">{{ m }}</option>
      </select>
    </label>
    <label>Min age (days) <input :value="f.min_age_days" type="number" min="0" @input="set('min_age_days', $event.target.value)" /></label>
    <label>Max age (days) <input :value="f.max_age_days" type="number" min="0" @input="set('max_age_days', $event.target.value)" /></label>
    <label>Action
      <select :value="f.action_status" @change="set('action_status', $event.target.value)">
        <option value="">Any</option>
        <option value="NONE">No action yet</option>
        <option v-for="s in ACTION_STATUSES" :key="s" :value="s">{{ label(s) }}</option>
      </select>
    </label>
    <label>Sort
      <select :value="f.sort" @change="set('sort', $event.target.value)">
        <option value="age_desc">Oldest first</option>
        <option value="age_asc">Newest first</option>
        <option value="price_desc">Price high-low</option>
        <option value="price_asc">Price low-high</option>
      </select>
    </label>
    <label class="check"><input type="checkbox" :checked="f.aging" data-test="aging" @change="set('aging', $event.target.checked)" /> Aging stock only</label>
    <button class="primary apply" data-test="apply" :disabled="loading">
      <span v-if="loading" class="spinner" data-test="apply-spinner" aria-hidden="true"></span>
      {{ loading ? 'Applying…' : 'Apply' }}
    </button>
  </form>
</template>

<style scoped>
.filters { display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; padding:12px; margin-bottom:12px; }
/* Every control in the bar has the same height, so labels, fields, the checkbox and the button line up. */
.filters select, .filters input:not([type='checkbox']), .filters .apply, .filters .check { height:34px; }
.filters input[type='number'] { width:90px; }
.filters input[type='checkbox'] { margin:0; }
.check { flex-direction:row; align-items:center; gap:6px; font-size:14px; color:inherit; }
.apply { display:inline-flex; align-items:center; gap:6px; padding:0 14px; }
.spinner { width:14px; height:14px; border:2px solid rgba(255,255,255,.45); border-top-color:#fff; border-radius:50%; animation:spin .7s linear infinite; }
@keyframes spin { to { transform:rotate(360deg); } }
</style>
