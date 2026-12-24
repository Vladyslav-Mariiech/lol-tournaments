<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import TournamentCard from '@/components/tournaments/TournamentCard.vue'
import TournamentCreateModal from '@/components/tournaments/TournamentCreateModal.vue'
import TournamentRegisterModal from '@/components/tournaments/TournamentRegisterModal.vue'
import type { Tournament } from '@/types/tournament'

const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const route = useRoute()
const router = useRouter()
const { t } = useI18n({ useScope: 'global' })

const tournaments = computed(() => workspaceStore.tournamentsList)
const userAccounts = computed(() => authStore.accounts)
const activeFormatFilter = ref<'ALL' | '5v5' | '1v1'>('ALL')
const activeStatusFilter = ref<'ALL' | 'ACTIVE' | 'COMPLETED'>('ALL')

const showCreateModal = ref(false)
const registerTarget = ref<Tournament | null>(null)

const statusCounts = computed(() => {
  let active = 0
  let completed = 0
  for (const item of tournaments.value) {
    if (['completed', 'cancelled'].includes(item.status)) completed++
    else active++
  }
  return { ALL: tournaments.value.length, ACTIVE: active, COMPLETED: completed }
})

const filteredTournaments = computed(() =>
  tournaments.value.filter((item) => {
    if (activeFormatFilter.value !== 'ALL' && item.format !== activeFormatFilter.value) {
      return false
    }
    const isClosed = ['completed', 'cancelled'].includes(item.status)
    if (activeStatusFilter.value === 'ACTIVE') return !isClosed
    if (activeStatusFilter.value === 'COMPLETED') return isClosed
    return true
  }),
)

async function handleOpenRegister(tournament: Tournament) {
  await authStore.fetchAccounts()
  registerTarget.value = tournament
}

async function handleRegistered() {
  await Promise.all([
    workspaceStore.fetchTournamentsList(true),
    authStore.fetchAccounts(),
  ])
}

onMounted(async () => {
  if (!authStore.isInitialized && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await Promise.all([
    workspaceStore.fetchTournamentsList(workspaceStore.tournamentsListLoaded),
    authStore.fetchAccounts(),
  ])

  if (route.query.create === '1' && authStore.canCreateTournament) {
    showCreateModal.value = true
    void router.replace({ path: '/tournaments' })
  }
})
</script>

<template>
  <div class="tournaments-page">
    <main class="tournaments-container">
      <div class="page-top-bar">
        <div>
          <span class="eyebrow">{{ t('tournaments.eyebrow') }}</span>
          <h1>{{ t('tournaments.title') }}</h1>
        </div>

        <button
          v-if="authStore.canCreateTournament"
          type="button"
          class="crimson-btn"
          @click="showCreateModal = true"
        >
          {{ t('header.createTournament') }}
        </button>
      </div>

      <div class="filter-bar">
        <div class="status-tabs">
          <button
            v-for="st in ['ALL', 'ACTIVE', 'COMPLETED'] as const"
            :key="st"
            type="button"
            class="status-tab"
            :class="{ active: activeStatusFilter === st }"
            @click="activeStatusFilter = st"
          >
            <span>{{ t(`tournaments.statusFilter.${st}`) }}</span>
            <span class="tab-count">{{ statusCounts[st] }}</span>
          </button>
        </div>

        <div class="format-switch">
          <button
            v-for="fmt in ['ALL', '5v5', '1v1'] as const"
            :key="fmt"
            type="button"
            class="format-btn"
            :class="{ active: activeFormatFilter === fmt }"
            @click="activeFormatFilter = fmt"
          >
            {{ fmt === 'ALL' ? t('tournaments.allFormats') : fmt }}
          </button>
        </div>
      </div>

      <div v-if="workspaceStore.tournamentsListLoaded && filteredTournaments.length === 0" class="empty-glass">
        <p class="eyebrow">{{ t('tournaments.emptyEyebrow') }}</p>
        <h3>{{ t('tournaments.emptyTitle') }}</h3>
        <p>{{ t('tournaments.emptyDesc') }}</p>
      </div>

      <div v-else class="tournaments-grid">
        <TournamentCard
          v-for="item in filteredTournaments"
          :key="item.id"
          :tournament="item"
          :is-authenticated="authStore.isAuthenticated"
          :is-admin="Boolean(item.canManage)"
          @register="handleOpenRegister"
          @login="authStore.login"
        />
      </div>
    </main>

    <TournamentCreateModal
      :show="showCreateModal"
      @close="showCreateModal = false"
      @created="workspaceStore.fetchTournamentsList(true)"
    />

    <TournamentRegisterModal
      :tournament="registerTarget"
      :user-accounts="userAccounts"
      @close="registerTarget = null"
      @registered="handleRegistered"
    />
  </div>
</template>

<style scoped>
.tournaments-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background:
    radial-gradient(ellipse 75% 42% at 50% 0%, rgba(var(--accent-primary-rgb), 0.08) 0%, transparent 65%),
    var(--bg-canvas, var(--bg-canvas));
  color: var(--text-primary);
}

.tournaments-container {
  width: 94%;
  max-width: 1680px;
  margin: 0 auto;
  padding: 56px 0 80px;
}

.eyebrow {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.24em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.page-top-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 20px;
  margin-bottom: 24px;
}

.page-top-bar h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(32px, 3vw, 44px);
  font-weight: 400;
  margin: 6px 0 0;
  color: var(--text-primary);
}

.crimson-btn {
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 11px 22px;
  border-radius: 5px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  cursor: pointer;
  box-shadow: 0 6px 22px rgba(var(--accent-primary-rgb), 0.35);
}

.filter-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  border-bottom: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  margin-bottom: 28px;
}

.status-tabs {
  display: flex;
  gap: 18px;
}

.status-tab {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  background: transparent;
  border: 0;
  border-bottom: 2px solid transparent;
  color: var(--text-muted, #9d96ae);
  font-size: 13px;
  font-weight: 600;
  padding: 10px 2px;
  margin-bottom: -1px;
  cursor: pointer;
  transition:
    color 0.18s ease,
    border-color 0.18s ease;
}

.status-tab:hover {
  color: var(--text-primary);
}

.status-tab.active {
  color: var(--text-primary);
  border-bottom-color: var(--accent-primary);
}

.tab-count {
  font-size: 11px;
  padding: 1px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.07);
  color: var(--accent-secondary);
}

.format-switch {
  display: flex;
  gap: 6px;
  padding-bottom: 8px;
}

.format-btn {
  background: transparent;
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  color: var(--text-secondary, #c5bfd4);
  font-size: 11.5px;
  font-weight: 600;
  padding: 5px 12px;
  border-radius: 5px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.format-btn:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.22);
}

.format-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border-color: rgba(var(--accent-secondary-rgb), 0.48);
  color: #f5e6cf;
}

.tournaments-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(480px, 1fr));
  gap: 18px;
}

.empty-glass {
  background: var(--bg-surface-1, #12101d);
  border: 1px dashed rgba(255, 255, 255, 0.14);
  border-radius: 12px;
  padding: 60px 24px;
  text-align: center;
}

@media (max-width: 520px) {
  .tournaments-grid {
    grid-template-columns: 1fr;
  }
}
</style>
