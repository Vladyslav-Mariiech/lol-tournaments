import { ref, onUnmounted } from 'vue'

export function useTopicRealtime(
  topic: string,
  onEvent: () => void | Promise<void>,
  fallbackIntervalMs = 3000,
) {
  const isConnected = ref(false)
  let eventSource: EventSource | null = null
  let fallbackTimer: number | null = null
  let isStarted = false

  function openStream() {
    if (eventSource && eventSource.readyState !== EventSource.CLOSED) {
      return
    }
    if (eventSource) {
      eventSource.close()
      eventSource = null
    }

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
  }

  function connect() {
    if (isStarted) {
      openStream()
      return
    }
    isStarted = true
    openStream()

    document.addEventListener('visibilitychange', handleVisibilityChange)
    window.addEventListener('online', handleOnline)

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
      openStream()
      void onEvent()
    }
  }

  function handleOnline() {
    openStream()
    void onEvent()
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
    isStarted = false
    document.removeEventListener('visibilitychange', handleVisibilityChange)
    window.removeEventListener('online', handleOnline)
  }

  onUnmounted(disconnect)

  return {
    isConnected,
    connect,
    disconnect,
  }
}
