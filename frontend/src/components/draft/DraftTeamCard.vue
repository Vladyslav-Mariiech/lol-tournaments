<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import {
  extractPlayerRoles,
  getRoleIconUrl,
  getRolePercentage,
  type CanonicalRole,
} from '@/utils/lolRoles'
import type { DraftTeam, DraftTeamMember, PoolPlayer } from '@/types/draft'

interface UnifiedSlot {
  slotNum: number
  isCaptain: boolean
  isNextActive: boolean
  member: DraftTeamMember | null
}

const props = defineProps<{
  team: DraftTeam
  isTurn: boolean
  isMyTeam: boolean
  isBudgetMode: boolean
  teamBudget: number
  currentUserId?: number | null
  hoveredPlayer?: PoolPlayer | null
  isHighlighted?: boolean
}>()

const emit = defineEmits<{
  (e: 'inspectPlayer', player: DraftTeamMember): void
}>()

const { t } = useI18n()

const cardRef = ref<HTMLElement | null>(null)
const cardWidth = ref(1200)
const cardHeight = ref(410)
const catalog = ref<ChampionCatalogData | null>(null)
const failedArtUrls = ref<Record<string, boolean>>({})
let resizeObserver: ResizeObserver | null = null

onMounted(() => {
  void loadChampionCatalog().then((data) => {
    catalog.value = data
  })

  if (!cardRef.value) return
  resizeObserver = new ResizeObserver((entries) => {
    const entry = entries[0]
    if (!entry) return
    cardWidth.value = entry.contentRect.width
    cardHeight.value = entry.contentRect.height
  })
  resizeObserver.observe(cardRef.value)
})

onUnmounted(() => {
  resizeObserver?.disconnect()
})

const responsiveAvatarSize = computed(() => {
  const byWidth = cardWidth.value * 0.068
  const byHeight = (cardHeight.value - 118) / 2.55
  const raw = Math.floor(Math.min(byWidth, byHeight))
  return Math.max(58, Math.min(104, Number.isFinite(raw) ? raw : 88))
})

const shortTeamName = computed(() => props.team.name.replace(/^Team\s+/i, ''))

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

const fiveSlots = computed<UnifiedSlot[]>(() => {
  const captainSlot: UnifiedSlot = {
    slotNum: 1,
    isCaptain: true,
    isNextActive: false,
    member: props.team.captain,
  }

  const pickSlots: UnifiedSlot[] = [0, 1, 2, 3].map((idx) => {
    const picked = props.team.roster[idx]
    return {
      slotNum: idx + 2,
      isCaptain: false,
      isNextActive: props.isTurn && !picked && props.team.roster.length === idx,
      member: picked ?? null,
    }
  })

  return [captainSlot, ...pickSlots]
})

function isMe(userId?: number | null): boolean {
  return Boolean(props.currentUserId && userId && props.currentUserId === userId)
}

function splitName(full: string): { name: string; tag: string } {
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
}

function getMemberRoles(member: DraftTeamMember): CanonicalRole[] {
  return extractPlayerRoles(member.stats?.mainRoles)
}

function getMemberRoleTooltip(member: DraftTeamMember, role: CanonicalRole, idx: number): string {
  const roleName = t(`draft.pool.roles.`)
  const tag = idx === 0 ? t('draft.pool.rolePrimaryTag') : t('draft.pool.roleSecondaryTag')
  const pct = getRolePercentage(member.stats?.rolePercentages, role)
  return pct !== null ? `${roleName} · ${tag} (${pct}%)` : `${roleName} · ${tag}`
}
const championsByKey = computed<Record<number, string>>(() => {
  const map: Record<number, string> = {}
  if (!catalog.value) return map
  for (const champ of catalog.value.champions) {
    map[champ.key] = champ.loadingUrl
  }
  return map
})

function hashSeed(seed: string): number {
  let h = 2166136261
  for (let i = 0; i < seed.length; i++) {
    h ^= seed.charCodeAt(i)
    h = Math.imul(h, 16777619)
  }
  return h >>> 0
}

function normalizeProfileArtUrl(rawUrl?: string | null): string | null {
  if (!rawUrl || typeof rawUrl !== 'string') return null
  const trimmed = rawUrl.trim()
  if (!trimmed.includes('ddragon.leagueoflegends.com/cdn/img/champion/')) {
    return null
  }
  return trimmed.replace('/champion/splash/', '/champion/loading/')
}

function getMemberChampionArt(member: DraftTeamMember): string | null {
  // 1. Официальный скин из профиля игрока (если выбран арт из LoL, а не кастомная загрузка)
  const profileSkinUrl = normalizeProfileArtUrl(member.profileBackground)
  if (profileSkinUrl && !failedArtUrls.value[profileSkinUrl]) {
    return profileSkinUrl
  }

  // 2. Топ-1 чемпион по очкам мастерства
  const topChampId = member.stats?.topChampions?.[0]?.championId
  if (typeof topChampId === 'number' && topChampId > 0) {
    const masteryUrl = championsByKey.value[topChampId]
    if (masteryUrl && !failedArtUrls.value[masteryUrl]) {
      return masteryUrl
    }
  }

  // 3. Детерминированный случайный чемпион для ботов
  const list = catalog.value?.champions
  if (member.isBot && list && list.length > 0) {
    const idx = hashSeed(`${member.registrationId}-${member.username}`) % list.length
    const botUrl = list[idx]?.loadingUrl
    if (botUrl && !failedArtUrls.value[botUrl]) {
      return botUrl
    }
  }

  return null
}

function handleSlotArtError(url: string | null) {
  if (!url) return
  failedArtUrls.value = { ...failedArtUrls.value, [url]: true }
}
</script>

<template>
  <section
    ref="cardRef"
    :data-team-id="team.id"
    class="team-showcase-card"
    :class="{
      'is-turn': isTurn,
      'is-my-team': isMyTeam,
      'is-highlighted': isHighlighted,
    }"
  >
    <!-- Шапка команды -->
    <div class="team-card-head">
      <div class="head-left">
        <span class="seed-index">#{{ team.seedOrder }}</span>
        <h3 class="team-name" :title="team.name">{{ shortTeamName }}</h3>
        <span v-if="team.rollValue !== null" class="roll-tag" :title="t('draft.team.tieBreakRoll')">
          {{ team.rollValue }}
        </span>
        <span v-if="isTurn" class="turn-pill">{{ t('draft.team.picking') }}</span>
      </div>

      <div v-if="isBudgetMode" class="head-budget">
        <div class="budget-readout">
          <span class="b-cap">{{ team.captainCost }}</span>
          <span class="b-op">+</span>
          <span class="b-picks">{{ team.picksCost }}</span>
          <span v-if="previewCost > 0" class="b-preview">+ {{ previewCost }}</span>
          <span class="b-total">/ {{ teamBudget }} pts</span>
          <span class="b-dot">•</span>
          <span
            class="b-rem"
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

        <div class="hairline-progress">
          <div class="prog-cap" :style="{ width: `${captainBarPct}%` }"></div>
          <div class="prog-picks" :style="{ width: `${picksBarPct}%` }"></div>
          <div
            v-if="previewBarPct > 0"
            class="prog-preview"
            :class="{ invalid: hoveredPlayer && !hoveredPlayer.canAfford }"
            :style="{ width: `${previewBarPct}%` }"
          ></div>
        </div>
      </div>
    </div>

    <!-- 5 крупных портретных слотов -->
    <div class="five-slots-grid">
      <div
        v-for="slot in fiveSlots"
        :key="slot.slotNum"
        class="player-cell"
        :role="slot.member ? 'button' : undefined"
        :tabindex="slot.member ? 0 : undefined"
        :class="[
          slot.member ? `tier-glow-${slot.member.tierSlug}` : '',
          {
            filled: Boolean(slot.member),
            'is-captain': slot.isCaptain,
            'is-me': isMe(slot.member?.userId),
            'next-active': slot.isNextActive,
          },
        ]"
        @click="slot.member && emit('inspectPlayer', slot.member)"
        @keydown.enter.prevent="slot.member && emit('inspectPlayer', slot.member)"
        @keydown.space.prevent="slot.member && emit('inspectPlayer', slot.member)"
      >
        <template v-if="slot.member">
          <div
            v-if="getMemberChampionArt(slot.member)"
            class="slot-art-layer"
            aria-hidden="true"
          >
            <img
              :src="getMemberChampionArt(slot.member)!"
              alt=""
              class="slot-art-img"
              loading="lazy"
              @error="handleSlotArtError(getMemberChampionArt(slot.member))"
            />
            <div class="slot-art-vignette"></div>
          </div>

          <div class="cell-top-badges">
            <span v-if="slot.isCaptain" class="role-tag captain">
              {{ t('draft.team.captain') }}
            </span>
            <span v-else class="slot-idx">#{{ slot.slotNum }}</span>

            <span v-if="isBudgetMode" class="cost-pill" :class="{ captain: slot.isCaptain }">
              {{ t('draft.team.pts', { count: slot.member.cost }) }}
            </span>
          </div>

          <div class="avatar-orbit">
            <div class="rank-aura" aria-hidden="true"></div>
            <RankedAvatar
              mode="winged"
              :avatar-url="slot.member.avatarUrl"
              :username="slot.member.username"
              :tier-slug="slot.member.tierSlug"
              :lol-rank="slot.member.lolRank"
              :size="responsiveAvatarSize"
            />
          </div>

          <div class="player-meta">
            <div class="nick-row" :title="slot.member.riotId || slot.member.username">
              <span class="nick-main">
                {{ splitName(slot.member.riotId || slot.member.username).name }}
              </span>
              <span class="nick-tag">
                {{ splitName(slot.member.riotId || slot.member.username).tag }}
              </span>
            </div>

            <div class="rank-row">
              <span class="rank-name" :class="`t-${slot.member.tierSlug}`">
                {{ slot.member.lolRank.split(' (')[0] }}
              </span>

              <span
                v-if="slot.member.secondaryAccounts?.length"
                class="alt-chip"
                :title="
                  slot.member.secondaryAccounts.map((a) => `${a.riotId} (${a.lolRank})`).join(', ')
                "
              >
                +{{ slot.member.secondaryAccounts.length }}
              </span>

              <span v-if="isMe(slot.member.userId)" class="you-chip">
                {{ t('draft.team.you') }}
              </span>

              <span v-if="getMemberRoles(slot.member).length" class="slot-roles">
                <img
                  v-for="(role, rIdx) in getMemberRoles(slot.member)"
                  :key="role"
                  :src="getRoleIconUrl(role)"
                  :alt="t(`draft.pool.roles.${role}`)"
                  :title="getMemberRoleTooltip(slot.member, role, rIdx)"
                  class="slot-role-ico"
                  :class="{ secondary: rIdx > 0 }"
                />
              </span>
            </div>
          </div>
        </template>

        <template v-else>
          <div class="cell-top-badges">
            <span class="slot-idx">#{{ slot.slotNum }}</span>
          </div>
          <div class="empty-orbit">
            <div class="ghost-ring">
              <span class="ghost-num">{{ slot.slotNum }}</span>
            </div>
          </div>
          <span class="empty-caption">
            {{
              slot.isNextActive
                ? t('draft.team.captainChoosing')
                : t('draft.team.slotNumber', { number: slot.slotNum })
            }}
          </span>
        </template>
      </div>
    </div>
  </section>
</template>

<style scoped>
.team-showcase-card {
  position: relative;
  flex: 0 0 calc(50% - 6px);
  min-height: 290px;
  scroll-snap-align: start;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding: 12px 18px 14px;
  border-radius: 14px;
  background: linear-gradient(180deg, rgba(16, 14, 26, 0.86) 0%, rgba(11, 10, 18, 0.78) 100%);
  border: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.35);
  transition:
    background-color 0.2s ease,
    border-color 0.2s ease;
}

.team-showcase-card.is-my-team {
  border-color: rgba(216, 195, 165, 0.38);
  background:
    radial-gradient(ellipse 60% 80% at 0% 0%, rgba(216, 195, 165, 0.07) 0%, transparent 65%),
    linear-gradient(180deg, rgba(16, 14, 26, 0.88) 0%, rgba(11, 10, 18, 0.8) 100%);
}

.team-showcase-card::after {
  content: "";
  position: absolute;
  inset: 0;
  border-radius: inherit;
  pointer-events: none;
  opacity: 0;
  border: 1.5px solid rgba(251, 191, 36, 0.85);
  background:
    radial-gradient(ellipse 90% 85% at 50% 0%, rgba(251, 191, 36, 0.16) 0%, transparent 72%),
    radial-gradient(ellipse 70% 60% at 50% 100%, rgba(225, 29, 72, 0.1) 0%, transparent 75%);
  box-shadow:
    inset 0 0 24px rgba(251, 191, 36, 0.14),
    0 0 18px rgba(251, 191, 36, 0.16);
  transition: opacity 1.6s cubic-bezier(0.4, 0, 0.2, 1);
  will-change: opacity;
}

.team-showcase-card.is-highlighted::after {
  opacity: 1;
  transition: opacity 0.35s cubic-bezier(0.4, 0, 0.2, 1);
}

@keyframes teamPingOverlay {
  0% {
    opacity: 0;
  }
  18% {
    opacity: 1;
  }
  52% {
    opacity: 0.92;
  }
  100% {
    opacity: 0;
  }
}

.team-showcase-card.is-turn {
  border-color: rgba(251, 113, 133, 0.55);
  background:
    radial-gradient(ellipse 75% 85% at 15% 0%, rgba(225, 29, 72, 0.14) 0%, transparent 68%),
    linear-gradient(180deg, rgba(18, 14, 26, 0.92) 0%, rgba(11, 10, 18, 0.84) 100%);
}

.team-card-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-bottom: 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.head-left {
  display: flex;
  align-items: center;
  gap: 10px;
}

.seed-index {
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.08em;
  color: rgba(216, 195, 165, 0.78);
}

.team-name {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 24px;
  font-weight: 500;
  letter-spacing: 0.03em;
  color: #f4f1f8;
  margin: 0;
  line-height: 1.05;
}

.roll-tag {
  font-size: 10.5px;
  font-weight: 700;
  color: #c4b5fd;
  background: rgba(139, 92, 246, 0.16);
  border: 1px solid rgba(139, 92, 246, 0.28);
  padding: 2px 7px;
  border-radius: 999px;
}

.turn-pill {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.14em;
  padding: 3px 8px;
  border-radius: 5px;
  background: rgba(225, 29, 72, 0.26);
  border: 1px solid rgba(251, 113, 133, 0.55);
  color: #ffe4e6;
}

.head-budget {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  min-width: 220px;
}

.budget-readout {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 11.5px;
  color: #9892a6;
}

.b-cap {
  color: #fbbf24;
  font-weight: 700;
}

.b-picks {
  color: #f4f1f8;
  font-weight: 700;
}

.b-preview {
  color: #fda4af;
  font-weight: 700;
}

.b-dot {
  opacity: 0.4;
}

.b-rem {
  color: #34d399;
  font-weight: 700;
}

.b-rem.warn {
  color: #fbbf24;
}

.b-rem.danger {
  color: #fb7185;
}

.hairline-progress {
  width: 100%;
  height: 3px;
  background: rgba(255, 255, 255, 0.09);
  border-radius: 3px;
  overflow: hidden;
  display: flex;
}

.prog-cap {
  background: #f59e0b;
  transition: width 0.25s ease;
}

.prog-picks {
  background: #e11d48;
  transition: width 0.25s ease;
}

.prog-preview {
  background: rgba(251, 113, 133, 0.55);
  transition: width 0.18s ease;
}

.prog-preview.invalid {
  background: #ef4444;
}

/* 5 крупных портретных колонок */
.five-slots-grid {
  flex: 1;
  min-height: 0;
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
  padding-top: 8px;
}

.player-cell {
  --slot-aura: transparent;
  position: relative;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: space-between;
  padding: 6px 8px 8px;
  border-radius: 11px;
  background: rgba(255, 255, 255, 0.02);
  border: 1px solid rgba(255, 255, 255, 0.05);
  transition:
    background-color 0.2s ease,
    border-color 0.2s ease,
    transform 0.2s ease;
}

.slot-art-layer {
  position: absolute;
  inset: 0;
  z-index: 0;
  pointer-events: none;
  border-radius: inherit;
  overflow: hidden;
}

.slot-art-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center 18%;
  opacity: 0.24;
  filter: saturate(0.88) contrast(1.06);
  transform: scale(1.03);
  transition:
    opacity 0.35s ease,
    transform 0.45s ease;
}

.player-cell.filled:hover .slot-art-img {
  opacity: 0.35;
  transform: scale(1.07);
}

.slot-art-vignette {
  position: absolute;
  inset: 0;
  background:
    radial-gradient(ellipse 82% 58% at 50% 42%, transparent 15%, rgba(11, 10, 18, 0.56) 100%),
    linear-gradient(
      180deg,
      rgba(11, 10, 18, 0.62) 0%,
      rgba(11, 10, 18, 0.2) 38%,
      rgba(11, 10, 18, 0.78) 76%,
      rgba(11, 10, 18, 0.96) 100%
    );
}

.player-cell.filled {
  cursor: pointer;
}

.player-cell.filled:hover {
  background: rgba(255, 255, 255, 0.045);
  border-color: rgba(200, 170, 110, 0.35);
  transform: translateY(-1px);
}

.player-cell.is-me {
  background: rgba(216, 195, 165, 0.07);
  border-color: rgba(216, 195, 165, 0.34);
}

.player-cell.next-active {
  background: rgba(225, 29, 72, 0.08);
  border-color: rgba(251, 113, 133, 0.45);
}

.tier-glow-challenger { --slot-aura: rgba(56, 189, 248, 0.16); }
.tier-glow-grandmaster { --slot-aura: rgba(239, 68, 68, 0.16); }
.tier-glow-master { --slot-aura: rgba(192, 132, 252, 0.18); }
.tier-glow-diamond { --slot-aura: rgba(96, 165, 250, 0.15); }
.tier-glow-emerald { --slot-aura: rgba(52, 211, 153, 0.14); }
.tier-glow-platinum { --slot-aura: rgba(45, 212, 191, 0.11); }
.tier-glow-gold { --slot-aura: rgba(251, 191, 36, 0.11); }

.cell-top-badges {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 20px;
  z-index: 2;
}

.role-tag.captain {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #fde68a;
  background: rgba(245, 158, 11, 0.18);
  border: 1px solid rgba(245, 158, 11, 0.38);
  padding: 2px 7px;
  border-radius: 4px;
}

.slot-idx {
  font-size: 10.5px;
  font-weight: 700;
  color: rgba(152, 146, 166, 0.65);
}

.cost-pill {
  font-size: 10.5px;
  font-weight: 700;
  color: #fda4af;
  background: rgba(225, 29, 72, 0.18);
  padding: 2px 7px;
  border-radius: 4px;
}

.cost-pill.captain {
  color: #fbbf24;
  background: rgba(245, 158, 11, 0.18);
}

.avatar-orbit {
  position: relative;
  z-index: 2;
  flex: 1;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: -10px 0 -8px;
}

.rank-aura {
  position: absolute;
  width: 66%;
  height: 66%;
  border-radius: 50%;
  background: radial-gradient(circle, var(--slot-aura) 0%, transparent 72%);
  pointer-events: none;
}

.player-meta {
  width: 100%;
  text-align: center;
  z-index: 2;
}

.nick-row {
  font-size: 13.5px;
  font-weight: 700;
  color: #f4f1f8;
  text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  padding: 0 4px;
  line-height: 1.25;
}

.nick-tag {
  font-size: 11px;
  font-weight: 500;
  color: #8b849b;
}

.rank-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  margin-top: 3px;
  font-size: 11.5px;
  line-height: 1.2;
}

.rank-name {
  font-weight: 700;
  color: #a8a2b8;
}

.t-challenger { color: #38bdf8; }
.t-grandmaster { color: #f87171; }
.t-master { color: #c084fc; }
.t-diamond { color: #60a5fa; }
.t-emerald { color: #34d399; }
.t-platinum { color: #2dd4bf; }
.t-gold { color: #fbbf24; }

.alt-chip {
  font-size: 9.5px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.08);
  color: #d8c3a5;
  cursor: help;
}

.you-chip {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.06em;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.24);
  color: #f5e6cf;
}

/* Пустые слоты */
.empty-orbit {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
}

.ghost-ring {
  width: 68px;
  height: 68px;
  border-radius: 50%;
  border: 1px dashed rgba(255, 255, 255, 0.16);
  display: flex;
  align-items: center;
  justify-content: center;
  color: rgba(152, 146, 166, 0.5);
  font-size: 16px;
  font-weight: 700;
}

.player-cell.next-active .ghost-ring {
  border-color: rgba(251, 113, 133, 0.65);
  background: rgba(225, 29, 72, 0.1);
  color: #fda4af;
}

.empty-caption {
  font-size: 11px;
  color: rgba(152, 146, 166, 0.6);
  text-align: center;
}

.player-cell.next-active .empty-caption {
  color: #fda4af;
  font-weight: 600;
}

@media (max-width: 1180px) {
  .team-showcase-card {
    flex: 0 0 auto;
    min-height: 260px;
  }
  .five-slots-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 640px) {
  .five-slots-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.slot-roles {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  margin-left: 2px;
}

.slot-role-ico {
  width: 13px;
  height: 13px;
  object-fit: contain;
  opacity: 0.92;
}

.slot-role-ico.secondary {
  opacity: 0.48;
  filter: grayscale(0.35);
}
</style>
