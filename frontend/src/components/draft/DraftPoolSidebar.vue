<script setup lang="ts">
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import DraftPlayerScoutModal from '@/components/draft/DraftPlayerScoutModal.vue'
import type { PoolPlayer } from '@/types/draft'

const props = defineProps<{
  pool: PoolPlayer[]
  canUserPick: boolean
  isBudgetMode: boolean
  isBusy: boolean
  currentUserId?: number | null
}>()

const emit = defineEmits<{
  (e: 'pick', player: PoolPlayer): void
  (e: 'hover-player', player: PoolPlayer | null): void
}>()

const { t } = useI18n()

const search = ref('')
const tierFilter = ref<'ALL' | 'HIGH' | 'EMERALD' | 'LOW'>('ALL')
const onlyAffordable = ref(false)
const inspectedPlayer = ref<PoolPlayer | null>(null)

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

const filteredPool = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.pool.filter((p) => {
    if (props.isBudgetMode && onlyAffordable.value && !p.canAfford) return false
    if (tierFilter.value === 'HIGH' && p.tierOrder < 6) return false
    if (tierFilter.value === 'EMERALD' && p.tier !== 'Emerald') return false
    if (tierFilter.value === 'LOW' && p.tierOrder > 4) return false

    if (!q) return true
    const inMain =
      (p.riotId || p.username).toLowerCase().includes(q) || p.lolRank.toLowerCase().includes(q)
    const inAlts = (p.secondaryAccounts || []).some((a) => a.riotId.toLowerCase().includes(q))
    return inMain || inAlts
  })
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

      <!-- Фильтр «По карману» в бюджетном режиме -->
      <div v-if="isBudgetMode" class="afford-filter-row">
        <button
          type="button"
          class="afford-toggle"
          :class="{ active: onlyAffordable }"
          @click="onlyAffordable = !onlyAffordable"
        >
          <span class="afford-dot"></span>
          <span>{{ t('draft.pool.affordableOnly') }}</span>
          <span class="afford-cnt">{{ tierCounts.affordable }}</span>
        </button>

        <button
          v-if="tierFilter !== 'ALL' || onlyAffordable || search"
          type="button"
          class="reset-filters-link"
          @click="
            tierFilter = 'ALL';
            onlyAffordable = false;
            search = '';
          "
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
            <span class="rank-lbl" :class="`r-${player.tierSlug}`">{{ player.lolRank }}</span>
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
  gap: 8px;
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
  color: #d8c3a5;
}

.counter {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  color: #9892a6;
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
  border-color: rgba(216, 195, 165, 0.5);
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
  color: #f4f1f8;
  padding: 7px 7px;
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
  color: #9892a6;
  font-size: 10.5px;
  font-weight: 600;
  padding: 5px 4px;
  border-radius: 7px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.tab-btn:hover {
  color: #f4f1f8;
  border-color: rgba(255, 255, 255, 0.22);
}

.tab-btn.active {
  background: rgba(216, 195, 165, 0.16);
  border-color: rgba(216, 195, 165, 0.55);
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
  color: #9892a6;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.afford-toggle:hover {
  color: #f4f1f8;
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
  color: #9892a6;
  font-size: 11px;
  text-decoration: underline;
  cursor: pointer;
}

.reset-filters-link:hover {
  color: #f4f1f8;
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
  scrollbar-color: rgba(216, 195, 165, 0.25) transparent;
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
  background: rgba(216, 195, 165, 0.06);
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
  color: #f4f1f8;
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
  background: rgba(216, 195, 165, 0.14);
  color: #d8c3a5;
  flex-shrink: 0;
}

.sub-line {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 2px;
  font-size: 11px;
  color: #9892a6;
}

.rank-lbl {
  font-weight: 600;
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
  color: #d8c3a5;
}

.take-btn {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  padding: 4px 8px;
  border-radius: 5px;
  background: rgba(225, 29, 72, 0.24);
  border: 1px solid rgba(251, 113, 133, 0.55);
  color: #ffe4e6;
  cursor: pointer;
  transition: all 0.15s ease;
}

.take-btn:hover:not(:disabled) {
  background: #e11d48;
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
</style>
