<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LobbyParticipant } from '@/types/tournament'

type RankTier =
  | 'iron'
  | 'bronze'
  | 'silver'
  | 'gold'
  | 'platinum'
  | 'emerald'
  | 'diamond'
  | 'master'
  | 'grandmaster'
  | 'challenger'
  | 'unranked'

type SortField = 'reg' | 'rank' | 'captain'
type SortDir = 'asc' | 'desc'
type PaginationMode = 'pages' | 'loadMore'

const PAGE_SIZE = 10

const TIER_WEIGHTS: Record<RankTier, number> = {
  challenger: 10_000_000,
  grandmaster: 9_000_000,
  master: 8_000_000,
  diamond: 7_000_000,
  emerald: 6_000_000,
  platinum: 5_000_000,
  gold: 4_000_000,
  silver: 3_000_000,
  bronze: 2_000_000,
  iron: 1_000_000,
  unranked: -1,
}

const props = defineProps<{
  participants: LobbyParticipant[]
  currentUserId?: number | null
  searchQuery: string
  onlyCaptains: boolean
}>()

const { t } = useI18n({ useScope: 'global' })

const sortState = ref<{ field: SortField; dir: SortDir } | null>(null)
const paginationMode = ref<PaginationMode>('pages')
const currentPage = ref(1)
const loadedCount = ref(PAGE_SIZE)

function toggleSort(field: SortField, defaultDir: SortDir) {
  const current = sortState.value
  if (!current || current.field !== field) {
    sortState.value = { field, dir: defaultDir }
    return
  }
  if (current.dir === defaultDir) {
    sortState.value = { field, dir: defaultDir === 'desc' ? 'asc' : 'desc' }
    return
  }
  sortState.value = null
}

function getSortIndicator(field: SortField): string {
  if (sortState.value?.field !== field) return '⇅'
  return sortState.value.dir === 'desc' ? '↓' : '↑'
}

function resolveTier(rank: string | null | undefined): RankTier {
  const r = (rank || '').trim().toLowerCase()
  if (r.startsWith('challenger')) return 'challenger'
  if (r.startsWith('grandmaster')) return 'grandmaster'
  if (r.startsWith('master')) return 'master'
  if (r.startsWith('diamond')) return 'diamond'
  if (r.startsWith('emerald')) return 'emerald'
  if (r.startsWith('platinum')) return 'platinum'
  if (r.startsWith('gold')) return 'gold'
  if (r.startsWith('silver')) return 'silver'
  if (r.startsWith('bronze')) return 'bronze'
  if (r.startsWith('iron')) return 'iron'
  return 'unranked'
}

function getRankScore(rank: string | null | undefined): number {
  const tier = resolveTier(rank)
  if (tier === 'unranked') return -1

  const raw = (rank || '').trim()
  let divisionBonus = 0

  const divMatch = raw.match(/^[a-z]+\s+(IV|III|II|I|[1-4])(?:\b|\s|\()/i)
  if (divMatch && divMatch[1]) {
    const div = divMatch[1].toUpperCase()
    if (div === 'I' || div === '1') divisionBonus = 400_000
    else if (div === 'II' || div === '2') divisionBonus = 300_000
    else if (div === 'III' || div === '3') divisionBonus = 200_000
    else if (div === 'IV' || div === '4') divisionBonus = 100_000
  }

  let lp = 0
  const lpMatch = raw.match(/(\d+)\s*lp/i)
  if (lpMatch && lpMatch[1]) {
    lp = Number.parseInt(lpMatch[1], 10) || 0
  }

  return TIER_WEIGHTS[tier] + divisionBonus + lp
}

function getProfileIconUrl(iconId?: number): string {
  const id = iconId && iconId > 0 ? iconId : 29
  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/profile-icons/${id}.jpg`
}

function getChampionIconUrl(championId: number): string {
  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/champion-icons/${championId}.png`
}

function formatMasteryPoints(pts: number): string {
  if (pts >= 1_000_000) return `${(pts / 1_000_000).toFixed(1)}M`
  if (pts >= 1_000) return `${Math.round(pts / 1_000)}k`
  return String(pts)
}

interface IndexedParticipant {
  regOrder: number
  data: LobbyParticipant
}

const indexedParticipants = computed<IndexedParticipant[]>(() => {
  const sortedByReg = [...props.participants].sort((a, b) => a.id - b.id)
  return sortedByReg.map((p, i) => ({
    regOrder: i + 1,
    data: p,
  }))
})

const filteredParticipants = computed(() => {
  const q = props.searchQuery.trim().toLowerCase()
  return indexedParticipants.value.filter(({ data: p }) => {
    if (props.onlyCaptains && !p.isCaptainWilling) return false
    if (!q) return true
    return (
      p.riotId?.toLowerCase().includes(q) ||
      p.user.username.toLowerCase().includes(q) ||
      (p.lolRank ?? '').toLowerCase().includes(q)
    )
  })
})

const sortedParticipants = computed(() => {
  const list = filteredParticipants.value
  const active = sortState.value
  if (!active) return list

  const dir = active.dir === 'desc' ? -1 : 1
  return [...list].sort((a, b) => {
    if (active.field === 'reg') {
      return (a.regOrder - b.regOrder) * dir
    }
    if (active.field === 'captain') {
      const capA = a.data.isCaptainWilling ? 1 : 0
      const capB = b.data.isCaptainWilling ? 1 : 0
      if (capA !== capB) {
        return (capA - capB) * dir
      }
      return a.regOrder - b.regOrder
    }
    const scoreA = getRankScore(a.data.lolRank)
    const scoreB = getRankScore(b.data.lolRank)
    if (scoreA === scoreB) return a.regOrder - b.regOrder
    if (scoreA < 0) return 1
    if (scoreB < 0) return -1
    return (scoreA - scoreB) * dir
  })
})

const totalFiltered = computed(() => sortedParticipants.value.length)

const totalPages = computed(() => Math.max(1, Math.ceil(totalFiltered.value / PAGE_SIZE)))

const safePage = computed(() => Math.min(Math.max(1, currentPage.value), totalPages.value))

const visibleParticipants = computed(() => {
  if (paginationMode.value === 'pages') {
    const start = (safePage.value - 1) * PAGE_SIZE
    return sortedParticipants.value.slice(start, start + PAGE_SIZE)
  }
  return sortedParticipants.value.slice(0, loadedCount.value)
})

const rangeStart = computed(() => {
  if (totalFiltered.value === 0) return 0
  return paginationMode.value === 'pages' ? (safePage.value - 1) * PAGE_SIZE + 1 : 1
})

const rangeEnd = computed(() => {
  if (totalFiltered.value === 0) return 0
  return paginationMode.value === 'pages'
    ? Math.min(safePage.value * PAGE_SIZE, totalFiltered.value)
    : Math.min(loadedCount.value, totalFiltered.value)
})

const remainingCount = computed(() => Math.max(0, totalFiltered.value - loadedCount.value))

function resetPagination() {
  currentPage.value = 1
  loadedCount.value = PAGE_SIZE
}

watch(
  [() => props.searchQuery, () => props.onlyCaptains, sortState],
  () => {
    resetPagination()
  },
  { deep: true },
)

function setPaginationMode(mode: PaginationMode) {
  if (paginationMode.value === mode) return
  paginationMode.value = mode
  resetPagination()
}

function loadMore() {
  loadedCount.value = Math.min(totalFiltered.value, loadedCount.value + PAGE_SIZE)
}

function collapseLoaded() {
  loadedCount.value = PAGE_SIZE
}

function getCrestUrl(tier: RankTier): string {
  return `/ranked/crests/${tier}.png`
}

function normalizeRoleKey(role: string): string {
  const r = role.trim().toLowerCase()
  if (r === 'top') return 'top'
  if (r === 'jungle' || r === 'jg') return 'jungle'
  if (r === 'middle' || r === 'mid') return 'middle'
  if (r === 'bottom' || r === 'bot' || r === 'adc') return 'bottom'
  return 'utility'
}

function getRoleIconUrl(role: string): string {
  const key = normalizeRoleKey(role)
  return `/ranked/roles/${key}.png`
}

function formatCleanRank(rawRank: string | null | undefined): string {
  if (!rawRank) return 'Unranked'
  return rawRank.replace(/\s*\[[A-Z0-9]+\]\s*$/i, '').trim() || 'Unranked'
}

function formatRegionLabel(rawRegion: string | null | undefined): string {
  if (!rawRegion) return ''
  const upper = rawRegion.trim().toUpperCase()
  if (upper === 'EUW1') return 'EUW'
  if (upper === 'EUN1') return 'EUNE'
  if (upper === 'RU1') return 'RU'
  if (upper === 'NA1') return 'NA'
  if (upper === 'TR1') return 'TR'
  return upper
}

function getDiscordTag(p: { riotId?: string | null; user?: { username?: string | null } | null }): string | null {
  const discordName = p.user?.username?.trim()
  if (!discordName) return null
  if (p.riotId && discordName.toLowerCase() === p.riotId.trim().toLowerCase()) {
    return null
  }
  return discordName
}

function getRoleBadgeTitle(p: any, role: string): string {
  const baseTitle = t(`tournamentHub.lobby.roles.${role}`)
  const percentages = p?.stats?.rolePercentages
  if (!percentages || typeof percentages !== 'object') {
    return baseTitle
  }
  const pct = percentages[role] ?? percentages[role.toUpperCase()]
  return typeof pct === 'number' && pct > 0 ? `${baseTitle} (${pct}%)` : baseTitle
}
</script>

<template>
  <div class="lobby-wrap">
    <div v-if="props.participants.length === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.empty') }}
    </div>

    <div v-else-if="totalFiltered === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.emptyFiltered') }}
    </div>

    <template v-else>
      <div class="table-scroll">
        <table class="lobby-table">
          <thead>
            <tr>
              <th
                class="idx-col"
                :aria-sort="
                  sortState?.field === 'reg'
                    ? sortState.dir === 'desc'
                      ? 'descending'
                      : 'ascending'
                    : 'none'
                "
              >
                <button
                  type="button"
                  class="sort-th-btn"
                  :class="{ active: sortState?.field === 'reg' }"
                  :title="t('tournamentHub.lobby.sortByReg')"
                  @click="toggleSort('reg', 'desc')"
                >
                  <span>{{ t('tournamentHub.lobby.colIndex') }}</span>
                  <span class="sort-indicator" aria-hidden="true">
                    {{ getSortIndicator('reg') }}
                  </span>
                </button>
              </th>
              <th>{{ t('tournamentHub.lobby.colPlayer') }}</th>
              <th
                class="rank-th"
                :aria-sort="
                  sortState?.field === 'rank'
                    ? sortState.dir === 'desc'
                      ? 'descending'
                      : 'ascending'
                    : 'none'
                "
              >
                <button
                  type="button"
                  class="sort-th-btn"
                  :class="{ active: sortState?.field === 'rank' }"
                  :title="t('tournamentHub.lobby.sortByRank')"
                  @click="toggleSort('rank', 'desc')"
                >
                  <span>{{ t('tournamentHub.lobby.colRank') }}</span>
                  <span class="sort-indicator" aria-hidden="true">
                    {{ getSortIndicator('rank') }}
                  </span>
                </button>
              </th>
              <th>{{ t('tournamentHub.lobby.colRolesPool') }}</th>
              <th
                :aria-sort="
                  sortState?.field === 'captain'
                    ? sortState.dir === 'desc'
                      ? 'descending'
                      : 'ascending'
                    : 'none'
                "
              >
                <button
                  type="button"
                  class="sort-th-btn"
                  :class="{ active: sortState?.field === 'captain' }"
                  :title="t('tournamentHub.lobby.sortByCaptain')"
                  @click="toggleSort('captain', 'desc')"
                >
                  <span>{{ t('tournamentHub.lobby.colRole') }}</span>
                  <span class="sort-indicator" aria-hidden="true">
                    {{ getSortIndicator('captain') }}
                  </span>
                </button>
              </th>
              <th class="stats-col">{{ t('tournamentHub.lobby.colStats') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="{ regOrder, data: p } in visibleParticipants"
              :key="p.id"
              :class="{ 'is-me': props.currentUserId === p.user.id }"
            >
              <td class="idx-col">{{ regOrder }}</td>

              <!-- Игрок + иконка призывателя -->
              <td class="player-col">
                <div class="player-identity">
                  <div v-if="p.stats?.profileIconId" class="summoner-avatar-wrap">
                    <img
                      :src="getProfileIconUrl(p.stats.profileIconId)"
                      alt=""
                      class="summoner-avatar"
                      loading="lazy"
                    />
                    <span v-if="p.stats.summonerLevel" class="summoner-lvl">
                      {{ p.stats.summonerLevel }}
                    </span>
                  </div>

                  <div class="player-identity-stack">
                    <div class="player-name-line">
                      <strong>{{ p.riotId || p.user.username }}</strong>
                      <span v-if="p.region" class="region-tag">{{ formatRegionLabel(p.region) }}</span>
                      <span v-if="props.currentUserId === p.user.id" class="me-badge">
                        {{ t('tournamentHub.lobby.meBadge') }}
                      </span>
                      <span
                        v-if="p.checkinStatus === 'confirmed'"
                        class="ci-row-badge confirmed"
                      >
                        <svg width="10" height="10" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                          <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        {{ t('tournamentHub.checkin.badgeConfirmed') }}
                      </span>
                      <span
                        v-else-if="p.checkinStatus === 'standby'"
                        class="ci-row-badge standby"
                      >
                        {{ t('tournamentHub.checkin.badgeStandby') }}
                      </span>
                    </div>
                    <div v-if="getDiscordTag(p)" class="discord-sub-row">
                      <svg class="discord-mini-icon" viewBox="0 0 24 24" aria-hidden="true">
                        <path fill="currentColor" d="M20.32 4.37a19.8 19.8 0 0 0-4.89-1.52.07.07 0 0 0-.08.04c-.21.38-.45.87-.61 1.25a18.27 18.27 0 0 0-5.49 0 12.64 12.64 0 0 0-.62-1.25.08.08 0 0 0-.08-.04A19.74 19.74 0 0 0 3.68 4.37a.07.07 0 0 0-.03.03C.53 9.05-.32 13.58.1 18.06a.08.08 0 0 0 .03.06 19.9 19.9 0 0 0 6 3.03.08.08 0 0 0 .08-.03c.46-.63.87-1.3 1.22-2a.08.08 0 0 0-.04-.11 13.1 13.1 0 0 1-1.87-.9.08.08 0 0 1-.01-.13c.13-.09.25-.19.37-.29a.08.08 0 0 1 .08-.01c3.93 1.79 8.18 1.79 12.07 0a.08.08 0 0 1 .08.01c.12.1.25.2.37.29a.08.08 0 0 1-.01.13c-.6.35-1.22.65-1.87.9a.08.08 0 0 0-.04.11c.36.7.77 1.37 1.22 2a.08.08 0 0 0 .08.03 19.83 19.83 0 0 0 6-3.03.08.08 0 0 0 .03-.06c.5-5.18-.84-9.68-3.55-13.66a.06.06 0 0 0-.03-.03ZM8.02 15.33c-1.18 0-2.16-1.08-2.16-2.42 0-1.33.96-2.42 2.16-2.42 1.21 0 2.18 1.1 2.16 2.42 0 1.34-.96 2.42-2.16 2.42Zm7.97 0c-1.18 0-2.16-1.08-2.16-2.42 0-1.33.96-2.42 2.16-2.42 1.21 0 2.18 1.1 2.16 2.42 0 1.34-.95 2.42-2.16 2.42Z"/>
                      </svg>
                      <span>{{ getDiscordTag(p) }}</span>
                    </div>
                  </div>
                </div>
              </td>

              <!-- Ранг + герб лиги + винрейт -->
              <td class="rank-col">
                <div class="rank-cell" :class="`tier-${resolveTier(p.lolRank)}`">
                  <span
                    v-if="getCrestUrl(resolveTier(p.lolRank))"
                    class="rank-crest-bg"
                    :style="{ backgroundImage: `url(${getCrestUrl(resolveTier(p.lolRank))})` }"
                    aria-hidden="true"
                  ></span>

                  <div class="rank-stack">
                    <span class="rank-pill">{{ formatCleanRank(p.lolRank) }}</span>

                    <span v-if="p.stats?.solo && p.stats.solo.games > 0" class="rank-sub-meta">
                      <strong :class="{ 'good-wr': p.stats.solo.winrate >= 53 }">
                        {{ p.stats.solo.winrate }}% WR
                      </strong>
                      · {{ p.stats.solo.games }} {{ t('tournamentHub.lobby.gamesShort') }}
                    </span>
                  </div>
                </div>
              </td>

              <!-- Основные роли + топ-3 чемпиона -->
              <td class="pool-col">
                <div
                  v-if="(p.stats?.mainRoles?.length ?? 0) > 0 || (p.stats?.topChampions?.length ?? 0) > 0"
                  class="roles-pool-cell"
                >
                  <div v-if="p.stats?.mainRoles?.length" class="role-icons-group">
                    <span
                      v-for="(role, rIdx) in p.stats.mainRoles.slice(0, 2)"
                      :key="role"
                      class="role-badge"
                      :class="{ secondary: rIdx > 0 }"
                      :title="getRoleBadgeTitle(p, role)"
                    >
                      <img
                        :src="getRoleIconUrl(role)"
                        :alt="t(`tournamentHub.lobby.roles.${role}`)"
                        class="role-icon-img"
                        loading="lazy"
                      />
                    </span>
                    <span
                      v-if="p.stats.mainRoles.length === 1"
                      class="role-badge empty"
                      aria-hidden="true"
                    ></span>
                  </div>

                  <span
                    v-if="p.stats?.mainRoles?.length && p.stats?.topChampions?.length"
                    class="pool-divider"
                  ></span>

                  <div v-if="p.stats?.topChampions?.length" class="champ-icons-group">
                    <div
                      v-for="champ in p.stats.topChampions.slice(0, 3)"
                      :key="champ.championId"
                      class="champ-avatar-wrap"
                      :title="
                        t('tournamentHub.lobby.masteryPoints', {
                          points: formatMasteryPoints(champ.masteryPoints),
                        })
                      "
                    >
                      <img
                        :src="getChampionIconUrl(champ.championId)"
                        alt=""
                        class="champ-avatar"
                        loading="lazy"
                      />
                    </div>
                  </div>
                </div>
                <span v-else class="muted-dash">—</span>
              </td>

              <!-- Роль в пуле -->
              <td>
                <span v-if="p.isCaptainWilling" class="cap-badge">
                  {{ t('tournamentHub.lobby.captainCandidate') }}
                </span>
                <span v-else class="muted-text">
                  {{ t('tournamentHub.lobby.regularPlayer') }}
                </span>
              </td>

              <!-- Внешние ссылки -->
              <td class="links-col">
                <div class="links-row">
                  <a
                    v-if="p.links.opgg"
                    :href="p.links.opgg"
                    target="_blank"
                    rel="noopener"
                    class="ext-link opgg"
                  >
                    OP.GG
                  </a>
                  <a
                    v-if="p.links.leagueOfGraphs"
                    :href="p.links.leagueOfGraphs"
                    target="_blank"
                    rel="noopener"
                    class="ext-link log"
                  >
                    LoG
                  </a>
                  <a
                    v-if="p.links.dpm"
                    :href="p.links.dpm"
                    target="_blank"
                    rel="noopener"
                    class="ext-link dpm"
                  >
                    DPM
                  </a>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Пагинация по 10 записей: слева-направо или «Загрузить ещё» -->
      <div v-if="totalFiltered > PAGE_SIZE" class="lobby-footer">
        <div class="footer-left">
          <span class="range-info">
            {{
              t('tournamentHub.lobby.showingRange', {
                from: rangeStart,
                to: rangeEnd,
                total: totalFiltered,
              })
            }}
          </span>

          <div class="mode-switch" role="group" :aria-label="t('tournamentHub.lobby.viewMode')">
            <button
              type="button"
              class="mode-btn"
              :class="{ active: paginationMode === 'pages' }"
              @click="setPaginationMode('pages')"
            >
              {{ t('tournamentHub.lobby.modePages') }}
            </button>
            <button
              type="button"
              class="mode-btn"
              :class="{ active: paginationMode === 'loadMore' }"
              @click="setPaginationMode('loadMore')"
            >
              {{ t('tournamentHub.lobby.modeLoadMore') }}
            </button>
          </div>
        </div>

        <div v-if="paginationMode === 'pages'" class="pager-controls">
          <button
            type="button"
            class="pager-btn"
            :disabled="safePage <= 1"
            @click="currentPage = safePage - 1"
          >
            ← {{ t('tournamentHub.lobby.prevPage') }}
          </button>

          <span class="page-indicator">{{ safePage }} / {{ totalPages }}</span>

          <button
            type="button"
            class="pager-btn"
            :disabled="safePage >= totalPages"
            @click="currentPage = safePage + 1"
          >
            {{ t('tournamentHub.lobby.nextPage') }} →
          </button>
        </div>

        <div v-else class="pager-controls">
          <button
            v-if="remainingCount > 0"
            type="button"
            class="pager-btn accent"
            @click="loadMore"
          >
            {{
              t('tournamentHub.lobby.loadMoreBtn', {
                count: Math.min(PAGE_SIZE, remainingCount),
                remaining: remainingCount,
              })
            }}
          </button>

          <button
            v-if="loadedCount > PAGE_SIZE"
            type="button"
            class="pager-btn"
            @click="collapseLoaded"
          >
            {{ t('tournamentHub.lobby.collapseBtn') }}
          </button>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.table-scroll {
  overflow-x: auto;
}

.lobby-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}

.lobby-table th,
.lobby-table td {
  padding: 12px 20px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 13px;
}

.lobby-table td.rank-col {
  padding: 0;
  width: 265px;
}

.lobby-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #8b849b;
  background: rgba(var(--bg-deep-rgb), 0.45);
}

.sort-th-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 0;
  border: 0;
  background: transparent;
  font: inherit;
  letter-spacing: inherit;
  text-transform: inherit;
  color: inherit;
  cursor: pointer;
  white-space: nowrap;
  transition: color 0.15s ease;
}

.sort-th-btn:hover,
.sort-th-btn.active {
  color: var(--accent-secondary);
}

.sort-indicator {
  font-size: 11px;
  opacity: 0.55;
  transition: opacity 0.15s ease;
}

.sort-th-btn:hover .sort-indicator,
.sort-th-btn.active .sort-indicator {
  opacity: 1;
}

.lobby-table tbody tr {
  transition: background-color 0.15s ease;
}

.lobby-table tbody tr:hover {
  background: rgba(255, 255, 255, 0.025);
}

.lobby-table tbody tr:last-child td {
  border-bottom: 0;
}

.lobby-table tr.is-me {
  background: rgba(var(--accent-secondary-rgb), 0.07);
}

.idx-col {
  color: #8b849b;
  width: 64px;
}

/* Игрок и аватар призывателя */
.player-identity {
  display: flex;
  align-items: center;
  gap: 11px;
}

.summoner-avatar-wrap {
  position: relative;
  width: 30px;
  height: 30px;
  flex-shrink: 0;
}

.summoner-avatar {
  width: 30px;
  height: 30px;
  border-radius: 7px;
  object-fit: cover;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  background: #12101c;
}

.summoner-lvl {
  position: absolute;
  bottom: -4px;
  right: -4px;
  font-size: 9px;
  font-weight: 800;
  line-height: 1;
  padding: 2px 4px;
  border-radius: 4px;
  background: #0c0a14;
  color: var(--accent-secondary);
  border: 1px solid rgba(255, 255, 255, 0.14);
}

.player-name-line {
  display: flex;
  align-items: center;
  gap: 8px;
}

.me-badge {
  font-size: 10px;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(var(--accent-secondary-rgb), 0.18);
  color: var(--accent-secondary);
}

/* Ячейка ранга с бесшовным затуханием справа и выровненным контрастом */
.rank-cell {
  --tier-color: var(--accent-secondary);
  --crest-opacity: 0.28;
  --crest-hover-opacity: 0.44;
  --crest-brightness: 0.96;
  position: relative;
  overflow: hidden;
  display: flex;
  align-items: center;
  min-height: 52px;
  padding: 10px 20px;
  background: linear-gradient(
    90deg,
    transparent 14%,
    color-mix(in srgb, var(--tier-color) 9%, transparent) 66%,
    transparent 100%
  );
}

.rank-cell.tier-iron {
  --tier-color: #a39b95;
  --crest-opacity: 0.46;
  --crest-hover-opacity: 0.62;
  --crest-brightness: 1.14;
}

.rank-cell.tier-bronze {
  --tier-color: #cf8250;
  --crest-opacity: 0.38;
  --crest-hover-opacity: 0.54;
  --crest-brightness: 1.06;
}

.rank-cell.tier-silver { --tier-color: #a8b8c8; }
.rank-cell.tier-gold { --tier-color: #eab308; }
.rank-cell.tier-platinum { --tier-color: #2dd4bf; }
.rank-cell.tier-emerald { --tier-color: #10b981; }
.rank-cell.tier-diamond { --tier-color: #60a5fa; }
.rank-cell.tier-master { --tier-color: #c084fc; }
.rank-cell.tier-grandmaster { --tier-color: #fb7185; }
.rank-cell.tier-challenger { --tier-color: #38bdf8; }

.rank-cell.tier-unranked {
  --tier-color: #78718a;
  --crest-opacity: 0.34;
  --crest-hover-opacity: 0.48;
}

.rank-crest-bg {
  position: absolute;
  right: 18px;
  top: 50%;
  width: 112px;
  height: 112px;
  transform: translateY(-50%);
  background-size: contain;
  background-repeat: no-repeat;
  background-position: center;
  opacity: var(--crest-opacity);
  filter: saturate(0.94) brightness(var(--crest-brightness));
  -webkit-mask-image: linear-gradient(
    90deg,
    transparent 0%,
    rgba(0, 0, 0, 0.44) 34%,
    #000 66%,
    rgba(0, 0, 0, 0.5) 86%,
    transparent 100%
  );
  mask-image: linear-gradient(
    90deg,
    transparent 0%,
    rgba(0, 0, 0, 0.44) 34%,
    #000 66%,
    rgba(0, 0, 0, 0.5) 86%,
    transparent 100%
  );
  pointer-events: none;
  transition:
    opacity 0.2s ease,
    transform 0.2s ease;
}

.lobby-table tbody tr:hover .rank-crest-bg {
  opacity: var(--crest-hover-opacity);
  transform: translateY(-50%) scale(1.04);
}

.rank-stack {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.rank-pill {
  font-weight: 600;
  color: color-mix(in srgb, var(--tier-color) 62%, var(--text-primary));
  text-shadow: 0 1px 10px rgba(var(--bg-deep-rgb), 0.92);
  white-space: nowrap;
}

.rank-sub-meta {
  font-size: 11px;
  color: var(--text-muted);
  text-shadow: 0 1px 8px rgba(var(--bg-deep-rgb), 0.95);
}

.rank-sub-meta strong {
  font-weight: 600;
  color: #c4bed0;
}

.rank-sub-meta strong.good-wr {
  color: #6ee7b7;
}

/* Роли и пул чемпионов */
.roles-pool-cell {
  display: inline-flex;
  align-items: center;
  gap: 10px;
}

.role-icons-group {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.role-badge {
  width: 26px;
  height: 26px;
  border-radius: 6px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(var(--accent-secondary-rgb), 0.11);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
}

.role-badge.secondary {
  opacity: 0.56;
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.09);
  filter: grayscale(0.35);
}

.role-badge.empty {
  background: rgba(255, 255, 255, 0.015);
  border: 1px dashed rgba(255, 255, 255, 0.12);
}

.role-icon-img {
  width: 17px;
  height: 17px;
  object-fit: contain;
}

.pool-divider {
  width: 1px;
  height: 18px;
  background: rgba(255, 255, 255, 0.09);
}

.champ-icons-group {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}

.champ-avatar-wrap {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  overflow: hidden;
  border: 1px solid rgba(255, 255, 255, 0.16);
  background: #12101c;
  transition:
    transform 0.15s ease,
    border-color 0.15s ease;
}

.champ-avatar-wrap:hover {
  transform: scale(1.14);
  border-color: var(--accent-secondary);
}

.champ-avatar {
  width: 100%;
  height: 100%;
  object-fit: cover;
  transform: scale(1.08);
}

.muted-dash {
  color: #5b556b;
}

.cap-badge {
  color: #fbbf24;
  font-weight: 600;
  font-size: 12px;
}

.muted-text {
  color: #8b849b;
}

.stats-col {
  text-align: right;
}

.links-col {
  text-align: right;
}

.links-row {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.ext-link {
  padding: 3px 8px;
  border-radius: 4px;
  text-decoration: none;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.06em;
  color: var(--text-muted);
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.09);
  transition:
    color 0.15s ease,
    border-color 0.15s ease,
    background-color 0.15s ease;
}

.ext-link.opgg:hover {
  color: #93c5fd;
  border-color: rgba(96, 165, 250, 0.45);
  background: rgba(59, 130, 246, 0.14);
}

.ext-link.log:hover {
  color: #fda4af;
  border-color: rgba(var(--accent-primary-rgb), 0.45);
  background: rgba(var(--accent-primary-rgb), 0.14);
}

.ext-link.dpm:hover {
  color: #d8b4fe;
  border-color: rgba(168, 85, 247, 0.45);
  background: rgba(168, 85, 247, 0.14);
}

.empty-lobby {
  padding: 48px 24px;
  text-align: center;
  color: var(--text-muted);
  font-size: 13.5px;
}

.player-identity-stack {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.region-tag {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.04em;
  padding: 1px 5px;
  border-radius: 4px;
  color: #a1a1aa;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.discord-sub-row {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 12px;
  color: #8b8fa3;
  line-height: 1.2;
}

.discord-mini-icon {
  width: 12px;
  height: 12px;
  color: #7289da;
  flex-shrink: 0;
}

/* Футер таблицы и пагинация */
.lobby-footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 13px 20px;
  border-top: 1px solid rgba(255, 255, 255, 0.07);
  background: rgba(var(--bg-deep-rgb), 0.45);
}

.footer-left {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}

.range-info {
  font-size: 12px;
  color: var(--text-muted);
}

.mode-switch {
  display: inline-flex;
  align-items: center;
  padding: 2px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.mode-btn {
  padding: 4px 10px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: #8b849b;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.mode-btn:hover {
  color: var(--text-primary);
}

.mode-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.15);
  color: var(--accent-secondary);
}

.pager-controls {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.pager-btn {
  padding: 6px 12px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.04);
  color: #e4e0ec;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.pager-btn:hover:not(:disabled) {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: #ffffff;
  background: rgba(var(--accent-secondary-rgb), 0.12);
}

.pager-btn:disabled {
  opacity: 0.38;
  cursor: not-allowed;
}

.pager-btn.accent {
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.1);
}

.page-indicator {
  font-size: 12px;
  font-weight: 700;
  color: var(--accent-secondary);
  padding: 0 6px;
  min-width: 44px;
  text-align: center;
}

.ci-row-badge {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
}

.ci-row-badge.confirmed {
  background: rgba(16, 185, 129, 0.15);
  color: #6ee7b7;
  border: 1px solid rgba(52, 211, 153, 0.3);
}

.ci-row-badge.standby {
  background: rgba(239, 68, 68, 0.14);
  color: #fca5a5;
  border: 1px solid rgba(248, 113, 113, 0.3);
}

/* mobile-responsive: lobby cards */
@media (max-width: 680px) {
  .table-scroll {
    overflow-x: visible;
  }

  .lobby-table,
  .lobby-table tbody {
    display: block;
    width: 100%;
  }

  .lobby-table thead {
    display: none;
  }

  .lobby-table tbody tr {
    display: grid;
    grid-template-columns: minmax(16px, auto) minmax(0, 1fr) auto;
    grid-template-areas:
      'idx player player'
      'rank rank role'
      'pool pool links';
    align-items: center;
    gap: 8px 10px;
    padding: 12px 14px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  }

  .lobby-table tbody tr:last-child {
    border-bottom: 0;
  }

  .lobby-table tbody tr td {
    padding: 0;
    border-bottom: 0;
    width: auto;
    min-width: 0;
    text-align: left;
  }

  .lobby-table tbody tr td.idx-col {
    grid-area: idx;
    width: auto;
    font-size: 12px;
  }

  .lobby-table tbody tr td.player-col {
    grid-area: player;
  }

  .lobby-table .player-identity,
  .lobby-table .player-identity-stack {
    min-width: 0;
  }

  .lobby-table .player-name-line {
    flex-wrap: wrap;
    row-gap: 4px;
  }

  .lobby-table .player-name-line strong {
    overflow-wrap: anywhere;
  }

  .lobby-table tbody tr td.rank-col {
    grid-area: rank;
    width: auto;
    padding: 0;
  }

  .lobby-table .rank-cell {
    padding: 4px 10px 4px 0;
    min-height: 0;
    overflow: hidden;
  }

  .lobby-table .rank-crest-bg {
    width: 68px;
    height: 68px;
    right: 6px;
  }

  .lobby-table tbody tr td:nth-child(5) {
    grid-area: role;
    text-align: right;
    white-space: nowrap;
    font-size: 11.5px;
  }

  .lobby-table tbody tr td.pool-col {
    grid-area: pool;
  }

  .lobby-table .roles-pool-cell {
    flex-wrap: wrap;
    gap: 6px;
  }

  .lobby-table .role-badge,
  .lobby-table .champ-avatar-wrap {
    width: 24px;
    height: 24px;
  }

  .lobby-table tbody tr td.links-col {
    grid-area: links;
    text-align: right;
  }

  .lobby-table .links-row {
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 5px;
  }

  .lobby-table .ext-link {
    padding: 3px 6px;
    font-size: 9.5px;
  }
}
</style>
