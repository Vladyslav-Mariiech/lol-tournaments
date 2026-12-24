export type DrafterMode = 'normal' | 'fearless' | 'ironman'
export type DrafterPickMode = 'default' | 'first_selection'
export type DrafterTeamSlot = 'team1' | 'team2'
export type DrafterSide = 'blue' | 'red'
export type DrafterActionType = 'ban' | 'pick'
export type DrafterGameStatus = 'side_select' | 'waiting_ready' | 'in_progress' | 'completed'
export type DrafterSessionStatus = 'lobby' | 'in_progress' | 'completed'
export type ChampionRole = 'top' | 'jungle' | 'mid' | 'adc' | 'support'

export interface DrafterStep {
  index: number
  side: DrafterSide
  team: DrafterTeamSlot
  action: DrafterActionType
  slot: number
}

export interface DrafterGame {
  gameNumber: number
  blueTeam: DrafterTeamSlot
  redTeam: DrafterTeamSlot
  status: DrafterGameStatus
  blueReady: boolean
  redReady: boolean
  stepIndex: number
  turnStartedAt: string | null
  blueBans: (string | null)[]
  redBans: (string | null)[]
  bluePicks: (string | null)[]
  redPicks: (string | null)[]
  blueHover: string | null
  redHover: string | null
  currentStep: DrafterStep | null
  seriesLockedChampions: string[]
  unavailableChampions: string[]
}

export interface DrafterSeatInfo {
  occupied: boolean
  name: string | null
  isMe: boolean
  isBot?: boolean
}

export interface DrafterTournamentMatchMeta {
  id: number
  tournamentId: number | null
  displayOrder: number
  roundNumber: number
  stage: string
  bestOf: number
}

export interface DrafterSession {
  id: number
  slug: string
  team1Name: string
  team2Name: string
  mode: DrafterMode
  pickMode: DrafterPickMode
  gamesCount: number
  turnDurationSeconds: number
  disabledChampions: string[]
  status: DrafterSessionStatus
  myTeam: DrafterTeamSlot | null
  canManage?: boolean
  allowedSeats?: DrafterTeamSlot[]
  isTournamentRestricted?: boolean
  botTeam?: DrafterTeamSlot | null
  hasBot?: boolean
  seats: {
    team1: DrafterSeatInfo
    team2: DrafterSeatInfo
  }
  tournamentMatch: DrafterTournamentMatchMeta | null
  games: DrafterGame[]
  sequence: DrafterStep[]
  updatedAt: string
}

export interface ChampionCatalogItem {
  id: string
  key: number
  name: string
  tags: string[]
  roles: ChampionRole[]
  iconUrl: string
  splashUrl: string
  loadingUrl: string
}
