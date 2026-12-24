import { useState } from 'react'
import { uuid } from '../lib/api'
import { serviceOf, useBoot } from '../lib/boot'
import { num, percent, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Sold } from '../lib/money'
import type { Boot, Plan } from '../lib/types'
import { Button, Choice, Empty, Field, Input, Money, Sheet } from './ui'

/** What is in a package, or what a membership gives. */
export const planText = (boot: Boot, p: Pick<Plan, 'kind' | 'items' | 'discount' | 'products_too' | 'days'>) => [
  p.kind === 'pass' ? (p.items ?? []).map((i) => { const s = serviceOf(boot, i.service_id); return s && tr(`${named(s)} ${num(i.qty)} বার`, `${named(s)} × ${i.qty}`) }).filter(Boolean).join(', ') : tr(`${p.products_too ? 'সার্ভিস ও পণ্যে' : 'সার্ভিসে'} ${percent(p.discount)} ছাড়`, `${percent(p.discount)} off ${p.products_too ? 'services and products' : 'services'}`),
  p.days ? tr(`${num(p.days)} দিন`, `${p.days} days`) : tr('মেয়াদ নেই', 'No last day'),
].join(' · ')

/** Something that is paid now and used later, for a new line on the bill. */
export function SellSheet({ onAdd, onClose }: { onAdd: (s: Sold) => void; onClose: () => void }) {
  const boot = useBoot()
  const plans = boot.plans.filter((p) => p.is_active)
  const [what, setWhat] = useState<'plan' | 'gift'>(plans.length ? 'plan' : 'gift')
  const [gift, setGift] = useState({ price: null as number | null, to_name: '', message: '' })
  return (
    <Sheet title={tr('আগে টাকা, পরে সেবা', 'Pay now, use later')} onClose={onClose} foot={what === 'gift' && <Button look="main" className="grow" disabled={!gift.price || gift.price < 10000 || gift.price > 10000000} onClick={() => onAdd({ key: uuid(), kind: 'gift', name: tr('গিফট কার্ড', 'Gift card'), price: gift.price!, to_name: gift.to_name, message: gift.message })}>{tr('বিলে যোগ করুন', 'Add to the bill')}</Button>}>
      <Choice label={tr('কী বিক্রি', 'What to sell')} value={what} onChange={setWhat} options={[{ value: 'plan', label: tr('প্যাকেজ ও মেম্বারশিপ', 'Packages, memberships') }, { value: 'gift', label: tr('গিফট কার্ড', 'Gift card') }]} />
      {what === 'plan' ? (plans.length ? <ul className="mt-4 divide-y divide-line border-y border-line bg-white">{plans.map((p) => <li key={p.id}><button type="button" onClick={() => onAdd({ key: uuid(), kind: p.kind, plan_id: p.id, name: p.name, price: p.price })} className="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-wash"><span className="grow leading-snug"><span className="font-semibold">{p.name}</span><span className="block text-sm text-soft">{planText(boot, p)}</span></span><span className="font-semibold whitespace-nowrap">{taka(p.price)}</span></button></li>)}</ul>
        : <div className="mt-4"><Empty title={tr('এখনো কোনো প্যাকেজ বানানো হয়নি', 'No packages yet')}>{tr('মালিক বা ম্যানেজার "প্যাকেজ ও অফার" পাতা থেকে বানাতে পারেন।', 'The owner or a manager makes them on the page "Packages and offers".')}</Empty></div>)
        : <div className="mt-4 space-y-4">
          <Field label={tr('কত টাকার', 'Worth')} hint={tr('কমপক্ষে ৳১০০। বিল হলে কার্ডের কোড পাওয়া যাবে।', 'At least ৳100. The code comes with the bill.')}><Money value={gift.price} onChange={(price) => setGift({ ...gift, price })} autoFocus /></Field>
          <Field label={tr('যাকে দেওয়া হবে (না দিলেও চলে)', 'Who gets it (optional)')}><Input value={gift.to_name} maxLength={120} onChange={(e) => setGift({ ...gift, to_name: e.target.value })} /></Field>
          <Field label={tr('কার্ডে লেখা থাকবে (না দিলেও চলে)', 'Words on the card (optional)')}><Input value={gift.message} maxLength={200} onChange={(e) => setGift({ ...gift, message: e.target.value })} /></Field>
        </div>}
    </Sheet>
  )
}
