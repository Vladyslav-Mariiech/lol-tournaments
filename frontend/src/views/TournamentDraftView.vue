<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import AppHeader from '@/components/AppHeader.vue'

interface TeamMember {
  registrationId: number
  userId?: number | null
  username: string
  lolRank: string
  cost: number
  roundNumber?: number
}

interface DraftTeam {
  id: number
  name: string
  seedOrder: number
  rollValue: number | null
  captainCost: number
  picksCost: number
  totalSpent: number
  remainingBudget: number | null
  captain: TeamMember
  roster: TeamMember[]
}

interface TimelinePick {
  id: number
  pickNumber: number
  roundNumber: number
  teamId: number
  teamName: string
  seedOrder: number
  pickedPlayer: {
    username: string
    lolRank: string
    cost: number
  } | null
}

interface PoolPlayer {
  id: number
  userId?: number | null
  username: string
  discordId: string
  lolRank: string
  tier: string
  tierOrder: number
  cost: number
  canAfford: boolean
}

interface DraftState {
  initialized: boolean
  tournament: {
    id: number
    name: string
    status: string
    draftMode: 'budget' | 'free'
    teamBudget: number
    rankCosts: Record<string, number>
  }
  poolStats?: {
    totalRegistrations: number
    willingCaptains: number
  }
  teams: DraftTeam[]
  picks: TimelinePick[]
  currentPick: {
    id: number
    pickNumber: number
    roundNumber: number
    teamId: number
    teamName: string
    captainUserId: number | null
  } | null
  pool: PoolPlayer[]
}

const COST_TIERS = ['Challenger', 'Grandmaster', 'Master', 'Diamond', 'Emerald', 'Platinum', 'Gold']

const route = useRoute()
const authStore = useAuthStore()
const tournamentId = Number(route.params.id || 1)

const state = ref<DraftState | null>(null)
const isLoading = ref(true)
const isBusy = ref(false)
const errorMsg = ref('')
const isRealtimeConnected = ref(false)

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

const poolSearch = ref('')
const tierFilter = ref<'ALL' | 'HIGH' | 'EMERALD' | 'LOW'>('ALL')

let eventSource: EventSource | null = null
let fallbackTimer: number | null = null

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

const filteredPool = computed(() => {
  if (!state.value) return []
  const q = poolSearch.value.trim().toLowerCase()

  return state.value.pool.filter((p) => {
    if (tierFilter.value === 'HIGH' && p.tierOrder < 6) return false // Diamond+
    if (tierFilter.value === 'EMERALD' && p.tier !== 'Emerald') return false
    if (tierFilter.value === 'LOW' && p.tierOrder > 4) return false // Platinum и ниже

    if (!q) return true
    return p.username.toLowerCase().includes(q) || p.lolRank.toLowerCase().includes(q)
  })
})

function isCurrentUser(userId?: number | null): boolean {
  return Boolean(authStore.user?.id && userId && authStore.user.id === userId)
}

function splitRiotName(fullName: string): { name: string; tag: string } {
  const idx = fullName.indexOf('#')
  if (idx === -1) return { name: fullName, tag: '' }
  return { name: fullName.slice(0, idx), tag: fullName.slice(idx) }
}

function shortTeamLabel(teamName: string): string {
  return teamName.replace(/^Team\s+/i, '')
}

function getRankTone(rankStr: string): string {
  const r = rankStr.toLowerCase()
  if (r.startsWith('challenger') || r.startsWith('grandmaster')) return 'rank-apex'
  if (r.startsWith('master')) return 'rank-master'
  if (r.startsWith('diamond')) return 'rank-diamond'
  if (r.startsWith('emerald')) return 'rank-emerald'
  if (r.startsWith('platinum')) return 'rank-platinum'
  if (r.startsWith('gold')) return 'rank-gold'
  return 'rank-low'
}

function captainBarPercent(team: DraftTeam): number {
  const max = state.value?.tournament.teamBudget || 30
  return Math.min(100, Math.round((team.captainCost / max) * 100))
}

function picksBarPercent(team: DraftTeam): number {
  const max = state.value?.tournament.teamBudget || 30
  const capPct = captainBarPercent(team)
  const rawPct = Math.round((team.picksCost / max) * 100)
  return Math.min(100 - capPct, rawPct)
}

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
    if (!res.ok) throw new Error(data.error || 'Ошибка загрузки драфта')
    state.value = data
  } catch (e: unknown) {
    if (!silent) {
      errorMsg.value = e instanceof Error ? e.message : 'Ошибка сети'
    }
  } finally {
    if (!silent) {
      isLoading.value = false
    }
  }
}

function connectRealtimeStream() {
  const topic = `/tournaments/${tournamentId}/draft`
  const url = `/.well-known/mercure?topic=${encodeURIComponent(topic)}`

  eventSource = new EventSource(url)

  eventSource.onopen = () => {
    isRealtimeConnected.value = true
  }

  eventSource.onmessage = (event: MessageEvent) => {
    try {
      const updated = JSON.parse(event.data) as DraftState
      if (updated && typeof updated.initialized === 'boolean') {
        state.value = updated
      }
    } catch {
      fetchDraftState(true)
    }
  }

  eventSource.onerror = () => {
    isRealtimeConnected.value = false
  }
}

function handleVisibilityChange() {
  if (!document.hidden && !isBusy.value) {
    fetchDraftState(true)
  }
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
      errorMsg.value = data.error || 'Не удалось запустить драфт'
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
    const res = await fetch(`/api/tournaments/${tournamentId}/draft/pick`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ registrationId: player.id }),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = data.error || 'Ошибка выбора игрока'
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
  connectRealtimeStream()

  document.addEventListener('visibilitychange', handleVisibilityChange)

  // Резервный поллинг срабатывает только если Mercure SSE ещё не поднят
  fallbackTimer = window.setInterval(() => {
    if (!isRealtimeConnected.value && !isBusy.value && state.value) {
      if (state.value.initialized && state.value.currentPick === null) return
      fetchDraftState(true)
    }
  }, 2500)
})

onUnmounted(() => {
  if (eventSource) {
    eventSource.close()
  }
  if (fallbackTimer !== null) {
    window.clearInterval(fallbackTimer)
  }
  document.removeEventListener('visibilitychange', handleVisibilityChange)
})
</script>

<template>
  <div class="draft-page">
    <AppHeader />

    <div class="draft-shell">
      <header class="draft-top-bar">
        <div>
          <router-link :to="`/tournaments/${tournamentId}`" class="back-link">
            ← К странице турнира
          </router-link>
          <p class="eyebrow">SPLIT-SNAKE CAPTAIN DRAFT</p>
          <h1>{{ state?.tournament.name || 'Драфт команд' }}</h1>
        </div>

        <div v-if="authStore.isAdmin" class="admin-draft-controls">
          <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="ctrl-btn">
            ⚙ Заявки и боты
          </router-link>

          <template v-if="state?.initialized">
            <button
              v-if="state.currentPick"
              type="button"
              class="ctrl-btn"
              :disabled="isBusy"
              @click="triggerAutoPick(false)"
            >
              ⚡ Авто-пик (1 ход)
            </button>
            <button
              v-if="state.currentPick"
              type="button"
              class="ctrl-btn accent"
              :disabled="isBusy"
              @click="triggerAutoPick(true)"
            >
              ⏩ Завершить весь драфт
            </button>
            <button type="button" class="ctrl-btn danger" :disabled="isBusy" @click="resetDraft">
              Сбросить драфт
            </button>
          </template>
        </div>
      </header>

      <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>
      <div v-if="isLoading" class="loading-box">Загрузка комнаты драфта...</div>

      <!-- ================================================================== -->
      <!-- ЭКРАН 1: НАСТРОЙКА И ЗАПУСК ЖЕРЕБЬЁВКИ КАПИТАНОВ                   -->
      <!-- ================================================================== -->
      <section v-else-if="state && !state.initialized" class="setup-panel">
        <div class="setup-stats">
          <div class="stat-pill">
            <span>Участников в пуле:</span>
            <strong>{{ state.poolStats?.totalRegistrations ?? 0 }}</strong>
          </div>
          <div class="stat-pill">
            <span>Готовых капитанов:</span>
            <strong>{{ state.poolStats?.willingCaptains ?? 0 }}</strong>
          </div>
        </div>

        <template v-if="authStore.isAdmin">
          <div class="setup-grid">
            <div class="setup-group">
              <label>Количество команд (× 5 игроков)</label>
              <div class="segmented-row">
                <button
                  v-for="cnt in [4, 8, 12, 16] as const"
                  :key="cnt"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamCount === cnt }"
                  @click="teamCount = cnt"
                >
                  {{ cnt }} команд ({{ cnt * 5 }} чел.)
                </button>
              </div>
            </div>

            <div class="setup-group">
              <label>Система стоимости игроков</label>
              <div class="segmented-row">
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'budget' }"
                  @click="draftMode = 'budget'"
                >
                  С бюджетом (Salary Cap)
                </button>
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'free' }"
                  @click="draftMode = 'free'"
                >
                  Без ценников (только очередь)
                </button>
              </div>
            </div>

            <div v-if="draftMode === 'budget'" class="setup-group">
              <label>Бюджет на команду (включая рейтинг капитана)</label>
              <div class="segmented-row">
                <button
                  v-for="b in [25, 30, 35, 40]"
                  :key="b"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamBudget === b }"
                  @click="teamBudget = b"
                >
                  {{ b }} очков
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
            <div class="costs-title">Стоимость рангов (можно изменить перед стартом)</div>
            <div class="costs-grid">
              <div v-for="tier in COST_TIERS" :key="tier" class="cost-cell">
                <span>{{ tier }}</span>
                <input v-model.number="editableCosts[tier]" type="number" min="0" max="100" />
              </div>
            </div>
          </div>

          <div class="setup-footer">
            <button type="button" class="launch-btn" :disabled="isBusy" @click="startDraft">
              🎲 Посеять капитанов (Roll) и начать драфт
            </button>
          </div>
        </template>

        <div v-else class="viewer-wait-box">
          <span class="live-sync-pill">
            <span class="live-dot"></span>
            ОЖИДАНИЕ СТАРТА
          </span>
          <h3>Жеребьёвка капитанов ещё не запущена</h3>
          <p>
            Как только организатор запустит распределение, эта страница обновится автоматически.
          </p>
        </div>
      </section>

      <!-- ================================================================== -->
      <!-- ЭКРАН 2: АКТИВНЫЙ ДРАФТ (ОЧЕРЕДЬ + КОМАНДЫ + ПУЛ ИГРОКОВ)          -->
      <!-- ================================================================== -->
      <template v-else-if="state && state.initialized">
        <!-- Компактная командная панель: слева текущий ход, справа личный статус -->
        <div class="command-bar" :class="{ finished: !state.currentPick }">
          <div class="command-left">
            <template v-if="state.currentPick">
              <span class="live-sync-pill" :class="{ sse: isRealtimeConnected }">
                <span class="live-dot"></span>
                {{ isRealtimeConnected ? 'INSTANT LIVE' : 'LIVE' }}
              </span>
              <span class="turn-round">РАУНД {{ state.currentPick.roundNumber }}/4</span>
              <span class="turn-sep">•</span>
              <span class="turn-pick">ПИК #{{ state.currentPick.pickNumber }}</span>
              <span class="turn-sep">→</span>
              <strong class="turn-team">{{ state.currentPick.teamName }}</strong>
            </template>
            <template v-else>
              <strong class="finished-label"> ✓ ДРАФТ ЗАВЕРШЁН — ВСЕ СОСТАВЫ СФОРМИРОВАНЫ </strong>
            </template>
          </div>

          <div v-if="myTeamInfo || isUserInPool" class="command-right">
            <span
              v-if="
                myTeamInfo?.role === 'captain' && state.currentPick?.teamId === myTeamInfo.team.id
              "
              class="status-chip turn"
            >
              ⚔️ Ваш ход! Выберите игрока в пуле
            </span>
            <span v-else-if="myTeamInfo?.role === 'captain'" class="status-chip captain">
              👑 Капитан {{ shortTeamLabel(myTeamInfo.team.name) }} (#{{
                myTeamInfo.team.seedOrder
              }})
            </span>
            <span v-else-if="myTeamInfo?.role === 'player'" class="status-chip drafted">
              ✓ Вы в {{ myTeamInfo.team.name }} (R{{ myTeamInfo.roundNumber }})
            </span>
            <span v-else-if="isUserInPool" class="status-chip waiting">
              ⏳ Вы в пуле ожидания
            </span>
          </div>
        </div>

        <!-- Лента очередности по 4 раундам -->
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
                :title="
                  p.pickedPlayer
                    ? `${p.teamName} → ${p.pickedPlayer.username}`
                    : `${p.teamName} (ожидает хода)`
                "
              >
                <span v-if="p.pickedPlayer" class="chip-check">✓</span>
                <span v-else class="chip-seed">#{{ p.seedOrder }}</span>
                <span class="chip-name">{{ shortTeamLabel(p.teamName) }}</span>
              </div>
            </div>
          </div>
        </div>

        <!-- Основная рабочая область: слева команды, справа пул игроков -->
        <div class="draft-workspace">
          <!-- Сетка команд -->
          <div class="teams-grid">
            <article
              v-for="team in state.teams"
              :key="team.id"
              class="team-card"
              :class="{
                'is-turn': state.currentPick?.teamId === team.id,
                'is-my-team': myTeamInfo?.team.id === team.id,
              }"
            >
              <!-- Строка 1 шапки: номер, название, ролл и бейдж хода (без переносов) -->
              <div class="team-head-top">
                <div class="team-title-wrap">
                  <span class="seed-badge">#{{ team.seedOrder }}</span>
                  <h3 :title="team.name">{{ shortTeamLabel(team.name) }}</h3>
                  <span v-if="team.rollValue !== null" class="roll-badge" title="Tie-break roll">
                    🎲 {{ team.rollValue }}
                  </span>
                </div>

                <span v-if="state.currentPick?.teamId === team.id" class="turn-pill"> ПИКАЕТ </span>
              </div>

              <!-- Строка 2 шапки: сегментированный баланс бюджета -->
              <div v-if="isBudgetMode" class="team-budget-box">
                <div class="budget-meta-line">
                  <div class="budget-formula">
                    <span class="num-cap" title="Капитан">👑 {{ team.captainCost }}</span>
                    <span class="num-muted">+</span>
                    <span class="num-picks" title="Пики">{{ team.picksCost }}</span>
                    <span class="num-muted">/ {{ state.tournament.teamBudget }}</span>
                  </div>
                  <span class="num-left" :class="{ low: (team.remainingBudget ?? 0) <= 3 }">
                    Остаток: {{ team.remainingBudget }}
                  </span>
                </div>

                <div class="segmented-bar" aria-hidden="true">
                  <div
                    class="bar-seg-captain"
                    :style="{ width: `${captainBarPercent(team)}%` }"
                  ></div>
                  <div class="bar-seg-picks" :style="{ width: `${picksBarPercent(team)}%` }"></div>
                </div>
              </div>

              <!-- Ростер 5 слотов -->
              <ul class="roster-list">
                <!-- Слот 1: Капитан -->
                <li
                  class="roster-row captain-row"
                  :class="{ 'is-me': isCurrentUser(team.captain.userId) }"
                >
                  <div class="player-meta">
                    <span class="cap-crown">👑</span>
                    <span class="player-name">
                      {{ splitRiotName(team.captain.username).name
                      }}<span class="riot-tag">{{ splitRiotName(team.captain.username).tag }}</span>
                    </span>
                    <span v-if="isCurrentUser(team.captain.userId)" class="me-tag">ВЫ</span>
                  </div>

                  <div class="row-right">
                    <span class="rank-mini" :class="getRankTone(team.captain.lolRank)">
                      {{ team.captain.lolRank.split(' (')[0] }}
                    </span>
                    <span v-if="isBudgetMode" class="price-pill captain-price">
                      {{ team.captainCost }}
                    </span>
                  </div>
                </li>

                <!-- Слоты 2–5: Добраные игроки -->
                <li
                  v-for="slot in 4"
                  :key="slot"
                  class="roster-row"
                  :class="{ 'is-me': isCurrentUser(team.roster[slot - 1]?.userId) }"
                >
                  <template v-if="team.roster[slot - 1]">
                    <div class="player-meta">
                      <span class="slot-idx">R{{ team.roster[slot - 1].roundNumber }}</span>
                      <span class="player-name">
                        {{ splitRiotName(team.roster[slot - 1].username).name
                        }}<span class="riot-tag">{{
                          splitRiotName(team.roster[slot - 1].username).tag
                        }}</span>
                      </span>
                      <span v-if="isCurrentUser(team.roster[slot - 1]?.userId)" class="me-tag">
                        ВЫ
                      </span>
                    </div>

                    <div class="row-right">
                      <span class="rank-mini" :class="getRankTone(team.roster[slot - 1].lolRank)">
                        {{ team.roster[slot - 1].lolRank.split(' (')[0] }}
                      </span>
                      <span v-if="isBudgetMode" class="price-pill pick-price">
                        {{ team.roster[slot - 1].cost }}
                      </span>
                    </div>
                  </template>
                  <template v-else>
                    <span class="empty-slot">Слот #{{ slot + 1 }}</span>
                  </template>
                </li>
              </ul>
            </article>
          </div>

          <!-- Правая колонка: компактный пул свободных игроков -->
          <aside class="pool-panel">
            <div class="pool-head">
              <div class="pool-title-row">
                <h2>Свободный пул</h2>
                <span class="pool-counter">{{ state.pool.length }}</span>
              </div>

              <input
                v-model="poolSearch"
                type="text"
                class="pool-search"
                placeholder="Поиск по нику или рангу..."
              />

              <div class="tier-tabs">
                <button
                  type="button"
                  class="tier-tab"
                  :class="{ active: tierFilter === 'ALL' }"
                  @click="tierFilter = 'ALL'"
                >
                  Все
                </button>
                <button
                  type="button"
                  class="tier-tab"
                  :class="{ active: tierFilter === 'HIGH' }"
                  @click="tierFilter = 'HIGH'"
                >
                  Diamond+
                </button>
                <button
                  type="button"
                  class="tier-tab"
                  :class="{ active: tierFilter === 'EMERALD' }"
                  @click="tierFilter = 'EMERALD'"
                >
                  Emerald
                </button>
                <button
                  type="button"
                  class="tier-tab"
                  :class="{ active: tierFilter === 'LOW' }"
                  @click="tierFilter = 'LOW'"
                >
                  Plat−
                </button>
              </div>
            </div>

            <div class="pool-list">
              <button
                v-for="player in filteredPool"
                :key="player.id"
                type="button"
                class="pool-card"
                :class="[
                  getRankTone(player.lolRank),
                  {
                    disabled: !canUserPick || !player.canAfford || isBusy,
                    unaffordable: isBudgetMode && !player.canAfford,
                    'is-me': isCurrentUser(player.userId),
                  },
                ]"
                :disabled="!canUserPick || !player.canAfford || isBusy"
                @click="pickPlayer(player)"
              >
                <div class="pool-player-info">
                  <div class="pool-name-row">
                    <strong>
                      {{ splitRiotName(player.username).name
                      }}<span class="riot-tag">{{ splitRiotName(player.username).tag }}</span>
                    </strong>
                    <span v-if="isCurrentUser(player.userId)" class="me-tag">ЭТО ВЫ</span>
                  </div>
                  <span class="pool-rank-line">{{ player.lolRank }}</span>
                </div>

                <div class="pool-right">
                  <span v-if="isBudgetMode" class="pool-cost">{{ player.cost }}</span>
                  <span v-if="canUserPick && player.canAfford" class="pick-cta">ВЗЯТЬ</span>
                </div>
              </button>
            </div>
          </aside>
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
  --gold: #f59e0b;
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

.admin-draft-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ctrl-btn {
  display: inline-flex;
  align-items: center;
  text-decoration: none;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 13px;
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

/* Unified Command Bar */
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

/* Readable Rounds Strip */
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

/* Workspace */
.draft-workspace {
  display: grid;
  grid-template-columns: 1fr 330px;
  gap: 16px;
  align-items: start;
}

.teams-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(295px, 1fr));
  gap: 14px;
}

.team-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 12px;
  padding: 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
  transition:
    border-color 0.2s,
    box-shadow 0.2s;
}

.team-card.is-my-team {
  border-color: rgba(216, 195, 165, 0.45);
}

.team-card.is-turn {
  border-color: #fb7185;
  box-shadow: 0 0 22px rgba(225, 29, 72, 0.24);
}

/* Fixed-height Team Card Header */
.team-head-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 26px;
}

.team-title-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.seed-badge {
  font-size: 11px;
  font-weight: 800;
  color: var(--champagne);
  flex-shrink: 0;
}

.team-title-wrap h3 {
  font-size: 15px;
  font-weight: 700;
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.roll-badge {
  font-size: 10px;
  font-weight: 700;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.22);
  color: #d8b4fe;
  flex-shrink: 0;
}

.turn-pill {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.12em;
  padding: 3px 7px;
  border-radius: 4px;
  background: var(--crimson);
  color: #fff;
  flex-shrink: 0;
}

.team-budget-box {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.budget-meta-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 11px;
  font-variant-numeric: tabular-nums;
}

.budget-formula {
  display: flex;
  align-items: center;
  gap: 4px;
  font-weight: 700;
}

.num-cap {
  color: #fbbf24;
}

.num-picks {
  color: #fb7185;
}

.num-muted {
  color: var(--muted);
  font-weight: 500;
}

.num-left {
  font-weight: 700;
  color: #34d399;
}

.num-left.low {
  color: #f87171;
}

.segmented-bar {
  width: 100%;
  height: 5px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  overflow: hidden;
  display: flex;
}

.bar-seg-captain {
  height: 100%;
  background: linear-gradient(90deg, #d97706, #fbbf24);
  border-right: 1px solid #07060b;
  transition: width 0.25s ease;
}

.bar-seg-picks {
  height: 100%;
  background: linear-gradient(90deg, #e11d48, #fb7185);
  transition: width 0.25s ease;
}

/* Roster */
.roster-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.roster-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 9px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 12px;
  min-height: 31px;
}

.roster-row.captain-row {
  background: rgba(245, 158, 11, 0.09);
  border-color: rgba(245, 158, 11, 0.35);
  border-left: 3px solid #f59e0b;
}

.roster-row.is-me {
  outline: 1px solid var(--champagne);
  background: rgba(216, 195, 165, 0.12);
}

.player-meta {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.player-name {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.riot-tag {
  color: var(--muted);
  font-weight: 400;
  font-size: 11px;
}

.row-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.rank-mini {
  font-size: 10px;
  font-weight: 700;
}

.slot-idx {
  font-size: 10px;
  font-weight: 700;
  color: var(--muted);
  flex-shrink: 0;
}

.empty-slot {
  color: rgba(152, 146, 166, 0.45);
  font-size: 11px;
  font-style: italic;
}

.me-tag {
  font-size: 9px;
  font-weight: 800;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.22);
  color: var(--champagne);
  border: 1px solid rgba(216, 195, 165, 0.45);
  flex-shrink: 0;
}

.price-pill {
  font-size: 11px;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 4px;
}

.captain-price {
  background: rgba(245, 158, 11, 0.2);
  color: #fbbf24;
}

.pick-price {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
}

/* Rank Colors */
.rank-apex {
  color: #fbbf24;
}
.rank-master {
  color: #c084fc;
}
.rank-diamond {
  color: #38bdf8;
}
.rank-emerald {
  color: #34d399;
}
.rank-platinum {
  color: #2dd4bf;
}
.rank-gold {
  color: #facc15;
}
.rank-low {
  color: #9ca3af;
}

/* Compact Pool Panel */
.pool-panel {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 12px;
  padding: 12px;
  position: sticky;
  top: 88px;
}

.pool-head {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 10px;
}

.pool-title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.pool-head h2 {
  font-size: 14px;
  margin: 0;
  color: var(--champagne);
}

.pool-counter {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  color: var(--pearl);
}

.pool-search {
  background: rgba(7, 6, 11, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 7px 10px;
  border-radius: 6px;
  font-size: 12px;
  outline: none;
}

.tier-tabs {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 4px;
}

.tier-tab {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--muted);
  font-size: 10px;
  font-weight: 700;
  padding: 5px 4px;
  border-radius: 5px;
  cursor: pointer;
}

.tier-tab.active {
  background: rgba(225, 29, 72, 0.2);
  border-color: rgba(225, 29, 72, 0.5);
  color: #fff;
}

.pool-list {
  max-height: calc(100vh - 260px);
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 5px;
  padding-right: 2px;
}

.pool-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-left: 3px solid rgba(255, 255, 255, 0.2);
  color: var(--pearl);
  padding: 7px 10px;
  border-radius: 7px;
  text-align: left;
  cursor: pointer;
  transition: all 0.15s;
}

.pool-card.rank-apex {
  border-left-color: #fbbf24;
}
.pool-card.rank-master {
  border-left-color: #c084fc;
}
.pool-card.rank-diamond {
  border-left-color: #38bdf8;
}
.pool-card.rank-emerald {
  border-left-color: #10b981;
}
.pool-card.rank-platinum {
  border-left-color: #2dd4bf;
}
.pool-card.rank-gold {
  border-left-color: #eab308;
}

.pool-card.is-me {
  border-color: rgba(216, 195, 165, 0.7);
  background: rgba(216, 195, 165, 0.11);
}

.pool-card:hover:not(:disabled) {
  border-color: #fb7185;
  background: rgba(225, 29, 72, 0.14);
}

.pool-card.disabled {
  cursor: default;
}

.pool-card.unaffordable {
  opacity: 0.35;
}

.pool-player-info {
  display: flex;
  flex-direction: column;
  gap: 1px;
  min-width: 0;
}

.pool-name-row {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.pool-player-info strong {
  font-size: 12.5px;
  color: var(--pearl);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pool-rank-line {
  font-size: 10.5px;
  color: var(--muted);
}

.pool-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.pool-cost {
  font-size: 11px;
  font-weight: 800;
  color: #fda4af;
  background: rgba(225, 29, 72, 0.18);
  padding: 2px 7px;
  border-radius: 4px;
}

.pick-cta {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: #34d399;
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

@media (max-width: 960px) {
  .draft-workspace {
    grid-template-columns: 1fr;
  }
  .pool-panel {
    position: static;
  }
}
</style>
