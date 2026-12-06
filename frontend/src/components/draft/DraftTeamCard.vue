<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import type { DraftTeam, PoolPlayer } from '@/types/draft'

const props = defineProps<{
  team: DraftTeam
  isTurn: boolean
  isMyTeam: boolean
  isBudgetMode: boolean
  teamBudget: number
  currentUserId?: number | null
  hoveredPlayer?: PoolPlayer | null
}>()

const { t } = useI18n()

const BANNER_SLUGS = new Set([
  'iron',
  'bronze',
  'silver',
  'gold',
  'platinum',
  'emerald',
  'diamond',
  'master',
  'grandmaster',
  'challenger',
])

const shortTeamName = computed(() => props.team.name.replace(/^Team\s+/i, ''))

const captainBannerSrc = computed(() => {
  const slug = (props.team.captain.tierSlug || 'unranked').toLowerCase()
  return BANNER_SLUGS.has(slug) ? `/ranked/banners/${slug}.png` : '/ranked/banners/default.png'
})

const captainBarPct = computed(() => {
  const max = props.teamBudget || 30
  return Math.min(100, Math.round((props.team.captainCost / max) * 100))
})

const picksBarPct = computed(() => {
  const max = props.teamBudget || 30
  const raw = Math.round((props.team.picksCost / max) * 100)
  return Math.min(100 - captainBarPct.value, raw)
})

const previewCost = computed(() => {
  if (!props.isTurn || !props.isBudgetMode || !props.hoveredPlayer) return 0
  return props.hoveredPlayer.cost
})

const previewBarPct = computed(() => {
  if (previewCost.value <= 0) return 0
  const max = props.teamBudget || 30
  const usedPct = captainBarPct.value + picksBarPct.value
  const raw = Math.round((previewCost.value / max) * 100)
  return Math.min(100 - usedPct, raw)
})

const projectedRemaining = computed(() => {
  if (props.team.remainingBudget === null) return null
  return props.team.remainingBudget - previewCost.value
})

const rosterSlots = computed(() =>
  [0, 1, 2, 3].map((idx) => ({
    slotNum: idx + 2,
    isNextActive: props.isTurn && !props.team.roster[idx] && props.team.roster.length === idx,
    member: props.team.roster[idx] ?? null,
  })),
)

function isMe(userId?: number | null): boolean {
  return Boolean(props.currentUserId && userId && props.currentUserId === userId)
}

function splitName(full: string): { name: string; tag: string } {
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
}
</script>

<template>
  <article
    class="team-card"
    :class="{
      'is-turn': isTurn,
      'is-my-team': isMyTeam,
    }"
  >
    <!-- Discord-style шапка капитана с ранговым баннером и крупным аватаром -->
    <div class="captain-hero" :class="{ 'is-me': isMe(team.captain.userId) }">
      <img :src="captainBannerSrc" alt="" class="hero-banner-bg" aria-hidden="true" />
      <div class="hero-banner-overlay" aria-hidden="true"></div>

      <div class="hero-inner">
        <div class="hero-avatar-col">
          <RankedAvatar
            mode="winged"
            :avatar-url="team.captain.avatarUrl"
            :username="team.captain.username"
            :tier-slug="team.captain.tierSlug"
            :lol-rank="team.captain.lolRank"
            :size="112"
          />
        </div>

        <div class="hero-info-col">
          <div class="hero-top-meta">
            <span class="seed-num">#{{ team.seedOrder }}</span>
            <span class="captain-role-tag">👑 {{ t('draft.team.captain') }}</span>
            <span
              v-if="team.rollValue !== null"
              class="roll-chip"
              :title="t('draft.team.tieBreakRoll')"
            >
              🎲 {{ team.rollValue }}
            </span>
            <span v-if="isTurn" class="turn-badge">{{ t('draft.team.picking') }}</span>
          </div>

          <h3 class="team-title" :title="team.name">{{ shortTeamName }}</h3>

          <div class="captain-sub-row">
            <span class="rank-txt" :class="`t-${team.captain.tierSlug}`">
              {{ team.captain.lolRank }}
            </span>

            <span
              v-if="team.captain.secondaryAccounts?.length"
              class="mini-alts"
              :title="
                team.captain.secondaryAccounts.map((a) => `${a.riotId} (${a.lolRank})`).join(', ')
              "
            >
              {{ t('draft.pool.accShort', { count: team.captain.secondaryAccounts.length }) }}
            </span>

            <span v-if="isMe(team.captain.userId)" class="me-badge">{{ t('draft.team.you') }}</span>

            <span v-if="isBudgetMode" class="pts cap">
              {{ t('draft.team.pts', { count: team.captainCost }) }}
            </span>
          </div>
        </div>
      </div>
    </div>

    <div class="card-body">
      <div v-if="isBudgetMode" class="budget-panel">
        <div class="budget-numbers">
          <div class="formula">
            <span class="c-cap">👑 {{ team.captainCost }}</span>
            <span class="c-sep">+</span>
            <span class="c-picks">{{ team.picksCost }}</span>
            <span v-if="previewCost > 0" class="c-preview">+ {{ previewCost }}</span>
            <span class="c-sep">/ {{ teamBudget }}</span>
          </div>

          <span
            class="rem-label"
            :class="{
              warn: (projectedRemaining ?? 0) <= 3,
              danger:
                (projectedRemaining ?? 0) < 0 ||
                (hoveredPlayer && !hoveredPlayer.canAfford && isTurn),
            }"
          >
            {{ t('draft.team.remaining', { count: projectedRemaining }) }}
          </span>
        </div>

        <div class="seg-bar">
          <div class="seg-cap" :style="{ width: `${captainBarPct}%` }"></div>
          <div class="seg-picks" :style="{ width: `${picksBarPct}%` }"></div>
          <div
            v-if="previewBarPct > 0"
            class="seg-preview"
            :class="{ invalid: hoveredPlayer && !hoveredPlayer.canAfford }"
            :style="{ width: `${previewBarPct}%` }"
          ></div>
        </div>
      </div>

      <!-- 4 слота игроков -->
      <ul class="roster">
        <li
          v-for="slot in rosterSlots"
          :key="slot.slotNum"
          class="slot-row"
          :class="{
            'is-me': isMe(slot.member?.userId),
            'next-active-slot': slot.isNextActive,
          }"
        >
          <template v-if="slot.member">
            <div class="slot-left">
              <RankedAvatar
                mode="winged"
                :avatar-url="slot.member.avatarUrl"
                :username="slot.member.username"
                :tier-slug="slot.member.tierSlug"
                :lol-rank="slot.member.lolRank"
                :size="36"
                class="roster-winged-avatar"
              />
              <span class="nick">
                {{ splitName(slot.member.riotId || slot.member.username).name
                }}<span class="tag">{{
                  splitName(slot.member.riotId || slot.member.username).tag
                }}</span>
              </span>
              <span
                v-if="slot.member.secondaryAccounts?.length"
                class="mini-alts"
                :title="
                  slot.member.secondaryAccounts.map((a) => `${a.riotId} (${a.lolRank})`).join(', ')
                "
              >
                +{{ slot.member.secondaryAccounts.length }}
              </span>
              <span v-if="isMe(slot.member.userId)" class="me-badge">
                {{ t('draft.team.you') }}
              </span>
            </div>

            <div class="slot-right">
              <span class="rank-txt" :class="`t-${slot.member.tierSlug}`">
                {{ slot.member.lolRank.split(' (')[0] }}
              </span>
              <span v-if="isBudgetMode" class="pts pick">{{ slot.member.cost }}</span>
            </div>
          </template>

          <template v-else-if="slot.isNextActive">
            <span class="active-placeholder">⚔️ {{ t('draft.team.captainChoosing') }}</span>
          </template>

          <template v-else>
            <span class="empty-txt">{{
              t('draft.team.slotNumber', { number: slot.slotNum })
            }}</span>
          </template>
        </li>
      </ul>
    </div>
  </article>
</template>

<style scoped>
.team-card {
  background: rgba(14, 12, 22, 0.96);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 14px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  transition:
    border-color 0.2s,
    box-shadow 0.2s;
}

.team-card.is-my-team {
  border-color: rgba(216, 195, 165, 0.48);
}

.team-card.is-turn {
  border-color: #fb7185;
  box-shadow: 0 0 26px rgba(225, 29, 72, 0.28);
}

/* Discord-style Captain Hero Header */
.captain-hero {
  position: relative;
  padding: 12px 14px 10px 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: linear-gradient(180deg, rgba(255, 255, 255, 0.03) 0%, rgba(14, 12, 22, 0.95) 100%);
}

.captain-hero.is-me {
  box-shadow: inset 0 0 0 1px rgba(216, 195, 165, 0.45);
}

.hero-banner-bg {
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
  height: 62px;
  object-fit: cover;
  object-position: center 75%;
  opacity: 0.65;
  pointer-events: none;
}

.hero-banner-overlay {
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
  height: 64px;
  background: linear-gradient(180deg, rgba(7, 6, 11, 0.25) 0%, rgba(14, 12, 22, 0.98) 100%);
  pointer-events: none;
}

.hero-inner {
  position: relative;
  z-index: 1;
  display: flex;
  align-items: center;
  gap: 8px;
}

.hero-avatar-col {
  margin: -22px 0 -18px -10px;
  flex-shrink: 0;
}

.hero-info-col {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.hero-top-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.seed-num {
  font-size: 12px;
  font-weight: 800;
  color: #d8c3a5;
}

.captain-role-tag {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: #fbbf24;
  background: rgba(245, 158, 11, 0.18);
  border: 1px solid rgba(245, 158, 11, 0.38);
  padding: 1px 6px;
  border-radius: 4px;
}

.roll-chip {
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.28);
  color: #e9d5ff;
}

.turn-badge {
  margin-left: auto;
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  padding: 3px 7px;
  border-radius: 4px;
  background: #e11d48;
  color: #fff;
}

.team-title {
  font-size: 19px;
  font-weight: 700;
  margin: 0;
  color: #fff;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.captain-sub-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 7px;
}

.card-body {
  padding: 11px 14px 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.budget-panel {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.budget-numbers {
  display: flex;
  justify-content: space-between;
  font-size: 11.5px;
  font-variant-numeric: tabular-nums;
}

.formula {
  display: flex;
  align-items: center;
  gap: 4px;
  font-weight: 700;
}

.c-cap {
  color: #fbbf24;
}
.c-picks {
  color: #fb7185;
}
.c-preview {
  color: #38bdf8;
}
.c-sep {
  color: #9892a6;
  font-weight: 500;
}

.rem-label {
  font-weight: 700;
  color: #34d399;
}
.rem-label.warn {
  color: #fbbf24;
}
.rem-label.danger {
  color: #f87171;
}

.seg-bar {
  width: 100%;
  height: 5px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  overflow: hidden;
  display: flex;
}

.seg-cap {
  height: 100%;
  background: linear-gradient(90deg, #d97706, #fbbf24);
  border-right: 1px solid #07060b;
}

.seg-picks {
  height: 100%;
  background: linear-gradient(90deg, #e11d48, #fb7185);
}

.seg-preview {
  height: 100%;
  background: #38bdf8;
  opacity: 0.75;
}

.seg-preview.invalid {
  background: #ef4444;
}

.roster {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.roster-winged-avatar {
  margin: -9px -4px -8px -6px;
}

.slot-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 6px 10px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 13px;
  min-height: 50px;
}

.slot-row.is-me {
  outline: 1px solid #d8c3a5;
  background: rgba(216, 195, 165, 0.12);
}

.slot-row.next-active-slot {
  border: 1px dashed rgba(251, 113, 133, 0.75);
  background: rgba(225, 29, 72, 0.1);
}

.active-placeholder {
  font-size: 12px;
  font-weight: 700;
  color: #fda4af;
}

.slot-left {
  display: flex;
  align-items: center;
  gap: 9px;
  min-width: 0;
}

.nick {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.tag {
  color: #9892a6;
  font-weight: 400;
  font-size: 11.5px;
}

.mini-alts {
  font-size: 10px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(147, 51, 234, 0.26);
  color: #e9d5ff;
  cursor: help;
  flex-shrink: 0;
}

.me-badge {
  font-size: 9.5px;
  font-weight: 800;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.22);
  color: #d8c3a5;
  flex-shrink: 0;
}

.slot-right {
  display: flex;
  align-items: center;
  gap: 7px;
  flex-shrink: 0;
}

.rank-txt {
  font-size: 11.5px;
  font-weight: 700;
}

.t-challenger,
.t-grandmaster {
  color: #fbbf24;
}
.t-master {
  color: #c084fc;
}
.t-diamond {
  color: #38bdf8;
}
.t-emerald {
  color: #34d399;
}
.t-platinum {
  color: #2dd4bf;
}
.t-gold {
  color: #facc15;
}
.t-silver,
.t-bronze,
.t-iron,
.t-unranked {
  color: #9ca3af;
}

.pts {
  font-size: 11px;
  font-weight: 800;
  padding: 2px 7px;
  border-radius: 4px;
}

.pts.cap {
  margin-left: auto;
  background: rgba(245, 158, 11, 0.22);
  color: #fbbf24;
}

.pts.pick {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
}

.empty-txt {
  color: rgba(152, 146, 166, 0.45);
  font-size: 12px;
  font-style: italic;
}
</style>
