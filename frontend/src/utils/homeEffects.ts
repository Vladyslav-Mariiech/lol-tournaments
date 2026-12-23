import type { CanopyCursorEffect, CanopyPalette } from '@/components/effects/CanopyParticles.vue'

export interface HomeEffectsSettings {
  palette: CanopyPalette
  showArt: boolean
  overText: boolean
  fly: boolean
  cursorEffect: CanopyCursorEffect
}

export const DEFAULT_HOME_EFFECTS: HomeEffectsSettings = {
  palette: 'crimson',
  showArt: false,
  overText: false,
  fly: false,
  cursorEffect: 'off',
}

const CACHE_KEY = 'nexus_home_effects_v1'
const VALID_PALETTES: CanopyPalette[] = ['crimson', 'lilac']
const VALID_CURSORS: CanopyCursorEffect[] = ['off', 'sakura', 'pollen', 'wind', 'glow']

function normalizeHomeEffects(raw: unknown): HomeEffectsSettings {
  if (!raw || typeof raw !== 'object') {
    return { ...DEFAULT_HOME_EFFECTS }
  }
  const obj = raw as Record<string, unknown>
  const palette = VALID_PALETTES.includes(obj.palette as CanopyPalette)
    ? (obj.palette as CanopyPalette)
    : DEFAULT_HOME_EFFECTS.palette
  const cursorEffect = VALID_CURSORS.includes(obj.cursorEffect as CanopyCursorEffect)
    ? (obj.cursorEffect as CanopyCursorEffect)
    : DEFAULT_HOME_EFFECTS.cursorEffect

  return {
    palette,
    showArt: typeof obj.showArt === 'boolean' ? obj.showArt : DEFAULT_HOME_EFFECTS.showArt,
    overText: typeof obj.overText === 'boolean' ? obj.overText : DEFAULT_HOME_EFFECTS.overText,
    fly: typeof obj.fly === 'boolean' ? obj.fly : DEFAULT_HOME_EFFECTS.fly,
    cursorEffect,
  }
}

export function getCachedHomeEffects(): HomeEffectsSettings {
  try {
    const raw = window.localStorage.getItem(CACHE_KEY)
    if (!raw) return { ...DEFAULT_HOME_EFFECTS }
    return normalizeHomeEffects(JSON.parse(raw))
  } catch {
    return { ...DEFAULT_HOME_EFFECTS }
  }
}

function saveCache(settings: HomeEffectsSettings): void {
  try {
    window.localStorage.setItem(CACHE_KEY, JSON.stringify(settings))
  } catch {
    // ignore storage errors
  }
}

export async function fetchHomeEffects(): Promise<HomeEffectsSettings> {
  try {
    const res = await fetch('/api/site/home-effects', { credentials: 'include' })
    if (!res.ok) return getCachedHomeEffects()
    const normalized = normalizeHomeEffects(await res.json())
    saveCache(normalized)
    return normalized
  } catch {
    return getCachedHomeEffects()
  }
}

export async function updateHomeEffects(
  payload: Partial<HomeEffectsSettings> & { reset?: boolean },
): Promise<HomeEffectsSettings> {
  const res = await fetch('/api/admin/site/home-effects', {
    method: 'PATCH',
    headers: { 'Content-Type': 'application/json' },
    credentials: 'include',
    body: JSON.stringify(payload),
  })
  if (!res.ok) {
    const data = await res.json().catch(() => null)
    throw new Error(data?.error || 'Failed to save home effects')
  }
  const normalized = normalizeHomeEffects(await res.json())
  saveCache(normalized)
  return normalized
}
