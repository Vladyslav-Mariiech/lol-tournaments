<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import { resolveApiError } from '@/utils/apiError'
import AppHeader from '@/components/AppHeader.vue'
import TournamentRegisterModal from '@/components/tournaments/TournamentRegisterModal.vue'
import TournamentHubHero from '@/components/tournament-hub/TournamentHubHero.vue'
import TournamentMyStatusBanner from '@/components/tournament-hub/TournamentMyStatusBanner.vue'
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
const tournamentId = Number(route.params.id || 1)

const hub = ref<TournamentHub | null>(null)
const participants = ref<LobbyParticipant[]>([])
const draftTeams = ref<DraftTeamSummary[]>([])
const userAccounts = ref<LolAccount[]>([])

const activeTab = ref<HubTabKey>('lobby')
const hasAutoSelectedTeamsTab = ref(false)
const isLoading = ref(true)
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
      isLoading.value = true
      errorMsg.value = ''
    }

    const [hubRes, regRes, draftRes] = await Promise.all([
      fetch(`/api/tournaments/${tournamentId}`, { credentials: 'include' }),
      fetch(`/api/tournaments/${tournamentId}/registrations`, { credentials: 'include' }),
      fetch(`/api/tournaments/${tournamentId}/draft`, { credentials: 'include' }),
    ])

    if (!hubRes.ok) {
      if (!silent) {
        const errData = await hubRes.json().catch(() => null)
        throw new Error(resolveApiError(errData, t, te, t('errors.TOURNAMENT_NOT_FOUND')))
      }
      return
    }

    hub.value = await hubRes.json()

    if (regRes.ok) {
      const regData = await regRes.json()
      participants.value = regData.registrations ?? []
    }

    if (draftRes.ok) {
      const draftData = await draftRes.json()
      draftTeams.value = draftData.teams ?? []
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
  } finally {
    if (!silent) {
      isLoading.value = false
    }
  }
}

const { isConnected: isGlobalLive, connect: connectGlobalEvents } = useTopicRealtime(
  '/tournaments/events',
  () => loadAll(true),
)

const { isConnected: isHubLive, connect: connectHubEvents } = useTopicRealtime(
  `/tournaments/${tournamentId}`,
  () => loadAll(true),
  0,
)

const { isConnected: isDraftLive, connect: connectDraftEvents } = useTopicRealtime(
  `/tournaments/${tournamentId}/draft`,
  () => loadAll(true),
  0,
)

const isLiveConnected = computed(
  () => isGlobalLive.value || isHubLive.value || isDraftLive.value,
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
  await Promise.all([loadAll(false), fetchUserAccounts()])
})
</script>

<template>
  <div class="hub-page">
    <AppHeader />

    <main class="hub-container">
      <div class="top-nav-row">
        <router-link to="/tournaments" class="back-link">
          {{ t('tournamentHub.backToAll') }}
        </router-link>

        <div v-if="authStore.isAdmin" class="admin-links">
          <router-link to="/admin" class="admin-chip">
            {{ t('tournamentHub.adminPanel') }}
          </router-link>
          <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="admin-chip">
            {{ t('tournamentHub.moderateRoster') }}
          </router-link>
          <router-link :to="`/tournaments/${tournamentId}/draft`" class="admin-chip accent">
            {{ t('tournamentHub.manageDraft') }}
          </router-link>
        </div>
      </div>

      <div v-if="isLoading" class="state-card">{{ t('tournamentHub.loading') }}</div>
      <div v-else-if="errorMsg" class="state-card error">{{ errorMsg }}</div>

      <template v-else-if="hub">
        <TournamentHubHero
          :hub="hub"
          :captains-count="captainsCount"
          :is-live-connected="isLiveConnected"
        />

        <TournamentMyStatusBanner
          :hub="hub"
          :is-authenticated="authStore.isAuthenticated"
          :is-mutating="isMutating"
          @login="authStore.login"
          @open-register="handleOpenRegister"
          @toggle-captain="toggleMyCaptain"
          @withdraw="withdrawRegistration"
        />

        <div class="tabs-bar">
          <button
            v-for="tab in availableTabs"
            :key="tab.key"
            type="button"
            class="tab-btn"
            :class="{ active: activeTab === tab.key }"
            @click="activeTab = tab.key"
          >
            <span>{{ tab.label }}</span>
            <span class="tab-count">{{ tab.count }}</span>
          </button>
        </div>

        <TournamentLobbyTab
          v-if="activeTab === 'lobby'"
          :participants="participants"
          :current-user-id="authStore.user?.id"
        />

        <TournamentTeamsTab
          v-else-if="activeTab === 'teams'"
          :teams="draftTeams"
          :draft-mode="hub.draftMode"
          :team-budget="hub.teamBudget"
          :my-team-id="hub.myTeam?.teamId"
          :current-user-id="authStore.user?.id"
        />
      </template>
    </main>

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
  min-height: 100vh;
  background:
    radial-gradient(ellipse 75% 45% at 50% 0%, rgba(225, 29, 72, 0.1) 0%, transparent 65%),
    #07060b;
  color: #f4f1f8;
  padding: 108px 5% 80px;
}

.hub-container {
  max-width: 1220px;
  margin: 0 auto;
}

.top-nav-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 18px;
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
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.12);
  padding: 7px 12px;
  border-radius: 6px;
}

.admin-chip.accent {
  border-color: rgba(225, 29, 72, 0.45);
  color: #fda4af;
}

.tabs-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 14px;
}

.tab-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: rgba(14, 12, 22, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #9892a6;
  padding: 9px 16px;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.tab-btn.active {
  background: rgba(225, 29, 72, 0.18);
  border-color: rgba(225, 29, 72, 0.45);
  color: #fff;
}

.tab-count {
  font-size: 11px;
  padding: 1px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  color: #d8c3a5;
}

.state-card {
  background: rgba(14, 12, 22, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 40px 20px;
  text-align: center;
  color: #9892a6;
}

.state-card.error {
  border-color: rgba(225, 29, 72, 0.4);
  color: #fda4af;
}
</style>
