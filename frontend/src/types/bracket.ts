export type BracketFormat = 'single_elimination' | 'double_elimination'
export type SeedingMode = 'roster_strength' | 'draft_order' | 'random' | 'manual'
export type MatchStage = 'winners' | 'losers' | 'grand_final' | 'third_place'
export type MatchStatus = 'pending' | 'ready' | 'completed' | 'bye'

export interface BracketMember {
  registrationId: number
  userId: number | null
  username: string
  riotId: string | null
  region: string | null
  lolRank: string | null
  tierSlug: string
  tierOrder: number
  avatarUrl: string | null
  cost: number
  isCaptain: boolean
}

export interface BracketTeamCard {
  id: number
  seed?: number
  name: string
  draftSeedOrder: number
  captainCost: number
  totalCost: number
  avgTierOrder: number
  captain: BracketMember | null
  roster: BracketMember[]
}

export interface BracketMatchDrafterGame {
  gameNumber: number
  blueTeam: 'team1' | 'team2'
  redTeam: 'team1' | 'team2'
  status: 'side_select' | 'waiting_ready' | 'in_progress' | 'completed'
  blueBans: (string | null)[]
  redBans: (string | null)[]
  bluePicks: (string | null)[]
  redPicks: (string | null)[]
}

export interface BracketMatchDrafterSummary {
  slug: string
  mode: 'normal' | 'fearless' | 'ironman'
  status: 'lobby' | 'in_progress' | 'completed'
  gamesCount: number
  games: BracketMatchDrafterGame[]
}

export interface BracketMatch {
  id: number
  stage: MatchStage
  roundNumber: number
  matchNumber: number
  displayOrder: number
  bestOf: 1 | 3 | 5
  status: MatchStatus
  isBye: boolean
  byeSlotA: boolean
  byeSlotB: boolean
  seedA: number | null
  seedB: number | null
  scoreA: number
  scoreB: number
  teamA: BracketTeamCard | null
  teamB: BracketTeamCard | null
  winnerId: number | null
  nextWinnerMatchId: number | null
  nextWinnerSlot: 'A' | 'B' | null
  nextLoserMatchId: number | null
  nextLoserSlot: 'A' | 'B' | null
  completedAt: string | null
  drafter: BracketMatchDrafterSummary | null
}

export interface BracketSummary {
  id: number
  format: BracketFormat
  thirdPlaceMatch: boolean
  seedingMode: SeedingMode
  status: 'seeding' | 'active' | 'completed'
  champion: BracketTeamCard | null
  runnerUp: BracketTeamCard | null
  thirdPlace: BracketTeamCard | null
}

export interface BracketState {
  canManage?: boolean
  tournament: Record<string, any>
  draftReady: boolean
  hasTeams: boolean
  bracket: (BracketSummary & Record<string, any>) | null
  seededTeams: BracketTeamCard[]
  matches: BracketMatch[]
  [key: string]: any
}
}

export interface BracketState {
  tournament: {
    id: number
    name: string
    status: string
    format: string
    draftMode: 'budget' | 'free'
    teamBudget: number
  }
  draftReady: boolean
  hasTeams: boolean
  bracket: BracketSummary | null
  seededTeams: BracketTeamCard[]
  matches: BracketMatch[]
}
