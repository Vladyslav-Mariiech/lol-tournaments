<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import DraftTeamCard from '@/components/draft/DraftTeamCard.vue'
import DraftPoolSidebar from '@/components/draft/DraftPoolSidebar.vue'
import DraftPlayerScoutModal from '@/components/draft/DraftPlayerScoutModal.vue'
import DraftPickSplash from '@/components/draft/DraftPickSplash.vue'
import type { DraftState, DraftTeamMember, PoolPlayer } from '@/types/draft'

const props = defineProps<{
  tournamentId: number
  state: DraftState
  currentUserId?: number
  isAuthenticated: boolean
  isAdmin: boolean
  isBusy: boolean
  isMuted: boolean
  isRealtimeConnected: boolean
}>()

const emit = defineEmits<{
  pick: [player: PoolPlayer]
  autoPick: [completeAll: boolean]
  reset: []
  toggleMute: []
  newPick: []
}>()

const { t } = useI18n()

const inspectedRosterMember = ref<DraftTeamMember | null>(null)
const hoveredPlayer = ref<PoolPlayer | null>(null)
const showHistoryPopover = ref(false)
const confirmReset = ref(false)
const activeFocusTeamId = ref<number | null>(null)
const highlightedTeamId = ref<number | null>(null)
const teamsColumnRef = ref<HTMLElement | null>(null)
let highlightTimer: ReturnType<typeof setTimeout> | null = null

const isBudgetMode = computed(() => props.state.tournament.draftMode === 'budget')

const showPoolSidebar = computed(() =>
  Boolean(props.state.initialized && (props.state.pool.length > 0 || props.state.currentPick)),
)

const canUserPick = computed(() => {
  if (!props.state.currentPick || !props.isAuthenticated) return false
  if (props.isAdmin) return true
  return props.currentUserId === props.state.currentPick.captainUserId
})

const myTeamInfo = computed(() => {
  const uid = props.currentUserId
  if (!uid || !props.state.initialized) return null

  for (const team of props.state.teams) {
    if (team.captain.userId === uid) {
      return { team, role: 'captain' as const }
    }
    const pickedSlot = team.roster.find((m) => m.userId === uid)
    if (pickedSlot) {
      return { team, role: 'player' as const, roundNumber: pickedSlot.roundNumber }
    }
  }
  return null
})

const isUserInPool = computed(() => {
  const uid = props.currentUserId
  if (!uid || !props.state.initialized) return false
  return props.state.pool.some((p) => p.userId === uid)
})

const completedPicks = computed(() =>
  (props.state.picks ?? []).filter((p) => p.pickedPlayer !== null),
)

function shortTeamLabel(teamName: string): string {
  return teamName.replace(/^Team\s+/i, '')
}

function triggerTeamHighlight(teamId: number) {
  if (highlightTimer) clearTimeout(highlightTimer)
  highlightedTeamId.value = null
  requestAnimationFrame(() => {
    highlightedTeamId.value = teamId
    highlightTimer = setTimeout(() => {
      highlightedTeamId.value = null
    }, 1500)
  })
}

function onTeamsScroll() {
  const container = teamsColumnRef.value
  if (!container) return
  const cards = Array.from(container.querySelectorAll<HTMLElement>('[data-team-id]'))
  const topEdge = container.getBoundingClientRect().top + 40
  for (const card of cards) {
    const rect = card.getBoundingClientRect()
    if (rect.bottom > topEdge) {
      const id = Number(card.dataset.teamId)
      if (Number.isFinite(id)) activeFocusTeamId.value = id
      break
    }
  }
}

function scrollToTeam(teamId: number) {
  activeFocusTeamId.value = teamId
  triggerTeamHighlight(teamId)
  const container = teamsColumnRef.value
  if (!container) return
  const target = container.querySelector(`[data-team-id="${teamId}"]`) as HTMLElement | null
  if (target) {
    target.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }
}

watch(
  () => props.state.currentPick?.teamId,
  (teamId) => {
    if (teamId) {
      scrollToTeam(teamId)
    }
  },
)

function handlePick(player: PoolPlayer) {
  hoveredPlayer.value = null
  emit('pick', player)
}

function handleResetConfirm() {
  confirmReset.value = false
  showHistoryPopover.value = false
  emit('reset')
}

function onDraftKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape') {
    showHistoryPopover.value = false
    confirmReset.value = false
  }
}

onMounted(() => {
  window.addEventListener('keydown', onDraftKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onDraftKeydown)
  if (highlightTimer) clearTimeout(highlightTimer)
})
</script>

<template>
  <div class="live-arena-root">
    <div class="ambient-backdrop" aria-hidden="true"></div>

    <!-- Эфирная вспышка при новом пике -->
    <DraftPickSplash :picks="state.picks" @new-pick="emit('newPick')" />

    <!-- ВЕРХНИЙ HUD СТУДИИ -->
    <header class="studio-hud">
      <div class="hud-inner">
        <div class="hud-main-row">
          <!-- Быстрый переход по командам -->
          <div class="team-jumper-strip" role="navigation" aria-label="Teams">
            <button
              v-for="tm in state.teams"
              :key="tm.id"
              type="button"
              class="team-jump-pill"
              :class="{
                active: activeFocusTeamId === tm.id,
                picking: state.currentPick?.teamId === tm.id,
                mine: myTeamInfo?.team.id === tm.id,
              }"
              @click="scrollToTeam(tm.id)"
            >
              <span class="tjp-seed">#{{ tm.seedOrder }}</span>
              <span class="tjp-name">{{ shortTeamLabel(tm.name) }}</span>
              <span v-if="isBudgetMode" class="tjp-pts">
                {{ tm.captainCost + tm.picksCost }}/{{ state.tournament.teamBudget }}
              </span>
            </button>
          </div>

          <!-- Центральный статус эфира / перехода к сетке -->
          <div class="hud-live-center">
            <template v-if="state.currentPick">
              <span class="live-pill" :class="{ sse: isRealtimeConnected }">
                <span class="live-dot"></span>
                {{ isRealtimeConnected ? 'INSTANT LIVE' : 'LIVE' }}
              </span>
              <span class="hud-round">
                {{
                  t('draft.command.roundProgress', {
                    current: state.currentPick.roundNumber,
                    total: 4,
                  })
                }}
              </span>
              <span class="hud-sep">•</span>
              <span class="hud-pick">
                {{ t('draft.command.pickNumber', { number: state.currentPick.pickNumber }) }}
              </span>
              <span class="hud-sep">→</span>
              <strong class="hud-team">{{ shortTeamLabel(state.currentPick.teamName) }}</strong>
            </template>
            <template v-else>
              <strong class="completed-pill">✓ {{ t('draft.command.completed') }}</strong>
              <router-link :to="`/tournaments/${tournamentId}/bracket`" class="hud-bracket-cta">
                {{ t('draft.header.goToBracket') }}
              </router-link>
            </template>
          </div>

          <!-- Правая панель: роль игрока + круглые SVG-кнопки -->
          <div class="hud-controls">
            <template v-if="myTeamInfo || isUserInPool">
              <span
                v-if="
                  myTeamInfo?.role === 'captain' && state.currentPick?.teamId === myTeamInfo.team.id
                "
                class="role-status turn"
              >
                {{ t('draft.command.yourTurn') }}
              </span>
              <span v-else-if="myTeamInfo?.role === 'captain'" class="role-status">
                {{
                  t('draft.command.youCaptain', {
                    team: shortTeamLabel(myTeamInfo.team.name),
                    seed: myTeamInfo.team.seedOrder,
                  })
                }}
              </span>
              <span v-else-if="myTeamInfo?.role === 'player'" class="role-status drafted">
                {{
                  t('draft.command.youDrafted', {
                    team: myTeamInfo.team.name,
                    round: myTeamInfo.roundNumber,
                  })
                }}
              </span>
              <span v-else-if="isUserInPool" class="role-status">
                {{ t('draft.command.youInPool') }}
              </span>
            </template>

            <!-- Круглая кнопка: Журнал пиков -->
            <button
              type="button"
              class="round-icon-btn"
              :class="{ active: showHistoryPopover }"
              :data-tooltip="t('draft.ticker.historyBtn', { count: completedPicks.length })"
              @click.stop="showHistoryPopover = !showHistoryPopover"
            >
              <svg
                width="16"
                height="16"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
                <polyline points="14 2 14 8 20 8" />
                <line x1="8" y1="13" x2="16" y2="13" />
                <line x1="8" y1="17" x2="13" y2="17" />
              </svg>
              <span class="round-btn-badge">{{ completedPicks.length }}</span>
            </button>

            <!-- Круглая кнопка: Звук -->
            <button
              type="button"
              class="round-icon-btn"
              :class="{ active: !isMuted }"
              :data-tooltip="isMuted ? t('draft.header.unmuteTitle') : t('draft.header.muteTitle')"
              @click="emit('toggleMute')"
            >
              <svg
                v-if="!isMuted"
                width="16"
                height="16"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5" />
                <path d="M15.54 8.46a5 5 0 0 1 0 7.07" />
                <path d="M19.07 4.93a10 10 0 0 1 0 14.14" />
              </svg>
              <svg
                v-else
                width="16"
                height="16"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
                aria-hidden="true"
              >
                <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5" />
                <line x1="23" y1="9" x2="17" y2="15" />
                <line x1="17" y1="9" x2="23" y2="15" />
              </svg>
            </button>

            <!-- Админ-действия круглыми иконками -->
            <template v-if="isAdmin">
              <button
                v-if="state.currentPick"
                type="button"
                class="round-icon-btn"
                :disabled="isBusy"
                :data-tooltip="t('draft.header.autoPickTooltip')"
                @click="emit('autoPick', false)"
              >
                <svg
                  width="16"
                  height="16"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <rect x="3" y="3" width="18" height="18" rx="3" />
                  <circle cx="8.5" cy="8.5" r="1" fill="currentColor" />
                  <circle cx="15.5" cy="8.5" r="1" fill="currentColor" />
                  <circle cx="12" cy="12" r="1" fill="currentColor" />
                  <circle cx="8.5" cy="15.5" r="1" fill="currentColor" />
                  <circle cx="15.5" cy="15.5" r="1" fill="currentColor" />
                </svg>
              </button>

              <button
                v-if="state.currentPick"
                type="button"
                class="round-icon-btn accent"
                :disabled="isBusy"
                :data-tooltip="t('draft.header.completeAllTooltip')"
                @click="emit('autoPick', true)"
              >
                <svg
                  width="16"
                  height="16"
                  viewBox="0 0 24 24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <path d="M18 6 7 17l-5-5" />
                  <path d="m22 10-7.5 7.5L13 16" />
                </svg>
              </button>

              <div class="reset-wrap">
                <button
                  type="button"
                  class="round-icon-btn danger"
                  :class="{ active: confirmReset }"
                  :disabled="isBusy"
                  :data-tooltip="t('draft.header.reset')"
                  @click.stop="confirmReset = !confirmReset"
                >
                  <svg
                    width="15"
                    height="15"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                  >
                    <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8" />
                    <path d="M3 3v5h5" />
                  </svg>
                </button>

                <Transition name="popover-fade">
                  <div v-if="confirmReset" class="reset-confirm-popover" @click.stop>
                    <span>{{ t('draft.header.reset') }}?</span>
                    <button
                      type="button"
                      class="rc-yes"
                      :disabled="isBusy"
                      @click="handleResetConfirm"
                    >
                      ✓
                    </button>
                    <button type="button" class="rc-no" @click="confirmReset = false">✕</button>
                  </div>
                </Transition>
              </div>
            </template>
          </div>
        </div>
      </div>

      <!-- Лёгкое модальное окно журнала пиков -->
      <Teleport to="body">
        <Transition name="popover-fade">
          <div
            v-if="showHistoryPopover"
            class="history-modal-backdrop"
            @click="showHistoryPopover = false"
          >
            <div class="history-modal-dialog" @click.stop>
              <div class="popover-head">
                <span>{{ t('draft.ticker.historyTitle') }} ({{ completedPicks.length }})</span>
                <button type="button" class="close-pop" @click="showHistoryPopover = false">✕</button>
              </div>

              <div class="seeding-strip">
                <span class="seed-lbl">{{ t('draft.ticker.seedingOrder') }}</span>
                <span v-for="tm in state.teams" :key="tm.id" class="seed-badge">
                  #{{ tm.seedOrder }} {{ shortTeamLabel(tm.name) }}
                  <template v-if="tm.rollValue !== null">({{ tm.rollValue }})</template>
                </span>
              </div>

              <div class="history-list">
                <div v-if="completedPicks.length === 0" class="history-empty">
                  {{ t('draft.ticker.noPicksYet') }}
                </div>

                <div v-for="p in [...completedPicks].reverse()" :key="p.id" class="history-row">
                  <template v-if="p.pickedPlayer">
                    <span class="h-num">#{{ p.pickNumber }} · R{{ p.roundNumber }}</span>
                    <span class="h-team">{{ shortTeamLabel(p.teamName) }}</span>
                    <span class="h-arrow">→</span>
                    <strong class="h-player">
                      {{ p.pickedPlayer.riotId || p.pickedPlayer.username }}
                    </strong>
                    <span class="h-rank">{{ p.pickedPlayer.lolRank.split(' (')[0] }}</span>
                    <span v-if="isBudgetMode" class="h-cost">{{ p.pickedPlayer.cost }} pts</span>
                  </template>
                </div>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>
    </header>

    <!-- РАБОЧАЯ АРЕНА КОМАНД И ПУЛА -->
    <div class="arena-workspace" :class="{ 'full-showcase': !showPoolSidebar }">
      <div ref="teamsColumnRef" class="teams-column" @scroll.passive="onTeamsScroll">
        <DraftTeamCard
          v-for="team in state.teams"
          :key="team.id"
          :team="team"
          :is-turn="state.currentPick?.teamId === team.id"
          :is-my-team="myTeamInfo?.team.id === team.id"
          :is-budget-mode="isBudgetMode"
          :team-budget="state.tournament.teamBudget"
          :current-user-id="currentUserId"
          :hovered-player="hoveredPlayer"
          :is-highlighted="highlightedTeamId === team.id"
          @inspect-player="(member) => (inspectedRosterMember = member)"
        />
      </div>

      <DraftPoolSidebar
        v-if="showPoolSidebar"
        :pool="state.pool"
        :can-user-pick="canUserPick"
        :is-budget-mode="isBudgetMode"
        :is-busy="isBusy"
        :current-user-id="currentUserId"
        @pick="handlePick"
        @hover-player="(p) => (hoveredPlayer = p)"
      />
    </div>

    <DraftPlayerScoutModal
      :player="inspectedRosterMember"
      :can-user-pick="false"
      :is-budget-mode="isBudgetMode"
      :is-busy="false"
      :readonly="true"
      @close="inspectedRosterMember = null"
    />
  </div>
</template>

<style scoped>
.live-arena-root {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.ambient-backdrop {
  position: fixed;
  inset: 0;
  pointer-events: none;
  z-index: 0;
  background:
    radial-gradient(ellipse 65% 45% at 22% 10%, rgba(225, 29, 72, 0.08) 0%, transparent 65%),
    radial-gradient(ellipse 55% 40% at 82% 85%, rgba(216, 195, 165, 0.05) 0%, transparent 65%);
}

/* ВЕРХНИЙ HUD СТУДИИ */
.studio-hud {
  position: relative;
  z-index: 25;
  flex-shrink: 0;
  background: rgba(11, 10, 18, 0.94);
  backdrop-filter: blur(18px);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  padding: 8px 0;
}

.hud-inner {
  width: 97%;
  max-width: 1840px;
  margin: 0 auto;
}

.hud-main-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

/* Быстрый навигатор по командам в HUD */
.team-jumper-strip {
  display: flex;
  align-items: center;
  gap: 6px;
  overflow-x: auto;
  max-width: 100%;
  padding: 2px 0;
  scrollbar-width: none;
}

.team-jumper-strip::-webkit-scrollbar {
  display: none;
}

.team-jump-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--muted);
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
  transition: all 0.16s ease;
}

.team-jump-pill:hover {
  color: var(--pearl);
  border-color: rgba(216, 195, 165, 0.35);
  background: rgba(255, 255, 255, 0.06);
}

.team-jump-pill.active {
  color: var(--pearl);
  border-color: rgba(216, 195, 165, 0.45);
  background: rgba(216, 195, 165, 0.09);
}

.team-jump-pill.picking {
  border-color: rgba(225, 29, 72, 0.65);
  background: rgba(225, 29, 72, 0.15);
  color: #fff;
  box-shadow: 0 0 12px rgba(225, 29, 72, 0.28);
}

.tjp-seed {
  font-size: 10px;
  font-weight: 800;
  color: var(--champagne);
}

.tjp-pts {
  font-size: 10.5px;
  color: var(--muted);
}

.hud-live-center {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  padding: 6px 14px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.09);
  font-size: 12.5px;
}

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 2px 8px;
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

.hud-round {
  color: var(--champagne);
  font-weight: 700;
}

.hud-team {
  color: #fda4af;
}

.completed-pill {
  color: #6ee7b7;
}

.hud-bracket-cta {
  display: inline-flex;
  align-items: center;
  padding: 5px 12px;
  border-radius: 7px;
  background: #e11d48;
  color: #fff;
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-decoration: none;
  margin-left: 6px;
  transition: background 0.16s ease, transform 0.16s ease;
}

.hud-bracket-cta:hover {
  background: #be123c;
  transform: translateY(-1px);
}

.hud-controls {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.role-status {
  padding: 5px 11px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(216, 195, 165, 0.1);
  border: 1px solid rgba(216, 195, 165, 0.25);
  color: var(--champagne);
}

.role-status.turn {
  background: rgba(225, 29, 72, 0.22);
  border-color: var(--crimson);
  color: #fff;
}

.role-status.drafted {
  background: rgba(52, 211, 153, 0.12);
  border-color: rgba(52, 211, 153, 0.35);
  color: #6ee7b7;
}

/* Круглые SVG-кнопки управления в HUD */
.round-icon-btn {
  position: relative;
  width: 34px;
  height: 34px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: var(--pearl);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: all 0.16s ease;
}

.round-icon-btn:hover:not(:disabled) {
  border-color: rgba(216, 195, 165, 0.45);
  background: rgba(255, 255, 255, 0.09);
  color: var(--champagne);
  transform: translateY(-1px);
}

.round-icon-btn.active {
  border-color: rgba(216, 195, 165, 0.45);
  background: rgba(216, 195, 165, 0.12);
  color: var(--champagne);
}

.round-icon-btn.accent {
  border-color: rgba(225, 29, 72, 0.45);
  background: rgba(225, 29, 72, 0.15);
  color: #fda4af;
}

.round-icon-btn.danger {
  border-color: rgba(248, 113, 113, 0.35);
  color: #fca5a5;
}

.round-icon-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.round-icon-btn[data-tooltip]::after {
  content: attr(data-tooltip);
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  padding: 5px 9px;
  border-radius: 7px;
  background: rgba(12, 11, 20, 0.96);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: var(--pearl);
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  pointer-events: none;
  opacity: 0;
  transform: translateY(-3px);
  transition: opacity 0.14s ease, transform 0.14s ease;
  z-index: 60;
}

.round-icon-btn[data-tooltip]:hover::after {
  opacity: 1;
  transform: translateY(0);
}

.round-btn-badge {
  position: absolute;
  top: -4px;
  right: -4px;
  min-width: 16px;
  height: 16px;
  padding: 0 4px;
  border-radius: 999px;
  background: var(--crimson);
  color: #fff;
  font-size: 9.5px;
  font-weight: 800;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.reset-wrap {
  position: relative;
}

.reset-confirm-popover {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 7px 11px;
  border-radius: 10px;
  background: rgba(18, 14, 24, 0.98);
  border: 1px solid rgba(248, 113, 113, 0.45);
  box-shadow: 0 12px 28px rgba(0, 0, 0, 0.65);
  font-size: 11.5px;
  font-weight: 700;
  color: #fecaca;
  white-space: nowrap;
  z-index: 65;
}

.rc-yes,
.rc-no {
  width: 24px;
  height: 24px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.15);
  background: rgba(255, 255, 255, 0.06);
  color: var(--pearl);
  cursor: pointer;
}

.rc-yes {
  background: rgba(225, 29, 72, 0.28);
  border-color: rgba(225, 29, 72, 0.55);
  color: #fff;
}

/* РАБОЧАЯ АРЕНА КОМАНД И ПУЛА */
.arena-workspace {
  flex: 1;
  min-height: 0;
  display: grid;
  grid-template-columns: minmax(0, 1.55fr) minmax(350px, 0.95fr);
  gap: 16px;
  align-items: stretch;
  overflow: hidden;
  padding-top: 10px;
}

.arena-workspace.full-showcase {
  grid-template-columns: 1fr;
}

.teams-column {
  min-height: 0;
  height: 100%;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding-right: 6px;
  padding-bottom: 12px;
  scroll-behavior: smooth;
}

.teams-column::-webkit-scrollbar {
  width: 6px;
}

.teams-column::-webkit-scrollbar-thumb {
  background: rgba(216, 195, 165, 0.22);
  border-radius: 999px;
}

/* Модальное окно журнала пиков */
.history-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 120;
  background: rgba(5, 4, 10, 0.72);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.history-modal-dialog {
  width: min(680px, 95vw);
  max-height: 82vh;
  display: flex;
  flex-direction: column;
  background: rgba(14, 12, 23, 0.98);
  border: 1px solid rgba(216, 195, 165, 0.35);
  border-radius: 14px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8);
  overflow: hidden;
  color: #f4f1f8;
}

.popover-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 12px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  font-size: 12.5px;
  font-weight: 700;
  color: #d8c3a5;
}

.close-pop {
  background: transparent;
  border: 0;
  color: #9892a6;
  cursor: pointer;
  font-size: 14px;
}

.seeding-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 8px 16px;
  background: rgba(255, 255, 255, 0.025);
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 11px;
}

.seed-lbl {
  color: #9892a6;
  font-weight: 600;
}

.seed-badge {
  padding: 2px 7px;
  border-radius: 5px;
  background: rgba(216, 195, 165, 0.09);
  color: #d8c3a5;
}

.history-list {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 10px 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.history-empty {
  padding: 22px;
  text-align: center;
  font-size: 12px;
  color: #9892a6;
}

.history-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.025);
  font-size: 12px;
}

.h-num {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 11px;
  color: #9892a6;
}

.h-team {
  color: #fda4af;
  font-weight: 700;
}

.h-arrow {
  color: #9892a6;
}

.h-player {
  color: #f4f1f8;
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.h-rank {
  font-size: 11px;
  color: #9892a6;
}

.h-cost {
  font-size: 11px;
  font-weight: 700;
  color: #d8c3a5;
}

.popover-fade-enter-active,
.popover-fade-leave-active {
  transition: all 0.16s ease;
}

.popover-fade-enter-from,
.popover-fade-leave-to {
  opacity: 0;
  transform: translateY(-4px);
}

@media (max-width: 1024px) {
  .arena-workspace {
    grid-template-columns: 1fr;
    overflow: visible;
  }
  .teams-column {
    height: auto;
    overflow: visible;
  }
}
</style>
