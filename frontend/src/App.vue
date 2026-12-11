<script setup lang="ts">
import { RouterView } from 'vue-router'
import AppToastContainer from '@/components/AppToastContainer.vue'
</script>

<template>
  <RouterView />
  <AppToastContainer />
</template>

<style>
html {
  color-scheme: dark;
  overflow-y: scroll;
}
</style>
