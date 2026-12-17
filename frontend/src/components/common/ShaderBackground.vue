<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import {
  buildCssGradientFallback,
  hexToRgbVec3,
  type ProfileShaderConfig,
  type ProfileShaderQuality,
  type ProfileShaderVariant,
} from '@/utils/profileShader'

const props = withDefaults(
  defineProps<{
    config: ProfileShaderConfig
    previewFull?: boolean
  }>(),
  {
    previewFull: false,
  },
)

const containerRef = ref<HTMLDivElement | null>(null)
const canvasRef = ref<HTMLCanvasElement | null>(null)
const useFallback = ref(false)

const fallbackStyle = computed(() => {
  if (!props.config.enabled) return {}
  return {
    background: buildCssGradientFallback(props.config.colors, props.config.intensity),
  }
})

const VERTEX_SHADER = `
attribute vec2 a_pos;
varying vec2 v_uv;
void main() {
  v_uv = a_pos * 0.5 + 0.5;
  gl_Position = vec4(a_pos, 0.0, 1.0);
}
`

const COMMON_GLSL = `
precision highp float;
varying vec2 v_uv;
uniform vec2 u_resolution;
uniform float u_time;
uniform float u_intensity;
uniform vec3 u_c0;
uniform vec3 u_c1;
uniform vec3 u_c2;
uniform vec3 u_c3;

float hash21(vec2 p) {
  p = fract(p * vec2(123.34, 456.21));
  p += dot(p, p + 45.32);
  return fract(p.x * p.y);
}

float vnoise(vec2 p) {
  vec2 i = floor(p);
  vec2 f = fract(p);
  vec2 u = f * f * (3.0 - 2.0 * f);
  float a = hash21(i);
  float b = hash21(i + vec2(1.0, 0.0));
  float c = hash21(i + vec2(0.0, 1.0));
  float d = hash21(i + vec2(1.0, 1.0));
  return mix(mix(a, b, u.x), mix(c, d, u.x), u.y);
}

float fbm(vec2 p) {
  float v = 0.0;
  float a = 0.5;
  mat2 rot = mat2(0.80, 0.60, -0.60, 0.80);
  for (int i = 0; i < 4; i++) {
    v += a * vnoise(p);
    p = rot * p * 2.03 + vec2(1.7, 9.2);
    a *= 0.5;
  }
  return v;
}

vec3 ramp4(float y) {
  y = clamp(y, 0.0, 1.0);
  vec3 col = mix(u_c0, u_c1, smoothstep(0.06, 0.34, y));
  col = mix(col, u_c2, smoothstep(0.36, 0.64, y));
  col = mix(col, u_c3, smoothstep(0.66, 0.94, y));
  return col;
}

float grain(vec2 uv) {
  return (hash21(uv * u_resolution + fract(u_time) * 71.0) - 0.5) * 0.014;
}
`

const FRAGMENT_SHADERS: Record<ProfileShaderVariant, string> = {
  liquid: `${COMMON_GLSL}
void main() {
  float aspect = min(u_resolution.x / max(u_resolution.y, 1.0), 2.2);
  vec2 p = vec2((v_uv.x - 0.5) * aspect, v_uv.y);
  float t = u_time;

  float n1 = fbm(vec2(p.x * 1.65 + t * 0.14, p.y * 1.25 - t * 0.09));
  float n2 = fbm(vec2(p.x * 2.9 - t * 0.11 + n1 * 1.45, p.y * 2.1 + t * 0.16 + n1 * 0.85));
  float lobes = sin(p.x * 3.1 + n1 * 4.2 + t * 0.45) * 0.085
              + cos(p.x * 5.3 - n2 * 3.4 - t * 0.35) * 0.045;

  float eddy = fbm(vec2(p.x * 3.4 + n2 * 1.6, p.y * 2.8 - t * 0.18));
  float ring = sin((eddy - 0.5) * 18.0) * 0.5 + 0.5;
  float ringMask = smoothstep(0.05, 0.25, v_uv.y) * (1.0 - smoothstep(0.45, 0.72, v_uv.y));

  float y = v_uv.y + (n1 - 0.5) * 0.34 + (n2 - 0.5) * 0.24 + lobes;
  vec3 col = ramp4(y);

  float ridge = smoothstep(0.35, 0.85, n2);
  col += (ridge - 0.45) * 0.08 * mix(u_c2, u_c3, smoothstep(0.35, 0.85, y));
  col = mix(col, col * (0.78 + 0.38 * ring), ringMask * 0.42);

  col = col * u_intensity + vec3(grain(v_uv));
  gl_FragColor = vec4(clamp(col, 0.0, 1.0), 1.0);
}
`,
  silk: `${COMMON_GLSL}
void main() {
  float aspect = min(u_resolution.x / max(u_resolution.y, 1.0), 2.2);
  vec2 p = vec2((v_uv.x - 0.5) * aspect, v_uv.y - 0.5) * 1.9;
  float t = u_time * 0.22;

  vec2 q = vec2(
    fbm(p + t * vec2(0.35, -0.2)),
    fbm(p + vec2(5.2, 1.3) + t * vec2(-0.25, 0.3))
  );
  vec2 r = vec2(
    fbm(p + 2.8 * q + vec2(1.7, 9.2) + 0.15 * t),
    fbm(p + 2.8 * q + vec2(8.3, 2.8) - 0.12 * t)
  );
  float f = fbm(p + 2.4 * r);

  float blend = clamp(f * 0.72 + length(q) * 0.26 + (v_uv.y - 0.5) * 0.28, 0.0, 1.0);
  vec3 col = ramp4(blend);

  float silkSpec = smoothstep(0.58, 0.96, dot(r, vec2(0.65, 0.75)));
  col = mix(col, mix(u_c2, u_c3, 0.6), silkSpec * 0.28);
  col *= 0.82 + 0.28 * f;

  col = col * u_intensity + vec3(grain(v_uv));
  gl_FragColor = vec4(clamp(col, 0.0, 1.0), 1.0);
}
`,
  aurora: `${COMMON_GLSL}
void main() {
  float aspect = min(u_resolution.x / max(u_resolution.y, 1.0), 2.2);
  vec2 uv = v_uv;
  vec2 p = vec2((uv.x - 0.5) * aspect, uv.y);
  float t = u_time * 0.42;

  vec3 col = u_c0 * 0.72;
  float wave1 = sin(p.x * 2.4 + t * 0.7 + fbm(vec2(p.x * 1.1, t * 0.2)) * 2.8) * 0.12 + 0.44;
  float wave2 = cos(p.x * 1.9 - t * 0.55 + fbm(vec2(p.x * 1.4 + 4.0, t * 0.18)) * 2.6) * 0.14 + 0.58;
  float wave3 = sin(p.x * 3.1 + t * 0.4 + fbm(vec2(p.x * 0.9 + 9.0, -t * 0.16)) * 2.4) * 0.11 + 0.74;

  float streak = 0.65 + 0.35 * fbm(vec2(p.x * 6.5 + t * 0.3, uv.y * 0.9));

  float d1 = (uv.y - wave1) * 4.4;
  float d2 = (uv.y - wave2) * 3.9;
  float d3 = (uv.y - wave3) * 4.8;

  float band1 = exp(-d1 * d1) * smoothstep(0.0, 0.35, uv.y);
  float band2 = exp(-d2 * d2);
  float band3 = exp(-d3 * d3) * (0.45 + 0.55 * streak);

  col += u_c1 * band1 * 0.78 * streak;
  col += u_c2 * band2 * 0.68 * (0.7 + 0.3 * streak);
  col += u_c3 * band3 * 0.55;

  col = mix(u_c0 * 0.85, col, smoothstep(0.02, 0.32, uv.y));
  col = col * u_intensity + vec3(grain(uv));
  gl_FragColor = vec4(clamp(col, 0.0, 1.0), 1.0);
}
`,
  caustics: `${COMMON_GLSL}
vec2 hash22(vec2 p) {
  p = vec2(dot(p, vec2(127.1, 311.7)), dot(p, vec2(269.5, 183.3)));
  return fract(sin(p) * 43758.5453123);
}

void main() {
  float aspect = min(u_resolution.x / max(u_resolution.y, 1.0), 2.2);
  vec2 p = vec2((v_uv.x - 0.5) * aspect, v_uv.y) * 3.1;
  float t = u_time * 0.55;

  p += vec2(sin(p.y * 0.9 + t * 0.4), cos(p.x * 0.8 - t * 0.35)) * 0.25;

  vec2 n = floor(p);
  vec2 f = fract(p);

  float d1 = 8.0;
  float d2 = 8.0;
  float cellHue = 0.0;
  for (int j = -1; j <= 1; j++) {
    for (int i = -1; i <= 1; i++) {
      vec2 g = vec2(float(i), float(j));
      vec2 o = hash22(n + g);
      vec2 pos = g + 0.5 + 0.42 * sin(t + 6.28318 * o) - f;
      float d = dot(pos, pos);
      if (d < d1) {
        d2 = d1;
        d1 = d;
        cellHue = o.x;
      } else if (d < d2) {
        d2 = d;
      }
    }
  }

  float f1 = sqrt(d1);
  float f2 = sqrt(d2);
  float edge = exp(-(f2 - f1) * 7.5);
  float dome = smoothstep(0.0, 0.95, f1);

  float rampT = clamp(v_uv.y * 0.62 + cellHue * 0.26 + edge * 0.22 - dome * 0.14, 0.0, 1.0);
  vec3 col = ramp4(rampT);
  col += mix(u_c2, u_c3, v_uv.y) * edge * 0.34;
  col *= 0.86 - 0.18 * dome;

  col = col * u_intensity + vec3(grain(v_uv));
  gl_FragColor = vec4(clamp(col, 0.0, 1.0), 1.0);
}
`,
}

interface UniformSet {
  resolution: WebGLUniformLocation | null
  time: WebGLUniformLocation | null
  intensity: WebGLUniformLocation | null
  c0: WebGLUniformLocation | null
  c1: WebGLUniformLocation | null
  c2: WebGLUniformLocation | null
  c3: WebGLUniformLocation | null
}

let gl: WebGLRenderingContext | null = null
let program: WebGLProgram | null = null
let buffer: WebGLBuffer | null = null
let uniforms: UniformSet | null = null
let activeVariant: ProfileShaderVariant | null = null

let rafId: number | null = null
let lastDrawMs = 0
let elapsed = 0
let isVisible = true
let isTabVisible = true
let prefersReducedMotion = false

// Адаптивная подстройка внутреннего разрешения
let adaptiveFactor = 1.0
let sampleCount = 0
let sampleSumMs = 0
let fastStreak = 0

let resizeObserver: ResizeObserver | null = null
let intersectionObserver: IntersectionObserver | null = null
let motionQuery: MediaQueryList | null = null

function getBaseScale(quality: ProfileShaderQuality): number {
  if (quality === 'high') return 0.65
  if (quality === 'eco') return 0.35
  return 0.48
}

function getTargetFps(quality: ProfileShaderQuality): number {
  if (quality === 'high') return 60
  if (quality === 'eco') return 20
  return 30
}

function compileShader(
  ctx: WebGLRenderingContext,
  type: number,
  source: string,
): WebGLShader | null {
  const shader = ctx.createShader(type)
  if (!shader) return null
  ctx.shaderSource(shader, source)
  ctx.compileShader(shader)
  if (!ctx.getShaderParameter(shader, ctx.COMPILE_STATUS)) {
    console.warn('[ShaderBackground] compile error:', ctx.getShaderInfoLog(shader))
    ctx.deleteShader(shader)
    return null
  }
  return shader
}

function buildProgram(variant: ProfileShaderVariant): boolean {
  if (!gl) return false

  const vs = compileShader(gl, gl.VERTEX_SHADER, VERTEX_SHADER)
  const fs = compileShader(gl, gl.FRAGMENT_SHADER, FRAGMENT_SHADERS[variant])
  if (!vs || !fs) {
    if (vs) gl.deleteShader(vs)
    if (fs) gl.deleteShader(fs)
    return false
  }

  const nextProgram = gl.createProgram()
  if (!nextProgram) {
    gl.deleteShader(vs)
    gl.deleteShader(fs)
    return false
  }

  gl.attachShader(nextProgram, vs)
  gl.attachShader(nextProgram, fs)
  gl.linkProgram(nextProgram)
  gl.deleteShader(vs)
  gl.deleteShader(fs)

  if (!gl.getProgramParameter(nextProgram, gl.LINK_STATUS)) {
    console.warn('[ShaderBackground] link error:', gl.getProgramInfoLog(nextProgram))
    gl.deleteProgram(nextProgram)
    return false
  }

  if (program) {
    gl.deleteProgram(program)
  }

  program = nextProgram
  activeVariant = variant
  gl.useProgram(program)

  const posLoc = gl.getAttribLocation(program, 'a_pos')
  if (buffer) {
    gl.bindBuffer(gl.ARRAY_BUFFER, buffer)
    gl.enableVertexAttribArray(posLoc)
    gl.vertexAttribPointer(posLoc, 2, gl.FLOAT, false, 0, 0)
  }

  uniforms = {
    resolution: gl.getUniformLocation(program, 'u_resolution'),
    time: gl.getUniformLocation(program, 'u_time'),
    intensity: gl.getUniformLocation(program, 'u_intensity'),
    c0: gl.getUniformLocation(program, 'u_c0'),
    c1: gl.getUniformLocation(program, 'u_c1'),
    c2: gl.getUniformLocation(program, 'u_c2'),
    c3: gl.getUniformLocation(program, 'u_c3'),
  }
  return true
}

function resizeCanvas() {
  if (!gl || !containerRef.value || !canvasRef.value) return
  const rect = containerRef.value.getBoundingClientRect()
  const scale = Math.max(0.35, getBaseScale(props.config.quality) * adaptiveFactor)
  const nextW = Math.max(1, Math.round(rect.width * scale))
  const nextH = Math.max(1, Math.round(rect.height * scale))
  if (canvasRef.value.width !== nextW || canvasRef.value.height !== nextH) {
    canvasRef.value.width = nextW
    canvasRef.value.height = nextH
    gl.viewport(0, 0, nextW, nextH)
  }
}

function drawFrame() {
  if (!gl || !program || !uniforms || !canvasRef.value) return
  const c0 = hexToRgbVec3(props.config.colors[0])
  const c1 = hexToRgbVec3(props.config.colors[1])
  const c2 = hexToRgbVec3(props.config.colors[2])
  const c3 = hexToRgbVec3(props.config.colors[3])

  gl.uniform2f(uniforms.resolution, canvasRef.value.width, canvasRef.value.height)
  gl.uniform1f(uniforms.time, elapsed)
  gl.uniform1f(uniforms.intensity, props.config.intensity)
  gl.uniform3f(uniforms.c0, c0[0], c0[1], c0[2])
  gl.uniform3f(uniforms.c1, c1[0], c1[1], c1[2])
  gl.uniform3f(uniforms.c2, c2[0], c2[1], c2[2])
  gl.uniform3f(uniforms.c3, c3[0], c3[1], c3[2])
  gl.drawArrays(gl.TRIANGLES, 0, 3)
}

function stopLoop() {
  if (rafId !== null) {
    cancelAnimationFrame(rafId)
    rafId = null
  }
}

function canAnimate(): boolean {
  return (
    props.config.enabled &&
    !useFallback.value &&
    gl !== null &&
    isVisible &&
    isTabVisible &&
    !prefersReducedMotion &&
    props.config.speed > 0.001
  )
}

function tick(now: number) {
  if (!canAnimate()) {
    rafId = null
    return
  }

  const targetInterval = 1000 / getTargetFps(props.config.quality)
  const frameInterval = lastDrawMs > 0 ? now - lastDrawMs : targetInterval

  // Ограничиваем частоту кадров с небольшим допуском под джиттер rAF
  if (lastDrawMs > 0 && frameInterval < targetInterval - 2) {
    rafId = requestAnimationFrame(tick)
    return
  }

  lastDrawMs = now
  const stepMs = Math.min(frameInterval, 100)
  elapsed += (stepMs / 1000) * props.config.speed
  drawFrame()

  // Адаптивное масштабирование разрешения при просадках (кроме eco)
  if (props.config.quality !== 'eco' && frameInterval < 120) {
    sampleCount++
    sampleSumMs += frameInterval
    if (sampleCount >= 20) {
      const avg = sampleSumMs / sampleCount
      sampleCount = 0
      sampleSumMs = 0
      if (avg > targetInterval + 10 && adaptiveFactor > 0.56) {
        adaptiveFactor = Math.max(0.55, adaptiveFactor * 0.85)
        fastStreak = 0
        resizeCanvas()
      } else if (avg < targetInterval + 4 && adaptiveFactor < 1.0) {
        fastStreak++
        if (fastStreak >= 3) {
          adaptiveFactor = Math.min(1.0, adaptiveFactor + 0.08)
          fastStreak = 0
          resizeCanvas()
        }
      } else {
        fastStreak = 0
      }
    }
  }

  rafId = requestAnimationFrame(tick)
}

function syncLoop() {
  stopLoop()
  if (!props.config.enabled || useFallback.value || !gl) return
  resizeCanvas()
  drawFrame()
  if (canAnimate()) {
    lastDrawMs = performance.now()
    rafId = requestAnimationFrame(tick)
  }
}

function initGL() {
  if (!props.config.enabled || !canvasRef.value) return
  if (gl && activeVariant === props.config.variant) {
    syncLoop()
    return
  }

  if (!gl) {
    const ctx = canvasRef.value.getContext('webgl', {
      alpha: false,
      antialias: false,
      depth: false,
      stencil: false,
      preserveDrawingBuffer: false,
      powerPreference: 'default',
    })
    if (!ctx) {
      useFallback.value = true
      return
    }
    gl = ctx
    buffer = gl.createBuffer()
    gl.bindBuffer(gl.ARRAY_BUFFER, buffer)
    // Один треугольник, перекрывающий весь экран без диагонального шва
    gl.bufferData(
      gl.ARRAY_BUFFER,
      new Float32Array([-1, -1, 3, -1, -1, 3]),
      gl.STATIC_DRAW,
    )
  }

  if (!buildProgram(props.config.variant)) {
    useFallback.value = true
    return
  }

  useFallback.value = false
  syncLoop()
}

function disposeGL(releaseContext: boolean) {
  stopLoop()
  if (gl) {
    if (program) {
      gl.deleteProgram(program)
      program = null
    }
    if (buffer) {
      gl.deleteBuffer(buffer)
      buffer = null
    }
    if (releaseContext) {
      const ext = gl.getExtension('WEBGL_lose_context')
      ext?.loseContext()
    }
    gl = null
    uniforms = null
    activeVariant = null
  }
}

function onContextLost(e: Event) {
  e.preventDefault()
  stopLoop()
  useFallback.value = true
}

function onContextRestored() {
  useFallback.value = false
  gl = null
  activeVariant = null
  initGL()
}

function onVisibilityChange() {
  isTabVisible = document.visibilityState === 'visible'
  if (isTabVisible) {
    syncLoop()
  } else {
    stopLoop()
  }
}

function onMotionChange(e: MediaQueryListEvent) {
  prefersReducedMotion = e.matches
  syncLoop()
}

onMounted(() => {
  if (typeof window === 'undefined') return
  motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)')
  prefersReducedMotion = motionQuery.matches
  motionQuery.addEventListener('change', onMotionChange)
  document.addEventListener('visibilitychange', onVisibilityChange)

  canvasRef.value?.addEventListener('webglcontextlost', onContextLost, false)
  canvasRef.value?.addEventListener('webglcontextrestored', onContextRestored, false)

  if (containerRef.value && typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(() => {
      if (props.config.enabled && !useFallback.value && gl) {
        resizeCanvas()
        drawFrame()
      }
    })
    resizeObserver.observe(containerRef.value)
  }

  if (containerRef.value && typeof IntersectionObserver !== 'undefined') {
    intersectionObserver = new IntersectionObserver(
      (entries) => {
        isVisible = entries.some((entry) => entry.isIntersecting)
        if (isVisible) {
          syncLoop()
        } else {
          stopLoop()
        }
      },
      { threshold: 0 },
    )
    intersectionObserver.observe(containerRef.value)
  }

  if (props.config.enabled) {
    initGL()
  }
})

watch(
  () => props.config.enabled,
  (enabled) => {
    if (enabled) {
      useFallback.value = false
      initGL()
    } else {
      disposeGL(false)
    }
  },
)

watch(
  () => props.config.variant,
  () => {
    if (props.config.enabled && !useFallback.value) {
      initGL()
    }
  },
)

watch(
  () => props.config.quality,
  () => {
    adaptiveFactor = 1.0
    sampleCount = 0
    sampleSumMs = 0
    fastStreak = 0
    if (props.config.enabled && !useFallback.value && gl) {
      resizeCanvas()
      drawFrame()
      syncLoop()
    }
  },
)

watch(
  () => [props.config.colors, props.config.intensity, props.config.speed],
  () => {
    if (!props.config.enabled || useFallback.value || !gl) return
    if (canAnimate()) {
      if (rafId === null) syncLoop()
    } else {
      stopLoop()
      drawFrame()
    }
  },
  { deep: true },
)

onBeforeUnmount(() => {
  motionQuery?.removeEventListener('change', onMotionChange)
  document.removeEventListener('visibilitychange', onVisibilityChange)
  canvasRef.value?.removeEventListener('webglcontextlost', onContextLost)
  canvasRef.value?.removeEventListener('webglcontextrestored', onContextRestored)
  resizeObserver?.disconnect()
  intersectionObserver?.disconnect()
  disposeGL(true)
})
</script>

<template>
  <div
    ref="containerRef"
    class="shader-bg-layer"
    :class="{ 'is-preview': previewFull, 'is-disabled': !config.enabled }"
    :style="useFallback ? fallbackStyle : undefined"
    aria-hidden="true"
  >
    <canvas
      v-show="config.enabled && !useFallback"
      ref="canvasRef"
      class="shader-bg-canvas"
    ></canvas>
  </div>
</template>

<style scoped>
.shader-bg-layer {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  overflow: hidden;
  pointer-events: none;
  background: var(--bg-deep);
  contain: strict;
}

.shader-bg-canvas {
  display: block;
  width: 100%;
  height: 100%;
  transform: translateZ(0);
}
</style>
