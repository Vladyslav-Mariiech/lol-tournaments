export interface ChampionTierRow {
  id: string
  label: string
  color: string
  champions: string[]
}

export interface ChampionTierListBuild {
  id: string
  name: string
  isDefault: boolean
  rows: ChampionTierRow[]
}

export function createDefaultTierRows(): ChampionTierRow[] {
  return [
    { id: 'tier_s', label: 'S', color: '#ff7f7f', champions: [] },
    { id: 'tier_a', label: 'A', color: '#ffbf7f', champions: [] },
    { id: 'tier_b', label: 'B', color: '#ffdf7f', champions: [] },
    { id: 'tier_c', label: 'C', color: '#ffff7f', champions: [] },
  ]
}

function sanitizeRows(rawRows: unknown): ChampionTierRow[] {
  if (!Array.isArray(rawRows)) return []
  return rawRows
    .filter((r): r is Record<string, unknown> => Boolean(r && typeof r === 'object'))
    .map((r, idx) => ({
      id: typeof r.id === 'string' && r.id ? r.id : `tier_${idx}_${Date.now().toString(36)}`,
      label: typeof r.label === 'string' && r.label.trim() ? r.label.trim().slice(0, 24) : `Tier ${idx + 1}`,
      color: typeof r.color === 'string' && r.color ? r.color : '#ff7f7f',
      champions: Array.isArray(r.champions)
        ? r.champions.filter((c): c is string => typeof c === 'string' && c.length > 0)
        : [],
    }))
}

/**
 * Приводит данные тир-листа к массиву именованных сборок.
 * Поддерживает обратную совместимость со старым форматом (один массив строк S/A/B/C).
 */
export function normalizeTierListBuilds(
  raw: unknown,
  fallbackBuildName = 'Основной пул',
): ChampionTierListBuild[] {
  if (!Array.isArray(raw) || raw.length === 0) {
    return []
  }

  const first = raw[0]
  if (first && typeof first === 'object' && 'rows' in first) {
    const builds: ChampionTierListBuild[] = raw
      .filter((b): b is Record<string, unknown> => Boolean(b && typeof b === 'object'))
      .map((b, idx) => ({
        id: typeof b.id === 'string' && b.id ? b.id : `build_${idx}_${Date.now().toString(36)}`,
        name:
          typeof b.name === 'string' && b.name.trim()
            ? b.name.trim().slice(0, 32)
            : `${fallbackBuildName} #${idx + 1}`,
        isDefault: Boolean(b.isDefault),
        rows: sanitizeRows(b.rows),
      }))

    if (builds.length > 0 && !builds.some((b) => b.isDefault)) {
      builds[0]!.isDefault = true
    } else {
      let foundDefault = false
      for (const b of builds) {
        if (b.isDefault && !foundDefault) {
          foundDefault = true
        } else {
          b.isDefault = false
        }
      }
    }

    return builds
  }

  // Обратная совместимость: старый одиночный тир-лист превращаем в первую сборку по умолчанию
  const legacyRows = sanitizeRows(raw)
  if (legacyRows.length === 0) return []

  return [
    {
      id: 'build_default',
      name: fallbackBuildName,
      isDefault: true,
      rows: legacyRows,
    },
  ]
}

export function sortBuildsDefaultFirst(builds: ChampionTierListBuild[]): ChampionTierListBuild[] {
  return [...builds].sort((a, b) => Number(b.isDefault) - Number(a.isDefault))
}
