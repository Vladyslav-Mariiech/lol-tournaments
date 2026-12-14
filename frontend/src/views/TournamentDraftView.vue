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

const isLoading = computed(() => state.value === null)
const isBusy = ref(false)
const errorMsg = ref('')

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

async function startDraft(payload: StartDraftPayload) {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/init`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = data.error || t('draft.errors.initFailed')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function pickPlayer(player: PoolPlayer) {
  if (!player.canAfford || isBusy.value) return
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/pick`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ registrationId: player.id }),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = data.error || t('draft.errors.pickFailed')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function assignMemberRole(payload: {
  teamId: number
  registrationId: number
  role: CanonicalRole
}) {
  if (isBusy.value) return
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(
      `/api/tournaments/${tournamentId}/draft/teams/${payload.teamId}/assign-role`,
      {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          registrationId: payload.registrationId,
          role: payload.role,
        }),
      },
    )
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = data.error || t('draft.errors.pickFailed')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function triggerAutoPick(completeAll: boolean) {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/auto-pick`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ completeAll }),
    })
    const data = await res.json()
    if (res.ok) state.value = data
  } finally {
    isBusy.value = false
  }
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
  <div class="draft-page" :class="{ 'is-setup': state && !state.initialized }">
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
        v-else-if="state && !state.initialized"
        :tournament-id="tournamentId"
        :state="state"
        :is-admin="Boolean(state.canManage)"
        :is-busy="isBusy"
        :is-realtime-connected="isRealtimeConnected"
        @start="startDraft"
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
  --bg-obsidian: #07060b;
  --crimson: #e11d48;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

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
  background: rgba(225, 29, 72, 0.16);
  border: 1px solid rgba(225, 29, 72, 0.5);
  color: #fecdd3;
  padding: 10px 14px;
  border-radius: 8px;
  margin-bottom: 10px;
  font-size: 13px;
  flex-shrink: 0;
}

.loading-box {
  padding: 40px;
  text-align: center;
  color: var(--muted);
}

@media (max-width: 1024px) {
  .draft-page {
    height: auto;
    min-height: calc(100vh - var(--header-height));
    overflow-y: auto;
  }
}
</style>
