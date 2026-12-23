<script setup lang="ts">
import { ref, computed, onMounted, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import { resolveApiError } from '@/utils/apiError'
import AdminTournamentModal, { type AdminTournamentItem } from '@/components/admin/AdminTournamentModal.vue'
import type { CanopyCursorEffect, CanopyPalette } from '@/components/effects/CanopyParticles.vue'
import {
  DEFAULT_HOME_EFFECTS,
  fetchHomeEffects,
  updateHomeEffects,
  type HomeEffectsSettings,
} from '@/utils/homeEffects'

type AdminTab = 'tournaments' | 'users' | 'audit' | 'appearance'
type AuditCategory = 'all' | 'tournaments' | 'roles' | 'accounts'
type UserPrimaryRole = 'ROLE_OWNER' | 'ROLE_ADMIN' | 'ROLE_ORGANIZER' | 'ROLE_USER'

interface OverviewStats {
  tournamentsTotal: number
  tournamentsActive: number
  usersTotal: number
  usersReal: number
  adminsCount: number
  organizersCount?: number
  registrationsTotal: number
}

type AdminTournament = AdminTournamentItem

interface UserRiotAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
}

interface AdminUser {
  id: number
  discordId: string
  username: string
  avatarUrl: string | null
  roles: string[]
  primaryRole?: UserPrimaryRole
  isOwner?: boolean
  isAdmin: boolean
  isOrganizer?: boolean
  isBot: boolean
  registrationsCount: number
  accounts: UserRiotAccount[]
  createdAt: string | null
}

interface AuditLogEntry {
  id: number
  action: string
  details: Record<string, unknown> | null
  actor: {
    id: number | null
    username: string | null
  }
  createdAt: string | null
}

const router = useRouter()
const authStore = useAuthStore()
const notifications = useNotificationsStore()
const { t, te } = useI18n({ useScope: 'global' })

const activeTab = ref<AdminTab>('tournaments')
const auditCategory = ref<AuditCategory>('all')
const overview = ref<OverviewStats | null>(null)
const tournaments = ref<AdminTournament[]>([])
const users = ref<AdminUser[]>([])
const auditLogs = ref<AuditLogEntry[]>([])

const isLoading = ref(false)

// Users filter
const userSearch = ref('')
const hideBots = ref(true)
let searchTimer: number | null = null

// Tournament modal (create / edit)
const showTournamentModal = ref(false)
const editingTournament = ref<AdminTournament | null>(null)

// Delete confirmation modal
const deleteTarget = ref<AdminTournament | null>(null)
const isDeletingTournament = ref(false)

// Home appearance settings (OWNER only)
const homeEffects = ref<HomeEffectsSettings>({ ...DEFAULT_HOME_EFFECTS })
const isLoadingEffects = ref(false)
const isSavingEffects = ref(false)

const CURSOR_EFFECT_OPTIONS: Array<{ value: CanopyCursorEffect; label: string }> = [
  { value: 'off', label: 'Выкл' },
  { value: 'sakura', label: 'Сакура' },
  { value: 'pollen', label: 'Пыльца' },
  { value: 'wind', label: 'Ветер' },
  { value: 'glow', label: 'Свечение' },
]

const PALETTE_OPTIONS: Array<{ value: CanopyPalette; label: string }> = [
  { value: 'crimson', label: 'Crimson' },
  { value: 'lilac', label: 'Lilac' },
]

async function fetchAppearanceSettings() {
  isLoadingEffects.value = true
  try {
    homeEffects.value = await fetchHomeEffects()
  } finally {
    isLoadingEffects.value = false
  }
}

async function saveAppearanceSettings() {
  isSavingEffects.value = true
  try {
    homeEffects.value = await updateHomeEffects(homeEffects.value)
    showToast('success', 'Оформление главной обновлено для всех пользователей')
  } catch (e) {
    showToast('error', e instanceof Error ? e.message : t('adminPanel.errors.saveFailed'))
  } finally {
    isSavingEffects.value = false
  }
}

async function resetAppearanceSettings() {
  isSavingEffects.value = true
  try {
    homeEffects.value = await updateHomeEffects({ reset: true })
    showToast('success', 'Настройки главной сброшены на дефолт')
  } catch (e) {
    showToast('error', e instanceof Error ? e.message : t('adminPanel.errors.saveFailed'))
  } finally {
    isSavingEffects.value = false
  }
}

function showToast(type: 'success' | 'error', text: string) {
  if (type === 'success') notifications.success(text)
  else notifications.error(text)
}

async function fetchOverview() {
  try {
    const res = await fetch('/api/admin/overview', { credentials: 'include' })
    if (res.ok) {
      overview.value = await res.json()
    }
  } catch (e) {
    console.error('Failed to load overview:', e)
  }
}

async function fetchTournaments(silent = false) {
  const showSkeleton = !silent && tournaments.value.length === 0
  if (showSkeleton) isLoading.value = true
  try {
    const res = await fetch('/api/admin/tournaments', { credentials: 'include' })
    if (res.ok) {
      tournaments.value = await res.json()
    } else if (!silent) {
      showToast('error', t('adminPanel.errors.loadFailed'))
    }
  } catch {
    if (!silent) showToast('error', t('adminPanel.errors.networkError'))
  } finally {
    if (showSkeleton) isLoading.value = false
  }
}

async function fetchUsers(silent = false) {
  const showSkeleton = !silent && users.value.length === 0
  if (showSkeleton) isLoading.value = true
  try {
    const params = new URLSearchParams()
    if (userSearch.value.trim()) params.set('q', userSearch.value.trim())
    if (hideBots.value) params.set('hideBots', '1')

    const res = await fetch(`/api/admin/users?${params.toString()}`, { credentials: 'include' })
    if (res.ok) {
      users.value = await res.json()
    } else if (!silent) {
      showToast('error', t('adminPanel.errors.loadFailed'))
    }
  } catch {
    if (!silent) showToast('error', t('adminPanel.errors.networkError'))
  } finally {
    if (showSkeleton) isLoading.value = false
  }
}

async function fetchAuditLogs(silent = false) {
  const showSkeleton = !silent && auditLogs.value.length === 0
  if (showSkeleton) isLoading.value = true
  try {
    const res = await fetch('/api/admin/audit-logs', { credentials: 'include' })
    if (res.ok) {
      auditLogs.value = await res.json()
    } else if (!silent) {
      showToast('error', t('adminPanel.errors.loadFailed'))
    }
  } catch {
    if (!silent) showToast('error', t('adminPanel.errors.networkError'))
  } finally {
    if (showSkeleton) isLoading.value = false
  }
}

async function refreshActiveRealtime() {
  await fetchOverview()
  if (activeTab.value === 'tournaments') await fetchTournaments(true)
  else if (activeTab.value === 'users') await fetchUsers(true)
  else if (activeTab.value === 'audit') await fetchAuditLogs(true)
}

const { isConnected: isLiveConnected, connect: connectAdminLive } = useTopicRealtime(
  '/admin/events',
  refreshActiveRealtime,
)

function switchTab(tab: AdminTab) {
  activeTab.value = tab
  if (tab === 'tournaments') fetchTournaments()
  else if (tab === 'users') fetchUsers()
  else if (tab === 'audit') fetchAuditLogs()
  else if (tab === 'appearance') fetchAppearanceSettings()
}

watch(hideBots, () => {
  if (activeTab.value === 'users') fetchUsers()
})

watch(userSearch, () => {
  if (activeTab.value !== 'users') return
  if (searchTimer) window.clearTimeout(searchTimer)
  searchTimer = window.setTimeout(() => {
    fetchUsers()
  }, 250)
})

function openCreateModal() {
  editingTournament.value = null
  showTournamentModal.value = true
}

function openEditModal(item: AdminTournament) {
  editingTournament.value = item
  showTournamentModal.value = true
}

async function handleTournamentSaved(isEdit: boolean) {
  showToast(
    'success',
    isEdit ? t('adminPanel.tournaments.updated') : t('adminPanel.tournaments.created'),
  )
  await Promise.all([fetchTournaments(), fetchOverview()])
}

async function confirmDeleteTournament() {
  if (!deleteTarget.value) return
  isDeletingTournament.value = true
  try {
    const res = await fetch(`/api/admin/tournaments/${deleteTarget.value.id}`, {
      method: 'DELETE',
      credentials: 'include',
    })
    if (!res.ok) {
      const data = await res.json().catch(() => null)
      showToast('error', resolveApiError(data, t, te, t('adminPanel.errors.deleteFailed')))
      return
    }
    deleteTarget.value = null
    showToast('success', t('adminPanel.tournaments.deleted'))
    await Promise.all([fetchTournaments(), fetchOverview()])
  } catch {
    showToast('error', t('adminPanel.errors.networkError'))
  } finally {
    isDeletingTournament.value = false
  }
}

function getUserPrimaryRole(u: AdminUser): UserPrimaryRole {
  if (u.primaryRole) return u.primaryRole
  if (u.roles.includes('ROLE_OWNER')) return 'ROLE_OWNER'
  if (u.roles.includes('ROLE_ADMIN')) return 'ROLE_ADMIN'
  if (u.roles.includes('ROLE_ORGANIZER')) return 'ROLE_ORGANIZER'
  return 'ROLE_USER'
}

function canEditUserRole(u: AdminUser): boolean {
  const role = getUserPrimaryRole(u)
  if (role === 'ROLE_OWNER') return false
  if (isSelf.value(u.id)) return false
  if (role === 'ROLE_ADMIN' && !authStore.isOwner) return false
  return authStore.canManageUsers
}

async function changeUserRole(target: AdminUser, nextRole: string) {
  const currentRole = getUserPrimaryRole(target)
  if (nextRole === currentRole || !canEditUserRole(target)) return

  try {
    const res = await fetch(`/api/admin/users/${target.id}/roles`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({ role: nextRole }),
    })
    const data = await res.json().catch(() => null)
    if (!res.ok) {
      showToast('error', resolveApiError(data, t, te, t('adminPanel.errors.saveFailed')))
      return
    }
    target.roles = data.roles
    target.primaryRole = data.primaryRole
    target.isOwner = Boolean(data.isOwner)
    target.isAdmin = Boolean(data.isAdmin)
    target.isOrganizer = Boolean(data.isOrganizer)
    showToast('success', t('adminPanel.users.roleUpdated'))
    await fetchOverview()
  } catch {
    showToast('error', t('adminPanel.errors.networkError'))
  }
}

async function unlinkAccount(targetUser: AdminUser, account: UserRiotAccount) {
  const confirmed = window.confirm(
    t('adminPanel.users.confirmUnlink', { riotId: account.riotId, user: targetUser.username }),
  )
  if (!confirmed) return

  try {
    const res = await fetch(`/api/admin/users/${targetUser.id}/accounts/${account.id}`, {
      method: 'DELETE',
      credentials: 'include',
    })
    if (!res.ok) {
      const data = await res.json().catch(() => null)
      showToast('error', resolveApiError(data, t, te, t('adminPanel.errors.deleteFailed')))
      return
    }
    showToast('success', t('adminPanel.users.accountUnlinked'))
    await fetchUsers()
  } catch {
    showToast('error', t('adminPanel.errors.networkError'))
  }
}

function statusBadgeClass(status: string): string {
  switch (status) {
    case 'registration':
    case 'active':
      return 'status-open'
    case 'checkin':
    case 'draft':
    case 'drafting':
      return 'status-draft'
    case 'completed':
      return 'status-done'
    case 'cancelled':
      return 'status-cancelled'
    default:
      return 'status-closed'
  }
}

function formatDateTime(iso: string | null): string {
  if (!iso) return '—'
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return iso
  return date.toLocaleString(undefined, {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function auditBadgeClass(action: string): string {
  if (action.includes('DELETE') || action === 'UNLINK' || action === 'ADMIN_UNLINK_ACCOUNT') {
    return 'audit-danger'
  }
  if (action.includes('CREATE') || action === 'LINK') {
    return 'audit-success'
  }
  if (action === 'USER_ROLE_CHANGE') {
    return 'audit-gold'
  }
  return 'audit-info'
}

function auditActionLabel(action: string): string {
  const key = `adminPanel.audit.actions.${action}`
  const translated = t(key)
  return translated === key ? action : translated
}

function formatAuditDetails(log: AuditLogEntry): string {
  const d = log.details
  if (!d) return '—'

  switch (log.action) {
    case 'TOURNAMENT_CREATE':
      return t('adminPanel.audit.details.tournamentCreate', {
        name: d.name ?? '—',
        format: d.format ?? '5v5',
        maxTeams: d.maxTeams ?? '?',
      })
    case 'TOURNAMENT_UPDATE':
      return t('adminPanel.audit.details.tournamentUpdate', {
        id: d.tournamentId ?? '?',
        name: d.name ?? '—',
        status: d.status ? t(`adminPanel.statuses.${String(d.status)}`) : '—',
      })
    case 'TOURNAMENT_DELETE':
      return t('adminPanel.audit.details.tournamentDelete', {
        id: d.tournamentId ?? '?',
        name: d.name ?? '—',
      })
    case 'USER_ROLE_CHANGE':
      return t(
        d.isAdmin
          ? 'adminPanel.audit.details.roleGranted'
          : 'adminPanel.audit.details.roleRevoked',
        { user: d.targetUsername ?? `#${d.targetUserId ?? '?'}` },
      )
    case 'ADMIN_UNLINK_ACCOUNT':
      return t('adminPanel.audit.details.adminUnlink', {
        riotId: d.riotId ?? '—',
        user: d.targetUsername ?? `#${d.targetUserId ?? '?'}`,
      })
    case 'LINK':
    case 'UNLINK':
    case 'SET_PRIMARY':
    case 'RANK_UPDATE': {
      const riotId = d.riotId ? String(d.riotId) : ''
      const region = d.region ? ` (${String(d.region).toUpperCase()})` : ''
      const rank = d.rank ? ` • ${String(d.rank)}` : ''
      return `${riotId}${region}${rank}`.trim() || '—'
    }
    case 'SITE_HOME_EFFECTS_UPDATE':
      return `Курсор: ${String(d.cursorEffect ?? 'off')} • Палитра: ${String(d.palette ?? 'crimson')} • Арт: ${d.showArt ? 'вкл' : 'выкл'}`
    default:
      return JSON.stringify(d)
  }
}

const filteredAuditLogs = computed(() => {
  if (auditCategory.value === 'all') return auditLogs.value
  return auditLogs.value.filter((log) => {
    if (auditCategory.value === 'tournaments') return log.action.startsWith('TOURNAMENT_')
    if (auditCategory.value === 'roles') return log.action === 'USER_ROLE_CHANGE'
    if (auditCategory.value === 'accounts') {
      return ['LINK', 'UNLINK', 'SET_PRIMARY', 'RANK_UPDATE', 'ADMIN_UNLINK_ACCOUNT'].includes(
        log.action,
      )
    }
    return true
  })
})

const isSelf = computed(() => (userId: number) => authStore.user?.id === userId)

onMounted(async () => {
  if (!authStore.isAdmin) {
    router.replace('/')
    return
  }
  connectAdminLive()
  await Promise.all([fetchOverview(), fetchTournaments()])
})
</script>

<template>
  <div class="admin-page">
    <div class="admin-shell">
      <!-- Left Sidebar Navigation -->
      <aside class="admin-sidebar">
        <div class="sidebar-head">
          <span class="eyebrow">{{ $t('adminPanel.eyebrow') }}</span>
          <div class="live-pill" :class="{ online: isLiveConnected }">
            <span class="live-dot"></span>
            <span>{{ isLiveConnected ? 'LIVE' : 'SYNC' }}</span>
          </div>
        </div>

        <nav class="sidebar-nav">
          <button
            type="button"
            class="sidebar-item"
            :class="{ active: activeTab === 'tournaments' }"
            @click="switchTab('tournaments')"
          >
            <span>{{ $t('adminPanel.tabs.tournaments') }}</span>
            <span v-if="overview" class="sidebar-count">{{ overview.tournamentsTotal }}</span>
          </button>

          <button
            type="button"
            class="sidebar-item"
            :class="{ active: activeTab === 'users' }"
            @click="switchTab('users')"
          >
            <span>{{ $t('adminPanel.tabs.users') }}</span>
            <span v-if="overview" class="sidebar-count">{{ overview.usersReal }}</span>
          </button>

          <button
            type="button"
            class="sidebar-item"
            :class="{ active: activeTab === 'audit' }"
            @click="switchTab('audit')"
          >
            <span>{{ $t('adminPanel.tabs.audit') }}</span>
          </button>

          <button
            v-if="authStore.isOwner"
            type="button"
            class="sidebar-item"
            :class="{ active: activeTab === 'appearance' }"
            @click="switchTab('appearance')"
          >
            <span>Оформление главной</span>
            <span class="sidebar-count">OWNER</span>
          </button>
        </nav>
      </aside>

      <!-- Main Content -->
      <main class="admin-main">
        <div class="admin-head">
          <h1 class="page-title">{{ $t('adminPanel.title') }}</h1>

          <button
            v-if="activeTab === 'tournaments'"
            type="button"
            class="btn-primary"
            @click="openCreateModal"
          >
            {{ $t('adminPanel.tournaments.createBtn') }}
          </button>
        </div>

        <!-- KPI Overview -->
        <section v-if="overview" class="kpi-grid">
          <div class="kpi-card">
            <span class="kpi-label">{{ $t('adminPanel.kpi.tournaments') }}</span>
            <div class="kpi-value">
              {{ overview.tournamentsTotal }}
              <span class="kpi-sub">
                ({{ overview.tournamentsActive }} {{ $t('adminPanel.kpi.active') }})
              </span>
            </div>
          </div>
          <div class="kpi-card">
            <span class="kpi-label">{{ $t('adminPanel.kpi.users') }}</span>
            <div class="kpi-value">
              {{ overview.usersReal }}
              <span class="kpi-sub">
                / {{ overview.usersTotal }} {{ $t('adminPanel.kpi.totalWithBots') }}
              </span>
            </div>
          </div>
          <div class="kpi-card">
            <span class="kpi-label">{{ $t('adminPanel.kpi.admins') }}</span>
            <div class="kpi-value">{{ overview.adminsCount }}</div>
          </div>
          <div class="kpi-card">
            <span class="kpi-label">{{ $t('adminPanel.kpi.registrations') }}</span>
            <div class="kpi-value">{{ overview.registrationsTotal }}</div>
          </div>
        </section>

        <section v-else class="kpi-grid" aria-hidden="true">
          <div v-for="n in 4" :key="n" class="kpi-card">
            <div class="skeleton-block" style="width: 92px; height: 11px; margin-bottom: 12px"></div>
            <div class="skeleton-block" style="width: 64px; height: 26px"></div>
          </div>
        </section>

        <!-- TAB 1: TOURNAMENTS -->
        <section v-if="activeTab === 'tournaments'" class="panel-card">
          <div v-if="isLoading" class="table-wrap" aria-hidden="true">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>{{ $t('adminPanel.tournaments.colName') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colFormat') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colStatus') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colSlots') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colStart') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colActions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="n in 5" :key="n">
                  <td><div class="skeleton-block" style="width: 28px; height: 14px"></div></td>
                  <td>
                    <div class="tournament-name-cell">
                      <div class="skeleton-block" style="width: 44px; height: 28px; border-radius: 6px"></div>
                      <div>
                        <div class="skeleton-block" style="width: 150px; height: 14px; margin-bottom: 6px"></div>
                        <div class="skeleton-block" style="width: 90px; height: 11px"></div>
                      </div>
                    </div>
                  </td>
                  <td><div class="skeleton-block" style="width: 36px; height: 20px"></div></td>
                  <td><div class="skeleton-block" style="width: 92px; height: 22px; border-radius: 999px"></div></td>
                  <td><div class="skeleton-block" style="width: 46px; height: 14px"></div></td>
                  <td><div class="skeleton-block" style="width: 110px; height: 14px"></div></td>
                  <td><div class="skeleton-block" style="width: 170px; height: 28px"></div></td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="tournaments.length === 0" class="empty-state">
            {{ $t('adminPanel.tournaments.empty') }}
          </div>

          <div v-else class="table-wrap tournaments-wrap">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>{{ $t('adminPanel.tournaments.colName') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colFormat') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colStatus') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colSlots') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colStart') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colActions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="item in tournaments" :key="item.id">
                  <td class="mono muted">#{{ item.id }}</td>
                  <td>
                    <div class="tournament-name-cell">
                      <img
                        v-if="item.bannerUrl"
                        :src="item.bannerUrl"
                        alt=""
                        class="table-banner-thumb"
                      />
                      <div>
                        <div class="cell-title">{{ item.name }}</div>
                        <div class="cell-sub">
                          {{
                            item.draftMode === 'budget'
                              ? `Budget (${item.teamBudget ?? 30})`
                              : 'Free Draft'
                          }}
                        </div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <span class="format-badge">{{ item.format }}</span>
                  </td>
                  <td>
                    <span class="status-pill" :class="statusBadgeClass(item.status)">
                      {{ $te(`adminPanel.statuses.${item.status}`) ? $t(`adminPanel.statuses.${item.status}`) : item.status }}
                    </span>
                  </td>
                  <td class="mono" :data-label="$t('adminPanel.tournaments.colSlots')">{{ item.registeredTeams }} / {{ item.maxTeams }}</td>
                  <td class="muted" :data-label="$t('adminPanel.tournaments.colStart')">{{ item.startDateDisplay || '—' }}</td>
                  <td>
                    <div class="row-actions">
                      <button type="button" class="btn-ghost" @click="openEditModal(item)">
                        {{ $t('adminPanel.actions.edit') }}
                      </button>
                      <router-link
                        :to="`/admin/tournaments/${item.id}/registrations`"
                        class="btn-ghost"
                      >
                        {{ $t('adminPanel.actions.roster') }}
                      </router-link>
                      <router-link :to="`/tournaments/${item.id}/draft`" class="btn-ghost">
                        {{ $t('adminPanel.actions.draft') }}
                      </router-link>
                      <button type="button" class="btn-danger-ghost" @click="deleteTarget = item">
                        {{ $t('adminPanel.actions.delete') }}
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- TAB 2: USERS -->
        <section v-if="activeTab === 'users'" class="panel-card">
          <div class="toolbar">
            <input
              v-model="userSearch"
              type="text"
              class="search-input"
              :placeholder="$t('adminPanel.users.searchPlaceholder')"
            />
            <label class="checkbox-label">
              <input v-model="hideBots" type="checkbox" />
              <span>{{ $t('adminPanel.users.hideBots') }}</span>
            </label>
          </div>

          <div v-if="isLoading" class="table-wrap" aria-hidden="true">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>{{ $t('adminPanel.users.colUser') }}</th>
                  <th>{{ $t('adminPanel.users.colAccounts') }}</th>
                  <th>{{ $t('adminPanel.users.colRegs') }}</th>
                  <th>{{ $t('adminPanel.users.colRole') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colActions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="n in 5" :key="n">
                  <td>
                    <div class="user-cell">
                      <div class="skeleton-block" style="width: 34px; height: 34px; border-radius: 50%"></div>
                      <div>
                        <div class="skeleton-block" style="width: 120px; height: 14px; margin-bottom: 6px"></div>
                        <div class="skeleton-block" style="width: 136px; height: 11px"></div>
                      </div>
                    </div>
                  </td>
                  <td><div class="skeleton-block" style="width: 210px; height: 24px; border-radius: 999px"></div></td>
                  <td><div class="skeleton-block" style="width: 24px; height: 14px"></div></td>
                  <td><div class="skeleton-block" style="width: 58px; height: 22px"></div></td>
                  <td><div class="skeleton-block" style="width: 132px; height: 30px"></div></td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="users.length === 0" class="empty-state">
            {{ $t('adminPanel.users.empty') }}
          </div>

          <div v-else class="table-wrap users-wrap">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>{{ $t('adminPanel.users.colUser') }}</th>
                  <th>{{ $t('adminPanel.users.colAccounts') }}</th>
                  <th>{{ $t('adminPanel.users.colRegs') }}</th>
                  <th>{{ $t('adminPanel.users.colRole') }}</th>
                  <th>{{ $t('adminPanel.tournaments.colActions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="u in users" :key="u.id">
                  <td>
                    <div class="user-cell">
                      <img
                        :src="u.avatarUrl || 'https://cdn.discordapp.com/embed/avatars/0.png'"
                        alt=""
                        class="user-avatar"
                      />
                      <div>
                        <div class="cell-title">
                          {{ u.username }}
                          <span v-if="u.isBot" class="bot-badge">BOT</span>
                        </div>
                        <div class="cell-sub mono">{{ u.discordId }}</div>
                      </div>
                    </div>
                  </td>
                  <td>
                    <div v-if="u.accounts.length === 0" class="muted">—</div>
                    <div v-else class="accounts-list">
                      <div v-for="acc in u.accounts" :key="acc.id" class="account-chip">
                        <span v-if="acc.isPrimary" class="star">★</span>
                        <span>{{ acc.riotId }}</span>
                        <span class="muted">({{ acc.region }})</span>
                        <span v-if="acc.lolRank" class="rank-mini">{{ acc.lolRank }}</span>
                        <button
                          type="button"
                          class="chip-unlink"
                          :title="$t('adminPanel.users.unlinkTitle')"
                          @click="unlinkAccount(u, acc)"
                        >
                          ✕
                        </button>
                      </div>
                    </div>
                  </td>
                  <td class="mono" :data-label="$t('adminPanel.users.colRegs')">{{ u.registrationsCount }}</td>
                  <td>
                    <span v-if="getUserPrimaryRole(u) === 'ROLE_OWNER'" class="role-badge owner">OWNER</span>
                    <span v-else-if="getUserPrimaryRole(u) === 'ROLE_ADMIN'" class="role-badge admin">ADMIN</span>
                    <span v-else-if="getUserPrimaryRole(u) === 'ROLE_ORGANIZER'" class="role-badge organizer">ORG</span>
                    <span v-else class="role-badge">USER</span>
                  </td>
                  <td>
                    <span v-if="getUserPrimaryRole(u) === 'ROLE_OWNER'" class="muted mono">
                      {{ $t('adminPanel.users.ownerProtected') }}
                    </span>
                    <select
                      v-else
                      class="role-select"
                      :value="getUserPrimaryRole(u)"
                      :disabled="!canEditUserRole(u)"
                      @change="changeUserRole(u, ($event.target as HTMLSelectElement).value)"
                    >
                      <option value="ROLE_USER">{{ $t('adminPanel.users.roleUser') }}</option>
                      <option value="ROLE_ORGANIZER">{{ $t('adminPanel.users.roleOrganizer') }}</option>
                      <option
                        value="ROLE_ADMIN"
                        :disabled="!authStore.isOwner && getUserPrimaryRole(u) !== 'ROLE_ADMIN'"
                      >
                        {{ $t('adminPanel.users.roleAdmin') }}
                      </option>
                    </select>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>

        <!-- TAB 3: AUDIT LOGS -->
        <section v-if="activeTab === 'audit'" class="panel-card">
          <div class="toolbar">
            <div class="filter-pills">
              <button
                v-for="cat in (['all', 'tournaments', 'roles', 'accounts'] as AuditCategory[])"
                :key="cat"
                type="button"
                class="filter-pill"
                :class="{ active: auditCategory === cat }"
                @click="auditCategory = cat"
              >
                {{ $t(`adminPanel.audit.filters.${cat}`) }}
              </button>
            </div>
          </div>

          <div v-if="isLoading" class="table-wrap" aria-hidden="true">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>{{ $t('adminPanel.audit.colTime') }}</th>
                  <th>{{ $t('adminPanel.audit.colActor') }}</th>
                  <th>{{ $t('adminPanel.audit.colAction') }}</th>
                  <th>{{ $t('adminPanel.audit.colDetails') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="n in 5" :key="n">
                  <td><div class="skeleton-block" style="width: 112px; height: 14px"></div></td>
                  <td><div class="skeleton-block" style="width: 110px; height: 14px"></div></td>
                  <td><div class="skeleton-block" style="width: 128px; height: 22px"></div></td>
                  <td><div class="skeleton-block" style="width: 220px; height: 14px"></div></td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="filteredAuditLogs.length === 0" class="empty-state">
            {{ $t('adminPanel.audit.empty') }}
          </div>

          <div v-else class="table-wrap audit-wrap">
            <table class="admin-table">
              <thead>
                <tr>
                  <th>{{ $t('adminPanel.audit.colTime') }}</th>
                  <th>{{ $t('adminPanel.audit.colActor') }}</th>
                  <th>{{ $t('adminPanel.audit.colAction') }}</th>
                  <th>{{ $t('adminPanel.audit.colDetails') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="log in filteredAuditLogs" :key="log.id">
                  <td class="mono muted">{{ formatDateTime(log.createdAt) }}</td>
                  <td class="cell-title">{{ log.actor.username || 'System' }}</td>
                  <td>
                    <span class="audit-badge" :class="auditBadgeClass(log.action)">
                      {{ auditActionLabel(log.action) }}
                    </span>
                  </td>
                  <td
                    class="details-cell"
                    :title="log.details ? JSON.stringify(log.details) : ''"
                  >
                    {{ formatAuditDetails(log) }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
        <!-- TAB 4: HOME APPEARANCE (OWNER ONLY) -->
        <section
          v-if="activeTab === 'appearance' && authStore.isOwner"
          class="panel-card appearance-card"
        >
          <div class="toolbar">
            <div>
              <div class="cell-title">Эффекты и фон главной страницы</div>
              <div class="cell-sub">
                Изменения сохраняются в базе и применяются для всех посетителей сайта.
              </div>
            </div>
            <router-link to="/" class="btn-ghost">Открыть главную ↗</router-link>
          </div>

          <div v-if="isLoadingEffects" class="empty-state">Загрузка настроек...</div>

          <div v-else class="appearance-body">
            <div class="appearance-group">
              <div class="appearance-label">Эффект курсора</div>
              <div class="appearance-options">
                <button
                  v-for="opt in CURSOR_EFFECT_OPTIONS"
                  :key="opt.value"
                  type="button"
                  class="filter-pill"
                  :class="{ active: homeEffects.cursorEffect === opt.value }"
                  @click="homeEffects.cursorEffect = opt.value"
                >
                  {{ opt.label }}
                </button>
              </div>
            </div>

            <div class="appearance-group">
              <div class="appearance-label">Палитра частиц и фона</div>
              <div class="appearance-options">
                <button
                  v-for="opt in PALETTE_OPTIONS"
                  :key="opt.value"
                  type="button"
                  class="filter-pill"
                  :class="{ active: homeEffects.palette === opt.value }"
                  @click="homeEffects.palette = opt.value"
                >
                  {{ opt.label }}
                </button>
              </div>
            </div>

            <div class="appearance-group">
              <div class="appearance-label">Параметры сцены</div>
              <div class="appearance-options">
                <button
                  type="button"
                  class="filter-pill"
                  :class="{ active: homeEffects.showArt }"
                  @click="homeEffects.showArt = !homeEffects.showArt"
                >
                  Фоновый арт: {{ homeEffects.showArt ? 'вкл' : 'выкл' }}
                </button>
                <button
                  type="button"
                  class="filter-pill"
                  :class="{ active: homeEffects.overText }"
                  @click="homeEffects.overText = !homeEffects.overText"
                >
                  Слой частиц: {{ homeEffects.overText ? 'поверх текста' : 'за текстом' }}
                </button>
                <button
                  type="button"
                  class="filter-pill"
                  :class="{ active: homeEffects.fly }"
                  @click="homeEffects.fly = !homeEffects.fly"
                >
                  Режим: {{ homeEffects.fly ? 'пролёт' : 'обычный' }}
                </button>
              </div>
            </div>

            <div class="appearance-actions">
              <button
                type="button"
                class="btn-primary"
                :disabled="isSavingEffects"
                @click="saveAppearanceSettings"
              >
                {{ isSavingEffects ? 'Сохранение...' : 'Сохранить для всех' }}
              </button>
              <button
                type="button"
                class="btn-ghost"
                :disabled="isSavingEffects"
                @click="resetAppearanceSettings"
              >
                Сбросить на дефолт
              </button>
            </div>
          </div>
        </section>
      </main>
    </div>

    <!-- Create / Edit Tournament Modal -->
    <AdminTournamentModal
      :show="showTournamentModal"
      :tournament="editingTournament"
      @close="showTournamentModal = false"
      @saved="handleTournamentSaved"
      @error="(msg) => showToast('error', msg)"
    />

    <!-- Delete Confirmation Modal -->
    <Teleport to="body">
      <div v-if="deleteTarget" class="modal-backdrop" @click.self="deleteTarget = null">
        <div class="modal-box modal-sm" role="dialog" aria-modal="true">
          <h3>{{ $t('adminPanel.tournaments.deleteConfirmTitle') }}</h3>
          <p class="modal-desc">
            {{ $t('adminPanel.tournaments.deleteConfirmDesc', { name: deleteTarget.name }) }}
          </p>
          <div class="modal-actions">
            <button type="button" class="btn-ghost" @click="deleteTarget = null">
              {{ $t('modal.cancel') }}
            </button>
            <button
              type="button"
              class="btn-danger"
              :disabled="isDeletingTournament"
              @click="confirmDeleteTournament"
            >
              {{ $t('adminPanel.actions.delete') }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.admin-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background: #0a0b10;
  color: #f3f4f6;
  padding-top: 28px;
}

.admin-shell {
  width: 100%;
  min-height: calc(100vh - var(--header-height) - 28px);
  padding: 24px 36px 48px 28px;
  display: grid;
  grid-template-columns: 220px minmax(0, 1fr);
  gap: 36px;
  align-items: stretch;
}

.admin-sidebar {
  position: sticky;
  top: calc(var(--header-height) + 24px);
  align-self: start;
  min-height: calc(100vh - var(--header-height) - 76px);
  background: transparent;
  border: none;
  border-right: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 0;
  padding: 4px 20px 24px 0;
}

.sidebar-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 4px 14px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  margin-bottom: 14px;
}

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  color: #9ca3af;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.05);
}

.live-pill.online {
  color: #6ee7b7;
  background: rgba(16, 185, 129, 0.12);
}

.live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.sidebar-nav {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.sidebar-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  text-align: left;
  background: transparent;
  border: none;
  border-left: 2px solid transparent;
  border-radius: 0 6px 6px 0;
  color: #8b92a1;
  padding: 10px 12px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: color 0.15s, border-color 0.15s, background 0.15s;
}

.sidebar-item:hover {
  color: #ffffff;
  background: rgba(255, 255, 255, 0.03);
}

.sidebar-item.active {
  color: #ffffff;
  background: linear-gradient(90deg, rgba(255, 70, 85, 0.12), transparent);
  border-left-color: #ff4655;
}

.sidebar-count {
  font-size: 11px;
  font-weight: 600;
  color: #6b7280;
}

.sidebar-item.active .sidebar-count {
  color: #fca5a5;
}

.admin-main {
  min-width: 0;
  width: 100%;
}

.picker-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.picker-presets {
  display: flex;
  gap: 6px;
}

.preset-btn {
  background: rgba(212, 175, 55, 0.12);
  border: 1px solid rgba(212, 175, 55, 0.3);
  color: #fcd34d;
  border-radius: 6px;
  padding: 3px 8px;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
}

.preset-btn.clear {
  background: rgba(255, 255, 255, 0.05);
  border-color: rgba(255, 255, 255, 0.12);
  color: #9ca3af;
}

.day-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 6px;
}

.day-chip {
  display: flex;
  flex-direction: column;
  align-items: center;
  background: rgba(0, 0, 0, 0.35);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  padding: 7px 6px;
  cursor: pointer;
  color: #d1d5db;
  transition: border-color 0.15s, background 0.15s;
}

.day-chip:hover {
  border-color: rgba(255, 255, 255, 0.25);
}

.day-chip.active {
  background: rgba(255, 70, 85, 0.15);
  border-color: #ff4655;
  color: #ffffff;
}

.day-label {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
}

.day-sub {
  font-size: 11px;
  color: #9ca3af;
}

.day-chip.active .day-sub {
  color: #fca5a5;
}

.time-bar {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-top: 2px;
}

.quick-times {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}

.time-chip {
  background: rgba(0, 0, 0, 0.35);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 6px;
  color: #d1d5db;
  padding: 5px 10px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.time-chip.active {
  background: rgba(255, 70, 85, 0.18);
  border-color: #ff4655;
  color: #ffffff;
}

.custom-inputs {
  display: flex;
  align-items: center;
  gap: 6px;
}

.compact-date {
  flex: 1;
  background: rgba(0, 0, 0, 0.4);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 8px;
  color: #ffffff;
  padding: 7px 10px;
  font-size: 13px;
}

.compact-time {
  background: rgba(0, 0, 0, 0.4);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 8px;
  color: #ffffff;
  padding: 7px 8px;
  font-size: 13px;
}

.time-colon {
  color: #9ca3af;
  font-weight: 700;
}

.admin-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 20px;
  margin-bottom: 20px;
  flex-wrap: wrap;
}

.eyebrow {
  display: block;
  font-size: 10px;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  color: #d4af37;
}

.page-title {
  font-size: 28px;
  font-weight: 700;
  letter-spacing: 0.04em;
  margin: 0;
}


.kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  gap: 14px;
  margin-bottom: 20px;
}

.kpi-card {
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 10px;
  padding: 16px 18px;
}

.kpi-label {
  display: block;
  font-size: 11px;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: #9ca3af;
  margin-bottom: 8px;
}

.kpi-value {
  font-size: 24px;
  font-weight: 700;
  color: #ffffff;
}

.kpi-sub {
  font-size: 13px;
  font-weight: 400;
  color: #9ca3af;
}

.panel-card {
  background: rgba(255, 255, 255, 0.02);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  overflow: hidden;
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 14px 18px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  flex-wrap: wrap;
}

.filter-pills {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.filter-pill {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: #9ca3af;
  border-radius: 999px;
  padding: 5px 12px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.filter-pill.active {
  background: rgba(255, 70, 85, 0.14);
  border-color: rgba(255, 70, 85, 0.4);
  color: #ffffff;
}

.search-input {
  background: rgba(0, 0, 0, 0.35);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 8px;
  color: #ffffff;
  padding: 9px 14px;
  font-size: 14px;
  min-width: 260px;
  flex: 1;
  max-width: 440px;
}

.checkbox-label {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: #d1d5db;
  cursor: pointer;
}

.table-wrap {
  overflow-x: auto;
}

.admin-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 14px;
}

.admin-table th {
  text-align: left;
  font-size: 11px;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: #9ca3af;
  padding: 14px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.02);
}

.admin-table td {
  padding: 14px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  vertical-align: middle;
}

.tournament-name-cell {
  display: flex;
  align-items: center;
  gap: 10px;
}

.table-banner-thumb {
  width: 48px;
  height: 28px;
  border-radius: 5px;
  object-fit: cover;
  border: 1px solid rgba(255, 255, 255, 0.12);
  flex-shrink: 0;
}

.cell-title {
  font-weight: 600;
  color: #f9fafb;
}

.cell-sub {
  font-size: 12px;
  color: #9ca3af;
  margin-top: 2px;
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.muted {
  color: #9ca3af;
}

.format-badge {
  display: inline-block;
  padding: 3px 8px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 600;
  background: rgba(255, 255, 255, 0.07);
  color: #e5e7eb;
}

.audit-badge {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
}

.audit-danger {
  background: rgba(255, 70, 85, 0.14);
  color: #fca5a5;
  border: 1px solid rgba(255, 70, 85, 0.3);
}

.audit-success {
  background: rgba(16, 185, 129, 0.14);
  color: #6ee7b7;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.audit-gold {
  background: rgba(212, 175, 55, 0.16);
  color: #fcd34d;
  border: 1px solid rgba(212, 175, 55, 0.35);
}

.audit-info {
  background: rgba(59, 130, 246, 0.14);
  color: #93c5fd;
  border: 1px solid rgba(59, 130, 246, 0.3);
}

.status-pill {
  display: inline-block;
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.06em;
}

.status-open {
  background: rgba(16, 185, 129, 0.15);
  color: #6ee7b7;
}

.status-draft {
  background: rgba(245, 158, 11, 0.15);
  color: #fcd34d;
}

.status-done {
  background: rgba(59, 130, 246, 0.15);
  color: #93c5fd;
}

.status-cancelled {
  background: rgba(255, 70, 85, 0.15);
  color: #fca5a5;
}

.status-closed {
  background: rgba(156, 163, 175, 0.15);
  color: #d1d5db;
}

.row-actions {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}

.user-cell {
  display: flex;
  align-items: center;
  gap: 10px;
}

.user-avatar {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  object-fit: cover;
  border: 1px solid rgba(255, 255, 255, 0.12);
}

.bot-badge {
  display: inline-block;
  margin-left: 6px;
  padding: 1px 6px;
  font-size: 10px;
  border-radius: 4px;
  background: rgba(139, 92, 246, 0.2);
  color: #c4b5fd;
}

.accounts-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.account-chip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 6px;
  padding: 4px 8px;
  width: fit-content;
}

.star {
  color: #d4af37;
}

.rank-mini {
  color: #93c5fd;
}

.chip-unlink {
  background: transparent;
  border: none;
  color: #9ca3af;
  cursor: pointer;
  padding: 0 2px;
  font-size: 11px;
}

.chip-unlink:hover {
  color: #ff4655;
}

.role-badge {
  display: inline-block;
  padding: 3px 9px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.06);
  color: #9ca3af;
}

.role-badge.owner {
  background: rgba(var(--accent-secondary-rgb), 0.22);
  color: #f3e7d3;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.55);
}

.role-badge.admin {
  background: rgba(212, 175, 55, 0.18);
  color: #fcd34d;
  border: 1px solid rgba(212, 175, 55, 0.35);
}

.role-badge.organizer {
  background: rgba(56, 189, 248, 0.14);
  color: #7dd3fc;
  border: 1px solid rgba(56, 189, 248, 0.4);
}

.role-select {
  background: var(--bg-canvas);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 8px;
  padding: 6px 10px;
  font-size: 12.5px;
  color: var(--text-primary);
  cursor: pointer;
}

.role-select:focus {
  outline: none;
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
}

.role-select:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.details-cell {
  font-size: 13px;
  color: #d1d5db;
  max-width: 480px;
}

.empty-state {
  padding: 48px 20px;
  text-align: center;
  color: #9ca3af;
}

.btn-primary {
  background: #ff4655;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  padding: 10px 18px;
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  cursor: pointer;
}

.btn-primary:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

.btn-ghost {
  background: rgba(255, 255, 255, 0.05);
  color: #e5e7eb;
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 6px;
  padding: 6px 11px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  text-decoration: none;
}

.btn-ghost:hover:not(:disabled) {
  background: rgba(255, 255, 255, 0.1);
}

.btn-ghost:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.btn-danger-ghost {
  background: rgba(255, 70, 85, 0.08);
  color: #fca5a5;
  border: 1px solid rgba(255, 70, 85, 0.25);
  border-radius: 6px;
  padding: 6px 11px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.btn-danger {
  background: #dc2626;
  color: #ffffff;
  border: none;
  border-radius: 8px;
  padding: 9px 16px;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.72);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 100;
  padding: 20px;
}

.modal-box {
  width: 100%;
  max-width: 520px;
  background: #131620;
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 14px;
  padding: 24px;
  color: #f9fafb;
}

.modal-box.modal-sm {
  max-width: 420px;
}

.modal-head h2 {
  margin: 4px 0 18px;
  font-size: 20px;
}

.modal-desc {
  color: #9ca3af;
  font-size: 14px;
  margin: 10px 0 20px;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.field-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 12px;
  color: #d1d5db;
}

.field input,
.field select {
  background: rgba(0, 0, 0, 0.4);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 8px;
  color: #ffffff;
  padding: 9px 12px;
  font-size: 14px;
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 8px;
}

@media (max-width: 960px) {
  .admin-shell {
    grid-template-columns: 1fr;
    gap: 16px;
    padding: 16px 20px 40px;
  }

  .admin-sidebar {
    position: static;
    min-height: auto;
    border-right: none;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    padding: 0 0 12px 0;
  }

  .sidebar-head {
    padding-bottom: 10px;
    margin-bottom: 10px;
  }

  .sidebar-nav {
    flex-direction: row;
    flex-wrap: wrap;
    gap: 6px;
  }

  .sidebar-item {
    width: auto;
    gap: 8px;
    border-left: none;
    border-bottom: 2px solid transparent;
    border-radius: 6px 6px 0 0;
  }

  .sidebar-item.active {
    background: rgba(255, 70, 85, 0.08);
    border-bottom-color: #ff4655;
  }
}

@media (max-width: 640px) {
  .field-row {
    grid-template-columns: 1fr;
  }
}

/* mobile-responsive: admin panel cards & layout */
@media (max-width: 860px) {
  .modal-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(5, 4, 10, 0.9);
  }
}

@media (max-width: 640px) {
  .admin-shell {
    padding: 12px 12px 36px;
    gap: 12px;
  }

  .admin-main,
  .panel-card {
    min-width: 0;
  }

  .sidebar-nav {
    flex-wrap: nowrap;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
    gap: 4px;
  }

  .sidebar-nav::-webkit-scrollbar {
    display: none;
  }

  .sidebar-item {
    flex: 0 0 auto;
    white-space: nowrap;
    padding: 8px 10px;
    font-size: 13px;
  }

  .admin-head {
    flex-wrap: wrap;
    gap: 10px;
  }

  .page-title {
    font-size: 24px;
  }

  .kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
  }

  .kpi-card {
    padding: 12px;
    min-width: 0;
  }

  .kpi-value {
    font-size: 22px;
    flex-wrap: wrap;
    gap: 2px 6px;
  }

  .kpi-sub {
    font-size: 11px;
  }

  .toolbar {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
    padding: 12px;
  }

  .search-input {
    min-width: 0;
    width: 100%;
    max-width: none;
    box-sizing: border-box;
  }

  .filter-pills {
    display: flex;
    flex-wrap: nowrap;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
  }

  .filter-pills::-webkit-scrollbar {
    display: none;
  }

  .filter-pill {
    flex: 0 0 auto;
    white-space: nowrap;
  }

  .tournaments-wrap,
  .users-wrap,
  .audit-wrap {
    overflow-x: visible;
  }

  .tournaments-wrap .admin-table,
  .tournaments-wrap .admin-table tbody,
  .users-wrap .admin-table,
  .users-wrap .admin-table tbody,
  .audit-wrap .admin-table,
  .audit-wrap .admin-table tbody {
    display: block;
    width: 100%;
  }

  .tournaments-wrap .admin-table thead,
  .users-wrap .admin-table thead,
  .audit-wrap .admin-table thead {
    display: none;
  }

  .tournaments-wrap .admin-table td,
  .users-wrap .admin-table td,
  .audit-wrap .admin-table td {
    display: block;
    padding: 0;
    border-bottom: none;
    min-width: 0;
  }

  .tournaments-wrap .admin-table td[data-label]::before,
  .users-wrap .admin-table td[data-label]::before {
    content: attr(data-label) ': ';
    color: #7c8392;
    font-family: inherit;
    font-weight: 500;
  }

  /* Tournaments cards */
  .tournaments-wrap .admin-table tbody tr {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    align-items: center;
    gap: 8px 10px;
    padding: 14px 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  }

  .tournaments-wrap .admin-table tbody tr:last-child,
  .users-wrap .admin-table tbody tr:last-child,
  .audit-wrap .admin-table tbody tr:last-child {
    border-bottom: none;
  }

  .tournaments-wrap .admin-table td:nth-child(2) {
    grid-column: 1 / -1;
    order: 1;
  }

  .tournaments-wrap .admin-table td:nth-child(1) {
    order: 2;
    font-size: 12px;
  }

  .tournaments-wrap .admin-table td:nth-child(3) {
    order: 3;
    justify-self: start;
  }

  .tournaments-wrap .admin-table td:nth-child(4) {
    order: 4;
    justify-self: end;
  }

  .tournaments-wrap .admin-table td:nth-child(5) {
    order: 5;
    grid-column: 1 / 3;
    font-size: 12.5px;
  }

  .tournaments-wrap .admin-table td:nth-child(6) {
    order: 6;
    justify-self: end;
    text-align: right;
    font-size: 12px;
  }

  .tournaments-wrap .admin-table td:nth-child(7) {
    order: 7;
    grid-column: 1 / -1;
    padding-top: 8px;
    border-top: 1px solid rgba(255, 255, 255, 0.05);
  }

  .tournaments-wrap .tournament-name-cell > div {
    min-width: 0;
  }

  .tournaments-wrap .cell-title {
    overflow-wrap: anywhere;
  }

  .tournaments-wrap .row-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  .tournaments-wrap .row-actions .btn-ghost,
  .tournaments-wrap .row-actions .btn-danger-ghost {
    padding: 6px 10px;
    font-size: 12px;
  }

  /* Users cards */
  .users-wrap .admin-table tbody tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 10px;
    padding: 14px 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  }

  .users-wrap .admin-table td:nth-child(1) {
    order: 1;
  }

  .users-wrap .admin-table td:nth-child(4) {
    order: 2;
    justify-self: end;
  }

  .users-wrap .admin-table td:nth-child(2) {
    order: 3;
    grid-column: 1 / -1;
  }

  .users-wrap .admin-table td:nth-child(3) {
    order: 4;
    font-size: 12.5px;
  }

  .users-wrap .admin-table td:nth-child(5) {
    order: 5;
    justify-self: end;
    max-width: 100%;
  }

  .users-wrap .user-cell > div {
    min-width: 0;
  }

  .users-wrap .cell-sub.mono {
    font-size: 11px;
    overflow-wrap: anywhere;
  }

  .users-wrap .accounts-list {
    width: 100%;
  }

  .users-wrap .account-chip {
    width: 100%;
    max-width: 100%;
    flex-wrap: wrap;
    gap: 4px 6px;
    padding: 6px 8px;
    box-sizing: border-box;
    overflow-wrap: anywhere;
  }

  .users-wrap .chip-unlink {
    margin-left: auto;
    padding: 2px 6px;
  }

  .users-wrap .role-select {
    max-width: 100%;
    font-size: 12px;
  }

  /* Audit cards */
  .audit-wrap .admin-table tbody tr {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    align-items: center;
    gap: 6px 10px;
    padding: 12px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  }

  .audit-wrap .admin-table td:nth-child(2) {
    order: 1;
    overflow-wrap: anywhere;
  }

  .audit-wrap .admin-table td:nth-child(1) {
    order: 2;
    font-size: 11.5px;
    white-space: nowrap;
  }

  .audit-wrap .admin-table td:nth-child(3) {
    order: 3;
    grid-column: 1 / -1;
  }

  .audit-wrap .admin-table td:nth-child(4) {
    order: 4;
    grid-column: 1 / -1;
    max-width: none;
    overflow-wrap: anywhere;
  }

  .audit-wrap .audit-badge {
    white-space: normal;
  }
}

.appearance-body {
  padding: 20px 18px 24px;
  display: flex;
  flex-direction: column;
  gap: 20px;
}

.appearance-group {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.appearance-label {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: #9ca3af;
}

.appearance-options {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.appearance-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}
</style>
