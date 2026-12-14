import { createRouter, createWebHistory } from 'vue-router'
import DefaultLayout from '@/layouts/DefaultLayout.vue'
import HomeView from '../views/HomeView.vue'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes: [
    {
      path: '/',
      component: DefaultLayout,
      children: [
        {
          path: '',
          name: 'home',
          component: HomeView,
        },
        {
          path: 'profile',
          name: 'profile',
          component: () => import('@/views/ProfileView.vue'),
          meta: { requiresAuth: true },
        },
        {
          path: 'admin',
          name: 'admin-panel',
          component: () => import('../views/AdminPanelView.vue'),
          meta: { requiresAdmin: true },
        },
        {
          path: 'drafter',
          name: 'champion-drafter-setup',
          component: () => import('@/views/ChampionDrafterSetupView.vue'),
        },
        {
          path: 'drafter/:slug',
          name: 'champion-drafter-room',
          component: () => import('@/views/ChampionDrafterRoomView.vue'),
        },
        {
          path: 'tournaments',
          name: 'tournaments',
          component: () => import('@/views/TournamentsView.vue'),
        },
      ],
    },
    {
      path: '/tournaments/:id',
      component: () => import('@/layouts/TournamentWorkspaceLayout.vue'),
      children: [
        {
          path: '',
          name: 'tournament-detail',
          component: () => import('@/views/TournamentDetailView.vue'),
        },
        {
          path: 'draft',
          name: 'tournament-draft',
          component: () => import('@/views/TournamentDraftView.vue'),
        },
        {
          path: 'bracket',
          name: 'tournament-bracket',
          component: () => import('@/views/TournamentBracketView.vue'),
        },
        {
          path: '/admin/tournaments/:id/registrations',
          name: 'admin-registrations',
          component: () => import('@/views/AdminRegistrationsView.vue'),
          meta: { requiresAuth: true },
        },
      ],
    },
  ],
})

router.beforeEach(async (to) => {
  const authStore = useAuthStore()
  if (!authStore.isInitialized) {
    await authStore.fetchUser()
  }

  if (to.meta.requiresAuth && !authStore.isAuthenticated) {
    return '/'
  }

  if (to.meta.requiresAdmin && !authStore.canManageUsers) {
    return '/'
  }

  return true
})

export default router
