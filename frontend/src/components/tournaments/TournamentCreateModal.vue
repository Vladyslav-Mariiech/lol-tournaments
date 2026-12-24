<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { resolveApiError } from '@/utils/apiError'
import TournamentDateTimePicker from './TournamentDateTimePicker.vue'

const props = defineProps<{
  show: boolean
}>()

const emit = defineEmits<{
  close: []
  created: []
}>()

const { t, te } = useI18n({ useScope: 'global' })

const TEAM_PRESETS = [4, 8, 12, 16] as const

const isSubmitting = ref(false)
const isCustomCount = ref(false)
const bannerMode = ref<'file' | 'url'>('file')
const selectedFile = ref<File | null>(null)
const objectPreviewUrl = ref<string | null>(null)

const form = ref({
  name: '',
  format: '5v5',
  maxTeams: 8,
  ratingAdjustmentDate: '',
  draftDate: '',
  startDate: '',
  bannerUrl: '',
})

const previewUrl = computed(() => {
  if (bannerMode.value === 'file') return objectPreviewUrl.value
  return form.value.bannerUrl.trim() || null
})

const teamsHint = computed(() => {
  const count = Math.max(2, Number(form.value.maxTeams) || 8)
  if (form.value.format === '1v1') {
    return t('modal.teamsHint1v1', { players: count })
  }
  return t('modal.teamsHint5v5', { teams: count, players: count * 5 })
})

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

function revokeObjectPreview() {
  if (objectPreviewUrl.value) {
    URL.revokeObjectURL(objectPreviewUrl.value)
    objectPreviewUrl.value = null
  }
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

function clearBanner() {
  revokeObjectPreview()
  selectedFile.value = null
  form.value.bannerUrl = ''
}

function resetState() {
  clearBanner()
  isCustomCount.value = false
  bannerMode.value = 'file'
  form.value = {
    name: '',
    format: '5v5',
    maxTeams: 8,
    ratingAdjustmentDate: '',
    draftDate: '',
    startDate: '',
    bannerUrl: '',
  }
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
    headers: {
      Accept: 'application/json',
    },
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

async function submit() {
  if (isSubmitting.value) return
  try {
    isSubmitting.value = true
    let resolvedBannerUrl: string | null = null

    if (bannerMode.value === 'file' && selectedFile.value) {
      resolvedBannerUrl = await uploadSelectedFile(selectedFile.value)
    } else if (bannerMode.value === 'url' && form.value.bannerUrl.trim()) {
      resolvedBannerUrl = form.value.bannerUrl.trim()
    }

    const res = await fetch('/api/tournaments', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify({
        name: form.value.name,
        format: form.value.format,
        maxTeams: Math.max(2, Math.min(100, Number(form.value.maxTeams) || 8)),
        ratingAdjustmentDate: form.value.ratingAdjustmentDate,
        draftDate: form.value.draftDate,
        startDate: form.value.startDate,
        bannerUrl: resolvedBannerUrl,
      }),
    })

    if (res.ok) {
      resetState()
      emit('created')
      emit('close')
    } else {
      const err = await res.json().catch(() => null)
      alert(resolveApiError(err, t, te, t('modal.serverError', { status: res.status })))
    }
  } catch (e) {
    alert(e instanceof Error ? e.message : t('modal.networkError'))
  } finally {
    isSubmitting.value = false
  }
}

onBeforeUnmount(revokeObjectPreview)
</script>

<template>
  <div v-if="props.show" class="modal-backdrop" @click.self="emit('close')">
    <div class="glass-modal">
      <div class="modal-header">
        <div>
          <span class="eyebrow">{{ t('modal.organizerEyebrow') }}</span>
          <h3>{{ t('modal.newTournament') }}</h3>
        </div>
        <button type="button" class="close-btn" @click="emit('close')">&times;</button>
      </div>

      <form class="modal-form" @submit.prevent="submit">
        <div class="form-group">
          <label>{{ t('modal.tournamentName') }}</label>
          <input
            v-model="form.name"
            type="text"
            required
            :placeholder="t('modal.tournamentNamePlaceholder')"
            class="form-input"
          />
        </div>

        <div class="form-group">
          <label>{{ t('modal.format') }}</label>
          <select v-model="form.format" class="form-select">
            <option value="5v5">{{ t('modal.format5v5') }}</option>
            <option value="1v1">{{ t('modal.format1v1') }}</option>
          </select>
        </div>

        <div class="form-group">
          <label>
            {{ form.format === '1v1' ? t('modal.maxParticipants1v1') : t('modal.maxTeams') }}
          </label>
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
              max="100"
              class="form-input count-custom-input"
            />
          </div>
          <span class="field-hint">{{ teamsHint }}</span>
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

          <div class="schedule-grid">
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

        <div class="form-group">
          <div class="banner-head">
            <label>{{ t('modal.bannerLabel') }}</label>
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
            class="form-input"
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

        <div class="modal-actions">
          <button type="button" class="ghost-btn" @click="emit('close')">
            {{ t('modal.cancel') }}
          </button>
          <button type="submit" class="crimson-btn" :disabled="isSubmitting">
            {{ t('modal.create') }}
          </button>
        </div>
      </form>
    </div>
  </div>
</template>

<style scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(4, 3, 8, 0.82);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  z-index: 100;
}

.glass-modal {
  background: var(--bg-surface);
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 12px;
  width: 100%;
  max-width: 550px;
  max-height: 92vh;
  overflow-y: auto;
  padding: 26px 28px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8);
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 18px;
}

.eyebrow {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.22em;
  color: var(--accent-secondary);
}

.modal-header h3 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 28px;
  margin: 4px 0 0;
  color: var(--text-primary);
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
  gap: 15px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-group label {
  font-size: 12px;
  color: var(--text-muted);
}

.form-input,
.form-select {
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 10px 12px;
  color: var(--text-primary);
  font-size: 14px;
  outline: none;
  width: 100%;
  box-sizing: border-box;
}

.form-input:focus,
.form-select:focus {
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
  width: 78px;
  text-align: center;
  padding: 8px 6px;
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

.schedule-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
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
  font-size: 17px;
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
  gap: 12px;
  margin-top: 4px;
}

.ghost-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--text-muted);
  padding: 11px 18px;
  border-radius: 4px;
  font-size: 12px;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  cursor: pointer;
}

.crimson-btn {
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #fff;
  border: 1px solid rgba(255, 255, 255, 0.18);
  padding: 11px 22px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  cursor: pointer;
}

@media (max-width: 540px) {
  .modal-backdrop {
    padding: 12px;
  }

  .glass-modal {
    padding: 20px 16px;
    max-height: 94vh;
  }

  .schedule-grid {
    grid-template-columns: 1fr;
  }

  .count-presets {
    grid-template-columns: repeat(3, 1fr);
  }

  .count-custom-input {
    width: 100%;
  }
}
</style>
