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
import TournamentRulesCard from '@/components/tournament-hub/TournamentRulesCard.vue'
import TournamentRulesModal from '@/components/tournament-hub/TournamentRulesModal.vue'
import TournamentFlowModal from '@/components/tournament-hub/TournamentFlowModal.vue'
import type {
  BriefTournamentStaff,
  DraftTeamSummary,
  LobbyParticipant,
  LolAccount,
  MyRegistration,
  Tournament,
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
const showRulesModal = ref(false)
const showFlowModal = ref(false)
const rulesInitialChapter = ref(0)
const rightHubTab = ref<'staff' | 'rules'>('staff')

function openRulesModal(chapterIndex = 0) {
  rulesInitialChapter.value = chapterIndex
  showRulesModal.value = true
}

function openRulesFromFlow() {
  showFlowModal.value = false
  openRulesModal(0)
}

const draftInitialized = computed(() => Boolean(wsEntry.value.draftState?.initialized))
const draftLobbyPhase = computed(
  () =>
    wsEntry.value.draftState?.lobbyPhase ??
    wsEntry.value.draftState?.tournament?.draftLobbyPhase ??
    hub.value?.draftLobbyPhase ??
    null,
)
const draftFinished = computed(
  () =>
    draftInitialized.value &&
    wsEntry.value.draftState?.currentPick === null &&
    draftTeams.value.length >= 2,
)
const willingCaptainsCount = computed(
  () => participants.value.filter((p) => p.isCaptainWilling).length,
)

const canManageTournament = computed(() => Boolean(hub.value?.canManage))
const coOrgQuery = ref('')
const coOrgCandidates = ref<BriefTournamentStaff[]>([])
const isSearchingCoOrgs = ref(false)
const isUpdatingCoOrgs = ref(false)
let coOrgSearchTimer: ReturnType<typeof setTimeout> | null = null

function handleCoOrgSearchInput() {
  if (coOrgSearchTimer) {
    clearTimeout(coOrgSearchTimer)
  }
  const q = coOrgQuery.value.trim()
  if (q.length < 2) {
    coOrgCandidates.value = []
    return
  }
  coOrgSearchTimer = setTimeout(async () => {
    isSearchingCoOrgs.value = true
    try {
      const res = await fetch(
        `/api/tournaments/${tournamentId}/co-organizers/candidates?q=${encodeURIComponent(q)}`,
        { credentials: 'include' },
      )
      if (res.ok) {
        coOrgCandidates.value = await res.json()
      }
    } finally {
      isSearchingCoOrgs.value = false
    }
  }, 240)
}

async function addCoOrganizer(candidate: BriefTournamentStaff) {
  if (isUpdatingCoOrgs.value) return
  isUpdatingCoOrgs.value = true
  try {
    const res = await fetch(`/api/tournaments/${tournamentId}/co-organizers`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'include',
      body: JSON.stringify({ userId: candidate.id }),
    })
    if (res.ok) {
      coOrgQuery.value = ''
      coOrgCandidates.value = []
      await loadAll(true)
    } else {
      const errData = await res.json().catch(() => null)
      alert(resolveApiError(errData, t, te, t('errors.ACTION_FAILED')))
    }
  } finally {
    isUpdatingCoOrgs.value = false
  }
}

async function removeCoOrganizer(userId: number) {
  if (isUpdatingCoOrgs.value) return
  isUpdatingCoOrgs.value = true
  try {
    const res = await fetch(`/api/tournaments/${tournamentId}/co-organizers/${userId}`, {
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
    isUpdatingCoOrgs.value = false
  }
}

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

async function confirmMyCheckin() {
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/confirm`, {
      method: 'POST',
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

async function openTournamentCheckin() {
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/open`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'include',
      body: JSON.stringify({ durationMinutes: 30 }),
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

async function cancelMyCheckin() {
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/confirm`, {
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

async function resetTournamentCheckin() {
  if (!window.confirm(t('tournamentHub.checkin.adminResetConfirm'))) return
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/reset`, {
      method: 'POST',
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

async function confirmAllTournamentCheckin(includeStandby = false) {
  const pendingCount = hub.value?.checkinStats?.pending ?? 0
  const standbyCount = hub.value?.checkinStats?.standby ?? 0
  const count = includeStandby ? pendingCount + standbyCount : pendingCount
  if (count <= 0) return

  const confirmKey = includeStandby
    ? 'tournamentHub.checkin.adminRestoreStandbyConfirm'
    : 'tournamentHub.checkin.adminConfirmAllConfirm'
  if (!window.confirm(t(confirmKey, { count }))) return

  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/confirm-all`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'include',
      body: JSON.stringify({ includeStandby }),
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

async function closeTournamentCheckin() {
  if (!window.confirm(t('tournamentHub.checkin.adminCloseConfirm'))) return
  try {
    isMutating.value = true
    const res = await fetch(`/api/tournaments/${tournamentId}/checkin/close`, {
      method: 'POST',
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
    <main v-if="isLoading && !errorMsg" class="hub-workspace" aria-hidden="true">
      <section class="hub-board">
        <div class="board-header">
          <div class="skeleton-block" style="width: 170px; height: 20px"></div>
          <div class="skeleton-block" style="width: 240px; height: 32px"></div>
        </div>
        <div style="padding: 16px 24px; display: flex; flex-direction: column; gap: 12px">
          <div
            v-for="n in 7"
            :key="n"
            style="display: grid; grid-template-columns: 32px 1.4fr 1fr 1fr 90px; gap: 12px; align-items: center; padding: 8px 0"
          >
            <div class="skeleton-block" style="width: 22px; height: 14px"></div>
            <div style="display: flex; align-items: center; gap: 10px">
              <div class="skeleton-block" style="width: 32px; height: 32px; border-radius: 50%"></div>
              <div class="skeleton-block" style="width: 135px; height: 15px"></div>
            </div>
            <div class="skeleton-block" style="width: 105px; height: 22px"></div>
            <div class="skeleton-block" style="width: 90px; height: 16px"></div>
            <div class="skeleton-block" style="width: 76px; height: 22px; justify-self: end"></div>
          </div>
        </div>
      </section>

      <aside class="hub-sidebar">
        <div class="sidebar-card">
          <div class="skeleton-block" style="width: 140px; height: 12px; margin-bottom: 14px"></div>
          <div class="skeleton-block" style="width: 100%; height: 48px; margin-bottom: 12px"></div>
          <div class="skeleton-block" style="width: 100%; height: 36px"></div>
        </div>
        <div class="sidebar-card">
          <div class="skeleton-block" style="width: 130px; height: 12px; margin-bottom: 16px"></div>
          <div class="skeleton-block" style="width: 100%; height: 130px"></div>
        </div>
      </aside>
    </main>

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
        <!-- 1. Компактная горизонтальная шкала этапов -->
        <div class="hub-timeline-bar">
          <TournamentStageTimeline :hub="hub" orientation="horizontal" />
        </div>

        <!-- 2. Статус игрока и панель организатора в один ряд над списком -->
        <div class="hub-action-row has-staff">
          <TournamentMyStatusBanner
            :hub="hub"
            :is-authenticated="authStore.isAuthenticated"
            :is-mutating="isMutating"
            :wide="false"
            @login="authStore.login"
            @open-register="handleOpenRegister"
            @toggle-captain="toggleMyCaptain"
            @withdraw="withdrawRegistration"
            @confirm-checkin="confirmMyCheckin"
            @cancel-checkin="cancelMyCheckin"
          />

          <!-- Правый блок: регламент для игроков, переключатель Заявки / Регламент для стаффа -->
          <TournamentRulesCard
            v-if="!canManageTournament"
            :hub="hub"
            @open-rules="openRulesModal"
          />

          <div v-else class="sidebar-card admin-mod-card">
            <div class="admin-mod-head">
              <div class="staff-title-group">
                <span class="sidebar-card-title" style="margin-bottom: 0">
                  {{ rightHubTab === 'staff' ? t('tournamentNav.registrations') : t('tournamentHub.rules.cardTitle') }}
                </span>
                <span v-if="rightHubTab === 'staff'" class="staff-only-badge">
                  <svg width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                    <path d="M8 1.8L13.2 3.9V7.7C13.2 11.1 11 13.7 8 14.6C5 13.7 2.8 11.1 2.8 7.7V3.9L8 1.8Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" />
                  </svg>
                  {{ t('tournamentHub.staffBadge') }}
                </span>
              </div>

              <div class="admin-head-controls">
                <div class="right-slot-switcher">
                <button
                  type="button"
                  class="slot-switch-btn"
                  :class="{ active: rightHubTab === 'staff' }"
                  @click="rightHubTab = 'staff'"
                >
                  {{ t('tournamentHub.rules.staffTab') }} ({{ participants.length }})
                </button>
                <button
                  type="button"
                  class="slot-switch-btn"
                  :class="{ active: rightHubTab === 'rules' }"
                  @click="rightHubTab = 'rules'"
                >
                  {{ t('tournamentHub.rules.rulesTab') }}
                </button>
              </div>
                <button
                  type="button"
                  class="flow-help-btn"
                  :title="t('tournamentHub.flow.btnHint')"
                  :aria-label="t('tournamentHub.flow.btnHint')"
                  @click="showFlowModal = true"
                >
                  ?
                </button>
              </div>
            </div>

            <TournamentRulesCard
              v-if="rightHubTab === 'rules'"
              :hub="hub"
              embedded
              @open-rules="openRulesModal"
            />

            <template v-else>
              <p class="admin-mod-desc">{{ t('tournamentHub.adminModerationDesc') }}</p>

              <div class="admin-mod-columns">
                <div class="admin-mod-col">
                  <div
                    v-if="['registration', 'checkin', 'closed'].includes(hub.status)"
                    class="checkin-admin-panel"
                  >
                    <div class="checkin-stats-pills">
                      <span class="ci-stat ok">
                        <svg width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                          <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        {{ hub.checkinStats?.confirmed ?? 0 }} {{ t('tournamentHub.checkin.statConfirmed') }}
                      </span>
                      <span class="ci-stat wait">
                        <svg width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                          <circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.6" />
                          <path d="M8 5.2V8.2L10 9.4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" />
                        </svg>
                        {{ hub.checkinStats?.pending ?? 0 }} {{ t('tournamentHub.checkin.statPending') }}
                      </span>
                      <span v-if="(hub.checkinStats?.standby ?? 0) > 0" class="ci-stat standby">
                        {{ hub.checkinStats?.standby ?? 0 }} {{ t('tournamentHub.checkin.statStandby') }}
                      </span>
                    </div>

                    <div class="checkin-admin-actions">
                      <router-link
                        v-if="hub.status === 'closed'"
                        :to="`/tournaments/${tournamentId}/draft`"
                        class="ci-admin-btn next-stage"
                        @mouseenter="workspaceStore.prefetch(tournamentId, { draft: true })"
                        @focusin="workspaceStore.prefetch(tournamentId, { draft: true })"
                      >
                        {{ t('tournamentHub.flow.openDraftSetupBtn') }} →
                      </router-link>
                      <button
                        v-if="['registration', 'checkin'].includes(hub.status) && (hub.checkinStats?.pending ?? 0) > 0"
                        type="button"
                        class="ci-admin-btn confirm-all"
                        :disabled="isMutating"
                        @click="confirmAllTournamentCheckin(false)"
                      >
                        {{ t('tournamentHub.checkin.adminConfirmAllBtn', { count: hub.checkinStats?.pending ?? 0 }) }}
                      </button>
                      <button
                        v-else-if="hub.status === 'closed' && ((hub.checkinStats?.pending ?? 0) > 0 || (hub.checkinStats?.standby ?? 0) > 0)"
                        type="button"
                        class="ci-admin-btn confirm-all"
                        :disabled="isMutating"
                        @click="confirmAllTournamentCheckin(true)"
                      >
                        {{ t('tournamentHub.checkin.adminRestoreStandbyBtn', { count: (hub.checkinStats?.pending ?? 0) + (hub.checkinStats?.standby ?? 0) }) }}
                      </button>
                      <button
                        v-if="hub.status !== 'checkin'"
                        type="button"
                        class="ci-admin-btn open"
                        :disabled="isMutating"
                        @click="openTournamentCheckin"
                      >
                        {{ t('tournamentHub.checkin.adminOpenBtn') }}
                      </button>
                      <template v-else>
                        <button
                          type="button"
                          class="ci-admin-btn close"
                          :disabled="isMutating"
                          @click="closeTournamentCheckin"
                        >
                          {{ t('tournamentHub.checkin.adminCloseBtn') }}
                        </button>
                        <button
                          type="button"
                          class="ci-admin-btn reset"
                          :disabled="isMutating"
                          @click="resetTournamentCheckin"
                        >
                          {{ t('tournamentHub.checkin.adminResetBtn') }}
                        </button>
                      </template>
                      <button
                        v-if="hub.status === 'closed' && ((hub.checkinStats?.confirmed ?? 0) > 0 || (hub.checkinStats?.standby ?? 0) > 0)"
                        type="button"
                        class="ci-admin-btn reset"
                        :disabled="isMutating"
                        @click="resetTournamentCheckin"
                      >
                        {{ t('tournamentHub.checkin.adminResetBtn') }}
                      </button>
                    </div>
                  </div>

                </div>

                <div class="coorg-section">
                  <div class="coorg-head">
                    <span class="coorg-label">{{ t('tournamentHub.staff.title') }}</span>
                    <span v-if="hub.createdBy" class="coorg-owner-tag">
                      {{ t('tournamentHub.staff.host') }}: {{ hub.createdBy.username }}
                    </span>
                  </div>

                  <div v-if="hub.coOrganizers && hub.coOrganizers.length > 0" class="coorg-list">
                    <div v-for="co in hub.coOrganizers" :key="co.id" class="coorg-chip">
                      <span class="coorg-chip-name">
                        {{ co.username }}
                        <small v-if="co.primaryRiotId">· {{ co.primaryRiotId }}</small>
                      </span>
                      <button
                        type="button"
                        class="coorg-remove-btn"
                        :disabled="isUpdatingCoOrgs"
                        :title="t('tournamentHub.staff.removeHint')"
                        @click="removeCoOrganizer(co.id)"
                      >
                        ×
                      </button>
                    </div>
                  </div>
                  <p v-else class="coorg-empty">{{ t('tournamentHub.staff.empty') }}</p>

                  <div class="coorg-search-wrap">
                    <input
                      v-model="coOrgQuery"
                      type="text"
                      class="coorg-input"
                      :placeholder="t('tournamentHub.staff.searchPlaceholder')"
                      @input="handleCoOrgSearchInput"
                    />
                    <div v-if="coOrgCandidates.length > 0" class="coorg-results">
                      <button
                        v-for="cand in coOrgCandidates"
                        :key="cand.id"
                        type="button"
                        class="coorg-result-item"
                        :disabled="isUpdatingCoOrgs"
                        @click="addCoOrganizer(cand)"
                      >
                        <span>{{ cand.username }}</span>
                        <span class="coorg-result-meta">
                          {{ cand.primaryRiotId || cand.discordUsername || '' }}
                        </span>
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              <router-link
                :to="`/admin/tournaments/${tournamentId}/registrations`"
                class="admin-mod-btn"
              >
                <span>{{ t('tournamentHub.adminModerationCta') }}</span>
                <span aria-hidden="true">→</span>
              </router-link>
            </template>
          </div>
        </div>

        <!-- 3. Таблица участников / команд на всю ширину -->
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
                <svg width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true" style="flex-shrink:0;vertical-align:-1px">
                  <path d="M8 2.1L9.75 5.65L13.67 6.22L10.83 8.98L11.5 12.88L8 11.04L4.5 12.88L5.17 8.98L2.33 6.22L6.25 5.65L8 2.1Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" />
                </svg>
                {{ t('tournamentHub.lobby.onlyCaptains') }}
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
      </main>
    </template>

    <TournamentRegisterModal
      :tournament="registerTarget"
      :user-accounts="userAccounts"
      @close="registerTarget = null"
      @registered="handleRegistered"
    />

    <TournamentRulesModal
      v-if="hub"
      :show="showRulesModal"
      :tournament-name="hub.name"
      :rules="hub.rules"
      :team-budget="hub.teamBudget"
      :draft-mode="hub.draftMode"
      :initial-chapter="rulesInitialChapter"
      @close="showRulesModal = false"
    />

    <TournamentFlowModal
      v-if="hub"
      :show="showFlowModal"
      :tournament-id="tournamentId"
      :status="hub.status"
      :draft-lobby-phase="draftLobbyPhase"
      :draft-initialized="draftInitialized"
      :draft-finished="draftFinished"
      :confirmed-count="hub.checkinStats?.confirmed ?? 0"
      :pending-count="hub.checkinStats?.pending ?? 0"
      :standby-count="hub.checkinStats?.standby ?? 0"
      :captains-count="willingCaptainsCount"
      :max-teams="hub.maxTeams"
      :can-manage="canManageTournament"
      @close="showFlowModal = false"
      @open-rules="openRulesFromFlow"
    />
  </div>
</template>

<style scoped>
.hub-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background: var(--bg-canvas, var(--bg-canvas));
  color: var(--text-primary);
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
  color: var(--text-muted);
  text-decoration: none;
  font-size: 13px;
  transition: color 0.15s ease;
}

.back-link:hover {
  color: var(--accent-secondary);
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
  color: var(--text-primary);
  background: rgba(var(--bg-deep-rgb), 0.65);
  border: 1px solid rgba(255, 255, 255, 0.1);
  padding: 6px 12px;
  border-radius: 6px;
  transition: border-color 0.15s ease;
}

.admin-chip:hover {
  border-color: rgba(255, 255, 255, 0.24);
}

.admin-chip.accent {
  border-color: rgba(var(--accent-primary-rgb), 0.42);
  color: #fda4af;
}

.hub-workspace {
  width: 100%;
  padding: 20px 5% 0;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.hub-timeline-bar {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 14px;
  padding: 14px 20px;
}

.hub-action-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 18px;
  align-items: stretch;
}

.hub-action-row.has-staff {
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
}

.admin-mod-columns {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 14px;
  align-items: start;
  margin-bottom: 14px;
}

.admin-mod-col {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.sidebar-card {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 14px;
  padding: 20px;
}

.coorg-section {
  padding-left: 14px;
  border-left: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.coorg-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.coorg-label {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.coorg-owner-tag {
  font-size: 11px;
  color: var(--text-muted);
}

.coorg-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.coorg-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 8px 4px 10px;
  border-radius: 999px;
  background: var(--bg-surface-2, #171525);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.24);
  font-size: 12px;
  color: var(--text-primary);
}

.coorg-chip-name small {
  color: var(--text-muted);
  font-size: 11px;
}

.coorg-remove-btn {
  border: 0;
  background: transparent;
  color: var(--text-muted);
  font-size: 14px;
  line-height: 1;
  cursor: pointer;
  padding: 0 2px;
}

.coorg-remove-btn:hover {
  color: #fb7185;
}

.coorg-empty {
  margin: 0;
  font-size: 12px;
  color: var(--text-muted);
}

.coorg-search-wrap {
  position: relative;
}

.coorg-input {
  width: 100%;
  box-sizing: border-box;
  background: var(--bg-canvas);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 8px;
  padding: 8px 10px;
  font-size: 12.5px;
  color: var(--text-primary);
}

.coorg-input:focus {
  outline: none;
  border-color: rgba(var(--accent-secondary-rgb), 0.48);
}

.coorg-results {
  margin-top: 6px;
  display: flex;
  flex-direction: column;
  border-radius: 8px;
  overflow: hidden;
  background: var(--bg-surface-2, #171525);
  border: 1px solid rgba(255, 255, 255, 0.12);
}

.coorg-result-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 7px 10px;
  background: transparent;
  border: 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  color: var(--text-primary);
  font-size: 12.5px;
  text-align: left;
  cursor: pointer;
}

.coorg-result-item:last-child {
  border-bottom: 0;
}

.coorg-result-item:hover {
  background: rgba(var(--accent-secondary-rgb), 0.1);
}

.coorg-result-meta {
  font-size: 11px;
  color: var(--text-muted);
}

.sidebar-card-title {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--accent-secondary);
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
  color: var(--text-primary);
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
  color: var(--text-muted);
  padding: 6px 2px;
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition:
    color 0.15s ease,
    border-color 0.15s ease;
}

.board-tab:hover {
  color: var(--text-primary);
}

.board-tab.active {
  color: var(--text-primary);
  border-bottom-color: var(--accent-primary);
}

.tab-count {
  font-size: 11px;
  font-weight: 700;
  padding: 1px 8px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  color: var(--accent-secondary);
}

.board-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.search-box {
  background: rgba(var(--bg-deep-rgb), 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--text-primary);
  padding: 7px 12px;
  border-radius: 7px;
  font-size: 13px;
  min-width: 230px;
  outline: none;
  transition: border-color 0.15s ease;
}

.search-box:focus {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.filter-toggle {
  background: rgba(var(--bg-deep-rgb), 0.7);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--text-muted);
  padding: 7px 12px;
  border-radius: 7px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.filter-toggle:hover {
  color: var(--text-primary);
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
  color: var(--text-muted);
}

.state-card.error {
  border-color: rgba(var(--accent-primary-rgb), 0.4);
  color: #fda4af;
}

@media (max-width: 1120px) {
  .hub-action-row.has-staff {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 720px) {
  .admin-mod-columns {
    grid-template-columns: 1fr;
  }

  .coorg-section {
    padding-left: 0;
    padding-top: 12px;
    border-left: 0;
    border-top: 1px solid rgba(255, 255, 255, 0.08);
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
  display: flex;
  flex-direction: column;
  border-color: rgba(var(--accent-primary-rgb), 0.28);
  background:
    radial-gradient(ellipse 80% 90% at 100% 0%, rgba(var(--accent-primary-rgb), 0.1) 0%, transparent 70%),
    rgba(var(--bg-surface-rgb), 0.94);
}

.admin-mod-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 28px;
  margin-bottom: 12px;
}

.admin-mod-badge {
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 800;
  background: rgba(var(--accent-primary-rgb), 0.2);
  border: 1px solid rgba(251, 113, 133, 0.45);
  color: #fda4af;
}

.admin-mod-desc {
  margin: 0 0 12px;
  font-size: 12.5px;
  line-height: 1.45;
  color: var(--text-muted);
}

.admin-mod-btn {
  display: flex;
  min-height: 40px;
  margin-top: auto;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 9px 13px;
  border-radius: 8px;
  text-decoration: none;
  font-size: 12px;
  font-weight: 700;
  color: #ffe4e6;
  background: rgba(var(--accent-primary-rgb), 0.2);
  border: 1px solid rgba(251, 113, 133, 0.48);
  transition: all 0.16s ease;
}

.admin-mod-btn:hover {
  background: var(--accent-primary);
  border-color: #fb7185;
  color: #ffffff;
  transform: translateY(-1px);
}


.checkin-admin-panel {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px 12px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  margin-bottom: 0;
}

.checkin-stats-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.staff-card-head,
.staff-title-group {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.staff-title-group {
  justify-content: flex-start;
}

.staff-only-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 7px;
  border-radius: 5px;
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  color: var(--accent-secondary);
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  flex-shrink: 0;
}

.admin-mod-card,
.staff-card {
  border-left: 2px solid rgba(var(--accent-secondary-rgb), 0.42);
}

.ci-stat {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
}

.ci-stat.ok {
  background: rgba(16, 185, 129, 0.14);
  color: #6ee7b7;
}

.ci-stat.wait {
  background: rgba(245, 158, 11, 0.14);
  color: #fcd34d;
}

.ci-stat.standby {
  background: rgba(239, 68, 68, 0.14);
  color: #fca5a5;
}

.checkin-admin-actions {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.ci-admin-btn {
  width: 100%;
  padding: 7px 11px;
  border-radius: 7px;
  font-size: 11.5px;
  font-weight: 700;
  cursor: pointer;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.05);
  color: var(--text-primary);
}

.ci-admin-btn.open {
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border-color: rgba(var(--accent-secondary-rgb), 0.34);
  color: var(--accent-secondary);
}

.ci-admin-btn.open:hover:not(:disabled) {
  background: rgba(var(--accent-secondary-rgb), 0.18);
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
}

.ci-admin-btn.confirm-all {
  background: rgba(16, 185, 129, 0.12);
  border-color: rgba(16, 185, 129, 0.36);
  color: #6ee7b7;
}

.ci-admin-btn.confirm-all:hover:not(:disabled) {
  background: rgba(16, 185, 129, 0.2);
  border-color: rgba(16, 185, 129, 0.56);
}

.ci-admin-btn.reset {
  background: transparent;
  border-color: rgba(255, 255, 255, 0.14);
  color: var(--text-muted);
}

.ci-admin-btn.reset:hover:not(:disabled) {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.3);
}

.ci-admin-btn.close {
  background: rgba(var(--accent-primary-rgb), 0.1);
  border-color: rgba(var(--accent-primary-rgb), 0.34);
  color: #fda4af;
}

.ci-admin-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.right-slot-switcher {
  display: inline-flex;
  padding: 2px;
  border-radius: 7px;
  background: rgba(var(--bg-deep-rgb), 0.75);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.slot-switch-btn {
  padding: 4px 9px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: var(--text-muted);
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.slot-switch-btn.active {
  background: rgba(var(--accent-primary-rgb), 0.22);
  color: var(--text-primary);
}

.admin-head-controls {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.flow-help-btn {
  width: 26px;
  height: 26px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(var(--bg-deep-rgb), 0.75);
  color: var(--text-muted);
  font-size: 12px;
  font-weight: 800;
  cursor: pointer;
  transition: color 0.15s ease, border-color 0.15s ease, background-color 0.15s ease;
}

.flow-help-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
  background: rgba(var(--accent-secondary-rgb), 0.12);
}

.ci-admin-btn.next-stage {
  display: block;
  text-align: center;
  text-decoration: none;
  background: rgba(var(--accent-primary-rgb), 0.16);
  border-color: rgba(var(--accent-primary-rgb), 0.48);
  color: #fff;
}

.ci-admin-btn.next-stage:hover {
  background: rgba(var(--accent-primary-rgb), 0.26);
  border-color: rgba(var(--accent-primary-rgb), 0.68);
}

/* mobile-responsive: hub moderation */
@media (max-width: 680px) {
  .sidebar-card {
    padding: 16px;
  }

  .admin-mod-head {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }

  .staff-title-group {
    flex-wrap: wrap;
    gap: 6px 8px;
  }

  .staff-only-badge {
    white-space: nowrap;
  }

  .admin-head-controls {
    width: 100%;
    justify-content: space-between;
  }

  .right-slot-switcher {
    flex: 1;
    min-width: 0;
  }

  .slot-switch-btn {
    flex: 1;
    white-space: nowrap;
    padding: 5px 8px;
    text-align: center;
  }

  .flow-help-btn {
    flex-shrink: 0;
  }

  .coorg-head {
    flex-wrap: wrap;
    align-items: baseline;
    gap: 4px 10px;
  }

  .coorg-owner-tag {
    overflow-wrap: anywhere;
  }
}
</style>
