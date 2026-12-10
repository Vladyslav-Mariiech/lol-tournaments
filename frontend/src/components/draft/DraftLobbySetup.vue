<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import type { DraftState, PoolPlayer } from '@/types/draft'

export interface StartDraftPayload {
  teamCount: 4 | 8 | 12 | 16
  draftMode: 'budget' | 'free'
  teamBudget: number
  rankCosts: Record<string, number>
}

const COST_TIERS = ['Challenger', 'Grandmaster', 'Master', 'Diamond', 'Emerald', 'Platinum', 'Gold']

const props = defineProps<{
  tournamentId: number
  state: DraftState
  isAdmin: boolean
  isBusy: boolean
  isRealtimeConnected: boolean
}>()

const emit = defineEmits<{
  start: [payload: StartDraftPayload]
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

const lobbyRosterFilter = ref<'all' | 'captains' | 'players'>('all')
const lobbySearch = ref('')
const hasHydratedSetup = ref(false)

watch(
  [teamCount, draftMode, teamBudget],
  ([cnt, mode, budget]) => {
    wsEntry.value.draftPreviewTeamsCount = cnt
    wsEntry.value.draftPreviewMode = mode
    wsEntry.value.draftPreviewBudget =
      typeof budget === 'number' && Number.isFinite(budget) && budget > 0 ? budget : null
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

const lobbyWillingCaptains = computed(() =>
  lobbyPlayersWithLiveCost.value.filter((p) => p.isCaptainWilling),
)

const selectedCaptainsPreview = computed(() => {
  const ready = lobbyWillingCaptains.value.slice(0, teamCount.value)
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
  const totalPlayers =
    props.state.poolStats?.totalRegistrations ?? lobbyPlayersWithLiveCost.value.length
  const totalCaptains =
    props.state.poolStats?.willingCaptains ?? lobbyWillingCaptains.value.length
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

  const chosenCapIds = new Set(
    lobbyWillingCaptains.value.slice(0, requiredCaptains).map((c) => c.id),
  )
  const nonCaptainsSorted = lobbyPlayersWithLiveCost.value
    .filter((p) => !chosenCapIds.has(p.id))
    .map((p) => p.liveCost)
    .sort((a, b) => a - b)

  const cheapestFourSum = nonCaptainsSorted.slice(0, 4).reduce((acc, v) => acc + v, 0)
  const cheapestAllPicksSum = nonCaptainsSorted
    .slice(0, requiredCaptains * 4)
    .reduce((acc, v) => acc + v, 0)
  const captainsCostSum = lobbyWillingCaptains.value
    .slice(0, requiredCaptains)
    .reduce((acc, c) => acc + c.liveCost, 0)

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
      for (const cap of lobbyWillingCaptains.value.slice(0, requiredCaptains)) {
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
    if (lobbyRosterFilter.value === 'captains' && !p.isCaptainWilling) return false
    if (lobbyRosterFilter.value === 'players' && p.isCaptainWilling) return false
    if (!q) return true
    const name = (p.riotId || p.username || '').toLowerCase()
    const rank = (p.lolRank || '').toLowerCase()
    return name.includes(q) || rank.includes(q)
  })
})

function handleLaunch() {
  if (props.isBusy || !lobbyReadiness.value.canStart) return
  const goldCost = Number(editableCosts.value.Gold ?? 1)
  emit('start', {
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
  })
}
</script>

<template>
  <div class="lobby-stage">
    <section class="setup-studio">
      <div class="setup-panel">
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

          <!-- Предпросмотр корзины капитанов -->
          <div class="captains-preview-box">
            <div class="box-subhead">
              <span>
                {{
                  t('draft.setup.captainsPreviewTitle', {
                    ready: Math.min(lobbyWillingCaptains.length, teamCount),
                    needed: teamCount,
                  })
                }}
              </span>
              <span v-if="draftMode === 'budget'" class="econ-chip">
                {{
                  t('draft.setup.economySummary', {
                    total: lobbyReadiness.totalCap,
                    minCost: lobbyReadiness.minTotalCost,
                  })
                }}
              </span>
            </div>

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
                <span>✓ {{ t('draft.setup.readinessReady') }}</span>
              </template>
              <template v-else>
                <ul class="blocker-list">
                  <li v-for="(msg, idx) in lobbyReadiness.blockers" :key="idx">⚠ {{ msg }}</li>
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

          <div class="setup-footer">
            <button
              type="button"
              class="launch-btn"
              :disabled="isBusy || !lobbyReadiness.canStart"
              @click="handleLaunch"
            >
              🎲 {{ t('draft.setup.launchBtn') }}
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
            :class="{ captain: player.isCaptainWilling }"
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
                <span v-if="player.isCaptainWilling" class="lp-cap-tag">
                  ★ {{ t('draft.setup.captainChip') }}
                </span>
                <span v-if="player.isBot" class="lp-bot-tag">BOT</span>
              </div>
              <div class="lp-sub">
                <span>{{ player.lolRank.split(' (')[0] }}</span>
                <span v-if="player.region">· {{ player.region }}</span>
              </div>
            </div>
            <div v-if="draftMode === 'budget'" class="lp-cost-pill">
              {{ player.liveCost }} {{ t('draft.setup.ptsUnit') }}
            </div>
          </div>
        </div>
      </aside>
    </section>
  </div>
</template>

<style scoped>
.lobby-stage {
  position: relative;
  z-index: 2;
  width: 100%;
  padding: 0;
  margin: 0;
}

.setup-studio {
  position: relative;
  z-index: 2;
  width: 100%;
  margin: 0;
  display: grid;
  grid-template-columns: minmax(0, 1.35fr) minmax(340px, 0.85fr);
  gap: 20px;
  align-items: start;
}

.setup-panel {
  width: 100%;
  margin: 0;
  background: rgba(14, 12, 22, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  padding: 28px;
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
  margin-bottom: 0;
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
  background: #07060b;
  border: 1px solid rgba(255, 255, 255, 0.15);
  color: var(--pearl);
  padding: 4px 6px;
  border-radius: 4px;
  text-align: center;
}

.captains-preview-box {
  margin-top: 16px;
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
  margin-bottom: 10px;
}

.econ-chip {
  font-size: 11.5px;
  font-weight: 600;
  color: var(--champagne);
  background: rgba(216, 195, 165, 0.09);
  border: 1px solid rgba(216, 195, 165, 0.22);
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
  border: 1px solid rgba(52, 211, 153, 0.25);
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
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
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
  background: rgba(225, 29, 72, 0.1);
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
  background: rgba(225, 29, 72, 0.22);
  border: 1px solid rgba(251, 113, 133, 0.45);
  color: #fff;
  font-size: 12px;
  font-weight: 700;
  text-decoration: none;
  white-space: nowrap;
}

.manage-pool-cta:hover {
  background: rgba(225, 29, 72, 0.35);
}

.setup-footer {
  margin-top: 18px;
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

.launch-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
  transform: none;
  box-shadow: none;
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
  color: #d8c3a5;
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
  box-shadow: 0 0 8px #34d399;
}

/* ПРАВАЯ КАРТОЧКА ПУЛА В ЛОББИ */
.lobby-pool-card {
  background: rgba(16, 14, 24, 0.92);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 16px;
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-height: calc(100vh - 140px);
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
  letter-spacing: 0.03em;
  text-transform: uppercase;
  color: var(--pearl);
}

.pool-count-badge {
  padding: 2px 9px;
  border-radius: 999px;
  font-size: 12px;
  font-weight: 700;
  background: rgba(216, 195, 165, 0.14);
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
  background: rgba(225, 29, 72, 0.18);
  border-color: rgba(225, 29, 72, 0.48);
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

.lobby-player-row.captain {
  border-color: rgba(52, 211, 153, 0.28);
  background: rgba(16, 185, 129, 0.05);
}

.lp-main {
  min-width: 0;
  flex: 1;
}

.lp-name-line {
  display: flex;
  align-items: center;
  gap: 6px;
}

.lp-name {
  font-size: 12.5px;
  font-weight: 700;
  color: var(--pearl);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.lp-cap-tag {
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(16, 185, 129, 0.18);
  color: #6ee7b7;
  flex-shrink: 0;
}

.lp-bot-tag {
  font-size: 9.5px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.22);
  color: #d8b4fe;
  flex-shrink: 0;
}

.lp-sub {
  font-size: 11px;
  color: var(--muted);
  display: flex;
  gap: 5px;
  margin-top: 2px;
}

.lp-cost-pill {
  font-size: 12px;
  font-weight: 800;
  color: var(--champagne);
  background: rgba(216, 195, 165, 0.1);
  border: 1px solid rgba(216, 195, 165, 0.24);
  padding: 3px 8px;
  border-radius: 8px;
  flex-shrink: 0;
}

@media (max-width: 1080px) {
  .setup-studio {
    grid-template-columns: 1fr;
  }
  .lobby-pool-card {
    max-height: 520px;
  }
}

@media (max-width: 680px) {
  .captains-slots-grid {
    grid-template-columns: 1fr;
  }
}
</style>
