<script setup lang="ts">
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import DraftTeamCard from '@/components/draft/DraftTeamCard.vue'
import DraftPoolSidebar from '@/components/draft/DraftPoolSidebar.vue'
import DraftPlayerScoutModal from '@/components/draft/DraftPlayerScoutModal.vue'
import DraftPickSplash from '@/components/draft/DraftPickSplash.vue'
import type { CanonicalRole } from '@/utils/lolRoles'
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
  assignRole: [payload: { teamId: number; registrationId: number; role: CanonicalRole }]
}>()

const { t } = useI18n()

const headerSlotsReady = ref(false)
const inspectedRosterMember = ref<DraftTeamMember | null>(null)
const hoveredPlayer = ref<PoolPlayer | null>(null)
const showHistoryPopover = ref(false)
const showAdminMenu = ref(false)
const confirmReset = ref(false)
const activeFocusTeamId = ref<number | null>(null)
const highlightedTeamId = ref<number | null>(null)
const teamsColumnRef = ref<HTMLElement | null>(null)
let highlightTimer: ReturnType<typeof setTimeout> | null = null
let autoScrollTimer: ReturnType<typeof setTimeout> | null = null

const isBudgetMode = computed(() => props.state.tournament.draftMode === 'budget')

const isPoolManuallyExpanded = ref(false)

const hasPoolDrawer = computed(() =>
  Boolean(props.state.initialized && (props.state.pool.length > 0 || props.state.currentPick)),
)

const isPoolExpanded = computed(() => {
  if (!hasPoolDrawer.value) return false
  if (props.state.currentPick) return true
  return isPoolManuallyExpanded.value
})

watch(
  () => Boolean(props.state.currentPick),
  (isActive) => {
    if (!isActive) {
      isPoolManuallyExpanded.value = false
    }
  },
)

const showSecondaryHudBar = computed(() => props.state.teams.length > 4)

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

const playerStatusBadge = computed<{
  label: string
  tone: 'default' | 'turn' | 'drafted'
} | null>(() => {
  if (
    myTeamInfo.value?.role === 'captain' &&
    props.state.currentPick?.teamId === myTeamInfo.value.team.id
  ) {
    return { label: t('draft.command.yourTurn'), tone: 'turn' }
  }
  if (myTeamInfo.value?.role === 'captain') {
    return {
      label: t('draft.command.youCaptain', {
        team: shortTeamLabel(myTeamInfo.value.team.name),
        seed: myTeamInfo.value.team.seedOrder,
      }),
      tone: 'default',
    }
  }
  if (myTeamInfo.value?.role === 'player') {
    return {
      label: t('draft.command.youDrafted', {
        team: myTeamInfo.value.team.name,
        round: myTeamInfo.value.roundNumber,
      }),
      tone: 'drafted',
    }
  }
  if (isUserInPool.value) {
    return { label: t('draft.command.youInPool'), tone: 'default' }
  }
  return null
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

function scrollToTeam(teamId: number, force = true) {
  activeFocusTeamId.value = teamId
  triggerTeamHighlight(teamId)
  const container = teamsColumnRef.value
  if (!container) return
  const target = container.querySelector(`[data-team-id="${teamId}"]`) as HTMLElement | null
  if (!target) return

  if (!force) {
    const cRect = container.getBoundingClientRect()
    const tRect = target.getBoundingClientRect()
    const isAlreadyVisible = tRect.top >= cRect.top - 10 && tRect.bottom <= cRect.bottom + 10
    if (isAlreadyVisible) return
  }

  target.scrollIntoView({
    behavior: 'smooth',
    block: force ? 'start' : 'nearest',
  })
}

watch(
  () => props.state.currentPick?.teamId,
  (teamId) => {
    if (autoScrollTimer) {
      clearTimeout(autoScrollTimer)
      autoScrollTimer = null
    }
    if (!teamId) return
    autoScrollTimer = setTimeout(() => {
      scrollToTeam(teamId, false)
    }, 550)
  },
)

function handlePick(player: PoolPlayer) {
  hoveredPlayer.value = null
  emit('pick', player)
}

function toggleAdminMenu() {
  showAdminMenu.value = !showAdminMenu.value
  if (!showAdminMenu.value) {
    confirmReset.value = false
  }
}

function handleAdminAutoPick(completeAll: boolean) {
  showAdminMenu.value = false
  confirmReset.value = false
  emit('autoPick', completeAll)
}

function handleResetConfirm() {
  confirmReset.value = false
  showAdminMenu.value = false
  showHistoryPopover.value = false
  emit('reset')
}

function onDraftKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape') {
    showHistoryPopover.value = false
    showAdminMenu.value = false
    confirmReset.value = false
  }
}

function onDocumentClick(e: MouseEvent) {
  const target = e.target as HTMLElement | null
  if (!target?.closest('.header-admin-dropdown-wrap')) {
    showAdminMenu.value = false
    confirmReset.value = false
  }
}

onMounted(async () => {
  window.addEventListener('keydown', onDraftKeydown)
  document.addEventListener('click', onDocumentClick)
  await nextTick()
  headerSlotsReady.value = Boolean(document.getElementById('header-draft-controls-slot'))
})

onUnmounted(() => {
  window.removeEventListener('keydown', onDraftKeydown)
  document.removeEventListener('click', onDocumentClick)
  if (highlightTimer) clearTimeout(highlightTimer)
  if (autoScrollTimer) clearTimeout(autoScrollTimer)
})
</script>

<template>
  <div class="live-arena-root">
    <div class="ambient-backdrop" aria-hidden="true"></div>

    <!-- Эфирная вспышка при новом пике -->
    <DraftPickSplash :picks="state.picks" :pool-open="isPoolExpanded" @new-pick="emit('newPick')" />

    <!-- Компактный индикатор текущего пика в верхней шапке AppHeader -->
    <Teleport v-if="headerSlotsReady" to="#header-draft-status-slot">
      <button
        v-if="state.currentPick"
        type="button"
        class="header-live-pill"
        :class="{ sse: isRealtimeConnected }"
        @click="scrollToTeam(state.currentPick.teamId)"
      >
        <span class="hlp-dot" aria-hidden="true"></span>
        <span class="hlp-round">R{{ state.currentPick.roundNumber }}/4</span>
        <span class="hlp-sep">·</span>
        <span class="hlp-pick">#{{ state.currentPick.pickNumber }}</span>
        <span class="hlp-sep">→</span>
        <strong class="hlp-team">{{ shortTeamLabel(state.currentPick.teamName) }}</strong>
      </button>

      <template v-else>
        <div class="header-completed-pill">
          <span class="hlp-done-dot" aria-hidden="true"></span>
          <span class="hlp-done">{{ t('draft.header.completedShort') }}</span>
        </div>

        <router-link
          :to="`/tournaments/${tournamentId}/bracket`"
          class="header-bracket-cta"
        >
          <span>{{ t('draft.header.goToBracket') }}</span>
        </router-link>
      </template>
    </Teleport>

    <!-- Компактные кнопки управления драфтом в правой части AppHeader -->
    <Teleport v-if="headerSlotsReady" to="#header-draft-controls-slot">
      <div class="header-draft-actions">
        <!-- Переключатель выдвижного пула после окончания драфта -->
        <button
          v-if="hasPoolDrawer && !state.currentPick"
          type="button"
          class="hdr-pool-toggle"
          :class="{ active: isPoolExpanded }"
          :title="isPoolExpanded ? t('draft.header.hidePoolHint') : t('draft.header.showPoolHint')"
          @click="isPoolManuallyExpanded = !isPoolManuallyExpanded"
        >
          <svg
            width="14"
            height="14"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2"
            stroke-linecap="round"
            stroke-linejoin="round"
            aria-hidden="true"
          >
            <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
            <circle cx="9" cy="7" r="4" />
            <path d="M23 21v-2a4 4 0 0 0-3-3.87" />
            <path d="M16 3.13a4 4 0 0 1 0 7.75" />
          </svg>
          <span class="hpt-count">{{ state.pool.length }}</span>
        </button>

        <!-- Журнал пиков -->
        <button
          type="button"
          class="hdr-icon-btn"
          :class="{ active: showHistoryPopover }"
          :title="t('draft.ticker.historyBtn', { count: completedPicks.length })"
          @click.stop="showHistoryPopover = !showHistoryPopover"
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
            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
            <polyline points="14 2 14 8 20 8" />
            <line x1="8" y1="13" x2="16" y2="13" />
            <line x1="8" y1="17" x2="13" y2="17" />
          </svg>
          <span class="hdr-btn-badge">{{ completedPicks.length }}</span>
        </button>

        <!-- Звук -->
        <button
          type="button"
          class="hdr-icon-btn"
          :class="{ active: !isMuted }"
          :title="isMuted ? t('draft.header.unmuteTitle') : t('draft.header.muteTitle')"
          @click="emit('toggleMute')"
        >
          <svg
            v-if="!isMuted"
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
            <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5" />
            <path d="M15.54 8.46a5 5 0 0 1 0 7.07" />
            <path d="M19.07 4.93a10 10 0 0 1 0 14.14" />
          </svg>
          <svg
            v-else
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
            <polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5" />
            <line x1="23" y1="9" x2="17" y2="15" />
            <line x1="17" y1="9" x2="23" y2="15" />
          </svg>
        </button>

        <!-- Выпадающее меню действий админа -->
        <div v-if="isAdmin" class="header-admin-dropdown-wrap">
          <button
            type="button"
            class="hdr-admin-trigger"
            :class="{ open: showAdminMenu }"
            :disabled="isBusy"
            :title="t('draft.header.adminMenuTooltip')"
            @click.stop="toggleAdminMenu"
          >
            <svg
              width="14"
              height="14"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <circle cx="12" cy="12" r="3" />
              <path
                d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"
              />
            </svg>
            <span class="hdr-chevron" :class="{ open: showAdminMenu }">▾</span>
          </button>

          <Transition name="popover-fade">
            <div v-if="showAdminMenu" class="hdr-admin-menu" @click.stop>
              <template v-if="state.currentPick">
                <button
                  type="button"
                  class="hdr-menu-item"
                  :disabled="isBusy"
                  @click="handleAdminAutoPick(false)"
                >
                  <span class="hmi-ico">⚄</span>
                  <span>{{ t('draft.header.autoPickOneLabel') }}</span>
                </button>

                <button
                  type="button"
                  class="hdr-menu-item accent"
                  :disabled="isBusy"
                  @click="handleAdminAutoPick(true)"
                >
                  <span class="hmi-ico">⚡</span>
                  <span>{{ t('draft.header.completeAllLabel') }}</span>
                </button>

                <div class="hdr-menu-sep"></div>
              </template>

              <div v-if="confirmReset" class="hdr-reset-confirm-box">
                <span class="hrc-label">{{ t('draft.header.resetConfirmPrompt') }}</span>
                <div class="hrc-actions">
                  <button
                    type="button"
                    class="hrc-btn yes"
                    :disabled="isBusy"
                    @click="handleResetConfirm"
                  >
                    {{ t('draft.header.confirmYes') }}
                  </button>
                  <button
                    type="button"
                    class="hrc-btn no"
                    @click="confirmReset = false"
                  >
                    {{ t('draft.header.confirmCancel') }}
                  </button>
                </div>
              </div>

              <button
                v-else
                type="button"
                class="hdr-menu-item danger"
                :disabled="isBusy"
                @click="confirmReset = true"
              >
                <span class="hmi-ico">↺</span>
                <span>{{ t('draft.header.reset') }}</span>
              </button>
            </div>
          </Transition>
        </div>

        <span class="hdr-controls-divider" aria-hidden="true"></span>
      </div>
    </Teleport>

    <!-- Быстрый навигатор по командам (показывается только при > 4 команд) -->
    <header v-if="showSecondaryHudBar" class="studio-hud">
      <div class="hud-inner">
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
      </div>
    </header>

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

    <!-- РАБОЧАЯ АРЕНА КОМАНД И ПУЛА -->
    <div class="arena-workspace" :class="{ 'pool-collapsed': !isPoolExpanded }">
      <div ref="teamsColumnRef" class="teams-column" @scroll.passive="onTeamsScroll">
        <div
          v-if="!isPoolExpanded && playerStatusBadge"
          class="inline-player-status"
          :class="`tone-${playerStatusBadge.tone}`"
        >
          {{ playerStatusBadge.label }}
        </div>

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
          :can-edit-roles="isAdmin || myTeamInfo?.team.id === team.id"
          :is-busy="isBusy"
          @inspect-player="(member) => (inspectedRosterMember = member)"
          @assign-role="(payload) => emit('assignRole', payload)"
        />
      </div>

      <div
        v-if="hasPoolDrawer"
        class="pool-drawer-shell"
        :class="{ collapsed: !isPoolExpanded }"
        :aria-hidden="!isPoolExpanded"
      >
        <div class="pool-drawer-inner">
          <DraftPoolSidebar
            :pool="state.pool"
            :can-user-pick="canUserPick"
            :is-budget-mode="isBudgetMode"
            :is-busy="isBusy"
            :current-user-id="currentUserId"
            :player-status="playerStatusBadge"
            @pick="handlePick"
            @hover-player="(p) => (hoveredPlayer = p)"
          />
        </div>
      </div>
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
    radial-gradient(ellipse 65% 45% at 22% 10%, rgba(var(--accent-primary-rgb), 0.08) 0%, transparent 65%),
    radial-gradient(ellipse 55% 40% at 82% 85%, rgba(var(--accent-secondary-rgb), 0.05) 0%, transparent 65%);
}

/* =========================================================
   ТЕЛЕПОРТИРУЕМЫЕ ЭЛЕМЕНТЫ В ВЕРХНИЙ AppHeader
   (явные цвета, т.к. находятся вне .draft-page в DOM)
   ========================================================= */
.header-live-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 28px;
  padding: 0 11px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: var(--text-primary);
  font-size: 11.5px;
  white-space: nowrap;
  cursor: pointer;
  transition: all 0.16s ease;
}

.header-live-pill:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  background: rgba(255, 255, 255, 0.07);
}

.hlp-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 8px #34d399;
  flex-shrink: 0;
}

.hlp-round {
  color: var(--accent-secondary);
  font-weight: 700;
}

.hlp-sep {
  color: #7d778c;
}

.hlp-pick {
  color: #c5bfd1;
  font-weight: 600;
}

.hlp-team {
  color: #fda4af;
  font-weight: 700;
}

.header-completed-pill {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  height: 28px;
  padding: 0 11px;
  border-radius: 999px;
  background: rgba(52, 211, 153, 0.1);
  border: 1px solid rgba(52, 211, 153, 0.3);
  white-space: nowrap;
}

.hlp-done-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 8px rgba(52, 211, 153, 0.8);
  flex-shrink: 0;
}

.hlp-done {
  font-size: 11.5px;
  font-weight: 700;
  color: #6ee7b7;
}

.header-bracket-cta {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 28px;
  padding: 0 12px;
  border-radius: 999px;
  text-decoration: none;
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: #fff1f2;
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  border: 1px solid rgba(253, 164, 175, 0.55);
  box-shadow: 0 2px 12px rgba(var(--accent-primary-rgb), 0.35);
  white-space: nowrap;
  transition: all 0.16s ease;
}

.header-bracket-cta:hover {
  color: #ffffff;
  filter: brightness(1.08);
  transform: translateY(-1px);
  box-shadow: 0 4px 16px rgba(var(--accent-primary-rgb), 0.5);
}

.header-draft-actions {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.hdr-icon-btn {
  position: relative;
  width: 34px;
  height: 34px;
  border-radius: 8px;
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: all 0.16s ease;
}

.hdr-icon-btn:hover:not(:disabled) {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
  background: rgba(255, 255, 255, 0.06);
}

.hdr-icon-btn.active {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  background: rgba(var(--accent-secondary-rgb), 0.13);
  color: var(--accent-secondary);
}

.hdr-btn-badge {
  position: absolute;
  top: -4px;
  right: -4px;
  min-width: 15px;
  height: 15px;
  padding: 0 4px;
  border-radius: 999px;
  background: var(--accent-primary);
  color: #fff;
  font-size: 9px;
  font-weight: 800;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.header-admin-dropdown-wrap {
  position: relative;
}

.hdr-admin-trigger {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 34px;
  padding: 0 9px;
  border-radius: 8px;
  background: rgba(var(--accent-primary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.38);
  color: #fda4af;
  cursor: pointer;
  transition: all 0.16s ease;
}

.hdr-admin-trigger:hover:not(:disabled),
.hdr-admin-trigger.open {
  background: rgba(var(--accent-primary-rgb), 0.24);
  border-color: rgba(251, 113, 133, 0.65);
  color: #fff;
}

.hdr-chevron {
  font-size: 10px;
  transition: transform 0.16s ease;
}

.hdr-chevron.open {
  transform: rotate(180deg);
}

.hdr-admin-menu {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  min-width: 224px;
  padding: 6px;
  border-radius: 11px;
  background: rgba(var(--bg-surface-rgb), 0.98);
  border: 1px solid rgba(255, 255, 255, 0.13);
  box-shadow: 0 18px 40px rgba(0, 0, 0, 0.75);
  backdrop-filter: blur(18px);
  display: flex;
  flex-direction: column;
  gap: 3px;
  z-index: 85;
}

.hdr-menu-item {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  padding: 8px 10px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: var(--text-primary);
  font-size: 12.5px;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  transition: background 0.14s ease;
}

.hdr-menu-item:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.07);
}

.hdr-menu-item:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.hdr-menu-item.accent {
  color: var(--accent-secondary);
  font-weight: 600;
}

.hdr-menu-item.danger {
  color: #fca5a5;
}

.hmi-ico {
  width: 16px;
  text-align: center;
  font-size: 13px;
}

.hdr-menu-sep {
  height: 1px;
  background: rgba(255, 255, 255, 0.08);
  margin: 3px 6px;
}

.hdr-reset-confirm-box {
  padding: 8px 10px;
  border-radius: 8px;
  background: rgba(var(--accent-primary-rgb), 0.14);
  border: 1px solid rgba(248, 113, 113, 0.4);
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.hrc-label {
  font-size: 11.5px;
  font-weight: 700;
  color: #fecaca;
}

.hrc-actions {
  display: flex;
  gap: 6px;
}

.hrc-btn {
  flex: 1;
  padding: 5px 8px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-primary);
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
}

.hrc-btn.yes {
  background: var(--accent-primary);
  border-color: #fb7185;
  color: #fff;
}

.hdr-controls-divider {
  width: 1px;
  height: 18px;
  margin: 0 2px;
  background: rgba(255, 255, 255, 0.1);
}

/* =========================================================
   ВТОРИЧНЫЙ НАВИГАТОР ПО КОМАНДАМ (при > 4 команд)
   ========================================================= */
.studio-hud {
  position: relative;
  z-index: 25;
  flex-shrink: 0;
  background: rgba(11, 10, 18, 0.88);
  backdrop-filter: blur(14px);
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
  padding: 6px 0;
  margin-bottom: 4px;
}

.hud-inner {
  width: 100%;
  margin: 0 auto;
}

.team-jumper-strip {
  display: flex;
  align-items: center;
  gap: 6px;
  overflow-x: auto;
  max-width: 100%;
  scrollbar-width: none;
}

.team-jumper-strip::-webkit-scrollbar {
  display: none;
}

.team-jump-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 9px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--muted);
  font-size: 11.5px;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;
  transition: all 0.16s ease;
}

.team-jump-pill:hover {
  color: var(--pearl);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
  background: rgba(255, 255, 255, 0.06);
}

.team-jump-pill.active {
  color: var(--pearl);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  background: rgba(var(--accent-secondary-rgb), 0.09);
}

.team-jump-pill.picking {
  border-color: rgba(var(--accent-primary-rgb), 0.65);
  background: rgba(var(--accent-primary-rgb), 0.15);
  color: #fff;
  box-shadow: 0 0 12px rgba(var(--accent-primary-rgb), 0.25);
}

.tjp-seed {
  font-size: 10px;
  font-weight: 800;
  color: var(--champagne);
}

.tjp-pts {
  font-size: 10px;
  color: var(--muted);
}

/* =========================================================
   РАБОЧАЯ АРЕНА КОМАНД И ПУЛА
   ========================================================= */
.hdr-pool-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  font-size: 11.5px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.16s ease;
}

.hdr-pool-toggle:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
  background: rgba(255, 255, 255, 0.06);
}

.hdr-pool-toggle.active {
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  background: rgba(var(--accent-secondary-rgb), 0.15);
  color: #f5e6cf;
}

.hpt-count {
  font-size: 11px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.arena-workspace {
  flex: 1;
  min-height: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr) clamp(360px, 24vw, 420px);
  gap: 16px;
  align-items: stretch;
  overflow: hidden;
  padding-top: 4px;
  transition:
    grid-template-columns 0.34s cubic-bezier(0.22, 1, 0.36, 1),
    gap 0.34s cubic-bezier(0.22, 1, 0.36, 1);
}

.arena-workspace.pool-collapsed {
  grid-template-columns: minmax(0, 1fr) 0px;
  gap: 0px;
}

.pool-drawer-shell {
  min-width: 0;
  min-height: 0;
  height: 100%;
  overflow: hidden;
  opacity: 1;
  transform: translateX(0);
  transition:
    opacity 0.24s ease,
    transform 0.34s cubic-bezier(0.22, 1, 0.36, 1);
}

.pool-drawer-shell.collapsed {
  opacity: 0;
  transform: translateX(22px);
  pointer-events: none;
}

.pool-drawer-inner {
  width: clamp(360px, 24vw, 420px);
  height: 100%;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.teams-column {
  min-height: 0;
  height: 100%;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 2px 10px 84px 4px;
  scroll-behavior: smooth;
  scrollbar-width: auto;
}

.arena-workspace.pool-collapsed .teams-column {
  padding-left: max(1.5vw, calc((100vw - 1840px) / 2));
  padding-right: max(1.5vw, calc((100vw - 1840px) / 2));
}

.teams-column::-webkit-scrollbar {
  width: 4px;
}

.teams-column::-webkit-scrollbar-button {
  display: none;
  width: 0;
  height: 0;
}

.teams-column::-webkit-scrollbar-track {
  background: transparent;
}

.teams-column::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.1);
  border-radius: 999px;
  transition: background-color 0.2s ease;
}

.teams-column:hover::-webkit-scrollbar-thumb {
  background: rgba(var(--accent-secondary-rgb), 0.28);
}

.inline-player-status {
  align-self: flex-start;
  padding: 5px 12px;
  border-radius: 999px;
  font-size: 11.5px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.25);
  color: var(--champagne);
}

.inline-player-status.tone-drafted {
  background: rgba(52, 211, 153, 0.12);
  border-color: rgba(52, 211, 153, 0.35);
  color: #6ee7b7;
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
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  border-radius: 14px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8);
  overflow: hidden;
  color: var(--text-primary);
}

.popover-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 12px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  font-size: 12.5px;
  font-weight: 700;
  color: var(--accent-secondary);
}

.close-pop {
  background: transparent;
  border: 0;
  color: var(--text-muted);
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
  color: var(--text-muted);
  font-weight: 600;
}

.seed-badge {
  padding: 2px 7px;
  border-radius: 5px;
  background: rgba(var(--accent-secondary-rgb), 0.09);
  color: var(--accent-secondary);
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
  color: var(--text-muted);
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
  color: var(--text-muted);
}

.h-team {
  color: #fda4af;
  font-weight: 700;
}

.h-arrow {
  color: var(--text-muted);
}

.h-player {
  color: var(--text-primary);
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.h-rank {
  font-size: 11px;
  color: var(--text-muted);
}

.h-cost {
  font-size: 11px;
  font-weight: 700;
  color: var(--accent-secondary);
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

@media (max-width: 1180px) {
  .hlp-round,
  .hlp-sep:first-of-type {
    display: none;
  }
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

/* mobile-responsive: draft arena header */
@media (max-width: 680px) {
  .hdr-controls-divider {
    display: none;
  }
}
</style>
