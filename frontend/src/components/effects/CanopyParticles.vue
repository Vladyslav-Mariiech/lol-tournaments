<script setup lang="ts">
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'
import * as THREE from 'three'

export type CanopyPalette = 'crimson' | 'lilac'
export type CanopyCursorEffect = 'off' | 'sakura' | 'pollen' | 'wind' | 'glow'

interface PaletteColors {
  base: string
  mid: string
  bright: string
  warm: string
  accent: string
  hover: string
}

type CanopyUniforms = {
  uTime: THREE.IUniform<number>
  uPixelRatio: THREE.IUniform<number>
  uMaxPointSize: THREE.IUniform<number>
  uFocusDist: THREE.IUniform<number>
  uAspect: THREE.IUniform<number>
  uFly: THREE.IUniform<number>
  uCenterMinAlpha: THREE.IUniform<number>
  uCursorMode: THREE.IUniform<number>
  uMouse: THREE.IUniform<THREE.Vector2>
  uMouseVel: THREE.IUniform<THREE.Vector2>
  uMouseEnergy: THREE.IUniform<number>
  uColBase: THREE.IUniform<THREE.Color>
  uColMid: THREE.IUniform<THREE.Color>
  uColBright: THREE.IUniform<THREE.Color>
  uColWarm: THREE.IUniform<THREE.Color>
  uColAccent: THREE.IUniform<THREE.Color>
  uColHover: THREE.IUniform<THREE.Color>
}

type TrailUniforms = {
  uPixelRatio: THREE.IUniform<number>
  uMaxPointSize: THREE.IUniform<number>
  uCenterMinAlpha: THREE.IUniform<number>
  uColMid: THREE.IUniform<THREE.Color>
  uColBright: THREE.IUniform<THREE.Color>
  uColWarm: THREE.IUniform<THREE.Color>
  uColAccent: THREE.IUniform<THREE.Color>
}

interface TrailParticle {
  active: boolean
  x: number
  y: number
  z: number
  vx: number
  vy: number
  gravity: number
  swayAmp: number
  swayFreq: number
  angle: number
  spin: number
  size: number
  peakAlpha: number
  age: number
  maxLife: number
  seed: number
  kind: number
  cMix: number
}

const props = withDefaults(
  defineProps<{
    palette?: CanopyPalette
    fly?: boolean
    overText?: boolean
    cursorEffect?: CanopyCursorEffect
  }>(),
  {
    palette: 'crimson',
    fly: false,
    overText: false,
    cursorEffect: 'off',
  },
)

const PALETTES: Record<CanopyPalette, PaletteColors> = {
  crimson: {
    base: '#2b0716',
    mid: '#9e173a',
    bright: '#e0486f',
    warm: '#efb08c',
    accent: '#7e3ec9',
    hover: '#ffd8c4',
  },
  lilac: {
    base: '#281448',
    mid: '#7d56c9',
    bright: '#d95e9d',
    warm: '#f2ba82',
    accent: '#e8d0ea',
    hover: '#ffebf6',
  },
}

const TRAIL_COUNT = 72

function cursorModeValue(effect: CanopyCursorEffect): number {
  if (effect === 'wind') return 1.0
  if (effect === 'glow') return 2.0
  return 0.0
}

const VERTEX_SHADER = `
  uniform float uTime;
  uniform float uPixelRatio;
  uniform float uMaxPointSize;
  uniform float uFocusDist;
  uniform float uAspect;
  uniform float uFly;
  uniform float uCenterMinAlpha;
  uniform float uCursorMode;
  uniform vec2 uMouse;
  uniform vec2 uMouseVel;
  uniform float uMouseEnergy;
  uniform vec3 uColBase;
  uniform vec3 uColMid;
  uniform vec3 uColBright;
  uniform vec3 uColWarm;
  uniform vec3 uColAccent;

  attribute float aSize;
  attribute float aSeed;
  attribute float aColorMix;
  attribute float aKind;
  attribute float aAngle;
  attribute float aSpin;
  attribute vec3 aBurst;

  varying vec3 vColor;
  varying float vBlur;
  varying float vHover;
  varying float vKind;
  varying float vAngle;
  varying float vAlpha;

  void main() {
    vec3 pos = position;

    float sway = sin(uTime * 0.48 + pos.x * 0.45 + aSeed * 6.2831) * 0.08
               + sin(uTime * 0.96 + pos.y * 0.8 + aSeed * 12.566) * 0.03;
    float hangFactor = clamp((3.8 - pos.y) / 5.2, 0.0, 1.0);

    if (aKind > 1.5 && aKind < 2.5) {
      // Falling petals
      float spanY = 9.0;
      float fallSpeed = 0.19 + aSeed * 0.24;
      pos.y = mod(pos.y - uTime * fallSpeed + 4.7, spanY) - 4.3;
      pos.x += sin(uTime * (0.48 + aSeed * 0.55) + aSeed * 21.0) * 0.42;
      pos.z += cos(uTime * (0.38 + aSeed * 0.4) + aSeed * 13.0) * 0.2;
    } else if (aKind > 3.5) {
      // Soft atmospheric canopy haze
      pos.x += sin(uTime * 0.22 + aSeed * 6.2831) * 0.16;
      pos.y += cos(uTime * 0.19 + aSeed * 9.4248) * 0.09;
    } else {
      // Hanging tendrils, bokeh, and pollen motes
      pos.x += sway * (0.3 + hangFactor * 0.9);
      pos.z += cos(uTime * 0.4 + pos.x * 0.36 + aSeed * 6.2831) * 0.07 * hangFactor;
      pos.y += sin(uTime * 0.32 + pos.z * 0.5 + aSeed * 6.2831) * 0.035;
    }

    float flyEase = uFly * uFly * (3.0 - 2.0 * uFly);
    if (flyEase > 0.001) {
      pos += aBurst * flyEase;
      pos.z += flyEase * (1.25 + aSeed * 2.2);
    }

    vec4 mvPos = modelViewMatrix * vec4(pos, 1.0);
    vec4 clipPos = projectionMatrix * mvPos;

    float hover = 0.0;
    float centerFade = 1.0;

    if (clipPos.w > 0.1) {
      vec2 ndc = clipPos.xy / clipPos.w;

      // Soft clear oval around the hero title and buttons
      vec2 oval = ndc / vec2(0.46, 0.44);
      float hole = smoothstep(0.48, 1.24, length(oval));
      float fadeTarget = mix(uCenterMinAlpha, 1.0, hole);
      centerFade = mix(fadeTarget, 1.0, flyEase);

      if (uCursorMode > 0.5) {
        vec2 diff = ndc - uMouse;
        diff.x *= uAspect;
        float d = length(diff);

        if (uCursorMode < 1.5) {
          // Gentle wind stream pushing tips & falling petals along cursor velocity
          float falloff = 1.0 - smoothstep(0.0, 0.65, d);
          float wind = falloff * falloff * uMouseEnergy;
          if (wind > 0.001) {
            float windWeight = 0.25 + hangFactor * 0.85;
            if (aKind > 3.5) {
              windWeight = 0.22;
            } else if (aKind > 2.5) {
              windWeight = 0.75;
            } else if (aKind > 1.5) {
              windWeight = 1.0;
            } else if (aKind > 0.5) {
              windWeight = 0.35;
            }
            vec2 radial = d > 0.001 ? diff / d : vec2(0.0);
            pos.x += (uMouseVel.x * 0.42 + radial.x * 0.14 * uMouseEnergy) * wind * windWeight;
            pos.y += (uMouseVel.y * 0.32 + radial.y * 0.10 * uMouseEnergy) * wind * windWeight;
            mvPos = modelViewMatrix * vec4(pos, 1.0);
            clipPos = projectionMatrix * mvPos;
          }
        } else {
          // Calm soft hover glow (no high-frequency flutter)
          float falloff = 1.0 - smoothstep(0.0, 0.72, d);
          hover = falloff * falloff * uMouseEnergy;
        }
      }
    }

    float dist = max(-mvPos.z, 0.9);
    float coc = clamp(abs(dist - uFocusDist) / 4.4, 0.0, 1.0);
    float blur = clamp(coc + flyEase * (0.24 + 0.36 * aSeed), 0.0, 1.0);
    if (aKind > 0.5 && aKind < 1.5) {
      blur = max(blur, 0.78);
    } else if (aKind > 3.5) {
      blur = 1.0;
    }

    vec3 col = mix(uColBase, uColMid, smoothstep(0.0, 0.44, aColorMix));
    col = mix(col, uColBright, smoothstep(0.40, 0.76, aColorMix));
    col = mix(col, uColWarm, smoothstep(0.72, 0.92, aColorMix));
    col = mix(col, uColAccent, smoothstep(0.90, 1.0, aColorMix));

    float twinkle = 0.9 + 0.1 * sin(uTime * (0.9 + aSeed * 1.8) + aSeed * 31.0);
    float alpha = 0.28;
    if (aKind > 3.5) {
      alpha = 0.075 + 0.042 * aSeed;
    } else if (aKind > 2.5) {
      alpha = 0.66 * twinkle;
    } else if (aKind > 1.5) {
      alpha = 0.62;
    } else if (aKind > 0.5) {
      alpha = 0.17 + 0.10 * aSeed;
    } else {
      alpha = (0.36 + 0.23 * aSeed) * twinkle;
    }

    alpha *= centerFade;

    if (flyEase > 0.001 && aKind < 0.5) {
      alpha *= mix(1.0, 0.38, flyEase);
    }

    float basePx = aSize * (340.0 / dist) * uPixelRatio;
    float bokehExpand = 1.0;
    float maxCap = min(uMaxPointSize, 88.0 * uPixelRatio);

    if (aKind > 3.5) {
      maxCap = uMaxPointSize;
    } else if (aKind > 0.5 && aKind < 1.5) {
      bokehExpand = 1.6 + blur * 1.35;
    } else if (aKind < 0.5) {
      bokehExpand = 1.0 + blur * 1.35;
    } else {
      bokehExpand = 1.0 + blur * 1.1;
    }

    float hoverExpand = aKind > 3.5 ? 1.0 + hover * 0.04 : 1.0 + hover * 0.06;
    gl_PointSize = clamp(basePx * bokehExpand * hoverExpand, 2.0, maxCap);

    vColor = col;
    vBlur = blur;
    vHover = hover;
    vKind = aKind;
    vAngle = aAngle + uTime * aSpin;
    vAlpha = alpha;

    gl_Position = clipPos;
  }
`

const FRAGMENT_SHADER_FULL = `
  precision mediump float;

  uniform vec3 uColHover;

  varying vec3 vColor;
  varying float vBlur;
  varying float vHover;
  varying float vKind;
  varying float vAngle;
  varying float vAlpha;

  float aGlowBoost(float kind, float hover) {
    float mult = kind > 3.5 ? 0.05 : 0.20;
    return 1.0 + hover * mult;
  }

  void main() {
    vec2 uv = gl_PointCoord - 0.5;
    float discDist = length(uv);
    if (discDist > 0.5) discard;

    float shape = 0.0;

    if (vKind > 3.5) {
      float h = 1.0 - smoothstep(0.0, 0.5, discDist);
      shape = h * h * h;
    } else if (vKind > 2.5) {
      float core = exp(-discDist * discDist * 10.5);
      float halo = 1.0 - smoothstep(0.0, 0.5, discDist);
      shape = core * 0.7 + halo * halo * 0.3;
    } else {
      float s = sin(vAngle);
      float c = cos(vAngle);
      vec2 ruv = vec2(c * uv.x - s * uv.y, s * uv.x + c * uv.y);

      vec2 puv = vec2(ruv.x * (1.42 + 0.32 * ruv.y), ruv.y);
      float petalDist = length(puv);
      float petalEdge = 1.0 - smoothstep(0.11, 0.47, petalDist);
      float petalCore = 1.0 - smoothstep(0.0, 0.47, petalDist);
      float petalShape = mix(petalEdge * 0.72, petalCore, 0.45);

      float d = 1.0 - smoothstep(0.0, 0.5, discDist);
      float bokehShape = d * d * (1.2 - 0.2 * d);

      shape = mix(petalShape, bokehShape, smoothstep(0.14, 0.68, vBlur));
    }

    vec3 finalColor = mix(vColor, uColHover, clamp(vHover * 0.18, 0.0, 0.22));
    float intensity = aGlowBoost(vKind, vHover);
    float blurAtten = vKind > 3.5 ? 1.0 : mix(1.0, 0.5, vBlur * 0.8);
    float alpha = clamp(shape * vAlpha * blurAtten * intensity, 0.0, 0.72);

    if (alpha < 0.003) discard;
    gl_FragColor = vec4(finalColor * alpha, 1.0);
  }
`

const TRAIL_VERTEX_SHADER = `
  uniform float uPixelRatio;
  uniform float uMaxPointSize;
  uniform float uCenterMinAlpha;
  uniform vec3 uColMid;
  uniform vec3 uColBright;
  uniform vec3 uColWarm;
  uniform vec3 uColAccent;

  attribute float aSize;
  attribute float aAlpha;
  attribute float aAngle;
  attribute float aKind;
  attribute float aColorMix;

  varying vec3 vColor;
  varying float vAlpha;
  varying float vAngle;
  varying float vKind;

  void main() {
    if (aAlpha < 0.003 || aSize < 0.001) {
      gl_Position = vec4(2.0, 2.0, 2.0, 1.0);
      gl_PointSize = 0.0;
      vColor = vec3(0.0);
      vAlpha = 0.0;
      vAngle = 0.0;
      vKind = 0.0;
      return;
    }

    vec4 mvPos = modelViewMatrix * vec4(position, 1.0);
    vec4 clipPos = projectionMatrix * mvPos;

    float centerFade = 1.0;
    if (clipPos.w > 0.1) {
      vec2 ndc = clipPos.xy / clipPos.w;
      vec2 oval = ndc / vec2(0.46, 0.44);
      float hole = smoothstep(0.42, 1.18, length(oval));
      centerFade = mix(uCenterMinAlpha, 1.0, hole);
    }

    float dist = max(-mvPos.z, 0.9);
    float px = aSize * (340.0 / dist) * uPixelRatio;
    gl_PointSize = clamp(px, 2.0, min(uMaxPointSize, 64.0 * uPixelRatio));

    vec3 col = mix(uColMid, uColBright, smoothstep(0.0, 0.45, aColorMix));
    col = mix(col, uColWarm, smoothstep(0.42, 0.78, aColorMix));
    col = mix(col, uColAccent, smoothstep(0.75, 1.0, aColorMix));

    vColor = col;
    vAlpha = aAlpha * centerFade;
    vAngle = aAngle;
    vKind = aKind;

    gl_Position = clipPos;
  }
`

const TRAIL_FRAGMENT_SHADER = `
  precision mediump float;

  varying vec3 vColor;
  varying float vAlpha;
  varying float vAngle;
  varying float vKind;

  void main() {
    if (vAlpha < 0.004) discard;
    vec2 uv = gl_PointCoord - 0.5;
    float discDist = length(uv);
    if (discDist > 0.5) discard;

    float shape = 0.0;
    if (vKind > 0.5) {
      float core = exp(-discDist * discDist * 14.0);
      float halo = 1.0 - smoothstep(0.0, 0.5, discDist);
      shape = core * 0.78 + halo * halo * 0.22;
    } else {
      float s = sin(vAngle);
      float c = cos(vAngle);
      vec2 ruv = vec2(c * uv.x - s * uv.y, s * uv.x + c * uv.y);
      vec2 puv = vec2(ruv.x * (1.45 + 0.35 * ruv.y), ruv.y);
      float petalDist = length(puv);
      float notchX = 1.0 - smoothstep(0.0, 0.11, abs(ruv.x));
      float notchY = smoothstep(0.18, 0.42, -ruv.y);
      float outerEdge = max(0.13, 0.46 - notchX * notchY * 0.14);
      float petal = 1.0 - smoothstep(0.12, outerEdge, petalDist);
      float core = 1.0 - smoothstep(0.0, 0.46, petalDist);
      shape = mix(petal * 0.82, core, 0.38);
    }

    float alpha = clamp(shape * vAlpha, 0.0, 0.82);
    if (alpha < 0.004) discard;
    gl_FragColor = vec4(vColor, alpha);
  }
`

const containerRef = ref<HTMLElement | null>(null)
const isSupported = ref(true)

let renderer: THREE.WebGLRenderer | null = null
let scene: THREE.Scene | null = null
let camera: THREE.PerspectiveCamera | null = null
let geometry: THREE.BufferGeometry | null = null
let material: THREE.ShaderMaterial | null = null
let uniforms: CanopyUniforms | null = null
let points: THREE.Points | null = null

let trailGeometry: THREE.BufferGeometry | null = null
let trailMaterial: THREE.ShaderMaterial | null = null
let trailUniforms: TrailUniforms | null = null
let trailPoints: THREE.Points | null = null
let trailPosAttr: THREE.BufferAttribute | null = null
let trailSizeAttr: THREE.BufferAttribute | null = null
let trailAlphaAttr: THREE.BufferAttribute | null = null
let trailAngleAttr: THREE.BufferAttribute | null = null
let trailKindAttr: THREE.BufferAttribute | null = null
let trailColorMixAttr: THREE.BufferAttribute | null = null

let resizeObserver: ResizeObserver | null = null
let intersectionObserver: IntersectionObserver | null = null
let hwMaxPointSize = 128
let rafId = 0
let lastTime = 0
let elapsed = 0
let flyCurrent = 0
let mouseEnergy = 0
let mouseEnergyTarget = 0
let didSnapPointer = false
let isInViewport = true
let isPageVisible = true
let isContextLost = false
let reducedMotion = false

const mouseTarget = new THREE.Vector2(0, 0)
const mouseSmooth = new THREE.Vector2(0, 0)
const mouseVel = new THREE.Vector2(0, 0)
const zeroVel = new THREE.Vector2(0, 0)
const rayVec = new THREE.Vector3()
const spawnWorld = new THREE.Vector3()

const trailPositions = new Float32Array(TRAIL_COUNT * 3)
const trailSizes = new Float32Array(TRAIL_COUNT)
const trailAlphas = new Float32Array(TRAIL_COUNT)
const trailAngles = new Float32Array(TRAIL_COUNT)
const trailKinds = new Float32Array(TRAIL_COUNT)
const trailColorMix = new Float32Array(TRAIL_COUNT)

const trailParticles: TrailParticle[] = Array.from({ length: TRAIL_COUNT }, () => ({
  active: false,
  x: 0,
  y: 0,
  z: 2.4,
  vx: 0,
  vy: 0,
  gravity: 0.6,
  swayAmp: 0.25,
  swayFreq: 2.0,
  angle: 0,
  spin: 1.0,
  size: 0,
  peakAlpha: 0,
  age: 0,
  maxLife: 1.4,
  seed: 0,
  kind: 0,
  cMix: 0.5,
}))

let trailCursor = 0
let activeTrailCount = 0
let hasSpawnOrigin = false
let lastSpawnX = 0
let lastSpawnY = 0
let lastSpawnTime = 0
let trailSpawnDist = 0

function resetTrail() {
  for (let i = 0; i < TRAIL_COUNT; i++) {
    const p = trailParticles[i]
    if (p) p.active = false
    trailAlphas[i] = 0
    trailSizes[i] = 0
  }
  activeTrailCount = 0
  hasSpawnOrigin = false
  trailSpawnDist = 0
  if (trailAlphaAttr) trailAlphaAttr.needsUpdate = true
  if (trailSizeAttr) trailSizeAttr.needsUpdate = true
}

function projectPointerToWorld(
  ndcX: number,
  ndcY: number,
  targetZ: number,
  out: THREE.Vector3,
): boolean {
  if (!camera) return false
  camera.updateMatrixWorld()
  rayVec.set(ndcX, ndcY, 0.5).unproject(camera)
  rayVec.sub(camera.position).normalize()
  if (Math.abs(rayVec.z) < 1e-4) return false
  const dist = (targetZ - camera.position.z) / rayVec.z
  if (dist <= 0) return false
  out.set(camera.position.x + rayVec.x * dist, camera.position.y + rayVec.y * dist, targetZ)
  return true
}

function spawnTrailParticle(
  x: number,
  y: number,
  z: number,
  vx: number,
  vy: number,
  mode: 'sakura' | 'pollen',
) {
  const idx = trailCursor
  trailCursor = (trailCursor + 1) % TRAIL_COUNT
  const p = trailParticles[idx]
  if (!p) return

  const wasActive = p.active
  p.active = true
  p.x = x
  p.y = y
  p.z = z
  p.age = 0
  p.seed = Math.random()
  p.angle = Math.random() * Math.PI * 2

  if (mode === 'sakura') {
    const isSpeck = Math.random() < 0.22
    p.kind = isSpeck ? 1.0 : 0.0
    if (isSpeck) {
      p.size = 0.09 + Math.random() * 0.08
      p.maxLife = 0.8 + Math.random() * 0.55
      p.peakAlpha = 0.46 + Math.random() * 0.22
      p.gravity = 0.16 + Math.random() * 0.16
      p.vx = vx * 0.14 + (Math.random() - 0.5) * 0.3
      p.vy = vy * 0.1 + (Math.random() - 0.25) * 0.22
      p.swayAmp = 0.12 + Math.random() * 0.16
      p.swayFreq = 2.1 + Math.random() * 1.4
      p.spin = 0
      p.cMix = 0.58 + Math.random() * 0.4
    } else {
      p.size = 0.17 + Math.random() * 0.13
      p.maxLife = 1.25 + Math.random() * 0.7
      p.peakAlpha = 0.42 + Math.random() * 0.22
      p.gravity = 0.54 + Math.random() * 0.42
      p.vx = vx * 0.18 + (Math.random() - 0.5) * 0.32
      p.vy = vy * 0.12 + 0.08 + Math.random() * 0.18
      p.swayAmp = 0.22 + Math.random() * 0.32
      p.swayFreq = 1.6 + Math.random() * 1.4
      p.spin = (Math.random() - 0.5) * 2.8
      p.cMix = 0.24 + Math.random() * 0.72
    }
  } else {
    p.kind = 1.0
    p.size = 0.085 + Math.random() * 0.085
    p.maxLife = 0.65 + Math.random() * 0.5
    p.peakAlpha = 0.44 + Math.random() * 0.24
    p.gravity = -(0.12 + Math.random() * 0.22)
    p.vx = vx * 0.1 + (Math.random() - 0.5) * 0.28
    p.vy = vy * 0.1 + 0.08 + Math.random() * 0.22
    p.swayAmp = 0.12 + Math.random() * 0.18
    p.swayFreq = 2.0 + Math.random() * 1.6
    p.spin = 0
    p.cMix = 0.55 + Math.random() * 0.43
  }

  trailPositions[idx * 3] = p.x
  trailPositions[idx * 3 + 1] = p.y
  trailPositions[idx * 3 + 2] = p.z
  trailSizes[idx] = p.size * 0.82
  trailAlphas[idx] = 0.01
  trailAngles[idx] = p.angle
  trailKinds[idx] = p.kind
  trailColorMix[idx] = p.cMix

  if (!wasActive) activeTrailCount++
  if (trailPosAttr) trailPosAttr.needsUpdate = true
  if (trailSizeAttr) trailSizeAttr.needsUpdate = true
  if (trailAlphaAttr) trailAlphaAttr.needsUpdate = true
  if (trailAngleAttr) trailAngleAttr.needsUpdate = true
  if (trailKindAttr) trailKindAttr.needsUpdate = true
  if (trailColorMixAttr) trailColorMixAttr.needsUpdate = true
}

function updateTrail(dt: number) {
  if (activeTrailCount === 0) return

  let alive = 0
  const drag = Math.exp(-1.15 * dt)

  for (let i = 0; i < TRAIL_COUNT; i++) {
    const p = trailParticles[i]
    if (!p || !p.active) continue

    p.age += dt
    if (p.age >= p.maxLife) {
      p.active = false
      trailAlphas[i] = 0
      trailSizes[i] = 0
      continue
    }

    const norm = p.age / p.maxLife
    p.vx *= drag
    p.vy *= drag
    p.x += (p.vx + Math.sin(p.age * p.swayFreq + p.seed * 6.2831) * p.swayAmp) * dt
    p.y += (p.vy - p.gravity) * dt
    p.angle += p.spin * dt

    const fadeIn = Math.min(1, norm / 0.12)
    const fadeOut = Math.pow(Math.max(0, 1 - norm), 1.45)
    const twinkle = p.kind > 0.5 ? 0.85 + 0.15 * Math.sin(p.age * 7.5 + p.seed * 20.0) : 1.0
    const alpha = p.peakAlpha * fadeIn * fadeOut * twinkle
    const scale = p.kind > 0.5 ? 0.72 + 0.28 * (1 - norm * 0.5) : 0.82 + 0.25 * fadeIn - norm * 0.16

    trailPositions[i * 3] = p.x
    trailPositions[i * 3 + 1] = p.y
    trailPositions[i * 3 + 2] = p.z
    trailSizes[i] = p.size * scale
    trailAlphas[i] = alpha
    trailAngles[i] = p.angle
    alive++
  }

  activeTrailCount = alive
  if (trailPosAttr) trailPosAttr.needsUpdate = true
  if (trailSizeAttr) trailSizeAttr.needsUpdate = true
  if (trailAlphaAttr) trailAlphaAttr.needsUpdate = true
  if (trailAngleAttr) trailAngleAttr.needsUpdate = true
}

function buildGeometry(isCompact: boolean): THREE.BufferGeometry {
  const positions: number[] = []
  const sizes: number[] = []
  const seeds: number[] = []
  const colorMix: number[] = []
  const kinds: number[] = []
  const angles: number[] = []
  const spins: number[] = []
  const bursts: number[] = []

  const density = isCompact ? 0.52 : 1.0

  // Light pockets placed toward corners and sides so the center stays uncluttered
  const warmPockets: Array<{ x: number; y: number; z: number; r: number }> = [
    { x: -4.4, y: 2.0, z: -0.2, r: 2.4 },
    { x: 4.2, y: 1.8, z: 0.3, r: 2.6 },
    { x: -2.6, y: 2.9, z: -1.6, r: 1.9 },
    { x: 2.9, y: 2.7, z: -1.2, r: 2.0 },
    { x: 5.2, y: -0.2, z: 0.8, r: 2.2 },
    { x: -5.1, y: 0.1, z: 0.6, r: 2.1 },
  ]

  function warmBoost(x: number, y: number, z: number): number {
    let boost = 0
    for (const p of warmPockets) {
      const dx = x - p.x
      const dy = y - p.y
      const dz = z - p.z
      const d = Math.sqrt(dx * dx + dy * dy + dz * dz)
      if (d < p.r) {
        boost = Math.max(boost, 1 - d / p.r)
      }
    }
    return boost
  }

  function pushParticle(
    x: number,
    y: number,
    z: number,
    size: number,
    cMix: number,
    kind: number,
    spinScale: number,
    burstRadius: number,
  ) {
    positions.push(x, y, z)
    sizes.push(size)
    seeds.push(Math.random())
    colorMix.push(Math.min(1, Math.max(0, cMix)))
    kinds.push(kind)
    angles.push(Math.random() * Math.PI * 2)
    spins.push((Math.random() - 0.5) * spinScale)

    const bx = x === 0 && y === 0 ? Math.random() - 0.5 : x
    const by = y === 0 && x === 0 ? Math.random() - 0.5 : y
    const bLen = Math.hypot(bx, by) || 1
    const spread = burstRadius * (0.45 + Math.random() * 0.9)
    bursts.push(
      (bx / bLen) * spread + (Math.random() - 0.5) * 3.4,
      (by / bLen) * spread * 0.78 + (Math.random() - 0.5) * 2.8,
      (Math.random() - 0.35) * 6.0,
    )
  }

  function addStrand(anchorX: number, anchorY: number, anchorZ: number, length: number, baseCount: number) {
    const count = Math.max(16, Math.round(baseCount * density))
    const strandHue = Math.random()
    const driftX = (Math.random() - 0.5) * 0.28
    const driftZ = (Math.random() - 0.5) * 0.24
    const phase = Math.random() * Math.PI * 2

    for (let i = 0; i < count; i++) {
      const t = i / (count - 1)
      const taper = Math.pow(1 - t, 0.85)
      const spread = (0.06 + taper * 0.22) * (0.55 + Math.random() * 0.7)
      const theta = Math.random() * Math.PI * 2
      const curve = Math.sin(t * 4.4 + phase) * 0.08 * t
      const px = anchorX + Math.cos(theta) * spread + driftX * t + curve
      const py = anchorY - t * length + (Math.random() - 0.5) * 0.1
      const pz = anchorZ + Math.sin(theta) * spread + driftZ * t

      const wb = warmBoost(px, py, pz)
      const rawColor = strandHue * 0.4 + t * 0.32 + wb * 0.32 + (Math.random() - 0.5) * 0.12
      const size = (0.17 + Math.random() * 0.13) * (1.0 - t * 0.3)
      pushParticle(px, py, pz, size, rawColor, 0.0, 0.45, 5.4)
    }
  }

  // Sculpted overhead crown (short in the middle, fuller toward upper corners)
  const archStrands = Math.round(92 * density)
  for (let i = 0; i < archStrands; i++) {
    const u = Math.random() * 2 - 1
    const absU = Math.abs(u)
    const x = u * 7.8 + (Math.random() - 0.5) * 0.55
    const y = 3.55 - absU * absU * 0.85 + (Math.random() - 0.5) * 0.45
    const z = -4.2 + Math.random() * 5.6
    const len = absU < 0.42 ? 0.58 + Math.random() * 0.65 : 1.45 + Math.random() * 2.1
    const count = absU < 0.42 ? 22 + Math.random() * 14 : 34 + Math.random() * 22
    addStrand(x, y, z, len, count)
  }

  // Lush side framing curtains
  const curtainStrands = Math.round(48 * density)
  for (let i = 0; i < curtainStrands; i++) {
    const side = i % 2 === 0 ? -1 : 1
    const x = side * (3.75 + Math.random() * 4.4)
    const y = 1.65 + Math.random() * 2.1
    const z = -2.4 + Math.random() * 5.2
    const len = 2.0 + Math.random() * 2.65
    addStrand(x, y, z, len, 36 + Math.random() * 24)
  }

  // Soft distant canopy layer for depth
  const backStrands = Math.round(32 * density)
  for (let i = 0; i < backStrands; i++) {
    const u = Math.random() * 2 - 1
    const absU = Math.abs(u)
    if (absU < 0.25 && Math.random() > 0.35) continue
    const x = u * 9.8
    const y = 2.2 + Math.random() * 2.6
    const z = -7.2 + Math.random() * 3.0
    const len = absU < 0.45 ? 1.1 + Math.random() * 1.1 : 2.1 + Math.random() * 2.7
    addStrand(x, y, z, len, 26 + Math.random() * 18)
  }

  // Volumetric atmospheric haze blobs nestled inside the side/corner pockets
  const hazeCount = Math.round(88 * density)
  for (let i = 0; i < hazeCount; i++) {
    const pocket = warmPockets[i % warmPockets.length]
    if (!pocket) continue
    const theta = Math.random() * Math.PI * 2
    const rad = Math.random() * pocket.r * 1.15
    const x = pocket.x + Math.cos(theta) * rad
    const y = pocket.y + (Math.random() - 0.5) * pocket.r * 0.9
    const z = pocket.z + (Math.random() - 0.5) * 2.6
    const size = 1.55 + Math.random() * 1.65
    const cMix = 0.28 + Math.random() * 0.5
    pushParticle(x, y, z, size, cMix, 4.0, 0.05, 3.6)
  }

  // Creamy peripheral bokeh orbs
  const bokehCount = Math.round(160 * density)
  for (let i = 0; i < bokehCount; i++) {
    const angle = Math.random() * Math.PI * 2
    const r = 0.78 + Math.random() * 0.55
    const x = Math.cos(angle) * 7.2 * r
    const y = Math.sin(angle) * 3.9 * r + 0.3
    const z = Math.random() > 0.5 ? 1.8 + Math.random() * 2.4 : -6.0 + Math.random() * 3.2
    const size = 0.36 + Math.random() * 0.34
    const wb = warmBoost(x, y, z)
    const cMix = 0.25 + Math.random() * 0.52 + wb * 0.2
    pushParticle(x, y, z, size, cMix, 1.0, 0.16, 4.2)
  }

  // Soft glowing pollen motes
  const sparkCount = Math.round(110 * density)
  for (let i = 0; i < sparkCount; i++) {
    const pocket = warmPockets[i % warmPockets.length]
    if (!pocket) continue
    const theta = Math.random() * Math.PI * 2
    const rad = Math.pow(Math.random(), 0.75) * pocket.r
    const x = pocket.x + Math.cos(theta) * rad
    const y = pocket.y + (Math.random() - 0.5) * pocket.r * 0.8
    const z = pocket.z + Math.sin(theta) * rad * 0.8
    const size = 0.09 + Math.random() * 0.1
    const cMix = 0.72 + Math.random() * 0.24
    pushParticle(x, y, z, size, cMix, 3.0, 0.25, 4.8)
  }

  // Gently falling petals biased toward the sides
  const fallingCount = Math.round(180 * density)
  for (let i = 0; i < fallingCount; i++) {
    const sideBias = Math.random() < 0.76
    const side = Math.random() < 0.5 ? -1 : 1
    const x = sideBias
      ? side * (2.6 + Math.random() * 4.8)
      : (Math.random() * 2 - 1) * 5.8
    const y = (Math.random() * 2 - 1) * 4.2
    const z = -2.0 + Math.random() * 5.2
    const size = 0.19 + Math.random() * 0.12
    const cMix = 0.34 + Math.random() * 0.58
    pushParticle(x, y, z, size, cMix, 2.0, 1.25, 4.0)
  }

  const geo = new THREE.BufferGeometry()
  geo.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3))
  geo.setAttribute('aSize', new THREE.Float32BufferAttribute(sizes, 1))
  geo.setAttribute('aSeed', new THREE.Float32BufferAttribute(seeds, 1))
  geo.setAttribute('aColorMix', new THREE.Float32BufferAttribute(colorMix, 1))
  geo.setAttribute('aKind', new THREE.Float32BufferAttribute(kinds, 1))
  geo.setAttribute('aAngle', new THREE.Float32BufferAttribute(angles, 1))
  geo.setAttribute('aSpin', new THREE.Float32BufferAttribute(spins, 1))
  geo.setAttribute('aBurst', new THREE.Float32BufferAttribute(bursts, 3))
  return geo
}

function applyPalette(palette: CanopyPalette) {
  const colors = PALETTES[palette]
  if (uniforms) {
    uniforms.uColBase.value.set(colors.base)
    uniforms.uColMid.value.set(colors.mid)
    uniforms.uColBright.value.set(colors.bright)
    uniforms.uColWarm.value.set(colors.warm)
    uniforms.uColAccent.value.set(colors.accent)
    uniforms.uColHover.value.set(colors.hover)
  }
  if (trailUniforms) {
    trailUniforms.uColMid.value.set(colors.mid)
    trailUniforms.uColBright.value.set(colors.bright)
    trailUniforms.uColWarm.value.set(colors.warm)
    trailUniforms.uColAccent.value.set(colors.accent)
  }
}

function handleResize() {
  if (!containerRef.value || !renderer || !camera || !uniforms) return
  const rect = containerRef.value.getBoundingClientRect()
  const width = Math.max(1, Math.floor(rect.width))
  const height = Math.max(1, Math.floor(rect.height))
  const dpr = Math.min(window.devicePixelRatio || 1, 2)

  renderer.setPixelRatio(dpr)
  renderer.setSize(width, height, false)

  camera.aspect = width / height
  camera.updateProjectionMatrix()

  const maxPt = Math.min(hwMaxPointSize, 220 * dpr)
  uniforms.uAspect.value = width / height
  uniforms.uPixelRatio.value = dpr
  uniforms.uMaxPointSize.value = maxPt

  if (trailUniforms) {
    trailUniforms.uPixelRatio.value = dpr
    trailUniforms.uMaxPointSize.value = maxPt
  }
}

function handlePointerMove(e: PointerEvent) {
  if (!containerRef.value || !canRender()) return
  const rect = containerRef.value.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) return

  const ndcX = ((e.clientX - rect.left) / rect.width) * 2 - 1
  const ndcY = -((e.clientY - rect.top) / rect.height) * 2 + 1
  mouseTarget.x = ndcX
  mouseTarget.y = ndcY
  if (mouseEnergy < 0.02) {
    mouseSmooth.copy(mouseTarget)
    didSnapPointer = true
  }
  mouseEnergyTarget = 1

  const mode = props.cursorEffect
  if ((mode !== 'sakura' && mode !== 'pollen') || reducedMotion || e.pointerType === 'touch') {
    return
  }

  const nowMs = performance.now()
  if (!hasSpawnOrigin) {
    lastSpawnX = e.clientX
    lastSpawnY = e.clientY
    lastSpawnTime = nowMs
    trailSpawnDist = 0
    hasSpawnOrigin = true
    return
  }

  const dx = e.clientX - lastSpawnX
  const dy = e.clientY - lastSpawnY
  const segDist = Math.hypot(dx, dy)
  if (segDist > 420) {
    lastSpawnX = e.clientX
    lastSpawnY = e.clientY
    lastSpawnTime = nowMs
    trailSpawnDist = 0
    return
  }

  const stepPx = mode === 'sakura' ? 34 : 20
  trailSpawnDist += segDist
  const spawns = Math.min(4, Math.floor(trailSpawnDist / stepPx))

  if (spawns > 0) {
    trailSpawnDist = trailSpawnDist % stepPx
    const segDt = Math.max(0.016, Math.min(0.12, (nowMs - lastSpawnTime) / 1000))
    const prevNdcX = ((lastSpawnX - rect.left) / rect.width) * 2 - 1
    const prevNdcY = -((lastSpawnY - rect.top) / rect.height) * 2 + 1
    const worldVx = Math.max(-3.5, Math.min(3.5, ((ndcX - prevNdcX) * 2.8) / segDt))
    const worldVy = Math.max(-3.0, Math.min(3.0, ((ndcY - prevNdcY) * 1.9) / segDt))
    const scatter = mode === 'sakura' ? 0.08 : 0.14

    for (let s = 1; s <= spawns; s++) {
      const frac = s / spawns
      const sampleNdcX = prevNdcX + (ndcX - prevNdcX) * frac
      const sampleNdcY = prevNdcY + (ndcY - prevNdcY) * frac
      const targetZ = 2.0 + Math.random() * 0.9
      if (projectPointerToWorld(sampleNdcX, sampleNdcY, targetZ, spawnWorld)) {
        spawnTrailParticle(
          spawnWorld.x + (Math.random() - 0.5) * scatter,
          spawnWorld.y + (Math.random() - 0.5) * scatter,
          targetZ,
          worldVx,
          worldVy,
          mode,
        )
      }
    }
  }

  lastSpawnX = e.clientX
  lastSpawnY = e.clientY
  lastSpawnTime = nowMs
}

function handlePointerLeave() {
  mouseEnergyTarget = 0
  hasSpawnOrigin = false
  trailSpawnDist = 0
}

function canRender(): boolean {
  return Boolean(
    renderer &&
      scene &&
      camera &&
      material &&
      uniforms &&
      isInViewport &&
      isPageVisible &&
      !isContextLost,
  )
}

function tick(now: number) {
  rafId = 0
  if (!canRender() || !renderer || !scene || !camera || !uniforms) return

  const dt = lastTime === 0 ? 0 : Math.min(0.05, (now - lastTime) / 1000)
  lastTime = now
  elapsed += reducedMotion ? dt * 0.15 : dt

  const flyTarget = props.fly ? 1 : 0
  flyCurrent += (flyTarget - flyCurrent) * Math.min(1, dt * 2.1)

  const prevSmoothX = mouseSmooth.x
  const prevSmoothY = mouseSmooth.y
  const pointerFollow = 1 - Math.exp(-5.5 * dt)
  const energyFollow = 1 - Math.exp(-3.4 * dt)
  mouseSmooth.x += (mouseTarget.x - mouseSmooth.x) * pointerFollow
  mouseSmooth.y += (mouseTarget.y - mouseSmooth.y) * pointerFollow
  mouseEnergy += (mouseEnergyTarget - mouseEnergy) * energyFollow

  if (didSnapPointer) {
    mouseVel.set(0, 0)
    didSnapPointer = false
  } else if (dt > 0.001) {
    const rawVx = Math.max(-2.4, Math.min(2.4, ((mouseSmooth.x - prevSmoothX) / dt) * mouseEnergy))
    const rawVy = Math.max(-2.4, Math.min(2.4, ((mouseSmooth.y - prevSmoothY) / dt) * mouseEnergy))
    const velFollow = 1 - Math.exp(-6.5 * dt)
    mouseVel.x += (rawVx - mouseVel.x) * velFollow
    mouseVel.y += (rawVy - mouseVel.y) * velFollow
  }

  // Camera stays locked for all cursor modes to avoid fishbowl motion
  camera.position.x = 0
  camera.position.y = 0.15
  camera.position.z = 7.6 - flyCurrent * 1.15
  camera.lookAt(0, -0.05, 0)

  const mode = props.cursorEffect
  const activeCanopyCursor = !reducedMotion && (mode === 'wind' || mode === 'glow')

  uniforms.uTime.value = elapsed
  uniforms.uFly.value = flyCurrent
  uniforms.uCursorMode.value = reducedMotion ? 0 : cursorModeValue(mode)
  uniforms.uMouse.value.copy(mouseSmooth)
  uniforms.uMouseVel.value.copy(mode === 'wind' && !reducedMotion ? mouseVel : zeroVel)
  uniforms.uMouseEnergy.value = activeCanopyCursor ? mouseEnergy : 0

  updateTrail(dt)

  renderer.render(scene, camera)

  if (canRender()) {
    rafId = window.requestAnimationFrame(tick)
  }
}

function startLoop() {
  if (rafId !== 0 || !canRender()) return
  lastTime = 0
  rafId = window.requestAnimationFrame(tick)
}

function stopLoop() {
  if (rafId === 0) return
  window.cancelAnimationFrame(rafId)
  rafId = 0
}

function syncLoopState() {
  if (canRender()) {
    startLoop()
  } else {
    stopLoop()
  }
}

function handleVisibilityChange() {
  isPageVisible = !document.hidden
  if (!isPageVisible) {
    mouseEnergyTarget = 0
    hasSpawnOrigin = false
    trailSpawnDist = 0
  }
  syncLoopState()
}

function handleContextLost(e: Event) {
  e.preventDefault()
  isContextLost = true
  stopLoop()
}

function handleContextRestored() {
  isContextLost = false
  handleResize()
  syncLoopState()
}

watch(
  () => props.palette,
  (next) => {
    applyPalette(next)
  },
)

watch(
  () => props.overText,
  (front) => {
    if (uniforms) {
      uniforms.uCenterMinAlpha.value = front ? 0.28 : 0.14
    }
    if (trailUniforms) {
      trailUniforms.uCenterMinAlpha.value = front ? 0.52 : 0.34
    }
  },
)

watch(
  () => props.cursorEffect,
  (next) => {
    if (uniforms) {
      uniforms.uCursorMode.value = reducedMotion ? 0 : cursorModeValue(next)
    }
    mouseVel.set(0, 0)
    resetTrail()
  },
)

onMounted(() => {
  const el = containerRef.value
  if (!el) return

  try {
    renderer = new THREE.WebGLRenderer({
      alpha: false,
      antialias: false,
      powerPreference: 'high-performance',
    })
  } catch {
    isSupported.value = false
    return
  }

  const gl = renderer.getContext()
  const range = gl.getParameter(gl.ALIASED_POINT_SIZE_RANGE) as Float32Array | number[] | null
  hwMaxPointSize = range && range[1] ? Number(range[1]) : 128

  renderer.setClearColor(0x000000, 1)
  renderer.domElement.className = 'canopy-webgl'
  el.appendChild(renderer.domElement)

  scene = new THREE.Scene()
  camera = new THREE.PerspectiveCamera(48, 16 / 9, 0.1, 40)
  camera.position.set(0, 0.15, 7.6)

  const initialColors = PALETTES[props.palette]
  const isCompact = window.innerWidth < 768
  const dpr = Math.min(window.devicePixelRatio || 1, 2)
  geometry = buildGeometry(isCompact)

  const nextUniforms: CanopyUniforms = {
    uTime: { value: 0 },
    uPixelRatio: { value: dpr },
    uMaxPointSize: { value: Math.min(hwMaxPointSize, 220 * dpr) },
    uFocusDist: { value: 7.7 },
    uAspect: { value: 16 / 9 },
    uFly: { value: props.fly ? 1 : 0 },
    uCenterMinAlpha: { value: props.overText ? 0.28 : 0.14 },
    uCursorMode: { value: cursorModeValue(props.cursorEffect) },
    uMouse: { value: new THREE.Vector2(0, 0) },
    uMouseVel: { value: new THREE.Vector2(0, 0) },
    uMouseEnergy: { value: 0 },
    uColBase: { value: new THREE.Color(initialColors.base) },
    uColMid: { value: new THREE.Color(initialColors.mid) },
    uColBright: { value: new THREE.Color(initialColors.bright) },
    uColWarm: { value: new THREE.Color(initialColors.warm) },
    uColAccent: { value: new THREE.Color(initialColors.accent) },
    uColHover: { value: new THREE.Color(initialColors.hover) },
  }
  uniforms = nextUniforms

  material = new THREE.ShaderMaterial({
    vertexShader: VERTEX_SHADER,
    fragmentShader: FRAGMENT_SHADER_FULL,
    transparent: true,
    depthWrite: false,
    blending: THREE.AdditiveBlending,
    uniforms: nextUniforms,
  })

  points = new THREE.Points(geometry, material)
  points.renderOrder = 1
  scene.add(points)

  // Dedicated cursor trail layer (sakura petals & pollen specks)
  trailGeometry = new THREE.BufferGeometry()
  trailPosAttr = new THREE.BufferAttribute(trailPositions, 3).setUsage(THREE.DynamicDrawUsage)
  trailSizeAttr = new THREE.BufferAttribute(trailSizes, 1).setUsage(THREE.DynamicDrawUsage)
  trailAlphaAttr = new THREE.BufferAttribute(trailAlphas, 1).setUsage(THREE.DynamicDrawUsage)
  trailAngleAttr = new THREE.BufferAttribute(trailAngles, 1).setUsage(THREE.DynamicDrawUsage)
  trailKindAttr = new THREE.BufferAttribute(trailKinds, 1).setUsage(THREE.DynamicDrawUsage)
  trailColorMixAttr = new THREE.BufferAttribute(trailColorMix, 1).setUsage(THREE.DynamicDrawUsage)

  trailGeometry.setAttribute('position', trailPosAttr)
  trailGeometry.setAttribute('aSize', trailSizeAttr)
  trailGeometry.setAttribute('aAlpha', trailAlphaAttr)
  trailGeometry.setAttribute('aAngle', trailAngleAttr)
  trailGeometry.setAttribute('aKind', trailKindAttr)
  trailGeometry.setAttribute('aColorMix', trailColorMixAttr)

  const nextTrailUniforms: TrailUniforms = {
    uPixelRatio: { value: dpr },
    uMaxPointSize: { value: Math.min(hwMaxPointSize, 220 * dpr) },
    uCenterMinAlpha: { value: props.overText ? 0.52 : 0.34 },
    uColMid: { value: new THREE.Color(initialColors.mid) },
    uColBright: { value: new THREE.Color(initialColors.bright) },
    uColWarm: { value: new THREE.Color(initialColors.warm) },
    uColAccent: { value: new THREE.Color(initialColors.accent) },
  }
  trailUniforms = nextTrailUniforms

  trailMaterial = new THREE.ShaderMaterial({
    vertexShader: TRAIL_VERTEX_SHADER,
    fragmentShader: TRAIL_FRAGMENT_SHADER,
    transparent: true,
    depthWrite: false,
    depthTest: false,
    blending: THREE.NormalBlending,
    uniforms: nextTrailUniforms,
  })

  trailPoints = new THREE.Points(trailGeometry, trailMaterial)
  trailPoints.frustumCulled = false
  trailPoints.renderOrder = 2
  scene.add(trailPoints)

  handleResize()
  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(handleResize)
    resizeObserver.observe(el)
  } else {
    window.addEventListener('resize', handleResize)
  }

  window.addEventListener('pointermove', handlePointerMove, { passive: true })
  window.addEventListener('pointerleave', handlePointerLeave)

  reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  if (reducedMotion && uniforms) {
    uniforms.uCursorMode.value = 0
  }
  isPageVisible = !document.hidden
  isInViewport = true
  isContextLost = false

  if (typeof IntersectionObserver !== 'undefined') {
    intersectionObserver = new IntersectionObserver(
      (entries) => {
        const entry = entries[0]
        if (!entry) return
        isInViewport = entry.isIntersecting
        syncLoopState()
      },
      { threshold: 0 },
    )
    intersectionObserver.observe(el)
  }

  document.addEventListener('visibilitychange', handleVisibilityChange)
  renderer.domElement.addEventListener('webglcontextlost', handleContextLost)
  renderer.domElement.addEventListener('webglcontextrestored', handleContextRestored)

  syncLoopState()
})

onBeforeUnmount(() => {
  stopLoop()
  resizeObserver?.disconnect()
  intersectionObserver?.disconnect()
  document.removeEventListener('visibilitychange', handleVisibilityChange)
  window.removeEventListener('resize', handleResize)
  window.removeEventListener('pointermove', handlePointerMove)
  window.removeEventListener('pointerleave', handlePointerLeave)

  if (points && scene) scene.remove(points)
  if (trailPoints && scene) scene.remove(trailPoints)
  geometry?.dispose()
  material?.dispose()
  trailGeometry?.dispose()
  trailMaterial?.dispose()

  if (renderer) {
    renderer.domElement.removeEventListener('webglcontextlost', handleContextLost)
    renderer.domElement.removeEventListener('webglcontextrestored', handleContextRestored)
    renderer.domElement.remove()
    renderer.dispose()
  }

  intersectionObserver = null
  resizeObserver = null
  renderer = null
  scene = null
  camera = null
  geometry = null
  material = null
  uniforms = null
  points = null
  trailGeometry = null
  trailMaterial = null
  trailUniforms = null
  trailPoints = null
  trailPosAttr = null
  trailSizeAttr = null
  trailAlphaAttr = null
  trailAngleAttr = null
  trailKindAttr = null
  trailColorMixAttr = null
})
</script>

<template>
  <div
    v-if="isSupported"
    ref="containerRef"
    class="canopy-layer"
    :class="{ 'canopy-layer--front': overText }"
    aria-hidden="true"
  ></div>
</template>

<style scoped>
.canopy-layer {
  position: absolute;
  inset: 0;
  z-index: 3;
  pointer-events: none;
  mix-blend-mode: screen;
  overflow: hidden;
}

.canopy-layer--front {
  z-index: 15;
}

.canopy-layer :deep(.canopy-webgl) {
  display: block;
  width: 100%;
  height: 100%;
}
</style>
