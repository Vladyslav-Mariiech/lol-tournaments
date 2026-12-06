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
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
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

const teamsById = computed(() => {
  const map = new Map<number, DraftState['teams'][number]>()
  if (!state.value) return map
  for (const team of state.value.teams) {
    map.set(team.id, team)
  }
  return map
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

function getPickTooltip(p: TimelinePick): string {
  const base = `R${p.roundNumber} #${p.pickNumber} • ${shortTeamLabel(p.teamName)}`
  if (!p.pickedPlayer) return base
  return `${base} → ${p.pickedPlayer.riotId || p.pickedPlayer.username}`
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
    <div class="ambient-backdrop" aria-hidden="true"></div>
    <AppHeader />

    <!-- Эфирная вспышка при новом пике -->
    <DraftPickSplash v-if="state?.initialized" :picks="state.picks" @new-pick="playPickLockSound" />

    <!-- КРАСНАЯ ЗОНА: ЕДИНЫЙ ИНТЕРАКТИВНЫЙ HUD СТУДИИ -->
    <header class="studio-hud">
      <div class="hud-inner">
        <div class="hud-main-row">
          <div class="hud-title-group">
            <router-link :to="`/tournaments/${tournamentId}`" class="back-link">
              ← {{ t('draft.header.backToTournament') }}
            </router-link>
            <div class="title-line">
              <h1>{{ state?.tournament.name || t('draft.header.fallbackTitle') }}</h1>
              <span class="eyebrow-tag">{{ t('draft.header.eyebrow') }}</span>
            </div>
          </div>

          <!-- Центральный статус эфира -->
          <div v-if="state?.initialized" class="hud-live-center">
            <template v-if="state.currentPick">
              <span class="live-pill" :class="{ sse: isRealtimeConnected }">
                <span class="live-dot"></span>
                {{ isRealtimeConnected ? 'INSTANT LIVE' : 'LIVE' }}
              </span>
              <span class="hud-round">
                {{
                  t('draft.command.roundProgress', {
                    current: state.currentPick.roundNumber,
                    total: 4,
                  })
                }}
              </span>
              <span class="hud-sep">•</span>
              <span class="hud-pick">
                {{ t('draft.command.pickNumber', { number: state.currentPick.pickNumber }) }}
              </span>
              <span class="hud-sep">→</span>
              <strong class="hud-team">{{ shortTeamLabel(state.currentPick.teamName) }}</strong>
            </template>
            <template v-else>
              <strong class="completed-pill">✓ {{ t('draft.command.completed') }}</strong>
            </template>
          </div>

          <!-- Правая панель управления -->
          <div class="hud-controls">
            <template v-if="state?.initialized && (myTeamInfo || isUserInPool)">
              <span
                v-if="
                  myTeamInfo?.role === 'captain' && state.currentPick?.teamId === myTeamInfo.team.id
                "
                class="role-status turn"
              >
                ⚔️ {{ t('draft.command.yourTurn') }}
              </span>
              <span v-else-if="myTeamInfo?.role === 'captain'" class="role-status">
                👑
                {{
                  t('draft.command.youCaptain', {
                    team: shortTeamLabel(myTeamInfo.team.name),
                    seed: myTeamInfo.team.seedOrder,
                  })
                }}
              </span>
              <span v-else-if="myTeamInfo?.role === 'player'" class="role-status drafted">
                ✓
                {{
                  t('draft.command.youDrafted', {
                    team: myTeamInfo.team.name,
                    round: myTeamInfo.roundNumber,
                  })
                }}
              </span>
              <span v-else-if="isUserInPool" class="role-status">
                ⏳ {{ t('draft.command.youInPool') }}
              </span>
            </template>

            <button
              type="button"
              class="hud-btn"
              :title="isMuted ? t('draft.header.unmuteTitle') : t('draft.header.muteTitle')"
              @click="toggleMute"
            >
              {{ isMuted ? t('draft.header.soundOff') : t('draft.header.soundOn') }}
            </button>

            <template v-if="authStore.isAdmin">
              <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="hud-btn">
                ⚙ {{ t('draft.header.registrations') }}
              </router-link>

              <template v-if="state?.initialized">
                <button
                  v-if="state.currentPick"
                  type="button"
                  class="hud-btn"
                  :disabled="isBusy"
                  @click="triggerAutoPick(false)"
                >
                  ⚡ {{ t('draft.header.autoPick') }}
                </button>
                <button
                  v-if="state.currentPick"
                  type="button"
                  class="hud-btn accent"
                  :disabled="isBusy"
                  @click="triggerAutoPick(true)"
                >
                  ⏩ {{ t('draft.header.completeAll') }}
                </button>
                <button type="button" class="hud-btn danger" :disabled="isBusy" @click="resetDraft">
                  {{ t('draft.header.reset') }}
                </button>
              </template>
            </template>
          </div>
        </div>

        <!-- Интерактивная мини-лента змейки пиков R1-R4 -->
        <div v-if="state?.initialized" class="snake-ribbon">
          <div v-for="r in roundsGrouped" :key="r.roundNumber" class="snake-round-group">
            <span class="snake-r-lbl">R{{ r.roundNumber }}</span>
            <div class="snake-nodes">
              <div
                v-for="p in r.items"
                :key="p.id"
                class="snake-node"
                :class="{
                  active: state.currentPick?.id === p.id,
                  done: p.pickedPlayer !== null,
                }"
                :title="getPickTooltip(p)"
              >
                <RankedAvatar
                  mode="ring"
                  :avatar-url="teamsById.get(p.teamId)?.captain.avatarUrl"
                  :username="shortTeamLabel(p.teamName)"
                  :tier-slug="teamsById.get(p.teamId)?.captain.tierSlug"
                  :lol-rank="teamsById.get(p.teamId)?.captain.lolRank"
                  :size="24"
                />
                <span v-if="p.pickedPlayer" class="node-done-dot">✓</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </header>

    <!-- ЖЁЛТАЯ ЗОНА: ПОЛНОШИРИННАЯ АРЕНА -->
    <main class="arena-shell">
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
          <span class="live-pill" :class="{ sse: isRealtimeConnected }">
            <span class="live-dot"></span>
            {{ t('draft.setup.waitingBadge') }}
          </span>
          <h3>{{ t('draft.setup.waitingTitle') }}</h3>
          <p>{{ t('draft.setup.waitingDesc') }}</p>
        </div>
      </section>

      <!-- ЭКРАН 2: АКТИВНЫЙ ДРАФТ (5 РАВНЫХ СЛОТОВ + ПУЛ) -->
      <div v-else-if="state && state.initialized" class="arena-workspace">
        <div class="teams-column">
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
  min-height: 100vh;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding-top: 72px;
  padding-bottom: 56px;
}

.ambient-backdrop {
  position: fixed;
  inset: 0;
  pointer-events: none;
  background:
    radial-gradient(ellipse 75% 45% at 50% 0%, rgba(225, 29, 72, 0.11) 0%, transparent 65%),
    radial-gradient(ellipse 55% 40% at 15% 60%, rgba(124, 58, 237, 0.07) 0%, transparent 70%),
    radial-gradient(ellipse 50% 45% at 88% 75%, rgba(216, 195, 165, 0.05) 0%, transparent 70%);
  z-index: 0;
}

/* КРАСНАЯ ЗОНА: ЕДИНЫЙ ВЕРХНИЙ HUD */
.studio-hud {
  position: relative;
  z-index: 10;
  width: 100%;
  background: rgba(10, 9, 16, 0.84);
  backdrop-filter: blur(12px);
  border-top: 1px solid rgba(255, 255, 255, 0.06);
  border-bottom: 1px solid rgba(255, 255, 255, 0.09);
  margin-bottom: 18px;
}

.hud-inner {
  width: 95%;
  max-width: 1840px;
  margin: 0 auto;
  padding: 12px 0;
}

.hud-main-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
}

.hud-title-group {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.back-link {
  color: var(--muted);
  text-decoration: none;
  font-size: 11px;
  letter-spacing: 0.04em;
}

.back-link:hover {
  color: var(--champagne);
}

.title-line {
  display: flex;
  align-items: baseline;
  gap: 12px;
}

.title-line h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(24px, 2.4vw, 32px);
  font-weight: 400;
  margin: 0;
  line-height: 1.05;
}

.eyebrow-tag {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.22em;
  color: rgba(216, 195, 165, 0.72);
}

.hud-live-center {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  padding: 6px 14px;
  border-radius: 999px;
  background: rgba(225, 29, 72, 0.14);
  border: 1px solid rgba(225, 29, 72, 0.38);
  font-size: 12px;
}

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: #fda4af;
}

.live-pill.sse {
  color: #6ee7b7;
}

.live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #e11d48;
  box-shadow: 0 0 8px #e11d48;
}

.live-pill.sse .live-dot {
  background: #10b981;
  box-shadow: 0 0 8px #10b981;
}

.hud-round {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: var(--champagne);
}

.hud-team {
  color: #fff;
}

.completed-pill {
  color: #6ee7b7;
  font-size: 12px;
  letter-spacing: 0.08em;
}

.hud-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.role-status {
  font-size: 11px;
  font-weight: 600;
  padding: 5px 10px;
  border-radius: 5px;
  background: rgba(216, 195, 165, 0.1);
  border: 1px solid rgba(216, 195, 165, 0.28);
  color: var(--champagne);
}

.role-status.turn {
  background: rgba(245, 158, 11, 0.2);
  border-color: #fbbf24;
  color: #fde68a;
}

.role-status.drafted {
  background: rgba(16, 185, 129, 0.15);
  border-color: rgba(16, 185, 129, 0.4);
  color: #6ee7b7;
}

.hud-btn {
  display: inline-flex;
  align-items: center;
  text-decoration: none;
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.13);
  color: var(--pearl);
  padding: 6px 11px;
  border-radius: 5px;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition:
    border-color 0.15s ease,
    background-color 0.15s ease;
}

.hud-btn:hover {
  border-color: rgba(216, 195, 165, 0.5);
  background: rgba(255, 255, 255, 0.04);
}

.hud-btn.accent {
  border-color: rgba(225, 29, 72, 0.55);
  background: rgba(225, 29, 72, 0.18);
}

.hud-btn.danger {
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.35);
}

/* Мини-лента змейки пиков внутри HUD */
.snake-ribbon {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  margin-top: 10px;
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.snake-round-group {
  display: flex;
  align-items: center;
  gap: 8px;
}

.snake-r-lbl {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: rgba(216, 195, 165, 0.65);
}

.snake-nodes {
  display: flex;
  align-items: center;
  gap: 6px;
}

.snake-node {
  position: relative;
  border-radius: 50%;
  padding: 2px;
  border: 1px solid transparent;
  opacity: 0.62;
  transition:
    transform 0.18s ease,
    opacity 0.18s ease,
    border-color 0.18s ease;
}

.snake-node.done {
  opacity: 0.9;
}

.snake-node.active {
  opacity: 1;
  transform: scale(1.18);
  border-color: #fb7185;
  box-shadow: 0 0 12px rgba(225, 29, 72, 0.6);
}

.node-done-dot {
  position: absolute;
  right: -2px;
  bottom: -2px;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  background: #10b981;
  color: #052e16;
  font-size: 8px;
  font-weight: 900;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* ЖЁЛТАЯ ЗОНА: ПОЛНОШИРИННАЯ АРЕНА */
.arena-shell {
  position: relative;
  z-index: 1;
  width: 95%;
  max-width: 1840px;
  margin: 0 auto;
}

.arena-workspace {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 390px;
  gap: 24px;
  align-items: start;
}

.teams-column {
  display: flex;
  flex-direction: column;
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

.loading-box {
  padding: 48px 0;
  text-align: center;
  color: var(--muted);
}

/* Setup Panel */
.setup-panel {
  max-width: 920px;
  margin: 24px auto;
  background: rgba(14, 12, 22, 0.85);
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
  .arena-workspace {
    grid-template-columns: 1fr;
  }
}
</style>
