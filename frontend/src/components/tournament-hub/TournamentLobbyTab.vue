<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { LobbyParticipant } from '@/types/tournament'

const props = defineProps<{
  participants: LobbyParticipant[]
  currentUserId?: number | null
}>()

const { t } = useI18n({ useScope: 'global' })

const searchFilter = ref('')
const onlyCaptains = ref(false)

const filteredParticipants = computed(() => {
  const q = searchFilter.value.trim().toLowerCase()
  return props.participants.filter((p) => {
    if (onlyCaptains.value && !p.isCaptainWilling) return false
    if (!q) return true
    return (
      p.user.username.toLowerCase().includes(q) || (p.lolRank ?? '').toLowerCase().includes(q)
    )
  })
})
</script>

<template>
  <div class="lobby-section">
    <div class="lobby-toolbar">
      <input
        v-model="searchFilter"
        type="text"
        class="search-box"
        :placeholder="t('tournamentHub.lobby.searchPlaceholder')"
      />

      <button
        type="button"
        class="filter-toggle"
        :class="{ active: onlyCaptains }"
        @click="onlyCaptains = !onlyCaptains"
      >
        ★ {{ t('tournamentHub.lobby.onlyCaptains') }}
      </button>
    </div>

    <div class="lobby-table-wrap">
      <div v-if="props.participants.length === 0" class="empty-lobby">
        {{ t('tournamentHub.lobby.empty') }}
      </div>

      <div v-else-if="filteredParticipants.length === 0" class="empty-lobby">
        {{ t('tournamentHub.lobby.emptyFiltered') }}
      </div>

      <table v-else class="lobby-table">
        <thead>
          <tr>
            <th>{{ t('tournamentHub.lobby.colIndex') }}</th>
            <th>{{ t('tournamentHub.lobby.colPlayer') }}</th>
            <th>{{ t('tournamentHub.lobby.colRank') }}</th>
            <th>{{ t('tournamentHub.lobby.colRole') }}</th>
            <th>{{ t('tournamentHub.lobby.colStats') }}</th>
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
.lobby-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 12px;
}

.search-box {
  background: rgba(10, 9, 18, 0.9);
  border: 1px solid rgba(255, 255, 255, 0.14);
  color: #f4f1f8;
  padding: 9px 14px;
  border-radius: 8px;
  font-size: 13px;
  min-width: 260px;
  flex: 1;
  max-width: 380px;
}

.filter-toggle {
  background: rgba(14, 12, 22, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #9892a6;
  padding: 8px 14px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.filter-toggle.active {
  background: rgba(245, 158, 11, 0.15);
  border-color: rgba(245, 158, 11, 0.45);
  color: #fbbf24;
}

.lobby-table-wrap {
  background: rgba(14, 12, 22, 0.88);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  overflow-x: auto;
}

.lobby-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}

.lobby-table th,
.lobby-table td {
  padding: 13px 16px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 13px;
}

.lobby-table th {
  font-size: 10px;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: #9892a6;
  background: rgba(7, 6, 11, 0.6);
}

.lobby-table tr.is-me {
  background: rgba(216, 195, 165, 0.08);
}

.idx-col {
  color: #9892a6;
  width: 44px;
}

.me-badge {
  margin-left: 8px;
  font-size: 10px;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(216, 195, 165, 0.2);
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
  color: #9892a6;
}

.links-col {
  display: flex;
  gap: 6px;
}

.ext-link {
  padding: 3px 8px;
  border-radius: 4px;
  text-decoration: none;
  font-size: 10px;
  font-weight: 700;
  color: #fff;
}

.ext-link.opgg {
  background: rgba(83, 131, 232, 0.78);
}

.ext-link.log {
  background: rgba(225, 29, 72, 0.78);
}

.ext-link.dpm {
  background: rgba(147, 51, 234, 0.78);
}

.empty-lobby {
  padding: 40px 20px;
  text-align: center;
  color: #9892a6;
}
</style>
