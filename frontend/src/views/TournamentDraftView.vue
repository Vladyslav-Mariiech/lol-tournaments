<script setup lang="ts">
import { ref, computed, watch, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useDraftRealtime } from '@/composables/useDraftRealtime'
import { useDraftSounds } from '@/composables/useDraftSounds'
import DraftLobbySetup, { type StartDraftPayload } from '@/components/draft/DraftLobbySetup.vue'
import DraftLiveArena from '@/components/draft/DraftLiveArena.vue'
import type { CanonicalRole } from '@/utils/lolRoles'
import type { DraftState, PoolPlayer } from '@/types/draft'

const route = useRoute()
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const { t } = useI18n()

const tournamentId = Number(route.params.id || 1)
const wsEntry = computed(() => workspaceStore.ensure(tournamentId))

const state = computed<DraftState | null>({
  get: () => wsEntry.value.draftState,
  set: (next) => {
    workspaceStore.setDraftState(tournamentId, next)
  },
})

const isFetching = ref(false)
const isLoading = computed(() => isFetching.value && state.value === null)
const isBusy = ref(false)
const errorMsg = ref('')

const isPreDraftLobby = computed(() => {
  if (!state.value) return false
  if (!state.value.initialized) return true
  const phase = state.value.lobbyPhase ?? state.value.tournament?.draftLobbyPhase ?? 'live'
  return phase !== 'live'
})

const {
  isMuted: localMuted,
  toggleMute: toggleLocalMute,
  playPickLockSound,
  playYourTurnSound,
} = useDraftSounds()

const isMuted = computed(() => wsEntry.value.isDraftMuted || localMuted.value)

function toggleMute() {
  toggleLocalMute()
  wsEntry.value.isDraftMuted = localMuted.value
}

async function fetchDraftState(silent = false) {
  try {
    if (!silent) {
      isFetching.value = true
      errorMsg.value = ''
    }
    const res = await fetch(`/api/tournaments/${tournamentId}/draft`, {
      credentials: 'include',
      cache: 'no-store',
    })
    const data = await res.json()
    if (!res.ok) throw new Error(data.error || t('draft.errors.loadFailed'))
    state.value = data
  } catch (e: unknown) {
    if (!silent) {
      errorMsg.value = e instanceof Error ? e.message : t('draft.errors.networkError')
    }
  } finally {
    if (!silent) {
      isFetching.value = false
    }
  }
}

const { isRealtimeConnected, connect } = useDraftRealtime(tournamentId, state, isBusy, () =>
  fetchDraftState(true),
)

watch(
  () => state.value?.currentPick?.captainUserId,
  (newCaptainId, oldCaptainId) => {
    if (
      newCaptainId &&
      newCaptainId !== oldCaptainId &&
      authStore.user?.id &&
      newCaptainId === authStore.user.id
    ) {
      playYourTurnSound()
    }
  },
)

async function postDraftAction(path: string, body?: Record<string, unknown>, fallbackError?: string) {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft${path}`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body ?? {}),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = data.error || fallbackError || t('draft.errors.initFailed')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function startDraft(payload: StartDraftPayload) {
  await postDraftAction('/init', payload as unknown as Record<string, unknown>, t('draft.errors.initFailed'))
}

async function advanceRankCheck() {
  await postDraftAction('/advance-rank-check', {}, t('draft.errors.initFailed'))
}

async function rollTieBreaker(payload: { teamId?: number; rollAll?: boolean; rerollGroup?: string }) {
  await postDraftAction('/roll', payload, t('draft.errors.initFailed'))
}

async function toggleCaptainReady(payload: { teamId?: number; isReady: boolean }) {
  await postDraftAction('/ready', payload, t('draft.errors.initFailed'))
}

async function reorderSeeds(teamIds: number[]) {
  await postDraftAction('/reorder-seeds', { teamIds }, t('draft.errors.initFailed'))
}

async function launchLiveDraft(force = false) {
  await postDraftAction('/launch', { force }, t('draft.errors.initFailed'))
}

async function pickPlayer(player: PoolPlayer) {
  if (!player.canAfford || isBusy.value) return
  await postDraftAction('/pick', { registrationId: player.id }, t('draft.errors.pickFailed'))
}

async function assignMemberRole(payload: {
  teamId: number
  registrationId: number
  role: CanonicalRole
}) {
  if (isBusy.value) return
  await postDraftAction(
    `/teams/${payload.teamId}/assign-role`,
    {
      registrationId: payload.registrationId,
      role: payload.role,
    },
    t('draft.errors.pickFailed'),
  )
}

async function triggerAutoPick(completeAll: boolean) {
  await postDraftAction('/auto-pick', { completeAll }, t('draft.errors.pickFailed'))
}

async function resetDraft() {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/reset`, {
      method: 'DELETE',
      credentials: 'include',
    })
    const data = await res.json()
    if (res.ok) {
      state.value = data
    }
  } finally {
    isBusy.value = false
  }
}

onMounted(async () => {
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  connect()
  wsEntry.value.isRealtimeConnected = true
  await fetchDraftState(state.value !== null)
})
</script>

<template>
  <div class="draft-page" :class="{ 'is-setup': isPreDraftLobby }">
    <main class="arena-shell">
      <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>
      <div
        v-if="isLoading"
        style="padding: 20px 3.5%; display: flex; flex-direction: column; gap: 18px"
        aria-hidden="true"
      >
        <div
          style="display: flex; justify-content: space-between; align-items: center; padding: 14px 18px; border-radius: 14px; background: #12101d; border: 1px solid rgba(255,255,255,0.08)"
        >
          <div class="skeleton-block" style="width: 220px; height: 20px"></div>
          <div class="skeleton-block" style="width: 150px; height: 32px"></div>
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px">
          <div
            v-for="n in 4"
            :key="n"
            style="padding: 16px; border-radius: 14px; background: #12101d; border: 1px solid rgba(255,255,255,0.08); display: flex; flex-direction: column; gap: 10px"
          >
            <div class="skeleton-block" style="width: 140px; height: 18px"></div>
            <div v-for="r in 5" :key="r" class="skeleton-block" style="width: 100%; height: 34px"></div>
          </div>
        </div>
      </div>

      <DraftLobbySetup
        v-else-if="state && isPreDraftLobby"
        :tournament-id="tournamentId"
        :state="state"
        :current-user-id="authStore.user?.id"
        :is-admin="Boolean(state.canManage)"
        :is-busy="isBusy"
        :is-realtime-connected="isRealtimeConnected"
        @start="startDraft"
        @advance-rank-check="advanceRankCheck"
        @roll="rollTieBreaker"
        @toggle-ready="toggleCaptainReady"
        @reorder-seeds="reorderSeeds"
        @launch="launchLiveDraft"
        @reset="resetDraft"
      />

      <DraftLiveArena
        v-else-if="state && state.initialized"
        :tournament-id="tournamentId"
        :state="state"
        :current-user-id="authStore.user?.id"
        :is-authenticated="authStore.isAuthenticated"
        :is-admin="Boolean(state.canManage)"
        :is-busy="isBusy"
        :is-muted="isMuted"
        :is-realtime-connected="isRealtimeConnected"
        @pick="pickPlayer"
        @auto-pick="triggerAutoPick"
        @reset="resetDraft"
        @toggle-mute="toggleMute"
        @new-pick="playPickLockSound"
        @assign-role="assignMemberRole"
      />
    </main>
  </div>
</template>

<style scoped>
.draft-page {
  --bg-obsidian: var(--bg-deep);
  --crimson: var(--accent-primary);
  --pearl: var(--text-primary);
  --muted: var(--text-muted);
  --champagne: var(--accent-secondary);

  position: relative;
  height: calc(100vh - var(--header-height));
  overflow: hidden;
  display: flex;
  flex-direction: column;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding-top: 8px;
  padding-bottom: 10px;
}

.draft-page.is-setup {
  padding-top: 0;
  padding-bottom: 0;
  height: auto;
  min-height: calc(100vh - var(--header-height));
  overflow: visible;
}

.arena-shell {
  position: relative;
  z-index: 2;
  width: 97%;
  max-width: 1840px;
  margin: 0 auto;
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.draft-page:has(.arena-workspace.pool-collapsed) .arena-shell {
  width: 100%;
  max-width: none;
}

.draft-page.is-setup .arena-shell {
  width: 100%;
  max-width: none;
  margin: 0;
  padding: 24px 5% 56px;
}

.error-banner {
  background: rgba(var(--accent-primary-rgb), 0.16);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.5);
  color: #fecdd3;
  padding: 10px 14px;
  border-radius: 8px;
  margin-bottom: 10px;
  font-size: 13px;
  flex-shrink: 0;
}

@media (max-width: 1024px) {
  .draft-page {
    height: auto;
    min-height: calc(100vh - var(--header-height));
    overflow-y: auto;
  }
}
</style>
