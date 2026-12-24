import type { ChampionCatalogItem, ChampionRole } from '@/types/drafter'

export interface ChampionCatalogData {
  version: string
  champions: ChampionCatalogItem[]
  byId: Record<string, ChampionCatalogItem>
}

const cachedCatalogs = new Map<'en' | 'ru', ChampionCatalogData>()
const catalogPromises = new Map<'en' | 'ru', Promise<ChampionCatalogData>>()

const ROLE_OVERRIDES: Record<string, ChampionRole[]> = {
  Aatrox: ['top'],
  Ahri: ['mid'],
  Akali: ['mid', 'top'],
  Akshan: ['mid', 'top'],
  Alistar: ['support'],
  Ambessa: ['top', 'jungle'],
  Amumu: ['jungle', 'support'],
  Anivia: ['mid'],
  Annie: ['mid', 'support'],
  Aphelios: ['adc'],
  Ashe: ['adc', 'support'],
  AurelionSol: ['mid'],
  Aurora: ['mid', 'top'],
  Azir: ['mid'],
  Bard: ['support'],
  Belveth: ['jungle'],
  Blitzcrank: ['support'],
  Brand: ['support', 'jungle', 'mid'],
  Braum: ['support'],
  Briar: ['jungle'],
  Caitlyn: ['adc'],
  Camille: ['top'],
  Cassiopeia: ['mid', 'top'],
  Chogath: ['top', 'mid'],
  Corki: ['mid', 'adc'],
  Darius: ['top'],
  Diana: ['jungle', 'mid'],
  Draven: ['adc'],
  DrMundo: ['top'],
  Ekko: ['jungle', 'mid'],
  Elise: ['jungle', 'support'],
  Evelynn: ['jungle'],
  Ezreal: ['adc'],
  Fiddlesticks: ['jungle', 'support'],
  Fiora: ['top'],
  Fizz: ['mid'],
  Galio: ['mid', 'support'],
  Gangplank: ['top'],
  Garen: ['top'],
  Gnar: ['top'],
  Gragas: ['top', 'jungle', 'mid'],
  Graves: ['jungle'],
  Gwen: ['top', 'jungle'],
  Hecarim: ['jungle'],
  Heimerdinger: ['top', 'mid', 'support'],
  Hwei: ['mid', 'support', 'adc'],
  Illaoi: ['top'],
  Irelia: ['top', 'mid'],
  Ivern: ['jungle'],
  Janna: ['support'],
  JarvanIV: ['jungle'],
  Jax: ['top', 'jungle'],
  Jayce: ['top', 'mid'],
  Jhin: ['adc'],
  Jinx: ['adc'],
  Kaisa: ['adc'],
  Kalista: ['adc'],
  Karma: ['support', 'mid'],
  Karthus: ['jungle'],
  Kassadin: ['mid'],
  Katarina: ['mid'],
  Kayle: ['top', 'mid'],
  Kayn: ['jungle'],
  Kennen: ['top'],
  Khazix: ['jungle'],
  Kindred: ['jungle'],
  Kled: ['top'],
  KogMaw: ['adc'],
  KSante: ['top'],
  Leblanc: ['mid'],
  LeeSin: ['jungle'],
  Leona: ['support'],
  Lillia: ['jungle'],
  Lissandra: ['mid'],
  Lucian: ['adc', 'mid'],
  Lulu: ['support'],
  Lux: ['support', 'mid'],
  Malphite: ['top', 'support'],
  Malzahar: ['mid'],
  Maokai: ['support', 'jungle', 'top'],
  MasterYi: ['jungle'],
  Mel: ['mid', 'support'],
  Milio: ['support'],
  MissFortune: ['adc'],
  MonkeyKing: ['jungle', 'top'],
  Mordekaiser: ['top'],
  Morgana: ['support', 'jungle'],
  Naafiri: ['mid', 'jungle'],
  Nami: ['support'],
  Nasus: ['top'],
  Nautilus: ['support'],
  Neeko: ['mid', 'support'],
  Nidalee: ['jungle'],
  Nilah: ['adc'],
  Nocturne: ['jungle'],
  Nunu: ['jungle'],
  Olaf: ['top', 'jungle'],
  Orianna: ['mid'],
  Ornn: ['top'],
  Pantheon: ['support', 'top', 'jungle', 'mid'],
  Poppy: ['jungle', 'support', 'top'],
  Pyke: ['support'],
  Qiyana: ['mid', 'jungle'],
  Quinn: ['top'],
  Rakan: ['support'],
  Rammus: ['jungle'],
  RekSai: ['jungle'],
  Rell: ['support'],
  Renata: ['support'],
  Renekton: ['top'],
  Rengar: ['jungle', 'top'],
  Riven: ['top'],
  Rumble: ['top', 'mid'],
  Ryze: ['mid', 'top'],
  Samira: ['adc'],
  Sejuani: ['jungle'],
  Senna: ['support', 'adc'],
  Seraphine: ['support', 'adc', 'mid'],
  Sett: ['top', 'support'],
  Shaco: ['jungle', 'support'],
  Shen: ['top', 'support'],
  Shyvana: ['jungle'],
  Singed: ['top'],
  Sion: ['top'],
  Sivir: ['adc'],
  Skarner: ['jungle', 'top'],
  Smolder: ['adc', 'mid'],
  Sona: ['support'],
  Soraka: ['support'],
  Swain: ['support', 'mid', 'adc'],
  Sylas: ['mid', 'jungle', 'top'],
  Syndra: ['mid'],
  TahmKench: ['support', 'top'],
  Taliyah: ['jungle', 'mid'],
  Talon: ['mid', 'jungle'],
  Taric: ['support'],
  Teemo: ['top'],
  Thresh: ['support'],
  Tristana: ['adc', 'mid'],
  Trundle: ['jungle', 'top'],
  Tryndamere: ['top'],
  TwistedFate: ['mid'],
  Twitch: ['adc'],
  Udyr: ['jungle', 'top'],
  Urgot: ['top'],
  Varus: ['adc'],
  Vayne: ['adc', 'top'],
  Veigar: ['mid', 'adc'],
  Velkoz: ['support', 'mid'],
  Vex: ['mid'],
  Vi: ['jungle'],
  Viego: ['jungle'],
  Viktor: ['mid'],
  Vladimir: ['mid', 'top'],
  Volibear: ['jungle', 'top'],
  Warwick: ['jungle', 'top'],
  Xayah: ['adc'],
  Xerath: ['support', 'mid'],
  XinZhao: ['jungle'],
  Yasuo: ['mid', 'top'],
  Yone: ['mid', 'top'],
  Yorick: ['top'],
  Yuumi: ['support'],
  Zac: ['jungle', 'top'],
  Zed: ['mid', 'jungle'],
  Zeri: ['adc'],
  Ziggs: ['adc', 'mid'],
  Zilean: ['support'],
  Zoe: ['mid'],
  Zyra: ['support', 'jungle'],
}

function inferRolesFromTags(id: string, tags: string[]): ChampionRole[] {
  const override = ROLE_OVERRIDES[id]
  if (override && override.length > 0) {
    return override
  }
  const roles = new Set<ChampionRole>()
  if (tags.includes('Marksman')) roles.add('adc')
  if (tags.includes('Support')) roles.add('support')
  if (tags.includes('Mage') || tags.includes('Assassin')) roles.add('mid')
  if (tags.includes('Fighter') || tags.includes('Tank')) roles.add('top')
  if (roles.size === 0) roles.add('mid')
  return Array.from(roles)
}

export async function loadChampionCatalog(lang: 'en' | 'ru' = 'en'): Promise<ChampionCatalogData> {
  const cached = cachedCatalogs.get(lang)
  if (cached) {
    return cached
  }
  const pending = catalogPromises.get(lang)
  if (pending) {
    return pending
  }

  const promise = (async () => {
    const verRes = await fetch('https://ddragon.leagueoflegends.com/api/versions.json')
    const versions = (await verRes.json()) as string[]
    const version = versions[0] || '15.24.1'
    const ddragonLocale = lang === 'ru' ? 'ru_RU' : 'en_US'

    const dataRes = await fetch(
      `https://ddragon.leagueoflegends.com/cdn/${version}/data/${ddragonLocale}/champion.json`,
    )
    const json = (await dataRes.json()) as {
      data: Record<
        string,
        {
          id: string
          key: string
          name: string
          tags: string[]
        }
      >
    }

    const champions: ChampionCatalogItem[] = []
    const byId: Record<string, ChampionCatalogItem> = {}

    for (const raw of Object.values(json.data || {})) {
      const item: ChampionCatalogItem = {
        id: raw.id,
        key: Number(raw.key),
        name: raw.name,
        tags: raw.tags || [],
        roles: inferRolesFromTags(raw.id, raw.tags || []),
        iconUrl: `https://ddragon.leagueoflegends.com/cdn/${version}/img/champion/${raw.id}.png`,
        splashUrl: `https://ddragon.leagueoflegends.com/cdn/img/champion/splash/${raw.id}_0.jpg`,
        loadingUrl: `https://ddragon.leagueoflegends.com/cdn/img/champion/loading/${raw.id}_0.jpg`,
      }
      champions.push(item)
      byId[item.id] = item
    }

    champions.sort((a, b) => a.name.localeCompare(b.name, lang === 'ru' ? 'ru' : 'en'))
    const data = { version, champions, byId }
    cachedCatalogs.set(lang, data)
    return data
  })().finally(() => {
    catalogPromises.delete(lang)
  })

  catalogPromises.set(lang, promise)
  return promise
}
