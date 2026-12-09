<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from 'vue-i18n'
import AppHeader from '@/components/AppHeader.vue'
import { resolveApiError } from '@/utils/apiError'
import {
  LOL_RANK_OPTIONS,
  LOL_TIER_SCORE,
  LOL_SCORE_TO_TIER,
  LOL_ROLE_ICONS,
  extractLolTier,
} from '@/constants/lol'

interface User {
  id: number
  username: string
  avatar: string | null
  avatarUrl?: string | null
  discordId: string
}

interface SecondaryAccount {
  riotId?: string | null
  region?: string | null
  lolRank?: string | null
}

interface SoloStats {
  tier?: string
  division?: string
  lp?: number
  wins?: number
  losses?: number
  games?: number
  winrate?: number
}

interface PlayerStats {
  mainRoles?: string[]
  rolePercentages?: Record<string, number>
  solo?: SoloStats | null
}

interface Registration {
  id: number
  user: User
  riotId?: string | null
  region?: string | null
  lolRank: string | null
  secondaryAccounts?: SecondaryAccount[] | null
  isCaptainWilling: boolean
  cost: number
  customCost: number | null
  stats?: PlayerStats | null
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
  draftMode?: 'budget' | 'free'
  teamBudget?: number
  rankCosts?: Record<string, number>
}

type SortField = 'default' | 'rank' | 'cost' | 'captain'
type SortDir = 'desc' | 'asc'

const DEFAULT_DISCORD_AVATAR = 'https://cdn.discordapp.com/embed/avatars/0.png'

const route = useRoute()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const tournamentId = Number(route.params.id || 1)

const tournament = ref<TournamentInfo | null>(null)
const registrations = ref<Registration[]>([])
const isLoading = ref(true)
const isMutating = ref(false)
const isSyncingRiot = ref(false)
const errorMsg = ref('')
const toastMsg = ref('')
const brokenAvatars = ref<Record<number, boolean>>({})

// Dev sandbox state
const seedPreset = ref<'mixed' | 'high_elo' | 'random'>('mixed')

// Filter, sort & selection state
const searchQuery = ref('')
const activeFilter = ref<'all' | 'captains' | 'bots' | 'humans'>('all')
const sortField = ref<SortField>('default')
const sortDir = ref<SortDir>('desc')
const selectedIds = ref<number[]>([])

// Inline nickname editing
const editingNameId = ref<number | null>(null)
const editingNameDraft = ref('')

function isBot(reg: Registration): boolean {
  return reg.user.discordId.startsWith('dev_bot_')
}

function getAvatarSrc(reg: Registration): string {
  if (brokenAvatars.value[reg.id]) {
    return DEFAULT_DISCORD_AVATAR
  }
  return reg.user.avatarUrl || reg.user.avatar || DEFAULT_DISCORD_AVATAR
}

function handleAvatarError(regId: number) {
  brokenAvatars.value = { ...brokenAvatars.value, [regId]: true }
}

function formatRegionBadge(region: string | null | undefined): string {
  if (!region) return ''
  const upper = region.trim().toUpperCase()
  if (upper === 'EUW1') return 'EUW'
  if (upper === 'EUN1') return 'EUNE'
  if (upper === 'RU1') return 'RU'
  return upper
}

function cleanRankLabel(rawRank: string | null): string {
  return extractLolTier(rawRank)
}

function secondaryAccountsTooltip(reg: Registration): string {
  const list = reg.secondaryAccounts ?? []
  if (!list.length) return ''
  return list
    .map((acc) => {
      const regLabel = acc.region ? ` [${formatRegionBadge(acc.region)}]` : ''
      const rankLabel = acc.lolRank ? ` — ${cleanRankLabel(acc.lolRank)}` : ''
      return `${acc.riotId ?? 'Account'}${regLabel}${rankLabel}`
    })
    .join('\n')
}

function roleTooltip(reg: Registration, role: string): string {
  const pct = reg.stats?.rolePercentages?.[role]
  return typeof pct === 'number' && pct > 0 ? `${role} (${pct}%)` : role
}

function showToast(text: string) {
  toastMsg.value = text
  window.setTimeout(() => {
    if (toastMsg.value === text) {
      toastMsg.value = ''
    }
  }, 3200)
}

const isBudgetMode = computed(() => (tournament.value?.draftMode ?? 'budget') === 'budget')
const botCount = computed(() => registrations.value.filter(isBot).length)
const humanCount = computed(() => registrations.value.length - botCount.value)
const captainCount = computed(() => registrations.value.filter((r) => r.isCaptainWilling).length)
const isPoolFull = computed(() => {
  const cap = tournament.value?.maxTeams ?? 16
  return registrations.value.length >= cap
})

const averageRankLabel = computed(() => {
  let sum = 0
  let counted = 0
  for (const reg of registrations.value) {
    const tier = extractLolTier(reg.lolRank)
    const score = LOL_TIER_SCORE[tier]
    if (score !== undefined) {
      sum += score
      counted++
    }
  }
  if (counted === 0) return '—'
  const avgIdx = Math.max(1, Math.min(10, Math.round(sum / counted)))
  return LOL_SCORE_TO_TIER[avgIdx] ?? 'Gold'
})

function cycleSort(field: Exclude<SortField, 'default'>) {
  if (sortField.value !== field) {
    sortField.value = field
    sortDir.value = 'desc'
    return
  }
  if (sortDir.value === 'desc') {
    sortDir.value = 'asc'
    return
  }
  sortField.value = 'default'
}

function sortIndicator(field: Exclude<SortField, 'default'>): string {
  if (sortField.value !== field) return '↕'
  return sortDir.value === 'desc' ? '↓' : '↑'
}

const filteredRegistrations = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  const list = registrations.value.filter((reg) => {
    if (activeFilter.value === 'captains' && !reg.isCaptainWilling) return false
    if (activeFilter.value === 'bots' && !isBot(reg)) return false
    if (activeFilter.value === 'humans' && isBot(reg)) return false

    if (!q) return true
    return (
      (reg.riotId ?? '').toLowerCase().includes(q) ||
      (reg.region ?? '').toLowerCase().includes(q) ||
      reg.user.username.toLowerCase().includes(q) ||
      reg.user.discordId.toLowerCase().includes(q) ||
      (reg.lolRank ?? '').toLowerCase().includes(q)
    )
  })

  if (sortField.value === 'default') {
    return list
  }

  const mult = sortDir.value === 'desc' ? -1 : 1
  return [...list].sort((a, b) => {
    if (sortField.value === 'rank') {
      const scoreA = LOL_TIER_SCORE[extractLolTier(a.lolRank)] ?? 0
      const scoreB = LOL_TIER_SCORE[extractLolTier(b.lolRank)] ?? 0
      if (scoreA !== scoreB) return (scoreA - scoreB) * mult
      const wrA = a.stats?.solo?.winrate ?? 0
      const wrB = b.stats?.solo?.winrate ?? 0
      return (wrA - wrB) * mult
    }
    if (sortField.value === 'cost') {
      return ((a.cost ?? 0) - (b.cost ?? 0)) * mult
    }
    if (sortField.value === 'captain') {
      return ((a.isCaptainWilling ? 1 : 0) - (b.isCaptainWilling ? 1 : 0)) * mult
    }
    return 0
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
  const tier = extractLolTier(currentRank)
  if (LOL_RANK_OPTIONS.includes(tier)) {
    return [...LOL_RANK_OPTIONS]
  }
  return [tier, ...LOL_RANK_OPTIONS]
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

async function syncRiotStats(ids?: number[]) {
  if (isSyncingRiot.value) return
  try {
    isSyncingRiot.value = true
    const res = await fetch(`/api/admin/tournaments/${tournamentId}/sync-riot`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(ids && ids.length > 0 ? { ids } : {}),
    })
    const data = await res.json().catch(() => null)
    if (!res.ok) {
      showToast(data?.error || t('adminRegistrations.toasts.syncFailed'))
      return
    }
    showToast(
      t('adminRegistrations.toasts.syncDone', {
        synced: data?.synced ?? 0,
        skipped: data?.skipped ?? 0,
      }),
    )
    await fetchRegistrations(true)
  } finally {
    isSyncingRiot.value = false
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
      showToast(data.error || t('adminRegistrations.sandbox.seedError'))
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
  patch: {
    lolRank?: string | null
    isCaptainWilling?: boolean
    username?: string
    customCost?: number | null
  },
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
    reg.customCost = updated.customCost ?? null
    if (typeof updated.cost === 'number') {
      reg.cost = updated.cost
    }
    if (updated.username) {
      reg.user.username = updated.username
    }
    showToast(
      t('adminRegistrations.toasts.updated', {
        name: reg.riotId || reg.user.username,
      }),
    )
  }
}

function handleRankChange(reg: Registration, e: Event) {
  const val = (e.target as HTMLSelectElement).value
  patchRegistration(reg, { lolRank: val === 'Unranked' ? null : val })
}

function handleCostChange(reg: Registration, e: Event) {
  const raw = (e.target as HTMLInputElement).value.trim()
  if (raw === '') {
    if (reg.customCost !== null) {
      patchRegistration(reg, { customCost: null })
    }
    return
  }
  const parsed = Math.max(0, Math.min(999, Math.floor(Number(raw))))
  if (Number.isNaN(parsed) || parsed === reg.cost) {
    return
  }
  patchRegistration(reg, { customCost: parsed })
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
    showToast(
      t('adminRegistrations.toasts.deleted', {
        name: reg.riotId || reg.user.username,
      }),
    )
  }
}

async function runBulkAction(action: 'delete' | 'set_captain' | 'unset_captain' | 'reset_cost') {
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
      showToast(t('adminRegistrations.bulk.done'))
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
      <Transition name="fade">
        <div v-if="toastMsg" class="toast-pill">{{ toastMsg }}</div>
      </Transition>

      <header class="admin-header">
        <div>
          <div class="nav-strip">
            <router-link to="/admin" class="nav-pill">
              {{ t('adminRegistrations.backToAdmin') }}
            </router-link>
            <router-link :to="`/tournaments/${tournamentId}`" class="nav-pill">
              {{ t('adminRegistrations.tournamentPage') }}
            </router-link>
            <router-link :to="`/tournaments/${tournamentId}/draft`" class="nav-pill accent">
              {{ t('adminRegistrations.draftRoom') }}
            </router-link>
          </div>
          <p class="eyebrow">{{ t('adminRegistrations.eyebrow') }}</p>
          <h1>{{ tournament?.name || t('adminRegistrations.loadingTournament') }}</h1>
        </div>

        <div v-if="tournament" class="kpi-strip">
          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.slots') }}</span>
            <strong class="kpi-value">
              {{ registrations.length }} / {{ tournament.maxTeams }}
            </strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.captains') }}</span>
            <strong class="kpi-value emerald">{{ captainCount }}</strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.avgRank') }}</span>
            <strong class="kpi-value champagne">{{ averageRankLabel }}</strong>
          </div>

          <div v-if="isBudgetMode" class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.budget') }}</span>
            <strong class="kpi-value champagne">{{ tournament.teamBudget ?? 30 }}</strong>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.bots') }}</span>
            <strong class="kpi-value crimson">{{ botCount }}</strong>
          </div>
        </div>
      </header>

      <section v-if="authStore.isAdmin" class="dev-sandbox-bar">
        <div class="sandbox-title">
          <span class="sandbox-badge">{{ t('adminRegistrations.sandbox.badge') }}</span>
          <span>{{ t('adminRegistrations.sandbox.title') }}</span>
        </div>

        <div class="sandbox-controls">
          <select v-model="seedPreset" class="editorial-select" :disabled="isMutating">
            <option value="mixed">{{ t('adminRegistrations.sandbox.presetMixed') }}</option>
            <option value="high_elo">{{ t('adminRegistrations.sandbox.presetHighElo') }}</option>
            <option value="random">{{ t('adminRegistrations.sandbox.presetRandom') }}</option>
          </select>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 1 })"
          >
            {{ t('adminRegistrations.sandbox.addOne') }}
          </button>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 5 })"
          >
            {{ t('adminRegistrations.sandbox.addFive') }}
          </button>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="seedPlayers({ count: 10 })"
          >
            {{ t('adminRegistrations.sandbox.addTen') }}
          </button>

          <button
            type="button"
            class="tool-btn accent"
            :disabled="isMutating || isPoolFull"
            @click="seedPlayers({ fillToMax: true })"
          >
            {{
              isPoolFull
                ? t('adminRegistrations.sandbox.poolFull')
                : t('adminRegistrations.sandbox.fillTo', { max: tournament?.maxTeams ?? 16 })
            }}
          </button>

          <span class="toolbar-sep"></span>

          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating || botCount === 0"
            @click="randomizeBotRanks"
          >
            {{ t('adminRegistrations.sandbox.randomizeRanks') }}
          </button>

          <button
            type="button"
            class="tool-btn danger"
            :disabled="isMutating || botCount === 0"
            @click="clearBots"
          >
            {{ t('adminRegistrations.sandbox.clearBots', { count: botCount }) }}
          </button>
        </div>
      </section>

      <div class="filter-toolbar">
        <div class="filter-tabs">
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'all' }"
            @click="activeFilter = 'all'"
          >
            {{ t('adminRegistrations.filters.all', { count: registrations.length }) }}
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'captains' }"
            @click="activeFilter = 'captains'"
          >
            {{ t('adminRegistrations.filters.captains', { count: captainCount }) }}
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'bots' }"
            @click="activeFilter = 'bots'"
          >
            {{ t('adminRegistrations.filters.bots', { count: botCount }) }}
          </button>
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'humans' }"
            @click="activeFilter = 'humans'"
          >
            {{ t('adminRegistrations.filters.humans', { count: humanCount }) }}
          </button>
        </div>

        <div class="toolbar-right">
          <button
            type="button"
            class="tool-btn sync-btn"
            :disabled="isSyncingRiot || humanCount === 0"
            @click="syncRiotStats()"
          >
            {{
              isSyncingRiot
                ? t('adminRegistrations.actions.syncingRiot')
                : t('adminRegistrations.actions.syncRiotAll')
            }}
          </button>

          <input
            v-model="searchQuery"
            type="text"
            class="search-input"
            :placeholder="t('adminRegistrations.filters.searchPlaceholder')"
          />
        </div>
      </div>

      <div v-if="selectedIds.length > 0" class="bulk-bar">
        <span>{{ t('adminRegistrations.bulk.selected', { count: selectedIds.length }) }}</span>
        <div class="bulk-actions">
          <button
            type="button"
            class="tool-btn sync-btn"
            :disabled="isSyncingRiot"
            @click="syncRiotStats(selectedIds)"
          >
            {{ t('adminRegistrations.actions.syncRiotSelected', { count: selectedIds.length }) }}
          </button>
          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="runBulkAction('set_captain')"
          >
            {{ t('adminRegistrations.actions.setCaptain') }}
          </button>
          <button
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="runBulkAction('unset_captain')"
          >
            {{ t('adminRegistrations.actions.unsetCaptain') }}
          </button>
          <button
            v-if="isBudgetMode"
            type="button"
            class="tool-btn"
            :disabled="isMutating"
            @click="runBulkAction('reset_cost')"
          >
            {{ t('adminRegistrations.actions.resetCost') }}
          </button>
          <button
            type="button"
            class="tool-btn danger"
            :disabled="isMutating"
            @click="runBulkAction('delete')"
          >
            {{ t('adminRegistrations.actions.deleteSelected', { count: selectedIds.length }) }}
          </button>
        </div>
      </div>

      <div v-if="isLoading" class="state-box">{{ t('adminRegistrations.states.loading') }}</div>
      <div v-else-if="errorMsg" class="state-box error">{{ errorMsg }}</div>
      <div v-else-if="filteredRegistrations.length === 0" class="state-box">
        {{ t('adminRegistrations.states.empty') }}
      </div>

      <div v-else class="table-wrapper">
        <table class="registrations-table">
          <thead>
            <tr>
              <th class="col-check">
                <input type="checkbox" :checked="allFilteredSelected" @change="toggleSelectAll" />
              </th>
              <th>{{ t('adminRegistrations.table.playerHeader') }}</th>
              <th class="sortable-th" @click="cycleSort('rank')">
                {{ t('adminRegistrations.table.rankHeader') }}
                <span class="sort-arrow">{{ sortIndicator('rank') }}</span>
              </th>
              <th>{{ t('adminRegistrations.table.rolesHeader') }}</th>
              <th v-if="isBudgetMode" class="sortable-th" @click="cycleSort('cost')">
                {{ t('adminRegistrations.table.costHeader') }}
                <span class="sort-arrow">{{ sortIndicator('cost') }}</span>
              </th>
              <th class="sortable-th" @click="cycleSort('captain')">
                {{ t('adminRegistrations.table.captainHeader') }}
                <span class="sort-arrow">{{ sortIndicator('captain') }}</span>
              </th>
              <th>{{ t('adminRegistrations.table.profilesHeader') }}</th>
              <th class="col-actions">{{ t('adminRegistrations.table.actionsHeader') }}</th>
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
                  :src="getAvatarSrc(reg)"
                  :alt="reg.user.username"
                  class="avatar"
                  @error="handleAvatarError(reg.id)"
                />

                <div class="user-info">
                  <div class="name-row">
                    <span class="riot-id-main">{{ reg.riotId || reg.user.username }}</span>
                    <span v-if="reg.region" class="region-pill">
                      {{ formatRegionBadge(reg.region) }}
                    </span>
                    <span v-if="isBot(reg)" class="bot-tag">TEST</span>
                    <span
                      v-if="(reg.secondaryAccounts?.length ?? 0) > 0"
                      class="twink-pill"
                      :title="secondaryAccountsTooltip(reg)"
                    >
                      {{
                        t('adminRegistrations.table.twinksBadge', {
                          count: reg.secondaryAccounts!.length,
                        })
                      }}
                    </span>
                  </div>

                  <div class="discord-sub-line">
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
                      class="discord-edit-btn"
                      :title="t('adminRegistrations.table.editDiscordHint')"
                      @click="startEditName(reg)"
                    >
                      @{{ reg.user.username }}
                    </button>
                    <span class="discord-id">· {{ reg.user.discordId }}</span>
                  </div>
                </div>
              </td>

              <td class="rank-cell">
                <select
                  class="rank-select"
                  :value="cleanRankLabel(reg.lolRank)"
                  @change="handleRankChange(reg, $event)"
                >
                  <option v-for="opt in rankSelectOptions(reg.lolRank)" :key="opt" :value="opt">
                    {{ opt }}
                  </option>
                </select>
                <span v-if="reg.stats?.solo && (reg.stats.solo.games ?? 0) > 0" class="wr-sub">
                  <strong :class="{ 'good-wr': (reg.stats.solo.winrate ?? 0) >= 53 }">
                    {{
                      t('adminRegistrations.table.wrGames', {
                        wr: reg.stats.solo.winrate,
                        games: reg.stats.solo.games,
                      })
                    }}
                  </strong>
                </span>
              </td>

              <td>
                <div v-if="reg.stats?.mainRoles?.length" class="role-pair">
                  <span
                    v-for="(role, idx) in reg.stats.mainRoles.slice(0, 2)"
                    :key="role"
                    class="role-slot"
                    :class="{ secondary: idx > 0 }"
                    :title="roleTooltip(reg, role)"
                  >
                    <img
                      v-if="LOL_ROLE_ICONS[role]"
                      :src="LOL_ROLE_ICONS[role]"
                      :alt="role"
                      class="role-icon"
                      loading="lazy"
                    />
                    <span v-else>{{ role }}</span>
                  </span>
                  <span
                    v-if="reg.stats.mainRoles.length === 1"
                    class="role-slot empty"
                    aria-hidden="true"
                  ></span>
                </div>
                <span v-else class="muted-dash">—</span>
              </td>

              <td v-if="isBudgetMode">
                <div class="cost-cell" :title="reg.customCost !== null ? t('adminRegistrations.table.customCostHint') : ''">
                  <input
                    type="number"
                    min="0"
                    max="999"
                    class="cost-input"
                    :class="{ custom: reg.customCost !== null }"
                    :value="reg.cost"
                    @change="handleCostChange(reg, $event)"
                  />
                  <button
                    v-if="reg.customCost !== null"
                    type="button"
                    class="cost-reset-btn"
                    :title="t('adminRegistrations.table.resetCostHint')"
                    @click="patchRegistration(reg, { customCost: null })"
                  >
                    ↺
                  </button>
                </div>
              </td>

              <td>
                <button
                  type="button"
                  :class="['captain-toggle', reg.isCaptainWilling ? 'is-willing' : 'not-willing']"
                  @click="patchRegistration(reg, { isCaptainWilling: !reg.isCaptainWilling })"
                >
                  {{
                    reg.isCaptainWilling
                      ? t('adminRegistrations.table.captainActive')
                      : t('adminRegistrations.table.playerRegular')
                  }}
                </button>
              </td>

              <td class="links-cell">
                <a
                  v-if="reg.links.opgg"
                  :href="reg.links.opgg"
                  target="_blank"
                  rel="noopener"
                  class="tracker-pill"
                >
                  OP.GG
                </a>
                <a
                  v-if="reg.links.leagueOfGraphs"
                  :href="reg.links.leagueOfGraphs"
                  target="_blank"
                  rel="noopener"
                  class="tracker-pill"
                >
                  LoG
                </a>
                <a
                  v-if="reg.links.dpm"
                  :href="reg.links.dpm"
                  target="_blank"
                  rel="noopener"
                  class="tracker-pill"
                >
                  DPM
                </a>
              </td>

              <td class="col-actions">
                <button
                  type="button"
                  class="delete-row-btn"
                  :title="t('adminRegistrations.table.deleteRowHint')"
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
  max-width: 1320px;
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

.nav-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}

.nav-pill {
  display: inline-flex;
  align-items: center;
  padding: 5px 11px;
  border-radius: 6px;
  text-decoration: none;
  font-size: 12px;
  color: var(--muted);
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  transition: all 0.16s;
}

.nav-pill:hover {
  color: var(--champagne);
  border-color: rgba(216, 195, 165, 0.35);
}

.nav-pill.accent {
  color: #fda4af;
  border-color: rgba(225, 29, 72, 0.35);
  background: rgba(225, 29, 72, 0.08);
  font-weight: 600;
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
  min-width: 112px;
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

.tool-btn.sync-btn {
  border-color: rgba(56, 189, 248, 0.35);
  color: #bae6fd;
  background: rgba(56, 189, 248, 0.08);
}

.tool-btn.sync-btn:hover:not(:disabled) {
  border-color: rgba(56, 189, 248, 0.65);
  background: rgba(56, 189, 248, 0.16);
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

.toolbar-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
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
  min-width: 260px;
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
  vertical-align: middle;
}

.registrations-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: var(--muted);
  background: rgba(7, 6, 11, 0.55);
  user-select: none;
}

.sortable-th {
  cursor: pointer;
  transition: color 0.15s;
}

.sortable-th:hover {
  color: var(--champagne);
}

.sort-arrow {
  margin-left: 4px;
  font-size: 11px;
  opacity: 0.8;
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
  width: 64px;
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
  object-fit: cover;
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
  gap: 3px;
}

.name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.riot-id-main {
  font-size: 14px;
  font-weight: 600;
  color: var(--pearl);
}

.region-pill {
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 4px;
  color: var(--champagne);
  background: rgba(216, 195, 165, 0.12);
  border: 1px solid rgba(216, 195, 165, 0.25);
}

.twink-pill {
  font-size: 10px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 4px;
  color: #93c5fd;
  background: rgba(59, 130, 246, 0.12);
  border: 1px solid rgba(59, 130, 246, 0.28);
  cursor: help;
}

.discord-sub-line {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  color: var(--muted);
}

.discord-edit-btn {
  background: transparent;
  border: 0;
  padding: 0;
  color: var(--muted);
  font-size: 12px;
  cursor: pointer;
}

.discord-edit-btn:hover {
  color: var(--champagne);
  text-decoration: underline;
}

.inline-name-input {
  background: rgba(7, 6, 11, 0.95);
  border: 1px solid var(--champagne);
  color: var(--pearl);
  font-size: 12px;
  padding: 2px 7px;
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
  color: #6f6a7d;
}

.rank-cell {
  display: flex;
  flex-direction: column;
  gap: 4px;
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

.wr-sub {
  font-size: 11px;
  color: var(--muted);
}

.wr-sub strong {
  color: #c4bed0;
}

.wr-sub strong.good-wr {
  color: #6ee7b7;
}

.role-pair {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.role-slot {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(216, 195, 165, 0.11);
  border: 1px solid rgba(216, 195, 165, 0.28);
  overflow: hidden;
}

.role-slot.secondary {
  opacity: 0.56;
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.09);
  filter: grayscale(0.35);
}

.role-slot.empty {
  background: rgba(255, 255, 255, 0.015);
  border: 1px dashed rgba(255, 255, 255, 0.12);
}

.role-icon {
  width: 18px;
  height: 18px;
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
  display: block;
}

.muted-dash {
  color: var(--muted);
}

.cost-cell {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.cost-input {
  width: 52px;
  background: rgba(7, 6, 11, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 5px 6px;
  border-radius: 6px;
  font-size: 13px;
  font-weight: 700;
  text-align: center;
  outline: none;
  appearance: textfield;
  -moz-appearance: textfield;
}

.cost-input::-webkit-outer-spin-button,
.cost-input::-webkit-inner-spin-button {
  -webkit-appearance: none;
  margin: 0;
}

.cost-input:focus,
.cost-input:hover {
  border-color: var(--champagne);
}

.cost-input.custom {
  border-color: rgba(216, 195, 165, 0.55);
  color: var(--champagne);
  background: rgba(216, 195, 165, 0.08);
}

.cost-reset-btn {
  background: transparent;
  border: 1px solid rgba(216, 195, 165, 0.35);
  color: var(--champagne);
  width: 24px;
  height: 24px;
  border-radius: 5px;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all 0.15s;
}

.cost-reset-btn:hover {
  background: rgba(216, 195, 165, 0.16);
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

.tracker-pill {
  padding: 4px 8px;
  border-radius: 5px;
  text-decoration: none;
  font-weight: 700;
  font-size: 10px;
  letter-spacing: 0.05em;
  color: #c4bed0;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  transition: all 0.15s;
}

.tracker-pill:hover {
  color: var(--champagne);
  border-color: rgba(216, 195, 165, 0.4);
  background: rgba(216, 195, 165, 0.08);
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
