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
          `tier-${player.tierSlug}`,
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
          :size="36"
          class="pool-avatar"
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
  border-left: 1px solid rgba(255, 255, 255, 0.08);
  padding: 2px 0 4px 18px;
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

.search-input {
  background: transparent;
  border: 0;
  border-bottom: 1px solid rgba(255, 255, 255, 0.16);
  color: #f4f1f8;
  padding: 5px 2px;
  font-size: 12.5px;
  outline: none;
  transition: border-color 0.2s ease;
}

.search-input:focus {
  border-bottom-color: #d8c3a5;
}

.tabs {
  display: flex;
  gap: 5px;
}

.tab-btn {
  flex: 1;
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: #9892a6;
  font-size: 10.5px;
  font-weight: 600;
  padding: 4px 5px;
  border-radius: 5px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.tab-btn:hover {
  color: #f4f1f8;
  border-color: rgba(255, 255, 255, 0.2);
}

.tab-btn.active {
  background: rgba(216, 195, 165, 0.14);
  border-color: rgba(216, 195, 165, 0.48);
  color: #f5e6cf;
}

.pool-list {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  padding-right: 4px;
}

.pool-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 6px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.055);
  border-radius: 6px;
  transition:
    background-color 0.15s ease,
    opacity 0.15s ease;
}

.pool-avatar {
  margin: -6px -4px;
}

.pool-item.is-me {
  background: rgba(216, 195, 165, 0.06);
}

.pool-item.clickable {
  cursor: pointer;
}

.pool-item.clickable:hover {
  background: rgba(225, 29, 72, 0.12);
}

.pool-item.unaffordable {
  opacity: 0.36;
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
  font-weight: 600;
  padding: 1px 5px;
  border-radius: 999px;
  background: rgba(216, 195, 165, 0.12);
  color: #d8c3a5;
  flex-shrink: 0;
  cursor: help;
}

.sub-line {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-top: 2px;
  font-size: 10.5px;
  color: #9892a6;
}

.scout-links {
  display: inline-flex;
  gap: 6px;
}

.scout-links a {
  color: rgba(216, 195, 165, 0.72);
  text-decoration: none;
  font-size: 9.5px;
  font-weight: 700;
  letter-spacing: 0.04em;
}

.scout-links a:hover {
  color: #fff;
  text-decoration: underline;
}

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
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  color: #d8c3a5;
}

.take-lbl {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.1em;
  padding: 3px 7px;
  border-radius: 4px;
  background: rgba(225, 29, 72, 0.24);
  border: 1px solid rgba(251, 113, 133, 0.55);
  color: #ffe4e6;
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
