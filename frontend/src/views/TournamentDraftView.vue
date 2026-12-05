<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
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

const isBudgetMode = computed(() => state.value?.tournament.draftMode === 'budget')

const canUserPick = computed(() => {
  if (!state.value?.currentPick || !authStore.isAuthenticated) return false
  if (authStore.isAdmin) return true
  return authStore.user?.id === state.value.currentPick.captainUserId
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
  if (!q) return state.value.pool
  return state.value.pool.filter(
    (p) => p.username.toLowerCase().includes(q) || p.lolRank.toLowerCase().includes(q),
  )
})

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

async function fetchDraftState() {
  try {
    isLoading.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/draft`, { credentials: 'include' })
    const data = await res.json()
    if (!res.ok) throw new Error(data.error || 'Ошибка загрузки драфта')
    state.value = data
  } catch (e: unknown) {
    errorMsg.value = e instanceof Error ? e.message : 'Ошибка сети'
  } finally {
    isLoading.value = false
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
})
</script>

<template>
  <div class="draft-page">
    <AppHeader />

    <div class="draft-shell">
      <header class="draft-top-bar">
        <div>
          <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="back-link">
            ← К списку заявок и ботам
          </router-link>
          <p class="eyebrow">SPLIT-SNAKE CAPTAIN DRAFT</p>
          <h1>{{ state?.tournament.name || 'Драфт команд' }}</h1>
        </div>

        <div v-if="state?.initialized && authStore.isAdmin" class="admin-draft-controls">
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
          <button
            v-if="authStore.isAdmin"
            type="button"
            class="launch-btn"
            :disabled="isBusy"
            @click="startDraft"
          >
            🎲 Посеять капитанов (Roll) и начать драфт
          </button>
          <p v-else class="wait-hint">Ожидание запуска драфта организатором...</p>
        </div>
      </section>

      <!-- ================================================================== -->
      <!-- ЭКРАН 2: АКТИВНЫЙ ДРАФТ (ОЧЕРЕДЬ + КОМАНДЫ + ПУЛ ИГРОКОВ)          -->
      <!-- ================================================================== -->
      <template v-else-if="state && state.initialized">
        <!-- Баннер текущего хода -->
        <div class="turn-banner" :class="{ finished: !state.currentPick }">
          <template v-if="state.currentPick">
            <span class="turn-round">РАУНД {{ state.currentPick.roundNumber }} / 4</span>
            <span class="turn-sep">•</span>
            <span class="turn-pick">ПИК #{{ state.currentPick.pickNumber }}</span>
            <span class="turn-sep">→</span>
            <strong class="turn-team">{{ state.currentPick.teamName }}</strong>
          </template>
          <template v-else>
            <strong>✓ ДРАФТ ЗАВЕРШЁН — ВСЕ СОСТАВЫ СФОРМИРОВАНЫ</strong>
          </template>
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
                :title="p.pickedPlayer ? `${p.teamName}: ${p.pickedPlayer.username}` : p.teamName"
              >
                <span class="chip-seed">#{{ p.seedOrder }}</span>
                <span class="chip-name">{{ p.teamName.replace('Team ', '') }}</span>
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
              :class="{ 'is-turn': state.currentPick?.teamId === team.id }"
            >
              <div class="team-card-head">
                <div class="team-title-wrap">
                  <span class="seed-badge">#{{ team.seedOrder }}</span>
                  <h3>{{ team.name }}</h3>
                  <span v-if="team.rollValue !== null" class="roll-badge" title="Tie-break roll">
                    🎲 {{ team.rollValue }}
                  </span>
                </div>

                <!-- Визуальный баланс: Золотой (капитан) + Малиновый (пики) / Лимит -->
                <div v-if="isBudgetMode" class="budget-numbers">
                  <span class="num-cap" title="Стоимость капитана">👑 {{ team.captainCost }}</span>
                  <span class="num-plus">+</span>
                  <span class="num-picks" title="Стоимость выбранных игроков">
                    {{ team.picksCost }}
                  </span>
                  <span class="num-total">/ {{ state.tournament.teamBudget }}</span>
                  <span class="num-left" :class="{ low: (team.remainingBudget ?? 0) <= 3 }">
                    ({{ team.remainingBudget }})
                  </span>
                </div>
              </div>

              <!-- Двухцветная шкала бюджета -->
              <div v-if="isBudgetMode" class="segmented-bar" aria-hidden="true">
                <div
                  class="bar-seg-captain"
                  :style="{ width: `${captainBarPercent(team)}%` }"
                ></div>
                <div class="bar-seg-picks" :style="{ width: `${picksBarPercent(team)}%` }"></div>
              </div>

              <!-- Ростер 5 слотов -->
              <ul class="roster-list">
                <!-- Слот 1: Капитан (золотой акцент) -->
                <li class="roster-row captain-row">
                  <div class="player-meta">
                    <span class="cap-crown">👑</span>
                    <span class="player-name">{{ team.captain.username }}</span>
                    <span class="player-rank">{{ team.captain.lolRank.split(' (')[0] }}</span>
                  </div>
                  <span v-if="isBudgetMode" class="price-pill captain-price">
                    {{ team.captainCost }}
                  </span>
                </li>

                <!-- Слоты 2–5: Добраные игроки -->
                <li v-for="slot in 4" :key="slot" class="roster-row">
                  <template v-if="team.roster[slot - 1]">
                    <div class="player-meta">
                      <span class="slot-idx">R{{ team.roster[slot - 1].roundNumber }}</span>
                      <span class="player-name">{{ team.roster[slot - 1].username }}</span>
                      <span class="player-rank">
                        {{ team.roster[slot - 1].lolRank.split(' (')[0] }}
                      </span>
                    </div>
                    <span v-if="isBudgetMode" class="price-pill pick-price">
                      {{ team.roster[slot - 1].cost }}
                    </span>
                  </template>
                  <template v-else>
                    <span class="empty-slot">Свободный слот #{{ slot + 1 }}</span>
                  </template>
                </li>
              </ul>
            </article>
          </div>

          <!-- Правая колонка: пул свободных игроков -->
          <aside class="pool-panel">
            <div class="pool-head">
              <h2>Свободный пул ({{ state.pool.length }})</h2>
              <input
                v-model="poolSearch"
                type="text"
                class="pool-search"
                placeholder="Ник или ранг..."
              />
            </div>

            <div class="pool-list">
              <button
                v-for="player in filteredPool"
                :key="player.id"
                type="button"
                class="pool-card"
                :class="{
                  disabled: !canUserPick || !player.canAfford || isBusy,
                  unaffordable: isBudgetMode && !player.canAfford,
                }"
                :disabled="!canUserPick || !player.canAfford || isBusy"
                @click="pickPlayer(player)"
              >
                <div class="pool-player-info">
                  <strong>{{ player.username }}</strong>
                  <span>{{ player.lolRank }}</span>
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
  --bg-surface: rgba(14, 12, 22, 0.9);
  --crimson: #e11d48;
  --gold: #f59e0b;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background: var(--bg-obsidian);
  color: var(--pearl);
  padding: 104px 4% 72px;
}

.draft-shell {
  max-width: 1440px;
  margin: 0 auto;
}

.draft-top-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  margin-bottom: 20px;
  padding-bottom: 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.back-link {
  display: inline-block;
  color: var(--muted);
  text-decoration: none;
  font-size: 12px;
  margin-bottom: 8px;
}

.back-link:hover {
  color: var(--champagne);
}

.eyebrow {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.24em;
  color: var(--champagne);
  margin: 0 0 4px;
}

.draft-top-bar h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(28px, 3.6vw, 42px);
  font-weight: 400;
  margin: 0;
}

.admin-draft-controls {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.ctrl-btn {
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 9px 14px;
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
  padding: 12px 16px;
  border-radius: 8px;
  margin-bottom: 16px;
  font-size: 13px;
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

/* Turn Banner & Timeline */
.turn-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 13px 20px;
  border-radius: 10px;
  background: linear-gradient(90deg, rgba(225, 29, 72, 0.18), rgba(147, 51, 234, 0.18));
  border: 1px solid rgba(225, 29, 72, 0.45);
  margin-bottom: 14px;
  font-size: 14px;
}

.turn-banner.finished {
  background: rgba(52, 211, 153, 0.14);
  border-color: rgba(52, 211, 153, 0.4);
  color: #6ee7b7;
}

.turn-round {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.16em;
  color: var(--champagne);
}

.rounds-strip {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 10px;
  margin-bottom: 20px;
}

.round-block {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  padding: 8px 10px;
  display: flex;
  align-items: center;
  gap: 8px;
}

.round-label {
  font-size: 11px;
  font-weight: 800;
  color: var(--champagne);
  min-width: 24px;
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
  font-size: 10px;
  padding: 3px 6px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.04);
  color: var(--muted);
  border: 1px solid transparent;
}

.pick-chip.done {
  opacity: 0.45;
  text-decoration: line-through;
}

.pick-chip.active {
  background: rgba(225, 29, 72, 0.28);
  border-color: #fb7185;
  color: #fff;
  font-weight: 700;
}

/* Workspace */
.draft-workspace {
  display: grid;
  grid-template-columns: 1fr 340px;
  gap: 20px;
  align-items: start;
}

.teams-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(290px, 1fr));
  gap: 14px;
}

.team-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 14px;
  transition:
    border-color 0.2s,
    box-shadow 0.2s;
}

.team-card.is-turn {
  border-color: #fb7185;
  box-shadow: 0 0 24px rgba(225, 29, 72, 0.24);
}

.team-card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.team-title-wrap {
  display: flex;
  align-items: center;
  gap: 6px;
}

.seed-badge {
  font-size: 11px;
  font-weight: 700;
  color: var(--champagne);
}

.team-title-wrap h3 {
  font-size: 15px;
  margin: 0;
}

.roll-badge {
  font-size: 10px;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.22);
  color: #d8b4fe;
}

/* Цветовой индикатор бюджета (Золото = капитан, Малина = пики) */
.budget-numbers {
  display: flex;
  align-items: center;
  gap: 4px;
  font-size: 12px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.num-cap {
  color: #fbbf24;
}

.num-plus,
.num-total {
  color: var(--muted);
  font-weight: 500;
}

.num-picks {
  color: #fb7185;
}

.num-left {
  color: #34d399;
  margin-left: 2px;
}

.num-left.low {
  color: #f87171;
}

.segmented-bar {
  width: 100%;
  height: 6px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  overflow: hidden;
  display: flex;
  margin-bottom: 12px;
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
  gap: 6px;
}

.roster-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 7px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 12px;
}

.roster-row.captain-row {
  background: rgba(245, 158, 11, 0.09);
  border-color: rgba(245, 158, 11, 0.35);
  border-left: 3px solid #f59e0b;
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

.player-rank {
  font-size: 11px;
  color: var(--muted);
}

.slot-idx {
  font-size: 10px;
  font-weight: 700;
  color: var(--muted);
}

.empty-slot {
  color: rgba(152, 146, 166, 0.55);
  font-style: italic;
}

.price-pill {
  font-size: 11px;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 4px;
}

.captain-price {
  background: rgba(245, 158, 11, 0.2);
  color: #fbbf24;
  border: 1px solid rgba(245, 158, 11, 0.45);
}

.pick-price {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.4);
}

/* Pool */
.pool-panel {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 14px;
  position: sticky;
  top: 96px;
}

.pool-head {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-bottom: 12px;
}

.pool-head h2 {
  font-size: 15px;
  margin: 0;
  color: var(--champagne);
}

.pool-search {
  background: rgba(7, 6, 11, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 10px;
  border-radius: 6px;
  font-size: 12px;
  outline: none;
}

.pool-list {
  max-height: 68vh;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.pool-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--pearl);
  padding: 9px 11px;
  border-radius: 8px;
  text-align: left;
  cursor: pointer;
  transition: all 0.15s;
}

.pool-card:hover:not(:disabled) {
  border-color: #fb7185;
  background: rgba(225, 29, 72, 0.12);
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
  gap: 2px;
  min-width: 0;
}

.pool-player-info strong {
  font-size: 13px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pool-player-info span {
  font-size: 11px;
  color: var(--muted);
}

.pool-right {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pool-cost {
  font-size: 12px;
  font-weight: 800;
  color: #fda4af;
  background: rgba(225, 29, 72, 0.16);
  padding: 3px 7px;
  border-radius: 4px;
}

.pick-cta {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.1em;
  color: #34d399;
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
