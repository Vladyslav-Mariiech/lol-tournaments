<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import DraftPlayerScoutModal from '@/components/draft/DraftPlayerScoutModal.vue'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import {
  CANONICAL_ROLES,
  ROLE_ORDER,
  extractPlayerRoles,
  getRoleIconUrl,
  getRolePercentage,
  type CanonicalRole,
} from '@/utils/lolRoles'
import type { PoolPlayer } from '@/types/draft'

type RolePriorityMode = 'priority' | 'primary' | 'secondary'

const props = defineProps<{
  pool: PoolPlayer[]
  canUserPick: boolean
  isBudgetMode: boolean
  isBusy: boolean
  currentUserId?: number | null
  playerStatus?: {
    label: string
    tone: 'default' | 'turn' | 'drafted'
  } | null
}>()

const emit = defineEmits<{
  (e: 'pick', player: PoolPlayer): void
  (e: 'hover-player', player: PoolPlayer | null): void
}>()

const { t, locale } = useI18n()

const catalog = ref<ChampionCatalogData | null>(null)
const search = ref('')

onMounted(() => {
  void loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en').then((data) => {
    catalog.value = data
  })
})

const championItemByKey = computed<Record<number, ChampionCatalogData['champions'][number]>>(() => {
  const map: Record<number, ChampionCatalogData['champions'][number]> = {}
  if (!catalog.value) return map
  for (const champ of catalog.value.champions) {
    map[champ.key] = champ
  }
  return map
})

function formatMasteryShort(points?: number): string {
  if (!points || points <= 0) return ''
  if (points >= 1_000_000) return `${(points / 1_000_000).toFixed(1)}M`
  if (points >= 1_000) return `${Math.round(points / 1_000)}k`
  return String(points)
}

function getTopChampions(
  player: PoolPlayer,
): { id: string; key: number; name: string; iconUrl: string; tooltip: string }[] {
  const raw = player.stats?.topChampions
  if (!Array.isArray(raw) || raw.length === 0) return []
  const list: { id: string; key: number; name: string; iconUrl: string; tooltip: string }[] = []
  for (const entry of raw.slice(0, 2)) {
    const meta = championItemByKey.value[entry.championId]
    if (!meta) continue
    const pts = formatMasteryShort(entry.masteryPoints)
    const tooltip = pts ? `${meta.name} (${pts})` : meta.name
    list.push({
      id: meta.id,
      key: meta.key,
      name: meta.name,
      iconUrl: meta.iconUrl,
      tooltip,
    })
  }
  return list
}

function shortRank(rank: string | null | undefined): string {
  return (rank || 'Unranked').split(' (')[0] ?? 'Unranked'
}
const tierFilter = ref<'ALL' | 'HIGH' | 'EMERALD' | 'LOW'>('ALL')
const selectedRole = ref<'ALL' | CanonicalRole>('ALL')
const rolePriorityMode = ref<RolePriorityMode>('priority')
const sortByRole = ref(false)
const onlyAffordable = ref(false)
const inspectedPlayer = ref<PoolPlayer | null>(null)

const playerRolesMap = computed(() => {
  const map = new Map<number, CanonicalRole[]>()
  for (const p of props.pool) {
    map.set(p.id, extractPlayerRoles(p.stats?.mainRoles))
  }
  return map
})

function getRoles(player: PoolPlayer): CanonicalRole[] {
  return playerRolesMap.value.get(player.id) ?? []
}

function getRoleTooltip(player: PoolPlayer, role: CanonicalRole, idx: number): string {
  const roleName = t(`draft.pool.roles.${role}`)
  const tag =
    idx === 0 ? t('draft.pool.rolePrimaryTag') : t('draft.pool.roleSecondaryTag')
  const pct = getRolePercentage(player.stats?.rolePercentages, role)
  return pct !== null ? `${roleName} · ${tag} (${pct}%)` : `${roleName} · ${tag}`
}

const tierCounts = computed(() => {
  let high = 0
  let emerald = 0
  let low = 0
  let affordable = 0
  for (const p of props.pool) {
    if (p.tierOrder >= 6) high++
    if (p.tier === 'Emerald') emerald++
    if (p.tierOrder <= 4) low++
    if (p.canAfford) affordable++
  }
  return {
    all: props.pool.length,
    high,
    emerald,
    low,
    affordable,
  }
})

const roleCounts = computed(() => {
  const counts: Record<CanonicalRole, { total: number; primary: number; secondary: number }> = {
    top: { total: 0, primary: 0, secondary: 0 },
    jungle: { total: 0, primary: 0, secondary: 0 },
    middle: { total: 0, primary: 0, secondary: 0 },
    bottom: { total: 0, primary: 0, secondary: 0 },
    utility: { total: 0, primary: 0, secondary: 0 },
  }

  for (const p of props.pool) {
    const roles = getRoles(p)
    if (roles[0]) {
      counts[roles[0]].total++
      counts[roles[0]].primary++
    }
    if (roles[1]) {
      counts[roles[1]].total++
      counts[roles[1]].secondary++
    }
  }
  return counts
})

const activeRoleStats = computed(() => {
  if (selectedRole.value === 'ALL') return null
  return roleCounts.value[selectedRole.value]
})

const hasActiveFilters = computed(
  () =>
    tierFilter.value !== 'ALL' ||
    selectedRole.value !== 'ALL' ||
    sortByRole.value ||
    onlyAffordable.value ||
    Boolean(search.value.trim()),
)

function toggleRoleFilter(role: CanonicalRole) {
  if (selectedRole.value === role) {
    selectedRole.value = 'ALL'
  } else {
    selectedRole.value = role
    rolePriorityMode.value = 'priority'
  }
}

function resetAllFilters() {
  tierFilter.value = 'ALL'
  selectedRole.value = 'ALL'
  rolePriorityMode.value = 'priority'
  sortByRole.value = false
  onlyAffordable.value = false
  search.value = ''
}

const filteredPool = computed(() => {
  const q = search.value.trim().toLowerCase()
  const activeRole = selectedRole.value

  const matched = props.pool.filter((p) => {
    if (props.isBudgetMode && onlyAffordable.value && !p.canAfford) return false
    if (tierFilter.value === 'HIGH' && p.tierOrder < 6) return false
    if (tierFilter.value === 'EMERALD' && p.tier !== 'Emerald') return false
    if (tierFilter.value === 'LOW' && p.tierOrder > 4) return false

    if (activeRole !== 'ALL') {
      const roles = getRoles(p)
      if (rolePriorityMode.value === 'primary' && roles[0] !== activeRole) return false
      if (rolePriorityMode.value === 'secondary' && roles[1] !== activeRole) return false
      if (rolePriorityMode.value === 'priority' && !roles.includes(activeRole)) return false
    }

    if (!q) return true
    const inMain =
      (p.riotId || p.username).toLowerCase().includes(q) || p.lolRank.toLowerCase().includes(q)
    const inAlts = (p.secondaryAccounts || []).some((a) => a.riotId.toLowerCase().includes(q))
    const inChamps = getTopChampions(p).some(
      (c) => c.name.toLowerCase().includes(q) || c.id.toLowerCase().includes(q),
    )
    return inMain || inAlts || inChamps
  })

  if (activeRole !== 'ALL' && rolePriorityMode.value === 'priority') {
    return [...matched].sort((a, b) => {
      const aPrimary = getRoles(a)[0] === activeRole ? 0 : 1
      const bPrimary = getRoles(b)[0] === activeRole ? 0 : 1
      return aPrimary - bPrimary
    })
  }

  if (activeRole === 'ALL' && sortByRole.value) {
    return [...matched].sort((a, b) => {
      const rolesA = getRoles(a)
      const rolesB = getRoles(b)
      const primA = rolesA[0] ? ROLE_ORDER[rolesA[0]] : 99
      const primB = rolesB[0] ? ROLE_ORDER[rolesB[0]] : 99
      if (primA !== primB) return primA - primB

      const secA = rolesA[1] ? ROLE_ORDER[rolesA[1]] : 99
      const secB = rolesB[1] ? ROLE_ORDER[rolesB[1]] : 99
      return secA - secB
    })
  }

  return matched
})

function splitName(full: string): { name: string; tag: string } {
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
}

function openPlayerModal(player: PoolPlayer) {
  inspectedPlayer.value = player
  emit('hover-player', player)
}

function closePlayerModal() {
  inspectedPlayer.value = null
  emit('hover-player', null)
}

function handleDirectTake(player: PoolPlayer) {
  if (!props.canUserPick || !player.canAfford || props.isBusy) return
  if (inspectedPlayer.value?.id === player.id) {
    closePlayerModal()
  }
  emit('pick', player)
}
</script>

<template>
  <aside class="pool-panel">
    <div class="pool-head">
      <div class="title-row">
        <h2>{{ t('draft.pool.title') }}</h2>
        <span class="counter">{{ filteredPool.length }} / {{ pool.length }}</span>
      </div>

      <div v-if="playerStatus" class="pool-user-status" :class="`tone-${playerStatus.tone}`">
        <span class="pus-dot" aria-hidden="true"></span>
        <span>{{ playerStatus.label }}</span>
      </div>

      <!-- Поле поиска с кнопкой сброса -->
      <div class="search-box">
        <svg
          class="search-ico"
          width="14"
          height="14"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          stroke-linecap="round"
          stroke-linejoin="round"
          aria-hidden="true"
        >
          <circle cx="11" cy="11" r="8" />
          <line x1="21" y1="21" x2="16.65" y2="16.65" />
        </svg>
        <input
          v-model="search"
          type="text"
          class="search-input"
          :placeholder="t('draft.pool.searchPlaceholder')"
        />
        <button
          v-if="search"
          type="button"
          class="search-clear"
          aria-label="Clear search"
          @click="search = ''"
        >
          ✕
        </button>
      </div>

      <!-- Фильтры по рангам со счётчиками -->
      <div class="tabs">
        <button
          v-for="tab in [
            { id: 'ALL', label: t('draft.pool.tabAll'), count: tierCounts.all },
            { id: 'HIGH', label: 'Diamond+', count: tierCounts.high },
            { id: 'EMERALD', label: 'Emerald', count: tierCounts.emerald },
            { id: 'LOW', label: 'Plat−', count: tierCounts.low },
          ] as const"
          :key="tab.id"
          type="button"
          class="tab-btn"
          :class="{ active: tierFilter === tab.id, empty: tab.count === 0 && tab.id !== 'ALL' }"
          @click="tierFilter = tab.id"
        >
          <span>{{ tab.label }}</span>
          <span class="tab-cnt">{{ tab.count }}</span>
        </button>
      </div>

      <!-- Фильтр по ролям + сортировка по линиям -->
      <div class="role-filter-row">
        <div class="role-buttons-group">
          <button
            v-for="role in CANONICAL_ROLES"
            :key="role"
            type="button"
            class="role-filter-btn"
            :class="{
              active: selectedRole === role,
              empty: roleCounts[role].total === 0,
            }"
            :title="`${t(`draft.pool.roles.${role}`)} (${roleCounts[role].primary} / ${roleCounts[role].secondary})`"
            @click="toggleRoleFilter(role)"
          >
            <img
              :src="getRoleIconUrl(role)"
              :alt="t(`draft.pool.roles.${role}`)"
              class="role-filter-ico"
            />
            <span class="role-filter-cnt">{{ roleCounts[role].total }}</span>
          </button>
        </div>

        <button
          v-if="selectedRole === 'ALL'"
          type="button"
          class="role-sort-btn"
          :class="{ active: sortByRole }"
          :title="t('draft.pool.sortByRoleHint')"
          @click="sortByRole = !sortByRole"
        >
          <span>⇅</span>
          <span>{{ t('draft.pool.sortByRoleShort') }}</span>
        </button>
      </div>

      <!-- Режим приоритета при выбранной роли (Мейн -> 2-я / Только мейн / 2-я роль) -->
      <div v-if="selectedRole !== 'ALL' && activeRoleStats" class="role-priority-bar">
        <button
          type="button"
          class="prio-pill"
          :class="{ active: rolePriorityMode === 'priority' }"
          @click="rolePriorityMode = 'priority'"
        >
          {{ t('draft.pool.roleModePriority') }}
        </button>
        <button
          type="button"
          class="prio-pill"
          :class="{ active: rolePriorityMode === 'primary' }"
          @click="rolePriorityMode = 'primary'"
        >
          {{ t('draft.pool.roleModePrimary', { count: activeRoleStats.primary }) }}
        </button>
        <button
          type="button"
          class="prio-pill"
          :class="{ active: rolePriorityMode === 'secondary' }"
          @click="rolePriorityMode = 'secondary'"
        >
          {{ t('draft.pool.roleModeSecondary', { count: activeRoleStats.secondary }) }}
        </button>
      </div>

      <!-- Фильтр «По карману» и сброс -->
      <div v-if="isBudgetMode || hasActiveFilters" class="afford-filter-row">
        <button
          v-if="isBudgetMode"
          type="button"
          class="afford-toggle"
          :class="{ active: onlyAffordable }"
          @click="onlyAffordable = !onlyAffordable"
        >
          <span class="afford-dot"></span>
          <span>{{ t('draft.pool.affordableOnly') }}</span>
          <span class="afford-cnt">{{ tierCounts.affordable }}</span>
        </button>
        <span v-else></span>

        <button
          v-if="hasActiveFilters"
          type="button"
          class="reset-filters-link"
          @click="resetAllFilters"
        >
          {{ t('draft.pool.resetFilters') }}
        </button>
      </div>
    </div>

    <div class="pool-list">
      <div v-if="filteredPool.length === 0" class="empty-pool-hint">
        {{ t('draft.pool.emptyFiltered') }}
      </div>

      <div
        v-for="player in filteredPool"
        :key="player.id"
        role="button"
        tabindex="0"
        class="pool-item"
        :class="[
          `tier-${player.tierSlug}`,
          {
            'can-take': canUserPick && player.canAfford && !isBusy,
            unaffordable: isBudgetMode && !player.canAfford,
            'is-me': currentUserId && player.userId === currentUserId,
          },
        ]"
        @click="openPlayerModal(player)"
        @keydown.enter.prevent="openPlayerModal(player)"
        @mouseenter="emit('hover-player', player)"
        @mouseleave="emit('hover-player', null)"
      >
        <RankedAvatar
          :avatar-url="player.avatarUrl"
          :username="player.username"
          :tier-slug="player.tierSlug"
          :lol-rank="player.lolRank"
          :size="38"
          class="pool-avatar"
        />

        <div class="item-mid">
          <div class="name-line">
            <strong>
              {{ splitName(player.riotId || player.username).name
              }}<span class="tag">{{ splitName(player.riotId || player.username).tag }}</span>
            </strong>

            <span v-if="player.secondaryAccounts?.length" class="alt-pill">
              +{{ player.secondaryAccounts.length }}
            </span>
          </div>

          <div class="sub-line">
            <span
              class="rank-lbl"
              :class="`r-${player.tierSlug}`"
              :title="player.lolRank"
            >
              {{ shortRank(player.lolRank) }}
            </span>

            <span v-if="getRoles(player).length" class="pool-role-badges">
              <span
                v-for="(role, rIdx) in getRoles(player)"
                :key="role"
                class="pool-role-badge"
                :class="{
                  secondary: rIdx > 0,
                  highlighted: selectedRole === role,
                }"
                :title="getRoleTooltip(player, role, rIdx)"
              >
                <img
                  :src="getRoleIconUrl(role)"
                  :alt="t(`draft.pool.roles.${role}`)"
                  class="pool-role-ico"
                />
              </span>
            </span>

            <span
              v-if="getRoles(player).length && getTopChampions(player).length"
              class="pool-meta-sep"
              aria-hidden="true"
            ></span>

            <span v-if="getTopChampions(player).length" class="pool-champ-badges">
              <img
                v-for="champ in getTopChampions(player)"
                :key="champ.key"
                :src="champ.iconUrl"
                :alt="champ.name"
                :title="champ.tooltip"
                class="pool-champ-ico"
                loading="lazy"
              />
            </span>
          </div>
        </div>

        <div class="item-right">
          <span v-if="isBudgetMode" class="cost-badge">{{ player.cost }} pts</span>
          <button
            v-if="canUserPick && player.canAfford"
            type="button"
            class="take-btn"
            :disabled="isBusy"
            @click.stop="handleDirectTake(player)"
          >
            {{ t('draft.pool.take') }}
          </button>
        </div>
      </div>
    </div>

    <!-- Модальное досье игрока в стиле профиля клиента LoL -->
    <DraftPlayerScoutModal
      :player="inspectedPlayer"
      :can-user-pick="canUserPick"
      :is-budget-mode="isBudgetMode"
      :is-busy="isBusy"
      @close="closePlayerModal"
      @pick="(p) => handleDirectTake(p as PoolPlayer)"
    />
  </aside>
</template>

<style scoped>
.pool-panel {
  border-left: 1px solid rgba(255, 255, 255, 0.08);
  padding: 2px 0 4px 16px;
  height: 100%;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.pool-head {
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  gap: 7px;
  margin-bottom: 8px;
}

.title-row {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
}

.pool-head h2 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 20px;
  font-weight: 500;
  letter-spacing: 0.03em;
  margin: 0;
  color: var(--accent-secondary);
}

.counter {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  color: var(--text-muted);
}

.search-box {
  position: relative;
  display: flex;
  align-items: center;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  padding: 0 8px;
  transition:
    border-color 0.2s ease,
    background-color 0.2s ease;
}

.search-box:focus-within {
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  background: rgba(255, 255, 255, 0.055);
}

.search-ico {
  color: #8b849b;
  flex-shrink: 0;
}

.search-input {
  flex: 1;
  min-width: 0;
  background: transparent;
  border: 0;
  color: var(--text-primary);
  padding: 6px 7px;
  font-size: 12.5px;
  outline: none;
}

.search-clear {
  background: rgba(255, 255, 255, 0.08);
  border: 0;
  color: #b7b1c6;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  font-size: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  flex-shrink: 0;
}

.search-clear:hover {
  background: rgba(255, 255, 255, 0.16);
  color: #fff;
}

.tabs {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 5px;
}

.tab-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--text-muted);
  font-size: 10.5px;
  font-weight: 600;
  padding: 5px 4px;
  border-radius: 7px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.tab-btn:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.22);
}

.tab-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
  color: #f5e6cf;
}

.tab-btn.empty {
  opacity: 0.45;
}

.tab-cnt {
  font-size: 9.5px;
  font-weight: 700;
  opacity: 0.72;
}

/* Полоска выбора ролей и сортировки */
.role-filter-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 5px;
}

.role-buttons-group {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 4px;
  flex: 1;
}

.role-filter-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  height: 26px;
  padding: 0 4px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--text-muted);
  font-size: 10px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.role-filter-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
  background: rgba(255, 255, 255, 0.05);
}

.role-filter-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.17);
  border-color: rgba(var(--accent-secondary-rgb), 0.62);
  color: #f5e6cf;
}

.role-filter-btn.empty {
  opacity: 0.4;
}

.role-filter-ico {
  width: 14px;
  height: 14px;
  object-fit: contain;
  flex-shrink: 0;
}

.role-filter-cnt {
  font-size: 9.5px;
  opacity: 0.8;
}

.role-sort-btn {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  height: 26px;
  padding: 0 7px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--text-muted);
  font-size: 10px;
  font-weight: 700;
  cursor: pointer;
  white-space: nowrap;
  flex-shrink: 0;
  transition: all 0.15s ease;
}

.role-sort-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.role-sort-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.17);
  border-color: rgba(var(--accent-secondary-rgb), 0.62);
  color: #f5e6cf;
}

.role-priority-bar {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px;
}

.prio-pill {
  padding: 4px 5px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: var(--text-muted);
  font-size: 10px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  cursor: pointer;
  transition: all 0.15s ease;
}

.prio-pill:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.2);
}

.prio-pill.active {
  background: rgba(var(--accent-secondary-rgb), 0.15);
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  color: #f5e6cf;
}

.afford-filter-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.afford-toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 9px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: var(--text-muted);
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.afford-toggle:hover {
  color: var(--text-primary);
  border-color: rgba(52, 211, 153, 0.35);
}

.afford-toggle.active {
  background: rgba(16, 185, 129, 0.15);
  border-color: rgba(52, 211, 153, 0.5);
  color: #6ee7b7;
}

.afford-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.afford-cnt {
  font-size: 10px;
  font-weight: 800;
  opacity: 0.85;
}

.reset-filters-link {
  background: transparent;
  border: 0;
  color: var(--text-muted);
  font-size: 11px;
  text-decoration: underline;
  cursor: pointer;
}

.reset-filters-link:hover {
  color: var(--text-primary);
}

.pool-list {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-right: 4px;
  scrollbar-width: thin;
  scrollbar-color: rgba(var(--accent-secondary-rgb), 0.25) transparent;
}

.empty-pool-hint {
  padding: 28px 12px;
  text-align: center;
  font-size: 12px;
  color: #8b849b;
}

.pool-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 8px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  border-radius: 8px;
  cursor: pointer;
  transition:
    background-color 0.15s ease,
    opacity 0.15s ease;
}

.pool-item:hover {
  background: rgba(255, 255, 255, 0.045);
}

.pool-avatar {
  margin: -6px -4px;
}

.pool-item.is-me {
  background: rgba(var(--accent-secondary-rgb), 0.06);
}

.pool-item.unaffordable {
  opacity: 0.42;
}

.item-mid {
  flex: 1;
  min-width: 0;
}

.name-line {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12.5px;
  color: var(--text-primary);
}

.name-line strong {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.tag {
  font-weight: 400;
  font-size: 10.5px;
  color: #8b849b;
}

.alt-pill {
  font-size: 9.5px;
  font-weight: 700;
  padding: 1px 5px;
  border-radius: 999px;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
  flex-shrink: 0;
}

.sub-line {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 2px;
  font-size: 11px;
  color: var(--text-muted);
}

.rank-lbl {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pool-role-badges {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  flex-shrink: 0;
}

.pool-role-badge {
  width: 17px;
  height: 17px;
  border-radius: 4px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(var(--accent-secondary-rgb), 0.12);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.32);
}

.pool-role-badge.secondary {
  opacity: 0.56;
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(255, 255, 255, 0.1);
  filter: grayscale(0.35);
}

.pool-role-badge.highlighted {
  opacity: 1;
  filter: none;
  background: rgba(var(--accent-secondary-rgb), 0.24);
  border-color: rgba(var(--accent-secondary-rgb), 0.75);
}

.pool-role-ico {
  width: 12px;
  height: 12px;
  object-fit: contain;
}

.pool-meta-sep {
  width: 1px;
  height: 11px;
  background: rgba(255, 255, 255, 0.12);
  flex-shrink: 0;
}

.pool-champ-badges {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  flex-shrink: 0;
}

.pool-champ-ico {
  width: 16px;
  height: 16px;
  border-radius: 50%;
  object-fit: cover;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.32);
  background: #0d0c14;
  transition: transform 0.14s ease, border-color 0.14s ease;
}

.pool-item:hover .pool-champ-ico {
  border-color: rgba(var(--accent-secondary-rgb), 0.6);
}

.pool-meta-sep {
  width: 1px;
  height: 11px;
  background: rgba(255, 255, 255, 0.12);
  flex-shrink: 0;
}

.pool-champ-badges {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  flex-shrink: 0;
}

.pool-champ-ico {
  width: 16px;
  height: 16px;
  border-radius: 50%;
  object-fit: cover;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.32);
  background: #0d0c14;
  transition: transform 0.14s ease, border-color 0.14s ease;
}

.pool-item:hover .pool-champ-ico {
  border-color: rgba(var(--accent-secondary-rgb), 0.6);
}

.r-challenger { color: #38bdf8; }
.r-grandmaster { color: #f87171; }
.r-master { color: #c084fc; }
.r-diamond { color: #60a5fa; }
.r-emerald { color: #34d399; }
.r-platinum { color: #2dd4bf; }
.r-gold { color: #fbbf24; }

.item-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.cost-badge {
  font-size: 10.5px;
  font-weight: 700;
  padding: 2px 6px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.06);
  color: var(--accent-secondary);
}

.take-btn {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  padding: 4px 8px;
  border-radius: 5px;
  background: rgba(var(--accent-primary-rgb), 0.24);
  border: 1px solid rgba(251, 113, 133, 0.55);
  color: #ffe4e6;
  cursor: pointer;
  transition: all 0.15s ease;
}

.take-btn:hover:not(:disabled) {
  background: var(--accent-primary);
  border-color: #fb7185;
  color: #fff;
}

@media (max-width: 1024px) {
  .pool-panel {
    height: auto;
    border-left: 0;
    border-top: 1px solid rgba(255, 255, 255, 0.08);
    padding: 18px 0 0;
  }
}
.pool-user-status {
  display: flex;
  align-items: center;
  gap: 7px;
  padding: 5px 9px;
  border-radius: 7px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.09);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.25);
  color: var(--accent-secondary);
}

.pool-user-status.tone-turn {
  background: rgba(var(--accent-primary-rgb), 0.22);
  border-color: rgba(251, 113, 133, 0.55);
  color: #fff;
}

.pool-user-status.tone-drafted {
  background: rgba(16, 185, 129, 0.13);
  border-color: rgba(52, 211, 153, 0.35);
  color: #6ee7b7;
}

.pus-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
  flex-shrink: 0;
}

</style>
