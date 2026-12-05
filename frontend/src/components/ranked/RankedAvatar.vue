<script setup lang="ts">
import { computed } from 'vue'

const props = withDefaults(
  defineProps<{
    avatarUrl?: string | null
    username: string
    tierSlug?: string | null
    lolRank?: string | null
    size?: number
    mode?: 'winged' | 'ring'
  }>(),
  {
    avatarUrl: null,
    tierSlug: 'unranked',
    lolRank: 'Unranked',
    size: 112,
    mode: 'winged',
  },
)

const VALID_BORDERS = new Set([
  'iron',
  'bronze',
  'silver',
  'gold',
  'platinum',
  'emerald',
  'diamond',
  'master',
  'grandmaster',
  'challenger',
])

const normalizedSlug = computed(() => (props.tierSlug || 'unranked').toLowerCase())

const borderSrc = computed(() =>
  props.mode === 'winged' && VALID_BORDERS.has(normalizedSlug.value)
    ? `/ranked/borders/${normalizedSlug.value}.png`
    : null,
)

const boxSize = computed(() =>
  props.mode === 'winged' ? Math.round(props.size * 1.55) : props.size,
)

const initial = computed(() => {
  const clean = props.username.replace(/^Team\s+/i, '').trim()
  return (clean[0] || '?').toUpperCase()
})
</script>

<template>
  <div
    class="ranked-avatar"
    :class="[`mode-${mode}`, `tier-${normalizedSlug}`]"
    :style="{ width: `${boxSize}px`, height: `${boxSize}px` }"
    :title="`${username} • ${lolRank || 'Unranked'}`"
  >
    <img
      v-if="avatarUrl"
      :src="avatarUrl"
      :alt="username"
      class="avatar-img"
      :class="borderSrc ? 'in-frame' : 'full-circle'"
    />
    <div
      v-else
      class="avatar-fallback"
      :class="borderSrc ? 'in-frame' : 'full-circle'"
      :style="{
        fontSize: `${Math.max(12, Math.round(borderSrc ? boxSize * 0.22 : boxSize * 0.42))}px`,
      }"
    >
      {{ initial }}
    </div>

    <img v-if="borderSrc" :src="borderSrc" alt="" class="border-overlay" aria-hidden="true" />
  </div>
</template>

<style scoped>
.ranked-avatar {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.avatar-img,
.avatar-fallback {
  position: absolute;
  border-radius: 50%;
  object-fit: cover;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* Посадка крупного фото ровно в металлическое кольцо рамки LoL */
.in-frame {
  width: 42.5%;
  height: 42.5%;
  top: 64.5%;
  left: 50%;
  transform: translate(-50%, -50%);
}

/* Полноразмерный круг для компактных строк и Unranked */
.full-circle {
  width: 100%;
  height: 100%;
  top: 0;
  left: 0;
  border: 2px solid rgba(216, 195, 165, 0.45);
}

.tier-challenger .full-circle,
.tier-grandmaster .full-circle {
  border-color: #fbbf24;
  box-shadow: 0 0 10px rgba(251, 191, 36, 0.35);
}
.tier-master .full-circle {
  border-color: #c084fc;
  box-shadow: 0 0 10px rgba(192, 132, 252, 0.35);
}
.tier-diamond .full-circle {
  border-color: #38bdf8;
  box-shadow: 0 0 10px rgba(56, 189, 248, 0.3);
}
.tier-emerald .full-circle {
  border-color: #10b981;
  box-shadow: 0 0 10px rgba(16, 185, 129, 0.3);
}
.tier-platinum .full-circle {
  border-color: #2dd4bf;
}
.tier-gold .full-circle {
  border-color: #eab308;
}

.avatar-fallback {
  background: radial-gradient(circle at 30% 30%, #26203d, #110e1c);
  color: #d8c3a5;
  font-weight: 700;
}

.border-overlay {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: contain;
  transform: scale(1.62);
  pointer-events: none;
  user-select: none;
}
</style>
