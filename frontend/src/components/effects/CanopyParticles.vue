<script setup lang="ts">
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'
import * as THREE from 'three'

export type CanopyPalette = 'crimson' | 'lilac'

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
  uMouse: THREE.IUniform<THREE.Vector2>
  uMouseEnergy: THREE.IUniform<number>
  uColBase: THREE.IUniform<THREE.Color>
  uColMid: THREE.IUniform<THREE.Color>
  uColBright: THREE.IUniform<THREE.Color>
  uColWarm: THREE.IUniform<THREE.Color>
  uColAccent: THREE.IUniform<THREE.Color>
  uColHover: THREE.IUniform<THREE.Color>
}

const props = withDefaults(
  defineProps<{
    palette?: CanopyPalette
    fly?: boolean
    overText?: boolean
  }>(),
  {
    palette: 'crimson',
    fly: false,
    overText: false,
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

const VERTEX_SHADER = `
  uniform float uTime;
  uniform float uPixelRatio;
  uniform float uMaxPointSize;
  uniform float uFocusDist;
  uniform float uAspect;
  uniform float uFly;
  uniform float uCenterMinAlpha;
  uniform vec2 uMouse;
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

      vec2 diff = ndc - uMouse;
      diff.x *= uAspect;
      float d = length(diff);
      float falloff = smoothstep(0.68, 0.0, d);
      hover = falloff * falloff * uMouseEnergy;

      // Subtle breathing flutter under the cursor without pushing particles away
      if (hover > 0.001 && aKind < 3.5) {
        pos.y += sin(uTime * 1.9 + aSeed * 12.566) * 0.03 * hover;
        pos.x += cos(uTime * 1.4 + aSeed * 9.4248) * 0.02 * hover;
        mvPos = modelViewMatrix * vec4(pos, 1.0);
        clipPos = projectionMatrix * mvPos;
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
      // Soft haze blobs
      alpha = 0.075 + 0.042 * aSeed;
    } else if (aKind > 2.5) {
      // Gentle pollen motes
      alpha = 0.66 * twinkle;
    } else if (aKind > 1.5) {
      // Falling petals
      alpha = 0.62;
    } else if (aKind > 0.5) {
      // Creamy bokeh orbs
      alpha = 0.17 + 0.10 * aSeed;
    } else {
      // Hanging cluster petals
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

    float hoverExpand = aKind > 3.5 ? 1.0 + hover * 0.12 : 1.0 + hover * 0.22;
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

const FRAGMENT_SHADER = `
  precision mediump float;

  uniform vec3 uColHover;

  varying vec3 vColor;
  varying float vBlur;
  varying float vHover;
  varying float vKind;
  varying float vAngle;
  varying float vAlpha;

  void main() {
    vec2 uv = gl_PointCoord - 0.5;
    float discDist = length(uv);
    if (discDist > 0.5) discard;

    float shape = 0.0;

    if (vKind > 3.5) {
      // Smooth volumetric haze cloud
      float h = smoothstep(0.5, 0.0, discDist);
      shape = h * h * h;
    } else if (vKind > 2.5) {
      // Subtle glowing pollen mote (no harsh pinprick)
      float core = exp(-discDist * discDist * 10.5);
      float halo = smoothstep(0.5, 0.0, discDist);
      shape = core * 0.7 + halo * halo * 0.3;
    } else {
      float s = sin(vAngle);
      float c = cos(vAngle);
      vec2 ruv = vec2(c * uv.x - s * uv.y, s * uv.x + c * uv.y);

      // Soft tapered petal shape
      vec2 puv = vec2(ruv.x * (1.42 + 0.32 * ruv.y), ruv.y);
      float petalDist = length(puv);
      float petalEdge = smoothstep(0.47, 0.11, petalDist);
      float petalCore = smoothstep(0.47, 0.0, petalDist);
      float petalShape = mix(petalEdge * 0.72, petalCore, 0.45);

      // Smooth ringless bokeh disc
      float d = smoothstep(0.5, 0.0, discDist);
      float bokehShape = d * d * (1.2 - 0.2 * d);

      shape = mix(petalShape, bokehShape, smoothstep(0.14, 0.68, vBlur));
    }

    vec3 finalColor = mix(vColor, uColHover, clamp(vHover * 0.42, 0.0, 0.48));
    float intensity = aGlowBoost(vKind, vHover);
    float blurAtten = vKind > 3.5 ? 1.0 : mix(1.0, 0.5, vBlur * 0.8);
    float alpha = clamp(shape * vAlpha * blurAtten * intensity, 0.0, 0.85);

    if (alpha < 0.003) discard;
    gl_FragColor = vec4(finalColor * alpha, 1.0);
  }
`

// Helper inserted cleanly right above main() so GLSL stays readable
const FRAGMENT_SHADER_FULL = FRAGMENT_SHADER.replace(
  '  void main() {',
  `  float aGlowBoost(float kind, float hover) {
    float mult = kind > 3.5 ? 0.28 : 0.48;
    return 1.0 + hover * mult;
  }

  void main() {`,
)

const containerRef = ref<HTMLElement | null>(null)
const isSupported = ref(true)

let renderer: THREE.WebGLRenderer | null = null
let scene: THREE.Scene | null = null
let camera: THREE.PerspectiveCamera | null = null
let geometry: THREE.BufferGeometry | null = null
let material: THREE.ShaderMaterial | null = null
let uniforms: CanopyUniforms | null = null
let points: THREE.Points | null = null
let resizeObserver: ResizeObserver | null = null
let intersectionObserver: IntersectionObserver | null = null
let hwMaxPointSize = 128
let rafId = 0
let lastTime = 0
let elapsed = 0
let flyCurrent = 0
let mouseEnergy = 0
let mouseEnergyTarget = 0
let isInViewport = true
let isPageVisible = true
let isContextLost = false
let reducedMotion = false

const mouseTarget = new THREE.Vector2(-2, -2)
const mouseSmooth = new THREE.Vector2(-2, -2)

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
      // Sculpted tapering raceme silhouette with organic S-curve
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

  // Creamy peripheral bokeh orbs (no rings)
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

  // Soft glowing pollen motes (fewer, calmer)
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
  if (!uniforms) return
  const colors = PALETTES[palette]
  uniforms.uColBase.value.set(colors.base)
  uniforms.uColMid.value.set(colors.mid)
  uniforms.uColBright.value.set(colors.bright)
  uniforms.uColWarm.value.set(colors.warm)
  uniforms.uColAccent.value.set(colors.accent)
  uniforms.uColHover.value.set(colors.hover)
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

  uniforms.uAspect.value = width / height
  uniforms.uPixelRatio.value = dpr
  uniforms.uMaxPointSize.value = Math.min(hwMaxPointSize, 220 * dpr)
}

function handlePointerMove(e: PointerEvent) {
  if (!containerRef.value || !canRender()) return
  const rect = containerRef.value.getBoundingClientRect()
  if (rect.width <= 0 || rect.height <= 0) return
  mouseTarget.x = ((e.clientX - rect.left) / rect.width) * 2 - 1
  mouseTarget.y = -((e.clientY - rect.top) / rect.height) * 2 + 1
  mouseEnergyTarget = 1
}

function handlePointerLeave() {
  mouseEnergyTarget = 0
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

  mouseSmooth.x += (mouseTarget.x - mouseSmooth.x) * Math.min(1, dt * 4.5)
  mouseSmooth.y += (mouseTarget.y - mouseSmooth.y) * Math.min(1, dt * 4.5)
  mouseEnergy += (mouseEnergyTarget - mouseEnergy) * Math.min(1, dt * 3.0)

  const parallaxScale = reducedMotion ? 0 : 1
  const mx = mouseEnergy > 0.01 ? mouseSmooth.x : 0
  const my = mouseEnergy > 0.01 ? mouseSmooth.y : 0

  camera.position.x = mx * 0.38 * parallaxScale
  camera.position.y = 0.15 + my * 0.22 * parallaxScale
  camera.position.z = 7.6 - flyCurrent * 1.15
  camera.lookAt(mx * 0.1 * parallaxScale, -0.05 + my * 0.07 * parallaxScale, 0)

  uniforms.uTime.value = elapsed
  uniforms.uFly.value = flyCurrent
  uniforms.uMouse.value.copy(mouseSmooth)
  uniforms.uMouseEnergy.value = mouseEnergy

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
    uMouse: { value: new THREE.Vector2(-2, -2) },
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
  scene.add(points)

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
  geometry?.dispose()
  material?.dispose()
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
