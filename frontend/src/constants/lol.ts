export const LOL_TIERS = [
  'Unranked',
  'Iron',
  'Bronze',
  'Silver',
  'Gold',
  'Platinum',
  'Emerald',
  'Diamond',
  'Master',
  'Grandmaster',
  'Challenger',
] as const

export type LolTier = (typeof LOL_TIERS)[number]

export const LOL_RANK_OPTIONS: readonly string[] = LOL_TIERS

export const LOL_TIER_SCORE: Record<string, number> = {
  Iron: 1,
  Bronze: 2,
  Silver: 3,
  Gold: 4,
  Platinum: 5,
  Emerald: 6,
  Diamond: 7,
  Master: 8,
  Grandmaster: 9,
  Challenger: 10,
}

export const LOL_SCORE_TO_TIER: readonly string[] = LOL_TIERS

export const LOL_ROLES = ['TOP', 'JUNGLE', 'MIDDLE', 'BOTTOM', 'UTILITY'] as const
export type LolRole = (typeof LOL_ROLES)[number]

export const LOL_ROLE_ICONS: Record<LolRole, string> = {
  TOP: '/ranked/roles/top.png',
  JUNGLE: '/ranked/roles/jungle.png',
  MIDDLE: '/ranked/roles/middle.png',
  BOTTOM: '/ranked/roles/bottom.png',
  UTILITY: '/ranked/roles/utility.png',
}

export function normalizeLolRole(rawRole: string | null | undefined): LolRole | null {
  if (!rawRole) return null
  const r = rawRole.trim().toUpperCase()
  if (r === 'TOP') return 'TOP'
  if (r === 'JUNGLE' || r === 'JNG') return 'JUNGLE'
  if (r === 'MIDDLE' || r === 'MID') return 'MIDDLE'
  if (r === 'BOTTOM' || r === 'BOT' || r === 'ADC') return 'BOTTOM'
  if (r === 'UTILITY' || r === 'SUPPORT' || r === 'SUP') return 'UTILITY'
  return null
}

export function extractLolTier(rawRank: string | null | undefined): string {
  if (!rawRank) return 'Unranked'
  const cleaned = rawRank.replace(/\s*\([^)]*\)/g, '').replace(/\s*\[[A-Z0-9]+\]/gi, '').trim()
  const firstWord = cleaned.split(/\s+/)[0] ?? ''
  if (!firstWord) return 'Unranked'
  const normalized = firstWord.charAt(0).toUpperCase() + firstWord.slice(1).toLowerCase()
  return LOL_TIERS.includes(normalized as LolTier) ? normalized : 'Unranked'
}
