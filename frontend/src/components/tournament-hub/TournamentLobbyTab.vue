<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LobbyParticipant } from '@/types/tournament'

const props = defineProps<{
  participants: LobbyParticipant[]
  currentUserId?: number | null
  searchQuery: string
  onlyCaptains: boolean
}>()

const { t } = useI18n({ useScope: 'global' })

const filteredParticipants = computed(() => {
  const q = props.searchQuery.trim().toLowerCase()
  return props.participants.filter((p) => {
    if (props.onlyCaptains && !p.isCaptainWilling) return false
    if (!q) return true
    return (
      p.user.username.toLowerCase().includes(q) || (p.lolRank ?? '').toLowerCase().includes(q)
    )
  })
})
</script>

<template>
  <div class="lobby-wrap">
    <div v-if="props.participants.length === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.empty') }}
    </div>

    <div v-else-if="filteredParticipants.length === 0" class="empty-lobby">
      {{ t('tournamentHub.lobby.emptyFiltered') }}
    </div>

    <div v-else class="table-scroll">
      <table class="lobby-table">
        <thead>
          <tr>
            <th class="idx-col">{{ t('tournamentHub.lobby.colIndex') }}</th>
            <th>{{ t('tournamentHub.lobby.colPlayer') }}</th>
            <th>{{ t('tournamentHub.lobby.colRank') }}</th>
            <th>{{ t('tournamentHub.lobby.colRole') }}</th>
            <th class="stats-col">{{ t('tournamentHub.lobby.colStats') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="(p, idx) in filteredParticipants"
            :key="p.id"
            :class="{ 'is-me': props.currentUserId === p.user.id }"
          >
            <td class="idx-col">{{ idx + 1 }}</td>
            <td class="player-col">
              <strong>{{ p.user.username }}</strong>
              <span v-if="props.currentUserId === p.user.id" class="me-badge">
                {{ t('tournamentHub.lobby.meBadge') }}
              </span>
            </td>
            <td>
              <span class="rank-pill">{{ p.lolRank || 'Unranked' }}</span>
            </td>
            <td>
              <span v-if="p.isCaptainWilling" class="cap-badge">
                {{ t('tournamentHub.lobby.captainCandidate') }}
              </span>
              <span v-else class="muted-text">
                {{ t('tournamentHub.lobby.regularPlayer') }}
              </span>
            </td>
            <td class="links-col">
              <a
                v-if="p.links.opgg"
                :href="p.links.opgg"
                target="_blank"
                rel="noopener"
                class="ext-link opgg"
              >
                OP.GG
              </a>
              <a
                v-if="p.links.leagueOfGraphs"
                :href="p.links.leagueOfGraphs"
                target="_blank"
                rel="noopener"
                class="ext-link log"
              >
                LoG
              </a>
              <a
                v-if="p.links.dpm"
                :href="p.links.dpm"
                target="_blank"
                rel="noopener"
                class="ext-link dpm"
              >
                DPM
              </a>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

<style scoped>
.table-scroll {
  overflow-x: auto;
}

.lobby-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}

.lobby-table th,
.lobby-table td {
  padding: 13px 22px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.05);
  font-size: 13px;
}

.lobby-table th {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #8b849b;
  background: rgba(7, 6, 11, 0.45);
}

.lobby-table tbody tr {
  transition: background-color 0.15s ease;
}

.lobby-table tbody tr:hover {
  background: rgba(255, 255, 255, 0.025);
}

.lobby-table tbody tr:last-child td {
  border-bottom: 0;
}

.lobby-table tr.is-me {
  background: rgba(216, 195, 165, 0.07);
}

.idx-col {
  color: #8b849b;
  width: 52px;
}

.me-badge {
  margin-left: 8px;
  font-size: 10px;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.18);
  color: #d8c3a5;
}

.rank-pill {
  font-weight: 600;
  color: #d8c3a5;
}

.cap-badge {
  color: #fbbf24;
  font-weight: 600;
  font-size: 12px;
}

.muted-text {
  color: #8b849b;
}

.stats-col {
  text-align: right;
}

.links-col {
  display: flex;
  justify-content: flex-end;
  gap: 6px;
}

.ext-link {
  padding: 3px 8px;
  border-radius: 4px;
  text-decoration: none;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.06em;
  color: #9892a6;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.09);
  transition:
    color 0.15s ease,
    border-color 0.15s ease,
    background-color 0.15s ease;
}

.ext-link.opgg:hover {
  color: #93c5fd;
  border-color: rgba(96, 165, 250, 0.45);
  background: rgba(59, 130, 246, 0.14);
}

.ext-link.log:hover {
  color: #fda4af;
  border-color: rgba(225, 29, 72, 0.45);
  background: rgba(225, 29, 72, 0.14);
}

.ext-link.dpm:hover {
  color: #d8b4fe;
  border-color: rgba(168, 85, 247, 0.45);
  background: rgba(168, 85, 247, 0.14);
}

.empty-lobby {
  padding: 48px 24px;
  text-align: center;
  color: #9892a6;
  font-size: 13.5px;
}
</style>
