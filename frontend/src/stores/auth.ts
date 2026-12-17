import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import type { ChampionTierRow, ChampionTierListBuild } from '@/utils/tierList'
import type { ProfileShaderConfig } from '@/utils/profileShader'

export type { ChampionTierRow, ChampionTierListBuild }
export type ProfileGlassOpacity = 'transparent' | 'standard' | 'solid'
export type DraftAvatarMode = 'discord' | 'lol_icon'

export interface User {
  id: number
  discordId: string
  username: string
  discordUsername?: string | null
  avatar: string | null
  roles: string[]
  profileShader?: ProfileShaderConfig | null
  profileGlassOpacity?: ProfileGlassOpacity
  draftAvatarMode?: DraftAvatarMode
  draftCardSkin?: string | null
  preferredRoles: string[]
  championTierList?: ChampionTierListBuild[] | ChampionTierRow[]
  bio: string | null
  createdAt?: string | null
}

export interface RankedQueueStats {
  tier: string
  division: string
  lp: number
  wins: number
  losses: number
  games: number
  winrate: number
  hotStreak: boolean
}

export interface TopChampionMastery {
  championId: number
  masteryLevel: number
  masteryPoints: number
}

export interface AccountStatsJson {
  profileIconId?: number
  summonerLevel?: number
  solo?: RankedQueueStats | null
  flex?: RankedQueueStats | null
  hotStreak?: boolean
  mainRoles?: string[]
  rolePercentages?: Record<string, number>
  topChampions?: TopChampionMastery[]
  totalMasteryScore?: number | null
  recentKda?: number | null
  sampleGames?: number
}

export interface LolAccount {
  id: number
  riotId: string
  gameName?: string
  tagLine?: string
  region: string
  lolRank: string | null
  tierSlug?: string
  isPrimary: boolean
  isUnlinked: boolean
  statsJson?: AccountStatsJson | null
  statsUpdatedAt?: string | null
  createdAt?: string | null
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const accounts = ref<LolAccount[]>([])
  const accountsLoaded = ref<boolean>(false)
  const isAuthenticated = ref<boolean>(false)
  const isDev = ref<boolean>(import.meta.env.DEV)
  const permissions = ref<{
    canCreateTournament?: boolean
    canManageUsers?: boolean
    isAdmin?: boolean
    isOwner?: boolean
  }>({})
  const isLoading = ref<boolean>(true)
  const isInitialized = ref<boolean>(false)

  let fetchPromise: Promise<void> | null = null
  let fetchAccountsPromise: Promise<LolAccount[]> | null = null

  const avatarUrl = computed(() => {
    if (!user.value || !user.value.avatar) {
      return 'https://cdn.discordapp.com/embed/avatars/0.png'
    }
    return `https://cdn.discordapp.com/avatars/${user.value.discordId}/${user.value.avatar}.png`
  })

  const isOwner = computed(() => {
    return permissions.value.isOwner ?? user.value?.roles.includes('ROLE_OWNER') ?? false
  })

  const isAdmin = computed(() => {
    return (
      permissions.value.isAdmin ??
      Boolean(
        user.value?.roles.includes('ROLE_ADMIN') ||
          user.value?.roles.includes('ROLE_OWNER'),
      )
    )
  })

  const isOrganizer = computed(() => {
    return (
      permissions.value.canCreateTournament ??
      Boolean(
        user.value?.roles.includes('ROLE_ORGANIZER') ||
          user.value?.roles.includes('ROLE_ADMIN') ||
          user.value?.roles.includes('ROLE_OWNER'),
      )
    )
  })

  const canCreateTournament = computed(() => isOrganizer.value)
  const canManageUsers = computed(() => permissions.value.canManageUsers ?? isAdmin.value)

  const primaryAccount = computed<LolAccount | null>(() => {
    return accounts.value.find((a) => a.isPrimary) || accounts.value[0] || null
  })

  async function fetchAccounts(force = false): Promise<LolAccount[]> {
    if (!isAuthenticated.value) {
      accounts.value = []
      accountsLoaded.value = false
      return []
    }

    if (accountsLoaded.value && !force) {
      return accounts.value
    }

    if (fetchAccountsPromise) {
      return fetchAccountsPromise
    }

    fetchAccountsPromise = (async () => {
      try {
        const res = await fetch('/api/user/accounts', { credentials: 'include' })
        if (res.ok) {
          const data = await res.json()
          const list = Array.isArray(data.accounts) ? data.accounts : []
          accounts.value = list.filter((a: LolAccount) => !a.isUnlinked)
          accountsLoaded.value = true
        }
      } catch (e) {
        console.error('Ошибка загрузки Riot-аккаунтов:', e)
      } finally {
        fetchAccountsPromise = null
      }
      return accounts.value
    })()

    return fetchAccountsPromise
  }

  async function fetchUser() {
    if (fetchPromise) {
      return fetchPromise
    }

    isLoading.value = true
    fetchPromise = (async () => {
      try {
        const response = await fetch('/api/auth/me', {
          credentials: 'include',
        })

        if (response.ok) {
          const data = await response.json()
          if (typeof data.isDev === 'boolean') {
            isDev.value = data.isDev
          }
          if (data.authenticated) {
            user.value = data.user
            permissions.value = data.permissions ?? {}
            isAuthenticated.value = true
            void fetchAccounts()
          } else {
            user.value = null
            permissions.value = {}
            accounts.value = []
            accountsLoaded.value = false
            isAuthenticated.value = false
          }
        } else {
          user.value = null
          permissions.value = {}
          accounts.value = []
          accountsLoaded.value = false
          isAuthenticated.value = false
        }
      } catch (e) {
        console.error('Не удалось загрузить данные сессии:', e)
        user.value = null
        accounts.value = []
        accountsLoaded.value = false
        isAuthenticated.value = false
      } finally {
        isLoading.value = false
        isInitialized.value = true
        fetchPromise = null
      }
    })()

    return fetchPromise
  }

  function login() {
    window.location.href = '/api/auth/discord'
  }

  function logout() {
    user.value = null
    permissions.value = {}
    accounts.value = []
    accountsLoaded.value = false
    isAuthenticated.value = false
    window.location.href = '/api/auth/logout'
  }

  return {
    user,
    accounts,
    accountsLoaded,
    primaryAccount,
    isAuthenticated,
    isDev,
    isLoading,
    isInitialized,
    isOwner,
    isAdmin,
    isOrganizer,
    canCreateTournament,
    canManageUsers,
    avatarUrl,
    fetchUser,
    fetchAccounts,
    login,
    logout,
  }
})
