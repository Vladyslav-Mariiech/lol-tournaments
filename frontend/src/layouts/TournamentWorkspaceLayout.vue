<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'
import HeaderCommandPalette from '@/components/header/HeaderCommandPalette.vue'
import TournamentHubHero from '@/components/tournament-hub/TournamentHubHero.vue'

const route = useRoute()
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const { locale } = useI18n({ useScope: 'global' })
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)

const tournamentId = computed(() => Number(route.params.id || 1))
const entry = computed(() => workspaceStore.ensure(tournamentId.value))

const isOverviewRoute = computed(() => route.name === 'tournament-hub')

function toggleLanguage() {
  const next = locale.value === 'ru' ? 'en' : 'ru'
  locale.value = next
  localStorage.setItem('locale', next)
  document.documentElement.lang = next
}

const registrationsCount = computed(() => {
  if (Array.isArray(entry.value.registrations)) {
    return entry.value.registrations.length
  }
  return entry.value.hub?.registeredTeams ?? entry.value.draftState?.poolStats?.totalRegistrations ?? 0
})

const captainsCount = computed(() => {
  if (Array.isArray(entry.value.registrations)) {
    return entry.value.registrations.filter((r) => r.isCaptainWilling).length
  }
  return entry.value.draftState?.poolStats?.willingCaptains ?? 0
})

const heroHub = computed(() => {
  const e = entry.value
  const h = e.hub
  const meta = e.tournamentMeta
  const draftT = e.draftState?.tournament

  return {
    id: tournamentId.value,
    name: h?.name || meta?.name || draftT?.name || '...',
    format: h?.format || meta?.format || draftT?.format || '5v5',
    status: draftT?.status || h?.status || meta?.status || 'registration',
    maxTeams: h?.maxTeams || meta?.maxTeams || draftT?.maxTeams || 4,
    registeredTeams: registrationsCount.value,
    draftMode: h?.draftMode || meta?.draftMode || draftT?.draftMode || 'budget',
    teamBudget: h?.teamBudget ?? meta?.teamBudget ?? draftT?.teamBudget ?? 30,
    bannerUrl: h?.bannerUrl ?? meta?.bannerUrl ?? draftT?.bannerUrl ?? null,
  }
})

const headerTournamentContext = computed(() => ({
  id: tournamentId.value,
  name: heroHub.value.name,
  registrationsCount: registrationsCount.value,
  isDraftLive: heroHub.value.status === 'drafting',
  isBracketLive: entry.value.bracketState?.bracket?.status === 'active',
}))

const { connect: connectGlobal } = useTopicRealtime('/tournaments/events', () => {
  void workspaceStore.fetchTournamentsList(true)
  void workspaceStore.refreshAll(tournamentId.value, true)
})
const { connect: connectHub } = useTopicRealtime(
  `/tournaments/${tournamentId.value}`,
  () => workspaceStore.refreshAll(tournamentId.value, true),
  0,
)
const { connect: connectDraft } = useTopicRealtime(
  `/tournaments/${tournamentId.value}/draft`,
  () => { void workspaceStore.fetchDraft(tournamentId.value, true) },
  0,
)
const { connect: connectBracket } = useTopicRealtime(
  `/tournaments/${tournamentId.value}/bracket`,
  () => { void workspaceStore.fetchBracket(tournamentId.value, true) },
  0,
)

onMounted(async () => {
  const e = workspaceStore.ensure(tournamentId.value)
  e.isDraftMuted = localStorage.getItem('draft_sound_muted') === '1'
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  connectGlobal()
  connectHub()
  connectDraft()
  connectBracket()
  void workspaceStore.fetchTournamentsList()
  void workspaceStore.refreshAll(tournamentId.value, false)
})

watch(tournamentId, (newId) => {
  void workspaceStore.refreshAll(newId, false)
})
</script>

<template>
  <div class="workspace-shell">
    <AppHeader
      :tournament-nav="headerTournamentContext"
      @open-palette="paletteRef?.open()"
    />

    <TournamentHubHero
      v-if="isOverviewRoute"
      :hub="heroHub"
      :captains-count="captainsCount"
    />

    <div
      class="workspace-body"
      :class="{ 'with-topbar-offset': route.name === 'tournament-bracket' }"
    >
      <router-view v-slot="{ Component }">
        <Transition name="view-fade" mode="out-in">
          <component :is="Component" />
        </Transition>
      </router-view>
    </div>

    <HeaderCommandPalette
      ref="paletteRef"
      :tournaments="workspaceStore.tournamentsList"
      @switch-language="toggleLanguage"
    />
  </div>
</template>

<style scoped>
.workspace-shell {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background: #07060b;
  color: #f4f1f8;
}

.workspace-body {
  flex: 1;
  display: flex;
  flex-direction: column;
  min-height: 0;
}

.workspace-body.with-topbar-offset {
  padding-top: 12px;
}
</style>
