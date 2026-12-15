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

const filteredChampions = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return catalog.value.filter((champ) => {
    if (selectedRole.value !== 'all' && !champ.roles.includes(selectedRole.value)) {
      return false
    }
    if (q && !champ.name.toLowerCase().includes(q) && !champ.id.toLowerCase().includes(q)) {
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
    if (!res.ok) return
    const data = (await res.json()) as DrafterSession
    session.value = data

    if (!hasPromptedJoin.value) {
      hasPromptedJoin.value = true
      const inProgressGame = data.games.find((g) => g.status === 'in_progress')
      if (inProgressGame) {
        activeGameNumber.value = inProgressGame.gameNumber
      }
      if (!data.myTeam && data.status !== 'completed') {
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

async function triggerBotStep(expectedStepKey: string) {
  const g = activeGame.value
  if (!g || !isBotTurn.value || !authStore.isAdmin) return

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
    } else if (botActionStepKey.value === expectedStepKey) {
      botActionStepKey.value = ''
    }
  } catch {
    if (botActionStepKey.value === expectedStepKey) {
      botActionStepKey.value = ''
    }
  }
}

watch(
  [isBotTurn, () => activeGame.value?.gameNumber, () => activeGame.value?.currentStep?.index],
  ([botTurn, gameNum, stepIdx]) => {
    if (!botTurn || !authStore.isAdmin || gameNum === undefined || stepIdx === undefined) {
      return
    }

    const stepKey = `${gameNum}-${stepIdx}`
    if (botActionStepKey.value === stepKey) {
      return
    }
    botActionStepKey.value = stepKey

    if (botTurnTimer !== null) {
      window.clearTimeout(botTurnTimer)
    }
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

watch(
  () => activeGame.value?.currentStep?.index,
  () => {
    selectedChampionId.value = null
  },
)

onMounted(async () => {
  try {
    const data = await loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en')
    catalog.value = data.champions
    catalogById.value = data.byId
  } catch {
    // Catalog load failed
  }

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
            <span>{{ t('championDrafter.room.waitingForDrafters') }}</span>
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
              <div class="dr-pick-overlay">
                <span class="dr-pick-idx">B{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.blueHover)!.name }}...</strong>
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
                }"
                @click="activeGameNumber = g.gameNumber"
              >
                {{ t('championDrafter.room.gameTab', { num: g.gameNumber }) }}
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
              <div class="dr-champ-img none-box">∅</div>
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
            <span class="dr-mode-pill">{{ session.mode.toUpperCase() }}</span>

            <button type="button" class="dr-tool-btn" @click="copyShareLink">
              {{ linkCopied ? t('championDrafter.room.linkCopied') : t('championDrafter.room.copyLink') }}
            </button>

            <button type="button" class="dr-tool-btn" @click="isJoinModalOpen = true">
              {{
                session.myTeam
                  ? t('championDrafter.room.youDraftingBadge', {
                      team: session.myTeam === 'team1' ? session.team1Name : session.team2Name,
                    })
                  : t('championDrafter.room.spectatingBadge')
              }}
            </button>

            <button
              v-if="authStore.isAdmin && !session.hasBot && session.status !== 'completed'"
              type="button"
              class="dr-tool-btn bot-trigger"
              :disabled="isBusy"
              @click="handleAttachBot"
            >
              {{ t('championDrafter.room.addBotBtn') }}
            </button>

            <span v-else-if="session.hasBot" class="dr-bot-active-pill">
              {{ t('championDrafter.room.botActiveBadge') }}
            </span>

            <button
              v-if="
                session.myTeam &&
                (activeGame.status === 'waiting_ready' || activeGame.status === 'side_select')
              "
              type="button"
              class="dr-tool-btn"
              :disabled="isBusy"
              @click="handleSwapSides"
            >
              ⇄ {{ t('championDrafter.room.swapSides') }}
            </button>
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
              <div class="dr-pick-overlay right">
                <span class="dr-pick-idx">R{{ slotIdx + 1 }}</span>
                <strong>{{ getChamp(activeGame.redHover)!.name }}...</strong>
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
            <span v-else-if="activeGame.blueBans[bIdx] === 'none'" class="dr-ban-none">∅</span>
          </div>
        </div>

        <div class="dr-action-center">
          <template v-if="activeGame.status === 'waiting_ready'">
            <button
              v-if="session.myTeam"
              type="button"
              class="dr-primary-cta"
              :class="{ ready: isMyReady }"
              :disabled="isBusy"
              @click="handleToggleReady"
            >
              {{
                isMyReady
                  ? t('championDrafter.room.readyActiveBtn')
                  : t('championDrafter.room.readyBtn')
              }}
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
              {{
                t('championDrafter.room.nextGameBtn', {
                  num: nextIncompleteGame.gameNumber,
                })
              }}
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
            <span v-else-if="activeGame.redBans[bIdx] === 'none'" class="dr-ban-none">∅</span>
          </div>
        </div>
      </footer>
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
  grid-template-columns: 1fr auto 1fr;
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
}

.dr-side-header.red {
  justify-content: flex-end;
}

.dr-team-title {
  display: flex;
  flex-direction: column;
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
  font-weight: 800;
  letter-spacing: 0.06em;
  background: rgba(56, 189, 248, 0.2);
  border: 1px solid rgba(56, 189, 248, 0.45);
  color: #7dd3fc;
}

.dr-side-header.blue .dr-team-title strong {
  color: #7dd3fc;
}

.dr-side-header.red .dr-team-title strong {
  color: #fda4af;
}

.dr-team-title span:last-child {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: #8f899e;
}

.dr-ready-pill {
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  background: rgba(52, 211, 153, 0.18);
  border: 1px solid rgba(52, 211, 153, 0.45);
  color: #34d399;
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
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.07);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 8px;
}

.dr-mode-pill {
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: var(--accent-secondary);
}

.dr-tool-btn {
  padding: 4px 10px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.11);
  background: rgba(255, 255, 255, 0.04);
  color: #c5bfd1;
  font-size: 11.5px;
  font-weight: 600;
  text-decoration: none;
  cursor: pointer;
  transition: all 0.15s ease;
}

.dr-tool-btn:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
}

.dr-tool-btn.bot-trigger {
  border-color: rgba(56, 189, 248, 0.45);
  background: rgba(56, 189, 248, 0.14);
  color: #7dd3fc;
}

.dr-tool-btn.bot-trigger:hover {
  background: rgba(56, 189, 248, 0.25);
  color: var(--text-primary);
}

.dr-bot-active-pill {
  padding: 4px 10px;
  border-radius: 7px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(56, 189, 248, 0.12);
  border: 1px solid rgba(56, 189, 248, 0.32);
  color: #7dd3fc;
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
  background: rgba(var(--accent-primary-rgb), 0.2);
  color: #fda4af;
}

.dr-phase-tag.pick {
  background: rgba(52, 211, 153, 0.18);
  color: #6ee7b7;
}

.dr-turn-text {
  font-size: 13.5px;
  letter-spacing: 0.04em;
}

.dr-turn-text.blue {
  color: #7dd3fc;
}

.dr-turn-text.red {
  color: #fda4af;
}

.dr-timer {
  padding: 2px 9px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.08);
  font-size: 13px;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  color: var(--text-primary);
}

.dr-timer.urgent {
  background: rgba(var(--accent-primary-rgb), 0.3);
  color: #fda4af;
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
  background: rgba(18, 16, 28, 0.92);
  border: 1px solid rgba(255, 255, 255, 0.08);
  overflow: hidden;
  transition: border-color 0.18s ease, box-shadow 0.18s ease;
}

.dr-pick-slot.blue {
  border-left: 3px solid rgba(56, 189, 248, 0.55);
}

.dr-pick-slot.red {
  border-right: 3px solid rgba(244, 63, 94, 0.55);
}

.dr-pick-slot.active.blue {
  border-color: #38bdf8;
  box-shadow: 0 0 18px rgba(56, 189, 248, 0.28);
}

.dr-pick-slot.active.red {
  border-color: var(--accent-primary-hover);
  box-shadow: 0 0 18px rgba(244, 63, 94, 0.28);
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
  filter: brightness(0.45) saturate(0.7);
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
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.dr-game-tab.done:not(.active) {
  color: #6ee7b7;
  border-color: rgba(52, 211, 153, 0.25);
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
  max-height: 405px;
  overflow-y: auto;
  padding-top: 12px;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(72px, 1fr));
  gap: 10px 8px;
  align-content: start;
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
  border-color: var(--accent-primary);
  box-shadow: 0 0 12px rgba(var(--accent-primary-rgb), 0.35);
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
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.55);
  background: linear-gradient(135deg, var(--accent-secondary), #b89d76);
  color: #0e0c15;
  font-size: 14px;
  font-weight: 800;
  cursor: pointer;
  transition: all 0.16s ease;
}

.dr-primary-cta.ban {
  background: linear-gradient(135deg, var(--accent-primary), var(--accent-primary-deep));
  border-color: #fb7185;
  color: #fff;
}

.dr-primary-cta.ready {
  background: rgba(52, 211, 153, 0.2);
  border-color: #34d399;
  color: #34d399;
}

.dr-primary-cta:disabled {
  opacity: 0.45;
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
</style>
