<script setup lang="ts">
import { useNotificationsStore } from '@/stores/notifications'

const notifications = useNotificationsStore()
</script>

<template>
  <Teleport to="body">
    <div v-if="notifications.toasts.length > 0" class="app-toast-stack" aria-live="polite">
      <TransitionGroup name="toast-slide">
        <div
          v-for="toast in notifications.toasts"
          :key="toast.id"
          class="app-toast-item"
          :class="toast.variant"
          role="status"
          @click="notifications.remove(toast.id)"
        >
          <span class="toast-indicator" aria-hidden="true"></span>
          <span class="toast-text">{{ toast.message }}</span>
          <button
            type="button"
            class="toast-close"
            aria-label="Close"
            @click.stop="notifications.remove(toast.id)"
          >
            ✕
          </button>
        </div>
      </TransitionGroup>
    </div>
  </Teleport>
</template>

<style scoped>
.app-toast-stack {
  position: fixed;
  right: 22px;
  bottom: 22px;
  z-index: 160;
  display: flex;
  flex-direction: column;
  gap: 8px;
  max-width: min(380px, calc(100vw - 32px));
  pointer-events: none;
}

.app-toast-item {
  pointer-events: auto;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 11px 14px;
  border-radius: 10px;
  background: rgba(14, 12, 24, 0.96);
  border: 1px solid rgba(216, 195, 165, 0.32);
  box-shadow: 0 14px 36px rgba(0, 0, 0, 0.72);
  backdrop-filter: blur(14px);
  color: #f4f1f8;
  font-size: 13px;
  line-height: 1.4;
  cursor: pointer;
}

.app-toast-item.success {
  border-color: rgba(52, 211, 153, 0.45);
}

.app-toast-item.error {
  border-color: rgba(225, 29, 72, 0.55);
}

.toast-indicator {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  flex-shrink: 0;
  background: #d8c3a5;
}

.app-toast-item.success .toast-indicator {
  background: #34d399;
  box-shadow: 0 0 8px rgba(52, 211, 153, 0.75);
}

.app-toast-item.error .toast-indicator {
  background: #e11d48;
  box-shadow: 0 0 8px rgba(225, 29, 72, 0.75);
}

.toast-text {
  flex: 1;
  min-width: 0;
}

.toast-close {
  background: transparent;
  border: 0;
  color: #8f899e;
  font-size: 11px;
  padding: 2px 4px;
  cursor: pointer;
}

.toast-close:hover {
  color: #f4f1f8;
}

.toast-slide-enter-active,
.toast-slide-leave-active {
  transition: all 0.22s ease;
}

.toast-slide-enter-from,
.toast-slide-leave-to {
  opacity: 0;
  transform: translateY(10px) scale(0.98);
}
</style>
