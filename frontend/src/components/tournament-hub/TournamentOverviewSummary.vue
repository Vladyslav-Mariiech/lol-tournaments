<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { loadChampionCatalog } from '@/utils/championCatalog'
import type { ChampionCatalogItem } from '@/types/drafter'
import type { BracketMatch, BracketState, BracketTeamCard } from '@/types/bracket'

const props = defineProps<{
  tournamentId: number
  tournamentStatus?: string
  bracketState: BracketState | null
}>()

const { t, locale } = useI18n({ useScope: 'global' })
const catalogById = ref<Record<string, ChampionCatalogItem>>({})

async function ensureCatalog() {
  try {
    const lang = locale.value === 'ru' ? 'ru' : 'en'
    const data = await loadChampionCatalog(lang)
    catalogById.value = data.byId
  } catch (e) {
    console.error('Failed to load champion catalog for overview stats:', e)
  }
}

onMounted(() => {
  void ensureCatalog()
})

watch(locale, () => {
  void ensureCatalog()
})

const bracket = computed(() => props.bracketState?.bracket ?? null)

const playableMatches = computed<BracketMatch[]>(() =>
  (props.bracketState?.matches ?? []).filter((m) => !m.isBye && m.status !== 'bye'),
)

const completedMatchesCount = computed(
  () => playableMatches.value.filter((m) => m.status === 'completed').length,
)

const hasPodium = computed(
  () => bracket.value?.status === 'completed' && Boolean(bracket.value?.champion),
)

interface PodiumEntry {
  place: 1 | 2 | 3
  badge: string
  team: BracketTeamCard
}

const podiumEntries = computed<PodiumEntry[]>(() => {
  if (!bracket.value || !hasPodium.value) return []
  const list: PodiumEntry[] = []
  if (bracket.value.champion) {
    list.push({
      place: 1,
      badge: t('tournamentHub.podium.first'),
      team: bracket.value.champion,
    })
  }
  if (bracket.value.runnerUp) {
    list.push({
      place: 2,
      badge: t('tournamentHub.podium.second'),
      team: bracket.value.runnerUp,
    })
  }
  if (bracket.value.thirdPlace) {
    list.push({
      place: 3,
      badge: t('tournamentHub.podium.third'),
      team: bracket.value.thirdPlace,
    })
  }
  return list
})

const featuredMatches = computed<BracketMatch[]>(() => {
  const ready = playableMatches.value
    .filter((m) => m.status === 'ready')
    .sort((a, b) => a.displayOrder - b.displayOrder)
  const completed = playableMatches.value
    .filter((m) => m.status === 'completed')
    .sort((a, b) => b.displayOrder - a.displayOrder)
  const pending = playableMatches.value
    .filter((m) => m.status === 'pending')
    .sort((a, b) => a.displayOrder - b.displayOrder)

  return [...ready, ...completed, ...pending].slice(0, 4)
})

function stageLabel(match: BracketMatch): string {
  if (match.stage === 'grand_final') {
    return t('tournamentHub.bracketSummary.stages.grandFinal')
  }
  if (match.stage === 'third_place') {
    return t('tournamentHub.bracketSummary.stages.thirdPlace')
  }
  const stageName =
    match.stage === 'losers'
      ? t('tournamentHub.bracketSummary.stages.losers')
      : t('tournamentHub.bracketSummary.stages.winners')
  return `${stageName} · R${match.roundNumber}`
}

interface ChampStatRow {
  id: string
  name: string
  iconUrl: string | null
  count: number
  rate: number
}

const drafterAnalytics = computed(() => {
  const pickCounts: Record<string, number> = {}
  const banCounts: Record<string, number> = {}
  let totalGamesWithActivity = 0

  for (const match of playableMatches.value) {
    const games = match.drafter?.games ?? []
    for (const g of games) {
      const picks = [...(g.bluePicks ?? []), ...(g.redPicks ?? [])].filter(
        (id): id is string => Boolean(id),
      )
      const bans = [...(g.blueBans ?? []), ...(g.redBans ?? [])].filter(
        (id): id is string => Boolean(id),
      )

      if (picks.length === 0 && bans.length === 0) continue
      totalGamesWithActivity += 1

      for (const id of new Set(picks)) {
        pickCounts[id] = (pickCounts[id] ?? 0) + 1
      }
      for (const id of new Set(bans)) {
        banCounts[id] = (banCounts[id] ?? 0) + 1
      }
    }
  }

  const allIds = new Set<string>([...Object.keys(pickCounts), ...Object.keys(banCounts)])
  const buildRows = (
    scorer: (id: string) => number,
  ): ChampStatRow[] => {
    if (totalGamesWithActivity === 0) return []
    return Array.from(allIds)
      .map((id) => {
        const count = scorer(id)
        const meta = catalogById.value[id]
        return {
          id,
          name: meta?.name ?? id,
          iconUrl: meta?.iconUrl ?? null,
          count,
          rate: Math.round((count / totalGamesWithActivity) * 100),
        }
      })
      .filter((row) => row.count > 0)
      .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name))
      .slice(0, 5)
  }

  return {
    totalGames: totalGamesWithActivity,
    topPicks: buildRows((id) => pickCounts[id] ?? 0),
    topBans: buildRows((id) => banCounts[id] ?? 0),
    topPresence: buildRows((id) => (pickCounts[id] ?? 0) + (banCounts[id] ?? 0)),
  }
})

const isBracketStageActive = computed(
  () =>
    ['active', 'completed'].includes(props.tournamentStatus || '') &&
    Boolean(bracket.value) &&
    (props.bracketState?.seededTeams?.length ?? 0) > 0 &&
    playableMatches.value.length > 0,
)

const hasOverviewContent = computed(
  () =>
    hasPodium.value ||
    isBracketStageActive.value ||
    drafterAnalytics.value.totalGames > 0,
)
</script>

<template>
  <section v-if="hasOverviewContent" class="overview-summary-wrap">
    <!-- 1. Подиум при завершённой сетке -->
    <div v-if="hasPodium" class="summary-block podium-block">
      <div class="block-head">
        <div class="block-title-row">
          <span class="block-eyebrow">{{ t('tournamentHub.podium.eyebrow') }}</span>
          <h2>{{ t('tournamentHub.podium.title') }}</h2>
        </div>

        <router-link :to="`/tournaments/${props.tournamentId}/bracket`" class="block-link">
          {{ t('tournamentHub.bracketSummary.openFull') }} →
        </router-link>
      </div>

      <div class="podium-grid">
        <article
          v-for="item in podiumEntries"
          :key="item.place"
          class="podium-card"
          :class="`place-${item.place}`"
        >
          <div class="podium-top">
            <span class="place-medal">
              {{ item.place === 1 ? '🥇' : item.place === 2 ? '🥈' : '🥉' }} {{ item.badge }}
            </span>
            <span v-if="item.team.seed" class="seed-pill">#{{ item.team.seed }}</span>
          </div>

          <h3 class="podium-team-name">{{ item.team.name }}</h3>

          <div class="podium-roster">
            <span v-if="item.team.captain" class="roster-pill captain">
              <svg width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden="true" style="flex-shrink:0;vertical-align:-1px">
                <path d="M2.4 11.8L1.8 4.8L5.3 7.6L8 3.4L10.7 7.6L14.2 4.8L13.6 11.8H2.4Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" />
              </svg>
              {{ item.team.captain.username }}
            </span>
            <span
              v-for="member in item.team.roster.filter(
                (m) => !m.isCaptain && m.registrationId !== item.team.captain?.registrationId,
              )"
              :key="member.registrationId"
              class="roster-pill"
            >
              {{ member.username }}
            </span>
          </div>
        </article>
      </div>
    </div>

    <!-- 2. Сводка сетки и матчей -->
    <div v-if="isBracketStageActive && bracket" class="summary-block">
      <div class="block-head">
        <div class="block-title-row">
          <span class="block-eyebrow">
            {{
              bracket.format === 'double_elimination'
                ? 'DOUBLE ELIMINATION'
                : 'SINGLE ELIMINATION'
            }}
          </span>
          <h2>{{ t('tournamentHub.bracketSummary.title') }}</h2>
          <span class="count-pill">
            {{ completedMatchesCount }} / {{ playableMatches.length }}
          </span>
        </div>

        <router-link :to="`/tournaments/${props.tournamentId}/bracket`" class="block-link">
          {{ t('tournamentHub.bracketSummary.openFull') }} →
        </router-link>
      </div>

      <div class="matches-grid">
        <article
          v-for="match in featuredMatches"
          :key="match.id"
          class="match-card"
          :class="match.status"
        >
          <div class="match-meta-row">
            <span class="match-stage">{{ stageLabel(match) }} · Bo{{ match.bestOf }}</span>
            <span class="match-status-tag" :class="match.status">
              {{
                match.status === 'ready'
                  ? t('tournamentHub.bracketSummary.statusReady')
                  : match.status === 'completed'
                    ? t('tournamentHub.bracketSummary.statusCompleted')
                    : t('tournamentHub.bracketSummary.statusPending')
              }}
            </span>
          </div>

          <div class="match-teams">
            <div
              class="match-team-row"
              :class="{ winner: match.winnerId && match.teamA?.id === match.winnerId }"
            >
              <div class="team-label">
                <span v-if="match.seedA" class="team-seed">#{{ match.seedA }}</span>
                <span class="team-name">
                  {{ match.teamA?.name || t('tournamentHub.bracketSummary.tbd') }}
                </span>
              </div>
              <strong class="team-score">{{ match.scoreA }}</strong>
            </div>

            <div
              class="match-team-row"
              :class="{ winner: match.winnerId && match.teamB?.id === match.winnerId }"
            >
              <div class="team-label">
                <span v-if="match.seedB" class="team-seed">#{{ match.seedB }}</span>
                <span class="team-name">
                  {{ match.teamB?.name || t('tournamentHub.bracketSummary.tbd') }}
                </span>
              </div>
              <strong class="team-score">{{ match.scoreB }}</strong>
            </div>
          </div>

          <div class="match-foot">
            <span v-if="match.drafter" class="drafter-mode-tag">
              {{ match.drafter.mode.toUpperCase() }}
            </span>
            <span v-else class="drafter-mode-muted">
              {{ t('tournamentHub.bracketSummary.noDrafter') }}
            </span>

            <router-link
              v-if="match.drafter"
              :to="`/drafter/${match.drafter.slug}`"
              class="match-action-link"
            >
              {{ t('tournamentHub.bracketSummary.openDrafter') }} →
            </router-link>
            <router-link
              v-else
              :to="`/tournaments/${props.tournamentId}/bracket`"
              class="match-action-link"
            >
              {{ t('tournamentHub.bracketSummary.openMatchInBracket') }} →
            </router-link>
          </div>
        </article>
      </div>
    </div>

    <!-- 3. Статистика чемпионских драфтов -->
    <div v-if="drafterAnalytics.totalGames > 0" class="summary-block">
      <div class="block-head">
        <div class="block-title-row">
          <span class="block-eyebrow">{{ t('tournamentHub.draftMeta.eyebrow') }}</span>
          <h2>{{ t('tournamentHub.draftMeta.title') }}</h2>
          <span class="count-pill">
            {{ t('tournamentHub.draftMeta.gamesCount', { count: drafterAnalytics.totalGames }) }}
          </span>
        </div>
      </div>

      <div class="meta-columns">
        <div class="meta-card">
          <div class="meta-card-title">{{ t('tournamentHub.draftMeta.topPicks') }}</div>
          <ul v-if="drafterAnalytics.topPicks.length > 0" class="champ-list">
            <li v-for="champ in drafterAnalytics.topPicks" :key="champ.id" class="champ-row">
              <div class="champ-info">
                <img
                  v-if="champ.iconUrl"
                  :src="champ.iconUrl"
                  :alt="champ.name"
                  class="champ-avatar"
                  loading="lazy"
                />
                <span class="champ-name">{{ champ.name }}</span>
              </div>
              <div class="champ-metric">
                <strong>{{ champ.count }}</strong>
                <span>{{ champ.rate }}%</span>
              </div>
            </li>
          </ul>
          <p v-else class="meta-empty">—</p>
        </div>

        <div class="meta-card">
          <div class="meta-card-title">{{ t('tournamentHub.draftMeta.topBans') }}</div>
          <ul v-if="drafterAnalytics.topBans.length > 0" class="champ-list">
            <li v-for="champ in drafterAnalytics.topBans" :key="champ.id" class="champ-row">
              <div class="champ-info">
                <img
                  v-if="champ.iconUrl"
                  :src="champ.iconUrl"
                  :alt="champ.name"
                  class="champ-avatar"
                  loading="lazy"
                />
                <span class="champ-name">{{ champ.name }}</span>
              </div>
              <div class="champ-metric">
                <strong>{{ champ.count }}</strong>
                <span>{{ champ.rate }}%</span>
              </div>
            </li>
          </ul>
          <p v-else class="meta-empty">—</p>
        </div>

        <div class="meta-card">
          <div class="meta-card-title">{{ t('tournamentHub.draftMeta.topPresence') }}</div>
          <ul v-if="drafterAnalytics.topPresence.length > 0" class="champ-list">
            <li v-for="champ in drafterAnalytics.topPresence" :key="champ.id" class="champ-row">
              <div class="champ-info">
                <img
                  v-if="champ.iconUrl"
                  :src="champ.iconUrl"
                  :alt="champ.name"
                  class="champ-avatar"
                  loading="lazy"
                />
                <span class="champ-name">{{ champ.name }}</span>
              </div>
              <div class="champ-metric">
                <strong>{{ champ.count }}</strong>
                <span>{{ champ.rate }}%</span>
              </div>
            </li>
          </ul>
          <p v-else class="meta-empty">—</p>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.overview-summary-wrap {
  width: 100%;
  padding: 24px 5% 0;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.summary-block {
  background: var(--bg-surface-1, #12101d);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 16px;
  padding: 20px 24px;
}

.podium-block {
  background:
    radial-gradient(ellipse 70% 100% at 10% 0%, rgba(251, 191, 36, 0.1) 0%, transparent 65%),
    var(--bg-surface-1, #12101d);
  border-color: rgba(251, 191, 36, 0.24);
}

.block-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
}

.block-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.block-eyebrow {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  padding: 3px 8px;
  border-radius: 5px;
  background: rgba(var(--accent-secondary-rgb), 0.1);
  color: var(--accent-secondary);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.24);
}

.block-title-row h2 {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
  color: var(--text-primary);
}

.count-pill {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 9px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  color: var(--accent-secondary);
}

.block-link {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--accent-secondary);
  text-decoration: none;
  transition: color 0.15s ease;
}

.block-link:hover {
  color: #ffffff;
}

/* Подиум */
.podium-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
  gap: 14px;
}

.podium-card {
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  border-radius: 12px;
  padding: 16px 18px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.podium-card.place-1 {
  border-color: rgba(251, 191, 36, 0.45);
  box-shadow: inset 0 0 24px rgba(251, 191, 36, 0.07);
}

.podium-card.place-2 {
  border-color: rgba(203, 213, 225, 0.34);
}

.podium-card.place-3 {
  border-color: rgba(217, 119, 6, 0.34);
}

.podium-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.place-medal {
  font-size: 11.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #f3e7d3;
}

.seed-pill {
  font-size: 11px;
  font-weight: 700;
  color: var(--text-muted, #9d96ae);
}

.podium-team-name {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
  color: var(--text-primary);
}

.podium-roster {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.roster-pill {
  font-size: 11.5px;
  padding: 3px 8px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.05);
  color: #b7b1c6;
}

.roster-pill.captain {
  background: rgba(245, 158, 11, 0.13);
  color: #fcd34d;
}

/* Матчи сетки */
.matches-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(265px, 1fr));
  gap: 14px;
}

.match-card {
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  border-radius: 12px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.match-card.ready {
  border-color: rgba(52, 211, 153, 0.36);
}

.match-meta-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.match-stage {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-muted, #9d96ae);
}

.match-status-tag {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-muted, #9d96ae);
}

.match-status-tag.ready {
  background: rgba(52, 211, 153, 0.14);
  color: #6ee7b7;
}

.match-status-tag.completed {
  background: rgba(var(--accent-secondary-rgb), 0.12);
  color: var(--accent-secondary);
}

.match-teams {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.match-team-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 6px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.045);
  color: #b7b1c6;
}

.match-team-row.winner {
  background: rgba(52, 211, 153, 0.1);
  color: var(--text-primary);
}

.team-label {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
}

.team-seed {
  font-size: 11px;
  font-weight: 700;
  color: var(--text-muted, #9d96ae);
}

.team-name {
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.team-score {
  font-size: 14px;
  font-weight: 700;
}

.match-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.drafter-mode-tag {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.1em;
  padding: 2px 6px;
  border-radius: 4px;
  background: var(--accent-champagne-soft, rgba(var(--accent-secondary-rgb), 0.14));
  color: var(--accent-champagne, var(--accent-secondary));
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.24);
}

.drafter-mode-muted {
  font-size: 11px;
  color: #8f88a0;
}

.match-action-link {
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-secondary);
  text-decoration: none;
}

.match-action-link:hover {
  color: #ffffff;
}

/* Статистика драфтов */
.meta-columns {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
  gap: 14px;
}

.meta-card {
  background: var(--bg-surface-2, #171525);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  border-radius: 12px;
  padding: 14px 16px;
}

.meta-card-title {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--accent-secondary);
  margin-bottom: 10px;
}

.champ-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.champ-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 5px 8px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.025);
}

.champ-info {
  display: flex;
  align-items: center;
  gap: 9px;
  min-width: 0;
}

.champ-avatar {
  width: 26px;
  height: 26px;
  border-radius: 6px;
  object-fit: cover;
  border: 1px solid rgba(255, 255, 255, 0.14);
  flex-shrink: 0;
}

.champ-name {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.champ-metric {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  flex-shrink: 0;
}

.champ-metric strong {
  color: var(--text-primary);
}

.champ-metric span {
  color: var(--text-muted, #9d96ae);
  min-width: 34px;
  text-align: right;
}

.meta-empty {
  margin: 0;
  font-size: 13px;
  color: #8f88a0;
}
</style>
