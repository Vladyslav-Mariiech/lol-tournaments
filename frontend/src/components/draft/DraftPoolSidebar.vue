<script setup lang="ts">
import { ref, computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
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

const filteredPool = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.pool.filter((p) => {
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

function handleSelect(player: PoolPlayer) {
  if (!props.canUserPick || !player.canAfford || props.isBusy) return
  emit('pick', player)
}
</script>

<template>
  <aside class="pool-panel">
    <div class="pool-head">
      <div class="title-row">
        <h2>{{ t('draft.pool.title') }}</h2>
        <span class="counter">{{ pool.length }}</span>
      </div>

      <input
        v-model="search"
        type="text"
        class="search-input"
        :placeholder="t('draft.pool.searchPlaceholder')"
      />

      <div class="tabs">
        <button
          v-for="tab in [
            { id: 'ALL', label: t('draft.pool.tabAll') },
            { id: 'HIGH', label: 'Diamond+' },
            { id: 'EMERALD', label: 'Emerald' },
            { id: 'LOW', label: 'Plat−' },
          ] as const"
          :key="tab.id"
          type="button"
          class="tab-btn"
          :class="{ active: tierFilter === tab.id }"
          @click="tierFilter = tab.id"
        >
          {{ tab.label }}
        </button>
      </div>
    </div>

    <div class="pool-list">
      <div
        v-for="player in filteredPool"
        :key="player.id"
        role="button"
        tabindex="0"
        class="pool-item"
        :class="[
          `border-${player.tierSlug}`,
          {
            clickable: canUserPick && player.canAfford && !isBusy,
            unaffordable: isBudgetMode && !player.canAfford,
            'is-me': currentUserId && player.userId === currentUserId,
          },
        ]"
        @click="handleSelect(player)"
        @keydown.enter.prevent="handleSelect(player)"
        @mouseenter="emit('hover-player', player)"
        @mouseleave="emit('hover-player', null)"
      >
        <RankedAvatar
          :avatar-url="player.avatarUrl"
          :username="player.username"
          :tier-slug="player.tierSlug"
          :lol-rank="player.lolRank"
          :size="38"
        />

        <div class="item-mid">
          <div class="name-line">
            <strong>
              {{ splitName(player.riotId || player.username).name
              }}<span class="tag">{{ splitName(player.riotId || player.username).tag }}</span>
            </strong>

            <span
              v-if="player.secondaryAccounts?.length"
              class="alt-pill"
              :title="
                t('draft.pool.otherAccountsTooltip', {
                  list: player.secondaryAccounts
                    .map((a) => `${a.riotId} (${a.lolRank})`)
                    .join(', '),
                })
              "
            >
              {{ t('draft.pool.accShort', { count: player.secondaryAccounts.length }) }}
            </span>
          </div>

          <div class="sub-line">
            <span class="rank-lbl">{{ player.lolRank }}</span>
            <span v-if="player.links?.opgg" class="scout-links">
              <a :href="player.links.opgg" target="_blank" rel="noopener noreferrer" @click.stop>
                OP.GG
              </a>
              <a
                v-if="player.links.leagueOfGraphs"
                :href="player.links.leagueOfGraphs"
                target="_blank"
                rel="noopener noreferrer"
                @click.stop
              >
                LoG
              </a>
            </span>
          </div>
        </div>

        <div class="item-right">
          <span v-if="isBudgetMode" class="cost-badge">{{ player.cost }}</span>
          <span v-if="canUserPick && player.canAfford" class="take-lbl">
            {{ t('draft.pool.take') }}
          </span>
        </div>
      </div>
    </div>
  </aside>
</template>

<style scoped>
.pool-panel {
  background: rgba(14, 12, 22, 0.94);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 12px;
  padding: 12px;
  position: sticky;
  top: 86px;
}

.pool-head {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 10px;
}

.title-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
}

.pool-head h2 {
  font-size: 14px;
  margin: 0;
  color: #d8c3a5;
}

.counter {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
}

.search-input {
  background: rgba(7, 6, 11, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: #f4f1f8;
  padding: 7px 10px;
  border-radius: 6px;
  font-size: 12px;
  outline: none;
}

.tabs {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 4px;
}

.tab-btn {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: #9892a6;
  font-size: 10px;
  font-weight: 700;
  padding: 5px 4px;
  border-radius: 5px;
  cursor: pointer;
}

.tab-btn.active {
  background: rgba(225, 29, 72, 0.22);
  border-color: rgba(225, 29, 72, 0.5);
  color: #fff;
}

.pool-list {
  max-height: calc(100vh - 255px);
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding-right: 2px;
}

.pool-item {
  display: flex;
  align-items: center;
  gap: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-left: 3px solid rgba(255, 255, 255, 0.2);
  padding: 8px 11px;
  border-radius: 8px;
  transition: all 0.15s;
}

.pool-item.border-challenger,
.pool-item.border-grandmaster {
  border-left-color: #fbbf24;
}
.pool-item.border-master {
  border-left-color: #c084fc;
}
.pool-item.border-diamond {
  border-left-color: #38bdf8;
}
.pool-item.border-emerald {
  border-left-color: #10b981;
}
.pool-item.border-platinum {
  border-left-color: #2dd4bf;
}
.pool-item.border-gold {
  border-left-color: #eab308;
}

.pool-item.clickable {
  cursor: pointer;
}

.pool-item.clickable:hover {
  border-color: #fb7185;
  background: rgba(225, 29, 72, 0.14);
}

.pool-item.unaffordable {
  opacity: 0.36;
}

.pool-item.is-me {
  border-color: rgba(216, 195, 165, 0.7);
  background: rgba(216, 195, 165, 0.11);
}

.item-mid {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.name-line {
  display: flex;
  align-items: center;
  gap: 5px;
  min-width: 0;
}

.name-line strong {
  font-size: 13.5px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.tag {
  color: #9892a6;
  font-weight: 400;
  font-size: 11px;
}

.alt-pill {
  font-size: 9.5px;
  font-weight: 700;
  padding: 0 5px;
  border-radius: 999px;
  background: rgba(147, 51, 234, 0.25);
  color: #e9d5ff;
  cursor: help;
  flex-shrink: 0;
}

.sub-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.rank-lbl {
  font-size: 11.5px;
  color: #9892a6;
}

.scout-links {
  display: flex;
  gap: 4px;
}

.scout-links a {
  font-size: 9px;
  font-weight: 700;
  color: #9892a6;
  text-decoration: none;
  padding: 0 4px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.06);
}

.scout-links a:hover {
  color: #fff;
  background: rgba(225, 29, 72, 0.35);
}

.item-right {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.cost-badge {
  font-size: 11px;
  font-weight: 800;
  color: #fda4af;
  background: rgba(225, 29, 72, 0.18);
  padding: 2px 7px;
  border-radius: 4px;
}

.take-lbl {
  font-size: 10px;
  font-weight: 800;
  color: #34d399;
}
</style>
