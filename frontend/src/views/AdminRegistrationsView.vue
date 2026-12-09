<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from 'vue-i18n'
import AppHeader from '@/components/AppHeader.vue'
import { resolveApiError } from '@/utils/apiError'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import {
  LOL_RANK_OPTIONS,
  LOL_TIER_SCORE,
  LOL_SCORE_TO_TIER,
  LOL_ROLE_ICONS,
  normalizeLolRole,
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
  format?: string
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
const syncingRowId = ref<number | null>(null)
const errorMsg = ref('')
const toastMsg = ref('')
const brokenAvatars = ref<Record<number, boolean>>({})
const openTwinksRegId = ref<number | null>(null)

// Dev sandbox state (collapsed by default for clean roster view)
const showSandbox = ref(localStorage.getItem('admin_reg_show_sandbox') !== 'false')
const sandboxExpanded = ref(false)
const hideBots = ref(false)

function toggleSandboxPanel() {
  showSandbox.value = !showSandbox.value
  localStorage.setItem('admin_reg_show_sandbox', String(showSandbox.value))
}

function toggleHideBots() {
  hideBots.value = !hideBots.value
  if (hideBots.value && activeFilter.value === 'bots') {
    activeFilter.value = 'all'
  }
}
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

const realtime = useTopicRealtime(
  `/tournaments/${tournamentId}`,
  async () => {
    if (editingNameId.value === null && !isMutating.value) {
      await fetchRegistrations(true)
    }
  },
  8000,
)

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
  if (upper === 'NA1') return 'NA'
  if (upper === 'TR1') return 'TR'
  return upper
}

function cleanRankLabel(rawRank: string | null | undefined): string {
  return extractLolTier(rawRank)
}

function getRoleIcon(rawRole: string): string | null {
  const key = normalizeLolRole(rawRole)
  return key ? LOL_ROLE_ICONS[key] : null
}

function getRoleLabel(rawRole: string): string {
  const key = normalizeLolRole(rawRole)
  if (key && te(`tournamentHub.lobby.roles.${key}`)) {
    return t(`tournamentHub.lobby.roles.${key}`)
  }
  return rawRole
}

function roleTooltip(reg: Registration, role: string): string {
  const label = getRoleLabel(role)
  const pct = reg.stats?.rolePercentages?.[role]
  return typeof pct === 'number' && pct > 0 ? `${label} (${pct}%)` : label
}

function toggleTwinksPopover(regId: number) {
  openTwinksRegId.value = openTwinksRegId.value === regId ? null : regId
}

function closePopovers() {
  openTwinksRegId.value = null
}

async function copyText(raw: string | null | undefined) {
  const text = (raw ?? '').trim()
  if (!text) return
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text)
    } else {
      const el = document.createElement('textarea')
      el.value = text
      el.style.position = 'fixed'
      el.style.opacity = '0'
      document.body.appendChild(el)
      el.select()
      document.execCommand('copy')
      document.body.removeChild(el)
    }
    showToast(t('adminRegistrations.toasts.copied', { text }))
  } catch {
    // ignore clipboard restrictions
  }
}

function showToast(text: string) {
  toastMsg.value = text
  window.setTimeout(() => {
    if (toastMsg.value === text) {
      toastMsg.value = ''
    }
  }, 3000)
}

const isBudgetMode = computed(() => (tournament.value?.draftMode ?? 'budget') === 'budget')
const playersPerTeam = computed(() =>
  (tournament.value?.format ?? '5v5').toLowerCase() === '1v1' ? 1 : 5,
)
const requiredTeams = computed(() => tournament.value?.maxTeams ?? 4)
const maxPlayerSlots = computed(() => requiredTeams.value * playersPerTeam.value)
const botCount = computed(() => registrations.value.filter(isBot).length)
const humanCount = computed(() => registrations.value.length - botCount.value)
const captainCount = computed(() => registrations.value.filter((r) => r.isCaptainWilling).length)
const hasEnoughCaptains = computed(() => captainCount.value >= requiredTeams.value)
const isPoolFull = computed(() => registrations.value.length >= maxPlayerSlots.value)

const totalPoolCost = computed(() =>
  registrations.value.reduce((acc, r) => acc + (Number(r.cost) || 0), 0),
)
const totalTeamsBudget = computed(
  () => requiredTeams.value * (tournament.value?.teamBudget ?? 30),
)
const averagePlayerCost = computed(() => {
  if (registrations.value.length === 0) return '0'
  return (totalPoolCost.value / registrations.value.length).toFixed(1)
})
const isPoolOverBudget = computed(() => totalPoolCost.value > totalTeamsBudget.value)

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
    if (hideBots.value && isBot(reg)) return false
    if (activeFilter.value === 'bots' && !isBot(reg)) return false
    if (activeFilter.value === 'humans' && isBot(reg)) return false

    if (!q) return true
    const inSmurfs = (reg.secondaryAccounts ?? []).some(
      (acc) =>
        (acc.riotId ?? '').toLowerCase().includes(q) ||
        (acc.lolRank ?? '').toLowerCase().includes(q),
    )
    return (
      inSmurfs ||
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
      return ((Number(a.cost) || 0) - (Number(b.cost) || 0)) * mult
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
    if (!silent) {
      errorMsg.value = e instanceof Error ? e.message : t('errors.REGISTRATIONS_LOAD_FAILED')
    }
  } finally {
    isLoading.value = false
  }
}

async function syncRiotStats(ids?: number[]) {
  if (isSyncingRiot.value) return
  try {
    isSyncingRiot.value = true
    if (ids && ids.length === 1) {
      syncingRowId.value = ids[0] ?? null
    }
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
    syncingRowId.value = null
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

function stepCost(reg: Registration, delta: number) {
  const current = Number(reg.cost) || 0
  const next = Math.max(0, Math.min(999, current + delta))
  if (next === current) return
  patchRegistration(reg, { customCost: next })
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
  document.addEventListener('click', closePopovers)
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await fetchRegistrations()
  realtime.connect()
})

onUnmounted(() => {
  document.removeEventListener('click', closePopovers)
  realtime.disconnect()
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
        <div class="header-left">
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
          <p class="eyebrow">
            <span
              class="live-dot"
              :class="{ connected: realtime.isConnected.value }"
              title="Live sync"
            ></span>
            {{ t('adminRegistrations.eyebrow') }}
            <span v-if="tournament?.format" class="meta-badge">
              {{ tournament.format.toUpperCase() }}
            </span>
          </p>
          <h1>{{ tournament?.name || t('adminRegistrations.loadingTournament') }}</h1>
        </div>

        <div v-if="tournament" class="kpi-strip">
          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.slots') }}</span>
            <strong class="kpi-value" :class="{ emerald: isPoolFull }">
              {{ registrations.length }} / {{ maxPlayerSlots }}
            </strong>
            <span class="kpi-sub">{{ humanCount }} + {{ botCount }} BOT</span>
          </div>

          <div class="kpi-card">
            <span class="kpi-label">{{ t('adminRegistrations.kpi.captains') }}</span>
            <strong class="kpi-value" :class="hasEnoughCaptains ? 'emerald' : 'amber'">
              {{
                t('adminRegistrations.kpi.captainsRatio', {
                  current: captainCount,
                  needed: requiredTeams,
                })
              }}
            </strong>
            <span class="kpi-sub">{{ averageRankLabel }}</span>
          </div>

          <div
            v-if="isBudgetMode"
            class="kpi-card"
            :title="
              t('adminRegistrations.kpi.poolCostHint', {
                teams: requiredTeams,
                budget: tournament.teamBudget ?? 30,
              })
            "
          >
            <span class="kpi-label">{{ t('adminRegistrations.kpi.poolCost') }}</span>
            <strong class="kpi-value" :class="isPoolOverBudget ? 'crimson' : 'champagne'">
              {{ totalPoolCost }} / {{ totalTeamsBudget }}
            </strong>
            <span class="kpi-sub">
              {{ t('adminRegistrations.kpi.avgCostSub', { avg: averagePlayerCost }) }}
            </span>
          </div>
        </div>
      </header>

      <section v-if="authStore.isAdmin && showSandbox" class="dev-sandbox-bar">
        <div class="sandbox-row">
          <div class="sandbox-title">
            <span class="sandbox-badge">{{ t('adminRegistrations.sandbox.badge') }}</span>
            <span>{{ t('adminRegistrations.sandbox.title') }}</span>
            <span class="sandbox-counter">({{ botCount }})</span>
          </div>

          <div class="sandbox-quick">
            <button
              type="button"
              class="tool-btn compact"
              :disabled="isMutating"
              @click="seedPlayers({ count: 5 })"
            >
              {{ t('adminRegistrations.sandbox.addFive') }}
            </button>

            <button
              type="button"
              class="tool-btn compact accent"
              :disabled="isMutating || isPoolFull"
              @click="seedPlayers({ fillToMax: true })"
            >
              {{
                isPoolFull
                  ? t('adminRegistrations.sandbox.poolFull')
                  : t('adminRegistrations.sandbox.fillTo', { max: maxPlayerSlots })
              }}
            </button>

            <button
              v-if="botCount > 0"
              type="button"
              class="tool-btn compact danger"
              :disabled="isMutating"
              @click="clearBots"
            >
              {{ t('adminRegistrations.sandbox.clearBots', { count: botCount }) }}
            </button>

            <button
              type="button"
              class="tool-btn compact ghost"
              @click="sandboxExpanded = !sandboxExpanded"
            >
              {{
                sandboxExpanded
                  ? t('adminRegistrations.sandbox.toggleCollapse')
                  : t('adminRegistrations.sandbox.toggleExpand')
              }}
              {{ sandboxExpanded ? '▴' : '▾' }}
            </button>

            <button
              type="button"
              class="tool-btn compact ghost"
              @click="toggleSandboxPanel"
            >
              {{ t('adminRegistrations.sandbox.hidePanel') }}
            </button>
          </div>
        </div>

        <div v-if="sandboxExpanded" class="sandbox-expanded">
          <select v-model="seedPreset" class="editorial-select" :disabled="isMutating">
            <option value="mixed">{{ t('adminRegistrations.sandbox.presetMixed') }}</option>
            <option value="high_elo">{{ t('adminRegistrations.sandbox.presetHighElo') }}</option>
            <option value="random">{{ t('adminRegistrations.sandbox.presetRandom') }}</option>
          </select>

          <button
            type="button"
            class="tool-btn compact"
            :disabled="isMutating"
            @click="seedPlayers({ count: 1 })"
          >
            {{ t('adminRegistrations.sandbox.addOne') }}
          </button>

          <button
            type="button"
            class="tool-btn compact"
            :disabled="isMutating"
            @click="seedPlayers({ count: 10 })"
          >
            {{ t('adminRegistrations.sandbox.addTen') }}
          </button>

          <button
            type="button"
            class="tool-btn compact"
            :disabled="isMutating || botCount === 0"
            @click="randomizeBotRanks"
          >
            {{ t('adminRegistrations.sandbox.randomizeRanks') }}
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
            @click="hideBots = false; activeFilter = 'bots'"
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

          <button
            v-if="botCount > 0"
            type="button"
            class="filter-chip bot-hide-chip"
            :class="{ active: hideBots }"
            @click="toggleHideBots"
          >
            {{
              hideBots
                ? t('adminRegistrations.filters.showBots', { count: botCount })
                : t('adminRegistrations.filters.hideBots', { count: botCount })
            }}
          </button>
        </div>

        <div class="toolbar-right">
          <button
            v-if="authStore.isAdmin && !showSandbox"
            type="button"
            class="tool-btn compact ghost"
            @click="toggleSandboxPanel"
          >
            {{ t('adminRegistrations.sandbox.showPanel', { count: botCount }) }}
          </button>
          <button
            type="button"
            class="tool-btn compact sync-btn"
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
            class="tool-btn compact sync-btn"
            :disabled="isSyncingRiot"
            @click="syncRiotStats(selectedIds)"
          >
            {{ t('adminRegistrations.actions.syncRiotSelected', { count: selectedIds.length }) }}
          </button>
          <button
            type="button"
            class="tool-btn compact"
            :disabled="isMutating"
            @click="runBulkAction('set_captain')"
          >
            {{ t('adminRegistrations.actions.setCaptain') }}
          </button>
          <button
            type="button"
            class="tool-btn compact"
            :disabled="isMutating"
            @click="runBulkAction('unset_captain')"
          >
            {{ t('adminRegistrations.actions.unsetCaptain') }}
          </button>
          <button
            v-if="isBudgetMode"
            type="button"
            class="tool-btn compact"
            :disabled="isMutating"
            @click="runBulkAction('reset_cost')"
          >
            {{ t('adminRegistrations.actions.resetCost') }}
          </button>
          <button
            type="button"
            class="tool-btn compact danger"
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
              <th>{{ t('adminRegistrations.table.rolesHeader') }}</th>
              <th class="sortable-th" @click="cycleSort('rank')">
                {{ t('adminRegistrations.table.rankHeader') }}
                <span class="sort-arrow">{{ sortIndicator('rank') }}</span>
              </th>
              <th v-if="isBudgetMode" class="sortable-th" @click="cycleSort('cost')">
                {{ t('adminRegistrations.table.costHeader') }}
                <span class="sort-arrow">{{ sortIndicator('cost') }}</span>
              </th>
              <th class="sortable-th" @click="cycleSort('captain')">
                {{ t('adminRegistrations.table.captainHeader') }}
                <span class="sort-arrow">{{ sortIndicator('captain') }}</span>
              </th>
              <th class="col-actions">{{ t('adminRegistrations.table.profilesHeader') }}</th>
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

              <td>
                <div class="player-cell-inner">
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
                      <button
                        type="button"
                        class="riot-id-copy-btn"
                        :title="t('adminRegistrations.table.copyRiotIdHint')"
                        @click="copyText(reg.riotId || reg.user.username)"
                      >
                        {{ reg.riotId || reg.user.username }}
                      </button>
                      <span v-if="reg.region" class="region-pill">
                        {{ formatRegionBadge(reg.region) }}
                      </span>
                      <span v-if="isBot(reg)" class="bot-tag">TEST</span>

                      <div
                        v-if="(reg.secondaryAccounts?.length ?? 0) > 0"
                        class="twink-wrap"
                        @click.stop
                      >
                        <button
                          type="button"
                          class="twink-pill"
                          @click="toggleTwinksPopover(reg.id)"
                        >
                          {{
                            t('adminRegistrations.table.twinksBadge', {
                              count: reg.secondaryAccounts!.length,
                            })
                          }}
                        </button>

                        <div v-if="openTwinksRegId === reg.id" class="twinks-popover">
                          <div class="twinks-popover-head">
                            {{ t('adminRegistrations.table.smurfsPopoverTitle') }}
                          </div>
                          <button
                            v-for="(acc, idx) in reg.secondaryAccounts"
                            :key="idx"
                            type="button"
                            class="twink-item-row"
                            :title="t('adminRegistrations.table.copyRiotIdHint')"
                            @click="copyText(acc.riotId)"
                          >
                            <span class="twink-name">{{ acc.riotId || '—' }}</span>
                            <span v-if="acc.region" class="region-pill">
                              {{ formatRegionBadge(acc.region) }}
                            </span>
                            <span class="twink-rank">{{ cleanRankLabel(acc.lolRank) }}</span>
                          </button>
                        </div>
                      </div>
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
                </div>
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
                      v-if="getRoleIcon(role)"
                      :src="getRoleIcon(role)!"
                      :alt="getRoleLabel(role)"
                      class="role-icon"
                      loading="lazy"
                    />
                    <span v-else>{{ getRoleLabel(role) }}</span>
                  </span>
                  <span
                    v-if="reg.stats.mainRoles.length === 1"
                    class="role-slot empty"
                    aria-hidden="true"
                  ></span>
                </div>
                <span v-else class="muted-dash">—</span>
              </td>

              <td>
                <div class="rank-inline">
                  <select
                    class="rank-select"
                    :value="cleanRankLabel(reg.lolRank)"
                    @change="handleRankChange(reg, $event)"
                  >
                    <option v-for="opt in rankSelectOptions(reg.lolRank)" :key="opt" :value="opt">
                      {{ opt }}
                    </option>
                  </select>
                  <span
                    v-if="reg.stats?.solo && (reg.stats.solo.games ?? 0) > 0"
                    class="wr-pill"
                    :class="{ 'good-wr': (reg.stats.solo.winrate ?? 0) >= 53 }"
                  >
                    {{
                      t('adminRegistrations.table.wrShort', {
                        wr: reg.stats.solo.winrate,
                        games: reg.stats.solo.games,
                      })
                    }}
                  </span>
                </div>
              </td>

              <td v-if="isBudgetMode">
                <div
                  class="cost-stepper"
                  :title="
                    reg.customCost !== null ? t('adminRegistrations.table.customCostHint') : ''
                  "
                >
                  <button
                    type="button"
                    class="step-btn"
                    :disabled="(Number(reg.cost) || 0) <= 0"
                    @click="stepCost(reg, -1)"
                  >
                    −
                  </button>
                  <input
                    type="number"
                    min="0"
                    max="999"
                    class="cost-input"
                    :class="{ custom: reg.customCost !== null }"
                    :value="reg.cost ?? 0"
                    @change="handleCostChange(reg, $event)"
                  />
                  <button type="button" class="step-btn" @click="stepCost(reg, 1)">+</button>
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

              <td class="col-actions">
                <div class="actions-cluster">
                  <div class="links-group">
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
                  </div>

                  <button
                    v-if="!isBot(reg)"
                    type="button"
                    class="icon-row-btn sync"
                    :disabled="isSyncingRiot"
                    :title="t('adminRegistrations.table.syncOneHint')"
                    @click="syncRiotStats([reg.id])"
                  >
                    {{ syncingRowId === reg.id ? '…' : '↻' }}
                  </button>

                  <button
                    type="button"
                    class="icon-row-btn danger"
                    :title="t('adminRegistrations.table.deleteRowHint')"
                    @click="removeSingle(reg)"
                  >
                    ✕
                  </button>
                </div>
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
  --bg-surface: rgba(14, 12, 22, 0.9);
  --crimson: #e11d48;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding: 96px 4% 72px;
}

.admin-shell {
  max-width: 1360px;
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
  padding: 10px 16px;
  border-radius: 8px;
  font-size: 13px;
  box-shadow: 0 14px 34px rgba(0, 0, 0, 0.75);
}

.admin-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 18px;
  margin-bottom: 16px;
  padding-bottom: 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.nav-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 10px;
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
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.22em;
  color: var(--champagne);
  margin: 0 0 4px;
}

.meta-badge {
  font-size: 9px;
  padding: 1px 6px;
  border-radius: 4px;
  letter-spacing: 0.1em;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
}

.live-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #6b7280;
}

.live-dot.connected {
  background: #34d399;
  box-shadow: 0 0 8px rgba(52, 211, 153, 0.65);
}

.admin-header h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(28px, 3.6vw, 40px);
  font-weight: 400;
  margin: 0;
  color: var(--pearl);
}

.kpi-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.kpi-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 10px;
  padding: 10px 16px;
  min-width: 122px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.kpi-label {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.16em;
  color: var(--muted);
}

.kpi-value {
  font-size: 19px;
  font-weight: 600;
  color: var(--pearl);
}

.kpi-sub {
  font-size: 11px;
  color: var(--muted);
}

.kpi-value.emerald {
  color: #34d399;
}

.kpi-value.amber {
  color: #fbbf24;
}

.kpi-value.champagne {
  color: var(--champagne);
}

.kpi-value.crimson {
  color: #fb7185;
}

.dev-sandbox-bar {
  background: linear-gradient(135deg, rgba(225, 29, 72, 0.07), rgba(147, 51, 234, 0.07));
  border: 1px solid rgba(225, 29, 72, 0.25);
  border-radius: 10px;
  padding: 10px 14px;
  margin-bottom: 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.sandbox-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.sandbox-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  font-weight: 600;
}

.sandbox-counter {
  color: var(--muted);
  font-weight: 500;
}

.sandbox-badge {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.14em;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(225, 29, 72, 0.22);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.45);
}

.sandbox-quick,
.sandbox-expanded {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 7px;
}

.sandbox-expanded {
  padding-top: 8px;
  border-top: 1px dashed rgba(255, 255, 255, 0.08);
}

.editorial-select,
.search-input {
  background: rgba(10, 9, 18, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 7px 11px;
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
  padding: 7px 12px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.tool-btn.compact {
  padding: 6px 10px;
  font-size: 11px;
}

.tool-btn:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.1);
  border-color: var(--champagne);
}

.tool-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.tool-btn.ghost {
  background: transparent;
  color: var(--muted);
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

.filter-toolbar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
}

.filter-tabs,
.toolbar-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.filter-chip {
  background: rgba(14, 12, 22, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--muted);
  padding: 6px 12px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.filter-chip:hover {
  color: var(--pearl);
}

.filter-chip.bot-hide-chip {
  border-color: rgba(147, 51, 234, 0.35);
  color: #d8b4fe;
}

.filter-chip.bot-hide-chip.active {
  background: rgba(147, 51, 234, 0.22);
  border-color: rgba(168, 85, 247, 0.65);
  color: #f3e8ff;
}

.filter-chip.active {
  background: rgba(216, 195, 165, 0.15);
  border-color: rgba(216, 195, 165, 0.45);
  color: var(--champagne);
}

.search-input {
  min-width: 250px;
}

.bulk-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 9px 14px;
  margin-bottom: 12px;
  border-radius: 8px;
  background: rgba(216, 195, 165, 0.1);
  border: 1px solid rgba(216, 195, 165, 0.35);
  font-size: 12px;
}

.bulk-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.state-box {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 36px 20px;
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
  padding: 9px 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  vertical-align: middle;
}

.registrations-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--muted);
  background: rgba(7, 6, 11, 0.65);
  user-select: none;
  white-space: nowrap;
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
  width: 34px;
  text-align: center;
}

.col-actions {
  text-align: right;
  white-space: nowrap;
}

.player-cell-inner {
  display: flex;
  align-items: center;
  gap: 10px;
}

.avatar,
.bot-avatar {
  width: 32px;
  height: 32px;
  border-radius: 50%;
  object-fit: cover;
  flex-shrink: 0;
}

.bot-avatar {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.06em;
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
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.riot-id-copy-btn {
  background: transparent;
  border: 0;
  padding: 0;
  font-size: 13px;
  font-weight: 600;
  color: var(--pearl);
  cursor: pointer;
  text-align: left;
  transition: color 0.15s;
}

.riot-id-copy-btn:hover {
  color: var(--champagne);
}

.region-pill {
  font-size: 9px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 4px;
  color: var(--champagne);
  background: rgba(216, 195, 165, 0.12);
  border: 1px solid rgba(216, 195, 165, 0.25);
}

.twink-wrap {
  position: relative;
  display: inline-flex;
}

.twink-pill {
  font-size: 10px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 4px;
  color: #93c5fd;
  background: rgba(59, 130, 246, 0.14);
  border: 1px solid rgba(59, 130, 246, 0.32);
  cursor: pointer;
  transition: all 0.15s;
}

.twink-pill:hover {
  background: rgba(59, 130, 246, 0.24);
  border-color: rgba(147, 197, 253, 0.55);
}

.twinks-popover {
  position: absolute;
  top: calc(100% + 6px);
  left: 0;
  z-index: 40;
  min-width: 245px;
  background: rgba(13, 11, 22, 0.98);
  border: 1px solid rgba(216, 195, 165, 0.35);
  border-radius: 8px;
  padding: 8px;
  box-shadow: 0 14px 30px rgba(0, 0, 0, 0.85);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.twinks-popover-head {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--muted);
  padding: 2px 6px 4px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.twink-item-row {
  display: flex;
  align-items: center;
  gap: 6px;
  background: transparent;
  border: 0;
  border-radius: 5px;
  padding: 5px 6px;
  color: var(--pearl);
  font-size: 12px;
  cursor: pointer;
  text-align: left;
}

.twink-item-row:hover {
  background: rgba(255, 255, 255, 0.06);
}

.twink-name {
  font-weight: 600;
  flex: 1;
}

.twink-rank {
  font-size: 11px;
  color: var(--champagne);
}

.discord-sub-line {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  color: var(--muted);
}

.discord-edit-btn {
  background: transparent;
  border: 0;
  padding: 0;
  color: var(--muted);
  font-size: 11px;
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
  font-size: 11px;
  padding: 1px 6px;
  border-radius: 4px;
  outline: none;
}

.bot-tag {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.1em;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.35);
}

.discord-id {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  color: #6f6a7d;
}

.role-pair {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.role-slot {
  width: 26px;
  height: 26px;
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
  width: 17px;
  height: 17px;
  object-fit: contain;
  display: block;
}

.muted-dash {
  color: var(--muted);
}

.rank-inline {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}

.rank-select {
  background: rgba(7, 6, 11, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 5px 8px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

.rank-select:hover {
  border-color: var(--champagne);
}

.wr-pill {
  font-size: 11px;
  font-weight: 600;
  color: #b4aec2;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  padding: 3px 7px;
  border-radius: 5px;
}

.wr-pill.good-wr {
  color: #6ee7b7;
  background: rgba(16, 185, 129, 0.1);
  border-color: rgba(16, 185, 129, 0.25);
}

.cost-stepper {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.step-btn {
  width: 24px;
  height: 26px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--pearl);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all 0.14s;
}

.step-btn:hover:not(:disabled) {
  border-color: var(--champagne);
  color: var(--champagne);
}

.step-btn:disabled {
  opacity: 0.35;
  cursor: not-allowed;
}

.cost-input {
  width: 42px;
  height: 26px;
  background: rgba(7, 6, 11, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  padding: 0 4px;
  border-radius: 5px;
  font-size: 12px;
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
  background: rgba(216, 195, 165, 0.1);
}

.cost-reset-btn {
  background: transparent;
  border: 1px solid rgba(216, 195, 165, 0.35);
  color: var(--champagne);
  width: 24px;
  height: 26px;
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
  padding: 5px 11px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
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

.actions-cluster {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.links-group {
  display: inline-flex;
  gap: 4px;
  margin-right: 4px;
}

.tracker-pill {
  padding: 4px 7px;
  border-radius: 5px;
  text-decoration: none;
  font-weight: 700;
  font-size: 10px;
  letter-spacing: 0.04em;
  color: #c4bed0;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.11);
  transition: all 0.15s;
}

.tracker-pill:hover {
  color: var(--champagne);
  border-color: rgba(216, 195, 165, 0.4);
  background: rgba(216, 195, 165, 0.08);
}

.icon-row-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--muted);
  width: 26px;
  height: 26px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all 0.15s;
}

.icon-row-btn.sync:hover:not(:disabled) {
  background: rgba(56, 189, 248, 0.16);
  border-color: rgba(56, 189, 248, 0.5);
  color: #bae6fd;
}

.icon-row-btn.danger:hover {
  background: rgba(239, 68, 68, 0.2);
  border-color: rgba(239, 68, 68, 0.5);
  color: #fca5a5;
}

.icon-row-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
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
