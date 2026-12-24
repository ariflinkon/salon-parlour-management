import { useQuery } from '@tanstack/react-query'
import { MessageCircle, PackageCheck, Pencil, Plus, Printer, Undo2, X } from 'lucide-react'
import { useEffect, useState } from 'react'
import { createPortal } from 'react-dom'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { isBoss, useBoot, useRefresh } from '../lib/boot'
import { addDays, clock, date, dayLabel, num, phone, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { rentalText, share } from '../lib/share'
import type { Customer, Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { PersonPick, personBody, personError, type Person } from '../parts/pick'
import { usePrint } from '../parts/Receipt'
import { Bar, Body } from '../parts/Shell'
import { Area, Ask, Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Tabs, Tag, useToast, useWork } from '../parts/ui'

type Kind = 'jewellery' | 'dress' | 'other'
interface Thing { id: number; kind: Kind; name: string; code: string | null; size: string | null; price: number; deposit: number; value: number; note: string | null; is_active: boolean; taken: string | null }
interface Line { id: number; rental_item_id: number; name: string; code: string | null; size: string | null; price: number; value: number; state: State | null; note: string | null }
type State = 'ok' | 'damaged' | 'lost'
export interface Rental { id: number; number: number; status: 'booked' | 'out' | 'back' | 'cancelled'; customer: Customer; from_day: string; to_day: string; late: boolean; charge: number; deposit: number; held: number; kept: number; due: number; note: string | null; bill_id: number | null; bridal_file_id: number | null; back_at: string | null; lines: Line[] }

const KINDS: Kind[] = ['jewellery', 'dress', 'other']
const kindWord = (k: Kind) => ({ jewellery: tr('গয়না', 'Jewellery'), dress: tr('ড্রেস', 'Dresses'), other: tr('অন্য', 'Other') })[k]
const stateWord = (s: State) => ({ ok: tr('ঠিক আছে', 'Fine'), damaged: tr('নষ্ট হয়েছে', 'Damaged'), lost: tr('হারিয়েছে', 'Lost') })[s]
const RentTag = ({ r }: { r: Rental }) => (r.late ? <Tag tone="bad">{tr('ফেরত আসেনি', 'Late')}</Tag> : <Tag tone={({ booked: 'wait', out: 'run', back: 'ok', cancelled: 'bad' } as const)[r.status]}>{{ booked: tr('বুক করা', 'Booked'), out: tr('কাস্টমারের কাছে', 'With the customer'), back: tr('ফেরত এসেছে', 'Back'), cancelled: tr('বাতিল', 'Cancelled') }[r.status]}</Tag>)
const span = (a: string, b: string) => (a === b ? date(a, true) : tr(`${date(a)} থেকে ${date(b, true)}`, `${date(a)} to ${date(b, true)}`))
const about = (l: { code: string | null; size: string | null }) => [l.code, l.size].filter(Boolean).join(', ')

const TABS = () => [['now', tr('চলমান', 'Now')], ['old', tr('আগের ভাড়া', 'Earlier')], ['things', tr('ভাড়ার জিনিস', 'Things for rent')]] as const

export default function Rentals() {
  const [query, setQuery] = useSearchParams()
  const tab = (query.get('tab') ?? 'now') as ReturnType<typeof TABS>[number][0]
  const fresh = query.get('new') === '1'
  return (
    <>
      <Bar title={tr('গয়না ও ড্রেস ভাড়া', 'Jewellery and dress rental')} />
      <Tabs label={tr('ভাড়ার ভাগ', 'Parts')} value={tab} onChange={(key) => setQuery({ tab: key }, { replace: true })} tabs={TABS()} />
      <Body>{tab === 'things' ? <Things /> : <List key={tab} old={tab === 'old'} onNew={() => setQuery({ new: '1' })} />}</Body>
      {fresh && <RentNew who={{ id: Number(query.get('customer')) || null, name: query.get('name') ?? '', phone: query.get('phone') ?? '' }} file={Number(query.get('file')) || null} day={query.get('day') ?? today()} onClose={() => setQuery({}, { replace: true })} />}
    </>
  )
}

function List({ old, onNew }: { old: boolean; onNew: () => void }) {
  const query = useQuery({ queryKey: ['rentals', old], queryFn: () => get<{ rentals: Rental[] }>('rentals', { old: old ? 1 : null }) })
  const row = (r: Rental) => (
    <li key={r.id}><Link to={`/rentals/${r.id}`} className="grid min-h-14 grid-cols-[3.25rem_minmax(0,1fr)_auto] items-center gap-3 px-4 py-2.5 hover:bg-wash">
      <span className="font-bold text-accent">{num(r.number)}</span>
      <span className="leading-snug"><span className="block font-medium">{r.customer.name}</span><span className="block text-sm text-soft">{r.lines.map((l) => l.name).join(', ')}</span></span>
      <span className="text-right leading-snug"><RentTag r={r} /><span className="mt-0.5 block text-sm text-soft">{r.status === 'booked' ? tr(`নেবেন ${date(r.from_day)}`, `From ${date(r.from_day)}`) : r.status === 'out' ? tr(`ফেরত ${date(r.to_day)}`, `Back ${date(r.to_day)}`) : span(r.from_day, r.to_day)}</span></span>
    </Link></li>)
  return (
    <Loaded query={query}>{({ rentals }) => {
      const parts: [string, Rental[]][] = old ? [['', rentals]] : [[tr('ফেরত আসার কথা ছিল', 'Should be back'), rentals.filter((r) => r.late)], [tr('আজ ফেরত আসবে', 'Back today'), rentals.filter((r) => r.status === 'out' && r.to_day === today())], [tr('আজ দিতে হবে', 'To hand out today'), rentals.filter((r) => r.status === 'booked' && r.from_day <= today())], [tr('কাস্টমারের কাছে', 'With customers'), rentals.filter((r) => r.status === 'out' && r.to_day > today())], [tr('সামনে', 'Later'), rentals.filter((r) => r.status === 'booked' && r.from_day > today())]]
      return (
        <>
          {!old && <div className="mb-4 flex justify-end"><Button look="main" icon={Plus} onClick={onNew}>{tr('নতুন ভাড়া', 'New rental')}</Button></div>}
          {rentals.length ? parts.map(([title, rows]) => rows.length > 0 && (title ? <Part key={title} title={title}><ul className="divide-y divide-line border-y border-line bg-white">{rows.map(row)}</ul></Part> : <ul key="all" className="divide-y divide-line border-y border-line bg-white">{rows.map(row)}</ul>))
            : <Empty title={old ? tr('আগের কোনো ভাড়া নেই', 'No earlier rentals') : tr('এখন কিছু ভাড়ায় নেই', 'Nothing is rented now')}>{!old && tr('গয়না বা ড্রেস ভাড়া দিলে এখানে লিখুন। কার কাছে কী আছে, জামানত কত, কবে ফেরত আসবে সব দেখা যাবে।', 'Write rentals here to see who has what, the deposit, and when it comes back.')}</Empty>}
        </>
      )
    }}</Loaded>
  )
}

function Things() {
  const boot = useBoot()
  const [open, setOpen] = useState<Thing | 'new' | null>(null)
  const query = useQuery({ queryKey: ['rental-items'], queryFn: () => get<{ items: Thing[] }>('rental-items', { from: today(), to: today() }) })
  return (
    <>
      {isBoss(boot) && <div className="mb-4 flex justify-end"><Button look="main" icon={Plus} onClick={() => setOpen('new')}>{tr('জিনিস যোগ করুন', 'Add a thing')}</Button></div>}
      <Loaded query={query}>{({ items }) => items.length ? KINDS.map((k) => { const rows = items.filter((i) => i.kind === k); return rows.length > 0 && <Part key={k} title={kindWord(k)}><ul className="divide-y divide-line border-y border-line bg-white">{rows.map((i) => (
        <li key={i.id}><button type="button" disabled={!isBoss(boot)} onClick={() => setOpen(i)} className="flex min-h-13 w-full items-center justify-between gap-3 px-4 py-2 text-left enabled:hover:bg-wash"><span className="leading-snug"><span className={cx('font-medium', !i.is_active && 'text-soft')}>{i.name}</span><span className="block text-sm text-soft">{[about(i), i.deposit > 0 && tr(`জামানত ${taka(i.deposit)}`, `deposit ${taka(i.deposit)}`)].filter(Boolean).join(', ')}</span></span><span className="text-right"><span className="block font-medium">{taka(i.price)}</span>{!i.is_active ? <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag> : i.taken && <Tag tone="run">{tr('আজ ভাড়ায়', 'Rented today')}</Tag>}</span></button></li>))}</ul></Part> })
        : <Empty title={tr('ভাড়ার কোনো জিনিস যোগ করা হয়নি', 'No things for rent yet')} />}</Loaded>
      {open && <ThingEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
    </>
  )
}
function ThingEdit({ old, onClose }: { old?: Thing; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [t, setT] = useState({ kind: old?.kind ?? ('jewellery' as Kind), name: old?.name ?? '', code: old?.code ?? '', size: old?.size ?? '', price: (old?.price ?? null) as number | null, deposit: (old?.deposit ?? null) as number | null, value: (old?.value ?? null) as number | null, note: old?.note ?? '', is_active: old?.is_active ?? true })
  const set = (c: Partial<typeof t>) => setT((x) => ({ ...x, ...c }))
  return (
    <Sheet title={old ? old.name : tr('ভাড়ার জিনিস যোগ', 'Add a thing for rent')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!t.name.trim() || t.price === null} onClick={() => work(async () => { const body = { ...t, name: t.name.trim(), code: t.code.trim() || null, size: t.size.trim() || null, note: t.note.trim() || null, deposit: t.deposit ?? 0, value: t.value ?? 0 }; await (old ? put(`rental-items/${old.id}`, body) : post('rental-items', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Choice label={tr('ধরন', 'Kind')} value={t.kind} onChange={(kind) => set({ kind })} options={KINDS.map((k) => ({ value: k, label: kindWord(k) }))} />
        <Field label={tr('নাম', 'Name')}><Input value={t.name} maxLength={120} placeholder={tr('যেমন: কুন্দন সেট, লাল', 'For example: Kundan set, red')} onChange={(e) => set({ name: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('কোড', 'Code')}><Input value={t.code} maxLength={40} onChange={(e) => set({ code: e.target.value })} /></Field><Field label={tr('সাইজ', 'Size')}><Input value={t.size} maxLength={40} onChange={(e) => set({ size: e.target.value })} /></Field></div>
        <Field label={tr('একবারের ভাড়া', 'Rent for one time')}><Money value={t.price} onChange={(price) => set({ price })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('জামানত', 'Deposit')}><Money value={t.deposit} onChange={(deposit) => set({ deposit })} /></Field><Field label={tr('জিনিসটির দাম', 'What it is worth')} hint={tr('হারালে কত নেওয়া হবে', 'Charged when lost')}><Money value={t.value} onChange={(value) => set({ value })} /></Field></div>
        <Field label={tr('নোট', 'Note')} hint={tr('যেমন: একটি পাথর আগে থেকেই নেই', 'For example: one stone was missing before')}><Area value={t.note} maxLength={300} onChange={(e) => set({ note: e.target.value })} /></Field>
        {old && <Check checked={t.is_active} onChange={(is_active) => set({ is_active })}>{tr('ভাড়া দেওয়া হয়', 'For rent')}</Check>}
      </div>
    </Sheet>
  )
}

function RentNew({ who, file, day, onClose }: { who: Person; file: number | null; day: string; onClose: () => void }) {
  const refresh = useRefresh()
  const navigate = useNavigate()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [person, setPerson] = useState<Person>(who)
  const [r, setR] = useState({ from: day < today() ? today() : day, to: addDays(day < today() ? today() : day, 1), note: '' })
  const [prices, setPrices] = useState<Record<number, number | null>>({})
  const [deposit, setDeposit] = useState<number | null | undefined>()
  const right = r.to >= r.from && r.from >= today()
  const query = useQuery({ queryKey: ['rental-items', r.from, r.to], queryFn: () => get<{ items: Thing[] }>('rental-items', { from: r.from, to: r.to }), enabled: right, placeholderData: (old) => old })
  const things = query.data?.items.filter((i) => i.is_active) ?? []
  const mine = things.filter((i) => i.id in prices)
  const clash = mine.filter((i) => i.taken)
  const usual = mine.reduce((n, i) => n + i.deposit, 0)
  const need = !person.id && !(person.name.trim() && person.phone.trim()) ? tr('কাস্টমারের নাম ও নম্বর দিন', 'Enter the name and number of the customer') : personError(person) ?? (!right ? tr('তারিখ ঠিক করুন', 'Check the days') : !mine.length ? tr('কী ভাড়া দেবেন বাছুন', 'Choose what to rent') : clash.length ? tr(`${clash[0]!.name} এই দিনগুলোতে ভাড়ায় আছে`, `${clash[0]!.name} is taken on these days`) : mine.some((i) => prices[i.id] === null) ? tr('ভাড়া লিখুন', 'Enter the rent') : null)
  return (
    <Sheet wide title={tr('নতুন ভাড়া', 'New rental')} onClose={onClose} foot={<><Button look="main" className="grow" busy={busy} disabled={!!need} onClick={() => work(async () => {
      const { rental } = await post<{ rental: Rental }>('rentals', { uuid: key, ...personBody(person), from_day: r.from, to_day: r.to, deposit: (deposit === undefined ? usual : deposit) ?? 0, note: r.note.trim() || null, bridal_file_id: file, items: mine.map((i) => ({ rental_item_id: i.id, price: prices[i.id] })) })
      await refresh(); navigate(`/rentals/${rental.id}`, { replace: true })
    })}>{tr('ভাড়া বুক করুন', 'Book the rental')}</Button>{need && <p className="w-full text-center text-sm text-soft">{need}</p>}</>}>
      <div className="space-y-5">
        <PersonPick need value={person} onChange={setPerson} />
        <div className="grid grid-cols-2 gap-3"><Field label={tr('কবে নেবেন', 'From')}><Input type="date" min={today()} value={r.from} onChange={(e) => e.target.value && setR({ ...r, from: e.target.value, to: e.target.value > r.to ? e.target.value : r.to })} /></Field><Field label={tr('কবে ফেরত', 'Back on')}><Input type="date" min={r.from} value={r.to} onChange={(e) => e.target.value && setR({ ...r, to: e.target.value })} /></Field></div>
        {KINDS.map((k) => { const rows = things.filter((i) => i.kind === k); return rows.length > 0 && <div key={k}><p className="mb-1 text-sm font-semibold text-accent">{kindWord(k)}</p><ul className="divide-y divide-line border-y border-line bg-white">{rows.map((i) => (
          <li key={i.id} className="flex items-center gap-3 px-3"><div className="grow"><Check checked={i.id in prices} disabled={!!i.taken && !(i.id in prices)} hint={i.taken ? tr(`${date(i.taken)} তারিখে ভাড়ায় আছে`, `Taken on ${date(i.taken)}`) : about(i)} onChange={(on) => setPrices((all) => (on ? { ...all, [i.id]: i.price } : Object.fromEntries(Object.entries(all).filter(([id]) => +id !== i.id))))}>{i.name}</Check></div>{i.id in prices ? <Money aria-label={tr(`${i.name}-এর ভাড়া`, `Rent of ${i.name}`)} className="w-28 shrink-0" value={prices[i.id]!} onChange={(p) => setPrices((all) => ({ ...all, [i.id]: p }))} /> : <span className="text-sm">{taka(i.price)}</span>}</li>))}</ul></div> })}
        {query.data && !things.length && <Empty title={tr('ভাড়ার কোনো জিনিস যোগ করা হয়নি', 'No things for rent yet')}>{tr('আগে "ভাড়ার জিনিস" অংশে গয়না বা ড্রেস যোগ করুন।', 'Add jewellery or dresses under "Things for rent" first.')}</Empty>}
        <Field label={tr('জামানত', 'Deposit')} hint={tr('জিনিস দেওয়ার সময় নেওয়া হবে, ফেরত এলে ফেরত যাবে। এটি আয় নয়।', 'Taken when the things go out and given back with them. It is not income.')}><Money value={deposit === undefined ? usual : deposit} onChange={setDeposit} /></Field>
        <Field label={tr('নোট', 'Note')}><Input value={r.note} maxLength={300} onChange={(e) => setR({ ...r, note: e.target.value })} /></Field>
        {mine.length > 0 && <Rows><Row strong label={tr('মোট ভাড়া', 'Rent')}>{taka(mine.reduce((n, i) => n + (prices[i.id] ?? 0), 0))}</Row></Rows>}
      </div>
    </Sheet>
  )
}

export function RentalView() {
  const { id } = useParams()
  const boot = useBoot()
  const refresh = useRefresh()
  const [ask, setAsk] = useState<'out' | 'back' | 'days' | 'cancel' | null>(null)
  const query = useQuery({ queryKey: ['rental', id], queryFn: () => get<{ rental: Rental }>(`rentals/${id}`) })
  return (
    <>
      <Bar title={query.data ? tr(`ভাড়া নং ${num(query.data.rental.number)}`, `Rental no. ${query.data.rental.number}`) : tr('ভাড়া', 'Rental')} back="/rentals" />
      <Body><Loaded query={query}>{({ rental: r }) => (
        <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_340px]">
          <div className="min-w-0">
            <div className="mb-3 flex flex-wrap items-center gap-3"><RentTag r={r} /><Link to={`/customers/${r.customer.id}`} className="text-lg font-semibold hover:text-brand">{r.customer.name}</Link><a href={`tel:${r.customer.phone}`} className="text-soft">{phone(r.customer.phone)}</a></div>
            <p className="mb-4 text-lg">{span(r.from_day, r.to_day)}{r.status === 'out' && <span className={cx('block text-base', r.late ? 'font-semibold text-bad' : 'text-soft')}>{tr(`ফেরত আসার কথা ${dayLabel(r.to_day)}`, `Due back ${dayLabel(r.to_day)}`)}</span>}{r.back_at && <span className="block text-base text-soft">{tr(`ফেরত এসেছে ${date(r.back_at.slice(0, 10))}, ${clock(r.back_at)}`, `Came back ${date(r.back_at.slice(0, 10))}, ${clock(r.back_at)}`)}</span>}</p>
            {r.note && <p className="mb-4 border-l-4 border-accent bg-white px-4 py-2">{r.note}</p>}
            {r.bridal_file_id && <p className="mb-4"><Link to={`/bridal/${r.bridal_file_id}`} className="font-medium text-brand underline underline-offset-2">{tr('ব্রাইডাল ফাইল দেখুন', 'See the bridal file')}</Link></p>}
            <div className="mb-6 flex flex-wrap gap-2">
              {r.status === 'booked' && <Button look="main" icon={PackageCheck} onClick={() => setAsk('out')}>{tr('জিনিস বুঝিয়ে দিন', 'Hand it out')}</Button>}
              {r.status === 'out' && <Button look="main" icon={Undo2} onClick={() => setAsk('back')}>{tr('ফেরত নিন', 'Take it back')}</Button>}
              {boot.share && r.status === 'out' && <Button icon={MessageCircle} onClick={() => share('rental', r.customer.phone, rentalText(boot, { name: r.customer.name, items: r.lines.map((l) => l.name), day: r.to_day, held: r.held }))}>{tr('ফেরতের কথা মনে করান', 'Remind of the return')}</Button>}
              {(r.status === 'booked' || r.status === 'out') && <><RentPaper r={r} /><Button icon={Pencil} onClick={() => setAsk('days')}>{tr('তারিখ বদলান', 'Change the days')}</Button></>}
              {r.status === 'booked' && <Button look="danger" icon={X} onClick={() => setAsk('cancel')}>{tr('বাতিল', 'Cancel')}</Button>}
            </div>
            <Part title={tr('জিনিস', 'Things')}><ul className="divide-y divide-line border-y border-line bg-white">{r.lines.map((l) => <li key={l.id} className="flex items-start justify-between gap-3 px-4 py-2.5 leading-snug"><span><span className="font-medium">{l.name}</span><span className="block text-sm text-soft">{[about(l), l.note].filter(Boolean).join(', ')}</span>{l.state && <Tag tone={l.state === 'ok' ? 'ok' : 'bad'}>{stateWord(l.state)}</Tag>}</span><span className="font-medium">{taka(l.price)}</span></li>)}</ul></Part>
          </div>
          <div className="min-w-0"><Part title={tr('টাকার হিসাব', 'Money')}><Rows>
            <Row strong label={tr('ভাড়া', 'Rent')}>{taka(r.charge)}</Row>
            {r.bill_id && <Row label={<Link to={`/bills/${r.bill_id}`} className="text-brand underline underline-offset-2">{tr('ভাড়ার বিল', 'Bill of the rent')}</Link>}>{r.due > 0 ? <span className="text-bad">{tr(`বকেয়া ${taka(r.due)}`, `Due ${taka(r.due)}`)}</span> : <span className="text-ok">{tr('পরিশোধিত', 'Paid')}</span>}</Row>}
            <Row label={tr('ঠিক হওয়া জামানত', 'Deposit agreed')}>{taka(r.deposit)}</Row>
            {r.status === 'out' && <Row label={tr('আপনার কাছে জমা', 'You hold')}>{taka(r.held)}</Row>}
            {r.kept > 0 && <Row tone="bad" label={tr('জামানত থেকে কাটা', 'Kept from the deposit')}>{taka(r.kept)}</Row>}
          </Rows><p className="mt-2 text-sm text-soft">{tr('জামানত আয় নয়, ফেরত দেওয়ার টাকা।', 'The deposit is not income; it is to be given back.')}</p></Part></div>
          {ask === 'out' && <HandOut r={r} onClose={() => setAsk(null)} />}
          {ask === 'back' && <TakeBack r={r} onClose={() => setAsk(null)} />}
          {ask === 'days' && <Days r={r} onClose={() => setAsk(null)} />}
          {ask === 'cancel' && <Ask title={tr('ভাড়া বাতিল', 'Cancel the rental')} text={tr('জিনিসগুলো এই দিনে আবার অন্যকে দেওয়া যাবে।', 'The things are free for others on these days.')} yes={tr('বাতিল করুন', 'Cancel it')} danger onYes={async () => { await post(`rentals/${r.id}/cancel`); await refresh() }} onClose={() => setAsk(null)} />}
        </div>
      )}</Loaded></Body>
    </>
  )
}

const Paid = ({ value, onChange, name }: { value: { method: Method; amount: number | null; trx: string }; onChange: (v: { method: Method; amount: number | null; trx: string }) => void; name: string }) => (
  <div><p className="mb-1 text-sm font-medium">{name}</p><div className="grid grid-cols-[1fr_9rem] gap-2"><Select aria-label={tr('কীভাবে দিলেন', 'Paid with')} value={value.method} onChange={(e) => onChange({ ...value, method: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select><Money aria-label={name} value={value.amount} onChange={(amount) => onChange({ ...value, amount })} /></div>{value.method !== 'cash' && !!value.amount && <Input className="mt-1" aria-label="TrxID" placeholder={tr('TrxID (না দিলেও চলে)', 'TrxID (optional)')} value={value.trx} maxLength={60} onChange={(e) => onChange({ ...value, trx: e.target.value })} />}</div>
)
function HandOut({ r, onClose }: { r: Rental; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const person = useQuery({ queryKey: ['customer', r.customer.id], queryFn: () => get<{ customer: { advance: number } }>(`customers/${r.customer.id}`) })
  const [use, setUse] = useState(true)
  const advance = use ? Math.min(person.data?.customer.advance ?? 0, r.charge) : 0
  const [rent, setRent] = useState({ method: 'cash' as Method, amount: r.charge as number | null, trx: '' })
  const [hold, setHold] = useState({ method: 'cash' as Method, amount: r.deposit as number | null, trx: '' })
  useEffect(() => setRent((x) => ({ ...x, amount: r.charge - advance })), [advance, r.charge])
  const over = (rent.amount ?? 0) + advance > r.charge
  const left = r.charge - advance - (rent.amount ?? 0)
  return (
    <Sheet side={false} title={tr('জিনিস বুঝিয়ে দিন', 'Hand it out')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={over} onClick={() => work(async () => {
      await post(`rentals/${r.id}/out`, { payments: [...(advance ? [{ method: 'advance', amount: advance }] : []), ...(rent.amount ? [{ ...rent, trx: rent.trx.trim() || null }] : [])], deposit: hold.amount ? { ...hold, trx: hold.trx.trim() || null } : null })
      await refresh(); onClose()
    })}>{tr('বুঝিয়ে দিয়েছি', 'Handed out')}</Button>}>
      <div className="space-y-4">
        <ul className="divide-y divide-line border-y border-line bg-white">{r.lines.map((l) => <li key={l.id} className="px-4 py-2"><span className="font-medium">{l.name}</span> <span className="text-sm text-soft">{about(l)}</span></li>)}</ul>
        {(person.data?.customer.advance ?? 0) > 0 && r.charge > 0 && <Check checked={use} onChange={setUse}>{tr(`অগ্রিম জমা থেকে ${taka(Math.min(person.data!.customer.advance, r.charge))} নিন`, `Use ${taka(Math.min(person.data!.customer.advance, r.charge))} of their advance`)}</Check>}
        {r.charge > 0 && <Paid name={tr('ভাড়ার টাকা', 'Rent')} value={rent} onChange={setRent} />}
        {over ? <p className="text-sm font-medium text-bad">{tr('ভাড়ার চেয়ে বেশি', 'More than the rent')}</p> : left > 0 && <p className="text-sm font-medium text-bad">{tr(`${taka(left)} বকেয়া থাকবে`, `${taka(left)} stays due`)}</p>}
        <Paid name={tr('জামানত', 'Deposit')} value={hold} onChange={setHold} />
      </div>
    </Sheet>
  )
}
function TakeBack({ r, onClose }: { r: Rental; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [lines, setLines] = useState<Record<number, { state: State; note: string }>>(() => Object.fromEntries(r.lines.map((l) => [l.id, { state: 'ok' as State, note: '' }])))
  const lost = r.lines.filter((l) => lines[l.id]!.state === 'lost').reduce((n, l) => n + l.value, 0)
  const [typed, setTyped] = useState<number | null | undefined>()
  const [method, setMethod] = useState<Method>('cash')
  const charge = (typed === undefined ? lost : typed) ?? 0
  const back = Math.max(0, r.held - charge)
  const set = (id: number, c: Partial<{ state: State; note: string }>) => setLines((all) => ({ ...all, [id]: { ...all[id]!, ...c } }))
  return (
    <Sheet title={tr('ফেরত নিন', 'Take it back')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} onClick={() => work(async () => {
      await post(`rentals/${r.id}/back`, { lines: r.lines.map((l) => ({ id: l.id, state: lines[l.id]!.state, note: lines[l.id]!.note.trim() || null })), charge, method })
      await refresh(); say(back > 0 ? tr(`জামানতের ${taka(back)} কাস্টমারকে দিন।`, `Give ${taka(back)} of the deposit back.`) : tr('ফেরত নেওয়া হয়েছে।', 'Taken back.')); onClose()
    })}>{back > 0 ? tr(`ফেরত নিয়ে ${taka(back)} দিন`, `Take back, give ${taka(back)}`) : tr('ফেরত নিন', 'Take it back')}</Button>}>
      <div className="space-y-4">
        {r.late && <p className="bg-bad-wash px-4 py-2.5 text-bad">{tr(`${date(r.to_day)} তারিখে ফেরত আসার কথা ছিল।`, `It was due back on ${date(r.to_day)}.`)}</p>}
        {r.lines.map((l) => <div key={l.id} className="border-y border-line bg-white px-4 py-3"><p className="mb-2 font-semibold">{l.name}</p><Choice small label={l.name} value={lines[l.id]!.state} onChange={(state) => set(l.id, { state })} options={(['ok', 'damaged', 'lost'] as const).map((s) => ({ value: s, label: stateWord(s) }))} />{lines[l.id]!.state !== 'ok' && <Input className="mt-2" aria-label={tr('কী হয়েছে', 'What happened')} placeholder={tr('কী হয়েছে', 'What happened')} value={lines[l.id]!.note} maxLength={190} onChange={(e) => set(l.id, { note: e.target.value })} />}</div>)}
        <Field label={tr('ক্ষতি বা দেরির জন্য কাটবেন', 'Charge for damage or being late')} hint={charge > r.held ? tr(`জামানতের পরও ${taka(charge - r.held)} বকেয়া বিল হবে।`, `${taka(charge - r.held)} more than the deposit becomes a due bill.`) : undefined}><Money value={typed === undefined ? lost || null : typed} onChange={setTyped} /></Field>
        {back > 0 && <Field label={tr('জামানত কীভাবে ফেরত দেবেন', 'How the deposit is given back')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>}
        <Rows><Row label={tr('জামানত জমা আছে', 'Deposit held')}>{taka(r.held)}</Row>{charge > 0 && <Row label={tr('কাটা', 'Charged')}>{taka(charge)}</Row>}<Row strong label={tr('ফেরত দেবেন', 'To give back')}>{taka(back)}</Row></Rows>
      </div>
    </Sheet>
  )
}
function Days({ r, onClose }: { r: Rental; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [d, setD] = useState({ from: r.from_day, to: r.to_day })
  return (
    <Sheet side={false} title={tr('তারিখ বদলান', 'Change the days')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={d.to < d.from || d.to < today()} onClick={() => work(async () => { await put(`rentals/${r.id}`, { from_day: d.from, to_day: d.to }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="grid grid-cols-2 gap-3"><Field label={tr('কবে নেবেন', 'From')}><Input type="date" disabled={r.status === 'out'} min={today()} value={d.from} onChange={(e) => e.target.value && setD({ ...d, from: e.target.value })} /></Field><Field label={tr('কবে ফেরত', 'Back on')}><Input type="date" min={d.from > today() ? d.from : today()} value={d.to} onChange={(e) => e.target.value && setD({ ...d, to: e.target.value })} /></Field></div>
      <p className="mt-3 text-sm text-soft">{tr('অন্য কারও ভাড়ার সাথে মিলে গেলে বদলাবে না।', 'It does not change when somebody else has it on these days.')}</p>
    </Sheet>
  )
}

/** What the customer signs for: the things, what they are worth, the deposit and the day. */
function RentPaper({ r }: { r: Rental }) {
  const { salon } = useBoot()
  const [place, print] = usePrint()
  return (
    <>
      <Button icon={Printer} onClick={() => print('A4')}>{tr('ভাড়ার কাগজ', 'Rental paper')}</Button>
      {createPortal(
        <div className="w-[210mm] bg-white p-[16mm] text-[11pt] text-black">
          <div className="flex items-start justify-between border-b-2 border-black pb-3"><div>{salon.logo && <img src={salon.logo} alt="" className="mb-2 h-[16mm] object-contain object-left grayscale" />}<p className="text-[16pt] font-bold">{salon.name}</p><p>{[salon.address, phone(salon.phone)].filter(Boolean).join(', ')}</p></div><div className="text-right"><p className="text-[13pt] font-bold">{tr('ভাড়ার কাগজ', 'Rental paper')}</p><p>{tr(`নং ${num(r.number)}`, `No. ${r.number}`)}</p><p>{date(today(), true)}</p></div></div>
          <p className="my-4"><span className="text-[13pt] font-bold">{r.customer.name}</span>, {phone(r.customer.phone)}<br />{span(r.from_day, r.to_day)}</p>
          <table className="w-full border-collapse"><thead><tr className="border-b border-black text-left"><th className="py-1.5">{tr('জিনিস', 'Thing')}</th><th className="text-right">{tr('দাম', 'Worth')}</th><th className="text-right">{tr('ভাড়া', 'Rent')}</th></tr></thead><tbody>{r.lines.map((l) => <tr key={l.id} className="border-b border-black/25"><td className="py-1.5">{l.name}{about(l) && ` (${about(l)})`}</td><td className="text-right">{l.value ? taka(l.value) : ''}</td><td className="text-right">{taka(l.price)}</td></tr>)}
            <tr className="font-bold"><td className="pt-3" colSpan={2}>{tr('মোট ভাড়া', 'Rent')}</td><td className="pt-3 text-right">{taka(r.charge)}</td></tr><tr><td colSpan={2}>{tr('জামানত, জিনিস ফেরত দিলে ফেরত', 'Deposit, given back with the things')}</td><td className="text-right">{taka(r.status === 'out' ? r.held : r.deposit)}</td></tr></tbody></table>
          <p className="mt-6">{tr(`জিনিসগুলো ভালো অবস্থায় বুঝে নিলাম। ${date(r.to_day, true)} তারিখের মধ্যে একই অবস্থায় ফেরত দেব। নষ্ট হলে বা হারালে জামানত থেকে ক্ষতিপূরণ কাটা হবে।`, `I received these things in good condition and will return them the same way by ${date(r.to_day, true)}. Damage or loss is taken from the deposit.`)}</p>
          <div className="mt-24 flex justify-between"><p className="w-[60mm] border-t border-black pt-1 text-center">{tr('কাস্টমারের সই', 'Signature of the customer')}</p><p className="w-[60mm] border-t border-black pt-1 text-center">{tr('পার্লারের পক্ষে', 'For the salon')}</p></div>
        </div>, place)}
    </>
  )
}
