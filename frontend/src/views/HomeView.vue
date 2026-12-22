<script setup lang="ts">
import { ref, computed, onMounted, defineAsyncComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import akaliHero from '@/assets/akali_hero_firestarter.jpg'
import type { CanopyPalette } from '@/components/effects/CanopyParticles.vue'

const CanopyParticles = defineAsyncComponent(
  () => import('@/components/effects/CanopyParticles.vue'),
)
const isDev = import.meta.env.DEV
const canopyPalette = ref<CanopyPalette>('crimson')
const canopyShowArt = ref(false)
const canopyOverText = ref(false)
const canopyFly = ref(false)
const canopyPanelOpen = ref(true)

interface Tournament {
  id: number
  name: string
  format: string
  status: string
  maxTeams: number
  registeredTeams?: number
  startDate: string | null
}

const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const { t, locale } = useI18n({ useScope: 'global' })

const tournaments = computed(() => workspaceStore.tournamentsList)
const parallax = ref({ x: 0, y: 0 })

const nearestTournament = computed<Tournament | null>(() => {
  if (tournaments.value.length === 0) return null
  const sorted = [...tournaments.value].sort((a, b) => {
    const tA = a.startDate ? new Date(a.startDate.replace(' ', 'T')).getTime() : Infinity
    const tB = b.startDate ? new Date(b.startDate.replace(' ', 'T')).getTime() : Infinity
    return tA - tB
  })
  return sorted[0] ?? null
})

const tickerApplyLabel = computed(() => t('portal.goToApply').replace(/\s*→\s*$/, ''))

function handleHeroMouseMove(e: MouseEvent) {
  const x = (e.clientX / window.innerWidth - 0.5) * -8
  const y = (e.clientY / window.innerHeight - 0.5) * -6
  parallax.value = { x, y }
}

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

onMounted(async () => {
  if (!authStore.isInitialized && !authStore.isLoading) {
    await authStore.fetchUser()
  }
  await workspaceStore.fetchTournamentsList(workspaceStore.tournamentsListLoaded)
})
</script>

<template>
  <div
    class="portal-page"
    :class="{
      'portal-page--dark': !canopyShowArt,
      'portal-page--lilac': !canopyShowArt && canopyPalette === 'lilac',
    }"
    @mousemove="handleHeroMouseMove"
  >
    <div class="grain-overlay" aria-hidden="true"></div>
    <div
      class="hero-artwork"
      :class="{ 'hero-artwork--hidden': !canopyShowArt }"
      :style="{
        backgroundImage: `url(${akaliHero})`,
        transform: `scale(1.015) translate3d(${parallax.x}px, ${parallax.y}px, 0)`,
      }"
    ></div>
    <div class="hero-vignette" :class="{ 'hero-vignette--deep': !canopyShowArt }"></div>
    <CanopyParticles
      :palette="canopyPalette"
      :fly="canopyFly"
      :over-text="canopyOverText"
    />

    <main class="portal-center">
      <p class="eyebrow">
        {{
          authStore.isAuthenticated
            ? $t('portal.welcome', { name: authStore.user?.username?.toUpperCase() ?? '' })
            : $t('portal.guestEyebrow')
        }}
      </p>

      <h1 class="editorial-title">
        {{ authStore.isAuthenticated ? $t('portal.authTitle') : $t('portal.guestTitle') }}
      </h1>

      <p class="hero-subtitle">
        {{ authStore.isAuthenticated ? $t('portal.authSubtitle') : $t('portal.guestSubtitle') }}
      </p>

      <div class="portal-actions">
        <router-link to="/tournaments" class="crimson-btn">
          {{ $t('portal.openTournaments') }}
        </router-link>

        <router-link
          v-if="authStore.canCreateTournament"
          :to="{ path: '/tournaments', query: { create: '1' } }"
          class="ghost-outline-btn"
        >
          {{ $t('header.createTournament') }}
        </router-link>
      </div>
    </main>

    <footer class="bottom-ticker">
      <template v-if="nearestTournament">
        <div class="ticker-left">
          <span class="ticker-dot"></span>
          <span class="ticker-label">{{ $t('portal.nearestStart') }}</span>
          <strong class="ticker-name">{{ nearestTournament.name }}</strong>
          <span class="ticker-tag">{{ nearestTournament.format }}</span>
        </div>

        <div class="ticker-right">
          <span>{{ formatDate(nearestTournament.startDate) }}</span>
          <router-link
            :to="
              nearestTournament.status === 'draft'
                ? `/tournaments/${nearestTournament.id}/draft`
                : `/tournaments/${nearestTournament.id}`
            "
            class="ticker-link"
            :class="{ 'ticker-link--live': nearestTournament.status === 'draft' }"
          >
            <template v-if="nearestTournament.status === 'draft'">
              <svg
                class="ticker-live-icon"
                width="10"
                height="10"
                viewBox="0 0 10 10"
                fill="none"
                aria-hidden="true"
              >
                <circle cx="5" cy="5" r="4" stroke="currentColor" stroke-opacity="0.4" stroke-width="1.2" />
                <circle cx="5" cy="5" r="2.2" fill="currentColor" />
              </svg>
              <span>{{ $t('portal.watchDraftLive') }}</span>
            </template>
            <span v-else>{{ tickerApplyLabel }}</span>

            <svg
              class="ticker-arrow"
              width="13"
              height="13"
              viewBox="0 0 16 16"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M3 8h10m0 0L9.25 4.25M13 8l-3.75 3.75"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </router-link>
        </div>
      </template>

      <template v-else-if="workspaceStore.tournamentsListLoaded">
        <div class="ticker-left">
          <span class="ticker-label">{{ $t('portal.noEventsTicker') }}</span>
        </div>
      </template>
    </footer>

    <aside v-if="isDev" class="canopy-dev">
      <button
        v-if="!canopyPanelOpen"
        type="button"
        class="canopy-dev-pill"
        @click="canopyPanelOpen = true"
      >
        Частицы (DEV)
      </button>

      <div v-else class="canopy-dev-bar">
        <button
          type="button"
          class="canopy-dev-btn"
          :class="{ active: canopyPalette === 'crimson' }"
          @click="canopyPalette = 'crimson'"
        >
          Crimson
        </button>
        <button
          type="button"
          class="canopy-dev-btn"
          :class="{ active: canopyPalette === 'lilac' }"
          @click="canopyPalette = 'lilac'"
        >
          Lilac
        </button>
        <span class="canopy-dev-sep"></span>
        <button
          type="button"
          class="canopy-dev-btn"
          :class="{ active: canopyShowArt }"
          @click="canopyShowArt = !canopyShowArt"
        >
          Арт: {{ canopyShowArt ? 'вкл' : 'выкл' }}
        </button>
        <button
          type="button"
          class="canopy-dev-btn"
          :class="{ active: canopyOverText }"
          @click="canopyOverText = !canopyOverText"
        >
          {{ canopyOverText ? 'Поверх текста' : 'За текстом' }}
        </button>
        <button
          type="button"
          class="canopy-dev-btn"
          :class="{ active: canopyFly }"
          @click="canopyFly = !canopyFly"
        >
          {{ canopyFly ? 'Вернуть' : 'Пролёт' }}
        </button>
        <button
          type="button"
          class="canopy-dev-close"
          title="Свернуть"
          @click="canopyPanelOpen = false"
        >
          ×
        </button>
      </div>
    </aside>
  </div>
</template>

<style scoped>
.portal-page {
  --bg-obsidian: var(--bg-canvas, var(--bg-canvas));
  --crimson: var(--accent-primary);
  --crimson-glow: rgba(var(--accent-primary-rgb), 0.42);
  --pearl: var(--text-primary, #f5f3fa);
  --muted: var(--text-secondary, #c5bfd4);
  --champagne: var(--accent-champagne, var(--accent-secondary));

  position: relative;
  width: 100%;
  margin-top: calc(-1 * var(--header-height));
  padding-top: var(--header-height);
  height: 100vh;
  height: 100dvh;
  overflow: hidden;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
}

.grain-overlay {
  position: fixed;
  inset: 0;
  pointer-events: none;
  z-index: 30;
  opacity: 0.035;
  background-image: radial-gradient(rgba(255, 255, 255, 0.8) 1px, transparent 0);
  background-size: 24px 24px;
}

.hero-artwork {
  position: absolute;
  inset: -8px;
  background-size: cover;
  background-position: center 14%;
  filter: brightness(0.78) contrast(1.07) saturate(1.05);
  transition: transform 0.25s ease-out;
  z-index: 1;
}

.hero-vignette {
  position: absolute;
  inset: 0;
  z-index: 2;
  background:
    radial-gradient(ellipse 64% 58% at 50% 48%, rgba(11, 10, 18, 0.5) 0%, rgba(11, 10, 18, 0.88) 84%),
    linear-gradient(
      180deg,
      rgba(11, 10, 18, 0.6) 0%,
      rgba(11, 10, 18, 0.14) 48%,
      rgba(11, 10, 18, 0.92) 100%
    );
}

.portal-center {
  position: relative;
  z-index: 10;
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 24px 6% 20px;
  max-width: 860px;
  margin: 0 auto;
}

.eyebrow {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.26em;
  text-transform: uppercase;
  color: var(--champagne);
  margin: 0;
}

@media (max-width: 680px) {
  .eyebrow {
    font-size: 10px;
    letter-spacing: 0.16em;
    line-height: 1.5;
    text-wrap: balance;
  }
}

.editorial-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(44px, 7.2vw, 90px);
  font-weight: 300;
  letter-spacing: 0.16em;
  line-height: 1.04;
  margin: 18px 0 20px;
  color: var(--champagne);
  background: linear-gradient(180deg, #faf4eb 0%, var(--accent-secondary) 58%, #bfa37e 100%);
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
  filter: drop-shadow(0 8px 28px rgba(0, 0, 0, 0.78));
}

.hero-subtitle {
  max-width: 560px;
  color: rgba(244, 241, 248, 0.8);
  font-size: 15px;
  line-height: 1.65;
  margin: 0 0 36px;
}

.portal-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 16px;
}

.crimson-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 14px 30px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  cursor: pointer;
  box-shadow: 0 8px 28px var(--crimson-glow);
  transition:
    transform 0.2s,
    box-shadow 0.2s;
}

.crimson-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 12px 34px rgba(var(--accent-primary-rgb), 0.65);
}

.ghost-outline-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  background: rgba(var(--bg-deep-rgb), 0.55);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--champagne);
  padding: 14px 26px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  backdrop-filter: blur(8px);
  cursor: pointer;
  transition: all 0.2s;
}

.ghost-outline-btn:hover {
  border-color: var(--pearl);
  color: var(--pearl);
  background: rgba(255, 255, 255, 0.08);
}

.bottom-ticker {
  position: relative;
  z-index: 10;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 5%;
  background: rgba(15, 13, 24, 0.84);
  border-top: 1px solid rgba(255, 255, 255, 0.11);
  backdrop-filter: blur(12px);
  font-size: 12px;
}

.ticker-left,
.ticker-right {
  display: flex;
  align-items: center;
  gap: 10px;
}

.ticker-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 8px #34d399;
}

.ticker-label {
  font-size: 10px;
  letter-spacing: 0.2em;
  color: var(--muted);
}

.ticker-name {
  font-family: inherit;
  font-size: 13px;
  font-weight: 600;
  letter-spacing: 0.03em;
  line-height: 1.2;
  font-variant-numeric: lining-nums;
  color: var(--pearl);
}

.ticker-tag {
  font-size: 10px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.07);
  color: var(--champagne);
  border: 1px solid rgba(255, 255, 255, 0.14);
}

.ticker-right {
  color: var(--muted);
}


.ticker-link {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-left: 12px;
  color: var(--champagne);
  text-decoration: none;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.14em;
  transition: color 0.2s;
}

.ticker-link:hover {
  color: #fb7185;
}

.ticker-link--live {
  color: #fb7185;
}

.ticker-live-icon {
  flex-shrink: 0;
  animation: ticker-live-pulse 1.8s ease-in-out infinite;
}

.ticker-arrow {
  flex-shrink: 0;
  transition: transform 0.2s ease;
}

.ticker-link:hover .ticker-arrow {
  transform: translateX(3px);
}

@keyframes ticker-live-pulse {
  0%,
  100% {
    opacity: 1;
  }
  50% {
    opacity: 0.45;
  }
}

@media (max-width: 768px) {
  .bottom-ticker {
    justify-content: center;
    text-align: center;
  }
}
.portal-page--dark {
  background-color: #050307;
  background-image: radial-gradient(
    ellipse 86% 74% at 50% 16%,
    #1e0914 0%,
    #0a050a 52%,
    #050307 100%
  );
}

.portal-page--lilac {
  background-color: #050308;
  background-image: radial-gradient(
    ellipse 86% 74% at 50% 16%,
    #180c29 0%,
    #0a0612 52%,
    #050308 100%
  );
}

.portal-page--lilac .crimson-btn {
  background: linear-gradient(135deg, #8b5cf6 0%, #5b21b6 100%);
  box-shadow: 0 8px 28px rgba(124, 58, 237, 0.48);
}

.portal-page--lilac .crimson-btn:hover {
  box-shadow: 0 12px 34px rgba(139, 92, 246, 0.65);
}

.portal-page--dark .grain-overlay {
  opacity: 0;
  transition: opacity 0.4s ease;
}

.portal-center .eyebrow,
.portal-center .editorial-title,
.portal-center .hero-subtitle {
  cursor: default;
  user-select: none;
  -webkit-user-select: none;
}

.hero-artwork {
  transition:
    transform 0.25s ease-out,
    opacity 0.4s ease;
}

.hero-artwork--hidden {
  opacity: 0;
}

.hero-vignette--deep {
  background: radial-gradient(
    ellipse 62% 56% at 50% 48%,
    rgba(6, 4, 10, 0.54) 0%,
    rgba(6, 4, 10, 0.2) 56%,
    rgba(6, 4, 10, 0.72) 100%
  );
}

.canopy-dev {
  position: fixed;
  right: 18px;
  bottom: 70px;
  z-index: 60;
}

.canopy-dev-pill,
.canopy-dev-bar {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  border-radius: 999px;
  background: rgba(12, 11, 18, 0.86);
  border: 1px solid rgba(255, 255, 255, 0.14);
  backdrop-filter: blur(12px);
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.45);
  color: #e5e7eb;
  font-size: 11px;
}

.canopy-dev-btn {
  padding: 5px 10px;
  border-radius: 999px;
  border: 1px solid transparent;
  background: transparent;
  color: #b7b5c4;
  font-size: 11px;
  font-weight: 500;
  cursor: pointer;
  transition:
    background 0.15s ease,
    color 0.15s ease,
    border-color 0.15s ease;
}

.canopy-dev-btn:hover {
  color: #fff;
  background: rgba(255, 255, 255, 0.08);
}

.canopy-dev-btn.active {
  color: #fff;
  background: rgba(255, 255, 255, 0.14);
  border-color: rgba(255, 255, 255, 0.3);
}

.canopy-dev-sep {
  width: 1px;
  height: 16px;
  background: rgba(255, 255, 255, 0.14);
}

.canopy-dev-close {
  width: 24px;
  height: 24px;
  border-radius: 999px;
  border: none;
  background: transparent;
  color: #9ca3af;
  font-size: 15px;
  line-height: 1;
  cursor: pointer;
}

.canopy-dev-close:hover {
  color: #fff;
  background: rgba(255, 255, 255, 0.1);
}

@media (max-width: 768px) {
  .canopy-dev {
    left: 12px;
    right: 12px;
    bottom: 84px;
    display: flex;
    justify-content: center;
  }

  .canopy-dev-bar {
    flex-wrap: wrap;
    justify-content: center;
    border-radius: 12px;
  }

  .canopy-dev-sep {
    display: none;
  }
}
</style>
