<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import { resolveApiError } from '@/utils/apiError'
import TournamentRegisterModal from '@/components/tournaments/TournamentRegisterModal.vue'
import TournamentOverviewSummary from '@/components/tournament-hub/TournamentOverviewSummary.vue'
import TournamentMyStatusBanner from '@/components/tournament-hub/TournamentMyStatusBanner.vue'
import TournamentStageTimeline from '@/components/tournament-hub/TournamentStageTimeline.vue'
import TournamentLobbyTab from '@/components/tournament-hub/TournamentLobbyTab.vue'
import TournamentTeamsTab from '@/components/tournament-hub/TournamentTeamsTab.vue'
import type {
  DraftTeamSummary,
  LobbyParticipant,
  LolAccount,
  MyRegistration,
  Tournament,
  TournamentHub,
} from '@/types/tournament'

type HubTabKey = 'lobby' | 'teams'

const route = useRoute()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const tournamentId = Number(route.params.id || 1)
const wsEntry = computed(() => workspaceStore.ensure(tournamentId))

const hub = computed(() => wsEntry.value.hub)
const participants = computed<LobbyParticipant[]>(
  () => (wsEntry.value.registrations as LobbyParticipant[] | null) ?? [],
)
const draftTeams = computed<DraftTeamSummary[]>(
  () => (wsEntry.value.draftState?.teams as DraftTeamSummary[] | undefined) ?? [],
)
const userAccounts = ref<LolAccount[]>([])

const activeTab = ref<HubTabKey>('lobby')
const searchQuery = ref('')
const onlyCaptains = ref(false)
const hasAutoSelectedTeamsTab = ref(false)
const isLoading = computed(() => !hub.value)
const isMutating = ref(false)
const errorMsg = ref('')
const registerTarget = ref<Tournament | null>(null)

const captainsCount = computed(() => participants.value.filter((p) => p.isCaptainWilling).length)

const availableTabs = computed(() => {
  const tabs: { key: HubTabKey; label: string; count: number }[] = [
    {
      key: 'lobby',
      label: t('tournamentHub.tabs.lobby'),
      count: participants.value.length,
    },
  ]

  if (draftTeams.value.length > 0) {
    tabs.push({
      key: 'teams',
      label: t('tournamentHub.tabs.teams'),
      count: draftTeams.value.length,
    })
  }

  return tabs
})

async function fetchUserAccounts() {
  if (!authStore.isAuthenticated) return
  try {
    const res = await fetch('/api/user/accounts', { credentials: 'include' })
    if (res.ok) {
      const data = await res.json()
      userAccounts.value = data.accounts.filter((a: LolAccount) => !a.isUnlinked)
    }
  } catch (e) {
    console.error('Failed to load Riot accounts:', e)
  }
}

async function loadAll(silent = false) {
  try {
    if (!silent) {
      errorMsg.value = ''
    }
    await workspaceStore.refreshAll(tournamentId, silent)
    if (!hub.value) {
      throw new Error(t('errors.TOURNAMENT_NOT_FOUND'))
    }
    if (
      !hasAutoSelectedTeamsTab.value &&
      hub.value &&
      ['draft', 'drafting', 'active', 'completed'].includes(hub.value.status) &&
      draftTeams.value.length > 0
    ) {
      activeTab.value = 'teams'
      hasAutoSelectedTeamsTab.value = true
    }
  } catch (e: unknown) {
    if (!silent) {
      errorMsg.value = e instanceof Error ? e.message : t('errors.TOURNAMENT_LOAD_FAILED')
    }
  }
}

const { connect: connectGlobalEvents } = useTopicRealtime('/tournaments/events', () =>
  loadAll(true),
)

const { connect: connectHubEvents } = useTopicRealtime(
  `/tournaments/${tournamentId}`,
  () => loadAll(true),
  0,
)

const { connect: connectDraftEvents } = useTopicRealtime(
  `/tournaments/${tournamentId}/draft`,
  () => loadAll(true),
  0,
)

const { connect: connectBracketEvents } = useTopicRealtime(
  `/tournaments/${tournamentId}/bracket`,
  () => loadAll(true),
  0,
)

async function handleOpenRegister() {
  if (!hub.value) return
  await fetchUserAccounts()
  registerTarget.value = hub.value
}

async function handleRegistered() {
  await Promise.all([loadAll(true), fetchUserAccounts()])
}

async function toggleMyCaptain(reg: MyRegistration) {
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/my-registrations/${reg.id}/captain`, {
      method: 'PATCH',
      headers: { Accept: 'application/json' },
      credentials: 'include',
    })
    if (res.ok) {
      await loadAll(true)
    } else {
      const errData = await res.json().catch(() => null)
      alert(resolveApiError(errData, t, te, t('errors.ACTION_FAILED')))
    }
  } finally {
    isMutating.value = false
  }
}

async function withdrawRegistration(reg: MyRegistration) {
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/my-registrations/${reg.id}`, {
      method: 'DELETE',
      headers: { Accept: 'application/json' },
      credentials: 'include',
    })
    if (res.ok) {
      await loadAll(true)
    } else {
      const errData = await res.json().catch(() => null)
      alert(resolveApiError(errData, t, te, t('errors.ACTION_FAILED')))
    }
  } finally {
    isMutating.value = false
  }
}

onMounted(async () => {
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  connectGlobalEvents()
  connectHubEvents()
  connectDraftEvents()
  connectBracketEvents()
  await Promise.all([loadAll(false), fetchUserAccounts()])
})
</script>

<template>
  <div class="hub-page">
    <div v-if="isLoading && !errorMsg" class="hub-fallback-wrap">
      <div class="state-card">{{ t('tournamentHub.loading') }}</div>
    </div>

    <div v-else-if="errorMsg && !hub" class="hub-fallback-wrap">
      <div class="state-card error">{{ errorMsg }}</div>
    </div>

    <template v-else-if="hub">
      <TournamentOverviewSummary
        :tournament-id="tournamentId"
        :tournament-status="hub.status"
        :bracket-state="wsEntry.bracketState"
      />

      <main class="hub-workspace">
        <section class="hub-board">
          <div class="board-header">
            <div v-if="availableTabs.length > 1" class="board-tabs">
              <button
                v-for="tab in availableTabs"
                :key="tab.key"
                type="button"
                class="board-tab"
                :class="{ active: activeTab === tab.key }"
                @click="activeTab = tab.key"
              >
                <span>{{ tab.label }}</span>
                <span class="tab-count">{{ tab.count }}</span>
              </button>
            </div>

            <div v-else class="board-title">
              <h2>{{ t('tournamentHub.tabs.lobby') }}</h2>
              <span class="tab-count">{{ participants.length }}</span>
            </div>

            <div v-if="activeTab === 'lobby'" class="board-controls">
              <input
                v-model="searchQuery"
                type="text"
                class="search-box"
                :placeholder="t('tournamentHub.lobby.searchPlaceholder')"
              />

              <button
                type="button"
                class="filter-toggle"
                :class="{ active: onlyCaptains }"
                @click="onlyCaptains = !onlyCaptains"
              >
                ★ {{ t('tournamentHub.lobby.onlyCaptains') }}
              </button>
            </div>
          </div>

          <TournamentLobbyTab
            v-if="activeTab === 'lobby'"
            :participants="participants"
            :current-user-id="authStore.user?.id"
            :search-query="searchQuery"
            :only-captains="onlyCaptains"
          />

          <TournamentTeamsTab
            v-else-if="activeTab === 'teams'"
            :teams="draftTeams"
            :draft-mode="hub.draftMode"
            :team-budget="hub.teamBudget"
            :my-team-id="hub.myTeam?.teamId"
            :current-user-id="authStore.user?.id"
          />
        </section>

        <aside class="hub-sidebar">
          <TournamentMyStatusBanner
            :hub="hub"
            :is-authenticated="authStore.isAuthenticated"
            :is-mutating="isMutating"
            @login="authStore.login"
            @open-register="handleOpenRegister"
            @toggle-captain="toggleMyCaptain"
            @withdraw="withdrawRegistration"
          />

          <div v-if="authStore.isAdmin" class="sidebar-card admin-mod-card">
            <div class="admin-mod-head">
              <span class="sidebar-card-title" style="margin-bottom: 0">
                {{ t('tournamentNav.registrations') }}
              </span>
              <span class="admin-mod-badge">{{ participants.length }}</span>
            </div>
            <p class="admin-mod-desc">{{ t('tournamentHub.adminModerationDesc') }}</p>
            <router-link
              :to="`/admin/tournaments/${tournamentId}/registrations`"
              class="admin-mod-btn"
            >
              <span>{{ t('tournamentHub.adminModerationCta') }}</span>
              <span aria-hidden="true">→</span>
            </router-link>
          </div>

          <div class="sidebar-card">
            <div class="sidebar-card-title">{{ t('tournamentHub.timeline.title') }}</div>
            <TournamentStageTimeline :hub="hub" orientation="vertical" />
          </div>
        </aside>
      </main>
    </template>

    <TournamentRegisterModal
      :tournament="registerTarget"
      :user-accounts="userAccounts"
      @close="registerTarget = null"
      @registered="handleRegistered"
    />
  </div>
</template>

<style scoped>
.hub-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background: var(--bg-canvas, #0b0a12);
  color: #f4f1f8;
  padding-bottom: 80px;
}

.hub-fallback-wrap {
  width: 100%;
  padding: 56px 5% 0;
}

.top-nav-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
}

.back-link {
  color: #9892a6;
  text-decoration: none;
  font-size: 13px;
  transition: color 0.15s ease;
}

.back-link:hover {
  color: #d8c3a5;
}

.admin-links {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.admin-chip {
  font-size: 12px;
  font-weight: 600;
  text-decoration: none;
  color: #f4f1f8;
  background: rgba(7, 6, 11, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.1);
  padding: 6px 12px;
  border-radius: 6px;
  transition: border-color 0.15s ease;
}

.admin-chip:hover {
  border-color: rgba(255, 255, 255, 0.24);
}

.admin-chip.accent {
  border-color: rgba(225, 29, 72, 0.42);
  color: #fda4af;
}

.hub-workspace {
  width: 100%;
  padding: 24px 5% 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr) 380px;
  gap: 22px;
  align-items: start;
}

.hub-sidebar {
  position: sticky;
  top: 96px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.sidebar-card {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 14px;
  padding: 20px;
}

.sidebar-card-title {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #d8c3a5;
  margin-bottom: 14px;
}

.hub-board {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 16px;
  overflow: hidden;
}

.board-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 14px;
  padding: 16px 24px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.board-title {
  display: inline-flex;
  align-items: center;
  gap: 10px;
}

.board-title h2 {
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  letter-spacing: 0.02em;
  color: #f4f1f8;
}

.board-tabs {
  display: flex;
  align-items: center;
  gap: 20px;
}

.board-tab {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: transparent;
  border: 0;
  border-bottom: 2px solid transparent;
  color: #9892a6;
  padding: 6px 2px;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition:
    color 0.15s ease,
    border-color 0.15s ease;
}

.board-tab:hover {
  color: #f4f1f8;
}

.board-tab.active {
  color: #f4f1f8;
  border-bottom-color: #e11d48;
}

.tab-count {
  font-size: 11px;
  font-weight: 700;
  padding: 1px 8px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  color: #d8c3a5;
}

.board-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.search-box {
  background: rgba(7, 6, 11, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #f4f1f8;
  padding: 7px 12px;
  border-radius: 7px;
  font-size: 13px;
  min-width: 230px;
  outline: none;
  transition: border-color 0.15s ease;
}

.search-box:focus {
  border-color: rgba(216, 195, 165, 0.45);
}

.filter-toggle {
  background: rgba(7, 6, 11, 0.7);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #9892a6;
  padding: 7px 12px;
  border-radius: 7px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.filter-toggle:hover {
  color: #f4f1f8;
  border-color: rgba(255, 255, 255, 0.22);
}

.filter-toggle.active {
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.42);
  color: #fbbf24;
}

.state-card {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 14px;
  padding: 40px 20px;
  text-align: center;
  color: #9892a6;
}

.state-card.error {
  border-color: rgba(225, 29, 72, 0.4);
  color: #fda4af;
}

@media (max-width: 1120px) {
  .hub-workspace {
    grid-template-columns: 1fr;
  }

  .hub-sidebar {
    position: static;
    order: -1;
  }
}

@media (max-width: 860px) {
  .board-header {
    padding-left: 16px;
    padding-right: 16px;
  }

  .search-box {
    min-width: 180px;
  }
}
.admin-mod-card {
  border-color: rgba(225, 29, 72, 0.28);
  background:
    radial-gradient(ellipse 80% 90% at 100% 0%, rgba(225, 29, 72, 0.1) 0%, transparent 70%),
    rgba(14, 12, 22, 0.94);
}

.admin-mod-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;
}

.admin-mod-badge {
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 800;
  background: rgba(225, 29, 72, 0.2);
  border: 1px solid rgba(251, 113, 133, 0.45);
  color: #fda4af;
}

.admin-mod-desc {
  margin: 0 0 12px;
  font-size: 12px;
  line-height: 1.45;
  color: #9892a6;
}

.admin-mod-btn {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 9px 13px;
  border-radius: 8px;
  text-decoration: none;
  font-size: 12px;
  font-weight: 700;
  color: #ffe4e6;
  background: rgba(225, 29, 72, 0.2);
  border: 1px solid rgba(251, 113, 133, 0.48);
  transition: all 0.16s ease;
}

.admin-mod-btn:hover {
  background: #e11d48;
  border-color: #fb7185;
  color: #ffffff;
  transform: translateY(-1px);
}

</style>
