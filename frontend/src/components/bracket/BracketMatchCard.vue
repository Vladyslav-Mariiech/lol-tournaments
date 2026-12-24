<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { loadChampionCatalog } from '@/utils/championCatalog'
import type { ChampionCatalogItem } from '@/types/drafter'
import type { BracketMatch, BracketMatchDrafterGame } from '@/types/bracket'

const props = defineProps<{
  match: BracketMatch
  isAdmin: boolean
  myTeamId: number | null
  highlightedTeamId: number | null
}>()

const emit = defineEmits<{
  (e: 'select', match: BracketMatch): void
  (e: 'hoverTeam', teamId: number | null): void
  (e: 'openDrafter', match: BracketMatch): void
}>()

const { t, locale } = useI18n({ useScope: 'global' })
const catalogById = ref<Record<string, ChampionCatalogItem>>({})

onMounted(async () => {
  try {
    const data = await loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en')
    catalogById.value = data.byId
  } catch {
    // Non-blocking
  }
})

const hasBothTeams = computed(
  () => !props.match.isBye && props.match.teamA !== null && props.match.teamB !== null,
)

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

const latestDraftGame = computed<BracketMatchDrafterGame | null>(() => {
  const games = props.match.drafter?.games ?? []
  for (let i = games.length - 1; i >= 0; i--) {
    const g = games[i]
    if (!g) continue
    const hasPicks =
      g.bluePicks.some((p) => Boolean(p)) || g.redPicks.some((p) => Boolean(p))
    if (hasPicks) {
      return g
    }
  }
  return null
})

const teamAPicks = computed<(string | null)[]>(() => {
  const g = latestDraftGame.value
  if (!g) return []
  return g.blueTeam === 'team1' ? g.bluePicks : g.redPicks
})

const teamBPicks = computed<(string | null)[]>(() => {
  const g = latestDraftGame.value
  if (!g) return []
  return g.blueTeam === 'team2' ? g.bluePicks : g.redPicks
})

function getChamp(id: string | null | undefined): ChampionCatalogItem | null {
  if (!id || id === 'none') return null
  return catalogById.value[id] ?? null
}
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
        <span
          v-if="match.drafter && match.drafter.mode !== 'normal'"
          class="bm-draft-mode"
        >
          {{ match.drafter.mode.toUpperCase() }}
        </span>
        <button
          v-if="
            hasBothTeams &&
            (canReport ||
              (match.status === 'completed'
                ? Boolean(match.drafter)
                : myTeamId !== null && (match.teamA?.id === myTeamId || match.teamB?.id === myTeamId)))
          "
          type="button"
          class="bm-draft-btn"
          :class="{ live: match.drafter?.status === 'in_progress' }"
          :title="t('bracket.match.openDrafterHint')"
          @click.stop="emit('openDrafter', match)"
        >
          {{ t('bracket.match.openDrafterBtn') }}
        </button>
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

    <div v-if="latestDraftGame" class="bm-draft-strip">
      <div class="bm-strip-icons">
        <span
          v-for="(cid, idx) in teamAPicks"
          :key="`a-${idx}`"
          class="bm-mini-champ"
          :title="getChamp(cid)?.name || ''"
        >
          <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
        </span>
      </div>
      <span class="bm-strip-game">G{{ latestDraftGame.gameNumber }}</span>
      <div class="bm-strip-icons">
        <span
          v-for="(cid, idx) in teamBPicks"
          :key="`b-${idx}`"
          class="bm-mini-champ"
          :title="getChamp(cid)?.name || ''"
        >
          <img v-if="getChamp(cid)" :src="getChamp(cid)!.iconUrl" :alt="getChamp(cid)!.name" />
        </span>
      </div>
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
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  overflow: hidden;
  transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;
}

.bm-card.st-ready {
  border-color: rgba(var(--accent-secondary-rgb), 0.34);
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
  border-color: var(--accent-secondary);
  box-shadow: 0 10px 26px rgba(0, 0, 0, 0.5);
}

.bm-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 10px;
  background: rgba(255, 255, 255, 0.035);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.bm-id-group {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.bm-num {
  font-size: 11px;
  font-weight: 800;
  color: var(--text-muted, #9d96ae);
}

.bm-bo {
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 10.5px;
  font-weight: 700;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.12);
}

.bm-draft-mode {
  padding: 1px 5px;
  border-radius: 4px;
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.04em;
  color: #fbbf24;
  background: rgba(245, 158, 11, 0.14);
}

.bm-draft-btn {
  padding: 1px 7px;
  border-radius: 5px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.03em;
  background: rgba(56, 189, 248, 0.14);
  border: 1px solid rgba(56, 189, 248, 0.38);
  color: #7dd3fc;
  cursor: pointer;
  transition: all 0.15s ease;
}

.bm-draft-btn.live {
  border-color: #34d399;
  color: #6ee7b7;
  background: rgba(52, 211, 153, 0.16);
}

.bm-draft-btn:hover {
  background: rgba(56, 189, 248, 0.26);
  border-color: #7dd3fc;
  color: var(--text-primary);
}

.bm-status {
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.05em;
  color: #938ca4;
}

.bm-status.st-ready {
  color: #34d399;
}

.bm-status.st-completed {
  color: var(--accent-secondary);
}

.bm-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  transition: background 0.14s ease;
}

.bm-row.highlighted {
  background: rgba(var(--accent-secondary-rgb), 0.14);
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
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bm-cap-sub {
  font-size: 10.5px;
  color: var(--text-muted, #9d96ae);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.bm-tbd {
  font-size: 12px;
  font-style: italic;
  color: #857e96;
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

.bm-draft-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  padding: 5px 8px;
  background: rgba(12, 11, 20, 0.78);
  border-top: 1px solid rgba(255, 255, 255, 0.05);
}

.bm-strip-icons {
  display: flex;
  gap: 3px;
}

.bm-mini-champ {
  width: 18px;
  height: 18px;
  border-radius: 4px;
  overflow: hidden;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.bm-mini-champ img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.bm-strip-game {
  font-size: 9.5px;
  font-weight: 800;
  color: #8f899e;
}

.bm-action-hint {
  padding: 5px 10px;
  font-size: 10.5px;
  font-weight: 600;
  text-align: center;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.07);
  border-top: 1px solid rgba(255, 255, 255, 0.05);
}
</style>
