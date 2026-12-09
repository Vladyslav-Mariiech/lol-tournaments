<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'

const props = withDefaults(
  defineProps<{
    tournamentId: number
    registrationsCount?: number | null
    isDraftLive?: boolean
    isBracketLive?: boolean
    compact?: boolean
  }>(),
  {
    registrationsCount: null,
    isDraftLive: false,
    isBracketLive: false,
    compact: false,
  },
)

const route = useRoute()
const authStore = useAuthStore()
const workspaceStore = useTournamentWorkspaceStore()
const { t } = useI18n()

const activeSection = computed(() => {
  if (route.name === 'admin-registrations') return 'registrations'
  if (route.name === 'tournament-draft') return 'draft'
  if (route.name === 'tournament-bracket') return 'bracket'
  return 'overview'
})
</script>

<template>
  <nav class="tournament-subnav" :class="{ compact: props.compact }" aria-label="Tournament navigation">
    <router-link to="/tournaments" class="tsn-back">
      <span class="tsn-arrow">←</span>
      <span>{{ t('tournamentNav.allTournaments') }}</span>
    </router-link>

    <span class="tsn-sep" aria-hidden="true"></span>

    <div class="tsn-tabs">
      <router-link
        :to="`/tournaments/${props.tournamentId}`"
        class="tsn-tab"
        @mouseenter="workspaceStore.fetchHub(props.tournamentId)"
        :class="{ active: activeSection === 'overview' }"
      >
        {{ t('tournamentNav.overview') }}
      </router-link>

      <router-link
        v-if="authStore.isAdmin"
        :to="`/admin/tournaments/${props.tournamentId}/registrations`"
        class="tsn-tab"
        @mouseenter="workspaceStore.fetchRegistrations(props.tournamentId)"
        :class="{ active: activeSection === 'registrations' }"
      >
        <span>{{ t('tournamentNav.registrations') }}</span>
        <span
          v-if="typeof props.registrationsCount === 'number'"
          class="tsn-count"
        >
          {{ props.registrationsCount }}
        </span>
      </router-link>

      <router-link
        :to="`/tournaments/${props.tournamentId}/draft`"
        class="tsn-tab"
        @mouseenter="workspaceStore.fetchDraft(props.tournamentId)"
        :class="{ active: activeSection === 'draft' }"
      >
        <span v-if="props.isDraftLive" class="tsn-live-dot" aria-hidden="true"></span>
        <span>{{ t('tournamentNav.draftRoom') }}</span>
      </router-link>

      <router-link
        :to="`/tournaments/${props.tournamentId}/bracket`"
        class="tsn-tab"
        @mouseenter="workspaceStore.fetchBracket(props.tournamentId)"
        :class="{ active: activeSection === 'bracket' }"
      >
        <span v-if="props.isBracketLive" class="tsn-live-dot" aria-hidden="true"></span>
        <span>{{ t('tournamentNav.bracket') }}</span>
      </router-link>
    </div>
  </nav>
</template>

<style scoped>
.tournament-subnav {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 12px;
}

.tournament-subnav.compact {
  margin-bottom: 0;
  gap: 8px;
}

.tsn-back {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border-radius: 7px;
  text-decoration: none;
  font-size: 12px;
  font-weight: 600;
  color: #9892a6;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
  transition: all 0.16s ease;
}

.tsn-back:hover {
  color: #f4f1f8;
  border-color: rgba(216, 195, 165, 0.35);
  background: rgba(255, 255, 255, 0.06);
}

.tsn-arrow {
  color: #d8c3a5;
}

.tsn-sep {
  width: 1px;
  height: 18px;
  background: rgba(255, 255, 255, 0.1);
}

.tsn-tabs {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
  padding: 3px;
  border-radius: 9px;
  background: rgba(12, 11, 19, 0.82);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.tsn-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 11px;
  border-radius: 6px;
  text-decoration: none;
  font-size: 12px;
  font-weight: 600;
  color: #9892a6;
  border: 1px solid transparent;
  transition: all 0.16s ease;
}

.tsn-tab:hover {
  color: #f4f1f8;
  background: rgba(255, 255, 255, 0.04);
}

.tsn-tab.active {
  color: #f4f1f8;
  background: rgba(216, 195, 165, 0.13);
  border-color: rgba(216, 195, 165, 0.35);
  box-shadow: 0 1px 6px rgba(0, 0, 0, 0.25);
}

.tsn-count {
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.08);
  color: #d8c3a5;
}

.tsn-tab.active .tsn-count {
  background: rgba(216, 195, 165, 0.2);
}

.tsn-live-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 7px rgba(52, 211, 153, 0.8);
}
</style>
