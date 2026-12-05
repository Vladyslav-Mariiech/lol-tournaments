import { ref } from 'vue'

const STORAGE_KEY = 'lol_tournaments_draft_muted'

export function useDraftSounds() {
  const isMuted = ref<boolean>(localStorage.getItem(STORAGE_KEY) === 'true')
  let audioCtx: AudioContext | null = null

  function getContext(): AudioContext | null {
    if (isMuted.value || typeof window === 'undefined') return null
    if (!audioCtx) {
      const Ctx = window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext
      if (Ctx) audioCtx = new Ctx()
    }
    if (audioCtx && audioCtx.state === 'suspended') {
      audioCtx.resume().catch(() => {})
    }
    return audioCtx
  }

  function toggleMute() {
    isMuted.value = !isMuted.value
    localStorage.setItem(STORAGE_KEY, String(isMuted.value))
    if (!isMuted.value) {
      playPickLockSound()
    }
  }

  function playPickLockSound() {
    const ctx = getContext()
    if (!ctx) return

    const now = ctx.currentTime
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()

    osc.type = 'triangle'
    osc.frequency.setValueAtTime(175, now)
    osc.frequency.exponentialRampToValueAtTime(52, now + 0.22)

    gain.gain.setValueAtTime(0.22, now)
    gain.gain.exponentialRampToValueAtTime(0.001, now + 0.24)

    osc.connect(gain)
    gain.connect(ctx.destination)

    osc.start(now)
    osc.stop(now + 0.25)
  }

  function playYourTurnSound() {
    const ctx = getContext()
    if (!ctx) return

    const notes = [523.25, 659.25, 783.99] // C5 -> E5 -> G5
    notes.forEach((freq, idx) => {
      const start = ctx.currentTime + idx * 0.09
      const osc = ctx.createOscillator()
      const gain = ctx.createGain()

      osc.type = 'sine'
      osc.frequency.setValueAtTime(freq, start)

      gain.gain.setValueAtTime(0.14, start)
      gain.gain.exponentialRampToValueAtTime(0.001, start + 0.35)

      osc.connect(gain)
      gain.connect(ctx.destination)

      osc.start(start)
      osc.stop(start + 0.36)
    })
  }

  return {
    isMuted,
    toggleMute,
    playPickLockSound,
    playYourTurnSound,
  }
}
