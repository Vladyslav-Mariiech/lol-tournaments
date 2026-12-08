<script setup lang="ts">
import { computed, ref } from 'vue'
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

type RankSortOrder = 'none' | 'desc' | 'asc'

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

const rankSort = ref<RankSortOrder>('none')

function toggleRankSort() {
  if (rankSort.value === 'none') {
    rankSort.value = 'desc'
  } else if (rankSort.value === 'desc') {
    rankSort.value = 'asc'
  } else {
    rankSort.value = 'none'
  }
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

const filteredParticipants = computed(() => {
  const q = props.searchQuery.trim().toLowerCase()
  return props.participants.filter((p) => {
    if (props.onlyCaptains && !p.isCaptainWilling) return false
    if (!q) return true
    return (
      p.user.username.toLowerCase().includes(q) || (p.lolRank ?? '').toLowerCase().includes(q)
    )
  })
})

const displayedParticipants = computed(() => {
  const list = filteredParticipants.value
  if (rankSort.value === 'none') return list

  const dir = rankSort.value === 'desc' ? -1 : 1
  return [...list].sort((a, b) => {
    const scoreA = getRankScore(a.lolRank)
    const scoreB = getRankScore(b.lolRank)
    if (scoreA === scoreB) return 0
    if (scoreA < 0) return 1
    if (scoreB < 0) return -1
    return (scoreA - scoreB) * dir
  })
})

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
</script>

<template>
  <div class="lobby-wrap">
    <div v-if="props.participants.length === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.empty') }}
    </div>

    <div v-else-if="displayedParticipants.length === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.emptyFiltered') }}
    </div>

    <div v-else class="table-scroll">
      <table class="lobby-table">
        <thead>
          <tr>
            <th class="idx-col">{{ t('tournamentHub.lobby.colIndex') }}</th>
            <th>{{ t('tournamentHub.lobby.colPlayer') }}</th>
            <th
              class="rank-th"
              :aria-sort="
                rankSort === 'none'
                  ? 'none'
                  : rankSort === 'desc'
                    ? 'descending'
                    : 'ascending'
              "
            >
              <button
                type="button"
                class="sort-th-btn"
                :class="{ active: rankSort !== 'none' }"
                :title="t('tournamentHub.lobby.sortByRank')"
                @click="toggleRankSort"
              >
                <span>{{ t('tournamentHub.lobby.colRank') }}</span>
                <span class="sort-indicator" aria-hidden="true">
                  {{ rankSort === 'desc' ? '↓' : rankSort === 'asc' ? '↑' : '⇅' }}
                </span>
              </button>
            </th>
            <th>{{ t('tournamentHub.lobby.colRolesPool') }}</th>
            <th>{{ t('tournamentHub.lobby.colRole') }}</th>
            <th class="stats-col">{{ t('tournamentHub.lobby.colStats') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(p, idx) in displayedParticipants"
            :key="p.id"
            :class="{ 'is-me': props.currentUserId === p.user.id }"
          >
            <td class="idx-col">{{ idx + 1 }}</td>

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

                <div class="player-name-line">
                  <strong>{{ p.user.username }}</strong>
                  <span v-if="props.currentUserId === p.user.id" class="me-badge">
                    {{ t('tournamentHub.lobby.meBadge') }}
                  </span>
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
                  <span class="rank-pill">{{ p.lolRank || 'Unranked' }}</span>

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
                    v-for="(role, rIdx) in p.stats.mainRoles"
                    :key="role"
                    class="role-badge"
                    :class="{ secondary: rIdx > 0 }"
                    :title="t(`tournamentHub.lobby.roles.${role}`)"
                  >
                    <img
                      :src="getRoleIconUrl(role)"
                      :alt="t(`tournamentHub.lobby.roles.${role}`)"
                      class="role-icon-img"
                      loading="lazy"
                    />
                  </span>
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
  background: rgba(7, 6, 11, 0.45);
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
  transition: color 0.15s ease;
}

.sort-th-btn:hover,
.sort-th-btn.active {
  color: #d8c3a5;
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
  background: rgba(216, 195, 165, 0.07);
}

.idx-col {
  color: #8b849b;
  width: 48px;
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
  border: 1px solid rgba(216, 195, 165, 0.28);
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
  color: #d8c3a5;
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
  background: rgba(216, 195, 165, 0.18);
  color: #d8c3a5;
}

/* Ячейка ранга с бесшовным затуханием справа и выровненным контрастом */
.rank-cell {
  --tier-color: #d8c3a5;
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
  color: color-mix(in srgb, var(--tier-color) 62%, #f4f1f8);
  text-shadow: 0 1px 10px rgba(7, 6, 11, 0.92);
  white-space: nowrap;
}

.rank-sub-meta {
  font-size: 11px;
  color: #9892a6;
  text-shadow: 0 1px 8px rgba(7, 6, 11, 0.95);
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
  background: rgba(216, 195, 165, 0.11);
  border: 1px solid rgba(216, 195, 165, 0.28);
}

.role-badge.secondary {
  opacity: 0.56;
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.09);
  filter: grayscale(0.35);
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
  border-color: #d8c3a5;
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
  color: #9892a6;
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
  border-color: rgba(225, 29, 72, 0.45);
  background: rgba(225, 29, 72, 0.14);
}

.ext-link.dpm:hover {
  color: #d8b4fe;
  border-color: rgba(168, 85, 247, 0.45);
  background: rgba(168, 85, 247, 0.14);
}

.empty-lobby {
  padding: 48px 24px;
  text-align: center;
  color: #9892a6;
  font-size: 13.5px;
}
</style>
