<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { useAppearance } from '@/composables/useAppearance'

interface Snowflake {
  x: number
  y: number
  radius: number
  speedY: number
  driftX: number
  phase: number
  opacity: number
}

const { isWinterMode } = useAppearance()
const canvasRef = ref<HTMLCanvasElement | null>(null)

let rafId: number | null = null
let flakes: Snowflake[] = []
let width = 0
let height = 0

function createFlakes(count: number): Snowflake[] {
  return Array.from({ length: count }, () => ({
    x: Math.random() * width,
    y: Math.random() * height,
    radius: 1.1 + Math.random() * 2.1,
    speedY: 0.32 + Math.random() * 0.65,
    driftX: 0.25 + Math.random() * 0.45,
    phase: Math.random() * Math.PI * 2,
    opacity: 0.2 + Math.random() * 0.34,
  }))
}

function resizeCanvas() {
  const canvas = canvasRef.value
  if (!canvas) return
  const dpr = Math.min(window.devicePixelRatio || 1, 2)
  width = window.innerWidth
  height = window.innerHeight
  canvas.width = Math.floor(width * dpr)
  canvas.height = Math.floor(height * dpr)
  const ctx = canvas.getContext('2d')
  if (ctx) {
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
  }
  const targetCount = width < 768 ? 20 : 34
  if (flakes.length !== targetCount) {
    flakes = createFlakes(targetCount)
  }
}

function stopLoop() {
  if (rafId !== null) {
    cancelAnimationFrame(rafId)
    rafId = null
  }
}

function startLoop() {
  stopLoop()
  const prefersReduced =
    typeof window !== 'undefined' &&
    window.matchMedia &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches

  if (!isWinterMode.value || prefersReduced) return

  resizeCanvas()
  const tick = () => {
    const canvas = canvasRef.value
    if (!canvas || !isWinterMode.value) return
    const ctx = canvas.getContext('2d')
    if (!ctx) return

    ctx.clearRect(0, 0, width, height)

    for (const f of flakes) {
      f.phase += 0.012
      f.y += f.speedY
      f.x += Math.sin(f.phase) * f.driftX

      if (f.y > height + 6) {
        f.y = -6
        f.x = Math.random() * width
      }
      if (f.x > width + 6) f.x = -6
      if (f.x < -6) f.x = width + 6

      ctx.beginPath()
      ctx.arc(f.x, f.y, f.radius, 0, Math.PI * 2)
      ctx.fillStyle = `rgba(224, 242, 254, ${f.opacity.toFixed(3)})`
      ctx.fill()
    }

    rafId = requestAnimationFrame(tick)
  }

  rafId = requestAnimationFrame(tick)
}

function handleVisibilityChange() {
  if (document.hidden) {
    stopLoop()
  } else if (isWinterMode.value) {
    startLoop()
  }
}

watch(isWinterMode, (enabled) => {
  if (enabled) {
    startLoop()
  } else {
    stopLoop()
  }
})

onMounted(() => {
  window.addEventListener('resize', resizeCanvas, { passive: true })
  document.addEventListener('visibilitychange', handleVisibilityChange)
  if (isWinterMode.value) {
    startLoop()
  }
})

onUnmounted(() => {
  stopLoop()
  window.removeEventListener('resize', resizeCanvas)
  document.removeEventListener('visibilitychange', handleVisibilityChange)
})
</script>

<template>
  <canvas
    v-if="isWinterMode"
    ref="canvasRef"
    class="winter-snow-canvas"
    aria-hidden="true"
  ></canvas>
</template>

<style scoped>
.winter-snow-canvas {
  position: fixed;
  inset: 0;
  width: 100vw;
  height: 100vh;
  pointer-events: none;
  z-index: 65;
}
</style>
