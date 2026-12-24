<script setup lang="ts">
import { ref, computed, watch, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import type { DraftLobbyPhase, DraftState, DraftTeam, PoolPlayer } from '@/types/draft'

export interface StartDraftPayload {
  teamCount: 4 | 8 | 12 | 16
  draftMode: 'budget' | 'free'
  teamBudget: number
  rankCosts: Record<string, number>
  captainIds?: number[]
  autoLaunch?: boolean
}

const COST_TIERS = ['Challenger', 'Grandmaster', 'Master', 'Diamond', 'Emerald', 'Platinum', 'Gold']

const props = defineProps<{
  tournamentId: number
  state: DraftState
  currentUserId?: number | null
  isAdmin: boolean
  isBusy: boolean
  isRealtimeConnected: boolean
}>()

const emit = defineEmits<{
  start: [payload: StartDraftPayload]
  advanceRankCheck: []
  roll: [payload: { teamId?: number; rollAll?: boolean; rerollGroup?: string }]
  toggleReady: [payload: { teamId?: number; isReady: boolean }]
  reorderSeeds: [teamIds: number[]]
  launch: [force: boolean]
  reset: []
}>()

const { t } = useI18n()
const workspaceStore = useTournamentWorkspaceStore()
const wsEntry = computed(() => workspaceStore.ensure(props.tournamentId))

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

const manualCaptainIds = ref<number[] | null>(null)
const lobbyRosterFilter = ref<'all' | 'captains' | 'players'>('all')
const lobbySearch = ref('')
const showStandbyList = ref(false)
const hasHydratedSetup = ref(false)

// Rank scan animation counter for checking_ranks phase
const revealedRankCount = ref(0)
let rankScanTimer: ReturnType<typeof setInterval> | null = null

function clearRankScanTimer() {
  if (rankScanTimer !== null) {
    clearInterval(rankScanTimer)
    rankScanTimer = null
  }
}

onUnmounted(() => {
  clearRankScanTimer()
})

const currentPhase = computed<DraftLobbyPhase>(() => {
  if (!props.state.initialized) return 'assigning_captains'
  return props.state.lobbyPhase ?? props.state.tournament?.draftLobbyPhase ?? 'assigning_captains'
})

const stageSteps = computed(() => {
  const order: DraftLobbyPhase[] = [
    'assigning_captains',
    'checking_ranks',
    'rolling_ties',
    'ready_check',
  ]
  const currentIdx = Math.max(0, order.indexOf(currentPhase.value))
  return [
    {
      key: 'assigning_captains' as const,
      num: '01',
      title: t('draft.setup.stages.captains'),
      desc: t('draft.setup.stages.captainsDesc'),
      active: currentIdx === 0,
      done: currentIdx > 0,
    },
    {
      key: 'checking_ranks' as const,
      num: '02',
      title: t('draft.setup.stages.rankCheck'),
      desc: t('draft.setup.stages.rankCheckDesc'),
      active: currentIdx === 1,
      done: currentIdx > 1,
    },
    {
      key: 'rolling_ties' as const,
      num: '03',
      title: t('draft.setup.stages.rollTies'),
      desc: t('draft.setup.stages.rollTiesDesc'),
      active: currentIdx === 2,
      done: currentIdx > 2,
    },
    {
      key: 'ready_check' as const,
      num: '04',
      title: t('draft.setup.stages.readyCheck'),
      desc: t('draft.setup.stages.readyCheckDesc'),
      active: currentIdx === 3,
      done: false,
    },
  ]
})

watch(
  [currentPhase, () => props.state.teams.length],
  ([phase, totalTeams]) => {
    clearRankScanTimer()
    if (phase === 'checking_ranks' && totalTeams > 0) {
      revealedRankCount.value = 0
      rankScanTimer = setInterval(() => {
        if (revealedRankCount.value < totalTeams) {
          revealedRankCount.value += 1
        } else {
          clearRankScanTimer()
        }
      }, 300)
    } else {
      revealedRankCount.value = totalTeams
    }
  },
  { immediate: true },
)

watch(
  [teamCount, draftMode, teamBudget],
  ([cnt, mode, budget]) => {
    wsEntry.value.draftPreviewTeamsCount = cnt
    wsEntry.value.draftPreviewMode = mode
    wsEntry.value.draftPreviewBudget =
      typeof budget === 'number' && Number.isFinite(budget) && budget > 0 ? budget : null

    if (manualCaptainIds.value && manualCaptainIds.value.length > cnt) {
      manualCaptainIds.value = manualCaptainIds.value.slice(0, cnt)
    }
  },
  { immediate: true },
)

watch(
  () => props.state,
  (s) => {
    if (!s || s.initialized || hasHydratedSetup.value) return
    hasHydratedSetup.value = true

    if (s.tournament.maxTeams && [4, 8, 12, 16].includes(s.tournament.maxTeams)) {
      teamCount.value = s.tournament.maxTeams as 4 | 8 | 12 | 16
    }
    if (s.tournament.draftMode === 'budget' || s.tournament.draftMode === 'free') {
      draftMode.value = s.tournament.draftMode
    }
    if (typeof s.tournament.teamBudget === 'number' && s.tournament.teamBudget > 0) {
      teamBudget.value = s.tournament.teamBudget
    }
    if (s.tournament.rankCosts) {
      for (const tier of COST_TIERS) {
        if (typeof s.tournament.rankCosts[tier] === 'number') {
          editableCosts.value[tier] = s.tournament.rankCosts[tier]
        }
      }
    }
  },
  { immediate: true },
)

function getLivePlayerCost(player: PoolPlayer): number {
  const tier = player.tier
  if (tier in editableCosts.value) {
    return Number(editableCosts.value[tier] ?? 0)
  }
  return Number(editableCosts.value.Gold ?? 1)
}

const lobbyPlayersWithLiveCost = computed(() =>
  (props.state.pool ?? []).map((p) => ({
    ...p,
    liveCost: getLivePlayerCost(p),
  })),
)

const standbyPlayersList = computed(() => props.state.standbyPool ?? [])

const lobbyWillingCaptains = computed(() =>
  lobbyPlayersWithLiveCost.value.filter((p) => p.isCaptainWilling),
)

const effectiveChosenCaptains = computed(() => {
  const poolMap = new Map(lobbyPlayersWithLiveCost.value.map((p) => [p.id, p]))
  if (manualCaptainIds.value !== null) {
    return manualCaptainIds.value
      .map((id) => poolMap.get(id))
      .filter((p): p is (typeof lobbyPlayersWithLiveCost.value)[number] => Boolean(p))
      .slice(0, teamCount.value)
  }
  return lobbyWillingCaptains.value.slice(0, teamCount.value)
})

const chosenCaptainIdSet = computed(
  () => new Set(effectiveChosenCaptains.value.map((c) => c.id)),
)

function toggleManualCaptain(playerId: number) {
  if (!props.isAdmin) return
  const current =
    manualCaptainIds.value !== null
      ? [...manualCaptainIds.value]
      : effectiveChosenCaptains.value.map((c) => c.id)

  const idx = current.indexOf(playerId)
  if (idx !== -1) {
    current.splice(idx, 1)
  } else if (current.length < teamCount.value) {
    current.push(playerId)
  } else {
    current[current.length - 1] = playerId
  }
  manualCaptainIds.value = current
}

function resetAutoCaptains() {
  manualCaptainIds.value = null
}

const selectedCaptainsPreview = computed(() => {
  const ready = effectiveChosenCaptains.value
  const slots: Array<
    | { filled: true; index: number; player: (typeof ready)[number]; remainingForPicks: number }
    | { filled: false; index: number }
  > = []

  for (let i = 0; i < teamCount.value; i++) {
    const cap = ready[i]
    if (cap) {
      slots.push({
        filled: true,
        index: i + 1,
        player: cap,
        remainingForPicks: Math.max(0, teamBudget.value - cap.liveCost),
      })
    } else {
      slots.push({ filled: false, index: i + 1 })
    }
  }
  return slots
})

const lobbyReadiness = computed(() => {
  const totalPlayers = lobbyPlayersWithLiveCost.value.length
  const totalCaptains = effectiveChosenCaptains.value.length
  const requiredPlayers = teamCount.value * 5
  const requiredCaptains = teamCount.value
  const blockers: string[] = []

  if (totalPlayers < requiredPlayers) {
    blockers.push(
      t('draft.setup.readinessNotEnoughPlayers', {
        needed: requiredPlayers,
        current: totalPlayers,
      }),
    )
  }

  if (totalCaptains < requiredCaptains) {
    blockers.push(
      t('draft.setup.readinessNotEnoughCaptains', {
        needed: requiredCaptains,
        current: totalCaptains,
      }),
    )
  }

  const chosenCapIds = chosenCaptainIdSet.value
  const nonCaptainsSorted = lobbyPlayersWithLiveCost.value
    .filter((p) => !chosenCapIds.has(p.id))
    .map((p) => p.liveCost)
    .sort((a, b) => a - b)

  const cheapestFourSum = nonCaptainsSorted.slice(0, 4).reduce((acc, v) => acc + v, 0)
  const cheapestAllPicksSum = nonCaptainsSorted
    .slice(0, requiredCaptains * 4)
    .reduce((acc, v) => acc + v, 0)
  const captainsCostSum = effectiveChosenCaptains.value.reduce((acc, c) => acc + c.liveCost, 0)

  const totalCap = requiredCaptains * teamBudget.value
  const minTotalCost = captainsCostSum + cheapestAllPicksSum

  if (
    draftMode.value === 'budget' &&
    totalPlayers >= requiredPlayers &&
    totalCaptains >= requiredCaptains
  ) {
    if (minTotalCost > totalCap) {
      blockers.push(
        t('draft.setup.readinessBudgetDeficit', {
          required: minTotalCost,
          total: totalCap,
        }),
      )
    } else {
      for (const cap of effectiveChosenCaptains.value) {
        const left = teamBudget.value - cap.liveCost
        if (left < cheapestFourSum) {
          blockers.push(
            t('draft.setup.readinessCaptainTight', {
              name: cap.riotId || cap.username,
              left,
              minNeed: cheapestFourSum,
            }),
          )
          break
        }
      }
    }
  }

  return {
    canStart: blockers.length === 0,
    blockers,
    totalCap,
    minTotalCost,
  }
})

const filteredLobbyRoster = computed(() => {
  const q = lobbySearch.value.trim().toLowerCase()
  return lobbyPlayersWithLiveCost.value.filter((p) => {
    if (lobbyRosterFilter.value === 'captains' && !p.isCaptainWilling && !chosenCaptainIdSet.value.has(p.id)) {
      return false
    }
    if (lobbyRosterFilter.value === 'players' && (p.isCaptainWilling || chosenCaptainIdSet.value.has(p.id))) {
      return false
    }
    if (!q) return true
    const name = (p.riotId || p.username || '').toLowerCase()
    const rank = (p.lolRank || '').toLowerCase()
    return name.includes(q) || rank.includes(q)
  })
})

function buildStartPayload(autoLaunch: boolean): StartDraftPayload {
  const goldCost = Number(editableCosts.value.Gold ?? 1)
  return {
    teamCount: teamCount.value,
    draftMode: draftMode.value,
    teamBudget: teamBudget.value,
    rankCosts: {
      ...editableCosts.value,
      Silver: goldCost,
      Bronze: goldCost,
      Iron: goldCost,
      Unranked: goldCost,
    },
    captainIds: effectiveChosenCaptains.value.map((c) => c.id),
    autoLaunch,
  }
}

function handleLaunch(autoLaunch = false) {
  if (props.isBusy || !lobbyReadiness.value.canStart) return
  emit('start', buildStartPayload(autoLaunch))
}

// Active teams sorted by seedOrder for phases 2, 3, 4
const orderedTeams = computed<DraftTeam[]>(() =>
  [...(props.state.teams ?? [])].sort((a, b) => a.seedOrder - b.seedOrder),
)

const isMyTeam = (team: DraftTeam): boolean =>
  Boolean(props.currentUserId && team.captain?.userId === props.currentUserId)

const tiedGroupsWithDupes = computed(() => {
  const groups = new Map<string, DraftTeam[]>()
  for (const team of orderedTeams.value) {
    if (!team.tieGroup) continue
    const list = groups.get(team.tieGroup) ?? []
    list.push(team)
    groups.set(team.tieGroup, list)
  }
  const result: { group: string; teams: DraftTeam[]; hasExactTie: boolean }[] = []
  for (const [group, list] of groups.entries()) {
    const rolled = list.filter((t) => t.rollValue !== null).map((t) => t.rollValue)
    const hasExactTie = rolled.length >= 2 && new Set(rolled).size < rolled.length
    result.push({ group, teams: list, hasExactTie })
  }
  return result
})

const pendingRollsCount = computed(
  () => orderedTeams.value.filter((t) => t.tieGroup !== null && t.rollValue === null).length,
)

const readyTeamsCount = computed(
  () => orderedTeams.value.filter((t) => Boolean(t.isReady)).length,
)

const allTeamsReady = computed(
  () => orderedTeams.value.length > 0 && readyTeamsCount.value === orderedTeams.value.length,
)

function moveSeed(index: number, delta: -1 | 1) {
  if (!props.isAdmin || props.isBusy) return
  const target = index + delta
  if (target < 0 || target >= orderedTeams.value.length) return
  const next = [...orderedTeams.value]
  const tmp = next[index]!
  next[index] = next[target]!
  next[target] = tmp
  emit(
    'reorderSeeds',
    next.map((t) => t.id),
  )
}
</script>

<template>
  <div class="lobby-stage">
    <!-- Единый 4-этапный индикатор преддрафтового лобби -->
    <nav class="lobby-stepper" aria-label="Draft lobby phases">
      <template v-for="(step, idx) in stageSteps" :key="step.key">
        <div class="lobby-step" :class="{ active: step.active, done: step.done }">
          <span class="step-badge">{{ step.num }}</span>
          <div class="step-copy">
            <strong>{{ step.title }}</strong>
            <span>{{ step.desc }}</span>
          </div>
        </div>
        <div v-if="idx < stageSteps.length - 1" class="step-connector" :class="{ filled: step.done }"></div>
      </template>
    </nav>

    <!-- ФАЗА 01: НАЗНАЧЕНИЕ КАПИТАНОВ И НАСТРОЙКА ЭКОНОМИКИ -->
    <section v-if="currentPhase === 'assigning_captains'" class="setup-studio">
      <div class="setup-panel">
        <div v-if="state.poolStats?.checkinActive" class="checkin-pool-banner">
          <div class="cpb-left">
            <span class="cpb-dot"></span>
            <strong>
              {{
                t('draft.setup.checkinPoolActive', {
                  confirmed: state.poolStats.eligiblePlayers ?? lobbyPlayersWithLiveCost.length,
                  total: state.poolStats.totalRegistrations,
                })
              }}
            </strong>
          </div>
          <span v-if="standbyPlayersList.length > 0" class="cpb-standby">
            {{ t('draft.setup.checkinStandbyCount', { count: standbyPlayersList.length }) }}
          </span>
        </div>

        <template v-if="isAdmin">
          <div class="setup-grid">
            <div class="setup-group">
              <label>{{ t('draft.setup.teamCountLabel') }}</label>
              <div class="segmented-row">
                <button
                  v-for="cnt in [4, 8, 12, 16] as const"
                  :key="cnt"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamCount === cnt }"
                  @click="teamCount = cnt"
                >
                  {{
                    t(cnt === 4 ? 'draft.setup.teamOptionFew' : 'draft.setup.teamOption', {
                      teams: cnt,
                      players: cnt * 5,
                    })
                  }}
                </button>
              </div>
            </div>

            <div class="setup-group">
              <label>{{ t('draft.setup.costSystemLabel') }}</label>
              <div class="segmented-row">
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'budget' }"
                  @click="draftMode = 'budget'"
                >
                  {{ t('draft.setup.modeBudget') }}
                </button>
                <button
                  type="button"
                  class="seg-btn"
                  :class="{ active: draftMode === 'free' }"
                  @click="draftMode = 'free'"
                >
                  {{ t('draft.setup.modeFree') }}
                </button>
              </div>
            </div>

            <div v-if="draftMode === 'budget'" class="setup-group">
              <label>{{ t('draft.setup.teamBudgetLabel') }}</label>
              <div class="segmented-row">
                <button
                  v-for="b in [25, 30, 35, 40]"
                  :key="b"
                  type="button"
                  class="seg-btn"
                  :class="{ active: teamBudget === b }"
                  @click="teamBudget = b"
                >
                  {{ t('draft.setup.budgetPoints', { count: b }) }}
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
            <div class="costs-head-row">
              <div class="costs-title">{{ t('draft.setup.rankCostsTitle') }}</div>
              <span class="costs-note">
                {{ t('draft.setup.lowTiersNote', { cost: editableCosts.Gold ?? 1 }) }}
              </span>
            </div>
            <div class="costs-grid">
              <div v-for="tier in COST_TIERS" :key="tier" class="cost-cell">
                <span>{{ tier }}</span>
                <input v-model.number="editableCosts[tier]" type="number" min="0" max="100" />
              </div>
            </div>
          </div>

          <!-- Предпросмотр корзины капитанов с ручным редактированием -->
          <div class="captains-preview-box">
            <div class="box-subhead">
              <div class="box-subhead-left">
                <span>
                  {{
                    t('draft.setup.captainsPreviewTitle', {
                      ready: effectiveChosenCaptains.length,
                      needed: teamCount,
                    })
                  }}
                </span>
                <button
                  v-if="manualCaptainIds !== null"
                  type="button"
                  class="reset-cap-btn"
                  @click="resetAutoCaptains"
                >
                  {{ t('draft.setup.resetAutoCaptains') }}
                </button>
              </div>
              <span v-if="draftMode === 'budget'" class="econ-chip">
                {{
                  t('draft.setup.economySummary', {
                    total: lobbyReadiness.totalCap,
                    minCost: lobbyReadiness.minTotalCost,
                  })
                }}
              </span>
            </div>

            <p class="cap-manual-hint">{{ t('draft.setup.manualCaptainHint') }}</p>

            <div class="captains-slots-grid">
              <div
                v-for="slot in selectedCaptainsPreview"
                :key="slot.index"
                class="cap-slot-card"
                :class="{ empty: !slot.filled }"
              >
                <template v-if="slot.filled">
                  <RankedAvatar
                    mode="ring"
                    :avatar-url="slot.player.avatarUrl"
                    :username="slot.player.riotId || slot.player.username"
                    :tier-slug="slot.player.tierSlug"
                    :lol-rank="slot.player.lolRank"
                    :size="32"
                  />
                  <div class="cap-slot-info">
                    <div class="cap-slot-name">
                      {{ slot.player.riotId || slot.player.username }}
                    </div>
                    <div class="cap-slot-meta">
                      <span>{{ slot.player.lolRank.split(' (')[0] }}</span>
                    </div>
                  </div>
                  <div v-if="draftMode === 'budget'" class="cap-slot-budget">
                    <span class="cap-cost-line">
                      {{ t('draft.setup.captainCostShort', { cost: slot.player.liveCost }) }}
                    </span>
                    <strong
                      class="cap-left-line"
                      :class="{ danger: slot.remainingForPicks < 4 }"
                    >
                      {{ t('draft.setup.captainLeftShort', { left: slot.remainingForPicks }) }}
                    </strong>
                  </div>
                  <button
                    type="button"
                    class="slot-remove-btn"
                    :title="t('draft.setup.removeCaptainHint')"
                    @click="toggleManualCaptain(slot.player.id)"
                  >
                    ×
                  </button>
                </template>
                <template v-else>
                  <span class="cap-empty-lbl">
                    {{ t('draft.setup.captainEmptySlot', { index: slot.index }) }}
                  </span>
                </template>
              </div>
            </div>
          </div>

          <!-- Статус готовности к запуску -->
          <div class="readiness-banner" :class="lobbyReadiness.canStart ? 'ready' : 'blocked'">
            <div class="readiness-main">
              <template v-if="lobbyReadiness.canStart">
                <span>{{ t('draft.setup.readinessReady') }}</span>
              </template>
              <template v-else>
                <ul class="blocker-list">
                  <li v-for="(msg, idx) in lobbyReadiness.blockers" :key="idx">{{ msg }}</li>
                </ul>
              </template>
            </div>
            <router-link
              v-if="!lobbyReadiness.canStart"
              :to="`/admin/tournaments/${tournamentId}/registrations`"
              class="manage-pool-cta"
            >
              {{ t('draft.setup.managePoolLink') }}
            </router-link>
          </div>

          <div class="setup-footer-row">
            <button
              type="button"
              class="launch-btn"
              :disabled="isBusy || !lobbyReadiness.canStart"
              @click="handleLaunch(false)"
            >
              {{ t('draft.setup.confirmCaptainsBtn') }} →
            </button>

            <button
              type="button"
              class="quick-launch-btn"
              :disabled="isBusy || !lobbyReadiness.canStart"
              @click="handleLaunch(true)"
            >
              {{ t('draft.setup.quickLaunchBtn') }}
            </button>
          </div>
        </template>

        <div v-else class="viewer-wait-box">
          <span class="live-pill" :class="{ sse: isRealtimeConnected }">
            <span class="live-dot"></span>
            {{ t('draft.setup.waitingBadge') }}
          </span>
          <h3>{{ t('draft.setup.waitingTitle') }}</h3>
          <p>{{ t('draft.setup.waitingDesc') }}</p>
        </div>
      </div>

      <!-- Правая колонка: живой пул участников -->
      <aside class="lobby-pool-card">
        <div class="lobby-pool-head">
          <h3>{{ t('draft.setup.rosterTitle') }}</h3>
          <span class="pool-count-badge">{{ lobbyPlayersWithLiveCost.length }}</span>
        </div>

        <div class="lobby-pool-tabs">
          <button
            type="button"
            class="lp-tab"
            :class="{ active: lobbyRosterFilter === 'all' }"
            @click="lobbyRosterFilter = 'all'"
          >
            {{ t('draft.setup.rosterFilterAll', { count: lobbyPlayersWithLiveCost.length }) }}
          </button>
          <button
            type="button"
            class="lp-tab"
            :class="{ active: lobbyRosterFilter === 'captains' }"
            @click="lobbyRosterFilter = 'captains'"
          >
            {{ t('draft.setup.rosterFilterCaptains', { count: lobbyWillingCaptains.length }) }}
          </button>
          <button
            type="button"
            class="lp-tab"
            :class="{ active: lobbyRosterFilter === 'players' }"
            @click="lobbyRosterFilter = 'players'"
          >
            {{
              t('draft.setup.rosterFilterPlayers', {
                count: lobbyPlayersWithLiveCost.length - lobbyWillingCaptains.length,
              })
            }}
          </button>
        </div>

        <input
          v-model="lobbySearch"
          type="search"
          class="lobby-search-input"
          :placeholder="t('draft.setup.rosterSearchPlaceholder')"
        />

        <div class="lobby-roster-list">
          <div v-if="filteredLobbyRoster.length === 0" class="lobby-empty">
            {{ t('draft.setup.rosterEmpty') }}
          </div>

          <div
            v-for="player in filteredLobbyRoster"
            :key="player.id"
            class="lobby-player-row"
            :class="{
              captain: player.isCaptainWilling,
              'is-chosen-cap': chosenCaptainIdSet.has(player.id),
              clickable: isAdmin,
            }"
            @click="isAdmin && toggleManualCaptain(player.id)"
          >
            <RankedAvatar
              mode="ring"
              :avatar-url="player.avatarUrl"
              :username="player.riotId || player.username"
              :tier-slug="player.tierSlug"
              :lol-rank="player.lolRank"
              :size="30"
            />
            <div class="lp-main">
              <div class="lp-name-line">
                <span class="lp-name">{{ player.riotId || player.username }}</span>
                <span v-if="chosenCaptainIdSet.has(player.id)" class="lp-chosen-tag">
                  {{ t('draft.setup.assignedCaptainChip') }}
                </span>
                <span v-else-if="player.isCaptainWilling" class="lp-cap-tag">
                  {{ t('draft.setup.captainChip') }}
                </span>
                <span v-if="player.isBot" class="lp-bot-tag">BOT</span>
              </div>
              <div class="lp-sub">
                <span>{{ player.lolRank.split(' (')[0] }}</span>
                <span v-if="player.region" class="lp-region-tag">· {{ player.region.toUpperCase().replace(/^EUN1$/, 'EUNE').replace(/^([A-Z]+)1$/, '$1') }}</span>
              </div>
            </div>
            <div v-if="draftMode === 'budget'" class="lp-cost-pill">
              {{ player.liveCost }} {{ t('draft.setup.ptsUnit') }}
            </div>
          </div>
        </div>

        <!-- Резерв (Standby) -->
        <div v-if="standbyPlayersList.length > 0" class="standby-drawer">
          <button
            type="button"
            class="standby-toggle-btn"
            @click="showStandbyList = !showStandbyList"
          >
            <span>
              {{ t('draft.setup.standbySectionTitle', { count: standbyPlayersList.length }) }}
            </span>
            <span>{{ showStandbyList ? '▴' : '▾' }}</span>
          </button>

          <div v-if="showStandbyList" class="standby-list">
            <div v-for="sp in standbyPlayersList" :key="sp.id" class="standby-row">
              <span class="sp-name">{{ sp.riotId || sp.username }}</span>
              <span class="sp-rank">{{ sp.lolRank.split(' (')[0] }}</span>
            </div>
          </div>
        </div>
      </aside>
    </section>

    <!-- ФАЗА 02: ПРОВЕРКА РАНГОВ И СТОИМОСТИ КАПИТАНОВ -->
    <section v-else-if="currentPhase === 'checking_ranks'" class="phase-card">
      <div class="phase-header">
        <div>
          <span class="phase-eyebrow">{{ t('draft.setup.rankCheck.eyebrow') }}</span>
          <h2>{{ t('draft.setup.rankCheck.title') }}</h2>
          <p class="phase-sub">{{ t('draft.setup.rankCheck.desc') }}</p>
        </div>

        <div class="phase-header-actions">
          <button
            v-if="isAdmin"
            type="button"
            class="ghost-back-btn"
            :disabled="isBusy"
            @click="emit('reset')"
          >
            ← {{ t('draft.setup.backToCaptainsBtn') }}
          </button>
        </div>
      </div>

      <div class="rank-audit-grid">
        <article
          v-for="(team, idx) in orderedTeams"
          :key="team.id"
          class="rank-audit-card"
          :class="{ verified: idx < revealedRankCount }"
        >
          <div class="rac-top">
            <span class="rac-seed">#{{ team.seedOrder }}</span>
            <span class="rac-status" :class="{ done: idx < revealedRankCount }">
              {{
                idx < revealedRankCount
                  ? t('draft.setup.rankCheck.verified')
                  : t('draft.setup.rankCheck.scanning')
              }}
            </span>
          </div>

          <div class="rac-player">
            <RankedAvatar
              mode="ring"
              :avatar-url="team.captain.avatarUrl"
              :username="team.captain.riotId || team.captain.username"
              :tier-slug="team.captain.tierSlug"
              :lol-rank="team.captain.lolRank"
              :size="42"
            />
            <div class="rac-info">
              <strong>{{ team.captain.riotId || team.captain.username }}</strong>
              <span>{{ team.captain.lolRank }}</span>
            </div>
          </div>

          <div v-if="state.tournament.draftMode === 'budget'" class="rac-econ">
            <div class="rac-econ-item">
              <span>{{ t('draft.setup.rankCheck.captainCost') }}</span>
              <strong>{{ team.captainCost }} {{ t('draft.setup.ptsUnit') }}</strong>
            </div>
            <div class="rac-econ-item">
              <span>{{ t('draft.setup.rankCheck.draftBudget') }}</span>
              <strong class="accent">{{ team.remainingBudget ?? 0 }} {{ t('draft.setup.ptsUnit') }}</strong>
            </div>
          </div>
        </article>
      </div>

      <div class="phase-footer">
        <button
          v-if="isAdmin"
          type="button"
          class="launch-btn"
          :disabled="isBusy || revealedRankCount < orderedTeams.length"
          @click="emit('advanceRankCheck')"
        >
          {{ t('draft.setup.rankCheck.continueBtn') }} →
        </button>
        <span v-else class="viewer-status-note">
          {{ t('draft.setup.rankCheck.viewerWait') }}
        </span>
      </div>
    </section>

    <!-- ФАЗА 03: ИНТЕРАКТИВНЫЙ РОЛЛ ПРИ СОВПАДЕНИИ РАНГОВ -->
    <section v-else-if="currentPhase === 'rolling_ties'" class="phase-card">
      <div class="phase-header">
        <div>
          <span class="phase-eyebrow">{{ t('draft.setup.rollPhase.eyebrow') }}</span>
          <h2>{{ t('draft.setup.rollPhase.title') }}</h2>
          <p class="phase-sub">{{ t('draft.setup.rollPhase.desc') }}</p>
        </div>

        <div class="phase-header-actions">
          <button
            v-if="isAdmin && pendingRollsCount > 0"
            type="button"
            class="launch-btn compact"
            :disabled="isBusy"
            @click="emit('roll', { rollAll: true })"
          >
            {{ t('draft.setup.rollPhase.rollAllBtn') }}
          </button>

          <button
            v-if="isAdmin"
            type="button"
            class="ghost-back-btn"
            :disabled="isBusy"
            @click="emit('reset')"
          >
            ← {{ t('draft.setup.backToCaptainsBtn') }}
          </button>
        </div>
      </div>

      <!-- Предупреждение о повторной ничьей в группе -->
      <div
        v-for="grp in tiedGroupsWithDupes.filter((g) => g.hasExactTie)"
        :key="grp.group"
        class="exact-tie-banner"
      >
        <span>{{ t('draft.setup.rollPhase.exactTieAlert', { group: grp.group }) }}</span>
        <button
          v-if="isAdmin"
          type="button"
          class="reroll-btn"
          :disabled="isBusy"
          @click="emit('roll', { rerollGroup: grp.group })"
        >
          {{ t('draft.setup.rollPhase.rerollGroupBtn') }}
        </button>
      </div>

      <div class="roll-board-list">
        <div
          v-for="team in orderedTeams"
          :key="team.id"
          class="roll-row"
          :class="{
            'has-tie': Boolean(team.tieGroup),
            'is-mine': isMyTeam(team),
            'needs-roll': Boolean(team.tieGroup) && team.rollValue === null,
          }"
        >
          <div class="rr-seed">#{{ team.seedOrder }}</div>

          <div class="rr-captain">
            <RankedAvatar
              mode="ring"
              :avatar-url="team.captain.avatarUrl"
              :username="team.captain.riotId || team.captain.username"
              :tier-slug="team.captain.tierSlug"
              :lol-rank="team.captain.lolRank"
              :size="36"
            />
            <div class="rr-cap-text">
              <div class="rr-name-row">
                <strong>{{ team.captain.riotId || team.captain.username }}</strong>
                <span v-if="isMyTeam(team)" class="mine-tag">{{ t('draft.setup.youTag') }}</span>
                <span v-if="team.tieGroup" class="tie-tag">
                  {{ t('draft.setup.rollPhase.tieGroupBadge', { group: team.tieGroup }) }}
                </span>
              </div>
              <span class="rr-rank">{{ team.captain.lolRank }}</span>
            </div>
          </div>

          <div class="rr-action">
            <template v-if="team.tieGroup">
              <div v-if="team.rollValue !== null" class="roll-dice-result">
                <span class="dice-lbl">ROLL</span>
                <strong>{{ team.rollValue }}</strong>
              </div>

              <button
                v-else-if="isMyTeam(team) || isAdmin"
                type="button"
                class="roll-dice-btn"
                :disabled="isBusy"
                @click="emit('roll', { teamId: team.id })"
              >
                {{ t('draft.setup.rollPhase.rollDiceBtn') }}
              </button>

              <span v-else class="waiting-roll-pill">
                {{ t('draft.setup.rollPhase.waitingCaptainRoll') }}
              </span>
            </template>

            <span v-else class="unique-rank-pill">
              {{ t('draft.setup.rollPhase.uniqueRankSeed') }}
            </span>
          </div>
        </div>
      </div>
    </section>

    <!-- ФАЗА 04: ПОДТВЕРЖДЕНИЕ ГОТОВНОСТИ КАПИТАНОВ И СТАРТ -->
    <section v-else-if="currentPhase === 'ready_check'" class="phase-card">
      <div class="phase-header">
        <div>
          <span class="phase-eyebrow">{{ t('draft.setup.readyPhase.eyebrow') }}</span>
          <h2>
            {{
              t('draft.setup.readyPhase.title', {
                ready: readyTeamsCount,
                total: orderedTeams.length,
              })
            }}
          </h2>
          <p class="phase-sub">{{ t('draft.setup.readyPhase.desc') }}</p>
        </div>

        <div class="phase-header-actions">
          <button
            v-if="isAdmin"
            type="button"
            class="ghost-back-btn"
            :disabled="isBusy"
            @click="emit('reset')"
          >
            ← {{ t('draft.setup.backToCaptainsBtn') }}
          </button>
        </div>
      </div>

      <div class="ready-board-list">
        <div
          v-for="(team, idx) in orderedTeams"
          :key="team.id"
          class="ready-row"
          :class="{ ready: team.isReady, 'is-mine': isMyTeam(team) }"
        >
          <div class="seed-control-col">
            <span class="rr-seed">#{{ team.seedOrder }}</span>
            <div v-if="isAdmin" class="seed-arrows">
              <button
                type="button"
                class="seed-arrow-btn"
                :disabled="isBusy || idx === 0"
                @click="moveSeed(idx, -1)"
              >
                ↑
              </button>
              <button
                type="button"
                class="seed-arrow-btn"
                :disabled="isBusy || idx === orderedTeams.length - 1"
                @click="moveSeed(idx, 1)"
              >
                ↓
              </button>
            </div>
          </div>

          <div class="rr-captain">
            <RankedAvatar
              mode="ring"
              :avatar-url="team.captain.avatarUrl"
              :username="team.captain.riotId || team.captain.username"
              :tier-slug="team.captain.tierSlug"
              :lol-rank="team.captain.lolRank"
              :size="38"
            />
            <div class="rr-cap-text">
              <div class="rr-name-row">
                <strong>{{ team.captain.riotId || team.captain.username }}</strong>
                <span v-if="isMyTeam(team)" class="mine-tag">{{ t('draft.setup.youTag') }}</span>
                <span v-if="team.rollValue !== null" class="roll-mini-pill">
                  ROLL {{ team.rollValue }}
                </span>
              </div>
              <span class="rr-rank">
                {{ team.captain.lolRank }}
                <template v-if="state.tournament.draftMode === 'budget'">
                  · {{ t('draft.setup.captainLeftShort', { left: team.remainingBudget ?? 0 }) }}
                </template>
              </span>
            </div>
          </div>

          <div class="ready-action-col">
            <button
              v-if="isMyTeam(team) || isAdmin"
              type="button"
              class="ready-toggle-btn"
              :class="{ confirmed: team.isReady }"
              :disabled="isBusy"
              @click="emit('toggleReady', { teamId: team.id, isReady: !team.isReady })"
            >
              {{
                team.isReady
                  ? t('draft.setup.readyPhase.readyConfirmedBtn')
                  : t('draft.setup.readyPhase.confirmReadyBtn')
              }}
            </button>

            <span v-else class="ready-status-pill" :class="{ confirmed: team.isReady }">
              {{
                team.isReady
                  ? t('draft.setup.readyPhase.statusReady')
                  : t('draft.setup.readyPhase.statusWaiting')
              }}
            </span>
          </div>
        </div>
      </div>

      <div v-if="isAdmin" class="phase-footer">
        <button
          type="button"
          class="launch-btn"
          :disabled="isBusy || !allTeamsReady"
          @click="emit('launch', false)"
        >
          {{ t('draft.setup.readyPhase.launchLiveBtn') }}
        </button>

        <button
          v-if="!allTeamsReady"
          type="button"
          class="quick-launch-btn"
          :disabled="isBusy"
          @click="emit('launch', true)"
        >
          {{ t('draft.setup.readyPhase.forceLaunchBtn') }}
        </button>
      </div>
    </section>
  </div>
</template>

<style scoped>
.lobby-stage {
  position: relative;
  z-index: 2;
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 20px;
}

/* 4-шаговый верхний трек */
.lobby-stepper {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 16px 20px;
  border-radius: 14px;
  background: rgba(var(--bg-surface-rgb), 0.9);
  border: 1px solid rgba(255, 255, 255, 0.09);
}

.lobby-step {
  display: flex;
  align-items: center;
  gap: 10px;
  opacity: 0.45;
  transition: opacity 0.2s ease;
}

.lobby-step.active,
.lobby-step.done {
  opacity: 1;
}

.step-badge {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  border: 1px solid rgba(255, 255, 255, 0.22);
  flex-shrink: 0;
}

.lobby-step.active .step-badge {
  background: var(--crimson);
  border-color: var(--crimson);
  color: #fff;
  box-shadow: 0 0 14px rgba(var(--accent-primary-rgb), 0.45);
}

.lobby-step.done .step-badge {
  background: rgba(52, 211, 153, 0.18);
  border-color: #34d399;
  color: #6ee7b7;
}

.step-copy {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.step-copy strong {
  font-size: 13px;
  color: var(--pearl);
}

.step-copy span {
  font-size: 11px;
  color: var(--muted);
}

.step-connector {
  flex: 1;
  height: 1px;
  background: rgba(255, 255, 255, 0.1);
}

.step-connector.filled {
  background: #34d399;
}

/* Баннер Check-in пула */
.checkin-pool-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 11px 14px;
  border-radius: 10px;
  background: rgba(16, 185, 129, 0.1);
  border: 1px solid rgba(52, 211, 153, 0.35);
  margin-bottom: 18px;
  font-size: 12.5px;
  color: #6ee7b7;
}

.cpb-left {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.cpb-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #34d399;
}

.cpb-standby {
  font-size: 11.5px;
  font-weight: 700;
  color: #fcd34d;
}

.setup-studio {
  position: relative;
  z-index: 2;
  width: 100%;
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(340px, 0.85fr);
  gap: 20px;
  align-items: start;
}

.setup-panel,
.phase-card {
  width: 100%;
  background: rgba(var(--bg-surface-rgb), 0.88);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  padding: 26px;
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
  background: rgba(var(--bg-deep-rgb), 0.8);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--pearl);
  padding: 9px 14px;
  border-radius: 7px;
  font-size: 13px;
  cursor: pointer;
}

.seg-btn.active {
  background: rgba(var(--accent-primary-rgb), 0.2);
  border-color: var(--crimson);
  color: #fff;
}

.num-input {
  width: 84px;
  background: rgba(var(--bg-deep-rgb), 0.9);
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--pearl);
  padding: 8px 10px;
  border-radius: 7px;
}

.costs-editor {
  background: rgba(var(--bg-deep-rgb), 0.65);
  border: 1px solid rgba(255, 255, 255, 0.07);
  border-radius: 10px;
  padding: 16px;
  margin-bottom: 20px;
}

.costs-head-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 10px;
}

.costs-title {
  font-size: 12px;
  color: var(--champagne);
}

.costs-note {
  font-size: 11.5px;
  color: var(--muted);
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
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.15);
  color: var(--pearl);
  padding: 4px 6px;
  border-radius: 4px;
  text-align: center;
}

.captains-preview-box {
  margin-top: 12px;
  padding: 14px;
  border-radius: 12px;
  background: rgba(12, 11, 19, 0.82);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.box-subhead {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 12px;
  font-weight: 700;
  color: var(--pearl);
}

.box-subhead-left {
  display: inline-flex;
  align-items: center;
  gap: 10px;
}

.reset-cap-btn {
  padding: 3px 8px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--champagne);
  font-size: 11px;
  cursor: pointer;
}

.cap-manual-hint {
  margin: 5px 0 12px;
  font-size: 11.5px;
  color: var(--muted);
}

.econ-chip {
  font-size: 11.5px;
  font-weight: 600;
  color: var(--champagne);
  background: rgba(var(--accent-secondary-rgb), 0.09);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.22);
  padding: 3px 9px;
  border-radius: 999px;
}

.captains-slots-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.cap-slot-card {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 11px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(52, 211, 153, 0.28);
}

.cap-slot-card.empty {
  border-style: dashed;
  border-color: rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.015);
  min-height: 50px;
}

.cap-empty-lbl {
  font-size: 12px;
  color: var(--muted);
}

.cap-slot-info {
  min-width: 0;
  flex: 1;
}

.cap-slot-name {
  font-size: 13px;
  font-weight: 700;
  color: var(--pearl);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.cap-slot-meta {
  font-size: 11px;
  color: var(--muted);
  margin-top: 2px;
}

.cap-slot-budget {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 2px;
  flex-shrink: 0;
  padding-left: 8px;
  border-left: 1px solid rgba(255, 255, 255, 0.08);
}

.cap-cost-line {
  font-size: 10.5px;
  color: var(--muted);
}

.cap-left-line {
  font-size: 11.5px;
  font-weight: 700;
  color: #6ee7b7;
}

.cap-left-line.danger {
  color: #fda4af;
}

.slot-remove-btn {
  width: 22px;
  height: 22px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.04);
  color: var(--muted);
  cursor: pointer;
  flex-shrink: 0;
}

.slot-remove-btn:hover {
  color: #fda4af;
  border-color: rgba(244, 63, 94, 0.45);
}

.readiness-banner {
  margin-top: 16px;
  padding: 12px 14px;
  border-radius: 10px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  font-size: 12.5px;
}

.readiness-banner.ready {
  background: rgba(16, 185, 129, 0.1);
  border: 1px solid rgba(52, 211, 153, 0.35);
  color: #6ee7b7;
  font-weight: 600;
}

.readiness-banner.blocked {
  background: rgba(var(--accent-primary-rgb), 0.1);
  border: 1px solid rgba(251, 113, 133, 0.38);
  color: #fecdd3;
}

.blocker-list {
  margin: 0;
  padding-left: 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.manage-pool-cta {
  padding: 6px 12px;
  border-radius: 8px;
  background: rgba(var(--accent-primary-rgb), 0.22);
  border: 1px solid rgba(251, 113, 133, 0.45);
  color: #fff;
  font-size: 12px;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
}

.setup-footer-row,
.phase-footer {
  margin-top: 20px;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}

.launch-btn {
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  border: 0;
  color: #fff;
  padding: 13px 22px;
  border-radius: 8px;
  font-size: 12.5px;
  font-weight: 800;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  cursor: pointer;
}

.launch-btn.compact {
  padding: 9px 16px;
  font-size: 11.5px;
}

.launch-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.quick-launch-btn,
.ghost-back-btn {
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--champagne);
  padding: 11px 16px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.quick-launch-btn:disabled,
.ghost-back-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.viewer-wait-box {
  padding: 28px 16px;
  text-align: center;
  border: 1px dashed rgba(255, 255, 255, 0.14);
  border-radius: 10px;
}

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 3px 9px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.12);
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.14em;
  color: var(--accent-secondary);
}

.live-pill.sse {
  border-color: rgba(52, 211, 153, 0.4);
  color: #6ee7b7;
}

.live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
}

/* Правая карточка пула */
.lobby-pool-card {
  background: rgba(var(--bg-surface-rgb), 0.92);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 16px;
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-height: calc(100vh - 160px);
}

.lobby-pool-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.lobby-pool-head h3 {
  margin: 0;
  font-size: 14px;
  font-weight: 700;
  text-transform: uppercase;
  color: var(--pearl);
}

.pool-count-badge {
  padding: 2px 9px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--champagne);
}

.lobby-pool-tabs {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.lp-tab {
  padding: 5px 10px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--muted);
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.lp-tab.active {
  background: rgba(var(--accent-primary-rgb), 0.18);
  border-color: rgba(var(--accent-primary-rgb), 0.48);
  color: var(--pearl);
}

.lobby-search-input {
  width: 100%;
  padding: 8px 11px;
  border-radius: 9px;
  background: rgba(8, 7, 13, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: var(--pearl);
  font-size: 12.5px;
}

.lobby-roster-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
  overflow-y: auto;
  padding-right: 4px;
}

.lobby-empty {
  text-align: center;
  padding: 24px 12px;
  color: var(--muted);
  font-size: 12.5px;
}

.lobby-player-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.06);
}

.lobby-player-row.clickable {
  cursor: pointer;
}

.lobby-player-row.clickable:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.lobby-player-row.captain {
  border-color: rgba(52, 211, 153, 0.26);
  background: rgba(16, 185, 129, 0.04);
}

.lobby-player-row.is-chosen-cap {
  border-color: rgba(245, 158, 11, 0.55);
  background: rgba(245, 158, 11, 0.1);
}

.lp-main {
  min-width: 0;
  flex: 1;
}

.lp-name-line {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.lp-name {
  font-size: 12.5px;
  font-weight: 700;
  color: var(--pearl);
}

.lp-chosen-tag {
  font-size: 10px;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(245, 158, 11, 0.22);
  color: #fcd34d;
}

.lp-cap-tag {
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(16, 185, 129, 0.18);
  color: #6ee7b7;
}

.lp-bot-tag {
  font-size: 9.5px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(148, 163, 184, 0.18);
  color: #cbd5e1;
}

.lp-sub {
  font-size: 11px;
  color: var(--muted);
  margin-top: 2px;
}

.lp-cost-pill {
  font-size: 11.5px;
  font-weight: 700;
  color: var(--champagne);
  background: rgba(var(--accent-secondary-rgb), 0.1);
  padding: 3px 8px;
  border-radius: 6px;
  flex-shrink: 0;
}

.standby-drawer {
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  padding-top: 10px;
}

.standby-toggle-btn {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 10px;
  border-radius: 8px;
  background: rgba(239, 68, 68, 0.08);
  border: 1px solid rgba(248, 113, 113, 0.25);
  color: #fca5a5;
  font-size: 11.5px;
  font-weight: 700;
  cursor: pointer;
}

.standby-list {
  margin-top: 8px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  max-height: 140px;
  overflow-y: auto;
}

.standby-row {
  display: flex;
  justify-content: space-between;
  font-size: 11.5px;
  padding: 5px 8px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.02);
  color: var(--muted);
}

/* Общие стили фаз 02, 03, 04 */
.phase-header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 20px;
}

.phase-eyebrow {
  display: inline-block;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--champagne);
  margin-bottom: 4px;
}

.phase-header h2 {
  margin: 0;
  font-size: 21px;
  color: var(--pearl);
}

.phase-sub {
  margin: 5px 0 0;
  font-size: 13px;
  color: var(--muted);
}

.phase-header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

/* Фаза 02: Проверка рангов */
.rank-audit-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 14px;
}

.rank-audit-card {
  padding: 16px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.09);
  opacity: 0.55;
  transform: translateY(4px);
  transition: all 0.28s ease;
}

.rank-audit-card.verified {
  opacity: 1;
  transform: translateY(0);
  border-color: rgba(52, 211, 153, 0.35);
  background: rgba(16, 185, 129, 0.05);
}

.rac-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.rac-seed {
  font-size: 12px;
  font-weight: 800;
  color: var(--champagne);
}

.rac-status {
  font-size: 11px;
  font-weight: 700;
  color: #fcd34d;
}

.rac-status.done {
  color: #6ee7b7;
}

.rac-player {
  display: flex;
  align-items: center;
  gap: 12px;
}

.rac-info {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.rac-info strong {
  font-size: 14px;
  color: var(--pearl);
}

.rac-info span {
  font-size: 12px;
  color: var(--muted);
}

.rac-econ {
  margin-top: 12px;
  padding-top: 10px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  justify-content: space-between;
  gap: 8px;
}

.rac-econ-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 11px;
  color: var(--muted);
}

.rac-econ-item strong {
  font-size: 13px;
  color: var(--pearl);
}

.rac-econ-item strong.accent {
  color: #6ee7b7;
}

/* Фаза 03 и 04: Строки команд */
.exact-tie-banner {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 10px;
  background: rgba(245, 158, 11, 0.14);
  border: 1px solid rgba(245, 158, 11, 0.45);
  color: #fde68a;
  font-size: 13px;
  font-weight: 600;
  margin-bottom: 14px;
}

.reroll-btn {
  padding: 6px 12px;
  border-radius: 7px;
  border: 0;
  background: #f59e0b;
  color: #09080f;
  font-size: 11.5px;
  font-weight: 800;
  cursor: pointer;
}

.roll-board-list,
.ready-board-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.roll-row,
.ready-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 13px 16px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.09);
}

.roll-row.has-tie {
  border-color: rgba(245, 158, 11, 0.38);
  background: rgba(245, 158, 11, 0.06);
}

.roll-row.is-mine,
.ready-row.is-mine {
  box-shadow: inset 0 0 0 1px rgba(var(--accent-secondary-rgb), 0.45);
}

.ready-row.ready {
  border-color: rgba(52, 211, 153, 0.36);
  background: rgba(16, 185, 129, 0.06);
}

.rr-seed {
  font-size: 16px;
  font-weight: 800;
  color: var(--champagne);
  min-width: 34px;
}

.rr-captain {
  display: flex;
  align-items: center;
  gap: 12px;
  flex: 1;
  min-width: 220px;
}

.rr-cap-text {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.rr-name-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.rr-name-row strong {
  font-size: 14px;
  color: var(--pearl);
}

.mine-tag {
  font-size: 10px;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(var(--accent-secondary-rgb), 0.18);
  color: var(--champagne);
}

.tie-tag {
  font-size: 10.5px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgba(245, 158, 11, 0.2);
  color: #fcd34d;
}

.roll-mini-pill {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgba(147, 51, 234, 0.2);
  color: #e9d5ff;
}

.rr-rank {
  font-size: 12px;
  color: var(--muted);
}

.roll-dice-btn {
  padding: 9px 16px;
  border-radius: 8px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  cursor: pointer;
}

.roll-dice-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.roll-dice-result {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px;
  border-radius: 9px;
  background: rgba(16, 185, 129, 0.15);
  border: 1px solid rgba(52, 211, 153, 0.4);
}

.dice-lbl {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: #6ee7b7;
}

.roll-dice-result strong {
  font-size: 18px;
  font-weight: 800;
  color: #fff;
}

.waiting-roll-pill {
  font-size: 12px;
  color: #fcd34d;
}

.unique-rank-pill {
  font-size: 12px;
  color: var(--muted);
}

.seed-control-col {
  display: flex;
  align-items: center;
  gap: 8px;
}

.seed-arrows {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.seed-arrow-btn {
  width: 22px;
  height: 18px;
  border-radius: 4px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.05);
  color: var(--pearl);
  font-size: 10px;
  cursor: pointer;
}

.seed-arrow-btn:disabled {
  opacity: 0.3;
  cursor: not-allowed;
}

.ready-toggle-btn {
  padding: 9px 16px;
  border-radius: 8px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  background: rgba(var(--accent-secondary-rgb), 0.1);
  color: var(--accent-secondary);
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.ready-toggle-btn.confirmed {
  background: rgba(16, 185, 129, 0.14);
  color: #6ee7b7;
  border-color: rgba(52, 211, 153, 0.38);
}

.ready-status-pill {
  font-size: 12px;
  font-weight: 700;
  color: var(--muted);
}

.ready-status-pill.confirmed {
  color: #6ee7b7;
}

.viewer-status-note {
  font-size: 13px;
  color: var(--muted);
}

@media (max-width: 980px) {
  .lobby-stepper {
    flex-direction: column;
    align-items: flex-start;
  }

  .step-connector {
    display: none;
  }

  .setup-studio {
    grid-template-columns: 1fr;
  }

  .captains-slots-grid {
    grid-template-columns: 1fr;
  }
}

.lp-region-tag {
  margin-left: 4px;
}

/* mobile-responsive: draft lobby setup */
@media (max-width: 680px) {
  /* Phase 01: captain preview cards -> 2 lines without name truncation */
  .cap-slot-card:not(.empty) {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
  }

  .cap-slot-card:not(.empty) > :first-child {
    order: 1;
    flex: 0 0 auto;
  }

  .cap-slot-card:not(.empty) .cap-slot-info {
    order: 2;
    flex: 1 1 0;
    min-width: 0;
  }

  .cap-slot-card:not(.empty) .cap-slot-name {
    white-space: normal;
    overflow: visible;
    text-overflow: clip;
    overflow-wrap: anywhere;
    line-height: 1.25;
  }

  .cap-slot-card:not(.empty) .slot-remove-btn {
    order: 3;
    flex: 0 0 auto;
    margin-left: auto;
  }

  .cap-slot-card:not(.empty) .cap-slot-budget {
    order: 4;
    flex: 0 0 100%;
    display: flex;
    flex-direction: row;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 10px;
    padding-top: 7px;
    border-top: 1px solid rgba(255, 255, 255, 0.06);
    text-align: left;
  }

  .cap-slot-card:not(.empty) .cap-cost-line,
  .cap-slot-card:not(.empty) .cap-left-line {
    text-align: left;
  }

  .econ-chip {
    max-width: 100%;
    line-height: 1.35;
    border-radius: 8px;
  }

  /* Full-width action buttons */
  .setup-footer-row,
  .phase-footer {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 8px;
  }

  .setup-footer-row .launch-btn,
  .setup-footer-row .quick-launch-btn,
  .phase-footer .launch-btn {
    width: 100%;
    justify-content: center;
    text-align: center;
  }

  /* Phases 02-04: rank check, roll ties, ready check */
  .phase-header {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }

  .phase-header-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    width: 100%;
  }

  .phase-header-actions .launch-btn,
  .phase-header-actions .ghost-back-btn {
    flex: 1 1 auto;
    justify-content: center;
    text-align: center;
  }

  .rank-audit-grid {
    grid-template-columns: 1fr;
  }

  .exact-tie-banner {
    flex-wrap: wrap;
    gap: 8px;
  }

  .roll-row,
  .ready-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 10px;
  }

  .roll-row .rr-seed,
  .ready-row .seed-control-col {
    order: 1;
    flex: 0 0 auto;
  }

  .roll-row .rr-captain,
  .ready-row .rr-captain {
    order: 2;
    flex: 1 1 0;
    min-width: 0;
  }

  .rr-name-row {
    flex-wrap: wrap;
    gap: 4px 6px;
  }

  .rr-name-row strong,
  .rr-rank {
    white-space: normal;
    overflow-wrap: anywhere;
  }

  .roll-row .rr-action {
    order: 3;
    flex: 0 0 100%;
    display: flex;
    justify-content: flex-end;
  }

  .roll-row .roll-dice-btn {
    width: 100%;
    justify-content: center;
  }

  .ready-row .ready-action-col {
    order: 3;
    flex: 0 0 100%;
    display: flex;
    justify-content: stretch;
  }

  .ready-row .ready-toggle-btn {
    width: 100%;
    justify-content: center;
  }
}
</style>
