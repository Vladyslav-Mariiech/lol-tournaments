<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

const props = withDefaults(
  defineProps<{
    avatarUrl?: string | null
    username: string
    tierSlug?: string | null
    lolRank?: string | null
    size?: number
    mode?: 'winged' | 'ring'
    animated?: boolean
  }>(),
  {
    avatarUrl: null,
    tierSlug: 'unranked',
    lolRank: 'Unranked',
    size: 112,
    mode: 'winged',
    animated: true,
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

const ANIMATED_BORDERS = new Set([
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

const MOBILE_ANIM_MQ = '(max-width: 860px)'
const mediaQuery: MediaQueryList | null =
  typeof window !== 'undefined' && typeof window.matchMedia === 'function'
    ? window.matchMedia(MOBILE_ANIM_MQ)
    : null
const isCompactViewport = ref(mediaQuery ? mediaQuery.matches : false)

function handleViewportChange(event: MediaQueryListEvent) {
  isCompactViewport.value = event.matches
}

onMounted(() => {
  if (!mediaQuery) return
  isCompactViewport.value = mediaQuery.matches
  mediaQuery.addEventListener('change', handleViewportChange)
})

onBeforeUnmount(() => {
  mediaQuery?.removeEventListener('change', handleViewportChange)
})

const animVideoSrc = computed(() =>
  !isCompactViewport.value &&
  props.mode === 'winged' &&
  props.animated &&
  ANIMATED_BORDERS.has(normalizedSlug.value)
    ? `/ranked/borders-anim/${normalizedSlug.value}.webm`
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

    <!-- Основная металлическая рамка -->
    <img v-if="borderSrc" :src="borderSrc" alt="" class="border-overlay" aria-hidden="true" />

    <!-- Оригинальная анимация энергии крыльев из клиента LoL -->
    <video
      v-if="animVideoSrc"
      :key="animVideoSrc"
      :src="animVideoSrc"
      class="border-magic-video"
      autoplay
      loop
      muted
      playsinline
      aria-hidden="true"
    />
  </div>
</template>

<style scoped>
.ranked-avatar {
  --ring-color: rgba(var(--accent-secondary-rgb), 0.45);
  --ring-glow: rgba(var(--accent-secondary-rgb), 0.2);

  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.tier-challenger {
  --ring-color: #38bdf8;
  --ring-glow: rgba(251, 191, 36, 0.4);
}
.tier-grandmaster {
  --ring-color: #ef4444;
  --ring-glow: rgba(239, 68, 68, 0.4);
}
.tier-master {
  --ring-color: #c084fc;
  --ring-glow: rgba(192, 132, 252, 0.4);
}
.tier-diamond {
  --ring-color: #38bdf8;
  --ring-glow: rgba(56, 189, 248, 0.35);
}
.tier-emerald {
  --ring-color: #10b981;
  --ring-glow: rgba(16, 185, 129, 0.35);
}
.tier-platinum {
  --ring-color: #2dd4bf;
}
.tier-gold {
  --ring-color: #eab308;
}

.avatar-img,
.avatar-fallback {
  position: absolute;
  border-radius: 50%;
  object-fit: cover;
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1;
}

.in-frame {
  width: 42.5%;
  height: 42.5%;
  top: 64.5%;
  left: 50%;
  transform: translate(-50%, -50%);
}

.full-circle {
  width: 100%;
  height: 100%;
  top: 0;
  left: 0;
  border: 2px solid var(--ring-color);
  box-shadow: 0 0 10px var(--ring-glow);
}

.avatar-fallback {
  background: radial-gradient(circle at 30% 30%, #26203d, #110e1c);
  color: var(--accent-secondary);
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
  z-index: 3;
}

.border-magic-video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: contain;
  transform: scale(1.56) translateY(2%);
  mix-blend-mode: screen;
  opacity: 0.52;
  filter: saturate(0.85);
  pointer-events: none;
  user-select: none;
  z-index: 2;
}

</style>
