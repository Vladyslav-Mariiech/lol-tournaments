<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ChampionCatalogItem, ChampionRole } from '@/types/drafter'

const props = defineProps<{
  open: boolean
  champions: ChampionCatalogItem[]
  modelValue: string[]
}>()

const emit = defineEmits<{
  (e: 'update:modelValue', value: string[]): void
  (e: 'close'): void
}>()

const { t } = useI18n({ useScope: 'global' })

const selectedRole = ref<'all' | ChampionRole>('all')
const searchQuery = ref('')

const ROLES: Array<'all' | ChampionRole> = ['all', 'top', 'jungle', 'mid', 'adc', 'support']

const selectedSet = computed(() => new Set(props.modelValue))

const filteredChampions = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return props.champions.filter((champ) => {
    if (selectedRole.value !== 'all' && !champ.roles.includes(selectedRole.value)) {
      return false
    }
    if (q && !champ.name.toLowerCase().includes(q) && !champ.id.toLowerCase().includes(q)) {
      return false
    }
    return true
  })
})

function toggleChampion(id: string) {
  const next = new Set(props.modelValue)
  if (next.has(id)) {
    next.delete(id)
  } else {
    next.add(id)
  }
  emit('update:modelValue', Array.from(next))
}

function resetSelection() {
  emit('update:modelValue', [])
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="dc-backdrop" @click.self="emit('close')">
      <div class="dc-modal" role="dialog" aria-modal="true">
        <div class="dc-head">
          <div>
            <h3>{{ t('championDrafter.disableModal.title') }}</h3>
            <p>{{ t('championDrafter.disableModal.subtitle') }}</p>
          </div>
          <button type="button" class="dc-close" @click="emit('close')"><svg width="1em" height="1em" viewBox="0 0 16 16" fill="none" aria-hidden="true" style="display:inline-block;vertical-align:middle"><path d="M3.5 3.5L12.5 12.5M12.5 3.5L3.5 12.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
        </div>

        <div class="dc-toolbar">
          <div class="dc-roles">
            <button
              v-for="role in ROLES"
              :key="role"
              type="button"
              class="dc-role-btn"
              :class="{ active: selectedRole === role }"
              @click="selectedRole = role"
            >
              {{ t(`championDrafter.roles.${role}`) }}
            </button>
          </div>

          <input
            v-model="searchQuery"
            type="text"
            class="dc-search"
            :placeholder="t('championDrafter.disableModal.searchPlaceholder')"
          />
        </div>

        <div class="dc-grid">
          <button
            v-for="champ in filteredChampions"
            :key="champ.id"
            type="button"
            class="dc-champ-tile"
            :class="{ disabled: selectedSet.has(champ.id) }"
            @click="toggleChampion(champ.id)"
          >
            <div class="dc-champ-thumb">
              <img :src="champ.iconUrl" :alt="champ.name" loading="lazy" />
              <span v-if="selectedSet.has(champ.id)" class="dc-ban-mark"><svg width="1em" height="1em" viewBox="0 0 16 16" fill="none" aria-hidden="true" style="display:inline-block;vertical-align:middle"><path d="M3.5 3.5L12.5 12.5M12.5 3.5L3.5 12.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></span>
            </div>
            <span class="dc-champ-name">{{ champ.name }}</span>
          </button>
        </div>

        <div class="dc-footer">
          <span class="dc-count">
            {{ t('championDrafter.disableModal.selectedCount', { count: modelValue.length }) }}
          </span>
          <div class="dc-actions">
            <button
              type="button"
              class="dc-btn ghost"
              :disabled="modelValue.length === 0"
              @click="resetSelection"
            >
              {{ t('championDrafter.disableModal.reset') }}
            </button>
            <button type="button" class="dc-btn primary" @click="emit('close')">
              {{ t('championDrafter.disableModal.done') }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.dc-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: rgba(5, 4, 10, 0.8);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.dc-modal {
  width: 100%;
  max-width: 820px;
  max-height: 86vh;
  display: flex;
  flex-direction: column;
  background: #12101c;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.25);
  border-radius: 16px;
  box-shadow: 0 28px 70px rgba(0, 0, 0, 0.78);
  overflow: hidden;
}

.dc-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding: 20px 24px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.dc-head h3 {
  margin: 0;
  font-size: 19px;
  font-weight: 700;
  color: var(--text-primary);
}

.dc-head p {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--text-muted);
}

.dc-close {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.04);
  color: #c5bfd1;
  cursor: pointer;
}

.dc-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 24px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
}

.dc-roles {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.dc-role-btn {
  padding: 6px 12px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.09);
  background: rgba(255, 255, 255, 0.03);
  color: #a9a3b8;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.dc-role-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.dc-role-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.dc-search {
  flex: 1;
  min-width: 210px;
  height: 36px;
  padding: 0 12px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(8, 7, 14, 0.9);
  color: var(--text-primary);
  font-size: 13px;
}

.dc-search:focus {
  outline: none;
  border-color: var(--accent-secondary);
}

.dc-grid {
  flex: 1;
  overflow-y: auto;
  padding: 16px 24px;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(76px, 1fr));
  gap: 12px 10px;
}

.dc-champ-tile {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 5px;
  padding: 4px;
  border: 0;
  border-radius: 10px;
  background: transparent;
  color: #d7d2e2;
  cursor: pointer;
  transition: transform 0.14s ease;
}

.dc-champ-tile:hover {
  transform: translateY(-2px);
}

.dc-champ-thumb {
  position: relative;
  width: 64px;
  height: 64px;
  border-radius: 10px;
  overflow: hidden;
  border: 1.5px solid rgba(255, 255, 255, 0.14);
}

.dc-champ-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.dc-champ-tile.disabled .dc-champ-thumb {
  border-color: var(--accent-primary);
}

.dc-champ-tile.disabled img {
  filter: grayscale(0.95) brightness(0.4);
}

.dc-ban-mark {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 24px;
  font-weight: 800;
  color: #fb7185;
  text-shadow: 0 2px 10px rgba(0, 0, 0, 0.9);
}

.dc-champ-name {
  font-size: 11px;
  font-weight: 600;
  max-width: 72px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.dc-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px 24px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(var(--bg-deep-rgb), 0.92);
}

.dc-count {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-muted);
}

.dc-actions {
  display: flex;
  gap: 10px;
}

.dc-btn {
  padding: 8px 18px;
  border-radius: 8px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.dc-btn.ghost {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: #b7b1c6;
}

.dc-btn.ghost:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.dc-btn.primary {
  background: linear-gradient(135deg, var(--accent-secondary), #b89d76);
  border: 0;
  color: #110f19;
}

/* mobile-responsive: disable modal GPU perf */
@media (max-width: 860px) {
  .dc-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(5, 4, 10, 0.92);
  }

  .dc-modal {
    max-height: calc(100vh - 24px);
    max-height: calc(100dvh - 24px);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.65);
  }
}

@media (max-width: 640px) {
  .dc-backdrop {
    padding: 12px;
  }
}
</style>
