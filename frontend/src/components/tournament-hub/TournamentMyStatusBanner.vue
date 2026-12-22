<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { MyRegistration, TournamentHub } from '@/types/tournament'

const props = defineProps<{
  hub: TournamentHub
  isAuthenticated: boolean
  isMutating: boolean
  wide?: boolean
}>()

const emit = defineEmits<{
  login: []
  openRegister: []
  toggleCaptain: [reg: MyRegistration]
  withdraw: [reg: MyRegistration]
  confirmCheckin: []
  cancelCheckin: []
}>()

const { t, locale } = useI18n({ useScope: 'global' })

const showRegSpecs = computed(() => props.hub.status === 'registration')

const regSpecs = computed(() => {
  const budgetText =
    props.hub.draftMode === 'budget'
      ? `${props.hub.teamBudget ?? 30} pts`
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

const isCheckinOpen = computed(() =>
  ['registration', 'checkin'].includes(props.hub.status),
)

const isCheckinPhase = computed(() => props.hub.status === 'checkin')

const isPreDraftLobbyOpen = computed(() =>
  ['checking_ranks', 'rolling_ties', 'ready_check'].includes(props.hub.draftLobbyPhase ?? ''),
)

const myCheckinState = computed<'confirmed' | 'standby' | 'pending'>(() => {
  const regs = props.hub.myRegistrations ?? []
  if (regs.length === 0) return 'pending'
  if (regs.some((r) => r.checkinStatus === 'standby')) return 'standby'
  if (regs.every((r) => r.checkinStatus === 'confirmed')) return 'confirmed'
  return 'pending'
})

const formattedDeadline = computed(() => {
  if (!props.hub.checkinDeadline) return null
  const parsed = new Date(props.hub.checkinDeadline)
  if (Number.isNaN(parsed.getTime())) return null
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
})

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
  const r = (region || '').trim().toUpperCase()
  return r.replace(/[0-9]+$/, '')
}

function handleWithdraw(reg: MyRegistration) {
  if (!window.confirm(t('tournamentHub.banner.withdrawConfirm'))) return
  emit('withdraw', reg)
}
</script>

<template>
  <div class="status-card" :class="[props.hub.status, { 'is-wide': props.wide }]">
    <!-- Гость -->
    <template v-if="!props.isAuthenticated">
      <div class="join-prompt">
        <div class="join-head">
          <strong>{{ t('tournamentHub.banner.guestTitle') }}</strong>
        </div>
        <p class="join-desc">{{ t('tournamentHub.banner.guestDesc') }}</p>
        <div v-if="showRegSpecs" class="reg-specs-grid">
          <div v-for="item in regSpecs" :key="item.label" class="reg-spec-pill">
            <span class="reg-spec-label">{{ item.label }}</span>
            <strong class="reg-spec-val">{{ item.value }}</strong>
          </div>
        </div>
        <button type="button" class="crimson-btn" @click="emit('login')">
          {{ t('tournamentHub.banner.loginDiscord') }}
        </button>
      </div>
    </template>

    <!-- Преддрафтовое лобби -->
    <template v-else-if="isPreDraftLobbyOpen">
      <div class="action-copy">
        <div class="live-indicator">
          <span class="live-dot"></span>
          <span>{{ t('tournamentHub.banner.preDraftBadge') }}</span>
        </div>
        <p>{{ t('tournamentHub.banner.preDraftDesc') }}</p>
      </div>

      <router-link :to="`/tournaments/${props.hub.id}/draft`" class="crimson-btn">
        {{ t('tournamentHub.banner.enterPreDraftLobby') }}
      </router-link>
    </template>

    <!-- Активный драфт -->
    <template v-else-if="props.hub.status === 'draft' || props.hub.status === 'drafting'">
      <div class="action-copy">
        <div class="live-indicator">
          <span class="live-dot"></span>
          <span>{{ t('tournamentHub.banner.draftLiveBadge') }}</span>
        </div>
        <p v-if="props.hub.myTeam?.role === 'captain'">
          {{
            t('tournamentHub.banner.draftCaptainText', {
              team: props.hub.myTeam.teamName,
              seed: props.hub.myTeam.seedOrder,
            })
          }}
        </p>
        <p v-else-if="props.hub.myTeam">
          {{
            t('tournamentHub.banner.draftPickedText', {
              team: props.hub.myTeam.teamName,
              round: props.hub.myTeam.roundNumber ?? '?',
            })
          }}
        </p>
        <p v-else-if="props.hub.isRegistered">
          {{ t('tournamentHub.banner.draftPoolText') }}
        </p>
        <p v-else>
          {{ t('tournamentHub.banner.draftSpectatorText') }}
        </p>
      </div>

      <router-link :to="`/tournaments/${props.hub.id}/draft`" class="crimson-btn">
        {{
          props.hub.myTeam?.role === 'captain'
            ? t('tournamentHub.banner.enterDraft')
            : t('tournamentHub.banner.watchDraftLive')
        }}
      </router-link>
    </template>

    <!-- Драфт завершён / турнир идёт -->
    <template v-else-if="props.hub.status === 'active' || props.hub.status === 'completed'">
      <div class="action-copy">
        <strong v-if="props.hub.myTeam">
          {{
            props.hub.myTeam.role === 'captain'
              ? t('tournamentHub.banner.completedCaptainTitle', {
                  team: props.hub.myTeam.teamName,
                })
              : t('tournamentHub.banner.completedPlayerTitle', {
                  team: props.hub.myTeam.teamName,
                })
          }}
        </strong>
        <strong v-else>{{ t('tournamentHub.banner.completedGeneralTitle') }}</strong>
        <p>{{ t('tournamentHub.banner.completedDesc') }}</p>
      </div>

      <router-link :to="`/tournaments/${props.hub.id}/draft`" class="outline-btn">
        {{ t('tournamentHub.banner.draftHistory') }}
      </router-link>
    </template>

    <!-- Стадия регистрации / Check-in / закрытой регистрации -->
    <template v-else>
      <div v-if="props.hub.isRegistered" class="my-regs-block">
        <div class="reg-confirmed-head">
          <span class="check-pill">
            <svg class="ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
              <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            {{ t('tournamentHub.banner.registeredBadge') }}
          </span>
          <span class="muted-hint">{{ t('tournamentHub.banner.registeredHint') }}</span>
        </div>

        <div class="my-regs-grid">
        <!-- Карточка Check-in игрока -->
        <div
          class="checkin-box"
          :class="[
            myCheckinState,
            { 'phase-urgent': isCheckinPhase && myCheckinState === 'pending' },
          ]"
        >
          <div class="checkin-copy">
            <div class="checkin-title-row">
              <strong>
                {{
                  myCheckinState === 'confirmed'
                    ? t('tournamentHub.checkin.confirmedTitle')
                    : myCheckinState === 'standby'
                      ? t('tournamentHub.checkin.standbyTitle')
                      : isCheckinPhase
                        ? t('tournamentHub.checkin.openTitle')
                        : t('tournamentHub.checkin.earlyTitle')
                }}
              </strong>
              <span v-if="formattedDeadline && myCheckinState === 'pending'" class="deadline-chip">
                {{ t('tournamentHub.checkin.deadlineTag', { time: formattedDeadline }) }}
              </span>
            </div>
            <p>
              {{
                myCheckinState === 'confirmed'
                  ? t('tournamentHub.checkin.confirmedDesc')
                  : myCheckinState === 'standby'
                    ? t('tournamentHub.checkin.standbyDesc')
                    : isCheckinPhase
                      ? t('tournamentHub.checkin.openDesc')
                      : t('tournamentHub.checkin.earlyDesc')
              }}
            </p>
          </div>

          <button
            v-if="myCheckinState === 'pending' && isCheckinOpen"
            type="button"
            class="checkin-confirm-btn"
            :disabled="props.isMutating"
            @click="emit('confirmCheckin')"
          >
            <svg class="ui-svg" viewBox="0 0 16 16" fill="none" aria-hidden="true">
              <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            {{ t('tournamentHub.checkin.confirmBtn') }}
          </button>

          <button
            v-else-if="myCheckinState === 'confirmed' && isCheckinOpen"
            type="button"
            class="checkin-undo-btn"
            :disabled="props.isMutating"
            @click="emit('cancelCheckin')"
          >
            {{ t('tournamentHub.checkin.cancelMyBtn') }}
          </button>
        </div>

        <div class="my-regs-list">
          <div v-for="reg in props.hub.myRegistrations" :key="reg.id" class="my-reg-chip">
            <div class="reg-profile-row">
              <div class="summoner-avatar-wrap">
                <img
                  :src="getProfileIconUrl(reg.stats?.profileIconId)"
                  :alt="reg.riotId || 'Summoner'"
                  class="summoner-avatar"
                />
                <span v-if="reg.stats?.summonerLevel" class="summoner-lvl">
                  {{ reg.stats.summonerLevel }}
                </span>
              </div>

              <div class="reg-identity">
                <div class="reg-name-line">
                  <strong v-if="reg.riotId" class="reg-riot-id">
                    {{ splitRiotId(reg.riotId).gameName }}<span v-if="splitRiotId(reg.riotId).tagLine" class="reg-tag">{{ splitRiotId(reg.riotId).tagLine }}</span>
                  </strong>
                  <span v-if="reg.region" class="reg-region-pill">{{ formatRegionTag(reg.region) }}</span>
                </div>
                <span class="reg-rank">{{ reg.lolRank }}</span>
              </div>
            </div>

            <div class="reg-controls">
              <button
                type="button"
                class="cap-switch-btn"
                :class="{ active: reg.isCaptainWilling }"
                :disabled="props.isMutating"
                @click="emit('toggleCaptain', reg)"
              >
                <svg width="11" height="11" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                  <path
                    d="M8 2.1L9.75 5.65L13.67 6.22L10.83 8.98L11.5 12.88L8 11.04L4.5 12.88L5.17 8.98L2.33 6.22L6.25 5.65L8 2.1Z"
                    :fill="reg.isCaptainWilling ? 'currentColor' : 'none'"
                    stroke="currentColor"
                    stroke-width="1.4"
                    stroke-linejoin="round"
                  />
                </svg>
                <span>
                  {{
                    reg.isCaptainWilling
                      ? t('tournamentHub.banner.captainWillingOn')
                      : t('tournamentHub.banner.captainWillingOff')
                  }}
                </span>
              </button>

              <button
                type="button"
                class="withdraw-btn"
                :disabled="props.isMutating"
                @click="handleWithdraw(reg)"
              >
                {{ t('tournamentHub.banner.withdraw') }}
              </button>
            </div>
          </div>
        </div>
        </div>
      </div>

      <div v-else-if="props.hub.status === 'registration'" class="join-prompt">
        <div class="join-head">
          <strong>{{ t('tournamentHub.banner.openRegTitle') }}</strong>
        </div>
        <p class="join-desc">{{ t('tournamentHub.banner.openRegDesc') }}</p>
        <div class="reg-specs-grid">
          <div v-for="item in regSpecs" :key="item.label" class="reg-spec-pill">
            <span class="reg-spec-label">{{ item.label }}</span>
            <strong class="reg-spec-val">{{ item.value }}</strong>
          </div>
        </div>
        <button type="button" class="crimson-btn" @click="emit('openRegister')">
          {{ t('tournamentHub.banner.registerNow') }}
        </button>
      </div>

      <div v-else class="action-copy">
        <strong>{{ t('tournamentHub.checkin.regClosedTitle') }}</strong>
        <p>{{ t('tournamentHub.checkin.regClosedDesc') }}</p>
      </div>
    </template>
  </div>
</template>

<style scoped>
.status-card {
  background: rgba(var(--bg-surface-rgb), 0.92);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 16px;
}

.status-card.checkin {
  border-color: rgba(var(--accent-secondary-rgb), 0.28);
  background: rgba(var(--bg-surface-rgb), 0.94);
}

.status-card.draft,
.status-card.drafting {
  background: linear-gradient(135deg, rgba(var(--accent-primary-rgb), 0.16) 0%, rgba(147, 51, 234, 0.12) 100%);
  border-color: rgba(var(--accent-primary-rgb), 0.42);
}

.action-copy strong {
  font-size: 14.5px;
  color: var(--text-primary);
}

.action-copy p {
  margin: 5px 0 0;
  font-size: 13px;
  line-height: 1.45;
  color: var(--text-muted);
}

.live-indicator {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.16em;
  color: #fda4af;
}

.live-dot {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--accent-primary);
  box-shadow: 0 0 10px var(--accent-primary);
}

.my-regs-block {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.reg-confirmed-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  font-size: 13px;
}

.muted-hint {
  color: var(--text-muted);
}

.ui-svg {
  width: 13px;
  height: 13px;
  flex-shrink: 0;
}

.check-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(52, 211, 153, 0.14);
  color: #34d399;
  border: 1px solid rgba(52, 211, 153, 0.35);
}

.checkin-box {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 14px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.1);
}

.checkin-box.phase-urgent {
  background: rgba(var(--accent-secondary-rgb), 0.05);
  border-color: rgba(var(--accent-secondary-rgb), 0.28);
}

.checkin-box.confirmed {
  background: rgba(16, 185, 129, 0.09);
  border-color: rgba(52, 211, 153, 0.35);
}

.checkin-box.standby {
  background: rgba(239, 68, 68, 0.1);
  border-color: rgba(248, 113, 113, 0.38);
}

.checkin-title-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.checkin-title-row strong {
  font-size: 13px;
  color: var(--text-primary);
}

.checkin-box.confirmed .checkin-title-row strong {
  color: #6ee7b7;
}

.checkin-box.standby .checkin-title-row strong {
  color: #fca5a5;
}

.deadline-chip {
  font-size: 11px;
  font-weight: 700;
  padding: 2px 8px;
  border-radius: 999px;
  background: rgba(245, 158, 11, 0.18);
  color: #fcd34d;
}

.checkin-copy p {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.4;
  color: #a59eb5;
}

.checkin-confirm-btn {
  width: 100%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 7px;
  padding: 9px 14px;
  border-radius: 8px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.42);
  background: rgba(var(--accent-secondary-rgb), 0.12);
  color: var(--text-primary);
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  cursor: pointer;
  transition: background 0.15s ease, border-color 0.15s ease;
}

.checkin-confirm-btn:hover:not(:disabled) {
  background: rgba(var(--accent-secondary-rgb), 0.2);
  border-color: rgba(var(--accent-secondary-rgb), 0.65);
}

.checkin-undo-btn {
  align-self: flex-start;
  padding: 5px 10px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: transparent;
  color: var(--text-muted);
  font-size: 11px;
  cursor: pointer;
}

.checkin-undo-btn:hover:not(:disabled) {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.26);
}

.checkin-confirm-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.my-regs-grid {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

@media (min-width: 900px) {
  .status-card.is-wide .my-regs-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    align-items: stretch;
    gap: 14px;
  }

  .status-card.is-wide:not(:has(.my-regs-block)) {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
  }

  .status-card.is-wide .join-prompt {
    flex-direction: row;
    align-items: center;
    justify-content: space-between;
  }

  .status-card.is-wide .crimson-btn,
  .status-card.is-wide .outline-btn {
    flex-shrink: 0;
  }
}

.my-regs-list {
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 10px;
}

.my-reg-chip {
  display: flex;
  flex-direction: column;
  gap: 11px;
  background: rgba(var(--bg-deep-rgb), 0.78);
  border: 1px solid rgba(255, 255, 255, 0.09);
  padding: 12px 13px;
  border-radius: 10px;
}

.reg-profile-row {
  display: flex;
  align-items: center;
  gap: 11px;
  min-width: 0;
}

.summoner-avatar-wrap {
  position: relative;
  width: 42px;
  height: 42px;
  flex-shrink: 0;
}

.summoner-avatar {
  width: 42px;
  height: 42px;
  border-radius: 9px;
  object-fit: cover;
  border: 1px solid rgba(255, 255, 255, 0.14);
  display: block;
}

.summoner-lvl {
  position: absolute;
  bottom: -4px;
  right: -4px;
  padding: 1px 5px;
  border-radius: 4px;
  background: #14121d;
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--text-primary);
  font-size: 9.5px;
  font-weight: 700;
  line-height: 1.2;
}

.reg-identity {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
  flex: 1;
}

.reg-name-line {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
}

.reg-riot-id {
  font-size: 13.5px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.reg-tag {
  font-weight: 500;
  color: #8c859c;
  margin-left: 1px;
}

.reg-region-pill {
  flex-shrink: 0;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #b8b2c7;
  font-size: 9.5px;
  font-weight: 700;
  letter-spacing: 0.06em;
  text-transform: uppercase;
}

.reg-rank {
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-secondary);
}

.reg-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.cap-switch-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--text-muted);
  padding: 5px 11px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
  transition: all 0.15s ease;
}

.cap-switch-btn.active {
  background: rgba(245, 158, 11, 0.14);
  border-color: rgba(245, 158, 11, 0.42);
  color: #fbbf24;
}

.withdraw-btn {
  background: transparent;
  border: 1px solid rgba(239, 68, 68, 0.3);
  color: #fca5a5;
  padding: 5px 11px;
  border-radius: 6px;
  font-size: 12px;
  cursor: pointer;
}

.withdraw-btn:hover:not(:disabled) {
  background: rgba(239, 68, 68, 0.12);
}

.join-prompt {
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 14px;
}

.crimson-btn,
.outline-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  text-decoration: none;
  padding: 11px 18px;
  border-radius: 7px;
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  cursor: pointer;
}

.crimson-btn {
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #fff;
  border: 0;
  box-shadow: 0 6px 20px rgba(var(--accent-primary-rgb), 0.3);
}

.outline-btn {
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--accent-secondary);
}

.status-card {
  height: 100%;
}

.join-prompt {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  flex: 1;
  gap: 12px;
}

.join-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 28px;
}

.join-head strong {
  font-size: 14.5px;
  color: var(--text-primary);
}

.join-desc {
  margin: 0;
  font-size: 12.5px;
  line-height: 1.45;
  color: var(--text-muted);
}

.reg-specs-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.reg-spec-pill {
  min-height: 50px;
  padding: 8px 10px;
  border-radius: 7px;
  background: rgba(var(--bg-deep-rgb), 0.65);
  border: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 2px;
}

.reg-spec-label {
  font-size: 10px;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--text-muted);
}

.reg-spec-val {
  font-size: 12px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.join-prompt > .crimson-btn {
  min-height: 40px;
  margin-top: auto;
}

/* mobile-responsive: reg specs */
@media (max-width: 680px) {
  .status-card {
    padding: 16px;
  }

  .reg-spec-pill {
    padding: 8px 9px;
  }

  .reg-spec-val {
    white-space: normal;
    overflow: visible;
    text-overflow: clip;
    line-height: 1.3;
  }
}
</style>
