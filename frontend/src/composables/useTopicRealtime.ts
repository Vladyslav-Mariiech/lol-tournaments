import { ref, onUnmounted } from 'vue'

type RealtimeCallback = () => void | Promise<void>

interface TopicSubscription {
  topic: string
  callback: RealtimeCallback
  connectedRef: ReturnType<typeof ref<boolean>>
}

const subscriptions = new Map<number, TopicSubscription>()
let nextSubId = 1
let sharedEventSource: EventSource | null = null
let activeUrl = ''
let syncTimer: number | null = null
let globalListenersAttached = false

function buildHubUrl(): string {
  const uniqueTopics = Array.from(new Set(Array.from(subscriptions.values()).map((s) => s.topic)))
  const query = uniqueTopics.map((topic) => `match=${encodeURIComponent(topic)}`).join('&')
  return `/.well-known/mercure?${query}`
}

function setAllConnected(connected: boolean) {
  for (const sub of subscriptions.values()) {
    sub.connectedRef.value = connected
  }
}

function closeSharedStream() {
  if (sharedEventSource) {
    sharedEventSource.close()
    sharedEventSource = null
  }
  activeUrl = ''
  setAllConnected(false)
}

function notifyAllSubscribers() {
  for (const sub of Array.from(subscriptions.values())) {
    void sub.callback()
  }
}

function syncSharedStream(forceReconnect = false) {
  if (syncTimer !== null) {
    window.clearTimeout(syncTimer)
    syncTimer = null
  }

  if (subscriptions.size === 0) {
    closeSharedStream()
    return
  }

  const nextUrl = buildHubUrl()
  if (
    !forceReconnect &&
    sharedEventSource &&
    sharedEventSource.readyState !== EventSource.CLOSED &&
    activeUrl === nextUrl
  ) {
    return
  }

  closeSharedStream()
  activeUrl = nextUrl
  const es = new EventSource(nextUrl)
  sharedEventSource = es

  es.onopen = () => {
    if (sharedEventSource === es) {
      setAllConnected(true)
    }
  }

  es.onmessage = () => {
    if (sharedEventSource === es) {
      notifyAllSubscribers()
    }
  }

  es.onerror = () => {
    if (sharedEventSource === es) {
      setAllConnected(false)
    }
  }
}

function scheduleSyncStream() {
  if (syncTimer !== null) {
    window.clearTimeout(syncTimer)
  }
  syncTimer = window.setTimeout(() => {
    syncSharedStream(false)
  }, 30)
}

function handleGlobalVisibilityChange() {
  if (!document.hidden && subscriptions.size > 0) {
    syncSharedStream(false)
    notifyAllSubscribers()
  }
}

function handleGlobalOnline() {
  if (subscriptions.size > 0) {
    syncSharedStream(true)
    notifyAllSubscribers()
  }
}

function ensureGlobalListeners() {
  if (globalListenersAttached) return
  globalListenersAttached = true
  document.addEventListener('visibilitychange', handleGlobalVisibilityChange)
  window.addEventListener('online', handleGlobalOnline)
}

export function useTopicRealtime(
  topic: string,
  onEvent: RealtimeCallback,
  fallbackIntervalMs = 3000,
) {
  const isConnected = ref(false)
  let subId: number | null = null
  let fallbackTimer: number | null = null

  function connect() {
    ensureGlobalListeners()

    if (subId === null) {
      subId = nextSubId++
      subscriptions.set(subId, {
        topic,
        callback: onEvent,
        connectedRef: isConnected,
      })
      scheduleSyncStream()
    } else {
      const existing = subscriptions.get(subId)
      if (existing) {
        existing.topic = topic
        existing.callback = onEvent
      }
      if (sharedEventSource && sharedEventSource.readyState === EventSource.OPEN) {
        isConnected.value = true
      }
      scheduleSyncStream()
    }

    if (fallbackIntervalMs > 0 && fallbackTimer === null) {
      fallbackTimer = window.setInterval(() => {
        if (!isConnected.value && !document.hidden) {
          void onEvent()
        }
      }, fallbackIntervalMs)
    }
  }

  function disconnect() {
    if (subId !== null) {
      subscriptions.delete(subId)
      subId = null
      scheduleSyncStream()
    }
    if (fallbackTimer !== null) {
      window.clearInterval(fallbackTimer)
      fallbackTimer = null
    }
    isConnected.value = false
  }

  onUnmounted(disconnect)

  return {
    isConnected,
    connect,
    disconnect,
  }
}
