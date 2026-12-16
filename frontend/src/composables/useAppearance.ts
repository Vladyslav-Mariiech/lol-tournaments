import { computed, ref } from 'vue'

export type ThemeId = 'akali-crimson' | 'graphite-ice'

export interface ThemeDefinition {
  id: ThemeId
  name: string
  subtitleRu: string
  subtitleEn: string
  primarySwatch: string
  secondarySwatch: string
  canvasSwatch: string
}

export const AVAILABLE_THEMES: ThemeDefinition[] = [
  {
    id: 'akali-crimson',
    name: 'Akali Crimson',
    subtitleRu: 'Клубный обсидиан и шампань',
    subtitleEn: 'Club obsidian & champagne',
    primarySwatch: '#e11d48',
    secondarySwatch: '#d8c3a5',
    canvasSwatch: '#0b0a12',
  },
  {
    id: 'graphite-ice',
    name: 'Graphite Slate',
    subtitleRu: 'Зимний графит и снежная кромка',
    subtitleEn: 'Winter graphite & snow trim',
    primarySwatch: '#3b82f6',
    secondarySwatch: '#bae6fd',
    canvasSwatch: '#0b0e14',
  },
]

const THEME_STORAGE_KEY = 'lol_tournaments_theme'

function readInitialTheme(): ThemeId {
  if (typeof window === 'undefined') return 'akali-crimson'
  const saved = window.localStorage.getItem(THEME_STORAGE_KEY) as ThemeId | null
  if (saved && AVAILABLE_THEMES.some((t) => t.id === saved)) {
    return saved
  }
  window.localStorage.setItem(THEME_STORAGE_KEY, 'akali-crimson')
  return 'akali-crimson'
}

const activeTheme = ref<ThemeId>(readInitialTheme())

function applyToDocument() {
  if (typeof document === 'undefined') return
  document.documentElement.dataset.theme = activeTheme.value
}

export function initAppearance() {
  applyToDocument()
}

export function useAppearance() {
  const isWinterTheme = computed(() => activeTheme.value === 'graphite-ice')

  function setTheme(id: ThemeId) {
    activeTheme.value = id
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(THEME_STORAGE_KEY, id)
    }
    applyToDocument()
  }

  return {
    themes: AVAILABLE_THEMES,
    activeTheme,
    isWinterTheme,
    setTheme,
  }
}
