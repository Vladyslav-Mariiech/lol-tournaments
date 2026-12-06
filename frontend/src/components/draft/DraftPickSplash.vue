<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import PlayerLobbyBanner from '@/components/ranked/PlayerLobbyBanner.vue'
import type { TimelinePick } from '@/types/draft.ts'

const props = defineProps<{
  picks: TimelinePick[]
}>()

const emit = defineEmits<{
  (e: 'new-pick'): void
}>()

const { t } = useI18n()

const activeSplash = ref<TimelinePick | null>(null)
const lastSeenPickId = ref<number | null>(null)
const hasInitialized = ref(false)
let hideTimer: number | null = null

watch(
  () => props.picks,
  (newPicks) => {
    const completed = newPicks.filter((p) => p.pickedPlayer !== null)
    const latest = completed.length > 0 ? completed[completed.length - 1] : null

    if (!hasInitialized.value) {
      hasInitialized.value = true
      lastSeenPickId.value = latest ? latest.id : null
      return
    }

    if (latest && latest.id !== lastSeenPickId.value) {
      lastSeenPickId.value = latest.id
      activeSplash.value = latest
      emit('new-pick')

      if (hideTimer !== null) window.clearTimeout(hideTimer)
      hideTimer = window.setTimeout(() => {
        activeSplash.value = null
      }, 2600)
    }
  },
  { deep: true, immediate: true },
)

function dismiss() {
  activeSplash.value = null
  if (hideTimer !== null) window.clearTimeout(hideTimer)
}
</script>

<template>
  <Transition name="broadcast-splash">
    <div v-if="activeSplash && activeSplash.pickedPlayer" class="splash-backdrop" @click="dismiss">
      <div class="splash-card" @click.stop>
        <div class="splash-kicker">
          {{
            t('draft.splash.kicker', {
              pick: activeSplash.pickNumber,
              round: activeSplash.roundNumber,
            })
          }}
        </div>
        <div class="splash-team">
          {{ t('draft.splash.pickingTeam', { team: activeSplash.teamName }) }}
        </div>

        <div class="splash-banner-slot">
          <PlayerLobbyBanner
            :player="activeSplash.pickedPlayer"
            :badge-label="t('draft.splash.badgeLabel', { round: activeSplash.roundNumber })"
            :cost="activeSplash.pickedPlayer.cost"
          />
        </div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.splash-backdrop {
  position: fixed;
  inset: 0;
  z-index: 90;
  background: radial-gradient(circle at 50% 45%, rgba(225, 29, 72, 0.22), rgba(7, 6, 11, 0.78));
  backdrop-filter: blur(4px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.splash-card {
  width: min(380px, 94vw);
  background: rgba(14, 12, 23, 0.96);
  border: 1px solid rgba(216, 195, 165, 0.55);
  border-radius: 16px;
  padding: 22px 24px 26px;
  text-align: center;
  box-shadow:
    0 0 50px rgba(225, 29, 72, 0.35),
    0 24px 60px rgba(0, 0, 0, 0.9);
}

.splash-kicker {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.2em;
  color: #fb7185;
  margin-bottom: 4px;
}

.splash-team {
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 28px;
  font-weight: 600;
  color: #f4f1f8;
  margin-bottom: 14px;
}

.splash-banner-slot {
  width: 260px;
  margin: 0 auto;
}

.broadcast-splash-enter-active {
  transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
}
.broadcast-splash-leave-active {
  transition: all 0.25s ease-in;
}
.broadcast-splash-enter-from,
.broadcast-splash-leave-to {
  opacity: 0;
  transform: scale(0.92) translateY(10px);
}
</style>
