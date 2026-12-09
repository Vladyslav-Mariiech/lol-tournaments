import { defineStore } from 'pinia'
import { ref, computed } from 'vue'

export interface User {
  id: number
  discordId: string
  username: string
  avatar: string | null
  roles: string[]
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const isAuthenticated = ref<boolean>(false)
  const isLoading = ref<boolean>(true)
  const isInitialized = ref<boolean>(false)
  let fetchPromise: Promise<void> | null = null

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
          } else {
            user.value = null
            isAuthenticated.value = false
          }
        } else {
          user.value = null
          isAuthenticated.value = false
        }
      } catch (e) {
        console.error('Не удалось загрузить данные сессии:', e)
        user.value = null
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
    isAuthenticated.value = false
    window.location.href = '/api/auth/logout'
  }

  return {
    user,
    isAuthenticated,
    isLoading,
    isInitialized,
    isAdmin,
    avatarUrl,
    fetchUser,
    login,
    logout,
  }
})
