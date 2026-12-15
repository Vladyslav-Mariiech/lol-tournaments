import { ref } from 'vue'

export type ThemeId = 'akali-crimson' | 'hextech-gold' | 'graphite-ice' | 'snowdown-frost'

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
    id: 'hextech-gold',
    name: 'Hextech & Gold',
    subtitleRu: 'Клиент LoL, бирюза и золото',
    subtitleEn: 'LoL client teal & gold',
    primarySwatch: '#0ac8b9',
    secondarySwatch: '#c8aa6e',
    canvasSwatch: '#080e1a',
  },
  {
    id: 'graphite-ice',
    name: 'Graphite Slate',
    subtitleRu: 'Чистый графит без фиолетового',
    subtitleEn: 'Neutral esports graphite',
    primarySwatch: '#3b82f6',
    secondarySwatch: '#cbd5e1',
    canvasSwatch: '#0b0e14',
  },
  {
    id: 'snowdown-frost',
    name: "Snowdown '26",
    subtitleRu: 'Зимний сплит, лёд и серебро',
    subtitleEn: 'Winter split frost & ice',
    primarySwatch: '#38bdf8',
    secondarySwatch: '#bae6fd',
    canvasSwatch: '#08101e',
  },
]

const THEME_STORAGE_KEY = 'lol_tournaments_theme'
const WINTER_STORAGE_KEY = 'lol_tournaments_winter'

function readInitialTheme(): ThemeId {
  if (typeof window === 'undefined') return 'akali-crimson'
  const saved = window.localStorage.getItem(THEME_STORAGE_KEY) as ThemeId | null
  if (saved && AVAILABLE_THEMES.some((t) => t.id === saved)) {
    return saved
  }
  return 'akali-crimson'
}

function readInitialWinter(): boolean {
  if (typeof window === 'undefined') return false
  return window.localStorage.getItem(WINTER_STORAGE_KEY) === '1'
}

const activeTheme = ref<ThemeId>(readInitialTheme())
const isWinterMode = ref<boolean>(readInitialWinter())

function applyToDocument() {
  if (typeof document === 'undefined') return
  document.documentElement.dataset.theme = activeTheme.value
  if (isWinterMode.value) {
    document.documentElement.dataset.season = 'winter'
  } else {
    delete document.documentElement.dataset.season
  }
}

export function initAppearance() {
  applyToDocument()
}

export function useAppearance() {
  function setTheme(id: ThemeId) {
    activeTheme.value = id
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(THEME_STORAGE_KEY, id)
    }
    if (id === 'snowdown-frost' && !isWinterMode.value) {
      setWinterMode(true)
      return
    }
    applyToDocument()
  }

  function setWinterMode(enabled: boolean) {
    isWinterMode.value = enabled
    if (typeof window !== 'undefined') {
      window.localStorage.setItem(WINTER_STORAGE_KEY, enabled ? '1' : '0')
    }
    applyToDocument()
  }

  function toggleWinterMode() {
    setWinterMode(!isWinterMode.value)
  }

  return {
    themes: AVAILABLE_THEMES,
    activeTheme,
    isWinterMode,
    setTheme,
    setWinterMode,
    toggleWinterMode,
  }
}
