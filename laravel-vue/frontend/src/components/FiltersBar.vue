<script setup>
import { computed } from 'vue'
import { ACTION_STATUSES, label } from '../format'

const props = defineProps({
  facets: { type: Array, default: () => [] },
  modelValue: { type: Object, required: true },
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
  <form class="card filters" @submit.prevent="emit('apply')">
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
    <button class="primary" data-test="apply">Apply</button>
  </form>
</template>

<style scoped>
.filters { display:flex; flex-wrap:wrap; gap:10px; align-items:end; padding:12px; margin-bottom:12px; }
.filters input[type='number'] { width:90px; }
.check { flex-direction:row; align-items:center; gap:6px; }
</style>
