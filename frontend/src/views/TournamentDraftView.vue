<script setup lang="ts">
import { ref, computed, watch, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useDraftRealtime } from '@/composables/useDraftRealtime'
import { useDraftSounds } from '@/composables/useDraftSounds'
import AppHeader from '@/components/AppHeader.vue'
import DraftTeamCard from '@/components/draft/DraftTeamCard.vue'
import DraftPoolSidebar from '@/components/draft/DraftPoolSidebar.vue'
import DraftPickSplash from '@/components/draft/DraftPickSplash.vue'
import PlayerLobbyBanner from '@/components/ranked/PlayerLobbyBanner.vue'
import type { DraftState, PoolPlayer, TimelinePick } from '@/types/draft'

const COST_TIERS = ['Challenger', 'Grandmaster', 'Master', 'Diamond', 'Emerald', 'Platinum', 'Gold']

const route = useRoute()
const authStore = useAuthStore()
const { t } = useI18n()
const tournamentId = Number(route.params.id || 1)

const state = ref<DraftState | null>(null)
const isLoading = ref(true)
const isBusy = ref(false)
const errorMsg = ref('')
const hoveredPlayer = ref<PoolPlayer | null>(null)
const viewMode = ref<'grid' | 'clash'>('grid')

// Настройки перед стартом драфта
const teamCount = ref<4 | 8 | 12 | 16>(4)
const draftMode = ref<'budget' | 'free'>('budget')
const teamBudget = ref<number>(30)
const editableCosts = ref<Record<string, number>>({
  Challenger: 18,
  Grandmaster: 14,
  Master: 9,
  Diamond: 7,
  Emerald: 3,
  Platinum: 2,
  Gold: 1,
})

const { isMuted, toggleMute, playPickLockSound, playYourTurnSound } = useDraftSounds()

async function fetchDraftState(silent = false) {
  try {
    if (!silent) {
      isLoading.value = true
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
      isLoading.value = false
    }
  }
}

const { isRealtimeConnected, connect } = useDraftRealtime(tournamentId, state, isBusy, () =>
  fetchDraftState(true),
)

const isBudgetMode = computed(() => state.value?.tournament.draftMode === 'budget')

const canUserPick = computed(() => {
  if (!state.value?.currentPick || !authStore.isAuthenticated) return false
  if (authStore.isAdmin) return true
  return authStore.user?.id === state.value.currentPick.captainUserId
})

const myTeamInfo = computed(() => {
  const uid = authStore.user?.id
  if (!uid || !state.value?.initialized) return null

  for (const team of state.value.teams) {
    if (team.captain.userId === uid) {
      return { team, role: 'captain' as const }
    }
    const pickedSlot = team.roster.find((m) => m.userId === uid)
    if (pickedSlot) {
      return { team, role: 'player' as const, roundNumber: pickedSlot.roundNumber }
    }
  }
  return null
})

const isUserInPool = computed(() => {
  const uid = authStore.user?.id
  if (!uid || !state.value?.initialized) return false
  return state.value.pool.some((p) => p.userId === uid)
})

const roundsGrouped = computed(() => {
  if (!state.value) return []
  const map = new Map<number, TimelinePick[]>()
  for (const p of state.value.picks) {
    if (!map.has(p.roundNumber)) map.set(p.roundNumber, [])
    map.get(p.roundNumber)!.push(p)
  }
  return Array.from(map.entries()).map(([roundNumber, items]) => ({ roundNumber, items }))
})

// Оповещение капитана звуком, когда очередь переходит к нему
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

function shortTeamLabel(teamName: string): string {
  return teamName.replace(/^Team\s+/i, '')
}

function getRosterSlots(team: DraftState['teams'][number]) {
  return [0, 1, 2, 3].map((idx) => ({
    slotNum: idx + 2,
    isPulsing: state.value?.currentPick?.teamId === team.id && team.roster.length === idx,
    member: team.roster[idx] ?? null,
  }))
}

async function startDraft() {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const costsPayload = {
      ...editableCosts.value,
      Silver: editableCosts.value.Gold,
      Bronze: editableCosts.value.Gold,
      Iron: editableCosts.value.Gold,
      Unranked: editableCosts.value.Gold,
    }
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/init`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        teamCount: teamCount.value,
        draftMode: draftMode.value,
        teamBudget: teamBudget.value,
        rankCosts: costsPayload,
      }),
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
  if (!canUserPick.value || !player.canAfford || isBusy.value) return
  try {
    isBusy.value = true
    errorMsg.value = ''
    hoveredPlayer.value = null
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
    if (res.ok) state.value = data
  } finally {
    isBusy.value = false
  }
}

onMounted(async () => {
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await fetchDraftState()
  connect()
})
</script>

<template>
  <div class="draft-page">
    <AppHeader />

    <!-- Эфирная вспышка при новом пике -->
    <DraftPickSplash v-if="state?.initialized" :picks="state.picks" @new-pick="playPickLockSound" />

    <div class="draft-shell">
      <header class="draft-top-bar">
        <div>
          <router-link :to="`/tournaments/${tournamentId}`" class="back-link">
            ← {{ t('draft.header.backToTournament') }}
          </router-link>
          <p class="eyebrow">{{ t('draft.header.eyebrow') }}</p>
          <h1>{{ state?.tournament.name || t('draft.header.fallbackTitle') }}</h1>
        </div>

        <div class="header-actions">
          <button
            type="button"
            class="ctrl-btn"
            :title="isMuted ? t('draft.header.unmuteTitle') : t('draft.header.muteTitle')"
            @click="toggleMute"
          >
            {{ isMuted ? t('draft.header.soundOff') : t('draft.header.soundOn') }}
          </button>

          <div v-if="state?.initialized" class="view-switcher">
            <button
              type="button"
              class="switch-btn"
              :class="{ active: viewMode === 'grid' }"
              @click="viewMode = 'grid'"
            >
              {{ t('draft.header.viewGrid') }}
            </button>
            <button
              type="button"
              class="switch-btn"
              :class="{ active: viewMode === 'clash' }"
              @click="viewMode = 'clash'"
            >
              ⚔️ {{ t('draft.header.viewClash') }}
            </button>
          </div>

          <template v-if="authStore.isAdmin">
            <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="ctrl-btn">
              ⚙ {{ t('draft.header.registrations') }}
            </router-link>

            <template v-if="state?.initialized">
              <button
                v-if="state.currentPick"
                type="button"
                class="ctrl-btn"
                :disabled="isBusy"
                @click="triggerAutoPick(false)"
              >
                ⚡ {{ t('draft.header.autoPick') }}
              </button>
              <button
                v-if="state.currentPick"
                type="button"
                class="ctrl-btn accent"
                :disabled="isBusy"
                @click="triggerAutoPick(true)"
              >
                ⏩ {{ t('draft.header.completeAll') }}
              </button>
              <button type="button" class="ctrl-btn danger" :disabled="isBusy" @click="resetDraft">
                {{ t('draft.header.reset') }}
              </button>
            </template>
          </template>
        </div>
      </header>

      <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>
      <div v-if="isLoading" class="loading-box">{{ t('draft.loading') }}</div>

      <!-- ЭКРАН 1: НАСТРОЙКА И ЗАПУСК ЖЕРЕБЬЁВКИ -->
      <section v-else-if="state && !state.initialized" class="setup-panel">
        <div class="setup-stats">
          <div class="stat-pill">
            <span>{{ t('draft.setup.poolCount') }}</span>
            <strong>{{ state.poolStats?.totalRegistrations ?? 0 }}</strong>
          </div>
          <div class="stat-pill">
            <span>{{ t('draft.setup.captainsCount') }}</span>
            <strong>{{ state.poolStats?.willingCaptains ?? 0 }}</strong>
          </div>
        </div>

        <template v-if="authStore.isAdmin">
          <div class="setup-grid">
            <div class="setup-group">
              <label>{{ t('draft.setup.teamCountLabel') }}</label>
              <div class="segmented-row">
                <button
                  v-for="cnt in [4, 8, 12, 16] as const"
                  :key="cnt"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamCount === cnt }"
                  @click="teamCount = cnt"
                >
                  {{ t('draft.setup.teamOption', { teams: cnt, players: cnt * 5 }) }}
                </button>
              </div>
            </div>

            <div class="setup-group">
              <label>{{ t('draft.setup.costSystemLabel') }}</label>
              <div class="segmented-row">
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'budget' }"
                  @click="draftMode = 'budget'"
                >
                  {{ t('draft.setup.modeBudget') }}
                </button>
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'free' }"
                  @click="draftMode = 'free'"
                >
                  {{ t('draft.setup.modeFree') }}
                </button>
              </div>
            </div>

            <div v-if="draftMode === 'budget'" class="setup-group">
              <label>{{ t('draft.setup.teamBudgetLabel') }}</label>
              <div class="segmented-row">
                <button
                  v-for="b in [25, 30, 35, 40]"
                  :key="b"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamBudget === b }"
                  @click="teamBudget = b"
                >
                  {{ t('draft.setup.budgetPoints', { count: b }) }}
                </button>
                <input
                  v-model.number="teamBudget"
                  type="number"
                  min="5"
                  max="200"
                  class="num-input"
                />
              </div>
            </div>
          </div>

          <div v-if="draftMode === 'budget'" class="costs-editor">
            <div class="costs-title">{{ t('draft.setup.rankCostsTitle') }}</div>
            <div class="costs-grid">
              <div v-for="tier in COST_TIERS" :key="tier" class="cost-cell">
                <span>{{ tier }}</span>
                <input v-model.number="editableCosts[tier]" type="number" min="0" max="100" />
              </div>
            </div>
          </div>

          <div class="setup-footer">
            <button type="button" class="launch-btn" :disabled="isBusy" @click="startDraft">
              🎲 {{ t('draft.setup.launchBtn') }}
            </button>
          </div>
        </template>

        <div v-else class="viewer-wait-box">
          <span class="live-sync-pill" :class="{ sse: isRealtimeConnected }">
            <span class="live-dot"></span>
            {{ t('draft.setup.waitingBadge') }}
          </span>
          <h3>{{ t('draft.setup.waitingTitle') }}</h3>
          <p>{{ t('draft.setup.waitingDesc') }}</p>
        </div>
      </section>

      <!-- ЭКРАН 2: АКТИВНЫЙ ДРАФТ -->
      <template v-else-if="state && state.initialized">
        <div class="command-bar" :class="{ finished: !state.currentPick }">
          <div class="command-left">
            <template v-if="state.currentPick">
              <span class="live-sync-pill" :class="{ sse: isRealtimeConnected }">
                <span class="live-dot"></span>
                {{ isRealtimeConnected ? 'INSTANT LIVE' : 'LIVE' }}
              </span>
              <span class="turn-round">
                {{
                  t('draft.command.roundProgress', {
                    current: state.currentPick.roundNumber,
                    total: 4,
                  })
                }}
              </span>
              <span class="turn-sep">•</span>
              <span class="turn-pick">
                {{ t('draft.command.pickNumber', { number: state.currentPick.pickNumber }) }}
              </span>
              <span class="turn-sep">→</span>
              <strong class="turn-team">{{ state.currentPick.teamName }}</strong>
            </template>
            <template v-else>
              <strong class="finished-label">✓ {{ t('draft.command.completed') }}</strong>
            </template>
          </div>

          <div v-if="myTeamInfo || isUserInPool" class="command-right">
            <span
              v-if="
                myTeamInfo?.role === 'captain' && state.currentPick?.teamId === myTeamInfo.team.id
              "
              class="status-chip turn"
            >
              ⚔️ {{ t('draft.command.yourTurn') }}
            </span>
            <span v-else-if="myTeamInfo?.role === 'captain'" class="status-chip captain">
              👑
              {{
                t('draft.command.youCaptain', {
                  team: shortTeamLabel(myTeamInfo.team.name),
                  seed: myTeamInfo.team.seedOrder,
                })
              }}
            </span>
            <span v-else-if="myTeamInfo?.role === 'player'" class="status-chip drafted">
              ✓
              {{
                t('draft.command.youDrafted', {
                  team: myTeamInfo.team.name,
                  round: myTeamInfo.roundNumber,
                })
              }}
            </span>
            <span v-else-if="isUserInPool" class="status-chip waiting">
              ⏳ {{ t('draft.command.youInPool') }}
            </span>
          </div>
        </div>

        <div class="rounds-strip">
          <div v-for="r in roundsGrouped" :key="r.roundNumber" class="round-block">
            <div class="round-label">R{{ r.roundNumber }}</div>
            <div class="round-pills">
              <div
                v-for="p in r.items"
                :key="p.id"
                class="pick-chip"
                :class="{
                  active: state.currentPick?.id === p.id,
                  done: p.pickedPlayer !== null,
                }"
              >
                <span v-if="p.pickedPlayer" class="chip-check">✓</span>
                <span v-else class="chip-seed">#{{ p.seedOrder }}</span>
                <span class="chip-name">{{ shortTeamLabel(p.teamName) }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- РЕЖИМ А: КОМПАКТНАЯ СЕТКА КОМАНД + ПУЛ -->
        <div v-if="viewMode === 'grid'" class="draft-workspace">
          <div class="teams-grid">
            <DraftTeamCard
              v-for="team in state.teams"
              :key="team.id"
              :team="team"
              :is-turn="state.currentPick?.teamId === team.id"
              :is-my-team="myTeamInfo?.team.id === team.id"
              :is-budget-mode="isBudgetMode"
              :team-budget="state.tournament.teamBudget"
              :current-user-id="authStore.user?.id"
              :hovered-player="hoveredPlayer"
            />
          </div>

          <DraftPoolSidebar
            :pool="state.pool"
            :can-user-pick="canUserPick"
            :is-budget-mode="isBudgetMode"
            :is-busy="isBusy"
            :current-user-id="authStore.user?.id"
            @pick="pickPlayer"
            @hover-player="(p) => (hoveredPlayer = p)"
          />
        </div>

        <!-- РЕЖИМ Б: ЛОББИ CLASH (5 РАНГОВЫХ ЗНАМЁН В РЯД НА КАЖДУЮ КОМАНДУ) -->
        <div v-else class="clash-lobby-list">
          <section
            v-for="team in state.teams"
            :key="team.id"
            class="clash-team-row"
            :class="{ 'is-turn': state.currentPick?.teamId === team.id }"
          >
            <div class="clash-row-head">
              <div class="clash-team-title">
                <span class="seed-pill">#{{ team.seedOrder }}</span>
                <h2>{{ team.name }}</h2>
                <span v-if="team.rollValue !== null" class="roll-pill"
                  >🎲 {{ team.rollValue }}</span
                >
                <span v-if="state.currentPick?.teamId === team.id" class="live-turn-tag">
                  {{ t('draft.clash.nowPicking') }}
                </span>
              </div>

              <div v-if="isBudgetMode" class="clash-budget">
                {{ t('draft.clash.spentLabel') }} <strong>{{ team.totalSpent }}</strong> /
                {{ state.tournament.teamBudget }} ({{
                  t('draft.clash.remainingInline', { count: team.remainingBudget })
                }})
              </div>
            </div>

            <div class="banners-five-grid">
              <PlayerLobbyBanner
                :player="team.captain"
                :badge-label="t('draft.team.captain')"
                :cost="isBudgetMode ? team.captainCost : null"
                :is-captain="true"
                :is-me="authStore.user?.id === team.captain.userId"
              />

              <template v-for="slot in getRosterSlots(team)" :key="slot.slotNum">
                <PlayerLobbyBanner
                  v-if="slot.member"
                  :player="slot.member"
                  :badge-label="t('draft.clash.roundBadge', { round: slot.member.roundNumber })"
                  :cost="isBudgetMode ? slot.member.cost : null"
                  :is-me="authStore.user?.id === slot.member.userId"
                />
                <div v-else class="empty-banner-slot" :class="{ pulsing: slot.isPulsing }">
                  <span>{{ t('draft.clash.slotUpper', { number: slot.slotNum }) }}</span>
                  <small>
                    {{ slot.isPulsing ? t('draft.clash.awaitingPick') : t('draft.clash.openSlot') }}
                  </small>
                </div>
              </template>
            </div>
          </section>
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.draft-page {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.92);
  --crimson: #e11d48;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background: radial-gradient(circle at 50% 0%, #141022 0%, var(--bg-obsidian) 50%);
  color: var(--pearl);
  padding: 96px 3.5% 64px;
}

.draft-shell {
  max-width: 1460px;
  margin: 0 auto;
}

.draft-top-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 14px;
  margin-bottom: 16px;
  padding-bottom: 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.back-link {
  display: inline-block;
  color: var(--muted);
  text-decoration: none;
  font-size: 12px;
  margin-bottom: 6px;
}

.back-link:hover {
  color: var(--champagne);
}

.eyebrow {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.24em;
  color: var(--champagne);
  margin: 0 0 2px;
}

.draft-top-bar h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(26px, 3.2vw, 38px);
  font-weight: 400;
  margin: 0;
}

.header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.view-switcher {
  display: inline-flex;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 6px;
  padding: 2px;
}

.switch-btn {
  background: transparent;
  border: 0;
  color: var(--muted);
  font-size: 12px;
  font-weight: 600;
  padding: 6px 11px;
  border-radius: 4px;
  cursor: pointer;
}

.switch-btn.active {
  background: rgba(216, 195, 165, 0.2);
  color: #fff;
}

.ctrl-btn {
  display: inline-flex;
  align-items: center;
  text-decoration: none;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.ctrl-btn.accent {
  background: rgba(225, 29, 72, 0.22);
  border-color: rgba(225, 29, 72, 0.55);
}

.ctrl-btn.danger {
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.4);
}

.error-banner {
  background: rgba(239, 68, 68, 0.16);
  border: 1px solid rgba(239, 68, 68, 0.45);
  color: #fecaca;
  padding: 10px 14px;
  border-radius: 8px;
  margin-bottom: 14px;
  font-size: 13px;
}

/* Command Bar */
.command-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 16px;
  border-radius: 10px;
  background: linear-gradient(90deg, rgba(225, 29, 72, 0.18), rgba(147, 51, 234, 0.14));
  border: 1px solid rgba(225, 29, 72, 0.45);
  margin-bottom: 12px;
  font-size: 13px;
}

.command-bar.finished {
  background: rgba(16, 185, 129, 0.12);
  border-color: rgba(16, 185, 129, 0.38);
}

.command-left,
.command-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.finished-label {
  color: #6ee7b7;
}

.live-sync-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  padding: 3px 8px;
  border-radius: 999px;
  background: rgba(225, 29, 72, 0.24);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.5);
}

.live-sync-pill.sse {
  background: rgba(16, 185, 129, 0.18);
  color: #6ee7b7;
  border-color: rgba(16, 185, 129, 0.45);
}

.live-sync-pill.sse .live-dot {
  background: #10b981;
  box-shadow: 0 0 8px #10b981;
}

.live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #e11d48;
  box-shadow: 0 0 8px #e11d48;
}

.turn-round {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  color: var(--champagne);
}

.turn-team {
  color: #fff;
  font-size: 14px;
}

.status-chip {
  font-size: 12px;
  font-weight: 600;
  padding: 4px 10px;
  border-radius: 6px;
}

.status-chip.turn {
  background: rgba(245, 158, 11, 0.22);
  border: 1px solid #fbbf24;
  color: #fde68a;
}

.status-chip.captain,
.status-chip.waiting {
  background: rgba(216, 195, 165, 0.14);
  border: 1px solid rgba(216, 195, 165, 0.35);
  color: var(--champagne);
}

.status-chip.drafted {
  background: rgba(16, 185, 129, 0.16);
  border: 1px solid rgba(16, 185, 129, 0.42);
  color: #6ee7b7;
}

/* Rounds Strip */
.rounds-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
  gap: 8px;
  margin-bottom: 16px;
}

.round-block {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 8px;
  padding: 7px 10px;
  display: flex;
  align-items: center;
  gap: 8px;
}

.round-label {
  font-size: 11px;
  font-weight: 800;
  color: var(--champagne);
  min-width: 22px;
}

.round-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.pick-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  padding: 3px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.05);
  color: #b4aec4;
  border: 1px solid rgba(255, 255, 255, 0.06);
}

.pick-chip.done {
  background: rgba(16, 185, 129, 0.09);
  border-color: rgba(16, 185, 129, 0.25);
  color: #9ca3af;
}

.chip-check {
  color: #34d399;
  font-weight: 800;
}

.pick-chip.active {
  background: rgba(225, 29, 72, 0.3);
  border-color: #fb7185;
  color: #fff;
  font-weight: 700;
}

/* Grid Workspace */
.draft-workspace {
  display: grid;
  grid-template-columns: 1fr 370px;
  gap: 18px;
  align-items: start;
}

.teams-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(355px, 1fr));
  gap: 16px;
}

/* Clash Lobby Banners View */
.clash-lobby-list {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.clash-team-row {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  padding: 16px 18px;
}

.clash-team-row.is-turn {
  border-color: #fb7185;
  box-shadow: 0 0 28px rgba(225, 29, 72, 0.22);
}

.clash-row-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  margin-bottom: 14px;
}

.clash-team-title {
  display: flex;
  align-items: center;
  gap: 8px;
}

.clash-team-title h2 {
  font-size: 18px;
  margin: 0;
}

.seed-pill {
  font-size: 12px;
  font-weight: 800;
  color: var(--champagne);
}

.roll-pill {
  font-size: 11px;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.25);
  color: #e9d5ff;
}

.live-turn-tag {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.1em;
  padding: 3px 8px;
  border-radius: 4px;
  background: var(--crimson);
  color: #fff;
}

.clash-budget {
  font-size: 12px;
  color: var(--muted);
}

.clash-budget strong {
  color: var(--pearl);
}

.banners-five-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
}

.empty-banner-slot {
  min-height: 248px;
  border-radius: 10px;
  border: 1px dashed rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.02);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  color: rgba(152, 146, 166, 0.5);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.1em;
}

.empty-banner-slot.pulsing {
  border-color: rgba(251, 113, 133, 0.7);
  background: rgba(225, 29, 72, 0.09);
  color: #fda4af;
}

/* Setup Panel */
.setup-panel {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  padding: 28px;
}

.setup-stats {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 24px;
}

.stat-pill {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  padding: 8px 14px;
  border-radius: 8px;
  font-size: 13px;
  display: flex;
  gap: 8px;
}

.setup-grid {
  display: flex;
  flex-direction: column;
  gap: 20px;
  margin-bottom: 24px;
}

.setup-group label {
  display: block;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--muted);
  margin-bottom: 8px;
}

.segmented-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.seg-btn {
  background: rgba(7, 6, 11, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--pearl);
  padding: 9px 14px;
  border-radius: 7px;
  font-size: 13px;
  cursor: pointer;
}

.seg-btn.active {
  background: rgba(225, 29, 72, 0.2);
  border-color: var(--crimson);
  color: #fff;
}

.num-input {
  width: 84px;
  background: rgba(7, 6, 11, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--pearl);
  padding: 8px 10px;
  border-radius: 7px;
}

.costs-editor {
  background: rgba(7, 6, 11, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 10px;
  padding: 16px;
  margin-bottom: 24px;
}

.costs-title {
  font-size: 12px;
  color: var(--champagne);
  margin-bottom: 12px;
}

.costs-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
  gap: 10px;
}

.cost-cell {
  display: flex;
  align-items: center;
  justify-content: space-between;
  background: rgba(255, 255, 255, 0.03);
  padding: 8px 10px;
  border-radius: 6px;
  font-size: 12px;
}

.cost-cell input {
  width: 52px;
  background: #07060b;
  border: 1px solid rgba(255, 255, 255, 0.15);
  color: var(--pearl);
  padding: 4px 6px;
  border-radius: 4px;
  text-align: center;
}

.launch-btn {
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  border: 0;
  color: #fff;
  padding: 14px 26px;
  border-radius: 6px;
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  cursor: pointer;
}

.viewer-wait-box {
  padding: 28px 16px;
  text-align: center;
  border: 1px dashed rgba(255, 255, 255, 0.14);
  border-radius: 10px;
}

@media (max-width: 1024px) {
  .draft-workspace {
    grid-template-columns: 1fr;
  }
  .banners-five-grid {
    grid-template-columns: repeat(auto-fill, minmax(175px, 1fr));
  }
}
</style>
