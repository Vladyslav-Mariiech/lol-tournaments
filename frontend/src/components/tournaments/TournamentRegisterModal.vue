<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LolAccount, RegistrationEntry, Tournament } from '@/types/tournament'
import { resolveApiError } from '@/utils/apiError'
import { useNotificationsStore } from '@/stores/notifications'

const props = defineProps<{
  tournament: Tournament | null
  userAccounts: LolAccount[]
}>()

const emit = defineEmits<{
  close: []
  registered: []
}>()

const { t, te } = useI18n({ useScope: 'global' })
const notifications = useNotificationsStore()

const entries = ref<RegistrationEntry[]>([])
const errorMsg = ref<string | null>(null)
const isSubmitting = ref(false)

watch(
  () => props.tournament,
  (nextTournament) => {
    if (!nextTournament) return
    errorMsg.value = null
    const primary = props.userAccounts.find((a) => a.isPrimary)
    const first = props.userAccounts[0]
    const defaultAccountId: number | 'new' = primary ? primary.id : first ? first.id : 'new'
    entries.value = [
      {
        selectedAccountId: defaultAccountId,
        riotId: '',
        region: 'euw1',
        isCaptainWilling: false,
      },
    ]
  },
  { immediate: true },
)

function addEntry() {
  entries.value.push({
    selectedAccountId: 'new',
    riotId: '',
    region: 'euw1',
    isCaptainWilling: false,
  })
}

function getProfileIconUrl(iconId?: number | null): string {
  const id = iconId && iconId > 0 ? iconId : 29
  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/profile-icons/${id}.jpg`
}

function splitRiotId(riotId?: string): { gameName: string; tagLine: string | null } {
  const raw = (riotId || '').trim()
  const hashIdx = raw.indexOf('#')
  if (hashIdx === -1) return { gameName: raw, tagLine: null }
  return {
    gameName: raw.slice(0, hashIdx),
    tagLine: raw.slice(hashIdx),
  }
}

function formatRegionTag(region?: string): string {
  return (region || '').trim().toUpperCase().replace(/[0-9]+$/, '')
}

function removeEntry(index: number) {
  if (entries.value.length > 1) {
    entries.value.splice(index, 1)
  }
}

async function submit() {
  if (!props.tournament || isSubmitting.value) return
  errorMsg.value = null

  const payloadAccounts = entries.value.map((entry) => {
    if (entry.selectedAccountId !== 'new') {
      return {
        accountId: entry.selectedAccountId,
        isCaptainWilling: entry.isCaptainWilling,
      }
    }
    return {
      riotId: entry.riotId,
      region: entry.region,
      isCaptainWilling: entry.isCaptainWilling,
    }
  })

  try {
    isSubmitting.value = true
    const res = await fetch(`/api/tournaments/${props.tournament.id}/register`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'include',
      body: JSON.stringify({ accounts: payloadAccounts }),
    })

    const data = await res.json().catch(() => null)

    if (res.ok) {
      emit('registered')
      emit('close')
      notifications.success(t('modal.successFallback'))
    } else {
      errorMsg.value = resolveApiError(
        data,
        t,
        te,
        t('modal.serverError', { status: res.status }),
      )
    }
  } catch (e) {
    console.error('Tournament registration failed:', e)
    errorMsg.value = t('modal.networkError')
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div v-if="props.tournament" class="modal-backdrop" @click.self="emit('close')">
    <div class="glass-modal modal-large">
      <div class="modal-header">
        <div>
          <span class="eyebrow">{{ t('modal.applyEyebrow') }}</span>
          <h3>{{ props.tournament.name }}</h3>
        </div>
        <button type="button" class="close-btn" @click="emit('close')">&times;</button>
      </div>

      <form class="modal-form" @submit.prevent="submit">
        <div v-for="(entry, index) in entries" :key="index" class="account-entry-card">
          <div class="entry-header">
            <span>{{ t('modal.accountNumber', { num: index + 1 }) }}</span>
            <button
              v-if="entries.length > 1"
              type="button"
              class="remove-entry-btn"
              @click="removeEntry(index)"
            >
              {{ t('modal.remove') }}
            </button>
          </div>

          <div v-if="props.userAccounts.length > 0" class="form-group">
            <label>{{ t('modal.selectAccount') }}</label>
            <div class="account-picker-grid">
              <button
                v-for="acc in props.userAccounts"
                :key="acc.id"
                type="button"
                class="acc-picker-card"
                :class="{ selected: entry.selectedAccountId === acc.id }"
                @click="entry.selectedAccountId = acc.id"
              >
                <div class="acc-picker-avatar-wrap">
                  <img
                    :src="getProfileIconUrl(acc.profileIconId)"
                    :alt="acc.riotId"
                    class="acc-picker-avatar"
                  />
                  <span v-if="acc.summonerLevel" class="acc-picker-lvl">
                    {{ acc.summonerLevel }}
                  </span>
                </div>

                <div class="acc-picker-meta">
                  <div class="acc-picker-top">
                    <strong class="acc-picker-name">
                      {{ splitRiotId(acc.riotId).gameName }}<span v-if="splitRiotId(acc.riotId).tagLine" class="acc-picker-tag">{{ splitRiotId(acc.riotId).tagLine }}</span>
                    </strong>
                    <span class="acc-picker-region">{{ formatRegionTag(acc.region) }}</span>
                    <span v-if="acc.isPrimary" class="acc-picker-primary">{{ t('modal.primaryTag') }}</span>
                  </div>
                  <span class="acc-picker-rank">{{ acc.lolRank || 'Unranked' }}</span>
                </div>
              </button>

              <button
                type="button"
                class="acc-picker-card new-acc"
                :class="{ selected: entry.selectedAccountId === 'new' }"
                @click="entry.selectedAccountId = 'new'"
              >
                <span class="new-acc-plus">+</span>
                <span>{{ t('modal.linkNewAccount') }}</span>
              </button>
            </div>
          </div>

          <template v-if="entry.selectedAccountId === 'new'">
            <div class="form-group">
              <label>{{ t('modal.riotIdLabel') }}</label>
              <input
                v-model="entry.riotId"
                type="text"
                required
                placeholder="Rayden#RU1"
                class="form-input"
              />
            </div>

            <div class="form-group">
              <label>{{ t('modal.serverLabel') }}</label>
              <select v-model="entry.region" class="form-select">
                <option value="euw1">Europe West (EUW)</option>
                <option value="eun1">Europe Nordic & East (EUNE)</option>
                <option value="ru">Russia (RU)</option>
                <option value="tr1">Turkey (TR)</option>
                <option value="na1">North America (NA)</option>
                <option value="kr">Korea (KR)</option>
              </select>
            </div>
          </template>

          <label class="checkbox-label">
            <input v-model="entry.isCaptainWilling" type="checkbox" />
            <span>{{ t('modal.captainWilling') }}</span>
          </label>
        </div>

        <button type="button" class="add-account-btn" @click="addEntry">
          {{ t('modal.addMoreAccount') }}
        </button>

        <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>

        <div class="modal-actions">
          <button type="button" class="ghost-btn" @click="emit('close')">
            {{ t('modal.cancel') }}
          </button>
          <button type="submit" class="crimson-btn" :disabled="isSubmitting">
            {{ t('modal.submitAccounts', { count: entries.length }) }}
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
  max-width: 560px;
  max-height: 86vh;
  overflow-y: auto;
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

.account-picker-grid {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.acc-picker-card {
  display: flex;
  align-items: center;
  gap: 11px;
  width: 100%;
  text-align: left;
  padding: 9px 12px;
  border-radius: 8px;
  background: #07060b;
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: #f4f1f8;
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.acc-picker-card:hover {
  border-color: rgba(216, 195, 165, 0.36);
}

.acc-picker-card.selected {
  border-color: rgba(216, 195, 165, 0.65);
  background: rgba(216, 195, 165, 0.08);
}

.acc-picker-avatar-wrap {
  position: relative;
  width: 38px;
  height: 38px;
  flex-shrink: 0;
}

.acc-picker-avatar {
  width: 38px;
  height: 38px;
  border-radius: 8px;
  object-fit: cover;
  border: 1px solid rgba(255, 255, 255, 0.14);
}

.acc-picker-lvl {
  position: absolute;
  bottom: -3px;
  right: -4px;
  padding: 1px 4px;
  border-radius: 4px;
  background: #14121d;
  border: 1px solid rgba(255, 255, 255, 0.16);
  font-size: 9px;
  font-weight: 700;
  color: #f4f1f8;
}

.acc-picker-meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  flex: 1;
}

.acc-picker-top {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.acc-picker-name {
  font-size: 13px;
  font-weight: 700;
  color: #f4f1f8;
}

.acc-picker-tag {
  font-weight: 500;
  color: #8c859c;
}

.acc-picker-region {
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  font-size: 9.5px;
  font-weight: 700;
  color: #b8b2c7;
}

.acc-picker-primary {
  padding: 1px 6px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.14);
  color: #d8c3a5;
  font-size: 9.5px;
  font-weight: 700;
}

.acc-picker-rank {
  font-size: 11.5px;
  color: #d8c3a5;
  font-weight: 600;
}

.acc-picker-card.new-acc {
  justify-content: center;
  padding: 9px 12px;
  border-style: dashed;
  color: #9892a6;
  font-size: 12.5px;
  font-weight: 600;
}

.new-acc-plus {
  font-size: 15px;
  color: #d8c3a5;
}

.account-entry-card {
  background: rgba(7, 6, 11, 0.7);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.entry-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: #d8c3a5;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  padding-bottom: 8px;
}

.remove-entry-btn {
  background: transparent;
  border: 0;
  color: #fb7185;
  font-size: 12px;
  cursor: pointer;
}

.checkbox-label {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: #f4f1f8;
  cursor: pointer;
}

.checkbox-label input[type='checkbox'] {
  accent-color: #e11d48;
  width: 16px;
  height: 16px;
}

.add-account-btn {
  width: 100%;
  background: rgba(225, 29, 72, 0.08);
  border: 1px dashed rgba(225, 29, 72, 0.45);
  color: #fb7185;
  padding: 11px;
  border-radius: 6px;
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
}

.error-banner {
  background: rgba(225, 29, 72, 0.16);
  border: 1px solid #e11d48;
  color: #fda4af;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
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
  transition: opacity 0.18s ease, transform 0.18s ease;
}

.crimson-btn:disabled,
.ghost-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}
</style>
