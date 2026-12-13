<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { getRoleIconUrl, normalizeRoleKey, ROLE_ORDER } from '@/utils/lolRoles'
import type { DraftTeamSummary } from '@/types/tournament'

const props = defineProps<{
  teams: DraftTeamSummary[]
  draftMode: 'budget' | 'free'
  teamBudget: number | null
  myTeamId?: number | null
  currentUserId?: number | null
}>()

const { t } = useI18n({ useScope: 'global' })

function shortRank(rank: string | null | undefined): string {
  return (rank || 'Unranked').split(' (')[0] ?? 'Unranked'
}

function getSortedMembers(team: DraftTeamSummary) {
  const cap = { ...team.captain, isCaptain: true }
  const rest = team.roster.map((m) => ({ ...m, isCaptain: false }))
  return [cap, ...rest].sort((a, b) => {
    const roleA = normalizeRoleKey((a as { assignedRole?: string }).assignedRole)
    const roleB = normalizeRoleKey((b as { assignedRole?: string }).assignedRole)
    const orderA = roleA ? ROLE_ORDER[roleA] : 99
    const orderB = roleB ? ROLE_ORDER[roleB] : 99
    return orderA - orderB
  })
}
</script>

<template>
  <div class="teams-grid">
    <article
      v-for="team in props.teams"
      :key="team.id"
      class="team-box"
      :class="{ 'my-team-box': props.myTeamId === team.id }"
    >
      <div class="team-box-head">
        <div>
          <span class="seed-tag">{{ t('tournamentHub.teams.seed', { seed: team.seedOrder }) }}</span>
          <h3>{{ team.name }}</h3>
        </div>

        <div class="team-badges">
          <span v-if="props.draftMode === 'budget' && props.teamBudget" class="budget-tag">
            {{
              t('tournamentHub.teams.budgetSpent', {
                spent: team.totalSpent,
                budget: props.teamBudget,
              })
            }}
          </span>
          <span v-if="team.rollValue !== null" class="roll-tag">🎲 {{ team.rollValue }}</span>
        </div>
      </div>

      <ul class="team-roster">
        <li
          v-for="(m, i) in getSortedMembers(team)"
          :key="i"
          class="member-row"
          :class="{
            captain: m.isCaptain,
            'is-me': props.currentUserId === m.userId,
          }"
        >
          <span class="member-left">
            <img
              v-if="normalizeRoleKey((m as { assignedRole?: string }).assignedRole)"
              :src="getRoleIconUrl(normalizeRoleKey((m as { assignedRole?: string }).assignedRole)!)"
              alt=""
              class="member-role-ico"
            />
            <span>{{ m.isCaptain ? `👑 ${m.username}` : m.username }}</span>
          </span>
          <span class="member-rank">{{ shortRank(m.lolRank) }}</span>
        </li>
      </ul>
    </article>
  </div>
</template>

<style scoped>
.teams-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
  gap: 16px;
  padding: 22px 24px;
}

.team-box {
  background: rgba(7, 6, 11, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.08);
  border-radius: 12px;
  padding: 18px;
}

.team-box.my-team-box {
  border-color: rgba(251, 191, 36, 0.65);
  box-shadow: 0 0 24px rgba(245, 158, 11, 0.14);
}

.team-box-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 10px;
  margin-bottom: 14px;
}

.seed-tag {
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.14em;
  color: #d8c3a5;
}

.team-box-head h3 {
  margin: 3px 0 0;
  font-size: 16px;
  color: #f4f1f8;
}

.team-badges {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.budget-tag {
  font-size: 11px;
  font-weight: 600;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.12);
  padding: 2px 7px;
  border-radius: 4px;
}

.roll-tag {
  font-size: 11px;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(147, 51, 234, 0.2);
  color: #d8b4fe;
}

.team-roster {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.member-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.03);
  font-size: 12.5px;
}

.member-left {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  min-width: 0;
}

.member-role-ico {
  width: 14px;
  height: 14px;
  object-fit: contain;
  flex-shrink: 0;
  opacity: 0.9;
}

.member-row.captain {
  background: rgba(245, 158, 11, 0.1);
  border-left: 3px solid #f59e0b;
}

.member-row.is-me {
  outline: 1px solid #d8c3a5;
}

.member-rank {
  color: #9892a6;
}
</style>
