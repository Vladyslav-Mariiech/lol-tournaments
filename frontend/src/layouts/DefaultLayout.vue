<script setup lang="ts">
import AppHeader from '@/components/AppHeader.vue'
</script>

<template>
  <div class="default-shell">
    <AppHeader />
    <router-view />
  </div>
</template>

<style scoped>
.default-shell {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background: #07060b;
  color: #f4f1f8;
}
</style>
