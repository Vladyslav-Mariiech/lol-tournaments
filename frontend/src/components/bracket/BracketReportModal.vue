<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BracketMatch } from '@/types/bracket'

const props = defineProps<{
  match: BracketMatch | null
  isBusy: boolean
  errorMsg: string
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'submit', payload: { matchId: number; scoreA: number; scoreB: number; bestOf: 1 | 3 | 5 }): void
  (e: 'updateBestOf', payload: { matchId: number; bestOf: 1 | 3 | 5; applyToRound: boolean }): void
}>()

const { t } = useI18n({ useScope: 'global' })

const scoreA = ref(0)
const scoreB = ref(0)
const bestOf = ref<1 | 3 | 5>(1)

watch(
  () => props.match,
  (m) => {
    if (!m) return
    scoreA.value = m.scoreA
    scoreB.value = m.scoreB
    bestOf.value = m.bestOf
  },
  { immediate: true },
)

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
  max-width: 540px;
  border-radius: 16px;
  padding: 22px;
  background: #12101b;
  border: 1px solid rgba(216, 195, 165, 0.25);
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.7);
}

.bm-modal-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 16px;
}

.bm-modal-eyebrow {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #d8c3a5;
}

.bm-modal-head h3 {
  margin: 4px 0 0;
  font-size: 18px;
  color: #f4f1f8;
}

.bm-close-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #9892a6;
  width: 30px;
  height: 30px;
  border-radius: 8px;
  cursor: pointer;
}

.bm-bo-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  padding: 10px 12px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.07);
  margin-bottom: 16px;
}

.bm-bo-label {
  font-size: 12px;
  font-weight: 600;
  color: #9892a6;
}

.bm-bo-pills {
  display: inline-flex;
  gap: 4px;
}

.bm-bo-pill {
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #b8b2c6;
  cursor: pointer;
}

.bm-bo-pill.active {
  background: rgba(216, 195, 165, 0.18);
  border-color: #d8c3a5;
  color: #f4f1f8;
}

.bm-round-apply {
  margin-left: auto;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 600;
  background: transparent;
  border: 1px solid rgba(216, 195, 165, 0.3);
  color: #d8c3a5;
  cursor: pointer;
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
  color: #d8c3a5;
}

.bm-t-name {
  font-size: 14px;
  color: #f4f1f8;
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
  color: #f4f1f8;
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

.bm-error {
  margin: 12px 0 0;
  font-size: 12.5px;
  color: #fb7185;
}

.bm-modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 18px;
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
  background: #e11d48;
  color: #fff;
}

.bm-btn:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
</style>
