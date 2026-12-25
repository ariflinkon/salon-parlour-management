import { createContext, useContext, useEffect } from 'react'
import { useLang } from '../lib/boot'
import type { Brand } from '../lib/types'

export const START: Brand = window.__SALON__?.brand ?? { name: 'সেলুন ও পার্লার', name_en: 'Salon & Parlour', pictures: { light: null, dark: null, icon: null, favicon: null, mail: null }, colours: { main: '#6B1F3D', deep: '#4A1229', accent: '#B4654A', ground: '#FAF7F8', ink: '#241A1E' } }
export const BrandContext = createContext<Brand>(START)

export function useBrand() {
  const brand = useContext(BrandContext)
  const lang = useLang()
  return { brand, name: lang === 'en' ? brand.name_en : brand.name, title: (lang === 'en' ? brand.title_en : brand.title) ?? (lang === 'en' ? brand.name_en : brand.name) }
}
const known = new Set<string>()
/** The colours and letters of the page follow what the server says now, also in a page that was opened before the change. */
export function useBrandColours(brand: Brand) {
  const { main, deep, accent } = brand.colours
  useEffect(() => {
    const style = document.documentElement.style
    style.setProperty('--brand', main)
    style.setProperty('--brand-deep', deep)
    style.setProperty('--accent', accent)
  }, [main, deep, accent])
  const letters = brand.letters ?? null
  const stack = letters?.stack
  useEffect(() => {
    const style = document.documentElement.style
    if (!letters) { style.removeProperty('--letters'); return }
    // A browser fetches a font only when it needs its letters. Without internet the built-in one stands in.
    for (const { family, url, range } of letters.faces.filter((f) => !known.has(f.url))) {
      known.add(url)
      document.fonts.add(new FontFace(family, `url("${url}")`, { unicodeRange: range, weight: '100 900', display: 'swap' }))
    }
    style.setProperty('--letters', letters.stack)
  }, [stack])
}
