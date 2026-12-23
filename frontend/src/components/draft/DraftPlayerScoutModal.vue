<script setup lang="ts">
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import type { DraftPlayerSnapshot } from '@/types/draft'

type ScoutablePlayer = DraftPlayerSnapshot & {
  cost?: number
  canAfford?: boolean
}

const props = defineProps<{
  player: ScoutablePlayer | null
  canUserPick: boolean
  isBudgetMode: boolean
  isBusy: boolean
  readonly?: boolean
}>()

const emit = defineEmits<{
  (e: 'close'): void
  (e: 'pick', player: ScoutablePlayer): void
}>()

const { t } = useI18n()

interface ChampMeta {
  id: string
  name: string
}

const championDict = ref<Record<number, ChampMeta>>({})
const splashFallbackStep = ref<0 | 1 | 2>(0)
const customSplashFailed = ref(false)

let cachedChampDict: Record<number, ChampMeta> | null = null
let champDictPromise: Promise<Record<number, ChampMeta>> | null = null

async function loadChampionDictionary(): Promise<Record<number, ChampMeta>> {
  if (cachedChampDict) return cachedChampDict
  if (champDictPromise) return champDictPromise

  champDictPromise = (async () => {
    try {
      const verRes = await fetch('https://ddragon.leagueoflegends.com/api/versions.json')
      const versions = (await verRes.json()) as string[]
      const latest = versions[0] || '14.24.1'
      const dataRes = await fetch(
        `https://ddragon.leagueoflegends.com/cdn/${latest}/data/en_US/champion.json`,
      )
      const json = (await dataRes.json()) as {
        data: Record<string, { key: string; id: string; name: string }>
      }
      const map: Record<number, ChampMeta> = {}
      for (const entry of Object.values(json.data || {})) {
        map[Number(entry.key)] = { id: entry.id, name: entry.name }
      }
      cachedChampDict = map
      return map
    } catch {
      return {}
    }
  })()

  return champDictPromise
}

onMounted(async () => {
  championDict.value = await loadChampionDictionary()
  window.addEventListener('keydown', onKeydown)
})

onUnmounted(() => {
  window.removeEventListener('keydown', onKeydown)
})

watch(
  () => props.player,
  () => {
    splashFallbackStep.value = 0
    customSplashFailed.value = false
  },
)

function onKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && props.player) {
    emit('close')
  }
}

const parsedName = computed(() => {
  const full = props.player?.riotId || props.player?.username || ''
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
})

const stats = computed(() => props.player?.stats ?? null)

const topChampions = computed(() => (stats.value?.topChampions ?? []).slice(0, 3))

const topChampionMeta = computed(() => {
  const topId = topChampions.value[0]?.championId
  if (!topId) return null
  return {
    championId: topId,
    key: championDict.value[topId]?.id ?? null,
    name: championDict.value[topId]?.name ?? null,
  }
})

const customDraftSplashUrl = computed<string | null>(() => {
  if (customSplashFailed.value) return null
  const raw = props.player?.draftCardSkin
  if (!raw || typeof raw !== 'string') return null
  const trimmed = raw.trim()
  if (!/^[A-Za-z0-9]{2,32}_\d{1,3}$/.test(trimmed)) return null
  return `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${trimmed}.jpg`
})

const splashUrl = computed(() => {
  if (customDraftSplashUrl.value) {
    return customDraftSplashUrl.value
  }

  const meta = topChampionMeta.value
  if (!meta || splashFallbackStep.value >= 2) return null

  if (splashFallbackStep.value === 0 && meta.key) {
    return `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${meta.key}_0.jpg`
  }

  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/champion-splashes/${meta.championId}/${meta.championId}000.jpg`
})

function handleSplashError() {
  if (customDraftSplashUrl.value) {
    customSplashFailed.value = true
    return
  }
  if (splashFallbackStep.value === 0) {
    splashFallbackStep.value = 1
  } else {
    splashFallbackStep.value = 2
  }
}

const soloQueue = computed(() => stats.value?.solo ?? null)
const flexQueue = computed(() => stats.value?.flex ?? null)

const soloCrestUrl = computed(() => {
  const tier = soloQueue.value?.tier?.toLowerCase() || props.player?.tierSlug || 'unranked'
  return `/ranked/crests/${tier}.png`
})

const flexCrestUrl = computed(() => {
  const tier = flexQueue.value?.tier?.toLowerCase() || 'unranked'
  return `/ranked/crests/${tier}.png`
})

const mainRoles = computed(() => (stats.value?.mainRoles ?? []).slice(0, 2))

const rolePercentages = computed<Record<string, number>>(() => {
  const raw = (stats.value as Record<string, unknown> | null)?.rolePercentages
  return raw && typeof raw === 'object' ? (raw as Record<string, number>) : {}
})

const displayMasteryScore = computed(() => {
  const total = stats.value?.totalMasteryScore
  if (typeof total === 'number' && total > 0) return total
  return topChampions.value.reduce((acc, c) => acc + (c.masteryLevel || 0), 0)
})

const scoutUrls = computed(() => {
  const p = props.player
  if (!p) return { opgg: '#', log: '#', dpm: '#' }
  const { name, tag } = parsedName.value
  const cleanTag = tag.replace(/^#/, '') || (p.region || 'EUW').toUpperCase()
  const rawReg = (p.region || cleanTag).toLowerCase()
  const region = rawReg.startsWith('eun')
    ? 'eune'
    : rawReg.startsWith('ru')
      ? 'ru'
      : rawReg.startsWith('kr')
        ? 'kr'
        : rawReg.startsWith('na')
          ? 'na'
          : rawReg.startsWith('tr')
            ? 'tr'
            : 'euw'
  const slug = `${encodeURIComponent(name)}-${encodeURIComponent(cleanTag)}`
  const extra = (p.links ?? {}) as Record<string, string | undefined>

  return {
    opgg: extra.opgg || `https://www.op.gg/summoners/${region}/${slug}`,
    log: extra.leagueOfGraphs || `https://www.leagueofgraphs.com/summoner/${region}/${slug}`,
    dpm: extra.dpm || `https://dpm.lol/${slug}`,
  }
})

function getChampionName(championId: number): string {
  return championDict.value[championId]?.name || `Champion #${championId}`
}

function getChampionIconUrl(championId: number): string {
  return `https://raw.communitydragon.org/latest/plugins/rcp-be-lol-game-data/global/default/v1/champion-icons/${championId}.png`
}

function formatMasteryPoints(pts: number): string {
  if (pts >= 1_000_000) return `${(pts / 1_000_000).toFixed(1)}M pts`
  if (pts >= 1_000) return `${Math.round(pts / 1_000)}k pts`
  return `${pts} pts`
}

function normalizeRoleKey(role: string): string {
  const r = role.trim().toLowerCase()
  if (r === 'top') return 'top'
  if (r === 'jungle' || r === 'jg') return 'jungle'
  if (r === 'middle' || r === 'mid') return 'middle'
  if (r === 'bottom' || r === 'bot' || r === 'adc') return 'bottom'
  return 'utility'
}

function formatRoleLabel(role: string): string {
  const key = normalizeRoleKey(role)
  const map: Record<string, string> = {
    top: 'TOP',
    jungle: 'JUNGLE',
    middle: 'MID',
    bottom: 'BOT',
    utility: 'SUPPORT',
  }
  return map[key] || role.toUpperCase()
}

function formatQueueRank(
  q: { tier: string; division: string; lp: number } | null | undefined,
  fallback?: string,
): string {
  if (!q || !q.tier) return fallback || 'UNRANKED'
  const apex = ['MASTER', 'GRANDMASTER', 'CHALLENGER'].includes(q.tier.toUpperCase())
  return apex || !q.division
    ? `${q.tier.toUpperCase()} (${q.lp} LP)`
    : `${q.tier.toUpperCase()} ${q.division} (${q.lp} LP)`
}
</script>

<template>
  <Teleport to="body">
    <Transition name="lol-modal-fade">
      <div v-if="player" class="lol-dossier-backdrop" @click="emit('close')">
        <div
          class="lol-dossier-window"
          :class="`tier-accent-${player.tierSlug}`"
          @click.stop
        >
          <!-- Полноразмерный фоновый сплэш-арт мейн-чемпиона -->
          <img
            v-if="splashUrl"
            :key="splashUrl"
            :src="splashUrl"
            alt=""
            class="dossier-splash-bg"
            aria-hidden="true"
            decoding="async"
            @error="handleSplashError"
          />
          <div class="dossier-splash-vignette" aria-hidden="true"></div>

          <!-- Кнопка закрытия -->
          <button
            type="button"
            class="dossier-close-btn"
            :aria-label="t('draft.scout.close')"
            @click="emit('close')"
          >
            ✕
          </button>

          <!-- Основной каркас: левая панель профиля + правая панорама -->
          <div class="dossier-body">
            <!-- ЛЕВАЯ КОЛОНКА -->
            <aside class="dossier-left-banner">
              <div class="banner-level-badge">
                <span class="lvl-crown">◈</span>
                <span>LVL {{ stats?.summonerLevel || '—' }}</span>
              </div>

              <div class="banner-avatar-wrap">
                <RankedAvatar
                  mode="winged"
                  :avatar-url="player.avatarUrl"
                  :username="player.username"
                  :tier-slug="player.tierSlug"
                  :lol-rank="player.lolRank"
                  :size="114"
                />
              </div>

              <div class="banner-identity">
                <h3 class="banner-nick" :title="player.riotId || player.username">
                  {{ parsedName.name }}
                </h3>
                <div class="banner-tag-row">
                  <span v-if="parsedName.tag" class="banner-tag">{{ parsedName.tag }}</span>
                  <span v-if="player.region" class="banner-region">{{ player.region.toUpperCase().replace(/^EUN1$/, 'EUNE').replace(/^([A-Z]+)1$/, '$1') }}</span>
                </div>

                <div class="banner-rank-title" :class="`r-${player.tierSlug}`">
                  {{ player.lolRank.split(' [')[0] }}
                </div>

                <div class="banner-pills">
                  <span v-if="isBudgetMode && typeof player.cost === 'number'" class="cost-pill">
                    {{ player.cost }} pts
                  </span>
                  <span v-if="stats?.hotStreak" class="streak-pill">🔥 Hot Streak</span>
                </div>
              </div>

              <!-- Твинки (если привязаны) -->
              <div v-if="player.secondaryAccounts?.length" class="banner-alts">
                <div class="banner-alts-lbl">{{ t('draft.scout.alts', { count: player.secondaryAccounts.length }) }}</div>
                <div
                  v-for="alt in player.secondaryAccounts.slice(0, 3)"
                  :key="alt.riotId"
                  class="banner-alt-chip"
                  :title="`${alt.riotId} — ${alt.lolRank}`"
                >
                  <span class="alt-n">{{ alt.riotId.split('#')[0] }}</span>
                  <span class="alt-r">{{ alt.lolRank.split(' (')[0] }}</span>
                </div>
              </div>
            </aside>

            <!-- ПРАВАЯ СЦЕНА -->
            <div class="dossier-right-stage">
              <!-- Верхняя видовая полоса над сплэш-артом -->
              <div class="stage-hero-header">
                <div v-if="topChampionMeta?.name" class="featured-splash-tag">
                  <span class="fst-dot"></span>
                  <span>{{ t('draft.scout.mainChampion') }} • {{ topChampionMeta.name.toUpperCase() }}</span>
                </div>
              </div>

              <!-- Нижний кластер данных поверх градиента -->
              <div class="stage-content-stack">
                <!-- Блок 1: Высшее мастерство чемпионов + Основные роли -->
                <div class="dossier-top-panels">
                  <section class="hex-panel mastery-panel">
                    <div class="hex-panel-title">{{ t('draft.scout.highestMastery') }}</div>

                    <div v-if="topChampions.length" class="mastery-trio">
                      <div
                        v-for="(champ, idx) in topChampions"
                        :key="champ.championId"
                        class="mastery-champ-col"
                        :class="{ featured: idx === 0 }"
                      >
                        <div class="champ-medallion">
                          <img
                            :src="getChampionIconUrl(champ.championId)"
                            :alt="getChampionName(champ.championId)"
                            class="champ-portrait"
                          />
                          <span class="mastery-lvl-badge">M{{ champ.masteryLevel }}</span>
                        </div>

                        <div class="champ-name">{{ getChampionName(champ.championId) }}</div>
                        <div class="champ-sub">{{ t('draft.scout.masteryLevel', { level: champ.masteryLevel }) }}</div>
                        <div class="champ-pts">{{ formatMasteryPoints(champ.masteryPoints) }}</div>
                      </div>
                    </div>
                    <div v-else class="hex-empty">{{ t('draft.scout.noMasteryData') }}</div>
                  </section>

                  <section class="hex-panel roles-panel">
                    <div class="hex-panel-title">{{ t('draft.scout.mainRolesAndForm') }}</div>

                    <div v-if="mainRoles.length" class="roles-showcase">
                      <div v-for="role in mainRoles" :key="role" class="role-emblem-item">
                        <div class="role-icon-circle">
                          <img
                            :src="`/ranked/roles/${normalizeRoleKey(role)}.png`"
                            :alt="role"
                            class="role-png"
                          />
                        </div>
                        <div class="role-title">{{ formatRoleLabel(role) }}</div>
                        <div v-if="rolePercentages[role]" class="role-pct">
                          {{ t('draft.scout.gamesPercent', { pct: rolePercentages[role] }) }}
                        </div>
                      </div>
                    </div>
                    <div v-else class="hex-empty">{{ t('draft.scout.noRoles') }}</div>

                    <div v-if="stats?.recentKda || stats?.sampleGames" class="form-strip">
                      <div v-if="stats?.recentKda" class="form-stat">
                        <span class="fs-val">{{ stats.recentKda }}</span>
                        <span class="fs-lbl">AVG KDA</span>
                      </div>
                      <div v-if="stats?.sampleGames" class="form-stat">
                        <span class="fs-val">{{ stats.sampleGames }}</span>
                        <span class="fs-lbl">{{ t('draft.scout.recentGames') }}</span>
                      </div>
                    </div>
                  </section>
                </div>

                <!-- Блок 2: Ряд эмблем (Solo/Duo, Flex 5v5, Mastery Score) -->
                <section class="emblems-shelf">
                  <div class="emblem-slot">
                    <div class="emblem-head">RANKED SOLO/DUO</div>
                    <div class="emblem-sub">
                      {{ formatQueueRank(soloQueue, player.lolRank.split(' [')[0]) }}
                    </div>
                    <img :src="soloCrestUrl" alt="" class="emblem-crest" />
                    <div class="emblem-foot">
                      <template v-if="soloQueue && soloQueue.games > 0">
                        {{ soloQueue.winrate }}% WR · {{ soloQueue.wins }}W {{ soloQueue.losses }}L
                      </template>
                      <template v-else>—</template>
                    </div>
                  </div>

                  <div class="emblem-slot">
                    <div class="emblem-head">FLEX 5V5</div>
                    <div class="emblem-sub">{{ formatQueueRank(flexQueue, 'UNRANKED') }}</div>
                    <img :src="flexCrestUrl" alt="" class="emblem-crest" />
                    <div class="emblem-foot">
                      <template v-if="flexQueue && flexQueue.games > 0">
                        {{ flexQueue.winrate }}% WR · {{ flexQueue.wins }}W {{ flexQueue.losses }}L
                      </template>
                      <template v-else>{{ t('draft.scout.unranked') }}</template>
                    </div>
                  </div>

                  <div class="emblem-slot">
                    <div class="emblem-head">MASTERY SCORE</div>
                    <div class="emblem-big-num">{{ displayMasteryScore || '—' }}</div>
                    <div class="mastery-emblem-crest">
                      <template v-if="topChampions[0]">
                        <div class="mastery-crest-wings" aria-hidden="true"></div>
                        <div class="mastery-crest-ring">
                          <img
                            :src="getChampionIconUrl(topChampions[0].championId)"
                            :alt="getChampionName(topChampions[0].championId)"
                            class="mastery-crest-avatar"
                          />
                        </div>
                        <span class="mastery-crest-gem" aria-hidden="true">◆</span>
                      </template>
                      <span v-else class="hex-gem">◆</span>
                    </div>
                  </div>
                </section>

                <!-- Футер окна: ссылки OP.GG / LoG / DPM.LOL + кнопка Взять в команду -->
                <footer class="dossier-actions-bar">
                  <div class="external-scouts">
                    <a
                      :href="scoutUrls.opgg"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="scout-link-btn"
                    >
                      <span>OP.GG</span>
                      <span class="arr">↗</span>
                    </a>
                    <a
                      :href="scoutUrls.log"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="scout-link-btn"
                    >
                      <span>League of Graphs</span>
                      <span class="arr">↗</span>
                    </a>
                    <a
                      :href="scoutUrls.dpm"
                      target="_blank"
                      rel="noopener noreferrer"
                      class="scout-link-btn"
                    >
                      <span>DPM.LOL</span>
                      <span class="arr">↗</span>
                    </a>
                  </div>

                  <div v-if="!readonly" class="draft-cta-wrap">
                    <button
                      v-if="canUserPick && player.canAfford"
                      type="button"
                      class="dossier-pick-btn"
                      :disabled="isBusy"
                      @click="emit('pick', player)"
                    >
                      {{ t('draft.scout.pickPlayer') }}
                      <template v-if="isBudgetMode && typeof player.cost === 'number'">
                        ({{ player.cost }} pts)
                      </template>
                    </button>
                    <span
                      v-else-if="isBudgetMode && player.canAfford === false"
                      class="dossier-hint warn"
                    >
                      {{ t('draft.scout.insufficientBudget', { cost: player.cost }) }}
                    </span>
                    <span v-else class="dossier-hint">{{ t('draft.scout.awaitingTurn') }}</span>
                  </div>
                </footer>
              </div>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.lol-dossier-backdrop {
  position: fixed;
  inset: 0;
  z-index: 130;
  background: rgba(4, 4, 9, 0.82);
  backdrop-filter: blur(10px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px;
}

.lol-dossier-window {
  position: relative;
  width: 100%;
  max-width: 1020px;
  min-height: 560px;
  border-radius: 18px;
  overflow: hidden;
  background: linear-gradient(145deg, #101320 0%, #090a12 100%);
  border: 1px solid rgba(200, 170, 110, 0.42);
  box-shadow:
    0 32px 90px rgba(0, 0, 0, 0.88),
    inset 0 0 0 1px rgba(255, 255, 255, 0.06);
  color: #f0e6d2;
}

.dossier-splash-bg {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: 62% 18%;
  opacity: 0.62;
  filter: saturate(1.12) contrast(1.06);
  pointer-events: none;
  transition: opacity 0.35s ease;
}

.dossier-splash-vignette {
  position: absolute;
  inset: 0;
  background:
    linear-gradient(
      90deg,
      rgba(8, 10, 18, 0.94) 0%,
      rgba(9, 11, 20, 0.62) 34%,
      rgba(9, 11, 20, 0.22) 68%,
      rgba(8, 10, 18, 0.55) 100%
    ),
    linear-gradient(
      180deg,
      rgba(8, 10, 18, 0.22) 0%,
      rgba(8, 10, 18, 0.38) 38%,
      rgba(7, 8, 15, 0.92) 74%,
      rgba(6, 7, 13, 0.98) 100%
    );
  pointer-events: none;
}

.dossier-close-btn {
  position: absolute;
  top: 16px;
  right: 16px;
  z-index: 10;
  width: 34px;
  height: 34px;
  border-radius: 50%;
  background: rgba(10, 12, 22, 0.82);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(200, 170, 110, 0.4);
  color: #c8aa6e;
  font-size: 14px;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  transition: all 0.16s ease;
}

.dossier-close-btn:hover {
  background: rgba(200, 170, 110, 0.22);
  color: #fff;
}

.dossier-body {
  position: relative;
  z-index: 2;
  display: grid;
  grid-template-columns: 255px minmax(0, 1fr);
  min-height: 560px;
}

/* Левая колонка профиля */
.dossier-left-banner {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 26px 18px;
  background: linear-gradient(180deg, rgba(13, 16, 30, 0.86) 0%, rgba(8, 10, 19, 0.9) 100%);
  backdrop-filter: blur(10px);
  border-right: 1px solid rgba(200, 170, 110, 0.26);
  text-align: center;
}

.banner-level-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 13px;
  border-radius: 999px;
  background: rgba(200, 170, 110, 0.14);
  border: 1px solid rgba(200, 170, 110, 0.38);
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.1em;
  color: #f0e6d2;
}

.lvl-crown {
  color: #c8aa6e;
}

.banner-avatar-wrap {
  margin: 18px 0 10px;
}

.banner-identity {
  width: 100%;
}

.banner-nick {
  font-size: 21px;
  font-weight: 700;
  color: #f5efe2;
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.banner-tag-row {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  margin-top: 3px;
  font-size: 12.5px;
  color: #a6a0b5;
}

.banner-region {
  font-size: 10px;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.08);
  color: #c8aa6e;
}

.banner-rank-title {
  margin-top: 10px;
  font-size: 14px;
  font-weight: 800;
  letter-spacing: 0.03em;
}

.r-challenger { color: #38bdf8; }
.r-grandmaster { color: #f87171; }
.r-master { color: #c084fc; }
.r-diamond { color: #60a5fa; }
.r-emerald { color: #34d399; }
.r-platinum { color: #2dd4bf; }
.r-gold { color: #fbbf24; }

.banner-pills {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 6px;
  margin-top: 10px;
}

.cost-pill {
  font-size: 11.5px;
  font-weight: 800;
  padding: 3px 10px;
  border-radius: 6px;
  background: rgba(200, 170, 110, 0.16);
  border: 1px solid rgba(200, 170, 110, 0.42);
  color: #f5e6cf;
}

.streak-pill {
  font-size: 11px;
  font-weight: 700;
  padding: 3px 9px;
  border-radius: 6px;
  background: rgba(249, 115, 22, 0.18);
  border: 1px solid rgba(249, 115, 22, 0.4);
  color: #fdba74;
}

.banner-alts {
  width: 100%;
  margin-top: 18px;
  padding-top: 12px;
  border-top: 1px solid rgba(255, 255, 255, 0.09);
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.banner-alts-lbl {
  font-size: 9.5px;
  font-weight: 700;
  letter-spacing: 0.1em;
  text-transform: uppercase;
  color: #8b849b;
}

.banner-alt-chip {
  display: flex;
  justify-content: space-between;
  gap: 6px;
  font-size: 11.5px;
  padding: 4px 8px;
  border-radius: 6px;
  background: rgba(255, 255, 255, 0.045);
}

.alt-n {
  color: #e5dec9;
  font-weight: 600;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.alt-r {
  color: var(--text-muted);
  flex-shrink: 0;
}

/* Правая сцена */
.dossier-right-stage {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding: 18px 26px 20px;
  gap: 14px;
}

.stage-hero-header {
  min-height: 76px;
  display: flex;
  align-items: flex-start;
  justify-content: flex-start;
  padding-right: 42px;
}

.featured-splash-tag {
  display: inline-flex;
  align-items: center;
  gap: 7px;
  padding: 5px 11px;
  border-radius: 999px;
  background: rgba(10, 12, 22, 0.72);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(200, 170, 110, 0.34);
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: #e6d3a7;
}

.fst-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #c8aa6e;
  box-shadow: 0 0 8px #c8aa6e;
}

.stage-content-stack {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.dossier-top-panels {
  display: grid;
  grid-template-columns: 1.45fr 1fr;
  gap: 14px;
}

.hex-panel {
  background: rgba(11, 13, 23, 0.76);
  border: 1px solid rgba(200, 170, 110, 0.25);
  border-radius: 12px;
  padding: 14px 16px 13px;
  backdrop-filter: blur(10px);
}

.hex-panel-title {
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  text-align: center;
  color: #c8aa6e;
  margin-bottom: 12px;
}

.mastery-trio {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px;
  align-items: end;
}

.mastery-champ-col {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.champ-medallion {
  position: relative;
  width: 56px;
  height: 56px;
  border-radius: 50%;
  padding: 2px;
  background: linear-gradient(180deg, #c8aa6e 0%, #785a28 100%);
  box-shadow: 0 6px 16px rgba(0, 0, 0, 0.55);
}

.mastery-champ-col.featured .champ-medallion {
  width: 68px;
  height: 68px;
  background: linear-gradient(180deg, #f0e6d2 0%, #c8aa6e 50%, #785a28 100%);
}

.champ-portrait {
  width: 100%;
  height: 100%;
  border-radius: 50%;
  object-fit: cover;
  display: block;
}

.mastery-lvl-badge {
  position: absolute;
  bottom: -6px;
  left: 50%;
  transform: translateX(-50%);
  padding: 1px 7px;
  border-radius: 999px;
  background: #141726;
  border: 1px solid #c8aa6e;
  color: #f0e6d2;
  font-size: 9.5px;
  font-weight: 800;
  white-space: nowrap;
}

.champ-name {
  margin-top: 10px;
  font-size: 12px;
  font-weight: 800;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #f5efe2;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  max-width: 100%;
}

.champ-sub {
  font-size: 10.5px;
  color: #b7b1c6;
  margin-top: 1px;
}

.champ-pts {
  font-size: 10.5px;
  font-weight: 700;
  color: #c8aa6e;
}

/* Правая мини-панель ролей */
.roles-showcase {
  display: flex;
  justify-content: center;
  gap: 20px;
}

.role-emblem-item {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.role-icon-circle {
  width: 50px;
  height: 50px;
  border-radius: 50%;
  background: rgba(200, 170, 110, 0.12);
  border: 1px solid rgba(200, 170, 110, 0.38);
  display: flex;
  align-items: center;
  justify-content: center;
}

.role-png {
  width: 28px;
  height: 28px;
  object-fit: contain;
}

.role-title {
  margin-top: 7px;
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.06em;
  color: #f5efe2;
}

.role-pct {
  font-size: 10.5px;
  color: #c8aa6e;
}

.form-strip {
  display: flex;
  justify-content: center;
  gap: 22px;
  margin-top: 12px;
  padding-top: 9px;
  border-top: 1px solid rgba(255, 255, 255, 0.08);
}

.form-stat {
  display: flex;
  flex-direction: column;
  align-items: center;
}

.fs-val {
  font-size: 15px;
  font-weight: 800;
  color: #f5efe2;
}

.fs-lbl {
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.1em;
  color: var(--text-muted);
}

.hex-empty {
  padding: 26px 8px;
  text-align: center;
  font-size: 11.5px;
  color: var(--text-muted);
}

/* Нижняя полка эмблем (Solo / Flex / Mastery) */
.emblems-shelf {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
  padding: 6px 6px 2px;
  text-shadow: 0 2px 10px rgba(0, 0, 0, 0.85);
}

.emblem-slot {
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.emblem-head {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: 0.12em;
  color: #c8aa6e;
}

.emblem-sub {
  font-size: 11.5px;
  font-weight: 700;
  color: #f5efe2;
  margin-top: 2px;
}

.emblem-big-num {
  font-size: 21px;
  font-weight: 800;
  color: #f5efe2;
  line-height: 1.1;
  margin-top: 2px;
}

.emblem-crest {
  width: 82px;
  height: 82px;
  object-fit: contain;
  margin: 4px 0;
  filter: drop-shadow(0 6px 14px rgba(0, 0, 0, 0.65));
}

.mastery-emblem-crest {
  position: relative;
  width: 82px;
  height: 82px;
  margin: 4px 0;
  display: flex;
  align-items: center;
  justify-content: center;
}

.mastery-crest-wings {
  position: absolute;
  inset: 14px 4px 10px;
  border-radius: 10px 10px 26px 26px;
  background: linear-gradient(180deg, rgba(139, 92, 246, 0.28) 0%, rgba(120, 90, 40, 0.42) 100%);
  border: 1px solid rgba(200, 170, 110, 0.45);
  box-shadow: 0 6px 16px rgba(0, 0, 0, 0.6);
  pointer-events: none;
}

.mastery-crest-ring {
  position: relative;
  z-index: 2;
  width: 54px;
  height: 54px;
  border-radius: 50%;
  padding: 2.5px;
  background: linear-gradient(180deg, #f0e6d2 0%, #c8aa6e 50%, #785a28 100%);
  box-shadow:
    0 0 16px rgba(200, 170, 110, 0.32),
    0 4px 12px rgba(0, 0, 0, 0.7);
}

.mastery-crest-avatar {
  width: 100%;
  height: 100%;
  border-radius: 50%;
  object-fit: cover;
  display: block;
}

.mastery-crest-gem {
  position: absolute;
  bottom: 4px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 3;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #141726;
  border: 1.5px solid #c8aa6e;
  color: #e9d5ff;
  font-size: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  box-shadow: 0 2px 6px rgba(0, 0, 0, 0.75);
}

.hex-gem {
  font-size: 36px;
  color: #c8aa6e;
  text-shadow: 0 0 18px rgba(200, 170, 110, 0.55);
}

.emblem-foot {
  font-size: 11px;
  color: #b7b1c6;
}

/* Нижний бар ссылок и действия */
.dossier-actions-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding-top: 12px;
  border-top: 1px solid rgba(200, 170, 110, 0.24);
}

.external-scouts {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.scout-link-btn {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 8px 13px;
  border-radius: 8px;
  background: rgba(255, 255, 255, 0.06);
  border: 1px solid rgba(200, 170, 110, 0.3);
  color: #f0e6d2;
  text-decoration: none;
  font-size: 12px;
  font-weight: 700;
  transition: all 0.15s ease;
}

.scout-link-btn:hover {
  background: rgba(200, 170, 110, 0.18);
  border-color: #c8aa6e;
  color: #fff;
}

.scout-link-btn .arr {
  color: #c8aa6e;
}

.dossier-pick-btn {
  padding: 10px 20px;
  border-radius: 9px;
  border: 1px solid rgba(251, 113, 133, 0.7);
  background: linear-gradient(135deg, var(--accent-primary) 0%, var(--accent-primary-deep) 100%);
  color: #fff;
  font-size: 13px;
  font-weight: 800;
  letter-spacing: 0.04em;
  cursor: pointer;
  transition: all 0.16s ease;
}

.dossier-pick-btn:hover:not(:disabled) {
  filter: brightness(1.08);
  transform: translateY(-1px);
}

.dossier-hint {
  font-size: 12px;
  color: var(--text-muted);
}

.dossier-hint.warn {
  color: #fda4af;
}

.lol-modal-fade-enter-active,
.lol-modal-fade-leave-active {
  transition: opacity 0.18s ease;
}

.lol-modal-fade-enter-from,
.lol-modal-fade-leave-to {
  opacity: 0;
}

/* mobile-responsive: scrollable dossier modal */
@media (max-width: 860px) {
  .lol-dossier-backdrop {
    padding: 12px;
  }
  .lol-dossier-window {
    display: flex;
    flex-direction: column;
    min-height: 0;
    max-height: calc(100vh - 24px);
    max-height: calc(100dvh - 24px);
  }
  .dossier-close-btn {
    top: 12px;
    right: 12px;
  }
  .dossier-body {
    flex: 1 1 auto;
    min-height: 0;
    overflow-y: auto;
    overflow-x: hidden;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior: contain;
    grid-template-columns: 1fr;
  }
  .dossier-left-banner {
    border-right: 0;
    border-bottom: 1px solid rgba(200, 170, 110, 0.25);
  }
  .stage-hero-header {
    min-height: 0;
    padding-right: 0;
  }
  .dossier-top-panels {
    grid-template-columns: 1fr;
  }
}

/* mobile-responsive: scout layout & emblems */
@media (max-width: 680px) {
  .dossier-left-banner {
    padding: 20px 16px 16px;
  }

  .banner-avatar-wrap {
    margin: 12px 0 8px;
  }

  .dossier-right-stage {
    padding: 14px 14px 18px;
    gap: 12px;
  }

  .emblems-shelf {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px 10px;
    padding: 6px 2px 2px;
  }

  .emblem-slot {
    justify-content: flex-start;
  }

  .emblem-head {
    min-height: 20px;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    line-height: 1.2;
  }

  .emblem-sub,
  .emblem-big-num {
    min-height: 24px;
    display: flex;
    align-items: center;
    justify-content: center;
    line-height: 1.2;
  }

  .emblem-crest,
  .mastery-emblem-crest {
    margin-top: 6px;
  }

  .emblems-shelf > .emblem-slot:last-child {
    grid-column: 1 / -1;
    padding-top: 4px;
  }

  .emblems-shelf > .emblem-slot:last-child .emblem-head {
    min-height: 0;
  }

  .dossier-actions-bar {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }

  .external-scouts {
    width: 100%;
    gap: 6px;
  }

  .scout-link-btn {
    flex: 1 1 auto;
    justify-content: center;
    padding: 8px 10px;
    font-size: 11.5px;
    white-space: nowrap;
  }

  .draft-cta-wrap {
    width: 100%;
    text-align: center;
  }

  .dossier-pick-btn {
    width: 100%;
    justify-content: center;
  }
}

/* mobile-responsive: scout modal GPU perf */
@media (max-width: 860px) {
  .lol-dossier-backdrop {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(4, 4, 9, 0.92);
  }

  .lol-dossier-window {
    box-shadow:
      0 12px 32px rgba(0, 0, 0, 0.72),
      inset 0 0 0 1px rgba(255, 255, 255, 0.06);
    contain: layout paint;
  }

  .dossier-splash-bg {
    filter: none;
    transform: translateZ(0);
  }

  .dossier-left-banner {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: linear-gradient(180deg, rgba(11, 14, 26, 0.92) 0%, rgba(8, 10, 19, 0.96) 100%);
  }

  .dossier-close-btn {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(10, 12, 22, 0.94);
  }

  .emblem-crest {
    filter: none;
  }

  /* mobile-responsive: scout panels blur off */
  .featured-splash-tag {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(10, 12, 22, 0.9);
  }

  .hex-panel {
    backdrop-filter: none;
    -webkit-backdrop-filter: none;
    background: rgba(11, 13, 23, 0.9);
  }
}
</style>
