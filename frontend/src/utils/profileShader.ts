export type ProfileShaderVariant = 'liquid' | 'silk' | 'aurora' | 'caustics'
export type ProfileShaderQuality = 'high' | 'balanced' | 'eco'

export type ShaderColorTuple = [string, string, string, string]

export interface ProfileShaderConfig {
  enabled: boolean
  variant: ProfileShaderVariant
  preset: string
  colors: ShaderColorTuple
  speed: number
  intensity: number
  quality: ProfileShaderQuality
}

export interface ShaderPreset {
  id: string
  variant: ProfileShaderVariant
  colors: ShaderColorTuple
  speed: number
  intensity: number
}

export const SHADER_VARIANTS: readonly ProfileShaderVariant[] = [
  'liquid',
  'silk',
  'aurora',
  'caustics',
] as const

export const SHADER_QUALITIES: readonly ProfileShaderQuality[] = [
  'high',
  'balanced',
  'eco',
] as const

// Цвета идут снизу вверх: [bottom, lowerMid, upperMid, top]
export const SHADER_PRESETS: readonly ShaderPreset[] = [
  {
    id: 'liquid-sunset',
    variant: 'liquid',
    colors: ['#08070d', '#0c4fe0', '#ff9618', '#ffc8f0'],
    speed: 0.45,
    intensity: 0.72,
  },
  {
    id: 'akali-crimson',
    variant: 'silk',
    colors: ['#07060b', '#2b0d1f', '#8a1c38', '#d8c3a5'],
    speed: 0.35,
    intensity: 0.78,
  },
  {
    id: 'graphite-ice',
    variant: 'aurora',
    colors: ['#07090d', '#132238', '#25568a', '#bae6fd'],
    speed: 0.38,
    intensity: 0.76,
  },
  {
    id: 'deep-abyss',
    variant: 'caustics',
    colors: ['#06070c', '#0e1726', '#1e3a5f', '#6b8ab8'],
    speed: 0.32,
    intensity: 0.7,
  },
  {
    id: 'emerald-mist',
    variant: 'aurora',
    colors: ['#060a09', '#0d2620', '#186350', '#7ddcc0'],
    speed: 0.34,
    intensity: 0.72,
  },
  {
    id: 'amber-ember',
    variant: 'silk',
    colors: ['#08070a', '#26140f', '#7c2d12', '#f2b880'],
    speed: 0.36,
    intensity: 0.75,
  },
] as const

const HEX_COLOR_RE = /^#[0-9a-fA-F]{6}$/

export function getDefaultProfileShader(themeId?: string): ProfileShaderConfig {
  const targetPresetId = themeId === 'graphite-ice' ? 'graphite-ice' : 'akali-crimson'
  const preset = SHADER_PRESETS.find((p) => p.id === targetPresetId) ?? SHADER_PRESETS[0]
  if (!preset) {
    throw new Error('SHADER_PRESETS must not be empty')
  }
  return {
    enabled: true,
    variant: preset.variant,
    preset: preset.id,
    colors: [...preset.colors] as ShaderColorTuple,
    speed: preset.speed,
    intensity: preset.intensity,
    quality: 'balanced',
  }
}

export function normalizeProfileShader(
  raw: unknown,
  themeId?: string,
): ProfileShaderConfig {
  const fallback = getDefaultProfileShader(themeId)
  if (!raw || typeof raw !== 'object') {
    return fallback
  }

  const input = raw as Record<string, unknown>
  const enabled = typeof input.enabled === 'boolean' ? input.enabled : fallback.enabled

  const variant: ProfileShaderVariant = SHADER_VARIANTS.includes(
    input.variant as ProfileShaderVariant,
  )
    ? (input.variant as ProfileShaderVariant)
    : fallback.variant

  const quality: ProfileShaderQuality = SHADER_QUALITIES.includes(
    input.quality as ProfileShaderQuality,
  )
    ? (input.quality as ProfileShaderQuality)
    : fallback.quality

  const allowedPresets = new Set([...SHADER_PRESETS.map((p) => p.id), 'custom', 'off'])
  const preset =
    typeof input.preset === 'string' && allowedPresets.has(input.preset)
      ? input.preset
      : 'custom'

  const rawColors = Array.isArray(input.colors) ? input.colors : []
  const colors: ShaderColorTuple = [
    typeof rawColors[0] === 'string' && HEX_COLOR_RE.test(rawColors[0])
      ? rawColors[0].toLowerCase()
      : fallback.colors[0],
    typeof rawColors[1] === 'string' && HEX_COLOR_RE.test(rawColors[1])
      ? rawColors[1].toLowerCase()
      : fallback.colors[1],
    typeof rawColors[2] === 'string' && HEX_COLOR_RE.test(rawColors[2])
      ? rawColors[2].toLowerCase()
      : fallback.colors[2],
    typeof rawColors[3] === 'string' && HEX_COLOR_RE.test(rawColors[3])
      ? rawColors[3].toLowerCase()
      : fallback.colors[3],
  ]

  const speed = clampNumber(input.speed, 0, 1.5, fallback.speed)
  const intensity = clampNumber(input.intensity, 0.2, 1.0, fallback.intensity)

  return { enabled, variant, preset, colors, speed, intensity, quality }
}

export function hexToRgbVec3(hex: string): [number, number, number] {
  const clean = HEX_COLOR_RE.test(hex) ? hex.slice(1) : '0b0a12'
  const r = parseInt(clean.slice(0, 2), 16) / 255
  const g = parseInt(clean.slice(2, 4), 16) / 255
  const b = parseInt(clean.slice(4, 6), 16) / 255
  return [r, g, b]
}

export function buildCssGradientFallback(
  colors: ShaderColorTuple,
  intensity: number,
): string {
  const alpha = Math.max(0.25, Math.min(1, intensity))
  const c0 = hexToRgba(colors[0], alpha)
  const c1 = hexToRgba(colors[1], alpha)
  const c2 = hexToRgba(colors[2], alpha)
  const c3 = hexToRgba(colors[3], alpha)
  return `linear-gradient(to top, ${c0} 0%, ${c1} 34%, ${c2} 66%, ${c3} 100%)`
}

function hexToRgba(hex: string, alpha: number): string {
  const [r, g, b] = hexToRgbVec3(hex)
  return `rgba(${Math.round(r * 255)}, ${Math.round(g * 255)}, ${Math.round(b * 255)}, ${alpha.toFixed(2)})`
}

function clampNumber(value: unknown, min: number, max: number, fallback: number): number {
  const n = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(n)) return fallback
  return Math.max(min, Math.min(max, n))
}
