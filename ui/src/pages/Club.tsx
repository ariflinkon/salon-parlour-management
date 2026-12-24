import { useQuery } from '@tanstack/react-query'
import { Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { get, post, put } from '../lib/api'
import { serviceOf, useBoot, useRefresh } from '../lib/boot'
import { date, dayName, hhmm, num, percent, phone, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { whenText } from '../lib/offer'
import type { Boot, Customer, GiftCard, Offer, OfferRule, Pass, Plan } from '../lib/types'
import { ServicePick } from '../parts/pick'
import { planText } from '../parts/Sell'
import { Bar, Body } from '../parts/Shell'
import { Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Sheet, Tabs, Tag, useWork, Whole } from '../parts/ui'

const TABS = () => [['plans', tr('প্যাকেজ ও মেম্বারশিপ', 'Packages, memberships')], ['offers', tr('অফার', 'Offers')], ['sold', tr('বিক্রি হওয়া', 'Sold')]] as const

export default function Club() {
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'plans'
  return (
    <>
      <Bar title={tr('প্যাকেজ ও অফার', 'Packages and offers')} />
      <Tabs label={tr('পাতার ভাগ', 'Parts of the page')} value={tab} onChange={(t) => setParams({ tab: t }, { replace: true })} tabs={TABS() as readonly (readonly [string, string])[]} />
      <Body>{{ plans: <Plans />, offers: <Offers />, sold: <SoldTab /> }[tab] ?? <Plans />}</Body>
    </>
  )
}

// ---------------------------------------------------------------- what is for sale

function Plans() {
  const boot = useBoot()
  const navigate = useNavigate()
  const [open, setOpen] = useState<Plan | 'pass' | 'member' | null>(null)
  const list = (kind: Plan['kind'], title: string, empty: string, hint: string) => {
    const rows = boot.plans.filter((p) => p.kind === kind).sort((a, b) => +b.is_active - +a.is_active)
    return (
      <Part title={title} extra={<Button small look="main" icon={Plus} onClick={() => setOpen(kind)}>{tr('নতুন', 'New')}</Button>}>
        {rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((p) => (
          <li key={p.id} className={cx('flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3', !p.is_active && 'text-soft')}>
            <div className="min-w-48 grow leading-snug"><p className="font-semibold">{p.name} {!p.is_active && <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag>}</p><p className="text-sm text-soft">{planText(boot, p)}</p></div>
            <p className="text-lg font-semibold whitespace-nowrap">{taka(p.price)}</p>
            <div className="flex gap-2"><Button small icon={Pencil} aria-label={tr(`${p.name} বদলান`, `Change ${p.name}`)} onClick={() => setOpen(p)} />{p.is_active && <Button small onClick={() => navigate(`/bills/new?plan=${p.id}`)}>{tr('বিক্রি করুন', 'Sell it')}</Button>}</div>
          </li>))}</ul> : <Empty title={empty}>{hint}</Empty>}
      </Part>
    )
  }
  return (
    <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
      <div className="min-w-0">{list('pass', tr('প্যাকেজ', 'Packages'), tr('কোনো প্যাকেজ নেই', 'No packages'), tr('যেমন ৫টি ফেসিয়াল ৳৬,০০০। কাস্টমার আগে টাকা দেবেন, পরে একটি একটি করে নেবেন।', 'For example 5 facials for ৳6,000: paid at once, used one by one.'))}</div>
      <div className="min-w-0">{list('member', tr('মেম্বারশিপ', 'Memberships'), tr('কোনো মেম্বারশিপ নেই', 'No memberships'), tr('যেমন ৳২,০০০ দিয়ে এক বছর সব সার্ভিসে ১০% ছাড়।', 'For example ৳2,000 for 10% off every service for a year.'))}</div>
      <p className="max-w-2xl text-sm text-soft desk:col-span-2">{tr('দাম বা মেয়াদ বদলালে শুধু নতুন বিক্রিতে লাগবে। আগে যাঁরা কিনেছেন তাঁদের শর্ত একই থাকবে।', 'Changes count for new sales only. Whoever bought before keeps the terms of that day.')}</p>
      {open && <PlanEdit old={typeof open === 'string' ? undefined : open} kind={typeof open === 'string' ? open : open.kind} onClose={() => setOpen(null)} />}
    </div>
  )
}

function PlanEdit({ old, kind, onClose }: { old?: Plan; kind: Plan['kind']; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ name: old?.name ?? '', price: old?.price ?? null as number | null, days: old ? old.days : kind === 'member' ? 365 : 180 as number | null, discount: old ? old.discount : 1000 as number | null, products_too: old?.products_too ?? false, items: old?.items ?? [], is_active: old?.is_active ?? true })
  const set = (c: Partial<typeof row>) => setRow((r) => ({ ...r, ...c }))
  const list = row.items.reduce((n, i) => n + (serviceOf(boot, i.service_id)?.price ?? 0) * i.qty, 0)
  const ok = row.name.trim() && row.price && row.price >= 100 && (kind === 'pass' ? row.items.length > 0 && row.items.every((i) => i.qty > 0) : row.days && row.discount !== null && row.discount > 0)
  const save = () => work(async () => {
    const body = { kind, name: row.name.trim(), price: row.price, days: row.days || null, is_active: row.is_active, ...(kind === 'pass' ? { items: row.items } : { discount: row.discount, products_too: row.products_too }) }
    await (old ? put(`plans/${old.id}`, body) : post('plans', body)); await refresh(); onClose()
  })
  return (
    <Sheet title={old ? old.name : kind === 'pass' ? tr('নতুন প্যাকেজ', 'New package') : tr('নতুন মেম্বারশিপ', 'New membership')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!ok} onClick={save}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={row.name} maxLength={120} placeholder={kind === 'pass' ? tr('৫টি গোল্ড ফেসিয়াল', '5 gold facials') : tr('গোল্ড মেম্বার', 'Gold member')} onChange={(e) => set({ name: e.target.value })} /></Field>
        {kind === 'pass' && <div><p className="mb-1 text-sm font-medium">{tr('কী কী থাকবে', 'What is inside')}</p>
          {row.items.length > 0 && <ul className="mb-3 divide-y divide-line border-y border-line bg-white">{row.items.map((i) => <li key={i.service_id} className="flex items-center gap-3 px-3 py-2"><span className="grow font-medium">{named(serviceOf(boot, i.service_id) ?? { name: '–', name_en: null })}</span><Whole className="w-20!" aria-label={tr('কয়বার', 'How many times')} value={i.qty || null} onChange={(qty) => set({ items: row.items.map((x) => (x === i ? { ...x, qty: qty ?? 0 } : x)) })} /><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => set({ items: row.items.filter((x) => x !== i) })} /></li>)}</ul>}
          <ServicePick picked={row.items.map((i) => i.service_id)} onPick={(s) => set({ items: row.items.some((i) => i.service_id === s.id) ? row.items.filter((i) => i.service_id !== s.id) : [...row.items, { service_id: s.id, qty: 5 }] })} /></div>}
        <Field label={tr('দাম', 'Price')} hint={kind === 'pass' && list > 0 && tr(`আলাদা করে নিলে ${taka(list)}`, `One by one: ${taka(list)}`)}><Money value={row.price} onChange={(price) => set({ price })} /></Field>
        {kind === 'member' && <><Field label={tr('কত শতাংশ ছাড়', 'Percent off')}><Money sign="%" value={row.discount} onChange={(discount) => set({ discount })} /></Field><Check checked={row.products_too} onChange={(products_too) => set({ products_too })}>{tr('পণ্যেও ছাড় পাবেন', 'Products too')}</Check></>}
        <Field label={tr('কত দিন চলবে', 'Good for how many days')} hint={kind === 'pass' && tr('খালি রাখলে মেয়াদ থাকবে না।', 'Empty means no last day.')}><Whole value={row.days} onChange={(days) => set({ days })} /></Field>
        <Check checked={row.is_active} onChange={(is_active) => set({ is_active })} hint={tr('বন্ধ করলে নতুন বিক্রি হবে না, আগে কেনাগুলো চলবে।', 'When off it cannot be sold; what was bought still runs.')}>{tr('বিক্রি চালু', 'For sale')}</Check>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- offers

/** The rules of an offer in words. */
export const offerText = (boot: Boot, o: OfferRule) => [
  o.percent ? tr(`${percent(o.percent)} ছাড়`, `${percent(o.percent)} off`) : tr(`${taka(o.amount!)} ছাড়`, `${taka(o.amount!)} off`),
  o.min_total > 0 && tr(`${taka(o.min_total)} বা বেশি বিলে`, `on ${taka(o.min_total)} or more`), o.service_ids && o.service_ids.map((id) => serviceOf(boot, id)).filter((s) => !!s).map((s) => named(s)).join(', '),
  o.who === 'birthday' ? tr('জন্মদিনের আগে-পরে ৭ দিন', 'within 7 days of the birthday') : o.who === 'new' && tr('নতুন কাস্টমার', 'new customers'), whenText(o),
].filter(Boolean).join(' · ')
const EMPTY: Omit<Offer, 'id'> = { name: '', percent: 1000, amount: null, min_total: 0, service_ids: null, who: 'all', from_day: null, to_day: null, weekdays: null, from_min: null, to_min: null, is_online: true, is_active: true }
/** Starting points for the offers that salons really make. */
const STARTS = (): [string, Partial<Offer>][] => [
  [tr('ঈদের অফার', 'Eid offer'), { name: tr('ঈদের অফার', 'Eid offer') }], [tr('জন্মদিনের ছাড়', 'Birthday'), { name: tr('জন্মদিনের ছাড়', 'Birthday offer'), who: 'birthday', is_online: false }],
  [tr('ফাঁকা সময়ের ছাড়', 'Quiet hours'), { name: tr('দুপুরের ছাড়', 'Quiet hours'), weekdays: [0, 1, 2, 3], from_min: 720, to_min: 960 }], [tr('প্রথমবার এলে', 'First visit'), { name: tr('প্রথমবারের ছাড়', 'First visit'), who: 'new' }], [tr('অন্য অফার', 'Something else'), {}],
]
function Offers() {
  const boot = useBoot()
  const [open, setOpen] = useState<Offer | Omit<Offer, 'id'> | null>(null)
  const state = (o: Offer) => !o.is_active ? <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag> : o.to_day && o.to_day < today() ? <Tag tone="bad">{tr('মেয়াদ শেষ', 'Over')}</Tag> : o.from_day && o.from_day > today() ? <Tag tone="wait">{tr('এখনো শুরু হয়নি', 'Not yet')}</Tag> : <Tag tone="ok">{tr('চলছে', 'Running')}</Tag>
  return (
    <>
      <div className="mb-6"><p className="mb-2 font-medium">{tr('নতুন অফার বানান', 'Make a new offer')}</p><div className="flex flex-wrap gap-2">{STARTS().map(([name, start]) => <Button key={name} icon={Plus} onClick={() => setOpen({ ...EMPTY, ...start })}>{name}</Button>)}</div></div>
      {boot.offers.length ? <ul className="divide-y divide-line border-y border-line bg-white">{boot.offers.map((o) => (
        <li key={o.id}><button type="button" onClick={() => setOpen(o)} className="flex w-full items-start justify-between gap-4 px-4 py-3 text-left hover:bg-wash"><span className="leading-snug"><span className="font-semibold">{o.name}</span><span className="block text-sm text-soft">{offerText(boot, o)}{o.is_online && ` · ${tr('বুকিং পেজে দেখা যায়', 'on the booking page')}`}</span></span>{state(o)}</button></li>))}</ul>
        : <Empty title={tr('কোনো অফার নেই', 'No offers')} />}
      <p className="mt-4 max-w-2xl text-sm text-soft">{tr('বিল করার সময় যেগুলো খাটে শুধু সেগুলোই দেখা যাবে। এক বিলে একটি অফার চলে, আর মেম্বারশিপের ছাড় থাকলে দুইটির মধ্যে বেশিটি ধরা হয়।', 'At the counter only the offers that apply are shown. One offer for a bill; with a membership the better of the two counts.')}</p>
      {open && <OfferEdit old={open} onClose={() => setOpen(null)} />}
    </>
  )
}
function OfferEdit({ old, onClose }: { old: Offer | Omit<Offer, 'id'>; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState(old)
  const [only, setOnly] = useState(!!old.service_ids)
  const set = (c: Partial<Offer>) => setRow((r) => ({ ...r, ...c }))
  const id = 'id' in old ? old.id : null
  const bad = row.from_day && row.to_day && row.to_day < row.from_day ? tr('শেষ দিন শুরুর পরে হতে হবে।', 'The last day must be after the first.') : row.from_min !== null && row.to_min !== null && row.to_min <= row.from_min ? tr('শেষ সময় শুরুর পরে হতে হবে।', 'The end must be after the start.') : null
  const ok = row.name.trim() && (row.percent || (row.amount && row.amount >= 100)) && !bad && (!only || row.service_ids?.length)
  const time = (v: string) => (v ? +v.slice(0, 2) * 60 + +v.slice(3) : null)
  return (
    <Sheet title={id ? old.name : tr('নতুন অফার', 'New offer')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!ok} onClick={() => work(async () => { const body = { ...row, name: row.name.trim(), service_ids: only ? row.service_ids : null }; await (id ? put(`offers/${id}`, body) : post('offers', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-5">
        <Field label={tr('নাম', 'Name')} hint={tr('রসিদ ও কাস্টমারের মেসেজে এই নাম থাকবে।', 'Shown on the receipt and in messages.')}><Input value={row.name} maxLength={120} onChange={(e) => set({ name: e.target.value })} /></Field>
        <div className="grid grid-cols-[auto_1fr] items-end gap-3"><Choice label={tr('ছাড়ের ধরন', 'Kind of discount')} value={row.percent !== null ? 'percent' : 'amount'} onChange={(k) => set(k === 'percent' ? { percent: 1000, amount: null } : { percent: null, amount: 10000 })} options={[{ value: 'percent', label: tr('শতাংশ', 'Percent') }, { value: 'amount', label: tr('টাকা', 'Taka') }]} />
          {row.percent !== null || row.amount === null ? <Money key="p" sign="%" aria-label={tr('কত শতাংশ', 'Percent')} value={row.percent} onChange={(percent) => set({ percent: percent === null ? 0 : Math.min(percent, 10000) })} /> : <Money key="a" aria-label={tr('কত টাকা', 'Taka')} value={row.amount} onChange={(amount) => set({ amount: amount ?? 0 })} />}</div>
        <Choice wrap label={tr('কারা পাবেন', 'For whom')} value={row.who} onChange={(who) => set({ who })} options={[{ value: 'all', label: tr('সবাই', 'Everybody') }, { value: 'birthday', label: tr('জন্মদিনে', 'On a birthday') }, { value: 'new', label: tr('নতুন কাস্টমার', 'New customers') }]} />
        <div className="grid grid-cols-2 gap-3"><Field label={tr('কবে থেকে', 'First day')}><Input type="date" value={row.from_day ?? ''} onChange={(e) => set({ from_day: e.target.value || null })} /></Field><Field label={tr('কবে পর্যন্ত', 'Last day')}><Input type="date" value={row.to_day ?? ''} onChange={(e) => set({ to_day: e.target.value || null })} /></Field></div>
        <div><p className="mb-1 text-sm font-medium">{tr('সপ্তাহের কোন কোন দিন', 'Days of the week')}</p><div className="grid grid-cols-7 gap-1">{[6, 0, 1, 2, 3, 4, 5].map((d) => { const on = row.weekdays === null || row.weekdays.includes(d); return <button key={d} type="button" aria-pressed={on} onClick={() => { const now = row.weekdays ?? [0, 1, 2, 3, 4, 5, 6]; const next = on ? now.filter((x) => x !== d) : [...now, d].sort(); if (next.length) set({ weekdays: next.length === 7 ? null : next }) }} className={cx('narrow min-h-10 rounded border text-sm', on ? 'border-brand bg-brand text-white' : 'border-rule bg-white')}>{dayName(d, false)}</button> })}</div></div>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('কয়টা থেকে', 'From')}><Input type="time" value={row.from_min === null ? '' : hhmm(row.from_min)} onChange={(e) => set({ from_min: time(e.target.value) })} /></Field><Field label={tr('কয়টা পর্যন্ত', 'Until')}><Input type="time" value={row.to_min === null ? '' : hhmm(row.to_min)} onChange={(e) => set({ to_min: time(e.target.value) })} /></Field></div>
        {bad && <p className="text-sm font-medium text-bad">{bad}</p>}
        <Field label={tr('কমপক্ষে কত টাকার বিলে', 'Smallest bill')}><Money value={row.min_total || null} onChange={(n) => set({ min_total: n ?? 0 })} /></Field>
        <div><Check checked={only} onChange={(on) => { setOnly(on); set({ service_ids: on ? row.service_ids ?? [] : null }) }}>{tr('শুধু কিছু সার্ভিসে', 'Only some services')}</Check>{only && <ServicePick picked={row.service_ids ?? []} onPick={(s) => set({ service_ids: row.service_ids?.includes(s.id) ? row.service_ids.filter((x) => x !== s.id) : [...(row.service_ids ?? []), s.id] })} />}</div>
        <Check checked={row.is_online} onChange={(is_online) => set({ is_online })}>{tr('অনলাইন বুকিং পেজে দেখান', 'Show on the booking page')}</Check>
        <Check checked={row.is_active} onChange={(is_active) => set({ is_active })}>{tr('অফার চালু', 'The offer is on')}</Check>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- what is still owed

interface SoldList { passes: (Pass & { customer: Customer })[]; cards: GiftCard[]; owed: { pass: number; member: number; gift: number }; points: number }
function SoldTab() {
  const query = useQuery({ queryKey: ['club'], queryFn: () => get<SoldList>('club') })
  return (
    <Loaded query={query}>{({ passes, cards, owed, points }) => (
      <>
        <Part title={tr('কত টাকার সেবা এখনো বাকি', 'Service that is still owed')}>
          <Rows className="max-w-xl"><Row label={tr('প্যাকেজ', 'Packages')}>{taka(owed.pass)}</Row><Row label={tr('মেম্বারশিপ', 'Memberships')}>{taka(owed.member)}</Row><Row label={tr('গিফট কার্ড', 'Gift cards')}>{taka(owed.gift)}</Row><Row strong label={tr('মোট দায়', 'Together')}>{taka(owed.pass + owed.member + owed.gift)}</Row>{points > 0 && <Row label={tr('সবার জমা পয়েন্ট', 'Points of everybody')}>{num(points)}</Row>}</Rows>
          <p className="mt-2 max-w-xl text-sm text-soft">{tr('এই টাকা হাতে এলেও এখনো আয় নয়। সেবা দেওয়া হলে তখন আয়ে যোগ হয়।', 'The money came in but is not income yet. It becomes income when the service is given.')}</p>
        </Part>
        <Part title={tr('চালু প্যাকেজ ও মেম্বারশিপ', 'Running packages and memberships')}>{passes.length ? (
          <div className="overflow-x-auto border-y border-line bg-white"><table className="w-full text-left"><thead><tr className="border-b border-line text-sm whitespace-nowrap text-soft">{[tr('কাস্টমার', 'Customer'), tr('কী কিনেছেন', 'Bought'), tr('বাকি আছে', 'Left'), tr('মেয়াদ', 'Until'), tr('দায়', 'Owed')].map((h, n) => <th key={h} className={cx('px-4 py-2 font-medium', n === 4 && 'text-right')}>{h}</th>)}</tr></thead>
            <tbody className="divide-y divide-line">{passes.map((p) => <tr key={p.id}><td className="px-4 py-2 leading-snug"><Link to={`/customers/${p.customer.id}?tab=club`} className="font-medium text-brand underline underline-offset-2">{p.customer.name}</Link><span className="block text-sm whitespace-nowrap text-soft">{phone(p.customer.phone)}</span></td><td className="min-w-40 px-4 py-2">{p.name}</td><td className="min-w-40 px-4 py-2 text-sm">{p.kind === 'member' ? tr(`${percent(p.discount)} ছাড়`, `${percent(p.discount)} off`) : p.items.map((i) => tr(`${i.name}: ${num(i.left)}/${num(i.qty)}`, `${i.name}: ${i.left}/${i.qty}`)).join(', ')}</td><td className={cx('px-4 py-2 whitespace-nowrap', p.ends_on && p.ends_on < today() && 'font-medium text-bad')}>{p.ends_on ? date(p.ends_on, true) : '–'}</td><td className="px-4 py-2 text-right font-medium whitespace-nowrap">{taka(p.left)}</td></tr>)}</tbody></table></div>
        ) : <Empty title={tr('এখনো কেউ কেনেননি', 'Nobody bought one yet')} />}</Part>
        <Part title={tr('চালু গিফট কার্ড', 'Running gift cards')}>{cards.length ? <ul className="divide-y divide-line border-y border-line bg-white">{cards.map((c) => <li key={c.id}><Link to={`/bills/${c.bill_id}`} className="flex items-center justify-between gap-3 px-4 py-2.5 hover:bg-wash"><span className="leading-snug"><span className="font-semibold tracking-wide">{c.code}</span><span className="block text-sm text-soft">{[c.to_name && tr(`${c.to_name}-এর জন্য`, `For ${c.to_name}`), c.ends_on && tr(`${date(c.ends_on, true)} পর্যন্ত`, `until ${date(c.ends_on, true)}`)].filter(Boolean).join(' · ')}</span></span><span className="shrink-0 text-right leading-snug"><span className="font-semibold">{taka(c.left)}</span>{c.left !== c.value && <span className="block text-sm text-soft">{tr(`${taka(c.value)}-এর মধ্যে`, `of ${taka(c.value)}`)}</span>}</span></Link></li>)}</ul> : <Empty title={tr('কোনো গিফট কার্ড চালু নেই', 'No gift cards')} />}</Part>
      </>
    )}</Loaded>
  )
}
