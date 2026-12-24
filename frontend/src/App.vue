<script setup lang="ts">
import { watchEffect } from 'vue'
import { RouterView, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import AppToastContainer from '@/components/AppToastContainer.vue'
import { activePageTitle } from '@/composables/usePageTitle'

const APP_NAME = 'Nexus'
const route = useRoute()
const { t, locale } = useI18n({ useScope: 'global' })

watchEffect(() => {
  document.documentElement.lang = locale.value

  const customTitle = activePageTitle.value?.()?.trim()
  const titleKey = typeof route.meta.titleKey === 'string' ? route.meta.titleKey : undefined
  const pageTitle = customTitle || (titleKey ? t(titleKey) : '')

  document.title = pageTitle ? `${pageTitle} / ${APP_NAME}` : APP_NAME
})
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
