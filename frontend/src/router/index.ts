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
          meta: { requiresAuth: true, titleKey: 'pageTitles.profile' },
        },
        {
          path: 'admin',
          name: 'admin-panel',
          component: () => import('../views/AdminPanelView.vue'),
          meta: { requiresAdmin: true, titleKey: 'pageTitles.admin' },
        },
        {
          path: 'drafter',
          name: 'champion-drafter-setup',
          component: () => import('@/views/ChampionDrafterSetupView.vue'),
          meta: { titleKey: 'pageTitles.drafter' },
        },
        {
          path: 'drafter/:slug',
          name: 'champion-drafter-room',
          component: () => import('@/views/ChampionDrafterRoomView.vue'),
          meta: { titleKey: 'pageTitles.drafterRoom' },
        },
        {
          path: 'tournaments',
          name: 'tournaments',
          component: () => import('@/views/TournamentsView.vue'),
          meta: { titleKey: 'pageTitles.tournaments' },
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
          meta: { titleKey: 'pageTitles.tournament' },
        },
        {
          path: 'draft',
          name: 'tournament-draft',
          component: () => import('@/views/TournamentDraftView.vue'),
          meta: { titleKey: 'pageTitles.tournamentDraft' },
        },
        {
          path: 'bracket',
          name: 'tournament-bracket',
          component: () => import('@/views/TournamentBracketView.vue'),
          meta: { titleKey: 'pageTitles.tournamentBracket' },
        },
        {
          path: '/admin/tournaments/:id/registrations',
          name: 'admin-registrations',
          component: () => import('@/views/AdminRegistrationsView.vue'),
          meta: { requiresAuth: true, titleKey: 'pageTitles.adminRegistrations' },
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
