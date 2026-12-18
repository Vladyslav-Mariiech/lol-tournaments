<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'

const STEP_KEYS = [
  'registration',
  'checkin',
  'init',
  'rank_check',
  'ready_check',
  'live_draft',
  'bracket',
] as const

const props = withDefaults(
  defineProps<{
    show: boolean
    tournamentId: number
    status: string
    draftLobbyPhase?: string | null
    draftInitialized?: boolean
    draftFinished?: boolean
    confirmedCount?: number
    pendingCount?: number
    standbyCount?: number
    captainsCount?: number
    maxTeams?: number
    canManage?: boolean
  }>(),
  {
    draftLobbyPhase: null,
    draftInitialized: false,
    draftFinished: false,
    confirmedCount: 0,
    pendingCount: 0,
    standbyCount: 0,
    captainsCount: 0,
    maxTeams: 4,
    canManage: false,
  },
)

const emit = defineEmits<{
  close: []
  'open-rules': []
}>()

const { t } = useI18n({ useScope: 'global' })
const isDev = import.meta.env.DEV
const copiedIdx = ref<number | null>(null)
let copyTimer: number | null = null

const currentStepIndex = computed(() => {
  if (props.status === 'completed') return STEP_KEYS.length
  if (props.status === 'active' || props.draftFinished) return 6
  if (props.draftInitialized) {
    const phase = props.draftLobbyPhase ?? 'live'
    if (phase === 'checking_ranks' || phase === 'rolling_ties') return 3
    if (phase === 'ready_check') return 4
    if (phase === 'live') return 5
    return 3
  }
  if (props.status === 'draft' || props.status === 'drafting') return 5
  if (props.status === 'closed') return 2
  if (props.status === 'checkin') return 1
  return 0
})

const steps = computed(() =>
  STEP_KEYS.map((key, idx) => ({
    key,
    num: String(idx + 1).padStart(2, '0'),
    state:
      idx < currentStepIndex.value
        ? 'done'
        : idx === currentStepIndex.value
          ? 'active'
          : 'pending',
    title: t(`tournamentHub.flow.steps.${key}.title`),
    actor: t(`tournamentHub.flow.steps.${key}.actor`),
    desc: t(`tournamentHub.flow.steps.${key}.desc`),
    action: t(`tournamentHub.flow.steps.${key}.action`),
  })),
)

const showDraftLink = computed(
  () =>
    props.draftInitialized ||
    ['draft', 'drafting', 'active', 'completed'].includes(props.status) ||
    (props.canManage && props.status === 'closed'),
)

const showBracketLink = computed(
  () => props.draftFinished || ['active', 'completed'].includes(props.status),
)

const devCommands = computed(() => [
  {
    label: 'Status',
    cmd: `docker compose exec -T backend php bin/console app:dev:tournament-flow ${props.tournamentId} --status`,
  },
  {
    label: 'Check-in + close',
    cmd: `docker compose exec -T backend php bin/console app:dev:tournament-flow ${props.tournamentId} --step=advance`,
  },
  {
    label: 'Init draft',
    cmd: `docker compose exec -T backend php bin/console app:dev:tournament-flow ${props.tournamentId} --step=init --teams=${props.maxTeams || 4}`,
  },
  {
    label: 'Ranks -> rolls -> ready -> launch',
    cmd: `docker compose exec -T backend php bin/console app:dev:tournament-flow ${props.tournamentId} --step=advance --launch`,
  },
  {
    label: 'Auto-pick all',
    cmd: `docker compose exec -T backend php bin/console app:dev:tournament-flow ${props.tournamentId} --step=autopick`,
  },
])

async function copyCommand(cmd: string, idx: number) {
  try {
    await navigator.clipboard?.writeText(cmd)
    copiedIdx.value = idx
    if (copyTimer !== null) window.clearTimeout(copyTimer)
    copyTimer = window.setTimeout(() => {
      copiedIdx.value = null
    }, 1500)
  } catch {
    // ignore clipboard errors on non-HTTPS origins
  }
}

function handleKeydown(e: KeyboardEvent) {
  if (props.show && e.key === 'Escape') {
    emit('close')
  }
}

onMounted(() => {
  window.addEventListener('keydown', handleKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeydown)
  if (copyTimer !== null) window.clearTimeout(copyTimer)
})
</script>

<template>
  <Teleport to="body">
    <div v-if="show" class="flow-backdrop" @click.self="emit('close')">
      <div
        class="flow-dialog"
        role="dialog"
        aria-modal="true"
        :aria-label="t('tournamentHub.flow.title')"
      >
        <div class="flow-head">
          <div>
            <span class="flow-eyebrow">{{ t('tournamentHub.flow.eyebrow') }}</span>
            <h2 class="flow-title">{{ t('tournamentHub.flow.title') }}</h2>
            <p class="flow-subtitle">{{ t('tournamentHub.flow.subtitle') }}</p>
          </div>
          <button
            type="button"
            class="flow-close-btn"
            :aria-label="t('tournamentHub.flow.closeBtn')"
            @click="emit('close')"
          >
            ✕
          </button>
        </div>

        <div class="flow-metrics">
          <span class="flow-metric ok">
            {{ confirmedCount }} {{ t('tournamentHub.flow.summaryConfirmed') }}
          </span>
          <span class="flow-metric wait">
            {{ pendingCount }} {{ t('tournamentHub.flow.summaryPending') }}
          </span>
          <span v-if="standbyCount > 0" class="flow-metric standby">
            {{ standbyCount }} {{ t('tournamentHub.flow.summaryStandby') }}
          </span>
          <span class="flow-metric neutral">
            {{ captainsCount }} / {{ maxTeams }} {{ t('tournamentHub.flow.summaryCaptains') }}
          </span>
        </div>

        <ol class="flow-steps-list">
          <li
            v-for="step in steps"
            :key="step.key"
            class="flow-step-row"
            :class="`is-${step.state}`"
          >
            <span class="flow-step-num">
              <svg v-if="step.state === 'done'" width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                <path d="M3.2 8.4L6.4 11.6L12.8 4.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
              <template v-else>{{ step.num }}</template>
            </span>

            <div class="flow-step-body">
              <div class="flow-step-top">
                <strong>{{ step.title }}</strong>
                <div class="flow-step-badges">
                  <span class="flow-actor-pill">{{ step.actor }}</span>
                  <span class="flow-state-pill" :class="`is-${step.state}`">
                    {{
                      step.state === 'done'
                        ? t('tournamentHub.flow.statusDone')
                        : step.state === 'active'
                          ? t('tournamentHub.flow.statusActive')
                          : t('tournamentHub.flow.statusPending')
                    }}
                  </span>
                </div>
              </div>
              <p class="flow-step-desc">{{ step.desc }}</p>
              <p class="flow-step-action">
                <span>{{ t('tournamentHub.flow.actionLabel') }}:</span> {{ step.action }}
              </p>
            </div>
          </li>
        </ol>

        <details v-if="isDev" class="flow-dev-box">
          <summary>{{ t('tournamentHub.flow.devTitle') }}</summary>
          <p class="flow-dev-note">{{ t('tournamentHub.flow.devNote') }}</p>
          <div class="flow-dev-list">
            <div v-for="(item, idx) in devCommands" :key="item.label" class="flow-dev-item">
              <span class="flow-dev-label">{{ item.label }}</span>
              <div class="flow-dev-cmd-row">
                <code>{{ item.cmd }}</code>
                <button
                  type="button"
                  class="flow-copy-btn"
                  @click="copyCommand(item.cmd, idx)"
                >
                  {{ copiedIdx === idx ? '✓' : 'Copy' }}
                </button>
              </div>
            </div>
          </div>
        </details>

        <div class="flow-footer">
          <button type="button" class="flow-btn ghost" @click="emit('open-rules')">
            {{ t('tournamentHub.flow.openRulesBtn') }}
          </button>

          <div class="flow-footer-right">
            <router-link
              v-if="showDraftLink"
              :to="`/tournaments/${tournamentId}/draft`"
              class="flow-btn primary"
              @click="emit('close')"
            >
              {{ t('tournamentHub.flow.openDraftBtn') }} →
            </router-link>
            <router-link
              v-if="showBracketLink"
              :to="`/tournaments/${tournamentId}/bracket`"
              class="flow-btn secondary"
              @click="emit('close')"
            >
              {{ t('tournamentHub.flow.openBracketBtn') }} →
            </router-link>
            <button type="button" class="flow-btn ghost" @click="emit('close')">
              {{ t('tournamentHub.flow.closeBtn') }}
            </button>
          </div>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.flow-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
  background: rgba(5, 4, 9, 0.78);
  backdrop-filter: blur(4px);
}

.flow-dialog {
  width: min(760px, 100%);
  max-height: 88vh;
  overflow-y: auto;
  border-radius: 14px;
  background: rgba(var(--bg-deep-rgb), 0.96);
  border: 1px solid rgba(255, 255, 255, 0.12);
  padding: 22px 24px;
  color: var(--text-primary);
  box-shadow: 0 24px 64px rgba(0, 0, 0, 0.6);
}

.flow-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 14px;
}

.flow-eyebrow {
  display: inline-block;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  color: var(--accent-secondary);
  margin-bottom: 4px;
}

.flow-title {
  margin: 0;
  font-size: 20px;
  font-weight: 800;
  color: var(--text-primary);
}

.flow-subtitle {
  margin: 4px 0 0;
  font-size: 12.5px;
  color: var(--text-muted);
}

.flow-close-btn {
  width: 30px;
  height: 30px;
  flex-shrink: 0;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.04);
  color: var(--text-secondary);
  cursor: pointer;
  font-size: 13px;
}

.flow-close-btn:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.28);
}

.flow-metrics {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 16px;
}

.flow-metric {
  font-size: 11px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 999px;
  border: 1px solid transparent;
}

.flow-metric.ok {
  background: rgba(16, 185, 129, 0.12);
  border-color: rgba(16, 185, 129, 0.28);
  color: #6ee7b7;
}

.flow-metric.wait {
  background: rgba(245, 158, 11, 0.12);
  border-color: rgba(245, 158, 11, 0.28);
  color: #fcd34d;
}

.flow-metric.standby {
  background: rgba(239, 68, 68, 0.12);
  border-color: rgba(239, 68, 68, 0.28);
  color: #fca5a5;
}

.flow-metric.neutral {
  background: rgba(255, 255, 255, 0.05);
  border-color: rgba(255, 255, 255, 0.12);
  color: var(--text-secondary);
}

.flow-steps-list {
  list-style: none;
  padding: 0;
  margin: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.flow-step-row {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 11px 13px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.02);
}

.flow-step-row.is-active {
  border-color: rgba(var(--accent-primary-rgb), 0.55);
  background: rgba(var(--accent-primary-rgb), 0.08);
}

.flow-step-row.is-done {
  border-color: rgba(16, 185, 129, 0.26);
  background: rgba(16, 185, 129, 0.04);
}

.flow-step-num {
  width: 24px;
  height: 24px;
  border-radius: 7px;
  flex-shrink: 0;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  margin-top: 1px;
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-muted);
}

.flow-step-row.is-active .flow-step-num {
  background: rgba(var(--accent-primary-rgb), 0.28);
  color: #fff;
}

.flow-step-row.is-done .flow-step-num {
  background: rgba(16, 185, 129, 0.2);
  color: #6ee7b7;
}

.flow-step-body {
  flex: 1;
  min-width: 0;
}

.flow-step-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 3px;
}

.flow-step-top strong {
  font-size: 13px;
  color: var(--text-primary);
}

.flow-step-badges {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}

.flow-actor-pill,
.flow-state-pill {
  font-size: 10px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 5px;
  letter-spacing: 0.03em;
}

.flow-actor-pill {
  background: rgba(255, 255, 255, 0.06);
  color: var(--text-secondary);
}

.flow-state-pill.is-done {
  background: rgba(16, 185, 129, 0.16);
  color: #6ee7b7;
}

.flow-state-pill.is-active {
  background: rgba(var(--accent-primary-rgb), 0.24);
  color: #fecdd3;
}

.flow-state-pill.is-pending {
  background: rgba(255, 255, 255, 0.05);
  color: var(--text-muted);
}

.flow-step-desc {
  margin: 0 0 3px;
  font-size: 12px;
  color: var(--text-secondary);
  line-height: 1.4;
}

.flow-step-action {
  margin: 0;
  font-size: 11.5px;
  color: var(--text-muted);
}

.flow-step-action span {
  color: var(--accent-secondary);
  font-weight: 700;
}

.flow-dev-box {
  margin-top: 14px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.09);
  background: rgba(0, 0, 0, 0.24);
  padding: 10px 12px;
}

.flow-dev-box summary {
  cursor: pointer;
  font-size: 12px;
  font-weight: 700;
  color: var(--text-secondary);
  user-select: none;
}

.flow-dev-note {
  margin: 8px 0 10px;
  font-size: 11.5px;
  color: var(--text-muted);
}

.flow-dev-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.flow-dev-item {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.flow-dev-label {
  font-size: 10.5px;
  font-weight: 700;
  color: var(--text-muted);
  text-transform: uppercase;
  letter-spacing: 0.05em;
}

.flow-dev-cmd-row {
  display: flex;
  align-items: center;
  gap: 8px;
}

.flow-dev-cmd-row code {
  flex: 1;
  min-width: 0;
  overflow-x: auto;
  white-space: nowrap;
  padding: 5px 8px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.04);
  border: 1px solid rgba(255, 255, 255, 0.08);
  font-size: 11px;
  color: var(--text-secondary);
}

.flow-copy-btn {
  padding: 5px 9px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(255, 255, 255, 0.05);
  color: var(--text-primary);
  font-size: 11px;
  font-weight: 700;
  cursor: pointer;
  flex-shrink: 0;
}

.flow-copy-btn:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.5);
  color: var(--accent-secondary);
}

.flow-footer {
  margin-top: 18px;
  padding-top: 14px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.flow-footer-right {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.flow-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 8px 13px;
  border-radius: 8px;
  font-size: 12px;
  font-weight: 700;
  text-decoration: none;
  cursor: pointer;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: transparent;
  color: var(--text-secondary);
}

.flow-btn.ghost:hover {
  color: var(--text-primary);
  border-color: rgba(255, 255, 255, 0.28);
}

.flow-btn.primary {
  background: rgba(var(--accent-primary-rgb), 0.2);
  border-color: rgba(var(--accent-primary-rgb), 0.52);
  color: #fff;
}

.flow-btn.primary:hover {
  background: rgba(var(--accent-primary-rgb), 0.3);
}

.flow-btn.secondary {
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
  color: var(--accent-secondary);
}
</style>
