<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import type { AppLocale } from '@/i18n'

interface LolAccount {
  id: number
  riotId: string
  region: string
  lolRank: string | null
  isPrimary: boolean
  isUnlinked: boolean
}

const authStore = useAuthStore()
const router = useRouter()
const route = useRoute()
const { locale } = useI18n({ useScope: 'global' })

const showNavMenu = ref(false)
const showProfileMenu = ref(false)
const userAccounts = ref<LolAccount[]>([])

const primaryAccount = computed<LolAccount | null>(() => {
  return userAccounts.value.find((a) => a.isPrimary) || userAccounts.value[0] || null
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

async function toggleDevAdmin() {
  try {
    const res = await fetch('/api/dev/toggle-admin', {
      method: 'POST',
      credentials: 'include',
    })
    if (res.ok) {
      await authStore.fetchUser()
      showProfileMenu.value = false
    }
  } catch (e) {
    console.error('Ошибка переключения роли:', e)
  }
}

function toggleNavMenu() {
  showNavMenu.value = !showNavMenu.value
  showProfileMenu.value = false
}

function toggleProfileMenu() {
  showProfileMenu.value = !showProfileMenu.value
  showNavMenu.value = false
}

function handleCreateClick() {
  showNavMenu.value = false
  router.push({ path: '/tournaments', query: { create: '1' } })
}

function closeDropdowns(e: MouseEvent) {
  const target = e.target as HTMLElement | null
  if (!target?.closest('.dropdown-wrapper')) {
    showNavMenu.value = false
    showProfileMenu.value = false
  }
}

onMounted(async () => {
  document.documentElement.lang = locale.value
  document.addEventListener('click', closeDropdowns)
  if (!authStore.user && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await fetchUserAccounts()
})

onUnmounted(() => {
  document.removeEventListener('click', closeDropdowns)
})
</script>

<template>
  <header class="editorial-header" :class="{ solid: route.path !== '/' }">
    <!-- Левая колонка: минималистичное меню -->
    <div class="header-left dropdown-wrapper">
      <button type="button" class="menu-trigger" @click.stop="toggleNavMenu">
        <span>{{ $t('header.menu') }}</span>
        <span class="chevron" :class="{ open: showNavMenu }">▾</span>
      </button>

      <div v-if="showNavMenu" class="editorial-dropdown left-dropdown">
        <router-link to="/" @click="showNavMenu = false">{{ $t('header.home') }}</router-link>
        <router-link to="/tournaments" @click="showNavMenu = false">
          {{ $t('header.tournaments') }}
        </router-link>
        <button
          v-if="authStore.isAdmin"
          type="button"
          class="dropdown-action accent"
          @click="handleCreateClick"
        >
          {{ $t('header.createTournament') }}
        </button>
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

/* Переключатель локали RU / EN */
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

.editorial-dropdown {
  position: absolute;
  top: calc(100% + 10px);
  min-width: 230px;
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
