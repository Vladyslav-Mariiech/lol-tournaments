<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const props = defineProps<{
  show: boolean
}>()

const emit = defineEmits<{
  close: []
  created: []
}>()

const { t } = useI18n({ useScope: 'global' })

const isSubmitting = ref(false)
const bannerMode = ref<'file' | 'url'>('file')
const selectedFile = ref<File | null>(null)
const objectPreviewUrl = ref<string | null>(null)

const form = ref({
  name: '',
  format: '5v5',
  maxTeams: 16,
  startDate: '',
  bannerUrl: '',
})

const previewUrl = computed(() => {
  if (bannerMode.value === 'file') return objectPreviewUrl.value
  return form.value.bannerUrl.trim() || null
})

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
  bannerMode.value = 'file'
  form.value = { name: '', format: '5v5', maxTeams: 16, startDate: '', bannerUrl: '' }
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
      data?.error || data?.detail || `${t('modal.bannerUploadFailed')} (HTTP ${res.status})`,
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
        maxTeams: form.value.maxTeams,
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
      alert(err?.error || err?.detail || t('modal.serverError', { status: res.status }))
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

        <div class="form-row">
          <div class="form-group">
            <label>{{ t('modal.format') }}</label>
            <select v-model="form.format" class="form-select">
              <option value="5v5">{{ t('modal.format5v5') }}</option>
              <option value="1v1">{{ t('modal.format1v1') }}</option>
            </select>
          </div>

          <div class="form-group">
            <label>{{ t('modal.maxTeams') }}</label>
            <input
              v-model.number="form.maxTeams"
              type="number"
              min="2"
              max="100"
              class="form-input"
            />
          </div>
        </div>

        <div class="form-group">
          <label>{{ t('modal.startTime') }}</label>
          <input v-model="form.startDate" type="datetime-local" class="form-input" />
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
  background: #0e0c16;
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: 12px;
  width: 100%;
  max-width: 500px;
  padding: 28px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.8);
}

.modal-header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 22px;
}

.eyebrow {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.22em;
  color: #d8c3a5;
}

.modal-header h3 {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 28px;
  margin: 4px 0 0;
  color: #f4f1f8;
}

.close-btn {
  background: transparent;
  border: 0;
  color: #9892a6;
  font-size: 26px;
  line-height: 1;
  cursor: pointer;
}

.modal-form {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.form-row {
  display: grid;
  grid-template-columns: 1.4fr 1fr;
  gap: 12px;
}

.form-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.form-group label {
  font-size: 12px;
  color: #9892a6;
}

.form-input,
.form-select {
  background: #07060b;
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 11px 12px;
  color: #f4f1f8;
  font-size: 14px;
  outline: none;
}

.form-input:focus,
.form-select:focus {
  border-color: #e11d48;
}

.banner-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.mode-pills {
  display: inline-flex;
  gap: 4px;
  background: #07060b;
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
  background: rgba(216, 195, 165, 0.16);
  color: #f5e6cf;
}

.file-drop {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 14px 12px;
  background: #07060b;
  border: 1px dashed rgba(216, 195, 165, 0.35);
  border-radius: 6px;
  color: #d8c3a5;
  font-size: 12.5px;
  cursor: pointer;
  transition: border-color 0.15s ease;
}

.file-drop:hover {
  border-color: #d8c3a5;
}

.hidden-file-input {
  display: none;
}

.banner-preview {
  position: relative;
  overflow: hidden;
  height: 76px;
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
  -webkit-mask-image: linear-gradient(90deg, transparent 0%, #000 65%);
  mask-image: linear-gradient(90deg, transparent 0%, #000 65%);
  pointer-events: none;
}

.preview-title {
  position: relative;
  z-index: 1;
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 20px;
  color: #f4f1f8;
}

.clear-art-btn {
  position: relative;
  z-index: 1;
  background: rgba(7, 6, 11, 0.75);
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
  margin-top: 8px;
}

.ghost-btn {
  background: transparent;
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: #9892a6;
  padding: 11px 18px;
  border-radius: 4px;
  font-size: 12px;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  cursor: pointer;
}

.crimson-btn {
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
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
</style>
