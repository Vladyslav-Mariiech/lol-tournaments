<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { resolveApiError } from '@/utils/apiError'
import TournamentDateTimePicker from '@/components/tournaments/TournamentDateTimePicker.vue'
import { DEFAULT_ACE_RULES_EN, DEFAULT_ACE_RULES_RU } from '@/constants/defaultTournamentRules'

export interface AdminTournamentItem {
  id: number
  name: string
  format: string
  status: string
  maxTeams: number
  registeredTeams: number
  draftTeamsCount: number
  ratingAdjustmentDate: string | null
  draftDate: string | null
  startDate: string | null
  startDateDisplay: string | null
  draftMode: string
  teamBudget: number | null
  bannerUrl: string | null
  rules?: { ru?: string | null; en?: string | null } | null
  createdAt: string | null
}

const props = defineProps<{
  show: boolean
  tournament: AdminTournamentItem | null
}>()

const emit = defineEmits<{
  close: []
  saved: [isEdit: boolean]
  error: [message: string]
}>()

const { t, te } = useI18n({ useScope: 'global' })

const TEAM_PRESETS = [4, 8, 12, 16] as const

const isSaving = ref(false)
const isCustomCount = ref(false)
const bannerMode = ref<'file' | 'url'>('file')
const selectedFile = ref<File | null>(null)
const objectPreviewUrl = ref<string | null>(null)
const rulesEditorLang = ref<'ru' | 'en'>('ru')

const form = ref({
  name: '',
  format: '5v5',
  status: 'registration',
  maxTeams: 8,
  ratingAdjustmentDate: '',
  draftDate: '',
  startDate: '',
  draftMode: 'budget',
  teamBudget: 30,
  bannerUrl: '',
  rulesRu: '',
  rulesEn: '',
})

const isEditMode = computed(() => props.tournament !== null)

const previewUrl = computed(() => {
  if (bannerMode.value === 'file' && objectPreviewUrl.value) {
    return objectPreviewUrl.value
  }
  return form.value.bannerUrl.trim() || null
})

const teamsHint = computed(() => {
  const count = Math.max(2, Number(form.value.maxTeams) || 8)
  if (form.value.format === '1v1') {
    return t('modal.teamsHint1v1', { players: count })
  }
  return t('modal.teamsHint5v5', { teams: count, players: count * 5 })
})

function revokeObjectPreview() {
  if (objectPreviewUrl.value) {
    URL.revokeObjectURL(objectPreviewUrl.value)
    objectPreviewUrl.value = null
  }
}

watch(
  () => [props.show, props.tournament] as const,
  ([isOpen, item]) => {
    if (!isOpen) return
    revokeObjectPreview()
    selectedFile.value = null

    if (item) {
      const isPreset = TEAM_PRESETS.includes(item.maxTeams as (typeof TEAM_PRESETS)[number])
      isCustomCount.value = !isPreset
      const existingBanner = item.bannerUrl ?? ''
      bannerMode.value =
        existingBanner && !existingBanner.startsWith('/uploads/') ? 'url' : 'file'

      form.value = {
        name: item.name,
        format: item.format || '5v5',
        status: item.status || 'registration',
        maxTeams: item.maxTeams || 8,
        ratingAdjustmentDate: item.ratingAdjustmentDate ?? '',
        draftDate: item.draftDate ?? '',
        startDate: item.startDate ?? '',
        draftMode: item.draftMode || 'budget',
        teamBudget: item.teamBudget ?? 30,
        bannerUrl: existingBanner,
        rulesRu: item.rules?.ru ?? '',
        rulesEn: item.rules?.en ?? '',
      }
    } else {
      isCustomCount.value = false
      bannerMode.value = 'file'
      form.value = {
        name: '',
        format: '5v5',
        status: 'registration',
        maxTeams: 8,
        ratingAdjustmentDate: '',
        draftDate: '',
        startDate: '',
        draftMode: 'budget',
        teamBudget: 30,
        bannerUrl: '',
        rulesRu: '',
        rulesEn: '',
      }
    }
  },
  { immediate: true },
)

function selectPresetCount(count: number) {
  isCustomCount.value = false
  form.value.maxTeams = count
}

function enableCustomCount() {
  isCustomCount.value = true
}

function autoFillStagesFromStart() {
  if (!form.value.startDate) return
  const [datePart] = form.value.startDate.replace(' ', 'T').split('T')
  const [y, m, d] = (datePart || '').split('-').map(Number)
  if (!y || !m || !d) return

  const prevDay = new Date(y, m - 1, d - 1)
  const prevYmd = `${prevDay.getFullYear()}-${String(prevDay.getMonth() + 1).padStart(2, '0')}-${String(prevDay.getDate()).padStart(2, '0')}`

  form.value.ratingAdjustmentDate = `${prevYmd}T17:00`
  form.value.draftDate = `${prevYmd}T19:00`
}

function handleFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0] ?? null
  revokeObjectPreview()
  selectedFile.value = file
  if (file) {
    objectPreviewUrl.value = URL.createObjectURL(file)
  }
}

function fillAceRulesPreset() {
  const budget = form.value.teamBudget || 43
  form.value.rulesRu = DEFAULT_ACE_RULES_RU.replace('по умолчанию 43 очка', `${budget} очка(ов)`)
  form.value.rulesEn = DEFAULT_ACE_RULES_EN.replace('default 43 points', `${budget} points`)
}

function clearBanner() {
  revokeObjectPreview()
  selectedFile.value = null
  form.value.bannerUrl = ''
}

async function compressImageToWebp(file: File): Promise<Blob> {
  const bitmap = await createImageBitmap(file)
  const maxWidth = 1400
  const scale = bitmap.width > maxWidth ? maxWidth / bitmap.width : 1
  const width = Math.round(bitmap.width * scale)
  const height = Math.round(bitmap.height * scale)

  const canvas = document.createElement('canvas')
  canvas.width = width
  canvas.height = height

  const ctx = canvas.getContext('2d')
  if (!ctx) {
    bitmap.close()
    return file
  }

  ctx.drawImage(bitmap, 0, 0, width, height)
  bitmap.close()

  return await new Promise<Blob>((resolve) => {
    canvas.toBlob((blob) => resolve(blob ?? file), 'image/webp', 0.86)
  })
}

async function uploadSelectedFile(file: File): Promise<string> {
  const optimizedBlob = await compressImageToWebp(file)
  const uploadName = file.name.replace(/\.[^.]+$/, '') + '.webp'

  const body = new FormData()
  body.append('file', optimizedBlob, uploadName)

  const res = await fetch('/api/tournaments/upload-banner', {
    method: 'POST',
    headers: { Accept: 'application/json' },
    credentials: 'include',
    body,
  })

  const data = await res.json().catch(() => null)
  if (!res.ok || !data?.url) {
    throw new Error(
      resolveApiError(data, t, te, `${t('modal.bannerUploadFailed')} (HTTP ${res.status})`),
    )
  }
  return String(data.url)
}

async function saveTournament() {
  if (!form.value.name.trim()) {
    emit('error', t('adminPanel.errors.nameRequired'))
    return
  }

  if (isSaving.value) return
  isSaving.value = true

  try {
    let resolvedBannerUrl: string | null = form.value.bannerUrl.trim() || null
    if (bannerMode.value === 'file' && selectedFile.value) {
      resolvedBannerUrl = await uploadSelectedFile(selectedFile.value)
    }

    const isEdit = props.tournament !== null
    const url = isEdit
      ? `/api/admin/tournaments/${props.tournament!.id}`
      : '/api/admin/tournaments'
    const method = isEdit ? 'PATCH' : 'POST'

    const payload = {
      name: form.value.name.trim(),
      format: form.value.format,
      status: form.value.status,
      maxTeams: Math.max(2, Math.min(256, Number(form.value.maxTeams) || 8)),
      ratingAdjustmentDate: form.value.ratingAdjustmentDate || null,
      draftDate: form.value.draftDate || null,
      startDate: form.value.startDate || null,
      draftMode: form.value.draftMode,
      teamBudget:
        form.value.draftMode === 'budget' ? Math.max(1, Number(form.value.teamBudget) || 30) : null,
      bannerUrl: resolvedBannerUrl,
        rules:
          form.value.rulesRu.trim() || form.value.rulesEn.trim()
            ? {
                ru: form.value.rulesRu.trim() || null,
                en: form.value.rulesEn.trim() || null,
              }
            : null,
    }

    const res = await fetch(url, {
      method,
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify(payload),
    })

    const data = await res.json().catch(() => null)
    if (!res.ok) {
      emit('error', resolveApiError(data, t, te, t('adminPanel.errors.saveFailed')))
      return
    }

    revokeObjectPreview()
    emit('saved', isEdit)
    emit('close')
  } catch (e) {
    emit('error', e instanceof Error ? e.message : t('adminPanel.errors.networkError'))
  } finally {
    isSaving.value = false
  }
}

onBeforeUnmount(revokeObjectPreview)
</script>

<template>
  <Teleport to="body">
    <div v-if="props.show" class="modal-backdrop" @click.self="emit('close')">
      <div class="modal-box" role="dialog" aria-modal="true">
        <div class="modal-head">
          <div>
            <span class="eyebrow">{{ t('adminPanel.eyebrow') }}</span>
            <h2>
              {{
                isEditMode
                  ? t('adminPanel.tournaments.editTitle')
                  : t('adminPanel.tournaments.createTitle')
              }}
            </h2>
          </div>
          <button type="button" class="close-btn" @click="emit('close')">&times;</button>
        </div>

        <form class="modal-form" @submit.prevent="saveTournament">
          <label class="field">
            <span>{{ t('modal.tournamentName') }}</span>
            <input
              v-model="form.name"
              type="text"
              required
              :placeholder="t('modal.tournamentNamePlaceholder')"
            />
          </label>

          <div class="field-row">
            <label class="field">
              <span>{{ t('modal.format') }}</span>
              <select v-model="form.format">
                <option value="5v5">5v5</option>
                <option value="1v1">1v1</option>
              </select>
            </label>

            <label class="field">
              <span>{{ t('adminPanel.tournaments.colStatus') }}</span>
              <select v-model="form.status">
                <option value="registration">{{ t('adminPanel.statuses.registration') }}</option>
                <option value="closed">{{ t('adminPanel.statuses.closed') }}</option>
                <option value="drafting">{{ t('adminPanel.statuses.drafting') }}</option>
                <option value="completed">{{ t('adminPanel.statuses.completed') }}</option>
                <option value="cancelled">{{ t('adminPanel.statuses.cancelled') }}</option>
              </select>
            </label>
          </div>

          <div class="field">
            <span>
              {{ form.format === '1v1' ? t('modal.maxParticipants1v1') : t('modal.maxTeams') }}
            </span>
            <div class="count-row">
              <div class="count-presets">
                <button
                  v-for="count in TEAM_PRESETS"
                  :key="count"
                  type="button"
                  class="count-btn"
                  :class="{ active: !isCustomCount && form.maxTeams === count }"
                  @click="selectPresetCount(count)"
                >
                  {{ count }}
                </button>
                <button
                  type="button"
                  class="count-btn"
                  :class="{ active: isCustomCount }"
                  @click="enableCustomCount"
                >
                  {{ t('modal.customCount') }}
                </button>
              </div>

              <input
                v-if="isCustomCount"
                v-model.number="form.maxTeams"
                type="number"
                min="2"
                max="256"
                class="count-custom-input"
              />
            </div>
            <span class="field-hint">{{ teamsHint }}</span>
          </div>

          <div class="field-row">
            <label class="field">
              <span>{{ t('adminPanel.tournaments.draftMode') }}</span>
              <select v-model="form.draftMode">
                <option value="budget">Budget</option>
                <option value="free">Free</option>
              </select>
            </label>

            <label v-if="form.draftMode === 'budget'" class="field">
              <span>{{ t('adminPanel.tournaments.teamBudget') }}</span>
              <input v-model.number="form.teamBudget" type="number" min="1" max="500" />
            </label>
          </div>

          <div class="schedule-box">
            <div class="schedule-head">
              <span class="schedule-title">{{ t('modal.scheduleSection') }}</span>
              <button
                v-if="form.startDate"
                type="button"
                class="auto-stage-btn"
                @click="autoFillStagesFromStart"
              >
                {{ t('modal.autoScheduleBtn') }}
              </button>
            </div>

            <div class="field-row">
              <TournamentDateTimePicker
                v-model="form.ratingAdjustmentDate"
                :label="t('modal.ratingAdjustmentDate')"
                default-time="17:00"
                align="left"
              />

              <TournamentDateTimePicker
                v-model="form.draftDate"
                :label="t('modal.draftDate')"
                default-time="19:00"
                align="right"
              />
            </div>

            <TournamentDateTimePicker
              v-model="form.startDate"
              :label="t('modal.startTime')"
              default-time="18:00"
              align="left"
            />
          </div>

          <div class="field">
            <div class="banner-head">
              <span>{{ t('modal.bannerLabel') }}</span>
              <div class="mode-pills">
                <button
                  type="button"
                  class="mode-pill"
                  :class="{ active: bannerMode === 'file' }"
                  @click="bannerMode = 'file'"
                >
                  {{ t('modal.bannerModeFile') }}
                </button>
                <button
                  type="button"
                  class="mode-pill"
                  :class="{ active: bannerMode === 'url' }"
                  @click="bannerMode = 'url'"
                >
                  {{ t('modal.bannerModeUrl') }}
                </button>
              </div>
            </div>

            <label v-if="bannerMode === 'file'" class="file-drop">
              <input
                type="file"
                accept="image/png,image/jpeg,image/webp"
                class="hidden-file-input"
                @change="handleFileChange"
              />
              <span>{{ selectedFile ? selectedFile.name : t('modal.bannerPickFile') }}</span>
            </label>

            <input
              v-else
              v-model="form.bannerUrl"
              type="url"
              :placeholder="t('modal.bannerUrlPlaceholder')"
            />

            <div v-if="previewUrl" class="banner-preview">
              <div
                class="banner-preview-art"
                :style="{ backgroundImage: `url(${previewUrl})` }"
              ></div>
              <span class="preview-title">{{ form.name || 'Tournament Preview' }}</span>
              <button type="button" class="clear-art-btn" @click="clearBanner">
                {{ t('modal.bannerClear') }}
              </button>
            </div>
          </div>

          <div class="field">
            <div class="banner-head">
              <span>{{ t('modal.rulesSection') }}</span>
              <div class="mode-pills">
                <button
                  type="button"
                  class="mode-pill"
                  @click="fillAceRulesPreset"
                >
                  {{ t('modal.fillAcePresetBtn') }}
                </button>
                <button
                  type="button"
                  class="mode-pill"
                  :class="{ active: rulesEditorLang === 'ru' }"
                  @click="rulesEditorLang = 'ru'"
                >
                  RU
                </button>
                <button
                  type="button"
                  class="mode-pill"
                  :class="{ active: rulesEditorLang === 'en' }"
                  @click="rulesEditorLang = 'en'"
                >
                  EN
                </button>
              </div>
            </div>

            <textarea
              v-if="rulesEditorLang === 'ru'"
              v-model="form.rulesRu"
              rows="5"
              class="rules-textarea"
              :placeholder="t('modal.rulesPlaceholderRu')"
            ></textarea>
            <textarea
              v-else
              v-model="form.rulesEn"
              rows="5"
              class="rules-textarea"
              :placeholder="t('modal.rulesPlaceholderEn')"
            ></textarea>
          </div>

          <div class="modal-actions">
            <button type="button" class="btn-ghost" @click="emit('close')">
              {{ t('modal.cancel') }}
            </button>
            <button type="submit" class="btn-primary" :disabled="isSaving">
              {{ isEditMode ? t('adminPanel.actions.save') : t('modal.create') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(4, 3, 8, 0.78);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 100;
  padding: 20px;
}

.modal-box {
  width: 100%;
  max-width: 560px;
  max-height: 92vh;
  overflow-y: auto;
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 12px;
  padding: 24px 26px;
  color: var(--text-primary);
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.82);
}

.modal-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: 18px;
}

.eyebrow {
  display: block;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.2em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.modal-head h2 {
  margin: 4px 0 0;
  font-size: 22px;
  font-weight: 600;
}

.close-btn {
  background: transparent;
  border: 0;
  color: var(--text-muted);
  font-size: 26px;
  line-height: 1;
  cursor: pointer;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.field-row {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 12px;
}

.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 12px;
  color: var(--text-muted);
}

.field input,
.field select {
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  color: var(--text-primary);
  padding: 9px 12px;
  font-size: 14px;
  outline: none;
  width: 100%;
  box-sizing: border-box;
}

.field input:focus,
.field select:focus {
  border-color: var(--accent-primary);
}

.count-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.count-presets {
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 6px;
  flex: 1;
  min-width: 220px;
}

.count-btn {
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 6px;
  padding: 9px 6px;
  color: var(--text-muted);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.count-btn:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
}

.count-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.15);
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
  color: #f5e6cf;
}

.count-custom-input {
  width: 78px !important;
  text-align: center;
  padding: 8px 6px !important;
  -moz-appearance: textfield;
}

.count-custom-input::-webkit-inner-spin-button,
.count-custom-input::-webkit-outer-spin-button {
  -webkit-appearance: none;
  margin: 0;
}

.field-hint {
  font-size: 11.5px;
  color: #7d778c;
}

.schedule-box {
  background: rgba(255, 255, 255, 0.02);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 8px;
  padding: 12px 14px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.schedule-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.schedule-title {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: var(--accent-secondary);
}

.auto-stage-btn {
  background: rgba(var(--accent-secondary-rgb), 0.1);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.32);
  color: #f5e6cf;
  font-size: 11px;
  padding: 3px 9px;
  border-radius: 4px;
  cursor: pointer;
}

.banner-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.mode-pills {
  display: inline-flex;
  gap: 4px;
  background: var(--bg-deep);
  padding: 2px;
  border-radius: 5px;
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.mode-pill {
  background: transparent;
  border: 0;
  color: #8b849b;
  font-size: 11px;
  padding: 4px 9px;
  border-radius: 4px;
  cursor: pointer;
}

.mode-pill.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: #f5e6cf;
}

.file-drop {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 12px;
  background: var(--bg-deep);
  border: 1px dashed rgba(var(--accent-secondary-rgb), 0.35);
  border-radius: 6px;
  color: var(--accent-secondary);
  font-size: 12.5px;
  text-align: center;
  cursor: pointer;
}

.hidden-file-input {
  display: none;
}

.banner-preview {
  position: relative;
  overflow: hidden;
  height: 72px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.03);
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 14px;
  margin-top: 4px;
}

.banner-preview-art {
  position: absolute;
  inset: 0 0 0 32%;
  background-size: cover;
  background-position: right 22%;
  opacity: 0.32;
  filter: saturate(0.75);
  -webkit-mask-image: linear-gradient(90deg, transparent 18%, #000 65%);
  mask-image: linear-gradient(90deg, transparent 18%, #000 65%);
  pointer-events: none;
}

.preview-title {
  position: relative;
  z-index: 1;
  font-family: 'Manrope', sans-serif;
  font-size: 16px;
  font-weight: 500;
  letter-spacing: -0.02em;
  color: var(--text-primary);
}

.clear-art-btn {
  position: relative;
  z-index: 1;
  background: rgba(var(--bg-deep-rgb), 0.75);
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: #fda4af;
  font-size: 11px;
  padding: 4px 9px;
  border-radius: 4px;
  cursor: pointer;
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 6px;
}

.btn-ghost {
  background: rgba(255, 255, 255, 0.05);
  color: #e5e7eb;
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 6px;
  padding: 9px 15px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.btn-primary {
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #ffffff;
  border: none;
  border-radius: 6px;
  padding: 9px 18px;
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  cursor: pointer;
}

.btn-primary:disabled {
  opacity: 0.6;
  cursor: not-allowed;
}

@media (max-width: 600px) {
  .field-row {
    grid-template-columns: 1fr;
  }

  .count-presets {
    grid-template-columns: repeat(3, 1fr);
  }

  .count-custom-input {
    width: 100% !important;
  }
}

.rules-textarea {
  width: 100%;
  resize: vertical;
  min-height: 110px;
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 10px 12px;
  color: var(--text-primary);
  font-size: 12.5px;
  line-height: 1.5;
  font-family: inherit;
  outline: none;
}

.rules-textarea:focus {
  border-color: var(--accent-primary);
}

/* mobile-responsive: tournament modal GPU perf */
@media (max-width: 860px) {
  .modal-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(5, 4, 10, 0.92);
  }

  .modal-box {
    max-height: calc(100vh - 24px);
    max-height: calc(100dvh - 24px);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.65);
  }
}

@media (max-width: 600px) {
  .modal-backdrop {
    padding: 12px;
  }

  .modal-box {
    padding: 16px;
  }
}
</style>
