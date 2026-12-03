<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useAuthStore } from '@/stores/auth'
import akaliHero from '@/assets/akali_hero_firestarter.jpg'

const authStore = useAuthStore()

// ============================================================================
// 1. ИНТЕРФЕЙСЫ И ТИПЫ ДАННЫХ
// ============================================================================
interface Tournament {
  id: number
  name: string
  format: string
  status: string
  maxTeams: number
  registeredTeams?: number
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

// ============================================================================
// 2. СОСТОЯНИЕ (STATE)
// ============================================================================
const tournaments = ref<Tournament[]>([])
const userAccounts = ref<LolAccount[]>([])

// UI-меню в шапке и параллакс Hero
const showNavMenu = ref(false)
const showProfileMenu = ref(false)
const parallax = ref({ x: 0, y: 0 })

// Модальное окно создания турнира (Admin)
const showCreateModal = ref(false)
const newTournament = ref({
  name: '',
  format: '5v5',
  maxTeams: 16,
  startDate: '',
})

// Модальное окно пакетной регистрации
const showRegisterModal = ref(false)
const selectedTournament = ref<Tournament | null>(null)
const registrationEntries = ref<RegistrationEntry[]>([])
const registrationError = ref<string | null>(null)

const primaryAccount = computed<LolAccount | null>(() => {
  return userAccounts.value.find((a) => a.isPrimary) || userAccounts.value[0] || null
})

// ============================================================================
// 3. UI-ХЕЛПЕРЫ (ПАРАЛЛАКС, СКРОЛЛ, ФОРМАТ ДАТЫ)
// ============================================================================
function handleHeroMouseMove(e: MouseEvent) {
  const x = (e.clientX / window.innerWidth - 0.5) * -18
  const y = (e.clientY / window.innerHeight - 0.5) * -14
  parallax.value = { x, y }
}

function scrollToTournaments() {
  const el = document.getElementById('tournaments')
  if (el) {
    el.scrollIntoView({ behavior: 'smooth' })
  }
}

function closeDropdowns(e: MouseEvent) {
  const target = e.target as HTMLElement | null
  if (!target?.closest('.dropdown-wrapper')) {
    showNavMenu.value = false
    showProfileMenu.value = false
  }
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return 'Дата уточняется'
  const parsed = new Date(dateStr.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return dateStr
  return new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
}

function getFillPercent(t: Tournament): number {
  if (!t.maxTeams) return 0
  const current = t.registeredTeams ?? 0
  return Math.min(100, Math.round((current / t.maxTeams) * 100))
}

// ============================================================================
// 4. МЕТОДЫ ВЗАИМОДЕЙСТВИЯ С API
// ============================================================================
async function fetchTournaments() {
  try {
    const res = await fetch('http://localhost:8000/api/tournaments', { credentials: 'include' })
    if (res.ok) {
      tournaments.value = await res.json()
    }
  } catch (e) {
    console.error('Ошибка загрузки турниров:', e)
  }
}

async function createTournament() {
  try {
    const res = await fetch('http://localhost:8000/api/tournaments', {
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
      alert(err?.error || err?.detail || 'Ошибка при создании турнира')
    }
  } catch (e) {
    console.error('Ошибка создания турнира:', e)
  }
}

async function fetchUserAccounts() {
  if (!authStore.isAuthenticated) return
  try {
    const res = await fetch('http://localhost:8000/api/user/accounts', { credentials: 'include' })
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

  const firstAccount = userAccounts.value[0]
  const defaultAccountId: number | 'new' = primaryAccount.value
    ? primaryAccount.value.id
    : firstAccount
      ? firstAccount.id
      : 'new'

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
    const res = await fetch(
      `http://localhost:8000/api/tournaments/${selectedTournament.value.id}/register`,
      {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
        },
        credentials: 'include',
        body: JSON.stringify({ accounts: payloadAccounts }),
      },
    )

    const data = await res.json().catch(() => null)

    if (res.ok) {
      alert(data?.message || 'Регистрация прошла успешно')
      showRegisterModal.value = false
      await fetchTournaments()
      await fetchUserAccounts()
    } else {
      registrationError.value =
        data?.error || data?.detail || `Ошибка сервера (HTTP ${res.status})`
    }
  } catch (e) {
    console.error('Ошибка регистрации:', e)
    registrationError.value = 'Не удалось связаться с сервером'
  }
}

async function toggleDevAdmin() {
  try {
    const res = await fetch('http://localhost:8000/api/dev/toggle-admin', {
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

// ============================================================================
// 5. ЖИЗНЕННЫЙ ЦИКЛ
// ============================================================================
onMounted(async () => {
  document.addEventListener('click', closeDropdowns)
  await authStore.fetchUser()
  await Promise.all([fetchTournaments(), fetchUserAccounts()])
})

onUnmounted(() => {
  document.removeEventListener('click', closeDropdowns)
})
</script>

<template>
  <div class="app">
    <!-- Тонкий слой плёночного зерна поверх всего экрана -->
    <div class="grain-overlay" aria-hidden="true"></div>

    <!-- ================================================================== -->
    <!-- 1. ЭКРАН ЗАГРУЗКИ СЕССИИ                                           -->
    <!-- ================================================================== -->
    <div v-if="authStore.isLoading" class="loader-screen">
      <div class="spinner"></div>
      <p class="eyebrow">ЗАГРУЗКА ПЛАТФОРМЫ</p>
    </div>

    <template v-else>
      <!-- ================================================================ -->
      <!-- 2. ТРЁХКОЛОННЫЙ ЭДИТОРИАЛ-ХЕДЕР ПОВЕРХ АРТА                      -->
      <!-- ================================================================ -->
      <header class="editorial-header">
        <!-- Левая колонка: минималистичное меню -->
        <div class="header-left dropdown-wrapper">
          <button
            type="button"
            class="menu-trigger"
            @click.stop="showNavMenu = !showNavMenu; showProfileMenu = false"
          >
            <span>МЕНЮ</span>
            <span class="chevron" :class="{ open: showNavMenu }">▾</span>
          </button>

          <div v-if="showNavMenu" class="editorial-dropdown left-dropdown">
            <a href="#" @click="showNavMenu = false">Главная</a>
            <a href="#tournaments" @click="showNavMenu = false; scrollToTournaments()">
              Турниры
            </a>
            <a v-if="authStore.isAuthenticated" href="#my-teams" @click="showNavMenu = false">
              Мои команды
            </a>
            <button
              v-if="authStore.isAdmin"
              type="button"
              class="dropdown-action accent"
              @click="showCreateModal = true; showNavMenu = false"
            >
              + Создать турнир
            </button>
          </div>
        </div>

        <!-- Центральная колонка: журнальный логотип -->
        <a href="/" class="brand-wordmark">
          <span class="brand-sub">K/DA • DRAFT LEAGUE</span>
          <span class="brand-main">LOL TOURNAMENTS</span>
        </a>

        <!-- Правая колонка: вход или капсула игрока -->
        <div class="header-right">
          <button
            v-if="!authStore.isAuthenticated"
            type="button"
            class="editorial-outline-btn"
            @click="authStore.login"
          >
            ВОЙТИ ЧЕРЕЗ DISCORD
          </button>

          <div v-else class="profile-cluster dropdown-wrapper">
            <!-- Чип основного Riot-аккаунта -->
            <div v-if="primaryAccount" class="riot-pill" title="Основной привязанный аккаунт">
              <span class="riot-dot"></span>
              <span class="riot-id">{{ primaryAccount.riotId }}</span>
              <span v-if="primaryAccount.lolRank" class="riot-rank">
                {{ primaryAccount.lolRank.split(' (')[0] }}
              </span>
            </div>

            <!-- Триггер профиля -->
            <button
              type="button"
              class="profile-trigger"
              @click.stop="showProfileMenu = !showProfileMenu; showNavMenu = false"
            >
              <img :src="authStore.avatarUrl" alt="Avatar" class="user-avatar" />
              <span class="user-name">{{ authStore.user?.username }}</span>
              <span v-if="authStore.isAdmin" class="admin-tag">ADMIN</span>
              <span class="chevron" :class="{ open: showProfileMenu }">▾</span>
            </button>

            <!-- Выпадающее меню профиля -->
            <div v-if="showProfileMenu" class="editorial-dropdown right-dropdown">
              <div class="dropdown-header-info">
                <span class="muted-label">Riot-аккаунтов привязано:</span>
                <strong>{{ userAccounts.length }}</strong>
              </div>

              <button type="button" class="dropdown-action" @click="toggleDevAdmin">
                {{ authStore.isAdmin ? '⚙ Снять права Admin' : '⚙ Выдать права Admin' }}
              </button>

              <button type="button" class="dropdown-action danger" @click="authStore.logout">
                Выйти из аккаунта
              </button>
            </div>
          </div>
        </div>
      </header>

      <!-- ================================================================ -->
      <!-- 3. ПОЛНОЭКРАННЫЙ HERO С АКАЛИ                                    -->
      <!-- ================================================================ -->
      <section class="akali-hero" @mousemove="handleHeroMouseMove">
        <!-- Слой сплеш-арта с параллаксом -->
        <div
          class="hero-artwork"
          :style="{
            backgroundImage: `url(${akaliHero})`,
            transform: `scale(1.06) translate3d(${parallax.x}px, ${parallax.y}px, 0)`,
          }"
        ></div>

        <!-- Многослойная виньетка и градиентное растворение в фон -->
        <div class="hero-vignette"></div>

        <!-- Центральная типографика -->
        <div class="hero-centerpiece">
          <p class="eyebrow">
            {{
              authStore.isAuthenticated
                ? `ДОБРО ПОЖАЛОВАТЬ, ${authStore.user?.username?.toUpperCase()}`
                : 'DISCORD COMMUNITY LEAGUE • SEASON 2026'
            }}
          </p>

          <h1 class="editorial-title">
            {{ authStore.isAuthenticated ? 'АРЕНА ДРАФТОВ' : 'ИГРАЙ НА ПРЕДЕЛЕ' }}
          </h1>

          <p class="hero-subtitle">
            {{
              authStore.isAuthenticated
                ? 'Выбирай открытый турнир, заявляй основу и смурфов в один клик и врывайся в сетку.'
                : 'Закрытые 5v5 и 1v1 турниры сообщества. Мгновенная авторизация через Discord и автоматический сбор рангов Riot ID.'
            }}
          </p>

          <div class="hero-cta-row">
            <button
              v-if="!authStore.isAuthenticated"
              type="button"
              class="crimson-btn"
              @click="authStore.login"
            >
              АВТОРИЗОВАТЬСЯ ЧЕРЕЗ DISCORD
            </button>

            <button
              v-else-if="authStore.isAdmin"
              type="button"
              class="crimson-btn"
              @click="showCreateModal = true"
            >
              + СОЗДАТЬ ТУРНИР
            </button>
          </div>

          <!-- Кольцевой индикатор скролла как в референсе -->
          <button
            type="button"
            class="scroll-ring"
            aria-label="Перейти к турнирам"
            @click="scrollToTournaments"
          >
            <span class="scroll-arrow">↓</span>
          </button>

          <span class="hero-footer-caption">СПИСОК ТУРНИРОВ НИЖЕ</span>
        </div>
      </section>

      <!-- ================================================================ -->
      <!-- 4. СЕКЦИЯ ТУРНИРОВ                                               -->
      <!-- ================================================================ -->
      <main id="tournaments" class="tournaments-container">
        <div class="section-heading">
          <span class="eyebrow">РАСПИСАНИЕ И РЕГИСТРАЦИЯ</span>
          <h2>Текущие и предстоящие турниры</h2>
        </div>

        <!-- Пустое состояние -->
        <div v-if="tournaments.length === 0" class="empty-glass">
          <p class="eyebrow">НЕТ АКТИВНЫХ СОБЫТИЙ</p>
          <h3>Турниров пока нет</h3>
          <p>
            {{
              authStore.isAdmin
                ? 'Создайте первый турнир кнопкой в верхнем меню.'
                : 'Организаторы скоро опубликуют анонс новых матчей.'
            }}
          </p>
        </div>

        <!-- Сетка стеклянных карточек -->
        <div v-else class="tournaments-grid">
          <article v-for="t in tournaments" :key="t.id" class="glass-card">
            <div class="card-top">
              <span class="pill-format">{{ t.format }}</span>
              <span class="pill-status" :class="t.status">
                <span class="pulse-dot"></span>
                {{ t.status }}
              </span>
            </div>

            <h3 class="card-title">{{ t.name }}</h3>

            <div class="card-meta">
              <div class="meta-row">
                <span class="meta-label">СТАРТ МАТЧЕЙ</span>
                <span class="meta-value">{{ formatDate(t.startDate) }}</span>
              </div>

              <div class="meta-row">
                <span class="meta-label">УЧАСТНИКИ</span>
                <span class="meta-value">
                  {{ t.registeredTeams ?? 0 }} / {{ t.maxTeams }}
                </span>
              </div>

              <!-- Шкала заполнения слотов -->
              <div class="slot-track">
                <div class="slot-fill" :style="{ width: `${getFillPercent(t)}%` }"></div>
              </div>
            </div>

            <div class="card-actions">
              <button
                v-if="authStore.isAuthenticated"
                type="button"
                class="card-join-btn"
                @click="openRegisterModal(t)"
              >
                ЗАРЕГИСТРИРОВАТЬСЯ
              </button>
              <button
                v-else
                type="button"
                class="card-join-btn"
                @click="authStore.login"
              >
                ВОЙТИ ДЛЯ УЧАСТИЯ
              </button>

              <router-link
                v-if="authStore.isAdmin"
                :to="`/admin/tournaments/${t.id}/registrations`"
                class="admin-roster-link"
              >
                СПИСОК УЧАСТНИКОВ (ADMIN) →
              </router-link>
            </div>
          </article>
        </div>
      </main>

      <!-- ================================================================ -->
      <!-- 5. МОДАЛЬНЫЕ ОКНА                                                -->
      <!-- ================================================================ -->

      <!-- 5.1 СОЗДАНИЕ ТУРНИРА -->
      <div v-if="showCreateModal" class="modal-backdrop" @click.self="showCreateModal = false">
        <div class="glass-modal">
          <div class="modal-header">
            <div>
              <span class="eyebrow">ПАНЕЛЬ ОРГАНИЗАТОРА</span>
              <h3>Новый турнир</h3>
            </div>
            <button type="button" class="close-btn" @click="showCreateModal = false">&times;</button>
          </div>

          <form @submit.prevent="createTournament" class="modal-form">
            <div class="form-group">
              <label>Название турнира</label>
              <input
                v-model="newTournament.name"
                type="text"
                required
                placeholder="например, K/DA Neon Cup #1"
                class="form-input"
              />
            </div>

            <div class="form-group">
              <label>Формат</label>
              <select v-model="newTournament.format" class="form-select">
                <option value="5v5">5v5 Summoner's Rift (Solo Draft)</option>
                <option value="1v1">1v1 ARAM</option>
              </select>
            </div>

            <div class="form-group">
              <label>Максимум участников</label>
              <input
                v-model.number="newTournament.maxTeams"
                type="number"
                min="2"
                max="100"
                class="form-input"
              />
            </div>

            <div class="form-group">
              <label>Дата и время начала</label>
              <input v-model="newTournament.startDate" type="datetime-local" class="form-input" />
            </div>

            <div class="modal-actions">
              <button type="button" class="ghost-btn" @click="showCreateModal = false">
                Отмена
              </button>
              <button type="submit" class="crimson-btn">Создать</button>
            </div>
          </form>
        </div>
      </div>

      <!-- 5.2 ПАКЕТНАЯ РЕГИСТРАЦИЯ НА ТУРНИР -->
      <div
        v-if="showRegisterModal && selectedTournament"
        class="modal-backdrop"
        @click.self="showRegisterModal = false"
      >
        <div class="glass-modal modal-large">
          <div class="modal-header">
            <div>
              <span class="eyebrow">ЗАЯВКА НА УЧАСТИЕ</span>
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
                <span>АККАУНТ #{{ index + 1 }}</span>
                <button
                  v-if="registrationEntries.length > 1"
                  type="button"
                  class="remove-entry-btn"
                  @click="removeRegistrationEntry(index)"
                >
                  ✕ Удалить
                </button>
              </div>

              <div v-if="userAccounts.length > 0" class="form-group">
                <label>Выберите Riot-аккаунт</label>
                <select v-model="entry.selectedAccountId" class="form-select">
                  <option v-for="acc in userAccounts" :key="acc.id" :value="acc.id">
                    {{ acc.riotId }} ({{ acc.region.toUpperCase() }}) —
                    {{ acc.lolRank || 'Unranked' }} {{ acc.isPrimary ? '★ Основной' : '' }}
                  </option>
                  <option value="new">+ Привязать новый Riot ID</option>
                </select>
              </div>

              <template v-if="entry.selectedAccountId === 'new'">
                <div class="form-group">
                  <label>Riot ID (GameName#TagLine)</label>
                  <input
                    v-model="entry.riotId"
                    type="text"
                    required
                    placeholder="например, Rayden#RU1"
                    class="form-input"
                  />
                </div>

                <div class="form-group">
                  <label>Сервер</label>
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
                  <span>Готов быть капитаном для этого аккаунта</span>
                </label>
              </div>
            </div>

            <button type="button" class="add-account-btn" @click="addRegistrationEntry">
              + Добавить ещё аккаунт
            </button>

            <!-- Плашка вывода ошибки при неудачной отправке -->
            <div v-if="registrationError" class="error-banner">
              {{ registrationError }}
            </div>

            <div class="modal-actions">
              <button type="button" class="ghost-btn" @click="showRegisterModal = false">
                Отмена
              </button>
              <button type="submit" class="crimson-btn">
                Зарегистрировать {{ registrationEntries.length }} акк.
              </button>
            </div>
          </form>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
/* ============================================================================
   1. ОБЩИЕ ПЕРЕМЕННЫЕ И БАЗА (CYBER-EDITORIAL / AKALI)
   ============================================================================ */
.app {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.74);
  --crimson: #e11d48;
  --crimson-glow: rgba(225, 29, 72, 0.45);
  --violet: #9333ea;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
  position: relative;
  overflow-x: hidden;
}

/* Тонкая плёночная текстура */
.grain-overlay {
  position: fixed;
  inset: 0;
  pointer-events: none;
  z-index: 50;
  opacity: 0.035;
  background-image: radial-gradient(rgba(255, 255, 255, 0.8) 1px, transparent 0);
  background-size: 24px 24px;
}

.eyebrow {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.24em;
  text-transform: uppercase;
  color: var(--champagne);
  margin: 0;
}

/* Экран загрузки */
.loader-screen {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 16px;
}

.spinner {
  width: 38px;
  height: 38px;
  border: 2px solid rgba(255, 255, 255, 0.1);
  border-top-color: var(--crimson);
  border-radius: 50%;
  animation: spin 0.9s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

/* ============================================================================
   2. ТРЁХКОЛОННЫЙ ЭДИТОРИАЛ-ХЕДЕР
   ============================================================================ */
.editorial-header {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  z-index: 40;
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  align-items: center;
  padding: 22px 5%;
  background: linear-gradient(180deg, rgba(7, 6, 11, 0.85) 0%, rgba(7, 6, 11, 0) 100%);
  backdrop-filter: blur(6px);
}

.header-left {
  justify-self: start;
}

.header-right {
  justify-self: end;
}

.dropdown-wrapper {
  position: relative;
}

.menu-trigger {
  background: transparent;
  border: 0;
  color: var(--pearl);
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
  color: var(--champagne);
}

.chevron {
  font-size: 11px;
  transition: transform 0.2s;
}

.chevron.open {
  transform: rotate(180deg);
}

/* Центральный журнальный логотип */
.brand-wordmark {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-decoration: none;
  color: var(--pearl);
  text-align: center;
}

.brand-sub {
  font-size: 9px;
  letter-spacing: 0.34em;
  color: var(--champagne);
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

/* Правая часть шапки */
.editorial-outline-btn {
  background: rgba(7, 6, 11, 0.5);
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: var(--pearl);
  padding: 9px 18px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.16em;
  cursor: pointer;
  transition: all 0.25s;
}

.editorial-outline-btn:hover {
  border-color: var(--crimson);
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
  background: var(--crimson);
  box-shadow: 0 0 8px var(--crimson);
}

.riot-id {
  font-weight: 600;
  color: var(--pearl);
}

.riot-rank {
  color: var(--champagne);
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
  color: var(--pearl);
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

/* Выпадающие меню */
.editorial-dropdown {
  position: absolute;
  top: calc(100% + 10px);
  min-width: 220px;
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
  color: var(--pearl);
  text-decoration: none;
  font-size: 13px;
  text-align: left;
  padding: 9px 12px;
  border-radius: 6px;
  cursor: pointer;
  transition: background 0.15s, color 0.15s;
}

.editorial-dropdown a:hover,
.dropdown-action:hover {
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
  justify-content: space-between;
  font-size: 12px;
  color: var(--muted);
}

/* ============================================================================
   3. ПОЛНОЭКРАННЫЙ HERO С АКАЛИ
   ============================================================================ */
.akali-hero {
  position: relative;
  min-height: 92vh;
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 120px 6% 60px;
  overflow: hidden;
}

.hero-artwork {
  position: absolute;
  inset: -20px;
  background-size: cover;
  background-position: center 22%;
  filter: brightness(0.62) contrast(1.14) saturate(1.08);
  transition: transform 0.25s ease-out;
  z-index: 1;
}

/* Виньетка, превращающая яркий сплеш-арт в глубокий постер */
.hero-vignette {
  position: absolute;
  inset: 0;
  z-index: 2;
  background:
    radial-gradient(circle at 50% 42%, rgba(7, 6, 11, 0.25) 0%, rgba(7, 6, 11, 0.88) 78%),
    linear-gradient(180deg, rgba(7, 6, 11, 0.55) 0%, rgba(7, 6, 11, 0.15) 45%, #07060b 100%);
}

.hero-centerpiece {
  position: relative;
  z-index: 3;
  max-width: 820px;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.editorial-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(46px, 7.5vw, 92px);
  font-weight: 300;
  letter-spacing: 0.16em;
  line-height: 1.04;
  margin: 18px 0 20px;
  color: var(--champagne);
  text-shadow: 0 10px 40px rgba(0, 0, 0, 0.75);
}

.hero-subtitle {
  max-width: 560px;
  color: rgba(244, 241, 248, 0.78);
  font-size: 15px;
  line-height: 1.65;
  margin: 0 0 32px;
}

.hero-cta-row {
  margin-bottom: 36px;
}

.crimson-btn {
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 13px 28px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  cursor: pointer;
  box-shadow: 0 8px 28px var(--crimson-glow);
  transition: transform 0.2s, box-shadow 0.2s;
}

.crimson-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 12px 34px rgba(225, 29, 72, 0.65);
}

/* Кольцо скролла как в референсе */
.scroll-ring {
  width: 78px;
  height: 78px;
  border-radius: 50%;
  background: rgba(7, 6, 11, 0.35);
  border: 1px solid rgba(216, 195, 165, 0.32);
  color: var(--pearl);
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  backdrop-filter: blur(4px);
  transition: border-color 0.25s, transform 0.25s;
}

.scroll-ring:hover {
  border-color: var(--crimson);
  transform: translateY(3px);
}

.scroll-arrow {
  font-size: 18px;
  font-weight: 300;
}

.hero-footer-caption {
  margin-top: 16px;
  font-size: 10px;
  letter-spacing: 0.28em;
  color: var(--muted);
  text-transform: uppercase;
}

/* ============================================================================
   4. СТЕКЛЯННЫЕ КАРТОЧКИ ТУРНИРОВ
   ============================================================================ */
.tournaments-container {
  position: relative;
  z-index: 10;
  max-width: 1240px;
  margin: 0 auto;
  padding: 40px 6% 100px;
}

.section-heading {
  margin-bottom: 36px;
}

.section-heading h2 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 38px;
  font-weight: 400;
  letter-spacing: 0.04em;
  margin: 8px 0 0;
  color: var(--pearl);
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
  transition: transform 0.25s, border-color 0.25s, box-shadow 0.25s;
}

.glass-card:hover {
  transform: translateY(-4px);
  border-color: rgba(225, 29, 72, 0.55);
  box-shadow: 0 18px 40px rgba(0, 0, 0, 0.55), 0 0 24px rgba(147, 51, 234, 0.14);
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

.admin-roster-link {
  text-align: center;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.12em;
  color: var(--muted);
  text-decoration: none;
  padding: 6px;
  transition: color 0.2s;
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

/* ============================================================================
   5. МОДАЛЬНЫЕ ОКНА
   ============================================================================ */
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

.close-btn:hover {
  color: var(--pearl);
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
  transition: background 0.2s;
}

.add-account-btn:hover {
  background: rgba(225, 29, 72, 0.18);
}

.error-banner {
  background: rgba(225, 29, 72, 0.16);
  border: 1px solid var(--crimson);
  color: #fda4af;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
  line-height: 1.4;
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

.ghost-btn:hover {
  color: var(--pearl);
  border-color: rgba(255, 255, 255, 0.35);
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
