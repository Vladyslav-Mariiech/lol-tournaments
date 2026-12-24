<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { resolveApiError } from '@/utils/apiError'
import BracketMatchCard from '@/components/bracket/BracketMatchCard.vue'
import BracketReportModal from '@/components/bracket/BracketReportModal.vue'
import type {
  BracketFormat,
  BracketMatch,
  BracketState,
  BracketTeamCard,
  SeedingMode,
} from '@/types/bracket'

const route = useRoute()
const router = useRouter()
const { t, te } = useI18n({ useScope: 'global' })
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const tournamentId = Number(route.params.id || 1)
const wsEntry = computed(() => workspaceStore.ensure(tournamentId))

const state = computed<BracketState | null>({
  get: () => wsEntry.value.bracketState,
  set: (next) => workspaceStore.setBracketState(tournamentId, next),
})

const isLoading = computed(() => state.value === null)
const isBusy = ref(false)
const errorMsg = ref('')
const modalErrorMsg = ref('')
const selectedMatch = ref<BracketMatch | null>(null)
const highlightedTeamId = ref<number | null>(null)
const stageFilter = ref<'all' | 'winners' | 'losers'>('all')
const confirmReset = ref(false)

const formatDraft = ref<BracketFormat>('single_elimination')
const thirdPlaceDraft = ref<boolean>(false)
const defaultBestOfDraft = ref<1 | 3 | 5>(1)
const finalBestOfDraft = ref<1 | 3 | 5>(3)
const localSeededTeams = ref<BracketTeamCard[]>([])

watch(
  () => state.value,
  (s) => {
    if (!s) return
    if (s.bracket) {
      formatDraft.value = s.bracket.format
      thirdPlaceDraft.value = s.bracket.thirdPlaceMatch
    }
    localSeededTeams.value = [...s.seededTeams]
  },
  { immediate: true },
)

const activeSelectedMatch = computed<BracketMatch | null>(() => {
  if (!selectedMatch.value) return null
  return (
    state.value?.matches.find((m) => m.id === selectedMatch.value?.id) ??
    selectedMatch.value
  )
})

async function openMatchDrafter(
  payload: BracketMatch | { match: BracketMatch; mode?: 'normal' | 'fearless' | 'ironman' },
) {
  if (isBusy.value) return
  const match = 'match' in payload ? payload.match : payload
  const mode = 'match' in payload ? payload.mode : undefined

  errorMsg.value = ''
  if (match.drafter && !match.drafter.restricted && !mode) {
    workspaceStore.rememberDrafterTournament(match.drafter.slug, tournamentId)
    await router.push(`/drafter/${match.drafter.slug}`)
    return
  }

  isBusy.value = true
  try {
    const res = await fetch(
      `/api/tournaments/${tournamentId}/bracket/matches/${match.id}/drafter`,
      {
        method: 'POST',
        credentials: 'include',
        headers: mode ? { 'Content-Type': 'application/json' } : undefined,
        body: mode ? JSON.stringify({ mode }) : undefined,
      },
    )
    const data = (await res.json()) as { slug?: string; error?: string }
    if (!res.ok || !data.slug) {
      const code = data.error || ''
      if (code === 'DRAFTER_ACCESS_DENIED') {
        errorMsg.value = t('bracket.errors.drafterAccessDenied')
      } else if (code === 'DRAFTER_SESSION_NOT_FOUND') {
        errorMsg.value = t('bracket.errors.drafterNotFound')
      } else if (code === 'DRAFTER_SEAT_FORBIDDEN') {
        errorMsg.value = t('bracket.errors.drafterSeatForbidden')
      } else {
        errorMsg.value = code || 'Failed to open champion drafter'
      }
      return
    }
    workspaceStore.rememberDrafterTournament(data.slug, tournamentId)
    await router.push(`/drafter/${data.slug}`)
  } catch {
    errorMsg.value = 'Network error'
  } finally {
    isBusy.value = false
  }
}

const myTeamId = computed<number | null>(() => {
  const uid = authStore.user?.id
  if (!uid || !state.value) return null
  for (const team of state.value.seededTeams) {
    if (team.roster.some((m) => m.userId === uid)) {
      return team.id
    }
  }
  return null
})

function buildStandardSeedOrder(bracketSize: number): number[] {
  let order = [1, 2]
  while (order.length < bracketSize) {
    const nextSum = order.length * 2 + 1
    const expanded: number[] = []
    for (const seed of order) {
      expanded.push(seed)
      expanded.push(nextSum - seed)
    }
    order = expanded
  }
  return order
}

const roundOnePreview = computed(() => {
  const teams = localSeededTeams.value
  const n = teams.length
  if (n < 2) return []
  let size = 2
  while (size < n) size *= 2
  const order = buildStandardSeedOrder(size)
  const pairs: Array<{
    matchNum: number
    seedA: number
    teamA: BracketTeamCard | null
    seedB: number
    teamB: BracketTeamCard | null
    isBye: boolean
  }> = []

  for (let i = 0; i < size / 2; i++) {
    const sA = order[i * 2]!
    const sB = order[i * 2 + 1]!
    const tA = sA <= n ? (teams[sA - 1] ?? null) : null
    const tB = sB <= n ? (teams[sB - 1] ?? null) : null
    pairs.push({
      matchNum: i + 1,
      seedA: sA,
      teamA: tA,
      seedB: sB,
      teamB: tB,
      isBye: !tA || !tB,
    })
  }
  return pairs
})

const winnersRounds = computed(() => {
  const matches = (state.value?.matches ?? []).filter((m) => m.stage === 'winners')
  const map = new Map<number, BracketMatch[]>()
  for (const m of matches) {
    const arr = map.get(m.roundNumber) ?? []
    arr.push(m)
    map.set(m.roundNumber, arr)
  }
  const totalRounds = map.size
  return Array.from(map.entries())
    .sort((a, b) => a[0] - b[0])
    .map(([roundNumber, roundMatches]) => ({
      roundNumber,
      title: getWinnersRoundTitle(roundNumber, totalRounds),
      matches: roundMatches.sort((a, b) => a.matchNumber - b.matchNumber),
    }))
})

const losersRounds = computed(() => {
  const matches = (state.value?.matches ?? []).filter((m) => m.stage === 'losers')
  const map = new Map<number, BracketMatch[]>()
  for (const m of matches) {
    const arr = map.get(m.roundNumber) ?? []
    arr.push(m)
    map.set(m.roundNumber, arr)
  }
  const totalRounds = map.size
  return Array.from(map.entries())
    .sort((a, b) => a[0] - b[0])
    .map(([roundNumber, roundMatches]) => ({
      roundNumber,
      title:
        roundNumber === totalRounds
          ? t('bracket.rounds.losersFinal')
          : t('bracket.rounds.losersRound', { round: roundNumber }),
      matches: roundMatches.sort((a, b) => a.matchNumber - b.matchNumber),
    }))
})

const grandFinalMatch = computed<BracketMatch | null>(
  () => (state.value?.matches ?? []).find((m) => m.stage === 'grand_final') ?? null,
)

const thirdPlaceMatch = computed<BracketMatch | null>(
  () => (state.value?.matches ?? []).find((m) => m.stage === 'third_place') ?? null,
)

function getWinnersRoundTitle(round: number, total: number): string {
  const remaining = total - round
  if (remaining === 0) {
    return state.value?.bracket?.format === 'double_elimination'
      ? t('bracket.rounds.winnersFinal')
      : t('bracket.rounds.grandFinal')
  }
  if (remaining === 1) return t('bracket.rounds.semifinals')
  if (remaining === 2) return t('bracket.rounds.quarterfinals')
  return t('bracket.rounds.roundNum', { round })
}

async function applySeedingPreset(mode: SeedingMode) {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/bracket/seeding`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        format: formatDraft.value,
        thirdPlaceMatch: thirdPlaceDraft.value,
        seedingMode: mode,
        teamIds: localSeededTeams.value.map((team) => team.id),
      }),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = resolveApiError(data?.error, t, te, 'errors.BRACKET_ACTION_FAILED')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function moveSeed(index: number, delta: -1 | 1) {
  const target = index + delta
  if (target < 0 || target >= localSeededTeams.value.length) return
  const next = [...localSeededTeams.value]
  const [moved] = next.splice(index, 1)
  if (!moved) return
  next.splice(target, 0, moved)
  localSeededTeams.value = next.map((item, idx) => ({ ...item, seed: idx + 1 }))
  await applySeedingPreset('manual')
}

async function generateBracket() {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/bracket/generate`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        format: formatDraft.value,
        thirdPlaceMatch: thirdPlaceDraft.value,
        seedingMode: 'manual',
        teamIds: localSeededTeams.value.map((team) => team.id),
        defaultBestOf: defaultBestOfDraft.value,
        finalBestOf: finalBestOfDraft.value,
      }),
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = resolveApiError(data?.error, t, te, 'errors.BRACKET_ACTION_FAILED')
      return
    }
    state.value = data
  } finally {
    isBusy.value = false
  }
}

async function handleReportScore(payload: {
  matchId: number
  scoreA: number
  scoreB: number
  bestOf: 1 | 3 | 5
}) {
  try {
    isBusy.value = true
    modalErrorMsg.value = ''
    const res = await fetch(
      `/api/tournaments/${tournamentId}/bracket/matches/${payload.matchId}/report`,
      {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          scoreA: payload.scoreA,
          scoreB: payload.scoreB,
          bestOf: payload.bestOf,
        }),
      },
    )
    const data = await res.json()
    if (!res.ok) {
      modalErrorMsg.value = resolveApiError(data?.error, t, te, 'errors.BRACKET_ACTION_FAILED')
      return
    }
    state.value = data
    selectedMatch.value = null
  } finally {
    isBusy.value = false
  }
}

async function handleUpdateBestOf(payload: {
  matchId: number
  bestOf: 1 | 3 | 5
  applyToRound: boolean
}) {
  try {
    isBusy.value = true
    modalErrorMsg.value = ''
    const res = await fetch(
      `/api/tournaments/${tournamentId}/bracket/matches/${payload.matchId}`,
      {
        method: 'PATCH',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          bestOf: payload.bestOf,
          applyToRound: payload.applyToRound,
        }),
      },
    )
    const data = await res.json()
    if (!res.ok) {
      modalErrorMsg.value = resolveApiError(data?.error, t, te, 'errors.BRACKET_ACTION_FAILED')
      return
    }
    state.value = data
    if (selectedMatch.value) {
      selectedMatch.value =
        data.matches?.find((m: BracketMatch) => m.id === selectedMatch.value?.id) ?? null
    }
  } finally {
    isBusy.value = false
  }
}

async function handleResetBracket() {
  try {
    isBusy.value = true
    errorMsg.value = ''
    const res = await fetch(`/api/tournaments/${tournamentId}/bracket/reset`, {
      method: 'POST',
      credentials: 'include',
    })
    const data = await res.json()
    if (!res.ok) {
      errorMsg.value = resolveApiError(data?.error, t, te, 'errors.BRACKET_ACTION_FAILED')
      return
    }
    state.value = data
    confirmReset.value = false
  } finally {
    isBusy.value = false
  }
}

interface ConnectorLine {
  key: string
  d: string
  isCompleted: boolean
  isHighlighted: boolean
}

const winnersColumnsRef = ref<HTMLElement | null>(null)
const losersColumnsRef = ref<HTMLElement | null>(null)
const winnersSvgSize = ref({ width: 0, height: 0 })
const losersSvgSize = ref({ width: 0, height: 0 })
const winnersConnectors = ref<ConnectorLine[]>([])
const losersConnectors = ref<ConnectorLine[]>([])

function buildOrthoPath(x1: number, y1: number, x2: number, y2: number): string {
  const dx = x2 - x1
  const dy = y2 - y1
  if (Math.abs(dy) < 2) {
    return `M ${x1} ${y1} L ${x2} ${y2}`
  }
  const midX = x1 + dx * 0.5
  const sign = dy > 0 ? 1 : -1
  const r = Math.min(8, Math.abs(dy) / 2, Math.max(0, dx / 2))
  return [
    `M ${x1} ${y1}`,
    `L ${midX - r} ${y1}`,
    `Q ${midX} ${y1} ${midX} ${y1 + sign * r}`,
    `L ${midX} ${y2 - sign * r}`,
    `Q ${midX} ${y2} ${midX + r} ${y2}`,
    `L ${x2} ${y2}`,
  ].join(' ')
}

function computeConnectorsForContainer(
  container: HTMLElement | null,
  matches: BracketMatch[],
): { width: number; height: number; lines: ConnectorLine[] } {
  if (!container) {
    return { width: 0, height: 0, lines: [] }
  }

  const cRect = container.getBoundingClientRect()
  const cardEls = new Map<number, HTMLElement>()
  container.querySelectorAll<HTMLElement>('[data-match-id]').forEach((el) => {
    const id = Number(el.dataset.matchId)
    if (id > 0) cardEls.set(id, el)
  })

  const matchById = new Map<number, BracketMatch>()
  for (const m of matches) {
    matchById.set(m.id, m)
  }

  const lines: ConnectorLine[] = []
  const hTeam = highlightedTeamId.value

  for (const m of matches) {
    if (!m.nextWinnerMatchId) continue
    const srcEl = cardEls.get(m.id)
    const dstEl = cardEls.get(m.nextWinnerMatchId)
    if (!srcEl || !dstEl) continue

    const sRect = srcEl.getBoundingClientRect()
    const dRect = dstEl.getBoundingClientRect()

    const x1 = Math.round((sRect.right - cRect.left) * 10) / 10
    const y1 = Math.round((sRect.top + sRect.height / 2 - cRect.top) * 10) / 10
    const x2 = Math.round((dRect.left - cRect.left) * 10) / 10
    const y2 = Math.round((dRect.top + dRect.height / 2 - cRect.top) * 10) / 10

    const dstMatch = matchById.get(m.nextWinnerMatchId)
    const isHighlighted =
      hTeam !== null &&
      ((m.winnerId !== null && m.winnerId === hTeam) ||
        (m.winnerId === null &&
          (m.teamA?.id === hTeam || m.teamB?.id === hTeam) &&
          (dstMatch?.teamA?.id === hTeam || dstMatch?.teamB?.id === hTeam)))

    lines.push({
      key: `${m.id}-${m.nextWinnerMatchId}`,
      d: buildOrthoPath(x1, y1, x2, y2),
      isCompleted: m.winnerId !== null,
      isHighlighted,
    })
  }

  return {
    width: Math.ceil(container.scrollWidth),
    height: Math.ceil(container.scrollHeight),
    lines,
  }
}

function recalcAllConnectors() {
  const allMatches = state.value?.matches ?? []
  const w = computeConnectorsForContainer(winnersColumnsRef.value, allMatches)
  winnersSvgSize.value = { width: w.width, height: w.height }
  winnersConnectors.value = w.lines

  const l = computeConnectorsForContainer(losersColumnsRef.value, allMatches)
  losersSvgSize.value = { width: l.width, height: l.height }
  losersConnectors.value = l.lines
}

let bracketResizeObserver: ResizeObserver | null = null

watch(
  [() => state.value?.matches, () => stageFilter.value, () => Boolean(state.value?.canManage), highlightedTeamId],
  async () => {
    await nextTick()
    recalcAllConnectors()
  },
  { deep: true },
)

onUnmounted(() => {
  bracketResizeObserver?.disconnect()
  window.removeEventListener('resize', recalcAllConnectors)
})

onMounted(async () => {
  bracketResizeObserver = new ResizeObserver(() => recalcAllConnectors())
  if (winnersColumnsRef.value) bracketResizeObserver.observe(winnersColumnsRef.value)
  if (losersColumnsRef.value) bracketResizeObserver.observe(losersColumnsRef.value)
  window.addEventListener('resize', recalcAllConnectors)

  await workspaceStore.fetchBracket(tournamentId, state.value !== null)
  await nextTick()
  if (winnersColumnsRef.value) bracketResizeObserver.observe(winnersColumnsRef.value)
  if (losersColumnsRef.value) bracketResizeObserver.observe(losersColumnsRef.value)
  recalcAllConnectors()
})
</script>

<template>
  <main class="bracket-workspace">
    <div
      v-if="isLoading"
      style="padding: 18px 3.5%; display: flex; flex-direction: column; gap: 20px"
      aria-hidden="true"
    >
      <div style="display: flex; justify-content: space-between; align-items: center">
        <div class="skeleton-block" style="width: 180px; height: 30px; border-radius: 999px"></div>
        <div class="skeleton-block" style="width: 140px; height: 30px"></div>
      </div>
      <div style="display: grid; grid-template-columns: repeat(3, minmax(240px, 300px)); gap: 36px">
        <div v-for="col in 3" :key="col" style="display: flex; flex-direction: column; gap: 18px">
          <div class="skeleton-block" style="width: 120px; height: 14px"></div>
          <div
            v-for="m in Math.max(1, 3 - col)"
            :key="m"
            style="padding: 12px; border-radius: 12px; background: #12101d; border: 1px solid rgba(255,255,255,0.08); display: flex; flex-direction: column; gap: 8px"
          >
            <div class="skeleton-block" style="width: 100%; height: 30px"></div>
            <div class="skeleton-block" style="width: 100%; height: 30px"></div>
          </div>
        </div>
      </div>
    </div>

    <div v-else-if="state && !state.hasTeams" class="bk-empty-card">
      <h2>{{ t('bracket.empty.title') }}</h2>
      <p>{{ t('bracket.empty.desc') }}</p>
      <router-link :to="`/tournaments/${tournamentId}/draft`" class="bk-cta-link">
        {{ t('bracket.empty.goToDraft') }}
      </router-link>
    </div>

    <section
      v-else-if="state && state.bracket && state.bracket.status === 'seeding'"
      class="seeding-studio"
    >
      <div class="ss-grid">
        <div class="ss-panel">
          <div class="ss-panel-head">
            <div>
              <span class="ss-eyebrow">{{ t('bracket.seeding.eyebrow') }}</span>
              <h2>{{ t('bracket.seeding.title') }}</h2>
            </div>
            <span class="ss-count-pill">
              {{ t('bracket.seeding.teamsCount', { count: localSeededTeams.length }) }}
            </span>
          </div>

          <div v-if="!state.draftReady" class="ss-warn-banner">
            {{ t('bracket.seeding.draftIncompleteWarn') }}
          </div>

          <div v-if="Boolean(state?.canManage)" class="ss-controls-box">
            <div class="ss-control-row">
              <label>{{ t('bracket.seeding.formatLabel') }}</label>
              <div class="ss-seg-group">
                <button
                  type="button"
                  class="ss-seg-btn"
                  :class="{ active: formatDraft === 'single_elimination' }"
                  :disabled="isBusy"
                  @click="
                    formatDraft = 'single_elimination';
                    applySeedingPreset('manual')
                  "
                >
                  {{ t('bracket.seeding.singleElim') }}
                </button>
                <button
                  type="button"
                  class="ss-seg-btn"
                  :class="{ active: formatDraft === 'double_elimination' }"
                  :disabled="isBusy || localSeededTeams.length < 3"
                  @click="
                    formatDraft = 'double_elimination';
                    thirdPlaceDraft = false;
                    applySeedingPreset('manual')
                  "
                >
                  {{ t('bracket.seeding.doubleElim') }}
                </button>
              </div>
            </div>

            <div class="ss-control-row">
              <label>{{ t('bracket.seeding.defaultSeriesLabel') }}</label>
              <div class="ss-seg-group">
                <button
                  v-for="bo in [1, 3, 5] as const"
                  :key="bo"
                  type="button"
                  class="ss-seg-btn"
                  :class="{ active: defaultBestOfDraft === bo }"
                  @click="defaultBestOfDraft = bo"
                >
                  Bo{{ bo }}
                </button>
              </div>

              <label
                v-if="formatDraft === 'single_elimination' && localSeededTeams.length >= 4"
                class="ss-checkbox"
              >
                <input
                  v-model="thirdPlaceDraft"
                  type="checkbox"
                  :disabled="isBusy"
                  @change="applySeedingPreset('manual')"
                />
                <span>{{ t('bracket.seeding.thirdPlaceOption') }}</span>
              </label>
            </div>

            <div class="ss-control-row">
              <label>{{ t('bracket.seeding.finalSeriesLabel') }}</label>
              <div class="ss-seg-group">
                <button
                  v-for="bo in [1, 3, 5] as const"
                  :key="bo"
                  type="button"
                  class="ss-seg-btn"
                  :class="{ active: finalBestOfDraft === bo }"
                  @click="finalBestOfDraft = bo"
                >
                  Bo{{ bo }}
                </button>
              </div>
            </div>

            <div class="ss-presets-row">
              <span class="ss-preset-label">{{ t('bracket.seeding.presetsLabel') }}</span>
              <button
                type="button"
                class="ss-preset-btn"
                :class="{ active: state.bracket.seedingMode === 'roster_strength' }"
                :disabled="isBusy"
                @click="applySeedingPreset('roster_strength')"
              >
                {{ t('bracket.seeding.presetStrength') }}
              </button>
              <button
                type="button"
                class="ss-preset-btn"
                :class="{ active: state.bracket.seedingMode === 'draft_order' }"
                :disabled="isBusy"
                @click="applySeedingPreset('draft_order')"
              >
                {{ t('bracket.seeding.presetDraftOrder') }}
              </button>
              <button
                type="button"
                class="ss-preset-btn"
                :disabled="isBusy"
                @click="applySeedingPreset('random')"
              >
                {{ t('bracket.seeding.presetRandom') }}
              </button>
            </div>
          </div>

          <div class="ss-team-list">
            <div
              v-for="(team, idx) in localSeededTeams"
              :key="team.id"
              class="ss-team-row"
              :class="{ 'is-mine': team.id === myTeamId }"
            >
              <span class="ss-seed-badge">#{{ idx + 1 }}</span>

              <div class="ss-team-main">
                <div class="ss-team-title-line">
                  <strong>{{ team.name }}</strong>
                  <span class="ss-team-pts">{{ team.totalCost }} pts</span>
                </div>
                <div class="ss-team-roster-line">
                  <span
                    v-for="m in team.roster"
                    :key="m.registrationId"
                    class="ss-member-chip"
                    :class="{ cap: m.isCaptain }"
                  >
                    {{ m.riotId || m.username }}
                    <em>{{ m.lolRank || 'Unranked' }}</em>
                  </span>
                </div>
              </div>

              <div v-if="Boolean(state?.canManage)" class="ss-move-btns">
                <button
                  type="button"
                  class="ss-move-btn"
                  :disabled="isBusy || idx === 0"
                  :title="t('bracket.seeding.moveUp')"
                  @click="moveSeed(idx, -1)"
                >
                  ↑
                </button>
                <button
                  type="button"
                  class="ss-move-btn"
                  :disabled="isBusy || idx === localSeededTeams.length - 1"
                  :title="t('bracket.seeding.moveDown')"
                  @click="moveSeed(idx, 1)"
                >
                  ↓
                </button>
              </div>
            </div>
          </div>
        </div>

        <div class="ss-panel ss-preview-panel">
          <div class="ss-panel-head">
            <div>
              <span class="ss-eyebrow">{{ t('bracket.seeding.previewEyebrow') }}</span>
              <h3>{{ t('bracket.seeding.previewTitle') }}</h3>
            </div>
          </div>

          <div class="ss-pairs-list">
            <div
              v-for="pair in roundOnePreview"
              :key="pair.matchNum"
              class="ss-pair-card"
              :class="{ bye: pair.isBye }"
            >
              <div class="ss-pair-head">
                <span>{{ t('bracket.seeding.matchLabel', { num: pair.matchNum }) }}</span>
                <span v-if="pair.isBye" class="ss-bye-tag">{{ t('bracket.match.statusBye') }}</span>
              </div>
              <div class="ss-pair-slot">
                <span class="ss-mini-seed">#{{ pair.seedA }}</span>
                <span class="ss-mini-name">{{ pair.teamA?.name || t('bracket.match.byeSlot') }}</span>
              </div>
              <div class="ss-pair-slot">
                <span class="ss-mini-seed">#{{ pair.seedB }}</span>
                <span class="ss-mini-name">{{ pair.teamB?.name || t('bracket.match.byeSlot') }}</span>
              </div>
            </div>
          </div>

          <p v-if="errorMsg" class="ss-error">{{ errorMsg }}</p>

          <button
            v-if="Boolean(state?.canManage)"
            type="button"
            class="ss-launch-btn"
            :disabled="isBusy || localSeededTeams.length < 2"
            @click="generateBracket"
          >
            {{ isBusy ? t('bracket.seeding.generating') : t('bracket.seeding.generateBtn') }}
          </button>
          <p v-else class="ss-viewer-note">
            {{ t('bracket.seeding.waitingAdmin') }}
          </p>
        </div>
      </div>
    </section>

    <section v-else-if="state && state.bracket" class="bracket-arena">
      <div v-if="state.bracket.status === 'completed' && state.bracket.champion" class="podium-banner">
        <div class="podium-item gold">
          <span class="podium-place">1ST · {{ t('bracket.podium.champion') }}</span>
          <strong>{{ state.bracket.champion.name }}</strong>
          <span>{{ state.bracket.champion.captain?.riotId || state.bracket.champion.captain?.username }}</span>
        </div>
        <div v-if="state.bracket.runnerUp" class="podium-item silver">
          <span class="podium-place">2ND · {{ t('bracket.podium.runnerUp') }}</span>
          <strong>{{ state.bracket.runnerUp.name }}</strong>
          <span>{{ state.bracket.runnerUp.captain?.riotId || state.bracket.runnerUp.captain?.username }}</span>
        </div>
        <div v-if="state.bracket.thirdPlace" class="podium-item bronze">
          <span class="podium-place">3RD · {{ t('bracket.podium.thirdPlace') }}</span>
          <strong>{{ state.bracket.thirdPlace.name }}</strong>
          <span>{{ state.bracket.thirdPlace.captain?.riotId || state.bracket.thirdPlace.captain?.username }}</span>
        </div>
      </div>

      <div class="ba-toolbar">
        <div class="ba-toolbar-left">
          <span class="ba-format-pill">
            {{
              state.bracket.format === 'double_elimination'
                ? t('bracket.seeding.doubleElim')
                : t('bracket.seeding.singleElim')
            }}
          </span>

          <div
            v-if="state.bracket.format === 'double_elimination'"
            class="ba-stage-tabs"
          >
            <button
              type="button"
              class="ba-stage-btn"
              :class="{ active: stageFilter === 'all' }"
              @click="stageFilter = 'all'"
            >
              {{ t('bracket.toolbar.stageAll') }}
            </button>
            <button
              type="button"
              class="ba-stage-btn"
              :class="{ active: stageFilter === 'winners' }"
              @click="stageFilter = 'winners'"
            >
              {{ t('bracket.toolbar.stageWinners') }}
            </button>
            <button
              type="button"
              class="ba-stage-btn"
              :class="{ active: stageFilter === 'losers' }"
              @click="stageFilter = 'losers'"
            >
              {{ t('bracket.toolbar.stageLosers') }}
            </button>
          </div>
        </div>

        <div v-if="Boolean(state?.canManage)" class="ba-toolbar-right">
          <template v-if="!confirmReset">
            <button type="button" class="ba-reset-btn" :disabled="isBusy" @click="confirmReset = true">
              {{ t('bracket.toolbar.resetToSeeding') }}
            </button>
          </template>
          <template v-else>
            <span class="ba-confirm-label">{{ t('bracket.toolbar.confirmResetPrompt') }}</span>
            <button type="button" class="ba-reset-btn danger" :disabled="isBusy" @click="handleResetBracket">
              {{ t('bracket.toolbar.confirmYes') }}
            </button>
            <button type="button" class="ba-reset-btn" :disabled="isBusy" @click="confirmReset = false">
              {{ t('bracket.modal.cancel') }}
            </button>
          </template>
        </div>
      </div>

      <p v-if="errorMsg" class="ss-error">{{ errorMsg }}</p>

      <div v-if="stageFilter !== 'losers'" class="bracket-section">
        <h3 v-if="state.bracket.format === 'double_elimination'" class="bracket-section-title">
          {{ t('bracket.sections.winnersBracket') }}
        </h3>

        <div class="bracket-scroll">
          <div ref="winnersColumnsRef" class="bracket-columns">
            <svg
              v-if="winnersConnectors.length > 0"
              class="bracket-connectors-svg"
              :width="winnersSvgSize.width"
              :height="winnersSvgSize.height"
              :viewBox="`0 0 ${winnersSvgSize.width} ${winnersSvgSize.height}`"
              aria-hidden="true"
            >
              <path
                v-for="line in winnersConnectors"
                :key="line.key"
                :d="line.d"
                class="bracket-connector-path"
                :class="{
                  completed: line.isCompleted,
                  highlighted: line.isHighlighted,
                }"
              />
            </svg>
            <div
              v-for="round in winnersRounds"
              :key="`w-${round.roundNumber}`"
              class="bracket-col"
            >
              <div class="bracket-col-head">
                <span>{{ round.title }}</span>
              </div>
              <div class="bracket-col-matches">
                <BracketMatchCard
                  v-for="m in round.matches"
                  :key="m.id"
                  :match="m"
                  :is-admin="Boolean(state?.canManage)"
                  :my-team-id="myTeamId"
                  :highlighted-team-id="highlightedTeamId"
                  @select="
                    modalErrorMsg = '';
                    selectedMatch = $event
                  "
                  @hover-team="highlightedTeamId = $event"
                  @open-drafter="openMatchDrafter"
                />
              </div>
            </div>

            <div v-if="grandFinalMatch" class="bracket-col">
              <div class="bracket-col-head grand">
                <span>{{ t('bracket.rounds.grandFinal') }}</span>
              </div>
              <div class="bracket-col-matches">
                <BracketMatchCard
                  :match="grandFinalMatch"
                  :is-admin="Boolean(state?.canManage)"
                  :my-team-id="myTeamId"
                  :highlighted-team-id="highlightedTeamId"
                  @select="
                    modalErrorMsg = '';
                    selectedMatch = $event
                  "
                  @hover-team="highlightedTeamId = $event"
                  @open-drafter="openMatchDrafter"
                />
              </div>
            </div>

            <div v-if="thirdPlaceMatch" class="bracket-col">
              <div class="bracket-col-head">
                <span>{{ t('bracket.rounds.thirdPlaceMatch') }}</span>
              </div>
              <div class="bracket-col-matches">
                <BracketMatchCard
                  :match="thirdPlaceMatch"
                  :is-admin="Boolean(state?.canManage)"
                  :my-team-id="myTeamId"
                  :highlighted-team-id="highlightedTeamId"
                  @select="
                    modalErrorMsg = '';
                    selectedMatch = $event
                  "
                  @hover-team="highlightedTeamId = $event"
                  @open-drafter="openMatchDrafter"
                />
              </div>
            </div>
          </div>
        </div>
      </div>

      <div
        v-if="state.bracket.format === 'double_elimination' && losersRounds.length > 0 && stageFilter !== 'winners'"
        class="bracket-section losers-sec"
      >
        <h3 class="bracket-section-title">{{ t('bracket.sections.losersBracket') }}</h3>

        <div class="bracket-scroll">
          <div ref="losersColumnsRef" class="bracket-columns">
            <svg
              v-if="losersConnectors.length > 0"
              class="bracket-connectors-svg"
              :width="losersSvgSize.width"
              :height="losersSvgSize.height"
              :viewBox="`0 0 ${losersSvgSize.width} ${losersSvgSize.height}`"
              aria-hidden="true"
            >
              <path
                v-for="line in losersConnectors"
                :key="line.key"
                :d="line.d"
                class="bracket-connector-path"
                :class="{
                  completed: line.isCompleted,
                  highlighted: line.isHighlighted,
                }"
              />
            </svg>
            <div
              v-for="round in losersRounds"
              :key="`l-${round.roundNumber}`"
              class="bracket-col"
            >
              <div class="bracket-col-head">
                <span>{{ round.title }}</span>
              </div>
              <div class="bracket-col-matches">
                <BracketMatchCard
                  v-for="m in round.matches"
                  :key="m.id"
                  :match="m"
                  :is-admin="Boolean(state?.canManage)"
                  :my-team-id="myTeamId"
                  :highlighted-team-id="highlightedTeamId"
                  @select="
                    modalErrorMsg = '';
                    selectedMatch = $event
                  "
                  @hover-team="highlightedTeamId = $event"
                  @open-drafter="openMatchDrafter"
                />
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <BracketReportModal
      @open-drafter="openMatchDrafter"
      :match="activeSelectedMatch"
      :is-busy="isBusy"
      :error-msg="modalErrorMsg"
      @close="selectedMatch = null"
      @submit="handleReportScore"
      @update-best-of="handleUpdateBestOf"
    />
  </main>
</template>

<style scoped>
.bracket-workspace {
  width: 100%;
  min-width: 0;
  max-width: 1440px;
  margin: 0 auto;
  padding: 24px 28px 64px;
  box-sizing: border-box;
}

.bk-state-card,
.bk-empty-card {
  padding: 44px 28px;
  border-radius: 16px;
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  text-align: center;
}

.bk-empty-card h2 {
  margin: 0 0 8px;
  font-size: 20px;
  color: var(--text-primary);
}

.bk-empty-card p {
  margin: 0 0 18px;
  font-size: 14px;
  color: var(--text-muted, #9d96ae);
}

.bk-cta-link {
  display: inline-flex;
  padding: 10px 18px;
  border-radius: 10px;
  background: var(--accent-primary);
  color: #fff;
  font-size: 13px;
  font-weight: 700;
  text-decoration: none;
}

.ss-grid {
  display: grid;
  grid-template-columns: 1.55fr 1fr;
  gap: 20px;
  align-items: start;
}

.ss-panel {
  padding: 20px;
  border-radius: 16px;
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
}

.ss-panel-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
  margin-bottom: 16px;
}

.ss-eyebrow {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.ss-panel-head h2,
.ss-panel-head h3 {
  margin: 4px 0 0;
  font-size: 18px;
  color: var(--text-primary);
}

.ss-count-pill {
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
}

.ss-warn-banner {
  padding: 10px 12px;
  margin-bottom: 14px;
  border-radius: 10px;
  background: rgba(251, 191, 36, 0.1);
  border: 1px solid rgba(251, 191, 36, 0.3);
  color: #fcd34d;
  font-size: 12.5px;
}

.ss-controls-box {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px;
  margin-bottom: 16px;
  border-radius: 12px;
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
}

.ss-control-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.ss-control-row > label:first-child {
  min-width: 130px;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-muted, #9d96ae);
}

.ss-seg-group {
  display: inline-flex;
  gap: 4px;
  padding: 3px;
  border-radius: 9px;
  background: rgba(8, 7, 13, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.ss-seg-btn {
  padding: 5px 11px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  background: transparent;
  border: 1px solid transparent;
  color: var(--text-muted, #9d96ae);
  cursor: pointer;
}

.ss-seg-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
  color: var(--text-primary);
}

.ss-seg-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.ss-checkbox {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 12px;
  color: #c5bfd1;
  cursor: pointer;
}

.ss-presets-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.ss-preset-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-muted, #9d96ae);
}

.ss-preset-btn {
  padding: 5px 10px;
  border-radius: 7px;
  font-size: 12px;
  font-weight: 600;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  cursor: pointer;
}

.ss-preset-btn.active {
  border-color: var(--accent-secondary);
  color: var(--text-primary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
}

.ss-team-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.ss-team-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border-radius: 11px;
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
}

.ss-team-row.is-mine {
  border-color: rgba(52, 211, 153, 0.45);
}

.ss-seed-badge {
  width: 32px;
  height: 32px;
  flex-shrink: 0;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  font-weight: 800;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
}

.ss-team-main {
  flex: 1;
  min-width: 0;
}

.ss-team-title-line {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 4px;
}

.ss-team-title-line strong {
  font-size: 14px;
  color: var(--text-primary);
}

.ss-team-pts {
  padding: 1px 7px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.06);
  color: var(--accent-secondary);
}

.ss-team-roster-line {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}

.ss-member-chip {
  padding: 2px 7px;
  border-radius: 5px;
  font-size: 11px;
  background: rgba(255, 255, 255, 0.04);
  color: #b5afc4;
}

.ss-member-chip.cap {
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.3);
  color: var(--text-primary);
}

.ss-member-chip em {
  font-style: normal;
  color: #878196;
  margin-left: 4px;
}

.ss-move-btns {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.ss-move-btn {
  width: 26px;
  height: 22px;
  border-radius: 5px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.04);
  color: var(--text-primary);
  font-size: 11px;
  cursor: pointer;
}

.ss-move-btn:disabled {
  opacity: 0.3;
  cursor: not-allowed;
}

.ss-pairs-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 16px;
}

.ss-pair-card {
  padding: 9px 11px;
  border-radius: 10px;
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
}

.ss-pair-card.bye {
  opacity: 0.65;
}

.ss-pair-head {
  display: flex;
  justify-content: space-between;
  font-size: 11px;
  font-weight: 700;
  color: #8f899e;
  margin-bottom: 6px;
}

.ss-bye-tag {
  color: var(--accent-secondary);
}

.ss-pair-slot {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 3px 0;
  font-size: 12.5px;
}

.ss-mini-seed {
  width: 24px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.ss-mini-name {
  color: var(--text-primary);
}

.ss-launch-btn {
  width: 100%;
  padding: 12px 18px;
  border-radius: 11px;
  border: none;
  background: var(--accent-primary);
  color: #fff;
  font-size: 13.5px;
  font-weight: 800;
  letter-spacing: 0.03em;
  cursor: pointer;
  transition: background 0.16s ease;
}

.ss-launch-btn:hover:not(:disabled) {
  background: var(--accent-primary-deep);
}

.ss-launch-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.ss-viewer-note {
  margin: 0;
  font-size: 12.5px;
  color: var(--text-muted, #9d96ae);
  text-align: center;
}

.ss-error {
  margin: 0 0 12px;
  font-size: 12.5px;
  color: #fb7185;
}

.podium-banner {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 14px;
  margin-bottom: 20px;
}

.podium-item {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding: 16px 18px;
  border-radius: 14px;
  background: var(--bg-surface-1, #12101d);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.podium-item.gold {
  border-color: rgba(250, 204, 21, 0.5);
  background: linear-gradient(135deg, rgba(250, 204, 21, 0.14), rgba(18, 16, 27, 0.95));
}

.podium-item.silver {
  border-color: rgba(203, 213, 225, 0.4);
}

.podium-item.bronze {
  border-color: rgba(217, 119, 6, 0.4);
}

.podium-place {
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: var(--accent-secondary);
}

.podium-item strong {
  font-size: 18px;
  color: var(--text-primary);
}

.podium-item span:last-child {
  font-size: 12px;
  color: var(--text-muted, #9d96ae);
}

.ba-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  padding: 12px 16px;
  margin-bottom: 20px;
  border-radius: 12px;
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
}

.ba-toolbar-left,
.ba-toolbar-right {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.ba-format-pill {
  padding: 5px 11px;
  border-radius: 7px;
  font-size: 12px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
}

.ba-stage-tabs {
  display: inline-flex;
  gap: 4px;
  padding: 3px;
  border-radius: 8px;
  background: rgba(8, 7, 13, 0.8);
}

.ba-stage-btn {
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  background: transparent;
  border: none;
  color: var(--text-muted, #9d96ae);
  cursor: pointer;
}

.ba-stage-btn.active {
  background: rgba(255, 255, 255, 0.1);
  color: var(--text-primary);
}

.ba-confirm-label {
  font-size: 12px;
  color: #fb7185;
}

.ba-reset-btn {
  padding: 6px 12px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 600;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #c5bfd1;
  cursor: pointer;
}

.ba-reset-btn.danger {
  background: rgba(var(--accent-primary-rgb), 0.2);
  border-color: var(--accent-primary);
  color: #fda4af;
}

.bracket-section {
  margin-bottom: 28px;
}

.bracket-section-title {
  margin: 0 0 12px;
  font-size: 13px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.bracket-scroll {
  overflow-x: auto;
  padding-bottom: 14px;
}

.bracket-columns {
  position: relative;
  display: flex;
  align-items: stretch;
  gap: 48px;
  min-width: max-content;
}

.bracket-connectors-svg {
  position: absolute;
  top: 0;
  left: 0;
  pointer-events: none;
  z-index: 0;
  overflow: visible;
}

.bracket-connector-path {
  fill: none;
  stroke: rgba(var(--accent-secondary-rgb), 0.22);
  stroke-width: 1.75;
  stroke-linecap: round;
  stroke-linejoin: round;
  transition: stroke 0.16s ease, stroke-width 0.16s ease;
}

.bracket-connector-path.completed {
  stroke: rgba(var(--accent-secondary-rgb), 0.44);
}

.bracket-connector-path.highlighted {
  stroke: #34d399;
  stroke-width: 2.25;
}

.bracket-col {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  width: 268px;
}

.bracket-col-head {
  padding: 8px 12px;
  margin-bottom: 14px;
  border-radius: 8px;
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  text-align: center;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: #c5bfd1;
}

.bracket-col-head.grand {
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--accent-secondary);
}

.bracket-col-matches {
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: space-around;
  gap: 18px;
}

@media (max-width: 980px) {
  .ss-grid {
    grid-template-columns: 1fr;
  }
}

/* mobile-responsive: bracket view */
@media (max-width: 640px) {
  .bracket-workspace {
    padding: 14px 12px 48px;
  }

  .bk-state-card,
  .bk-empty-card {
    padding: 28px 16px;
  }

  .ss-panel {
    padding: 14px;
    border-radius: 14px;
  }

  .ss-panel-head {
    flex-wrap: wrap;
    gap: 8px;
  }

  .ss-control-row > label:first-child {
    min-width: 0;
    width: 100%;
  }

  .ss-seg-group {
    flex-wrap: wrap;
    max-width: 100%;
  }

  .ss-team-title-line {
    flex-wrap: wrap;
    gap: 6px;
  }

  .ba-toolbar {
    padding: 10px 12px;
    gap: 10px;
    margin-bottom: 16px;
  }

  /* mobile-responsive: compact bracket toolbar */
  .ba-toolbar-left {
    display: contents;
  }

  .ba-format-pill {
    order: 1;
    white-space: nowrap;
  }

  .ba-toolbar-right {
    order: 2;
    width: auto;
    max-width: 100%;
    min-width: 0;
    margin-left: auto;
    justify-content: flex-end;
    gap: 8px;
  }

  .ba-stage-tabs {
    order: 3;
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
    box-sizing: border-box;
  }

  .ba-stage-tabs::-webkit-scrollbar {
    display: none;
  }

  .ba-stage-btn {
    flex: 1 0 auto;
    white-space: nowrap;
    text-align: center;
    padding: 6px 8px;
    font-size: 11.5px;
  }

  .bracket-arena,
  .bracket-section {
    min-width: 0;
  }

  .bracket-section {
    margin-bottom: 22px;
  }

  .bracket-scroll {
    margin: 0 -12px;
    padding: 0 12px 14px;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior-x: contain;
  }

  .bracket-columns {
    gap: 28px;
  }
}
</style>
