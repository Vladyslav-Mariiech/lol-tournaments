<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import AppHeader from '@/components/AppHeader.vue'
import akaliHero from '@/assets/akali_hero_firestarter.jpg'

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
const { t, locale } = useI18n({ useScope: 'global' })

const tournaments = ref<Tournament[]>([])
const parallax = ref({ x: 0, y: 0 })
const nowMs = ref(Date.now())
let timerId: number | null = null

const featuredTournament = computed<Tournament | null>(() => {
  if (tournaments.value.length === 0) return null
  const sorted = [...tournaments.value].sort((a, b) => {
    const tA = a.startDate ? new Date(a.startDate.replace(' ', 'T')).getTime() : Infinity
    const tB = b.startDate ? new Date(b.startDate.replace(' ', 'T')).getTime() : Infinity
    return tA - tB
  })
  return sorted[0] ?? null
})

const countdown = computed(() => {
  const targetStr = featuredTournament.value?.startDate
  if (!targetStr) return null
  const targetMs = new Date(targetStr.replace(' ', 'T')).getTime()
  if (Number.isNaN(targetMs)) return null

  const diff = Math.max(0, targetMs - nowMs.value)
  const totalSec = Math.floor(diff / 1000)
  const days = Math.floor(totalSec / 86400)
  const hours = Math.floor((totalSec % 86400) / 3600)
  const minutes = Math.floor((totalSec % 3600) / 60)
  const seconds = totalSec % 60

  const pad = (n: number) => String(n).padStart(2, '0')
  return {
    days: pad(days),
    hours: pad(hours),
    minutes: pad(minutes),
    seconds: pad(seconds),
  }
})

const featuredFillPercent = computed(() => {
  const item = featuredTournament.value
  if (!item || !item.maxTeams) return 0
  return Math.min(100, Math.round(((item.registeredTeams ?? 0) / item.maxTeams) * 100))
})

function handleHeroMouseMove(e: MouseEvent) {
  const x = (e.clientX / window.innerWidth - 0.5) * -16
  const y = (e.clientY / window.innerHeight - 0.5) * -12
  parallax.value = { x, y }
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return t('tournaments.dateTbd')
  const parsed = new Date(dateStr.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return dateStr
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'long',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
}

function scrollToMechanics() {
  document.getElementById('mechanics')?.scrollIntoView({ behavior: 'smooth' })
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

onMounted(async () => {
  timerId = window.setInterval(() => {
    nowMs.value = Date.now()
  }, 1000)

  await authStore.fetchUser()
  await fetchTournaments()
})

onUnmounted(() => {
  if (timerId !== null) {
    clearInterval(timerId)
  }
})
</script>

<template>
  <div class="showcase-page">
    <div class="grain-overlay" aria-hidden="true"></div>

    <AppHeader />

    <!-- ================================================================== -->
    <!-- 1. HERO: ВИТРИНА ФЛАГМАНСКОГО ТУРНИРА + LIVE-ТАЙМЕР                -->
    <!-- ================================================================== -->
    <section class="featured-hero" @mousemove="handleHeroMouseMove">
      <div
        class="hero-artwork"
        :style="{
          backgroundImage: `url(${akaliHero})`,
          transform: `scale(1.06) translate3d(${parallax.x}px, ${parallax.y}px, 0)`,
        }"
      ></div>
      <div class="hero-vignette"></div>

      <div class="hero-content">
        <template v-if="featuredTournament">
          <div class="featured-badges">
            <span class="eyebrow">{{ $t('showcase.featuredEyebrow') }}</span>
            <span class="format-chip">{{ featuredTournament.format }}</span>
            <span class="date-chip">{{ formatDate(featuredTournament.startDate) }}</span>
          </div>

          <h1 class="featured-title">{{ featuredTournament.name }}</h1>

          <!-- Таймер обратного отсчёта -->
          <div v-if="countdown" class="countdown-grid">
            <div class="time-cell">
              <span class="time-num">{{ countdown.days }}</span>
              <span class="time-label">{{ $t('showcase.days') }}</span>
            </div>
            <span class="time-colon">:</span>
            <div class="time-cell">
              <span class="time-num">{{ countdown.hours }}</span>
              <span class="time-label">{{ $t('showcase.hours') }}</span>
            </div>
            <span class="time-colon">:</span>
            <div class="time-cell">
              <span class="time-num">{{ countdown.minutes }}</span>
              <span class="time-label">{{ $t('showcase.minutes') }}</span>
            </div>
            <span class="time-colon">:</span>
            <div class="time-cell">
              <span class="time-num accent">{{ countdown.seconds }}</span>
              <span class="time-label">{{ $t('showcase.seconds') }}</span>
            </div>
          </div>

          <!-- Прогресс заполнения слотов -->
          <div class="slots-bar-wrap">
            <div class="slots-caption">
              <span>
                {{
                  $t('showcase.slotsProgress', {
                    registered: featuredTournament.registeredTeams ?? 0,
                    max: featuredTournament.maxTeams,
                  })
                }}
              </span>
              <span>{{ featuredFillPercent }}%</span>
            </div>
            <div class="slots-track">
              <div class="slots-fill" :style="{ width: `${featuredFillPercent}%` }"></div>
            </div>
          </div>

          <div class="hero-actions">
            <router-link to="/tournaments" class="crimson-btn">
              {{ $t('showcase.applyCta') }}
            </router-link>
            <router-link to="/tournaments" class="ghost-outline-btn">
              {{ $t('showcase.allTournamentsCta', { count: tournaments.length }) }}
            </router-link>
          </div>
        </template>

        <!-- Запасной экран, если активных турниров пока нет -->
        <template v-else>
          <p class="eyebrow">{{ $t('showcase.fallbackEyebrow') }}</p>
          <h1 class="featured-title">{{ $t('showcase.fallbackTitle') }}</h1>
          <p class="fallback-sub">{{ $t('showcase.fallbackSubtitle') }}</p>
          <div class="hero-actions">
            <router-link to="/tournaments" class="crimson-btn">
              {{ $t('showcase.allTournamentsCta', { count: 0 }) }}
            </router-link>
          </div>
        </template>

        <button type="button" class="scroll-cue" @click="scrollToMechanics">
          <span>{{ $t('showcase.scrollHint') }}</span>
          <span class="arrow">↓</span>
        </button>
      </div>
    </section>

    <!-- ================================================================== -->
    <!-- 2. БЛОК «КАК УСТРОЕН ДРАФТ» (3 ЖУРНАЛЬНЫЕ КОЛОНКИ)                  -->
    <!-- ================================================================== -->
    <section id="mechanics" class="editorial-section">
      <div class="section-header">
        <span class="eyebrow">{{ $t('showcase.howEyebrow') }}</span>
        <h2>{{ $t('showcase.howTitle') }}</h2>
      </div>

      <div class="steps-grid">
        <article class="step-card">
          <span class="step-num">01</span>
          <h3>{{ $t('showcase.step1Title') }}</h3>
          <p>{{ $t('showcase.step1Desc') }}</p>
        </article>

        <article class="step-card">
          <span class="step-num">02</span>
          <h3>{{ $t('showcase.step2Title') }}</h3>
          <p>{{ $t('showcase.step2Desc') }}</p>
        </article>

        <article class="step-card">
          <span class="step-num">03</span>
          <h3>{{ $t('showcase.step3Title') }}</h3>
          <p>{{ $t('showcase.step3Desc') }}</p>
        </article>
      </div>
    </section>

    <!-- ================================================================== -->
    <!-- 3. БЛОК «ФОРМАТЫ ПРОВЕДЕНИЯ» (5V5 VS 1V1)                          -->
    <!-- ================================================================== -->
    <section class="editorial-section formats-section">
      <div class="section-header">
        <span class="eyebrow">{{ $t('showcase.formatsEyebrow') }}</span>
        <h2>{{ $t('showcase.formatsTitle') }}</h2>
      </div>

      <div class="formats-grid">
        <div class="format-panel">
          <span class="format-badge purple">{{ $t('showcase.riftTag') }}</span>
          <h3>{{ $t('showcase.riftTitle') }}</h3>
          <p>{{ $t('showcase.riftDesc') }}</p>
        </div>

        <div class="format-panel">
          <span class="format-badge crimson">{{ $t('showcase.aramTag') }}</span>
          <h3>{{ $t('showcase.aramTitle') }}</h3>
          <p>{{ $t('showcase.aramDesc') }}</p>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.showcase-page {
  --bg-obsidian: #07060b;
  --bg-surface: rgba(14, 12, 22, 0.72);
  --crimson: #e11d48;
  --crimson-glow: rgba(225, 29, 72, 0.45);
  --violet: #9333ea;
  --pearl: #f4f1f8;
  --muted: #9892a6;
  --champagne: #d8c3a5;

  min-height: 100vh;
  background-color: var(--bg-obsidian);
  color: var(--pearl);
  position: relative;
  overflow-x: hidden;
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

.eyebrow {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.24em;
  text-transform: uppercase;
  color: var(--champagne);
}

/* ============================================================================
   HERO С ВИТРИНОЙ И ТАЙМЕРОМ
   ============================================================================ */
.featured-hero {
  position: relative;
  min-height: 100vh;
  min-height: 100dvh;
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
  padding: 110px 6% 48px;
  overflow: hidden;
}

.hero-artwork {
  position: absolute;
  inset: -24px;
  background-size: cover;
  background-position: center 22%;
  filter: brightness(0.56) contrast(1.15) saturate(1.08);
  transition: transform 0.25s ease-out;
  z-index: 1;
}

.hero-vignette {
  position: absolute;
  inset: 0;
  z-index: 2;
  background:
    radial-gradient(circle at 50% 45%, rgba(7, 6, 11, 0.25) 0%, rgba(7, 6, 11, 0.92) 80%),
    linear-gradient(180deg, rgba(7, 6, 11, 0.65) 0%, rgba(7, 6, 11, 0.2) 45%, #07060b 100%);
}

.hero-content {
  position: relative;
  z-index: 10;
  max-width: 820px;
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
}

.featured-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: 10px;
}

.format-chip,
.date-chip {
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.12em;
  padding: 4px 10px;
  border-radius: 4px;
}

.format-chip {
  background: rgba(147, 51, 234, 0.22);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.4);
}

.date-chip {
  background: rgba(255, 255, 255, 0.06);
  color: var(--pearl);
  border: 1px solid rgba(255, 255, 255, 0.14);
}

.featured-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(46px, 7.5vw, 94px);
  font-weight: 300;
  letter-spacing: 0.12em;
  line-height: 1.04;
  margin: 18px 0 28px;
  color: var(--champagne);
  text-shadow: 0 12px 42px rgba(0, 0, 0, 0.85);
}

.fallback-sub {
  max-width: 540px;
  color: rgba(244, 241, 248, 0.78);
  font-size: 15px;
  line-height: 1.65;
  margin: 0 0 32px;
}

/* Таймер */
.countdown-grid {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 14px;
  padding: 18px 28px;
  background: rgba(12, 10, 20, 0.68);
  border: 1px solid rgba(255, 255, 255, 0.1);
  backdrop-filter: blur(14px);
  border-radius: 10px;
  margin-bottom: 24px;
}

.time-cell {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 62px;
}

.time-num {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 40px;
  font-weight: 600;
  line-height: 1;
  color: var(--pearl);
  font-variant-numeric: tabular-nums;
}

.time-num.accent {
  color: #fb7185;
}

.time-label {
  margin-top: 6px;
  font-size: 9px;
  letter-spacing: 0.2em;
  color: var(--muted);
}

.time-colon {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 32px;
  color: rgba(216, 195, 165, 0.45);
  padding-bottom: 14px;
}

/* Прогресс слотов */
.slots-bar-wrap {
  width: 100%;
  max-width: 420px;
  margin-bottom: 32px;
}

.slots-caption {
  display: flex;
  justify-content: space-between;
  font-size: 10px;
  font-weight: 600;
  letter-spacing: 0.18em;
  color: var(--muted);
  margin-bottom: 8px;
}

.slots-track {
  width: 100%;
  height: 4px;
  background: rgba(255, 255, 255, 0.1);
  border-radius: 999px;
  overflow: hidden;
}

.slots-fill {
  height: 100%;
  background: linear-gradient(90deg, var(--violet), var(--crimson));
  border-radius: 999px;
  transition: width 0.4s ease;
}

.hero-actions {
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
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 14px 30px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  box-shadow: 0 8px 28px var(--crimson-glow);
  transition:
    transform 0.2s,
    box-shadow 0.2s;
}

.crimson-btn:hover {
  transform: translateY(-2px);
  box-shadow: 0 12px 34px rgba(225, 29, 72, 0.65);
}

.ghost-outline-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  background: rgba(7, 6, 11, 0.55);
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: var(--champagne);
  padding: 14px 26px;
  border-radius: 4px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  backdrop-filter: blur(8px);
  transition: all 0.2s;
}

.ghost-outline-btn:hover {
  border-color: var(--pearl);
  color: var(--pearl);
  background: rgba(255, 255, 255, 0.08);
}

.scroll-cue {
  margin-top: 44px;
  background: transparent;
  border: 0;
  color: var(--muted);
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  font-size: 10px;
  letter-spacing: 0.24em;
  cursor: pointer;
  transition: color 0.2s;
}

.scroll-cue:hover {
  color: var(--champagne);
}

.scroll-cue .arrow {
  font-size: 16px;
}

/* ============================================================================
   НИЖНИЕ ЖУРНАЛЬНЫЕ СЕКЦИИ
   ============================================================================ */
.editorial-section {
  position: relative;
  z-index: 10;
  max-width: 1200px;
  margin: 0 auto;
  padding: 64px 6%;
}

.formats-section {
  padding-bottom: 110px;
}

.section-header {
  margin-bottom: 36px;
}

.section-header h2 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 40px;
  font-weight: 400;
  margin: 8px 0 0;
  color: var(--pearl);
}

.steps-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: 24px;
}

.step-card {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 28px;
  backdrop-filter: blur(14px);
}

.step-num {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 38px;
  font-weight: 300;
  color: var(--champagne);
  display: block;
  margin-bottom: 14px;
}

.step-card h3 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 26px;
  font-weight: 600;
  margin: 0 0 10px;
  color: var(--pearl);
}

.step-card p {
  margin: 0;
  font-size: 14px;
  line-height: 1.65;
  color: var(--muted);
}

.formats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  gap: 24px;
}

.format-panel {
  background: linear-gradient(145deg, rgba(18, 15, 28, 0.85) 0%, rgba(10, 9, 16, 0.9) 100%);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 12px;
  padding: 32px;
}

.format-badge {
  display: inline-block;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  padding: 4px 10px;
  border-radius: 4px;
  margin-bottom: 16px;
}

.format-badge.purple {
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.35);
}

.format-badge.crimson {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
  border: 1px solid rgba(225, 29, 72, 0.38);
}

.format-panel h3 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 30px;
  font-weight: 600;
  margin: 0 0 12px;
  color: var(--pearl);
}

.format-panel p {
  margin: 0;
  font-size: 14px;
  line-height: 1.65;
  color: var(--muted);
}

@media (max-width: 640px) {
  .countdown-grid {
    gap: 8px;
    padding: 14px 16px;
  }
  .time-cell {
    min-width: 48px;
  }
  .time-num {
    font-size: 30px;
  }
}
</style>
