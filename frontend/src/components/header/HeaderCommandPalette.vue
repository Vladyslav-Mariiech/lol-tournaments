<script setup lang="ts">
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'

export interface HeaderTournament {
  id: number
  name: string
  format: string
  startDate: string | null
  canManage?: boolean
}

interface PaletteCommand {
  id: string
  label: string
  meta?: string
  accent?: boolean
  action: () => void
}

const props = defineProps<{
  tournaments: HeaderTournament[]
}>()

const emit = defineEmits<{
  switchLanguage: []
}>()

const router = useRouter()
const authStore = useAuthStore()
const { t, locale } = useI18n({ useScope: 'global' })

const isOpen = ref(false)
const searchQuery = ref('')
const selectedIndex = ref(0)
const paletteInputRef = ref<HTMLInputElement | null>(null)

const allCommands = computed<PaletteCommand[]>(() => {
  const list: PaletteCommand[] = [
    {
      id: 'nav-home',
      label: t('header.home'),
      meta: '/',
      action: () => router.push('/'),
    },
    {
      id: 'nav-tournaments',
      label: t('header.tournaments'),
      meta: '/tournaments',
      action: () => router.push('/tournaments'),
    },
  ]

  if (authStore.canManageUsers) {
    list.push({
      id: 'admin-panel',
      label: t('header.adminPanel'),
      meta: '/admin',
      accent: true,
      action: () => router.push('/admin'),
    })
  }

  if (authStore.canCreateTournament) {
    list.push({
      id: 'admin-create',
      label: t('header.createTournament'),
      meta: 'ORG',
      accent: true,
      action: () => router.push({ path: '/tournaments', query: { create: '1' } }),
    })
  }

  for (const item of props.tournaments) {
    if (item.canManage) {
      list.push({
        id: `admin-roster-${item.id}`,
        label: t('header.moderateRegistrations', { name: item.name }),
        meta: item.format,
        action: () => router.push(`/admin/tournaments/${item.id}/registrations`),
      })
    }
  }

  list.push({
    id: 'toggle-lang',
    label: t('header.switchLanguage'),
    meta: locale.value === 'ru' ? 'RU → EN' : 'EN → RU',
    action: () => emit('switchLanguage'),
  })

  return list
})

const filteredCommands = computed<PaletteCommand[]>(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return allCommands.value
  return allCommands.value.filter(
    (cmd) =>
      cmd.label.toLowerCase().includes(q) || (cmd.meta && cmd.meta.toLowerCase().includes(q)),
  )
})

watch(searchQuery, () => {
  selectedIndex.value = 0
})

async function open() {
  searchQuery.value = ''
  selectedIndex.value = 0
  isOpen.value = true
  await nextTick()
  paletteInputRef.value?.focus()
}

function close() {
  isOpen.value = false
}

function runCommand(cmd: PaletteCommand | undefined) {
  if (!cmd) return
  close()
  cmd.action()
}

function handleKeydown(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault()
    if (isOpen.value) {
      close()
    } else {
      void open()
    }
    return
  }

  if (!isOpen.value) return

  if (e.key === 'Escape') {
    e.preventDefault()
    close()
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    const total = filteredCommands.value.length
    if (total > 0) {
      selectedIndex.value = (selectedIndex.value + 1) % total
    }
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    const total = filteredCommands.value.length
    if (total > 0) {
      selectedIndex.value = (selectedIndex.value - 1 + total) % total
    }
  } else if (e.key === 'Enter') {
    e.preventDefault()
    runCommand(filteredCommands.value[selectedIndex.value])
  }
}

defineExpose({ open })

onMounted(() => {
  document.addEventListener('keydown', handleKeydown)
})

onUnmounted(() => {
  document.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <Teleport to="body">
    <div v-if="isOpen" class="palette-backdrop" @click.self="close">
      <div class="palette-box" role="dialog" aria-modal="true">
        <div class="palette-input-row">
          <span class="palette-prompt">⌘</span>
          <input
            ref="paletteInputRef"
            v-model="searchQuery"
            type="text"
            class="palette-input"
            :placeholder="$t('header.searchPlaceholder')"
          />
          <kbd class="kbd-hint">ESC</kbd>
        </div>

        <div class="palette-list">
          <div v-if="filteredCommands.length === 0" class="palette-empty">
            {{ $t('header.noResults') }}
          </div>

          <button
            v-for="(cmd, idx) in filteredCommands"
            :key="cmd.id"
            type="button"
            class="palette-item"
            :class="{ selected: idx === selectedIndex, accent: cmd.accent }"
            @mouseenter="selectedIndex = idx"
            @click="runCommand(cmd)"
          >
            <span>{{ cmd.label }}</span>
            <span v-if="cmd.meta" class="palette-meta">{{ cmd.meta }}</span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.palette-backdrop {
  position: fixed;
  inset: 0;
  z-index: 100;
  background: rgba(4, 3, 8, 0.72);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding-top: 14vh;
}

.palette-box {
  width: min(520px, 92vw);
  background: rgba(13, 11, 22, 0.98);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  border-radius: 12px;
  box-shadow: 0 28px 70px rgba(0, 0, 0, 0.8);
  overflow: hidden;
}

.palette-input-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.palette-prompt {
  color: var(--accent-primary);
  font-weight: 700;
  font-size: 15px;
}

.palette-input {
  flex: 1;
  background: transparent;
  border: 0;
  outline: none;
  color: var(--text-primary);
  font-size: 14px;
}

.palette-input::placeholder {
  color: var(--text-muted);
}

.kbd-hint {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  color: var(--accent-secondary);
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 4px;
  padding: 2px 6px;
}

.palette-list {
  max-height: 300px;
  overflow-y: auto;
  padding: 8px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.palette-empty {
  padding: 20px;
  text-align: center;
  font-size: 13px;
  color: var(--text-muted);
}

.palette-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  width: 100%;
  background: transparent;
  border: 1px solid transparent;
  color: var(--text-primary);
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 13px;
  text-align: left;
  cursor: pointer;
  transition: all 0.14s ease;
}

.palette-item.selected {
  background: rgba(var(--accent-primary-rgb), 0.14);
  border-color: rgba(var(--accent-primary-rgb), 0.35);
  color: #fff;
}

.palette-item.accent {
  color: #fb7185;
  font-weight: 600;
}

.palette-meta {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11px;
  color: var(--accent-secondary);
}
</style>
