<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BracketMatch } from '@/types/bracket'

const props = defineProps<{
  match: BracketMatch
  isAdmin: boolean
  myTeamId: number | null
  highlightedTeamId: number | null
}>()

const emit = defineEmits<{
  (e: 'select', match: BracketMatch): void
  (e: 'hoverTeam', teamId: number | null): void
}>()

const { t } = useI18n({ useScope: 'global' })

const canReport = computed(
  () =>
    props.isAdmin &&
    !props.match.isBye &&
    props.match.teamA !== null &&
    props.match.teamB !== null,
)

const statusBadge = computed(() => {
  if (props.match.isBye) return t('bracket.match.statusBye')
  if (props.match.status === 'completed') return t('bracket.match.statusCompleted')
  if (props.match.status === 'ready') return t('bracket.match.statusReady')
  return t('bracket.match.statusPending')
})
</script>

<template>
  <article
    :data-match-id="match.id"
    class="bm-card"
    :class="[
      `st-${match.status}`,
      {
        clickable: canReport,
        'my-match':
          myTeamId !== null && (match.teamA?.id === myTeamId || match.teamB?.id === myTeamId),
      },
    ]"
    @click="canReport && emit('select', match)"
  >
    <header class="bm-head">
      <div class="bm-id-group">
        <span class="bm-num">#{{ match.displayOrder }}</span>
        <span class="bm-bo">Bo{{ match.bestOf }}</span>
      </div>
      <span class="bm-status" :class="`st-${match.status}`">{{ statusBadge }}</span>
    </header>

    <div
      class="bm-row"
      :class="{
        winner: match.winnerId !== null && match.teamA?.id === match.winnerId,
        loser:
          match.winnerId !== null &&
          match.teamA !== null &&
          match.teamA.id !== match.winnerId,
        highlighted: highlightedTeamId !== null && match.teamA?.id === highlightedTeamId,
        empty: !match.teamA,
      }"
      @mouseenter="emit('hoverTeam', match.teamA?.id ?? null)"
      @mouseleave="emit('hoverTeam', null)"
    >
      <span class="bm-seed">{{ match.seedA ?? '—' }}</span>
      <div class="bm-team-info">
        <template v-if="match.teamA">
          <span class="bm-team-name">{{ match.teamA.name }}</span>
          <span v-if="match.teamA.captain" class="bm-cap-sub">
            {{ match.teamA.captain.riotId || match.teamA.captain.username }}
          </span>
        </template>
        <span v-else class="bm-tbd">
          {{ match.byeSlotA ? t('bracket.match.byeSlot') : t('bracket.match.tbdSlot') }}
        </span>
      </div>
      <span class="bm-score">{{ match.teamA ? match.scoreA : '—' }}</span>
    </div>

    <div class="bm-divider"></div>

    <div
      class="bm-row"
      :class="{
        winner: match.winnerId !== null && match.teamB?.id === match.winnerId,
        loser:
          match.winnerId !== null &&
          match.teamB !== null &&
          match.teamB.id !== match.winnerId,
        highlighted: highlightedTeamId !== null && match.teamB?.id === highlightedTeamId,
        empty: !match.teamB,
      }"
      @mouseenter="emit('hoverTeam', match.teamB?.id ?? null)"
      @mouseleave="emit('hoverTeam', null)"
    >
      <span class="bm-seed">{{ match.seedB ?? '—' }}</span>
      <div class="bm-team-info">
        <template v-if="match.teamB">
          <span class="bm-team-name">{{ match.teamB.name }}</span>
          <span v-if="match.teamB.captain" class="bm-cap-sub">
            {{ match.teamB.captain.riotId || match.teamB.captain.username }}
          </span>
        </template>
        <span v-else class="bm-tbd">
          {{ match.byeSlotB ? t('bracket.match.byeSlot') : t('bracket.match.tbdSlot') }}
        </span>
      </div>
      <span class="bm-score">{{ match.teamB ? match.scoreB : '—' }}</span>
    </div>

    <footer v-if="canReport" class="bm-action-hint">
      {{
        match.status === 'completed'
          ? t('bracket.match.editScoreHint')
          : t('bracket.match.reportScoreHint')
      }}
    </footer>
  </article>
</template>

<style scoped>
.bm-card {
  width: 268px;
  border-radius: 11px;
  background: rgba(16, 14, 24, 0.94);
  border: 1px solid rgba(255, 255, 255, 0.09);
  overflow: hidden;
  transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
}

.bm-card.st-ready {
  border-color: rgba(216, 195, 165, 0.34);
  box-shadow: 0 6px 20px rgba(0, 0, 0, 0.35);
}

.bm-card.my-match {
  border-color: rgba(52, 211, 153, 0.45);
}

.bm-card.st-bye {
  opacity: 0.62;
}

.bm-card.clickable {
  cursor: pointer;
}

.bm-card.clickable:hover {
  transform: translateY(-2px);
  border-color: #d8c3a5;
  box-shadow: 0 10px 26px rgba(0, 0, 0, 0.5);
}

.bm-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 10px;
  background: rgba(255, 255, 255, 0.025);
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.bm-id-group {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.bm-num {
  font-size: 11px;
  font-weight: 800;
  color: #9892a6;
}

.bm-bo {
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 10.5px;
  font-weight: 700;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.12);
}

.bm-status {
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: #7d778c;
}

.bm-status.st-ready {
  color: #34d399;
}

.bm-status.st-completed {
  color: #d8c3a5;
}

.bm-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  transition: background 0.14s ease;
}

.bm-row.highlighted {
  background: rgba(216, 195, 165, 0.14);
}

.bm-row.winner {
  background: rgba(52, 211, 153, 0.08);
}

.bm-row.loser {
  opacity: 0.52;
}

.bm-seed {
  width: 22px;
  height: 22px;
  flex-shrink: 0;
  border-radius: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  color: #b7b1c4;
  background: rgba(255, 255, 255, 0.05);
}

.bm-row.winner .bm-seed {
  background: rgba(52, 211, 153, 0.18);
  color: #34d399;
}

.bm-team-info {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.bm-team-name {
  font-size: 13px;
  font-weight: 700;
  color: #f4f1f8;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bm-cap-sub {
  font-size: 10.5px;
  color: #8b859a;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bm-tbd {
  font-size: 12px;
  font-style: italic;
  color: #6b657a;
}

.bm-score {
  min-width: 22px;
  text-align: right;
  font-size: 14px;
  font-weight: 800;
  color: #c5bfd1;
}

.bm-row.winner .bm-score {
  color: #34d399;
}

.bm-divider {
  height: 1px;
  background: rgba(255, 255, 255, 0.06);
}

.bm-action-hint {
  padding: 5px 10px;
  font-size: 10.5px;
  font-weight: 600;
  text-align: center;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.07);
  border-top: 1px solid rgba(255, 255, 255, 0.05);
}
</style>
