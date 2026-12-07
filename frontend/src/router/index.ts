import { createRouter, createWebHistory } from 'vue-router'
import HomeView from '../views/HomeView.vue'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      name: 'home',
      component: HomeView,
    },
    {
      path: '/admin',
      name: 'admin-panel',
      component: () => import('../views/AdminPanelView.vue'),
      meta: { requiresAdmin: true },
    },
    {
      path: '/admin/tournaments/:id/registrations',
      name: 'admin-registrations',
      component: () => import('../views/AdminRegistrationsView.vue'),
      meta: { requiresAdmin: true },
    },
    {
      path: '/tournaments',
      name: 'tournaments',
      component: () => import('@/views/TournamentsView.vue'),
    },
    {
      path: '/tournaments/:id/draft',
      name: 'tournament-draft',
      component: () => import('@/views/TournamentDraftView.vue'),
    },
    {
      path: '/tournaments/:id',
      name: 'tournament-detail',
      component: () => import('@/views/TournamentDetailView.vue'),
    },
  ],
})

router.beforeEach(async (to) => {
  if (!to.meta.requiresAdmin) return true

  const authStore = useAuthStore()
  if (authStore.isLoading && !authStore.user) {
    await authStore.fetchUser()
  }

  if (!authStore.isAdmin) {
    return '/'
  }

  return true
})

export default router
