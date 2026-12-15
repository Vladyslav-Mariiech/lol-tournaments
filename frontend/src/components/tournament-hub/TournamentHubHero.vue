<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

export interface TournamentHeroInfo {
  id: number
  name: string
  format?: string
  status?: string
  maxTeams: number
  registeredTeams: number
  draftMode?: 'budget' | 'free'
  teamBudget?: number | null
  bannerUrl?: string | null
}

const props = withDefaults(
  defineProps<{
    hub: TournamentHeroInfo
    captainsCount: number
    sectionTag?: string
    liveConnected?: boolean | null
  }>(),
  {
    sectionTag: '',
    liveConnected: null,
  },
)

const { t } = useI18n({ useScope: 'global' })

const localizedStatus = computed(() => {
  const status = props.hub.status || 'registration'
  const map: Record<string, string> = {
    registration: t('tournaments.statuses.registration'),
    checkin: t('tournaments.statuses.checkin'),
    closed: t('tournaments.statuses.closed'),
    draft: t('tournaments.statuses.draft'),
    drafting: t('tournaments.statuses.drafting'),
    active: t('tournaments.statuses.active'),
    completed: t('tournaments.statuses.completed'),
    cancelled: t('tournaments.statuses.cancelled'),
  }
  return map[status] || status
})

const targetPlayersCount = computed(() =>
  props.hub.format === '1v1' ? props.hub.maxTeams : props.hub.maxTeams * 5,
)

const fillPercent = computed(() => {
  if (targetPlayersCount.value <= 0) return 0
  return Math.min(100, Math.round((props.hub.registeredTeams / targetPlayersCount.value) * 100))
})
</script>

<template>
  <section class="hero-fullbleed" :class="{ 'has-art': Boolean(hub.bannerUrl) }">
    <div
      v-if="hub.bannerUrl"
      class="hero-art"
      :style="{ backgroundImage: `url(${hub.bannerUrl})` }"
      aria-hidden="true"
    ></div>

    <div class="hero-inner">
      <div v-if="$slots.nav || $slots['nav-right']" class="hero-nav-slot">
        <div class="hero-nav-left">
          <slot name="nav" />
        </div>
        <div v-if="$slots['nav-right']" class="hero-nav-right">
          <slot name="nav-right" />
        </div>
      </div>

      <div class="hero-header-row">
        <div class="hero-title-group">
          <div class="hero-badges">
            <span class="status-pill" :class="hub.status || 'registration'">
              <span class="status-dot"></span>
              <span>{{ localizedStatus }}</span>
            </span>
            <span v-if="hub.format" class="pill-format">{{ hub.format }}</span>
            <span v-if="hub.draftMode" class="pill-mode">
              {{
                hub.draftMode === 'budget'
                  ? t('tournamentHub.draftModeBudget', { budget: hub.teamBudget ?? 30 })
                  : t('tournamentHub.draftModeFree')
              }}
            </span>
            <span v-if="sectionTag" class="pill-section">
              <span
                v-if="typeof liveConnected === 'boolean'"
                class="live-sync-dot"
                :class="{ connected: liveConnected }"
                title="Live sync"
              ></span>
              <span>{{ sectionTag }}</span>
            </span>
          </div>

          <h1 class="hero-title">{{ hub.name }}</h1>
        </div>

        <div class="hero-counters">
          <slot name="counters">
            <div class="counter-box">
              <span class="counter-label">{{ t('tournamentHub.meta.poolSlots') }}</span>
              <strong class="counter-value">{{ hub.registeredTeams }} / {{ targetPlayersCount }}</strong>
              <div class="progress-track">
                <div class="progress-fill" :style="{ width: `${fillPercent}%` }"></div>
              </div>
            </div>

            <div class="counter-box">
              <span class="counter-label">{{ t('tournamentHub.meta.readyCaptains') }}</span>
              <strong class="counter-value">{{ captainsCount }} / {{ hub.maxTeams }}</strong>
            </div>
          </slot>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.hero-fullbleed {
  position: relative;
  width: 100%;
  overflow: hidden;
  background:
    radial-gradient(ellipse 65% 80% at 15% 0%, rgba(var(--accent-primary-rgb), 0.1) 0%, transparent 65%),
    #100e1a;
  border-bottom: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  padding: 28px 0 28px;
}

.hero-art {
  position: absolute;
  top: 0;
  right: 0;
  bottom: 0;
  width: 62%;
  background-size: cover;
  background-position: right 22%;
  opacity: 0.32;
  filter: saturate(0.85) brightness(0.95);
  -webkit-mask-image:
    linear-gradient(90deg, transparent 8%, rgba(0, 0, 0, 0.6) 44%, #000 88%),
    linear-gradient(180deg, #000 0%, #000 72%, transparent 100%);
  -webkit-mask-composite: source-in;
  mask-image:
    linear-gradient(90deg, transparent 8%, rgba(0, 0, 0, 0.6) 44%, #000 88%),
    linear-gradient(180deg, #000 0%, #000 72%, transparent 100%);
  mask-composite: intersect;
  pointer-events: none;
}

.hero-inner {
  position: relative;
  z-index: 1;
  width: 100%;
  padding: 0 5%;
}

.hero-nav-slot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
  margin-bottom: 16px;
}

.hero-nav-left :deep(.tournament-subnav) {
  margin-bottom: 0;
}

.hero-header-row {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-end;
  gap: 24px;
}

.hero-title-group {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.hero-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.status-pill,
.pill-format,
.pill-mode,
.pill-section {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  padding: 4px 10px;
  border-radius: 5px;
}

.status-pill {
  background: rgba(52, 211, 153, 0.13);
  color: #6ee7b7;
  border: 1px solid rgba(52, 211, 153, 0.32);
}

.status-pill.checkin {
  background: rgba(245, 158, 11, 0.16);
  color: #fcd34d;
  border-color: rgba(245, 158, 11, 0.45);
}

.status-pill.draft,
.status-pill.drafting {
  background: rgba(var(--accent-primary-rgb), 0.18);
  color: #fda4af;
  border-color: rgba(var(--accent-primary-rgb), 0.45);
}

.status-pill.closed,
.status-pill.completed,
.status-pill.cancelled {
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-muted);
  border-color: rgba(255, 255, 255, 0.12);
}

.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.pill-format {
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-secondary, #c5bfd4);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
}

.pill-mode {
  background: rgba(var(--accent-secondary-rgb), 0.1);
  color: var(--accent-secondary);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.26);
}

.pill-section {
  background: rgba(255, 255, 255, 0.04);
  color: #b7b1c6;
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.live-sync-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #6b7280;
}

.live-sync-dot.connected {
  background: #34d399;
  box-shadow: 0 0 7px rgba(52, 211, 153, 0.75);
}

.hero-title {
  font-family: 'Manrope', 'Cormorant Garamond', sans-serif;
  font-size: clamp(30px, 3.6vw, 44px);
  font-weight: 600;
  letter-spacing: -0.02em;
  line-height: 1.1;
  margin: 0;
  color: var(--text-primary);
  text-shadow: 0 2px 18px rgba(var(--bg-deep-rgb), 0.85);
}

.hero-counters {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.hero-counters :deep(.counter-box),
.counter-box {
  min-width: 170px;
  background: rgba(20, 18, 32, 0.8);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  border-radius: 10px;
  padding: 12px 16px;
  display: flex;
  flex-direction: column;
  gap: 4px;
  backdrop-filter: blur(8px);
}

.hero-counters :deep(.counter-label),
.counter-label {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.15em;
  text-transform: uppercase;
  color: var(--text-muted);
}

.hero-counters :deep(.counter-value),
.counter-value {
  font-size: 18px;
  font-weight: 700;
  color: var(--text-primary);
}

.hero-counters :deep(.counter-sub),
.counter-sub {
  font-size: 11px;
  color: var(--text-muted);
}

.progress-track {
  height: 3px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  overflow: hidden;
  margin-top: 4px;
}

.progress-fill {
  height: 100%;
  border-radius: 999px;
  background: linear-gradient(90deg, var(--accent-primary), var(--accent-secondary));
  transition: width 0.3s ease;
}
</style>
