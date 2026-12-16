<script setup lang="ts">
import { RouterView } from 'vue-router'
import AppToastContainer from '@/components/AppToastContainer.vue'
</script>

<template>
  <RouterView v-slot="{ Component }">
    <Transition name="view-fade" mode="out-in">
      <component :is="Component" />
    </Transition>
  </RouterView>
  <AppToastContainer />
</template>

<style>
html {
  color-scheme: dark;
  overflow-y: scroll;
  background: var(--bg-deep);
}
</style>
