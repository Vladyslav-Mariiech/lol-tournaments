<script setup lang="ts">
import { computed, ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useTournamentWorkspaceStore } from '@/stores/tournamentWorkspace'
import { useTopicRealtime } from '@/composables/useTopicRealtime'
import AppHeader from '@/components/AppHeader.vue'
import HeaderCommandPalette from '@/components/header/HeaderCommandPalette.vue'

const route = useRoute()
const workspaceStore = useTournamentWorkspaceStore()
const { locale } = useI18n({ useScope: 'global' })
const paletteRef = ref<InstanceType<typeof HeaderCommandPalette> | null>(null)
const showFooter = computed(() => route.name !== 'champion-drafter-room')

const drafterTournamentNav = computed(() => {
  if (route.name !== 'champion-drafter-room') return null
  const slug = String(route.params.slug || '')
  const tid =
    workspaceStore.activeDrafterTournamentId ??
    workspaceStore.getDrafterTournamentId(slug)
  if (!tid) return null

  const entry = workspaceStore.entries[tid]
  const fromList = workspaceStore.tournamentsList.find((item) => item.id === tid)
  const name =
    entry?.hub?.name ||
    entry?.tournamentMeta?.name ||
    entry?.bracketState?.tournament?.name ||
    fromList?.name ||
    `#${tid}`

  const registrationsCount = Array.isArray(entry?.registrations)
    ? entry.registrations.length
    : (entry?.hub?.registeredTeams ?? null)

  const status = entry?.draftState?.tournament?.status || entry?.hub?.status || fromList?.status

  return {
    id: tid,
    name,
    registrationsCount,
    isDraftLive: status === 'drafting',
    isBracketLive: entry?.bracketState?.bracket?.status === 'active' || status === 'active',
  }
})

function toggleLanguage() {
  const next = locale.value === 'ru' ? 'en' : 'ru'
  locale.value = next
  localStorage.setItem('locale', next)
  document.documentElement.lang = next
}

const { connect: connectTournamentsLive } = useTopicRealtime('/tournaments/events', () => {
  void workspaceStore.fetchTournamentsList(true)
})

onMounted(() => {
  connectTournamentsLive()
  void workspaceStore.fetchTournamentsList()
})
</script>

<template>
  <div class="default-shell">
    <AppHeader :tournament-nav="drafterTournamentNav" @open-palette="paletteRef?.open()" />
    <router-view v-slot="{ Component }">
      <Transition name="view-fade" mode="out-in">
        <component :is="Component" />
      </Transition>
    </router-view>
    <footer v-if="showFooter" class="site-footer">
      <p class="site-footer-legal">
        Nexus Drafts isn't endorsed by Riot Games and doesn't reflect the views or opinions of
        Riot Games or anyone officially involved in producing or managing Riot Games properties.
        Riot Games, and all associated properties are trademarks or registered trademarks of Riot
        Games, Inc.
      </p>
    </footer>
    <HeaderCommandPalette
      ref="paletteRef"
      :tournaments="workspaceStore.tournamentsList"
      @switch-language="toggleLanguage"
    />
  </div>
</template>

<style scoped>
.default-shell {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
  background: var(--bg-deep);
  color: var(--text-primary);
}

.site-footer {
  margin-top: auto;
  padding: 14px 24px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
  background: rgba(5, 6, 10, 0.72);
  text-align: center;
}

.site-footer-legal {
  margin: 0 auto;
  max-width: 920px;
  font-size: 11px;
  line-height: 1.5;
  color: rgba(255, 255, 255, 0.42);
}
</style>
