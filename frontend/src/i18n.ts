import { createI18n } from 'vue-i18n'
import ru from './locales/ru.json'
import en from './locales/en.json'

export type AppLocale = 'ru' | 'en'
type MessageSchema = typeof ru

const saved = localStorage.getItem('locale')
const initialLocale: AppLocale = saved === 'ru' ? 'ru' : 'en'

export const i18n = createI18n<[MessageSchema], AppLocale>({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: 'en',
  messages: { ru, en },
})
