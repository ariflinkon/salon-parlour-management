export type Lang = 'bn' | 'en'

const KEY = 'salon_lang'
const asked = typeof location === 'undefined' ? null : new URLSearchParams(location.search).get('lang')
let lang: Lang = 'bn'
try {
  if (asked === 'en' || asked === 'bn') localStorage.setItem(KEY, asked)
  lang = localStorage.getItem(KEY) === 'en' ? 'en' : 'bn'
} catch { /* a private window without storage */ }

const listeners = new Set<() => void>()

export const getLang = (): Lang => lang
export function setLang(next: Lang) {
  lang = next
  try { localStorage.setItem(KEY, next) } catch { /* the choice lasts until the page is closed */ }
  listeners.forEach((call) => call())
}
export function onLang(call: () => void) {
  listeners.add(call)
  return () => { listeners.delete(call) }
}

/** Both languages stand side by side where they are used, so neither can be forgotten. */
export const tr = (bn: string, en: string) => (lang === 'bn' ? bn : en)

/** The name of something the salon typed in, with its English one when there is one. */
export const named = (x: { name: string; name_en?: string | null }) => (lang === 'en' && x.name_en ? x.name_en : x.name)
