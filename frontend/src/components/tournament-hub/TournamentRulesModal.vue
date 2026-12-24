<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  parseRulesIntoChapters,
  resolveTournamentRules,
  type TournamentRulesMap,
} from '@/constants/defaultTournamentRules'

const props = defineProps<{
  show: boolean
  tournamentName: string
  rules?: TournamentRulesMap | null
  teamBudget?: number | null
  draftMode?: 'budget' | 'free'
  initialChapter?: number
}>()

const emit = defineEmits<{
  close: []
}>()

const { locale, t } = useI18n({ useScope: 'global' })

const activeLang = ref<'ru' | 'en'>(locale.value === 'en' ? 'en' : 'ru')
const activeChapterIdx = ref(0)
const tocNavRef = ref<HTMLElement | null>(null)

async function scrollActiveChapterIntoView(smooth = true) {
  await nextTick()
  const nav = tocNavRef.value
  if (!nav || nav.scrollWidth <= nav.clientWidth) return
  const activeBtn = nav.querySelector<HTMLElement>('.toc-item.active')
  if (!activeBtn) return
  const navRect = nav.getBoundingClientRect()
  const btnRect = activeBtn.getBoundingClientRect()
  const targetLeft =
    nav.scrollLeft + (btnRect.left - navRect.left) - (navRect.width - btnRect.width) / 2
  nav.scrollTo({
    left: Math.max(0, targetLeft),
    behavior: smooth ? 'smooth' : 'auto',
  })
}

watch(
  () => [props.show, activeChapterIdx.value, activeLang.value] as const,
  ([isOpen], prev) => {
    if (!isOpen) return
    const justOpened = !prev?.[0]
    void scrollActiveChapterIntoView(!justOpened)
  },
  { immediate: true },
)

watch(
  () => [props.show, props.initialChapter, locale.value] as const,
  ([isOpen, startChapter, appLocale]) => {
    if (!isOpen) return
    activeLang.value = appLocale === 'en' ? 'en' : 'ru'
    activeChapterIdx.value = typeof startChapter === 'number' && startChapter >= 0 ? startChapter : 0
  },
  { immediate: true },
)

const resolved = computed(() => resolveTournamentRules(props.rules, activeLang.value))

const chapters = computed(() => {
  const list = parseRulesIntoChapters(resolved.value.text)
  if (activeChapterIdx.value >= list.length) {
    activeChapterIdx.value = 0
  }
  return list
})

const currentChapter = computed(() => chapters.value[activeChapterIdx.value] ?? null)

type ContentBlock =
  | { type: 'subheading'; text: string }
  | { type: 'paragraph'; text: string }
  | { type: 'bullets'; items: string[] }
  | { type: 'numbered'; items: string[] }
  | { type: 'table'; headers: string[]; rows: string[][] }

const parsedBlocks = computed<ContentBlock[]>(() => {
  const raw = currentChapter.value?.body || ''
  if (!raw) return []

  const lines = raw.split('\n')
  const blocks: ContentBlock[] = []
  let i = 0

  while (i < lines.length) {
    const line = (lines[i] ?? '').trim()
    if (!line) {
      i++
      continue
    }

    if (line.startsWith('### ')) {
      blocks.push({ type: 'subheading', text: line.slice(4).trim() })
      i++
      continue
    }

    if (line.startsWith('|') && line.endsWith('|')) {
      const tableLines: string[] = []
      while (i < lines.length) {
        const cur = (lines[i] ?? '').trim()
        if (!cur.startsWith('|') || !cur.endsWith('|')) break
        tableLines.push(cur)
        i++
      }
      const parsedRows = tableLines
        .filter((row) => !/^\|[\s:-]+\|$/.test(row))
        .map((row) =>
          row
            .slice(1, -1)
            .split('|')
            .map((cell) => cell.trim()),
        )
      const headerRow = parsedRows[0]
      if (headerRow) {
        blocks.push({
          type: 'table',
          headers: headerRow,
          rows: parsedRows.slice(1),
        })
      }
      continue
    }

    if (line.startsWith('- ')) {
      const items: string[] = []
      while (i < lines.length) {
        const cur = (lines[i] ?? '').trim()
        if (!cur.startsWith('- ')) break
        items.push(cur.slice(2).trim())
        i++
      }
      blocks.push({ type: 'bullets', items })
      continue
    }

    if (/^\d+\.\s+/.test(line)) {
      const items: string[] = []
      while (i < lines.length) {
        const cur = (lines[i] ?? '').trim()
        if (!/^\d+\.\s+/.test(cur)) break
        items.push(cur.replace(/^\d+\.\s+/, '').trim())
        i++
      }
      blocks.push({ type: 'numbered', items })
      continue
    }

    blocks.push({ type: 'paragraph', text: line })
    i++
  }

  return blocks
})

function prevChapter() {
  if (activeChapterIdx.value > 0) {
    activeChapterIdx.value--
  }
}

function nextChapter() {
  if (activeChapterIdx.value < chapters.value.length - 1) {
    activeChapterIdx.value++
  }
}

function handleKeydown(event: KeyboardEvent) {
  if (!props.show) return
  if (event.key === 'Escape') {
    emit('close')
  } else if (event.key === 'ArrowRight') {
    nextChapter()
  } else if (event.key === 'ArrowLeft') {
    prevChapter()
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
})

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown)
})
</script>

<template>
  <Teleport to="body">
    <div v-if="props.show" class="rules-backdrop" @click.self="emit('close')">
      <div class="rules-modal" role="dialog" aria-modal="true">
        <!-- Верхняя панель -->
        <header class="rules-header">
          <div class="rules-title-block">
            <div class="rules-eyebrow-row">
              <span class="rules-eyebrow">{{ t('tournamentHub.rules.modalEyebrow') }}</span>
              <span v-if="resolved.isFallbackLang" class="rules-fallback-pill">
                {{ resolved.resolvedLang.toUpperCase() }}
              </span>
              <span
                v-if="props.draftMode === 'budget' && props.teamBudget"
                class="rules-budget-pill"
              >
                Salary Cap · {{ props.teamBudget }} pts
              </span>
            </div>
            <h2 class="rules-tournament-title">{{ props.tournamentName }}</h2>
          </div>

          <div class="rules-header-controls">
            <div class="rules-lang-switch" role="group" aria-label="Rulebook language">
              <button
                type="button"
                class="lang-pill"
                :class="{ active: activeLang === 'ru' }"
                @click="activeLang = 'ru'"
              >
                RU
              </button>
              <button
                type="button"
                class="lang-pill"
                :class="{ active: activeLang === 'en' }"
                @click="activeLang = 'en'"
              >
                EN
              </button>
            </div>

            <button
              type="button"
              class="rules-close-btn"
              :aria-label="t('modal.cancel')"
              @click="emit('close')"
            >
              &times;
            </button>
          </div>
        </header>

        <!-- Основная рабочая зона: оглавление слева + страница главы справа -->
        <div class="rules-body-grid">
          <nav ref="tocNavRef" class="rules-toc" aria-label="Rulebook chapters">
            <button
              v-for="(chap, idx) in chapters"
              :key="chap.index"
              type="button"
              class="toc-item"
              :class="{ active: activeChapterIdx === idx }"
              @click="activeChapterIdx = idx"
            >
              <span class="toc-num">{{ String(idx + 1).padStart(2, '0') }}</span>
              <span class="toc-label">{{ chap.title }}</span>
            </button>
          </nav>

          <article v-if="currentChapter" :key="`${activeLang}-${activeChapterIdx}`" class="rules-page-pane">
            <div class="page-head">
              <span class="page-step">
                {{ t('tournamentHub.rules.chapterCounter', { current: activeChapterIdx + 1, total: chapters.length }) }}
              </span>
              <h3 class="page-title">{{ currentChapter.title }}</h3>
            </div>

            <div class="page-content">
              <template v-for="(block, bIdx) in parsedBlocks" :key="bIdx">
                <h4 v-if="block.type === 'subheading'" class="rule-subheading">
                  {{ block.text }}
                </h4>

                <p v-else-if="block.type === 'paragraph'" class="rule-paragraph">
                  {{ block.text }}
                </p>

                <ul v-else-if="block.type === 'bullets'" class="rule-list">
                  <li v-for="(item, itemIdx) in block.items" :key="itemIdx">
                    {{ item }}
                  </li>
                </ul>

                <ol v-else-if="block.type === 'numbered'" class="rule-numbered-list">
                  <li v-for="(item, itemIdx) in block.items" :key="itemIdx">
                    {{ item }}
                  </li>
                </ol>

                <div v-else-if="block.type === 'table'" class="rule-table-wrap">
                  <table class="rule-table">
                    <thead>
                      <tr>
                        <th v-for="(h, hIdx) in block.headers" :key="hIdx">{{ h }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(row, rIdx) in block.rows" :key="rIdx">
                        <td v-for="(cell, cIdx) in row" :key="cIdx" :class="{ 'pts-cell': cIdx === 1 }">
                          {{ cell }}
                        </td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </template>
            </div>
          </article>
        </div>

        <!-- Подвал с постраничной навигацией -->
        <footer class="rules-footer">
          <span class="rules-hint">{{ t('tournamentHub.rules.escHint') }}</span>

          <div class="rules-pager">
            <button
              type="button"
              class="pager-btn"
              :disabled="activeChapterIdx === 0"
              @click="prevChapter"
            >
              ← {{ t('tournamentHub.rules.prevChapter') }}
            </button>

            <span class="pager-status">
              {{ activeChapterIdx + 1 }} / {{ chapters.length }}
            </span>

            <button
              type="button"
              class="pager-btn primary"
              :disabled="activeChapterIdx >= chapters.length - 1"
              @click="nextChapter"
            >
              {{ t('tournamentHub.rules.nextChapter') }} →
            </button>
          </div>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.rules-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(4, 3, 9, 0.82);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 120;
}

.rules-modal {
  width: 100%;
  max-width: 920px;
  height: min(84vh, 720px);
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 14px;
  box-shadow: 0 28px 70px rgba(0, 0, 0, 0.82);
  display: flex;
  flex-direction: column;
  overflow: hidden;
}

.rules-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 16px;
  padding: 18px 24px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(var(--bg-deep-rgb), 0.55);
}

.rules-eyebrow-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.rules-eyebrow {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.2em;
  color: var(--accent-secondary);
}

.rules-fallback-pill,
.rules-budget-pill {
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.3);
}

.rules-tournament-title {
  margin: 4px 0 0;
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 26px;
  font-weight: 700;
  color: var(--text-primary);
}

.rules-header-controls {
  display: flex;
  align-items: center;
  gap: 12px;
}

.rules-lang-switch {
  display: inline-flex;
  padding: 2px;
  border-radius: 7px;
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.lang-pill {
  padding: 4px 9px;
  border: 0;
  border-radius: 5px;
  background: transparent;
  color: var(--text-muted);
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
  transition: all 0.15s ease;
}

.lang-pill.active {
  background: rgba(var(--accent-primary-rgb), 0.22);
  color: var(--text-primary);
}

.rules-close-btn {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: transparent;
  color: var(--text-muted);
  font-size: 22px;
  line-height: 1;
  cursor: pointer;
  transition: all 0.15s ease;
}

.rules-close-btn:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.24);
}

.rules-body-grid {
  flex: 1;
  min-height: 0;
  display: grid;
  grid-template-columns: 245px 1fr;
}

.rules-toc {
  border-right: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(var(--bg-deep-rgb), 0.35);
  padding: 14px 10px;
  display: flex;
  flex-direction: column;
  gap: 5px;
  overflow-y: auto;
}

.toc-item {
  display: flex;
  align-items: flex-start;
  gap: 9px;
  width: 100%;
  text-align: left;
  padding: 9px 10px;
  border-radius: 8px;
  border: 1px solid transparent;
  background: transparent;
  color: var(--text-muted);
  font-size: 12.5px;
  line-height: 1.35;
  cursor: pointer;
  transition: all 0.15s ease;
}

.toc-item:hover {
  background: rgba(255, 255, 255, 0.04);
  color: var(--text-primary);
}

.toc-item.active {
  background: rgba(var(--accent-primary-rgb), 0.14);
  border-color: rgba(var(--accent-primary-rgb), 0.42);
  color: var(--text-primary);
  font-weight: 600;
}

.toc-num {
  font-size: 10.5px;
  font-weight: 700;
  color: var(--accent-secondary);
  padding-top: 1px;
  flex-shrink: 0;
}

.rules-page-pane {
  padding: 20px 26px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.page-head {
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  padding-bottom: 10px;
}

.page-step {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.page-title {
  margin: 4px 0 0;
  font-size: 19px;
  font-weight: 700;
  color: var(--text-primary);
}

.page-content {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.rule-subheading {
  margin: 8px 0 0;
  font-size: 14px;
  font-weight: 700;
  color: var(--accent-secondary);
}

.rule-paragraph {
  margin: 0;
  font-size: 13.5px;
  line-height: 1.6;
  color: var(--text-secondary, #d4cfdf);
}

.rule-list,
.rule-numbered-list {
  margin: 0;
  padding-left: 20px;
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 13px;
  line-height: 1.55;
  color: var(--text-secondary, #d4cfdf);
}

.rule-table-wrap {
  margin: 4px 0;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  overflow: hidden;
  max-width: 380px;
}

.rule-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12.5px;
}

.rule-table th {
  text-align: left;
  padding: 8px 12px;
  background: rgba(var(--bg-deep-rgb), 0.75);
  color: var(--text-muted);
  font-weight: 700;
  font-size: 11px;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.rule-table td {
  padding: 7px 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.07);
  color: var(--text-primary);
}

.rule-table td.pts-cell {
  font-weight: 700;
  color: var(--accent-secondary);
}

.rules-footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 12px 24px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(var(--bg-deep-rgb), 0.55);
}

.rules-hint {
  font-size: 11.5px;
  color: var(--text-muted);
}

.rules-pager {
  display: flex;
  align-items: center;
  gap: 10px;
}

.pager-status {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-muted);
  min-width: 44px;
  text-align: center;
}

.pager-btn {
  padding: 7px 14px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: var(--bg-surface-2, rgba(255, 255, 255, 0.04));
  color: var(--text-primary);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.pager-btn:hover:not(:disabled) {
  border-color: rgba(255, 255, 255, 0.28);
}

.pager-btn.primary:not(:disabled) {
  background: rgba(var(--accent-primary-rgb), 0.2);
  border-color: rgba(var(--accent-primary-rgb), 0.5);
}

.pager-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

@media (max-width: 760px) {
  .rules-modal {
    height: 90vh;
  }

  .rules-body-grid {
    grid-template-columns: 1fr;
    grid-template-rows: auto 1fr;
  }

  .rules-toc {
    flex-direction: row;
    overflow-x: auto;
    border-right: 0;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    padding: 8px 12px;
  }

  .toc-item {
    width: auto;
    white-space: nowrap;
  }

  .rules-hint {
    display: none;
  }
}

/* mobile-responsive: rules modal table & toc */
@media (max-width: 680px) {
  .rules-toc {
    scroll-padding-inline: 14px;
  }

  .rule-table-wrap {
    max-width: 100%;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
  }

  .rule-table {
    width: 100%;
    min-width: 320px;
  }

  .rule-table th,
  .rule-table td {
    padding: 7px 10px;
    font-size: 12px;
  }
}

/* mobile-responsive: rules modal header */
@media (max-width: 680px) {
  .rules-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    grid-template-areas:
      'eyebrow controls'
      'title title';
    align-items: start;
    gap: 8px 10px;
    padding: 14px 16px 12px;
  }

  .rules-header > div:first-of-type {
    display: contents;
  }

  .rules-eyebrow-row {
    grid-area: eyebrow;
    min-width: 0;
    gap: 6px 8px;
  }

  .rules-eyebrow {
    font-size: 9.5px;
    letter-spacing: 0.12em;
    line-height: 1.3;
  }

  .rules-budget-pill {
    white-space: nowrap;
  }

  .rules-header-controls {
    grid-area: controls;
    gap: 8px;
    flex-shrink: 0;
  }

  .rules-tournament-title {
    grid-area: title;
    margin: 0;
    font-size: 22px;
    line-height: 1.15;
    overflow-wrap: anywhere;
  }
}
</style>
