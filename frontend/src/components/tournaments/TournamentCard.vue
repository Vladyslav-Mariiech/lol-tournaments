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

function openHub() {
  void router.push(`/tournaments/${props.tournament.id}`)
}
</script>

<template>
  <article
    class="surface-card"
    :class="{ 'is-live': isDraftLive }"
    role="link"
    tabindex="0"
    @click="openHub"
    @keydown.enter="openHub"
  >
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
        <span>{{ tournament.registeredTeams ?? 0 }} / {{ tournament.maxTeams }}</span>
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
.surface-card {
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
  letter-spacing: 0.08em;
  color: #6e687d;
  text-decoration: none;
  transition: color 0.18s ease;
}

.admin-link:hover {
  color: #f4f1f8;
}

.card-title {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: clamp(32px, 2.6vw, 42px);
  font-weight: 400;
  line-height: 1.08;
  letter-spacing: -0.01em;
  margin: 0;
  color: #f4f1f8;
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
  gap: 10px;
  font-size: 13px;
  color: #7d778c;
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
  color: #8b849b;
}

.editorial-link.muted:hover {
  color: #f4f1f8;
}
</style>
