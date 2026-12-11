<script setup lang="ts">
import { ref, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore, type LolAccount } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import akaliHero from '@/assets/akali_hero_firestarter.jpg'

interface AuditLogItem {
  id: number
  action: string
  details: Record<string, unknown>
  createdAt: string | null
}

interface RegistrationHistoryItem {
  id: number
  tournamentId: number | null
  tournamentName: string | null
  tournamentStatus: string | null
  tournamentFormat: string | null
  tournamentStartDate: string | null
  riotId: string | null
  region: string | null
  lolRank: string | null
  isCaptainWilling: boolean
  registeredAt: string | null
}

interface ChampionSkinItem {
  num: number
  name: string
  splashUrl: string
}

const REGIONS = [
  { value: 'euw1', label: 'EUW' },
  { value: 'eun1', label: 'EUNE' },
  { value: 'ru', label: 'RU' },
  { value: 'na1', label: 'NA' },
  { value: 'kr', label: 'KR' },
  { value: 'tr1', label: 'TR' },
  { value: 'br1', label: 'BR' },
]

const LANE_OPTIONS = [
  { code: 'TOP', label: 'Top' },
  { code: 'JUNGLE', label: 'Jungle' },
  { code: 'MIDDLE', label: 'Mid' },
  { code: 'BOTTOM', label: 'ADC' },
  { code: 'UTILITY', label: 'Support' },
]

const authStore = useAuthStore()
const notifications = useNotificationsStore()
const { t, te, locale } = useI18n({ useScope: 'global' })

const isLoadingProfile = ref(true)
const accounts = ref<LolAccount[]>([])
const auditLogs = ref<AuditLogItem[]>([])
const registrations = ref<RegistrationHistoryItem[]>([])

// Модальное окно редактирования профиля
const showEditModal = ref(false)
const editTab = ref<'appearance' | 'accounts' | 'history'>('appearance')

// Каталог чемпионов и кэш их образов из Data Dragon
const catalog = ref<ChampionCatalogData | null>(null)
const championSearch = ref('')
const activeSkinChampionId = ref<string>('Akali')
const skinsCache = ref<Record<string, ChampionSkinItem[]>>({})
const isLoadingSkins = ref(false)

// Форма привязки аккаунта
const newRiotId = ref('')
const newRegion = ref('euw1')
const newMakePrimary = ref(false)
const isLinking = ref(false)
const syncingIds = ref<Record<number, boolean>>({})
const actionLoadingIds = ref<Record<number, boolean>>({})

// Настройки профиля и фона
const selectedBackground = ref<string | null>(null)
const bgMode = ref<'presets' | 'upload'>('presets')
const selectedRoles = ref<string[]>([])
const bioText = ref('')
const isSavingProfile = ref(false)
const isUploadingBg = ref(false)
const fileInputRef = ref<HTMLInputElement | null>(null)

const primaryAcc = computed<LolAccount | null>(() => {
  return accounts.value.find((a) => a.isPrimary) || accounts.value[0] || null
})

const championByNumericKey = computed(() => {
  const map = new Map<number, { id: string; name: string; iconUrl: string }>()
  if (!catalog.value) return map
  for (const champ of catalog.value.champions) {
    const num = Number(champ.key)
    if (!Number.isNaN(num)) {
      map.set(num, { id: champ.id, name: champ.name, iconUrl: champ.iconUrl })
    }
  }
  return map
})

const filteredChampions = computed(() => {
  if (!catalog.value) return []
  const q = championSearch.value.trim().toLowerCase()
  if (!q) return catalog.value.champions
  return catalog.value.champions.filter(
    (c) => c.name.toLowerCase().includes(q) || c.id.toLowerCase().includes(q),
  )
})

const activeChampionObj = computed(() => {
  return catalog.value?.byId[activeSkinChampionId.value] ?? catalog.value?.champions[0] ?? null
})

const activeChampionSkins = computed<ChampionSkinItem[]>(() => {
  const id = activeChampionObj.value?.id
  if (!id) return []
  return skinsCache.value[id] ?? []
})

const resolvedHeroBackground = computed(() => {
  const bg = selectedBackground.value
  if (!bg) return akaliHero
  if (bg.startsWith('preset:')) {
    const slug = bg.slice('preset:'.length)
    return `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${slug}.jpg`
  }
  return bg
})

const primaryProfileIconUrl = computed(() => {
  const iconId = primaryAcc.value?.statsJson?.profileIconId
  const ver = catalog.value?.version || '15.24.1'
  if (!iconId) return null
  return `https://ddragon.leagueoflegends.com/cdn/${ver}/img/profileicon/${iconId}.png`
})

function formatDate(dateStr: string | null | undefined, withTime = false): string {
  if (!dateStr) return '—'
  const parsed = new Date(dateStr)
  if (Number.isNaN(parsed.getTime())) return dateStr
  const intlLocale = locale.value === 'en' ? 'en-US' : 'ru-RU'
  return new Intl.DateTimeFormat(intlLocale, {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    ...(withTime ? { hour: '2-digit', minute: '2-digit' } : {}),
  }).format(parsed)
}

function formatLaneLabel(code: string): string {
  const found = LANE_OPTIONS.find((item) => item.code === code.toUpperCase())
  return found ? found.label : code
}

function formatMasteryPoints(pts: number): string {
  if (pts >= 1_000_000) return `${(pts / 1_000_000).toFixed(1)}M`
  if (pts >= 1_000) return `${Math.round(pts / 1_000)}k`
  return String(pts)
}

function formatAuditAction(action: string): string {
  const key = `profile.history.actions.${action}`
  if (te(key)) {
    return t(key)
  }
  return action.replace(/_/g, ' ')
}

function formatAuditDetails(log: AuditLogItem): string {
  const d = log.details || {}
  const parts: string[] = []
  if (typeof d.riotId === 'string' && d.riotId) parts.push(d.riotId)
  if (typeof d.rank === 'string' && d.rank) parts.push(d.rank)
  if (typeof d.tournamentName === 'string' && d.tournamentName) parts.push(d.tournamentName)
  if (typeof d.name === 'string' && d.name) parts.push(d.name)
  return parts.join(' · ')
}

async function fetchChampionSkins(champId: string) {
  if (!champId || skinsCache.value[champId]) return
  const ver = catalog.value?.version || '15.24.1'
  const ddragonLocale = locale.value === 'en' ? 'en_US' : 'ru_RU'

  isLoadingSkins.value = true
  try {
    const res = await fetch(
      `https://ddragon.leagueoflegends.com/cdn/${ver}/data/${ddragonLocale}/champion/${champId}.json`,
    )
    if (!res.ok) return
    const json = await res.json()
    const rawSkins = json?.data?.[champId]?.skins
    if (!Array.isArray(rawSkins)) return

    skinsCache.value[champId] = rawSkins
      .filter((s: { num: number; name: string; parentSkin?: number | null }) => s.parentSkin == null)
      .map((s: { num: number; name: string }) => ({
        num: s.num,
        name: s.name === 'default' ? t('profile.appearance.defaultSkinName') : s.name,
        splashUrl: `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${champId}_${s.num}.jpg`,
      }))
  } catch (e) {
    console.error('Ошибка загрузки образов чемпиона:', e)
  } finally {
    isLoadingSkins.value = false
  }
}

function removeBrokenSkin(champId: string, skinNum: number) {
  const list = skinsCache.value[champId]
  if (!list) return
  skinsCache.value[champId] = list.filter((s) => s.num !== skinNum)
}

function selectChampionForSkins(champId: string) {
  activeSkinChampionId.value = champId
  void fetchChampionSkins(champId)
}

function openEditModal(tab: 'appearance' | 'accounts' | 'history' = 'appearance') {
  editTab.value = tab
  showEditModal.value = true
  if (tab === 'appearance') {
    void fetchChampionSkins(activeSkinChampionId.value)
  }
}

watch(editTab, (next) => {
  if (next === 'appearance') {
    void fetchChampionSkins(activeSkinChampionId.value)
  }
})

async function fetchProfileData() {
  isLoadingProfile.value = true
  try {
    const res = await fetch('/api/user/profile', { credentials: 'include' })
    if (!res.ok) return
    const data = await res.json()

    if (data.profile) {
      selectedBackground.value = data.profile.profileBackground ?? null
      selectedRoles.value = Array.isArray(data.profile.preferredRoles)
        ? [...data.profile.preferredRoles]
        : []
      bioText.value = data.profile.bio ?? ''

      if (selectedBackground.value?.startsWith('preset:')) {
        const slug = selectedBackground.value.slice('preset:'.length)
        const champPart = slug.split('_')[0]
        if (champPart) {
          activeSkinChampionId.value = champPart
        }
      } else if (selectedBackground.value?.startsWith('/uploads/')) {
        bgMode.value = 'upload'
      }
    }

    accounts.value = Array.isArray(data.accounts) ? data.accounts : []
    authStore.accounts = [...accounts.value]
    authStore.accountsLoaded = true

    auditLogs.value = Array.isArray(data.auditLogs) ? data.auditLogs : []
    registrations.value = Array.isArray(data.registrations) ? data.registrations : []
  } catch (e) {
    console.error('Ошибка загрузки профиля:', e)
  } finally {
    isLoadingProfile.value = false
  }
}

async function handleLinkAccount() {
  const riotId = newRiotId.value.trim()
  if (!riotId) return

  isLinking.value = true
  try {
    const res = await fetch('/api/user/accounts/link', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({
        riotId,
        region: newRegion.value,
        isPrimary: newMakePrimary.value,
      }),
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось привязать аккаунт')
      return
    }

    notifications.success(data.message || 'Аккаунт привязан')
    newRiotId.value = ''
    newMakePrimary.value = false
    await fetchProfileData()
  } catch {
    notifications.error('Ошибка сети при привязке аккаунта')
  } finally {
    isLinking.value = false
  }
}

async function handleSetPrimary(account: LolAccount) {
  if (account.isPrimary || actionLoadingIds.value[account.id]) return
  actionLoadingIds.value[account.id] = true
  try {
    const res = await fetch(`/api/user/accounts/${account.id}/primary`, {
      method: 'POST',
      credentials: 'include',
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось сменить основной аккаунт')
      return
    }
    notifications.success(data.message || 'Основной аккаунт обновлён')
    await fetchProfileData()
  } finally {
    actionLoadingIds.value[account.id] = false
  }
}

async function handleUnlink(account: LolAccount) {
  if (actionLoadingIds.value[account.id]) return
  if (!window.confirm(t('profile.accounts.unlinkConfirm', { riotId: account.riotId }))) {
    return
  }

  actionLoadingIds.value[account.id] = true
  try {
    const res = await fetch(`/api/user/accounts/${account.id}/unlink`, {
      method: 'POST',
      credentials: 'include',
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось отвязать аккаунт')
      return
    }
    notifications.success(data.message || 'Аккаунт отвязан')
    await fetchProfileData()
  } finally {
    actionLoadingIds.value[account.id] = false
  }
}

async function handleSyncStats(account: LolAccount) {
  if (syncingIds.value[account.id]) return
  syncingIds.value[account.id] = true
  try {
    const res = await fetch(`/api/user/accounts/${account.id}/sync`, {
      method: 'POST',
      credentials: 'include',
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось обновить статистику')
      return
    }
    notifications.success(data.message || 'Статистика обновлена')
    await fetchProfileData()
  } catch {
    notifications.error('Ошибка сети при обновлении статистики')
  } finally {
    syncingIds.value[account.id] = false
  }
}

function toggleRole(code: string) {
  const idx = selectedRoles.value.indexOf(code)
  if (idx !== -1) {
    selectedRoles.value.splice(idx, 1)
    return
  }
  if (selectedRoles.value.length >= 2) {
    selectedRoles.value.shift()
  }
  selectedRoles.value.push(code)
}

function selectSkinBackground(champId: string, skinNum: number) {
  selectedBackground.value = `preset:${champId}_${skinNum}`
}

function resetBackground() {
  selectedBackground.value = null
}

async function optimizeBackgroundImage(file: File): Promise<File> {
  if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type)) {
    return file
  }

  return await new Promise<File>((resolve) => {
    const objectUrl = URL.createObjectURL(file)
    const img = new Image()

    img.onload = () => {
      URL.revokeObjectURL(objectUrl)
      const maxWidth = 1920
      const scale = img.width > maxWidth ? maxWidth / img.width : 1
      const targetW = Math.round(img.width * scale)
      const targetH = Math.round(img.height * scale)

      const canvas = document.createElement('canvas')
      canvas.width = targetW
      canvas.height = targetH
      const ctx = canvas.getContext('2d')
      if (!ctx) {
        resolve(file)
        return
      }

      ctx.drawImage(img, 0, 0, targetW, targetH)
      canvas.toBlob(
        (blob) => {
          if (!blob) {
            resolve(file)
            return
          }
          const baseName = file.name.replace(/\.[^.]+$/, '') || 'background'
          resolve(new File([blob], `${baseName}.webp`, { type: 'image/webp' }))
        },
        'image/webp',
        0.88,
      )
    }

    img.onerror = () => {
      URL.revokeObjectURL(objectUrl)
      resolve(file)
    }

    img.src = objectUrl
  })
}

async function handleBackgroundFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return

  isUploadingBg.value = true
  try {
    const preparedFile = await optimizeBackgroundImage(file)
    const formData = new FormData()
    formData.append('file', preparedFile, preparedFile.name)

    const res = await fetch('/api/user/profile/background', {
      method: 'POST',
      credentials: 'include',
      body: formData,
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось загрузить фон')
      return
    }

    selectedBackground.value = data.profileBackground
    if (authStore.user) {
      authStore.user.profileBackground = data.profileBackground
    }
    notifications.success(data.message || 'Фон профиля обновлён')
  } catch {
    notifications.error('Ошибка сети при загрузке файла')
  } finally {
    isUploadingBg.value = false
    input.value = ''
  }
}

async function handleSaveAppearance() {
  isSavingProfile.value = true
  try {
    const res = await fetch('/api/user/profile', {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({
        bio: bioText.value,
        preferredRoles: selectedRoles.value,
        profileBackground: selectedBackground.value,
      }),
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось сохранить настройки')
      return
    }

    if (authStore.user && data.profile) {
      authStore.user.bio = data.profile.bio
      authStore.user.preferredRoles = data.profile.preferredRoles
      authStore.user.profileBackground = data.profile.profileBackground
    }
    notifications.success(data.message || 'Настройки профиля сохранены')
    showEditModal.value = false
  } catch {
    notifications.error('Ошибка сети при сохранении профиля')
  } finally {
    isSavingProfile.value = false
  }
}

onMounted(async () => {
  await Promise.all([
    fetchProfileData(),
    loadChampionCatalog(locale.value).then((data) => {
      catalog.value = data
      void fetchChampionSkins(activeSkinChampionId.value)
    }),
  ])
})
</script>

<template>
  <div class="steam-profile-page">
    <!-- Полноэкранный арт на всю ширину окна (как фон профиля в Steam) -->
    <div
      class="fullscreen-bg-artwork"
      :style="{ backgroundImage: `url(${resolvedHeroBackground})` }"
    ></div>
    <div class="fullscreen-bg-vignette"></div>

    <!-- Центральная стеклянная колонка витрины -->
    <div class="steam-glass-shell">
      <!-- ВЕРХНИЙ БЛОК ПРОФИЛЯ (Аватар + Имя + Уровень/Ранг + Кнопка Edit Profile) -->
      <header class="steam-header">
        <div class="steam-header-left">
          <div class="steam-avatar-box">
            <img :src="authStore.avatarUrl" alt="Avatar" class="steam-avatar-img" />
            <span v-if="authStore.isAdmin" class="steam-admin-ribbon">ADMIN</span>
          </div>

          <div class="steam-persona">
            <div class="persona-title-row">
              <h1 class="persona-name">{{ authStore.user?.username }}</h1>
              <span class="persona-discord-id">Discord #{{ authStore.user?.discordId }}</span>
            </div>

            <p class="persona-bio" :class="{ placeholder: !bioText }">
              {{ bioText || t('profile.noBio') }}
            </p>

            <div class="persona-badges-row">
              <span
                v-for="roleCode in selectedRoles"
                :key="roleCode"
                class="persona-lane-chip"
              >
                {{ formatLaneLabel(roleCode) }}
              </span>

              <span v-if="authStore.user?.createdAt" class="persona-since-chip">
                {{ t('profile.memberSince', { date: formatDate(authStore.user.createdAt) }) }}
              </span>
            </div>
          </div>
        </div>

        <!-- Правый блок шапки (аналог Level + Featured Badge + Edit Profile в Steam) -->
        <div class="steam-header-right">
          <div v-if="primaryAcc" class="steam-rank-emblem">
            <div class="rank-emblem-top">
              <span class="rank-emblem-label">{{ primaryAcc.region.toUpperCase() }}</span>
              <span v-if="primaryAcc.statsJson?.summonerLevel" class="rank-emblem-lvl">
                {{ t('profile.accounts.level', { lvl: primaryAcc.statsJson.summonerLevel }) }}
              </span>
            </div>
            <strong class="rank-emblem-tier">
              {{ primaryAcc.lolRank ? primaryAcc.lolRank.split(' (')[0] : t('profile.accounts.unranked') }}
            </strong>
            <span class="rank-emblem-riot">{{ primaryAcc.riotId }}</span>
          </div>

          <button type="button" class="steam-edit-btn" @click="openEditModal('appearance')">
            {{ t('profile.editProfileBtn') }}
          </button>
        </div>
      </header>

      <!-- ДВУХКОЛОНОЧНАЯ СЕТКА ВИТРИНЫ (Слева витрины, справа сводка и аккаунты) -->
      <div class="steam-columns">
        <!-- ЛЕВАЯ ОСНОВНАЯ КОЛОНКА -->
        <div class="steam-main-col">
          <!-- ВИТРИНА 1: ОСНОВНОЙ LOL-АККАУНТ (как "Любимая игра" в Steam) -->
          <section class="showcase-box">
            <div class="showcase-bar">
              <span class="showcase-bar-title">{{ t('profile.featuredAccountTitle') }}</span>

              <button
                v-if="primaryAcc"
                type="button"
                class="showcase-mini-btn"
                :disabled="Boolean(syncingIds[primaryAcc.id])"
                @click="handleSyncStats(primaryAcc)"
              >
                {{
                  syncingIds[primaryAcc.id]
                    ? t('profile.accounts.syncing')
                    : t('profile.accounts.syncBtn')
                }}
              </button>
            </div>

            <div v-if="isLoadingProfile" class="showcase-empty">
              <div class="spinner"></div>
            </div>

            <div v-else-if="!primaryAcc" class="showcase-empty">
              <h3>{{ t('profile.noPrimaryAccountTitle') }}</h3>
              <p>{{ t('profile.noPrimaryAccountHint') }}</p>
              <button
                type="button"
                class="steam-accent-btn"
                @click="openEditModal('accounts')"
              >
                {{ t('profile.linkAccountShortBtn') }}
              </button>
            </div>

            <div v-else class="featured-account-body">
              <!-- Верхняя карточка призывателя -->
              <div class="fa-identity">
                <img
                  v-if="primaryProfileIconUrl"
                  :src="primaryProfileIconUrl"
                  alt="Summoner Icon"
                  class="fa-summoner-icon"
                />
                <div class="fa-title-wrap">
                  <div class="fa-name-line">
                    <strong class="fa-riot-id">{{ primaryAcc.riotId }}</strong>
                    <span class="fa-region-pill">{{ primaryAcc.region.toUpperCase() }}</span>
                    <span v-if="primaryAcc.statsJson?.summonerLevel" class="fa-lvl-pill">
                      {{ t('profile.accounts.level', { lvl: primaryAcc.statsJson.summonerLevel }) }}
                    </span>
                  </div>
                  <span class="fa-sync-note">
                    {{
                      primaryAcc.statsUpdatedAt
                        ? t('profile.accounts.updatedAt', { date: formatDate(primaryAcc.statsUpdatedAt, true) })
                        : t('profile.accounts.neverSynced')
                    }}
                  </span>
                </div>
              </div>

              <!-- Ключевые цифры (как Часы / Достижения в Steam) -->
              <div class="fa-stats-strip">
                <div class="fa-stat-cell">
                  <span class="fa-stat-big gold">
                    {{
                      primaryAcc.statsJson?.solo
                        ? `${primaryAcc.statsJson.solo.tier} ${primaryAcc.statsJson.solo.division}`
                        : primaryAcc.lolRank?.split(' (')[0] || t('profile.accounts.unranked')
                    }}
                  </span>
                  <span class="fa-stat-caption">
                    {{ t('profile.accounts.soloQueue') }}
                    <template v-if="primaryAcc.statsJson?.solo">
                      · {{ primaryAcc.statsJson.solo.lp }} LP
                    </template>
                  </span>
                </div>

                <div class="fa-stat-cell">
                  <span class="fa-stat-big">
                    {{
                      primaryAcc.statsJson?.solo
                        ? `${primaryAcc.statsJson.solo.winrate}%`
                        : '—'
                    }}
                  </span>
                  <span class="fa-stat-caption">
                    {{ t('profile.accounts.winrate') }}
                    <template v-if="primaryAcc.statsJson?.solo">
                      ({{ primaryAcc.statsJson.solo.wins }}W/{{ primaryAcc.statsJson.solo.losses }}L)
                    </template>
                  </span>
                </div>

                <div class="fa-stat-cell">
                  <span class="fa-stat-big">
                    {{ primaryAcc.statsJson?.recentKda ?? '—' }}
                  </span>
                  <span class="fa-stat-caption">
                    {{ t('profile.accounts.kda') }}
                  </span>
                </div>

                <div class="fa-stat-cell">
                  <span class="fa-stat-big">
                    {{
                      primaryAcc.statsJson?.flex
                        ? `${primaryAcc.statsJson.flex.tier} ${primaryAcc.statsJson.flex.division}`
                        : t('profile.accounts.unranked')
                    }}
                  </span>
                  <span class="fa-stat-caption">
                    {{ t('profile.accounts.flexQueue') }}
                  </span>
                </div>
              </div>

              <!-- Полоса достижений: топ-3 чемпиона и основные линии -->
              <div
                v-if="
                  primaryAcc.statsJson?.topChampions?.length ||
                  primaryAcc.statsJson?.mainRoles?.length
                "
                class="fa-mastery-strip"
              >
                <div v-if="primaryAcc.statsJson?.topChampions?.length" class="fa-champs-group">
                  <span class="fa-sub-label">{{ t('profile.accounts.topChampions') }}</span>
                  <div class="fa-champs-row">
                    <div
                      v-for="tc in primaryAcc.statsJson.topChampions"
                      :key="tc.championId"
                      class="fa-champ-badge"
                    >
                      <img
                        v-if="championByNumericKey.get(tc.championId)"
                        :src="championByNumericKey.get(tc.championId)?.iconUrl"
                        :alt="championByNumericKey.get(tc.championId)?.name"
                      />
                      <div class="fa-champ-meta">
                        <strong>
                          {{ championByNumericKey.get(tc.championId)?.name || `#${tc.championId}` }}
                        </strong>
                        <span>
                          M{{ tc.masteryLevel }} · {{ formatMasteryPoints(tc.masteryPoints) }}
                        </span>
                      </div>
                    </div>
                  </div>
                </div>

                <div v-if="primaryAcc.statsJson?.mainRoles?.length" class="fa-roles-group">
                  <span class="fa-sub-label">{{ t('profile.accounts.mainRoles') }}</span>
                  <div class="fa-roles-row">
                    <span
                      v-for="r in primaryAcc.statsJson.mainRoles"
                      :key="r"
                      class="fa-role-tag"
                    >
                      {{ formatLaneLabel(r) }}
                      <template v-if="primaryAcc.statsJson.rolePercentages?.[r]">
                        {{ primaryAcc.statsJson.rolePercentages[r] }}%
                      </template>
                    </span>
                  </div>
                </div>
              </div>
            </div>
          </section>

          <!-- ВИТРИНА 2: УЧАСТИЕ В ТУРНИРАХ (как "Recent Activity" в Steam) -->
          <section class="showcase-box">
            <div class="showcase-bar">
              <span class="showcase-bar-title">{{ t('profile.history.tournamentsTitle') }}</span>
              <span class="showcase-bar-counter">{{ registrations.length }}</span>
            </div>

            <div v-if="registrations.length === 0" class="showcase-empty compact">
              <p>{{ t('profile.history.noTournaments') }}</p>
            </div>

            <div v-else class="tournament-activity-list">
              <router-link
                v-for="reg in registrations"
                :key="reg.id"
                :to="reg.tournamentId ? `/tournaments/${reg.tournamentId}` : '/tournaments'"
                class="activity-item"
              >
                <div class="activity-item-left">
                  <strong class="activity-title">
                    {{ reg.tournamentName || `Tournament #${reg.tournamentId}` }}
                  </strong>
                  <span class="activity-sub">
                    {{ reg.riotId }} · {{ reg.lolRank || t('profile.accounts.unranked') }}
                    <template v-if="reg.isCaptainWilling">
                      · {{ t('profile.history.captainTag') }}
                    </template>
                  </span>
                </div>

                <div class="activity-item-right">
                  <span class="activity-status">{{ reg.tournamentStatus }}</span>
                  <span class="activity-date">{{ formatDate(reg.registeredAt) }}</span>
                </div>
              </router-link>
            </div>
          </section>
        </div>

        <!-- ПРАВЫЙ САЙДБАР (как правая колонка в Steam) -->
        <aside class="steam-side-col">
          <!-- Статус и счётчики -->
          <section class="side-box">
            <div class="online-status-line">
              <span class="online-dot"></span>
              <span>{{ t('profile.statusReady') }}</span>
            </div>

            <div class="side-counters">
              <div class="side-counter-row">
                <span>{{ t('profile.summaryTournaments') }}</span>
                <strong>{{ registrations.length }}</strong>
              </div>
              <div class="side-counter-row">
                <span>{{ t('profile.summaryAccounts') }}</span>
                <strong>{{ accounts.length }}</strong>
              </div>
              <div
                v-if="primaryAcc?.statsJson?.totalMasteryScore"
                class="side-counter-row"
              >
                <span>{{ t('profile.summaryMastery') }}</span>
                <strong>{{ primaryAcc.statsJson.totalMasteryScore }}</strong>
              </div>
              <div class="side-counter-row">
                <span>{{ t('profile.summaryRoles') }}</span>
                <strong>
                  {{
                    selectedRoles.length
                      ? selectedRoles.map(formatLaneLabel).join(' / ')
                      : t('profile.rolesNotSet')
                  }}
                </strong>
              </div>
            </div>
          </section>

          <!-- Привязанные LoL-аккаунты (как витрина значков в Steam) -->
          <section class="side-box">
            <div class="side-box-head">
              <h3>{{ t('profile.summaryAccounts') }}</h3>
              <button
                type="button"
                class="side-link-btn"
                @click="openEditModal('accounts')"
              >
                + {{ t('profile.linkAccountShortBtn') }}
              </button>
            </div>

            <div v-if="accounts.length === 0" class="side-muted">
              {{ t('profile.accounts.emptyTitle') }}
            </div>

            <div v-else class="side-accounts-list">
              <div
                v-for="acc in accounts"
                :key="acc.id"
                class="side-acc-card"
                :class="{ primary: acc.isPrimary }"
              >
                <div class="side-acc-top">
                  <span class="side-acc-riot">{{ acc.riotId }}</span>
                  <span v-if="acc.isPrimary" class="side-primary-tag">★</span>
                </div>

                <div class="side-acc-bottom">
                  <span class="side-acc-rank">
                    {{ acc.region.toUpperCase() }} ·
                    {{ acc.lolRank ? acc.lolRank.split(' (')[0] : t('profile.accounts.unranked') }}
                  </span>

                  <button
                    v-if="!acc.isPrimary"
                    type="button"
                    class="side-tiny-btn"
                    @click="handleSetPrimary(acc)"
                  >
                    {{ t('profile.accounts.setPrimary') }}
                  </button>
                </div>
              </div>
            </div>
          </section>

          <!-- Скрытый технический журнал (открывается в модалке по клику) -->
          <button
            type="button"
            class="side-audit-trigger"
            @click="openEditModal('history')"
          >
            <span>{{ t('profile.openAuditLogBtn') }}</span>
            <span>{{ auditLogs.length }} →</span>
          </button>
        </aside>
      </div>
    </div>

    <!-- МОДАЛЬНОЕ ОКНО РЕДАКТИРОВАНИЯ ПРОФИЛЯ -->
    <Teleport to="body">
      <div
        v-if="showEditModal"
        class="edit-modal-backdrop"
        @click.self="showEditModal = false"
      >
        <div class="edit-modal-card">
          <div class="edit-modal-header">
            <div class="edit-modal-tabs">
              <button
                type="button"
                class="modal-tab-btn"
                :class="{ active: editTab === 'appearance' }"
                @click="editTab = 'appearance'"
              >
                {{ t('profile.tabs.appearance') }}
              </button>
              <button
                type="button"
                class="modal-tab-btn"
                :class="{ active: editTab === 'accounts' }"
                @click="editTab = 'accounts'"
              >
                {{ t('profile.tabs.accounts') }} ({{ accounts.length }})
              </button>
              <button
                type="button"
                class="modal-tab-btn"
                :class="{ active: editTab === 'history' }"
                @click="editTab = 'history'"
              >
                {{ t('profile.tabs.history') }}
              </button>
            </div>

            <button
              type="button"
              class="modal-close-btn"
              @click="showEditModal = false"
            >
              ✕
            </button>
          </div>

          <div class="edit-modal-body">
            <!-- ВКЛАДКА 1: ВЫБОР ЛЮБОГО ОБРАЗА ЧЕМПИОНА + АНКЕТА -->
            <div v-if="editTab === 'appearance'" class="modal-appearance-layout">
              <div class="modal-bg-col">
                <div class="modal-section-top">
                  <div>
                    <h3>{{ t('profile.appearance.bgTitle') }}</h3>
                    <p>{{ t('profile.appearance.bgHint') }}</p>
                  </div>

                  <button
                    v-if="selectedBackground"
                    type="button"
                    class="ghost-btn"
                    @click="resetBackground"
                  >
                    {{ t('profile.appearance.resetBg') }}
                  </button>
                </div>

                <div class="mode-switcher">
                  <button
                    type="button"
                    class="mode-btn"
                    :class="{ active: bgMode === 'presets' }"
                    @click="bgMode = 'presets'"
                  >
                    {{ t('profile.appearance.modePresets') }}
                  </button>
                  <button
                    type="button"
                    class="mode-btn"
                    :class="{ active: bgMode === 'upload' }"
                    @click="bgMode = 'upload'"
                  >
                    {{ t('profile.appearance.modeUpload') }}
                  </button>
                </div>

                <!-- ВСЕ ЧЕМПИОНЫ И ВСЕ ИХ СКИНЫ -->
                <div v-if="bgMode === 'presets'" class="skins-browser">
                  <input
                    v-model="championSearch"
                    type="text"
                    class="dark-input"
                    :placeholder="t('profile.appearance.searchChampion')"
                  />

                  <!-- Горизонтальный список всех ~170 чемпионов -->
                  <div class="champions-strip">
                    <button
                      v-for="champ in filteredChampions"
                      :key="champ.id"
                      type="button"
                      class="champ-selector-item"
                      :class="{ active: activeChampionObj?.id === champ.id }"
                      @click="selectChampionForSkins(champ.id)"
                    >
                      <img :src="champ.iconUrl" :alt="champ.name" loading="lazy" />
                      <span>{{ champ.name }}</span>
                    </button>
                  </div>

                  <!-- Все образы выбранного чемпиона -->
                  <div v-if="activeChampionObj" class="skins-section">
                    <div class="skins-section-title">
                      {{
                        t('profile.appearance.skinsForChampion', {
                          name: activeChampionObj.name,
                          count: activeChampionSkins.length,
                        })
                      }}
                    </div>

                    <div v-if="isLoadingSkins" class="showcase-empty compact">
                      <div class="spinner"></div>
                    </div>

                    <div v-else class="splash-grid">
                      <button
                        v-for="skin in activeChampionSkins"
                        :key="`${activeChampionObj.id}_${skin.num}`"
                        type="button"
                        class="splash-tile"
                        :class="{
                          selected:
                            selectedBackground === `preset:${activeChampionObj.id}_${skin.num}`,
                        }"
                        @click="selectSkinBackground(activeChampionObj.id, skin.num)"
                      >
                        <img :src="skin.splashUrl" :alt="skin.name" loading="lazy" @error="removeBrokenSkin(activeChampionObj.id, skin.num)" />
                        <span class="splash-caption">{{ skin.name }}</span>
                      </button>
                    </div>
                  </div>
                </div>

                <!-- Загрузка собственного файла -->
                <div v-else class="upload-block">
                  <input
                    ref="fileInputRef"
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="hidden-file-input"
                    @change="handleBackgroundFileChange"
                  />

                  <button
                    type="button"
                    class="upload-dropzone"
                    :disabled="isUploadingBg"
                    @click="fileInputRef?.click()"
                  >
                    <strong>
                      {{
                        isUploadingBg
                          ? t('profile.appearance.uploading')
                          : t('profile.appearance.uploadDropTitle')
                      }}
                    </strong>
                    <span>{{ t('profile.appearance.uploadDropHint') }}</span>
                  </button>
                </div>
              </div>

              <!-- Правая колонка модалки: роли и био -->
              <div class="modal-bio-col">
                <h3>{{ t('profile.appearance.bioTitle') }}</h3>

                <div class="field-group">
                  <span>{{ t('profile.appearance.rolesLabel') }}</span>
                  <div class="lanes-selector">
                    <button
                      v-for="lane in LANE_OPTIONS"
                      :key="lane.code"
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: selectedRoles.includes(lane.code) }"
                      @click="toggleRole(lane.code)"
                    >
                      {{ lane.label }}
                    </button>
                  </div>
                </div>

                <label class="field-group">
                  <span>{{ t('profile.appearance.bioLabel') }} ({{ bioText.length }}/240)</span>
                  <textarea
                    v-model="bioText"
                    rows="4"
                    maxlength="240"
                    class="dark-input dark-textarea"
                    :placeholder="t('profile.appearance.bioPlaceholder')"
                  ></textarea>
                </label>

                <button
                  type="button"
                  class="primary-cta-btn"
                  :disabled="isSavingProfile"
                  @click="handleSaveAppearance"
                >
                  {{
                    isSavingProfile
                      ? t('profile.appearance.saving')
                      : t('profile.appearance.saveBtn')
                  }}
                </button>
              </div>
            </div>

            <!-- ВКЛАДКА 2: УПРАВЛЕНИЕ LOL-АККАУНТАМИ -->
            <div v-else-if="editTab === 'accounts'" class="modal-accounts-layout">
              <div class="modal-accounts-list">
                <div v-if="accounts.length === 0" class="showcase-empty compact">
                  <p>{{ t('profile.accounts.emptyHint') }}</p>
                </div>

                <div
                  v-for="acc in accounts"
                  :key="acc.id"
                  class="modal-acc-row"
                  :class="{ primary: acc.isPrimary }"
                >
                  <div>
                    <div class="acc-name-line">
                      <strong>{{ acc.riotId }}</strong>
                      <span class="region-badge">{{ acc.region.toUpperCase() }}</span>
                      <span v-if="acc.isPrimary" class="primary-badge">
                        {{ t('profile.accounts.primaryBadge') }}
                      </span>
                    </div>
                    <span class="sync-timestamp">
                      {{ acc.lolRank || t('profile.accounts.unranked') }}
                    </span>
                  </div>

                  <div class="acc-actions">
                    <button
                      v-if="!acc.isPrimary"
                      type="button"
                      class="ghost-btn"
                      :disabled="Boolean(actionLoadingIds[acc.id])"
                      @click="handleSetPrimary(acc)"
                    >
                      {{ t('profile.accounts.setPrimary') }}
                    </button>

                    <button
                      type="button"
                      class="ghost-btn accent"
                      :disabled="Boolean(syncingIds[acc.id])"
                      @click="handleSyncStats(acc)"
                    >
                      {{
                        syncingIds[acc.id]
                          ? t('profile.accounts.syncing')
                          : t('profile.accounts.syncBtn')
                      }}
                    </button>

                    <button
                      type="button"
                      class="ghost-btn danger"
                      :disabled="Boolean(actionLoadingIds[acc.id])"
                      @click="handleUnlink(acc)"
                    >
                      {{ t('profile.accounts.unlinkBtn') }}
                    </button>
                  </div>
                </div>
              </div>

              <form class="modal-link-box" @submit.prevent="handleLinkAccount">
                <h3>{{ t('profile.accounts.linkNewTitle') }}</h3>

                <label class="field-group">
                  <span>{{ t('profile.accounts.riotIdLabel') }}</span>
                  <input
                    v-model="newRiotId"
                    type="text"
                    class="dark-input"
                    :placeholder="t('profile.accounts.riotIdPlaceholder')"
                    required
                  />
                </label>

                <label class="field-group">
                  <span>{{ t('profile.accounts.regionLabel') }}</span>
                  <select v-model="newRegion" class="dark-input">
                    <option v-for="reg in REGIONS" :key="reg.value" :value="reg.value">
                      {{ reg.label }}
                    </option>
                  </select>
                </label>

                <label class="checkbox-row">
                  <input v-model="newMakePrimary" type="checkbox" />
                  <span>{{ t('profile.accounts.makePrimaryCheckbox') }}</span>
                </label>

                <button type="submit" class="primary-cta-btn" :disabled="isLinking">
                  {{ isLinking ? t('profile.accounts.linking') : t('profile.accounts.linkBtn') }}
                </button>
              </form>
            </div>

            <!-- ВКЛАДКА 3: ЖУРНАЛ ИЗМЕНЕНИЙ -->
            <div v-else class="modal-audit-list">
              <div v-if="auditLogs.length === 0" class="showcase-empty compact">
                <p>{{ t('profile.history.noAudit') }}</p>
              </div>

              <div v-for="log in auditLogs" :key="log.id" class="audit-row">
                <div class="hr-main">
                  <strong>{{ formatAuditAction(log.action) }}</strong>
                  <span v-if="formatAuditDetails(log)" class="hr-sub">
                    {{ formatAuditDetails(log) }}
                  </span>
                </div>
                <span class="hr-date">{{ formatDate(log.createdAt, true) }}</span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>

<style scoped>
.steam-profile-page {
  position: relative;
  flex: 1;
  color: #f4f1f8;
  background: #07060b;
}

/* Полноэкранный арт за профилем */
.fullscreen-bg-artwork {
  position: fixed;
  inset: 0;
  z-index: 0;
  background-size: cover;
  background-position: center 18%;
  background-repeat: no-repeat;
  transition: background-image 0.4s ease;
}

.fullscreen-bg-vignette {
  position: fixed;
  inset: 0;
  z-index: 1;
  pointer-events: none;
  background:
    radial-gradient(circle at 50% 20%, rgba(7, 6, 11, 0.12) 0%, rgba(7, 6, 11, 0.65) 100%),
    linear-gradient(180deg, rgba(7, 6, 11, 0.35) 0%, rgba(7, 6, 11, 0.78) 100%);
}

/* Центральная стеклянная витрина в духе Steam */
.steam-glass-shell {
  position: relative;
  z-index: 2;
  width: 100%;
  max-width: 1120px;
  min-height: calc(100vh - var(--header-height, 56px));
  margin: 0 auto;
  padding: 32px 32px 64px;
  background: linear-gradient(
    180deg,
    rgba(13, 11, 20, 0.82) 0%,
    rgba(9, 8, 15, 0.90) 38%,
    rgba(8, 7, 13, 0.94) 100%
  );
  backdrop-filter: blur(18px) saturate(1.12);
  border-left: 1px solid rgba(255, 255, 255, 0.08);
  border-right: 1px solid rgba(255, 255, 255, 0.08);
  box-shadow: 0 0 80px rgba(0, 0, 0, 0.75);
}

/* Шапка профиля */
.steam-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 24px;
  padding-bottom: 28px;
  margin-bottom: 26px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.steam-header-left {
  display: flex;
  align-items: flex-start;
  gap: 22px;
  min-width: 0;
}

.steam-avatar-box {
  position: relative;
  width: 124px;
  height: 124px;
  flex-shrink: 0;
  border-radius: 10px;
  padding: 3px;
  background: linear-gradient(135deg, rgba(216, 195, 165, 0.75), rgba(225, 29, 72, 0.65));
  box-shadow: 0 12px 30px rgba(0, 0, 0, 0.6);
}

.steam-avatar-img {
  width: 100%;
  height: 100%;
  border-radius: 8px;
  object-fit: cover;
  display: block;
}

.steam-admin-ribbon {
  position: absolute;
  bottom: -7px;
  left: 50%;
  transform: translateX(-50%);
  padding: 2px 9px;
  border-radius: 4px;
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  background: #e11d48;
  color: #fff;
  box-shadow: 0 4px 12px rgba(225, 29, 72, 0.55);
}

.steam-persona {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 4px;
}

.persona-title-row {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.persona-name {
  margin: 0;
  font-family: 'Cormorant Garamond', Georgia, serif;
  font-size: 34px;
  font-weight: 700;
  line-height: 1.1;
  color: #f4f1f8;
}

.persona-discord-id {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 11px;
  color: #9892a6;
  padding: 3px 8px;
  border-radius: 5px;
  background: rgba(255, 255, 255, 0.05);
}

.persona-bio {
  margin: 0;
  font-size: 13.5px;
  line-height: 1.45;
  color: #d6d0e0;
  max-width: 540px;
}

.persona-bio.placeholder {
  color: #847e94;
  font-style: italic;
}

.persona-badges-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 4px;
}

.persona-lane-chip {
  padding: 3px 10px;
  border-radius: 5px;
  font-size: 11.5px;
  font-weight: 700;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.12);
  border: 1px solid rgba(216, 195, 165, 0.32);
}

.persona-since-chip {
  padding: 3px 10px;
  border-radius: 5px;
  font-size: 11.5px;
  color: #9892a6;
  background: rgba(255, 255, 255, 0.04);
}

/* Правый блок шапки (ранг + Edit Profile) */
.steam-header-right {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 12px;
  flex-shrink: 0;
}

.steam-rank-emblem {
  min-width: 210px;
  padding: 10px 14px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.045);
  border: 1px solid rgba(216, 195, 165, 0.25);
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.rank-emblem-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 10.5px;
  font-weight: 700;
  color: #9892a6;
}

.rank-emblem-tier {
  font-size: 16px;
  font-weight: 800;
  color: #d8c3a5;
}

.rank-emblem-riot {
  font-size: 11.5px;
  color: #c5bfd1;
}

.steam-edit-btn {
  padding: 8px 16px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.08);
  border: 1px solid rgba(255, 255, 255, 0.15);
  color: #f4f1f8;
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.16s ease;
}

.steam-edit-btn:hover {
  background: rgba(216, 195, 165, 0.18);
  border-color: rgba(216, 195, 165, 0.45);
  color: #fff;
}

/* Двухколоночная сетка витрин */
.steam-columns {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: 24px;
  align-items: start;
}

.steam-main-col,
.steam-side-col {
  display: flex;
  flex-direction: column;
  gap: 20px;
}

/* Карточка-витрина */
.showcase-box {
  border-radius: 10px;
  overflow: hidden;
  background: rgba(15, 13, 24, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.showcase-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 16px;
  background: linear-gradient(90deg, rgba(225, 29, 72, 0.22), rgba(216, 195, 165, 0.12));
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.showcase-bar-title {
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: #f4f1f8;
}

.showcase-bar-counter {
  font-size: 12px;
  font-weight: 700;
  color: #d8c3a5;
}

.showcase-mini-btn {
  padding: 4px 10px;
  border-radius: 5px;
  background: rgba(0, 0, 0, 0.35);
  border: 1px solid rgba(216, 195, 165, 0.35);
  color: #d8c3a5;
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.showcase-mini-btn:hover:not(:disabled) {
  background: rgba(216, 195, 165, 0.18);
}

.showcase-empty {
  padding: 36px 20px;
  text-align: center;
  color: #9892a6;
  font-size: 13px;
}

.showcase-empty.compact {
  padding: 22px 16px;
}

.showcase-empty h3 {
  margin: 0 0 6px;
  color: #f4f1f8;
  font-size: 16px;
}

.steam-accent-btn {
  margin-top: 12px;
  padding: 8px 16px;
  border-radius: 6px;
  border: 1px solid rgba(225, 29, 72, 0.6);
  background: rgba(225, 29, 72, 0.85);
  color: #fff;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}

/* Внутри витрины основного аккаунта */
.featured-account-body {
  padding: 18px;
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.fa-identity {
  display: flex;
  align-items: center;
  gap: 14px;
}

.fa-summoner-icon {
  width: 54px;
  height: 54px;
  border-radius: 8px;
  border: 1px solid rgba(216, 195, 165, 0.4);
}

.fa-name-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.fa-riot-id {
  font-size: 19px;
  font-weight: 700;
  color: #f4f1f8;
}

.fa-region-pill,
.fa-lvl-pill {
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.08);
  color: #d8c3a5;
}

.fa-sync-note {
  display: block;
  margin-top: 3px;
  font-size: 11.5px;
  color: #847e94;
}

.fa-stats-strip {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  padding: 14px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.28);
  border: 1px solid rgba(255, 255, 255, 0.05);
}

.fa-stat-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.fa-stat-big {
  font-size: 17px;
  font-weight: 800;
  color: #f4f1f8;
}

.fa-stat-big.gold {
  color: #d8c3a5;
}

.fa-stat-caption {
  font-size: 11px;
  color: #8f899e;
}

.fa-mastery-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 12px 14px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.025);
}

.fa-sub-label {
  display: block;
  font-size: 11px;
  color: #8f899e;
  margin-bottom: 7px;
}

.fa-champs-row,
.fa-roles-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.fa-champ-badge {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 5px 10px 5px 6px;
  border-radius: 7px;
  background: rgba(15, 13, 24, 0.85);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.fa-champ-badge img {
  width: 28px;
  height: 28px;
  border-radius: 5px;
  object-fit: cover;
}

.fa-champ-meta {
  display: flex;
  flex-direction: column;
  line-height: 1.2;
}

.fa-champ-meta strong {
  font-size: 12px;
  color: #f4f1f8;
}

.fa-champ-meta span {
  font-size: 10.5px;
  color: #9892a6;
}

.fa-role-tag {
  padding: 5px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  color: #d8c3a5;
  background: rgba(216, 195, 165, 0.11);
  border: 1px solid rgba(216, 195, 165, 0.25);
}

/* Список турниров */
.tournament-activity-list {
  padding: 14px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.activity-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 14px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.28);
  border: 1px solid rgba(255, 255, 255, 0.06);
  text-decoration: none;
  color: inherit;
  transition: border-color 0.15s ease, background 0.15s ease;
}

.activity-item:hover {
  background: rgba(255, 255, 255, 0.04);
  border-color: rgba(216, 195, 165, 0.35);
}

.activity-item-left {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.activity-title {
  font-size: 14px;
  color: #f4f1f8;
}

.activity-sub {
  font-size: 12px;
  color: #8f899e;
}

.activity-item-right {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.activity-status {
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 800;
  text-transform: uppercase;
  background: rgba(52, 211, 153, 0.14);
  color: #34d399;
}

.activity-date {
  font-size: 11px;
  color: #7d778c;
}

/* Правый сайдбар */
.side-box {
  padding: 16px;
  border-radius: 10px;
  background: rgba(15, 13, 24, 0.72);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.online-status-line {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  font-weight: 700;
  color: #34d399;
  padding-bottom: 12px;
  margin-bottom: 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.07);
}

.online-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #34d399;
  box-shadow: 0 0 8px #34d399;
}

.side-counters {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.side-counter-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12.5px;
  color: #9892a6;
}

.side-counter-row strong {
  font-size: 13.5px;
  color: #f4f1f8;
}

.side-box-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.side-box-head h3 {
  margin: 0;
  font-size: 13.5px;
  font-weight: 700;
  color: #f4f1f8;
}

.side-link-btn {
  background: transparent;
  border: 0;
  color: #d8c3a5;
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.side-link-btn:hover {
  text-decoration: underline;
}

.side-accounts-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.side-acc-card {
  padding: 10px 11px;
  border-radius: 7px;
  background: rgba(0, 0, 0, 0.28);
  border: 1px solid rgba(255, 255, 255, 0.06);
}

.side-acc-card.primary {
  border-color: rgba(216, 195, 165, 0.32);
}

.side-acc-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 4px;
}

.side-acc-riot {
  font-size: 13px;
  font-weight: 700;
  color: #f4f1f8;
}

.side-primary-tag {
  color: #d8c3a5;
  font-size: 12px;
}

.side-acc-bottom {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
}

.side-acc-rank {
  font-size: 11.5px;
  color: #9892a6;
}

.side-tiny-btn {
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.1);
  color: #d8c3a5;
  font-size: 10.5px;
  cursor: pointer;
}

.side-audit-trigger {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  padding: 11px 14px;
  border-radius: 8px;
  background: rgba(15, 13, 24, 0.65);
  border: 1px solid rgba(255, 255, 255, 0.07);
  color: #9892a6;
  font-size: 12px;
  cursor: pointer;
  transition: color 0.15s ease, border-color 0.15s ease;
}

.side-audit-trigger:hover {
  color: #f4f1f8;
  border-color: rgba(216, 195, 165, 0.35);
}

/* МОДАЛЬНОЕ ОКНО РЕДАКТИРОВАНИЯ */
.edit-modal-backdrop {
  position: fixed;
  inset: 0;
  z-index: 90;
  background: rgba(5, 4, 9, 0.72);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.edit-modal-card {
  width: 100%;
  max-width: 980px;
  max-height: 88vh;
  display: flex;
  flex-direction: column;
  border-radius: 14px;
  background: rgba(13, 11, 21, 0.97);
  border: 1px solid rgba(255, 255, 255, 0.12);
  box-shadow: 0 24px 70px rgba(0, 0, 0, 0.85);
  overflow: hidden;
}

.edit-modal-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 18px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.02);
}

.edit-modal-tabs {
  display: flex;
  gap: 6px;
}

.modal-tab-btn {
  padding: 14px 14px;
  border: 0;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: #9892a6;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.modal-tab-btn.active {
  color: #d8c3a5;
  border-bottom-color: #d8c3a5;
}

.modal-close-btn {
  width: 32px;
  height: 32px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.04);
  color: #c5bfd1;
  cursor: pointer;
}

.edit-modal-body {
  padding: 22px;
  overflow-y: auto;
}

.modal-appearance-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 290px;
  gap: 22px;
  align-items: start;
}

.modal-section-top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.modal-section-top h3,
.modal-bio-col h3,
.modal-link-box h3 {
  margin: 0 0 4px;
  font-size: 16px;
  color: #f4f1f8;
}

.modal-section-top p {
  margin: 0;
  font-size: 12.5px;
  color: #8f899e;
}

.mode-switcher {
  display: inline-flex;
  gap: 4px;
  padding: 4px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.04);
  margin-bottom: 14px;
}

.mode-btn {
  padding: 6px 12px;
  border: 0;
  border-radius: 6px;
  background: transparent;
  color: #9892a6;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.mode-btn.active {
  background: rgba(216, 195, 165, 0.16);
  color: #d8c3a5;
}

.skins-browser {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

/* Полоса выбора из всех ~170 чемпионов */
.champions-strip {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  padding: 6px 2px 10px;
}

.champ-selector-item {
  flex-shrink: 0;
  width: 68px;
  padding: 6px 4px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.025);
  color: #b7b1c6;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 5px;
  cursor: pointer;
  transition: all 0.14s ease;
}

.champ-selector-item:hover {
  border-color: rgba(216, 195, 165, 0.4);
  color: #f4f1f8;
}

.champ-selector-item.active {
  border-color: #d8c3a5;
  background: rgba(216, 195, 165, 0.14);
  color: #fff;
}

.champ-selector-item img {
  width: 38px;
  height: 38px;
  border-radius: 6px;
  object-fit: cover;
}

.champ-selector-item span {
  font-size: 10.5px;
  font-weight: 600;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.skins-section-title {
  font-size: 12px;
  font-weight: 700;
  color: #d8c3a5;
  margin-bottom: 8px;
}

.splash-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 10px;
  max-height: 320px;
  overflow-y: auto;
  padding-right: 4px;
}

.splash-tile {
  position: relative;
  aspect-ratio: 16 / 9;
  padding: 0;
  border-radius: 8px;
  overflow: hidden;
  border: 2px solid transparent;
  background: #12101c;
  cursor: pointer;
  transition: transform 0.14s ease, border-color 0.14s ease;
}

.splash-tile:hover {
  transform: translateY(-2px);
  border-color: rgba(216, 195, 165, 0.45);
}

.splash-tile.selected {
  border-color: #e11d48;
  box-shadow: 0 0 14px rgba(225, 29, 72, 0.5);
}

.splash-tile img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.splash-caption {
  position: absolute;
  inset: auto 0 0 0;
  padding: 4px 7px;
  background: linear-gradient(180deg, transparent, rgba(7, 6, 11, 0.94));
  color: #f4f1f8;
  font-size: 10.5px;
  font-weight: 600;
  text-align: left;
}

.modal-bio-col,
.modal-link-box {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 16px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.modal-accounts-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: 20px;
  align-items: start;
}

.modal-accounts-list,
.modal-audit-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.modal-acc-row,
.audit-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 14px;
  border-radius: 9px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.modal-acc-row.primary {
  border-color: rgba(216, 195, 165, 0.35);
}

.acc-name-line {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 3px;
}

.region-badge {
  padding: 2px 6px;
  border-radius: 4px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.08);
  color: #b7b1c6;
}

.primary-badge {
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 10.5px;
  font-weight: 700;
  background: rgba(216, 195, 165, 0.16);
  color: #d8c3a5;
}

.sync-timestamp,
.hr-sub {
  font-size: 12px;
  color: #8f899e;
}

.acc-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.ghost-btn {
  padding: 5px 10px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.05);
  border: 1px solid rgba(255, 255, 255, 0.11);
  color: #d0cadb;
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.ghost-btn.accent {
  border-color: rgba(216, 195, 165, 0.35);
  color: #d8c3a5;
}

.ghost-btn.danger {
  border-color: rgba(248, 113, 113, 0.3);
  color: #f87171;
}

.field-group {
  display: flex;
  flex-direction: column;
  gap: 6px;
  font-size: 12px;
  font-weight: 600;
  color: #b7b1c6;
}

.dark-input {
  width: 100%;
  padding: 9px 11px;
  border-radius: 7px;
  background: rgba(7, 6, 11, 0.95);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #f4f1f8;
  font-size: 13px;
  outline: none;
}

.dark-input:focus {
  border-color: rgba(216, 195, 165, 0.55);
}

.dark-textarea {
  resize: vertical;
  min-height: 84px;
  font-family: inherit;
}

.lanes-selector {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.lane-pill-btn {
  padding: 6px 10px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.11);
  background: rgba(255, 255, 255, 0.03);
  color: #b7b1c6;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.lane-pill-btn.active {
  background: rgba(216, 195, 165, 0.18);
  border-color: #d8c3a5;
  color: #f4f1f8;
}

.checkbox-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  color: #b7b1c6;
  cursor: pointer;
}

.primary-cta-btn {
  width: 100%;
  padding: 10px 14px;
  border-radius: 8px;
  border: 1px solid rgba(225, 29, 72, 0.6);
  background: linear-gradient(135deg, rgba(225, 29, 72, 0.85), rgba(190, 18, 60, 0.9));
  color: #fff;
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.hidden-file-input {
  display: none;
}

.upload-dropzone {
  width: 100%;
  padding: 32px 16px;
  border-radius: 10px;
  border: 1.5px dashed rgba(216, 195, 165, 0.35);
  background: rgba(255, 255, 255, 0.02);
  color: #f4f1f8;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  cursor: pointer;
}

.upload-dropzone span {
  font-size: 11.5px;
  color: #8f899e;
}

.hr-main {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.hr-main strong {
  font-size: 13px;
  color: #f4f1f8;
}

.hr-date {
  font-size: 11px;
  color: #7d778c;
}

.spinner {
  width: 24px;
  height: 24px;
  margin: 0 auto;
  border-radius: 50%;
  border: 2px solid rgba(216, 195, 165, 0.25);
  border-top-color: #d8c3a5;
  animation: spin 0.7s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

@media (max-width: 920px) {
  .steam-columns,
  .modal-appearance-layout,
  .modal-accounts-layout {
    grid-template-columns: 1fr;
  }

  .steam-header {
    flex-direction: column;
  }

  .steam-header-right {
    align-items: flex-start;
  }

  .fa-stats-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
