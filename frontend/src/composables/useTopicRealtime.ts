import { ref, onUnmounted } from 'vue'

export function useTopicRealtime(
  topic: string,
  onEvent: () => void | Promise<void>,
  fallbackIntervalMs = 3000,
) {
  const isConnected = ref(false)
  let eventSource: EventSource | null = null
  let fallbackTimer: number | null = null

  function connect() {
    if (eventSource) return
    const url = `/.well-known/mercure?topic=${encodeURIComponent(topic)}`
    eventSource = new EventSource(url)

    eventSource.onopen = () => {
      isConnected.value = true
    }

    eventSource.onmessage = () => {
      void onEvent()
    }

    eventSource.onerror = () => {
      isConnected.value = false
    }

    document.addEventListener('visibilitychange', handleVisibilityChange)

    if (fallbackIntervalMs > 0) {
      fallbackTimer = window.setInterval(() => {
        if (!isConnected.value && !document.hidden) {
          void onEvent()
        }
      }, fallbackIntervalMs)
    }
  }

  function handleVisibilityChange() {
    if (!document.hidden) {
      void onEvent()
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
    isConnected.value = false
    document.removeEventListener('visibilitychange', handleVisibilityChange)
  }

  onUnmounted(disconnect)

  return {
    isConnected,
    connect,
    disconnect,
  }
}
