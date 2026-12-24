<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DrafterSession, DrafterTeamSlot } from '@/types/drafter'

const props = defineProps<{
  open: boolean
  session: DrafterSession
  isBusy: boolean
  defaultName?: string
}>()

const emit = defineEmits<{
  (e: 'claim', payload: { slot: DrafterTeamSlot | 'spectate'; displayName: string }): void
  (e: 'close'): void
}>()

const { t } = useI18n({ useScope: 'global' })

const customName = ref(props.defaultName || '')

const game1 = computed(() => props.session.games[0] ?? null)

const allowedSeats = computed<DrafterTeamSlot[]>(
  () => props.session.allowedSeats ?? ['team1', 'team2'],
)
const canClaimTeam1 = computed(() => allowedSeats.value.includes('team1'))
const canClaimTeam2 = computed(() => allowedSeats.value.includes('team2'))

const team1SideLabel = computed(() => {
  if (!game1.value) return ''
  return game1.value.blueTeam === 'team1'
    ? t('championDrafter.joinModal.blueSide')
    : t('championDrafter.joinModal.redSide')
})

const team2SideLabel = computed(() => {
  if (!game1.value) return ''
  return game1.value.blueTeam === 'team2'
    ? t('championDrafter.joinModal.blueSide')
    : t('championDrafter.joinModal.redSide')
})

function selectSlot(slot: DrafterTeamSlot | 'spectate') {
  emit('claim', { slot, displayName: customName.value.trim() })
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="dj-backdrop" @click.self="emit('close')">
      <div class="dj-modal" role="dialog" aria-modal="true">
        <div class="dj-head">
          <div>
            <h3>{{ t('championDrafter.joinModal.title') }}</h3>
            <p>{{ t('championDrafter.joinModal.subtitle') }}</p>
          </div>
          <button type="button" class="dj-close" @click="emit('close')"><svg width="1em" height="1em" viewBox="0 0 16 16" fill="none" aria-hidden="true" style="display:inline-block;vertical-align:middle"><path d="M3.5 3.5L12.5 12.5M12.5 3.5L3.5 12.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg></button>
        </div>

        <div class="dj-name-row">
          <input
            v-model="customName"
            type="text"
            maxlength="40"
            class="dj-name-input"
            :placeholder="t('championDrafter.joinModal.displayNamePlaceholder')"
          />
        </div>

        <div class="dj-section">
          <span class="dj-section-label">{{ t('championDrafter.joinModal.yourTeam') }}</span>

          <button
            type="button"
            class="dj-seat-card"
            :class="{
              occupied:
                !canClaimTeam1 || (session.seats.team1.occupied && !session.seats.team1.isMe && !session.canManage),
              mine: session.seats.team1.isMe,
            }"
            :disabled="
              isBusy ||
              !canClaimTeam1 ||
              (session.seats.team1.occupied && !session.seats.team1.isMe && !session.canManage)
            "
            @click="selectSlot('team1')"
          >
            <div class="dj-seat-main">
              <strong>{{ session.team1Name }}</strong>
              <span>
                <template v-if="session.seats.team1.isMe">
                  {{ t('championDrafter.joinModal.seatYou') }}
                </template>
                <template v-else-if="!canClaimTeam1">
                  {{ t('championDrafter.joinModal.seatRestricted') }}
                </template>
                <template v-else-if="session.seats.team1.occupied">
                  {{
                    t('championDrafter.joinModal.seatOccupied', {
                      name: session.seats.team1.name || session.team1Name,
                    })
                  }}
                </template>
                <template v-else>
                  {{ t('championDrafter.joinModal.seatOpen') }}
                </template>
              </span>
            </div>
            <span
              class="dj-side-pill"
              :class="game1?.blueTeam === 'team1' ? 'blue' : 'red'"
            >
              {{ team1SideLabel }}
            </span>
          </button>

          <button
            type="button"
            class="dj-seat-card"
            :class="{
              occupied:
                !canClaimTeam2 || (session.seats.team2.occupied && !session.seats.team2.isMe && !session.canManage),
              mine: session.seats.team2.isMe,
            }"
            :disabled="
              isBusy ||
              !canClaimTeam2 ||
              (session.seats.team2.occupied && !session.seats.team2.isMe && !session.canManage)
            "
            @click="selectSlot('team2')"
          >
            <div class="dj-seat-main">
              <strong>{{ session.team2Name }}</strong>
              <span>
                <template v-if="session.seats.team2.isMe">
                  {{ t('championDrafter.joinModal.seatYou') }}
                </template>
                <template v-else-if="!canClaimTeam2">
                  {{ t('championDrafter.joinModal.seatRestricted') }}
                </template>
                <template v-else-if="session.seats.team2.occupied">
                  {{
                    t('championDrafter.joinModal.seatOccupied', {
                      name: session.seats.team2.name || session.team2Name,
                    })
                  }}
                </template>
                <template v-else>
                  {{ t('championDrafter.joinModal.seatOpen') }}
                </template>
              </span>
            </div>
            <span
              class="dj-side-pill"
              :class="game1?.blueTeam === 'team2' ? 'blue' : 'red'"
            >
              {{ team2SideLabel }}
            </span>
          </button>
        </div>

        <div class="dj-section">
          <span class="dj-section-label">{{ t('championDrafter.joinModal.orWatch') }}</span>

          <button
            type="button"
            class="dj-seat-card spectate"
            :class="{ mine: session.myTeam === null }"
            :disabled="isBusy"
            @click="selectSlot('spectate')"
          >
            <div class="dj-seat-main">
              <strong>{{ t('championDrafter.joinModal.spectateTitle') }}</strong>
              <span>{{ t('championDrafter.joinModal.spectateDesc') }}</span>
            </div>
            <span class="dj-radio-dot" :class="{ active: session.myTeam === null }"></span>
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.dj-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: rgba(5, 4, 10, 0.82);
  backdrop-filter: blur(10px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.dj-modal {
  width: 100%;
  max-width: 480px;
  padding: 24px;
  border-radius: 16px;
  background: #13111d;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  box-shadow: 0 28px 70px rgba(0, 0, 0, 0.8);
}

.dj-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 16px;
}

.dj-head h3 {
  margin: 0;
  font-size: 20px;
  color: var(--text-primary);
}

.dj-head p {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--text-muted);
}

.dj-close {
  width: 30px;
  height: 30px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: transparent;
  color: #b7b1c6;
  cursor: pointer;
}

.dj-name-row {
  margin-bottom: 16px;
}

.dj-name-input {
  width: 100%;
  height: 38px;
  padding: 0 12px;
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(8, 7, 13, 0.85);
  color: var(--text-primary);
  font-size: 13px;
  box-sizing: border-box;
}

.dj-name-input:focus {
  outline: none;
  border-color: var(--accent-secondary);
}

.dj-section {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 16px;
}

.dj-section:last-child {
  margin-bottom: 0;
}

.dj-section-label {
  font-size: 11.5px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: #8f899e;
}

.dj-seat-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  width: 100%;
  padding: 13px 15px;
  border-radius: 11px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-primary);
  text-align: left;
  cursor: pointer;
  transition: all 0.16s ease;
}

.dj-seat-card:hover:not(:disabled) {
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  background: rgba(var(--accent-secondary-rgb), 0.07);
}

.dj-seat-card.mine {
  border-color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.11);
}

.dj-seat-card:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.dj-seat-main {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.dj-seat-main strong {
  font-size: 14.5px;
}

.dj-seat-main span {
  font-size: 12px;
  color: var(--text-muted);
}

.dj-side-pill {
  padding: 4px 10px;
  border-radius: 6px;
  font-size: 11px;
  font-weight: 700;
  white-space: nowrap;
}

.dj-side-pill.blue {
  background: rgba(56, 189, 248, 0.16);
  color: #7dd3fc;
  border: 1px solid rgba(56, 189, 248, 0.35);
}

.dj-side-pill.red {
  background: rgba(244, 63, 94, 0.16);
  color: #fda4af;
  border: 1px solid rgba(244, 63, 94, 0.35);
}

.dj-radio-dot {
  width: 14px;
  height: 14px;
  border-radius: 50%;
  border: 2px solid rgba(255, 255, 255, 0.25);
}

.dj-radio-dot.active {
  border-color: var(--accent-secondary);
  background: var(--accent-secondary);
}

/* mobile-responsive: join modal GPU perf */
@media (max-width: 860px) {
  .dj-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(5, 4, 10, 0.92);
  }

  .dj-modal {
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.65);
  }
}

@media (max-width: 640px) {
  .dj-backdrop {
    padding: 12px;
  }

  .dj-modal {
    padding: 18px 16px;
  }
}
</style>
