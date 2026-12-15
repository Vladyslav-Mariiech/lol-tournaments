import type { CheckinStatus, PlayerRiotStats } from './tournament'
import type { CanonicalRole } from '@/utils/lolRoles'

export type DraftLobbyPhase =
  | 'assigning_captains'
  | 'checking_ranks'
  | 'rolling_ties'
  | 'ready_check'
  | 'live'

export interface SecondaryAccount {
  riotId: string
  region: string
  lolRank: string
}

export interface PlayerLinks {
  opgg?: string | null
  leagueOfGraphs?: string | null
  dpm?: string | null
}

export interface DraftPlayerSnapshot {
  userId?: number | null
  username: string
  riotId: string
  region?: string
  avatar?: string | null
  avatarUrl?: string | null
  profileBackground?: string | null
  draftCardSkin?: string | null
  isBot?: boolean
  lolRank: string
  tier: string
  tierSlug: string
  tierOrder: number
  secondaryAccounts?: SecondaryAccount[]
  stats?: PlayerRiotStats | null
  links?: PlayerLinks
}

export interface DraftTeamMember extends DraftPlayerSnapshot {
  registrationId: number
  cost: number
  assignedRole?: CanonicalRole
  pickNumber?: number
  roundNumber?: number
}

export interface DraftTeam {
  id: number
  name: string
  seedOrder: number
  rollValue: number | null
  tieGroup?: string | null
  isReady?: boolean
  captainCost: number
  picksCost: number
  totalSpent: number
  remainingBudget: number | null
  captain: DraftTeamMember
  roster: DraftTeamMember[]
}

export interface TimelinePick {
  id: number
  pickNumber: number
  roundNumber: number
  teamId: number
  teamName: string
  seedOrder: number
  pickedPlayer:
    | (DraftPlayerSnapshot & {
        registrationId: number
        cost: number
      })
    | null
}

export interface PoolPlayer extends DraftPlayerSnapshot {
  id: number
  discordId: string
  cost: number
  canAfford: boolean
  isCaptainWilling?: boolean
  checkinStatus?: CheckinStatus
  isBot?: boolean
}

export interface DraftLobbySummary {
  phase: DraftLobbyPhase
  hasUnresolvedTies: boolean
  pendingRollCount: number
  readyCount: number
  totalTeams: number
  allReady: boolean
}

export interface DraftState {
  initialized: boolean
  lobbyPhase?: DraftLobbyPhase
  rollDeadline?: string | null
  lobbySummary?: DraftLobbySummary
  canManage?: boolean
  tournament: {
    id: number
    name: string
    format?: string
    status: string
    draftLobbyPhase?: DraftLobbyPhase
    maxTeams?: number
    bannerUrl?: string | null
    draftMode: 'budget' | 'free'
    teamBudget: number
    rankCosts: Record<string, number>
  }
  poolStats?: {
    totalRegistrations: number
    eligiblePlayers?: number
    confirmedCount?: number
    standbyCount?: number
    pendingCount?: number
    checkinActive?: boolean
    willingCaptains: number
  }
  teams: DraftTeam[]
  picks: TimelinePick[]
  currentPick: {
    id: number
    pickNumber: number
    roundNumber: number
    teamId: number
    teamName: string
    captainUserId: number | null
  } | null
  pool: PoolPlayer[]
  standbyPool?: PoolPlayer[]
}
