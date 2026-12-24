<script setup lang="ts">
import { computed, ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'
import HeaderCommandPalette from '@/components/header/HeaderCommandPalette.vue'

const route = useRoute()
const workspaceStore = useTournamentWorkspaceStore()
const { locale } = useI18n({ useScope: 'global' })
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)

const drafterTournamentNav = computed(() => {
  if (route.name !== 'champion-drafter-room') return null
  const slug = String(route.params.slug || '')
  const tid =
    workspaceStore.activeDrafterTournamentId ??
    workspaceStore.getDrafterTournamentId(slug)
  if (!tid) return null

  const entry = workspaceStore.entries[tid]
  const fromList = workspaceStore.tournamentsList.find((item) => item.id === tid)
  const name =
    entry?.hub?.name ||
    entry?.tournamentMeta?.name ||
    entry?.bracketState?.tournament?.name ||
    fromList?.name ||
    `#${tid}`

  const registrationsCount = Array.isArray(entry?.registrations)
    ? entry.registrations.length
    : (entry?.hub?.registeredTeams ?? null)

  const status = entry?.draftState?.tournament?.status || entry?.hub?.status || fromList?.status

  return {
    id: tid,
    name,
    registrationsCount,
    isDraftLive: status === 'drafting',
    isBracketLive: entry?.bracketState?.bracket?.status === 'active' || status === 'active',
  }
})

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
    <AppHeader :tournament-nav="drafterTournamentNav" @open-palette="paletteRef?.open()" />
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
  background: var(--bg-deep);
  color: var(--text-primary);
}
</style>
