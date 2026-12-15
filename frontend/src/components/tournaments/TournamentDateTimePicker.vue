<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const props = withDefaults(
  defineProps<{
    modelValue: string
    label: string
    defaultTime?: string
    align?: 'left' | 'right'
  }>(),
  {
    defaultTime: '18:00',
    align: 'left',
  },
)

const emit = defineEmits<{
  'update:modelValue': [value: string]
}>()

const { t, locale } = useI18n({ useScope: 'global' })

const rootRef = ref<HTMLElement | null>(null)
const triggerRef = ref<HTMLButtonElement | null>(null)
const popoverRef = ref<HTMLElement | null>(null)
const timeListRef = ref<HTMLElement | null>(null)

const isOpen = ref(false)
const popoverStyle = ref<Record<string, string>>({})
const viewMonth = ref(new Date(new Date().getFullYear(), new Date().getMonth(), 1))

const TIME_SLOTS = computed(() => {
  const slots: string[] = []
  for (let h = 0; h < 24; h++) {
    for (const m of ['00', '15', '30', '45']) {
      slots.push(`${String(h).padStart(2, '0')}:${m}`)
    }
  }
  return slots
})

function toLocalYmd(date: Date): string {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

const parsed = computed(() => {
  if (!props.modelValue) {
    return { date: '', time: props.defaultTime }
  }
  const normalized = props.modelValue.replace(' ', 'T')
  const [datePart = '', timePart = props.defaultTime] = normalized.split('T')
  return {
    date: datePart,
    time: timePart.slice(0, 5) || props.defaultTime,
  }
})

const displayValue = computed(() => {
  if (!parsed.value.date) return t('modal.dateNotSelected')
  const [y, m, d] = parsed.value.date.split('-').map(Number)
  if (!y || !m || !d) return props.modelValue
  const dt = new Date(y, m - 1, d)
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  const dateLabel = new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'short',
    weekday: 'short',
  }).format(dt)
  const formatted = `${dateLabel}, ${parsed.value.time}`
  return formatted.charAt(0).toUpperCase() + formatted.slice(1)
})

const calendarTitle = computed(() => {
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    month: 'long',
    year: 'numeric',
  }).format(viewMonth.value)
})

const weekdayHeaders = computed(() => {
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  const fmt = new Intl.DateTimeFormat(intlLocale, { weekday: 'short' })
  return Array.from({ length: 7 }, (_, i) => fmt.format(new Date(2024, 0, 1 + i)))
})

const calendarCells = computed(() => {
  const year = viewMonth.value.getFullYear()
  const month = viewMonth.value.getMonth()
  const firstDay = new Date(year, month, 1)
  const startOffset = (firstDay.getDay() + 6) % 7
  const daysInMonth = new Date(year, month + 1, 0).getDate()
  const todayYmd = toLocalYmd(new Date())

  const cells: Array<{ key: string; day: number | null; ymd: string; isToday: boolean }> = []
  for (let i = 0; i < startOffset; i++) {
    cells.push({ key: `empty-${i}`, day: null, ymd: '', isToday: false })
  }
  for (let d = 1; d <= daysInMonth; d++) {
    const ymd = toLocalYmd(new Date(year, month, d))
    cells.push({ key: ymd, day: d, ymd, isToday: ymd === todayYmd })
  }
  return cells
})

function updatePopoverPosition() {
  const trigger = triggerRef.value
  if (!trigger) return

  const rect = trigger.getBoundingClientRect()
  const viewportW = window.innerWidth
  const viewportH = window.innerHeight
  const margin = 12
  const gap = 6
  const popWidth = Math.min(340, viewportW - margin * 2)
  const estimatedHeight = popoverRef.value?.offsetHeight || 284

  let left = props.align === 'right' ? rect.right - popWidth : rect.left
  left = Math.max(margin, Math.min(left, viewportW - popWidth - margin))

  const spaceBelow = viewportH - rect.bottom - margin
  const spaceAbove = rect.top - margin
  const openUpward = spaceBelow < estimatedHeight && spaceAbove > spaceBelow

  const style: Record<string, string> = {
    position: 'fixed',
    left: `${Math.round(left)}px`,
    width: `${Math.round(popWidth)}px`,
    zIndex: '9999',
  }

  if (openUpward) {
    style.bottom = `${Math.round(viewportH - rect.top + gap)}px`
  } else {
    style.top = `${Math.round(rect.bottom + gap)}px`
  }

  popoverStyle.value = style
}

async function togglePopover() {
  isOpen.value = !isOpen.value
  if (!isOpen.value) return

  if (parsed.value.date) {
    const [y, m] = parsed.value.date.split('-').map(Number)
    if (y && m) viewMonth.value = new Date(y, m - 1, 1)
  }

  updatePopoverPosition()
  await nextTick()
  updatePopoverPosition()

  const container = timeListRef.value
  if (container) {
    const activeEl = container.querySelector('.time-option.active') as HTMLElement | null
    if (activeEl) {
      container.scrollTop = Math.max(0, activeEl.offsetTop - 72)
    }
  }
}

function selectDay(ymd: string) {
  emit('update:modelValue', `${ymd}T${parsed.value.time}`)
  void nextTick(updatePopoverPosition)
}

function selectTime(slot: string) {
  const dateYmd = parsed.value.date || toLocalYmd(new Date())
  emit('update:modelValue', `${dateYmd}T${slot}`)
  isOpen.value = false
}

function applyPreset(daysOffset: number) {
  const now = new Date()
  const target = new Date(now.getFullYear(), now.getMonth(), now.getDate() + daysOffset)
  viewMonth.value = new Date(target.getFullYear(), target.getMonth(), 1)
  emit('update:modelValue', `${toLocalYmd(target)}T${props.defaultTime}`)
  void nextTick(updatePopoverPosition)
}

function applyNextSaturday() {
  const now = new Date()
  const diff = (6 - now.getDay() + 7) % 7 || 7
  applyPreset(diff)
}

function clearValue() {
  emit('update:modelValue', '')
  isOpen.value = false
}

function shiftMonth(delta: number) {
  viewMonth.value = new Date(viewMonth.value.getFullYear(), viewMonth.value.getMonth() + delta, 1)
  void nextTick(updatePopoverPosition)
}

function handleOutsidePointerDown(event: PointerEvent) {
  if (!isOpen.value) return
  const target = event.target as Node | null
  if (!target) return
  const insideTrigger = rootRef.value?.contains(target) ?? false
  const insidePopover = popoverRef.value?.contains(target) ?? false
  if (!insideTrigger && !insidePopover) {
    isOpen.value = false
  }
}

function handleViewportChange() {
  if (isOpen.value) {
    updatePopoverPosition()
  }
}

onMounted(() => {
  document.addEventListener('pointerdown', handleOutsidePointerDown)
  window.addEventListener('resize', handleViewportChange)
  window.addEventListener('scroll', handleViewportChange, true)
})

onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', handleOutsidePointerDown)
  window.removeEventListener('resize', handleViewportChange)
  window.removeEventListener('scroll', handleViewportChange, true)
})
</script>

<template>
  <div ref="rootRef" class="dt-field">
    <span class="dt-label">{{ label }}</span>

    <button
      ref="triggerRef"
      type="button"
      class="dt-trigger"
      :class="{ open: isOpen, filled: Boolean(parsed.date) }"
      @click="togglePopover"
    >
      <span class="dt-value">{{ displayValue }}</span>
      <span class="dt-chevron">▾</span>
    </button>

    <Teleport to="body">
      <div v-if="isOpen" ref="popoverRef" class="dt-popover" :style="popoverStyle">
        <div class="pop-presets">
          <button type="button" class="preset-chip" @click="applyPreset(0)">
            {{ t('modal.dateToday') }}
          </button>
          <button type="button" class="preset-chip" @click="applyPreset(1)">
            {{ t('modal.dateTomorrow') }}
          </button>
          <button type="button" class="preset-chip gold" @click="applyNextSaturday">
            {{ t('modal.dateSaturday') }}
          </button>
          <button v-if="parsed.date" type="button" class="preset-chip danger" @click="clearValue">
            {{ t('modal.dateClear') }}
          </button>
        </div>

        <div class="pop-body">
          <div class="pop-calendar">
            <div class="cal-nav">
              <button type="button" class="cal-arrow" @click="shiftMonth(-1)">‹</button>
              <span class="cal-title">{{ calendarTitle }}</span>
              <button type="button" class="cal-arrow" @click="shiftMonth(1)">›</button>
            </div>

            <div class="cal-grid">
              <span v-for="wd in weekdayHeaders" :key="wd" class="cal-wd">{{ wd }}</span>
              <template v-for="cell in calendarCells" :key="cell.key">
                <span v-if="cell.day === null" class="cal-empty"></span>
                <button
                  v-else
                  type="button"
                  class="cal-day"
                  :class="{
                    selected: parsed.date === cell.ymd,
                    today: cell.isToday,
                  }"
                  @click="selectDay(cell.ymd)"
                >
                  {{ cell.day }}
                </button>
              </template>
            </div>
          </div>

          <div ref="timeListRef" class="pop-times">
            <button
              v-for="slot in TIME_SLOTS"
              :key="slot"
              type="button"
              class="time-option"
              :class="{ active: parsed.time === slot }"
              @click="selectTime(slot)"
            >
              {{ slot }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.dt-field {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.dt-label {
  font-size: 12px;
  color: var(--text-muted);
}

.dt-trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  width: 100%;
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 10px 12px;
  color: #6e687d;
  font-size: 13px;
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease;
}

.dt-trigger:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.dt-trigger.open {
  border-color: var(--accent-primary);
}

.dt-trigger.filled {
  color: var(--text-primary);
  font-weight: 500;
}

.dt-value {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.dt-chevron {
  color: #8b849b;
  font-size: 11px;
  flex-shrink: 0;
}

.dt-popover {
  background: var(--bg-canvas);
  border: 1px solid rgba(255, 255, 255, 0.16);
  border-radius: 10px;
  padding: 12px;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.92);
  box-sizing: border-box;
}

.pop-presets {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  padding-bottom: 10px;
  margin-bottom: 10px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.preset-chip {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--text-muted);
  font-size: 11px;
  padding: 3px 8px;
  border-radius: 4px;
  cursor: pointer;
}

.preset-chip:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.24);
}

.preset-chip.gold {
  color: var(--accent-secondary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.preset-chip.danger {
  color: #fda4af;
  border-color: rgba(var(--accent-primary-rgb), 0.35);
  margin-left: auto;
}

.pop-body {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 74px;
  gap: 10px;
}

.cal-nav {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.cal-title {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-primary);
  text-transform: capitalize;
}

.cal-arrow {
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--accent-secondary);
  width: 24px;
  height: 22px;
  border-radius: 4px;
  cursor: pointer;
}

.cal-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  gap: 3px;
  text-align: center;
}

.cal-wd {
  font-size: 9.5px;
  color: #6e687d;
  text-transform: uppercase;
  padding-bottom: 3px;
}

.cal-day {
  background: transparent;
  border: 1px solid transparent;
  color: var(--text-primary);
  font-size: 11.5px;
  padding: 4px 0;
  border-radius: 4px;
  cursor: pointer;
}

.cal-day:hover {
  background: rgba(255, 255, 255, 0.07);
}

.cal-day.today {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--accent-secondary);
}

.cal-day.selected {
  background: var(--accent-primary);
  border-color: var(--accent-primary);
  color: #fff;
  font-weight: 700;
}

.pop-times {
  max-height: 196px;
  overflow-y: auto;
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-left: 8px;
  border-left: 1px solid rgba(255, 255, 255, 0.08);
}

.time-option {
  background: transparent;
  border: 0;
  color: var(--text-muted);
  font-size: 12px;
  padding: 5px 6px;
  border-radius: 4px;
  text-align: center;
  cursor: pointer;
}

.time-option:hover {
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-primary);
}

.time-option.active {
  background: var(--accent-primary);
  color: #fff;
  font-weight: 700;
}
</style>
