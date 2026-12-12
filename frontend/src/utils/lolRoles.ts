export type CanonicalRole = 'top' | 'jungle' | 'middle' | 'bottom' | 'utility'

export const CANONICAL_ROLES: CanonicalRole[] = [
  'top',
  'jungle',
  'middle',
  'bottom',
  'utility',
]

export const ROLE_ORDER: Record<CanonicalRole, number> = {
  top: 0,
  jungle: 1,
  middle: 2,
  bottom: 3,
  utility: 4,
}

export function normalizeRoleKey(role: string | null | undefined): CanonicalRole | null {
  if (!role) return null
  const r = role.trim().toLowerCase()
  if (r === 'top') return 'top'
  if (r === 'jungle' || r === 'jg') return 'jungle'
  if (r === 'middle' || r === 'mid') return 'middle'
  if (r === 'bottom' || r === 'bot' || r === 'adc') return 'bottom'
  if (r === 'utility' || r === 'support' || r === 'sup') return 'utility'
  return null
}

export function extractPlayerRoles(mainRoles?: string[] | null): CanonicalRole[] {
  if (!Array.isArray(mainRoles)) return []
  const result: CanonicalRole[] = []
  for (const raw of mainRoles) {
    const key = normalizeRoleKey(raw)
    if (key && !result.includes(key)) {
      result.push(key)
    }
    if (result.length >= 2) break
  }
  return result
}

export function getRoleIconUrl(role: CanonicalRole): string {
  return `/ranked/roles/${role}.png`
}

export function getRolePercentage(
  rolePercentages: Record<string, number> | undefined,
  role: CanonicalRole,
): number | null {
  if (!rolePercentages || typeof rolePercentages !== 'object') return null
  const aliases: Record<CanonicalRole, string[]> = {
    top: ['top', 'TOP'],
    jungle: ['jungle', 'JUNGLE', 'jg', 'JG'],
    middle: ['middle', 'MIDDLE', 'mid', 'MID'],
    bottom: ['bottom', 'BOTTOM', 'bot', 'BOT', 'adc', 'ADC'],
    utility: ['utility', 'UTILITY', 'support', 'SUPPORT', 'sup', 'SUP'],
  }
  for (const key of aliases[role]) {
    const val = rolePercentages[key]
    if (typeof val === 'number' && val > 0) {
      return Math.round(val)
    }
  }
  return null
}
