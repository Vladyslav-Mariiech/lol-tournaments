<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import type { Tournament } from '@/types/tournament'

const props = defineProps<{
  tournament: Tournament
  isAuthenticated: boolean
  isAdmin: boolean
}>()

const emit = defineEmits<{
  register: [tournament: Tournament]
  login: []
}>()

const router = useRouter()
const { t, locale } = useI18n({ useScope: 'global' })

const isDraftLive = computed(() => ['draft', 'drafting'].includes(props.tournament.status))
const isFinished = computed(() =>
  ['active', 'completed', 'cancelled'].includes(props.tournament.status),
)

const localizedStatus = computed(() => {
  const statusMap: Record<string, string> = {
    registration: t('tournaments.statuses.registration'),
    closed: t('tournaments.statuses.closed'),
    draft: t('tournaments.statuses.draft'),
    drafting: t('tournaments.statuses.drafting'),
    active: t('tournaments.statuses.active'),
    completed: t('tournaments.statuses.completed'),
    cancelled: t('tournaments.statuses.cancelled'),
  }
  return statusMap[props.tournament.status] || props.tournament.status
})

const formattedDate = computed(() => {
  if (!props.tournament.startDate) return t('tournaments.dateTbd')
  const parsed = new Date(props.tournament.startDate.replace(' ', 'T'))
  if (Number.isNaN(parsed.getTime())) return props.tournament.startDate
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  }).format(parsed)
})

const fillPercent = computed(() => {
  if (!props.tournament.maxTeams) return 0
  const current = props.tournament.registeredTeams ?? 0
  return Math.min(100, Math.round((current / props.tournament.maxTeams) * 100))
})

function openHub() {
  void router.push(`/tournaments/${props.tournament.id}`)
}
</script>

<template>
  <article
    class="tournament-card"
    :class="{ 'is-live': isDraftLive }"
    role="link"
    tabindex="0"
    @click="openHub"
    @keydown.enter="openHub"
  >
    <div class="card-top">
      <div class="badges-left">
        <span class="pill-format">{{ tournament.format }}</span>
        <span class="pill-status" :class="tournament.status">
          <span class="pulse-dot"></span>
          {{ localizedStatus }}
        </span>
      </div>

      <router-link
        v-if="isAdmin"
        :to="`/admin/tournaments/${tournament.id}/registrations`"
        class="admin-chip"
        @click.stop
      >
        {{ t('tournaments.manageRoster') }}
      </router-link>
    </div>

    <div class="card-body">
      <h3 class="card-title">{{ tournament.name }}</h3>

      <div class="meta-strip">
        <div class="meta-block">
          <span class="meta-label">{{ t('tournaments.startDate') }}</span>
          <span class="meta-value">{{ formattedDate }}</span>
        </div>

        <div class="meta-block align-right">
          <span class="meta-label">{{ t('tournaments.participants') }}</span>
          <span class="meta-value">
            {{ tournament.registeredTeams ?? 0 }} / {{ tournament.maxTeams }}
          </span>
        </div>
      </div>

      <div class="slot-track">
        <div
          class="slot-fill"
          :class="{ 'is-live': isDraftLive }"
          :style="{ width: `${fillPercent}%` }"
        ></div>
      </div>
    </div>

    <div class="card-footer" @click.stop>
      <router-link
        v-if="isDraftLive"
        :to="`/tournaments/${tournament.id}/draft`"
        class="cta-btn live"
      >
        {{ t('tournaments.watchDraftLive') }}
      </router-link>

      <router-link
        v-else-if="isFinished"
        :to="`/tournaments/${tournament.id}`"
        class="cta-btn secondary"
      >
        {{ t('tournaments.viewRosters') }}
      </router-link>

      <template v-else>
        <router-link
          v-if="isAuthenticated && tournament.isRegistered"
          :to="`/tournaments/${tournament.id}`"
          class="cta-btn registered"
        >
          {{ t('tournaments.inPoolOpenHub') }}
        </router-link>

        <button
          v-else-if="isAuthenticated"
          type="button"
          class="cta-btn primary"
          @click="emit('register', tournament)"
        >
          {{ t('tournaments.register') }}
        </button>

        <button v-else type="button" class="cta-btn primary" @click="emit('login')">
          {{ t('tournaments.loginToJoin') }}
        </button>
      </template>
    </div>
  </article>
</template>

<style scoped>
.tournament-card {
  background: rgba(14, 12, 22, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.08);
  backdrop-filter: blur(14px);
  border-radius: 12px;
  padding: 24px 26px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 22px;
  cursor: pointer;
  transition:
    transform 0.2s ease,
    border-color 0.2s ease,
    background-color 0.2s ease;
}

.tournament-card:hover {
  transform: translateY(-2px);
  border-color: rgba(216, 195, 165, 0.35);
  background: rgba(18, 15, 28, 0.85);
}

.tournament-card.is-live {
  border-color: rgba(225, 29, 72, 0.32);
}

.tournament-card.is-live:hover {
  border-color: rgba(251, 113, 133, 0.65);
}

.card-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.badges-left {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pill-format {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.1em;
  padding: 4px 10px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.16);
  color: #d8b4fe;
  border: 1px solid rgba(147, 51, 234, 0.32);
}

.pill-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(16, 185, 129, 0.12);
  color: #34d399;
  border: 1px solid rgba(16, 185, 129, 0.28);
}

.pill-status.draft,
.pill-status.drafting {
  background: rgba(225, 29, 72, 0.18);
  color: #fda4af;
  border-color: rgba(251, 113, 133, 0.45);
}

.pill-status.completed,
.pill-status.closed,
.pill-status.cancelled {
  background: rgba(255, 255, 255, 0.05);
  color: #9892a6;
  border-color: rgba(255, 255, 255, 0.12);
}

.pulse-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.admin-chip {
  font-size: 11px;
  font-weight: 600;
  color: #9892a6;
  text-decoration: none;
  padding: 4px 9px;
  border-radius: 5px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  transition: all 0.15s ease;
}

.admin-chip:hover {
  color: #f5e6cf;
  border-color: rgba(216, 195, 165, 0.4);
  background: rgba(255, 255, 255, 0.04);
}

.card-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 32px;
  font-weight: 500;
  line-height: 1.1;
  margin: 0 0 18px;
  color: #f4f1f8;
}

.meta-strip {
  display: flex;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 10px;
}

.meta-block {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.meta-block.align-right {
  text-align: right;
}

.meta-label {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: #8b849b;
}

.meta-value {
  font-size: 14px;
  font-weight: 600;
  color: #f4f1f8;
}

.slot-track {
  width: 100%;
  height: 3px;
  background: rgba(255, 255, 255, 0.07);
  border-radius: 999px;
  overflow: hidden;
}

.slot-fill {
  height: 100%;
  background: linear-gradient(90deg, #9333ea, #d8c3a5);
  border-radius: 999px;
  transition: width 0.3s ease;
}

.slot-fill.is-live {
  background: linear-gradient(90deg, #9333ea, #e11d48);
}

.cta-btn {
  display: block;
  width: 100%;
  text-align: center;
  text-decoration: none;
  padding: 12px 16px;
  border-radius: 6px;
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  cursor: pointer;
  transition: all 0.18s ease;
}

.cta-btn.primary {
  background: transparent;
  border: 1px solid rgba(216, 195, 165, 0.45);
  color: #d8c3a5;
}

.cta-btn.primary:hover {
  background: #e11d48;
  border-color: #e11d48;
  color: #fff;
}

.cta-btn.live {
  background: rgba(225, 29, 72, 0.22);
  border: 1px solid #fb7185;
  color: #fff;
}

.cta-btn.live:hover {
  background: #e11d48;
}

.cta-btn.registered {
  background: rgba(16, 185, 129, 0.12);
  border: 1px solid rgba(52, 211, 153, 0.4);
  color: #34d399;
}

.cta-btn.registered:hover {
  background: rgba(16, 185, 129, 0.2);
}

.cta-btn.secondary {
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #f4f1f8;
}

.cta-btn.secondary:hover {
  border-color: rgba(216, 195, 165, 0.45);
  color: #d8c3a5;
}
</style>
