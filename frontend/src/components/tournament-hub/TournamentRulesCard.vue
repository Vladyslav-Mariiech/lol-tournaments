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
const rulesLangFallbackTitle = computed(() => {
  const lang = resolved.value.resolvedLang.toUpperCase()
  return locale.value === 'en'
    ? `Rules text is available in ${lang} only`
    : `Текст регламента доступен только на ${lang}`
})

</script>

<template>
  <div :class="props.embedded ? 'rules-embedded-body' : 'sidebar-card rules-hub-card'">
    <div v-if="!props.embedded" class="rules-card-head">
      <div class="rules-title-group">
        <span class="sidebar-card-title" style="margin-bottom: 0">
          {{ t('tournamentHub.rules.cardTitle') }}
        </span>
        <span
          v-if="resolved.resolvedLang !== preferredLang"
          class="rules-lang-tag"
          :title="rulesLangFallbackTitle"
        >
          {{ resolved.resolvedLang.toUpperCase() }}
        </span>
      </div>
      <span class="rules-chapters-count">
        {{ t('tournamentHub.rules.chaptersBadge', { count: chapters.length }) }}
      </span>
    </div>

    <p class="rules-card-desc">{{ t('tournamentHub.rules.cardDesc') }}</p>

    <div v-if="chapters.length > 0" class="quick-chapters-row">
      <button
        v-for="(chap, idx) in chapters.slice(0, 4)"
        :key="chap.index"
        type="button"
        class="chapter-chip"
        :title="chap.title"
        @click="emit('openRules', idx)"
      >
        <span class="chapter-chip-text">{{ chap.title }}</span>
        <span class="chapter-chip-arrow" aria-hidden="true">→</span>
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
  gap: 12px;
}

.rules-embedded-body {
  flex: 1;
}

.rules-card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 28px;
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

.quick-chapters-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.chapter-chip {
  width: 100%;
  min-height: 50px;
  padding: 8px 10px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(var(--bg-deep-rgb), 0.65);
  color: var(--text-secondary, #cfc9dc);
  font-size: 11.5px;
  line-height: 1.3;
  text-align: left;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.chapter-chip-text {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.chapter-chip-arrow {
  flex-shrink: 0;
  color: var(--text-muted);
  transition: transform 0.15s ease, color 0.15s ease;
}

.chapter-chip:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
}

.chapter-chip:hover .chapter-chip-arrow {
  transform: translateX(2px);
  color: var(--accent-secondary);
}

.open-rules-btn {
  display: inline-flex;
  min-height: 40px;
  margin-top: auto;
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
