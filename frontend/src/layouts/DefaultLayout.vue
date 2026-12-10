<script setup lang="ts">
import { ref, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'
import HeaderCommandPalette from '@/components/header/HeaderCommandPalette.vue'

const workspaceStore = useTournamentWorkspaceStore()
const { locale } = useI18n({ useScope: 'global' })
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)

function toggleLanguage() {
  const next = locale.value === 'ru' ? 'en' : 'ru'
  locale.value = next
  localStorage.setItem('locale', next)
  document.documentElement.lang = next
}

const { connect: connectTournamentsLive } = useTopicRealtime('/tournaments/events', () => {
  void workspaceStore.fetchTournamentsList(true)
})

onMounted(() => {
  connectTournamentsLive()
  void workspaceStore.fetchTournamentsList()
})
</script>

<template>
  <div class="default-shell">
    <AppHeader @open-palette="paletteRef?.open()" />
    <router-view v-slot="{ Component }">
      <Transition name="view-fade" mode="out-in">
        <component :is="Component" />
      </Transition>
    </router-view>
    <HeaderCommandPalette
      ref="paletteRef"
      :tournaments="workspaceStore.tournamentsList"
      @switch-language="toggleLanguage"
    />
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
