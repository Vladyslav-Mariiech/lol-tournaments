<script setup lang="ts">
import { ref, computed, onMounted, watch, nextTick , onUnmounted} from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import {
  useAuthStore,
  type LolAccount,
  type ChampionTierRow,
  type ChampionTierListBuild,
  type ProfileGlassOpacity,
  type DraftAvatarMode,
} from '@/stores/auth'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import { useNotificationsStore } from '@/stores/notifications'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import {
  createDefaultTierRows,
  normalizeTierListBuilds,
  sortBuildsDefaultFirst,
} from '@/utils/tierList'
import type { ChampionRole } from '@/types/drafter'
import ShaderBackground from '@/components/common/ShaderBackground.vue'
import {
  SHADER_PRESETS,
  SHADER_QUALITIES,
  SHADER_VARIANTS,
  buildCssGradientFallback,
  getDefaultProfileShader,
  normalizeProfileShader,
  type ProfileShaderConfig,
  type ProfileShaderQuality,
  type ProfileShaderVariant,
  type ShaderPreset,
} from '@/utils/profileShader'

interface PublicProfilePayload {
  id: number
  discordId?: string
  discordUsername?: string | null
  username: string
  avatar: string | null
  avatarUrl?: string | null
  roles: string[]
  profileShader?: ProfileShaderConfig | null
  profileGlassOpacity?: ProfileGlassOpacity
  draftAvatarMode?: DraftAvatarMode
  draftCardSkin?: string | null
  preferredRoles: string[]
  championTierList?: ChampionTierListBuild[] | ChampionTierRow[]
  bio: string | null
  createdAt?: string | null
}

interface AchievementEntry {
  tournamentId: number | null
  tournamentName: string | null
  unlockedAt: string
}

interface UserAchievementBadge {
  code: string
  count: number
  tier: string | null
  latestUnlockedAt: string
  entries: AchievementEntry[]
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
  loadingUrl: string
}

const ACHIEVEMENT_CATALOG_CODES = [
  'TOURNAMENT_CHAMPION',
  'UNDEFEATED_RUN',
  'TOURNAMENT_FINALIST',
  'FIRST_OVERALL_PICK',
  'DRAFT_CAPTAIN',
  'ARENA_VETERAN',
] as const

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

const TIER_ROLE_FILTERS: Array<{ code: 'all' | ChampionRole; label: string }> = [
  { code: 'all', label: 'All' },
  { code: 'top', label: 'Top' },
  { code: 'jungle', label: 'Jungle' },
  { code: 'mid', label: 'Mid' },
  { code: 'adc', label: 'ADC' },
  { code: 'support', label: 'Support' },
]

const TIER_PALETTE = [
  '#ff7f7f',
  '#ffbf7f',
  '#ffdf7f',
  '#ffff7f',
  '#bfff7f',
  '#7fff7f',
  '#7fffff',
  '#7fbfff',
  '#bf7fff',
  '#ff7fbf',
]

const MAX_TIER_BUILDS = 6

const route = useRoute()
const authStore = useAuthStore()
const notifications = useNotificationsStore()
const { t, te, locale } = useI18n({ useScope: 'global' })

const targetPlayerId = computed<number | null>(() => {
  const raw = route.params.id
  if (!raw) return null
  const num = Number(raw)
  return Number.isFinite(num) && num > 0 ? num : null
})

const isOwnProfile = computed(() => {
  if (!targetPlayerId.value) return true
  return authStore.user?.id === targetPlayerId.value
})

const isLoadingProfile = ref(true)
const profileNotFound = ref(false)
const viewedProfile = ref<PublicProfilePayload | null>(null)
const accounts = ref<LolAccount[]>([])
const achievements = ref<UserAchievementBadge[]>([])
const registrations = ref<RegistrationHistoryItem[]>([])

// Режим просмотра чистого фона без карточек
const isBgPreviewMode = ref(false)

// Модальные окна
const showEditModal = ref(false)
const editTab = ref<'appearance' | 'draftCard' | 'tierlist' | 'accounts'>('appearance')
const showAchievementsModal = ref(false)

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

// Настройки профиля, никнейма, фона и прозрачности
const editUsername = ref('')
const currentThemeId = ref<string>(
  typeof document !== 'undefined'
    ? (document.documentElement.getAttribute('data-theme') || 'akali-crimson')
    : 'akali-crimson',
)
let themeObserver: MutationObserver | null = null

const selectedShader = ref<ProfileShaderConfig>(
  !targetPlayerId.value
    ? normalizeProfileShader(authStore.user?.profileShader, currentThemeId.value)
    : getDefaultProfileShader(currentThemeId.value),
)
const glassOpacity = ref<ProfileGlassOpacity>((!targetPlayerId.value ? authStore.user?.profileGlassOpacity : null) ?? 'standard')
const selectedRoles = ref<string[]>([])
const bioText = ref('')
const isSavingProfile = ref(false)

const shaderPreviewStyle = computed(() => ({
  background: selectedShader.value.enabled
    ? buildCssGradientFallback(selectedShader.value.colors, selectedShader.value.intensity)
    : 'var(--bg-deep)',
}))

// Настройки карточки игрока для драфта
const draftAvatarMode = ref<DraftAvatarMode>(
  (!targetPlayerId.value ? authStore.user?.draftAvatarMode : null) ?? 'discord',
)
const selectedDraftCardSkin = ref<string | null>(
  !targetPlayerId.value ? (authStore.user?.draftCardSkin ?? null) : null,
)
const activeDraftSkinChampionId = ref<string>('Sylas')
const savedDraftCardSnapshot = ref('')
const isSavingDraftCard = ref(false)
const failedDraftPreviewUrls = ref<Record<string, boolean>>({})

// Снимки сохранённого состояния для подсветки кнопок сохранения при наличии изменений
const savedAppearanceSnapshot = ref('')
const savedTierBuildsSnapshot = ref('')

// Состояние нескольких сборок тир-листов
const tierBuilds = ref<ChampionTierListBuild[]>([])
const activeEditBuildId = ref<string>('')
const activeShowcaseBuildIndex = ref<number>(0)
const showcaseCarouselRef = ref<HTMLElement | null>(null)

const activeTierRowId = ref<string>('')
const openColorPickerRowId = ref<string | null>(null)
const tierChampSearch = ref('')
const tierRoleFilter = ref<'all' | ChampionRole>('all')
const hidePlacedChamps = ref(false)
const isSavingTierList = ref(false)
const dragPayload = ref<{ champId: string; fromRowId: string | null } | null>(null)
const dragOverRowId = ref<string | null>(null)

const displayUsername = computed(() => {
  return viewedProfile.value?.username || (isOwnProfile.value ? authStore.user?.username : '') || ''
})

const displayDiscordTag = computed(() => {
  return (
    viewedProfile.value?.discordUsername ||
    (isOwnProfile.value ? authStore.user?.discordUsername : null) ||
    displayUsername.value
  )
})

const displayAvatarUrl = computed(() => {
  if (viewedProfile.value?.avatarUrl) return viewedProfile.value.avatarUrl
  if (isOwnProfile.value) return authStore.avatarUrl
  return 'https://cdn.discordapp.com/embed/avatars/0.png'
})

const displayIsAdmin = computed(() => {
  return viewedProfile.value?.roles?.includes('ROLE_ADMIN') ?? false
})

const displayCreatedAt = computed(() => {
  return viewedProfile.value?.createdAt || (isOwnProfile.value ? authStore.user?.createdAt : null) || null
})

const primaryAcc = computed<LolAccount | null>(() => {
  return accounts.value.find((a) => a.isPrimary) || accounts.value[0] || null
})

// Снимки для отслеживания несохранённых изменений
function buildAppearanceStateString(): string {
  return JSON.stringify({
    username: editUsername.value.trim(),
    bio: bioText.value.replace(/\s+/g, ' ').trim(),
    preferredRoles: [...selectedRoles.value],
    profileShader: selectedShader.value,
    profileGlassOpacity: glassOpacity.value,
  })
}

const hasAppearanceChanges = computed(() => {
  if (!savedAppearanceSnapshot.value) return false
  return buildAppearanceStateString() !== savedAppearanceSnapshot.value
})

function buildDraftCardStateString(): string {
  return JSON.stringify({
    draftAvatarMode: draftAvatarMode.value,
    draftCardSkin: selectedDraftCardSkin.value,
  })
}

const hasDraftCardChanges = computed(() => {
  if (!savedDraftCardSnapshot.value) return false
  return buildDraftCardStateString() !== savedDraftCardSnapshot.value
})

const activeDraftChampionObj = computed(() => {
  return catalog.value?.byId[activeDraftSkinChampionId.value] ?? catalog.value?.champions[0] ?? null
})

const activeDraftChampionSkins = computed<ChampionSkinItem[]>(() => {
  const id = activeDraftChampionObj.value?.id
  if (!id) return []
  return skinsCache.value[id] ?? []
})

const previewDraftAvatarUrl = computed(() => {
  if (draftAvatarMode.value === 'lol_icon' && primaryProfileIconUrl.value) {
    return primaryProfileIconUrl.value
  }
  return displayAvatarUrl.value
})

const previewDraftCardArtUrl = computed<string | null>(() => {
  if (selectedDraftCardSkin.value) {
    const customUrl = `https://ddragon.leagueoflegends.com/cdn/img/champion/loading/${selectedDraftCardSkin.value}.jpg`
    if (!failedDraftPreviewUrls.value[customUrl]) {
      return customUrl
    }
  }

  const topChampId = primaryAcc.value?.statsJson?.topChampions?.[0]?.championId
  if (typeof topChampId === 'number' && topChampId > 0 && catalog.value) {
    const found = catalog.value.champions.find((c) => c.key === topChampId)
    if (found && !failedDraftPreviewUrls.value[found.loadingUrl]) {
      return found.loadingUrl
    }
  }

  return null
})

const previewDraftNameParts = computed(() => {
  const full = primaryAcc.value?.riotId || displayUsername.value || 'Summoner'
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
})

const previewDraftTierSlug = computed(() => primaryAcc.value?.tierSlug || 'unranked')

const previewDraftShortRank = computed(() => {
  return (primaryAcc.value?.lolRank || 'Unranked').split(' (')[0] || 'Unranked'
})

const hasTierListChanges = computed(() => {
  if (!savedTierBuildsSnapshot.value) return false
  return JSON.stringify(tierBuilds.value) !== savedTierBuildsSnapshot.value
})

const canLinkAccount = computed(() => {
  return newRiotId.value.trim().length >= 3 && !isLinking.value
})

// Полный каталог достижений (открытые + закрытые с условиями)
const fullAchievementsCatalog = computed(() => {
  const earnedMap = new Map<string, UserAchievementBadge>()
  for (const item of achievements.value) {
    earnedMap.set(item.code, item)
  }

  return ACHIEVEMENT_CATALOG_CODES.map((code) => {
    const earned = earnedMap.get(code) ?? null
    return {
      code,
      unlocked: Boolean(earned),
      earned,
    }
  })
})

const showcaseBuilds = computed(() => {
  const ordered = sortBuildsDefaultFirst(tierBuilds.value)
  return ordered
    .map((build) => ({
      ...build,
      nonEmptyRows: build.rows.filter((r) => Array.isArray(r.champions) && r.champions.length > 0),
    }))
    .filter((build) => build.nonEmptyRows.length > 0)
})

const currentEditBuild = computed<ChampionTierListBuild | null>(() => {
  return tierBuilds.value.find((b) => b.id === activeEditBuildId.value) ?? tierBuilds.value[0] ?? null
})

const activeEditRows = computed<ChampionTierRow[]>(() => {
  return currentEditBuild.value?.rows ?? []
})

const placedChampionsSet = computed(() => {
  const set = new Set<string>()
  for (const row of activeEditRows.value) {
    for (const champId of row.champions) {
      set.add(champId)
    }
  }
  return set
})

const filteredTierBankChampions = computed(() => {
  if (!catalog.value) return []
  const q = tierChampSearch.value.trim().toLowerCase()
  return catalog.value.champions.filter((c) => {
    if (tierRoleFilter.value !== 'all' && !c.roles.includes(tierRoleFilter.value)) {
      return false
    }
    if (hidePlacedChamps.value && placedChampionsSet.value.has(c.id)) {
      return false
    }
    if (q && !c.name.toLowerCase().includes(q) && !c.id.toLowerCase().includes(q)) {
      return false
    }
    return true
  })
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

const primaryProfileIconUrl = computed(() => {
  const iconId = primaryAcc.value?.statsJson?.profileIconId
  const ver = catalog.value?.version || '15.24.1'
  if (!iconId) return null
  return `https://ddragon.leagueoflegends.com/cdn/${ver}/img/profileicon/${iconId}.png`
})

function getChampionIconUrl(champId: string): string {
  const found = catalog.value?.byId[champId]
  if (found) return found.iconUrl
  const ver = catalog.value?.version || '15.24.1'
  return `https://ddragon.leagueoflegends.com/cdn/${ver}/img/champion/${champId}.png`
}

function getChampionName(champId: string): string {
  return catalog.value?.byId[champId]?.name || champId
}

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

function formatAchievementTitle(code: string): string {
  const key = `profile.achievements.items.${code}.title`
  return te(key) ? t(key) : code
}

function formatAchievementCondition(code: string): string {
  const key = `profile.achievements.items.${code}.condition`
  return te(key) ? t(key) : ''
}

function formatAchievementSubtitle(ach: UserAchievementBadge): string {
  if (ach.code === 'ARENA_VETERAN') {
    return t('profile.achievements.items.ARENA_VETERAN.desc', { count: ach.count })
  }
  const names = ach.entries
    .map((e) => e.tournamentName)
    .filter((n): n is string => Boolean(n))
  if (names.length === 0) {
    const key = `profile.achievements.items.${ach.code}.desc`
    return te(key) ? t(key) : ''
  }
  if (names.length <= 2) {
    return names.join(', ')
  }
  return `${names.slice(0, 2).join(', ')} +${names.length - 2}`
}

// --- Навигация по карусели сборок тир-листов ---
function selectShowcaseBuild(index: number) {
  const total = showcaseBuilds.value.length
  if (total === 0) return
  const clamped = ((index % total) + total) % total
  activeShowcaseBuildIndex.value = clamped

  const container = showcaseCarouselRef.value
  if (container) {
    container.scrollTo({
      left: clamped * container.clientWidth,
      behavior: 'smooth',
    })
  }
}

function onShowcaseCarouselScroll() {
  const container = showcaseCarouselRef.value
  if (!container || container.clientWidth <= 0) return
  const idx = Math.round(container.scrollLeft / container.clientWidth)
  if (idx >= 0 && idx < showcaseBuilds.value.length && idx !== activeShowcaseBuildIndex.value) {
    activeShowcaseBuildIndex.value = idx
  }
}

async function fetchChampionSkins(champId: string) {
  if (!champId || skinsCache.value[champId]) return
  const ver = catalog.value?.version || '15.24.1'
  const ddragonLocale = locale.value === 'en' ? 'en_US' : 'ru_RU'

  skinsAbortController?.abort()
  const controller = new AbortController()
  skinsAbortController = controller

  isLoadingSkins.value = true
  try {
    const res = await fetch(
      `https://ddragon.leagueoflegends.com/cdn/${ver}/data/${ddragonLocale}/champion/${champId}.json`,
      { signal: controller.signal },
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
        loadingUrl: `https://ddragon.leagueoflegends.com/cdn/img/champion/loading/${champId}_${s.num}.jpg`,
      }))
  } catch (e) {
    if ((e as { name?: string })?.name === 'AbortError') return
    console.error('Ошибка загрузки образов чемпиона:', e)
  } finally {
    if (skinsAbortController === controller) {
      isLoadingSkins.value = false
    }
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

function selectChampionForDraftCard(champId: string) {
  activeDraftSkinChampionId.value = champId
  void fetchChampionSkins(champId)
}

function ensureEditableTierBuild() {
  if (tierBuilds.value.length === 0) {
    const newBuild: ChampionTierListBuild = {
      id: `build_${Date.now().toString(36)}`,
      name: t('profile.tierList.defaultBuildName'),
      isDefault: true,
      rows: createDefaultTierRows(),
    }
    tierBuilds.value = [newBuild]
    activeEditBuildId.value = newBuild.id
  } else if (!activeEditBuildId.value || !tierBuilds.value.some((b) => b.id === activeEditBuildId.value)) {
    const defaultBuild = tierBuilds.value.find((b) => b.isDefault) ?? tierBuilds.value[0]!
    activeEditBuildId.value = defaultBuild.id
  }

  const rows = currentEditBuild.value?.rows ?? []
  if (!activeTierRowId.value || !rows.some((r) => r.id === activeTierRowId.value)) {
    activeTierRowId.value = rows[0]?.id || ''
  }
}

function openEditModal(tab: 'appearance' | 'draftCard' | 'tierlist' | 'accounts' = 'appearance') {
  if (!isOwnProfile.value) return
  editTab.value = tab
  showEditModal.value = true
  if (tab === 'draftCard') {
    void fetchChampionSkins(activeDraftSkinChampionId.value)
  } else if (tab === 'tierlist') {
    ensureEditableTierBuild()
  }
}

watch(editTab, (next) => {
  if (next === 'draftCard') {
    void fetchChampionSkins(activeDraftSkinChampionId.value)
  } else if (next === 'tierlist') {
    ensureEditableTierBuild()
  }
})

async function fetchProfileData() {
  isLoadingProfile.value = true
  profileNotFound.value = false
  try {
    const endpoint = isOwnProfile.value
      ? '/api/user/profile'
      : `/api/players/${targetPlayerId.value}`

    const res = await fetch(endpoint, { credentials: 'include' })
    if (res.status === 404) {
      profileNotFound.value = true
      return
    }
    if (!res.ok) return
    const data = await res.json()

    if (data.profile) {
      viewedProfile.value = data.profile
      editUsername.value = data.profile.username ?? ''
      selectedShader.value = normalizeProfileShader(data.profile.profileShader, currentThemeId.value)
      glassOpacity.value = data.profile.profileGlassOpacity || 'standard'
      selectedRoles.value = Array.isArray(data.profile.preferredRoles)
        ? [...data.profile.preferredRoles]
        : []

      tierBuilds.value = normalizeTierListBuilds(
        data.profile.championTierList,
        t('profile.tierList.defaultBuildName'),
      )
      savedTierBuildsSnapshot.value = JSON.stringify(tierBuilds.value)

      activeShowcaseBuildIndex.value = 0
      await nextTick()
      if (showcaseCarouselRef.value) {
        showcaseCarouselRef.value.scrollLeft = 0
      }

      bioText.value = data.profile.bio ?? ''
      draftAvatarMode.value = data.profile.draftAvatarMode || 'discord'
      selectedDraftCardSkin.value = data.profile.draftCardSkin ?? null
      savedAppearanceSnapshot.value = buildAppearanceStateString()
      savedDraftCardSnapshot.value = buildDraftCardStateString()

      if (selectedDraftCardSkin.value) {
        const draftChampPart = selectedDraftCardSkin.value.split('_')[0]
        if (draftChampPart) {
          activeDraftSkinChampionId.value = draftChampPart
        }
      } else {
        const topChampKey = primaryAcc.value?.statsJson?.topChampions?.[0]?.championId
        const topChamp = topChampKey ? catalog.value?.champions.find((c) => c.key === topChampKey) : null
        if (topChamp) {
          activeDraftSkinChampionId.value = topChamp.id
        }
      }

    }

    accounts.value = Array.isArray(data.accounts) ? data.accounts : []
    if (isOwnProfile.value) {
      authStore.accounts = [...accounts.value]
      authStore.accountsLoaded = true
    }

    achievements.value = Array.isArray(data.achievements) ? data.achievements : []
    registrations.value = Array.isArray(data.registrations) ? data.registrations : []
  } catch (e) {
    console.error('Ошибка загрузки профиля:', e)
  } finally {
    isLoadingProfile.value = false
  }
}

watch([targetPlayerId, () => authStore.user?.id], () => {
  showEditModal.value = false
  isBgPreviewMode.value = false
  void fetchProfileData()
})

// --- Управление сборками тир-листов ---
function switchEditBuild(buildId: string) {
  activeEditBuildId.value = buildId
  openColorPickerRowId.value = null
  const target = tierBuilds.value.find((b) => b.id === buildId)
  activeTierRowId.value = target?.rows[0]?.id || ''
}

function addTierBuild() {
  if (tierBuilds.value.length >= MAX_TIER_BUILDS) return
  const nextIndex = tierBuilds.value.length + 1
  const newId = `build_${Date.now().toString(36)}`
  const rows = createDefaultTierRows()
  tierBuilds.value.push({
    id: newId,
    name: `${t('profile.tierList.newBuildDefaultPrefix')} #${nextIndex}`,
    isDefault: tierBuilds.value.length === 0,
    rows,
  })
  activeEditBuildId.value = newId
  activeTierRowId.value = rows[0]?.id || ''
}

function setDefaultTierBuild(buildId: string) {
  for (const build of tierBuilds.value) {
    build.isDefault = build.id === buildId
  }
}

function removeTierBuild(buildId: string) {
  if (tierBuilds.value.length <= 1) return
  const removed = tierBuilds.value.find((b) => b.id === buildId)
  tierBuilds.value = tierBuilds.value.filter((b) => b.id !== buildId)

  if (removed?.isDefault && tierBuilds.value[0]) {
    tierBuilds.value[0].isDefault = true
  }
  if (activeEditBuildId.value === buildId && tierBuilds.value[0]) {
    switchEditBuild(tierBuilds.value[0].id)
  }
}

// --- Управление строками и чемпионами в активной сборке ---
function addTierRow() {
  const build = currentEditBuild.value
  if (!build || build.rows.length >= 8) return
  const nextColor = TIER_PALETTE[build.rows.length % TIER_PALETTE.length] || '#7fbfff'
  const newId = `tier_${Date.now().toString(36)}`
  build.rows.push({
    id: newId,
    label: `Tier ${build.rows.length + 1}`,
    color: nextColor,
    champions: [],
  })
  activeTierRowId.value = newId
}

function removeTierRow(rowId: string) {
  const build = currentEditBuild.value
  if (!build || build.rows.length <= 1) return
  build.rows = build.rows.filter((r) => r.id !== rowId)
  if (activeTierRowId.value === rowId) {
    activeTierRowId.value = build.rows[0]?.id || ''
  }
}

function moveTierRow(index: number, delta: -1 | 1) {
  const build = currentEditBuild.value
  if (!build) return
  const targetIdx = index + delta
  if (targetIdx < 0 || targetIdx >= build.rows.length) return
  const copy = [...build.rows]
  const [moved] = copy.splice(index, 1)
  if (!moved) return
  copy.splice(targetIdx, 0, moved)
  build.rows = copy
}

function setRowColor(rowId: string, color: string) {
  const row = activeEditRows.value.find((r) => r.id === rowId)
  if (row) {
    row.color = color
  }
  openColorPickerRowId.value = null
}

function addChampionToTier(rowId: string, champId: string, beforeChampId?: string) {
  const build = currentEditBuild.value
  if (!build) return
  const targetRow = build.rows.find((r) => r.id === rowId)
  if (!targetRow) return

  for (const r of build.rows) {
    r.champions = r.champions.filter((c) => c !== champId)
  }

  if (beforeChampId) {
    const insertIdx = targetRow.champions.indexOf(beforeChampId)
    if (insertIdx !== -1) {
      targetRow.champions.splice(insertIdx, 0, champId)
      return
    }
  }
  targetRow.champions.push(champId)
}

function removeChampionFromTier(rowId: string, champId: string) {
  const row = activeEditRows.value.find((r) => r.id === rowId)
  if (!row) return
  row.champions = row.champions.filter((c) => c !== champId)
}

function handleBankChampionClick(champId: string) {
  ensureEditableTierBuild()
  const targetId = activeTierRowId.value || activeEditRows.value[0]?.id
  if (!targetId) return
  addChampionToTier(targetId, champId)
}

function onDragStartChamp(champId: string, fromRowId: string | null, e: DragEvent) {
  dragPayload.value = { champId, fromRowId }
  if (e.dataTransfer) {
    e.dataTransfer.effectAllowed = 'move'
    e.dataTransfer.setData('text/plain', champId)
  }
}

function onDropOnRow(rowId: string, beforeChampId?: string) {
  if (!dragPayload.value) return
  addChampionToTier(rowId, dragPayload.value.champId, beforeChampId)
  activeTierRowId.value = rowId
  dragPayload.value = null
  dragOverRowId.value = null
}

function onDragEndChamp() {
  dragPayload.value = null
  dragOverRowId.value = null
}

function clearCurrentBuildChampions() {
  for (const row of activeEditRows.value) {
    row.champions = []
  }
}

async function handleSaveTierList() {
  if (!hasTierListChanges.value) return
  isSavingTierList.value = true
  try {
    const cleanedBuilds = tierBuilds.value.map((b, idx) => ({
      id: b.id,
      name: b.name.trim() || `${t('profile.tierList.defaultBuildName')} #${idx + 1}`,
      isDefault: b.isDefault,
      rows: b.rows,
    }))

    const res = await fetch('/api/user/profile', {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({
        championTierList: cleanedBuilds,
      }),
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось сохранить тир-лист')
      return
    }

    if (data.profile?.championTierList) {
      tierBuilds.value = normalizeTierListBuilds(
        data.profile.championTierList,
        t('profile.tierList.defaultBuildName'),
      )
      if (authStore.user) {
        authStore.user.championTierList = tierBuilds.value
      }
    }

    savedTierBuildsSnapshot.value = JSON.stringify(tierBuilds.value)
    activeShowcaseBuildIndex.value = 0
    await nextTick()
    if (showcaseCarouselRef.value) {
      showcaseCarouselRef.value.scrollLeft = 0
    }

    notifications.success(t('profile.tierList.savedToast'))
    showEditModal.value = false
  } catch {
    notifications.error('Ошибка сети при сохранении тир-листа')
  } finally {
    isSavingTierList.value = false
  }
}

// --- Управление LoL-аккаунтами ---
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
  if (!isOwnProfile.value || account.isPrimary || actionLoadingIds.value[account.id]) return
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
  if (!isOwnProfile.value || actionLoadingIds.value[account.id]) return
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
  if (!isOwnProfile.value || syncingIds.value[account.id]) return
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

function selectShaderVariant(variant: ProfileShaderVariant) {
  selectedShader.value = {
    ...selectedShader.value,
    enabled: true,
    variant,
    preset: selectedShader.value.preset === 'off' ? 'custom' : selectedShader.value.preset,
  }
}

function applyShaderPreset(preset: ShaderPreset) {
  selectedShader.value = {
    enabled: true,
    variant: preset.variant,
    preset: preset.id,
    colors: [...preset.colors] as ProfileShaderConfig['colors'],
    speed: preset.speed,
    intensity: preset.intensity,
    quality: selectedShader.value.quality,
  }
}

function toggleShaderEnabled() {
  const nextEnabled = !selectedShader.value.enabled
  selectedShader.value = {
    ...selectedShader.value,
    enabled: nextEnabled,
    preset: nextEnabled
      ? (selectedShader.value.preset === 'off' ? 'custom' : selectedShader.value.preset)
      : 'off',
  }
}

function setShaderQuality(quality: ProfileShaderQuality) {
  selectedShader.value = {
    ...selectedShader.value,
    quality,
  }
}

function updateShaderColor(index: number, event: Event) {
  if (index < 0 || index > 3) return
  const value = (event.target as HTMLInputElement).value.toLowerCase()
  if (!/^#[0-9a-f]{6}$/.test(value)) return
  const nextColors = [...selectedShader.value.colors] as ProfileShaderConfig['colors']
  nextColors[index] = value
  selectedShader.value = {
    ...selectedShader.value,
    enabled: true,
    preset: 'custom',
    colors: nextColors,
  }
}

function updateShaderSpeed(event: Event) {
  const value = Number((event.target as HTMLInputElement).value)
  if (!Number.isFinite(value)) return
  selectedShader.value = {
    ...selectedShader.value,
    speed: Math.max(0, Math.min(1.5, Math.round(value * 100) / 100)),
  }
}

function updateShaderIntensity(event: Event) {
  const value = Number((event.target as HTMLInputElement).value)
  if (!Number.isFinite(value)) return
  selectedShader.value = {
    ...selectedShader.value,
    intensity: Math.max(0.2, Math.min(1.0, Math.round(value * 100) / 100)),
  }
}

function resetShaderToDefault() {
  selectedShader.value = getDefaultProfileShader(currentThemeId.value)
}

async function handleSaveAppearance() {
  if (!hasAppearanceChanges.value) return
  const cleanName = editUsername.value.trim()
  if (cleanName.length < 2 || cleanName.length > 32) {
    notifications.error(t('profile.appearance.usernameLengthError'))
    return
  }

  isSavingProfile.value = true
  try {
    const res = await fetch('/api/user/profile', {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({
        username: cleanName,
        bio: bioText.value.replace(/\s+/g, ' ').trim(),
        preferredRoles: selectedRoles.value,
        profileShader: selectedShader.value,
        profileGlassOpacity: glassOpacity.value,
      }),
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось сохранить настройки')
      return
    }

    if (data.profile) {
      const nextUsername = data.profile.username ?? editUsername.value.trim()
      const nextDiscordUsername = data.profile.discordUsername ?? viewedProfile.value?.discordUsername ?? nextUsername
      if (viewedProfile.value) {
        viewedProfile.value.username = nextUsername
        viewedProfile.value.discordUsername = nextDiscordUsername
        viewedProfile.value.bio = data.profile.bio
        viewedProfile.value.preferredRoles = data.profile.preferredRoles
        viewedProfile.value.profileShader = data.profile.profileShader
        viewedProfile.value.profileGlassOpacity = data.profile.profileGlassOpacity
      }
      if (authStore.user) {
        authStore.user.username = nextUsername
        authStore.user.discordUsername = nextDiscordUsername
        authStore.user.bio = data.profile.bio
        authStore.user.preferredRoles = data.profile.preferredRoles
        authStore.user.profileShader = data.profile.profileShader
        authStore.user.profileGlassOpacity = data.profile.profileGlassOpacity
      }
      editUsername.value = nextUsername
      bioText.value = data.profile.bio ?? ''
    }

    savedAppearanceSnapshot.value = buildAppearanceStateString()
    notifications.success(data.message || 'Настройки профиля сохранены')
    showEditModal.value = false
  } catch {
    notifications.error('Ошибка сети при сохранении профиля')
  } finally {
    isSavingProfile.value = false
  }
}

async function handleSaveDraftCard() {
  if (isSavingDraftCard.value) return
  try {
    isSavingDraftCard.value = true
    const res = await fetch('/api/user/profile', {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'include',
      body: JSON.stringify({
        draftAvatarMode: draftAvatarMode.value,
        draftCardSkin: selectedDraftCardSkin.value,
      }),
    })
    const data = await res.json().catch(() => ({}))
    if (!res.ok) {
      notifications.error(data.error || 'Не удалось сохранить карточку драфта')
      return
    }

    if (data.profile) {
      if (viewedProfile.value) {
        viewedProfile.value.draftAvatarMode = data.profile.draftAvatarMode
        viewedProfile.value.draftCardSkin = data.profile.draftCardSkin
      }
      if (authStore.user) {
        authStore.user.draftAvatarMode = data.profile.draftAvatarMode
        authStore.user.draftCardSkin = data.profile.draftCardSkin
      }
    }

    savedDraftCardSnapshot.value = buildDraftCardStateString()
    notifications.success(data.message || 'Карточка драфта сохранена')
    showEditModal.value = false
  } catch {
    notifications.error('Ошибка сети при сохранении карточки драфта')
  } finally {
    isSavingDraftCard.value = false
  }
}

const CHAMPIONS_BATCH_SIZE = 24
const SKINS_BATCH_SIZE = 8
const visibleChampionsCount = ref(CHAMPIONS_BATCH_SIZE)
const visibleSkinsCount = ref(SKINS_BATCH_SIZE)
const championsStripRef = ref<HTMLElement | null>(null)
const championsSentinelRef = ref<HTMLElement | null>(null)
const editModalBodyRef = ref<HTMLElement | null>(null)
const skinsSentinelRef = ref<HTMLElement | null>(null)
let skinsAbortController: AbortController | null = null
let championsObserver: IntersectionObserver | null = null
let skinsObserver: IntersectionObserver | null = null

const displayedChampions = computed(() =>
  filteredChampions.value.slice(0, visibleChampionsCount.value)
)

const displayedSkins = computed(() =>
  activeChampionSkins.value.slice(0, visibleSkinsCount.value)
)

watch(championSearch, () => {
  visibleChampionsCount.value = CHAMPIONS_BATCH_SIZE
  if (championsStripRef.value) {
    championsStripRef.value.scrollLeft = 0
  }
})

watch(activeSkinChampionId, () => {
  visibleSkinsCount.value = SKINS_BATCH_SIZE
})

function setupProgressiveObservers() {
  championsObserver?.disconnect()
  skinsObserver?.disconnect()

  if (championsSentinelRef.value) {
    championsObserver = new IntersectionObserver(
      (entries) => {
        if (entries.some((e) => e.isIntersecting) && visibleChampionsCount.value < filteredChampions.value.length) {
          visibleChampionsCount.value += CHAMPIONS_BATCH_SIZE
        }
      },
      { root: championsStripRef.value, rootMargin: '160px' }
    )
    championsObserver.observe(championsSentinelRef.value)
  }

  if (skinsSentinelRef.value) {
    skinsObserver = new IntersectionObserver(
      (entries) => {
        if (entries.some((e) => e.isIntersecting) && visibleSkinsCount.value < activeChampionSkins.value.length) {
          visibleSkinsCount.value += SKINS_BATCH_SIZE
        }
      },
      { root: editModalBodyRef.value, rootMargin: '180px' }
    )
    skinsObserver.observe(skinsSentinelRef.value)
  }
}

watch(
  [showEditModal, editTab, championsSentinelRef, skinsSentinelRef],
  () => {
    if (showEditModal.value && editTab.value === 'draftCard') {
      requestAnimationFrame(() => setupProgressiveObservers())
    }
  },
  { flush: 'post' }
)

onUnmounted(() => {
  document.body.style.overflow = ''
  themeObserver?.disconnect()
  championsObserver?.disconnect()
  skinsObserver?.disconnect()
  skinsAbortController?.abort()
})

watch([showEditModal, showAchievementsModal], ([editOpen, achOpen]) => {
  document.body.style.overflow = editOpen || achOpen ? 'hidden' : ''
  if (!editOpen && savedAppearanceSnapshot.value && hasAppearanceChanges.value) {
    try {
      const saved = JSON.parse(savedAppearanceSnapshot.value)
      editUsername.value = saved.username ?? editUsername.value
      bioText.value = saved.bio ?? ''
      selectedRoles.value = Array.isArray(saved.preferredRoles) ? [...saved.preferredRoles] : []
      selectedShader.value = normalizeProfileShader(saved.profileShader, currentThemeId.value)
      glassOpacity.value = saved.profileGlassOpacity || 'standard'
    } catch {
      // ignore malformed snapshot
    }
  }
})
onMounted(async () => {
  if (typeof document !== 'undefined' && typeof MutationObserver !== 'undefined') {
    themeObserver = new MutationObserver(() => {
      const next = document.documentElement.getAttribute('data-theme') || 'akali-crimson'
      if (next !== currentThemeId.value) {
        currentThemeId.value = next
        if (!viewedProfile.value?.profileShader && !hasAppearanceChanges.value) {
          selectedShader.value = getDefaultProfileShader(next)
          savedAppearanceSnapshot.value = buildAppearanceStateString()
        }
      }
    })
    themeObserver.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-theme'],
    })
  }

  await Promise.all([
    fetchProfileData(),
    loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en').then((data) => {
      catalog.value = data
    }),
  ])
})
</script>

<template>
  <div class="steam-profile-page">
    <!-- Изолированный WebGL-слой полноэкранного фона -->
    <div class="fullscreen-bg-shader" :class="{ 'preview-full': isBgPreviewMode }">
      <ShaderBackground :config="selectedShader" :preview-full="isBgPreviewMode" />
    </div>
    <div
      v-if="selectedShader.enabled"
      class="fullscreen-bg-vignette"
      :class="{ 'preview-full': isBgPreviewMode }"
    ></div>

    <!-- Плавающая кнопка выхода из режима чистого просмотра фона -->
    <button
      v-if="isBgPreviewMode"
      type="button"
      class="bg-preview-exit-btn"
      @click="isBgPreviewMode = false"
    >
      ✕ {{ t('profile.exitBgPreview') }}
    </button>

    <!-- Плавающая модульная сетка витрины поверх фона -->
    <div
      class="steam-floating-container"
      :class="[`glass-${glassOpacity}`, { 'ui-hidden-preview': isBgPreviewMode }]"
    >
      <div v-if="profileNotFound" class="showcase-empty glass-card">
        <h3>{{ t('profile.notFoundTitle') }}</h3>
        <p>{{ t('profile.notFoundHint') }}</p>
        <router-link to="/tournaments" class="steam-accent-btn inline-link">
          {{ t('profile.backToTournaments') }}
        </router-link>
      </div>

      <template v-else>
        <!-- ВЕРХНИЙ БЛОК ПРОФИЛЯ -->
        <header class="steam-header glass-card">
          <div class="steam-header-left">
            <div class="steam-avatar-box">
              <img :src="displayAvatarUrl" alt="Avatar" class="steam-avatar-img" />
              <span v-if="displayIsAdmin" class="steam-admin-ribbon">ADMIN</span>
            </div>

            <div class="steam-persona">
              <div class="persona-title-row">
                <h1 class="persona-name">{{ displayUsername }}</h1>
              </div>

              <!-- Бейдж привязанного Discord под ником -->
              <div v-if="displayDiscordTag" class="discord-handle-line">
                <svg viewBox="0 0 24 24" class="discord-mini-icon" aria-hidden="true">
                  <path
                    fill="currentColor"
                    d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028c.462-.63.874-1.295 1.226-1.994.021-.041.001-.09-.041-.106a13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.061 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.028zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z"
                  />
                </svg>
                <span>{{ displayDiscordTag }}</span>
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

                <span v-if="displayCreatedAt" class="persona-since-chip">
                  {{ t('profile.memberSince', { date: formatDate(displayCreatedAt) }) }}
                </span>
              </div>
            </div>
          </div>

          <div class="steam-header-right">
            <div v-if="primaryAcc" class="steam-rank-emblem">
              <div class="rank-emblem-top">
                <span class="rank-emblem-label">{{ primaryAcc.region.toUpperCase() }}</span>
                <span v-if="primaryAcc.statsJson?.solo" class="rank-emblem-lp">
                  {{ primaryAcc.statsJson.solo.lp }} LP
                </span>
              </div>
              <strong
                class="rank-emblem-tier"
                :class="`tier-color-${primaryAcc.tierSlug || 'unranked'}`"
              >
                {{ primaryAcc.lolRank ? primaryAcc.lolRank.split(' (')[0] : t('profile.accounts.unranked') }}
              </strong>
              <span class="rank-emblem-riot">{{ primaryAcc.riotId }}</span>
            </div>

            <div class="header-action-buttons">
              <button
                type="button"
                class="steam-icon-btn"
                :title="t('profile.viewBgBtn')"
                @click="isBgPreviewMode = true"
              >
                <svg viewBox="0 0 24 24" class="btn-svg-icon" aria-hidden="true">
                  <path
                    fill="currentColor"
                    d="M12 5c-7 0-11 7-11 7s4 7 11 7 11-7 11-7-4-7-11-7Zm0 11.5a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9Zm0-7a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5Z"
                  />
                </svg>
                <span>{{ t('profile.viewBgShort') }}</span>
              </button>

              <button
                v-if="isOwnProfile"
                type="button"
                class="steam-edit-btn"
                @click="openEditModal('appearance')"
              >
                {{ t('profile.editProfileBtn') }}
              </button>
            </div>
          </div>
        </header>

        <!-- ДВУХКОЛОНОЧНАЯ СЕТКА ВИТРИН -->
        <div class="steam-columns">
          <!-- ЛЕВАЯ ОСНОВНАЯ КОЛОНКА -->
          <div class="steam-main-col">
            <!-- ВИТРИНА 1: ОСНОВНОЙ LOL-АККАУНТ -->
            <section class="showcase-box glass-card">
              <div class="showcase-bar">
                <span class="showcase-bar-title">{{ t('profile.featuredAccountTitle') }}</span>

                <button
                  v-if="isOwnProfile && primaryAcc"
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
                <p v-if="isOwnProfile">{{ t('profile.noPrimaryAccountHint') }}</p>
                <button
                  v-if="isOwnProfile"
                  type="button"
                  class="steam-accent-btn"
                  @click="openEditModal('accounts')"
                >
                  {{ t('profile.linkAccountShortBtn') }}
                </button>
              </div>

              <div v-else class="featured-account-body">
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

                <div class="fa-stats-strip">
                  <div class="fa-stat-cell">
                    <span
                      class="fa-stat-big"
                      :class="`tier-color-${primaryAcc.tierSlug || 'unranked'}`"
                    >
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

            <!-- ВИТРИНА 2: ПУЛ ЧЕМПИОНОВ (НЕСКОЛЬКО СБОРОК С КАРУСЕЛЬЮ) -->
            <section v-if="showcaseBuilds.length > 0 || isOwnProfile" class="showcase-box glass-card">
              <div class="showcase-bar">
                <div class="showcase-bar-left">
                  <span class="showcase-bar-title">{{ t('profile.tierList.showcaseTitle') }}</span>
                  <span
                    v-if="showcaseBuilds.length === 1 && showcaseBuilds[0]"
                    class="single-build-badge"
                  >
                    {{ showcaseBuilds[0].name }}
                  </span>
                </div>

                <button
                  v-if="isOwnProfile"
                  type="button"
                  class="showcase-mini-btn"
                  @click="openEditModal('tierlist')"
                >
                  {{ t('profile.tierList.editBtn') }}
                </button>
              </div>

              <div v-if="showcaseBuilds.length === 0" class="showcase-empty compact">
                <p>{{ t('profile.tierList.emptyHint') }}</p>
                <button
                  v-if="isOwnProfile"
                  type="button"
                  class="steam-accent-btn"
                  @click="openEditModal('tierlist')"
                >
                  {{ t('profile.tierList.setupBtn') }}
                </button>
              </div>

              <template v-else>
                <div v-if="showcaseBuilds.length > 1" class="showcase-builds-nav">
                  <div class="showcase-builds-pills">
                    <button
                      v-for="(build, idx) in showcaseBuilds"
                      :key="build.id"
                      type="button"
                      class="build-switch-pill"
                      :class="{ active: activeShowcaseBuildIndex === idx }"
                      @click="selectShowcaseBuild(idx)"
                    >
                      <span v-if="build.isDefault" class="build-star">★</span>
                      <span>{{ build.name }}</span>
                    </button>
                  </div>

                  <div class="showcase-carousel-arrows">
                    <button
                      type="button"
                      class="carousel-arrow-btn"
                      :title="t('profile.tierList.prevBuild')"
                      @click="selectShowcaseBuild(activeShowcaseBuildIndex - 1)"
                    >
                      ‹
                    </button>
                    <span class="carousel-counter">
                      {{ activeShowcaseBuildIndex + 1 }}/{{ showcaseBuilds.length }}
                    </span>
                    <button
                      type="button"
                      class="carousel-arrow-btn"
                      :title="t('profile.tierList.nextBuild')"
                      @click="selectShowcaseBuild(activeShowcaseBuildIndex + 1)"
                    >
                      ›
                    </button>
                  </div>
                </div>

                <div
                  ref="showcaseCarouselRef"
                  class="showcase-tier-carousel"
                  @scroll.passive="onShowcaseCarouselScroll"
                >
                  <div
                    v-for="build in showcaseBuilds"
                    :key="build.id"
                    class="showcase-tier-slide"
                  >
                    <div class="showcase-tier-board">
                      <div
                        v-for="row in build.nonEmptyRows"
                        :key="row.id"
                        class="showcase-tier-row"
                      >
                        <div
                          class="showcase-tier-label"
                          :style="{ backgroundColor: row.color || '#ff7f7f' }"
                        >
                          {{ row.label }}
                        </div>

                        <div class="showcase-tier-champs">
                          <div
                            v-for="champId in row.champions"
                            :key="champId"
                            class="showcase-tier-champ"
                            :title="getChampionName(champId)"
                          >
                            <img
                              :src="getChampionIconUrl(champId)"
                              :alt="getChampionName(champId)"
                              loading="lazy"
                            />
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              </template>
            </section>

            <!-- ВИТРИНА 3: УЧАСТИЕ В ТУРНИРАХ -->
            <section class="showcase-box glass-card">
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

          <!-- ПРАВЫЙ САЙДБАР -->
          <aside class="steam-side-col">
            <section class="side-box glass-card">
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

            <!-- ВИТРИНА ДОСТИЖЕНИЙ (КЛИКАБЕЛЬНАЯ, ОТКРЫВАЕТ КАТАЛОГ ВСЕХ ДОСТИЖЕНИЙ) -->
            <section class="side-box glass-card">
              <div class="side-box-head">
                <h3>{{ t('profile.achievements.title') }}</h3>
                <button
                  type="button"
                  class="side-link-btn"
                  @click="showAchievementsModal = true"
                >
                  {{ achievements.length }}/{{ ACHIEVEMENT_CATALOG_CODES.length }} · {{ t('profile.achievements.viewAllBtn') }}
                </button>
              </div>

              <div v-if="achievements.length === 0" class="side-muted">
                {{ t('profile.achievements.emptyHint') }}
              </div>

              <div v-else class="achievements-list">
                <button
                  v-for="ach in achievements"
                  :key="ach.code"
                  type="button"
                  class="achievement-row clickable-ach"
                  :class="[`ach-${ach.code.toLowerCase()}`, ach.tier ? `tier-${ach.tier}` : '']"
                  @click="showAchievementsModal = true"
                >
                  <div class="ach-emblem">
                    <svg v-if="ach.code === 'TOURNAMENT_CHAMPION'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M6 3h12v5a6 6 0 0 1-5 5.91V17h3v2H8v-2h3v-3.09A6 6 0 0 1 6 8V3Zm-3 2h2v3a3 3 0 0 1-2-2.83V5Zm18 0v.17A3 3 0 0 1 19 8V5h2Z"/>
                    </svg>
                    <svg v-else-if="ach.code === 'UNDEFEATED_RUN'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2L4 5.5v6.09c0 5.05 3.41 9.76 8 10.91c4.59-1.15 8-5.86 8-10.91V5.5L12 2Zm-1.1 13.5l-3.4-3.4l1.41-1.41l1.99 1.98l4.59-4.59L16.9 9.5l-6 6Z"/>
                    </svg>
                    <svg v-else-if="ach.code === 'TOURNAMENT_FINALIST'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2l2.6 5.26L20.4 8.1l-4.2 4.09l.99 5.78L12 15.24l-5.19 2.73l.99-5.78L3.6 8.1l5.8-.84L12 2Z"/>
                    </svg>
                    <svg v-else-if="ach.code === 'FIRST_OVERALL_PICK'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2L4.5 9.5L12 22l7.5-12.5L12 2Zm0 4.2l4.3 4.3L12 17.7l-4.3-7.2L12 6.2Z"/>
                    </svg>
                    <svg v-else-if="ach.code === 'DRAFT_CAPTAIN'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M5 16L3 6l5.5 4L12 4l3.5 6L21 6l-2 10H5Zm14 3H5v-2h14v2Z"/>
                    </svg>
                    <svg v-else viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 3L5 6v6c0 4.5 3 8.7 7 9.9c4-1.2 7-5.4 7-9.9V6l-7-3Zm0 4.5l1.6 3.2l3.5.5l-2.5 2.5l.6 3.5L12 15.6l-3.2 1.6l.6-3.5l-2.5-2.5l3.5-.5L12 7.5Z"/>
                    </svg>
                  </div>

                  <div class="ach-info">
                    <div class="ach-title-line">
                      <strong>{{ formatAchievementTitle(ach.code) }}</strong>
                      <span v-if="ach.code !== 'ARENA_VETERAN' && ach.count > 1" class="ach-count">
                        ×{{ ach.count }}
                      </span>
                    </div>
                    <span class="ach-sub">{{ formatAchievementSubtitle(ach) }}</span>
                  </div>
                </button>
              </div>
            </section>

            <!-- Привязанные LoL-аккаунты -->
            <section class="side-box glass-card">
              <div class="side-box-head">
                <h3>{{ t('profile.summaryAccounts') }}</h3>
                <button
                  v-if="isOwnProfile"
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
                      v-if="isOwnProfile && !acc.isPrimary"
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
          </aside>
        </div>
      </template>
    </div>

    <!-- МОДАЛЬНОЕ ОКНО КАТАЛОГА ДОСТИЖЕНИЙ -->
    <Teleport to="body">
      <div
        v-if="showAchievementsModal"
        class="edit-modal-backdrop"
        @click.self="showAchievementsModal = false"
      >
        <div class="edit-modal-card achievements-modal-card">
          <div class="edit-modal-header">
            <div class="ach-modal-title-wrap">
              <h3>{{ t('profile.achievements.catalogTitle') }}</h3>
              <span class="ach-progress-pill">
                {{
                  t('profile.achievements.unlockedProgress', {
                    unlocked: achievements.length,
                    total: ACHIEVEMENT_CATALOG_CODES.length,
                  })
                }}
              </span>
            </div>

            <button
              type="button"
              class="modal-close-btn"
              @click="showAchievementsModal = false"
            >
              ✕
            </button>
          </div>

          <div ref="editModalBodyRef" class="edit-modal-body">
            <div class="ach-catalog-grid">
              <div
                v-for="item in fullAchievementsCatalog"
                :key="item.code"
                class="ach-catalog-card"
                :class="[
                  `ach-${item.code.toLowerCase()}`,
                  item.unlocked ? 'unlocked' : 'locked',
                ]"
              >
                <div class="ach-catalog-top">
                  <div class="ach-emblem large">
                    <svg v-if="item.code === 'TOURNAMENT_CHAMPION'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M6 3h12v5a6 6 0 0 1-5 5.91V17h3v2H8v-2h3v-3.09A6 6 0 0 1 6 8V3Zm-3 2h2v3a3 3 0 0 1-2-2.83V5Zm18 0v.17A3 3 0 0 1 19 8V5h2Z"/>
                    </svg>
                    <svg v-else-if="item.code === 'UNDEFEATED_RUN'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2L4 5.5v6.09c0 5.05 3.41 9.76 8 10.91c4.59-1.15 8-5.86 8-10.91V5.5L12 2Zm-1.1 13.5l-3.4-3.4l1.41-1.41l1.99 1.98l4.59-4.59L16.9 9.5l-6 6Z"/>
                    </svg>
                    <svg v-else-if="item.code === 'TOURNAMENT_FINALIST'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2l2.6 5.26L20.4 8.1l-4.2 4.09l.99 5.78L12 15.24l-5.19 2.73l.99-5.78L3.6 8.1l5.8-.84L12 2Z"/>
                    </svg>
                    <svg v-else-if="item.code === 'FIRST_OVERALL_PICK'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 2L4.5 9.5L12 22l7.5-12.5L12 2Zm0 4.2l4.3 4.3L12 17.7l-4.3-7.2L12 6.2Z"/>
                    </svg>
                    <svg v-else-if="item.code === 'DRAFT_CAPTAIN'" viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M5 16L3 6l5.5 4L12 4l3.5 6L21 6l-2 10H5Zm14 3H5v-2h14v2Z"/>
                    </svg>
                    <svg v-else viewBox="0 0 24 24" class="ach-svg">
                      <path fill="currentColor" d="M12 3L5 6v6c0 4.5 3 8.7 7 9.9c4-1.2 7-5.4 7-9.9V6l-7-3Zm0 4.5l1.6 3.2l3.5.5l-2.5 2.5l.6 3.5L12 15.6l-3.2 1.6l.6-3.5l-2.5-2.5l3.5-.5L12 7.5Z"/>
                    </svg>
                  </div>

                  <div class="ach-catalog-heading">
                    <div class="ach-catalog-title-row">
                      <strong>{{ formatAchievementTitle(item.code) }}</strong>
                      <span
                        v-if="item.unlocked && item.earned && item.earned.code !== 'ARENA_VETERAN' && item.earned.count > 1"
                        class="ach-count"
                      >
                        ×{{ item.earned.count }}
                      </span>
                    </div>

                    <span v-if="item.unlocked" class="ach-status-pill unlocked">
                      ✓ {{ t('profile.achievements.unlockedBadge') }}
                    </span>
                    <span v-else class="ach-status-pill locked">
                      🔒 {{ t('profile.achievements.lockedBadge') }}
                    </span>
                  </div>
                </div>

                <p class="ach-condition-text">
                  <span class="condition-prefix">{{ t('profile.achievements.conditionLabel') }}:</span>
                  {{ formatAchievementCondition(item.code) }}
                </p>

                <div v-if="item.unlocked && item.earned" class="ach-earned-meta">
                  <span v-if="item.earned.code === 'ARENA_VETERAN'">
                    {{ t('profile.achievements.items.ARENA_VETERAN.desc', { count: item.earned.count }) }}
                  </span>
                  <span v-else-if="item.earned.entries.length">
                    {{
                      item.earned.entries
                        .map((e) => e.tournamentName)
                        .filter(Boolean)
                        .join(', ')
                    }}
                  </span>
                  <span class="ach-earned-date">
                    {{ formatDate(item.earned.latestUnlockedAt) }}
                  </span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- МОДАЛЬНОЕ ОКНО РЕДАКТИРОВАНИЯ ПРОФИЛЯ (БЕЗ ЖУРНАЛА ИЗМЕНЕНИЙ) -->
    <Teleport to="body">
      <div
        v-if="isOwnProfile && showEditModal"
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
                :class="{ active: editTab === 'draftCard' }"
                @click="editTab = 'draftCard'"
              >
                {{ t('profile.tabs.draftCard') }}
              </button>
              <button
                type="button"
                class="modal-tab-btn"
                :class="{ active: editTab === 'tierlist' }"
                @click="editTab = 'tierlist'"
              >
                {{ t('profile.tabs.tierList') }}
              </button>
              <button
                type="button"
                class="modal-tab-btn"
                :class="{ active: editTab === 'accounts' }"
                @click="editTab = 'accounts'"
              >
                {{ t('profile.tabs.accounts') }} ({{ accounts.length }})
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

          <div ref="editModalBodyRef" class="edit-modal-body">
            <!-- ВКЛАДКА 1: ОФОРМЛЕНИЕ, НИКНЕЙМ И АНКЕТА -->
            <div v-if="editTab === 'appearance'" class="modal-appearance-layout">
              <div class="modal-bg-col">
                <div class="modal-section-top">
                  <div>
                    <h3>{{ t('profile.appearance.bgTitle') }}</h3>
                    <p>{{ t('profile.appearance.bgHint') }}</p>
                  </div>

                  <div class="shader-header-actions">
                    <button
                      type="button"
                      class="ghost-btn shader-toggle-btn"
                      :class="{ off: !selectedShader.enabled }"
                      @click="toggleShaderEnabled"
                    >
                      {{
                        selectedShader.enabled
                          ? t('profile.appearance.shader.toggleOn')
                          : t('profile.appearance.shader.toggleOff')
                      }}
                    </button>
                    <button
                      type="button"
                      class="ghost-btn"
                      @click="resetShaderToDefault"
                    >
                      {{ t('profile.appearance.resetBg') }}
                    </button>
                  </div>
                </div>

                <div class="shader-preview-strip" :style="shaderPreviewStyle">
                  <span class="shader-preview-badge">
                    {{
                      selectedShader.enabled
                        ? t(`profile.appearance.shader.variants.${selectedShader.variant}.name`)
                        : t('profile.appearance.shader.disabledBadge')
                    }}
                  </span>
                  <span class="shader-preview-note">
                    {{ t('profile.appearance.shader.liveHint') }}
                  </span>
                </div>

                <div class="shader-group">
                  <span class="shader-group-label">{{ t('profile.appearance.shader.variantLabel') }}</span>
                  <div class="shader-variants-grid">
                    <button
                      v-for="variant in SHADER_VARIANTS"
                      :key="variant"
                      type="button"
                      class="shader-variant-card"
                      :class="{ active: selectedShader.enabled && selectedShader.variant === variant }"
                      @click="selectShaderVariant(variant)"
                    >
                      <strong>{{ t(`profile.appearance.shader.variants.${variant}.name`) }}</strong>
                      <span>{{ t(`profile.appearance.shader.variants.${variant}.desc`) }}</span>
                    </button>
                  </div>
                </div>

                <div class="shader-group">
                  <span class="shader-group-label">{{ t('profile.appearance.shader.presetsLabel') }}</span>
                  <div class="shader-presets-grid">
                    <button
                      v-for="preset in SHADER_PRESETS"
                      :key="preset.id"
                      type="button"
                      class="shader-preset-card"
                      :class="{ active: selectedShader.enabled && selectedShader.preset === preset.id }"
                      @click="applyShaderPreset(preset)"
                    >
                      <span
                        class="shader-preset-swatch"
                        :style="{ background: buildCssGradientFallback(preset.colors, 1) }"
                      ></span>
                      <span class="shader-preset-meta">
                        <strong>{{ t(`profile.appearance.shader.presets.${preset.id}`) }}</strong>
                        <small>{{ t(`profile.appearance.shader.variants.${preset.variant}.name`) }}</small>
                      </span>
                    </button>
                  </div>
                </div>

                <div class="shader-controls-grid">
                  <label class="shader-slider-field">
                    <span class="shader-slider-top">
                      <span>{{ t('profile.appearance.shader.speedLabel') }}</span>
                      <strong>{{ selectedShader.speed === 0 ? t('profile.appearance.shader.staticLabel') : `${selectedShader.speed.toFixed(2)}×` }}</strong>
                    </span>
                    <input
                      type="range"
                      min="0"
                      max="1.5"
                      step="0.05"
                      :value="selectedShader.speed"
                      :disabled="!selectedShader.enabled"
                      @input="updateShaderSpeed"
                    />
                  </label>

                  <label class="shader-slider-field">
                    <span class="shader-slider-top">
                      <span>{{ t('profile.appearance.shader.intensityLabel') }}</span>
                      <strong>{{ Math.round(selectedShader.intensity * 100) }}%</strong>
                    </span>
                    <input
                      type="range"
                      min="0.2"
                      max="1"
                      step="0.02"
                      :value="selectedShader.intensity"
                      :disabled="!selectedShader.enabled"
                      @input="updateShaderIntensity"
                    />
                  </label>
                </div>

                <div class="shader-group">
                  <div class="shader-quality-head">
                    <span class="shader-group-label">{{ t('profile.appearance.shader.qualityLabel') }}</span>
                    <small class="field-sub-hint">{{ t('profile.appearance.shader.qualityHint') }}</small>
                  </div>
                  <div class="glass-mode-pills">
                    <button
                      v-for="q in SHADER_QUALITIES"
                      :key="q"
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: selectedShader.quality === q }"
                      @click="setShaderQuality(q)"
                    >
                      {{ t(`profile.appearance.shader.quality.${q}`) }}
                    </button>
                  </div>
                </div>

                <details class="shader-colors-details">
                  <summary>{{ t('profile.appearance.shader.colorsToggle') }}</summary>
                  <div class="shader-colors-grid">
                    <label
                      v-for="(color, idx) in selectedShader.colors"
                      :key="idx"
                      class="shader-color-picker"
                    >
                      <input
                        type="color"
                        :value="color"
                        @input="updateShaderColor(idx, $event)"
                      />
                      <span class="shader-color-meta">
                        <span>{{ t(`profile.appearance.shader.colorStops.${idx}`) }}</span>
                        <code>{{ color.toUpperCase() }}</code>
                      </span>
                    </label>
                  </div>
                </details>
              </div>

              <div class="modal-bio-col">
                <h3>{{ t('profile.appearance.bioTitle') }}</h3>

                <label class="field-group">
                  <span>{{ t('profile.appearance.usernameLabel') }}</span>
                  <input
                    v-model="editUsername"
                    type="text"
                    minlength="2"
                    maxlength="32"
                    class="dark-input"
                    :placeholder="t('profile.appearance.usernamePlaceholder')"
                  />
                  <small class="field-sub-hint">
                    Discord: {{ displayDiscordTag }}
                  </small>
                </label>

                <div class="field-group">
                  <span>{{ t('profile.appearance.glassLabel') }}</span>
                  <div class="glass-mode-pills">
                    <button
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: glassOpacity === 'transparent' }"
                      @click="glassOpacity = 'transparent'"
                    >
                      {{ t('profile.appearance.glassTransparent') }}
                    </button>
                    <button
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: glassOpacity === 'standard' }"
                      @click="glassOpacity = 'standard'"
                    >
                      {{ t('profile.appearance.glassStandard') }}
                    </button>
                    <button
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: glassOpacity === 'solid' }"
                      @click="glassOpacity = 'solid'"
                    >
                      {{ t('profile.appearance.glassSolid') }}
                    </button>
                  </div>
                </div>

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
                  <span>{{ t('profile.appearance.bioLabel') }} ({{ bioText.length }}/120)</span>
                  <textarea
                    v-model="bioText"
                    rows="2"
                    maxlength="120"
                    class="dark-input dark-textarea"
                    :placeholder="t('profile.appearance.bioPlaceholder')"
                  ></textarea>
                </label>

                <button
                  type="button"
                  class="primary-cta-btn"
                  :class="{ dirty: hasAppearanceChanges }"
                  :disabled="!hasAppearanceChanges || isSavingProfile"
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

            <!-- ВКЛАДКА 2: КАРТОЧКА ИГРОКА НА ДРАФТЕ -->
            <div v-else-if="editTab === 'draftCard'" class="modal-draft-card-layout">
              <div class="draft-preview-col">
                <span class="draft-preview-kicker">{{ t('profile.draftCard.previewLabel') }}</span>

                <div class="draft-slot-preview-card" :class="`tier-glow-${previewDraftTierSlug}`">
                  <div v-if="previewDraftCardArtUrl" class="dsp-art-layer" aria-hidden="true">
                    <img
                      :src="previewDraftCardArtUrl"
                      alt=""
                      class="dsp-art-img"
                      @error="failedDraftPreviewUrls[previewDraftCardArtUrl] = true"
                    />
                    <div class="dsp-art-vignette"></div>
                  </div>

                  <div class="dsp-top-badges">
                    <span class="dsp-lane-pill">TOP</span>
                    <span class="dsp-pts-pill">7 pts</span>
                  </div>

                  <div class="dsp-avatar-orbit">
                    <RankedAvatar
                      mode="winged"
                      :avatar-url="previewDraftAvatarUrl"
                      :username="previewDraftNameParts.name"
                      :tier-slug="previewDraftTierSlug"
                      :lol-rank="previewDraftShortRank"
                      :size="84"
                    />
                  </div>

                  <div class="dsp-meta">
                    <div class="dsp-nick">
                      <span>{{ previewDraftNameParts.name }}</span>
                      <span v-if="previewDraftNameParts.tag" class="dsp-tag">
                        {{ previewDraftNameParts.tag }}
                      </span>
                    </div>
                    <div class="dsp-rank-row">
                      <span class="dsp-rank" :class="`t-${previewDraftTierSlug}`">
                        {{ previewDraftShortRank }}
                      </span>
                      <span class="dsp-you">YOU</span>
                    </div>
                  </div>
                </div>

                <div class="draft-avatar-selector">
                  <span class="field-label-sm">{{ t('profile.draftCard.avatarTitle') }}</span>

                  <button
                    type="button"
                    class="avatar-source-card"
                    :class="{ active: draftAvatarMode === 'discord' }"
                    @click="draftAvatarMode = 'discord'"
                  >
                    <img :src="displayAvatarUrl" alt="Discord" class="asc-thumb" />
                    <div class="asc-text">
                      <strong>{{ t('profile.draftCard.avatarDiscord') }}</strong>
                      <span>{{ t('profile.draftCard.avatarDiscordHint') }}</span>
                    </div>
                  </button>

                  <button
                    type="button"
                    class="avatar-source-card"
                    :class="{ active: draftAvatarMode === 'lol_icon' }"
                    :disabled="!primaryProfileIconUrl"
                    @click="primaryProfileIconUrl && (draftAvatarMode = 'lol_icon')"
                  >
                    <img
                      v-if="primaryProfileIconUrl"
                      :src="primaryProfileIconUrl"
                      alt="LoL Icon"
                      class="asc-thumb"
                    />
                    <div v-else class="asc-thumb placeholder">LoL</div>
                    <div class="asc-text">
                      <strong>{{ t('profile.draftCard.avatarLol') }}</strong>
                      <span>
                        {{
                          primaryProfileIconUrl
                            ? t('profile.draftCard.avatarLolHint')
                            : t('profile.draftCard.avatarLolUnavailable')
                        }}
                      </span>
                    </div>
                  </button>
                </div>

                <button
                  type="button"
                  class="primary-cta-btn"
                  :class="{ dirty: hasDraftCardChanges }"
                  :disabled="!hasDraftCardChanges || isSavingDraftCard"
                  @click="handleSaveDraftCard"
                >
                  {{
                    isSavingDraftCard
                      ? t('profile.draftCard.saving')
                      : t('profile.draftCard.saveBtn')
                  }}
                </button>
              </div>

              <div class="draft-skins-col">
                <div class="modal-section-top">
                  <div>
                    <h3>{{ t('profile.draftCard.skinTitle') }}</h3>
                    <p>{{ t('profile.draftCard.hint') }}</p>
                  </div>

                  <button
                    v-if="selectedDraftCardSkin"
                    type="button"
                    class="ghost-btn"
                    @click="selectedDraftCardSkin = null"
                  >
                    {{ t('profile.draftCard.resetSkin') }}
                  </button>
                  <span v-else class="auto-skin-pill">
                    {{ t('profile.draftCard.skinAutoBadge') }}
                  </span>
                </div>

                <div class="skins-browser">
                  <input
                    v-model="championSearch"
                    type="text"
                    class="dark-input"
                    :placeholder="t('profile.appearance.searchChampion')"
                  />

                  <div class="champions-strip">
                    <button
                      v-for="champ in displayedChampions"
                      :key="champ.id"
                      type="button"
                      class="champ-selector-item"
                      :class="{ active: activeDraftChampionObj?.id === champ.id }"
                      @click="selectChampionForDraftCard(champ.id)"
                    >
                      <img :src="champ.iconUrl" :alt="champ.name" loading="lazy" />
                      <span>{{ champ.name }}</span>
                    </button>
                  </div>

                  <div v-if="activeDraftChampionObj" class="skins-section">
                    <div class="skins-section-title">
                      {{
                        t('profile.draftCard.skinsForChampion', {
                          name: activeDraftChampionObj.name,
                          count: activeDraftChampionSkins.length,
                        })
                      }}
                    </div>

                    <div v-if="isLoadingSkins" class="showcase-empty compact">
                      <div class="spinner"></div>
                    </div>

                    <div v-else class="loading-art-grid">
                      <button
                        v-for="skin in activeDraftChampionSkins"
                        :key="`${activeDraftChampionObj.id}_${skin.num}`"
                        type="button"
                        class="loading-art-tile"
                        :class="{
                          selected:
                            selectedDraftCardSkin === `${activeDraftChampionObj.id}_${skin.num}`,
                        }"
                        @click="selectedDraftCardSkin = `${activeDraftChampionObj.id}_${skin.num}`"
                      >
                        <img
                          :src="skin.loadingUrl"
                          :alt="skin.name"
                          loading="lazy"
                          @error="removeBrokenSkin(activeDraftChampionObj.id, skin.num)"
                        />
                        <span class="splash-caption">{{ skin.name }}</span>
                      </button>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- ВКЛАДКА 2: КОНСТРУКТОР НЕСКОЛЬКИХ СБОРОК ТИР-ЛИСТОВ -->
            <div v-else-if="editTab === 'tierlist'" class="tiermaker-editor">
              <div class="builds-manager-bar">
                <div class="builds-tabs-strip">
                  <button
                    v-for="build in tierBuilds"
                    :key="build.id"
                    type="button"
                    class="build-tab-chip"
                    :class="{ active: currentEditBuild?.id === build.id }"
                    @click="switchEditBuild(build.id)"
                  >
                    <span v-if="build.isDefault" class="build-star">★</span>
                    <span>{{ build.name || t('profile.tierList.defaultBuildName') }}</span>
                  </button>

                  <button
                    v-if="tierBuilds.length < MAX_TIER_BUILDS"
                    type="button"
                    class="ghost-btn accent"
                    @click="addTierBuild"
                  >
                    + {{ t('profile.tierList.newBuildBtn') }}
                  </button>
                </div>

                <div v-if="currentEditBuild" class="build-settings-strip">
                  <div class="build-name-field">
                    <label>{{ t('profile.tierList.buildNameLabel') }}</label>
                    <input
                      v-model="currentEditBuild.name"
                      type="text"
                      maxlength="32"
                      class="dark-input build-name-input"
                      :placeholder="t('profile.tierList.buildNamePlaceholder')"
                    />
                  </div>

                  <div class="build-actions-group">
                    <button
                      type="button"
                      class="ghost-btn"
                      :class="{ 'is-default-active': currentEditBuild.isDefault }"
                      @click="setDefaultTierBuild(currentEditBuild.id)"
                    >
                      {{
                        currentEditBuild.isDefault
                          ? `★ ${t('profile.tierList.isDefaultBadge')}`
                          : `☆ ${t('profile.tierList.setDefaultBtn')}`
                      }}
                    </button>

                    <button
                      v-if="tierBuilds.length > 1"
                      type="button"
                      class="ghost-btn danger"
                      @click="removeTierBuild(currentEditBuild.id)"
                    >
                      {{ t('profile.tierList.deleteBuildBtn') }}
                    </button>
                  </div>
                </div>
              </div>

              <div class="tiermaker-toolbar">
                <div class="tiermaker-toolbar-left">
                  <button
                    type="button"
                    class="ghost-btn accent"
                    :disabled="activeEditRows.length >= 8"
                    @click="addTierRow"
                  >
                    + {{ t('profile.tierList.addRowBtn') }}
                  </button>
                  <button
                    type="button"
                    class="ghost-btn"
                    @click="clearCurrentBuildChampions"
                  >
                    {{ t('profile.tierList.clearBtn') }}
                  </button>
                </div>

                <span class="tiermaker-hint">{{ t('profile.tierList.editorHint') }}</span>

                <button
                  type="button"
                  class="primary-cta-btn compact-save"
                  :class="{ dirty: hasTierListChanges }"
                  :disabled="!hasTierListChanges || isSavingTierList"
                  @click="handleSaveTierList"
                >
                  {{
                    isSavingTierList
                      ? t('profile.appearance.saving')
                      : t('profile.tierList.saveBtn')
                  }}
                </button>
              </div>

              <div class="tiermaker-rows">
                <div
                  v-for="(row, rowIdx) in activeEditRows"
                  :key="row.id"
                  class="tiermaker-row"
                  :class="{
                    'active-target': activeTierRowId === row.id,
                    'drag-over': dragOverRowId === row.id,
                  }"
                  @click="activeTierRowId = row.id"
                  @dragover.prevent="dragOverRowId = row.id"
                  @dragleave="dragOverRowId === row.id && (dragOverRowId = null)"
                  @drop.prevent="onDropOnRow(row.id)"
                >
                  <div
                    class="tiermaker-label-cell"
                    :style="{ backgroundColor: row.color || '#ff7f7f' }"
                  >
                    <input
                      v-model="row.label"
                      type="text"
                      maxlength="24"
                      class="tiermaker-label-input"
                      :aria-label="row.label"
                      @click.stop="activeTierRowId = row.id"
                    />
                  </div>

                  <div class="tiermaker-drop-area">
                    <div
                      v-for="champId in row.champions"
                      :key="champId"
                      class="tiermaker-placed-champ"
                      draggable="true"
                      :title="`${getChampionName(champId)} — ${t('profile.tierList.clickToRemove')}`"
                      @dragstart.stop="onDragStartChamp(champId, row.id, $event)"
                      @dragend="onDragEndChamp"
                      @dragover.prevent.stop
                      @drop.prevent.stop="onDropOnRow(row.id, champId)"
                      @click.stop="removeChampionFromTier(row.id, champId)"
                    >
                      <img
                        :src="getChampionIconUrl(champId)"
                        :alt="getChampionName(champId)"
                      />
                      <span class="remove-champ-x">✕</span>
                    </div>

                    <span v-if="row.champions.length === 0" class="tiermaker-drop-placeholder">
                      {{ t('profile.tierList.dropPlaceholder') }}
                    </span>
                  </div>

                  <div class="tiermaker-row-controls" @click.stop>
                    <div class="color-picker-wrap">
                      <button
                        type="button"
                        class="tm-ctrl-btn"
                        :title="t('profile.tierList.colorTooltip')"
                        @click="
                          openColorPickerRowId =
                            openColorPickerRowId === row.id ? null : row.id
                        "
                      >
                        ⚙
                      </button>

                      <div v-if="openColorPickerRowId === row.id" class="tm-color-popover">
                        <button
                          v-for="swatch in TIER_PALETTE"
                          :key="swatch"
                          type="button"
                          class="tm-swatch"
                          :class="{ selected: row.color === swatch }"
                          :style="{ backgroundColor: swatch }"
                          @click="setRowColor(row.id, swatch)"
                        ></button>
                      </div>
                    </div>

                    <div class="tm-arrows">
                      <button
                        type="button"
                        class="tm-arrow-btn"
                        :disabled="rowIdx === 0"
                        @click="moveTierRow(rowIdx, -1)"
                      >
                        ▲
                      </button>
                      <button
                        type="button"
                        class="tm-arrow-btn"
                        :disabled="rowIdx === activeEditRows.length - 1"
                        @click="moveTierRow(rowIdx, 1)"
                      >
                        ▼
                      </button>
                    </div>

                    <button
                      type="button"
                      class="tm-ctrl-btn danger"
                      :disabled="activeEditRows.length <= 1"
                      :title="t('profile.tierList.deleteRowTooltip')"
                      @click="removeTierRow(row.id)"
                    >
                      ✕
                    </button>
                  </div>
                </div>
              </div>

              <div class="tiermaker-bank">
                <div class="tiermaker-bank-filters">
                  <input
                    v-model="tierChampSearch"
                    type="text"
                    class="dark-input bank-search-input"
                    :placeholder="t('profile.appearance.searchChampion')"
                  />

                  <div class="bank-role-pills">
                    <button
                      v-for="rf in TIER_ROLE_FILTERS"
                      :key="rf.code"
                      type="button"
                      class="lane-pill-btn"
                      :class="{ active: tierRoleFilter === rf.code }"
                      @click="tierRoleFilter = rf.code"
                    >
                      {{ rf.label }}
                    </button>
                  </div>

                  <label class="checkbox-row">
                    <input v-model="hidePlacedChamps" type="checkbox" />
                    <span>{{ t('profile.tierList.hidePlaced') }}</span>
                  </label>
                </div>

                <div class="tiermaker-bank-grid">
                  <button
                    v-for="champ in filteredTierBankChampions"
                    :key="champ.id"
                    type="button"
                    class="bank-champ-tile"
                    :class="{ placed: placedChampionsSet.has(champ.id) }"
                    draggable="true"
                    :title="champ.name"
                    @dragstart="onDragStartChamp(champ.id, null, $event)"
                    @dragend="onDragEndChamp"
                    @click="handleBankChampionClick(champ.id)"
                  >
                    <img :src="champ.iconUrl" :alt="champ.name" loading="lazy" />
                  </button>
                </div>
              </div>
            </div>

            <!-- ВКЛАДКА 3: УПРАВЛЕНИЕ LOL-АККАУНТАМИ -->
            <div v-else class="modal-accounts-layout">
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

                <button
                  type="submit"
                  class="primary-cta-btn"
                  :class="{ dirty: canLinkAccount }"
                  :disabled="!canLinkAccount"
                >
                  {{ isLinking ? t('profile.accounts.linking') : t('profile.accounts.linkBtn') }}
                </button>
              </form>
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
  color: var(--text-primary);
  background: var(--bg-deep);
}

/* Изолированные слои WebGL-фона */
.fullscreen-bg-shader {
  position: fixed;
  inset: 0;
  z-index: 0;
  pointer-events: none;
  background: var(--bg-deep);
  contain: strict;
}

.fullscreen-bg-vignette {
  position: fixed;
  inset: 0;
  z-index: 1;
  pointer-events: none;
  transform: translate3d(0, 0, 0);
  contain: strict;
  background:
    radial-gradient(circle at 50% 24%, rgba(var(--bg-deep-rgb), 0.02) 0%, rgba(var(--bg-deep-rgb), 0.36) 100%),
    linear-gradient(180deg, rgba(var(--bg-deep-rgb), 0.08) 0%, rgba(var(--bg-deep-rgb), 0.44) 100%);
  transition: opacity 0.25s ease;
}

.fullscreen-bg-vignette.preview-full {
  opacity: 0.08;
}

.bg-preview-exit-btn {
  position: fixed;
  bottom: 28px;
  right: 28px;
  z-index: 20;
  padding: 10px 18px;
  border-radius: 999px;
  background: rgba(13, 11, 20, 0.88);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  color: var(--text-primary);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
  box-shadow: 0 10px 28px rgba(0, 0, 0, 0.7);
}

.bg-preview-exit-btn:hover {
  border-color: var(--accent-secondary);
  background: rgba(25, 21, 38, 0.95);
}

/* Плавающий контейнер: арт открыто виден между карточками и вокруг них */
.steam-floating-container {
  position: relative;
  z-index: 2;
  width: 100%;
  max-width: 1120px;
  margin: 0 auto;
  padding: 36px 24px 72px;
  transition: opacity 0.25s ease;
}

.steam-floating-container.ui-hidden-preview {
  opacity: 0.04;
  pointer-events: none;
}

/* Полупрозрачные карточки без динамического blur (максимальный FPS при скролле) */
.glass-card {
  background: rgba(13, 11, 20, 0.82);
  border: 1px solid rgba(255, 255, 255, 0.11);
  box-shadow: 0 10px 28px rgba(0, 0, 0, 0.45);
  transition: background-color 0.18s ease, border-color 0.18s ease;
}

.steam-floating-container.glass-transparent .glass-card {
  background: rgba(13, 11, 20, 0.62);
  border-color: rgba(255, 255, 255, 0.16);
}

.steam-floating-container.glass-solid .glass-card {
  background: rgba(11, 10, 18, 0.94);
  border-color: rgba(255, 255, 255, 0.09);
}

/* Шапка профиля */
.steam-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 24px;
  padding: 24px 26px;
  margin-bottom: 24px;
  border-radius: 12px;
}

.steam-header-left {
  display: flex;
  align-items: flex-start;
  gap: 22px;
  min-width: 0;
}

.steam-avatar-box {
  position: relative;
  width: 120px;
  height: 120px;
  flex-shrink: 0;
  border-radius: 10px;
  padding: 3px;
  background: linear-gradient(135deg, rgba(var(--accent-secondary-rgb), 0.8), rgba(var(--accent-primary-rgb), 0.7));
  box-shadow: 0 8px 20px rgba(0, 0, 0, 0.5);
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
  background: var(--accent-primary);
  color: #fff;
}

.steam-persona {
  display: flex;
  flex-direction: column;
  gap: 7px;
  padding-top: 2px;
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
  line-height: 1.08;
  color: var(--text-primary);
}

/* Иконка Discord + тег под именем */
.discord-handle-line {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  width: fit-content;
  padding: 2px 9px;
  border-radius: 5px;
  background: rgba(88, 101, 242, 0.16);
  border: 1px solid rgba(88, 101, 242, 0.34);
  color: #c7d2fe;
  font-size: 12px;
  font-weight: 600;
}

.discord-mini-icon {
  width: 14px;
  height: 14px;
  color: #818cf8;
  flex-shrink: 0;
}

.persona-bio {
  margin: 2px 0 0;
  font-size: 13.5px;
  line-height: 1.45;
  color: #e2dce9;
  max-width: 540px;
}

.persona-bio.placeholder {
  color: #938da3;
  font-style: italic;
}

.persona-badges-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 3px;
}

.persona-lane-chip {
  padding: 3px 10px;
  border-radius: 5px;
  font-size: 11.5px;
  font-weight: 700;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.34);
}

.persona-since-chip {
  padding: 3px 10px;
  border-radius: 5px;
  font-size: 11.5px;
  color: #a9a3b8;
  background: rgba(255, 255, 255, 0.05);
}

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
  background: rgba(0, 0, 0, 0.28);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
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
  color: #a39db3;
}

.rank-emblem-lp {
  color: var(--accent-secondary);
}

.rank-emblem-tier {
  font-size: 17px;
  font-weight: 800;
  color: var(--accent-secondary);
}

.rank-emblem-riot {
  font-size: 11.5px;
  color: #cfc9db;
}

.tier-color-challenger { color: #38bdf8 !important; }
.tier-color-grandmaster { color: #f87171 !important; }
.tier-color-master { color: #c084fc !important; }
.tier-color-diamond { color: #60a5fa !important; }
.tier-color-emerald { color: #34d399 !important; }
.tier-color-platinum { color: #2dd4bf !important; }
.tier-color-gold { color: #fbbf24 !important; }
.tier-color-silver { color: #cbd5e1 !important; }
.tier-color-bronze { color: #d97706 !important; }
.tier-color-iron { color: #94a3b8 !important; }

.header-action-buttons {
  display: flex;
  align-items: center;
  gap: 8px;
}

.steam-icon-btn,
.steam-edit-btn {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 8px 14px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.08);
  border: 1px solid rgba(255, 255, 255, 0.16);
  color: var(--text-primary);
  font-size: 12.5px;
  font-weight: 600;
  cursor: pointer;
  transition: background-color 0.16s ease, border-color 0.16s ease;
}

.steam-icon-btn:hover,
.steam-edit-btn:hover {
  background: rgba(var(--accent-secondary-rgb), 0.2);
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
  color: #fff;
}

.btn-svg-icon {
  width: 15px;
  height: 15px;
  color: var(--accent-secondary);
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
  gap: 22px;
}

/* Карточка-витрина */
.showcase-box {
  border-radius: 10px;
  overflow: hidden;
  contain: layout style;
}

.showcase-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 16px;
  background: linear-gradient(90deg, rgba(var(--accent-primary-rgb), 0.24), rgba(var(--accent-secondary-rgb), 0.12));
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.showcase-bar-left {
  display: flex;
  align-items: center;
  gap: 10px;
  min-width: 0;
}

.showcase-bar-title {
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0.02em;
  color: var(--text-primary);
}

.single-build-badge {
  padding: 2px 8px;
  border-radius: 5px;
  font-size: 11px;
  font-weight: 700;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
}

.showcase-bar-counter {
  font-size: 12px;
  font-weight: 700;
  color: var(--accent-secondary);
}

.showcase-mini-btn {
  padding: 4px 10px;
  border-radius: 5px;
  background: rgba(0, 0, 0, 0.35);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--accent-secondary);
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
  flex-shrink: 0;
}

.showcase-mini-btn:hover:not(:disabled) {
  background: rgba(var(--accent-secondary-rgb), 0.18);
}

.showcase-empty {
  padding: 36px 20px;
  text-align: center;
  color: #a39db3;
  font-size: 13px;
  border-radius: 10px;
}

.showcase-empty.compact {
  padding: 22px 16px;
}

.showcase-empty h3 {
  margin: 0 0 6px;
  color: var(--text-primary);
  font-size: 16px;
}

.steam-accent-btn {
  margin-top: 12px;
  padding: 8px 16px;
  border-radius: 6px;
  border: 1px solid rgba(var(--accent-primary-rgb), 0.6);
  background: rgba(var(--accent-primary-rgb), 0.85);
  color: #fff;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}

.steam-accent-btn.inline-link {
  display: inline-block;
  text-decoration: none;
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
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.4);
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
  color: var(--text-primary);
}

.fa-region-pill,
.fa-lvl-pill {
  padding: 2px 7px;
  border-radius: 4px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.08);
  color: var(--accent-secondary);
}

.fa-sync-note {
  display: block;
  margin-top: 3px;
  font-size: 11.5px;
  color: #938da3;
}

.fa-stats-strip {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
  padding: 14px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.28);
  border: 1px solid rgba(255, 255, 255, 0.06);
}

.fa-stat-cell {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.fa-stat-big {
  font-size: 17px;
  font-weight: 800;
  color: var(--text-primary);
}

.fa-stat-caption {
  font-size: 11px;
  color: #9d97ad;
}

.fa-mastery-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 12px 14px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.2);
}

.fa-sub-label {
  display: block;
  font-size: 11px;
  color: #9d97ad;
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
  color: var(--text-primary);
}

.fa-champ-meta span {
  font-size: 10.5px;
  color: #9d97ad;
}

.fa-role-tag {
  padding: 5px 10px;
  border-radius: 6px;
  font-size: 12px;
  font-weight: 700;
  color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.13);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
}

/* Навигация и горизонтальная карусель сборок тир-листа */
.showcase-builds-nav {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 10px 14px 0;
}

.showcase-builds-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.build-switch-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 10px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(0, 0, 0, 0.28);
  color: #a39db3;
  font-size: 12px;
  font-weight: 700;
  cursor: pointer;
}

.build-switch-pill:hover {
  color: var(--text-primary);
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
}

.build-switch-pill.active {
  background: rgba(var(--accent-secondary-rgb), 0.2);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.build-star {
  color: #fbbf24;
  font-size: 11px;
}

.showcase-carousel-arrows {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.carousel-arrow-btn {
  width: 26px;
  height: 26px;
  border-radius: 6px;
  border: 1px solid rgba(255, 255, 255, 0.14);
  background: rgba(0, 0, 0, 0.3);
  color: var(--text-primary);
  font-size: 16px;
  line-height: 1;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.carousel-arrow-btn:hover {
  border-color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.18);
}

.carousel-counter {
  font-size: 11px;
  font-weight: 700;
  color: #9d97ad;
  min-width: 28px;
  text-align: center;
}

.showcase-tier-carousel {
  display: flex;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  scroll-behavior: smooth;
  scrollbar-width: none;
}

.showcase-tier-carousel::-webkit-scrollbar {
  display: none;
}

.showcase-tier-slide {
  flex: 0 0 100%;
  width: 100%;
  scroll-snap-align: start;
  scroll-snap-stop: always;
}

.showcase-tier-board {
  padding: 14px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.showcase-tier-row {
  display: grid;
  grid-template-columns: 74px minmax(0, 1fr);
  min-height: 48px;
  border-radius: 7px;
  overflow: hidden;
  background: rgba(0, 0, 0, 0.36);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.showcase-tier-label {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 6px 8px;
  color: #10121a;
  font-size: 13px;
  font-weight: 900;
  text-align: center;
  word-break: break-word;
}

.showcase-tier-champs {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 6px 8px;
}

.showcase-tier-champ {
  width: 40px;
  height: 40px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  transition: transform 0.14s ease;
}

.showcase-tier-champ:hover {
  transform: scale(1.08);
  border-color: var(--accent-secondary);
}

.showcase-tier-champ img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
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
  background: rgba(0, 0, 0, 0.3);
  border: 1px solid rgba(255, 255, 255, 0.07);
  text-decoration: none;
  color: inherit;
}

.activity-item:hover {
  background: rgba(255, 255, 255, 0.05);
  border-color: rgba(var(--accent-secondary-rgb), 0.38);
}

.activity-item-left {
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.activity-title {
  font-size: 14px;
  color: var(--text-primary);
}

.activity-sub {
  font-size: 12px;
  color: #9d97ad;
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
  background: rgba(52, 211, 153, 0.16);
  color: #34d399;
}

.activity-date {
  font-size: 11px;
  color: #8f899e;
}

/* Правый сайдбар */
.side-box {
  padding: 16px;
  border-radius: 10px;
  contain: layout style;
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
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.online-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: #34d399;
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
  color: #a39db3;
}

.side-counter-row strong {
  font-size: 13.5px;
  color: var(--text-primary);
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
  color: var(--text-primary);
}

.side-muted {
  font-size: 12px;
  line-height: 1.45;
  color: #938da3;
}

.side-link-btn {
  background: transparent;
  border: 0;
  color: var(--accent-secondary);
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
}

.side-link-btn:hover {
  text-decoration: underline;
}

/* Достижения */
.achievements-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.achievement-row {
  width: 100%;
  text-align: left;
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 10px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.34);
  border: 1px solid rgba(255, 255, 255, 0.08);
  color: inherit;
}

.achievement-row.clickable-ach {
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.achievement-row.clickable-ach:hover {
  background: rgba(255, 255, 255, 0.05);
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
}

.ach-emblem {
  width: 36px;
  height: 36px;
  flex-shrink: 0;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(var(--accent-secondary-rgb), 0.14);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--accent-secondary);
}

.ach-emblem.large {
  width: 44px;
  height: 44px;
  border-radius: 10px;
}

.ach-svg {
  width: 20px;
  height: 20px;
}

.ach-tournament_champion .ach-emblem {
  background: linear-gradient(135deg, rgba(251, 191, 36, 0.25), rgba(217, 119, 6, 0.2));
  border-color: rgba(251, 191, 36, 0.6);
  color: #fbbf24;
}

.ach-undefeated_run .ach-emblem {
  background: linear-gradient(135deg, rgba(var(--accent-primary-rgb), 0.26), rgba(251, 191, 36, 0.18));
  border-color: rgba(251, 113, 133, 0.55);
  color: #fda4af;
}

.ach-tournament_finalist .ach-emblem {
  background: rgba(96, 165, 250, 0.16);
  border-color: rgba(96, 165, 250, 0.45);
  color: #93c5fd;
}

.ach-first_overall_pick .ach-emblem {
  background: rgba(192, 132, 252, 0.18);
  border-color: rgba(192, 132, 252, 0.48);
  color: #d8b4fe;
}

.ach-draft_captain .ach-emblem {
  background: rgba(52, 211, 153, 0.16);
  border-color: rgba(52, 211, 153, 0.45);
  color: #6ee7b7;
}

.ach-arena_veteran.tier-gold .ach-emblem {
  border-color: rgba(251, 191, 36, 0.5);
  color: #fbbf24;
}

.ach-arena_veteran.tier-master .ach-emblem {
  border-color: rgba(192, 132, 252, 0.55);
  color: #c084fc;
}

.ach-info {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.ach-title-line {
  display: flex;
  align-items: center;
  gap: 6px;
}

.ach-title-line strong {
  font-size: 12.5px;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.ach-count {
  padding: 1px 6px;
  border-radius: 999px;
  font-size: 10px;
  font-weight: 800;
  background: rgba(var(--accent-secondary-rgb), 0.18);
  color: var(--accent-secondary);
}

.ach-sub {
  font-size: 11px;
  color: #9d97ad;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* Модальное окно каталога достижений */
.achievements-modal-card {
  max-width: 780px;
}

.ach-modal-title-wrap {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 0;
}

.ach-modal-title-wrap h3 {
  margin: 0;
  font-size: 16px;
  color: var(--text-primary);
}

.ach-progress-pill {
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 11.5px;
  font-weight: 700;
  background: rgba(var(--accent-secondary-rgb), 0.15);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--accent-secondary);
}

.ach-catalog-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 14px;
}

.ach-catalog-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 15px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.ach-catalog-card.unlocked {
  background: rgba(var(--accent-secondary-rgb), 0.05);
  border-color: rgba(var(--accent-secondary-rgb), 0.32);
}

.ach-catalog-card.locked {
  opacity: 0.72;
}

.ach-catalog-card.locked .ach-emblem {
  filter: grayscale(0.85);
  opacity: 0.65;
}

.ach-catalog-top {
  display: flex;
  align-items: center;
  gap: 12px;
}

.ach-catalog-heading {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.ach-catalog-title-row {
  display: flex;
  align-items: center;
  gap: 6px;
}

.ach-catalog-title-row strong {
  font-size: 14px;
  color: var(--text-primary);
}

.ach-status-pill {
  width: fit-content;
  padding: 2px 8px;
  border-radius: 4px;
  font-size: 10.5px;
  font-weight: 700;
}

.ach-status-pill.unlocked {
  background: rgba(52, 211, 153, 0.15);
  color: #34d399;
}

.ach-status-pill.locked {
  background: rgba(255, 255, 255, 0.06);
  color: #938da3;
}

.ach-condition-text {
  margin: 0;
  font-size: 12.5px;
  line-height: 1.45;
  color: #cfc9db;
}

.condition-prefix {
  color: #8f899e;
  font-weight: 600;
}

.ach-earned-meta {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
  font-size: 11.5px;
  color: var(--accent-secondary);
}

.ach-earned-date {
  color: #8f899e;
  flex-shrink: 0;
}

.side-accounts-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.side-acc-card {
  padding: 10px 11px;
  border-radius: 7px;
  background: rgba(0, 0, 0, 0.3);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.side-acc-card.primary {
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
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
  color: var(--text-primary);
}

.side-primary-tag {
  color: var(--accent-secondary);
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
  color: #a39db3;
}

.side-tiny-btn {
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--accent-secondary);
  font-size: 10.5px;
  cursor: pointer;
}

/* МОДАЛЬНОЕ ОКНО РЕДАКТИРОВАНИЯ */
.edit-modal-backdrop {
  position: fixed;
  inset: 0;
  overscroll-behavior: contain;
  z-index: 90;
  background: rgba(5, 4, 9, 0.78);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.edit-modal-card {
  width: 100%;
  max-width: 1020px;
  max-height: 90vh;
  display: flex;
  flex-direction: column;
  border-radius: 14px;
  background: #0d0b15;
  border: 1px solid rgba(255, 255, 255, 0.12);
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.85);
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
  flex-wrap: wrap;
  gap: 6px;
}

.modal-tab-btn {
  padding: 14px 14px;
  border: 0;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: var(--text-muted);
  font-size: 13px;
  font-weight: 700;
  cursor: pointer;
}

.modal-tab-btn.active {
  color: var(--accent-secondary);
  border-bottom-color: var(--accent-secondary);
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
  overscroll-behavior: contain;
}

.modal-appearance-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 305px;
  gap: 22px;
  align-items: start;
}

.modal-draft-card-layout {
  display: grid;
  grid-template-columns: 270px minmax(0, 1fr);
  gap: 22px;
  align-items: start;
}

.draft-preview-col {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 14px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.draft-preview-kicker,
.field-label-sm {
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: #a9a2b8;
}

.draft-slot-preview-card {
  position: relative;
  width: 186px;
  height: 256px;
  margin: 0 auto;
  border-radius: 11px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: space-between;
  padding: 8px 10px 10px;
  background: rgba(var(--accent-secondary-rgb), 0.07);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.36);
  box-shadow: 0 12px 28px rgba(0, 0, 0, 0.5);
}

.dsp-art-layer {
  position: absolute;
  inset: 0;
  z-index: 0;
  pointer-events: none;
}

.dsp-art-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center 18%;
  opacity: 0.34;
  filter: saturate(0.9) contrast(1.06);
}

.dsp-art-vignette {
  position: absolute;
  inset: 0;
  background:
    radial-gradient(ellipse 82% 58% at 50% 42%, transparent 15%, rgba(11, 10, 18, 0.56) 100%),
    linear-gradient(
      180deg,
      rgba(11, 10, 18, 0.62) 0%,
      rgba(11, 10, 18, 0.18) 38%,
      rgba(11, 10, 18, 0.78) 76%,
      rgba(11, 10, 18, 0.96) 100%
    );
}

.dsp-top-badges {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  z-index: 2;
}

.dsp-lane-pill {
  font-size: 9.5px;
  font-weight: 800;
  letter-spacing: 0.06em;
  padding: 2px 7px;
  border-radius: 4px;
  background: rgba(11, 10, 18, 0.76);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #e6e0f0;
}

.dsp-pts-pill {
  font-size: 10px;
  font-weight: 700;
  color: #fda4af;
  background: rgba(var(--accent-primary-rgb), 0.22);
  padding: 2px 6px;
  border-radius: 4px;
}

.dsp-avatar-orbit {
  position: relative;
  z-index: 2;
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
}

.dsp-meta {
  width: 100%;
  text-align: center;
  z-index: 2;
}

.dsp-nick {
  font-size: 13px;
  font-weight: 700;
  color: var(--text-primary);
  text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.dsp-tag {
  font-size: 10.5px;
  font-weight: 500;
  color: #8b849b;
}

.dsp-rank-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  margin-top: 2px;
  font-size: 11px;
}

.dsp-rank {
  font-weight: 700;
  color: #a8a2b8;
}

.dsp-rank.t-challenger { color: #38bdf8; }
.dsp-rank.t-grandmaster { color: #f87171; }
.dsp-rank.t-master { color: #c084fc; }
.dsp-rank.t-diamond { color: #60a5fa; }
.dsp-rank.t-emerald { color: #34d399; }
.dsp-rank.t-platinum { color: #2dd4bf; }
.dsp-rank.t-gold { color: #fbbf24; }

.dsp-you {
  font-size: 8.5px;
  font-weight: 800;
  letter-spacing: 0.06em;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(var(--accent-secondary-rgb), 0.24);
  color: #f5e6cf;
}

.draft-avatar-selector {
  display: flex;
  flex-direction: column;
  gap: 7px;
}

.avatar-source-card {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 8px 10px;
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.09);
  background: rgba(255, 255, 255, 0.03);
  color: #e6e0f0;
  text-align: left;
  cursor: pointer;
  transition: all 0.15s ease;
}

.avatar-source-card:hover:not(:disabled) {
  border-color: rgba(var(--accent-secondary-rgb), 0.42);
  background: rgba(255, 255, 255, 0.05);
}

.avatar-source-card.active {
  border-color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
}

.avatar-source-card:disabled {
  opacity: 0.48;
  cursor: not-allowed;
}

.asc-thumb {
  width: 36px;
  height: 36px;
  border-radius: 50%;
  object-fit: cover;
  flex-shrink: 0;
  border: 1px solid rgba(255, 255, 255, 0.16);
}

.asc-thumb.placeholder {
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 11px;
  font-weight: 800;
  color: #8b849b;
  background: rgba(255, 255, 255, 0.05);
}

.asc-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.asc-text strong {
  font-size: 12px;
  color: var(--text-primary);
}

.asc-text span {
  font-size: 10.5px;
  color: var(--text-muted);
  line-height: 1.25;
}

.auto-skin-pill {
  font-size: 11px;
  font-weight: 600;
  padding: 4px 9px;
  border-radius: 6px;
  background: rgba(var(--accent-secondary-rgb), 0.12);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  color: var(--accent-secondary);
  white-space: nowrap;
}

.loading-art-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
  gap: 10px;
  max-height: 350px;
  overflow-y: auto;
  padding-right: 4px;
}

.loading-art-tile {
  position: relative;
  aspect-ratio: 308 / 560;
  padding: 0;
  border-radius: 8px;
  overflow: hidden;
  border: 2px solid transparent;
  background: #12101c;
  cursor: pointer;
}

.loading-art-tile:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.loading-art-tile.selected {
  border-color: var(--accent-primary);
  box-shadow: 0 0 14px rgba(var(--accent-primary-rgb), 0.35);
}

.loading-art-tile img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center 15%;
  display: block;
}

@media (max-width: 820px) {
  .modal-draft-card-layout {
    grid-template-columns: 1fr;
  }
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
  color: var(--text-primary);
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
  color: var(--text-muted);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
}

.mode-btn.active {
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: var(--accent-secondary);
}

.skins-browser {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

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
}

.champ-selector-item:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.4);
  color: var(--text-primary);
}

.champ-selector-item.active {
  border-color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.14);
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
  color: var(--accent-secondary);
  margin-bottom: 8px;
}

.splash-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 10px;
  max-height: 330px;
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
}

.splash-tile:hover {
  border-color: rgba(var(--accent-secondary-rgb), 0.45);
}

.splash-tile.selected {
  border-color: var(--accent-primary);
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
  background: linear-gradient(180deg, transparent, rgba(var(--bg-deep-rgb), 0.94));
  color: var(--text-primary);
  font-size: 10.5px;
  font-weight: 600;
  text-align: left;
}

.modal-bio-col,
.modal-link-box {
  display: flex;
  flex-direction: column;
  gap: 13px;
  padding: 16px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.07);
}

.field-sub-hint {
  font-size: 11px;
  color: #818cf8;
}

.glass-mode-pills,
.lanes-selector {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

/* КОНСТРУКТОР НЕСКОЛЬКИХ СБОРОК ТИР-ЛИСТОВ */
.tiermaker-editor {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.builds-manager-bar {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.03);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.builds-tabs-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.build-tab-chip {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 6px 12px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.11);
  background: rgba(var(--bg-deep-rgb), 0.7);
  color: #b7b1c6;
  font-size: 12.5px;
  font-weight: 700;
  cursor: pointer;
}

.build-tab-chip.active {
  border-color: var(--accent-secondary);
  background: rgba(var(--accent-secondary-rgb), 0.18);
  color: #fff;
}

.build-settings-strip {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-top: 8px;
  border-top: 1px solid rgba(255, 255, 255, 0.06);
}

.build-name-field {
  display: flex;
  align-items: center;
  gap: 8px;
}

.build-name-field label {
  font-size: 12px;
  font-weight: 600;
  color: var(--text-muted);
  white-space: nowrap;
}

.build-name-input {
  width: 220px;
  padding: 6px 10px;
}

.build-actions-group {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.ghost-btn.is-default-active {
  border-color: rgba(251, 191, 36, 0.5);
  background: rgba(251, 191, 36, 0.12);
  color: #fbbf24;
}

.tiermaker-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.tiermaker-toolbar-left {
  display: flex;
  align-items: center;
  gap: 8px;
}

.tiermaker-hint {
  font-size: 12px;
  color: #8f899e;
}

.primary-cta-btn.compact-save {
  width: auto;
  padding: 8px 18px;
}

.tiermaker-rows {
  display: flex;
  flex-direction: column;
  gap: 4px;
  background: #09080f;
  padding: 6px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.09);
}

.tiermaker-row {
  display: grid;
  grid-template-columns: 96px minmax(0, 1fr) 82px;
  min-height: 62px;
  background: #14121f;
  border: 1px solid rgba(255, 255, 255, 0.06);
  border-radius: 6px;
}

.tiermaker-row.active-target {
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
}

.tiermaker-row.drag-over {
  border-color: var(--accent-primary);
  background: rgba(var(--accent-primary-rgb), 0.09);
}

.tiermaker-label-cell {
  display: flex;
  align-items: center;
  justify-content: center;
  border-top-left-radius: 5px;
  border-bottom-left-radius: 5px;
  padding: 4px;
}

.tiermaker-label-input {
  width: 100%;
  border: 0;
  background: transparent;
  color: #10121a;
  font-size: 14px;
  font-weight: 900;
  text-align: center;
  outline: none;
}

.tiermaker-drop-area {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 5px;
  padding: 6px 8px;
}

.tiermaker-drop-placeholder {
  font-size: 11.5px;
  color: #5e586e;
  padding-left: 4px;
}

.tiermaker-placed-champ {
  position: relative;
  width: 48px;
  height: 48px;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.35);
  cursor: pointer;
}

.tiermaker-placed-champ img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.remove-champ-x {
  position: absolute;
  inset: 0;
  background: rgba(var(--bg-deep-rgb), 0.72);
  color: #fda4af;
  font-size: 13px;
  font-weight: 800;
  display: flex;
  align-items: center;
  justify-content: center;
  opacity: 0;
}

.tiermaker-placed-champ:hover .remove-champ-x {
  opacity: 1;
}

.tiermaker-row-controls {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 4px;
  padding: 0 8px;
  background: rgba(0, 0, 0, 0.25);
  border-top-right-radius: 5px;
  border-bottom-right-radius: 5px;
}

.color-picker-wrap {
  position: relative;
}

.tm-ctrl-btn {
  width: 24px;
  height: 24px;
  border-radius: 5px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.04);
  color: #c5bfd1;
  font-size: 12px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.tm-ctrl-btn:hover:not(:disabled) {
  border-color: var(--accent-secondary);
  color: #fff;
}

.tm-ctrl-btn.danger:hover:not(:disabled) {
  border-color: #f87171;
  color: #f87171;
}

.tm-ctrl-btn:disabled,
.tm-arrow-btn:disabled {
  opacity: 0.3;
  cursor: not-allowed;
}

.tm-color-popover {
  position: absolute;
  right: 0;
  top: 28px;
  z-index: 20;
  width: 146px;
  padding: 7px;
  border-radius: 8px;
  background: #181526;
  border: 1px solid rgba(255, 255, 255, 0.16);
  display: grid;
  grid-template-columns: repeat(5, 1fr);
  gap: 5px;
}

.tm-swatch {
  width: 22px;
  height: 22px;
  border-radius: 4px;
  border: 2px solid transparent;
  cursor: pointer;
}

.tm-swatch.selected {
  border-color: #fff;
}

.tm-arrows {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.tm-arrow-btn {
  width: 20px;
  height: 15px;
  padding: 0;
  border: 0;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.05);
  color: #b7b1c6;
  font-size: 9px;
  line-height: 1;
  cursor: pointer;
}

.tm-arrow-btn:hover:not(:disabled) {
  background: rgba(var(--accent-secondary-rgb), 0.2);
  color: #fff;
}

.tiermaker-bank {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.025);
  border: 1px solid rgba(255, 255, 255, 0.08);
}

.tiermaker-bank-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.bank-search-input {
  max-width: 230px;
}

.bank-role-pills {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
}

.tiermaker-bank-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(46px, 1fr));
  gap: 5px;
  max-height: 210px;
  overflow-y: auto;
  padding-right: 4px;
}

.bank-champ-tile {
  aspect-ratio: 1;
  padding: 0;
  border-radius: 6px;
  overflow: hidden;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: #12101c;
  cursor: pointer;
}

.bank-champ-tile:hover {
  border-color: var(--accent-secondary);
}

.bank-champ-tile.placed {
  opacity: 0.32;
}

.bank-champ-tile img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.modal-accounts-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 300px;
  gap: 20px;
  align-items: start;
}

.modal-accounts-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.modal-acc-row {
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
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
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
  background: rgba(var(--accent-secondary-rgb), 0.16);
  color: var(--accent-secondary);
}

.sync-timestamp {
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

.ghost-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.ghost-btn.accent {
  border-color: rgba(var(--accent-secondary-rgb), 0.35);
  color: var(--accent-secondary);
}

.ghost-btn.danger {
  border-color: rgba(248, 113, 113, 0.3);
  color: #f87171;
}

.field-group {
  display: flex;
  flex-direction: column;
  gap: 5px;
  font-size: 12px;
  font-weight: 600;
  color: #b7b1c6;
}

.dark-input {
  width: 100%;
  padding: 9px 11px;
  border-radius: 7px;
  background: rgba(var(--bg-deep-rgb), 0.95);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: var(--text-primary);
  font-size: 13px;
  outline: none;
}

.dark-input:focus {
  border-color: rgba(var(--accent-secondary-rgb), 0.55);
}

.dark-textarea {
  resize: vertical;
  min-height: 76px;
  font-family: inherit;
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
  background: rgba(var(--accent-secondary-rgb), 0.18);
  border-color: var(--accent-secondary);
  color: var(--text-primary);
}

.checkbox-row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  color: #b7b1c6;
  cursor: pointer;
}

/* Кнопка сохранения: тусклая по умолчанию и подсвечивается, когда есть изменения */
.primary-cta-btn {
  width: 100%;
  padding: 10px 14px;
  border-radius: 8px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  background: rgba(255, 255, 255, 0.06);
  color: #7d778c;
  font-size: 13px;
  font-weight: 700;
  cursor: not-allowed;
  transition: all 0.2s ease;
}

.primary-cta-btn.dirty:not(:disabled) {
  border-color: rgba(244, 63, 94, 0.8);
  background: linear-gradient(135deg, var(--accent-primary), var(--accent-primary-deep));
  color: #fff;
  cursor: pointer;
  box-shadow: 0 0 18px rgba(var(--accent-primary-rgb), 0.45);
}

.primary-cta-btn.dirty:not(:disabled):hover {
  background: linear-gradient(135deg, var(--accent-primary-hover), var(--accent-primary));
  box-shadow: 0 0 24px rgba(244, 63, 94, 0.6);
}

.hidden-file-input {
  display: none;
}

.upload-dropzone {
  width: 100%;
  padding: 32px 16px;
  border-radius: 10px;
  border: 1.5px dashed rgba(var(--accent-secondary-rgb), 0.35);
  background: rgba(255, 255, 255, 0.02);
  color: var(--text-primary);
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

.custom-upload-preview {
  border-radius: 10px;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.28);
  background: rgba(255, 255, 255, 0.025);
  overflow: hidden;
}

.custom-upload-thumb {
  width: 100%;
  aspect-ratio: 16 / 7;
  background: #09080f;
  overflow: hidden;
}

.custom-upload-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  display: block;
}

.custom-upload-footer {
  padding: 12px 14px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.custom-upload-meta {
  display: flex;
  flex-direction: column;
  gap: 3px;
  min-width: 0;
}

.custom-upload-badge {
  font-size: 12px;
  font-weight: 600;
  color: #a9a2b8;
}

.custom-upload-badge.pending {
  color: #fda4af;
}

.custom-upload-filename {
  font-size: 12px;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 260px;
}

.custom-upload-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.spinner {
  width: 24px;
  height: 24px;
  margin: 0 auto;
  border-radius: 50%;
  border: 2px solid rgba(var(--accent-secondary-rgb), 0.25);
  border-top-color: var(--accent-secondary);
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
  .modal-accounts-layout,
  .ach-catalog-grid {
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

  .tiermaker-row {
    grid-template-columns: 74px minmax(0, 1fr) 72px;
  }
}

.strip-sentinel {
  display: inline-block;
  flex: 0 0 8px;
  height: 1px;
}

.skins-sentinel {
  grid-column: 1 / -1;
  height: 4px;
}

.bio-col-section {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding-bottom: 12px;
  border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}

.bio-col-footer {
  margin-top: auto;
  padding-top: 6px;
}

/* Панель настройки WebGL-шейдера фона профиля */
.shader-header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.shader-toggle-btn {
  border-color: rgba(52, 211, 153, 0.42);
  color: #6ee7b7;
}

.shader-toggle-btn.off {
  border-color: rgba(255, 255, 255, 0.14);
  color: var(--text-muted);
}

.shader-preview-strip {
  position: relative;
  height: 52px;
  border-radius: 10px;
  border: 1px solid rgba(255, 255, 255, 0.12);
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 14px;
  overflow: hidden;
  margin-bottom: 14px;
}

.shader-preview-strip::before {
  content: '';
  position: absolute;
  inset: 0;
  background: linear-gradient(90deg, rgba(7, 6, 11, 0.55) 0%, rgba(7, 6, 11, 0.2) 55%, rgba(7, 6, 11, 0.55) 100%);
  pointer-events: none;
}

.shader-preview-badge,
.shader-preview-note {
  position: relative;
  z-index: 1;
}

.shader-preview-badge {
  font-size: 12px;
  font-weight: 700;
  color: #f4f5f7;
  padding: 3px 9px;
  border-radius: 6px;
  background: rgba(7, 6, 11, 0.5);
  border: 1px solid rgba(255, 255, 255, 0.16);
}

.shader-preview-note {
  font-size: 11px;
  color: rgba(241, 245, 249, 0.85);
}

.shader-group {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-bottom: 14px;
}

.shader-group-label {
  font-size: 11.5px;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: var(--text-muted);
}

.shader-variants-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.shader-variant-card {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  padding: 9px 12px;
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-secondary);
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;
}

.shader-variant-card strong {
  font-size: 12.5px;
  font-weight: 700;
  color: var(--text-primary);
}

.shader-variant-card span {
  font-size: 11px;
  color: var(--text-muted);
  line-height: 1.3;
}

.shader-variant-card:hover {
  border-color: rgba(255, 255, 255, 0.24);
  background: rgba(255, 255, 255, 0.06);
}

.shader-variant-card.active {
  border-color: rgba(var(--accent-secondary-rgb), 0.72);
  background: rgba(var(--accent-secondary-rgb), 0.11);
}

.shader-presets-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
}

.shader-preset-card {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 7px 9px;
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.1);
  background: rgba(255, 255, 255, 0.03);
  color: var(--text-secondary);
  text-align: left;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.shader-preset-card:hover {
  border-color: rgba(255, 255, 255, 0.24);
  background: rgba(255, 255, 255, 0.06);
}

.shader-preset-card.active {
  border-color: rgba(var(--accent-secondary-rgb), 0.75);
  background: rgba(var(--accent-secondary-rgb), 0.1);
}

.shader-preset-swatch {
  width: 26px;
  height: 26px;
  border-radius: 6px;
  flex-shrink: 0;
  border: 1px solid rgba(255, 255, 255, 0.18);
}

.shader-preset-meta {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.shader-preset-meta strong {
  font-size: 11.5px;
  font-weight: 700;
  color: var(--text-primary);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.shader-preset-meta small {
  font-size: 10px;
  color: var(--text-muted);
}

.shader-controls-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
  margin-bottom: 14px;
}

.shader-slider-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 9px 11px;
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(255, 255, 255, 0.025);
}

.shader-slider-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 12px;
  color: var(--text-secondary);
}

.shader-slider-top strong {
  font-size: 11.5px;
  font-variant-numeric: tabular-nums;
  color: var(--text-primary);
}

.shader-slider-field input[type='range'] {
  width: 100%;
  accent-color: var(--accent-secondary);
  cursor: pointer;
}

.shader-slider-field input[type='range']:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.shader-quality-head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 6px;
}

.shader-colors-details {
  border-radius: 9px;
  border: 1px solid rgba(255, 255, 255, 0.09);
  background: rgba(255, 255, 255, 0.02);
  padding: 8px 12px;
}

.shader-colors-details summary {
  cursor: pointer;
  font-size: 12px;
  font-weight: 600;
  color: var(--text-secondary);
  user-select: none;
}

.shader-colors-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
  margin-top: 10px;
}

.shader-color-picker {
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 6px 8px;
  border-radius: 7px;
  border: 1px solid rgba(255, 255, 255, 0.08);
  background: rgba(0, 0, 0, 0.22);
  cursor: pointer;
}

.shader-color-picker input[type='color'] {
  width: 28px;
  height: 28px;
  border: none;
  padding: 0;
  background: transparent;
  cursor: pointer;
  border-radius: 5px;
}

.shader-color-meta {
  display: flex;
  flex-direction: column;
  gap: 1px;
  font-size: 11px;
  color: var(--text-secondary);
}

.shader-color-meta code {
  font-size: 10.5px;
  color: var(--text-muted);
}

@media (max-width: 720px) {
  .shader-presets-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .shader-controls-grid,
  .shader-variants-grid {
    grid-template-columns: 1fr;
  }
}
</style>
