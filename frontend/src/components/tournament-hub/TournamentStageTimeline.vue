<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TournamentHub } from '@/types/tournament'

const props = withDefaults(
  defineProps<{
    hub: TournamentHub
    orientation?: 'horizontal' | 'vertical'
  }>(),
  {
    orientation: 'horizontal',
  },
)

const { t, locale } = useI18n({ useScope: 'global' })

const currentStageIndex = computed(() => {
  const st = props.hub.status
  if (st === 'closed' || st === 'draft' || st === 'drafting') return 1
  if (st === 'active' || st === 'completed') return 2
  return 0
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
  <div class="stage-stepper" :class="props.orientation">
    <template v-for="(step, idx) in timelineSteps" :key="step.num">
      <div class="step-item" :class="{ active: step.active, done: step.done }">
        <span class="step-num">
          <svg v-if="step.done" width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true">
            <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
          <template v-else>{{ step.num }}</template>
        </span>
        <div class="step-text">
          <div class="step-head-inline">
            <strong>{{ step.title }}</strong>
            <span class="step-date">{{ step.date }}</span>
          </div>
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
</template>

<style scoped>
.stage-stepper {
  display: flex;
  align-items: flex-start;
  gap: 14px;
}

.stage-stepper.vertical {
  flex-direction: column;
  gap: 0;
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
  width: 26px;
  height: 26px;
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
  background: var(--accent-primary);
  border-color: var(--accent-primary);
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

.step-head-inline {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px;
}

.step-head-inline strong {
  font-size: 13px;
  color: var(--text-primary);
}

.step-date {
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-secondary);
}

.step-desc {
  font-size: 11.5px;
  color: var(--text-muted);
}

.stage-stepper.horizontal .step-line {
  flex: 1;
  height: 1px;
  margin-top: 13px;
  background: rgba(255, 255, 255, 0.1);
}

.stage-stepper.vertical .step-line {
  width: 1px;
  height: 18px;
  margin: 4px 0 4px 12.5px;
  background: rgba(255, 255, 255, 0.12);
}

.step-line.filled {
  background: #34d399;
}

@media (max-width: 860px) {
  .stage-stepper.horizontal {
    flex-direction: column;
    gap: 12px;
  }

  .stage-stepper.horizontal .step-line {
    display: none;
  }
}
</style>
