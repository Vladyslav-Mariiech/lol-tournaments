import { ref, onUnmounted, type Ref } from 'vue'
import type { DraftState } from '@/types/draft'

export function useDraftRealtime(
  tournamentId: number,
  state: Ref<DraftState | null>,
  isBusy: Ref<boolean>,
  onRefreshFallback: () => Promise<void>,
) {
  const isRealtimeConnected = ref(false)
  let eventSource: EventSource | null = null
  let fallbackTimer: number | null = null

  function connect() {
    const topic = `/tournaments/${tournamentId}/draft`
    const url = `/.well-known/mercure?match=${encodeURIComponent(topic)}`

    eventSource = new EventSource(url)

    eventSource.onopen = () => {
      isRealtimeConnected.value = true
    }

    eventSource.onmessage = (event: MessageEvent) => {
      try {
        const updated = JSON.parse(event.data) as DraftState
        if (updated && typeof updated.initialized === 'boolean') {
          if (typeof updated.canManage !== 'boolean' && typeof state.value?.canManage === 'boolean') {
            updated.canManage = state.value.canManage
          }
          state.value = updated
        }
      } catch {
        onRefreshFallback()
      }
    }

    eventSource.onerror = () => {
      isRealtimeConnected.value = false
    }

    document.addEventListener('visibilitychange', handleVisibilityChange)

    fallbackTimer = window.setInterval(() => {
      if (!isRealtimeConnected.value && !isBusy.value && state.value) {
        if (state.value.initialized && state.value.currentPick === null) return
        onRefreshFallback()
      }
    }, 2500)
  }

  function handleVisibilityChange() {
    if (!document.hidden && !isBusy.value) {
      onRefreshFallback()
    }
  }

  function disconnect() {
    if (eventSource) {
      eventSource.close()
      eventSource = null
    }
    if (fallbackTimer !== null) {
      window.clearInterval(fallbackTimer)
      fallbackTimer = null
    }
    document.removeEventListener('visibilitychange', handleVisibilityChange)
  }

  onUnmounted(disconnect)

  return {
    isRealtimeConnected,
    connect,
    disconnect,
  }
}
