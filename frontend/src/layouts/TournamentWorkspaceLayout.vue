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
const { t, locale } = useI18n({ useScope: 'global' })
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)

const tournamentId = computed(() => Number(route.params.id || 1))
const entry = computed(() => workspaceStore.ensure(tournamentId.value))

const isOverviewRoute = computed(() => route.name === 'tournament-detail')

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

const targetPlayersCount = computed(() =>
  heroHub.value.format === '1v1' ? heroHub.value.maxTeams : heroHub.value.maxTeams * 5,
)

const poolFillPercent = computed(() => {
  if (targetPlayersCount.value <= 0) return 0
  return Math.min(100, Math.round((registrationsCount.value / targetPlayersCount.value) * 100))
})

const bracketSummary = computed(() => entry.value.bracketState?.bracket ?? null)

const playableMatches = computed(() =>
  (entry.value.bracketState?.matches ?? []).filter((m) => !m.isBye && m.status !== 'bye'),
)

const completedMatchesCount = computed(
  () => playableMatches.value.filter((m) => m.status === 'completed').length,
)

const matchesFillPercent = computed(() => {
  if (playableMatches.value.length <= 0) return 0
  return Math.min(100, Math.round((completedMatchesCount.value / playableMatches.value.length) * 100))
})

const seededTeamsCount = computed(() => entry.value.bracketState?.seededTeams?.length ?? 0)

const bracketFormatLabel = computed(() => {
  if (!bracketSummary.value) return ''
  return bracketSummary.value.format === 'double_elimination'
    ? 'Double Elimination'
    : 'Single Elimination'
})

const canManageTournament = computed(() =>
  Boolean(entry.value.hub?.canManage || entry.value.draftState?.canManage),
)

const isDraftUnlocked = computed(
  () =>
    ['draft', 'drafting', 'active', 'completed'].includes(heroHub.value.status) ||
    Boolean(entry.value.draftState?.initialized) ||
    (canManageTournament.value && heroHub.value.status === 'closed'),
)

const isDraftCurrent = computed(() => ['draft', 'drafting'].includes(heroHub.value.status))

const isDraftFinished = computed(
  () =>
    Boolean(entry.value.draftState?.initialized) &&
    entry.value.draftState?.currentPick === null &&
    (entry.value.draftState?.teams?.length ?? 0) >= 2,
)

const isBracketUnlocked = computed(
  () =>
    isDraftFinished.value ||
    ['active', 'completed'].includes(heroHub.value.status) ||
    Boolean(bracketSummary.value && seededTeamsCount.value > 0),
)

const isBracketCurrent = computed(
  () => isBracketUnlocked.value && heroHub.value.status !== 'completed',
)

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
    >
      <template #counters>
        <template v-if="isBracketUnlocked && playableMatches.length > 0">
          <div class="counter-box">
            <span class="counter-label">{{ t('tournamentHub.meta.bracketMatches') }}</span>
            <strong class="counter-value">
              {{ completedMatchesCount }} / {{ playableMatches.length }}
            </strong>
            <div class="progress-track">
              <div class="progress-fill" :style="{ width: `${matchesFillPercent}%` }"></div>
            </div>
          </div>

          <div class="counter-box">
            <span class="counter-label">{{ t('tournamentHub.meta.bracketTeams') }}</span>
            <strong class="counter-value">{{ seededTeamsCount }} / {{ heroHub.maxTeams }}</strong>
            <span class="counter-sub">{{ bracketFormatLabel }}</span>
          </div>
        </template>

        <template v-else>
          <div class="counter-box">
            <span class="counter-label">{{ t('tournamentHub.meta.poolSlots') }}</span>
            <strong class="counter-value">
              {{ registrationsCount }} / {{ targetPlayersCount }}
            </strong>
            <div class="progress-track">
              <div class="progress-fill" :style="{ width: `${poolFillPercent}%` }"></div>
            </div>
          </div>

          <div class="counter-box">
            <span class="counter-label">{{ t('tournamentHub.meta.readyCaptains') }}</span>
            <strong class="counter-value">{{ captainsCount }} / {{ heroHub.maxTeams }}</strong>
          </div>
        </template>

        <div class="hero-actions-stack">
          <router-link
            v-if="isDraftUnlocked"
            :to="`/tournaments/${tournamentId}/draft`"
            class="hero-stage-btn"
            :class="{ 'is-live': isDraftCurrent, 'is-secondary': !isDraftCurrent }"
            @mouseenter="workspaceStore.prefetch(tournamentId, { draft: true })"
            @focusin="workspaceStore.prefetch(tournamentId, { draft: true })"
          >
            <span v-if="isDraftCurrent" class="stage-live-dot" aria-hidden="true"></span>
            <span>{{ t('tournamentHub.heroActions.openDraft') }}</span>
            <span aria-hidden="true">→</span>
          </router-link>
          <button
            v-else
            type="button"
            class="hero-stage-btn is-locked"
            disabled
            :title="t('tournamentHub.heroActions.draftLockedHint')"
          >
            <span class="lock-icon" aria-hidden="true">
              <svg width="13" height="13" viewBox="0 0 16 16" fill="none">
                <rect x="3.2" y="7.2" width="9.6" height="6.6" rx="1.6" stroke="currentColor" stroke-width="1.5" />
                <path d="M5.2 7.2V5.2C5.2 3.65 6.45 2.4 8 2.4C9.55 2.4 10.8 3.65 10.8 5.2V7.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
              </svg>
            </span>
            <span>{{ t('tournamentHub.heroActions.openDraft') }}</span>
          </button>

          <router-link
            v-if="isBracketUnlocked"
            :to="`/tournaments/${tournamentId}/bracket`"
            class="hero-stage-btn"
            :class="{ 'is-primary': isBracketCurrent, 'is-secondary': !isBracketCurrent }"
            @mouseenter="workspaceStore.prefetch(tournamentId, { bracket: true })"
            @focusin="workspaceStore.prefetch(tournamentId, { bracket: true })"
          >
            <span>{{ t('tournamentHub.heroActions.openBracket') }}</span>
            <span aria-hidden="true">→</span>
          </router-link>
          <button
            v-else
            type="button"
            class="hero-stage-btn is-locked"
            disabled
            :title="t('tournamentHub.heroActions.bracketLockedHint')"
          >
            <span class="lock-icon" aria-hidden="true">
              <svg width="13" height="13" viewBox="0 0 16 16" fill="none">
                <rect x="3.2" y="7.2" width="9.6" height="6.6" rx="1.6" stroke="currentColor" stroke-width="1.5" />
                <path d="M5.2 7.2V5.2C5.2 3.65 6.45 2.4 8 2.4C9.55 2.4 10.8 3.65 10.8 5.2V7.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
              </svg>
            </span>
            <span>{{ t('tournamentHub.heroActions.openBracket') }}</span>
          </button>
        </div>
      </template>
    </TournamentHubHero>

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
  background: var(--bg-canvas, var(--bg-canvas));
  color: var(--text-primary);
}

.workspace-body {
  flex: 1;
  display: flex;
  flex-direction: column;
  width: 100%;
  min-width: 0;
  min-height: 0;
}

.workspace-body.with-topbar-offset {
  padding-top: 12px;
}

.hero-actions-stack {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 8px;
  min-width: 185px;
}

.hero-stage-btn {
  display: inline-flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 0 15px;
  min-height: 33px;
  border-radius: 8px;
  text-decoration: none;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  backdrop-filter: blur(8px);
  transition: all 0.16s ease;
}

.hero-stage-btn.is-primary {
  color: #f3e7d3;
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.52);
}

.hero-stage-btn.is-primary:hover {
  color: #ffffff;
  background: rgba(var(--accent-secondary-rgb), 0.26);
  border-color: rgba(var(--accent-secondary-rgb), 0.85);
  transform: translateY(-1px);
}

.hero-stage-btn.is-secondary {
  color: #d7d1e3;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.14);
}

.hero-stage-btn.is-secondary:hover {
  color: #ffffff;
  background: rgba(255, 255, 255, 0.11);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.hero-stage-btn.is-live {
  color: #ffffff;
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  border: 1px solid rgba(253, 164, 175, 0.5);
  box-shadow: 0 4px 16px rgba(var(--accent-primary-rgb), 0.32);
}

.hero-stage-btn.is-live:hover {
  filter: brightness(1.06);
  transform: translateY(-1px);
}

.hero-stage-btn.is-locked {
  justify-content: flex-start;
  color: #6b6578;
  background: rgba(var(--bg-deep-rgb), 0.55);
  border: 1px solid rgba(255, 255, 255, 0.06);
  cursor: not-allowed;
}

.lock-icon {
  font-size: 11px;
  opacity: 0.7;
}

.stage-live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #ffffff;
  box-shadow: 0 0 8px #ffffff;
}
</style>
