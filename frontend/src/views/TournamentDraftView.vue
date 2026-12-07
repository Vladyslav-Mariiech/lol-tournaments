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
const showHistoryPopover = ref(false)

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

const completedPicks = computed(() =>
  (state.value?.picks ?? []).filter((p) => p.pickedPlayer !== null),
)

const latestCompletedPick = computed(() => {
  const list = completedPicks.value
  return list.length > 0 ? (list[list.length - 1] ?? null) : null
})

const poolTelemetry = computed(() => {
  const pool = state.value?.pool ?? []
  let high = 0
  let emerald = 0
  let low = 0
  let affordable = 0
  for (const p of pool) {
    if (p.tierOrder >= 6) high++
    else if (p.tier === 'Emerald') emerald++
    else low++
    if (p.canAfford) affordable++
  }
  return { total: pool.length, high, emerald, low, affordable }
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
    if (res.ok) {
      state.value = data
      showHistoryPopover.value = false
    }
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
  <div class="draft-page" :class="{ 'is-setup': state && !state.initialized }">
    <div class="ambient-backdrop" aria-hidden="true"></div>
    <AppHeader />

    <!-- Эфирная вспышка при новом пике -->
    <DraftPickSplash v-if="state?.initialized" :picks="state.picks" @new-pick="playPickLockSound" />

    <!-- ВЕРХНИЙ HUD СТУДИИ -->
    <header class="studio-hud">
      <div class="hud-inner">
        <div class="hud-main-row">
          <div class="hud-title-group">
            <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap">
              <router-link :to="`/tournaments/${tournamentId}`" class="back-link">
                ← {{ t('draft.header.backToTournament') }}
              </router-link>
              <router-link
                v-if="authStore.isAdmin"
                to="/admin"
                class="back-link"
                style="color: #fcd34d"
              >
                ⚙ {{ t('header.adminShort') }}
              </router-link>
            </div>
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

        <!-- Мини-лента змейки пиков R1-R4 -->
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
                  :size="22"
                />
                <span v-if="p.pickedPlayer" class="node-done-dot">✓</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </header>

    <!-- ЦЕНТРАЛЬНАЯ АРЕНА -->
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

      <!-- ЭКРАН 2: АКТИВНЫЙ ДРАФТ (5 РАВНЫХ СЛОТОВ + ПУЛ БЕЗ СКРОЛЛА СТРАНИЦЫ) -->
      <div v-else-if="state && state.initialized" class="arena-workspace">
        <div class="teams-column" :class="{ 'four-teams': state.teams.length <= 4 }">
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

    <!-- НИЖНЯЯ ПОЛОСА АКТИВНОСТИ (FOOTER TICKER) -->
    <footer class="studio-footer-ticker">
      <div class="ticker-inner">
        <div class="ticker-left">
          <template v-if="state?.initialized">
            <button
              type="button"
              class="ticker-log-trigger"
              @click="showHistoryPopover = !showHistoryPopover"
            >
              <span class="ticker-pulse"></span>

              <template v-if="latestCompletedPick && latestCompletedPick.pickedPlayer">
                <span class="ticker-tag">
                  R{{ latestCompletedPick.roundNumber }} #{{ latestCompletedPick.pickNumber }}
                </span>
                <strong class="ticker-team">
                  {{ shortTeamLabel(latestCompletedPick.teamName) }}
                </strong>
                <span class="ticker-arrow">→</span>
                <strong class="ticker-player">
                  {{
                    latestCompletedPick.pickedPlayer.riotId ||
                    latestCompletedPick.pickedPlayer.username
                  }}
                </strong>
                <span class="ticker-meta">
                  ({{ latestCompletedPick.pickedPlayer.lolRank.split(' (')[0] }}
                  <template v-if="isBudgetMode">
                    • {{ latestCompletedPick.pickedPlayer.cost }} pts
                  </template>
                  )
                </span>
              </template>

              <template v-else>
                <span class="ticker-standby">{{ t('draft.ticker.seededReady') }}</span>
              </template>

              <span class="ticker-history-pill">
                {{ t('draft.ticker.historyBtn', { count: completedPicks.length }) }}
                {{ showHistoryPopover ? '▾' : '▴' }}
              </span>
            </button>
          </template>

          <template v-else>
            <span class="ticker-standby">{{ t('draft.ticker.standby') }}</span>
          </template>
        </div>

        <div v-if="state?.initialized" class="ticker-right">
          <span class="tele-item">
            {{ t('draft.ticker.poolSummary', { total: poolTelemetry.total }) }}
          </span>
          <span class="tele-sep">•</span>
          <span class="tele-item tier-hi">Diamond+: {{ poolTelemetry.high }}</span>
          <span class="tele-item tier-em">Emerald: {{ poolTelemetry.emerald }}</span>
          <span class="tele-item tier-lo">Plat−: {{ poolTelemetry.low }}</span>

          <template v-if="isBudgetMode && state.currentPick">
            <span class="tele-sep">•</span>
            <span class="tele-item afford">
              {{
                t('draft.ticker.affordableHint', {
                  affordable: poolTelemetry.affordable,
                  total: poolTelemetry.total,
                })
              }}
            </span>
          </template>
        </div>
      </div>

      <!-- Всплывающий журнал пиков и бросков -->
      <Transition name="popover-fade">
        <div v-if="showHistoryPopover && state?.initialized" class="history-popover" @click.stop>
          <div class="popover-head">
            <span>{{ t('draft.ticker.historyTitle') }}</span>
            <button type="button" class="close-pop" @click="showHistoryPopover = false">✕</button>
          </div>

          <div class="seeding-strip">
            <span class="seed-lbl">{{ t('draft.ticker.seedingOrder') }}</span>
            <span v-for="tm in state.teams" :key="tm.id" class="seed-badge">
              #{{ tm.seedOrder }} {{ shortTeamLabel(tm.name) }}
              <template v-if="tm.rollValue !== null">(🎲 {{ tm.rollValue }})</template>
            </span>
          </div>

          <div class="history-list">
            <div v-if="completedPicks.length === 0" class="history-empty">
              {{ t('draft.ticker.noPicksYet') }}
            </div>

            <div v-for="p in [...completedPicks].reverse()" :key="p.id" class="history-row">
              <template v-if="p.pickedPlayer">
                <span class="h-num">#{{ p.pickNumber }} · R{{ p.roundNumber }}</span>
                <span class="h-team">{{ shortTeamLabel(p.teamName) }}</span>
                <span class="h-arrow">→</span>
                <strong class="h-player">
                  {{ p.pickedPlayer.riotId || p.pickedPlayer.username }}
                </strong>
                <span class="h-rank">{{ p.pickedPlayer.lolRank.split(' (')[0] }}</span>
                <span v-if="isBudgetMode" class="h-cost">{{ p.pickedPlayer.cost }} pts</span>
              </template>
            </div>
          </div>
        </div>
      </Transition>
    </footer>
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
  height: 100vh;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding-top: 72px;
  padding-bottom: 38px;
}

.draft-page.is-setup {
  height: auto;
  min-height: 100vh;
  overflow-y: auto;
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

/* ВЕРХНИЙ HUD СТУДИИ */
.studio-hud {
  position: relative;
  z-index: 10;
  flex-shrink: 0;
  width: 100%;
  background: rgba(10, 9, 16, 0.86);
  backdrop-filter: blur(12px);
  border-top: 1px solid rgba(255, 255, 255, 0.06);
  border-bottom: 1px solid rgba(255, 255, 255, 0.09);
}

.hud-inner {
  width: 95%;
  max-width: 1840px;
  margin: 0 auto;
  padding: 8px 0;
}

.hud-main-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.hud-title-group {
  display: flex;
  flex-direction: column;
  gap: 1px;
}

.back-link {
  color: var(--muted);
  text-decoration: none;
  font-size: 10.5px;
  letter-spacing: 0.04em;
}

.back-link:hover {
  color: var(--champagne);
}

.title-line {
  display: flex;
  align-items: baseline;
  gap: 10px;
}

.title-line h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(22px, 2.1vw, 28px);
  font-weight: 400;
  margin: 0;
  line-height: 1;
}

.eyebrow-tag {
  font-size: 8.5px;
  font-weight: 700;
  letter-spacing: 0.22em;
  color: rgba(216, 195, 165, 0.72);
}

.hud-live-center {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 13px;
  border-radius: 999px;
  background: rgba(225, 29, 72, 0.14);
  border: 1px solid rgba(225, 29, 72, 0.38);
  font-size: 11.5px;
}

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 9.5px;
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
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: var(--champagne);
}

.hud-team {
  color: #fff;
}

.completed-pill {
  color: #6ee7b7;
  font-size: 11.5px;
  letter-spacing: 0.08em;
}

.hud-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 7px;
}

.role-status {
  font-size: 10.5px;
  font-weight: 600;
  padding: 4px 9px;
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
  padding: 5px 10px;
  border-radius: 5px;
  font-size: 10.5px;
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
  gap: 12px;
  margin-top: 7px;
  padding-top: 7px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.snake-round-group {
  display: flex;
  align-items: center;
  gap: 7px;
}

.snake-r-lbl {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: rgba(216, 195, 165, 0.65);
}

.snake-nodes {
  display: flex;
  align-items: center;
  gap: 5px;
}

.snake-node {
  position: relative;
  border-radius: 50%;
  padding: 1.5px;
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
  transform: scale(1.16);
  border-color: #fb7185;
  box-shadow: 0 0 10px rgba(225, 29, 72, 0.6);
}

.node-done-dot {
  position: absolute;
  right: -2px;
  bottom: -2px;
  width: 11px;
  height: 11px;
  border-radius: 50%;
  background: #10b981;
  color: #052e16;
  font-size: 7.5px;
  font-weight: 900;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* ЦЕНТРАЛЬНАЯ АРЕНА (ЗАНИМАЕТ ТОЧНО ОСТАВШУЮСЯ ВЫСОТУ ЭКРАНА) */
.arena-shell {
  position: relative;
  z-index: 1;
  flex: 1;
  min-height: 0;
  width: 95%;
  max-width: 1840px;
  margin: 0 auto;
  padding: 6px 0;
  display: flex;
  flex-direction: column;
}

.arena-workspace {
  flex: 1;
  min-height: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr) 390px;
  gap: 22px;
}

.teams-column {
  height: 100%;
  min-height: 0;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  padding-right: 4px;
}

.teams-column.four-teams {
  justify-content: space-between;
}

.error-banner {
  flex-shrink: 0;
  background: rgba(239, 68, 68, 0.16);
  border: 1px solid rgba(239, 68, 68, 0.45);
  color: #fecaca;
  padding: 8px 12px;
  border-radius: 8px;
  margin-bottom: 8px;
  font-size: 12.5px;
}

.loading-box {
  padding: 48px 0;
  text-align: center;
  color: var(--muted);
}

/* НИЖНЯЯ ПОЛОСА АКТИВНОСТИ */
.studio-footer-ticker {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  height: 38px;
  z-index: 25;
  background: rgba(10, 9, 16, 0.92);
  backdrop-filter: blur(12px);
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  align-items: center;
}

.ticker-inner {
  width: 95%;
  max-width: 1840px;
  margin: 0 auto;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  font-size: 11.5px;
}

.ticker-left {
  display: flex;
  align-items: center;
  min-width: 0;
}

.ticker-log-trigger {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: transparent;
  border: 0;
  color: var(--pearl);
  padding: 4px 6px;
  border-radius: 5px;
  font-size: 11.5px;
  cursor: pointer;
  transition: background-color 0.15s ease;
}

.ticker-log-trigger:hover {
  background: rgba(255, 255, 255, 0.05);
}

.ticker-pulse {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--champagne);
  box-shadow: 0 0 8px rgba(216, 195, 165, 0.7);
  flex-shrink: 0;
}

.ticker-tag {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: var(--champagne);
}

.ticker-team {
  color: #fff;
}

.ticker-arrow {
  color: #fb7185;
}

.ticker-player {
  color: #fda4af;
}

.ticker-meta {
  color: var(--muted);
  font-size: 11px;
}

.ticker-standby {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: var(--muted);
}

.ticker-history-pill {
  font-size: 10px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  color: var(--champagne);
  margin-left: 4px;
}

.ticker-right {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 11px;
  color: var(--muted);
  flex-shrink: 0;
}

.tele-sep {
  opacity: 0.35;
}

.tele-item.tier-hi {
  color: #93c5fd;
}

.tele-item.tier-em {
  color: #6ee7b7;
}

.tele-item.afford {
  color: #fde68a;
  font-weight: 600;
}

/* Всплывающий журнал пиков */
.history-popover {
  position: fixed;
  left: 2.5%;
  bottom: 44px;
  width: min(520px, 94vw);
  max-height: 360px;
  background: rgba(13, 11, 21, 0.97);
  backdrop-filter: blur(16px);
  border: 1px solid rgba(216, 195, 165, 0.28);
  border-radius: 10px;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.85);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  z-index: 30;
}

.popover-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--champagne);
}

.close-pop {
  background: transparent;
  border: 0;
  color: var(--muted);
  cursor: pointer;
  font-size: 13px;
}

.seeding-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  background: rgba(255, 255, 255, 0.025);
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 11px;
}

.seed-lbl {
  color: var(--muted);
  margin-right: 4px;
}

.seed-badge {
  background: rgba(139, 92, 246, 0.16);
  color: #ddd6fe;
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 10.5px;
}

.history-list {
  overflow-y: auto;
  padding: 8px 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.history-empty {
  color: var(--muted);
  font-size: 12px;
  padding: 12px 0;
  text-align: center;
}

.history-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  padding: 5px 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.04);
}

.h-num {
  font-size: 10.5px;
  font-weight: 700;
  color: var(--champagne);
  min-width: 62px;
}

.h-team {
  color: var(--muted);
}

.h-arrow {
  color: #fb7185;
}

.h-player {
  color: #f4f1f8;
  flex: 1;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.h-rank {
  font-size: 11px;
  color: #93c5fd;
}

.h-cost {
  font-size: 10.5px;
  font-weight: 700;
  color: #fda4af;
}

.popover-fade-enter-active,
.popover-fade-leave-active {
  transition:
    opacity 0.18s ease,
    transform 0.18s ease;
}

.popover-fade-enter-from,
.popover-fade-leave-to {
  opacity: 0;
  transform: translateY(6px);
}

/* Setup Panel */
.setup-panel {
  max-width: 920px;
  width: 100%;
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
  .draft-page {
    height: auto;
    min-height: 100vh;
    overflow-y: auto;
  }
  .arena-workspace {
    grid-template-columns: 1fr;
  }
  .teams-column {
    height: auto;
    overflow: visible;
  }
  .ticker-right {
    display: none;
  }
}
</style>
