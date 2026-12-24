import { useQuery } from '@tanstack/react-query'
import { Check as Tick, Plus, Search, UserRound, X } from 'lucide-react'
import { useDeferredValue, useEffect, useMemo, useState } from 'react'
import { get } from '../lib/api'
import { useBoot } from '../lib/boot'
import { cleanPhone, latin, minutes, phone as showPhone, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { range } from '../lib/money'
import type { Customer, Product, Service } from '../lib/types'
import { Button, cx, Field, Input, Tag } from './ui'

// ---------------------------------------------------------------- a customer

export interface Person { id: number | null; name: string; phone: string; blocked?: boolean }
export const NOBODY: Person = { id: null, name: '', phone: '' }
export const personOf = (c: Customer | null | undefined): Person => (c ? { id: c.id, name: c.name, phone: c.phone ?? '', blocked: c.is_blocked } : NOBODY)
/** For the server: the number finds the customer when no one was picked. */
export const personBody = (p: Person) => (p.id ? { customer_id: p.id } : { name: p.name.trim() || undefined, phone: cleanPhone(p.phone) ?? undefined })
export const personError = (p: Person) => (!p.id && p.phone.trim() && !cleanPhone(p.phone) ? tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.') : undefined)

export function PersonPick({ value, onChange, need }: { value: Person; onChange: (p: Person) => void; need?: boolean }) {
  const [open, setOpen] = useState(false)
  const text = useDeferredValue((value.phone.trim() ? latin(value.phone) : value.name).trim())
  const found = useQuery({ queryKey: ['customers', 'pick', text], queryFn: () => get<{ customers: Customer[] }>('customers', { q: text }), enabled: open && !value.id && text.length >= 2, retry: false, staleTime: 20_000 })
  // The whole number of somebody known is that person, or a membership or package of theirs would be missed.
  const same = value.id ? undefined : found.data?.customers.find((c) => c.phone && c.phone === cleanPhone(value.phone))
  useEffect(() => { if (same) onChange(personOf(same)) }, [same?.id])
  if (value.id) {
    return (
      <div className="flex items-center gap-3 rounded border border-rule bg-white py-1.5 pr-1.5 pl-3">
        <UserRound size={20} className="shrink-0 text-accent" aria-hidden />
        <div className="grow leading-tight"><p className="font-semibold">{value.name}</p><p className="text-sm text-soft">{showPhone(value.phone) || tr('নম্বর নেই', 'No number')}</p></div>
        {value.blocked && <Tag tone="bad">{tr('ব্লক করা', 'Blocked')}</Tag>}
        <Button look="quiet" small icon={X} aria-label={tr('অন্য কাস্টমার', 'Another customer')} onClick={() => onChange(NOBODY)} />
      </div>
    )
  }
  const rows = found.data?.customers.slice(0, 6) ?? []
  return (
    <div onFocus={() => setOpen(true)} onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget)) setOpen(false) }}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label={tr('মোবাইল নম্বর', 'Mobile number')} error={personError(value)}><Input inputMode="tel" autoComplete="off" value={value.phone} maxLength={20} placeholder="01XXXXXXXXX" onChange={(e) => onChange({ ...value, phone: e.target.value })} /></Field>
        <Field label={need ? tr('নাম', 'Name') : tr('নাম (না দিলেও চলে)', 'Name (optional)')}><Input autoComplete="off" value={value.name} maxLength={120} onChange={(e) => onChange({ ...value, name: e.target.value })} /></Field>
      </div>
      {open && rows.length > 0 && (
        <ul className="mt-2 divide-y divide-line rounded border border-rule bg-white">
          {rows.map((c) => <li key={c.id}><button type="button" onClick={() => onChange(personOf(c))} className="flex min-h-11 w-full items-center justify-between gap-3 px-3 text-left hover:bg-wash"><span className="font-medium">{c.name}</span><span className="text-sm text-soft">{showPhone(c.phone)}</span></button></li>)}
        </ul>
      )}
    </div>
  )
}

// ---------------------------------------------------------------- services and products

export const priceText = (s: Service) => {
  const r = range(s)
  return r === null ? tr('দাম দেওয়া হয়নি', 'No price yet') : r[0] === r[1] ? taka(r[0]) : `${taka(r[0])} – ${taka(r[1])}`
}

/** The whole list by category, with a search. `picked` marks what is chosen already; a tap adds, and in a list of yes and no takes it out again. */
export function ServicePick({ picked, onPick, onProduct, tall }: { picked: number[]; onPick: (s: Service) => void; onProduct?: (p: Product) => void; tall?: boolean }) {
  const boot = useBoot()
  const [text, setText] = useState('')
  const [category, setCategory] = useState<number | 'products' | null>(null)
  const services = useMemo(() => boot.services.filter((s) => s.is_active), [boot.services])
  const products = onProduct ? boot.products.filter((p) => p.is_active && p.purpose !== 'work') : []
  const q = latin(text).trim().toLowerCase()
  const fits = (x: { name: string; name_en?: string | null; barcode?: string | null }) => !q || [x.name, x.name_en, x.barcode].some((t) => t && latin(t).toLowerCase().includes(q))
  const cats = boot.categories.filter((c) => services.some((s) => s.category_id === c.id))
  const shown = cats.filter((c) => category === null || c.id === category).map((c) => ({ c, rows: services.filter((s) => s.category_id === c.id && fits(s)) })).filter((g) => g.rows.length)
  const goods = category === null || category === 'products' ? products.filter(fits) : []
  const tab = (value: typeof category, name: string) => <button key={String(value)} type="button" aria-pressed={category === value} onClick={() => setCategory(value)} className={cx('min-h-9 border-b-2 px-1 text-sm whitespace-nowrap', category === value ? 'border-brand font-semibold text-brand' : 'border-transparent text-soft hover:text-ink')}>{name}</button>
  return (
    <div className="rounded border border-rule bg-white">
      <div className="relative border-b border-line">
        <Search size={18} aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft" />
        <input type="search" value={text} onChange={(e) => setText(e.target.value)} aria-label={tr('সার্ভিস খুঁজুন', 'Search services')} placeholder={onProduct ? tr('সার্ভিস বা পণ্য খুঁজুন', 'Search services or products') : tr('সার্ভিস খুঁজুন', 'Search services')} className="min-h-11 w-full bg-transparent pr-3 pl-10 -outline-offset-2"
          onKeyDown={(e) => { if (e.key !== 'Enter') return; e.preventDefault(); const hit = products.find((p) => p.barcode && p.barcode === latin(text).trim()); if (hit && !(hit.expired && hit.stock <= 0)) { onProduct?.(hit); setText('') } else if (shown[0]?.rows.length === 1) { onPick(shown[0].rows[0]!); setText('') } }} />
      </div>
      <div className="flex gap-4 overflow-x-auto border-b border-line px-3 [scrollbar-width:none]">
        {tab(null, tr('সব', 'All'))}{cats.map((c) => tab(c.id, named(c)))}{products.length > 0 && tab('products', tr('পণ্য', 'Products'))}
      </div>
      <div className={cx('scroll-thin overflow-y-auto', tall ? 'max-h-[60dvh]' : 'max-h-72')}>
        {shown.map(({ c, rows }) => (
          <div key={c.id}>
            {category === null && <p className="bg-ground px-3 py-1 text-xs font-semibold text-accent">{named(c)}</p>}
            {rows.map((s) => {
              const on = picked.includes(s.id)
              return (
                <button key={s.id} type="button" aria-pressed={on} onClick={() => onPick(s)} className={cx('flex min-h-11 w-full items-center gap-3 border-b border-line px-3 py-1.5 text-left last:border-b-0 hover:bg-wash', on && 'bg-wash')}>
                  <span className="grow leading-tight"><span className="font-medium">{named(s)}</span> <span className="text-xs text-soft">{minutes(s.work_min + s.wait_min + s.finish_min)}</span></span>
                  <span className={cx('text-sm whitespace-nowrap', s.price === null && 'text-soft')}>{priceText(s)}</span>
                  {on ? <Tick size={18} className="shrink-0 text-brand" aria-hidden /> : <Plus size={18} className="shrink-0 text-accent" aria-hidden />}
                </button>
              )
            })}
          </div>
        ))}
        {goods.length > 0 && <div>
          {category === null && <p className="bg-ground px-3 py-1 text-xs font-semibold text-accent">{tr('পণ্য', 'Products')}</p>}
          {goods.map((p) => <button key={p.id} type="button" disabled={p.expired && p.stock <= 0} onClick={() => onProduct!(p)} className="flex min-h-11 w-full items-center gap-3 border-b border-line px-3 text-left last:border-b-0 enabled:hover:bg-wash disabled:opacity-70"><span className="grow font-medium">{p.name}{p.stock <= 0 && <span className={cx('ml-2 text-sm font-normal', p.expired ? 'text-bad' : 'text-wait')}>{p.expired ? tr('মেয়াদ শেষ', 'Expired') : tr('স্টকে নেই', 'Not in stock')}</span>}</span><span className="text-sm">{taka(p.price)}</span><Plus size={18} className="text-accent" aria-hidden /></button>)}
        </div>}
        {!shown.length && !goods.length && <p className="px-3 py-6 text-center text-sm text-soft">{tr('এই নামে কিছু পাওয়া যায়নি।', 'Nothing with this name.')}</p>}
      </div>
    </div>
  )
}
