<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LolAccount, Tournament } from '@/types/tournament'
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

const primarySelectedId = ref<number | 'new'>('new')
const primaryNewRiotId = ref('')
const primaryNewRegion = ref('euw1')
const isCaptainWilling = ref(false)

const selectedAltIds = ref<number[]>([])
const customAlts = ref<Array<{ riotId: string; region: string }>>([])

const errorMsg = ref<string | null>(null)
const isSubmitting = ref(false)

const availableAltAccounts = computed(() =>
  props.userAccounts.filter((acc) => acc.id !== primarySelectedId.value),
)

watch(
  () => props.tournament,
  (nextTournament) => {
    if (!nextTournament) return
    errorMsg.value = null
    const primary = props.userAccounts.find((a) => a.isPrimary)
    const first = props.userAccounts[0]
    primarySelectedId.value = primary ? primary.id : first ? first.id : 'new'
    primaryNewRiotId.value = ''
    primaryNewRegion.value = 'euw1'
    isCaptainWilling.value = false
    selectedAltIds.value = []
    customAlts.value = []
  },
  { immediate: true },
)

watch(primarySelectedId, (nextPrimaryId) => {
  if (typeof nextPrimaryId === 'number') {
    selectedAltIds.value = selectedAltIds.value.filter((id) => id !== nextPrimaryId)
  }
})

function toggleAltAccount(accountId: number) {
  const idx = selectedAltIds.value.indexOf(accountId)
  if (idx === -1) {
    selectedAltIds.value.push(accountId)
  } else {
    selectedAltIds.value.splice(idx, 1)
  }
}

function addCustomAlt() {
  customAlts.value.push({
    riotId: '',
    region: 'euw1',
  })
}

function removeCustomAlt(index: number) {
  customAlts.value.splice(index, 1)
}

function getAccountIconId(acc: LolAccount): number {
  const raw = acc as LolAccount & {
    statsJson?: { profileIconId?: number | null } | null
    stats?: { profileIconId?: number | null } | null
  }
  const id = raw.profileIconId ?? raw.statsJson?.profileIconId ?? raw.stats?.profileIconId
  return typeof id === 'number' && id > 0 ? id : 29
}

function getProfileIconUrl(acc: LolAccount): string {
  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/profile-icons/${getAccountIconId(acc)}.jpg`
}

function onIconError(event: Event) {
  const img = event.target as HTMLImageElement | null
  const fallback =
    'https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/profile-icons/29.jpg'
  if (img && img.src !== fallback) {
    img.src = fallback
  }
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

async function submit() {
  if (!props.tournament || isSubmitting.value) return
  errorMsg.value = null

  const primaryPayload =
    primarySelectedId.value !== 'new'
      ? {
          accountId: primarySelectedId.value,
          isCaptainWilling: isCaptainWilling.value,
        }
      : {
          riotId: primaryNewRiotId.value,
          region: primaryNewRegion.value,
          isCaptainWilling: isCaptainWilling.value,
        }

  const linkedAltsPayload = selectedAltIds.value.map((accountId) => ({
    accountId,
    isCaptainWilling: false,
  }))

  const customAltsPayload = customAlts.value
    .filter((alt) => alt.riotId.trim().length > 0)
    .map((alt) => ({
      riotId: alt.riotId.trim(),
      region: alt.region,
      isCaptainWilling: false,
    }))

  const payloadAccounts = [primaryPayload, ...linkedAltsPayload, ...customAltsPayload]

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
        <!-- Основной аккаунт для участия -->
        <div class="account-entry-card">
          <div class="entry-header">
            <span>{{ t('modal.primaryAccount') }}</span>
          </div>

          <div v-if="props.userAccounts.length > 0" class="form-group">
            <label>{{ t('modal.selectAccount') }}</label>
            <div class="account-picker-grid">
              <button
                v-for="acc in props.userAccounts"
                :key="acc.id"
                type="button"
                class="acc-picker-card"
                :class="{ selected: primarySelectedId === acc.id }"
                @click="primarySelectedId = acc.id"
              >
                <div class="acc-picker-avatar-wrap">
                  <img
                    :src="getProfileIconUrl(acc)"
                    :alt="acc.riotId"
                    class="acc-picker-avatar"
                    @error="onIconError"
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
                :class="{ selected: primarySelectedId === 'new' }"
                @click="primarySelectedId = 'new'"
              >
                <span class="new-acc-plus">+</span>
                <span>{{ t('modal.linkNewAccount') }}</span>
              </button>
            </div>
          </div>

          <div v-if="primarySelectedId === 'new'" class="inline-riot-row">
            <div class="form-group riot-id-col">
              <label>{{ t('modal.riotIdLabel') }}</label>
              <input
                v-model="primaryNewRiotId"
                type="text"
                required
                placeholder="Rayden#RU1"
                class="form-input"
              />
            </div>

            <div class="form-group region-col">
              <label>{{ t('modal.serverLabel') }}</label>
              <select v-model="primaryNewRegion" class="form-select">
                <option value="euw1">EUW</option>
                <option value="eun1">EUNE</option>
                <option value="ru">RU</option>
                <option value="tr1">TR</option>
                <option value="na1">NA</option>
                <option value="kr">KR</option>
              </select>
            </div>
          </div>

          <label class="checkbox-label">
            <input v-model="isCaptainWilling" type="checkbox" />
            <span>{{ t('modal.captainWilling') }}</span>
          </label>
        </div>

        <!-- Компактная секция твинк-аккаунтов -->
        <div class="account-entry-card alt-section">
          <div class="entry-header">
            <span>{{ t('modal.twinksSection') }}</span>
            <span class="entry-subhint">{{ t('modal.twinksHint') }}</span>
          </div>

          <div v-if="availableAltAccounts.length > 0" class="alt-compact-list">
            <button
              v-for="acc in availableAltAccounts"
              :key="acc.id"
              type="button"
              class="alt-compact-row"
              :class="{ checked: selectedAltIds.includes(acc.id) }"
              @click="toggleAltAccount(acc.id)"
            >
              <span class="alt-check-box" aria-hidden="true">
                <span v-if="selectedAltIds.includes(acc.id)">✓</span>
              </span>

              <img
                :src="getProfileIconUrl(acc)"
                :alt="acc.riotId"
                class="alt-mini-avatar"
                @error="onIconError"
              />

              <span class="alt-mini-name">
                {{ splitRiotId(acc.riotId).gameName }}<span v-if="splitRiotId(acc.riotId).tagLine" class="acc-picker-tag">{{ splitRiotId(acc.riotId).tagLine }}</span>
              </span>

              <span class="acc-picker-region">{{ formatRegionTag(acc.region) }}</span>
              <span class="alt-mini-rank">{{ acc.lolRank || 'Unranked' }}</span>
            </button>
          </div>

          <div v-if="customAlts.length > 0" class="custom-alts-list">
            <div v-for="(alt, idx) in customAlts" :key="idx" class="custom-alt-row">
              <input
                v-model="alt.riotId"
                type="text"
                required
                placeholder="Summoner#EUW"
                class="form-input compact-input"
              />
              <select v-model="alt.region" class="form-select compact-select">
                <option value="euw1">EUW</option>
                <option value="eun1">EUNE</option>
                <option value="ru">RU</option>
                <option value="tr1">TR</option>
                <option value="na1">NA</option>
                <option value="kr">KR</option>
              </select>
              <button
                type="button"
                class="remove-inline-btn"
                :aria-label="t('modal.remove')"
                @click="removeCustomAlt(idx)"
              >
                ✕
              </button>
            </div>
          </div>

          <button type="button" class="add-account-btn" @click="addCustomAlt">
            {{ availableAltAccounts.length > 0 ? t('modal.addCustomTwink') : t('modal.addMoreAccount') }}
          </button>
        </div>

        <div v-if="errorMsg" class="error-banner">{{ errorMsg }}</div>

        <div class="modal-actions">
          <button type="button" class="ghost-btn" @click="emit('close')">
            {{ t('modal.cancel') }}
          </button>
          <button type="submit" class="crimson-btn" :disabled="isSubmitting">
            {{ t('modal.submitAccounts') }}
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
  max-width: 560px;
  max-height: 88vh;
  overflow-y: auto;
  padding: 24px 26px;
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
  gap: 14px;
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

.inline-riot-row {
  display: grid;
  grid-template-columns: 1fr 112px;
  gap: 10px;
}

.form-input,
.form-select {
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.14);
  border-radius: 6px;
  padding: 10px 12px;
  color: var(--text-primary);
  font-size: 13.5px;
  outline: none;
}

.form-input:focus,
.form-select:focus {
  border-color: var(--accent-primary);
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
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: var(--text-primary);
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.acc-picker-card:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.36);
}

.acc-picker-card.selected {
  border-color: rgba(var(--accent-secondary-rgb), 0.65);
  background: rgba(var(--accent-secondary-rgb), 0.08);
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
  color: var(--text-primary);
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
  color: var(--text-primary);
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
  background: rgba(var(--accent-secondary-rgb), 0.14);
  color: var(--accent-secondary);
  font-size: 9.5px;
  font-weight: 700;
}

.acc-picker-rank {
  font-size: 11.5px;
  color: var(--accent-secondary);
  font-weight: 600;
}

.acc-picker-card.new-acc {
  justify-content: center;
  padding: 8px 12px;
  border-style: dashed;
  color: var(--text-muted);
  font-size: 12.5px;
  font-weight: 600;
}

.new-acc-plus {
  font-size: 15px;
  color: var(--accent-secondary);
}

.account-entry-card {
  background: rgba(var(--bg-deep-rgb), 0.7);
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-radius: 8px;
  padding: 14px 16px;
  display: flex;
  flex-direction: column;
  gap: 11px;
}

.entry-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: var(--accent-secondary);
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  padding-bottom: 8px;
}

.entry-subhint {
  font-size: 11px;
  font-weight: 400;
  letter-spacing: 0;
  color: var(--text-muted);
}

.alt-compact-list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.alt-compact-row {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  padding: 7px 10px;
  border-radius: 7px;
  background: var(--bg-deep);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: var(--text-primary);
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.alt-compact-row:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.alt-compact-row.checked {
  border-color: rgba(var(--accent-secondary-rgb), 0.6);
  background: rgba(var(--accent-secondary-rgb), 0.08);
}

.alt-check-box {
  width: 16px;
  height: 16px;
  border-radius: 4px;
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 700;
  color: #fff;
  flex-shrink: 0;
}

.alt-compact-row.checked .alt-check-box {
  background: var(--accent-primary);
  border-color: var(--accent-primary);
}

.alt-mini-avatar {
  width: 24px;
  height: 24px;
  border-radius: 6px;
  object-fit: cover;
  flex-shrink: 0;
}

.alt-mini-name {
  font-size: 12.5px;
  font-weight: 600;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.alt-mini-rank {
  margin-left: auto;
  font-size: 11px;
  color: var(--text-muted);
  white-space: nowrap;
}

.custom-alts-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.custom-alt-row {
  display: grid;
  grid-template-columns: 1fr 94px 32px;
  gap: 8px;
  align-items: center;
}

.compact-input,
.compact-select {
  padding: 8px 10px;
  font-size: 13px;
}

.remove-inline-btn {
  height: 34px;
  width: 32px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: transparent;
  color: #fb7185;
  font-size: 13px;
  cursor: pointer;
}

.remove-inline-btn:hover {
  background: rgba(251, 113, 133, 0.12);
}

.checkbox-label {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: var(--text-primary);
  cursor: pointer;
}

.checkbox-label input[type='checkbox'] {
  accent-color: var(--accent-primary);
  width: 16px;
  height: 16px;
}

.add-account-btn {
  width: 100%;
  background: rgba(var(--accent-primary-rgb), 0.08);
  border: 1px dashed rgba(var(--accent-primary-rgb), 0.45);
  color: #fb7185;
  padding: 9px 12px;
  border-radius: 6px;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
}

.error-banner {
  background: rgba(var(--accent-primary-rgb), 0.16);
  border: 1px solid var(--accent-primary);
  color: #fda4af;
  padding: 10px 14px;
  border-radius: 6px;
  font-size: 13px;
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
  transition: opacity 0.18s ease, transform 0.18s ease;
}

.crimson-btn:disabled,
.ghost-btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
}

/* mobile-responsive: register modal */
@media (max-width: 680px) {
  .entry-header {
    flex-direction: column;
    align-items: flex-start;
    gap: 3px;
  }

  .inline-riot-row {
    grid-template-columns: 1fr;
  }
}
</style>
