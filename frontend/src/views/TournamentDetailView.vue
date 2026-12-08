<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from 'vue-i18n'
import AppHeader from '@/components/AppHeader.vue'
import { resolveApiError } from '@/utils/apiError'

interface MyRegistration {
  id: number
  lolRank: string
  isCaptainWilling: boolean
  links: {
    opgg: string | null
    leagueOfGraphs: string | null
    dpm: string | null
  }
  registeredAt: string
}

interface TournamentHub {
  id: number
  name: string
  format: string
  status: 'registration' | 'draft' | 'active' | 'completed' | string
  maxTeams: number
  registeredTeams: number
  startDate: string | null
  draftMode: 'budget' | 'free'
  teamBudget: number | null
  isRegistered: boolean
  myRegistrations: MyRegistration[]
  myTeam: {
    teamId: number
    teamName: string
    seedOrder: number
    role: 'captain' | 'player'
    roundNumber?: number
  } | null
}

interface LobbyParticipant {
  id: number
  user: {
    id: number
    username: string
    avatar: string | null
    discordId: string
  }
  lolRank: string | null
  isCaptainWilling: boolean
  links: {
    opgg: string | null
    leagueOfGraphs: string | null
    dpm: string | null
  }
}

interface DraftTeamSummary {
  id: number
  name: string
  seedOrder: number
  rollValue: number | null
  captainCost: number
  totalSpent: number
  captain: {
    userId: number | null
    username: string
    lolRank: string
    cost: number
  }
  roster: {
    userId: number | null
    username: string
    lolRank: string
    cost: number
    roundNumber: number
  }[]
}

const route = useRoute()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const tournamentId = Number(route.params.id || 1)

const hub = ref<TournamentHub | null>(null)
const participants = ref<LobbyParticipant[]>([])
const draftTeams = ref<DraftTeamSummary[]>([])
const activeTab = ref<'lobby' | 'teams'>('lobby')
const searchFilter = ref('')
const isLoading = ref(true)
const isMutating = ref(false)
const errorMsg = ref('')

const currentStageIndex = computed(() => {
  const st = hub.value?.status
  if (st === 'draft') return 1
  if (st === 'active' || st === 'completed') return 2
  return 0
})

const captainsCount = computed(() => participants.value.filter((p) => p.isCaptainWilling).length)

const filteredParticipants = computed(() => {
  const q = searchFilter.value.trim().toLowerCase()
  if (!q) return participants.value
  return participants.value.filter(
    (p) => p.user.username.toLowerCase().includes(q) || (p.lolRank ?? '').toLowerCase().includes(q),
  )
})

function formatDate(dateStr: string | null): string {
  if (!dateStr) return 'Дата уточняется'
  const parsed = new Date(dateStr.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return dateStr
  return new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric',
    month: 'long',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
}

async function loadAll() {
  try {
    isLoading.value = true
    errorMsg.value = ''

    const [hubRes, regRes, draftRes] = await Promise.all([
      fetch(`/api/tournaments/${tournamentId}`, { credentials: 'include' }),
      fetch(`/api/tournaments/${tournamentId}/registrations`, { credentials: 'include' }),
      fetch(`/api/tournaments/${tournamentId}/draft`, { credentials: 'include' }),
    ])

    if (!hubRes.ok) {
      const errData = await hubRes.json().catch(() => null)
      throw new Error(resolveApiError(errData, t, te, t('errors.TOURNAMENT_NOT_FOUND')))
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

    if (hub.value && (hub.value.status === 'draft' || hub.value.status === 'active')) {
      activeTab.value = 'teams'
    }
  } catch (e: unknown) {
    errorMsg.value = e instanceof Error ? e.message : t('errors.TOURNAMENT_LOAD_FAILED')
  } finally {
    isLoading.value = false
  }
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
      await loadAll()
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
      await loadAll()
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
  await loadAll()
})
</script>

<template>
  <div class="hub-page">
    <AppHeader />

    <main class="hub-container">
      <div class="top-nav-row">
        <router-link to="/tournaments" class="back-link">← Все турниры</router-link>

        <div v-if="authStore.isAdmin" class="admin-links">
          <router-link to="/admin" class="admin-chip">
            ← Админ-панель
          </router-link>
          <router-link :to="`/admin/tournaments/${tournamentId}/registrations`" class="admin-chip">
            ⚙ Модерация и боты
          </router-link>
          <router-link :to="`/tournaments/${tournamentId}/draft`" class="admin-chip accent">
            ⚔️ Управление драфтом
          </router-link>
        </div>
      </div>

      <div v-if="isLoading" class="state-card">Загрузка информации о турнире...</div>
      <div v-else-if="errorMsg" class="state-card error">{{ errorMsg }}</div>

      <template v-else-if="hub">
        <!-- Заголовок и метаданные -->
        <section class="hero-card">
          <div class="hero-badges">
            <span class="pill-format">{{ hub.format }}</span>
            <span class="pill-mode">
              {{ hub.draftMode === 'budget' ? `Salary Cap (${hub.teamBudget} pts)` : 'Free Draft' }}
            </span>
          </div>

          <h1>{{ hub.name }}</h1>

          <div class="hero-meta-grid">
            <div class="meta-box">
              <span>СТАРТ МАТЧЕЙ</span>
              <strong>{{ formatDate(hub.startDate) }}</strong>
            </div>
            <div class="meta-box">
              <span>УЧАСТНИКОВ В ПУЛЕ</span>
              <strong>{{ hub.registeredTeams }} / {{ hub.maxTeams }}</strong>
            </div>
            <div class="meta-box">
              <span>ГОТОВЫХ КАПИТАНОВ</span>
              <strong>{{ captainsCount }}</strong>
            </div>
          </div>

          <!-- Трекер стадий турнира -->
          <div class="stage-stepper">
            <div
              class="step-item"
              :class="{ active: currentStageIndex === 0, done: currentStageIndex > 0 }"
            >
              <span class="step-num">01</span>
              <div class="step-text">
                <strong>Регистрация</strong>
                <span>Сбор заявок и рангов</span>
              </div>
            </div>

            <div class="step-line" :class="{ filled: currentStageIndex >= 1 }"></div>

            <div
              class="step-item"
              :class="{ active: currentStageIndex === 1, done: currentStageIndex > 1 }"
            >
              <span class="step-num">02</span>
              <div class="step-text">
                <strong>Жеребьёвка и Драфт</strong>
                <span>Roll капитанов и Split-Snake</span>
              </div>
            </div>

            <div class="step-line" :class="{ filled: currentStageIndex >= 2 }"></div>

            <div class="step-item" :class="{ active: currentStageIndex === 2 }">
              <span class="step-num">03</span>
              <div class="step-text">
                <strong>Составы и Сетка</strong>
                <span>Утверждённые пятёрки</span>
              </div>
            </div>
          </div>
        </section>

        <!-- Персональный статус текущего игрока -->
        <section class="personal-banner" :class="hub.status">
          <template v-if="!authStore.isAuthenticated">
            <div>
              <strong>Вы просматриваете турнир как гость</strong>
              <p>Войдите через Discord, чтобы подать заявку и отслеживать свой статус в драфте.</p>
            </div>
            <button type="button" class="crimson-btn" @click="authStore.login">
              Войти через Discord
            </button>
          </template>

          <template v-else-if="hub.status === 'draft' || hub.status === 'drafting'">
            <div>
              <div class="live-indicator">
                <span class="live-dot"></span>
                <span>ДРАФТ ИДЁТ ПРЯМО СЕЙЧАС</span>
              </div>
              <p v-if="hub.myTeam?.role === 'captain'">
                Вы капитан команды <strong>{{ hub.myTeam.teamName }}</strong> (посев #{{
                  hub.myTeam.seedOrder
                }}). Заходите в комнату выбора!
              </p>
              <p v-else-if="hub.myTeam">
                Вас уже выбрали в команду <strong>{{ hub.myTeam.teamName }}</strong> (раунд
                {{ hub.myTeam.roundNumber }}).
              </p>
              <p v-else-if="hub.isRegistered">
                Вы в пуле участников — следите за выбором капитанов в прямом эфире.
              </p>
              <p v-else>Наблюдайте за формированием составов в реальном времени.</p>
            </div>

            <router-link :to="`/tournaments/${hub.id}/draft`" class="crimson-btn">
              {{ hub.myTeam?.role === 'captain' ? '⚔️ Войти в драфт' : '🔴 Смотреть драфт LIVE' }}
            </router-link>
          </template>

          <template v-else-if="hub.status === 'active' || hub.status === 'completed'">
            <div>
              <strong v-if="hub.myTeam">
                {{
                  hub.myTeam.role === 'captain'
                    ? `👑 Вы капитан команды ${hub.myTeam.teamName}`
                    : `✓ Ваш состав: ${hub.myTeam.teamName}`
                }}
              </strong>
              <strong v-else>Составы команд сформированы</strong>
              <p>Драфт завершён. Вы можете посмотреть историю пиков или состав всех команд ниже.</p>
            </div>

            <router-link :to="`/tournaments/${hub.id}/draft`" class="outline-btn">
              История драфта →
            </router-link>
          </template>

          <!-- Стадия регистрации -->
          <template v-else>
            <div v-if="hub.isRegistered" class="my-regs-block">
              <div class="reg-confirmed-head">
                <span class="check-pill">✓ ВЫ ЗАРЕГИСТРИРОВАНЫ</span>
                <span>Ожидайте закрытия набора и старта жеребьёвки капитанов</span>
              </div>

              <div class="my-regs-list">
                <div v-for="reg in hub.myRegistrations" :key="reg.id" class="my-reg-chip">
                  <span class="reg-rank">{{ reg.lolRank }}</span>

                  <button
                    type="button"
                    class="cap-switch-btn"
                    :class="{ active: reg.isCaptainWilling }"
                    :disabled="isMutating"
                    @click="toggleMyCaptain(reg)"
                  >
                    {{ reg.isCaptainWilling ? '★ Готов быть капитаном' : '☆ Обычный игрок' }}
                  </button>

                  <button
                    type="button"
                    class="withdraw-btn"
                    :disabled="isMutating"
                    title="Отозвать заявку"
                    @click="withdrawRegistration(reg)"
                  >
                    Отозвать
                  </button>
                </div>
              </div>
            </div>

            <div v-else class="join-prompt">
              <div>
                <strong>Регистрация открыта</strong>
                <p>Подайте заявку со своим Riot ID на странице списка турниров.</p>
              </div>
              <router-link to="/tournaments" class="crimson-btn">
                Перейти к подаче заявки
              </router-link>
            </div>
          </template>
        </section>

        <!-- Вкладки: Участники лобби / Команды -->
        <div class="tabs-bar">
          <div class="tabs-left">
            <button
              type="button"
              class="tab-btn"
              :class="{ active: activeTab === 'lobby' }"
              @click="activeTab = 'lobby'"
            >
              Участники лобби ({{ participants.length }})
            </button>

            <button
              v-if="draftTeams.length > 0"
              type="button"
              class="tab-btn"
              :class="{ active: activeTab === 'teams' }"
              @click="activeTab = 'teams'"
            >
              Сформированные команды ({{ draftTeams.length }})
            </button>
          </div>

          <input
            v-if="activeTab === 'lobby'"
            v-model="searchFilter"
            type="text"
            class="search-box"
            placeholder="Найти игрока по нику или рангу..."
          />
        </div>

        <!-- Вкладка 1: Публичный список участников -->
        <div v-if="activeTab === 'lobby'" class="lobby-table-wrap">
          <div v-if="filteredParticipants.length === 0" class="empty-lobby">
            Пока никто не зарегистрировался на этот турнир.
          </div>

          <table v-else class="lobby-table">
            <thead>
              <tr>
                <th>#</th>
                <th>Игрок</th>
                <th>Ранг</th>
                <th>Роль</th>
                <th>Статистика</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="(p, idx) in filteredParticipants"
                :key="p.id"
                :class="{ 'is-me': authStore.user?.id === p.user.id }"
              >
                <td class="idx-col">{{ idx + 1 }}</td>
                <td class="player-col">
                  <strong>{{ p.user.username }}</strong>
                  <span v-if="authStore.user?.id === p.user.id" class="me-badge">ВЫ</span>
                </td>
                <td>
                  <span class="rank-pill">{{ p.lolRank || 'Unranked' }}</span>
                </td>
                <td>
                  <span v-if="p.isCaptainWilling" class="cap-badge">★ Кандидат в капитаны</span>
                  <span v-else class="muted-text">Игрок</span>
                </td>
                <td class="links-col">
                  <a
                    v-if="p.links.opgg"
                    :href="p.links.opgg"
                    target="_blank"
                    rel="noopener"
                    class="ext-link opgg"
                  >
                    OP.GG
                  </a>
                  <a
                    v-if="p.links.leagueOfGraphs"
                    :href="p.links.leagueOfGraphs"
                    target="_blank"
                    rel="noopener"
                    class="ext-link log"
                  >
                    LoG
                  </a>
                  <a
                    v-if="p.links.dpm"
                    :href="p.links.dpm"
                    target="_blank"
                    rel="noopener"
                    class="ext-link dpm"
                  >
                    DPM
                  </a>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Вкладка 2: Сформированные на драфте пятёрки -->
        <div v-else class="teams-grid">
          <article
            v-for="team in draftTeams"
            :key="team.id"
            class="team-box"
            :class="{ 'my-team-box': hub.myTeam?.teamId === team.id }"
          >
            <div class="team-box-head">
              <div>
                <span class="seed-tag">SEED #{{ team.seedOrder }}</span>
                <h3>{{ team.name }}</h3>
              </div>
              <span v-if="team.rollValue !== null" class="roll-tag">🎲 {{ team.rollValue }}</span>
            </div>

            <ul class="team-roster">
              <li
                class="member-row captain"
                :class="{ 'is-me': authStore.user?.id === team.captain.userId }"
              >
                <span>👑 {{ team.captain.username }}</span>
                <span class="member-rank">{{ team.captain.lolRank.split(' (')[0] }}</span>
              </li>

              <li
                v-for="(m, i) in team.roster"
                :key="i"
                class="member-row"
                :class="{ 'is-me': authStore.user?.id === m.userId }"
              >
                <span>{{ m.username }}</span>
                <span class="member-rank">{{ m.lolRank.split(' (')[0] }}</span>
              </li>
            </ul>
          </article>
        </div>
      </template>
    </main>
  </div>
</template>

<style scoped>
.hub-page {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.88);
  --crimson: #e11d48;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background: radial-gradient(circle at 50% 0%, #161126 0%, var(--bg-obsidian) 55%);
  color: var(--pearl);
  padding: 108px 5% 80px;
}

.hub-container {
  max-width: 1180px;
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
  color: var(--muted);
  text-decoration: none;
  font-size: 13px;
}

.back-link:hover {
  color: var(--champagne);
}

.admin-links {
  display: flex;
  gap: 10px;
}

.admin-chip {
  font-size: 12px;
  font-weight: 600;
  text-decoration: none;
  color: var(--pearl);
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  padding: 7px 12px;
  border-radius: 6px;
}

.admin-chip.accent {
  border-color: rgba(225, 29, 72, 0.5);
  color: #fda4af;
}

.hero-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  padding: 28px;
  margin-bottom: 18px;
}

.hero-badges {
  display: flex;
  gap: 8px;
  margin-bottom: 12px;
}

.pill-format,
.pill-mode {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.1em;
  padding: 4px 10px;
  border-radius: 4px;
}

.pill-format {
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.4);
}

.pill-mode {
  background: rgba(216, 195, 165, 0.12);
  color: var(--champagne);
  border: 1px solid rgba(216, 195, 165, 0.3);
}

.hero-card h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(32px, 4.5vw, 48px);
  font-weight: 400;
  margin: 0 0 20px;
}

.hero-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 14px;
  margin-bottom: 26px;
}

.meta-box {
  background: rgba(7, 6, 11, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 8px;
  padding: 12px 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.meta-box span {
  font-size: 10px;
  letter-spacing: 0.16em;
  color: var(--muted);
}

.meta-box strong {
  font-size: 16px;
}

/* Stage Stepper */
.stage-stepper {
  display: flex;
  align-items: center;
  gap: 12px;
  padding-top: 18px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

.step-item {
  display: flex;
  align-items: center;
  gap: 10px;
  opacity: 0.45;
}

.step-item.active,
.step-item.done {
  opacity: 1;
}

.step-num {
  width: 30px;
  height: 30px;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  border: 1px solid rgba(255, 255, 255, 0.2);
}

.step-item.active .step-num {
  background: var(--crimson);
  border-color: var(--crimson);
  color: #fff;
}

.step-item.done .step-num {
  background: rgba(52, 211, 153, 0.2);
  border-color: #34d399;
  color: #34d399;
}

.step-text {
  display: flex;
  flex-direction: column;
}

.step-text strong {
  font-size: 13px;
}

.step-text span {
  font-size: 11px;
  color: var(--muted);
}

.step-line {
  flex: 1;
  height: 1px;
  background: rgba(255, 255, 255, 0.12);
}

.step-line.filled {
  background: #34d399;
}

/* Personal Banner */
.personal-banner {
  background: var(--bg-surface);
  border: 1px solid rgba(216, 195, 165, 0.3);
  border-radius: 12px;
  padding: 20px 24px;
  margin-bottom: 24px;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
}

.personal-banner.draft {
  background: linear-gradient(135deg, rgba(225, 29, 72, 0.16), rgba(147, 51, 234, 0.14));
  border-color: rgba(225, 29, 72, 0.55);
}

.personal-banner p {
  margin: 6px 0 0;
  font-size: 13px;
  color: rgba(244, 241, 248, 0.82);
}

.live-indicator {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.16em;
  color: #fda4af;
}

.live-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #e11d48;
  box-shadow: 0 0 10px #e11d48;
}

.my-regs-block {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.reg-confirmed-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  font-size: 13px;
}

.check-pill {
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.12em;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(52, 211, 153, 0.16);
  color: #34d399;
  border: 1px solid rgba(52, 211, 153, 0.4);
}

.my-regs-list {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.my-reg-chip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  background: rgba(7, 6, 11, 0.75);
  border: 1px solid rgba(255, 255, 255, 0.12);
  padding: 8px 12px;
  border-radius: 8px;
}

.reg-rank {
  font-size: 13px;
  font-weight: 700;
  color: var(--champagne);
}

.cap-switch-btn {
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--muted);
  padding: 5px 10px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

.cap-switch-btn.active {
  background: rgba(245, 158, 11, 0.16);
  border-color: rgba(245, 158, 11, 0.45);
  color: #fbbf24;
}

.withdraw-btn {
  background: transparent;
  border: 1px solid rgba(239, 68, 68, 0.35);
  color: #fca5a5;
  padding: 5px 10px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

.join-prompt {
  width: 100%;
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 14px;
}

.crimson-btn,
.outline-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  padding: 11px 20px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  cursor: pointer;
}

.crimson-btn {
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  color: #fff;
  border: 0;
}

.outline-btn {
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: var(--champagne);
}

/* Tabs & Lobby */
.tabs-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.tabs-left {
  display: flex;
  gap: 8px;
}

.tab-btn {
  background: rgba(14, 12, 22, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--muted);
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

.search-box {
  background: rgba(10, 9, 18, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 13px;
  min-width: 240px;
}

.lobby-table-wrap {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  overflow-x: auto;
}

.lobby-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}

.lobby-table th,
.lobby-table td {
  padding: 12px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 13px;
}

.lobby-table th {
  font-size: 10px;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--muted);
  background: rgba(7, 6, 11, 0.55);
}

.lobby-table tr.is-me {
  background: rgba(216, 195, 165, 0.08);
}

.me-badge {
  margin-left: 8px;
  font-size: 10px;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.2);
  color: var(--champagne);
}

.rank-pill {
  font-weight: 600;
  color: var(--champagne);
}

.cap-badge {
  color: #fbbf24;
  font-weight: 600;
  font-size: 12px;
}

.muted-text {
  color: var(--muted);
}

.links-col {
  display: flex;
  gap: 6px;
}

.ext-link {
  padding: 3px 8px;
  border-radius: 4px;
  text-decoration: none;
  font-size: 10px;
  font-weight: 700;
  color: #fff;
}

.ext-link.opgg {
  background: rgba(83, 131, 232, 0.75);
}

.ext-link.log {
  background: rgba(225, 29, 72, 0.75);
}

.ext-link.dpm {
  background: rgba(147, 51, 234, 0.75);
}

/* Teams Grid */
.teams-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
  gap: 16px;
}

.team-box {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 16px;
}

.team-box.my-team-box {
  border-color: #fbbf24;
  box-shadow: 0 0 24px rgba(245, 158, 11, 0.2);
}

.team-box-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12px;
}

.seed-tag {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: var(--champagne);
}

.team-box-head h3 {
  margin: 2px 0 0;
  font-size: 16px;
}

.roll-tag {
  font-size: 11px;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
}

.team-roster {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.member-row {
  display: flex;
  justify-content: space-between;
  padding: 7px 10px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.03);
  font-size: 12px;
}

.member-row.captain {
  background: rgba(245, 158, 11, 0.1);
  border-left: 3px solid #f59e0b;
}

.member-row.is-me {
  outline: 1px solid var(--champagne);
}

.member-rank {
  color: var(--muted);
}

.state-card,
.empty-lobby {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 36px 20px;
  text-align: center;
  color: var(--muted);
}

@media (max-width: 768px) {
  .stage-stepper {
    flex-direction: column;
    align-items: flex-start;
  }
  .step-line {
    display: none;
  }
}
</style>
