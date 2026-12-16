<script setup>
import { money } from '../format'

defineProps({ summary: { type: Object, required: true } })
</script>

<template>
  <section class="tiles">
    <div class="tile">Vehicles in stock<b>{{ summary.total_vehicles }}</b></div>
    <div class="tile">Stock value<b>{{ money(summary.total_stock_value) }}</b></div>
    <div class="tile warn">Aging stock (&gt; {{ summary.aging_threshold_days }} days)<b data-test="aging-count">{{ summary.aging_vehicles }}</b></div>
    <div class="tile warn">Aging stock value<b>{{ money(summary.aging_stock_value) }}</b></div>
    <div class="tile warn">Aging, no action yet<b data-test="no-action-count">{{ summary.aging_without_action }}</b></div>
    <div class="tile">Oldest vehicle<b>{{ summary.oldest_days_in_stock ?? '-' }} days</b></div>
  </section>
</template>

<style scoped>
.tiles { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; margin-bottom:18px; }
.tile { background:var(--card); border:1px solid var(--line); border-radius:8px; padding:12px 14px; }
.tile b { display:block; font-size:22px; }
.tile.warn { border-color:#f5c38a; background:var(--warnbg); }
</style>
