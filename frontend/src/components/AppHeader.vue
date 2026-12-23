<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useAppearance, type ThemeId } from '@/composables/useAppearance'
import type { AppLocale } from '@/i18n'

export interface HeaderTournamentNavContext {
  id: number
  name: string
  registrationsCount?: number | null
  isDraftLive?: boolean
  isBracketLive?: boolean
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

withDefaults(
  defineProps<{
    tournamentNav?: HeaderTournamentNavContext | null
  }>(),
  {
    tournamentNav: null,
  },
)

const emit = defineEmits<{
  openPalette: []
}>()

const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const router = useRouter()
const route = useRoute()
const { t, locale } = useI18n({ useScope: 'global' })

const { themes, activeTheme, isWinterTheme, setTheme } = useAppearance()

const showThemeMenu = ref(false)
const showLangMenu = ref(false)
const showProfileMenu = ref(false)
const showMobileTournamentMenu = ref(false)
const showMobileNavMenu = ref(false)

const currentThemeObj = computed(() => themes.find((t) => t.id === activeTheme.value) ?? themes[0]!)

const currentLocaleOption = computed<LocaleOption>(() => {
  return (
    AVAILABLE_LOCALES.find((item) => item.code === locale.value) ?? AVAILABLE_LOCALES[0]!
  )
})

const isTournamentOverview = computed(() => route.name === 'tournament-detail')
const isDrafterRoom = computed(() => route.name === 'champion-drafter-room')

function setLocale(lang: AppLocale) {
  locale.value = lang
  localStorage.setItem('locale', lang)
  document.documentElement.lang = lang
  showLangMenu.value = false
}

type DevRoleOption = 'ROLE_OWNER' | 'ROLE_ADMIN' | 'ROLE_ORGANIZER' | 'ROLE_USER'

const DEV_ROLE_OPTIONS: Array<{ value: DevRoleOption; label: string }> = [
  { value: 'ROLE_OWNER', label: 'OWNER' },
  { value: 'ROLE_ADMIN', label: 'ADMIN' },
  { value: 'ROLE_ORGANIZER', label: 'ORG' },
  { value: 'ROLE_USER', label: 'USER' },
]

const currentDevRole = computed<DevRoleOption>(() => {
  if (authStore.isOwner) return 'ROLE_OWNER'
  if (authStore.isAdmin) return 'ROLE_ADMIN'
  if (authStore.isOrganizer) return 'ROLE_ORGANIZER'
  return 'ROLE_USER'
})

async function setDevRole(role: DevRoleOption) {
  if (currentDevRole.value === role) return
  try {
    const res = await fetch('/api/dev/set-role', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({ role }),
    })
    if (res.ok) {
      await authStore.fetchUser()
      const isTournamentRoute =
        route.path.startsWith('/tournaments/') || route.path.startsWith('/admin/tournaments/')
      const rawId = isTournamentRoute ? Number(route.params.id) : NaN
      const activeId = Number.isInteger(rawId) && rawId > 0 ? rawId : null
      await workspaceStore.refreshAfterAuthChange(activeId)
      showProfileMenu.value = false

      if (!authStore.canManageUsers && route.path === '/admin') {
        router.push('/tournaments')
      } else if (
        activeId &&
        route.path.startsWith('/admin/tournaments/') &&
        workspaceStore.entries[activeId]?.tournamentMeta?.canManage === false
      ) {
        router.replace(`/tournaments/${activeId}`)
      }
    }
  } catch (e) {
    console.error('Ошибка переключения роли:', e)
  }
}

function closeAllMenus() {
  showThemeMenu.value = false
  showLangMenu.value = false
  showProfileMenu.value = false
  showMobileTournamentMenu.value = false
  showMobileNavMenu.value = false
}

function toggleThemeMenu() {
  const next = !showThemeMenu.value
  closeAllMenus()
  showThemeMenu.value = next
}

function selectTheme(id: ThemeId) {
  setTheme(id)
  showThemeMenu.value = false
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

function toggleMobileNavMenu() {
  const next = !showMobileNavMenu.value
  closeAllMenus()
  showMobileNavMenu.value = next
}

watch(() => route.fullPath, closeAllMenus)

function openPalette() {
  closeAllMenus()
  emit('openPalette')
}

function handleDocumentClick(e: MouseEvent) {
  const target = e.target as HTMLElement | null
  if (!target?.closest('.dropdown-wrapper')) {
    closeAllMenus()
  }
}

onMounted(async () => {
  document.documentElement.lang = locale.value
  document.addEventListener('click', handleDocumentClick)

  if (!authStore.isInitialized && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await workspaceStore.fetchTournamentsList()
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
        <router-link
          :to="
            isDrafterRoom
              ? `/tournaments/${tournamentNav.id}/bracket`
              : isTournamentOverview
                ? '/tournaments'
                : `/tournaments/${tournamentNav.id}`
          "
          class="back-tournaments-link"
          :class="{ 'is-context-return': !isTournamentOverview }"
          @mouseenter="workspaceStore.prefetch(tournamentNav.id, { bracket: isDrafterRoom })"
        >
          <span class="back-arrow">←</span>
          <span>
            {{
              isDrafterRoom
                ? t('header.backToBracket')
                : isTournamentOverview
                  ? t('header.allTournamentsShort')
                  : t('tournamentNav.overview')
            }}
          </span>
        </router-link>

        <span class="topbar-divider" aria-hidden="true"></span>

        <span class="tournament-brand-title" :title="tournamentNav.name">
          {{ tournamentNav.name }}
        </span>

        <div id="header-draft-status-slot" class="header-draft-status-slot"></div>
      </template>

      <template v-else>
        <router-link to="/" class="brand-lockup">
          <span class="brand-emblem" aria-hidden="true"></span>
          <span class="brand-title">NEXUS</span>
        </router-link>

        <span class="topbar-divider hide-xs" aria-hidden="true"></span>

        <nav class="global-links" aria-label="Primary navigation">
          <router-link
            to="/tournaments"
            class="top-link"
            active-class="is-active"
            @mouseenter="workspaceStore.fetchTournamentsList()"
          >
            {{ t('header.tournaments') }}
          </router-link>

          <router-link to="/drafter" class="top-link" active-class="is-active">
            {{ t('header.championDrafter') }}
          </router-link>
        </nav>
      </template>
    </div>

    <span v-if="tournamentNav" class="mobile-slots-break" aria-hidden="true"></span>

    <!-- ПРАВАЯ ЧАСТЬ: Компактный выбор локали (без эмодзи) + профиль -->
    <div class="topbar-right">
      <div
        v-if="tournamentNav"
        id="header-draft-controls-slot"
        class="header-draft-controls-slot"
      ></div>

      <!-- Переключатель палитры тем -->
      <div class="dropdown-wrapper theme-dropdown-wrap">
        <button
          type="button"
          class="theme-trigger"
          :class="{ open: showThemeMenu }"
          :title="locale === 'en' ? 'Color theme' : 'Палитра интерфейса'"
          @click.stop="toggleThemeMenu"
        >
          <span
            class="theme-dot"
            :style="{
              background: currentThemeObj.primarySwatch,
              boxShadow: '0 0 0 1.5px ' + currentThemeObj.secondarySwatch,
            }"
          ></span>
          <span class="theme-trigger-name hide-xs">{{ currentThemeObj.name }}</span>
          <span class="chevron" :class="{ open: showThemeMenu }">▾</span>
        </button>

        <div v-if="showThemeMenu" class="topbar-dropdown theme-dropdown">
          <div class="dropdown-section-label">
            {{ locale === 'en' ? 'INTERFACE THEME' : 'ПАЛИТРА ИНТЕРФЕЙСА' }}
          </div>
          <button
            v-for="item in themes"
            :key="item.id"
            type="button"
            class="theme-option"
            :class="{ active: activeTheme === item.id }"
            @click="selectTheme(item.id)"
          >
            <span
              class="theme-swatch-pair"
              :style="{ background: item.canvasSwatch }"
            >
              <span class="sw-dot" :style="{ background: item.primarySwatch }"></span>
              <span class="sw-dot" :style="{ background: item.secondarySwatch }"></span>
            </span>
            <span class="theme-opt-text">
              <strong>{{ item.name }}</strong>
              <small>{{ locale === 'en' ? item.subtitleEn : item.subtitleRu }}</small>
            </span>
            <svg
              v-if="activeTheme === item.id"
              class="loc-check"
              width="12"
              height="12"
              viewBox="0 0 16 16"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M3.2 8.4L6.4 11.6L12.8 4.8"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </button>
        </div>
      </div>

      <!-- Масштабируемый дропдаун выбора языка -->
      <div class="dropdown-wrapper locale-dropdown-wrap">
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
            <svg
              v-if="locale === opt.code"
              class="loc-check"
              width="12"
              height="12"
              viewBox="0 0 16 16"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M3.2 8.4L6.4 11.6L12.8 4.8"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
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
        <span class="login-label-full">{{ t('header.loginDiscord') }}</span>
        <span class="login-label-short">{{ locale === 'en' ? 'Sign in' : 'Войти' }}</span>
      </button>

      <!-- Профиль пользователя (Riot-аккаунт перенесён внутрь меню) -->
      <div v-else class="dropdown-wrapper profile-dropdown-wrap">
        <button
          type="button"
          class="profile-trigger"
          :class="{ open: showProfileMenu }"
          @click.stop="toggleProfileMenu"
        >
          <img :src="authStore.avatarUrl" alt="Avatar" class="user-avatar" />
          <span class="user-name">{{ authStore.user?.username }}</span>
          <span v-if="authStore.isOwner" class="admin-tag">OWNER</span>
          <span v-else-if="authStore.isAdmin" class="admin-tag">ADMIN</span>
          <span v-else-if="authStore.isOrganizer" class="admin-tag">ORG</span>
          <span class="chevron" :class="{ open: showProfileMenu }">▾</span>
        </button>

        <div v-if="showProfileMenu" class="topbar-dropdown profile-dropdown">
          <router-link to="/profile" class="dropdown-action" @click="closeAllMenus">
            {{ t('header.profileSettings') }}
          </router-link>

          <template v-if="authStore.canManageUsers">
            <div class="dropdown-divider"></div>

            <router-link
              to="/admin"
              class="dropdown-action"
              @click="closeAllMenus"
            >
              {{ t('header.adminPanel') }}
            </router-link>
          </template>

          <template v-if="authStore.isDev">
            <div class="dropdown-divider"></div>

            <div class="dev-role-box" @click.stop>
              <span class="dev-role-caption">DEV ROLE</span>
              <div class="dev-role-grid">
                <button
                  v-for="opt in DEV_ROLE_OPTIONS"
                  :key="opt.value"
                  type="button"
                  class="dev-role-pill"
                  :class="{ active: currentDevRole === opt.value }"
                  @click="setDevRole(opt.value)"
                >
                  {{ opt.label }}
                </button>
              </div>
            </div>
          </template>

          <div class="dropdown-divider"></div>

          <button type="button" class="dropdown-action danger" @click="authStore.logout">
            {{ t('header.logout') }}
          </button>
        </div>
      </div>
      <!-- Мобильное меню навигации (общие страницы) -->
      <div v-if="!tournamentNav" class="dropdown-wrapper mobile-nav-wrapper">
        <button
          type="button"
          class="mobile-nav-trigger"
          :class="{ open: showMobileNavMenu }"
          :aria-label="locale === 'en' ? 'Menu' : 'Меню'"
          :aria-expanded="showMobileNavMenu"
          @click.stop="toggleMobileNavMenu"
        >
          <svg
            v-if="!showMobileNavMenu"
            width="16"
            height="16"
            viewBox="0 0 16 16"
            fill="none"
            aria-hidden="true"
          >
            <path
              d="M2.5 4.25H13.5M2.5 8H13.5M2.5 11.75H13.5"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
            />
          </svg>
          <svg
            v-else
            width="16"
            height="16"
            viewBox="0 0 16 16"
            fill="none"
            aria-hidden="true"
          >
            <path
              d="M4 4L12 12M12 4L4 12"
              stroke="currentColor"
              stroke-width="1.6"
              stroke-linecap="round"
            />
          </svg>
        </button>

        <div v-if="showMobileNavMenu" class="topbar-dropdown mobile-nav-dropdown">
          <router-link to="/tournaments" class="dropdown-action" @click="closeAllMenus">
            {{ t('header.tournaments') }}
          </router-link>
          <router-link to="/drafter" class="dropdown-action" @click="closeAllMenus">
            {{ t('header.championDrafter') }}
          </router-link>
        </div>
      </div>
    </div>
  <div v-if="isWinterTheme" class="header-winter-fx" aria-hidden="true">
    <span
      v-for="n in 16"
      :key="n"
      class="header-flake"
      :style="{
        left: ((n * 6.1) % 98) + '%',
        animationDuration: (5.5 + (n % 5) * 1.1) + 's',
        animationDelay: -(n * 0.7) + 's',
        width: (n % 3 === 0 ? 3 : 2) + 'px',
        height: (n % 3 === 0 ? 3 : 2) + 'px',
        opacity: (0.28 + (n % 4) * 0.1).toFixed(2)
      }"
    ></span>
    <div class="header-frost-line"></div>
  </div>
  </header>
</template>

<style scoped>
.app-topbar {
  position: sticky;
  top: 0;
  z-index: 45;
  width: 100%;
  flex-shrink: 0;
  height: var(--header-height, 56px);
  padding: 0 3.5%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  background: linear-gradient(180deg, rgba(var(--bg-deep-rgb), 0.88) 0%, rgba(var(--bg-deep-rgb), 0.45) 100%);
  backdrop-filter: blur(12px);
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  transition: background 0.2s ease, border-color 0.2s ease;
}

.app-topbar.solid {
  background: rgba(var(--bg-deep-rgb), 0.95);
  border-bottom-color: rgba(255, 255, 255, 0.08);
}

.topbar-left,
.topbar-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

.topbar-left {
  flex: 1;
  min-width: 0;
}

.topbar-right {
  flex-shrink: 0;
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
  color: var(--text-primary);
  flex-shrink: 0;
}

.brand-emblem {
  width: 10px;
  height: 10px;
  transform: rotate(45deg);
  background: linear-gradient(135deg, var(--accent-primary), var(--accent-secondary));
  box-shadow: 0 0 12px rgba(var(--accent-primary-rgb), 0.55);
}

.brand-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 18px;
  font-weight: 600;
  line-height: 1;
  letter-spacing: 0.16em;
  color: var(--text-primary);
}

.header-winter-fx {
  position: absolute;
  inset: 0;
  overflow: hidden;
  pointer-events: none;
  z-index: 15;
}

.header-frost-line {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 2px;
  background: linear-gradient(
    90deg,
    rgba(147, 197, 253, 0.12) 0%,
    rgba(186, 230, 253, 0.38) 22%,
    rgba(224, 242, 254, 0.52) 50%,
    rgba(186, 230, 253, 0.38) 78%,
    rgba(147, 197, 253, 0.12) 100%
  );
  box-shadow: 0 0 8px rgba(56, 189, 248, 0.25);
}

.header-flake {
  position: absolute;
  top: -4px;
  border-radius: 50%;
  background: #e0f2fe;
  box-shadow: 0 0 4px rgba(186, 230, 253, 0.6);
  animation-name: headerSnowfall;
  animation-timing-function: linear;
  animation-iteration-count: infinite;
}

@keyframes headerSnowfall {
  0% {
    transform: translate3d(0, -4px, 0);
  }
  50% {
    transform: translate3d(6px, 28px, 0);
  }
  100% {
    transform: translate3d(-4px, 60px, 0);
  }
}

.global-links {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}

.top-link {
  padding: 6px 11px;
  border-radius: 7px;
  text-decoration: none;
  font-size: 12.5px;
  font-weight: 600;
  color: #b7b1c6;
  white-space: nowrap;
  flex-shrink: 0;
  transition: all 0.16s ease;
}

.top-link:hover {
  color: var(--text-primary);
  background: rgba(255, 255, 255, 0.05);
}

.top-link.is-active {
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.11);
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
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.search-trigger-btn kbd {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 10px;
  color: var(--accent-secondary);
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
  color: var(--text-muted);
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  flex-shrink: 0;
  transition: all 0.16s ease;
}

.back-tournaments-link:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.back-tournaments-link.is-context-return {
  color: #f3e7d3;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.13);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
}

.back-tournaments-link.is-context-return:hover {
  color: #ffffff;
  background: rgba(var(--accent-secondary-rgb), 0.22);
  border-color: rgba(var(--accent-secondary-rgb), 0.78);
  transform: translateX(-1px);
}

.back-arrow {
  color: var(--accent-secondary);
}

.tournament-brand-title {
  font-size: 13.5px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: var(--accent-secondary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 340px;
  user-select: none;
}

/* Центральные вкладки этапов турнира */
.tournament-stage-nav {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 3px;
  border-radius: 9px;
  background: rgba(var(--bg-surface-rgb), 0.9);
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
  color: var(--text-muted);
  border: 1px solid transparent;
  white-space: nowrap;
  transition: all 0.16s ease;
}

.stage-tab:hover {
  color: var(--text-primary);
  background: rgba(255, 255, 255, 0.04);
}

.stage-tab.active {
  color: var(--text-primary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border-color: rgba(var(--accent-secondary-rgb), 0.36);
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
  color: var(--accent-secondary);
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
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.06em;
  white-space: nowrap;
  flex-shrink: 0;
  cursor: pointer;
  transition: all 0.16s ease;
}

.locale-trigger:hover,
.locale-trigger.open,
.compact-pill-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
}

.locale-code {
  color: var(--accent-secondary);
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
  display: inline-flex;
  align-items: center;
  justify-content: center;
  height: 34px;
  padding: 0 14px;
  border-radius: 8px;
  background: rgba(var(--accent-primary-rgb), 0.16);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.45);
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
  flex-shrink: 0;
  cursor: pointer;
  transition: all 0.18s ease;
}

.login-label-short {
  display: none;
}

.login-btn:hover {
  background: rgba(var(--accent-primary-rgb), 0.28);
  border-color: var(--accent-primary);
}

.profile-trigger {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 36px;
  padding: 0 11px 0 5px;
  border-radius: 999px;
  background: rgba(var(--bg-surface-rgb), 0.88);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: var(--text-primary);
  white-space: nowrap;
  flex-shrink: 0;
  cursor: pointer;
  transition: border-color 0.18s ease;
}

.profile-trigger:hover,
.profile-trigger.open {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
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
  background: rgba(var(--accent-primary-rgb), 0.2);
  color: #fb7185;
  border: 1px solid rgba(var(--accent-primary-rgb), 0.42);
}

/* Выпадающие панели */
.topbar-dropdown {
  position: absolute;
  top: calc(100% + 8px);
  right: 0;
  background: rgba(var(--bg-surface-rgb), 0.98);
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

.theme-trigger {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  height: 34px;
  padding: 0 10px;
  border-radius: 8px;
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  font-size: 12px;
  font-weight: 600;
  white-space: nowrap;
  flex-shrink: 0;
  cursor: pointer;
  transition: all 0.16s ease;
}

.theme-trigger:hover,
.theme-trigger.open {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
}

.theme-dot {
  width: 9px;
  height: 9px;
  border-radius: 50%;
  flex-shrink: 0;
}

.theme-trigger-name {
  font-size: 11.5px;
  color: var(--text-secondary);
}

.theme-dropdown {
  min-width: 248px;
}

.dropdown-section-label {
  padding: 5px 10px 4px;
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.14em;
  color: var(--text-muted);
}

.theme-option {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 7px 10px;
  border: 0;
  border-radius: 7px;
  background: transparent;
  color: var(--text-secondary);
  text-align: left;
  cursor: pointer;
  transition: background 0.14s ease, color 0.14s ease;
}

.theme-option:hover {
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-primary);
}

.theme-option.active {
  background: rgba(var(--accent-secondary-rgb), 0.12);
  color: var(--text-primary);
}

.theme-swatch-pair {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 3px;
  width: 30px;
  height: 24px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  flex-shrink: 0;
}

.sw-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
}

.theme-opt-text {
  display: flex;
  flex-direction: column;
  gap: 1px;
  flex: 1;
  min-width: 0;
}

.theme-opt-text strong {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
}

.theme-opt-text small {
  font-size: 10.5px;
  color: var(--text-muted);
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
  color: var(--text-primary);
}

.locale-option.active {
  background: rgba(var(--accent-secondary-rgb), 0.12);
  color: var(--text-primary);
}

.loc-opt-code {
  width: 24px;
  font-size: 11px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.loc-opt-label {
  flex: 1;
}

.loc-check {
  font-size: 11px;
  color: #34d399;
}

.profile-dropdown {
  min-width: 204px;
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
  color: var(--text-primary);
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
  color: var(--accent-secondary);
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 4px;
  padding: 1px 5px;
}

.mobile-stage-dropdown,
.mobile-nav-wrapper,
.mobile-slots-break {
  display: none;
}

.mobile-nav-trigger {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 8px;
  background: rgba(var(--bg-surface-rgb), 0.85);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #c5bfd1;
  cursor: pointer;
  flex-shrink: 0;
  transition: all 0.16s ease;
}

.mobile-nav-trigger:hover,
.mobile-nav-trigger.open {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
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

@media (max-width: 820px) {
  .theme-trigger-name {
    display: none;
  }
}

@media (max-width: 680px) {
  .app-topbar {
    padding: 0 12px;
    gap: 8px;
  }

  .topbar-left,
  .topbar-right {
    gap: 6px;
  }

  .global-links,
  .search-trigger-btn,
  .user-name,
  .hide-xs {
    display: none;
  }

  .mobile-nav-wrapper {
    display: block;
  }

  .brand-lockup {
    gap: 8px;
  }

  .brand-title {
    font-size: 15px;
    letter-spacing: 0.12em;
  }

  .theme-trigger {
    height: 32px;
    padding: 0 8px;
    gap: 5px;
  }

  .theme-trigger .chevron {
    display: none;
  }

  .locale-trigger {
    height: 32px;
    padding: 0 8px;
    gap: 4px;
    font-size: 11px;
  }

  .login-btn {
    height: 32px;
    padding: 0 10px;
    font-size: 11px;
  }

  .login-label-full {
    display: none;
  }

  .login-label-short {
    display: inline;
  }

  .profile-trigger {
    height: 32px;
    padding: 0 6px 0 3px;
    gap: 4px;
  }

  .profile-trigger .admin-tag {
    display: none;
  }

  .user-avatar {
    width: 24px;
    height: 24px;
  }

  .dropdown-wrapper {
    position: static;
  }

  .topbar-dropdown {
    top: calc(100% + 6px);
    right: 12px;
    max-width: calc(100vw - 24px);
  }

  .mobile-nav-dropdown {
    left: 12px;
    right: 12px;
    min-width: 0;
  }

  /* Tournament workspace header: keep row 1 clean, drop draft slots to row 2 */
  .app-topbar.has-tournament {
    height: auto;
    min-height: var(--header-height, 56px);
    padding: 10px 12px;
    flex-wrap: wrap;
    align-items: center;
    row-gap: 0;
    column-gap: 6px;
  }

  .app-topbar.has-tournament .topbar-left,
  .app-topbar.has-tournament .topbar-right {
    display: contents;
  }

  .app-topbar.has-tournament .topbar-divider {
    display: none;
  }

  .app-topbar.has-tournament .back-tournaments-link {
    order: 1;
    flex-shrink: 0;
    padding: 5px 8px;
    font-size: 11.5px;
    max-width: 128px;
  }

  .app-topbar.has-tournament .back-tournaments-link span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .app-topbar.has-tournament .tournament-brand-title {
    order: 2;
    flex: 1 1 0;
    min-width: 0;
    max-width: none;
    font-size: 13px;
  }

  .app-topbar.has-tournament .theme-dropdown-wrap {
    order: 3;
    flex-shrink: 0;
  }

  .app-topbar.has-tournament .locale-dropdown-wrap {
    order: 4;
    flex-shrink: 0;
  }

  .app-topbar.has-tournament .login-btn,
  .app-topbar.has-tournament .profile-dropdown-wrap {
    order: 5;
    flex-shrink: 0;
  }

  .app-topbar.has-tournament:has(.header-draft-status-slot:not(:empty)),
  .app-topbar.has-tournament:has(.header-draft-controls-slot:not(:empty)) {
    row-gap: 8px;
  }

  .app-topbar.has-tournament:has(.header-draft-status-slot:not(:empty)) .mobile-slots-break,
  .app-topbar.has-tournament:has(.header-draft-controls-slot:not(:empty)) .mobile-slots-break {
    display: block;
    order: 9;
    flex: 0 0 100%;
    height: 1px;
    background: rgba(255, 255, 255, 0.06);
  }

  .app-topbar.has-tournament .header-draft-status-slot {
    order: 10;
    flex: 0 1 auto;
    max-width: 100%;
    flex-wrap: wrap;
    min-width: 0;
  }

  .app-topbar.has-tournament .header-draft-controls-slot {
    order: 11;
    flex: 1 1 auto;
    justify-content: flex-end;
    max-width: 100%;
    flex-wrap: wrap;
    min-width: 0;
  }
}
.header-draft-status-slot,
.header-draft-controls-slot {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.header-draft-status-slot:empty,
.header-draft-controls-slot:empty {
  display: none;
}

@media (max-width: 1320px) {
  .tournament-brand-title {
    max-width: 175px;
  }
  .stage-tab {
    padding: 5px 9px;
  }
}


.dev-role-box {
  padding: 6px 10px 8px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.dev-role-caption {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: var(--text-muted);
}

.dev-role-grid {
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  gap: 4px;
}

.dev-role-pill {
  padding: 5px 4px;
  border-radius: 6px;
  border: 1px solid var(--border-subtle);
  background: var(--bg-surface-2);
  color: var(--text-secondary);
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.04em;
  cursor: pointer;
  transition: all 0.15s ease;
}

.dev-role-pill:hover {
  border-color: var(--border-strong);
  color: var(--text-primary);
}

.dev-role-pill.active {
  background: rgba(var(--accent-primary-rgb), 0.18);
  border-color: rgba(var(--accent-primary-rgb), 0.55);
  color: var(--text-primary);
}
</style>
