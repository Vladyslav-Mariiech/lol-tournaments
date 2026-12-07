<script setup lang="ts">
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'

interface Tournament {
  id: number
  name: string
  format: string
  status: string
  maxTeams: number
  registeredTeams?: number
  isRegistered?: boolean
  myRegistrationsCount?: number
  startDate: string | null
}

interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

interface RegistrationEntry {
  selectedAccountId: number | 'new'
  riotId: string
  region: string
  isCaptainWilling: boolean
}

const authStore = useAuthStore()
const route = useRoute()
const router = useRouter()
const { t, locale } = useI18n({ useScope: 'global' })

const tournaments = ref<Tournament[]>([])
const userAccounts = ref<LolAccount[]>([])
const activeFormatFilter = ref<'ALL' | '5v5' | '1v1'>('ALL')
const activeStatusFilter = ref<'ALL' | 'ACTIVE' | 'COMPLETED'>('ALL')

const showCreateModal = ref(false)
const newTournament = ref({
  name: '',
  format: '5v5',
  maxTeams: 16,
  startDate: '',
})

const showRegisterModal = ref(false)
const selectedTournament = ref<Tournament | null>(null)
const registrationEntries = ref<RegistrationEntry[]>([])
const registrationError = ref<string | null>(null)

const filteredTournaments = computed(() => {
  return tournaments.value.filter((item) => {
    if (activeFormatFilter.value !== 'ALL' && item.format !== activeFormatFilter.value) {
      return false
    }
    if (activeStatusFilter.value === 'ACTIVE') {
      return !['completed', 'cancelled'].includes(item.status)
    }
    if (activeStatusFilter.value === 'COMPLETED') {
      return ['completed', 'cancelled'].includes(item.status)
    }
    return true
  })
})

const { connect: connectTournamentsLive } = useTopicRealtime('/tournaments/events', () => {
  void fetchTournaments()
})

function formatDate(dateStr: string | null): string {
  if (!dateStr) return t('tournaments.dateTbd')
  const parsed = new Date(dateStr.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return dateStr
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
}

function getFillPercent(item: Tournament): number {
  if (!item.maxTeams) return 0
  const current = item.registeredTeams ?? 0
  return Math.min(100, Math.round((current / item.maxTeams) * 100))
}

async function fetchTournaments() {
  try {
    const res = await fetch('/api/tournaments', { credentials: 'include' })
    if (res.ok) {
      tournaments.value = await res.json()
    }
  } catch (e) {
    console.error('Ошибка загрузки турниров:', e)
  }
}

async function createTournament() {
  try {
    const res = await fetch('/api/tournaments', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify(newTournament.value),
    })

    if (res.ok) {
      showCreateModal.value = false
      newTournament.value = { name: '', format: '5v5', maxTeams: 16, startDate: '' }
      await fetchTournaments()
    } else {
      const err = await res.json().catch(() => null)
      alert(err?.error || err?.detail || t('modal.serverError', { status: res.status }))
    }
  } catch (e) {
    console.error('Ошибка создания турнира:', e)
  }
}

async function fetchUserAccounts() {
  if (!authStore.isAuthenticated) return
  try {
    const res = await fetch('/api/user/accounts', { credentials: 'include' })
    if (res.ok) {
      const data = await res.json()
      userAccounts.value = data.accounts.filter((a: LolAccount) => !a.isUnlinked)
    }
  } catch (e) {
    console.error('Ошибка загрузки Riot-аккаунтов:', e)
  }
}

async function openRegisterModal(tournament: Tournament) {
  selectedTournament.value = tournament
  registrationError.value = null
  showRegisterModal.value = true

  await fetchUserAccounts()

  const primary = userAccounts.value.find((a) => a.isPrimary)
  const first = userAccounts.value[0]
  const defaultAccountId: number | 'new' = primary ? primary.id : first ? first.id : 'new'

  registrationEntries.value = [
    {
      selectedAccountId: defaultAccountId,
      riotId: '',
      region: 'euw1',
      isCaptainWilling: false,
    },
  ]
}

function addRegistrationEntry() {
  registrationEntries.value.push({
    selectedAccountId: 'new',
    riotId: '',
    region: 'euw1',
    isCaptainWilling: false,
  })
}

function removeRegistrationEntry(index: number) {
  if (registrationEntries.value.length > 1) {
    registrationEntries.value.splice(index, 1)
  }
}

async function submitRegistration() {
  if (!selectedTournament.value) return
  registrationError.value = null

  const payloadAccounts = registrationEntries.value.map((entry) => {
    if (entry.selectedAccountId !== 'new') {
      return {
        accountId: entry.selectedAccountId,
        isCaptainWilling: entry.isCaptainWilling,
      }
    }
    return {
      riotId: entry.riotId,
      region: entry.region,
      isCaptainWilling: entry.isCaptainWilling,
    }
  })

  try {
    const res = await fetch(`/api/tournaments/${selectedTournament.value.id}/register`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify({ accounts: payloadAccounts }),
    })

    const data = await res.json().catch(() => null)

    if (res.ok) {
      alert(data?.message || t('modal.successFallback'))
      showRegisterModal.value = false
      await fetchTournaments()
      await fetchUserAccounts()
    } else {
      registrationError.value =
        data?.error || data?.detail || t('modal.serverError', { status: res.status })
    }
  } catch (e) {
    console.error('Ошибка регистрации:', e)
    registrationError.value = t('modal.networkError')
  }
}

onMounted(async () => {
  await authStore.fetchUser()
  connectTournamentsLive()
  await Promise.all([fetchTournaments(), fetchUserAccounts()])

  if (route.query.create === '1' && authStore.isAdmin) {
    showCreateModal.value = true
    router.replace({ path: '/tournaments' })
  }
})
</script>

<template>
  <div class="tournaments-page">
    <AppHeader />

    <main class="tournaments-container">
      <div class="page-top-bar">
        <div>
          <span class="eyebrow">{{ $t('tournaments.eyebrow') }}</span>
          <h1>{{ $t('tournaments.title') }}</h1>
        </div>

        <div class="top-controls">
          <div class="filter-pills">
            <button
              v-for="st in ['ALL', 'ACTIVE', 'COMPLETED'] as const"
              :key="st"
              type="button"
              class="filter-btn"
              :class="{ active: activeStatusFilter === st }"
              @click="activeStatusFilter = st"
            >
              {{ $t(`tournaments.statusFilter.${st}`) }}
            </button>
          </div>

          <div class="filter-pills">
            <button
              v-for="fmt in ['ALL', '5v5', '1v1'] as const"
              :key="fmt"
              type="button"
              class="filter-btn"
              :class="{ active: activeFormatFilter === fmt }"
              @click="activeFormatFilter = fmt"
            >
              {{ fmt === 'ALL' ? $t('tournaments.allFormats') : fmt }}
            </button>
          </div>

          <button
            v-if="authStore.isAdmin"
            type="button"
            class="crimson-btn"
            @click="showCreateModal = true"
          >
            {{ $t('header.createTournament') }}
          </button>
        </div>
      </div>

      <div v-if="filteredTournaments.length === 0" class="empty-glass">
        <p class="eyebrow">{{ $t('tournaments.emptyEyebrow') }}</p>
        <h3>{{ $t('tournaments.emptyTitle') }}</h3>
        <p>{{ $t('tournaments.emptyDesc') }}</p>
      </div>

      <div v-else class="tournaments-grid">
        <article v-for="item in filteredTournaments" :key="item.id" class="glass-card">
          <div class="card-top">
            <span class="pill-format">{{ item.format }}</span>
            <span class="pill-status" :class="item.status">
              <span class="pulse-dot"></span>
              {{ item.status }}
            </span>
          </div>

          <h3 class="card-title">
            <router-link :to="`/tournaments/${item.id}`" class="card-title-link">
              {{ item.name }}
            </router-link>
          </h3>

          <div class="card-meta">
            <div class="meta-row">
              <span class="meta-label">{{ $t('tournaments.startDate') }}</span>
              <span class="meta-value">{{ formatDate(item.startDate) }}</span>
            </div>

            <div class="meta-row">
              <span class="meta-label">{{ $t('tournaments.participants') }}</span>
              <span class="meta-value">
                {{ item.registeredTeams ?? 0 }} / {{ item.maxTeams }}
              </span>
            </div>

            <div class="slot-track">
              <div class="slot-fill" :style="{ width: `${getFillPercent(item)}%` }"></div>
            </div>
          </div>

          <div class="card-actions">
            <router-link
              v-if="item.status === 'draft' || item.status === 'drafting'"
              :to="`/tournaments/${item.id}/draft`"
              class="card-join-btn live-draft-btn"
            >
              {{ $t('tournaments.watchDraftLive') }}
            </router-link>

            <router-link
              v-else-if="item.status === 'active' || item.status === 'completed'"
              :to="`/tournaments/${item.id}`"
              class="card-join-btn"
            >
              {{ $t('tournaments.viewRosters') }}
            </router-link>

            <template v-else>
              <router-link
                v-if="authStore.isAuthenticated && item.isRegistered"
                :to="`/tournaments/${item.id}`"
                class="card-join-btn registered-btn"
              >
                {{ $t('tournaments.inPoolOpenHub') }}
              </router-link>

              <button
                v-else-if="authStore.isAuthenticated"
                type="button"
                class="card-join-btn"
                @click="openRegisterModal(item)"
              >
                {{ $t('tournaments.register') }}
              </button>

              <button v-else type="button" class="card-join-btn" @click="authStore.login">
                {{ $t('tournaments.loginToJoin') }}
              </button>
            </template>

            <router-link :to="`/tournaments/${item.id}`" class="admin-roster-link">
              {{ $t('tournaments.openTournament') }}
            </router-link>

            <router-link
              v-if="authStore.isAdmin"
              :to="`/admin/tournaments/${item.id}/registrations`"
              class="admin-roster-link"
            >
              {{ $t('tournaments.adminRoster') }}
            </router-link>
          </div>
        </article>
      </div>
    </main>

    <!-- МОДАЛКА СОЗДАНИЯ ТУРНИРА -->
    <div v-if="showCreateModal" class="modal-backdrop" @click.self="showCreateModal = false">
      <div class="glass-modal">
        <div class="modal-header">
          <div>
            <span class="eyebrow">{{ $t('modal.organizerEyebrow') }}</span>
            <h3>{{ $t('modal.newTournament') }}</h3>
          </div>
          <button type="button" class="close-btn" @click="showCreateModal = false">&times;</button>
        </div>

        <form @submit.prevent="createTournament" class="modal-form">
          <div class="form-group">
            <label>{{ $t('modal.tournamentName') }}</label>
            <input
              v-model="newTournament.name"
              type="text"
              required
              :placeholder="$t('modal.tournamentNamePlaceholder')"
              class="form-input"
            />
          </div>

          <div class="form-group">
            <label>{{ $t('modal.format') }}</label>
            <select v-model="newTournament.format" class="form-select">
              <option value="5v5">{{ $t('modal.format5v5') }}</option>
              <option value="1v1">{{ $t('modal.format1v1') }}</option>
            </select>
          </div>

          <div class="form-group">
            <label>{{ $t('modal.maxTeams') }}</label>
            <input
              v-model.number="newTournament.maxTeams"
              type="number"
              min="2"
              max="100"
              class="form-input"
            />
          </div>

          <div class="form-group">
            <label>{{ $t('modal.startTime') }}</label>
            <input v-model="newTournament.startDate" type="datetime-local" class="form-input" />
          </div>

          <div class="modal-actions">
            <button type="button" class="ghost-btn" @click="showCreateModal = false">
              {{ $t('modal.cancel') }}
            </button>
            <button type="submit" class="crimson-btn">{{ $t('modal.create') }}</button>
          </div>
        </form>
      </div>
    </div>

    <!-- МОДАЛКА ПАКЕТНОЙ РЕГИСТРАЦИИ -->
    <div
      v-if="showRegisterModal && selectedTournament"
      class="modal-backdrop"
      @click.self="showRegisterModal = false"
    >
      <div class="glass-modal modal-large">
        <div class="modal-header">
          <div>
            <span class="eyebrow">{{ $t('modal.applyEyebrow') }}</span>
            <h3>{{ selectedTournament.name }}</h3>
          </div>
          <button type="button" class="close-btn" @click="showRegisterModal = false">
            &times;
          </button>
        </div>

        <form @submit.prevent="submitRegistration" class="modal-form">
          <div
            v-for="(entry, index) in registrationEntries"
            :key="index"
            class="account-entry-card"
          >
            <div class="entry-header">
              <span>{{ $t('modal.accountNumber', { num: index + 1 }) }}</span>
              <button
                v-if="registrationEntries.length > 1"
                type="button"
                class="remove-entry-btn"
                @click="removeRegistrationEntry(index)"
              >
                {{ $t('modal.remove') }}
              </button>
            </div>

            <div v-if="userAccounts.length > 0" class="form-group">
              <label>{{ $t('modal.selectAccount') }}</label>
              <select v-model="entry.selectedAccountId" class="form-select">
                <option v-for="acc in userAccounts" :key="acc.id" :value="acc.id">
                  {{ acc.riotId }} ({{ acc.region.toUpperCase() }}) —
                  {{ acc.lolRank || 'Unranked' }}
                  {{ acc.isPrimary ? $t('modal.primaryTag') : '' }}
                </option>
                <option value="new">{{ $t('modal.linkNewAccount') }}</option>
              </select>
            </div>

            <template v-if="entry.selectedAccountId === 'new'">
              <div class="form-group">
                <label>{{ $t('modal.riotIdLabel') }}</label>
                <input
                  v-model="entry.riotId"
                  type="text"
                  required
                  placeholder="Rayden#RU1"
                  class="form-input"
                />
              </div>

              <div class="form-group">
                <label>{{ $t('modal.serverLabel') }}</label>
                <select v-model="entry.region" class="form-select">
                  <option value="euw1">Europe West (EUW)</option>
                  <option value="eun1">Europe Nordic & East (EUNE)</option>
                  <option value="ru">Russia (RU)</option>
                  <option value="tr1">Turkey (TR)</option>
                  <option value="na1">North America (NA)</option>
                  <option value="kr">Korea (KR)</option>
                </select>
              </div>
            </template>

            <div class="checkbox-group">
              <label class="checkbox-label">
                <input type="checkbox" v-model="entry.isCaptainWilling" />
                <span>{{ $t('modal.captainWilling') }}</span>
              </label>
            </div>
          </div>

          <button type="button" class="add-account-btn" @click="addRegistrationEntry">
            {{ $t('modal.addMoreAccount') }}
          </button>

          <div v-if="registrationError" class="error-banner">
            {{ registrationError }}
          </div>

          <div class="modal-actions">
            <button type="button" class="ghost-btn" @click="showRegisterModal = false">
              {{ $t('modal.cancel') }}
            </button>
            <button type="submit" class="crimson-btn">
              {{ $t('modal.submitAccounts', { count: registrationEntries.length }) }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<style scoped>
.tournaments-page {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.78);
  --crimson: #e11d48;
  --crimson-glow: rgba(225, 29, 72, 0.45);
  --violet: #9333ea;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background: radial-gradient(circle at 50% 0%, #151024 0%, var(--bg-obsidian) 55%);
  color: var(--pearl);
}

.tournaments-container {
  max-width: 1240px;
  margin: 0 auto;
  padding: 124px 5% 80px;
}

.eyebrow {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.24em;
  text-transform: uppercase;
  color: var(--champagne);
}

.page-top-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 20px;
  margin-bottom: 36px;
}

.page-top-bar h1 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 42px;
  font-weight: 400;
  margin: 8px 0 0;
  color: var(--pearl);
}

.top-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 14px;
}

.filter-pills {
  display: flex;
  background: rgba(14, 12, 22, 0.8);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 6px;
  padding: 4px;
}

.filter-btn {
  background: transparent;
  border: 0;
  color: var(--muted);
  font-size: 12px;
  font-weight: 500;
  padding: 7px 14px;
  border-radius: 4px;
  cursor: pointer;
  transition: all 0.2s;
}

.filter-btn.active {
  background: rgba(225, 29, 72, 0.2);
  color: var(--pearl);
}

.crimson-btn {
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 11px 22px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  cursor: pointer;
  box-shadow: 0 6px 22px var(--crimson-glow);
}

.tournaments-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
  gap: 24px;
}

.glass-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.09);
  backdrop-filter: blur(16px);
  border-radius: 12px;
  padding: 26px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  transition:
    transform 0.25s,
    border-color 0.25s,
    box-shadow 0.25s;
}

.glass-card:hover {
  transform: translateY(-4px);
  border-color: rgba(225, 29, 72, 0.55);
  box-shadow: 0 18px 40px rgba(0, 0, 0, 0.55);
}

.card-top {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 18px;
}

.pill-format {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  padding: 4px 10px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.18);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.35);
}

.pill-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(16, 185, 129, 0.12);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.3);
}

.pulse-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
}

.card-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 30px;
  font-weight: 600;
  margin: 0 0 20px;
  color: var(--pearl);
}

.card-meta {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-bottom: 24px;
}

.meta-row {
  display: flex;
  justify-content: space-between;
  font-size: 13px;
}

.meta-label {
  font-size: 11px;
  letter-spacing: 0.12em;
  color: var(--muted);
}

.meta-value {
  font-weight: 600;
  color: var(--pearl);
}

.slot-track {
  width: 100%;
  height: 4px;
  background: rgba(255, 255, 255, 0.08);
  border-radius: 999px;
  overflow: hidden;
  margin-top: 4px;
}

.slot-fill {
  height: 100%;
  background: linear-gradient(90deg, var(--violet), var(--crimson));
  border-radius: 999px;
  transition: width 0.35s ease;
}

.card-actions {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.card-join-btn {
  width: 100%;
  background: transparent;
  border: 1px solid rgba(216, 195, 165, 0.55);
  color: var(--champagne);
  padding: 12px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  cursor: pointer;
  transition: all 0.2s;
}

.card-join-btn:hover {
  background: var(--crimson);
  border-color: var(--crimson);
  color: #fff;
}

.card-title-link {
  color: inherit;
  text-decoration: none;
}
.card-title-link:hover {
  color: var(--champagne);
}
.card-join-btn {
  display: block;
  text-align: center;
  text-decoration: none;
}
.card-join-btn.live-draft-btn {
  background: rgba(225, 29, 72, 0.22);
  border-color: #fb7185;
  color: #fff;
}
.card-join-btn.registered-btn {
  background: rgba(52, 211, 153, 0.14);
  border-color: rgba(52, 211, 153, 0.45);
  color: #34d399;
}

.admin-roster-link {
  text-align: center;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.12em;
  color: var(--muted);
  text-decoration: none;
  padding: 6px;
}

.admin-roster-link:hover {
  color: #fb7185;
}

.empty-glass {
  background: var(--bg-surface);
  border: 1px dashed rgba(255, 255, 255, 0.15);
  border-radius: 12px;
  padding: 60px 24px;
  text-align: center;
}

.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(4, 3, 8, 0.82);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 100;
}

.glass-modal {
  background: #0e0c16;
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 12px;
  width: 100%;
  max-width: 460px;
  padding: 28px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8);
}

.modal-large {
  max-width: 560px;
  max-height: 86vh;
  overflow-y: auto;
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 22px;
}

.modal-header h3 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 28px;
  margin: 4px 0 0;
}

.close-btn {
  background: transparent;
  border: 0;
  color: var(--muted);
  font-size: 26px;
  line-height: 1;
  cursor: pointer;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-group label {
  font-size: 12px;
  color: var(--muted);
}

.form-input,
.form-select {
  background: #07060b;
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 11px 12px;
  color: var(--pearl);
  font-size: 14px;
  outline: none;
}

.form-input:focus,
.form-select:focus {
  border-color: var(--crimson);
}

.account-entry-card {
  background: rgba(7, 6, 11, 0.7);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.entry-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: var(--champagne);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  padding-bottom: 8px;
}

.remove-entry-btn {
  background: transparent;
  border: 0;
  color: #fb7185;
  font-size: 12px;
  cursor: pointer;
}

.checkbox-label {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: var(--pearl);
  cursor: pointer;
}

.checkbox-label input[type='checkbox'] {
  accent-color: var(--crimson);
  width: 16px;
  height: 16px;
}

.add-account-btn {
  width: 100%;
  background: rgba(225, 29, 72, 0.08);
  border: 1px dashed rgba(225, 29, 72, 0.45);
  color: #fb7185;
  padding: 11px;
  border-radius: 6px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.error-banner {
  background: rgba(225, 29, 72, 0.16);
  border: 1px solid var(--crimson);
  color: #fda4af;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 12px;
  margin-top: 8px;
}

.ghost-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--muted);
  padding: 11px 18px;
  border-radius: 4px;
  font-size: 12px;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  cursor: pointer;
}
</style>
