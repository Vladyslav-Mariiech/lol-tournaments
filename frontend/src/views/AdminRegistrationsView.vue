<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useI18n } from 'vue-i18n'
import TournamentHubHero from '@/components/tournament-hub/TournamentHubHero.vue'
import { resolveApiError } from '@/utils/apiError'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import {
  LOL_RANK_OPTIONS,
  LOL_TIER_SCORE,
  LOL_SCORE_TO_TIER,
  LOL_ROLES,
  LOL_ROLE_ICONS,
  type LolRole,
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

interface AccountConflict {
  accountId: number
  userId: number
  username: string
  discordId: string
  riotId: string
  region: string | null
  isPrimary: boolean
  otherRegistrationId?: number | null
}

interface Registration {
  id: number
  user: User
  riotId?: string | null
  region?: string | null
  lolRank: string | null
  secondaryAccounts?: SecondaryAccount[] | null
  accountConflicts?: AccountConflict[]
  isCaptainWilling: boolean
  checkinStatus?: 'pending' | 'confirmed' | 'standby'
  checkedInAt?: string | null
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
  status?: string
  bannerUrl?: string | null
  maxTeams: number
  draftMode?: 'budget' | 'free'
  teamBudget?: number
  rankCosts?: Record<string, number>
  checkinStats?: {
    total: number
    confirmed: number
    pending: number
    standby: number
  }
}

const heroHub = computed(() => ({
  id: tournamentId,
  name: tournament.value?.name || t('adminRegistrations.loadingTournament'),
  format: tournament.value?.format || '5v5',
  status: tournament.value?.status || 'registration',
  maxTeams: tournament.value?.maxTeams || 4,
  registeredTeams: registrations.value.length,
  draftMode: tournament.value?.draftMode || 'budget',
  teamBudget: tournament.value?.teamBudget ?? 30,
  bannerUrl: tournament.value?.bannerUrl ?? null,
}))

interface AuditFlag {
  code: 'accountConflict' | 'higherSmurf' | 'highWinrate' | 'noRoles' | 'unranked'
  severity: 'danger' | 'warn' | 'muted'
  label: string
  description: string
}

type SortField = 'default' | 'rank' | 'cost' | 'captain'
type SortDir = 'desc' | 'asc'
type FilterTab = 'all' | 'attention' | 'captains' | 'humans' | 'bots'

const DEFAULT_DISCORD_AVATAR = 'https://cdn.discordapp.com/embed/avatars/0.png'

const route = useRoute()
const router = useRouter()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const notifications = useNotificationsStore()
const workspaceStore = useTournamentWorkspaceStore()
const tournamentId = Number(route.params.id || 1)
const wsEntry = computed(() => workspaceStore.ensure(tournamentId))

const tournament = computed<TournamentInfo | null>(() => {
  if (wsEntry.value.tournamentMeta) return wsEntry.value.tournamentMeta
  if (wsEntry.value.hub) {
    return {
      id: wsEntry.value.hub.id,
      name: wsEntry.value.hub.name,
      format: wsEntry.value.hub.format,
      status: wsEntry.value.hub.status,
      bannerUrl: wsEntry.value.hub.bannerUrl,
      maxTeams: wsEntry.value.hub.maxTeams,
      draftMode: wsEntry.value.hub.draftMode,
      teamBudget: wsEntry.value.hub.teamBudget ?? 30,
    }
  }
  return null
})

const registrations = computed<Registration[]>({
  get: () => (wsEntry.value.registrations as Registration[] | null) ?? [],
  set: (next) => {
    workspaceStore.setRegistrations(tournamentId, next as never)
  },
})

const isLoading = computed(() => wsEntry.value.registrations === null)
const isMutating = ref(false)
const isSyncingRiot = ref(false)
const syncingRowId = ref<number | null>(null)
const errorMsg = ref('')
const brokenAvatars = ref<Record<number, boolean>>({})

// Dev sandbox state (single collapsible bar in place)
const sandboxOpen = ref(localStorage.getItem('admin_reg_sandbox_open') !== 'false')
const sandboxMoreOpen = ref(false)
const seedPreset = ref<'mixed' | 'high_elo' | 'random'>('mixed')

// Filter, sort & selection state
const searchQuery = ref('')
const activeFilter = ref<FilterTab>('all')
const roleFilter = ref<LolRole | null>(null)
const showBotsInPool = ref(true)
const sortField = ref<SortField>('default')
const sortDir = ref<SortDir>('desc')
const selectedIds = ref<number[]>([])

// Read-first inline editors
const editingRankRowId = ref<number | null>(null)
const editingCostRowId = ref<number | null>(null)
const costDraft = ref<number>(0)

// Inline Discord name editing (inside drawer)
const editingNameId = ref<number | null>(null)
const editingNameDraft = ref('')

// Slide-over inspection drawer
const inspectedRegId = ref<number | null>(null)

const realtime = useTopicRealtime(
  `/tournaments/${tournamentId}`,
  async () => {
    if (
      editingNameId.value === null &&
      editingRankRowId.value === null &&
      editingCostRowId.value === null &&
      !isMutating.value
    ) {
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

function getAuditFlags(reg: Registration): AuditFlag[] {
  const flags: AuditFlag[] = []
  const mainTier = extractLolTier(reg.lolRank)
  const mainScore = LOL_TIER_SCORE[mainTier] ?? 0

  if ((reg.accountConflicts?.length ?? 0) > 0) {
    flags.push({
      code: 'accountConflict',
      severity: 'danger',
      label: t('adminRegistrations.flags.accountConflict', { count: reg.accountConflicts!.length }),
      description: t('adminRegistrations.flags.accountConflictDesc', {
        users: reg.accountConflicts!.map((c) => `@${c.username}`).join(', '),
      }),
    })
  }

  if (mainTier === 'Unranked') {
    flags.push({
      code: 'unranked',
      severity: 'muted',
      label: t('adminRegistrations.flags.unranked'),
      description: t('adminRegistrations.flags.unrankedDesc'),
    })
  }

  let highestSmurf: { tier: string; score: number; riotId: string } | null = null
  for (const acc of reg.secondaryAccounts ?? []) {
    const sTier = extractLolTier(acc.lolRank)
    const sScore = LOL_TIER_SCORE[sTier] ?? 0
    if (sScore > mainScore && (!highestSmurf || sScore > highestSmurf.score)) {
      highestSmurf = {
        tier: sTier,
        score: sScore,
        riotId: acc.riotId || 'Linked account',
      }
    }
  }
  if (highestSmurf) {
    flags.push({
      code: 'higherSmurf',
      severity: 'danger',
      label: t('adminRegistrations.flags.higherSmurf', { tier: highestSmurf.tier }),
      description: t('adminRegistrations.flags.higherSmurfDesc', {
        riotId: highestSmurf.riotId,
        tier: highestSmurf.tier,
        mainTier,
      }),
    })
  }

  const solo = reg.stats?.solo
  if (solo && (solo.games ?? 0) >= 20 && (solo.winrate ?? 0) >= 60 && mainScore <= 7) {
    flags.push({
      code: 'highWinrate',
      severity: 'warn',
      label: t('adminRegistrations.flags.highWinrate', { wr: solo.winrate }),
      description: t('adminRegistrations.flags.highWinrateDesc', {
        wr: solo.winrate,
        games: solo.games,
        tier: mainTier,
      }),
    })
  }

  if (!reg.stats?.mainRoles?.length) {
    flags.push({
      code: 'noRoles',
      severity: 'muted',
      label: t('adminRegistrations.flags.noRoles'),
      description: t('adminRegistrations.flags.noRolesDesc'),
    })
  }

  return flags
}

function hasAttentionFlags(reg: Registration): boolean {
  return getAuditFlags(reg).length > 0
}

function showDiscordSubline(reg: Registration): boolean {
  const fullRiot = (reg.riotId ?? '').trim().toLowerCase()
  const riotBase = fullRiot.split('#')[0] ?? ''
  const discordName = reg.user.username.trim().toLowerCase()
  return discordName !== '' && discordName !== fullRiot && discordName !== riotBase
}

function toggleSandboxBar() {
  sandboxOpen.value = !sandboxOpen.value
  localStorage.setItem('admin_reg_sandbox_open', String(sandboxOpen.value))
}

function toggleShowBots() {
  showBotsInPool.value = !showBotsInPool.value
  if (!showBotsInPool.value && activeFilter.value === 'bots') {
    activeFilter.value = 'all'
  }
}

function toggleRoleFilter(role: LolRole) {
  roleFilter.value = roleFilter.value === role ? null : role
}

function closeInlineEditors() {
  editingRankRowId.value = null
  editingCostRowId.value = null
}

function openInlineRank(reg: Registration) {
  editingCostRowId.value = null
  editingRankRowId.value = reg.id
}

function openInlineCost(reg: Registration) {
  editingRankRowId.value = null
  editingCostRowId.value = reg.id
  costDraft.value = Number(reg.cost) || 0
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
    showToast(t('adminRegistrations.toasts.copied', { text }), 'info')
  } catch {
    // ignore clipboard block
  }
}

function showToast(text: string, variant: 'success' | 'error' | 'info' = 'success') {
  notifications.push(text, variant)
}

const isBudgetMode = computed(() => (tournament.value?.draftMode ?? 'budget') === 'budget')
const playersPerTeam = computed(() =>
  (tournament.value?.format ?? '5v5').toLowerCase() === '1v1' ? 1 : 5,
)
const requiredTeams = computed(() => tournament.value?.maxTeams ?? 4)
const maxPlayerSlots = computed(() => requiredTeams.value * playersPerTeam.value)

const visiblePool = computed(() =>
  showBotsInPool.value ? registrations.value : registrations.value.filter((r) => !isBot(r)),
)

const botCount = computed(() => registrations.value.filter(isBot).length)
const humanCount = computed(() => registrations.value.length - botCount.value)
const attentionCount = computed(() => visiblePool.value.filter(hasAttentionFlags).length)
const captainList = computed(() => visiblePool.value.filter((r) => r.isCaptainWilling))
const captainCount = computed(() => captainList.value.length)
const hasEnoughCaptains = computed(() => captainCount.value >= requiredTeams.value)
const isPoolFull = computed(() => registrations.value.length >= maxPlayerSlots.value)

const emptyCaptainSlots = computed(() =>
  Math.max(0, requiredTeams.value - captainList.value.length),
)

const roleDistribution = computed(() => {
  const counts: Record<LolRole, number> = {
    TOP: 0,
    JUNGLE: 0,
    MIDDLE: 0,
    BOTTOM: 0,
    UTILITY: 0,
  }
  for (const reg of visiblePool.value) {
    const primary = normalizeLolRole(reg.stats?.mainRoles?.[0])
    if (primary) {
      counts[primary]++
    }
  }
  return LOL_ROLES.map((role) => ({
    role,
    count: counts[role],
    isDeficit: visiblePool.value.length >= requiredTeams.value && counts[role] < requiredTeams.value,
  }))
})

const totalPoolCost = computed(() =>
  visiblePool.value.reduce((acc, r) => acc + (Number(r.cost) || 0), 0),
)
const totalTeamsBudget = computed(
  () => requiredTeams.value * (tournament.value?.teamBudget ?? 30),
)
const averagePlayerCost = computed(() => {
  if (visiblePool.value.length === 0) return '0'
  return (totalPoolCost.value / visiblePool.value.length).toFixed(1)
})
const isPoolOverBudget = computed(() => totalPoolCost.value > totalTeamsBudget.value)

const averageRankLabel = computed(() => {
  let sum = 0
  let counted = 0
  for (const reg of visiblePool.value) {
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

function defaultTierCost(lolRank: string | null): number {
  const tier = extractLolTier(lolRank)
  const costs = tournament.value?.rankCosts ?? {}
  return costs[tier] ?? 1
}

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
  const list = visiblePool.value.filter((reg) => {
    if (activeFilter.value === 'attention' && !hasAttentionFlags(reg)) return false
    if (activeFilter.value === 'captains' && !reg.isCaptainWilling) return false
    if (activeFilter.value === 'bots' && !isBot(reg)) return false
    if (activeFilter.value === 'humans' && isBot(reg)) return false

    if (roleFilter.value) {
      const roles = (reg.stats?.mainRoles ?? []).map(normalizeLolRole)
      if (!roles.includes(roleFilter.value)) return false
    }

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

const inspectedReg = computed(() =>
  inspectedRegId.value === null
    ? null
    : registrations.value.find((r) => r.id === inspectedRegId.value) ?? null,
)

const inspectedIndex = computed(() => {
  if (!inspectedReg.value) return -1
  return filteredRegistrations.value.findIndex((r) => r.id === inspectedReg.value!.id)
})

function stepInspected(delta: number) {
  if (filteredRegistrations.value.length === 0) return
  const current = inspectedIndex.value
  const nextIdx =
    current === -1
      ? 0
      : (current + delta + filteredRegistrations.value.length) % filteredRegistrations.value.length
  const target = filteredRegistrations.value[nextIdx]
  if (target) {
    inspectedRegId.value = target.id
    editingNameId.value = null
  }
}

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
    if (!silent) errorMsg.value = ''
    await workspaceStore.fetchRegistrations(tournamentId, silent)
    if (wsEntry.value.tournamentMeta && wsEntry.value.tournamentMeta.canManage === false) {
      void router.replace(`/tournaments/${tournamentId}`)
      return
    }
    selectedIds.value = selectedIds.value.filter((id) =>
      registrations.value.some((r: Registration) => r.id === id),
    )
    if (
      inspectedRegId.value !== null &&
      !registrations.value.some((r: Registration) => r.id === inspectedRegId.value)
    ) {
      inspectedRegId.value = null
    }
  } catch (e: unknown) {
    if (!silent) {
      errorMsg.value = e instanceof Error ? e.message : t('errors.REGISTRATIONS_LOAD_FAILED')
    }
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
      showToast(data?.error || t('adminRegistrations.toasts.syncFailed'), 'error')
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
      showToast(data.error || t('adminRegistrations.sandbox.seedError'), 'error')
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
    checkinStatus?: 'pending' | 'confirmed' | 'standby'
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
    if (typeof updated.checkinStatus === 'string') {
      reg.checkinStatus = updated.checkinStatus
    }
    if ('checkedInAt' in updated) {
      reg.checkedInAt = updated.checkedInAt ?? null
    }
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
  editingRankRowId.value = null
  patchRegistration(reg, { lolRank: val === 'Unranked' ? null : val })
}

function commitInlineCost(reg: Registration) {
  const parsed = Math.max(0, Math.min(999, Math.floor(Number(costDraft.value))))
  editingCostRowId.value = null
  if (Number.isNaN(parsed) || parsed === reg.cost) return
  patchRegistration(reg, { customCost: parsed })
}

function stepCost(reg: Registration, delta: number) {
  const current = Number(reg.cost) || 0
  const next = Math.max(0, Math.min(999, current + delta))
  if (next === current) return
  costDraft.value = next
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
    if (inspectedRegId.value === reg.id) {
      inspectedRegId.value = null
    }
    registrations.value = registrations.value.filter((r) => r.id !== reg.id)
    selectedIds.value = selectedIds.value.filter((id) => id !== reg.id)
    void workspaceStore.fetchHub(tournamentId, true)
    showToast(
      t('adminRegistrations.toasts.deleted', {
        name: reg.riotId || reg.user.username,
      }),
    )
  }
}

async function resolveAccountConflict(conflict: AccountConflict, removeOtherRegistration = false) {
  if (isMutating.value) return
  try {
    isMutating.value = true
    const res = await fetch(`/api/admin/tournaments/${tournamentId}/unlink-conflict-account`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        accountId: conflict.accountId,
        removeRegistrationId: removeOtherRegistration ? conflict.otherRegistrationId : null,
      }),
    })
    if (res.ok) {
      showToast(t('adminRegistrations.toasts.conflictUnlinked', { username: conflict.username }))
      await fetchRegistrations(true)
    } else {
      const errData = await res.json().catch(() => null)
      showToast(resolveApiError(errData, t, te, t('errors.ACTION_FAILED')), 'error')
    }
  } finally {
    isMutating.value = false
  }
}

function cycleCheckinStatus(reg: Registration) {
  const current = reg.checkinStatus ?? 'pending'
  const next: 'pending' | 'confirmed' | 'standby' =
    current === 'pending'
      ? 'confirmed'
      : current === 'confirmed'
        ? 'standby'
        : 'pending'
  patchRegistration(reg, { checkinStatus: next })
}

async function runBulkAction(
  action: 'delete' | 'set_captain' | 'unset_captain' | 'reset_cost' | 'confirm_checkin' | 'move_standby',
) {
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

function handleKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape') {
    closeInlineEditors()
    if (inspectedRegId.value !== null) {
      inspectedRegId.value = null
    }
  }
}

onMounted(async () => {
  document.addEventListener('click', closeInlineEditors)
  document.addEventListener('keydown', handleKeydown)
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  realtime.connect()
  wsEntry.value.isRealtimeConnected = true
  await fetchRegistrations(wsEntry.value.registrations !== null)
})

onUnmounted(() => {
  document.removeEventListener('click', closeInlineEditors)
  document.removeEventListener('keydown', handleKeydown)
  realtime.disconnect()
})
</script>

<template>
  <div class="admin-page">

    <div class="admin-shell">

      <!-- Pool Health & Captain Readiness Bar -->
      <section v-if="tournament && !isLoading" class="pool-health-grid">
        <div class="health-card">
          <div class="health-head">
            <span class="health-title">{{ t('adminRegistrations.health.rolesTitle') }}</span>
            <button
              v-if="roleFilter"
              type="button"
              class="clear-link-btn"
              @click="roleFilter = null"
            >
              {{ t('adminRegistrations.health.clearRoleFilter') }} ×
            </button>
            <span v-else class="health-hint">{{ t('adminRegistrations.health.rolesFilterHint') }}</span>
          </div>

          <div class="role-balance-row">
            <button
              v-for="item in roleDistribution"
              :key="item.role"
              type="button"
              class="role-balance-pill"
              :class="{
                active: roleFilter === item.role,
                deficit: item.isDeficit,
              }"
              :title="
                item.isDeficit
                  ? t('adminRegistrations.health.roleDeficit', { needed: requiredTeams })
                  : getRoleLabel(item.role)
              "
              @click="toggleRoleFilter(item.role)"
            >
              <img :src="LOL_ROLE_ICONS[item.role]" :alt="getRoleLabel(item.role)" />
              <span class="rb-name">{{ getRoleLabel(item.role) }}</span>
              <strong class="rb-count">{{ item.count }}</strong>
            </button>
          </div>
        </div>

        <div class="health-card">
          <div class="health-head">
            <span class="health-title">
              {{ t('adminRegistrations.health.captainsTitle') }} ({{ captainCount }}/{{ requiredTeams }})
            </span>
          </div>

          <div class="captains-strip">
            <button
              v-for="cap in captainList"
              :key="cap.id"
              type="button"
              class="captain-chip"
              @click="inspectedRegId = cap.id"
            >
              <span class="cap-star">★</span>
              <span class="cap-name">{{ cap.riotId || cap.user.username }}</span>
              <span class="cap-meta">
                {{ cleanRankLabel(cap.lolRank) }}
                <template v-if="isBudgetMode"> · {{ cap.cost }}</template>
              </span>
            </button>

            <span
              v-for="slotIdx in emptyCaptainSlots"
              :key="'empty-' + slotIdx"
              class="captain-chip empty"
            >
              {{ t('adminRegistrations.health.emptyCaptainSlot') }}
            </span>
          </div>
        </div>
      </section>

      <!-- Collapsible Dev Sandbox -->
      <section v-if="authStore.isAdmin" class="dev-sandbox-bar" :class="{ collapsed: !sandboxOpen }">
        <div class="sandbox-row">
          <div class="sandbox-title" @click="toggleSandboxBar" style="cursor: pointer">
            <span class="sandbox-badge">{{ t('adminRegistrations.sandbox.badge') }}</span>
            <span>{{ t('adminRegistrations.sandbox.title') }}</span>
            <span class="sandbox-counter">({{ botCount }})</span>
          </div>

          <div class="sandbox-quick">
            <template v-if="sandboxOpen">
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
                @click="sandboxMoreOpen = !sandboxMoreOpen"
              >
                {{
                  sandboxMoreOpen
                    ? t('adminRegistrations.sandbox.toggleCollapse')
                    : t('adminRegistrations.sandbox.toggleExpand')
                }}
                {{ sandboxMoreOpen ? '▴' : '▾' }}
              </button>
            </template>

            <button
              type="button"
              class="tool-btn compact ghost"
              @click="toggleSandboxBar"
            >
              {{
                sandboxOpen
                  ? t('adminRegistrations.sandbox.collapseBar') + ' ▴'
                  : t('adminRegistrations.sandbox.expandBar') + ' ▾'
              }}
            </button>
          </div>
        </div>

        <div v-if="sandboxOpen && sandboxMoreOpen" class="sandbox-expanded">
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

      <!-- Filter Toolbar -->
      <div class="filter-toolbar">
        <div class="filter-tabs">
          <button
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'all' }"
            @click="activeFilter = 'all'"
          >
            {{ t('adminRegistrations.filters.all', { count: visiblePool.length }) }}
          </button>

          <button
            type="button"
            class="filter-chip attention-chip"
            :class="{ active: activeFilter === 'attention', 'has-items': attentionCount > 0 }"
            @click="activeFilter = 'attention'"
          >
            {{ t('adminRegistrations.filters.attention', { count: attentionCount }) }}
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
            :class="{ active: activeFilter === 'humans' }"
            @click="activeFilter = 'humans'"
          >
            {{ t('adminRegistrations.filters.humans', { count: humanCount }) }}
          </button>

          <button
            v-if="botCount > 0 && showBotsInPool"
            type="button"
            class="filter-chip"
            :class="{ active: activeFilter === 'bots' }"
            @click="activeFilter = 'bots'"
          >
            {{ t('adminRegistrations.filters.bots', { count: botCount }) }}
          </button>
        </div>

        <div class="toolbar-right">
          <button
            v-if="botCount > 0"
            type="button"
            class="bot-switch-pill"
            :class="{ on: showBotsInPool }"
            @click="toggleShowBots"
          >
            <span class="switch-track"><span class="switch-thumb"></span></span>
            <span>{{ t('adminRegistrations.filters.showBotsToggle') }}</span>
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

      <!-- Bulk Action Bar -->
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
            class="tool-btn compact checkin-ok"
            :disabled="isMutating"
            @click="runBulkAction('confirm_checkin')"
          >
            {{ t('adminRegistrations.actions.confirmCheckin') }}
          </button>
          <button
            type="button"
            class="tool-btn compact checkin-standby"
            :disabled="isMutating"
            @click="runBulkAction('move_standby')"
          >
            {{ t('adminRegistrations.actions.moveStandby') }}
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

      <!-- Calm Read-First Table -->
      <div v-else class="table-wrapper">
        <table class="registrations-table">
          <thead>
            <tr>
              <th class="col-check">
                <input type="checkbox" :checked="allFilteredSelected" @change="toggleSelectAll" />
              </th>
              <th>{{ t('adminRegistrations.table.playerHeader') }}</th>
              <th>{{ t('adminRegistrations.table.flagsHeader') }}</th>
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
              <th class="col-actions">{{ t('adminRegistrations.table.actionsHeader') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="reg in filteredRegistrations"
              :key="reg.id"
              class="roster-row"
              :class="{
                'row-selected': selectedIds.includes(reg.id),
                'row-inspected': inspectedRegId === reg.id,
              }"
              @click="inspectedRegId = reg.id"
            >
              <td class="col-check" @click.stop>
                <input
                  type="checkbox"
                  :checked="selectedIds.includes(reg.id)"
                  @change="toggleRowSelect(reg.id)"
                />
              </td>

              <td class="col-player">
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
                        @click.stop="copyText(reg.riotId || reg.user.username)"
                      >
                        {{ reg.riotId || reg.user.username }}
                      </button>
                      <span v-if="reg.region" class="region-pill">
                        {{ formatRegionBadge(reg.region) }}
                      </span>
                      <span v-if="isBot(reg)" class="bot-tag">BOT</span>
                      <span
                        v-if="(reg.secondaryAccounts?.length ?? 0) > 0"
                        class="twink-pill"
                      >
                        {{
                          t('adminRegistrations.table.twinksBadge', {
                            count: reg.secondaryAccounts!.length,
                          })
                        }}
                      </span>
                    </div>

                    <div v-if="showDiscordSubline(reg)" class="discord-sub-line">
                      @{{ reg.user.username }}
                    </div>
                  </div>
                </div>
              </td>

              <td class="col-flags">
                <div v-if="getAuditFlags(reg).length > 0" class="flags-cluster">
                  <span
                    v-for="flag in getAuditFlags(reg)"
                    :key="flag.code"
                    class="audit-pill"
                    :class="flag.severity"
                    :title="flag.description"
                  >
                    {{ flag.label }}
                  </span>
                </div>
                <span v-else class="clean-check" :title="t('adminRegistrations.flags.allClear')">
                  ✓
                </span>
              </td>

              <td class="col-roles">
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
                  </span>
                </div>
                <span v-else class="muted-dash">—</span>
              </td>

              <td class="col-rank" @click.stop>
                <select
                  v-if="editingRankRowId === reg.id"
                  class="rank-select"
                  :value="cleanRankLabel(reg.lolRank)"
                  @change="handleRankChange(reg, $event)"
                  @blur="editingRankRowId = null"
                >
                  <option v-for="opt in rankSelectOptions(reg.lolRank)" :key="opt" :value="opt">
                    {{ opt }}
                  </option>
                </select>

                <button
                  v-else
                  type="button"
                  class="rank-pill-btn"
                  :title="t('adminRegistrations.table.clickRankHint')"
                  @click="openInlineRank(reg)"
                >
                  <span class="rank-tier-text">{{ cleanRankLabel(reg.lolRank) }}</span>
                  <span
                    v-if="reg.stats?.solo && (reg.stats.solo.games ?? 0) > 0"
                    class="rank-wr-text"
                    :class="{ 'good-wr': (reg.stats.solo.winrate ?? 0) >= 53 }"
                  >
                    {{ reg.stats.solo.winrate }}%
                  </span>
                  <span class="edit-caret">▾</span>
                </button>
              </td>

              <td v-if="isBudgetMode" class="col-cost" @click.stop>
                <div v-if="editingCostRowId === reg.id" class="cost-inline-editor">
                  <button
                    type="button"
                    class="step-btn"
                    :disabled="(Number(reg.cost) || 0) <= 0"
                    @click="stepCost(reg, -1)"
                  >
                    −
                  </button>
                  <input
                    v-model.number="costDraft"
                    type="number"
                    min="0"
                    max="999"
                    class="cost-input"
                    @keyup.enter="commitInlineCost(reg)"
                    @blur="commitInlineCost(reg)"
                  />
                  <button type="button" class="step-btn" @click="stepCost(reg, 1)">+</button>
                  <button
                    v-if="reg.customCost !== null"
                    type="button"
                    class="cost-reset-btn"
                    :title="t('adminRegistrations.table.resetCostHint')"
                    @click="
                      editingCostRowId = null;
                      patchRegistration(reg, { customCost: null })
                    "
                  >
                    ↺
                  </button>
                </div>

                <button
                  v-else
                  type="button"
                  class="cost-pill-btn"
                  :class="{ custom: reg.customCost !== null }"
                  :title="t('adminRegistrations.table.clickCostHint')"
                  @click="openInlineCost(reg)"
                >
                  <span>{{ reg.cost ?? 0 }}</span>
                  <span v-if="reg.customCost !== null" class="custom-dot">•</span>
                </button>
              </td>

              <td class="col-status" @click.stop>
                <div class="status-pills-cell">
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
                  <button
                    type="button"
                    :class="['checkin-toggle', `ci-${reg.checkinStatus ?? 'pending'}`]"
                    :title="t('adminRegistrations.table.cycleCheckinHint')"
                    @click="cycleCheckinStatus(reg)"
                  >
                    {{
                      reg.checkinStatus === 'confirmed'
                        ? t('adminRegistrations.table.checkinConfirmed')
                        : reg.checkinStatus === 'standby'
                          ? t('adminRegistrations.table.checkinStandby')
                          : t('adminRegistrations.table.checkinPending')
                    }}
                  </button>
                </div>
              </td>

              <td class="col-actions" @click.stop>
                <div class="row-actions-group">
                  <a
                    v-if="reg.links.opgg"
                    :href="reg.links.opgg"
                    target="_blank"
                    rel="noopener"
                    class="hover-action-pill"
                  >
                    OP.GG
                  </a>

                  <button
                    v-if="!isBot(reg)"
                    type="button"
                    class="hover-action-btn"
                    :disabled="isSyncingRiot"
                    :title="t('adminRegistrations.table.syncOneHint')"
                    @click="syncRiotStats([reg.id])"
                  >
                    {{ syncingRowId === reg.id ? '…' : '↻' }}
                  </button>

                  <button
                    type="button"
                    class="inspect-btn"
                    :title="t('adminRegistrations.table.inspectHint')"
                    @click="inspectedRegId = reg.id"
                  >
                    ›
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Slide-Over Player Inspection Drawer -->
    <Transition name="drawer-fade">
      <div v-if="inspectedReg" class="drawer-backdrop" @click="inspectedRegId = null">
        <aside class="inspection-drawer" @click.stop>
          <div class="drawer-top-bar">
            <span class="drawer-eyebrow">{{ t('adminRegistrations.drawer.eyebrow') }}</span>
            <div class="drawer-nav-btns">
              <button
                type="button"
                class="drawer-icon-btn"
                :title="t('adminRegistrations.drawer.prevPlayer')"
                @click="stepInspected(-1)"
              >
                ↑
              </button>
              <button
                type="button"
                class="drawer-icon-btn"
                :title="t('adminRegistrations.drawer.nextPlayer')"
                @click="stepInspected(1)"
              >
                ↓
              </button>
              <button
                type="button"
                class="drawer-icon-btn close"
                @click="inspectedRegId = null"
              >
                ✕
              </button>
            </div>
          </div>

          <!-- Player Identity Header -->
          <div class="drawer-profile-card">
            <div v-if="isBot(inspectedReg)" class="bot-avatar large">BOT</div>
            <img
              v-else
              :src="getAvatarSrc(inspectedReg)"
              :alt="inspectedReg.user.username"
              class="avatar large"
              @error="handleAvatarError(inspectedReg.id)"
            />

            <div class="drawer-identity">
              <div class="drawer-riot-row">
                <button
                  type="button"
                  class="drawer-riot-btn"
                  :title="t('adminRegistrations.table.copyRiotIdHint')"
                  @click="copyText(inspectedReg.riotId || inspectedReg.user.username)"
                >
                  {{ inspectedReg.riotId || inspectedReg.user.username }}
                </button>
                <span v-if="inspectedReg.region" class="region-pill">
                  {{ formatRegionBadge(inspectedReg.region) }}
                </span>
              </div>

              <div class="drawer-discord-row">
                <input
                  v-if="editingNameId === inspectedReg.id"
                  v-model="editingNameDraft"
                  type="text"
                  class="inline-name-input"
                  @blur="commitEditName(inspectedReg)"
                  @keyup.enter="commitEditName(inspectedReg)"
                  @keyup.esc="editingNameId = null"
                />
                <button
                  v-else
                  type="button"
                  v-if="!isBot(inspectedReg)"
                  class="discord-edit-btn"
                  :title="t('adminRegistrations.table.editDiscordHint')"
                  @click="startEditName(inspectedReg)"
                >
                  @{{ inspectedReg.user.username }}
                </button>
                <button
                  type="button"
                  class="discord-id-copy"
                  @click="copyText(inspectedReg.user.discordId)"
                >
                  ID: {{ inspectedReg.user.discordId }}
                </button>
              </div>
            </div>
          </div>

          <!-- Account Link Conflicts Moderation -->
          <div v-if="(inspectedReg.accountConflicts?.length ?? 0) > 0" class="drawer-section">
            <h3 class="drawer-section-title" style="color: #fda4af">
              {{ t('adminRegistrations.drawer.conflictsSection') }}
            </h3>
            <p class="drawer-muted-note" style="margin-bottom: 8px">
              {{ t('adminRegistrations.drawer.conflictsHint') }}
            </p>
            <div class="drawer-flags-list">
              <div
                v-for="conflict in inspectedReg.accountConflicts"
                :key="conflict.accountId"
                class="drawer-flag-item danger"
              >
                <div style="display: flex; justify-content: space-between; gap: 8px; align-items: center">
                  <strong>@{{ conflict.username }}</strong>
                  <span style="font-size: 11px; opacity: 0.8">ID: {{ conflict.discordId }}</span>
                </div>
                <p style="margin: 4px 0 8px">
                  {{ conflict.riotId }} · {{ conflict.isPrimary ? 'Primary' : 'Alt' }}
                </p>
                <div style="display: flex; flex-wrap: wrap; gap: 6px">
                  <button
                    type="button"
                    class="tool-btn compact danger"
                    :disabled="isMutating"
                    @click="resolveAccountConflict(conflict, false)"
                  >
                    {{ t('adminRegistrations.drawer.unlinkConflictBtn') }}
                  </button>
                  <button
                    v-if="conflict.otherRegistrationId"
                    type="button"
                    class="tool-btn compact danger"
                    :disabled="isMutating"
                    @click="resolveAccountConflict(conflict, true)"
                  >
                    {{ t('adminRegistrations.drawer.unlinkAndRemoveBtn') }}
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- Automated Audit Section -->
          <div class="drawer-section">
            <h3 class="drawer-section-title">
              {{ t('adminRegistrations.drawer.flagsSection') }}
            </h3>
            <div v-if="getAuditFlags(inspectedReg).length > 0" class="drawer-flags-list">
              <div
                v-for="flag in getAuditFlags(inspectedReg)"
                :key="flag.code"
                class="drawer-flag-item"
                :class="flag.severity"
              >
                <strong>{{ flag.label }}</strong>
                <p>{{ flag.description }}</p>
              </div>
            </div>
            <div v-else class="drawer-ok-box">
              ✓ {{ t('adminRegistrations.flags.allClear') }}
            </div>
          </div>

          <!-- Moderation Controls -->
          <div class="drawer-section">
            <h3 class="drawer-section-title">
              {{ t('adminRegistrations.drawer.controlsSection') }}
            </h3>

            <div class="drawer-control-row">
              <span>{{ t('adminRegistrations.drawer.rankLabel') }}</span>
              <select
                class="rank-select"
                :value="cleanRankLabel(inspectedReg.lolRank)"
                @change="handleRankChange(inspectedReg, $event)"
              >
                <option
                  v-for="opt in rankSelectOptions(inspectedReg.lolRank)"
                  :key="opt"
                  :value="opt"
                >
                  {{ opt }}
                </option>
              </select>
            </div>

            <div v-if="isBudgetMode" class="drawer-control-row">
              <span>{{ t('adminRegistrations.drawer.costLabel') }}</span>
              <div class="cost-inline-editor">
                <button
                  type="button"
                  class="step-btn"
                  :disabled="(Number(inspectedReg.cost) || 0) <= 0"
                  @click="stepCost(inspectedReg, -1)"
                >
                  −
                </button>
                <input
                  type="number"
                  min="0"
                  max="999"
                  class="cost-input"
                  :class="{ custom: inspectedReg.customCost !== null }"
                  :value="inspectedReg.cost ?? 0"
                  @change="
                    costDraft = Number(($event.target as HTMLInputElement).value);
                    commitInlineCost(inspectedReg)
                  "
                />
                <button type="button" class="step-btn" @click="stepCost(inspectedReg, 1)">+</button>
                <button
                  v-if="inspectedReg.customCost !== null"
                  type="button"
                  class="tool-btn compact ghost"
                  @click="patchRegistration(inspectedReg, { customCost: null })"
                >
                  {{
                    t('adminRegistrations.drawer.resetCostBtn', {
                      cost: defaultTierCost(inspectedReg.lolRank),
                    })
                  }}
                </button>
              </div>
            </div>

            <div class="drawer-control-row">
              <span>{{ t('adminRegistrations.drawer.captainLabel') }}</span>
              <button
                type="button"
                :class="[
                  'captain-toggle',
                  inspectedReg.isCaptainWilling ? 'is-willing' : 'not-willing',
                ]"
                @click="
                  patchRegistration(inspectedReg, {
                    isCaptainWilling: !inspectedReg.isCaptainWilling,
                  })
                "
              >
                {{
                  inspectedReg.isCaptainWilling
                    ? t('adminRegistrations.drawer.removeCaptain')
                    : t('adminRegistrations.drawer.makeCaptain')
                }}
              </button>
            </div>
            <div class="drawer-control-row" style="margin-top: 8px; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.08)">
              <span></span>
              <button
                type="button"
                class="tool-btn compact danger"
                :disabled="isMutating"
                @click="removeSingle(inspectedReg)"
              >
                {{ t('adminRegistrations.drawer.deleteRegBtn') }}
              </button>
            </div>
          </div>

          <!-- Stats & Roles -->
          <div class="drawer-section">
            <h3 class="drawer-section-title">
              {{ t('adminRegistrations.drawer.statsSection') }}
            </h3>
            <div v-if="inspectedReg.stats?.solo && (inspectedReg.stats.solo.games ?? 0) > 0" class="drawer-stats-card">
              <div class="stat-main-line">
                <strong>
                  {{ inspectedReg.stats.solo.tier || cleanRankLabel(inspectedReg.lolRank) }}
                  {{ inspectedReg.stats.solo.division || '' }}
                </strong>
                <span v-if="typeof inspectedReg.stats.solo.lp === 'number'">
                  · {{ inspectedReg.stats.solo.lp }} LP
                </span>
              </div>
              <div class="stat-sub-line">
                <span>
                  {{
                    t('adminRegistrations.drawer.soloRecord', {
                      wins: inspectedReg.stats.solo.wins ?? 0,
                      losses: inspectedReg.stats.solo.losses ?? 0,
                      games: inspectedReg.stats.solo.games ?? 0,
                    })
                  }}
                </span>
                <strong :class="{ 'good-wr': (inspectedReg.stats.solo.winrate ?? 0) >= 53 }">
                  {{ inspectedReg.stats.solo.winrate }}% WR
                </strong>
              </div>
            </div>
            <p v-else class="drawer-muted-note">{{ t('adminRegistrations.drawer.noStats') }}</p>

            <div v-if="inspectedReg.stats?.mainRoles?.length" class="drawer-roles-list">
              <div
                v-for="role in inspectedReg.stats.mainRoles"
                :key="role"
                class="drawer-role-item"
              >
                <img
                  v-if="getRoleIcon(role)"
                  :src="getRoleIcon(role)!"
                  :alt="getRoleLabel(role)"
                  class="role-icon"
                />
                <span class="dr-name">{{ getRoleLabel(role) }}</span>
                <span
                  v-if="typeof inspectedReg.stats?.rolePercentages?.[role] === 'number'"
                  class="dr-pct"
                >
                  {{ inspectedReg.stats.rolePercentages[role] }}%
                </span>
              </div>
            </div>
          </div>

          <!-- Linked Smurfs -->
          <div v-if="(inspectedReg.secondaryAccounts?.length ?? 0) > 0" class="drawer-section">
            <h3 class="drawer-section-title">
              {{
                t('adminRegistrations.drawer.smurfsSection', {
                  count: inspectedReg.secondaryAccounts!.length,
                })
              }}
            </h3>
            <div class="drawer-smurfs-list">
              <button
                v-for="(acc, idx) in inspectedReg.secondaryAccounts"
                :key="idx"
                type="button"
                class="drawer-smurf-row"
                :title="t('adminRegistrations.table.copyRiotIdHint')"
                @click="copyText(acc.riotId)"
              >
                <span class="smurf-riot">{{ acc.riotId || '—' }}</span>
                <span v-if="acc.region" class="region-pill">
                  {{ formatRegionBadge(acc.region) }}
                </span>
                <span class="smurf-rank">{{ cleanRankLabel(acc.lolRank) }}</span>
              </button>
            </div>
          </div>

          <!-- Trackers & Footer Actions -->
          <div class="drawer-section">
            <h3 class="drawer-section-title">
              {{ t('adminRegistrations.drawer.trackersSection') }}
            </h3>
            <div class="drawer-trackers">
              <a
                v-if="inspectedReg.links.opgg"
                :href="inspectedReg.links.opgg"
                target="_blank"
                rel="noopener"
                class="tracker-pill"
              >
                OP.GG ↗
              </a>
              <a
                v-if="inspectedReg.links.leagueOfGraphs"
                :href="inspectedReg.links.leagueOfGraphs"
                target="_blank"
                rel="noopener"
                class="tracker-pill"
              >
                LeagueOfGraphs ↗
              </a>
              <a
                v-if="inspectedReg.links.dpm"
                :href="inspectedReg.links.dpm"
                target="_blank"
                rel="noopener"
                class="tracker-pill"
              >
                DPM.LOL ↗
              </a>
            </div>
          </div>

          <div class="drawer-footer">
            <button
              v-if="!isBot(inspectedReg)"
              type="button"
              class="tool-btn sync-btn"
              :disabled="isSyncingRiot"
              @click="syncRiotStats([inspectedReg.id])"
            >
              {{
                syncingRowId === inspectedReg.id
                  ? t('adminRegistrations.drawer.syncingBtn')
                  : t('adminRegistrations.drawer.syncBtn')
              }}
            </button>

            <button
              type="button"
              class="tool-btn danger"
              @click="removeSingle(inspectedReg)"
            >
              {{ t('adminRegistrations.drawer.deleteBtn') }}
            </button>
          </div>
        </aside>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.admin-page {
  --bg-obsidian: var(--bg-deep);
  --bg-surface: rgba(var(--bg-surface-rgb), 0.9);
  --crimson: var(--accent-primary);
  --pearl: var(--text-primary);
  --muted: var(--text-muted);
  --champagne: var(--accent-secondary);

  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  padding: 0 0 72px;
}

.admin-shell {
  width: 100%;
  padding: 24px 5% 0;
  margin: 0;
  position: relative;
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
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.nav-pill.accent {
  color: #fda4af;
  border-color: rgba(var(--accent-primary-rgb), 0.35);
  background: rgba(var(--accent-primary-rgb), 0.08);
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
  min-width: 126px;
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

/* Pool Health & Captains Strip */
.pool-health-grid {
  display: grid;
  grid-template-columns: 1.15fr 1fr;
  gap: 12px;
  margin-bottom: 14px;
}

@media (max-width: 960px) {
  .pool-health-grid {
    grid-template-columns: 1fr;
  }
}

.health-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 10px;
  padding: 11px 14px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.health-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.health-title {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.16em;
  color: var(--muted);
}

.health-hint {
  font-size: 11px;
  color: #6f6a7d;
}

.clear-link-btn {
  background: transparent;
  border: 0;
  padding: 0;
  font-size: 11px;
  color: var(--champagne);
  cursor: pointer;
}

.role-balance-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.role-balance-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--pearl);
  font-size: 12px;
  cursor: pointer;
  transition: all 0.15s;
}

.role-balance-pill img {
  width: 15px;
  height: 15px;
  object-fit: contain;
}

.role-balance-pill .rb-name {
  color: var(--muted);
  font-size: 11px;
}

.role-balance-pill .rb-count {
  font-size: 12px;
  color: var(--pearl);
}

.role-balance-pill.deficit {
  border-color: rgba(251, 191, 36, 0.35);
  background: rgba(251, 191, 36, 0.07);
}

.role-balance-pill.deficit .rb-count {
  color: #fbbf24;
}

.role-balance-pill.active,
.role-balance-pill:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  background: rgba(var(--accent-secondary-rgb), 0.12);
}

.captains-strip {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.captain-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border-radius: 7px;
  background: rgba(52, 211, 153, 0.1);
  border: 1px solid rgba(52, 211, 153, 0.32);
  color: var(--pearl);
  font-size: 12px;
  cursor: pointer;
  transition: all 0.15s;
}

.captain-chip:hover {
  background: rgba(52, 211, 153, 0.18);
  border-color: rgba(52, 211, 153, 0.55);
}

.cap-star {
  color: #34d399;
  font-size: 11px;
}

.cap-name {
  font-weight: 600;
}

.cap-meta {
  font-size: 11px;
  color: #a7f3d0;
}

.captain-chip.empty {
  background: rgba(255, 255, 255, 0.02);
  border: 1px dashed rgba(255, 255, 255, 0.14);
  color: #6f6a7d;
  font-size: 11px;
  cursor: default;
}

/* Dev Sandbox */
.dev-sandbox-bar.collapsed {
  padding: 7px 14px;
  background: rgba(var(--bg-surface-rgb), 0.7);
  border-color: rgba(255, 255, 255, 0.09);
}

.bot-switch-pill {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 11px;
  border-radius: 999px;
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--muted);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s;
}

.bot-switch-pill.on {
  color: #e9d5ff;
  border-color: rgba(168, 85, 247, 0.45);
  background: rgba(147, 51, 234, 0.14);
}

.switch-track {
  width: 26px;
  height: 14px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.15);
  position: relative;
  transition: background 0.16s;
}

.bot-switch-pill.on .switch-track {
  background: #a855f7;
}

.switch-thumb {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #fff;
  position: absolute;
  top: 2px;
  left: 2px;
  transition: transform 0.16s;
}

.bot-switch-pill.on .switch-thumb {
  transform: translateX(12px);
}

.dev-sandbox-bar {
  background: linear-gradient(135deg, rgba(var(--accent-primary-rgb), 0.07), rgba(147, 51, 234, 0.07));
  border: 1px solid rgba(var(--accent-primary-rgb), 0.25);
  border-radius: 10px;
  padding: 9px 14px;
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
  background: rgba(var(--accent-primary-rgb), 0.22);
  color: #fda4af;
  border: 1px solid rgba(var(--accent-primary-rgb), 0.45);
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

.tool-btn.ghost.active-outline {
  color: #d8b4fe;
  border-color: rgba(168, 85, 247, 0.5);
  background: rgba(147, 51, 234, 0.14);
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
  background: rgba(var(--accent-primary-rgb), 0.22);
  border-color: rgba(var(--accent-primary-rgb), 0.55);
  color: #fff;
}

.tool-btn.accent:hover:not(:disabled) {
  background: rgba(var(--accent-primary-rgb), 0.35);
}

.tool-btn.danger {
  border-color: rgba(248, 113, 113, 0.4);
  color: #fca5a5;
}

.tool-btn.danger:hover:not(:disabled) {
  background: rgba(239, 68, 68, 0.2);
}

/* Filter Toolbar */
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
  background: rgba(var(--bg-surface-rgb), 0.8);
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

.filter-chip.attention-chip.has-items {
  border-color: rgba(251, 191, 36, 0.35);
  color: #fde68a;
}

.filter-chip.active {
  background: rgba(var(--accent-secondary-rgb), 0.15);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--champagne);
}

.search-input {
  min-width: 245px;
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
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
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

/* Calm Read-First Table */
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
  padding: 10px 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  vertical-align: middle;
}

.registrations-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--muted);
  background: rgba(var(--bg-deep-rgb), 0.65);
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

.roster-row {
  cursor: pointer;
  transition: background 0.14s;
}

.roster-row:hover {
  background: rgba(255, 255, 255, 0.03);
}

.roster-row.row-selected {
  background: rgba(var(--accent-primary-rgb), 0.08);
}

.roster-row.row-inspected {
  background: rgba(var(--accent-secondary-rgb), 0.08);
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
  width: 30px;
  height: 30px;
  border-radius: 50%;
  object-fit: cover;
  flex-shrink: 0;
}

.avatar.large,
.bot-avatar.large {
  width: 44px;
  height: 44px;
}

.bot-avatar {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.06em;
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.4);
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
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.24);
}

.bot-tag {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.08em;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.18);
  color: #d8b4fe;
}

.twink-pill {
  font-size: 10px;
  font-weight: 600;
  padding: 1px 6px;
  border-radius: 4px;
  color: #93c5fd;
  background: rgba(59, 130, 246, 0.14);
}

.discord-sub-line {
  font-size: 11px;
  color: var(--muted);
}

/* Audit Flags */
.flags-cluster {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.audit-pill {
  font-size: 10px;
  font-weight: 600;
  padding: 2px 7px;
  border-radius: 5px;
  white-space: nowrap;
}

.audit-pill.danger {
  background: rgba(var(--accent-primary-rgb), 0.18);
  color: #fda4af;
  border: 1px solid rgba(var(--accent-primary-rgb), 0.4);
}

.audit-pill.warn {
  background: rgba(245, 158, 11, 0.16);
  color: #fcd34d;
  border: 1px solid rgba(245, 158, 11, 0.38);
}

.audit-pill.muted {
  background: rgba(255, 255, 255, 0.05);
  color: var(--muted);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.clean-check {
  color: rgba(52, 211, 153, 0.65);
  font-size: 12px;
}

/* Roles */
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
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.25);
}

.role-slot.secondary {
  opacity: 0.55;
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.08);
  filter: grayscale(0.35);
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

/* Click-to-edit Rank Pill */
.rank-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid transparent;
  color: var(--pearl);
  padding: 4px 8px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
  white-space: nowrap;
  transition: all 0.15s;
}

.rank-pill-btn:hover {
  background: rgba(255, 255, 255, 0.07);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.rank-tier-text {
  font-weight: 600;
}

.rank-wr-text {
  font-size: 11px;
  color: var(--muted);
}

.rank-wr-text.good-wr {
  color: #6ee7b7;
}

.edit-caret {
  font-size: 10px;
  color: var(--muted);
  opacity: 0;
  transition: opacity 0.15s;
}

.roster-row:hover .edit-caret {
  opacity: 1;
}

.rank-select {
  background: rgba(var(--bg-deep-rgb), 0.95);
  border: 1px solid var(--champagne);
  color: var(--pearl);
  padding: 4px 8px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

/* Click-to-edit Cost Pill */
.cost-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  min-width: 38px;
  justify-content: center;
  padding: 4px 9px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid transparent;
  color: var(--pearl);
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s;
}

.cost-pill-btn:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
  background: rgba(255, 255, 255, 0.08);
}

.cost-pill-btn.custom {
  color: var(--champagne);
  background: rgba(var(--accent-secondary-rgb), 0.12);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.custom-dot {
  color: var(--champagne);
  font-size: 14px;
  line-height: 1;
}

.cost-inline-editor {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.step-btn {
  width: 24px;
  height: 26px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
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
  width: 44px;
  height: 26px;
  background: rgba(var(--bg-deep-rgb), 0.95);
  border: 1px solid var(--champagne);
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

.cost-reset-btn {
  background: transparent;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--champagne);
  width: 24px;
  height: 26px;
  border-radius: 5px;
  font-size: 12px;
  cursor: pointer;
}

/* Captain Toggle */
.captain-toggle {
  padding: 4px 10px;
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
  background: rgba(255, 255, 255, 0.03);
  color: var(--muted);
  border: 1px solid rgba(255, 255, 255, 0.09);
}

.captain-toggle:hover {
  border-color: var(--champagne);
}

/* Row Actions */
.row-actions-group {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.hover-action-pill,
.hover-action-btn {
  opacity: 0;
  transition: opacity 0.15s, border-color 0.15s, color 0.15s;
}

.roster-row:hover .hover-action-pill,
.roster-row:hover .hover-action-btn {
  opacity: 1;
}

.hover-action-pill {
  padding: 3px 7px;
  border-radius: 5px;
  text-decoration: none;
  font-weight: 700;
  font-size: 10px;
  color: #c4bed0;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
}

.hover-action-pill:hover {
  color: var(--champagne);
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
}

.hover-action-btn {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #bae6fd;
  width: 24px;
  height: 24px;
  border-radius: 5px;
  font-size: 12px;
  cursor: pointer;
}

.inspect-btn {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--muted);
  width: 26px;
  height: 26px;
  border-radius: 6px;
  font-size: 15px;
  line-height: 1;
  cursor: pointer;
  transition: all 0.15s;
}

.roster-row:hover .inspect-btn {
  color: var(--champagne);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

/* Slide-Over Inspection Drawer */
.drawer-backdrop {
  position: fixed;
  inset: 0;
  z-index: 100;
  background: rgba(4, 3, 8, 0.68);
  backdrop-filter: blur(4px);
  display: flex;
  justify-content: flex-end;
}

.inspection-drawer {
  width: min(440px, 100vw);
  height: 100%;
  background: #0d0b16;
  border-left: 1px solid rgba(var(--accent-secondary-rgb), 0.22);
  padding: 22px 22px 28px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 18px;
  box-shadow: -20px 0 50px rgba(0, 0, 0, 0.85);
}

.drawer-top-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.drawer-eyebrow {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.2em;
  color: var(--champagne);
}

.drawer-nav-btns {
  display: flex;
  gap: 6px;
}

.drawer-icon-btn {
  width: 28px;
  height: 28px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--pearl);
  cursor: pointer;
  font-size: 13px;
}

.drawer-icon-btn:hover {
  border-color: var(--champagne);
  color: var(--champagne);
}

.drawer-profile-card {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 14px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.drawer-identity {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.drawer-riot-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.drawer-riot-btn {
  background: transparent;
  border: 0;
  padding: 0;
  font-size: 17px;
  font-weight: 700;
  color: var(--pearl);
  cursor: pointer;
  text-align: left;
}

.drawer-riot-btn:hover {
  color: var(--champagne);
}

.drawer-discord-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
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

.discord-id-copy {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--muted);
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  padding: 2px 6px;
  border-radius: 4px;
  cursor: pointer;
}

.discord-id-copy:hover {
  color: var(--pearl);
}

.inline-name-input {
  background: rgba(var(--bg-deep-rgb), 0.95);
  border: 1px solid var(--champagne);
  color: var(--pearl);
  font-size: 12px;
  padding: 2px 7px;
  border-radius: 4px;
  outline: none;
}

.drawer-section {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding-top: 14px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

.drawer-section-title {
  margin: 0;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  color: var(--muted);
}

.drawer-flags-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.drawer-flag-item {
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 12px;
}

.drawer-flag-item p {
  margin: 4px 0 0;
  font-size: 11px;
  opacity: 0.9;
}

.drawer-flag-item.danger {
  background: rgba(var(--accent-primary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.35);
  color: #fda4af;
}

.drawer-flag-item.warn {
  background: rgba(245, 158, 11, 0.13);
  border: 1px solid rgba(245, 158, 11, 0.35);
  color: #fde68a;
}

.drawer-flag-item.muted {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--muted);
}

.drawer-ok-box {
  padding: 10px 12px;
  border-radius: 8px;
  background: rgba(52, 211, 153, 0.09);
  border: 1px solid rgba(52, 211, 153, 0.25);
  color: #6ee7b7;
  font-size: 12px;
}

.drawer-control-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  font-size: 13px;
}

.drawer-stats-card {
  padding: 11px 13px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.stat-main-line {
  font-size: 14px;
  color: var(--champagne);
}

.stat-sub-line {
  display: flex;
  justify-content: space-between;
  font-size: 12px;
  color: var(--muted);
}

.stat-sub-line strong.good-wr {
  color: #6ee7b7;
}

.drawer-muted-note {
  margin: 0;
  font-size: 12px;
  color: var(--muted);
}

.drawer-roles-list {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.drawer-role-item {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 6px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.1);
  font-size: 12px;
}

.dr-pct {
  color: var(--champagne);
  font-weight: 600;
}

.drawer-smurfs-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.drawer-smurf-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--pearl);
  font-size: 12px;
  cursor: pointer;
  text-align: left;
}

.drawer-smurf-row:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
}

.smurf-riot {
  font-weight: 600;
  flex: 1;
}

.smurf-rank {
  color: var(--champagne);
  font-weight: 600;
}

.drawer-trackers {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.tracker-pill {
  padding: 6px 11px;
  border-radius: 6px;
  text-decoration: none;
  font-weight: 700;
  font-size: 11px;
  color: #c4bed0;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  transition: all 0.15s;
}

.tracker-pill:hover {
  color: var(--champagne);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.drawer-footer {
  margin-top: auto;
  padding-top: 16px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: 8px;
}

.fade-enter-active,
.fade-leave-active,
.drawer-fade-enter-active,
.drawer-fade-leave-active {
  transition: opacity 0.2s ease;
}

.fade-enter-from,
.fade-leave-to,
.drawer-fade-enter-from,
.drawer-fade-leave-to {
  opacity: 0;
}

.status-pills-cell {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 5px;
}

.checkin-toggle {
  padding: 2px 8px;
  border-radius: 6px;
  font-size: 10.5px;
  font-weight: 700;
  cursor: pointer;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.04);
  color: var(--text-secondary);
  transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
}

.checkin-toggle.ci-confirmed {
  border-color: rgba(16, 185, 129, 0.4);
  background: rgba(16, 185, 129, 0.14);
  color: #6ee7b7;
}

.checkin-toggle.ci-pending {
  border-color: rgba(245, 158, 11, 0.34);
  background: rgba(245, 158, 11, 0.1);
  color: #fcd34d;
}

.checkin-toggle.ci-standby {
  border-color: rgba(239, 68, 68, 0.36);
  background: rgba(239, 68, 68, 0.12);
  color: #fca5a5;
}

.tool-btn.compact.checkin-ok {
  border-color: rgba(16, 185, 129, 0.38);
  color: #6ee7b7;
}

.tool-btn.compact.checkin-ok:hover:not(:disabled) {
  background: rgba(16, 185, 129, 0.14);
}

.tool-btn.compact.checkin-standby {
  border-color: rgba(245, 158, 11, 0.34);
  color: #fcd34d;
}

.tool-btn.compact.checkin-standby:hover:not(:disabled) {
  background: rgba(245, 158, 11, 0.12);
}

/* mobile-responsive: admin registrations */
@media (max-width: 680px) {
  /* Pool role balance header */
  .health-head {
    flex-wrap: wrap;
    align-items: baseline;
    gap: 4px 10px;
  }

  .health-hint {
    flex: 0 0 100%;
    text-align: left;
  }

  /* Filter toolbar & full-width search */
  .filter-toolbar {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }

  .toolbar-right {
    width: 100%;
    flex-wrap: wrap;
    justify-content: flex-start;
  }

  .search-input {
    width: 100%;
    min-width: 0;
    flex: 1 1 100%;
    box-sizing: border-box;
    font-size: 12.5px;
  }

  /* Registrations table -> compact cards */
  .table-wrapper {
    overflow-x: visible;
  }

  .registrations-table,
  .registrations-table tbody {
    display: block;
    width: 100%;
    min-width: 0;
  }

  .registrations-table thead {
    display: none;
  }

  .registrations-table tbody tr.roster-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
    padding: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  }

  .registrations-table tbody tr.roster-row:last-child {
    border-bottom: 0;
  }

  .registrations-table tbody tr.roster-row td {
    padding: 0;
    border: 0;
    width: auto;
    min-width: 0;
    height: auto;
    text-align: left;
  }

  .registrations-table tbody tr.roster-row td.col-check {
    order: 1;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
  }

  .registrations-table tbody tr.roster-row td.col-player {
    order: 2;
    flex: 1 1 calc(100% - 34px);
    min-width: 0;
  }

  .registrations-table tbody tr.roster-row .player-cell-inner {
    min-width: 0;
    gap: 9px;
  }

  .registrations-table tbody tr.roster-row .user-info {
    min-width: 0;
    flex: 1;
  }

  .registrations-table tbody tr.roster-row .name-row {
    flex-wrap: wrap;
    row-gap: 4px;
  }

  .registrations-table tbody tr.roster-row .riot-id-copy-btn {
    max-width: 100%;
    text-align: left;
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .registrations-table tbody tr.roster-row td.col-flags {
    order: 3;
    flex: 0 0 auto;
    max-width: 100%;
  }

  .registrations-table tbody tr.roster-row td.col-flags:has(.flags-cluster) {
    flex: 0 0 100%;
  }

  .registrations-table tbody tr.roster-row td.col-flags:not(:has(.flags-cluster)) {
    display: none;
  }

  .registrations-table tbody tr.roster-row .flags-cluster {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
  }

  .registrations-table tbody tr.roster-row .audit-pill {
    white-space: normal;
    max-width: 100%;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .registrations-table tbody tr.roster-row td.col-roles {
    order: 4;
    flex: 0 0 auto;
  }

  .registrations-table tbody tr.roster-row td.col-rank {
    order: 5;
    flex: 0 1 auto;
  }

  .registrations-table tbody tr.roster-row td.col-cost {
    order: 6;
    flex: 0 0 auto;
  }

  .registrations-table tbody tr.roster-row td.col-status {
    order: 7;
    flex: 1 1 180px;
  }

  .registrations-table tbody tr.roster-row .status-pills-cell {
    display: flex;
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  .registrations-table tbody tr.roster-row td.col-actions {
    order: 8;
    flex: 0 0 auto;
    margin-left: auto;
  }

  .registrations-table tbody tr.roster-row .row-actions-group {
    display: inline-flex;
    align-items: center;
    gap: 6px;
  }

  /* Touch devices have no hover — keep row actions and rank caret visible */
  .registrations-table tbody tr.roster-row .hover-action-btn,
  .registrations-table tbody tr.roster-row .hover-action-pill,
  .registrations-table tbody tr.roster-row .inspect-btn {
    opacity: 1;
    visibility: visible;
    pointer-events: auto;
  }

  .registrations-table tbody tr.roster-row .edit-caret {
    opacity: 0.7;
    visibility: visible;
  }
}
</style>
