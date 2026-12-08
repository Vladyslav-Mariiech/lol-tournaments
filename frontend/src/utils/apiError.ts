export interface ApiErrorPayload {
  code?: string
  error?: string
  detail?: string
  message?: string
  params?: Record<string, string | number>
}

type TranslateFn = (key: string, named?: Record<string, unknown>) => string
type HasKeyFn = (key: string) => boolean

export function resolveApiError(
  payload: unknown,
  t: TranslateFn,
  te: HasKeyFn,
  fallback: string,
): string {
  if (!payload || typeof payload !== 'object') {
    return fallback
  }

  const data = payload as ApiErrorPayload
  if (typeof data.code === 'string' && data.code !== '') {
    const i18nKey = `errors.${data.code}`
    if (te(i18nKey)) {
      return data.params ? t(i18nKey, data.params) : t(i18nKey)
    }
  }

  return data.error || data.detail || data.message || fallback
}
