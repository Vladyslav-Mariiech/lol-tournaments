<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { MyRegistration, TournamentHub } from '@/types/tournament'

const props = defineProps<{
  hub: TournamentHub
  isAuthenticated: boolean
  isMutating: boolean
}>()

const emit = defineEmits<{
  login: []
  openRegister: []
  toggleCaptain: [reg: MyRegistration]
  withdraw: [reg: MyRegistration]
}>()

const { t } = useI18n({ useScope: 'global' })

function handleWithdraw(reg: MyRegistration) {
  if (!window.confirm(t('tournamentHub.banner.withdrawConfirm'))) return
  emit('withdraw', reg)
}
</script>

<template>
  <div class="status-card" :class="props.hub.status">
    <!-- Гость -->
    <template v-if="!props.isAuthenticated">
      <div class="action-copy">
        <strong>{{ t('tournamentHub.banner.guestTitle') }}</strong>
        <p>{{ t('tournamentHub.banner.guestDesc') }}</p>
      </div>
      <button type="button" class="crimson-btn" @click="emit('login')">
        {{ t('tournamentHub.banner.loginDiscord') }}
      </button>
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

    <!-- Стадия регистрации -->
    <template v-else>
      <div v-if="props.hub.isRegistered" class="my-regs-block">
        <div class="reg-confirmed-head">
          <span class="check-pill">✓ {{ t('tournamentHub.banner.registeredBadge') }}</span>
          <span class="muted-hint">{{ t('tournamentHub.banner.registeredHint') }}</span>
        </div>

        <div class="my-regs-list">
          <div v-for="reg in props.hub.myRegistrations" :key="reg.id" class="my-reg-chip">
            <div class="reg-identity">
              <strong v-if="reg.riotId" class="reg-riot-id">{{ reg.riotId }}</strong>
              <span class="reg-rank">{{ reg.lolRank }}</span>
            </div>

            <div class="reg-controls">
              <button
                type="button"
                class="cap-switch-btn"
                :class="{ active: reg.isCaptainWilling }"
                :disabled="props.isMutating"
                @click="emit('toggleCaptain', reg)"
              >
                {{
                  reg.isCaptainWilling
                    ? t('tournamentHub.banner.captainWillingOn')
                    : t('tournamentHub.banner.captainWillingOff')
                }}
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

      <div v-else class="join-prompt">
        <div class="action-copy">
          <strong>{{ t('tournamentHub.banner.openRegTitle') }}</strong>
          <p>{{ t('tournamentHub.banner.openRegDesc') }}</p>
        </div>
        <button type="button" class="crimson-btn" @click="emit('openRegister')">
          {{ t('tournamentHub.banner.registerNow') }}
        </button>
      </div>
    </template>
  </div>
</template>

<style scoped>
.status-card {
  background: rgba(14, 12, 22, 0.92);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 14px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 16px;
}

.status-card.draft,
.status-card.drafting {
  background: linear-gradient(135deg, rgba(225, 29, 72, 0.16) 0%, rgba(147, 51, 234, 0.12) 100%);
  border-color: rgba(225, 29, 72, 0.42);
}

.action-copy strong {
  font-size: 14.5px;
  color: #f4f1f8;
}

.action-copy p {
  margin: 5px 0 0;
  font-size: 13px;
  line-height: 1.45;
  color: #9892a6;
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
  background: #e11d48;
  box-shadow: 0 0 10px #e11d48;
}

.my-regs-block {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.reg-confirmed-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  font-size: 13px;
}

.muted-hint {
  color: #9892a6;
}

.check-pill {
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

.my-regs-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.my-reg-chip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  background: rgba(7, 6, 11, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.09);
  padding: 10px 14px;
  border-radius: 9px;
}

.reg-identity {
  display: flex;
  align-items: center;
  gap: 10px;
}

.reg-riot-id {
  font-size: 13px;
  color: #f4f1f8;
}

.reg-rank {
  font-size: 12.5px;
  font-weight: 700;
  color: #d8c3a5;
}

.reg-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.cap-switch-btn {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #9892a6;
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
  background: linear-gradient(135deg, #e11d48 0%, #be123c 100%);
  color: #fff;
  border: 0;
  box-shadow: 0 6px 20px rgba(225, 29, 72, 0.3);
}

.outline-btn {
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: #d8c3a5;
}
</style>
