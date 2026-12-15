<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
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
const workspaceStore = useTournamentWorkspaceStore()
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

const targetPlayersCount = computed(() =>
  props.tournament.format === '1v1'
    ? props.tournament.maxTeams
    : props.tournament.maxTeams * 5,
)

const poolSummary = computed(() =>
  t('tournaments.inPoolCount', {
    registered: props.tournament.registeredTeams ?? 0,
    target: targetPlayersCount.value,
  }),
)

function prefetchTournament() {
  const st = props.tournament.status
  workspaceStore.prefetch(props.tournament.id, {
    draft: ['draft', 'drafting', 'active', 'completed'].includes(st),
    bracket: ['active', 'completed'].includes(st),
  })
}

function openHub() {
  void router.push(`/tournaments/${props.tournament.id}`)
}
</script>

<template>
  <article
    class="surface-card"
    :class="{
      'is-live': isDraftLive,
      'is-finished': isFinished,
      'has-art': Boolean(tournament.bannerUrl),
    }"
    role="link"
    tabindex="0"
    @mouseenter="prefetchTournament"
    @focusin="prefetchTournament"
    @click="openHub"
    @keydown.enter="openHub"
  >
    <!-- Top Media / Atmospheric Header -->
    <div class="card-media">
      <div
        v-if="tournament.bannerUrl"
        class="card-media-img"
        :style="{ backgroundImage: `url(${tournament.bannerUrl})` }"
        aria-hidden="true"
      />
      <div v-else class="card-media-fallback" aria-hidden="true" />
      <div class="card-media-fade" aria-hidden="true" />

      <div class="card-head">
        <div class="status-pill" :class="tournament.status">
          <span class="status-dot" />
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
    </div>

    <!-- Clean Card Body -->
    <div class="card-body">
      <h3 class="card-title" :title="tournament.name">{{ tournament.name }}</h3>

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
    </div>
  </article>
</template>

<style scoped>
@import url('https://fonts.googleapis.com/css2?family=Manrope:wght@500;600;700&display=swap');

.surface-card {
  --card-bg: var(--bg-surface-1, #12101d);
  --title-font: 'Manrope', sans-serif;

  position: relative;
  overflow: hidden;
  border-radius: 16px;
  background: var(--card-bg);
  border: 1px solid var(--border-default, rgba(255, 255, 255, 0.12));
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.04);
  display: flex;
  flex-direction: column;
  cursor: pointer;
  transition:
    border-color 0.24s ease,
    background-color 0.24s ease,
    transform 0.24s ease,
    box-shadow 0.24s ease;
}

.surface-card:hover {
  background: var(--bg-surface-2, #171525);
  border-color: rgba(var(--accent-secondary-rgb), 0.34);
  transform: translateY(-2px);
  box-shadow: 0 14px 32px rgba(0, 0, 0, 0.42);
}

.surface-card.is-live {
  border-color: rgba(var(--accent-primary-rgb), 0.34);
}

.surface-card.is-live:hover {
  border-color: rgba(251, 113, 133, 0.55);
  box-shadow: 0 14px 34px rgba(var(--accent-primary-rgb), 0.14);
}

/* Top Media Zone */
.card-media {
  position: relative;
  height: 124px;
  width: 100%;
  overflow: hidden;
  flex-shrink: 0;
}

.card-media-img {
  position: absolute;
  inset: 0;
  background-size: cover;
  background-position: center 28%;
  opacity: 0.78;
  filter: saturate(0.88) contrast(1.04);
  transition:
    transform 0.45s ease,
    opacity 0.3s ease,
    filter 0.3s ease;
}

.surface-card:hover .card-media-img {
  transform: scale(1.03);
  opacity: 0.92;
  filter: saturate(1) contrast(1.06);
}

.card-media-fallback {
  position: absolute;
  inset: 0;
  background:
    radial-gradient(90% 130% at 85% 0%, rgba(var(--accent-secondary-rgb), 0.11) 0%, transparent 65%),
    radial-gradient(80% 120% at 10% 0%, rgba(255, 255, 255, 0.04) 0%, transparent 60%),
    linear-gradient(180deg, #1b182b 0%, var(--card-bg) 100%);
}

.surface-card.is-live .card-media-fallback {
  background:
    radial-gradient(95% 135% at 15% 0%, rgba(var(--accent-primary-rgb), 0.24) 0%, transparent 65%),
    radial-gradient(85% 120% at 85% 10%, rgba(var(--accent-secondary-rgb), 0.08) 0%, transparent 60%),
    linear-gradient(180deg, #211526 0%, var(--card-bg) 100%);
}

.surface-card.is-finished .card-media-fallback {
  background:
    radial-gradient(85% 120% at 80% 0%, rgba(148, 163, 184, 0.07) 0%, transparent 65%),
    linear-gradient(180deg, #171624 0%, var(--card-bg) 100%);
}

.card-media-fade {
  position: absolute;
  inset: 0;
  background: linear-gradient(
    180deg,
    rgba(11, 10, 18, 0.38) 0%,
    rgba(18, 16, 29, 0.18) 48%,
    var(--card-bg) 100%
  );
  pointer-events: none;
  transition: background 0.24s ease;
}

.surface-card:hover .card-media-fade {
  background: linear-gradient(
    180deg,
    rgba(11, 10, 18, 0.34) 0%,
    rgba(23, 21, 37, 0.14) 48%,
    var(--bg-surface-2, #171525) 100%
  );
}

.card-head {
  position: relative;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 22px 0;
}

.status-pill {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 4px 10px;
  border-radius: 999px;
  background: rgba(14, 12, 23, 0.78);
  border: 1px solid rgba(255, 255, 255, 0.1);
  backdrop-filter: blur(6px);
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  color: #e6d5bc;
}

.status-pill.draft,
.status-pill.drafting {
  color: #fda4af;
  border-color: rgba(244, 63, 94, 0.35);
  background: rgba(24, 9, 15, 0.78);
}

.status-pill.completed,
.status-pill.closed,
.status-pill.cancelled {
  color: var(--text-muted);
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
  color: #9e97ae;
}

.admin-link {
  font-size: 11px;
  font-weight: 600;
  background: rgba(14, 12, 23, 0.78);
  border: 1px solid rgba(255, 255, 255, 0.1);
  padding: 4px 10px;
  border-radius: 999px;
  backdrop-filter: blur(6px);
  letter-spacing: 0.06em;
  color: #b4adc4;
  text-decoration: none;
  transition:
    color 0.18s ease,
    border-color 0.18s ease;
}

.admin-link:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.24);
}

/* Clean Lower Body */
.card-body {
  position: relative;
  z-index: 2;
  flex: 1;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 20px;
  padding: 6px 24px 22px;
}

.card-title {
  font-family: var(--title-font);
  font-size: clamp(21px, 1.8vw, 26px);
  font-weight: 600;
  font-variant-numeric: lining-nums;
  line-height: 1.24;
  letter-spacing: -0.02em;
  margin: 0;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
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
  gap: 12px;
  padding-top: 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.09);
}

.meta-inline {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 12.5px;
  color: var(--text-muted, #9d96ae);
  font-variant-numeric: tabular-nums;
}

.editorial-link {
  background: transparent;
  border: 0;
  padding: 0;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.14em;
  text-transform: uppercase;
  text-decoration: none;
  cursor: pointer;
  transition: color 0.18s ease;
}

.editorial-link.primary {
  color: var(--accent-secondary);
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
  color: var(--text-muted);
}

.editorial-link.muted:hover {
  color: var(--text-primary);
}
</style>
