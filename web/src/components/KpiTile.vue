<script setup lang="ts">
defineProps<{ label: string; value: string; sub: string; color: string }>()
</script>

<template>
  <div class="card tile">
    <div class="label"><span class="swatch" :style="{ background: color }"></span>{{ label }}</div>
    <div class="value mono">{{ value }}</div>
    <div class="sub" :title="sub">{{ sub }}</div>
  </div>
</template>

<style scoped>
.tile {
  padding: 18px 20px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}
.label {
  display: flex;
  align-items: center;
  gap: 8px;
  color: var(--muted);
  font-size: 13px;
}
.swatch {
  width: 8px;
  height: 8px;
  border-radius: 2px;
}
.value {
  font-size: 30px;
  letter-spacing: -0.02em;
}
.sub {
  color: var(--muted);
  font-size: 13px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
