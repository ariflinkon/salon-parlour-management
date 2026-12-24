import { dayName, hhmm } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Hours } from '../lib/types'
import { Input } from './ui'

const min = (t: string) => +t.slice(0, 2) * 60 + +t.slice(3)
/** Opening hours of a week, Saturday first as in Bangladesh. */
export function HoursEdit({ value, onChange }: { value: Hours; onChange: (h: Hours) => void }) {
  const set = (n: number, h: Hours[number]) => onChange(value.map((x, i) => (i === n ? h : x)))
  return (
    <ul className="divide-y divide-line border-y border-line bg-white">{[6, 0, 1, 2, 3, 4, 5].map((n) => {
      const h = value[n] ?? null
      return (
        <li key={n} className="flex min-h-14 flex-wrap items-center gap-2 px-3 py-1.5">
          <label className="flex w-32 items-center gap-2.5 font-medium"><input type="checkbox" className="size-5 accent-brand" checked={h !== null} onChange={(e) => set(n, e.target.checked ? { from: 600, to: 1260 } : null)} />{dayName(n)}</label>
          {h ? <span className="flex items-center gap-2"><Input type="time" step={300} className="w-32!" aria-label={tr('কখন থেকে', 'From')} value={hhmm(h.from)} onChange={(e) => e.target.value && set(n, { ...h, from: min(e.target.value) })} /><span aria-hidden>–</span><Input type="time" step={300} className="w-32!" aria-label={tr('কখন পর্যন্ত', 'Until')} value={hhmm(Math.min(h.to, 1435))} onChange={(e) => e.target.value && set(n, { ...h, to: min(e.target.value) })} /></span> : <span className="text-soft">{tr('বন্ধ', 'Closed')}</span>}
        </li>
      )
    })}</ul>
  )
}
export const hoursRight = (h: Hours) => h.every((d) => d === null || d.to > d.from)
