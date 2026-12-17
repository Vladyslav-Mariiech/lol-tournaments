import { reactive, ref } from 'vue'
import { defineStore } from 'pinia'
import type { DraftState } from '@/types/draft'
import type { BracketState } from '@/types/bracket'
import type { Tournament, TournamentHub } from '@/types/tournament'

export interface WorkspaceTournamentInfo {
  id: number
  name: string
  format?: string
  status?: string
  bannerUrl?: string | null
  maxTeams: number
  draftMode?: 'budget' | 'free'
  teamBudget?: number
  rankCosts?: Record<string, number>
  canManage?: boolean
}

export interface WorkspaceRegistration {
  id: number
  user: {
    id: number
    username: string
    avatar: string | null
    avatarUrl?: string | null
    discordId: string
  }
  riotId?: string | null
  region?: string | null
  lolRank: string | null
  tierSlug?: string
  secondaryAccounts?: Array<{
    riotId?: string | null
    region?: string | null
    lolRank?: string | null
  }> | null
  isCaptainWilling: boolean
  cost?: number
  customCost?: number | null
  stats?: {
    mainRoles?: string[]
    rolePercentages?: Record<string, number>
    solo?: {
      tier?: string
      division?: string
      lp?: number
      wins?: number
      losses?: number
      games?: number
      winrate?: number
    } | null
  } | null
  links: {
    opgg: string | null
    leagueOfGraphs: string | null
    dpm: string | null
  }
  registeredAt: string
}

export interface TournamentWorkspaceEntry {
  hub: TournamentHub | null
  tournamentMeta: WorkspaceTournamentInfo | null
  registrations: WorkspaceRegistration[] | null
  draftState: DraftState | null
  bracketState: BracketState | null
  draftPreviewTeamsCount: number | null
  draftPreviewBudget: number | null
  draftPreviewMode: 'budget' | 'free' | null
  isDraftMuted: boolean
  isRealtimeConnected: boolean
  error: string | null
}

function createEmptyEntry(): TournamentWorkspaceEntry {
  return {
    hub: null,
    tournamentMeta: null,
    registrations: null,
    draftState: null,
    bracketState: null,
    draftPreviewTeamsCount: null,
    draftPreviewBudget: null,
    draftPreviewMode: null,
    isDraftMuted: false,
    isRealtimeConnected: false,
    error: null,
  }
}

export const useTournamentWorkspaceStore = defineStore('tournamentWorkspace', () => {
  const entries = reactive<Record<number, TournamentWorkspaceEntry>>({})
  const tournamentsList = ref<Tournament[]>([])
  const tournamentsListLoaded = ref<boolean>(false)
  const activeDrafterTournamentId = ref<number | null>(null)
  const drafterTournamentBySlug = reactive<Record<string, number>>({})

  try {
    const rawMap = sessionStorage.getItem('lol_drafter_tournament_map')
    if (rawMap) {
      Object.assign(drafterTournamentBySlug, JSON.parse(rawMap))
    }
  } catch {
    // Ignore storage errors
  }
  const inflight = new Map<string, Promise<unknown>>()
  const prefetchedAt = new Map<number, number>()

  function ensure(id: number): TournamentWorkspaceEntry {
    if (!entries[id]) {
      entries[id] = createEmptyEntry()
    }
    return entries[id]!
  }

  function dedupe<T>(key: string, loader: () => Promise<T>): Promise<T> {
    const existing = inflight.get(key) as Promise<T> | undefined
    if (existing) return existing
    const p = loader().finally(() => {
      inflight.delete(key)
    })
    inflight.set(key, p)
    return p
  }

  async function fetchTournamentsList(force = false): Promise<Tournament[]> {
    if (tournamentsListLoaded.value && !force) {
      return tournamentsList.value
    }
    return dedupe('tournaments:list', async () => {
      try {
        const res = await fetch('/api/tournaments', { credentials: 'include' })
        if (res.ok) {
          tournamentsList.value = await res.json()
          tournamentsListLoaded.value = true
        }
      } catch (e) {
        console.error('Ошибка загрузки списка турниров:', e)
      }
      return tournamentsList.value
    })
  }

  async function fetchHub(id: number, force = false): Promise<TournamentHub | null> {
    const entry = ensure(id)
    if (entry.hub && !force) {
      void fetchHub(id, true)
      return entry.hub
    }
    return dedupe(`hub:${id}`, async () => {
      const res = await fetch(`/api/tournaments/${id}`, { credentials: 'include' })
      if (!res.ok) {
        const err = await res.json().catch(() => null)
        throw new Error(err?.error || 'TOURNAMENT_NOT_FOUND')
      }
      const data: TournamentHub = await res.json()
      entry.hub = data
      entry.error = null
      return data
    })
  }

  async function fetchRegistrations(
    id: number,
    force = false,
  ): Promise<WorkspaceRegistration[] | null> {
    const entry = ensure(id)
    if (entry.registrations !== null && !force) {
      void fetchRegistrations(id, true)
      return entry.registrations
    }
    return dedupe(`regs:${id}`, async () => {
      const res = await fetch(`/api/tournaments/${id}/registrations`, { credentials: 'include' })
      if (!res.ok) {
        const err = await res.json().catch(() => null)
        throw new Error(err?.error || 'REGISTRATIONS_LOAD_FAILED')
      }
      const data = await res.json()
      entry.tournamentMeta = data.tournament ?? entry.tournamentMeta
      entry.registrations = data.registrations ?? []
      if (entry.hub && Array.isArray(entry.registrations)) {
        entry.hub.registeredTeams = entry.registrations.length
      }
      entry.error = null
      return entry.registrations
    })
  }

  async function fetchDraft(id: number, force = false): Promise<DraftState | null> {
    const entry = ensure(id)
    if (entry.draftState !== null && !force) {
      void fetchDraft(id, true)
      return entry.draftState
    }
    return dedupe(`draft:${id}`, async () => {
      const res = await fetch(`/api/tournaments/${id}/draft`, {
        credentials: 'include',
        cache: 'no-store',
      })
      const data = await res.json()
      if (!res.ok) {
        throw new Error(data?.error || 'DRAFT_LOAD_FAILED')
      }
      entry.draftState = data
      entry.error = null
      return data
    })
  }

  async function fetchBracket(id: number, force = false): Promise<BracketState | null> {
    const entry = ensure(id)
    if (entry.bracketState !== null && !force) {
      void fetchBracket(id, true)
      return entry.bracketState
    }
    return dedupe(`bracket:${id}`, async () => {
      const res = await fetch(`/api/tournaments/${id}/bracket`, {
        credentials: 'include',
        cache: 'no-store',
      })
      const data = await res.json()
      if (!res.ok) {
        throw new Error(data?.error || 'BRACKET_LOAD_FAILED')
      }
      entry.bracketState = data
      entry.error = null
      return data
    })
  }

  function setBracketState(id: number, next: BracketState | null) {
    const entry = ensure(id)
    entry.bracketState = next
    if (next && entry.hub) {
      entry.hub.status = next.tournament.status
    }
  }

  async function refreshAll(id: number, force = false): Promise<void> {
    await Promise.allSettled([
      fetchHub(id, force),
      fetchRegistrations(id, force),
      fetchDraft(id, force),
      fetchBracket(id, force),
    ])
  }

  function prefetch(id: number, options?: { draft?: boolean; bracket?: boolean }): void {
    if (!id || id <= 0) return
    const now = Date.now()
    const last = prefetchedAt.get(id) ?? 0
    if (now - last < 15_000) {
      if (options?.draft && ensure(id).draftState === null) {
        void fetchDraft(id, false).catch(() => {})
      }
      if (options?.bracket && ensure(id).bracketState === null) {
        void fetchBracket(id, false).catch(() => {})
      }
      return
    }
    prefetchedAt.set(id, now)
    void fetchHub(id, false).catch(() => {})
    void fetchRegistrations(id, false).catch(() => {})
    if (options?.draft) {
      void fetchDraft(id, false).catch(() => {})
    }
    if (options?.bracket) {
      void fetchBracket(id, false).catch(() => {})
    }
  }

  function setDraftState(id: number, next: DraftState | null) {
    const entry = ensure(id)
    entry.draftState = next
    if (next && entry.hub) {
      entry.hub.status = next.tournament.status
    }
    if (next && next.initialized && next.currentPick === null && (next.teams?.length ?? 0) >= 2) {
      void fetchBracket(id, true)
    }
  }

  function setActiveDrafterTournamentId(id: number | null) {
    activeDrafterTournamentId.value = id
  }

  function rememberDrafterTournament(slug: string, tournamentId: number) {
    if (!slug || !tournamentId) return
    drafterTournamentBySlug[slug] = tournamentId
    activeDrafterTournamentId.value = tournamentId
    try {
      sessionStorage.setItem(
        'lol_drafter_tournament_map',
        JSON.stringify(drafterTournamentBySlug),
      )
    } catch {
      // Ignore storage errors
    }
  }

  function getDrafterTournamentId(slug: string): number | null {
    if (!slug) return null
    return drafterTournamentBySlug[slug] ?? null
  }

  function setRegistrations(id: number, next: WorkspaceRegistration[]) {
    const entry = ensure(id)
    entry.registrations = next
    if (entry.hub) {
      entry.hub.registeredTeams = next.length
    }
  }

  function clearCache(exceptId?: number | null) {
    tournamentsListLoaded.value = false
    prefetchedAt.clear()
    for (const key of Object.keys(entries)) {
      const id = Number(key)
      if (exceptId && id === exceptId) continue
      delete entries[id]
    }
  }

  async function refreshAfterAuthChange(activeTournamentId?: number | null): Promise<void> {
    const hadList = tournamentsListLoaded.value
    clearCache(activeTournamentId)
    const tasks: Promise<unknown>[] = []
    if (hadList) {
      tasks.push(fetchTournamentsList(true))
    }
    if (activeTournamentId && activeTournamentId > 0 && entries[activeTournamentId]) {
      tasks.push(refreshAll(activeTournamentId, true))
    }
    await Promise.allSettled(tasks)
  }

  return {
    entries,
    tournamentsList,
    tournamentsListLoaded,
    activeDrafterTournamentId,
    setActiveDrafterTournamentId,
    rememberDrafterTournament,
    getDrafterTournamentId,
    ensure,
    fetchTournamentsList,
    prefetch,
    fetchHub,
    fetchRegistrations,
    fetchDraft,
    fetchBracket,
    refreshAll,
    setDraftState,
    setBracketState,
    setRegistrations,
    clearCache,
    refreshAfterAuthChange,
  }
})
