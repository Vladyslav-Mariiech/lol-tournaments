<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import {
  CANONICAL_ROLES,
  extractPlayerRoles,
  getRoleIconUrl,
  normalizeRoleKey,
  type CanonicalRole,
} from '@/utils/lolRoles'
import type { DraftTeam, DraftTeamMember, PoolPlayer } from '@/types/draft'

interface RoleSlot {
  role: CanonicalRole
  isCaptain: boolean
  isPreviewTarget: boolean
  member: DraftTeamMember | null
}

interface DragSourceState {
  registrationId: number
  fromRole: CanonicalRole
  displayName: string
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
  canEditRoles?: boolean
  isBusy?: boolean
}>()

const emit = defineEmits<{
  (e: 'inspectPlayer', player: DraftTeamMember): void
  (e: 'assignRole', payload: { teamId: number; registrationId: number; role: CanonicalRole }): void
}>()

const { t } = useI18n()

const cardRef = ref<HTMLElement | null>(null)
const cardWidth = ref(1200)
const cardHeight = ref(410)
const catalog = ref<ChampionCatalogData | null>(null)
const failedArtUrls = ref<Record<string, boolean>>({})

const draggedSource = ref<DragSourceState | null>(null)
const dragOverRole = ref<CanonicalRole | null>(null)
const openRoleMenuFor = ref<CanonicalRole | null>(null)
let suppressNextClick = false
let resizeObserver: ResizeObserver | null = null

const canManageRoles = computed(() => Boolean(props.canEditRoles && !props.isBusy))

function onDocumentPointerDown(e: MouseEvent) {
  if (!openRoleMenuFor.value) return
  const target = e.target as HTMLElement | null
  if (!target?.closest('.slot-role-control')) {
    openRoleMenuFor.value = null
  }
}

function onWindowKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && openRoleMenuFor.value) {
    openRoleMenuFor.value = null
  }
}

onMounted(() => {
  void loadChampionCatalog().then((data) => {
    catalog.value = data
  })

  document.addEventListener('click', onDocumentPointerDown)
  window.addEventListener('keydown', onWindowKeydown)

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
  document.removeEventListener('click', onDocumentPointerDown)
  window.removeEventListener('keydown', onWindowKeydown)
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

const roleSlots = computed<RoleSlot[]>(() => {
  const assignedMap: Partial<Record<CanonicalRole, { member: DraftTeamMember; isCaptain: boolean }>> = {}

  const resolveOpenSlot = (member: DraftTeamMember, explicit?: string | null): CanonicalRole => {
    const normalizedExplicit = normalizeRoleKey(explicit)
    if (normalizedExplicit && !assignedMap[normalizedExplicit]) {
      return normalizedExplicit
    }
    for (const pref of extractPlayerRoles(member.stats?.mainRoles)) {
      if (!assignedMap[pref]) {
        return pref
      }
    }
    for (const role of CANONICAL_ROLES) {
      if (!assignedMap[role]) {
        return role
      }
    }
    return 'top'
  }

  const capRole = resolveOpenSlot(props.team.captain, props.team.captain.assignedRole)
  assignedMap[capRole] = {
    member: props.team.captain,
    isCaptain: true,
  }

  for (const picked of props.team.roster) {
    const slotRole = resolveOpenSlot(picked, picked.assignedRole)
    assignedMap[slotRole] = {
      member: picked,
      isCaptain: false,
    }
  }

  let previewTargetRole: CanonicalRole | null = null
  if (props.isTurn && props.hoveredPlayer) {
    const openRoles = CANONICAL_ROLES.filter((role) => !assignedMap[role])
    if (openRoles.length > 0) {
      const preferred = extractPlayerRoles(props.hoveredPlayer.stats?.mainRoles)
      previewTargetRole = preferred.find((r) => openRoles.includes(r)) ?? openRoles[0] ?? null
    }
  }

  return CANONICAL_ROLES.map((role) => {
    const entry = assignedMap[role] ?? null
    return {
      role,
      isCaptain: entry?.isCaptain ?? false,
      isPreviewTarget: !entry && previewTargetRole === role,
      member: entry?.member ?? null,
    }
  })
})

function isMe(userId?: number | null): boolean {
  return Boolean(props.currentUserId && userId && props.currentUserId === userId)
}

function splitName(full: string): { name: string; tag: string } {
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
}


function handleCellClick(slot: RoleSlot) {
  if (suppressNextClick) return
  if (openRoleMenuFor.value) {
    openRoleMenuFor.value = null
    return
  }
  if (slot.member) {
    emit('inspectPlayer', slot.member)
  }
}

function toggleRoleMenu(role: CanonicalRole) {
  if (!canManageRoles.value) return
  openRoleMenuFor.value = openRoleMenuFor.value === role ? null : role
}

function selectRoleFromMenu(slot: RoleSlot, targetRole: CanonicalRole) {
  openRoleMenuFor.value = null
  if (!canManageRoles.value || !slot.member || slot.role === targetRole) return
  emit('assignRole', {
    teamId: props.team.id,
    registrationId: slot.member.registrationId,
    role: targetRole,
  })
}

function onSlotDragStart(e: DragEvent, slot: RoleSlot) {
  if (!canManageRoles.value || !slot.member) {
    e.preventDefault()
    return
  }
  suppressNextClick = true
  openRoleMenuFor.value = null
  draggedSource.value = {
    registrationId: slot.member.registrationId,
    fromRole: slot.role,
    displayName: splitName(slot.member.riotId || slot.member.username).name,
  }
  dragOverRole.value = null

  if (e.dataTransfer) {
    e.dataTransfer.effectAllowed = 'move'
    e.dataTransfer.setData(
      'text/plain',
      JSON.stringify({
        teamId: props.team.id,
        registrationId: slot.member.registrationId,
        fromRole: slot.role,
      }),
    )
  }
}

function onSlotDragOver(e: DragEvent, targetRole: CanonicalRole) {
  if (!draggedSource.value || draggedSource.value.fromRole === targetRole) return
  e.preventDefault()
  if (e.dataTransfer) {
    e.dataTransfer.dropEffect = 'move'
  }
  if (dragOverRole.value !== targetRole) {
    dragOverRole.value = targetRole
  }
}

function onSlotDragLeave(e: DragEvent, targetRole: CanonicalRole) {
  const current = e.currentTarget as HTMLElement | null
  const related = e.relatedTarget as Node | null
  if (current && related && current.contains(related)) {
    return
  }
  if (dragOverRole.value === targetRole) {
    dragOverRole.value = null
  }
}

function onSlotDrop(e: DragEvent, targetRole: CanonicalRole) {
  e.preventDefault()
  const source = draggedSource.value
  draggedSource.value = null
  dragOverRole.value = null
  window.setTimeout(() => {
    suppressNextClick = false
  }, 60)

  if (!source || !canManageRoles.value || source.fromRole === targetRole) return
  emit('assignRole', {
    teamId: props.team.id,
    registrationId: source.registrationId,
    role: targetRole,
  })
}

function onSlotDragEnd() {
  draggedSource.value = null
  dragOverRole.value = null
  window.setTimeout(() => {
    suppressNextClick = false
  }, 60)
}

const championItemByKey = computed<Record<number, ChampionCatalogData['champions'][number]>>(() => {
  const map: Record<number, ChampionCatalogData['champions'][number]> = {}
  if (!catalog.value) return map
  for (const champ of catalog.value.champions) {
    map[champ.key] = champ
  }
  return map
})

function getMemberTopChampions(member: DraftTeamMember): { id: number; name: string; iconUrl: string }[] {
  const raw = member.stats?.topChampions
  if (!Array.isArray(raw) || raw.length === 0) return []
  const result: { id: number; name: string; iconUrl: string }[] = []
  for (const entry of raw.slice(0, 3)) {
    const meta = championItemByKey.value[entry.championId]
    if (meta) {
      result.push({
        id: meta.key,
        name: meta.name,
        iconUrl: meta.iconUrl,
      })
    }
  }
  return result
}

function hashSeed(seed: string): number {
  let h = 2166136261
  for (let i = 0; i < seed.length; i++) {
    h ^= seed.charCodeAt(i)
    h = Math.imul(h, 16777619)
  }
  return h >>> 0
}

function resolveDraftSkinUrl(skinSlug?: string | null): string | null {
  if (!skinSlug || typeof skinSlug !== 'string') return null
  const trimmed = skinSlug.trim()
  if (!/^[A-Za-z0-9]{2,32}_\d{1,3}$/.test(trimmed)) {
    return null
  }
  return `https://ddragon.leagueoflegends.com/cdn/img/champion/loading/${trimmed}.jpg`
}

function getMemberChampionArt(member: DraftTeamMember): string | null {
  const customSkinUrl = resolveDraftSkinUrl(member.draftCardSkin)
  if (customSkinUrl && !failedArtUrls.value[customSkinUrl]) {
    return customSkinUrl
  }

  const topChampId = member.stats?.topChampions?.[0]?.championId
  if (typeof topChampId === 'number' && topChampId > 0) {
    const masteryUrl = championItemByKey.value[topChampId]?.loadingUrl
    if (masteryUrl && !failedArtUrls.value[masteryUrl]) {
      return masteryUrl
    }
  }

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
      'has-active-drag': Boolean(draggedSource),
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
        <div
          class="budget-readout"
          :title="`${t('draft.team.captain')}: ${team.captainCost} + Picks: ${team.picksCost}`"
        >
          <span class="b-spent">{{ team.totalSpent }}</span>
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

    <!-- 5 фиксированных слотов ролей: Топ → Лес → Мид → Стрелок → Саппорт -->
    <div class="five-slots-grid">
      <div
        v-for="slot in roleSlots"
        :key="slot.role"
        class="player-cell"
        :role="slot.member ? 'button' : undefined"
        :tabindex="slot.member ? 0 : undefined"
        :draggable="Boolean(canManageRoles && slot.member)"
        :class="[
          slot.member ? `tier-glow-${slot.member.tierSlug}` : '',
          {
            filled: Boolean(slot.member),
            'can-drag': Boolean(canManageRoles && slot.member),
            'is-captain': slot.isCaptain,
            'is-me': isMe(slot.member?.userId),
            'is-preview-target': slot.isPreviewTarget,
            'is-dragging-source': draggedSource?.fromRole === slot.role,
            'is-drop-candidate': Boolean(draggedSource && draggedSource.fromRole !== slot.role),
            'is-drop-hover': Boolean(
              draggedSource && draggedSource.fromRole !== slot.role && dragOverRole === slot.role,
            ),
          },
        ]"
        @click="handleCellClick(slot)"
        @keydown.enter.prevent="handleCellClick(slot)"
        @keydown.space.prevent="handleCellClick(slot)"
        @dragstart="onSlotDragStart($event, slot)"
        @dragover="onSlotDragOver($event, slot.role)"
        @dragleave="onSlotDragLeave($event, slot.role)"
        @drop="onSlotDrop($event, slot.role)"
        @dragend="onSlotDragEnd"
      >
        <!-- Оверлей подтверждения перетаскивания -->
        <div
          v-if="draggedSource && draggedSource.fromRole !== slot.role && dragOverRole === slot.role"
          class="drop-target-banner"
        >
          <span class="dtb-icon">{{ slot.member ? '⇄' : '↳' }}</span>
          <span class="dtb-text">
            {{
              slot.member
                ? t('draft.team.swapWithPlayer', {
                    name: splitName(slot.member.riotId || slot.member.username).name,
                  })
                : t('draft.team.moveToLane', {
                    role: t(`draft.pool.roles.${slot.role}`),
                  })
            }}
          </span>
        </div>

        <!-- Верхняя шапка слота: роль (+ кнопка/перетаскивание) и стоимость -->
        <div class="cell-top-badges">
          <div class="slot-role-control">
            <button
              v-if="canManageRoles && slot.member"
              type="button"
              class="slot-lane-pill interactive"
              :title="t('draft.team.changeRoleHint')"
              @click.stop="toggleRoleMenu(slot.role)"
            >
              <img :src="getRoleIconUrl(slot.role)" :alt="slot.role" class="lane-pill-ico" />
              <span class="lane-pill-label">{{ t(`draft.pool.roles.${slot.role}`) }}</span>
              <span class="lane-grip" aria-hidden="true">⋮⋮</span>
            </button>

            <div v-else class="slot-lane-pill" :class="{ empty: !slot.member }">
              <img :src="getRoleIconUrl(slot.role)" :alt="slot.role" class="lane-pill-ico" />
              <span class="lane-pill-label">{{ t(`draft.pool.roles.${slot.role}`) }}</span>
            </div>

            <!-- Быстрое меню смены роли по клику (для тачпада/мобилки) -->
            <div v-if="openRoleMenuFor === slot.role && slot.member" class="role-quick-menu" @click.stop>
              <button
                v-for="rOption in CANONICAL_ROLES"
                :key="rOption"
                type="button"
                class="rqm-item"
                :class="{ current: rOption === slot.role }"
                @click="selectRoleFromMenu(slot, rOption)"
              >
                <img :src="getRoleIconUrl(rOption)" :alt="rOption" class="rqm-ico" />
                <span class="rqm-name">{{ t(`draft.pool.roles.${rOption}`) }}</span>
                <span v-if="rOption === slot.role" class="rqm-check">✓</span>
              </button>
            </div>
          </div>

          <span
            v-if="slot.member && isBudgetMode"
            class="cost-pill"
            :class="{ captain: slot.isCaptain }"
          >
            {{ t('draft.team.pts', { count: slot.member.cost }) }}
          </span>
          <span
            v-else-if="slot.isPreviewTarget && isBudgetMode && hoveredPlayer"
            class="cost-pill preview"
          >
            +{{ hoveredPlayer.cost }}
          </span>
        </div>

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

          <div v-if="slot.isCaptain" class="captain-ribbon-row">
            <span class="role-tag captain">{{ t('draft.team.captain') }}</span>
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
            </div>

            <div
              v-if="getMemberTopChampions(slot.member).length > 0"
              class="slot-champs-row"
            >
              <img
                v-for="champ in getMemberTopChampions(slot.member)"
                :key="champ.id"
                :src="champ.iconUrl"
                :alt="champ.name"
                :title="champ.name"
                class="slot-champ-ico"
                loading="lazy"
              />
            </div>
          </div>
        </template>

        <template v-else>
          <div class="empty-orbit">
            <div class="ghost-ring" :class="{ preview: slot.isPreviewTarget }">
              <img
                :src="getRoleIconUrl(slot.role)"
                :alt="slot.role"
                class="ghost-role-ico"
              />
            </div>
          </div>

          <span v-if="slot.isPreviewTarget && hoveredPlayer" class="empty-caption preview">
            + {{ splitName(hoveredPlayer.riotId || hoveredPlayer.username).name }}
          </span>
          <span v-else class="empty-caption">
            {{ t('draft.team.openSlot') }}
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
  background: linear-gradient(180deg, var(--bg-surface-1, #12101d) 0%, #0f0d19 100%);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.35);
  transition:
    background-color 0.2s ease,
    border-color 0.2s ease;
}

.team-showcase-card.is-my-team {
  border-color: rgba(var(--accent-secondary-rgb), 0.38);
  background:
    radial-gradient(ellipse 60% 80% at 0% 0%, rgba(var(--accent-secondary-rgb), 0.07) 0%, transparent 65%),
    linear-gradient(180deg, var(--bg-surface-2, #171525) 0%, #110f1c 100%);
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
    radial-gradient(ellipse 70% 60% at 50% 100%, rgba(var(--accent-primary-rgb), 0.1) 0%, transparent 75%);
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

.team-showcase-card.is-turn {
  border-color: rgba(251, 113, 133, 0.55);
  background:
    radial-gradient(ellipse 75% 85% at 15% 0%, rgba(var(--accent-primary-rgb), 0.14) 0%, transparent 68%),
    linear-gradient(180deg, #1b1426 0%, #110f1c 100%);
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
  color: rgba(var(--accent-secondary-rgb), 0.78);
}

.team-name {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 24px;
  font-weight: 500;
  letter-spacing: 0.03em;
  color: var(--text-primary);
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
  background: rgba(var(--accent-primary-rgb), 0.26);
  border: 1px solid rgba(251, 113, 133, 0.55);
  color: #ffe4e6;
}

.head-budget {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
  min-width: 190px;
}

.budget-readout {
  display: flex;
  align-items: center;
  gap: 5px;
  font-size: 11.5px;
  font-variant-numeric: tabular-nums;
  color: var(--text-muted);
}

.b-spent {
  color: var(--text-primary);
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
  background: var(--accent-primary);
  transition: width 0.25s ease;
}

.prog-preview {
  background: rgba(251, 113, 133, 0.55);
  transition: width 0.18s ease;
}

.prog-preview.invalid {
  background: #ef4444;
}

/* 5 фиксированных колонок ролей */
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
  overflow: visible;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: space-between;
  padding: 6px 8px 8px;
  border-radius: 11px;
  background: rgba(255, 255, 255, 0.02);
  border: 1px solid rgba(255, 255, 255, 0.055);
  transition:
    background-color 0.2s ease,
    border-color 0.2s ease,
    transform 0.2s ease,
    opacity 0.2s ease,
    box-shadow 0.2s ease;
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

.player-cell.filled.can-drag {
  cursor: grab;
}

.player-cell.filled.can-drag:active {
  cursor: grabbing;
}

.player-cell.filled:hover {
  background: rgba(255, 255, 255, 0.045);
  border-color: rgba(200, 170, 110, 0.35);
  transform: translateY(-1px);
}

.player-cell.is-me {
  background: rgba(var(--accent-secondary-rgb), 0.07);
  border-color: rgba(var(--accent-secondary-rgb), 0.34);
}

/* Предпросмотр слота при наведении на игрока в пуле */
.player-cell.is-preview-target {
  background: rgba(var(--accent-primary-rgb), 0.09);
  border-color: rgba(251, 113, 133, 0.52);
  box-shadow: inset 0 0 18px rgba(var(--accent-primary-rgb), 0.14);
}

/* Состояния внутрикомандного Drag-and-Drop */
.player-cell.is-dragging-source {
  opacity: 0.42;
  border-style: dashed;
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.player-cell.is-drop-candidate {
  border-style: dashed;
  border-color: rgba(var(--accent-secondary-rgb), 0.38);
  background: rgba(var(--accent-secondary-rgb), 0.04);
}

.player-cell.is-drop-candidate > *:not(.drop-target-banner) {
  pointer-events: none;
}

.player-cell.is-drop-hover {
  border-style: solid;
  border-color: #fbbf24;
  background: rgba(251, 191, 36, 0.14);
  box-shadow:
    0 0 0 1px rgba(251, 191, 36, 0.45),
    inset 0 0 22px rgba(251, 191, 36, 0.18);
  transform: translateY(-2px);
}

.drop-target-banner {
  position: absolute;
  inset: 6px;
  z-index: 12;
  border-radius: 8px;
  background: rgba(12, 10, 20, 0.86);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(251, 191, 36, 0.65);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 4px;
  padding: 8px;
  text-align: center;
  pointer-events: none;
}

.dtb-icon {
  font-size: 18px;
  line-height: 1;
  color: #fbbf24;
}

.dtb-text {
  font-size: 11px;
  font-weight: 700;
  color: #fef3c7;
  line-height: 1.25;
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
  gap: 4px;
  min-height: 22px;
  z-index: 4;
}

.slot-role-control {
  position: relative;
  min-width: 0;
}

.slot-lane-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  height: 21px;
  padding: 0 7px;
  border-radius: 5px;
  background: rgba(11, 10, 18, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #e6e0f0;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.03em;
  max-width: 100%;
}

.slot-lane-pill.empty {
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.07);
  color: #8b849b;
}

.slot-lane-pill.interactive {
  cursor: pointer;
  transition: all 0.15s ease;
}

.slot-lane-pill.interactive:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: #fff;
}

.lane-pill-ico {
  width: 12px;
  height: 12px;
  object-fit: contain;
  flex-shrink: 0;
}

.lane-pill-label {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.lane-grip {
  font-size: 10px;
  letter-spacing: -1px;
  color: rgba(var(--accent-secondary-rgb), 0.75);
  margin-left: 1px;
  flex-shrink: 0;
}

/* Быстрое выпадающее меню выбора роли по клику */
.role-quick-menu {
  position: absolute;
  top: calc(100% + 4px);
  left: 0;
  min-width: 132px;
  padding: 4px;
  border-radius: 8px;
  background: rgba(var(--bg-surface-rgb), 0.98);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.42);
  box-shadow: 0 12px 28px rgba(0, 0, 0, 0.78);
  backdrop-filter: blur(12px);
  display: flex;
  flex-direction: column;
  gap: 2px;
  z-index: 20;
}

.rqm-item {
  display: flex;
  align-items: center;
  gap: 7px;
  width: 100%;
  padding: 5px 7px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: #e6e0f0;
  font-size: 11px;
  font-weight: 600;
  text-align: left;
  cursor: pointer;
  transition: background 0.12s ease;
}

.rqm-item:hover {
  background: rgba(255, 255, 255, 0.08);
}

.rqm-item.current {
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: #f5e6cf;
}

.rqm-ico {
  width: 13px;
  height: 13px;
  object-fit: contain;
}

.rqm-name {
  flex: 1;
}

.rqm-check {
  font-size: 10px;
  color: #fbbf24;
  font-weight: 800;
}

.captain-ribbon-row {
  z-index: 2;
  margin-top: 2px;
}

.role-tag.captain {
  display: inline-block;
  font-size: 8.5px;
  font-weight: 800;
  letter-spacing: 0.09em;
  text-transform: uppercase;
  color: #fde68a;
  background: rgba(245, 158, 11, 0.2);
  border: 1px solid rgba(245, 158, 11, 0.42);
  padding: 1px 7px;
  border-radius: 4px;
}

.cost-pill {
  font-size: 10px;
  font-weight: 700;
  color: #fda4af;
  background: rgba(var(--accent-primary-rgb), 0.2);
  padding: 2px 6px;
  border-radius: 4px;
  flex-shrink: 0;
}

.cost-pill.captain {
  color: #fbbf24;
  background: rgba(245, 158, 11, 0.2);
}

.cost-pill.preview {
  color: #fda4af;
  background: rgba(var(--accent-primary-rgb), 0.24);
  border: 1px dashed rgba(251, 113, 133, 0.55);
}

.avatar-orbit {
  position: relative;
  z-index: 2;
  flex: 1;
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: center;
  margin: -6px 0 -2px;
}

.rank-aura {
  position: absolute;
  width: min(132px, 78%);
  height: auto;
  aspect-ratio: 1;
  border-radius: 50%;
  background: radial-gradient(circle closest-side, var(--slot-aura) 0%, transparent 100%);
  pointer-events: none;
}

.player-meta {
  position: relative;
  width: 100%;
  min-width: 0;
  text-align: center;
  z-index: 3;
}

.nick-row {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
  text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  padding: 0 4px;
  line-height: 1.25;
}

.nick-tag {
  font-size: 10.5px;
  font-weight: 500;
  color: #8b849b;
}

.rank-row {
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: nowrap;
  gap: 4px;
  min-width: 0;
  padding: 0 2px;
  margin-top: 3px;
  font-size: 11px;
  line-height: 1.2;
}

.rank-name {
  font-weight: 700;
  color: #a8a2b8;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.t-challenger { color: #38bdf8; }
.t-grandmaster { color: #f87171; }
.t-master { color: #c084fc; }
.t-diamond { color: #60a5fa; }
.t-emerald { color: #34d399; }
.t-platinum { color: #2dd4bf; }
.t-gold { color: #fbbf24; }

.alt-chip {
  flex-shrink: 0;
  font-size: 9px;
  font-weight: 700;
  padding: 1px 4px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.08);
  color: var(--accent-secondary);
  cursor: help;
}

.you-chip {
  flex-shrink: 0;
  font-size: 8.5px;
  font-weight: 800;
  letter-spacing: 0.05em;
  padding: 1px 4px;
  border-radius: 4px;
  background: rgba(var(--accent-secondary-rgb), 0.24);
  color: #f5e6cf;
}

.slot-champs-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  margin-top: 5px;
}

.slot-champ-ico {
  width: 18px;
  height: 18px;
  border-radius: 50%;
  object-fit: cover;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  background: #0d0c14;
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.65);
}

/* Пустые слоты */
.empty-orbit {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
}

.ghost-ring {
  width: 64px;
  height: 64px;
  border-radius: 50%;
  border: 1px dashed rgba(255, 255, 255, 0.14);
  display: flex;
  align-items: center;
  justify-content: center;
  transition: all 0.18s ease;
}

.ghost-role-ico {
  width: 24px;
  height: 24px;
  object-fit: contain;
  opacity: 0.28;
  filter: grayscale(0.4);
  transition:
    opacity 0.18s ease,
    transform 0.18s ease;
}

.ghost-ring.preview {
  border-color: rgba(251, 113, 133, 0.72);
  background: rgba(var(--accent-primary-rgb), 0.14);
}

.ghost-ring.preview .ghost-role-ico {
  opacity: 0.85;
  filter: none;
  transform: scale(1.08);
}

.empty-caption {
  font-size: 11px;
  color: rgba(152, 146, 166, 0.56);
  text-align: center;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}

.empty-caption.preview {
  color: #fda4af;
  font-weight: 700;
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


/* mobile-responsive: five slots grid */
@media (max-width: 640px) {
  .five-slots-grid {
    gap: 8px;
  }

  .five-slots-grid > .player-cell:last-child {
    grid-column: 1 / -1;
  }

  .five-slots-grid > .player-cell:last-child:not(.filled) {
    min-height: 0;
  }
}
</style>
