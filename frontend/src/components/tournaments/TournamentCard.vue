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

const teamsSummary = computed(() => {
  const count = props.tournament.maxTeams
  if (locale.value === 'en') {
    if (props.tournament.format === '1v1') {
      return `${count} ${count === 1 ? 'slot' : 'slots'}`
    }
    return `${count} ${count === 1 ? 'team' : 'teams'}`
  }

  const mod10 = count % 10
  const mod100 = count % 100
  if (props.tournament.format === '1v1') {
    if (mod10 === 1 && mod100 !== 11) return `${count} слот`
    if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${count} слота`
    return `${count} слотов`
  }

  if (mod10 === 1 && mod100 !== 11) return `${count} команда`
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return `${count} команды`
  return `${count} команд`
})

const poolSummary = computed(() =>
  t('tournaments.inPoolCount', { count: props.tournament.registeredTeams ?? 0 }),
)

function openHub() {
  void router.push(`/tournaments/${props.tournament.id}`)
}
</script>

<template>
  <article
    class="surface-card"
    :class="{ 'is-live': isDraftLive, 'has-art': Boolean(tournament.bannerUrl) }"
    role="link"
    tabindex="0"
    @click="openHub"
    @keydown.enter="openHub"
  >
    <div
      v-if="tournament.bannerUrl"
      class="card-art"
      :style="{ backgroundImage: `url(${tournament.bannerUrl})` }"
      aria-hidden="true"
    ></div>

    <div class="card-head">
      <div class="status-line" :class="tournament.status">
        <span class="status-dot"></span>
        <span>{{ localizedStatus }}</span>
        <span class="sep">·</span>
        <span class="format-tag">{{ tournament.format }}</span>
      </div>

      <router-link
        v-if="isAdmin"
        :to="`/admin/tournaments/${tournament.id}/registrations`"
        class="admin-link"
        @click.stop
      >
        {{ t('tournaments.manageRoster') }}
      </router-link>
    </div>

    <div class="card-main">
      <h3 class="card-title">{{ tournament.name }}</h3>
    </div>

    <div class="card-foot">
      <div class="meta-inline">
        <span>{{ formattedDate }}</span>
        <span class="sep">·</span>
        <span>{{ teamsSummary }}</span>
        <span class="sep">·</span>
        <span>{{ poolSummary }}</span>
      </div>

      <div class="action-slot" @click.stop>
        <router-link
          v-if="isDraftLive"
          :to="`/tournaments/${tournament.id}/draft`"
          class="editorial-link live"
        >
          {{ t('tournaments.watchDraftLive') }}
        </router-link>

        <router-link
          v-else-if="isFinished"
          :to="`/tournaments/${tournament.id}`"
          class="editorial-link muted"
        >
          {{ t('tournaments.viewRosters') }}
        </router-link>

        <template v-else>
          <router-link
            v-if="isAuthenticated && tournament.isRegistered"
            :to="`/tournaments/${tournament.id}`"
            class="editorial-link registered"
          >
            {{ t('tournaments.inPoolOpenHub') }}
          </router-link>

          <button
            v-else-if="isAuthenticated"
            type="button"
            class="editorial-link primary"
            @click="emit('register', tournament)"
          >
            {{ t('tournaments.register') }} →
          </button>

          <button v-else type="button" class="editorial-link primary" @click="emit('login')">
            {{ t('tournaments.loginToJoin') }} →
          </button>
        </template>
      </div>
    </div>
  </article>
</template>

<style scoped>
@import url('https://fonts.googleapis.com/css2?family=Manrope:wght@500;600&display=swap');

.surface-card {
  --title-font: 'Manrope', sans-serif;
  --title-size: clamp(24px, 2.1vw, 30px);
  --title-weight: 500;
  --title-tracking: -0.02em;

  position: relative;
  overflow: hidden;
  min-height: 244px;
  padding: 32px 36px;
  border-radius: 16px;
  background: rgba(255, 255, 255, 0.024);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 36px;
  cursor: pointer;
  transition:
    background-color 0.28s ease,
    transform 0.28s ease;
}

.surface-card:hover {
  background: rgba(255, 255, 255, 0.048);
  transform: translateY(-2px);
}

.surface-card.is-live {
  background:
    radial-gradient(115% 110% at 0% 0%, rgba(225, 29, 72, 0.13) 0%, transparent 62%),
    rgba(255, 255, 255, 0.028);
}

.surface-card.is-live:hover {
  background:
    radial-gradient(115% 110% at 0% 0%, rgba(225, 29, 72, 0.2) 0%, transparent 65%),
    rgba(255, 255, 255, 0.05);
}

.card-art {
  position: absolute;
  top: 0;
  right: 0;
  bottom: 0;
  width: 68%;
  background-size: cover;
  background-position: right 22%;
  opacity: 0.24;
  filter: saturate(0.72) contrast(1.04) brightness(0.86);
  -webkit-mask-image:
    linear-gradient(90deg, transparent 18%, rgba(0, 0, 0, 0.55) 48%, #000 84%),
    linear-gradient(180deg, #000 0%, #000 66%, transparent 100%);
  -webkit-mask-composite: source-in;
  mask-image:
    linear-gradient(90deg, transparent 18%, rgba(0, 0, 0, 0.55) 48%, #000 84%),
    linear-gradient(180deg, #000 0%, #000 66%, transparent 100%);
  mask-composite: intersect;
  pointer-events: none;
  transition:
    opacity 0.35s ease,
    transform 0.5s ease,
    filter 0.35s ease;
}

.surface-card:hover .card-art {
  opacity: 0.38;
  filter: saturate(0.88) contrast(1.06) brightness(0.94);
  transform: scale(1.025);
}

.card-head,
.card-main,
.card-foot {
  position: relative;
  z-index: 1;
}

.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.status-line {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #d8c3a5;
}

.status-line.draft,
.status-line.drafting {
  color: #fb7185;
}

.status-line.completed,
.status-line.closed,
.status-line.cancelled {
  color: #7d778c;
}

.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: currentColor;
}

.sep {
  opacity: 0.35;
}

.format-tag {
  color: #8b849b;
}

.admin-link {
  font-size: 11px;
  background: rgba(7, 6, 11, 0.65);
  padding: 3px 8px;
  border-radius: 4px;
  backdrop-filter: blur(4px);
  letter-spacing: 0.08em;
  color: #8b849b;
  text-decoration: none;
  transition: color 0.18s ease;
}

.admin-link:hover {
  color: #f4f1f8;
}

.card-title {
  font-family: var(--title-font);
  font-size: var(--title-size);
  font-weight: var(--title-weight);
  font-variant-numeric: lining-nums;
  line-height: 1.18;
  letter-spacing: var(--title-tracking);
  margin: 0;
  max-width: 72%;
  color: #f4f1f8;
  text-shadow: 0 2px 18px rgba(7, 6, 11, 0.75);
  transition: color 0.22s ease;
}

.surface-card:hover .card-title {
  color: #f5e6cf;
}

.card-foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.meta-inline {
  display: inline-flex;
  align-items: center;
  gap: 9px;
  font-size: 13px;
  color: #8b849b;
}

.editorial-link {
  background: transparent;
  border: 0;
  padding: 0;
  font-size: 11.5px;
  font-weight: 600;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  text-decoration: none;
  cursor: pointer;
  transition: color 0.18s ease;
}

.editorial-link.primary {
  color: #d8c3a5;
}

.editorial-link.primary:hover {
  color: #fff;
}

.editorial-link.live {
  color: #fb7185;
}

.editorial-link.live:hover {
  color: #fff;
}

.editorial-link.registered {
  color: #34d399;
}

.editorial-link.muted {
  color: #9892a6;
}

.editorial-link.muted:hover {
  color: #f4f1f8;
}
</style>
