import { useQuery } from '@tanstack/react-query'
import { CalendarPlus, Images, MessageCircle, Pencil, Plus, Trash2, TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import { useNavigate, useParams, useSearchParams, Link } from 'react-router'
import { del, get, post, put, uuid } from '../lib/api'
import { isBoss, serviceOf, useBoot, useRefresh } from '../lib/boot'
import { clock, date, dayLabel, latin, num, percent, phone, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { passText, share } from '../lib/share'
import type { BillHead, Booking, CarePhoto, Customer, FileStatus, Method, Pass } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { BookingSheet } from '../parts/BookingSheet'
import { PickPicture } from '../parts/File'
import { PaySheet } from '../parts/Pay'
import { Photo } from '../parts/Photo'
import { Bar, Body } from '../parts/Shell'
import { Area, Ask, Button, Check, Choice, cx, Empty, Field, FileTag, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, StatusTag, Tabs, Tag, useToast, useWork, type Tone } from '../parts/ui'
import { BillRows } from './Bills'
import { Edit } from './Customers'

interface Formula { id: number; service_id: number | null; day: string; text: string; by: string }
interface Test { id: number; what: string; day: string; result: 'waiting' | 'ok' | 'reaction'; note: string | null; by: string }
type Whole = Customer & {
  advance: number; due: number; spent: number; no_shows: number; visits: number; points: number; referred_by: { id: number; name: string } | null; care: { allergy?: string; skin?: string } | null; favourite: { id: number; name: string; times: number } | null
  bookings: Booking[]; bills: BillHead[]; files: { id: number; number: number; status: FileStatus }[]; passes: Pass[]; formulas: Formula[]; tests: Test[]; photos: CarePhoto[]
}
const TABS = () => [['all', tr('বুকিং ও বিল', 'Bookings and bills')], ['club', tr('প্যাকেজ ও জমা', 'Packages and balance')], ['care', tr('ত্বক, চুল ও রং', 'Skin, hair and colour')], ['photos', tr('আগে-পরের ছবি', 'Before and after')]] as const

export default function CustomerPage() {
  const { id } = useParams()
  const boot = useBoot()
  const navigate = useNavigate()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'all'
  const [edit, setEdit] = useState(false)
  const query = useQuery({ queryKey: ['customer', Number(id)], queryFn: () => get<{ customer: Whole }>(`customers/${id}`) })
  return (
    <>
      <Bar title={query.data?.customer.name ?? tr('কাস্টমার', 'Customer')} back="/customers" />
      <Tabs label={tr('কাস্টমারের তথ্যের ভাগ', 'Parts of the profile')} value={tab} onChange={(t) => setParams({ tab: t }, { replace: true })} tabs={TABS() as readonly (readonly [string, string])[]} />
      <Body>
        <Loaded query={query}>{({ customer: c }) => (
          <>
            <div className="mb-4 flex flex-wrap items-center gap-3">
              <div className="leading-snug">{c.phone && <a href={`tel:${c.phone}`} className="text-lg font-semibold text-brand underline underline-offset-2">{phone(c.phone)}</a>}
                <p className="text-sm text-soft">{[c.birthday && tr(`জন্মদিন ${date(`2024-${c.birthday}`)}`, `Birthday ${date(`2024-${c.birthday}`)}`), c.favourite && tr(`বেশি কাজ করান ${c.favourite.name}-কে দিয়ে (${num(c.favourite.times)} বার)`, `Mostly served by ${c.favourite.name} (${c.favourite.times} times)`), c.referred_by && tr(`পাঠিয়েছেন ${c.referred_by.name}`, `Sent by ${c.referred_by.name}`)].filter(Boolean).join(' · ')}</p></div>
              {c.is_blocked && <Tag tone="bad">{tr('ব্লক করা', 'Blocked')}</Tag>}
              <div className="flex flex-wrap gap-2 sm:ml-auto"><Button icon={Pencil} onClick={() => setEdit(true)}>{tr('তথ্য বদলান', 'Change')}</Button><Button look="main" icon={CalendarPlus} onClick={() => navigate(`/bookings/new?customer=${c.id}&name=${encodeURIComponent(c.name)}&phone=${c.phone ?? ''}`)}>{tr('বুকিং দিন', 'Book')}</Button></div>
            </div>
            {c.care?.allergy && <p className="mb-4 flex items-start gap-2 bg-bad-wash px-4 py-2.5 font-medium text-bad"><TriangleAlert size={20} className="mt-0.5 shrink-0" aria-hidden />{tr('এলার্জি', 'Allergy')}: {c.care.allergy}</p>}
            {c.note && <p className="mb-5 border-l-4 border-accent bg-white px-4 py-2">{c.note}</p>}
            {{ all: <History c={c} />, club: <Balance c={c} />, care: <Care c={c} />, photos: <Pictures c={c} /> }[tab] ?? <History c={c} />}
            {edit && <Edit old={c} sent={c.referred_by} first={!c.bills.length} onClose={() => setEdit(false)} />}
            {boot.running || <p className="text-sm text-soft">{tr('প্যাকেজের মেয়াদ শেষ, তাই নতুন কিছু লেখা যাবে না।', 'The package has ended, so nothing new can be written.')}</p>}
          </>
        )}</Loaded>
      </Body>
    </>
  )
}

function History({ c }: { c: Whole }) {
  const [open, setOpen] = useState<number | null>(null)
  return (
    <>
      <dl className="mb-7 grid grid-cols-2 border-y border-rule bg-white sm:grid-cols-5 [&>div]:border-line [&>div]:px-4 [&>div]:py-3 sm:[&>div+div]:border-l">
        {[[tr('এসেছেন', 'Visits'), num(c.visits)], [tr('আসেননি', 'No-shows'), num(c.no_shows)], [tr('মোট খরচ', 'Spent'), taka(c.spent)], [tr('অগ্রিম জমা', 'In advance'), taka(c.advance)], [tr('বকেয়া', 'Due'), taka(c.due)]].map(([a, b], n) => <div key={a}><dt className="text-sm text-soft">{a}</dt><dd className={n === 4 && c.due > 0 ? 'text-lg font-bold text-bad' : 'text-lg font-bold'}>{b}</dd></div>)}
      </dl>
      {c.files.length > 0 && <Part title={tr('ব্রাইডাল ফাইল', 'Bridal files')}><ul className="divide-y divide-line border-y border-line bg-white">{c.files.map((f) => <li key={f.id}><Link to={`/bridal/${f.id}`} className="flex min-h-12 items-center justify-between gap-3 px-4 hover:bg-wash"><span className="font-medium">{tr(`ফাইল নং ${num(f.number)}`, `File no. ${f.number}`)}</span><FileTag status={f.status} /></Link></li>)}</ul></Part>}
      <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
        <Part title={tr('বুকিং', 'Bookings')}>{c.bookings.length ? <ul className="divide-y divide-line border-y border-line bg-white">{c.bookings.map((b) => <li key={b.id}><button type="button" onClick={() => setOpen(b.id)} className="flex min-h-13 w-full items-center justify-between gap-3 px-4 py-2 text-left hover:bg-wash"><span className="leading-snug"><span className="block font-medium">{dayLabel(b.day)}, {clock(b.starts_at)}</span><span className="block text-sm text-soft">{b.items.map((i) => i.name).join(', ')}</span></span><StatusTag status={b.status} /></button></li>)}</ul> : <Empty title={tr('কোনো বুকিং নেই', 'No bookings')} />}</Part>
        <Part title={tr('বিল', 'Bills')}>{c.bills.length ? <BillRows bills={c.bills} /> : <Empty title={tr('কোনো বিল নেই', 'No bills')} />}</Part>
      </div>
      {open !== null && <BookingSheet id={open} onClose={() => setOpen(null)} />}
    </>
  )
}

// ---------------------------------------------------------------- packages, points and the balance

const passTag = (p: Pass): [Tone, string] => p.status === 'live' ? (p.ends_on && p.ends_on < today() ? ['bad', tr('মেয়াদ শেষ', 'Expired')] : p.kind === 'pass' && !p.items.some((i) => i.left > 0) ? ['plain', tr('সব ব্যবহার হয়েছে', 'All used')] : ['ok', tr('চালু', 'Running')]) : ({ ended: ['plain', tr('শেষ', 'Ended')], void: ['bad', tr('বাতিল', 'Void')], returned: ['bad', tr('ফেরত দেওয়া', 'Given back')] } as Record<string, [Tone, string]>)[p.status]!

function Balance({ c }: { c: Whole }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [ask, setAsk] = useState<'top' | 'back' | 'points' | null>(null)
  const [over, setOver] = useState<Pass | null>(null)
  const [longer, setLonger] = useState<Pass | null>(null)
  const { points: rule, topups } = boot.settings
  return (
    <>
      <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_340px]">
        <Part title={tr('প্যাকেজ ও মেম্বারশিপ', 'Packages and memberships')} extra={<Button small icon={Plus} onClick={() => navigate(`/bills/new?customer=${c.id}&name=${encodeURIComponent(c.name)}&phone=${c.phone ?? ''}&sell=1`)}>{tr('নতুন বিক্রি', 'Sell one')}</Button>}>
          {c.passes.length ? <ul className="divide-y divide-line border-y border-line bg-white">{c.passes.map((p) => { const [tone, word] = passTag(p); return (
            <li key={p.id} className="px-4 py-3">
              <div className="flex items-start justify-between gap-3"><div className="leading-snug"><p className="font-semibold">{p.name}</p><p className="text-sm text-soft">{[p.kind === 'member' && tr(`${percent(p.discount)} ছাড়`, `${percent(p.discount)} off`), p.ends_on ? tr(`${date(p.starts_on)} থেকে ${date(p.ends_on, true)}`, `${date(p.starts_on)} to ${date(p.ends_on, true)}`) : tr(`${date(p.starts_on, true)} থেকে, মেয়াদ নেই`, `From ${date(p.starts_on, true)}, no last day`)].filter(Boolean).join(' · ')}</p></div><Tag tone={tone}>{word}</Tag></div>
              {p.items.map((i) => <div key={i.id} className="mt-2"><p className="flex justify-between gap-3 text-sm"><span>{i.name}</span><span className="font-medium">{tr(`${num(i.qty)}টির মধ্যে বাকি ${num(i.left)}`, `${i.left} of ${i.qty} left`)}</span></p><div className="mt-1 flex gap-1" aria-hidden>{i.qty <= 20 && Array.from({ length: i.qty }, (_, n) => <span key={n} className={cx('h-2 max-w-10 grow border', n < i.qty - i.left ? 'border-rule bg-rule' : 'border-ok bg-ok')} />)}</div></div>)}
              <div className="mt-2 flex flex-wrap items-center gap-2">
                <Link to={`/bills/${p.bill_id}`} className="mr-2 text-sm font-medium text-brand underline underline-offset-2">{tr('বিল দেখুন', 'See the bill')}</Link>
                {p.status === 'live' && boot.share && p.kind === 'pass' && p.items.some((i) => i.left > 0) && <Button small icon={MessageCircle} onClick={() => share('pass', c.phone, passText(boot, c.name, p))}>{tr('কত বাকি জানান', 'Tell what is left')}</Button>}
                {p.status === 'live' && isBoss(boot) && p.kind === 'pass' && p.ends_on && <Button small onClick={() => setLonger(p)}>{tr('মেয়াদ বাড়ান', 'Give more time')}</Button>}
                {p.status === 'live' && isBoss(boot) && p.left > 0 && <Button small look="danger" onClick={() => setOver(p)}>{tr('ফেরত নিন', 'Take it back')}</Button>}
              </div>
              {p.status === 'live' && p.left > 0 && <p className="mt-1 text-sm text-soft">{tr(`${taka(p.left)}-এর সেবা এখনো বাকি, তাই এটি আয় নয়, আপনার দায়।`, `Service worth ${taka(p.left)} is still owed, so that is not income yet.`)}</p>}
            </li>) })}</ul> : <Empty title={tr('কোনো প্যাকেজ বা মেম্বারশিপ নেই', 'No package or membership')} />}
        </Part>
        <div>
          <Part title={tr('অগ্রিম জমা', 'Money in advance')}>
            <Rows><Row strong label={tr('জমা আছে', 'Balance')}>{taka(c.advance)}</Row></Rows>
            <div className="mt-3 flex flex-wrap gap-2"><Button look="main" onClick={() => setAsk('top')}>{tr('টাকা জমা নিন', 'Take a top-up')}</Button>{c.advance > 0 && isBoss(boot) && <Button onClick={() => setAsk('back')}>{tr('ফেরত দিন', 'Give it back')}</Button>}</div>
            {rule.on && topups.length > 0 && <p className="mt-2 text-sm text-soft">{[...topups].sort((a, b) => a.from - b.from).map((t) => tr(`${taka(t.from)} জমায় ${num(t.points)} পয়েন্ট`, `${t.points} points for ${taka(t.from)}`)).join(', ')}</p>}
          </Part>
          {(rule.on || c.points > 0) && <Part title={tr('পয়েন্ট', 'Points')}><Rows><Row strong label={tr('জমা পয়েন্ট', 'Points')}>{num(c.points)}</Row></Rows><p className="mt-2 text-sm text-soft">{tr(`পরের বিলে ${taka(c.points * 100)} ছাড় হিসেবে ব্যবহার করা যাবে।`, `Good for ${taka(c.points * 100)} off a later bill.`)}</p>{isBoss(boot) && <Button small className="mt-2" onClick={() => setAsk('points')}>{tr('পয়েন্ট ঠিক করুন', 'Correct the points')}</Button>}</Part>}
        </div>
      </div>
      {ask === 'top' && <PaySheet title={tr('টাকা জমা নিন', 'Take a top-up')} start={null} hint={tr('সেবা নেওয়ার আগ পর্যন্ত এটি কাস্টমারের টাকা, আয় নয়।', 'Until it is used this is money of the customer, not income.')} onPay={async (body) => { await post(`customers/${c.id}/topup`, body); await refresh(); say(tr('জমা হয়েছে।', 'It was recorded.')) }} onClose={() => setAsk(null)} />}
      {ask === 'back' && <GiveBack customer={c} onClose={() => setAsk(null)} />}
      {ask === 'points' && <FixPoints c={c} onClose={() => setAsk(null)} />}
      {over && <ReturnPass pass={over} onClose={() => setOver(null)} />}
      {longer && <Extend pass={longer} onClose={() => setLonger(null)} />}
    </>
  )
}

function GiveBack({ customer, onClose }: { customer: Whole; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(customer.advance)
  const [method, setMethod] = useState<Method>('cash')
  const [reason, setReason] = useState('')
  return (
    <Sheet side={false} title={tr('অগ্রিম ফেরত', 'Give the advance back')} onClose={onClose} foot={<Button look="danger" className="grow" busy={busy} disabled={!amount || amount > customer.advance || reason.trim().length < 3} onClick={() => work(async () => { await post(`customers/${customer.id}/return-advance`, { uuid: key, method, amount, reason: reason.trim() }); await refresh(); say(tr('ফেরত লেখা হয়েছে।', 'It was recorded.')); onClose() })}>{tr('ফেরত দিন', 'Give it back')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('টাকা', 'Amount')} hint={tr(`জমা আছে ${taka(customer.advance)}`, `Held: ${taka(customer.advance)}`)}><Money value={amount} onChange={setAmount} /></Field>
        <Field label={tr('কীভাবে ফেরত', 'Paid back with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
        <Field label={tr('কারণ', 'Reason')}><Input value={reason} maxLength={190} onChange={(e) => setReason(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}

function ReturnPass({ pass, onClose }: { pass: Pass; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(pass.left)
  const [method, setMethod] = useState<Method>('cash')
  const [reason, setReason] = useState('')
  const over = (amount ?? 0) > pass.left
  return (
    <Sheet side={false} title={pass.name} onClose={onClose} foot={<Button look="danger" className="grow" busy={busy} disabled={amount === null || over || reason.trim().length < 3} onClick={() => work(async () => { await post(`passes/${pass.id}/return`, { uuid: key, method, amount, reason: reason.trim() }); await refresh(); say(tr('ফেরত লেখা হয়েছে।', 'It was recorded.')); onClose() })}>{tr('ফেরত নিন', 'Take it back')}</Button>}>
      <div className="space-y-4">
        <p>{tr(`এখনো ${taka(pass.left)}-এর সেবা বাকি আছে। ফেরত নিলে এটি আর ব্যবহার করা যাবে না।`, `Service worth ${taka(pass.left)} is left. It can no longer be used afterwards.`)}</p>
        <Field label={tr('কত টাকা ফেরত দিচ্ছেন', 'Money given back')} hint={tr('কম দিলে বাকিটুকু আয় হিসেবে ধরা হবে।', 'What you keep counts as income.')} error={over && tr(`সর্বোচ্চ ${taka(pass.left)}`, `At most ${taka(pass.left)}`)}><Money value={amount} onChange={setAmount} /></Field>
        <Field label={tr('কীভাবে ফেরত', 'Paid back with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
        <Field label={tr('কারণ', 'Reason')}><Input value={reason} maxLength={190} onChange={(e) => setReason(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}

function Extend({ pass, onClose }: { pass: Pass; onClose: () => void }) {
  const refresh = useRefresh()
  const [day, setDay] = useState('')
  return <Ask title={tr('মেয়াদ বাড়ান', 'Give more time')} text={tr(`${pass.name}: এখন ${date(pass.ends_on!, true)} পর্যন্ত`, `${pass.name}: now until ${date(pass.ends_on!, true)}`)} reason={tr('কারণ', 'Reason')} yes={tr('বাড়ান', 'Extend')} onClose={onClose} onYes={async (reason) => { await post(`passes/${pass.id}/extend`, { ends_on: day, reason }); await refresh() }}><Field label={tr('নতুন শেষ দিন', 'New last day')}><Input type="date" min={pass.ends_on! > today() ? pass.ends_on! : today()} value={day} onChange={(e) => setDay(e.target.value)} /></Field></Ask>
}

function FixPoints({ c, onClose }: { c: Whole; onClose: () => void }) {
  const refresh = useRefresh()
  const [way, setWay] = useState<1 | -1>(1)
  const [n, setN] = useState('')
  const points = /^\d{1,5}$/.test(latin(n).trim()) ? +latin(n) * way : 0
  return (
    <Ask title={tr('পয়েন্ট ঠিক করুন', 'Correct the points')} text={tr(`এখন আছে ${num(c.points)}`, `Now ${c.points}`)} reason={tr('কারণ', 'Reason')} yes={tr('সংরক্ষণ করুন', 'Save')} onClose={onClose} onYes={async (note) => { await post(`customers/${c.id}/points`, { points, note }); await refresh() }}>
      <div className="grid grid-cols-[auto_1fr] gap-2"><Choice label={tr('যোগ বা বিয়োগ', 'Add or take')} value={way} onChange={setWay} options={[{ value: 1, label: tr('যোগ', 'Add') }, { value: -1, label: tr('বিয়োগ', 'Take') }]} /><Input inputMode="numeric" aria-label={tr('কত পয়েন্ট', 'How many points')} value={n} maxLength={5} onChange={(e) => setN(e.target.value)} /></div>
    </Ask>
  )
}

// ---------------------------------------------------------------- skin, hair and colour

const testTag = (r: Test['result']): [Tone, string] => ({ waiting: ['wait', tr('ফলের অপেক্ষা', 'Waiting')], ok: ['ok', tr('সমস্যা হয়নি', 'No reaction')], reaction: ['bad', tr('রিঅ্যাকশন হয়েছে', 'Reaction')] } as const)[r] as [Tone, string]

function Care({ c }: { c: Whole }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [ask, setAsk] = useState<'care' | 'formula' | null>(null)
  const [test, setTest] = useState<Test | 'new' | null>(null)
  const [out, setOut] = useState<Formula | null>(null)
  return (
    <>
      <p className="mb-5 text-sm text-soft">{tr('এই তথ্য এনক্রিপ্ট করে রাখা হয়। স্টাফ শুধু কাজের দিন নিজের কাস্টমারেরটুকু দেখেন।', 'This is kept encrypted. Staff see it only on the day of the work, and only of whom they serve.')}</p>
      <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
        <div>
          <Part title={tr('এলার্জি ও ত্বক', 'Allergies and skin')} extra={<Button small icon={Pencil} onClick={() => setAsk('care')}>{tr('লিখুন', 'Write')}</Button>}>
            {c.care ? <dl className="divide-y divide-line border-y border-line bg-white">{([['allergy', tr('এলার্জি', 'Allergies')], ['skin', tr('ত্বক ও চুল', 'Skin and hair')]] as const).map(([k, name]) => c.care?.[k] && <div key={k} className="px-4 py-2.5"><dt className="text-sm text-soft">{name}</dt><dd className={cx('whitespace-pre-line', k === 'allergy' && 'font-medium text-bad')}>{c.care[k]}</dd></div>)}</dl> : <Empty title={tr('কিছু লেখা নেই', 'Nothing written')} />}
          </Part>
          <Part title={tr('প্যাচ টেস্ট', 'Patch tests')} extra={<Button small icon={Plus} onClick={() => setTest('new')}>{tr('টেস্ট লিখুন', 'Add a test')}</Button>}>
            {c.tests.length ? <ul className="divide-y divide-line border-y border-line bg-white">{c.tests.map((t) => { const [tone, word] = testTag(t.result); return <li key={t.id}><button type="button" onClick={() => setTest(t)} className="flex w-full items-start justify-between gap-3 px-4 py-2.5 text-left leading-snug hover:bg-wash"><span><span className="font-medium">{t.what}</span><span className="block text-sm text-soft">{[date(t.day, true), t.by, t.note].filter(Boolean).join(' · ')}</span></span><Tag tone={tone}>{word}</Tag></button></li> })}</ul> : <Empty title={tr('কোনো টেস্ট করা হয়নি', 'No tests yet')}>{tr('রং বা কেমিক্যালের অন্তত এক দিন আগে কানের পেছনে বা হাতের ভাঁজে টেস্ট করে ফল লিখুন।', 'Test behind the ear or in the elbow at least a day before colour or chemicals, and write down the result.')}</Empty>}
          </Part>
        </div>
        <Part title={tr('রঙের ফর্মুলা', 'Colour formulas')} extra={<Button small icon={Plus} onClick={() => setAsk('formula')}>{tr('ফর্মুলা লিখুন', 'Add a formula')}</Button>}>
          {c.formulas.length ? <ul className="divide-y divide-line border-y border-line bg-white">{c.formulas.map((f) => { const s = serviceOf(boot, f.service_id); return <li key={f.id} className="flex items-start gap-3 px-4 py-2.5"><div className="grow leading-snug"><p className="whitespace-pre-line">{f.text}</p><p className="mt-0.5 text-sm text-soft">{[date(f.day, true), s && named(s), f.by].filter(Boolean).join(' · ')}</p></div><Button look="quiet" small icon={Trash2} aria-label={tr('মুছুন', 'Delete')} onClick={() => setOut(f)} /></li> })}</ul> : <Empty title={tr('কোনো ফর্মুলা লেখা নেই', 'No formulas yet')}>{tr('শেষবার কোন শেড কতটুকু মেশানো হয়েছিল লিখে রাখলে পরের বার একই রং হবে।', 'Write which shades were mixed and how much, and the colour is the same next time.')}</Empty>}
        </Part>
      </div>
      {ask === 'care' && <CareEdit c={c} onClose={() => setAsk(null)} />}
      {ask === 'formula' && <FormulaEdit c={c} onClose={() => setAsk(null)} />}
      {test && <TestEdit c={c} old={test === 'new' ? undefined : test} onClose={() => setTest(null)} />}
      {out && <Ask title={tr('ফর্মুলা মুছবেন?', 'Delete the formula?')} text={out.text} yes={tr('মুছুন', 'Delete')} danger onYes={async () => { await del(`formulas/${out.id}`); await refresh() }} onClose={() => setOut(null)} />}
    </>
  )
}
function CareEdit({ c, onClose }: { c: Whole; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ allergy: c.care?.allergy ?? '', skin: c.care?.skin ?? '' })
  return (
    <Sheet title={tr('এলার্জি ও ত্বক', 'Allergies and skin')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} onClick={() => work(async () => { await put(`customers/${c.id}/care`, { allergy: row.allergy.trim() || null, skin: row.skin.trim() || null }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('এলার্জি', 'Allergies')} hint={tr('বিল ও বুকিংয়ের পাতায় লাল রঙে দেখা যাবে।', 'Shown in red with bookings and bills.')}><Area rows={3} value={row.allergy} maxLength={500} onChange={(e) => setRow({ ...row, allergy: e.target.value })} /></Field>
        <Field label={tr('ত্বক ও চুলের ধরন', 'Skin and hair')}><Area rows={4} value={row.skin} maxLength={1000} onChange={(e) => setRow({ ...row, skin: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}
function FormulaEdit({ c, onClose }: { c: Whole; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ service_id: 0, day: today(), text: '' })
  return (
    <Sheet title={tr('রঙের ফর্মুলা', 'Colour formula')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.text.trim() || !row.day} onClick={() => work(async () => { await post(`customers/${c.id}/formulas`, { ...row, service_id: row.service_id || null, text: row.text.trim() }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কী কী মেশানো হয়েছে', 'What was mixed')}><Area rows={4} value={row.text} maxLength={1000} placeholder={tr('যেমন: 6.7 শেড ৪০ গ্রাম, 5.0 শেড ২০ গ্রাম, ২০ ভলিউম ডেভেলপার ৯০ মিলি, ৩৫ মিনিট', 'For example: shade 6.7 40 g, 5.0 20 g, 20 volume developer 90 ml, 35 minutes')} onChange={(e) => setRow({ ...row, text: e.target.value })} autoFocus /></Field>
        <Field label={tr('কোন সার্ভিসের', 'For which service')}><Select value={row.service_id} onChange={(e) => setRow({ ...row, service_id: +e.target.value })}><option value={0}>{tr('যেকোনো', 'Any')}</option>{boot.services.filter((s) => s.is_active).map((s) => <option key={s.id} value={s.id}>{named(s)}</option>)}</Select></Field>
        <Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={row.day} onChange={(e) => setRow({ ...row, day: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}
function TestEdit({ c, old, onClose }: { c: Whole; old?: Test; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ what: old?.what ?? '', day: old?.day ?? today(), result: old?.result ?? ('waiting' as Test['result']), note: old?.note ?? '' })
  return (
    <Sheet title={tr('প্যাচ টেস্ট', 'Patch test')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.what.trim() || !row.day} onClick={() => work(async () => { const body = { ...row, what: row.what.trim(), note: row.note.trim() || null }; await (old ? put(`customers/${c.id}/tests/${old.id}`, body) : post(`customers/${c.id}/tests`, body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কী দিয়ে টেস্ট', 'Tested with')}><Input value={row.what} maxLength={120} onChange={(e) => setRow({ ...row, what: e.target.value })} /></Field>
        <Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={row.day} onChange={(e) => setRow({ ...row, day: e.target.value })} /></Field>
        <Choice wrap label={tr('ফল', 'Result')} value={row.result} onChange={(result) => setRow({ ...row, result })} options={(['waiting', 'ok', 'reaction'] as const).map((r) => ({ value: r, label: testTag(r)[1] }))} />
        <Field label={tr('নোট', 'Note')}><Area value={row.note} maxLength={500} onChange={(e) => setRow({ ...row, note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- pictures

function Pictures({ c }: { c: Whole }) {
  const [file, setFile] = useState<File | null>(null)
  const [open, setOpen] = useState<CarePhoto | null>(null)
  const days = [...new Set(c.photos.map((p) => p.day))]
  return (
    <>
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><p className="max-w-xl text-sm text-soft">{tr('ছবি এনক্রিপ্ট করে রাখা হয়। কাস্টমার রাজি না হলে ছবি তুলবেন না, আর প্রচারে দিতে হলে আলাদা অনুমতি লাগবে।', 'Pictures are kept encrypted. Take none without a yes from the customer; promotion needs a separate yes.')}</p><PickPicture onPick={setFile}>{tr('ছবি যোগ করুন', 'Add a picture')}</PickPicture></div>
      {!c.photos.length && <Empty title={tr('এখনো কোনো ছবি নেই', 'No pictures yet')} />}
      {days.map((day) => <Part key={day} title={day ? date(day, true) : tr('তারিখ নেই', 'No date')}><ul className="grid grid-cols-2 gap-3 sm:grid-cols-4">{c.photos.filter((p) => p.day === day).sort((a, b) => b.kind.localeCompare(a.kind)).map((p) => <li key={p.uuid}><button type="button" onClick={() => setOpen(p)} className="block w-full text-left"><Photo uuid={p.uuid} alt={p.kind === 'before' ? tr('আগের ছবি', 'Before') : tr('পরের ছবি', 'After')} className="aspect-[3/4] w-full object-cover" /><span className="mt-1 flex items-center justify-between gap-2 text-sm"><span className="font-semibold">{p.kind === 'before' ? tr('আগে', 'Before') : tr('পরে', 'After')}</span><span className={p.consent === 'promo' ? 'text-ok' : 'text-soft'}>{p.consent === 'promo' ? (p.is_shown ? tr('পেজে আছে', 'On the page') : tr('প্রচারে অনুমতি', 'For promotion')) : tr('শুধু রেকর্ড', 'Record only')}</span></span></button></li>)}</ul></Part>)}
      {file && <AddPhoto c={c} file={file} onClose={() => setFile(null)} />}
      {open && <PhotoSheet photo={open} onClose={() => setOpen(null)} />}
    </>
  )
}
function AddPhoto({ c, file, onClose }: { c: Whole; file: File; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [url] = useState(() => URL.createObjectURL(file))
  const [row, setRow] = useState({ kind: 'after' as 'before' | 'after', consent: 'record' as 'record' | 'promo', agreed: false, service_id: 0, note: '' })
  const send = () => work(async () => {
    const body = new FormData()
    body.append('file', file)
    for (const [k, v] of Object.entries({ kind: row.kind, consent: row.consent, agreed: row.agreed ? '1' : '0', note: row.note.trim(), service_id: row.service_id ? String(row.service_id) : '' })) if (v) body.append(k, v)
    await post(`customers/${c.id}/photos`, body)
    await refresh()
    onClose()
  })
  return (
    <Sheet title={tr('ছবি যোগ', 'Add a picture')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.agreed} onClick={send}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <img src={url} alt={tr('বাছাই করা ছবি', 'The chosen picture')} className="mx-auto max-h-56 object-contain" />
        <Choice label={tr('আগে না পরে', 'Before or after')} value={row.kind} onChange={(kind) => setRow({ ...row, kind })} options={[{ value: 'before', label: tr('কাজের আগে', 'Before') }, { value: 'after', label: tr('কাজের পরে', 'After') }]} />
        <Field label={tr('কোন সার্ভিসের', 'Which service')}><Select value={row.service_id} onChange={(e) => setRow({ ...row, service_id: +e.target.value })}><option value={0}>{tr('বলা নেই', 'Not said')}</option>{boot.services.filter((s) => s.is_active).map((s) => <option key={s.id} value={s.id}>{named(s)}</option>)}</Select></Field>
        <div><p className="mb-1 text-sm font-medium">{tr('কাস্টমার কিসের অনুমতি দিয়েছেন', 'What the customer allowed')}</p><Choice wrap label={tr('অনুমতি', 'Consent')} value={row.consent} onChange={(consent) => setRow({ ...row, consent, agreed: false })} options={[{ value: 'record', label: tr('শুধু রেকর্ড রাখতে', 'Only for the record') }, { value: 'promo', label: tr('প্রচারে ব্যবহার করতে', 'For promotion') }]} /></div>
        <Check checked={row.agreed} onChange={(agreed) => setRow({ ...row, agreed })}>{row.consent === 'promo' ? tr(`${c.name} এই ছবি প্রচারে ব্যবহারের অনুমতি দিয়েছেন`, `${c.name} allowed this picture for promotion`) : tr(`${c.name} এই ছবি রেকর্ডে রাখার অনুমতি দিয়েছেন`, `${c.name} allowed keeping this picture`)}</Check>
      </div>
    </Sheet>
  )
}
export function PhotoSheet({ photo, who, onClose }: { photo: CarePhoto; who?: Customer; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [p, setP] = useState(photo)
  const [ask, setAsk] = useState<'promo' | 'delete' | null>(null)
  const change = (body: object) => work(async () => { setP((await put<{ photo: CarePhoto }>(`photos/${p.uuid}`, body)).photo); await refresh() })
  const s = serviceOf(boot, p.service_id)
  return (
    <Sheet title={[p.kind === 'before' ? tr('আগে', 'Before') : tr('পরে', 'After'), who?.name].filter(Boolean).join(', ')} onClose={onClose} foot={<><Button look="danger" icon={Trash2} onClick={() => setAsk('delete')}>{tr('ছবি মুছুন', 'Delete it')}</Button><Button onClick={onClose}>{tr('ঠিক আছে', 'Done')}</Button></>}>
      <Photo uuid={p.uuid} alt={tr('কাস্টমারের ছবি', 'Picture of the customer')} className="mx-auto max-h-[55dvh] min-h-48 max-w-full object-contain" />
      <p className="my-3 text-sm text-soft">{[p.day && date(p.day, true), s && named(s), p.note].filter(Boolean).join(' · ')}</p>
      <Rows><Row label={tr('অনুমতি', 'Consent')}>{p.consent === 'promo' ? tr('প্রচারে ব্যবহার করা যাবে', 'May be used for promotion') : tr('শুধু রেকর্ড', 'Record only')}{p.consent_at && <span className="block text-sm font-normal text-soft">{date(p.consent_at, true)}</span>}</Row></Rows>
      <div className="mt-3">{p.consent === 'promo' ? <>
        <Check checked={p.is_shown} disabled={busy} onChange={(is_shown) => void change({ is_shown })} hint={tr('সবাই দেখতে পাবেন। কাস্টমারের নাম দেখানো হয় না।', 'Everybody can see it. The name is never shown.')}>{tr('অনলাইন বুকিং পেজে দেখান', 'Show it on the booking page')}</Check>
        <Button small busy={busy} onClick={() => change({ consent: 'record' })}>{tr('প্রচারের অনুমতি তুলে নিয়েছেন', 'They took the permission back')}</Button>
      </> : <Button small busy={busy} onClick={() => setAsk('promo')}>{tr('প্রচারের অনুমতি পেয়েছি', 'They allowed promotion')}</Button>}</div>
      {who && <Link to={`/customers/${who.id}?tab=photos`} className="mt-4 inline-block font-medium text-brand underline underline-offset-2">{tr('কাস্টমারের পাতা', 'Page of the customer')}</Link>}
      {ask === 'promo' && <Ask title={tr('প্রচারে ব্যবহারের অনুমতি', 'Permission for promotion')} text={tr('কাস্টমার নিজে বলেছেন যে এই ছবি পেজে বা প্রচারে দেওয়া যাবে?', 'Did the customer say that this picture may be shown in public?')} yes={tr('হ্যাঁ, বলেছেন', 'Yes')} onYes={() => change({ consent: 'promo', agreed: true })} onClose={() => setAsk(null)} />}
      {ask === 'delete' && <Ask title={tr('ছবি মুছবেন?', 'Delete the picture?')} text={tr('ছবিটি একেবারে মুছে যাবে, ফেরানো যাবে না।', 'It is gone for good.')} yes={tr('মুছুন', 'Delete')} danger onYes={async () => { await del(`photos/${p.uuid}`); await refresh(); onClose() }} onClose={() => setAsk(null)} />}
    </Sheet>
  )
}

interface Shown extends CarePhoto { customer: Customer }
/** Every picture that may be used for promotion, and which of them stand on the booking page. */
export function Gallery() {
  const query = useQuery({ queryKey: ['gallery'], queryFn: () => get<{ photos: Shown[] }>('gallery') })
  const [open, setOpen] = useState<Shown | null>(null)
  return (
    <>
      <Bar title={tr('প্রচারের গ্যালারি', 'Promotion gallery')} />
      <Body>
        <p className="mb-5 max-w-2xl text-soft">{tr('শুধু যেসব ছবির জন্য কাস্টমার প্রচারের অনুমতি দিয়েছেন সেগুলোই এখানে আছে। যেগুলো বাছবেন সেগুলো অনলাইন বুকিং পেজে দেখা যাবে।', 'Only pictures the customer allowed for promotion are here. Those you choose are shown on the booking page.')}</p>
        <Loaded query={query}>{({ photos }) => photos.length ? <ul className="grid grid-cols-2 gap-4 sm:grid-cols-4">{photos.map((p) => <li key={p.uuid}><button type="button" onClick={() => setOpen(p)} className="block w-full text-left"><Photo uuid={p.uuid} alt={p.kind === 'before' ? tr('আগের ছবি', 'Before') : tr('পরের ছবি', 'After')} className="aspect-[3/4] w-full object-cover" /><span className="mt-1 block leading-snug"><span className="font-semibold">{p.kind === 'before' ? tr('আগে', 'Before') : tr('পরে', 'After')}</span> <span className="text-sm text-soft">{p.customer.name}</span>{p.is_shown && <span className="block"><Tag tone="ok">{tr('পেজে আছে', 'On the page')}</Tag></span>}</span></button></li>)}</ul>
          : <Empty title={tr('প্রচারের অনুমতি আছে এমন ছবি নেই', 'No pictures allowed for promotion')}><Images className="mx-auto my-2 text-accent" aria-hidden />{tr('কাস্টমারের পাতার "আগে-পরের ছবি" ভাগে ছবি যোগ করার সময় অনুমতির ধরন বাছুন।', 'Choose the kind of permission when adding a picture on the page of a customer.')}</Empty>}</Loaded>
      </Body>
      {open && <PhotoSheet photo={open} who={open.customer} onClose={() => setOpen(null)} />}
    </>
  )
}
