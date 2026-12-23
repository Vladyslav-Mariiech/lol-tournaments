<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import DrafterJoinModal from '@/components/drafter/DrafterJoinModal.vue'
import { loadChampionCatalog } from '@/utils/championCatalog'
import type {
  ChampionCatalogItem,
  ChampionRole,
  DrafterGame,
  DrafterSession,
  DrafterTeamSlot,
} from '@/types/drafter'

const route = useRoute()
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const { t, locale } = useI18n({ useScope: 'global' })

const slug = computed(() => String(route.params.slug || ''))
const storageKey = computed(() => `drafter_seat_token_${slug.value}`)

const session = ref<DrafterSession | null>(null)
const catalog = ref<ChampionCatalogItem[]>([])
const catalogById = ref<Record<string, ChampionCatalogItem>>({})

const activeGameNumber = ref<number>(1)
const selectedRole = ref<'all' | ChampionRole>('all')
const searchQuery = ref('')
const selectedChampionId = ref<string | null>(null)

const isJoinModalOpen = ref(false)
const hasPromptedJoin = ref(false)
const isBusy = ref(false)
const linkCopied = ref(false)
const remainingSeconds = ref<number>(30)
const autoTimeoutStepKey = ref<string>('')
const botActionStepKey = ref<string>('')
const botRetryCount = ref<number>(0)
const botTurnFailed = ref<boolean>(false)
const actionError = ref<string>('')
const accessDenied = ref<{
  tournamentId: number | null
  team1Name?: string
  team2Name?: string
} | null>(null)
let catalogRequestId = 0

const ERROR_MESSAGE_MAP: Record<string, Record<'ru' | 'en', string>> = {
  PREVIOUS_GAME_NOT_COMPLETED: {
    ru: 'Сначала завершите предыдущую игру.',
    en: 'Complete the previous game first.',
  },
  SIDE_SELECTION_REQUIRED: {
    ru: 'Сначала первая команда должна выбрать сторону.',
    en: 'Team 1 must choose sides first.',
  },
  ONLY_TEAM1_FIRST_SELECTION: {
    ru: 'Выбрать сторону в 1-й игре может только первая команда.',
    en: 'Only Team 1 can pick sides in Game 1.',
  },
  DRAFTER_SEAT_REQUIRED: {
    ru: 'Сначала займите слот команды.',
    en: 'Claim a team seat first.',
  },
  CANNOT_SWAP_STARTED_GAME: {
    ru: 'Нельзя менять стороны после старта игры.',
    en: 'Cannot swap sides after the game has started.',
  },
  DRAFTER_ACCESS_DENIED: {
    ru: 'Драфт скрыт до завершения матча и доступен только участникам серии и организаторам.',
    en: 'This draft is hidden until the match concludes and is only open to participants and staff.',
  },
  DRAFTER_SEAT_FORBIDDEN: {
    ru: 'Занять эту сторону могут только игроки соответствующей команды или организаторы.',
    en: 'Only players from that team or tournament staff can claim this side.',
  },
}

function setApiError(code?: string) {
  if (!code) {
    actionError.value = ''
    return
  }
  const lang = locale.value === 'ru' ? 'ru' : 'en'
  actionError.value = ERROR_MESSAGE_MAP[code]?.[lang] ?? code
}

async function readErrorCode(res: Response): Promise<string> {
  try {
    const data = (await res.json()) as { error?: string }
    return data.error || `HTTP ${res.status}`
  } catch {
    return `HTTP ${res.status}`
  }
}

const ROLES: Array<'all' | ChampionRole> = ['all', 'top', 'jungle', 'mid', 'adc', 'support']

function getSeatToken(): string | null {
  try {
    return localStorage.getItem(storageKey.value)
  } catch {
    return null
  }
}

function saveSeatToken(token: string | null) {
  try {
    if (token) {
      localStorage.setItem(storageKey.value, token)
    } else {
      localStorage.removeItem(storageKey.value)
    }
  } catch {
    // Ignore storage errors
  }
}

function buildHeaders(withJson = false): Record<string, string> {
  const headers: Record<string, string> = {}
  if (withJson) {
    headers['Content-Type'] = 'application/json'
  }
  const token = getSeatToken()
  if (token) {
    headers['X-Drafter-Token'] = token
  }
  return headers
}

const activeGame = computed<DrafterGame | null>(() => {
  if (!session.value) return null
  return (
    session.value.games.find((g) => g.gameNumber === activeGameNumber.value) ??
    session.value.games[0] ??
    null
  )
})

const blueTeamLabel = computed(() => {
  if (!session.value || !activeGame.value) return 'Blue Side'
  return activeGame.value.blueTeam === 'team1'
    ? session.value.team1Name
    : session.value.team2Name
})

const redTeamLabel = computed(() => {
  if (!session.value || !activeGame.value) return 'Red Side'
  return activeGame.value.redTeam === 'team1'
    ? session.value.team1Name
    : session.value.team2Name
})

const blueIsBot = computed(() => {
  if (!session.value?.botTeam || !activeGame.value) return false
  return activeGame.value.blueTeam === session.value.botTeam
})

const redIsBot = computed(() => {
  if (!session.value?.botTeam || !activeGame.value) return false
  return activeGame.value.redTeam === session.value.botTeam
})

const mySide = computed<'blue' | 'red' | null>(() => {
  if (!session.value?.myTeam || !activeGame.value) return null
  return activeGame.value.blueTeam === session.value.myTeam ? 'blue' : 'red'
})

const isMyReady = computed(() => {
  if (!activeGame.value || !mySide.value) return false
  return mySide.value === 'blue' ? activeGame.value.blueReady : activeGame.value.redReady
})

const isMyTurn = computed(() => {
  const step = activeGame.value?.currentStep
  if (!step || !session.value?.myTeam) return false
  return step.team === session.value.myTeam
})

const isBotTurn = computed(() => {
  const g = activeGame.value
  const step = g?.currentStep
  if (!g || g.status !== 'in_progress' || !step || !session.value?.botTeam) return false
  return step.team === session.value.botTeam
})

const unavailableSet = computed(() => new Set(activeGame.value?.unavailableChampions ?? []))
const seriesLockedSet = computed(() => new Set(activeGame.value?.seriesLockedChampions ?? []))
const disabledSet = computed(() => new Set(session.value?.disabledChampions ?? []))

const seriesLockedList = computed(() =>
  (activeGame.value?.seriesLockedChampions ?? [])
    .map((id) => getChamp(id))
    .filter((c): c is ChampionCatalogItem => c !== null),
)

const seriesLockedByGame = computed(() => {
  if (!session.value || !activeGame.value) return []
  const lockedSet = seriesLockedSet.value
  if (lockedSet.size === 0) return []

  const seen = new Set<string>()
  const buckets = new Map<number, ChampionCatalogItem[]>()
  const priorGames = [...session.value.games]
    .filter((g) => g.gameNumber < activeGame.value!.gameNumber)
    .sort((a, b) => a.gameNumber - b.gameNumber)

  const addIfMatched = (gameNumber: number, ids: readonly (string | null)[]) => {
    for (const id of ids) {
      if (!id || id === 'none' || !lockedSet.has(id) || seen.has(id)) continue
      const item = getChamp(id)
      if (!item) continue
      seen.add(id)
      const list = buckets.get(gameNumber) ?? []
      list.push(item)
      buckets.set(gameNumber, list)
    }
  }

  for (const g of priorGames) {
    addIfMatched(g.gameNumber, [...g.bluePicks, ...g.redPicks])
  }
  for (const g of priorGames) {
    addIfMatched(g.gameNumber, [...g.blueBans, ...g.redBans])
  }

  const groups = priorGames
    .map((g) => ({ gameNumber: g.gameNumber, champions: buckets.get(g.gameNumber) ?? [] }))
    .filter((group) => group.champions.length > 0)

  const unmatched = (activeGame.value.seriesLockedChampions ?? [])
    .filter((id) => !seen.has(id))
    .map((id) => getChamp(id))
    .filter((c): c is ChampionCatalogItem => c !== null)

  if (unmatched.length > 0) {
    groups.push({ gameNumber: 0, champions: unmatched })
  }

  return groups
})

const blueBanHoverId = computed<string | null>(() => {
  if (!activeGame.value || activeGame.value.currentStep?.action !== 'ban') return null
  if (activeGame.value.currentStep.side !== 'blue') return null
  if (isMyTurn.value && selectedChampionId.value) return selectedChampionId.value
  return activeGame.value.blueHover || null
})

const redBanHoverId = computed<string | null>(() => {
  if (!activeGame.value || activeGame.value.currentStep?.action !== 'ban') return null
  if (activeGame.value.currentStep.side !== 'red') return null
  if (isMyTurn.value && selectedChampionId.value) return selectedChampionId.value
  return activeGame.value.redHover || null
})

const previousGame = computed<DrafterGame | null>(() => {
  if (!session.value || !activeGame.value || activeGame.value.gameNumber <= 1) return null
  return session.value.games.find((g) => g.gameNumber === activeGame.value!.gameNumber - 1) ?? null
})

function isGameLocked(gameNumber: number): boolean {
  if (!session.value || gameNumber <= 1) return false
  const prev = session.value.games.find((g) => g.gameNumber === gameNumber - 1)
  return Boolean(prev && prev.status !== 'completed')
}

const isActiveGameBlockedByPrev = computed(() =>
  Boolean(previousGame.value && previousGame.value.status !== 'completed'),
)

const canSwapActiveSides = computed(() => {
  if (!session.value?.myTeam || !activeGame.value || isActiveGameBlockedByPrev.value) return false
  if (activeGame.value.status === 'side_select') {
    return session.value.myTeam === 'team1'
  }
  return activeGame.value.status === 'waiting_ready'
})

const normalizeSearch = (value: string) => value.toLowerCase().replace(/[\s'`.]/g, '')

const filteredChampions = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  const nq = normalizeSearch(q)
  return catalog.value.filter((champ) => {
    if (selectedRole.value !== 'all' && !champ.roles.includes(selectedRole.value)) {
      return false
    }
    if (
      q &&
      !champ.name.toLowerCase().includes(q) &&
      !champ.id.toLowerCase().includes(q) &&
      !normalizeSearch(champ.name).includes(nq) &&
      !normalizeSearch(champ.id).includes(nq)
    ) {
      return false
    }
    return true
  })
})

const nextIncompleteGame = computed(() => {
  if (!session.value) return null
  return session.value.games.find((g) => g.status !== 'completed') ?? null
})

function getChamp(id: string | null | undefined): ChampionCatalogItem | null {
  if (!id || id === 'none') return null
  return catalogById.value[id] ?? null
}

function getLockTooltip(champId: string): string {
  if (seriesLockedSet.value.has(champId)) {
    return t('championDrafter.room.lockedFearless')
  }
  if (disabledSet.value.has(champId)) {
    return t('championDrafter.room.lockedDisabled')
  }
  if (unavailableSet.value.has(champId)) {
    return t('championDrafter.room.lockedUsed')
  }
  return ''
}

async function fetchSession() {
  if (!slug.value) return
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}`, {
      credentials: 'include',
      headers: buildHeaders(false),
    })
    if (res.status === 403) {
      try {
        const errData = (await res.json()) as {
          tournamentId?: number | null
          team1Name?: string
          team2Name?: string
        }
        accessDenied.value = {
          tournamentId: errData.tournamentId ?? null,
          team1Name: errData.team1Name,
          team2Name: errData.team2Name,
        }
      } catch {
        accessDenied.value = { tournamentId: null }
      }
      session.value = null
      isJoinModalOpen.value = false
      return
    }
    if (!res.ok) return
    const data = (await res.json()) as DrafterSession
    accessDenied.value = null
    session.value = data

    if (!hasPromptedJoin.value) {
      hasPromptedJoin.value = true
      const inProgressGame = data.games.find((g) => g.status === 'in_progress')
      if (inProgressGame) {
        activeGameNumber.value = inProgressGame.gameNumber
      }
      const canClaimAnySeat = (data.allowedSeats?.length ?? 2) > 0
      if (!data.myTeam && data.status !== 'completed' && canClaimAnySeat) {
        isJoinModalOpen.value = true
      }
    }
  } catch {
    // Silent retry via Mercure / fallback timer
  }
}

const { connect: connectRealtime } = useTopicRealtime(
  `/drafter/${slug.value}`,
  () => fetchSession(),
  2500,
)

let timerInterval: number | null = null
let botTurnTimer: number | null = null

function updateCountdown() {
  const g = activeGame.value
  const dur = session.value?.turnDurationSeconds ?? 30
  if (!g || g.status !== 'in_progress' || !g.turnStartedAt) {
    remainingSeconds.value = dur
    return
  }

  const startedMs = Date.parse(g.turnStartedAt)
  if (!Number.isFinite(startedMs)) {
    remainingSeconds.value = dur
    return
  }

  const elapsed = Math.floor((Date.now() - startedMs) / 1000)
  const left = Math.max(0, dur - elapsed)
  remainingSeconds.value = left

  if (left === 0 && isMyTurn.value && g.currentStep) {
    const stepKey = `${g.gameNumber}-${g.currentStep.index}`
    if (autoTimeoutStepKey.value !== stepKey) {
      autoTimeoutStepKey.value = stepKey
      void submitTimeoutLock()
    }
  }
}

async function submitTimeoutLock() {
  const g = activeGame.value
  const step = g?.currentStep
  if (!g || !step) return

  let fallbackChamp = selectedChampionId.value
  if (fallbackChamp && fallbackChamp !== 'none' && unavailableSet.value.has(fallbackChamp)) {
    fallbackChamp = null
  }

  if (!fallbackChamp) {
    if (step.action === 'ban') {
      fallbackChamp = 'none'
    } else {
      const firstFree = catalog.value.find((c) => !unavailableSet.value.has(c.id))
      fallbackChamp = firstFree?.id ?? 'Aatrox'
    }
  }

  await lockChampion(fallbackChamp, true)
}

async function handleAttachBot() {
  if (!authStore.isAdmin || isBusy.value || !slug.value) return
  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/bot`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        seatToken: getSeatToken(),
      }),
    })
    const data = await res.json()
    if (res.ok && data.session) {
      if (data.seatToken) {
        saveSeatToken(data.seatToken)
      }
      session.value = data.session
      isJoinModalOpen.value = false
    }
  } finally {
    isBusy.value = false
  }
}

function scheduleBotRetry(stepKey: string) {
  if (botRetryCount.value < 3) {
    botRetryCount.value += 1
    if (botTurnTimer !== null) window.clearTimeout(botTurnTimer)
    botTurnTimer = window.setTimeout(() => {
      void triggerBotStep(stepKey)
    }, 1500)
    return
  }
  botTurnFailed.value = true
  if (botActionStepKey.value === stepKey) {
    botActionStepKey.value = ''
  }
}

async function triggerBotStep(expectedStepKey: string) {
  const g = activeGame.value
  if (!g || !g.currentStep || !isBotTurn.value || !authStore.isAdmin) {
    if (botActionStepKey.value === expectedStepKey) {
      botActionStepKey.value = ''
    }
    return
  }

  const currentStepKey = `${g.gameNumber}-${g.currentStep.index}`
  if (currentStepKey !== expectedStepKey) return

  const candidates = catalog.value
    .filter((c) => !unavailableSet.value.has(c.id))
    .map((c) => c.id)

  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/bot-step`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: g.gameNumber,
        candidateChampions: candidates,
        seatToken: getSeatToken(),
      }),
    })
    if (res.ok) {
      session.value = await res.json()
      botRetryCount.value = 0
      botTurnFailed.value = false
      return
    }
    if (res.status === 403) {
      botTurnFailed.value = true
      botActionStepKey.value = ''
      return
    }
    scheduleBotRetry(expectedStepKey)
  } catch {
    scheduleBotRetry(expectedStepKey)
  }
}

function retryBotMove() {
  const g = activeGame.value
  if (!g?.currentStep || !isBotTurn.value || !authStore.isAdmin) return
  const stepKey = `${g.gameNumber}-${g.currentStep.index}`
  botRetryCount.value = 0
  botTurnFailed.value = false
  botActionStepKey.value = stepKey
  if (botTurnTimer !== null) window.clearTimeout(botTurnTimer)
  void triggerBotStep(stepKey)
}

watch(
  [
    isBotTurn,
    () => activeGame.value?.gameNumber,
    () => activeGame.value?.currentStep?.index,
    () => authStore.isAdmin,
  ],
  ([botTurn, gameNum, stepIdx, isAdmin]) => {
    if (botTurnTimer !== null) {
      window.clearTimeout(botTurnTimer)
      botTurnTimer = null
    }

    if (!botTurn || !isAdmin || gameNum === undefined || stepIdx === undefined) {
      botActionStepKey.value = ''
      botRetryCount.value = 0
      botTurnFailed.value = false
      return
    }

    const stepKey = `${gameNum}-${stepIdx}`
    if (botActionStepKey.value === stepKey) {
      return
    }
    botActionStepKey.value = stepKey
    botRetryCount.value = 0
    botTurnFailed.value = false

    botTurnTimer = window.setTimeout(() => {
      void triggerBotStep(stepKey)
    }, 950)
  },
  { immediate: true },
)

async function handleClaimSeat(payload: { slot: DrafterTeamSlot | 'spectate'; displayName: string }) {
  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/seat`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        slot: payload.slot,
        displayName: payload.displayName || authStore.user?.username || '',
        seatToken: getSeatToken(),
      }),
    })
    const data = await res.json()
    if (res.ok && data.session) {
      if (data.seatToken) {
        saveSeatToken(data.seatToken)
      }
      session.value = data.session
      isJoinModalOpen.value = false
    }
  } finally {
    isBusy.value = false
  }
}

async function handleSwapSides() {
  if (!activeGame.value || isBusy.value) return
  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/side`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: activeGame.value.gameNumber,
        action: 'swap',
      }),
    })
    if (res.ok) {
      session.value = await res.json()
      setApiError('')
    } else {
      setApiError(await readErrorCode(res))
    }
  } finally {
    isBusy.value = false
  }
}

async function handleSelectFirstSide(blueTeam: DrafterTeamSlot) {
  if (!activeGame.value || isBusy.value) return
  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/side`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: activeGame.value.gameNumber,
        action: 'select',
        blueTeam,
      }),
    })
    if (res.ok) {
      session.value = await res.json()
      setApiError('')
    } else {
      setApiError(await readErrorCode(res))
    }
  } finally {
    isBusy.value = false
  }
}

async function handleToggleReady() {
  if (!activeGame.value || isBusy.value) return
  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/ready`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: activeGame.value.gameNumber,
      }),
    })
    if (res.ok) {
      session.value = await res.json()
      setApiError('')
    } else {
      setApiError(await readErrorCode(res))
    }
  } finally {
    isBusy.value = false
  }
}

async function handleSelectChampionTile(champId: string) {
  if (!isMyTurn.value || !activeGame.value) return
  if (champId !== 'none' && unavailableSet.value.has(champId)) return

  selectedChampionId.value = champId

  try {
    await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/hover`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: activeGame.value.gameNumber,
        championId: champId,
      }),
    })
  } catch {
    // Hover broadcast is best-effort
  }
}

async function lockChampion(champId?: string, isTimeout = false) {
  const targetId = champId ?? selectedChampionId.value
  if (!targetId || !activeGame.value || isBusy.value) return

  isBusy.value = true
  try {
    const res = await fetch(`/api/drafter/sessions/${encodeURIComponent(slug.value)}/lock`, {
      method: 'POST',
      credentials: 'include',
      headers: buildHeaders(true),
      body: JSON.stringify({
        gameNumber: activeGame.value.gameNumber,
        championId: targetId,
        isTimeout,
      }),
    })
    if (res.ok) {
      session.value = await res.json()
      selectedChampionId.value = null
      setApiError('')
    } else {
      setApiError(await readErrorCode(res))
    }
  } finally {
    isBusy.value = false
  }
}

async function copyShareLink() {
  try {
    await navigator.clipboard.writeText(window.location.href)
    linkCopied.value = true
    window.setTimeout(() => {
      linkCopied.value = false
    }, 2000)
  } catch {
    // Fallback ignored
  }
}

async function loadCatalogForLocale(rawLocale: string) {
  const requestId = ++catalogRequestId
  const lang: 'ru' | 'en' = rawLocale === 'ru' ? 'ru' : 'en'
  try {
    const data = await loadChampionCatalog(lang)
    if (requestId !== catalogRequestId) return
    catalog.value = data.champions
    catalogById.value = data.byId
  } catch {
    // Catalog load failed
  }
}

watch(
  () => locale.value,
  (nextLocale) => {
    void loadCatalogForLocale(nextLocale)
  },
)

watch(
  [() => activeGame.value?.gameNumber, () => activeGame.value?.currentStep?.index],
  () => {
    selectedChampionId.value = null
    setApiError('')
  },
)

onMounted(async () => {
  await loadCatalogForLocale(locale.value)

  await fetchSession()
  connectRealtime()
  updateCountdown()
  timerInterval = window.setInterval(updateCountdown, 250)
})

watch(
  () => session.value?.tournamentMatch?.tournamentId ?? null,
  (tournamentId) => {
    workspaceStore.setActiveDrafterTournamentId(tournamentId)
    if (tournamentId) {
      if (slug.value) {
        workspaceStore.rememberDrafterTournament(slug.value, tournamentId)
      }
      void workspaceStore.fetchHub(tournamentId)
      void workspaceStore.fetchBracket(tournamentId)
    }
  },
  { immediate: true },
)

onUnmounted(() => {
  workspaceStore.setActiveDrafterTournamentId(null)
  if (timerInterval !== null) {
    window.clearInterval(timerInterval)
  }
  if (botTurnTimer !== null) {
    window.clearTimeout(botTurnTimer)
  }
})
</script>

<template>
  <div class="drafter-room-page">
    <div v-if="session && activeGame" class="dr-arena">
      <!-- ВЕРХНЯЯ ПАНЕЛЬ КОМНАТЫ -->
      <header class="dr-topbar">
        <div class="dr-side-header blue">
          <div class="dr-team-title">
            <strong>
              {{ blueTeamLabel }}
              <span v-if="blueIsBot" class="dr-bot-tag">BOT</span>
            </strong>
            <span>{{ t('championDrafter.room.blueSideLabel') }}</span>
          </div>
          <span v-if="activeGame.blueReady && activeGame.status === 'waiting_ready'" class="dr-ready-pill">
            READY
          </span>
        </div>

        <div class="dr-center-status">
          <span v-if="session.tournamentMatch" class="dr-match-eyebrow">
            {{
              t('championDrafter.room.matchBadge', {
                num: session.tournamentMatch.displayOrder,
              })
            }}
          </span>

          <div v-if="activeGame.status === 'in_progress' && activeGame.currentStep" class="dr-turn-banner">
            <span class="dr-phase-tag" :class="activeGame.currentStep.action">
              {{
                activeGame.currentStep.action === 'ban'
                  ? t('championDrafter.room.banPhase')
                  : t('championDrafter.room.pickPhase')
              }}
            </span>
            <strong class="dr-turn-text" :class="activeGame.currentStep.side">
              <template v-if="isMyTurn">
                {{
                  activeGame.currentStep.action === 'ban'
                    ? t('championDrafter.room.yourTurnBan')
                    : t('championDrafter.room.yourTurnPick')
                }}
              </template>
              <template v-else>
                {{
                  t('championDrafter.room.opponentTurn', {
                    team:
                      activeGame.currentStep.side === 'blue' ? blueTeamLabel : redTeamLabel,
                  })
                }}
              </template>
            </strong>
            <div class="dr-timer" :class="{ urgent: remainingSeconds <= 7 }">
              {{ remainingSeconds }}s
            </div>
            <button
              v-if="authStore.isAdmin && isBotTurn && (botTurnFailed || remainingSeconds === 0)"
              type="button"
              class="dr-tool-btn bot-trigger dr-icon-btn"
              :title="botTurnFailed ? t('championDrafter.room.botWaitingError') : ''"
              @click="retryBotMove"
            >
              <svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M13.2 8A5.2 5.2 0 1 1 11.65 4.3M13.2 2.8V5.6H10.4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
              <span>{{ t('championDrafter.room.botRetryBtn') }}</span>
            </button>
          </div>

          <div v-else-if="activeGame.status === 'completed'" class="dr-turn-banner completed">
            <strong>
              {{
                session.status === 'completed'
                  ? t('championDrafter.room.seriesCompleted')
                  : t('championDrafter.room.gameCompleted', { num: activeGame.gameNumber })
              }}
            </strong>
          </div>

          <div v-else class="dr-turn-banner lobby">
            <span v-if="isActiveGameBlockedByPrev && previousGame">
              {{ t('championDrafter.room.prevGameRequired', { num: previousGame.gameNumber }) }}
            </span>
            <span v-else-if="activeGame.status === 'waiting_ready'">
              {{ t('championDrafter.room.waitingForReadyCheck', { num: activeGame.gameNumber }) }}
            </span>
            <span v-else>{{ t('championDrafter.room.waitingForDrafters') }}</span>
          </div>
        </div>

        <div class="dr-side-header red">
          <span v-if="activeGame.redReady && activeGame.status === 'waiting_ready'" class="dr-ready-pill">
            READY
          </span>
          <div class="dr-team-title right">
            <strong>
              <span v-if="redIsBot" class="dr-bot-tag">BOT</span>
              {{ redTeamLabel }}
            </strong>
            <span>{{ t('championDrafter.room.redSideLabel') }}</span>
          </div>
        </div>
      </header>

      <!-- ОСНОВНАЯ 3-КОЛОНОЧНАЯ АРЕНА -->
      <div class="dr-board">
        <!-- ЛЕВАЯ КОЛОНКА: BLUE PICKS -->
        <aside class="dr-picks-col blue">
          <div
            v-for="slotIdx in [0, 1, 2, 3, 4]"
            :key="`bp-${slotIdx}`"
            class="dr-pick-slot blue"
            :class="{
              active:
                activeGame.currentStep?.side === 'blue' &&
                activeGame.currentStep?.action === 'pick' &&
                activeGame.currentStep?.slot === slotIdx,
              filled: Boolean(activeGame.bluePicks[slotIdx]),
            }"
          >
            <template v-if="getChamp(activeGame.bluePicks[slotIdx])">
              <img
                :src="getChamp(activeGame.bluePicks[slotIdx])!.splashUrl"
                :alt="getChamp(activeGame.bluePicks[slotIdx])!.name"
                class="dr-pick-splash"
              />
              <div class="dr-pick-overlay">
                <span class="dr-pick-idx">B{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.bluePicks[slotIdx])!.name }}</strong>
              </div>
            </template>

            <template
              v-else-if="
                activeGame.currentStep?.side === 'blue' &&
                activeGame.currentStep?.action === 'pick' &&
                activeGame.currentStep?.slot === slotIdx &&
                getChamp(activeGame.blueHover)
              "
            >
              <img
                :src="getChamp(activeGame.blueHover)!.splashUrl"
                :alt="getChamp(activeGame.blueHover)!.name"
                class="dr-pick-splash hover-preview"
              />
              <div class="dr-pick-overlay hover-preview">
                <span class="dr-pick-idx">B{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.blueHover)!.name }}</strong>
              </div>
            </template>

            <div v-else class="dr-empty-slot">
              <span class="dr-slot-num">B{{ slotIdx + 1 }}</span>
            </div>
          </div>
        </aside>

        <!-- ЦЕНТР: ВКЛАДКИ ИГР + СЕТКА ЧЕМПИОНОВ -->
        <section class="dr-center-col">
          <div class="dr-center-toolbar">
            <div class="dr-game-tabs">
              <button
                v-for="g in session.games"
                :key="g.gameNumber"
                type="button"
                class="dr-game-tab"
                :class="{
                  active: g.gameNumber === activeGame.gameNumber,
                  done: g.status === 'completed',
                  live: g.status === 'in_progress',
                  locked: isGameLocked(g.gameNumber),
                }"
                :title="isGameLocked(g.gameNumber) ? t('championDrafter.room.prevGameRequired', { num: g.gameNumber - 1 }) : ''"
                @click="activeGameNumber = g.gameNumber"
              >
                <svg v-if="g.status === 'completed'" class="dr-tab-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" /></svg>
                <span v-else-if="g.status === 'in_progress'" class="dr-tab-dot"></span>
                <svg v-else-if="isGameLocked(g.gameNumber)" class="dr-tab-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="3.5" y="7.2" width="9" height="6.3" rx="1.5" stroke="currentColor" stroke-width="1.5" /><path d="M5.5 7.2V5.3C5.5 3.92 6.62 2.8 8 2.8C9.38 2.8 10.5 3.92 10.5 5.3V7.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg>
                <span>{{ t('championDrafter.room.gameTab', { num: g.gameNumber }) }}</span>
              </button>
            </div>

            <div class="dr-filter-bar">
              <div class="dr-roles">
                <button
                  v-for="role in ROLES"
                  :key="role"
                  type="button"
                  class="dr-role-btn"
                  :class="{ active: selectedRole === role }"
                  @click="selectedRole = role"
                >
                  {{ t(`championDrafter.roles.${role}`) }}
                </button>
              </div>

              <input
                v-model="searchQuery"
                type="text"
                class="dr-search"
                :placeholder="t('championDrafter.room.searchPlaceholder')"
              />
            </div>
          </div>

          <!-- ОВЕРЛЕЙ FIRST SELECTION -->
          <div v-if="activeGame.status === 'side_select'" class="dr-stage-overlay">
            <div class="dr-stage-card">
              <h3>
                {{
                  t('championDrafter.room.firstSelectionTitle', {
                    team: session.team1Name,
                  })
                }}
              </h3>
              <p>
                {{
                  t('championDrafter.room.firstSelectionHint', {
                    team: session.team1Name,
                  })
                }}
              </p>

              <div v-if="session.myTeam === 'team1'" class="dr-side-choice-btns">
                <button
                  type="button"
                  class="dr-side-btn blue"
                  :disabled="isBusy"
                  @click="handleSelectFirstSide('team1')"
                >
                  {{ t('championDrafter.room.pickBlueSide') }}
                </button>
                <button
                  type="button"
                  class="dr-side-btn red"
                  :disabled="isBusy"
                  @click="handleSelectFirstSide('team2')"
                >
                  {{ t('championDrafter.room.pickRedSide') }}
                </button>
              </div>
              <span v-else class="dr-wait-note">
                {{ t('championDrafter.room.waitingOpponentReady') }}
              </span>
              <p v-if="actionError" class="dr-api-error">{{ actionError }}</p>
            </div>
          </div>

          <!-- ОВЕРЛЕЙ ПОДГОТОВКИ / ГОТОВНОСТИ К ИГРЕ -->
          <div v-else-if="activeGame.status === 'waiting_ready'" class="dr-stage-overlay">
            <div class="dr-stage-card dr-prep-card">
              <template v-if="isActiveGameBlockedByPrev && previousGame">
                <h3>{{ t('championDrafter.room.prevGameRequired', { num: previousGame.gameNumber }) }}</h3>
                <p>{{ t('championDrafter.room.gameLockedHint', { num: previousGame.gameNumber }) }}</p>
                <button
                  type="button"
                  class="dr-prep-jump-btn"
                  @click="activeGameNumber = previousGame.gameNumber"
                >
                  <span>{{ t('championDrafter.room.gameTab', { num: previousGame.gameNumber }) }}</span>
                  <svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3 8H13M9 4L13 8L9 12" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" /></svg>
                </button>
              </template>

              <template v-else>
                <h3>{{ t('championDrafter.room.prepTitle', { num: activeGame.gameNumber }) }}</h3>
                <p>{{ t('championDrafter.room.prepSubtitle') }}</p>

                <div class="dr-prep-matchup">
                  <div class="dr-prep-team blue" :class="{ ready: activeGame.blueReady }">
                    <span class="dr-prep-side">{{ t('championDrafter.room.blueSideLabel') }}</span>
                    <strong>
                      {{ blueTeamLabel }}
                      <span v-if="blueIsBot" class="dr-bot-tag">BOT</span>
                    </strong>
                    <span class="dr-prep-status" :class="{ on: activeGame.blueReady }">
                      {{ activeGame.blueReady ? t('championDrafter.room.readyStatusOn') : t('championDrafter.room.readyStatusWait') }}
                    </span>
                  </div>

                  <button
                    v-if="canSwapActiveSides"
                    type="button"
                    class="dr-prep-swap-btn"
                    :disabled="isBusy"
                    :title="t('championDrafter.room.swapResetNote')"
                    @click="handleSwapSides"
                  >
                    <svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M2.5 5H13M10.2 2.4L13 5L10.2 7.6M13.5 11H3M5.8 8.4L3 11L5.8 13.6" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
                    <span>{{ t('championDrafter.room.swapSides') }}</span>
                  </button>
                  <span v-else class="dr-prep-vs">VS</span>

                  <div class="dr-prep-team red" :class="{ ready: activeGame.redReady }">
                    <span class="dr-prep-side">{{ t('championDrafter.room.redSideLabel') }}</span>
                    <strong>
                      {{ redTeamLabel }}
                      <span v-if="redIsBot" class="dr-bot-tag">BOT</span>
                    </strong>
                    <span class="dr-prep-status" :class="{ on: activeGame.redReady }">
                      {{ activeGame.redReady ? t('championDrafter.room.readyStatusOn') : t('championDrafter.room.readyStatusWait') }}
                    </span>
                  </div>
                </div>

                <div v-if="seriesLockedByGame.length > 0" class="dr-prep-locks">
                  <span class="dr-prep-locks-title">
                    {{ t('championDrafter.room.fearlessLockedTitle', { count: seriesLockedList.length }) }}
                  </span>
                  <div
                    v-for="group in seriesLockedByGame"
                    :key="`lock-g-${group.gameNumber}`"
                    class="dr-prep-lock-group"
                  >
                    <span v-if="group.gameNumber > 0" class="dr-prep-lock-game">
                      {{ t('championDrafter.room.gameTab', { num: group.gameNumber }) }}
                    </span>
                    <div class="dr-prep-locks-row">
                      <img
                        v-for="champ in group.champions"
                        :key="champ.id"
                        :src="champ.iconUrl"
                        :alt="champ.name"
                        :title="champ.name"
                      />
                    </div>
                  </div>
                </div>

                <div class="dr-prep-actions">
                  <button
                    v-if="session.myTeam"
                    type="button"
                    class="dr-primary-cta"
                    :class="{ ready: isMyReady }"
                    :disabled="isBusy"
                    @click="handleToggleReady"
                  >
                    <span v-if="isMyReady" class="dr-btn-icon-wrap"><svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" /></svg></span>
                    <span>{{ isMyReady ? t('championDrafter.room.readyActiveBtn') : t('championDrafter.room.readyBtn') }}</span>
                  </button>
                  <span v-else class="dr-wait-note">
                    {{ t('championDrafter.room.clickReadyHint') }}
                  </span>
                </div>

                <p v-if="actionError" class="dr-api-error">{{ actionError }}</p>
              </template>
            </div>
          </div>

          <!-- СЕТКА ЧЕМПИОНОВ -->
          <div class="dr-champ-grid" :class="{ interactive: isMyTurn }">
            <button
              v-if="activeGame.currentStep?.action === 'ban'"
              type="button"
              class="dr-champ-cell none-cell"
              :class="{ selected: selectedChampionId === 'none' }"
              :disabled="!isMyTurn"
              @click="handleSelectChampionTile('none')"
            >
              <div class="dr-champ-img none-box"><svg class="dr-none-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.5" /><path d="M4.2 11.8L11.8 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg></div>
              <span>{{ t('championDrafter.room.noneChampion') }}</span>
            </button>

            <button
              v-for="champ in filteredChampions"
              :key="champ.id"
              type="button"
              class="dr-champ-cell"
              :class="{
                selected: selectedChampionId === champ.id,
                unavailable: unavailableSet.has(champ.id),
                fearless: seriesLockedSet.has(champ.id),
              }"
              :title="getLockTooltip(champ.id)"
              :disabled="!isMyTurn || unavailableSet.has(champ.id)"
              @click="handleSelectChampionTile(champ.id)"
            >
              <div class="dr-champ-img">
                <img :src="champ.iconUrl" :alt="champ.name" loading="lazy" />
                <span v-if="seriesLockedSet.has(champ.id)" class="dr-lock-badge">F</span>
              </div>
              <span>{{ champ.name }}</span>
            </button>
          </div>

          <!-- НИЖНЯЯ ПАНЕЛЬ НАСТРОЕК КОМНАТЫ -->
          <div class="dr-center-footer">
            <div class="dr-footer-status">
              <span class="dr-mode-pill">{{ session.mode.toUpperCase() }}</span>

              <span v-if="session.hasBot" class="dr-bot-active-pill">
                <span class="dr-bot-dot" aria-hidden="true"></span>
                <span>{{ t('championDrafter.room.botActiveBadge') }}</span>
              </span>
            </div>

            <div class="dr-footer-actions">
              <button
                type="button"
                class="dr-tool-btn seat-btn"
                :title="t('championDrafter.room.changeSeat')"
                @click="isJoinModalOpen = true"
              >
                <svg class="dr-tool-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <circle cx="8" cy="5.5" r="2.6" stroke="currentColor" stroke-width="1.5" />
                  <path d="M2.8 13.2C3.3 10.6 5.4 9.2 8 9.2C10.6 9.2 12.7 10.6 13.2 13.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                </svg>
                <span>
                  {{
                    session.myTeam
                      ? t('championDrafter.room.youDraftingBadge', {
                          team: session.myTeam === 'team1' ? session.team1Name : session.team2Name,
                        })
                      : t('championDrafter.room.spectatingBadge')
                  }}
                </span>
                <svg class="dr-tool-chevron" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <path d="M4.2 6.2L8 10L11.8 6.2" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
              </button>

              <button
                type="button"
                class="dr-tool-btn"
                :class="{ copied: linkCopied }"
                @click="copyShareLink"
              >
                <svg v-if="linkCopied" class="dr-tool-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                <svg v-else class="dr-tool-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <rect x="5.5" y="5.5" width="7.5" height="7.5" rx="1.5" stroke="currentColor" stroke-width="1.5" />
                  <path d="M10.5 5.5V4C10.5 3.17 9.83 2.5 9 2.5H4C3.17 2.5 2.5 3.17 2.5 4V9C2.5 9.83 3.17 10.5 4 10.5H5.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                </svg>
                <span>{{ linkCopied ? t('championDrafter.room.linkCopied') : t('championDrafter.room.copyLink') }}</span>
              </button>

              <button
                v-if="authStore.isAdmin && !session.hasBot && session.status !== 'completed'"
                type="button"
                class="dr-tool-btn bot-trigger"
                :disabled="isBusy"
                @click="handleAttachBot"
              >
                <svg class="dr-tool-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <rect x="2.8" y="4.8" width="10.4" height="7.8" rx="2" stroke="currentColor" stroke-width="1.5" />
                  <path d="M8 2.4V4.8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" />
                  <circle cx="6.2" cy="8.7" r="0.9" fill="currentColor" />
                  <circle cx="9.8" cy="8.7" r="0.9" fill="currentColor" />
                </svg>
                <span>{{ t('championDrafter.room.addBotBtn') }}</span>
              </button>
            </div>
          </div>
        </section>

        <!-- ПРАВАЯ КОЛОНКА: RED PICKS -->
        <aside class="dr-picks-col red">
          <div
            v-for="slotIdx in [0, 1, 2, 3, 4]"
            :key="`rp-${slotIdx}`"
            class="dr-pick-slot red"
            :class="{
              active:
                activeGame.currentStep?.side === 'red' &&
                activeGame.currentStep?.action === 'pick' &&
                activeGame.currentStep?.slot === slotIdx,
              filled: Boolean(activeGame.redPicks[slotIdx]),
            }"
          >
            <template v-if="getChamp(activeGame.redPicks[slotIdx])">
              <img
                :src="getChamp(activeGame.redPicks[slotIdx])!.splashUrl"
                :alt="getChamp(activeGame.redPicks[slotIdx])!.name"
                class="dr-pick-splash"
              />
              <div class="dr-pick-overlay right">
                <span class="dr-pick-idx">R{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.redPicks[slotIdx])!.name }}</strong>
              </div>
            </template>

            <template
              v-else-if="
                activeGame.currentStep?.side === 'red' &&
                activeGame.currentStep?.action === 'pick' &&
                activeGame.currentStep?.slot === slotIdx &&
                getChamp(activeGame.redHover)
              "
            >
              <img
                :src="getChamp(activeGame.redHover)!.splashUrl"
                :alt="getChamp(activeGame.redHover)!.name"
                class="dr-pick-splash hover-preview"
              />
              <div class="dr-pick-overlay right hover-preview">
                <span class="dr-pick-idx">R{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.redHover)!.name }}</strong>
              </div>
            </template>

            <div v-else class="dr-empty-slot">
              <span class="dr-slot-num">R{{ slotIdx + 1 }}</span>
            </div>
          </div>
        </aside>
      </div>

      <!-- НИЖНЯЯ ПОЛОСА: БАНЫ + КНОПКА ДЕЙСТВИЯ -->
      <footer class="dr-bottom-bar">
        <div class="dr-bans-row blue">
          <div
            v-for="bIdx in [0, 1, 2, 3, 4]"
            :key="`bb-${bIdx}`"
            class="dr-ban-slot"
            :class="{
              active:
                activeGame.currentStep?.side === 'blue' &&
                activeGame.currentStep?.action === 'ban' &&
                activeGame.currentStep?.slot === bIdx,
            }"
          >
            <img
              v-if="getChamp(activeGame.blueBans[bIdx])"
              :src="getChamp(activeGame.blueBans[bIdx])!.iconUrl"
              :alt="getChamp(activeGame.blueBans[bIdx])!.name"
            />
            <span v-else-if="activeGame.blueBans[bIdx] === 'none'" class="dr-ban-none"><svg class="dr-ban-none-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.5" /><path d="M4.2 11.8L11.8 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg></span>
            <template
              v-else-if="
                activeGame.currentStep?.side === 'blue' &&
                activeGame.currentStep?.action === 'ban' &&
                activeGame.currentStep?.slot === bIdx &&
                blueBanHoverId
              "
            >
              <img
                v-if="getChamp(blueBanHoverId)"
                :src="getChamp(blueBanHoverId)!.iconUrl"
                :alt="getChamp(blueBanHoverId)!.name"
                class="hover-preview"
              />
              <span v-else-if="blueBanHoverId === 'none'" class="dr-ban-none hover-preview"><svg class="dr-ban-none-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.5" /><path d="M4.2 11.8L11.8 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg></span>
            </template>
          </div>
        </div>

        <div class="dr-action-center">
          <template v-if="activeGame.status === 'waiting_ready'">
            <span v-if="isActiveGameBlockedByPrev && previousGame" class="dr-action-hint">
              {{ t('championDrafter.room.prevGameRequired', { num: previousGame.gameNumber }) }}
            </span>
            <button
              v-else-if="session.myTeam"
              type="button"
              class="dr-primary-cta"
              :class="{ ready: isMyReady }"
              :disabled="isBusy"
              @click="handleToggleReady"
            >
              <span v-if="isMyReady" class="dr-btn-icon-wrap"><svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" /></svg></span>
              <span>
                {{
                  isMyReady
                    ? t('championDrafter.room.readyActiveBtn')
                    : t('championDrafter.room.readyBtn')
                }}
              </span>
            </button>
            <span v-else class="dr-action-hint">
              {{ t('championDrafter.room.clickReadyHint') }}
            </span>
          </template>

          <template v-else-if="activeGame.status === 'in_progress' && activeGame.currentStep">
            <button
              v-if="isMyTurn"
              type="button"
              class="dr-primary-cta"
              :class="activeGame.currentStep.action"
              :disabled="!selectedChampionId || isBusy"
              @click="lockChampion()"
            >
              <template v-if="selectedChampionId">
                {{
                  activeGame.currentStep.action === 'ban'
                    ? t('championDrafter.room.lockBanBtn', {
                        name:
                          selectedChampionId === 'none'
                            ? t('championDrafter.room.noneChampion')
                            : getChamp(selectedChampionId)?.name || selectedChampionId,
                      })
                    : t('championDrafter.room.lockPickBtn', {
                        name: getChamp(selectedChampionId)?.name || selectedChampionId,
                      })
                }}
              </template>
              <template v-else>
                {{ t('championDrafter.room.selectChampionHint') }}
              </template>
            </button>
            <span v-else class="dr-action-hint">
              {{
                t('championDrafter.room.opponentTurn', {
                  team:
                    activeGame.currentStep.side === 'blue' ? blueTeamLabel : redTeamLabel,
                })
              }}
            </span>
          </template>

          <template v-else-if="activeGame.status === 'completed' && nextIncompleteGame">
            <button
              type="button"
              class="dr-primary-cta"
              @click="activeGameNumber = nextIncompleteGame.gameNumber"
            >
              <span>
                {{
                  t('championDrafter.room.nextGameBtn', {
                    num: nextIncompleteGame.gameNumber,
                  })
                }}
              </span>
              <svg class="dr-ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M3 8H13M9 4L13 8L9 12" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" /></svg>
            </button>
          </template>
        </div>

        <div class="dr-bans-row red">
          <div
            v-for="bIdx in [0, 1, 2, 3, 4]"
            :key="`rb-${bIdx}`"
            class="dr-ban-slot"
            :class="{
              active:
                activeGame.currentStep?.side === 'red' &&
                activeGame.currentStep?.action === 'ban' &&
                activeGame.currentStep?.slot === bIdx,
            }"
          >
            <img
              v-if="getChamp(activeGame.redBans[bIdx])"
              :src="getChamp(activeGame.redBans[bIdx])!.iconUrl"
              :alt="getChamp(activeGame.redBans[bIdx])!.name"
            />
            <span v-else-if="activeGame.redBans[bIdx] === 'none'" class="dr-ban-none"><svg class="dr-ban-none-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.5" /><path d="M4.2 11.8L11.8 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg></span>
            <template
              v-else-if="
                activeGame.currentStep?.side === 'red' &&
                activeGame.currentStep?.action === 'ban' &&
                activeGame.currentStep?.slot === bIdx &&
                redBanHoverId
              "
            >
              <img
                v-if="getChamp(redBanHoverId)"
                :src="getChamp(redBanHoverId)!.iconUrl"
                :alt="getChamp(redBanHoverId)!.name"
                class="hover-preview"
              />
              <span v-else-if="redBanHoverId === 'none'" class="dr-ban-none hover-preview"><svg class="dr-ban-none-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true"><circle cx="8" cy="8" r="5.5" stroke="currentColor" stroke-width="1.5" /><path d="M4.2 11.8L11.8 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" /></svg></span>
            </template>
          </div>
        </div>
      </footer>
    </div>

    <div v-else-if="accessDenied" class="dr-restricted-state">
      <div class="dr-restricted-card">
        <div class="dr-restricted-icon" aria-hidden="true">
          <svg width="26" height="26" viewBox="0 0 16 16" fill="none">
            <rect x="3.2" y="7.2" width="9.6" height="6.6" rx="1.6" stroke="currentColor" stroke-width="1.4" />
            <path d="M5.2 7.2V5.2C5.2 3.65 6.45 2.4 8 2.4C9.55 2.4 10.8 3.65 10.8 5.2V7.2" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" />
          </svg>
        </div>
        <span v-if="accessDenied.team1Name && accessDenied.team2Name" class="dr-restricted-match">
          {{ accessDenied.team1Name }} vs {{ accessDenied.team2Name }}
        </span>
        <h2>{{ t('championDrafter.room.restrictedTitle') }}</h2>
        <p>{{ t('championDrafter.room.restrictedDesc') }}</p>
        <div class="dr-restricted-actions">
          <router-link
            v-if="accessDenied.tournamentId"
            :to="`/tournaments/${accessDenied.tournamentId}/bracket`"
            class="dr-restricted-btn"
          >
            ← {{ t('championDrafter.room.restrictedBackBracket') }}
          </router-link>
          <router-link
            v-else
            to="/tournaments"
            class="dr-restricted-btn"
          >
            ← {{ t('championDrafter.room.restrictedBackTournaments') }}
          </router-link>
        </div>
      </div>
    </div>

    <DrafterJoinModal
      v-if="session"
      :open="isJoinModalOpen"
      :session="session"
      :is-busy="isBusy"
      :default-name="authStore.user?.username || ''"
      @claim="handleClaimSeat"
      @close="isJoinModalOpen = false"
    />
  </div>
</template>

<style scoped>
.drafter-room-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background: #09080f;
  color: var(--text-primary);
  display: flex;
  flex-direction: column;
}

.dr-arena {
  --dr-blue: #7aa9ec;
  --dr-blue-rgb: 74, 130, 214;
  --dr-red: #e07a7d;
  --dr-red-rgb: 201, 84, 88;
  --dr-emerald: #34c796;
  --dr-emerald-rgb: 52, 199, 150;
  --dr-muted: #7d8594;
  flex: 1;
  display: flex;
  flex-direction: column;
  padding: 14px 20px 18px;
  gap: 12px;
  max-width: 1680px;
  width: 100%;
  margin: 0 auto;
  box-sizing: border-box;
}

.dr-topbar {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 16px;
  padding: 10px 16px;
  border-radius: 13px;
  background: rgba(var(--bg-surface-rgb), 0.94);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.dr-side-header {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.dr-side-header.red {
  justify-content: flex-end;
}

.dr-team-title {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.dr-team-title.right {
  text-align: right;
}

.dr-team-title strong {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 19px;
  font-weight: 800;
}

.dr-team-title.right strong {
  justify-content: flex-end;
}

.dr-bot-tag {
  padding: 2px 6px;
  border-radius: 5px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.06em;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: #9aa3b2;
}

.dr-side-header.blue .dr-team-title strong {
  color: var(--dr-blue);
}

.dr-side-header.red .dr-team-title strong {
  color: var(--dr-red);
}

.dr-team-title span:last-child {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: var(--dr-muted);
}

.dr-ready-pill {
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.08em;
  background: rgba(var(--dr-emerald-rgb), 0.12);
  border: 1px solid rgba(var(--dr-emerald-rgb), 0.36);
  color: var(--dr-emerald);
}

.dr-center-status {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 7px;
}

.dr-match-eyebrow {
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: #9e97ad;
}

.dr-center-footer {
  margin-top: auto;
  padding-top: 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px 12px;
}

.dr-footer-status,
.dr-footer-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.dr-mode-pill {
  padding: 3px 8px;
  border-radius: 5px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.09em;
  background: rgba(255, 255, 255, 0.045);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: #9aa3b2;
  user-select: none;
}

.dr-bot-active-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 4px;
  font-size: 11px;
  font-weight: 600;
  color: #9aa3b2;
  user-select: none;
}

.dr-bot-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--dr-emerald);
  box-shadow: 0 0 6px rgba(var(--dr-emerald-rgb), 0.45);
}

.dr-tool-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  min-height: 32px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.055);
  color: #d8dce4;
  font-size: 12px;
  font-weight: 600;
  text-decoration: none;
  cursor: pointer;
  transition: transform 0.12s ease, border-color 0.15s ease, background 0.15s ease, color 0.15s ease;
}

.dr-tool-btn:hover:not(:disabled) {
  transform: translateY(-1px);
  border-color: rgba(255, 255, 255, 0.28);
  background: rgba(255, 255, 255, 0.1);
  color: #f3f5f8;
}

.dr-tool-btn:active:not(:disabled) {
  transform: translateY(1px);
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.3);
}

.dr-tool-btn:focus-visible {
  outline: 2px solid rgba(255, 255, 255, 0.4);
  outline-offset: 2px;
}

.dr-tool-btn:disabled {
  opacity: 0.55;
  cursor: default;
  transform: none;
}

.dr-tool-svg {
  width: 13px;
  height: 13px;
  flex-shrink: 0;
  display: block;
  opacity: 0.9;
}

.dr-tool-chevron {
  width: 12px;
  height: 12px;
  flex-shrink: 0;
  display: block;
  opacity: 0.6;
  transition: opacity 0.15s ease;
}

.dr-tool-btn.seat-btn:hover .dr-tool-chevron {
  opacity: 1;
}

.dr-tool-btn.copied {
  border-color: rgba(var(--dr-emerald-rgb), 0.42);
  background: rgba(var(--dr-emerald-rgb), 0.12);
  color: var(--dr-emerald);
}

.dr-tool-btn.bot-trigger {
  border-color: rgba(var(--dr-blue-rgb), 0.38);
  background: rgba(var(--dr-blue-rgb), 0.1);
  color: var(--dr-blue);
}

.dr-tool-btn.bot-trigger:hover:not(:disabled) {
  border-color: rgba(var(--dr-blue-rgb), 0.62);
  background: rgba(var(--dr-blue-rgb), 0.18);
  color: #c2dafc;
}

@media (max-width: 640px) {
  .dr-center-footer,
  .dr-footer-status,
  .dr-footer-actions {
    justify-content: center;
  }
}

.dr-turn-banner {
  display: flex;
  align-items: center;
  gap: 10px;
}

.dr-phase-tag {
  padding: 2px 8px;
  border-radius: 5px;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
}

.dr-phase-tag.ban {
  background: rgba(var(--dr-red-rgb), 0.14);
  border: 1px solid rgba(var(--dr-red-rgb), 0.3);
  color: var(--dr-red);
}

.dr-phase-tag.pick {
  background: rgba(var(--dr-emerald-rgb), 0.12);
  border: 1px solid rgba(var(--dr-emerald-rgb), 0.28);
  color: var(--dr-emerald);
}

.dr-turn-text {
  font-size: 13.5px;
  letter-spacing: 0.04em;
}

.dr-turn-text.blue {
  color: var(--dr-blue);
}

.dr-turn-text.red {
  color: var(--dr-red);
}

.dr-timer {
  padding: 2px 9px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.1);
  font-size: 13px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  color: #e6e9ef;
}

.dr-timer.urgent {
  background: rgba(var(--dr-red-rgb), 0.16);
  border-color: rgba(var(--dr-red-rgb), 0.38);
  color: var(--dr-red);
}

.dr-board {
  flex: 1;
  display: grid;
  grid-template-columns: 270px minmax(0, 1fr) 270px;
  gap: 16px;
  min-height: 520px;
}

.dr-picks-col {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.dr-pick-slot {
  position: relative;
  flex: 1;
  min-height: 94px;
  border-radius: 11px;
  background: rgba(17, 19, 25, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.08);
  overflow: hidden;
  transition: border-color 0.18s ease, background-color 0.18s ease;
}

.dr-pick-slot::before {
  content: '';
  position: absolute;
  top: 10px;
  bottom: 10px;
  width: 2px;
  z-index: 2;
  pointer-events: none;
  transition: width 0.16s ease, background-color 0.16s ease;
}

.dr-pick-slot.blue::before {
  left: 0;
  border-radius: 0 2px 2px 0;
  background: rgba(var(--dr-blue-rgb), 0.62);
}

.dr-pick-slot.red::before {
  right: 0;
  border-radius: 2px 0 0 2px;
  background: rgba(var(--dr-red-rgb), 0.62);
}

.dr-pick-slot.active.blue {
  border-color: rgba(var(--dr-blue-rgb), 0.52);
  background: rgba(var(--dr-blue-rgb), 0.05);
}

.dr-pick-slot.active.blue::before {
  width: 3px;
  background: var(--dr-blue);
}

.dr-pick-slot.active.red {
  border-color: rgba(var(--dr-red-rgb), 0.52);
  background: rgba(var(--dr-red-rgb), 0.05);
}

.dr-pick-slot.active.red::before {
  width: 3px;
  background: var(--dr-red);
}

.dr-pick-splash {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center 22%;
  filter: brightness(0.76);
}

.dr-pick-splash.hover-preview {
  filter: grayscale(1) brightness(0.55);
  opacity: 0.86;
}

.dr-pick-overlay {
  position: relative;
  z-index: 1;
  height: 100%;
  padding: 10px 14px;
  display: flex;
  flex-direction: column;
  justify-content: flex-end;
  background: linear-gradient(180deg, transparent 25%, rgba(8, 7, 14, 0.88) 100%);
}

.dr-pick-overlay.right {
  align-items: flex-end;
}

.dr-pick-idx {
  font-size: 10.5px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.dr-pick-overlay strong {
  font-size: 15px;
  font-weight: 800;
  color: var(--text-primary);
}

.dr-empty-slot {
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
}

.dr-slot-num {
  font-size: 14px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: rgba(255, 255, 255, 0.14);
}

.dr-center-col {
  position: relative;
  display: flex;
  flex-direction: column;
  border-radius: 14px;
  background: rgba(15, 13, 23, 0.94);
  border: 1px solid rgba(255, 255, 255, 0.08);
  padding: 14px;
  min-height: 0;
}

.dr-center-toolbar {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding-bottom: 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.dr-game-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.dr-game-tab {
  padding: 5px 12px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.09);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-muted);
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.dr-game-tab.active {
  background: rgba(255, 255, 255, 0.095);
  border-color: rgba(255, 255, 255, 0.26);
  color: #f3f5f8;
}

.dr-game-tab.done:not(.active) {
  color: rgba(52, 199, 150, 0.85);
  border-color: rgba(var(--dr-emerald-rgb), 0.22);
  background: rgba(var(--dr-emerald-rgb), 0.045);
}

.dr-filter-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.dr-roles {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}

.dr-role-btn {
  padding: 5px 10px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-muted);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.dr-role-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.15);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
}

.dr-search {
  min-width: 190px;
  height: 32px;
  padding: 0 11px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(8, 7, 13, 0.9);
  color: var(--text-primary);
  font-size: 12.5px;
}

.dr-search:focus {
  outline: none;
  border-color: var(--accent-secondary);
}

.dr-stage-overlay {
  position: absolute;
  inset: 96px 14px 14px;
  z-index: 5;
  border-radius: 11px;
  background: rgba(var(--bg-deep-rgb), 0.88);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.dr-stage-card {
  max-width: 440px;
  text-align: center;
  padding: 24px;
  border-radius: 14px;
  background: #141220;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.3);
}

.dr-stage-card h3 {
  margin: 0 0 8px;
  font-size: 19px;
}

.dr-stage-card p {
  margin: 0 0 18px;
  font-size: 13px;
  color: var(--text-muted);
}

.dr-side-choice-btns {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.dr-side-btn {
  padding: 11px 16px;
  border-radius: 9px;
  font-size: 13.5px;
  font-weight: 700;
  cursor: pointer;
}

.dr-side-btn.blue {
  background: rgba(56, 189, 248, 0.16);
  border: 1px solid rgba(56, 189, 248, 0.45);
  color: #7dd3fc;
}

.dr-side-btn.red {
  background: rgba(244, 63, 94, 0.16);
  border: 1px solid rgba(244, 63, 94, 0.45);
  color: #fda4af;
}

.dr-champ-grid {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 12px 4px 20px 0;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
  gap: 10px 8px;
  align-content: start;
  -webkit-mask-image: linear-gradient(to bottom, #000 calc(100% - 20px), transparent 100%);
  mask-image: linear-gradient(to bottom, #000 calc(100% - 20px), transparent 100%);
}

.dr-champ-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 3px;
  border: 0;
  border-radius: 9px;
  background: transparent;
  color: #d7d2e2;
  cursor: pointer;
  transition: transform 0.12s ease;
}

.dr-champ-cell:not(:disabled):hover {
  transform: translateY(-2px);
}

.dr-champ-cell:disabled {
  cursor: default;
}

.dr-champ-img {
  position: relative;
  width: 60px;
  height: 60px;
  border-radius: 9px;
  overflow: hidden;
  border: 1.5px solid rgba(255, 255, 255, 0.12);
}

.dr-champ-img img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.none-box {
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.04);
  font-size: 22px;
  color: var(--text-muted);
}

.dr-champ-cell.selected .dr-champ-img {
  border-color: var(--accent-secondary);
  box-shadow: 0 0 14px rgba(var(--accent-secondary-rgb), 0.55);
}

.dr-champ-cell.unavailable img {
  filter: grayscale(0.95) brightness(0.32);
}

.dr-champ-cell.fearless .dr-champ-img {
  border-color: rgba(245, 158, 11, 0.45);
}

.dr-lock-badge {
  position: absolute;
  top: 3px;
  right: 3px;
  padding: 1px 4px;
  border-radius: 4px;
  font-size: 9px;
  font-weight: 800;
  background: rgba(245, 158, 11, 0.9);
  color: #110f19;
}

.dr-champ-cell > span {
  font-size: 11px;
  font-weight: 600;
  max-width: 68px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.dr-bottom-bar {
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  align-items: center;
  gap: 16px;
  padding: 10px 16px;
  border-radius: 13px;
  background: rgba(var(--bg-surface-rgb), 0.94);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.dr-bans-row {
  display: flex;
  gap: 8px;
}

.dr-bans-row.red {
  justify-content: flex-end;
}

.dr-ban-slot {
  width: 44px;
  height: 44px;
  border-radius: 8px;
  background: rgba(var(--bg-deep-rgb), 0.9);
  border: 1px solid rgba(255, 255, 255, 0.1);
  overflow: hidden;
  display: flex;
  align-items: center;
  justify-content: center;
}

.dr-ban-slot.active {
  background: rgba(148, 163, 184, 0.16);
  border-color: rgba(203, 213, 225, 0.42);
  box-shadow: none;
}

.dr-ban-slot img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  filter: grayscale(0.45);
}

.dr-ban-none {
  font-size: 16px;
  color: #7d778c;
}

.dr-action-center {
  min-width: 240px;
  display: flex;
  justify-content: center;
}

.dr-primary-cta {
  min-width: 220px;
  height: 42px;
  padding: 0 22px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.22);
  background: rgba(255, 255, 255, 0.08);
  color: #eef1f6;
  font-size: 14px;
  font-weight: 700;
  cursor: pointer;
  transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.dr-primary-cta:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.13);
  border-color: rgba(255, 255, 255, 0.36);
}

.dr-primary-cta.pick {
  background: rgba(var(--dr-emerald-rgb), 0.16);
  border-color: rgba(var(--dr-emerald-rgb), 0.52);
  color: #a7f3d0;
}

.dr-primary-cta.pick:hover:not(:disabled) {
  background: rgba(var(--dr-emerald-rgb), 0.24);
  border-color: rgba(var(--dr-emerald-rgb), 0.72);
  color: #d1fae5;
}

.dr-primary-cta.ban {
  background: rgba(var(--dr-red-rgb), 0.18);
  border-color: rgba(var(--dr-red-rgb), 0.55);
  color: #f6b6b8;
}

.dr-primary-cta.ban:hover:not(:disabled) {
  background: rgba(var(--dr-red-rgb), 0.26);
  border-color: rgba(var(--dr-red-rgb), 0.76);
  color: #fde2e3;
}

.dr-primary-cta.ready {
  background: rgba(var(--dr-emerald-rgb), 0.12);
  border-color: rgba(var(--dr-emerald-rgb), 0.42);
  color: var(--dr-emerald);
}

.dr-primary-cta.ready:hover:not(:disabled) {
  background: rgba(var(--dr-emerald-rgb), 0.19);
  border-color: rgba(var(--dr-emerald-rgb), 0.62);
}

.dr-primary-cta:disabled,
.dr-primary-cta.ban:disabled,
.dr-primary-cta.pick:disabled {
  background: rgba(255, 255, 255, 0.025);
  border-color: rgba(255, 255, 255, 0.1);
  color: var(--dr-muted);
  opacity: 1;
  cursor: not-allowed;
}

.dr-action-hint {
  font-size: 12.5px;
  font-weight: 600;
  color: #8f899e;
}

@media (max-width: 1120px) {
  .dr-board {
    grid-template-columns: 1fr;
  }
  .dr-picks-col {
    flex-direction: row;
  }
  .dr-bottom-bar {
    grid-template-columns: 1fr;
    justify-items: center;
  }
}

.dr-champ-grid {
  scrollbar-width: thin;
  scrollbar-color: rgba(255, 255, 255, 0.22) transparent;
}

.dr-tab-svg {
  width: 12px;
  height: 12px;
  flex-shrink: 0;
  display: block;
  opacity: 0.9;
}

.dr-tab-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--dr-emerald);
  box-shadow: 0 0 5px rgba(var(--dr-emerald-rgb), 0.45);
}

.dr-game-tab.locked {
  opacity: 0.52;
}

.dr-prep-card {
  width: min(600px, 100%);
  max-height: 100%;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.dr-prep-matchup {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
  align-items: center;
  gap: 10px;
}

.dr-prep-team {
  padding: 12px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.03);
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 5px;
  text-align: center;
}

.dr-prep-team.blue {
  border-top: 2px solid rgba(56, 189, 248, 0.65);
}

.dr-prep-team.red {
  border-top: 2px solid rgba(244, 63, 94, 0.65);
}

.dr-prep-team.ready {
  border-color: rgba(16, 185, 129, 0.5);
  background: rgba(16, 185, 129, 0.07);
}

.dr-prep-side {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  color: var(--text-muted);
}

.dr-prep-team strong {
  font-size: 14px;
  color: var(--text-primary);
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.dr-prep-status {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-muted);
}

.dr-prep-status.on {
  background: rgba(16, 185, 129, 0.18);
  color: #6ee7b7;
}

.dr-prep-swap-btn {
  padding: 8px 11px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.16);
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-primary);
  font-size: 11.5px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.dr-prep-swap-btn:hover:not(:disabled) {
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
  background: rgba(var(--accent-secondary-rgb), 0.14);
}

.dr-prep-swap-btn:disabled {
  opacity: 0.5;
  cursor: default;
}

.dr-prep-vs {
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.1em;
  color: var(--text-muted);
}

.dr-prep-locks {
  padding: 10px 12px;
  border-radius: 10px;
  background: rgba(245, 158, 11, 0.07);
  border: 1px solid rgba(245, 158, 11, 0.25);
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.dr-prep-locks-title {
  font-size: 11px;
  font-weight: 700;
  color: #fcd34d;
  text-align: center;
}

.dr-prep-lock-group {
  display: grid;
  grid-template-columns: 58px minmax(0, 1fr);
  align-items: center;
  gap: 10px;
}

.dr-prep-lock-game {
  font-size: 11px;
  font-weight: 700;
  color: rgba(252, 211, 77, 0.9);
  white-space: nowrap;
}

.dr-prep-locks-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-start;
  gap: 5px;
}

.dr-prep-locks-row img {
  width: 32px;
  height: 32px;
  border-radius: 6px;
  object-fit: cover;
  border: 1px solid rgba(245, 158, 11, 0.45);
}

.dr-prep-actions {
  display: flex;
  justify-content: center;
}

.dr-prep-jump-btn {
  align-self: center;
  padding: 9px 16px;
  border-radius: 8px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: var(--text-primary);
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}

.dr-api-error {
  margin: 0;
  font-size: 12px;
  font-weight: 600;
  color: #fda4af;
  text-align: center;
}

@media (max-width: 640px) {
  .dr-prep-matchup {
    grid-template-columns: 1fr;
  }
}

.dr-pick-overlay.hover-preview strong {
  color: rgba(226, 232, 240, 0.78);
}

.dr-ban-slot img.hover-preview {
  width: 100%;
  height: 100%;
  object-fit: cover;
  filter: grayscale(1) brightness(0.62);
  opacity: 0.78;
}

.dr-ban-none.hover-preview {
  color: rgba(226, 232, 240, 0.65);
}

@media (max-width: 640px) {
  .dr-prep-lock-group {
    grid-template-columns: 1fr;
    gap: 5px;
  }
}

.dr-ui-svg {
  width: 14px;
  height: 14px;
  flex-shrink: 0;
  display: block;
}

.dr-btn-icon-wrap {
  display: inline-flex;
  align-items: center;
}

.dr-game-tab,
.dr-icon-btn,
.dr-prep-swap-btn,
.dr-prep-jump-btn,
.dr-primary-cta {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
}

.dr-game-tab {
  gap: 5px;
}

.dr-none-svg {
  width: 22px;
  height: 22px;
  display: block;
}

.dr-ban-none {
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.dr-ban-none-svg {
  width: 18px;
  height: 18px;
  display: block;
}

@media (min-width: 1121px) {
  .dr-center-col {
    contain: size;
  }
}

@media (max-width: 1120px) {
  .dr-champ-grid {
    max-height: 420px;
  }
}

.dr-restricted-state {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 40px 20px;
}

.dr-restricted-card {
  width: min(460px, 100%);
  padding: 28px 26px;
  border-radius: 14px;
  background: rgba(var(--bg-deep-rgb), 0.92);
  border: 1px solid rgba(255, 255, 255, 0.12);
  text-align: center;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
}

.dr-restricted-icon {
  width: 48px;
  height: 48px;
  border-radius: 12px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(var(--accent-primary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.34);
  color: var(--accent-primary);
  margin-bottom: 4px;
}

.dr-restricted-match {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.dr-restricted-card h2 {
  margin: 0;
  font-size: 18px;
  font-weight: 800;
  color: var(--text-primary);
}

.dr-restricted-card p {
  margin: 0;
  font-size: 13px;
  line-height: 1.5;
  color: var(--text-secondary);
}

.dr-restricted-actions {
  margin-top: 8px;
}

.dr-restricted-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 9px 16px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.16);
  background: rgba(255, 255, 255, 0.05);
  color: var(--text-primary);
  font-size: 12.5px;
  font-weight: 700;
  text-decoration: none;
}

.dr-restricted-btn:hover {
  border-color: rgba(var(--accent-primary-rgb), 0.55);
  background: rgba(var(--accent-primary-rgb), 0.14);
}

/* mobile-responsive: drafter room topbar & overlay */
@media (max-width: 860px) {
  .dr-stage-overlay {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(var(--bg-deep-rgb), 0.96);
  }
}

@media (max-width: 640px) {
  .dr-arena {
    padding: 10px 10px 20px;
    gap: 10px;
  }

  .dr-topbar {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    grid-template-areas:
      "status status"
      "blue red";
    align-items: start;
    gap: 10px 12px;
    padding: 10px 12px;
  }

  .dr-center-status {
    grid-area: status;
    width: 100%;
    text-align: center;
    gap: 4px;
  }

  .dr-turn-banner {
    flex-wrap: wrap;
    justify-content: center;
    gap: 6px 8px;
    text-align: center;
  }

  .dr-side-header.blue {
    grid-area: blue;
    flex-direction: column;
    align-items: flex-start;
    gap: 5px;
  }

  .dr-side-header.red {
    grid-area: red;
    flex-direction: column-reverse;
    align-items: flex-end;
    gap: 5px;
  }

  .dr-team-title {
    max-width: 100%;
  }

  .dr-team-title strong {
    font-size: 14.5px;
    line-height: 1.2;
    flex-wrap: wrap;
    row-gap: 3px;
    overflow-wrap: anywhere;
  }

  .dr-team-title span:last-child {
    font-size: 9.5px;
    letter-spacing: 0.08em;
  }

  .dr-ready-pill {
    flex-shrink: 0;
    padding: 2px 8px;
    font-size: 10px;
  }

  .dr-center-col {
    padding: 10px;
  }

  .dr-center-toolbar {
    gap: 8px;
    padding-bottom: 10px;
  }

  .dr-filter-bar {
    gap: 8px;
  }

  .dr-roles {
    width: 100%;
    max-width: 100%;
    flex-wrap: nowrap;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
  }

  .dr-roles::-webkit-scrollbar {
    display: none;
  }

  .dr-role-btn {
    flex: 0 0 auto;
    white-space: nowrap;
    padding: 5px 9px;
    font-size: 11.5px;
  }

  .dr-search {
    min-width: 0;
    width: 100%;
    box-sizing: border-box;
  }

  .dr-stage-overlay {
    position: relative;
    inset: auto;
    padding: 0;
    margin: 10px 0 12px;
    background: transparent;
    align-items: stretch;
  }

  .dr-center-col:has(> .dr-stage-overlay) .dr-filter-bar,
  .dr-stage-overlay ~ .dr-champ-grid {
    display: none;
  }

  .dr-stage-card {
    width: 100%;
    max-width: none;
    max-height: none;
    overflow-y: visible;
    padding: 16px 14px;
    box-sizing: border-box;
  }

  .dr-stage-card h3 {
    font-size: 17px;
  }

  .dr-stage-card p {
    margin-bottom: 12px;
    font-size: 12.5px;
  }

  .dr-prep-card {
    gap: 10px;
  }

  .dr-prep-team {
    padding: 10px 12px;
  }

  .dr-prep-team strong {
    flex-wrap: wrap;
    justify-content: center;
    overflow-wrap: anywhere;
  }
}

/* mobile-responsive: drafter board, picks & bans */
@media (max-width: 860px) {
  .dr-champ-grid {
    -webkit-mask-image: none;
    mask-image: none;
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
  }

  .dr-pick-splash {
    filter: none;
    opacity: 0.72;
  }

  .dr-pick-splash.hover-preview {
    filter: none;
    opacity: 0.4;
  }

  .dr-champ-cell.unavailable img {
    filter: none;
    opacity: 0.28;
  }

  .dr-ban-slot img {
    filter: none;
    opacity: 0.78;
  }

  .dr-ban-slot img.hover-preview {
    filter: none;
    opacity: 0.45;
  }
}

@media (max-width: 640px) {
  .dr-turn-text {
    font-size: 12.5px;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .dr-turn-banner.lobby {
    font-size: 12px;
    line-height: 1.3;
  }

  .dr-board {
    gap: 10px;
    min-height: 0;
  }

  .dr-picks-col {
    gap: 6px;
    min-width: 0;
  }

  .dr-pick-slot {
    min-width: 0;
    min-height: 70px;
    border-radius: 9px;
  }

  .dr-pick-overlay,
  .dr-pick-overlay.right {
    padding: 6px 5px;
    align-items: center;
    text-align: center;
  }

  .dr-pick-idx {
    font-size: 9px;
    line-height: 1.1;
  }

  .dr-pick-overlay strong {
    max-width: 100%;
    font-size: 10.5px;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .dr-slot-num {
    font-size: 12px;
  }

  .dr-champ-grid {
    max-height: min(420px, 50vh);
    max-height: min(420px, 50dvh);
    padding: 10px 2px 12px 0;
    gap: 8px 6px;
  }

  .dr-bottom-bar {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    grid-template-areas:
      "blue-bans red-bans"
      "action action";
    gap: 10px 12px;
    padding: 10px;
    justify-items: stretch;
  }

  .dr-bans-row {
    gap: 4px;
    min-width: 0;
  }

  .dr-bans-row.blue {
    grid-area: blue-bans;
    justify-content: flex-start;
  }

  .dr-bans-row.red {
    grid-area: red-bans;
    justify-content: flex-end;
  }

  .dr-ban-slot {
    flex: 1 1 0;
    min-width: 0;
    width: auto;
    height: auto;
    aspect-ratio: 1;
    max-width: 40px;
    border-radius: 6px;
  }

  .dr-bans-row.blue .dr-ban-slot {
    border-bottom: 2px solid rgba(var(--dr-blue-rgb), 0.45);
  }

  .dr-bans-row.red .dr-ban-slot {
    border-bottom: 2px solid rgba(var(--dr-red-rgb), 0.45);
  }

  .dr-bans-row.blue .dr-ban-slot.active {
    border-color: rgba(var(--dr-blue-rgb), 0.78);
  }

  .dr-bans-row.red .dr-ban-slot.active {
    border-color: rgba(var(--dr-red-rgb), 0.78);
  }

  .dr-action-center {
    grid-area: action;
    width: 100%;
    min-width: 0;
    text-align: center;
  }

  .dr-primary-cta {
    width: 100%;
    min-width: 0;
  }
}

/* mobile-responsive: drafter sticky bar & 5-col grid */
@media (max-width: 640px) {
  .dr-champ-grid {
    grid-template-columns: repeat(5, minmax(0, 1fr));
    max-height: min(360px, 44vh);
    max-height: min(360px, 44dvh);
    gap: 8px 4px;
    padding: 10px 2px 10px 0;
  }

  .dr-champ-cell {
    min-width: 0;
    padding: 2px;
  }

  .dr-champ-img {
    width: 100%;
    max-width: 58px;
    height: auto;
    aspect-ratio: 1;
  }

  .dr-champ-cell > span {
    max-width: 100%;
    font-size: 10px;
    line-height: 1.2;
  }

  .dr-center-footer {
    margin-top: 8px;
    padding-top: 10px;
    border-top-color: rgba(255, 255, 255, 0.12);
  }

  .dr-bottom-bar {
    position: sticky;
    bottom: 0;
    z-index: 20;
    background: rgba(var(--bg-surface-rgb), 0.98);
    border-top-color: rgba(255, 255, 255, 0.14);
    padding: 10px 10px calc(10px + env(safe-area-inset-bottom, 0px));
  }

  .dr-arena:has(.dr-stage-overlay) .dr-bottom-bar {
    position: static;
  }

  .dr-bans-row.blue .dr-ban-slot {
    border-bottom-color: rgba(var(--dr-blue-rgb), 0.6);
  }

  .dr-bans-row.red .dr-ban-slot {
    border-bottom-color: rgba(var(--dr-red-rgb), 0.6);
  }
}

/* mobile-responsive: drafter stacked picks top */
@media (max-width: 640px) {
  .dr-arena {
    padding: 8px 10px 14px;
    gap: 8px;
  }

  .dr-topbar {
    padding: 8px 12px;
    gap: 6px 12px;
  }

  .dr-board {
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
  }

  .dr-picks-col.blue {
    order: 1;
  }

  .dr-picks-col.red {
    order: 2;
  }

  .dr-center-col {
    order: 3;
    margin-top: 2px;
  }

  .dr-picks-col {
    gap: 5px;
  }

  .dr-pick-slot {
    height: 50px;
    min-height: 50px;
    border-radius: 8px;
  }

  .dr-pick-slot.blue::before,
  .dr-pick-slot.red::before {
    top: 0;
    bottom: auto;
    left: 6px;
    right: 6px;
    width: auto;
    height: 2px;
    border-radius: 0 0 2px 2px;
  }

  .dr-pick-slot.active.blue::before,
  .dr-pick-slot.active.red::before {
    width: auto;
    height: 3px;
  }

  .dr-pick-overlay,
  .dr-pick-overlay.right {
    padding: 5px 4px;
  }

  .dr-slot-num {
    font-size: 11px;
  }

  .dr-champ-grid {
    max-height: min(320px, 38vh);
    max-height: min(320px, 38dvh);
  }
}
</style>
