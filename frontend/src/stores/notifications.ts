import { ref } from 'vue'
import { defineStore } from 'pinia'

export type ToastVariant = 'info' | 'success' | 'error'

export interface AppToast {
  id: number
  message: string
  variant: ToastVariant
}

export const useNotificationsStore = defineStore('notifications', () => {
  const toasts = ref<AppToast[]>([])
  let nextId = 1

  function remove(id: number) {
    const idx = toasts.value.findIndex((item) => item.id === id)
    if (idx !== -1) {
      toasts.value.splice(idx, 1)
    }
  }

  function push(message: string, variant: ToastVariant = 'info', durationMs = 4200): number {
    const existing = toasts.value.find((item) => item.message === message && item.variant === variant)
    if (existing) return existing.id
    const id = nextId++
    toasts.value.push({ id, message, variant })
    if (durationMs > 0) {
      window.setTimeout(() => remove(id), durationMs)
    }
    return id
  }

  function success(message: string, durationMs = 3600) {
    return push(message, 'success', durationMs)
  }

  function error(message: string, durationMs = 5200) {
    return push(message, 'error', durationMs)
  }

  function info(message: string, durationMs = 3800) {
    return push(message, 'info', durationMs)
  }

  return {
    toasts,
    push,
    success,
    error,
    info,
    remove,
  }
})
