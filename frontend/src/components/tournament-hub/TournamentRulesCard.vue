<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TournamentHub } from '@/types/tournament'
import {
  parseRulesIntoChapters,
  resolveTournamentRules,
} from '@/constants/defaultTournamentRules'

const props = defineProps<{
  hub: TournamentHub
  embedded?: boolean
}>()

const emit = defineEmits<{
  openRules: [chapterIndex?: number]
}>()

const { locale, t } = useI18n({ useScope: 'global' })

const preferredLang = computed<'ru' | 'en'>(() => (locale.value === 'en' ? 'en' : 'ru'))
const resolved = computed(() => resolveTournamentRules(props.hub.rules, preferredLang.value))
const chapters = computed(() => parseRulesIntoChapters(resolved.value.text))

const quickHighlights = computed(() => {
  const budgetText =
    props.hub.draftMode === 'budget'
      ? `${props.hub.teamBudget ?? 43} pts`
      : t('tournamentHub.draftModeFree')

  return [
    {
      label: t('tournamentHub.rules.badgeAccount'),
      value: '60+ LVL · RU / EUW',
    },
    {
      label: t('tournamentHub.rules.badgeFormat'),
      value: props.hub.format === '1v1' ? '1v1 ARAM' : '5v5 Double Elim · Bo1/Bo3',
    },
    {
      label: t('tournamentHub.rules.badgeBudget'),
      value: budgetText,
    },
    {
      label: t('tournamentHub.rules.badgeTimers'),
      value: t('tournamentHub.rules.badgeTimersVal'),
    },
  ]
})
</script>

<template>
  <div :class="props.embedded ? 'rules-embedded-body' : 'sidebar-card rules-hub-card'">
    <div v-if="!props.embedded" class="rules-card-head">
      <div class="rules-title-group">
        <span class="sidebar-card-title" style="margin-bottom: 0">
          {{ t('tournamentHub.rules.cardTitle') }}
        </span>
        <span class="rules-lang-tag">{{ resolved.resolvedLang.toUpperCase() }}</span>
      </div>
      <span class="rules-chapters-count">
        {{ t('tournamentHub.rules.chaptersBadge', { count: chapters.length }) }}
      </span>
    </div>

    <p class="rules-card-desc">{{ t('tournamentHub.rules.cardDesc') }}</p>

    <div class="rules-highlights-grid">
      <div v-for="item in quickHighlights" :key="item.label" class="highlight-pill">
        <span class="highlight-label">{{ item.label }}</span>
        <strong class="highlight-val">{{ item.value }}</strong>
      </div>
    </div>

    <div v-if="chapters.length > 0" class="quick-chapters-row">
      <button
        v-for="(chap, idx) in chapters.slice(0, 4)"
        :key="chap.index"
        type="button"
        class="chapter-chip"
        @click="emit('openRules', idx)"
      >
        {{ chap.title }}
      </button>
    </div>

    <button type="button" class="open-rules-btn" @click="emit('openRules', 0)">
      <span>{{ t('tournamentHub.rules.openBtn') }}</span>
      <span aria-hidden="true">→</span>
    </button>
  </div>
</template>

<style scoped>
.rules-hub-card,
.rules-embedded-body {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 12px;
}

.rules-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.rules-title-group {
  display: flex;
  align-items: center;
  gap: 8px;
}

.rules-lang-tag {
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
}

.rules-chapters-count {
  font-size: 11px;
  font-weight: 600;
  color: var(--text-muted);
}

.rules-card-desc {
  margin: 0;
  font-size: 12.5px;
  line-height: 1.45;
  color: var(--text-muted);
}

.rules-highlights-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.highlight-pill {
  padding: 7px 10px;
  border-radius: 7px;
  background: rgba(var(--bg-deep-rgb), 0.65);
  border: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.highlight-label {
  font-size: 10px;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--text-muted);
}

.highlight-val {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.quick-chapters-row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.chapter-chip {
  padding: 4px 8px;
  border-radius: 5px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-secondary, #cfc9dc);
  font-size: 11px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.chapter-chip:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
}

.open-rules-btn {
  display: inline-flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 10px 14px;
  border-radius: 7px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.42);
  background: rgba(var(--accent-secondary-rgb), 0.12);
  color: var(--text-primary);
  font-size: 12.5px;
  font-weight: 700;
  letter-spacing: 0.03em;
  cursor: pointer;
  transition: all 0.16s ease;
}

.open-rules-btn:hover {
  background: rgba(var(--accent-secondary-rgb), 0.2);
  border-color: rgba(var(--accent-secondary-rgb), 0.65);
}
</style>
