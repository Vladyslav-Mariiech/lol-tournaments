<script setup lang="ts">
import { computed, onMounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'
import TournamentSubNav from '@/components/TournamentSubNav.vue'
import TournamentHubHero from '@/components/tournament-hub/TournamentHubHero.vue'

const route = useRoute()
const { t } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()

const tournamentId = computed(() => Number(route.params.id || 1))
const entry = computed(() => workspaceStore.ensure(tournamentId.value))

const isActiveDraftStudio = computed(
  () => route.name === 'tournament-draft' && Boolean(entry.value.draftState?.initialized),
)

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
  const isDraftRoute = route.name === 'tournament-draft'

  return {
    id: tournamentId.value,
    name: h?.name || meta?.name || draftT?.name || '...',
    format: h?.format || meta?.format || draftT?.format || '5v5',
    status: draftT?.status || h?.status || meta?.status || 'registration',
    maxTeams:
      (isDraftRoute && e.draftPreviewTeamsCount) ||
      h?.maxTeams ||
      meta?.maxTeams ||
      draftT?.maxTeams ||
      4,
    registeredTeams: registrationsCount.value,
    draftMode:
      (isDraftRoute && e.draftPreviewMode) ||
      h?.draftMode ||
      meta?.draftMode ||
      draftT?.draftMode ||
      'budget',
    teamBudget:
      (isDraftRoute ? e.draftPreviewBudget : null) ??
      h?.teamBudget ??
      meta?.teamBudget ??
      draftT?.teamBudget ??
      30,
    bannerUrl: h?.bannerUrl ?? meta?.bannerUrl ?? draftT?.bannerUrl ?? null,
  }
})

const sectionTag = computed(() => {
  if (route.name === 'admin-registrations') {
    return t('adminRegistrations.eyebrow')
  }
  if (route.name === 'tournament-draft') {
    return `DRAFT STUDIO · ${t('draft.header.eyebrow')}`
  }
  if (route.name === 'tournament-bracket') {
    return t('bracket.header.eyebrow')
  }
  return ''
})

const liveConnected = computed<boolean | null>(() => {
  if (route.name === 'admin-registrations' || route.name === 'tournament-draft' || route.name === 'tournament-bracket') {
    return entry.value.isRealtimeConnected
  }
  return null
})

function toggleDraftSound() {
  const e = workspaceStore.ensure(tournamentId.value)
  e.isDraftMuted = !e.isDraftMuted
  localStorage.setItem('draft_sound_muted', e.isDraftMuted ? '1' : '0')
}

const { connect: connectGlobal } = useTopicRealtime('/tournaments/events', () =>
  workspaceStore.refreshAll(tournamentId.value, true),
)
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
  void workspaceStore.refreshAll(tournamentId.value, false)
})

watch(tournamentId, (newId) => {
  void workspaceStore.refreshAll(newId, false)
})
</script>

<template>
  <div class="workspace-shell">
    <AppHeader />

    <TournamentHubHero
      v-if="!isActiveDraftStudio"
      :hub="heroHub"
      :captains-count="captainsCount"
      :section-tag="sectionTag"
      :live-connected="liveConnected"
    >
      <template #nav>
        <TournamentSubNav
          :tournament-id="tournamentId"
          :registrations-count="registrationsCount"
          :is-draft-live="heroHub.status === 'drafting'"
          :is-bracket-live="entry.bracketState?.bracket?.status === 'active'"
        />
      </template>

      <template v-if="route.name === 'tournament-draft'" #nav-right>
        <button
          type="button"
          class="ws-sound-btn"
          :title="entry.isDraftMuted ? t('draft.header.unmuteTitle') : t('draft.header.muteTitle')"
          @click="toggleDraftSound"
        >
          {{ entry.isDraftMuted ? t('draft.header.soundOff') : t('draft.header.soundOn') }}
        </button>
      </template>
    </TournamentHubHero>

    <router-view />
  </div>
</template>

<style scoped>
.workspace-shell {
  min-height: 100vh;
  background: #07060b;
  color: #f4f1f8;
}

.ws-sound-btn {
  padding: 5px 11px;
  border-radius: 7px;
  font-size: 12px;
  font-weight: 600;
  color: #d8c3a5;
  background: rgba(12, 11, 19, 0.82);
  border: 1px solid rgba(255, 255, 255, 0.1);
  cursor: pointer;
  transition: all 0.16s ease;
}

.ws-sound-btn:hover {
  border-color: rgba(216, 195, 165, 0.4);
  background: rgba(255, 255, 255, 0.06);
}
</style>
