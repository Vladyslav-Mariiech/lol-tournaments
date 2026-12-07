<script setup lang="ts">
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import type { AppLocale } from '@/i18n'

interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

interface HeaderTournament {
  id: number
  name: string
  format: string
  startDate: string | null
}

interface PaletteCommand {
  id: string
  label: string
  meta?: string
  accent?: boolean
  action: () => void
}

const authStore = useAuthStore()
const router = useRouter()
const route = useRoute()
const { t, locale } = useI18n({ useScope: 'global' })

const showMoreMenu = ref(false)
const showMobileMenu = ref(false)
const showProfileMenu = ref(false)
const showPalette = ref(false)
const searchQuery = ref('')
const selectedIndex = ref(0)
const paletteInputRef = ref<HTMLInputElement | null>(null)

const userAccounts = ref<LolAccount[]>([])
const tournaments = ref<HeaderTournament[]>([])

const primaryAccount = computed<LolAccount | null>(() => {
  return userAccounts.value.find((a) => a.isPrimary) || userAccounts.value[0] || null
})

const latestTournament = computed<HeaderTournament | null>(() => {
  if (tournaments.value.length === 0) return null
  const sorted = [...tournaments.value].sort((a, b) => {
    const tA = a.startDate ? new Date(a.startDate.replace(' ', 'T')).getTime() : Infinity
    const tB = b.startDate ? new Date(b.startDate.replace(' ', 'T')).getTime() : Infinity
    return tA - tB
  })
  return sorted[0] ?? null
})

const allCommands = computed<PaletteCommand[]>(() => {
  const list: PaletteCommand[] = [
    {
      id: 'nav-home',
      label: t('header.home'),
      meta: '/',
      action: () => router.push('/'),
    },
    {
      id: 'nav-tournaments',
      label: t('header.tournaments'),
      meta: tournaments.value.length > 0 ? `${tournaments.value.length}` : '/tournaments',
      action: () => router.push('/tournaments'),
    },
  ]

  if (authStore.isAdmin) {
    list.push({
      id: 'admin-panel',
      label: t('header.adminPanel'),
      meta: '/admin',
      accent: true,
      action: () => router.push('/admin'),
    })

    list.push({
      id: 'admin-create',
      label: t('header.createTournament'),
      meta: 'ADMIN',
      accent: true,
      action: () => router.push({ path: '/tournaments', query: { create: '1' } }),
    })

    for (const item of tournaments.value) {
      list.push({
        id: `admin-roster-${item.id}`,
        label: t('header.moderateRegistrations', { name: item.name }),
        meta: item.format,
        action: () => router.push(`/admin/tournaments/${item.id}/registrations`),
      })
    }
  }

  list.push({
    id: 'toggle-lang',
    label: t('header.switchLanguage'),
    meta: locale.value === 'ru' ? 'RU → EN' : 'EN → RU',
    action: () => setLocale(locale.value === 'ru' ? 'en' : 'ru'),
  })

  return list
})

const filteredCommands = computed<PaletteCommand[]>(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return allCommands.value
  return allCommands.value.filter(
    (cmd) =>
      cmd.label.toLowerCase().includes(q) || (cmd.meta && cmd.meta.toLowerCase().includes(q)),
  )
})

watch(searchQuery, () => {
  selectedIndex.value = 0
})

function setLocale(lang: AppLocale) {
  locale.value = lang
  localStorage.setItem('locale', lang)
  document.documentElement.lang = lang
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
  showMoreMenu.value = false
  showMobileMenu.value = false
  showProfileMenu.value = false
}

function toggleMoreMenu() {
  const next = !showMoreMenu.value
  closeAllMenus()
  showMoreMenu.value = next
}

function toggleMobileMenu() {
  const next = !showMobileMenu.value
  closeAllMenus()
  showMobileMenu.value = next
}

function toggleProfileMenu() {
  const next = !showProfileMenu.value
  closeAllMenus()
  showProfileMenu.value = next
}

async function openPalette() {
  closeAllMenus()
  searchQuery.value = ''
  selectedIndex.value = 0
  showPalette.value = true
  await nextTick()
  paletteInputRef.value?.focus()
}

function closePalette() {
  showPalette.value = false
}

function runCommand(cmd: PaletteCommand | undefined) {
  if (!cmd) return
  closePalette()
  cmd.action()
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

function handleGlobalKeydown(e: KeyboardEvent) {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault()
    if (showPalette.value) {
      closePalette()
    } else {
      openPalette()
    }
    return
  }

  if (!showPalette.value) return

  if (e.key === 'Escape') {
    e.preventDefault()
    closePalette()
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    const total = filteredCommands.value.length
    if (total > 0) {
      selectedIndex.value = (selectedIndex.value + 1) % total
    }
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    const total = filteredCommands.value.length
    if (total > 0) {
      selectedIndex.value = (selectedIndex.value - 1 + total) % total
    }
  } else if (e.key === 'Enter') {
    e.preventDefault()
    runCommand(filteredCommands.value[selectedIndex.value])
  }
}

const { connect: connectTournamentsLive } = useTopicRealtime('/tournaments/events', () => {
  void fetchHeaderTournaments()
})

onMounted(async () => {
  document.documentElement.lang = locale.value
  document.addEventListener('click', handleDocumentClick)
  document.addEventListener('keydown', handleGlobalKeydown)
  connectTournamentsLive()

  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await Promise.all([fetchUserAccounts(), fetchHeaderTournaments()])
})

onUnmounted(() => {
  document.removeEventListener('click', handleDocumentClick)
  document.removeEventListener('keydown', handleGlobalKeydown)
})
</script>

<template>
  <header class="editorial-header" :class="{ solid: route.path !== '/' }">
    <!-- Левая колонка: открытая навигация + гибридный дропдаун "Ещё" -->
    <div class="header-left">
      <nav class="desktop-nav" aria-label="Primary navigation">
        <router-link to="/" class="nav-item" exact-active-class="is-active">
          {{ $t('header.home') }}
        </router-link>

        <router-link to="/tournaments" class="nav-item" active-class="is-active">
          <span>{{ $t('header.tournaments') }}</span>
          <span v-if="tournaments.length > 0" class="nav-badge">
            {{ tournaments.length }}
          </span>
        </router-link>

        <router-link
          v-if="authStore.isAdmin"
          to="/admin"
          class="nav-item admin-nav-link"
          active-class="is-active"
        >
          <span>{{ $t('header.adminShort') }}</span>
        </router-link>

        <div class="dropdown-wrapper">
          <button
            type="button"
            class="nav-item more-trigger"
            :class="{ 'is-open': showMoreMenu }"
            @click.stop="toggleMoreMenu"
          >
            <span>{{ $t('header.more') }}</span>
            <span class="chevron" :class="{ open: showMoreMenu }">▾</span>
          </button>

          <div v-if="showMoreMenu" class="editorial-dropdown left-dropdown">
            <div class="dropdown-section-label">{{ $t('header.quickActions') }}</div>

            <button type="button" class="dropdown-action space-between" @click="openPalette">
              <span>{{ $t('header.commandPalette') }}</span>
              <kbd class="kbd-hint">Ctrl K</kbd>
            </button>

            <template v-if="authStore.isAdmin">
              <div class="dropdown-divider"></div>
              <div class="dropdown-section-label">{{ $t('header.adminSection') }}</div>

              <router-link to="/admin" @click="closeAllMenus">
                {{ $t('header.adminPanel') }}
              </router-link>

              <button type="button" class="dropdown-action accent" @click="handleCreateClick">
                {{ $t('header.createTournament') }}
              </button>

              <router-link
                v-if="latestTournament"
                :to="`/admin/tournaments/${latestTournament.id}/registrations`"
                @click="closeAllMenus"
              >
                {{ $t('header.moderateRegistrations', { name: latestTournament.name }) }}
              </router-link>
            </template>

            <div class="dropdown-status-foot">
              <span class="status-dot"></span>
              <span>{{ $t('header.seasonStatus') }}</span>
            </div>
          </div>
        </div>
      </nav>

      <!-- Компактное меню для планшетов и мобильных (< 960px) -->
      <div class="mobile-nav dropdown-wrapper">
        <button type="button" class="menu-trigger" @click.stop="toggleMobileMenu">
          <span>{{ $t('header.menu') }}</span>
          <span class="chevron" :class="{ open: showMobileMenu }">▾</span>
        </button>

        <div v-if="showMobileMenu" class="editorial-dropdown left-dropdown">
          <router-link to="/" @click="closeAllMenus">{{ $t('header.home') }}</router-link>
          <router-link to="/tournaments" @click="closeAllMenus">
            {{ $t('header.tournaments') }}
          </router-link>

          <button type="button" class="dropdown-action" @click="openPalette">
            {{ $t('header.commandPalette') }}
          </button>

          <template v-if="authStore.isAdmin">
            <div class="dropdown-divider"></div>
            <router-link to="/admin" @click="closeAllMenus">
              {{ $t('header.adminPanel') }}
            </router-link>
            <button type="button" class="dropdown-action accent" @click="handleCreateClick">
              {{ $t('header.createTournament') }}
            </button>
            <router-link
              v-if="latestTournament"
              :to="`/admin/tournaments/${latestTournament.id}/registrations`"
              @click="closeAllMenus"
            >
              {{ $t('header.moderateRegistrations', { name: latestTournament.name }) }}
            </router-link>
          </template>
        </div>
      </div>
    </div>

    <!-- Центральная колонка: журнальный логотип -->
    <router-link to="/" class="brand-wordmark">
      <span class="brand-sub">K/DA • DRAFT LEAGUE</span>
      <span class="brand-main">LOL TOURNAMENTS</span>
    </router-link>

    <!-- Правая колонка: переключатель языка + вход / капсула игрока -->
    <div class="header-right">
      <div class="lang-switch" :aria-label="$t('header.language')">
        <button
          type="button"
          class="lang-btn"
          :class="{ active: locale === 'ru' }"
          @click="setLocale('ru')"
        >
          RU
        </button>
        <span class="lang-divider">/</span>
        <button
          type="button"
          class="lang-btn"
          :class="{ active: locale === 'en' }"
          @click="setLocale('en')"
        >
          EN
        </button>
      </div>

      <button
        v-if="!authStore.isAuthenticated"
        type="button"
        class="editorial-outline-btn"
        @click="authStore.login"
      >
        {{ $t('header.loginDiscord') }}
      </button>

      <div v-else class="profile-cluster dropdown-wrapper">
        <div v-if="primaryAccount" class="riot-pill" :title="$t('header.primaryAccountHint')">
          <span class="riot-dot"></span>
          <span class="riot-id">{{ primaryAccount.riotId }}</span>
          <span v-if="primaryAccount.lolRank" class="riot-rank">
            {{ primaryAccount.lolRank.split(' (')[0] }}
          </span>
        </div>

        <button type="button" class="profile-trigger" @click.stop="toggleProfileMenu">
          <img :src="authStore.avatarUrl" alt="Avatar" class="user-avatar" />
          <span class="user-name">{{ authStore.user?.username }}</span>
          <span v-if="authStore.isAdmin" class="admin-tag">ADMIN</span>
          <span class="chevron" :class="{ open: showProfileMenu }">▾</span>
        </button>

        <div v-if="showProfileMenu" class="editorial-dropdown right-dropdown">
          <div class="dropdown-header-info">
            <span>{{ $t('header.linkedAccounts') }}</span>
            <strong>{{ userAccounts.length }}</strong>
          </div>

          <router-link
            v-if="authStore.isAdmin"
            to="/admin"
            class="dropdown-action"
            @click="closeAllMenus"
          >
            {{ $t('header.adminPanel') }}
          </router-link>

          <button type="button" class="dropdown-action" @click="toggleDevAdmin">
            {{ authStore.isAdmin ? $t('header.revokeAdmin') : $t('header.grantAdmin') }}
          </button>

          <button type="button" class="dropdown-action danger" @click="authStore.logout">
            {{ $t('header.logout') }}
          </button>
        </div>
      </div>
    </div>
  </header>

  <!-- Модальная палитра быстрого перехода (Ctrl + K) -->
  <Teleport to="body">
    <div v-if="showPalette" class="palette-backdrop" @click.self="closePalette">
      <div class="palette-box" role="dialog" aria-modal="true">
        <div class="palette-input-row">
          <span class="palette-prompt">⌘</span>
          <input
            ref="paletteInputRef"
            v-model="searchQuery"
            type="text"
            class="palette-input"
            :placeholder="$t('header.searchPlaceholder')"
          />
          <kbd class="kbd-hint">ESC</kbd>
        </div>

        <div class="palette-list">
          <div v-if="filteredCommands.length === 0" class="palette-empty">
            {{ $t('header.noResults') }}
          </div>

          <button
            v-for="(cmd, idx) in filteredCommands"
            :key="cmd.id"
            type="button"
            class="palette-item"
            :class="{ selected: idx === selectedIndex, accent: cmd.accent }"
            @mouseenter="selectedIndex = idx"
            @click="runCommand(cmd)"
          >
            <span>{{ cmd.label }}</span>
            <span v-if="cmd.meta" class="palette-meta">{{ cmd.meta }}</span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.editorial-header {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 40;
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  gap: 20px;
  align-items: center;
  padding: 20px 5%;
  background: linear-gradient(180deg, rgba(7, 6, 11, 0.85) 0%, rgba(7, 6, 11, 0) 100%);
  backdrop-filter: blur(6px);
}

.editorial-header.solid {
  background: rgba(7, 6, 11, 0.92);
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.header-left {
  justify-self: start;
}

.header-right {
  justify-self: end;
  display: flex;
  align-items: center;
  gap: 16px;
}

.dropdown-wrapper {
  position: relative;
}

/* ============================================================================
   ОТКРЫТАЯ ДЕСКТОП-НАВИГАЦИЯ + EDITORIAL HOVER DIMMING
   ============================================================================ */
.desktop-nav {
  display: flex;
  align-items: center;
  gap: 24px;
}

.desktop-nav:hover .nav-item {
  opacity: 0.42;
}

.desktop-nav .nav-item:hover,
.desktop-nav .nav-item.is-active,
.desktop-nav .nav-item.is-open {
  opacity: 1;
}

.nav-item {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 7px;
  background: transparent;
  border: 0;
  padding: 8px 2px;
  color: #f4f1f8;
  text-decoration: none;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  cursor: pointer;
  transition:
    opacity 0.2s ease,
    color 0.2s ease;
}

.nav-item:hover,
.nav-item.is-open {
  color: #d8c3a5;
}

.nav-item.is-active {
  color: #d8c3a5;
}

.nav-item.admin-nav-link {
  color: #fcd34d;
}

.nav-item.admin-nav-link:hover,
.nav-item.admin-nav-link.is-active {
  color: #fde68a;
}

.nav-item.is-active::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 1px;
  background: linear-gradient(90deg, #e11d48, #d8c3a5);
}

.nav-badge {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.04em;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(225, 29, 72, 0.2);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.42);
}

.mobile-nav {
  display: none;
}

.menu-trigger {
  background: transparent;
  border: 0;
  color: #f4f1f8;
  font-size: 12px;
  font-weight: 500;
  letter-spacing: 0.2em;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 8px 4px;
  transition: color 0.2s;
}

.menu-trigger:hover {
  color: #d8c3a5;
}

.chevron {
  font-size: 11px;
  transition: transform 0.2s;
}

.chevron.open {
  transform: rotate(180deg);
}

/* ============================================================================
   ЛОГОТИП И ПРАВЫЙ КЛАСТЕР
   ============================================================================ */
.brand-wordmark {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-decoration: none;
  color: #f4f1f8;
  text-align: center;
}

.brand-sub {
  font-size: 9px;
  letter-spacing: 0.34em;
  color: #d8c3a5;
  text-transform: uppercase;
  margin-bottom: 2px;
}

.brand-main {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 24px;
  font-weight: 400;
  letter-spacing: 0.22em;
  line-height: 1;
}

.lang-switch {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  border-radius: 999px;
  background: rgba(14, 12, 22, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.lang-btn {
  background: transparent;
  border: 0;
  padding: 0;
  color: #9892a6;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.14em;
  cursor: pointer;
  transition: color 0.2s;
}

.lang-btn:hover {
  color: #f4f1f8;
}

.lang-btn.active {
  color: #d8c3a5;
  text-shadow: 0 0 10px rgba(216, 195, 165, 0.45);
}

.lang-divider {
  color: rgba(255, 255, 255, 0.2);
  font-size: 11px;
  user-select: none;
}

.editorial-outline-btn {
  background: rgba(7, 6, 11, 0.5);
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: #f4f1f8;
  padding: 9px 18px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.16em;
  cursor: pointer;
  transition: all 0.25s;
}

.editorial-outline-btn:hover {
  border-color: #e11d48;
  background: rgba(225, 29, 72, 0.16);
}

.profile-cluster {
  display: flex;
  align-items: center;
  gap: 12px;
}

.riot-pill {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 12px;
  border-radius: 999px;
  background: rgba(14, 12, 22, 0.78);
  border: 1px solid rgba(225, 29, 72, 0.35);
  font-size: 12px;
}

.riot-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #e11d48;
  box-shadow: 0 0 8px #e11d48;
}

.riot-id {
  font-weight: 600;
  color: #f4f1f8;
}

.riot-rank {
  color: #d8c3a5;
  font-size: 11px;
  padding-left: 6px;
  border-left: 1px solid rgba(255, 255, 255, 0.14);
}

.profile-trigger {
  display: flex;
  align-items: center;
  gap: 8px;
  background: rgba(14, 12, 22, 0.78);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #f4f1f8;
  padding: 5px 12px 5px 6px;
  border-radius: 999px;
  cursor: pointer;
  transition: border-color 0.2s;
}

.profile-trigger:hover {
  border-color: rgba(216, 195, 165, 0.5);
}

.user-avatar {
  width: 28px;
  height: 28px;
  border-radius: 50%;
  object-fit: cover;
}

.user-name {
  font-size: 13px;
  font-weight: 500;
}

.admin-tag {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.12em;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(225, 29, 72, 0.2);
  color: #fb7185;
  border: 1px solid rgba(225, 29, 72, 0.45);
}

/* ============================================================================
   ВЫПАДАЮЩИЕ ПАНЕЛИ
   ============================================================================ */
.editorial-dropdown {
  position: absolute;
  top: calc(100% + 12px);
  min-width: 255px;
  background: rgba(12, 10, 20, 0.96);
  border: 1px solid rgba(255, 255, 255, 0.12);
  backdrop-filter: blur(18px);
  border-radius: 10px;
  padding: 8px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  box-shadow: 0 18px 40px rgba(0, 0, 0, 0.65);
  z-index: 60;
}

.left-dropdown {
  left: 0;
}

.right-dropdown {
  right: 0;
}

.dropdown-section-label {
  padding: 6px 12px 2px;
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.2em;
  color: #9892a6;
}

.dropdown-divider {
  height: 1px;
  background: rgba(255, 255, 255, 0.08);
  margin: 4px 6px;
}

.editorial-dropdown a,
.dropdown-action {
  background: transparent;
  border: 0;
  color: #f4f1f8;
  text-decoration: none;
  font-size: 13px;
  text-align: left;
  padding: 9px 12px;
  border-radius: 6px;
  cursor: pointer;
  transition: background 0.15s;
}

.dropdown-action.space-between {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.editorial-dropdown a:hover,
.dropdown-action:hover,
.editorial-dropdown a.router-link-active {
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
  padding: 2px 6px;
}

.dropdown-status-foot {
  margin-top: 4px;
  padding: 8px 12px 4px;
  border-top: 1px solid rgba(255, 255, 255, 0.07);
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 9px;
  letter-spacing: 0.18em;
  color: #9892a6;
}

.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 8px #34d399;
}

.dropdown-header-info {
  padding: 8px 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  margin-bottom: 4px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12px;
  color: #9892a6;
}

/* ============================================================================
   МОДАЛЬНАЯ ПАЛИТРА CTRL + K
   ============================================================================ */
.palette-backdrop {
  position: fixed;
  inset: 0;
  z-index: 100;
  background: rgba(4, 3, 8, 0.72);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: flex-start;
  justify-content: center;
  padding-top: 14vh;
}

.palette-box {
  width: min(520px, 92vw);
  background: rgba(13, 11, 22, 0.98);
  border: 1px solid rgba(216, 195, 165, 0.28);
  border-radius: 12px;
  box-shadow: 0 28px 70px rgba(0, 0, 0, 0.8);
  overflow: hidden;
}

.palette-input-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.palette-prompt {
  color: #e11d48;
  font-weight: 700;
  font-size: 15px;
}

.palette-input {
  flex: 1;
  background: transparent;
  border: 0;
  outline: none;
  color: #f4f1f8;
  font-size: 14px;
}

.palette-input::placeholder {
  color: #9892a6;
}

.palette-list {
  max-height: 300px;
  overflow-y: auto;
  padding: 8px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.palette-empty {
  padding: 20px;
  text-align: center;
  font-size: 13px;
  color: #9892a6;
}

.palette-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  width: 100%;
  background: transparent;
  border: 1px solid transparent;
  color: #f4f1f8;
  padding: 10px 12px;
  border-radius: 8px;
  font-size: 13px;
  text-align: left;
  cursor: pointer;
  transition: all 0.14s ease;
}

.palette-item.selected {
  background: rgba(225, 29, 72, 0.14);
  border-color: rgba(225, 29, 72, 0.35);
  color: #fff;
}

.palette-item.accent {
  color: #fb7185;
  font-weight: 600;
}

.palette-meta {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 11px;
  color: #d8c3a5;
}

@media (max-width: 960px) {
  .desktop-nav {
    display: none;
  }
  .mobile-nav {
    display: block;
  }
}

@media (max-width: 768px) {
  .riot-pill {
    display: none;
  }
  .brand-main {
    font-size: 18px;
    letter-spacing: 0.14em;
  }
}
</style>
