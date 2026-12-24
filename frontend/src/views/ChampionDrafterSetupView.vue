<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import DisableChampionsModal from '@/components/drafter/DisableChampionsModal.vue'
import { loadChampionCatalog } from '@/utils/championCatalog'
import type {
  ChampionCatalogItem,
  DrafterMode,
  DrafterPickMode,
  DrafterSession,
} from '@/types/drafter'

const router = useRouter()
const authStore = useAuthStore()
const { t, locale } = useI18n({ useScope: 'global' })

const team1Name = ref('Team 1')
const team2Name = ref('Team 2')
const mode = ref<DrafterMode>('normal')
const pickMode = ref<DrafterPickMode>('default')
const gamesCount = ref<number>(1)
const disabledChampions = ref<string[]>([])

const catalog = ref<ChampionCatalogItem[]>([])
const isDisableModalOpen = ref(false)
const isSubmitting = ref(false)
const errorMsg = ref('')

const MODES: DrafterMode[] = ['normal', 'fearless', 'ironman']
const GAME_COUNTS = [1, 2, 3, 4, 5]

const modeDescription = computed(() => t(`championDrafter.modes.${mode.value}Desc`))

onMounted(async () => {
  try {
    const data = await loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en')
    catalog.value = data.champions
  } catch {
    // Non-blocking: catalog will retry inside modal or room if needed
  }
})

async function createSessionRequest(t2Fallback = 'Team 2'): Promise<DrafterSession | null> {
  const res = await fetch('/api/drafter/sessions', {
    method: 'POST',
    credentials: 'include',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      team1Name: team1Name.value.trim() || 'Team 1',
      team2Name: team2Name.value.trim() || t2Fallback,
      mode: mode.value,
      pickMode: pickMode.value,
      gamesCount: gamesCount.value,
      disabledChampions: disabledChampions.value,
    }),
  })

  const data = (await res.json()) as DrafterSession & { error?: string }
  if (!res.ok) {
    errorMsg.value = data.error || 'Failed to create draft session'
    return null
  }

  return data
}

async function handleCreateDraft() {
  if (isSubmitting.value) return
  isSubmitting.value = true
  errorMsg.value = ''

  try {
    const data = await createSessionRequest('Team 2')
    if (!data) return
    await router.push(`/drafter/${data.slug}`)
  } catch {
    errorMsg.value = 'Network error'
  } finally {
    isSubmitting.value = false
  }
}

async function handleCreateBotDraft() {
  if (isSubmitting.value || !authStore.isAdmin) return
  isSubmitting.value = true
  errorMsg.value = ''

  try {
    const data = await createSessionRequest('Draft Bot')
    if (!data) return

    const botRes = await fetch(`/api/drafter/sessions/${encodeURIComponent(data.slug)}/bot`, {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({}),
    })

    if (botRes.ok) {
      const botPayload = (await botRes.json()) as { seatToken?: string }
      if (botPayload.seatToken) {
        try {
          localStorage.setItem(`drafter_seat_token_${data.slug}`, botPayload.seatToken)
        } catch {
          // Ignore storage error
        }
      }
    }

    await router.push(`/drafter/${data.slug}`)
  } catch {
    errorMsg.value = 'Network error'
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div class="drafter-setup-page">
    <main class="ds-main">
      <div class="ds-hero">
        <span class="ds-eyebrow">SERIES CHAMPION DRAFTER</span>
        <h1>
          {{ t('championDrafter.heroTitle') }}
          <span>{{ t('championDrafter.heroSubtitle') }}</span>
        </h1>
        <p>{{ t('championDrafter.heroHint') }}</p>
      </div>

      <form class="ds-card" @submit.prevent="handleCreateDraft">
        <div class="ds-grid">
          <div class="ds-field">
            <label for="team1-input">{{ t('championDrafter.team1Label') }}</label>
            <input
              id="team1-input"
              v-model="team1Name"
              type="text"
              maxlength="40"
              placeholder="Team 1"
              class="ds-input"
            />
          </div>

          <div class="ds-field">
            <label for="team2-input">{{ t('championDrafter.team2Label') }}</label>
            <input
              id="team2-input"
              v-model="team2Name"
              type="text"
              maxlength="40"
              placeholder="Team 2"
              class="ds-input"
            />
          </div>

          <div class="ds-field">
            <label>{{ t('championDrafter.gameModeLabel') }}</label>
            <div class="ds-seg-group">
              <button
                v-for="m in MODES"
                :key="m"
                type="button"
                class="ds-seg-btn"
                :class="{ active: mode === m }"
                @click="mode = m"
              >
                {{ t(`championDrafter.modes.${m}`) }}
              </button>
            </div>
            <span class="ds-field-hint">{{ modeDescription }}</span>
          </div>

          <div class="ds-field">
            <label>{{ t('championDrafter.gamesCountLabel') }}</label>
            <div class="ds-seg-group numbers">
              <button
                v-for="count in GAME_COUNTS"
                :key="count"
                type="button"
                class="ds-seg-btn"
                :class="{ active: gamesCount === count }"
                @click="gamesCount = count"
              >
                {{ count }}
              </button>
            </div>
          </div>

          <div class="ds-field">
            <label>{{ t('championDrafter.pickModeLabel') }}</label>
            <div class="ds-seg-group">
              <button
                type="button"
                class="ds-seg-btn"
                :class="{ active: pickMode === 'default' }"
                @click="pickMode = 'default'"
              >
                {{ t('championDrafter.pickModes.default') }}
              </button>
              <button
                type="button"
                class="ds-seg-btn"
                :class="{ active: pickMode === 'first_selection' }"
                @click="pickMode = 'first_selection'"
              >
                {{ t('championDrafter.pickModes.firstSelection') }}
              </button>
            </div>
          </div>

          <div class="ds-field">
            <label>{{ t('championDrafter.moreOptionsLabel') }}</label>
            <button
              type="button"
              class="ds-options-trigger"
              @click="isDisableModalOpen = true"
            >
              <span>{{ t('championDrafter.disabledChampionsBtn') }}</span>
              <span v-if="disabledChampions.length > 0" class="ds-disabled-badge">
                {{ t('championDrafter.disabledCountBadge', { count: disabledChampions.length }) }}
              </span>
              <span v-else class="ds-chevron">▾</span>
            </button>
          </div>
        </div>

        <p v-if="errorMsg" class="ds-error">{{ errorMsg }}</p>

        <div class="ds-actions" :class="{ 'has-bot': authStore.isAdmin }">
          <button type="submit" class="ds-submit-btn" :disabled="isSubmitting">
            {{
              isSubmitting
                ? t('championDrafter.creatingBtn')
                : t('championDrafter.createDraftBtn')
            }}
          </button>

          <button
            v-if="authStore.isAdmin"
            type="button"
            class="ds-bot-btn"
            :disabled="isSubmitting"
            @click="handleCreateBotDraft"
          >
            {{ t('championDrafter.createBotDraftBtn') }}
          </button>
        </div>
      </form>
    </main>

    <DisableChampionsModal
      v-model="disabledChampions"
      :open="isDisableModalOpen"
      :champions="catalog"
      @close="isDisableModalOpen = false"
    />
  </div>
</template>

<style scoped>
.drafter-setup-page {
  flex: 1;
  min-height: calc(100vh - var(--header-height));
  background:
    radial-gradient(ellipse 70% 50% at 50% 18%, rgba(var(--accent-secondary-rgb), 0.08) 0%, transparent 70%),
    radial-gradient(ellipse 45% 40% at 15% 65%, rgba(56, 189, 248, 0.06) 0%, transparent 70%),
    radial-gradient(ellipse 45% 40% at 85% 65%, rgba(var(--accent-primary-rgb), 0.07) 0%, transparent 70%),
    #09080f;
  color: var(--text-primary);
  display: flex;
  flex-direction: column;
}

.ds-main {
  flex: 1;
  width: 100%;
  max-width: 760px;
  margin: 0 auto;
  padding: 54px 20px 72px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}

.ds-hero {
  text-align: center;
  margin-bottom: 30px;
}

.ds-eyebrow {
  display: inline-block;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.16em;
  color: var(--accent-secondary);
  margin-bottom: 10px;
}

.ds-hero h1 {
  margin: 0;
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 42px;
  font-weight: 600;
  line-height: 1.1;
  color: var(--text-primary);
}

.ds-hero h1 span {
  display: block;
  color: var(--text-muted);
  font-weight: 400;
}

.ds-hero p {
  margin: 12px 0 0;
  font-size: 14px;
  color: #8f899e;
}

.ds-card {
  width: 100%;
  padding: 28px;
  border-radius: 18px;
  background: rgba(var(--bg-surface-rgb), 0.94);
  border: 1px solid rgba(255, 255, 255, 0.09);
  box-shadow: 0 24px 64px rgba(0, 0, 0, 0.6);
}

.ds-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 20px 22px;
  margin-bottom: 24px;
}

.ds-field {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.ds-field label {
  font-size: 12.5px;
  font-weight: 700;
  color: #c5bfd1;
}

.ds-input {
  height: 42px;
  padding: 0 14px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.11);
  background: rgba(var(--bg-deep-rgb), 0.9);
  color: var(--text-primary);
  font-size: 14px;
  font-weight: 600;
  transition: border-color 0.16s ease;
}

.ds-input:focus {
  outline: none;
  border-color: var(--accent-secondary);
}

.ds-seg-group {
  display: flex;
  gap: 6px;
  padding: 4px;
  border-radius: 10px;
  background: rgba(var(--bg-deep-rgb), 0.9);
  border: 1px solid rgba(255, 255, 255, 0.09);
}

.ds-seg-btn {
  flex: 1;
  height: 34px;
  padding: 0 10px;
  border: 1px solid transparent;
  border-radius: 7px;
  background: transparent;
  color: var(--text-muted);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.15s ease;
}

.ds-seg-btn:hover {
  color: var(--text-primary);
}

.ds-seg-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
}

.ds-field-hint {
  font-size: 11.5px;
  line-height: 1.35;
  color: #7d778c;
}

.ds-options-trigger {
  height: 42px;
  padding: 0 14px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.11);
  background: rgba(var(--bg-deep-rgb), 0.9);
  color: #d7d2e2;
  font-size: 13.5px;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: space-between;
  cursor: pointer;
  transition: border-color 0.16s ease;
}

.ds-options-trigger:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.ds-disabled-badge {
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(var(--accent-primary-rgb), 0.2);
  border: 1px solid rgba(var(--accent-primary-rgb), 0.45);
  color: #fda4af;
}

.ds-chevron {
  color: #8f899e;
}

.ds-error {
  margin: 0 0 14px;
  font-size: 13px;
  color: #fb7185;
  text-align: center;
}

.ds-actions {
  display: grid;
  grid-template-columns: 1fr;
  gap: 10px;
}

.ds-actions.has-bot {
  grid-template-columns: 1fr 1fr;
}

.ds-submit-btn,
.ds-bot-btn {
  width: 100%;
  height: 46px;
  border-radius: 11px;
  font-size: 14.5px;
  font-weight: 700;
  letter-spacing: 0.03em;
  cursor: pointer;
  transition: all 0.18s ease;
}

.ds-submit-btn {
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.55);
  background: linear-gradient(135deg, rgba(var(--accent-secondary-rgb), 0.22), rgba(var(--accent-secondary-rgb), 0.1));
  color: var(--text-primary);
}

.ds-submit-btn:hover:not(:disabled) {
  background: linear-gradient(135deg, var(--accent-secondary), #bfa47d);
  color: #0e0c15;
}

.ds-bot-btn {
  border: 1px solid rgba(56, 189, 248, 0.45);
  background: rgba(56, 189, 248, 0.14);
  color: #7dd3fc;
}

.ds-bot-btn:hover:not(:disabled) {
  background: rgba(56, 189, 248, 0.26);
  border-color: #7dd3fc;
  color: var(--text-primary);
}

.ds-submit-btn:disabled,
.ds-bot-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

@media (max-width: 680px) {
  .ds-grid,
  .ds-actions.has-bot {
    grid-template-columns: 1fr;
  }
  .ds-hero h1 {
    font-size: 32px;
  }
}
</style>
