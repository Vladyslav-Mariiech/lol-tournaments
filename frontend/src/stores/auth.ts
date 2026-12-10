import { defineStore } from 'pinia'
import { ref, computed } from 'vue'

export interface User {
  id: number
  discordId: string
  username: string
  avatar: string | null
  roles: string[]
}

export interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const accounts = ref<LolAccount[]>([])
  const accountsLoaded = ref<boolean>(false)
  const isAuthenticated = ref<boolean>(false)
  const isLoading = ref<boolean>(true)
  const isInitialized = ref<boolean>(false)

  let fetchPromise: Promise<void> | null = null
  let fetchAccountsPromise: Promise<LolAccount[]> | null = null

  // Динамическая ссылка на аватар пользователя в Discord CDN
  const avatarUrl = computed(() => {
    if (!user.value || !user.value.avatar) {
      return 'https://cdn.discordapp.com/embed/avatars/0.png'
    }
    return `https://cdn.discordapp.com/avatars/${user.value.discordId}/${user.value.avatar}.png`
  })

  const isAdmin = computed(() => {
    return user.value?.roles.includes('ROLE_ADMIN') ?? false
  })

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

  // Проверка сессии при загрузке приложения (с защитой от дублирующих запросов)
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
          if (data.authenticated) {
            user.value = data.user
            isAuthenticated.value = true
            void fetchAccounts()
          } else {
            user.value = null
            accounts.value = []
            accountsLoaded.value = false
            isAuthenticated.value = false
          }
        } else {
          user.value = null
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
    isLoading,
    isInitialized,
    isAdmin,
    avatarUrl,
    fetchUser,
    fetchAccounts,
    login,
    logout,
  }
})
