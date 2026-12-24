<script setup lang="ts">
import { ref, computed, watch, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from '@/components/ranked/RankedAvatar.vue'
import { loadChampionCatalog, type ChampionCatalogData } from '@/utils/championCatalog'
import { extractPlayerRoles, getRoleIconUrl, type CanonicalRole } from '@/utils/lolRoles'
import type { TimelinePick } from '@/types/draft'

const props = withDefaults(
  defineProps<{
    picks: TimelinePick[]
    poolOpen?: boolean
  }>(),
  {
    poolOpen: true,
  },
)

const emit = defineEmits<{
  (e: 'new-pick'): void
}>()

const { t, locale } = useI18n()

const catalog = ref<ChampionCatalogData | null>(null)
const failedArtUrls = ref<Record<string, boolean>>({})
const activeSplash = ref<TimelinePick | null>(null)
const lastSeenPickId = ref<number | null>(null)
const hasInitialized = ref(false)
let hideTimer: number | null = null

onMounted(() => {
  void loadChampionCatalog(locale.value === 'ru' ? 'ru' : 'en').then((data) => {
    catalog.value = data
  })
})

const championByKey = computed<Record<number, ChampionCatalogData['champions'][number]>>(() => {
  const map: Record<number, ChampionCatalogData['champions'][number]> = {}
  if (!catalog.value) return map
  for (const champ of catalog.value.champions) {
    map[champ.key] = champ
  }
  return map
})

const pickedPlayer = computed(() => activeSplash.value?.pickedPlayer ?? null)

const parsedName = computed(() => {
  const full = pickedPlayer.value?.riotId || pickedPlayer.value?.username || ''
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
})

const primaryRole = computed<CanonicalRole | null>(() => {
  const roles = extractPlayerRoles(pickedPlayer.value?.stats?.mainRoles)
  return roles[0] ?? null
})

const topChampions = computed(() => {
  const raw = pickedPlayer.value?.stats?.topChampions
  if (!Array.isArray(raw) || raw.length === 0) return []
  const list: { key: number; name: string; iconUrl: string }[] = []
  for (const entry of raw.slice(0, 3)) {
    const meta = championByKey.value[entry.championId]
    if (meta) {
      list.push({
        key: meta.key,
        name: meta.name,
        iconUrl: meta.iconUrl,
      })
    }
  }
  return list
})

const backdropSplashUrl = computed<string | null>(() => {
  const p = pickedPlayer.value
  if (!p) return null

  if (p.draftCardSkin && /^[A-Za-z0-9]{2,32}_\d{1,3}$/.test(p.draftCardSkin.trim())) {
    const skinUrl = `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${p.draftCardSkin.trim()}.jpg`
    if (!failedArtUrls.value[skinUrl]) {
      return skinUrl
    }
  }

  const topId = p.stats?.topChampions?.[0]?.championId
  if (typeof topId === 'number' && topId > 0) {
    const splashUrl = championByKey.value[topId]?.splashUrl
    if (splashUrl && !failedArtUrls.value[splashUrl]) {
      return splashUrl
    }
  }

  return null
})

function handleArtError(url: string | null) {
  if (!url) return
  failedArtUrls.value = { ...failedArtUrls.value, [url]: true }
}

watch(
  () => props.picks,
  (newPicks) => {
    const completed = newPicks.filter((p) => p.pickedPlayer !== null)
    const latest = completed.length > 0 ? completed[completed.length - 1] : null

    if (!hasInitialized.value) {
      hasInitialized.value = true
      lastSeenPickId.value = latest ? latest.id : null
      return
    }

    if (latest && latest.id !== lastSeenPickId.value) {
      lastSeenPickId.value = latest.id
      activeSplash.value = latest
      emit('new-pick')

      if (hideTimer !== null) window.clearTimeout(hideTimer)
      hideTimer = window.setTimeout(() => {
        activeSplash.value = null
      }, 3000)
    }
  },
  { deep: true, immediate: true },
)

function dismiss() {
  activeSplash.value = null
  if (hideTimer !== null) window.clearTimeout(hideTimer)
}
</script>

<template>
  <Transition name="broadcast-bar">
    <div
      v-if="activeSplash && pickedPlayer"
      class="broadcast-dock"
      :class="{ 'with-pool': poolOpen }"
    >
      <div
        class="broadcast-pill"
        :class="`tier-${pickedPlayer.tierSlug || 'unranked'}`"
        role="status"
        @click="dismiss"
      >
        <div v-if="backdropSplashUrl" class="pill-art-layer" aria-hidden="true">
          <img
            :src="backdropSplashUrl"
            alt=""
            class="pill-art-img"
            @error="handleArtError(backdropSplashUrl)"
          />
          <div class="pill-art-vignette"></div>
        </div>

        <div class="pill-avatar">
          <RankedAvatar
            mode="winged"
            :avatar-url="pickedPlayer.avatarUrl"
            :username="pickedPlayer.username"
            :tier-slug="pickedPlayer.tierSlug"
            :lol-rank="pickedPlayer.lolRank"
            :size="50"
          />
        </div>

        <div class="pill-body">
          <div class="pill-top">
            <span class="pill-kicker">
              {{
                t('draft.splash.kicker', {
                  pick: activeSplash.pickNumber,
                  round: activeSplash.roundNumber,
                })
              }}
            </span>
            <span class="pill-sep">·</span>
            <span class="pill-team">
              {{ t('draft.splash.pickingTeam', { team: activeSplash.teamName }) }}
            </span>
          </div>

          <div class="pill-main">
            <span class="pill-nick">{{ parsedName.name }}</span>
            <span v-if="parsedName.tag" class="pill-tag">{{ parsedName.tag }}</span>
            <span class="pill-rank" :class="`r-${pickedPlayer.tierSlug || 'unranked'}`">
              {{ pickedPlayer.lolRank.split(' (')[0] }}
            </span>

            <span v-if="primaryRole" class="pill-lane">
              <img :src="getRoleIconUrl(primaryRole)" :alt="primaryRole" class="pill-lane-ico" />
              <span>{{ t(`draft.pool.roles.${primaryRole}`) }}</span>
            </span>

            <span v-if="topChampions.length > 0" class="pill-champs">
              <img
                v-for="champ in topChampions"
                :key="champ.key"
                :src="champ.iconUrl"
                :alt="champ.name"
                :title="champ.name"
                class="pill-champ-ico"
              />
            </span>
          </div>
        </div>

        <div v-if="pickedPlayer.cost > 0" class="pill-cost">
          {{ t('draft.team.pts', { count: pickedPlayer.cost }) }}
        </div>

        <div class="pill-timer" aria-hidden="true"></div>
      </div>
    </div>
  </Transition>
</template>

<style scoped>
.broadcast-dock {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 20px;
  z-index: 90;
  pointer-events: none;
  display: flex;
  justify-content: center;
  padding: 0 24px;
  transition: right 0.25s ease;
}

.broadcast-dock.with-pool {
  right: clamp(360px, 24vw, 420px);
}

@media (max-width: 1024px) {
  .broadcast-dock,
  .broadcast-dock.with-pool {
    right: 0;
    bottom: 14px;
  }
}

.broadcast-pill {
  --tier-accent: rgba(var(--accent-secondary-rgb), 0.56);
  --tier-glow: rgba(var(--accent-primary-rgb), 0.24);

  position: relative;
  overflow: hidden;
  pointer-events: auto;
  cursor: pointer;
  display: flex;
  align-items: center;
  gap: 15px;
  max-width: min(660px, 94vw);
  padding: 11px 20px 13px 16px;
  border-radius: 14px;
  background: linear-gradient(135deg, rgba(19, 16, 31, 0.96) 0%, rgba(11, 10, 18, 0.98) 100%);
  border: 1px solid var(--tier-accent);
  box-shadow:
    0 0 32px var(--tier-glow),
    0 16px 40px rgba(0, 0, 0, 0.85);
  backdrop-filter: blur(10px);
}

.tier-challenger { --tier-accent: rgba(56, 189, 248, 0.65); --tier-glow: rgba(56, 189, 248, 0.24); }
.tier-grandmaster { --tier-accent: rgba(248, 113, 113, 0.65); --tier-glow: rgba(239, 68, 68, 0.24); }
.tier-master { --tier-accent: rgba(192, 132, 252, 0.65); --tier-glow: rgba(192, 132, 252, 0.26); }
.tier-diamond { --tier-accent: rgba(96, 165, 250, 0.6); --tier-glow: rgba(96, 165, 250, 0.22); }
.tier-emerald { --tier-accent: rgba(52, 211, 153, 0.6); --tier-glow: rgba(52, 211, 153, 0.2); }
.tier-platinum { --tier-accent: rgba(45, 212, 191, 0.55); --tier-glow: rgba(45, 212, 191, 0.18); }
.tier-gold { --tier-accent: rgba(251, 191, 36, 0.58); --tier-glow: rgba(251, 191, 36, 0.2); }

.pill-art-layer {
  position: absolute;
  inset: 0;
  z-index: 0;
  pointer-events: none;
}

.pill-art-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center 24%;
  opacity: 0.3;
  filter: saturate(1.1) contrast(1.05);
}

.pill-art-vignette {
  position: absolute;
  inset: 0;
  background: linear-gradient(
    90deg,
    rgba(13, 11, 22, 0.94) 0%,
    rgba(13, 11, 22, 0.72) 55%,
    rgba(13, 11, 22, 0.92) 100%
  );
}

.pill-avatar,
.pill-body,
.pill-cost {
  position: relative;
  z-index: 2;
}

.pill-avatar {
  flex-shrink: 0;
  margin: -6px -2px;
}

.pill-body {
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 3px;
}

.pill-top {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 10.5px;
  font-weight: 800;
  letter-spacing: 0.12em;
  text-transform: uppercase;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.pill-kicker {
  color: #fb7185;
}

.pill-sep {
  opacity: 0.35;
  color: var(--text-muted);
}

.pill-team {
  color: #e6d5bc;
}

.pill-main {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.pill-nick {
  font-size: 15.5px;
  font-weight: 700;
  color: #fff;
  text-shadow: 0 1px 6px rgba(0, 0, 0, 0.85);
}

.pill-tag {
  font-size: 11.5px;
  color: #8b849b;
  margin-left: -3px;
}

.pill-rank {
  font-size: 12px;
  font-weight: 700;
  padding-left: 2px;
}

.r-challenger { color: #38bdf8; }
.r-grandmaster { color: #f87171; }
.r-master { color: #c084fc; }
.r-diamond { color: #60a5fa; }
.r-emerald { color: #34d399; }
.r-platinum { color: #2dd4bf; }
.r-gold { color: #fbbf24; }

.pill-lane {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 10.5px;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.08);
  border: 1px solid rgba(255, 255, 255, 0.12);
  color: #e6e0f0;
}

.pill-lane-ico {
  width: 12px;
  height: 12px;
  object-fit: contain;
}

.pill-champs {
  display: inline-flex;
  align-items: center;
  gap: 3px;
}

.pill-champ-ico {
  width: 19px;
  height: 19px;
  border-radius: 50%;
  object-fit: cover;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  background: #0d0c14;
}

.pill-cost {
  flex-shrink: 0;
  font-size: 11px;
  font-weight: 800;
  padding: 4px 10px;
  border-radius: 6px;
  background: rgba(var(--accent-primary-rgb), 0.26);
  border: 1px solid rgba(251, 113, 133, 0.48);
  color: #ffe4e6;
}

.pill-timer {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 2px;
  z-index: 3;
  background: linear-gradient(90deg, var(--accent-primary), var(--accent-secondary));
  transform-origin: left center;
  animation: pill-countdown 3s linear forwards;
}

@keyframes pill-countdown {
  from { transform: scaleX(1); }
  to { transform: scaleX(0); }
}

.broadcast-bar-enter-active {
  transition: all 0.28s cubic-bezier(0.16, 1, 0.3, 1);
}
.broadcast-bar-leave-active {
  transition: all 0.22s ease-in;
}
.broadcast-bar-enter-from,
.broadcast-bar-leave-to {
  opacity: 0;
  transform: translateY(18px) scale(0.97);
}

/* mobile-responsive: pick splash toast */
@media (max-width: 680px) {
  .broadcast-dock,
  .broadcast-dock.with-pool {
    padding: 0 12px;
    bottom: 12px;
  }

  .broadcast-pill {
    width: 100%;
    max-width: 100%;
    gap: 10px;
    padding: 10px 12px 12px;
    box-sizing: border-box;
  }

  .pill-body {
    flex: 1;
  }

  .pill-top {
    flex-wrap: wrap;
    white-space: normal;
    overflow: visible;
    gap: 2px 6px;
    font-size: 9.5px;
    letter-spacing: 0.08em;
    line-height: 1.3;
  }

  .pill-sep {
    display: none;
  }

  .pill-team {
    flex: 0 0 100%;
    overflow-wrap: anywhere;
  }

  .pill-main {
    gap: 4px 6px;
  }

  .pill-nick {
    font-size: 14px;
  }

  .pill-tag {
    margin-left: 0;
  }

  .pill-cost {
    padding: 4px 8px;
    font-size: 10.5px;
  }
}
</style>
