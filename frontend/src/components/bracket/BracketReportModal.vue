<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { loadChampionCatalog } from '@/utils/championCatalog'
import type { ChampionCatalogItem, DrafterMode } from '@/types/drafter'
import type { BracketMatch, BracketMatchDrafterGame } from '@/types/bracket'

const props = defineProps<{
  match: BracketMatch | null
  isBusy: boolean
  errorMsg: string
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'submit', payload: { matchId: number; scoreA: number; scoreB: number; bestOf: 1 | 3 | 5 }): void
  (e: 'updateBestOf', payload: { matchId: number; bestOf: 1 | 3 | 5; applyToRound: boolean }): void
  (e: 'openDrafter', payload: { match: BracketMatch; mode?: DrafterMode }): void
}>()

const { t, locale } = useI18n({ useScope: 'global' })

const scoreA = ref(0)
const scoreB = ref(0)
const bestOf = ref<1 | 3 | 5>(1)
const selectedDraftMode = ref<DrafterMode>('normal')
const selectedHistoryGame = ref<number>(1)
const catalogById = ref<Record<string, ChampionCatalogItem>>({})

const DRAFT_MODES: DrafterMode[] = ['normal', 'fearless', 'ironman']

onMounted(async () => {
  try {
    const data = await loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en')
    catalogById.value = data.byId
  } catch {
    // Non-blocking
  }
})

watch(
  () => props.match,
  (m) => {
    if (!m) return
    scoreA.value = m.scoreA
    scoreB.value = m.scoreB
    bestOf.value = m.bestOf
    selectedDraftMode.value = m.drafter?.mode ?? 'normal'

    const games = m.drafter?.games ?? []
    if (games.length > 0) {
      let preferred = games[0]!.gameNumber
      for (const g of games) {
        if (
          g.status === 'completed' ||
          g.status === 'in_progress' ||
          g.bluePicks.some((p) => Boolean(p)) ||
          g.redPicks.some((p) => Boolean(p))
        ) {
          preferred = g.gameNumber
        }
      }
      if (!games.some((g) => g.gameNumber === selectedHistoryGame.value)) {
        selectedHistoryGame.value = preferred
      } else if (selectedHistoryGame.value === 1 && preferred !== 1) {
        selectedHistoryGame.value = preferred
      }
    } else {
      selectedHistoryGame.value = 1
    }
  },
  { immediate: true },
)

const canChangeDraftMode = computed(() => {
  const games = props.match?.drafter?.games ?? []
  return !games.some((g) => g.status === 'in_progress' || g.status === 'completed')
})

const activeHistoryGame = computed<BracketMatchDrafterGame | null>(() => {
  const games = props.match?.drafter?.games ?? []
  if (games.length === 0) return null
  return games.find((g) => g.gameNumber === selectedHistoryGame.value) ?? games[0] ?? null
})

const activeHistoryHasActivity = computed(() => {
  const g = activeHistoryGame.value
  if (!g) return false
  return (
    g.blueBans.some((b) => Boolean(b)) ||
    g.redBans.some((b) => Boolean(b)) ||
    g.bluePicks.some((p) => Boolean(p)) ||
    g.redPicks.some((p) => Boolean(p))
  )
})

const blueSideTeamName = computed(() => {
  if (!props.match || !activeHistoryGame.value) return 'Blue Side'
  return activeHistoryGame.value.blueTeam === 'team1'
    ? props.match.teamA?.name || 'Team 1'
    : props.match.teamB?.name || 'Team 2'
})

const redSideTeamName = computed(() => {
  if (!props.match || !activeHistoryGame.value) return 'Red Side'
  return activeHistoryGame.value.redTeam === 'team1'
    ? props.match.teamA?.name || 'Team 1'
    : props.match.teamB?.name || 'Team 2'
})

function getChamp(id: string | null | undefined): ChampionCatalogItem | null {
  if (!id || id === 'none') return null
  return catalogById.value[id] ?? null
}

const winsNeeded = computed(() => Math.floor(bestOf.value / 2) + 1)
const isScoreValid = computed(
  () =>
    Number.isInteger(scoreA.value) &&
    Number.isInteger(scoreB.value) &&
    scoreA.value >= 0 &&
    scoreB.value >= 0 &&
    scoreA.value <= winsNeeded.value &&
    scoreB.value <= winsNeeded.value &&
    !(scoreA.value === winsNeeded.value && scoreB.value === winsNeeded.value),
)

function quickWin(side: 'A' | 'B') {
  if (side === 'A') {
    scoreA.value = winsNeeded.value
    scoreB.value = Math.min(scoreB.value, winsNeeded.value - 1)
  } else {
    scoreB.value = winsNeeded.value
    scoreA.value = Math.min(scoreA.value, winsNeeded.value - 1)
  }
}

function submitScore() {
  if (!props.match || !isScoreValid.value) return
  emit('submit', {
    matchId: props.match.id,
    scoreA: scoreA.value,
    scoreB: scoreB.value,
    bestOf: bestOf.value,
  })
}
</script>

<template>
  <div v-if="match" class="bm-modal-backdrop" @click.self="emit('close')">
    <div class="bm-modal-card">
      <div class="bm-modal-head">
        <div>
          <span class="bm-modal-eyebrow">{{ t('bracket.modal.eyebrow', { num: match.displayOrder }) }}</span>
          <h3>{{ t('bracket.modal.title') }}</h3>
        </div>
        <button type="button" class="bm-close-btn" @click="emit('close')">✕</button>
      </div>

      <div class="bm-bo-bar">
        <span class="bm-bo-label">{{ t('bracket.modal.seriesFormat') }}</span>
        <div class="bm-bo-pills">
          <button
            v-for="bo in [1, 3, 5] as const"
            :key="bo"
            type="button"
            class="bm-bo-pill"
            :class="{ active: bestOf === bo }"
            :disabled="isBusy"
            @click="
              bestOf = bo;
              emit('updateBestOf', { matchId: match.id, bestOf: bo, applyToRound: false })
            "
          >
            Bo{{ bo }}
          </button>
        </div>
        <button
          type="button"
          class="bm-round-apply"
          :disabled="isBusy"
          @click="emit('updateBestOf', { matchId: match.id, bestOf, applyToRound: true })"
        >
          {{ t('bracket.modal.applyToRound') }}
        </button>
      </div>

      <div class="bm-drafter-bar">
        <span class="bm-bo-label">{{ t('bracket.modal.draftModeLabel') }}</span>
        <div class="bm-bo-pills">
          <button
            v-for="dm in DRAFT_MODES"
            :key="dm"
            type="button"
            class="bm-bo-pill"
            :class="{ active: selectedDraftMode === dm }"
            :disabled="isBusy || !canChangeDraftMode"
            @click="selectedDraftMode = dm"
          >
            {{ t(`championDrafter.modes.${dm}`) }}
          </button>
        </div>
        <button
          type="button"
          class="bm-drafter-launch"
          :disabled="isBusy"
          @click="emit('openDrafter', { match, mode: selectedDraftMode })"
        >
          {{ t('bracket.modal.openDrafterBtn') }}
        </button>
      </div>

      <div class="bm-score-grid">
        <div class="bm-team-box" :class="{ leading: scoreA > scoreB }">
          <span class="bm-seed-tag">#{{ match.seedA ?? '—' }}</span>
          <strong class="bm-t-name">{{ match.teamA?.name }}</strong>
          <span class="bm-t-cap">{{ match.teamA?.captain?.riotId || match.teamA?.captain?.username }}</span>
          <input v-model.number="scoreA" type="number" min="0" :max="winsNeeded" class="bm-score-input" />
          <button type="button" class="bm-quick-win" @click="quickWin('A')">
            {{ t('bracket.modal.setWinner', { scoreA: winsNeeded, scoreB: Math.min(scoreB, winsNeeded - 1) }) }}
          </button>
        </div>

        <div class="bm-vs">VS</div>

        <div class="bm-team-box" :class="{ leading: scoreB > scoreA }">
          <span class="bm-seed-tag">#{{ match.seedB ?? '—' }}</span>
          <strong class="bm-t-name">{{ match.teamB?.name }}</strong>
          <span class="bm-t-cap">{{ match.teamB?.captain?.riotId || match.teamB?.captain?.username }}</span>
          <input v-model.number="scoreB" type="number" min="0" :max="winsNeeded" class="bm-score-input" />
          <button type="button" class="bm-quick-win" @click="quickWin('B')">
            {{ t('bracket.modal.setWinner', { scoreA: Math.min(scoreA, winsNeeded - 1), scoreB: winsNeeded }) }}
          </button>
        </div>
      </div>

      <div v-if="match.drafter" class="bm-history-box">
        <div class="bm-history-head">
          <span class="bm-history-title">
            {{ t('bracket.modal.draftHistoryTitle') }} · {{ match.drafter.mode.toUpperCase() }}
          </span>
          <div class="bm-history-tabs">
            <button
              v-for="g in match.drafter.games"
              :key="g.gameNumber"
              type="button"
              class="bm-h-tab"
              :class="{ active: activeHistoryGame?.gameNumber === g.gameNumber }"
              @click="selectedHistoryGame = g.gameNumber"
            >
              {{ t('bracket.modal.draftGameTab', { num: g.gameNumber }) }}
            </button>
          </div>
        </div>

        <div v-if="activeHistoryGame && activeHistoryHasActivity" class="bm-history-sides">
          <div class="bm-h-side blue">
            <strong class="bm-h-team">{{ blueSideTeamName }}</strong>
            <div class="bm-h-row">
              <span class="bm-h-lbl">{{ t('bracket.modal.draftBansLabel') }}</span>
              <div class="bm-h-icons">
                <span
                  v-for="(cid, idx) in activeHistoryGame.blueBans"
                  :key="`bb-${idx}`"
                  class="bm-h-icon ban"
                  :title="getChamp(cid)?.name || ''"
                >
                  <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
                  <span v-else-if="cid === 'none'">∅</span>
                </span>
              </div>
            </div>
            <div class="bm-h-row">
              <span class="bm-h-lbl">{{ t('bracket.modal.draftPicksLabel') }}</span>
              <div class="bm-h-icons">
                <span
                  v-for="(cid, idx) in activeHistoryGame.bluePicks"
                  :key="`bp-${idx}`"
                  class="bm-h-icon pick"
                  :title="getChamp(cid)?.name || ''"
                >
                  <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
                </span>
              </div>
            </div>
          </div>

          <div class="bm-h-side red">
            <strong class="bm-h-team">{{ redSideTeamName }}</strong>
            <div class="bm-h-row">
              <span class="bm-h-lbl">{{ t('bracket.modal.draftBansLabel') }}</span>
              <div class="bm-h-icons">
                <span
                  v-for="(cid, idx) in activeHistoryGame.redBans"
                  :key="`rb-${idx}`"
                  class="bm-h-icon ban"
                  :title="getChamp(cid)?.name || ''"
                >
                  <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
                  <span v-else-if="cid === 'none'">∅</span>
                </span>
              </div>
            </div>
            <div class="bm-h-row">
              <span class="bm-h-lbl">{{ t('bracket.modal.draftPicksLabel') }}</span>
              <div class="bm-h-icons">
                <span
                  v-for="(cid, idx) in activeHistoryGame.redPicks"
                  :key="`rp-${idx}`"
                  class="bm-h-icon pick"
                  :title="getChamp(cid)?.name || ''"
                >
                  <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
                </span>
              </div>
            </div>
          </div>
        </div>

        <p v-else class="bm-history-empty">{{ t('bracket.modal.draftNoPicksYet') }}</p>
      </div>

      <p v-if="errorMsg" class="bm-error">{{ errorMsg }}</p>

      <div class="bm-modal-actions">
        <button type="button" class="bm-btn ghost" :disabled="isBusy" @click="emit('close')">
          {{ t('bracket.modal.cancel') }}
        </button>
        <button
          type="button"
          class="bm-btn primary"
          :disabled="isBusy || !isScoreValid"
          @click="submitScore"
        >
          {{ isBusy ? t('bracket.modal.saving') : t('bracket.modal.confirm') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped>
.bm-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: rgba(4, 3, 8, 0.78);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.bm-modal-card {
  width: 100%;
  max-width: 580px;
  max-height: 90vh;
  overflow-y: auto;
  border-radius: 16px;
  padding: 22px;
  background: #12101b;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.25);
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.7);
}

.bm-modal-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 14px;
}

.bm-modal-eyebrow {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.bm-modal-head h3 {
  margin: 4px 0 0;
  font-size: 18px;
  color: var(--text-primary);
}

.bm-close-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--text-muted);
  width: 30px;
  height: 30px;
  border-radius: 8px;
  cursor: pointer;
}

.bm-bo-bar,
.bm-drafter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  padding: 9px 12px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.07);
  margin-bottom: 10px;
}

.bm-drafter-bar {
  margin-bottom: 14px;
}

.bm-bo-label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-muted);
}

.bm-bo-pills {
  display: inline-flex;
  gap: 4px;
}

.bm-bo-pill {
  padding: 4px 9px;
  border-radius: 6px;
  font-size: 11.5px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #b8b2c6;
  cursor: pointer;
}

.bm-bo-pill.active {
  background: rgba(var(--accent-secondary-rgb), 0.18);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.bm-bo-pill:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.bm-round-apply,
.bm-drafter-launch {
  margin-left: auto;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
}

.bm-round-apply {
  background: transparent;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.3);
  color: var(--accent-secondary);
}

.bm-drafter-launch {
  background: rgba(56, 189, 248, 0.14);
  border: 1px solid rgba(56, 189, 248, 0.42);
  color: #7dd3fc;
}

.bm-drafter-launch:hover:not(:disabled) {
  background: rgba(56, 189, 248, 0.25);
  color: var(--text-primary);
}

.bm-score-grid {
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  gap: 12px;
  align-items: center;
}

.bm-team-box {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 14px 12px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.08);
  text-align: center;
}

.bm-team-box.leading {
  border-color: rgba(52, 211, 153, 0.45);
  background: rgba(52, 211, 153, 0.06);
}

.bm-seed-tag {
  font-size: 11px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.bm-t-name {
  font-size: 14px;
  color: var(--text-primary);
}

.bm-t-cap {
  font-size: 11px;
  color: #8b859a;
}

.bm-score-input {
  width: 72px;
  height: 44px;
  margin-top: 4px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.16);
  background: #0a0910;
  color: var(--text-primary);
  font-size: 22px;
  font-weight: 800;
  text-align: center;
}

.bm-quick-win {
  margin-top: 4px;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(52, 211, 153, 0.12);
  border: 1px solid rgba(52, 211, 153, 0.3);
  color: #34d399;
  cursor: pointer;
}

.bm-vs {
  font-size: 12px;
  font-weight: 800;
  color: #6b657a;
}

.bm-history-box {
  margin-top: 14px;
  padding: 12px;
  border-radius: 11px;
  background: rgba(8, 7, 14, 0.78);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.bm-history-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 10px;
}

.bm-history-title {
  font-size: 11.5px;
  font-weight: 800;
  letter-spacing: 0.05em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.bm-history-tabs {
  display: flex;
  gap: 4px;
}

.bm-h-tab {
  padding: 3px 8px;
  border-radius: 5px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--text-muted);
  cursor: pointer;
}

.bm-h-tab.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.bm-history-sides {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 10px;
}

.bm-h-side {
  padding: 9px 10px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.06);
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.bm-h-side.blue .bm-h-team {
  color: #7dd3fc;
}

.bm-h-side.red .bm-h-team {
  color: #fda4af;
}

.bm-h-team {
  font-size: 12px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bm-h-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.bm-h-lbl {
  font-size: 10px;
  font-weight: 700;
  color: #8b859a;
}

.bm-h-icons {
  display: flex;
  gap: 4px;
}

.bm-h-icon {
  width: 24px;
  height: 24px;
  border-radius: 5px;
  overflow: hidden;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  color: #7d778c;
}

.bm-h-icon.ban img {
  filter: grayscale(0.6) brightness(0.75);
}

.bm-h-icon img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.bm-history-empty {
  margin: 0;
  font-size: 12px;
  color: #8b859a;
}

.bm-error {
  margin: 12px 0 0;
  font-size: 12.5px;
  color: #fb7185;
}

.bm-modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 16px;
}

.bm-btn {
  padding: 9px 16px;
  border-radius: 9px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  border: 1px solid transparent;
}

.bm-btn.ghost {
  background: rgba(255, 255, 255, 0.04);
  border-color: rgba(255, 255, 255, 0.12);
  color: #c5bfd1;
}

.bm-btn.primary {
  background: var(--accent-primary);
  color: #fff;
}

.bm-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

/* mobile-responsive: report modal GPU perf */
@media (max-width: 860px) {
  .bm-modal-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(4, 3, 8, 0.9);
  }

  .bm-modal-card {
    max-height: calc(100vh - 24px);
    max-height: calc(100dvh - 24px);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.65);
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
    contain: layout paint;
  }

  .bm-h-icon.ban img {
    filter: none;
    opacity: 0.45;
  }
}

@media (max-width: 640px) {
  .bm-modal-backdrop {
    padding: 12px;
  }

  .bm-modal-card {
    padding: 16px;
  }

  .bm-score-grid {
    gap: 8px;
  }

  .bm-team-box {
    padding: 12px 8px;
  }
}
</style>
