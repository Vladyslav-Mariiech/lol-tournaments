<script setup lang="ts">
import { ref } from 'vue'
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
const form = ref({
  name: '',
  format: '5v5',
  maxTeams: 16,
  startDate: '',
})

async function submit() {
  if (isSubmitting.value) return
  try {
    isSubmitting.value = true
    const res = await fetch('/api/tournaments', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify(form.value),
    })

    if (res.ok) {
      form.value = { name: '', format: '5v5', maxTeams: 16, startDate: '' }
      emit('created')
      emit('close')
    } else {
      const err = await res.json().catch(() => null)
      alert(err?.error || err?.detail || t('modal.serverError', { status: res.status }))
    }
  } catch (e) {
    console.error('Ошибка создания турнира:', e)
  } finally {
    isSubmitting.value = false
  }
}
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
          <label>{{ t('modal.maxTeams') }}</label>
          <input
            v-model.number="form.maxTeams"
            type="number"
            min="2"
            max="100"
            class="form-input"
          />
        </div>

        <div class="form-group">
          <label>{{ t('modal.startTime') }}</label>
          <input v-model="form.startDate" type="datetime-local" class="form-input" />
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
  max-width: 460px;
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
