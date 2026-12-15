<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import RankedAvatar from './RankedAvatar.vue'
import type { DraftPlayerSnapshot } from '@/types/draft'

const props = withDefaults(
  defineProps<{
    player: DraftPlayerSnapshot
    badgeLabel?: string
    cost?: number | null
    isCaptain?: boolean
    isMe?: boolean
    compact?: boolean
  }>(),
  {
    badgeLabel: '',
    cost: null,
    isCaptain: false,
    isMe: false,
    compact: false,
  },
)

const { t } = useI18n()

const BANNER_SLUGS = new Set([
  'iron',
  'bronze',
  'silver',
  'gold',
  'platinum',
  'emerald',
  'diamond',
  'master',
  'grandmaster',
  'challenger',
])

const normalizedSlug = computed(() => {
  const s = (props.player.tierSlug || 'unranked').toLowerCase()
  return BANNER_SLUGS.has(s) ? s : 'unranked'
})

const bannerSrc = computed(() =>
  normalizedSlug.value === 'unranked'
    ? '/ranked/banners/default.png'
    : `/ranked/banners/${normalizedSlug.value}.png`,
)

const crestSrc = computed(() => `/ranked/crests/${normalizedSlug.value}.png`)

const splitName = computed(() => {
  const full = props.player.riotId || props.player.username
  const idx = full.indexOf('#')
  if (idx === -1) return { name: full, tag: '' }
  return { name: full.slice(0, idx), tag: full.slice(idx) }
})

const alts = computed(() => props.player.secondaryAccounts || [])
</script>

<template>
  <div
    class="lobby-banner"
    :class="[
      `tier-${normalizedSlug}`,
      {
        'is-captain': isCaptain,
        'is-me': isMe,
        compact,
      },
    ]"
  >
    <img :src="bannerSrc" alt="" class="banner-bg-art" aria-hidden="true" />
    <div class="banner-vignette" aria-hidden="true"></div>

    <div class="banner-content">
      <div class="banner-top-row">
        <span v-if="badgeLabel" class="role-badge" :class="{ captain: isCaptain }">
          {{ badgeLabel }}
        </span>
        <span v-if="cost !== null && cost > 0" class="cost-tag" :class="{ captain: isCaptain }">
          {{ t('draft.team.pts', { count: cost }) }}
        </span>
      </div>

      <div class="avatar-stage">
        <RankedAvatar
          :avatar-url="player.avatarUrl"
          :username="player.username"
          :tier-slug="normalizedSlug"
          :lol-rank="player.lolRank"
          :size="compact ? 110 : 128"
        />
      </div>

      <div class="identity-block">
        <div class="riot-name" :title="player.riotId || player.username">
          {{ splitName.name }}<span class="riot-tag">{{ splitName.tag }}</span>
        </div>
        <div class="rank-caption">{{ player.lolRank }}</div>
        <span v-if="isMe" class="me-pill">{{ t('draft.banner.itsYou') }}</span>
      </div>

      <!-- Бейдж твинков с тултипом -->
      <div v-if="alts.length > 0" class="alts-wrap">
        <span class="alts-badge">{{ t('draft.pool.accShort', { count: alts.length }) }}</span>
        <div class="alts-popover">
          <div class="popover-title">{{ t('draft.banner.otherAccounts') }}</div>
          <div v-for="alt in alts" :key="alt.riotId" class="alt-item">
            <span class="alt-id">{{ alt.riotId }}</span>
            <span class="alt-rank">{{ alt.lolRank }}</span>
          </div>
        </div>
      </div>

      <!-- Быстрые ссылки на статистику -->
      <div
        v-if="player.links && (player.links.opgg || player.links.leagueOfGraphs)"
        class="ext-links"
      >
        <a
          v-if="player.links.opgg"
          :href="player.links.opgg"
          target="_blank"
          rel="noopener noreferrer"
          @click.stop
        >
          OP.GG
        </a>
        <a
          v-if="player.links.leagueOfGraphs"
          :href="player.links.leagueOfGraphs"
          target="_blank"
          rel="noopener noreferrer"
          @click.stop
        >
          LoG
        </a>
      </div>

      <img :src="crestSrc" :alt="player.tier" class="banner-crest" />
    </div>
  </div>
</template>

<style scoped>
.lobby-banner {
  position: relative;
  border-radius: 10px;
  overflow: visible;
  min-height: 295px;
  background: linear-gradient(180deg, rgba(18, 15, 29, 0.96) 0%, rgba(var(--bg-deep-rgb), 0.98) 100%);
  border: 1px solid rgba(255, 255, 255, 0.1);
  display: flex;
  flex-direction: column;
  transition:
    transform 0.2s ease,
    border-color 0.2s ease;
}

.lobby-banner.compact {
  min-height: 215px;
}

.lobby-banner.is-captain {
  border-color: rgba(245, 158, 11, 0.45);
}

.lobby-banner.is-me {
  box-shadow:
    0 0 0 1px var(--accent-secondary),
    0 8px 24px rgba(var(--accent-secondary-rgb), 0.16);
}

.banner-bg-art {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  object-position: center bottom;
  opacity: 0.72;
  border-radius: 9px;
  pointer-events: none;
}

.banner-vignette {
  position: absolute;
  inset: 0;
  border-radius: 9px;
  background: linear-gradient(
    180deg,
    rgba(var(--bg-deep-rgb), 0.55) 0%,
    rgba(var(--bg-deep-rgb), 0.25) 45%,
    rgba(var(--bg-deep-rgb), 0.86) 100%
  );
  pointer-events: none;
}

.banner-content {
  position: relative;
  z-index: 1;
  flex: 1;
  padding: 10px 10px 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
}

.banner-top-row {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 4px;
  min-height: 20px;
}

.role-badge {
  font-size: 9px;
  font-weight: 800;
  letter-spacing: 0.1em;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(255, 255, 255, 0.12);
  color: #e5e0f0;
  text-transform: uppercase;
}

.role-badge.captain {
  background: rgba(245, 158, 11, 0.26);
  color: #fde68a;
  border: 1px solid rgba(245, 158, 11, 0.5);
}

.cost-tag {
  font-size: 10px;
  font-weight: 800;
  padding: 2px 6px;
  border-radius: 4px;
  background: rgba(var(--accent-primary-rgb), 0.24);
  color: #fda4af;
}

.cost-tag.captain {
  background: rgba(245, 158, 11, 0.24);
  color: #fbbf24;
}

.avatar-stage {
  margin: -10px 0 -8px;
}

.identity-block {
  width: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
}

.riot-name {
  max-width: 100%;
  font-size: 15px;
  font-weight: 700;
  color: #fff;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.riot-tag {
  font-size: 12px;
  font-weight: 400;
  color: #b4aec4;
}

.rank-caption {
  font-size: 11px;
  color: var(--accent-secondary);
  font-weight: 600;
}

.me-pill {
  margin-top: 2px;
  font-size: 9px;
  font-weight: 800;
  padding: 1px 6px;
  border-radius: 4px;
  background: rgba(var(--accent-secondary-rgb), 0.25);
  color: var(--text-primary);
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.5);
}

.alts-wrap {
  position: relative;
  margin-top: 6px;
}

.alts-badge {
  display: inline-block;
  font-size: 10px;
  font-weight: 700;
  padding: 1px 7px;
  border-radius: 999px;
  background: rgba(147, 51, 234, 0.28);
  border: 1px solid rgba(192, 132, 252, 0.45);
  color: #e9d5ff;
  cursor: help;
}

.alts-popover {
  display: none;
  position: absolute;
  bottom: calc(100% + 6px);
  left: 50%;
  transform: translateX(-50%);
  min-width: 195px;
  background: #0d0b16;
  border: 1px solid rgba(var(--accent-secondary-rgb), 0.45);
  border-radius: 8px;
  padding: 8px 10px;
  z-index: 30;
  text-align: left;
  box-shadow: 0 10px 28px rgba(0, 0, 0, 0.85);
}

.alts-wrap:hover .alts-popover {
  display: block;
}

.popover-title {
  font-size: 10px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  color: var(--accent-secondary);
  margin-bottom: 5px;
}

.alt-item {
  display: flex;
  justify-content: space-between;
  gap: 8px;
  font-size: 11px;
  padding: 2px 0;
}

.alt-id {
  color: var(--text-primary);
  font-weight: 600;
}

.alt-rank {
  color: var(--text-muted);
}

.ext-links {
  display: flex;
  gap: 6px;
  margin-top: 6px;
}

.ext-links a {
  font-size: 9.5px;
  font-weight: 700;
  color: var(--text-muted);
  text-decoration: none;
  padding: 1px 5px;
  border-radius: 3px;
  background: rgba(255, 255, 255, 0.07);
}

.ext-links a:hover {
  color: #fff;
  background: rgba(var(--accent-primary-rgb), 0.35);
}

.banner-crest {
  margin-top: auto;
  padding-top: 8px;
  width: 72px;
  height: 72px;
  object-fit: contain;
  filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.8));
}
</style>
