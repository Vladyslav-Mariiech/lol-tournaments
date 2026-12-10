<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import HeaderCommandPalette, {
  type HeaderTournament,
} from '@/components/header/HeaderCommandPalette.vue'
import type { AppLocale } from '@/i18n'

export interface HeaderTournamentNavContext {
  id: number
  name: string
  registrationsCount?: number | null
  isDraftLive?: boolean
  isBracketLive?: boolean
}

interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

interface LocaleOption {
  code: AppLocale
  short: string
  label: string
}

const AVAILABLE_LOCALES: LocaleOption[] = [
  { code: 'ru', short: 'RU', label: 'Русский' },
  { code: 'en', short: 'EN', label: 'English' },
]

const props = withDefaults(
  defineProps<{
    tournamentNav?: HeaderTournamentNavContext | null
  }>(),
  {
    tournamentNav: null,
  },
)

const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const router = useRouter()
const route = useRoute()
const { t, locale } = useI18n({ useScope: 'global' })

const showLangMenu = ref(false)
const showProfileMenu = ref(false)
const showMobileTournamentMenu = ref(false)
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)

const userAccounts = ref<LolAccount[]>([])
const tournaments = ref<HeaderTournament[]>([])

const primaryAccount = computed<LolAccount | null>(() => {
  return userAccounts.value.find((a) => a.isPrimary) || userAccounts.value[0] || null
})

const currentLocaleOption = computed<LocaleOption>(() => {
  return (
    AVAILABLE_LOCALES.find((item) => item.code === locale.value) ?? AVAILABLE_LOCALES[0]!
  )
})

const activeTournamentSection = computed(() => {
  if (route.name === 'admin-registrations') return 'registrations'
  if (route.name === 'tournament-draft') return 'draft'
  if (route.name === 'tournament-bracket') return 'bracket'
  return 'overview'
})

function setLocale(lang: AppLocale) {
  locale.value = lang
  localStorage.setItem('locale', lang)
  document.documentElement.lang = lang
  showLangMenu.value = false
}

function toggleLanguage() {
  const idx = AVAILABLE_LOCALES.findIndex((item) => item.code === locale.value)
  const next = AVAILABLE_LOCALES[(idx + 1) % AVAILABLE_LOCALES.length] ?? AVAILABLE_LOCALES[0]!
  setLocale(next.code)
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

async function fetchHeaderTournaments() {
  try {
    const res = await fetch('/api/tournaments', { credentials: 'include' })
    if (res.ok) {
      tournaments.value = await res.json()
    }
  } catch (e) {
    console.error('Ошибка загрузки списка турниров для шапки:', e)
  }
}

async function toggleDevAdmin() {
  try {
    const res = await fetch('/api/dev/toggle-admin', {
      method: 'POST',
      credentials: 'include',
    })
    if (res.ok) {
      await authStore.fetchUser()
      showProfileMenu.value = false

      if (!authStore.isAdmin && route.path.startsWith('/admin')) {
        router.push('/tournaments')
      }
    }
  } catch (e) {
    console.error('Ошибка переключения роли:', e)
  }
}

function closeAllMenus() {
  showLangMenu.value = false
  showProfileMenu.value = false
  showMobileTournamentMenu.value = false
}

function toggleLangMenu() {
  const next = !showLangMenu.value
  closeAllMenus()
  showLangMenu.value = next
}

function toggleProfileMenu() {
  const next = !showProfileMenu.value
  closeAllMenus()
  showProfileMenu.value = next
}

function toggleMobileTournamentMenu() {
  const next = !showMobileTournamentMenu.value
  closeAllMenus()
  showMobileTournamentMenu.value = next
}

function openPalette() {
  closeAllMenus()
  void paletteRef.value?.open()
}

function handleCreateClick() {
  closeAllMenus()
  router.push({ path: '/tournaments', query: { create: '1' } })
}

function handleDocumentClick(e: MouseEvent) {
  const target = e.target as HTMLElement | null
  if (!target?.closest('.dropdown-wrapper')) {
    closeAllMenus()
  }
}

const { connect: connectTournamentsLive } = useTopicRealtime('/tournaments/events', () => {
  void fetchHeaderTournaments()
})

onMounted(async () => {
  document.documentElement.lang = locale.value
  document.addEventListener('click', handleDocumentClick)
  connectTournamentsLive()

  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await Promise.all([fetchUserAccounts(), fetchHeaderTournaments()])
})

onUnmounted(() => {
  document.removeEventListener('click', handleDocumentClick)
})
</script>

<template>
  <header
    class="app-topbar"
    :class="{
      solid: route.path !== '/' || Boolean(tournamentNav),
      'has-tournament': Boolean(tournamentNav),
    }"
  >
    <!-- ЛЕВАЯ ЧАСТЬ: Бренд или контекст текущего турнира -->
    <div class="topbar-left">
      <template v-if="tournamentNav">
        <router-link to="/tournaments" class="back-tournaments-link">
          <span class="back-arrow">←</span>
          <span>{{ t('header.allTournamentsShort') }}</span>
        </router-link>

        <span class="topbar-divider" aria-hidden="true"></span>

        <router-link
          :to="`/tournaments/${tournamentNav.id}`"
          class="tournament-brand-title"
          :title="tournamentNav.name"
        >
          {{ tournamentNav.name }}
        </router-link>
      </template>

      <template v-else>
        <router-link to="/" class="brand-lockup">
          <span class="brand-emblem" aria-hidden="true"></span>
          <span class="brand-title">LOL TOURNAMENTS</span>
        </router-link>

        <span class="topbar-divider hide-xs" aria-hidden="true"></span>

        <nav class="global-links" aria-label="Primary navigation">
          <router-link to="/tournaments" class="top-link" active-class="is-active">
            {{ t('header.tournaments') }}
          </router-link>

          <router-link to="/drafter" class="top-link" active-class="is-active">
            {{ t('header.championDrafter') }}
          </router-link>

          <button
            type="button"
            class="search-trigger-btn"
            :title="t('header.commandPalette')"
            @click="openPalette"
          >
            <span>{{ t('header.searchHint') }}</span>
            <kbd>Ctrl K</kbd>
          </button>
        </nav>
      </template>
    </div>

    <!-- ЦЕНТР (ТОЛЬКО ВНУТРИ ТУРНИРА): Этапы турнира + админ-заявки -->
    <nav
      v-if="tournamentNav"
      class="tournament-stage-nav"
      aria-label="Tournament stages"
    >
      <router-link
        :to="`/tournaments/${tournamentNav.id}`"
        class="stage-tab"
        :class="{ active: activeTournamentSection === 'overview' }"
        @mouseenter="workspaceStore.fetchHub(tournamentNav.id)"
      >
        {{ t('tournamentNav.overview') }}
      </router-link>

      <router-link
        :to="`/tournaments/${tournamentNav.id}/draft`"
        class="stage-tab"
        :class="{ active: activeTournamentSection === 'draft' }"
        @mouseenter="workspaceStore.fetchDraft(tournamentNav.id)"
      >
        <span v-if="tournamentNav.isDraftLive" class="stage-live-dot" aria-hidden="true"></span>
        <span>{{ t('tournamentNav.draftRoom') }}</span>
      </router-link>

      <router-link
        :to="`/tournaments/${tournamentNav.id}/bracket`"
        class="stage-tab"
        :class="{ active: activeTournamentSection === 'bracket' }"
        @mouseenter="workspaceStore.fetchBracket(tournamentNav.id)"
      >
        <span v-if="tournamentNav.isBracketLive" class="stage-live-dot" aria-hidden="true"></span>
        <span>{{ t('tournamentNav.bracket') }}</span>
      </router-link>

      <template v-if="authStore.isAdmin">
        <span class="stage-sep" aria-hidden="true"></span>

        <router-link
          :to="`/admin/tournaments/${tournamentNav.id}/registrations`"
          class="stage-tab admin-stage"
          :class="{ active: activeTournamentSection === 'registrations' }"
          @mouseenter="workspaceStore.fetchRegistrations(tournamentNav.id)"
        >
          <span>{{ t('tournamentNav.registrations') }}</span>
          <span
            v-if="typeof tournamentNav.registrationsCount === 'number'"
            class="stage-count"
          >
            {{ tournamentNav.registrationsCount }}
          </span>
        </router-link>
      </template>
    </nav>

    <!-- ПРАВАЯ ЧАСТЬ: Компактный выбор локали (без эмодзи) + профиль -->
    <div class="topbar-right">
      <!-- Мобильное меню разделов турнира -->
      <div v-if="tournamentNav" class="mobile-stage-dropdown dropdown-wrapper">
        <button type="button" class="compact-pill-btn" @click.stop="toggleMobileTournamentMenu">
          <span>{{ t(`tournamentNav.${activeTournamentSection === 'draft' ? 'draftRoom' : activeTournamentSection}`) }}</span>
          <span class="chevron" :class="{ open: showMobileTournamentMenu }">▾</span>
        </button>

        <div v-if="showMobileTournamentMenu" class="topbar-dropdown right-dropdown">
          <router-link :to="`/tournaments/${tournamentNav.id}`" @click="closeAllMenus">
            {{ t('tournamentNav.overview') }}
          </router-link>
          <router-link :to="`/tournaments/${tournamentNav.id}/draft`" @click="closeAllMenus">
            {{ t('tournamentNav.draftRoom') }}
          </router-link>
          <router-link :to="`/tournaments/${tournamentNav.id}/bracket`" @click="closeAllMenus">
            {{ t('tournamentNav.bracket') }}
          </router-link>
          <router-link
            v-if="authStore.isAdmin"
            :to="`/admin/tournaments/${tournamentNav.id}/registrations`"
            @click="closeAllMenus"
          >
            {{ t('tournamentNav.registrations') }}
          </router-link>
        </div>
      </div>

      <!-- Масштабируемый дропдаун выбора языка -->
      <div class="dropdown-wrapper">
        <button
          type="button"
          class="locale-trigger"
          :class="{ open: showLangMenu }"
          :aria-label="t('header.language')"
          @click.stop="toggleLangMenu"
        >
          <span class="locale-code">{{ currentLocaleOption.short }}</span>
          <span class="chevron" :class="{ open: showLangMenu }">▾</span>
        </button>

        <div v-if="showLangMenu" class="topbar-dropdown locale-dropdown">
          <button
            v-for="opt in AVAILABLE_LOCALES"
            :key="opt.code"
            type="button"
            class="locale-option"
            :class="{ active: locale === opt.code }"
            @click="setLocale(opt.code)"
          >
            <span class="loc-opt-code">{{ opt.short }}</span>
            <span class="loc-opt-label">{{ opt.label }}</span>
            <span v-if="locale === opt.code" class="loc-check">✓</span>
          </button>
        </div>
      </div>

      <!-- Кнопка входа -->
      <button
        v-if="!authStore.isAuthenticated"
        type="button"
        class="login-btn"
        @click="authStore.login"
      >
        {{ t('header.loginDiscord') }}
      </button>

      <!-- Профиль пользователя (Riot-аккаунт перенесён внутрь меню) -->
      <div v-else class="dropdown-wrapper">
        <button
          type="button"
          class="profile-trigger"
          :class="{ open: showProfileMenu }"
          @click.stop="toggleProfileMenu"
        >
          <img :src="authStore.avatarUrl" alt="Avatar" class="user-avatar" />
          <span class="user-name">{{ authStore.user?.username }}</span>
          <span v-if="authStore.isAdmin" class="admin-tag">ADMIN</span>
          <span class="chevron" :class="{ open: showProfileMenu }">▾</span>
        </button>

        <div v-if="showProfileMenu" class="topbar-dropdown profile-dropdown">
          <!-- Карточка активного Riot-аккаунта -->
          <div class="account-summary-card">
            <div class="asc-top">
              <span class="asc-label">{{ t('header.activeAccountLabel') }}</span>
              <span class="asc-count">
                {{ t('header.linkedAccounts') }}: <strong>{{ userAccounts.length }}</strong>
              </span>
            </div>

            <div v-if="primaryAccount" class="asc-main">
              <span class="asc-dot"></span>
              <span class="asc-riot-id">{{ primaryAccount.riotId }}</span>
              <span v-if="primaryAccount.lolRank" class="asc-rank">
                {{ primaryAccount.lolRank.split(' (')[0] }}
              </span>
            </div>
            <div v-else class="asc-empty">
              {{ t('header.noLinkedAccount') }}
            </div>
          </div>

          <button type="button" class="dropdown-action space-between" @click="openPalette">
            <span>{{ t('header.commandPalette') }}</span>
            <kbd class="kbd-hint">Ctrl K</kbd>
          </button>

          <template v-if="authStore.isAdmin">
            <div class="dropdown-divider"></div>

            <router-link to="/admin" class="dropdown-action" @click="closeAllMenus">
              {{ t('header.adminPanel') }}
            </router-link>

            <button type="button" class="dropdown-action accent" @click="handleCreateClick">
              {{ t('header.createTournament') }}
            </button>
          </template>

          <div class="dropdown-divider"></div>

          <button type="button" class="dropdown-action" @click="toggleDevAdmin">
            {{ authStore.isAdmin ? t('header.revokeAdmin') : t('header.grantAdmin') }}
          </button>

          <button type="button" class="dropdown-action danger" @click="authStore.logout">
            {{ t('header.logout') }}
          </button>
        </div>
      </div>
    </div>
  </header>

  <HeaderCommandPalette
    ref="paletteRef"
    :tournaments="tournaments"
    @switch-language="toggleLanguage"
  />
</template>

<style scoped>
.app-topbar {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 45;
  height: 56px;
  padding: 0 3.5%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  background: linear-gradient(180deg, rgba(7, 6, 11, 0.88) 0%, rgba(7, 6, 11, 0.45) 100%);
  backdrop-filter: blur(12px);
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  transition: background 0.2s ease, border-color 0.2s ease;
}

.app-topbar.solid {
  background: rgba(9, 8, 15, 0.95);
  border-bottom-color: rgba(255, 255, 255, 0.08);
}

.topbar-left,
.topbar-right {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.topbar-divider {
  width: 1px;
  height: 18px;
  background: rgba(255, 255, 255, 0.11);
  flex-shrink: 0;
}

/* Бренд на общих страницах */
.brand-lockup {
  display: inline-flex;
  align-items: center;
  gap: 10px;
  text-decoration: none;
  color: #f4f1f8;
  flex-shrink: 0;
}

.brand-emblem {
  width: 10px;
  height: 10px;
  transform: rotate(45deg);
  background: linear-gradient(135deg, #e11d48, #d8c3a5);
  box-shadow: 0 0 12px rgba(225, 29, 72, 0.55);
}

.brand-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 18px;
  font-weight: 600;
  letter-spacing: 0.16em;
  color: #f4f1f8;
}

.global-links {
  display: flex;
  align-items: center;
  gap: 10px;
}

.top-link {
  padding: 6px 11px;
  border-radius: 7px;
  text-decoration: none;
  font-size: 12.5px;
  font-weight: 600;
  color: #b7b1c6;
  transition: all 0.16s ease;
}

.top-link:hover {
  color: #f4f1f8;
  background: rgba(255, 255, 255, 0.05);
}

.top-link.is-active {
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.11);
}

.search-trigger-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 10px;
  border-radius: 7px;
  background: rgba(255, 255, 255, 0.035);
  border: 1px solid rgba(255, 255, 255, 0.09);
  color: #8f899e;
  font-size: 12px;
  cursor: pointer;
  transition: all 0.16s ease;
}

.search-trigger-btn:hover {
  color: #f4f1f8;
  border-color: rgba(216, 195, 165, 0.35);
}

.search-trigger-btn kbd {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  color: #d8c3a5;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
}

/* Контекст турнира слева */
.back-tournaments-link {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 9px;
  border-radius: 7px;
  text-decoration: none;
  font-size: 12px;
  font-weight: 600;
  color: #9892a6;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  flex-shrink: 0;
  transition: all 0.16s ease;
}

.back-tournaments-link:hover {
  color: #f4f1f8;
  border-color: rgba(216, 195, 165, 0.35);
}

.back-arrow {
  color: #d8c3a5;
}

.tournament-brand-title {
  font-size: 14px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: #f4f1f8;
  text-decoration: none;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 240px;
}

.tournament-brand-title:hover {
  color: #d8c3a5;
}

/* Центральные вкладки этапов турнира */
.tournament-stage-nav {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px;
  border-radius: 9px;
  background: rgba(16, 14, 24, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.stage-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border-radius: 6px;
  text-decoration: none;
  font-size: 12.5px;
  font-weight: 600;
  color: #9892a6;
  border: 1px solid transparent;
  white-space: nowrap;
  transition: all 0.16s ease;
}

.stage-tab:hover {
  color: #f4f1f8;
  background: rgba(255, 255, 255, 0.04);
}

.stage-tab.active {
  color: #f4f1f8;
  background: rgba(216, 195, 165, 0.14);
  border-color: rgba(216, 195, 165, 0.36);
}

.stage-sep {
  width: 1px;
  height: 16px;
  margin: 0 2px;
  background: rgba(255, 255, 255, 0.1);
}

.stage-count {
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.08);
  color: #d8c3a5;
}

.stage-live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 7px rgba(52, 211, 153, 0.85);
}

/* Правый блок: локаль и профиль */
.dropdown-wrapper {
  position: relative;
}

.locale-trigger,
.compact-pill-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  height: 34px;
  padding: 0 11px;
  border-radius: 8px;
  background: rgba(16, 14, 24, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.06em;
  cursor: pointer;
  transition: all 0.16s ease;
}

.locale-trigger:hover,
.locale-trigger.open,
.compact-pill-btn:hover {
  color: #f4f1f8;
  border-color: rgba(216, 195, 165, 0.4);
}

.locale-code {
  color: #d8c3a5;
}

.chevron {
  font-size: 10px;
  color: #8f899e;
  transition: transform 0.18s ease;
}

.chevron.open {
  transform: rotate(180deg);
}

.login-btn {
  height: 34px;
  padding: 0 14px;
  border-radius: 8px;
  background: rgba(225, 29, 72, 0.16);
  border: 1px solid rgba(225, 29, 72, 0.45);
  color: #f4f1f8;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.18s ease;
}

.login-btn:hover {
  background: rgba(225, 29, 72, 0.28);
  border-color: #e11d48;
}

.profile-trigger {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 36px;
  padding: 0 11px 0 5px;
  border-radius: 999px;
  background: rgba(16, 14, 24, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: #f4f1f8;
  cursor: pointer;
  transition: border-color 0.18s ease;
}

.profile-trigger:hover,
.profile-trigger.open {
  border-color: rgba(216, 195, 165, 0.45);
}

.user-avatar {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  object-fit: cover;
}

.user-name {
  font-size: 12.5px;
  font-weight: 600;
}

.admin-tag {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.1em;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(225, 29, 72, 0.2);
  color: #fb7185;
  border: 1px solid rgba(225, 29, 72, 0.42);
}

/* Выпадающие панели */
.topbar-dropdown {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  background: rgba(13, 11, 21, 0.98);
  border: 1px solid rgba(255, 255, 255, 0.12);
  backdrop-filter: blur(18px);
  border-radius: 11px;
  padding: 6px;
  display: flex;
  flex-direction: column;
  gap: 3px;
  box-shadow: 0 18px 40px rgba(0, 0, 0, 0.7);
  z-index: 70;
}

.locale-dropdown {
  min-width: 158px;
}

.locale-option {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  padding: 7px 10px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: #b7b1c6;
  font-size: 12.5px;
  text-align: left;
  cursor: pointer;
  transition: background 0.14s ease, color 0.14s ease;
}

.locale-option:hover {
  background: rgba(255, 255, 255, 0.06);
  color: #f4f1f8;
}

.locale-option.active {
  background: rgba(216, 195, 165, 0.12);
  color: #f4f1f8;
}

.loc-opt-code {
  width: 24px;
  font-size: 11px;
  font-weight: 800;
  color: #d8c3a5;
}

.loc-opt-label {
  flex: 1;
}

.loc-check {
  font-size: 11px;
  color: #34d399;
}

.profile-dropdown {
  min-width: 272px;
}

.account-summary-card {
  padding: 10px 11px;
  margin-bottom: 4px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.asc-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 10.5px;
  color: #8f899e;
  margin-bottom: 6px;
}

.asc-count strong {
  color: #d8c3a5;
}

.asc-main {
  display: flex;
  align-items: center;
  gap: 8px;
}

.asc-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #e11d48;
  box-shadow: 0 0 8px #e11d48;
  flex-shrink: 0;
}

.asc-riot-id {
  font-size: 13px;
  font-weight: 700;
  color: #f4f1f8;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.asc-rank {
  margin-left: auto;
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 10.5px;
  font-weight: 700;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.12);
}

.asc-empty {
  font-size: 12px;
  color: #7d778c;
}

.dropdown-divider {
  height: 1px;
  background: rgba(255, 255, 255, 0.08);
  margin: 3px 6px;
}

.topbar-dropdown a,
.dropdown-action {
  background: transparent;
  border: 0;
  color: #f4f1f8;
  text-decoration: none;
  font-size: 12.5px;
  text-align: left;
  padding: 8px 11px;
  border-radius: 7px;
  cursor: pointer;
  transition: background 0.14s ease;
}

.dropdown-action.space-between {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.topbar-dropdown a:hover,
.dropdown-action:hover,
.topbar-dropdown a.router-link-active {
  background: rgba(255, 255, 255, 0.06);
}

.dropdown-action.accent {
  color: #fb7185;
  font-weight: 600;
}

.dropdown-action.danger {
  color: #f87171;
}

.kbd-hint {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  color: #d8c3a5;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 4px;
  padding: 1px 5px;
}

.mobile-stage-dropdown {
  display: none;
}

@media (max-width: 1040px) {
  .tournament-stage-nav {
    display: none;
  }
  .mobile-stage-dropdown {
    display: block;
  }
  .tournament-brand-title {
    max-width: 160px;
  }
}

@media (max-width: 680px) {
  .search-trigger-btn,
  .user-name,
  .hide-xs {
    display: none;
  }
  .brand-title {
    font-size: 15px;
    letter-spacing: 0.12em;
  }
}
</style>
