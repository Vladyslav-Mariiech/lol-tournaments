export type CheckinStatus = 'pending' | 'confirmed' | 'standby'

export interface CheckinStats {
  total: number
  confirmed: number
  pending: number
  standby: number
}

export interface Tournament {
  id: number
  name: string
  format: string
  status: string
  maxTeams: number
  registeredTeams?: number
  isRegistered?: boolean
  myRegistrationsCount?: number
  ratingAdjustmentDate?: string | null
  draftDate?: string | null
  startDate: string | null
  bannerUrl?: string | null
  rules?: { ru?: string | null; en?: string | null } | null
  canManage?: boolean
}

export interface BriefTournamentStaff {
  id: number
  username: string
  discordUsername?: string | null
  avatarUrl?: string | null
  primaryRiotId?: string | null
}

export interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  profileIconId?: number | null
  summonerLevel?: number | null
  isPrimary: boolean
  isUnlinked: boolean
}

export interface RegistrationEntry {
  selectedAccountId: number | 'new'
  riotId: string
  region: string
  isCaptainWilling: boolean
}

export interface SocialStatLinks {
  opgg: string | null
  leagueOfGraphs: string | null
  dpm: string | null
}

export interface MyRegistration {
  id: number
  riotId?: string
  region?: string
  lolRank: string
  tierSlug?: string
  secondaryAccounts?: { riotId: string; region?: string; lolRank?: string | null }[]
  isCaptainWilling: boolean
  checkinStatus?: CheckinStatus
  checkedInAt?: string | null
  links: SocialStatLinks
  stats?: PlayerRiotStats | null
  registeredAt: string
}

export interface MyTeamSummary {
  teamId: number
  teamName: string
  seedOrder: number
  role: 'captain' | 'player'
  roundNumber?: number
}

export interface TournamentHub extends Tournament {
  registeredTeams: number
  draftLobbyPhase?: string
  checkinStats?: CheckinStats
  checkinOpensAt?: string | null
  checkinDeadline?: string | null
  draftMode: 'budget' | 'free'
  teamBudget: number | null
  isRegistered: boolean
  myRegistrations: MyRegistration[]
  myTeam: MyTeamSummary | null
  canManage?: boolean
  canDelete?: boolean
  createdBy?: BriefTournamentStaff | null
  coOrganizers?: BriefTournamentStaff[]
}

export interface PlayerChampionMastery {
  championId: number
  masteryLevel: number
  masteryPoints: number
}

export interface PlayerQueueStats {
  tier: string
  division: string
  lp: number
  wins: number
  losses: number
  games: number
  winrate: number
  hotStreak: boolean
}

export interface PlayerRiotStats {
  profileIconId?: number
  summonerLevel?: number
  solo?: PlayerQueueStats | null
  flex?: PlayerQueueStats | null
  hotStreak?: boolean
  mainRoles?: string[]
  rolePercentages?: Record<string, number>
  topChampions?: PlayerChampionMastery[]
  totalMasteryScore?: number | null
  recentKda?: number | null
  sampleGames?: number
}

export interface LobbyParticipant {
  stats?: PlayerRiotStats | null
  id: number
  user: {
    id: number
    username: string
    avatar: string | null
    discordId: string
  }
  lolRank: string | null
  isCaptainWilling: boolean
  checkinStatus?: CheckinStatus
  checkedInAt?: string | null
  links: SocialStatLinks
  riotId?: string | null
  region?: string | null
}

export interface DraftTeamMember {
  userId: number | null
  username: string
  riotId?: string
  region?: string
  avatar?: string | null
  avatarUrl?: string | null
  profileBackground?: string | null
  draftCardSkin?: string | null
  isBot?: boolean
  lolRank: string
  tier?: string
  tierSlug?: string
  tierOrder?: number
  secondaryAccounts?: {
    riotId: string
    region: string
    lolRank: string
  }[]
  stats?: PlayerRiotStats | null
  links?: SocialStatLinks
  registrationId?: number | null
  cost: number
  assignedRole?: string | null
  pickNumber?: number
  roundNumber?: number
}

export interface DraftTeamSummary {
  id: number
  name: string
  seedOrder: number
  rollValue: number | null
  tieGroup?: string | null
  isReady?: boolean
  captainCost: number
  picksCost?: number
  totalSpent: number
  remainingBudget?: number | null
  captain: DraftTeamMember
  roster: DraftTeamMember[]
}
