<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TournamentHub } from '@/types/tournament'

const props = defineProps<{
  hub: TournamentHub
  captainsCount: number
  isLiveConnected: boolean
}>()

const { t, locale } = useI18n({ useScope: 'global' })

const localizedStatus = computed(() => {
  const map: Record<string, string> = {
    registration: t('tournaments.statuses.registration'),
    closed: t('tournaments.statuses.closed'),
    draft: t('tournaments.statuses.draft'),
    drafting: t('tournaments.statuses.drafting'),
    active: t('tournaments.statuses.active'),
    completed: t('tournaments.statuses.completed'),
    cancelled: t('tournaments.statuses.cancelled'),
  }
  return map[props.hub.status] || props.hub.status
})

const currentStageIndex = computed(() => {
  const st = props.hub.status
  if (st === 'draft' || st === 'drafting') return 1
  if (st === 'active' || st === 'completed') return 2
  return 0
})

const targetPlayersCount = computed(() =>
  props.hub.format === '1v1' ? props.hub.maxTeams : props.hub.maxTeams * 5,
)

const fillPercent = computed(() => {
  if (targetPlayersCount.value <= 0) return 0
  return Math.min(100, Math.round((props.hub.registeredTeams / targetPlayersCount.value) * 100))
})

function formatStageDate(dateStr?: string | null): string {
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

const timelineSteps = computed(() => [
  {
    num: '01',
    title: t('tournamentHub.timeline.ratingAdjustment'),
    desc: t('tournamentHub.timeline.ratingAdjustmentDesc'),
    date: formatStageDate(props.hub.ratingAdjustmentDate),
    active: currentStageIndex.value === 0,
    done: currentStageIndex.value > 0,
  },
  {
    num: '02',
    title: t('tournamentHub.timeline.draft'),
    desc: t('tournamentHub.timeline.draftDesc'),
    date: formatStageDate(props.hub.draftDate),
    active: currentStageIndex.value === 1,
    done: currentStageIndex.value > 1,
  },
  {
    num: '03',
    title: t('tournamentHub.timeline.start'),
    desc: t('tournamentHub.timeline.startDesc'),
    date: formatStageDate(props.hub.startDate),
    active: currentStageIndex.value === 2,
    done: props.hub.status === 'completed',
  },
])
</script>

<template>
  <section class="hero-card" :class="{ 'has-art': Boolean(hub.bannerUrl) }">
    <div
      v-if="hub.bannerUrl"
      class="hero-art"
      :style="{ backgroundImage: `url(${hub.bannerUrl})` }"
      aria-hidden="true"
    ></div>

    <div class="hero-content">
      <div class="hero-top-line">
        <div class="hero-badges">
          <span class="status-pill" :class="hub.status">
            <span class="status-dot"></span>
            <span>{{ localizedStatus }}</span>
          </span>
          <span class="pill-format">{{ hub.format }}</span>
          <span class="pill-mode">
            {{
              hub.draftMode === 'budget'
                ? t('tournamentHub.draftModeBudget', { budget: hub.teamBudget ?? 30 })
                : t('tournamentHub.draftModeFree')
            }}
          </span>
        </div>

        <div class="sync-pill" :class="{ online: isLiveConnected }">
          <span class="sync-dot"></span>
          <span>{{
            isLiveConnected ? t('tournamentHub.liveSync') : t('tournamentHub.pollingSync')
          }}</span>
        </div>
      </div>

      <h1 class="hero-title">{{ hub.name }}</h1>

      <div class="hero-meta-grid">
        <div class="meta-box">
          <span>{{ t('tournamentHub.meta.startTime') }}</span>
          <strong>{{ formatStageDate(hub.startDate) }}</strong>
        </div>

        <div class="meta-box">
          <span>{{ t('tournamentHub.meta.poolSlots') }}</span>
          <strong>{{ hub.registeredTeams }} / {{ targetPlayersCount }}</strong>
          <div class="progress-track">
            <div class="progress-fill" :style="{ width: `${fillPercent}%` }"></div>
          </div>
        </div>

        <div class="meta-box">
          <span>{{ t('tournamentHub.meta.readyCaptains') }}</span>
          <strong>{{ captainsCount }} / {{ hub.maxTeams }}</strong>
        </div>
      </div>

      <div class="timeline-section">
        <div class="timeline-label">{{ t('tournamentHub.timeline.title') }}</div>
        <div class="stage-stepper">
          <template v-for="(step, idx) in timelineSteps" :key="step.num">
            <div class="step-item" :class="{ active: step.active, done: step.done }">
              <span class="step-num">{{ step.done ? '✓' : step.num }}</span>
              <div class="step-text">
                <strong>{{ step.title }}</strong>
                <span class="step-date">{{ step.date }}</span>
                <span class="step-desc">{{ step.desc }}</span>
              </div>
            </div>

            <div
              v-if="idx < timelineSteps.length - 1"
              class="step-line"
              :class="{ filled: step.done }"
            ></div>
          </template>
        </div>
      </div>
    </div>
  </section>
</template>

<style scoped>
.hero-card {
  position: relative;
  overflow: hidden;
  background: rgba(14, 12, 22, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.09);
  border-radius: 16px;
  padding: 30px 32px;
  margin-bottom: 18px;
}

.hero-art {
  position: absolute;
  top: 0;
  right: 0;
  bottom: 0;
  width: 66%;
  background-size: cover;
  background-position: right 24%;
  opacity: 0.24;
  filter: saturate(0.75) brightness(0.88);
  -webkit-mask-image:
    linear-gradient(90deg, transparent 10%, rgba(0, 0, 0, 0.6) 45%, #000 85%),
    linear-gradient(180deg, #000 0%, #000 72%, transparent 100%);
  -webkit-mask-composite: source-in;
  mask-image:
    linear-gradient(90deg, transparent 10%, rgba(0, 0, 0, 0.6) 45%, #000 85%),
    linear-gradient(180deg, #000 0%, #000 72%, transparent 100%);
  mask-composite: intersect;
  pointer-events: none;
}

.hero-content {
  position: relative;
  z-index: 1;
}

.hero-top-line {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.hero-badges {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.status-pill,
.pill-format,
.pill-mode {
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
  background: rgba(52, 211, 153, 0.14);
  color: #6ee7b7;
  border: 1px solid rgba(52, 211, 153, 0.35);
}

.status-pill.draft,
.status-pill.drafting {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
  border-color: rgba(225, 29, 72, 0.45);
}

.status-pill.closed,
.status-pill.completed,
.status-pill.cancelled {
  background: rgba(255, 255, 255, 0.06);
  color: #9892a6;
  border-color: rgba(255, 255, 255, 0.12);
}

.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.pill-format {
  background: rgba(147, 51, 234, 0.18);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.38);
}

.pill-mode {
  background: rgba(216, 195, 165, 0.12);
  color: #d8c3a5;
  border: 1px solid rgba(216, 195, 165, 0.3);
}

.sync-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.1em;
  padding: 3px 9px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.06);
  color: #9892a6;
}

.sync-pill.online {
  background: rgba(16, 185, 129, 0.14);
  color: #6ee7b7;
}

.sync-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.hero-title {
  font-family: 'Manrope', 'Cormorant Garamond', sans-serif;
  font-size: clamp(28px, 3.6vw, 42px);
  font-weight: 600;
  letter-spacing: -0.02em;
  margin: 0 0 22px;
  color: #f4f1f8;
  text-shadow: 0 2px 18px rgba(7, 6, 11, 0.8);
}

.hero-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 14px;
  margin-bottom: 24px;
}

.meta-box {
  background: rgba(7, 6, 11, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 10px;
  padding: 13px 16px;
  display: flex;
  flex-direction: column;
  gap: 5px;
  backdrop-filter: blur(6px);
}

.meta-box span {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #9892a6;
}

.meta-box strong {
  font-size: 16px;
  color: #f4f1f8;
}

.progress-track {
  height: 4px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  overflow: hidden;
  margin-top: 4px;
}

.progress-fill {
  height: 100%;
  border-radius: 999px;
  background: linear-gradient(90deg, #e11d48, #d8c3a5);
  transition: width 0.3s ease;
}

.timeline-section {
  padding-top: 18px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

.timeline-label {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.18em;
  text-transform: uppercase;
  color: #d8c3a5;
  margin-bottom: 12px;
}

.stage-stepper {
  display: flex;
  align-items: flex-start;
  gap: 14px;
}

.step-item {
  display: flex;
  align-items: flex-start;
  gap: 11px;
  opacity: 0.48;
  transition: opacity 0.2s ease;
}

.step-item.active,
.step-item.done {
  opacity: 1;
}

.step-num {
  width: 28px;
  height: 28px;
  flex-shrink: 0;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  border: 1px solid rgba(255, 255, 255, 0.22);
}

.step-item.active .step-num {
  background: #e11d48;
  border-color: #e11d48;
  color: #fff;
}

.step-item.done .step-num {
  background: rgba(52, 211, 153, 0.18);
  border-color: #34d399;
  color: #34d399;
}

.step-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.step-text strong {
  font-size: 13px;
  color: #f4f1f8;
}

.step-date {
  font-size: 12px;
  font-weight: 600;
  color: #d8c3a5;
}

.step-desc {
  font-size: 11px;
  color: #9892a6;
}

.step-line {
  flex: 1;
  height: 1px;
  margin-top: 14px;
  background: rgba(255, 255, 255, 0.12);
}

.step-line.filled {
  background: #34d399;
}

@media (max-width: 820px) {
  .stage-stepper {
    flex-direction: column;
    gap: 12px;
  }

  .step-line {
    display: none;
  }
}
</style>
