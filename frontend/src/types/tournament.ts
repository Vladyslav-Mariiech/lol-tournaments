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
}

export interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

export interface RegistrationEntry {
  selectedAccountId: number | 'new'
  riotId: string
  region: string
  isCaptainWilling: boolean
}
