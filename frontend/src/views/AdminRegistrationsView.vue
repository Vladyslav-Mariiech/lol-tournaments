<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from 'vue-i18n'
import AppHeader from '@/components/AppHeader.vue'
import { resolveApiError } from '@/utils/apiError'

interface User {
  id: number
  username: string
  avatar: string | null
  discordId: string
}

interface Registration {
  id: number
  user: User
  lolRank: string | null
  isCaptainWilling: boolean
  links: {
    opgg: string | null
    leagueOfGraphs: string | null
    dpm: string | null
  }
  registeredAt: string
}

interface TournamentInfo {
  id: number
  name: string
  maxTeams: number
}

const RANK_OPTIONS = [
  'Unranked',
  'Iron II (50 LP)',
  'Iron I (50 LP)',
  'Bronze II (50 LP)',
  'Bronze I (50 LP)',
  'Silver III (50 LP)',
  'Silver II (50 LP)',
  'Silver I (50 LP)',
  'Gold IV (50 LP)',
  'Gold III (50 LP)',
  'Gold II (50 LP)',
  'Gold I (50 LP)',
  'Platinum IV (50 LP)',
  'Platinum III (50 LP)',
  'Platinum II (50 LP)',
  'Platinum I (50 LP)',
  'Emerald IV (50 LP)',
  'Emerald III (50 LP)',
  'Emerald II (50 LP)',
  'Emerald I (50 LP)',
  'Diamond IV (50 LP)',
  'Diamond III (50 LP)',
  'Diamond II (50 LP)',
  'Diamond I (50 LP)',
  'Master (150 LP)',
  'Grandmaster (500 LP)',
  'Challenger (850 LP)',
]

const TIER_SCORE: Record<string, number> = {
  Iron: 1,
  Bronze: 2,
  Silver: 3,
  Gold: 4,
  Platinum: 5,
  Emerald: 6,
  Diamond: 7,
  Master: 8,
  Grandmaster: 9,
  Challenger: 10,
}

const SCORE_TO_TIER = [
  'Unranked',
  'Iron',
  'Bronze',
  'Silver',
  'Gold',
  'Platinum',
  'Emerald',
  'Diamond',
  'Master',
  'Grandmaster',
  'Challenger',
]

const route = useRoute()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const tournamentId = Number(route.params.id || 1)

const tournament = ref<TournamentInfo | null>(null)
const registrations = ref<Registration[]>([])
const isLoading = ref(true)
const isMutating = ref(false)
const errorMsg = ref('')
const toastMsg = ref('')

// Dev sandbox state
const seedPreset = ref<'mixed' | 'high_elo' | 'random'>('mixed')

// Filter & selection state
const searchQuery = ref('')
const activeFilter = ref<'all' | 'captains' | 'bots' | 'humans'>('all')
const selectedIds = ref<number[]>([])

// Inline nickname editing
const editingNameId = ref<number | null>(null)
const editingNameDraft = ref('')

function isBot(reg: Registration): boolean {
  return reg.user.discordId.startsWith('dev_bot_')
}

function showToast(text: string) {
  toastMsg.value = text
  window.setTimeout(() => {
    if (toastMsg.value === text) {
      toastMsg.value = ''
    }
  }, 3200)
}

const botCount = computed(() => registrations.value.filter(isBot).length)
const captainCount = computed(() => registrations.value.filter((r) => r.isCaptainWilling).length)

const averageRankLabel = computed(() => {
  let sum = 0
  let counted = 0
  for (const reg of registrations.value) {
    const raw = reg.lolRank ?? ''
    const tierWord = raw.split(' ')[0] ?? ''
    const score = TIER_SCORE[tierWord]
    if (score !== undefined) {
      sum += score
      counted++
    }
  }
  if (counted === 0) return '—'
  const avgIdx = Math.max(1, Math.min(10, Math.round(sum / counted)))
  return SCORE_TO_TIER[avgIdx] ?? 'Gold'
})

const filteredRegistrations = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return registrations.value.filter((reg) => {
    if (activeFilter.value === 'captains' && !reg.isCaptainWilling) return false
    if (activeFilter.value === 'bots' && !isBot(reg)) return false
    if (activeFilter.value === 'humans' && isBot(reg)) return false

    if (!q) return true
    return (
      reg.user.username.toLowerCase().includes(q) ||
      reg.user.discordId.toLowerCase().includes(q) ||
      (reg.lolRank ?? '').toLowerCase().includes(q)
    )
  })
})

const allFilteredSelected = computed(() => {
  if (filteredRegistrations.value.length === 0) return false
  return filteredRegistrations.value.every((r) => selectedIds.value.includes(r.id))
})

function toggleSelectAll() {
  if (allFilteredSelected.value) {
    const visibleSet = new Set(filteredRegistrations.value.map((r) => r.id))
    selectedIds.value = selectedIds.value.filter((id) => !visibleSet.has(id))
  } else {
    const merged = new Set([...selectedIds.value, ...filteredRegistrations.value.map((r) => r.id)])
    selectedIds.value = Array.from(merged)
  }
}

function toggleRowSelect(id: number) {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter((item) => item !== id)
  } else {
    selectedIds.value = [...selectedIds.value, id]
  }
}

function rankSelectOptions(currentRank: string | null): string[] {
  if (!currentRank || RANK_OPTIONS.includes(currentRank)) {
    return RANK_OPTIONS
  }
  return [currentRank, ...RANK_OPTIONS]
}

async function fetchRegistrations(silent = false) {
  try {
    if (!silent) isLoading.value = true
    errorMsg.value = ''
    const response = await fetch(`/api/tournaments/${tournamentId}/registrations`, {
      credentials: 'include',
    })
    if (!response.ok) {
      const errData = await response.json().catch(() => null)
      throw new Error(resolveApiError(errData, t, te, t('errors.REGISTRATIONS_LOAD_FAILED')))
    }
    const data = await response.json()
    tournament.value = data.tournament
    registrations.value = data.registrations
    selectedIds.value = selectedIds.value.filter((id) =>
      data.registrations.some((r: Registration) => r.id === id),
    )
  } catch (e: unknown) {
    errorMsg.value = e instanceof Error ? e.message : t('errors.REGISTRATIONS_LOAD_FAILED')
  } finally {
    isLoading.value = false
  }
}

async function seedPlayers(options: { count?: number; fillToMax?: boolean }) {
  try {
    isMutating.value = true
    const res = await fetch(`/api/dev/tournaments/${tournamentId}/seed-players`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        ...options,
        preset: seedPreset.value,
      }),
    })
    const data = await res.json()
    if (!res.ok) {
      showToast(data.error || 'Ошибка генерации ботов')
      return
    }
    showToast(data.message)
    await fetchRegistrations(true)
  } finally {
    isMutating.value = false
  }
}

async function randomizeBotRanks() {
  try {
    isMutating.value = true
    const res = await fetch(`/api/dev/tournaments/${tournamentId}/randomize-ranks`, {
      method: 'POST',
      credentials: 'include',
    })
    const data = await res.json()
    if (res.ok) {
      showToast(data.message)
      await fetchRegistrations(true)
    }
  } finally {
    isMutating.value = false
  }
}

async function clearBots() {
  try {
    isMutating.value = true
    const res = await fetch(`/api/dev/tournaments/${tournamentId}/clear-bots`, {
      method: 'DELETE',
      credentials: 'include',
    })
    const data = await res.json()
    if (res.ok) {
      showToast(data.message)
      await fetchRegistrations(true)
    }
  } finally {
    isMutating.value = false
  }
}

async function patchRegistration(
  reg: Registration,
  patch: { lolRank?: string | null; isCaptainWilling?: boolean; username?: string },
) {
  const res = await fetch(`/api/admin/registrations/${reg.id}`, {
    method: 'PATCH',
    credentials: 'include',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(patch),
  })
  if (res.ok) {
    const updated = await res.json()
    reg.lolRank = updated.lolRank
    reg.isCaptainWilling = updated.isCaptainWilling
    if (updated.username) {
      reg.user.username = updated.username
    }
    showToast(`Обновлено: ${reg.user.username}`)
  }
}

function handleRankChange(reg: Registration, e: Event) {
  const val = (e.target as HTMLSelectElement).value
  patchRegistration(reg, { lolRank: val === 'Unranked' ? null : val })
}

function startEditName(reg: Registration) {
  editingNameId.value = reg.id
  editingNameDraft.value = reg.user.username
}

async function commitEditName(reg: Registration) {
  const trimmed = editingNameDraft.value.trim()
  editingNameId.value = null
  if (!trimmed || trimmed === reg.user.username) return
  await patchRegistration(reg, { username: trimmed })
}

async function removeSingle(reg: Registration) {
  const res = await fetch(`/api/admin/registrations/${reg.id}`, {
    method: 'DELETE',
    credentials: 'include',
  })
  if (res.ok) {
    registrations.value = registrations.value.filter((r) => r.id !== reg.id)
    selectedIds.value = selectedIds.value.filter((id) => id !== reg.id)
    showToast(`Удалён: ${reg.user.username}`)
  }
}

async function runBulkAction(action: 'delete' | 'set_captain' | 'unset_captain') {
  if (selectedIds.value.length === 0) return
  try {
    isMutating.value = true
    const res = await fetch(`/api/admin/tournaments/${tournamentId}/registrations/bulk`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        action,
        ids: selectedIds.value,
      }),
    })
    if (res.ok) {
      if (action === 'delete') {
        selectedIds.value = []
      }
      showToast('Массовое действие выполнено')
      await fetchRegistrations(true)
    }
  } finally {
    isMutating.value = false
  }
}

onMounted(async () => {
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await fetchRegistrations()
})
</script>

<template>
  <div class="admin-page">
    <AppHeader />

    <div class="admin-shell">
      <!-- Уведомление об изменениях -->
      <Transition name="fade">
        <div v-if="toastMsg" class="toast-pill">{{ toastMsg }}</div>
      </Transition>

      <!-- Шапка турнира и сводка пула -->
      <header class="admin-header">
        <div>
          <div style="display: flex; gap: 14px; align-items: center; flex-wrap: wrap; margin-bottom: 8px">
            <router-link to="/admin" class="back-link" style="margin-bottom: 0; color: #fcd34d">
              ← Админ-панель
            </router-link>
            <router-link :to="`/tournaments/${tournamentId}`" class="back-link" style="margin-bottom: 0">
              Страница турнира
            </router-link>
            <router-link
              :to="`/tournaments/${tournamentId}/draft`"
              class="back-link"
              style="margin-bottom: 0; color: #fb7185; font-weight: 600"
            >
              ⚔️ Комната драфта →
            </router-link>
          </div>
          <p class="eyebrow">ROSTER & SEEDING CONTROL</p>
          <h1>{{ tournament?.name || 'Загрузка турнира...' }}</h1>
        </div>

        <div v-if="tournament" class="kpi-strip">
          <div class="kpi-card">
            <span class="kpi-label">СЛОТЫ</span>
            <strong class="kpi-value">
              {{ registrations.length }} / {{ tournament.maxTeams }}
            </strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">КАПИТАНЫ</span>
            <strong class="kpi-value emerald">{{ captainCount }}</strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">СРЕДНИЙ РАНГ</span>
            <strong class="kpi-value champagne">{{ averageRankLabel }}</strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">ТЕСТ-БОТЫ</span>
            <strong class="kpi-value crimson">{{ botCount }}</strong>
          </div>
        </div>
      </header>

      <!-- Панель генерации и очистки тестовых игроков -->
      <section v-if="authStore.isAdmin" class="dev-sandbox-bar">
        <div class="sandbox-title">
          <span class="sandbox-badge">DEV SANDBOX</span>
          <span>Генератор тестового пула</span>
        </div>

        <div class="sandbox-controls">
          <select v-model="seedPreset" class="editorial-select" :disabled="isMutating">
            <option value="mixed">Пресет: Смешанный (Silver – Diamond)</option>
            <option value="high_elo">Пресет: Высокий эло (Emerald – Challenger)</option>
            <option value="random">Пресет: Полный разброс (Iron – Master)</option>
          </select>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 1 })"
          >
            +1 игрок
          </button>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 5 })"
          >
            +5 игроков
          </button>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 10 })"
          >
            +10 игроков
          </button>

          <button
            type="button"
            class="tool-btn accent"
            :disabled="isMutating"
            @click="seedPlayers({ fillToMax: true })"
          >
            Заполнить до {{ tournament?.maxTeams ?? 16 }}
          </button>

          <span class="toolbar-sep"></span>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating || botCount === 0"
            @click="randomizeBotRanks"
          >
            🎲 Перемешать ранги
          </button>

          <button
            type="button"
            class="tool-btn danger"
            :disabled="isMutating || botCount === 0"
            @click="clearBots"
          >
            Очистить ботов ({{ botCount }})
          </button>
        </div>
      </section>

      <!-- Панель фильтрации и массовых действий -->
      <div class="filter-toolbar">
        <div class="filter-tabs">
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'all' }"
            @click="activeFilter = 'all'"
          >
            Все ({{ registrations.length }})
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'captains' }"
            @click="activeFilter = 'captains'"
          >
            Капитаны ({{ captainCount }})
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'bots' }"
            @click="activeFilter = 'bots'"
          >
            Боты ({{ botCount }})
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'humans' }"
            @click="activeFilter = 'humans'"
          >
            Игроки ({{ registrations.length - botCount }})
          </button>
        </div>

        <input
          v-model="searchQuery"
          type="text"
          class="search-input"
          placeholder="Поиск по нику, рангу или ID..."
        />
      </div>

      <!-- Контекстная панель выбранных строк -->
      <div v-if="selectedIds.length > 0" class="bulk-bar">
        <span>
          Выбрано участников: <strong>{{ selectedIds.length }}</strong>
        </span>
        <div class="bulk-actions">
          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="runBulkAction('set_captain')"
          >
            ★ Назначить капитанами
          </button>
          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="runBulkAction('unset_captain')"
          >
            Снять капитанство
          </button>
          <button
            type="button"
            class="tool-btn danger"
            :disabled="isMutating"
            @click="runBulkAction('delete')"
          >
            Удалить выбранных ({{ selectedIds.length }})
          </button>
        </div>
      </div>

      <div v-if="isLoading" class="state-box">Загрузка списка участников...</div>
      <div v-else-if="errorMsg" class="state-box error">{{ errorMsg }}</div>
      <div v-else-if="filteredRegistrations.length === 0" class="state-box">
        Нет участников по текущему фильтру. Добавьте игроков через панель выше.
      </div>

      <!-- Таблица участников с inline-редактированием -->
      <div v-else class="table-wrapper">
        <table class="registrations-table">
          <thead>
            <tr>
              <th class="col-check">
                <input type="checkbox" :checked="allFilteredSelected" @change="toggleSelectAll" />
              </th>
              <th>Игрок (клик по нику — править)</th>
              <th>Ранг LoL</th>
              <th>Статус капитана</th>
              <th>Профили</th>
              <th class="col-actions">Действия</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="reg in filteredRegistrations"
              :key="reg.id"
              :class="{ 'row-selected': selectedIds.includes(reg.id) }"
            >
              <td class="col-check">
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(reg.id)"
                  @change="toggleRowSelect(reg.id)"
                />
              </td>

              <td class="user-cell">
                <div v-if="isBot(reg)" class="bot-avatar">BOT</div>
                <img
                  v-else
                  :src="reg.user.avatar || 'https://cdn.discordapp.com/embed/avatars/0.png'"
                  alt="Avatar"
                  class="avatar"
                />

                <div class="user-info">
                  <div class="name-row">
                    <input
                      v-if="editingNameId === reg.id"
                      v-model="editingNameDraft"
                      type="text"
                      class="inline-name-input"
                      @blur="commitEditName(reg)"
                      @keyup.enter="commitEditName(reg)"
                      @keyup.esc="editingNameId = null"
                    />
                    <button
                      v-else
                      type="button"
                      class="username-btn"
                      title="Нажмите, чтобы изменить ник"
                      @click="startEditName(reg)"
                    >
                      {{ reg.user.username }}
                    </button>

                    <span v-if="isBot(reg)" class="bot-tag">TEST</span>
                  </div>
                  <span class="discord-id">{{ reg.user.discordId }}</span>
                </div>
              </td>

              <td>
                <select
                  class="rank-select"
                  :value="reg.lolRank || 'Unranked'"
                  @change="handleRankChange(reg, $event)"
                >
                  <option v-for="opt in rankSelectOptions(reg.lolRank)" :key="opt" :value="opt">
                    {{ opt }}
                  </option>
                </select>
              </td>

              <td>
                <button
                  type="button"
                  :class="['captain-toggle', reg.isCaptainWilling ? 'is-willing' : 'not-willing']"
                  @click="patchRegistration(reg, { isCaptainWilling: !reg.isCaptainWilling })"
                >
                  {{ reg.isCaptainWilling ? '★ Капитан' : 'Игрок' }}
                </button>
              </td>

              <td class="links-cell">
                <a
                  v-if="reg.links.opgg"
                  :href="reg.links.opgg"
                  target="_blank"
                  rel="noopener"
                  class="link-btn opgg"
                >
                  OP.GG
                </a>
                <a
                  v-if="reg.links.leagueOfGraphs"
                  :href="reg.links.leagueOfGraphs"
                  target="_blank"
                  rel="noopener"
                  class="link-btn log"
                >
                  LoG
                </a>
                <a
                  v-if="reg.links.dpm"
                  :href="reg.links.dpm"
                  target="_blank"
                  rel="noopener"
                  class="link-btn dpm"
                >
                  DPM
                </a>
              </td>

              <td class="col-actions">
                <button
                  type="button"
                  class="delete-row-btn"
                  title="Удалить заявку"
                  @click="removeSingle(reg)"
                >
                  ✕
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>

<style scoped>
.admin-page {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.88);
  --crimson: #e11d48;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding: 108px 5% 80px;
}

.admin-shell {
  max-width: 1260px;
  margin: 0 auto;
  position: relative;
}

.toast-pill {
  position: fixed;
  right: 24px;
  bottom: 24px;
  z-index: 90;
  background: rgba(16, 14, 26, 0.96);
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: var(--champagne);
  padding: 11px 18px;
  border-radius: 8px;
  font-size: 13px;
  box-shadow: 0 14px 34px rgba(0, 0, 0, 0.7);
}

.admin-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 20px;
  margin-bottom: 24px;
  padding-bottom: 20px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.back-link {
  display: inline-block;
  color: var(--muted);
  text-decoration: none;
  font-size: 12px;
  margin-bottom: 10px;
  transition: color 0.2s;
}

.back-link:hover {
  color: var(--champagne);
}

.eyebrow {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.24em;
  color: var(--champagne);
  margin: 0 0 6px;
}

.admin-header h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(30px, 4vw, 44px);
  font-weight: 400;
  margin: 0;
  color: var(--pearl);
}

.kpi-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.kpi-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 10px;
  padding: 12px 18px;
  min-width: 118px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.kpi-label {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.18em;
  color: var(--muted);
}

.kpi-value {
  font-size: 20px;
  font-weight: 600;
  color: var(--pearl);
}

.kpi-value.emerald {
  color: #34d399;
}

.kpi-value.champagne {
  color: var(--champagne);
}

.kpi-value.crimson {
  color: #fb7185;
}

/* Dev Sandbox Bar */
.dev-sandbox-bar {
  background: linear-gradient(135deg, rgba(225, 29, 72, 0.08), rgba(147, 51, 234, 0.08));
  border: 1px solid rgba(225, 29, 72, 0.28);
  border-radius: 12px;
  padding: 14px 18px;
  margin-bottom: 20px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
}

.sandbox-title {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  font-weight: 600;
}

.sandbox-badge {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.16em;
  padding: 3px 7px;
  border-radius: 4px;
  background: rgba(225, 29, 72, 0.22);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.45);
}

.sandbox-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.editorial-select,
.search-input {
  background: rgba(10, 9, 18, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 12px;
  outline: none;
}

.editorial-select:focus,
.search-input:focus {
  border-color: var(--champagne);
}

.tool-btn {
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 8px 12px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.18s;
}

.tool-btn:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.1);
  border-color: var(--champagne);
}

.tool-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.tool-btn.accent {
  background: rgba(225, 29, 72, 0.22);
  border-color: rgba(225, 29, 72, 0.55);
  color: #fff;
}

.tool-btn.accent:hover:not(:disabled) {
  background: rgba(225, 29, 72, 0.35);
}

.tool-btn.danger {
  border-color: rgba(248, 113, 113, 0.4);
  color: #fca5a5;
}

.tool-btn.danger:hover:not(:disabled) {
  background: rgba(239, 68, 68, 0.2);
}

.toolbar-sep {
  width: 1px;
  height: 20px;
  background: rgba(255, 255, 255, 0.12);
  margin: 0 4px;
}

/* Filter & Bulk bars */
.filter-toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.filter-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.filter-chip {
  background: rgba(14, 12, 22, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--muted);
  padding: 7px 13px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.filter-chip:hover {
  color: var(--pearl);
}

.filter-chip.active {
  background: rgba(216, 195, 165, 0.15);
  border-color: rgba(216, 195, 165, 0.45);
  color: var(--champagne);
}

.search-input {
  min-width: 240px;
}

.bulk-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 16px;
  margin-bottom: 14px;
  border-radius: 8px;
  background: rgba(216, 195, 165, 0.1);
  border: 1px solid rgba(216, 195, 165, 0.35);
  font-size: 13px;
}

.bulk-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.state-box {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 40px 20px;
  text-align: center;
  color: var(--muted);
}

.state-box.error {
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.35);
}

/* Table */
.table-wrapper {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  overflow-x: auto;
}

.registrations-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}

.registrations-table th,
.registrations-table td {
  padding: 12px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.registrations-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--muted);
  background: rgba(7, 6, 11, 0.55);
}

.registrations-table tbody tr:hover {
  background: rgba(255, 255, 255, 0.025);
}

.registrations-table tbody tr.row-selected {
  background: rgba(225, 29, 72, 0.08);
}

.col-check {
  width: 36px;
  text-align: center;
}

.col-actions {
  width: 72px;
  text-align: right;
}

.user-cell {
  display: flex;
  align-items: center;
  gap: 12px;
}

.avatar,
.bot-avatar {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  flex-shrink: 0;
}

.bot-avatar {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.08em;
  background: rgba(147, 51, 234, 0.22);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.45);
}

.user-info {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.name-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.username-btn {
  background: transparent;
  border: 0;
  padding: 0;
  color: var(--pearl);
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  text-align: left;
}

.username-btn:hover {
  color: var(--champagne);
  text-decoration: underline;
}

.inline-name-input {
  background: rgba(7, 6, 11, 0.95);
  border: 1px solid var(--champagne);
  color: var(--pearl);
  font-size: 13px;
  padding: 3px 8px;
  border-radius: 4px;
  outline: none;
}

.bot-tag {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.12em;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.35);
}

.discord-id {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11px;
  color: var(--muted);
}

.rank-select {
  background: rgba(7, 6, 11, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 6px 10px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

.rank-select:hover {
  border-color: var(--champagne);
}

.captain-toggle {
  padding: 6px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.captain-toggle.is-willing {
  background: rgba(52, 211, 153, 0.16);
  color: #34d399;
  border: 1px solid rgba(52, 211, 153, 0.45);
}

.captain-toggle.not-willing {
  background: rgba(255, 255, 255, 0.04);
  color: var(--muted);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.captain-toggle:hover {
  border-color: var(--champagne);
}

.links-cell {
  display: flex;
  gap: 6px;
}

.link-btn {
  padding: 4px 8px;
  border-radius: 4px;
  text-decoration: none;
  font-weight: 700;
  font-size: 10px;
  letter-spacing: 0.06em;
  color: #fff;
}

.link-btn.opgg {
  background: rgba(83, 131, 232, 0.75);
}

.link-btn.log {
  background: rgba(225, 29, 72, 0.75);
}

.link-btn.dpm {
  background: rgba(147, 51, 234, 0.75);
}

.delete-row-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--muted);
  width: 28px;
  height: 28px;
  border-radius: 6px;
  cursor: pointer;
  transition: all 0.15s;
}

.delete-row-btn:hover {
  background: rgba(239, 68, 68, 0.2);
  border-color: rgba(239, 68, 68, 0.5);
  color: #fca5a5;
}

.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.2s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
