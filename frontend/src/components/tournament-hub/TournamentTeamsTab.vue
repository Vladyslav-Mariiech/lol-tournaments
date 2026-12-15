<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import DraftPlayerScoutModal from '@/components/draft/DraftPlayerScoutModal.vue'
import {
  getRoleIconUrl,
  normalizeRoleKey,
  ROLE_ORDER,
  type CanonicalRole,
} from '@/utils/lolRoles'
import type { DraftPlayerSnapshot } from '@/types/draft'
import type { DraftTeamMember, DraftTeamSummary } from '@/types/tournament'

interface RosterRowMember extends DraftTeamMember {
  isCaptain: boolean
}

type ScoutablePlayer = DraftPlayerSnapshot & {
  cost?: number
  canAfford?: boolean
}

type BadgeDisplayMode = 'cost' | 'draft'

const props = defineProps<{
  teams: DraftTeamSummary[]
  draftMode: 'budget' | 'free'
  teamBudget: number | null
  myTeamId?: number | null
  currentUserId?: number | null
}>()

const { t } = useI18n({ useScope: 'global' })

const badgeMode = ref<BadgeDisplayMode>('cost')
const scoutedPlayer = ref<ScoutablePlayer | null>(null)

const effectiveBadgeMode = computed<BadgeDisplayMode>(() => {
  if (props.draftMode !== 'budget') return 'draft'
  return badgeMode.value
})

const TIER_NAMES_BY_ORDER: Record<number, string> = {
  0: 'Unranked',
  1: 'Iron',
  2: 'Bronze',
  3: 'Silver',
  4: 'Gold',
  5: 'Platinum',
  6: 'Emerald',
  7: 'Diamond',
  8: 'Master',
  9: 'Grandmaster',
  10: 'Challenger',
}

const TIER_ORDER_BY_NAME: Record<string, number> = {
  unranked: 0,
  iron: 1,
  bronze: 2,
  silver: 3,
  gold: 4,
  platinum: 5,
  emerald: 6,
  diamond: 7,
  master: 8,
  grandmaster: 9,
  challenger: 10,
}

function shortRank(rank: string | null | undefined): string {
  return (rank || 'Unranked').split(' (')[0] ?? 'Unranked'
}

function resolveTierSlug(member: DraftTeamMember): string {
  const slug = (member.tierSlug || '').trim().toLowerCase()
  if (slug) return slug
  return (member.lolRank || 'unranked').trim().split(/\s+/)[0]?.toLowerCase() ?? 'unranked'
}

function resolveTierClass(member: DraftTeamMember): string {
  return `tier-${resolveTierSlug(member)}`
}

function resolveRole(member: DraftTeamMember): CanonicalRole | null {
  return normalizeRoleKey(member.assignedRole)
}

function getSortedMembers(team: DraftTeamSummary): RosterRowMember[] {
  const cap: RosterRowMember = { ...team.captain, isCaptain: true }
  const rest: RosterRowMember[] = team.roster.map((m) => ({ ...m, isCaptain: false }))
  return [cap, ...rest].sort((a, b) => {
    const roleA = normalizeRoleKey(a.assignedRole)
    const roleB = normalizeRoleKey(b.assignedRole)
    const orderA = roleA ? ROLE_ORDER[roleA] : 99
    const orderB = roleB ? ROLE_ORDER[roleB] : 99
    return orderA - orderB
  })
}

function getSalaryFillPercent(team: DraftTeamSummary): number {
  if (props.draftMode !== 'budget' || !props.teamBudget || props.teamBudget <= 0) {
    return 0
  }
  const pct = (team.totalSpent / props.teamBudget) * 100
  return Math.max(4, Math.min(100, Math.round(pct)))
}

function getDisplayBaseName(rawName: string): string {
  const idx = rawName.indexOf('#')
  return idx > 0 ? rawName.slice(0, idx) : rawName
}

function getMemberNumericScore(member: DraftTeamMember): number | null {
  const slug = resolveTierSlug(member)
  const baseOrder =
    typeof member.tierOrder === 'number' && member.tierOrder > 0
      ? member.tierOrder
      : (TIER_ORDER_BY_NAME[slug] ?? 0)

  if (baseOrder <= 0) return null
  if (baseOrder >= 8) return baseOrder + 0.5

  const divMatch = (member.lolRank || '').match(/\b(IV|III|II|I)\b/i)
  const div = (divMatch?.[1] || '').toUpperCase()
  let divOffset = 0.375
  if (div === 'IV') divOffset = 0.125
  else if (div === 'III') divOffset = 0.375
  else if (div === 'II') divOffset = 0.625
  else if (div === 'I') divOffset = 0.875

  return baseOrder + divOffset
}

function getTeamAverageRank(team: DraftTeamSummary): { label: string; tierClass: string } {
  const members = [team.captain, ...team.roster]
  const scores = members
    .map(getMemberNumericScore)
    .filter((v): v is number => v !== null)

  if (scores.length === 0) {
    return { label: 'Unranked', tierClass: 'tier-unranked' }
  }

  const avg = scores.reduce((acc, v) => acc + v, 0) / scores.length
  const tierIdx = Math.max(1, Math.min(10, Math.floor(avg)))
  const tierName = TIER_NAMES_BY_ORDER[tierIdx] ?? 'Unranked'
  const tierClass = `tier-${tierName.toLowerCase()}`

  if (tierIdx >= 8) {
    return { label: tierName, tierClass }
  }

  const frac = avg - tierIdx
  let division = 'III'
  if (frac < 0.25) division = 'IV'
  else if (frac < 0.5) division = 'III'
  else if (frac < 0.75) division = 'II'
  else division = 'I'

  return {
    label: `${tierName} ${division}`,
    tierClass,
  }
}

function normalizeOpggRegion(rawRegion: string | undefined): string {
  const r = (rawRegion || 'EUW').trim().toUpperCase()
  if (r.startsWith('EUW')) return 'euw'
  if (r.startsWith('EUN')) return 'eune'
  if (r.startsWith('RU')) return 'ru'
  if (r.startsWith('NA')) return 'na'
  if (r.startsWith('KR')) return 'kr'
  if (r.startsWith('TR')) return 'tr'
  if (r.startsWith('BR')) return 'br'
  if (r.startsWith('LA1') || r === 'LAN') return 'lan'
  if (r.startsWith('LA2') || r === 'LAS') return 'las'
  if (r.startsWith('OC')) return 'oce'
  if (r.startsWith('JP')) return 'jp'
  return r.toLowerCase()
}

function getTeamMultiOpggUrl(team: DraftTeamSummary): string {
  const members = getSortedMembers(team)
  const regionCounts: Record<string, number> = {}
  const summoners: string[] = []

  for (const m of members) {
    const rawId = (m.riotId || m.username || '').trim()
    if (!rawId) continue

    const hashIdx = rawId.indexOf('#')
    const tagPart = hashIdx > 0 ? rawId.slice(hashIdx + 1) : undefined
    const regSlug = normalizeOpggRegion(m.region || tagPart)
    regionCounts[regSlug] = (regionCounts[regSlug] ?? 0) + 1

    const formattedSummoner = rawId.includes('#')
      ? rawId
      : `${rawId}#${(m.region || 'EUW').toUpperCase()}`
    summoners.push(formattedSummoner)
  }

  let primaryRegion = 'euw'
  let maxCount = 0
  for (const [reg, count] of Object.entries(regionCounts)) {
    if (count > maxCount) {
      maxCount = count
      primaryRegion = reg
    }
  }

  return `https://op.gg/lol/multisearch/${primaryRegion}?summoners=${encodeURIComponent(summoners.join(','))}`
}

function openPlayerScout(member: RosterRowMember) {
  const slug = resolveTierSlug(member)
  const tierOrder =
    typeof member.tierOrder === 'number'
      ? member.tierOrder
      : (TIER_ORDER_BY_NAME[slug] ?? 0)

  scoutedPlayer.value = {
    userId: member.userId ?? null,
    username: member.username,
    riotId: member.riotId || member.username,
    region: member.region,
    avatar: member.avatar ?? null,
    avatarUrl: member.avatarUrl ?? null,
    profileBackground: member.profileBackground ?? null,
    draftCardSkin: member.draftCardSkin ?? null,
    isBot: member.isBot ?? false,
    lolRank: member.lolRank || 'Unranked',
    tier: member.tier || (TIER_NAMES_BY_ORDER[tierOrder] ?? 'Unranked'),
    tierSlug: slug,
    tierOrder,
    secondaryAccounts: member.secondaryAccounts ?? [],
    stats: member.stats ?? null,
    links: member.links,
    cost: member.cost,
    canAfford: true,
  }
}
</script>

<template>
  <div class="teams-tab-wrap">
    <div v-if="props.teams.length > 0" class="teams-toolbar">
      <span class="toolbar-hint">{{ t('tournamentHub.teams.scoutPlayerHint') }}</span>

      <div
        v-if="props.draftMode === 'budget'"
        class="badge-mode-switch"
        role="group"
      >
        <button
          type="button"
          class="mode-switch-btn"
          :class="{ active: effectiveBadgeMode === 'cost' }"
          @click="badgeMode = 'cost'"
        >
          {{ t('tournamentHub.teams.viewModeCost') }}
        </button>
        <button
          type="button"
          class="mode-switch-btn"
          :class="{ active: effectiveBadgeMode === 'draft' }"
          @click="badgeMode = 'draft'"
        >
          {{ t('tournamentHub.teams.viewModeDraft') }}
        </button>
      </div>
    </div>

    <div class="teams-grid">
      <article
        v-for="team in props.teams"
        :key="team.id"
        class="team-box"
        :class="{
          'my-team-box': props.myTeamId === team.id,
          'seed-first': team.seedOrder === 1,
        }"
      >
        <div class="team-box-head">
          <div class="team-head-left">
            <span class="seed-tag">{{ t('tournamentHub.teams.seed', { seed: team.seedOrder }) }}</span>
            <h3 :title="team.name">{{ team.name }}</h3>
          </div>

          <div class="team-badges">
            <span v-if="props.draftMode === 'budget' && props.teamBudget" class="budget-tag">
              {{
                t('tournamentHub.teams.budgetSpent', {
                  spent: team.totalSpent,
                  budget: props.teamBudget,
                })
              }}
            </span>
            <span v-if="team.rollValue !== null" class="roll-tag">
              <svg class="roll-die-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                <path
                  d="M8 1.6L13.7 4.9V11.1L8 14.4L2.3 11.1V4.9L8 1.6Z"
                  stroke="currentColor"
                  stroke-width="1.35"
                  stroke-linejoin="round"
                />
                <path
                  d="M8 1.6V8M8 8L13.7 4.9M8 8L2.3 4.9"
                  stroke="currentColor"
                  stroke-width="1.15"
                  stroke-linejoin="round"
                />
              </svg>
              {{ team.rollValue }}
            </span>
          </div>
        </div>

        <div
          v-if="props.draftMode === 'budget' && props.teamBudget"
          class="budget-bar-track"
          aria-hidden="true"
        >
          <div
            class="budget-bar-fill"
            :style="{ width: `${getSalaryFillPercent(team)}%` }"
          />
        </div>

        <div class="team-meta-strip">
          <span class="avg-rank-badge" :class="getTeamAverageRank(team).tierClass">
            {{ t('tournamentHub.teams.avgRank', { rank: getTeamAverageRank(team).label }) }}
          </span>

          <a
            :href="getTeamMultiOpggUrl(team)"
            target="_blank"
            rel="noopener noreferrer"
            class="multi-opgg-link"
            :title="t('tournamentHub.teams.multiOpggTitle')"
          >
            <span>{{ t('tournamentHub.teams.multiOpgg') }}</span>
            <svg class="ext-arrow-svg" viewBox="0 0 12 12" fill="none" aria-hidden="true">
              <path
                d="M3.5 8.5L8.5 3.5M8.5 3.5H4.5M8.5 3.5V7.5"
                stroke="currentColor"
                stroke-width="1.3"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </a>
        </div>

        <ul class="team-roster">
          <li
            v-for="(m, i) in getSortedMembers(team)"
            :key="m.registrationId ?? m.userId ?? i"
            class="member-row"
            :class="[
              resolveTierClass(m),
              {
                captain: m.isCaptain,
                'is-me': props.currentUserId != null && props.currentUserId === m.userId,
              },
            ]"
            role="button"
            tabindex="0"
            :title="`${m.riotId || m.username} — ${t('tournamentHub.teams.scoutPlayerHint')}`"
            @click="openPlayerScout(m)"
            @keydown.enter.prevent="openPlayerScout(m)"
            @keydown.space.prevent="openPlayerScout(m)"
          >
            <span class="member-left">
              <img
                v-if="resolveRole(m)"
                :src="getRoleIconUrl(resolveRole(m)!)"
                alt=""
                class="member-role-ico"
              />
              <svg
                v-if="m.isCaptain"
                class="captain-crown-svg"
                viewBox="0 0 16 13"
                fill="currentColor"
                :aria-label="t('tournamentHub.teams.captainTag')"
              >
                <path d="M1.3 11.2L0.5 2.8L4.8 6L8 1.4L11.2 6L15.5 2.8L14.7 11.2H1.3Z" />
              </svg>
              <span class="member-name">{{ getDisplayBaseName(m.username) }}</span>
            </span>

            <span class="member-right">
              <span class="member-rank">{{ shortRank(m.lolRank) }}</span>

              <span
                v-if="effectiveBadgeMode === 'cost'"
                class="member-pill"
              >
                {{ t('tournamentHub.teams.memberCost', { cost: m.cost }) }}
              </span>
              <span
                v-else
                class="member-pill"
                :class="{ 'is-cap-pill': m.isCaptain }"
              >
                {{
                  m.isCaptain
                    ? t('tournamentHub.teams.captainPickBadge')
                    : t('tournamentHub.teams.roundPickBadge', { round: m.roundNumber ?? '?' })
                }}
              </span>
            </span>
          </li>
        </ul>
      </article>
    </div>

    <DraftPlayerScoutModal
      :player="scoutedPlayer"
      :can-user-pick="false"
      :is-budget-mode="props.draftMode === 'budget'"
      :is-busy="false"
      :readonly="true"
      @close="scoutedPlayer = null"
    />
  </div>
</template>

<style scoped>
.teams-tab-wrap {
  display: flex;
  flex-direction: column;
}

.teams-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 22px 0;
}

.toolbar-hint {
  font-size: 11.5px;
  color: var(--text-muted, #9d96ae);
}

.badge-mode-switch {
  display: inline-flex;
  align-items: center;
  padding: 2px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.mode-switch-btn {
  border: 0;
  background: transparent;
  color: #8f899e;
  font-size: 11px;
  font-weight: 600;
  padding: 4px 10px;
  border-radius: 5px;
  cursor: pointer;
  transition: color 0.14s ease, background 0.14s ease;
}

.mode-switch-btn:hover {
  color: #e4dfee;
}

.mode-switch-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: #f3e8d2;
}

.teams-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  padding: 14px 22px 22px;
}

@media (max-width: 1320px) {
  .teams-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 680px) {
  .teams-toolbar {
    flex-direction: column;
    align-items: flex-start;
    padding: 14px 14px 0;
  }

  .teams-grid {
    grid-template-columns: minmax(0, 1fr);
    padding: 12px 14px 16px;
  }
}

.team-box {
  background: linear-gradient(180deg, var(--bg-surface-2, #171525) 0%, #141220 100%);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  border-radius: 12px;
  padding: 16px;
  transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.team-box:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.32);
}

.team-box.my-team-box {
  border-color: rgba(251, 191, 36, 0.62);
  box-shadow: 0 0 24px rgba(245, 158, 11, 0.13);
}

.team-box-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  min-height: 44px;
  margin-bottom: 10px;
}

.team-head-left {
  min-width: 0;
  flex: 1;
}

.seed-tag {
  display: block;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: var(--accent-secondary);
}

.team-box.seed-first .seed-tag {
  color: #fbbf24;
}

.team-box-head h3 {
  margin: 3px 0 0;
  font-size: 16px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.team-badges {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  flex-shrink: 0;
}

.budget-tag {
  font-size: 11px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.12);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.2);
  padding: 2px 7px;
  border-radius: 4px;
}

.roll-tag {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--text-secondary, #c5bfd4);
}

.roll-die-svg {
  width: 12px;
  height: 12px;
  flex-shrink: 0;
}

.budget-bar-track {
  width: 100%;
  height: 3px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  overflow: hidden;
  margin-bottom: 9px;
}

.budget-bar-fill {
  height: 100%;
  border-radius: 999px;
  background: linear-gradient(90deg, rgba(var(--accent-secondary-rgb), 0.5), var(--accent-secondary));
  transition: width 0.25s ease;
}

.team-box.my-team-box .budget-bar-fill {
  background: linear-gradient(90deg, rgba(245, 158, 11, 0.55), #fbbf24);
}

.team-meta-strip {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 10px;
}

.avg-rank-badge {
  --rank-color: var(--text-muted);

  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.03em;
  color: var(--rank-color);
  opacity: 0.9;
}

.multi-opgg-link {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  font-size: 10.5px;
  font-weight: 600;
  color: var(--text-muted);
  text-decoration: none;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.07);
  transition: color 0.14s ease, border-color 0.14s ease, background 0.14s ease;
}

.multi-opgg-link:hover {
  color: #f3e8d2;
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
  background: rgba(var(--accent-secondary-rgb), 0.08);
}

.ext-arrow-svg {
  width: 11px;
  height: 11px;
}

.team-roster {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.member-row {
  --rank-color: var(--text-muted);

  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.045);
  border: 1px solid transparent;
  font-size: 12.5px;
  cursor: pointer;
  user-select: none;
  transition: background 0.14s ease, border-color 0.14s ease, transform 0.12s ease;
}

.member-row:hover {
  background: rgba(255, 255, 255, 0.085);
  border-color: rgba(var(--accent-secondary-rgb), 0.28);
}

.member-row:focus-visible {
  outline: none;
  border-color: var(--accent-secondary);
}

.member-row.captain {
  background: rgba(245, 158, 11, 0.095);
  border-left: 3px solid #f59e0b;
  padding-left: 8px;
}

.member-row.captain:hover {
  background: rgba(245, 158, 11, 0.145);
  border-color: rgba(245, 158, 11, 0.55);
}

.member-row.is-me {
  border-color: rgba(var(--accent-secondary-rgb), 0.6);
}

.member-left {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  flex: 1;
}

.member-role-ico {
  width: 14px;
  height: 14px;
  object-fit: contain;
  flex-shrink: 0;
  opacity: 0.9;
}

.captain-crown-svg {
  width: 12px;
  height: 10px;
  color: #fbbf24;
  flex-shrink: 0;
}

.member-name {
  min-width: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-weight: 500;
  color: #f3f0f9;
}

.member-row.captain .member-name {
  color: #fde68a;
  font-weight: 600;
}

.member-right {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  flex-shrink: 0;
}

.member-rank {
  color: var(--rank-color);
  font-size: 11.5px;
  font-weight: 600;
  white-space: nowrap;
}

.member-pill {
  font-size: 10.5px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  color: #9d96ad;
  background: rgba(255, 255, 255, 0.045);
  border: 1px solid rgba(255, 255, 255, 0.07);
  padding: 1px 6px;
  border-radius: 4px;
  white-space: nowrap;
}

.member-pill.is-cap-pill {
  color: #fcd34d;
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.28);
}

/* League Tier Colors */
.tier-challenger {
  --rank-color: #38bdf8;
}

.tier-grandmaster {
  --rank-color: #f87171;
}

.tier-master {
  --rank-color: #c084fc;
}

.tier-diamond {
  --rank-color: #60a5fa;
}

.tier-emerald {
  --rank-color: #34d399;
}

.tier-platinum {
  --rank-color: #2dd4bf;
}

.tier-gold {
  --rank-color: #fbbf24;
}

.tier-silver {
  --rank-color: #cbd5e1;
}

.tier-bronze {
  --rank-color: #f59e0b;
}

.tier-iron {
  --rank-color: #a8a29e;
}
</style>
