import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { CalendarPlus, Pencil, Search, UserPlus } from 'lucide-react'
import { useDeferredValue, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { isBoss, useBoot, useRefresh } from '../lib/boot'
import { cleanPhone, clock, date, dayLabel, num, phone, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { BillHead, Booking, Customer, FileStatus, Gender, Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { BookingSheet } from '../parts/BookingSheet'
import { Bar, Body } from '../parts/Shell'
import { Area, Button, Check, Choice, Empty, Field, FileTag, Input, Loaded, Money, Part, Select, Sheet, StatusTag, Tag, useToast, useWork } from '../parts/ui'
import { BillRows } from './Bills'

export function Customers() {
  const [text, setText] = useState('')
  const q = useDeferredValue(text.trim())
  const navigate = useNavigate()
  const [adding, setAdding] = useState(false)
  const list = useInfiniteQuery({ queryKey: ['customers', q], initialPageParam: 1, queryFn: ({ pageParam }) => get<{ customers: Customer[]; more: boolean }>('customers', { q, page: pageParam }), getNextPageParam: (last, all) => (last.more ? all.length + 1 : undefined) })
  return (
    <>
      <Bar title={tr('কাস্টমার', 'Customers')} />
      <Body>
        <div className="mb-4 flex gap-2">
          <div className="relative grow"><Search size={18} aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft" /><Input type="search" className="pl-10!" aria-label={tr('কাস্টমার খুঁজুন', 'Search customers')} placeholder={tr('নাম বা মোবাইল নম্বর', 'Name or mobile number')} value={text} onChange={(e) => setText(e.target.value)} /></div>
          <Button icon={UserPlus} onClick={() => setAdding(true)}><span className="max-sm:hidden">{tr('নতুন কাস্টমার', 'New customer')}</span></Button>
        </div>
        <Loaded query={list}>{(d) => {
          const rows = d.pages.flatMap((p) => p.customers)
          return rows.length ? <>
            <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((c) => (
              <li key={c.id}><Link to={`/customers/${c.id}`} className="flex min-h-13 flex-wrap items-center gap-x-4 px-4 py-2 hover:bg-wash"><span className="min-w-40 grow font-medium">{c.name}</span>{c.is_blocked && <Tag tone="bad">{tr('ব্লক করা', 'Blocked')}</Tag>}<span className="w-32 text-soft">{phone(c.phone)}</span><span className="text-sm text-soft">{c.visits ? tr(`${num(c.visits)} বার এসেছেন, শেষ ${date(c.last_visit!)}`, `${c.visits} visits, last ${date(c.last_visit!)}`) : tr('এখনো আসেননি', 'No visit yet')}</span></Link></li>
            ))}</ul>
            {list.hasNextPage && <Button className="mt-4" busy={list.isFetchingNextPage} onClick={() => list.fetchNextPage()}>{tr('আরও দেখুন', 'Show more')}</Button>}
          </> : <Empty title={q ? tr('এই নামে বা নম্বরে কেউ নেই', 'Nobody with this name or number') : tr('এখনো কোনো কাস্টমার নেই', 'No customers yet')}>{!q && tr('বুকিং বা বিল করার সময় নাম ও নম্বর দিলেই এখানে জমা হবে।', 'Whoever is entered with a booking or a bill is kept here.')}</Empty>
        }}</Loaded>
      </Body>
      {adding && <Edit onClose={() => setAdding(false)} onSaved={(c) => navigate(`/customers/${c.id}`)} />}
    </>
  )
}

function Edit({ old, onClose, onSaved }: { old?: Customer; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ name: old?.name ?? '', phone: old?.phone ?? '', gender: old?.gender ?? (null as Gender | null), note: old?.note ?? '', is_blocked: old?.is_blocked ?? false })
  const bad = !!row.phone.trim() && !cleanPhone(row.phone)
  return (
    <Sheet title={old ? tr('কাস্টমারের তথ্য', 'About the customer') : tr('নতুন কাস্টমার', 'New customer')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.name.trim() || bad} onClick={() => work(async () => { const body = { ...row, phone: row.phone.trim() || null, note: row.note.trim() || null }; const { customer } = await (old ? put<{ customer: Customer }>(`customers/${old.id}`, body) : post<{ customer: Customer }>('customers', body)); await refresh(); onClose(); onSaved?.(customer) })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={row.name} maxLength={120} onChange={(e) => setRow({ ...row, name: e.target.value })} /></Field>
        <Field label={tr('মোবাইল নম্বর', 'Mobile number')} error={bad && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')}><Input inputMode="tel" value={row.phone} maxLength={20} onChange={(e) => setRow({ ...row, phone: e.target.value })} /></Field>
        <Choice label={tr('নারী বা পুরুষ', 'Woman or man')} value={row.gender} onChange={(gender) => setRow({ ...row, gender })} options={[{ value: null, label: tr('বলা নেই', 'Not said') }, { value: 'female', label: tr('নারী', 'Woman') }, { value: 'male', label: tr('পুরুষ', 'Man') }]} />
        <Field label={tr('নোট', 'Note')} hint={tr('স্টাফ এটি দেখবেন না।', 'Staff do not see this.')}><Area value={row.note} maxLength={500} onChange={(e) => setRow({ ...row, note: e.target.value })} /></Field>
        {old && <Check checked={row.is_blocked} onChange={(is_blocked) => setRow({ ...row, is_blocked })} hint={tr('এই নম্বর থেকে অনলাইনে আর অনুরোধ আসবে না। কাস্টমার কারণটি জানবেন না।', 'This number can no longer ask for a time online. The customer is not told why.')}>{tr('অনলাইন বুকিং থেকে ব্লক করুন', 'Block from online booking')}</Check>}
      </div>
    </Sheet>
  )
}

type Whole = Customer & { advance: number; due: number; spent: number; no_shows: number; visits: number; bookings: Booking[]; bills: BillHead[]; files: { id: number; number: number; status: FileStatus }[] }

export function CustomerPage() {
  const { id } = useParams()
  const boot = useBoot()
  const navigate = useNavigate()
  const [edit, setEdit] = useState(false)
  const [back, setBack] = useState(false)
  const [open, setOpen] = useState<number | null>(null)
  const query = useQuery({ queryKey: ['customer', Number(id)], queryFn: () => get<{ customer: Whole }>(`customers/${id}`) })
  return (
    <>
      <Bar title={query.data?.customer.name ?? tr('কাস্টমার', 'Customer')} back="/customers" />
      <Body>
        <Loaded query={query}>{({ customer: c }) => (
          <>
            <div className="mb-5 flex flex-wrap items-center gap-3">
              {c.phone && <a href={`tel:${c.phone}`} className="text-lg font-semibold text-brand underline underline-offset-2">{phone(c.phone)}</a>}
              {c.is_blocked && <Tag tone="bad">{tr('ব্লক করা', 'Blocked')}</Tag>}
              <div className="ml-auto flex gap-2"><Button icon={Pencil} onClick={() => setEdit(true)}>{tr('তথ্য বদলান', 'Change')}</Button><Button look="main" icon={CalendarPlus} onClick={() => navigate(`/bookings/new?customer=${c.id}&name=${encodeURIComponent(c.name)}&phone=${c.phone ?? ''}`)}>{tr('বুকিং দিন', 'Book')}</Button></div>
            </div>
            {c.note && <p className="mb-5 border-l-4 border-accent bg-white px-4 py-2">{c.note}</p>}
            <dl className="mb-7 grid grid-cols-2 border-y border-rule bg-white sm:grid-cols-5 [&>div]:border-line [&>div]:px-4 [&>div]:py-3 sm:[&>div+div]:border-l">
              {[[tr('এসেছেন', 'Visits'), num(c.visits)], [tr('আসেননি', 'No-shows'), num(c.no_shows)], [tr('মোট খরচ', 'Spent'), taka(c.spent)], [tr('অগ্রিম জমা', 'In advance'), taka(c.advance)], [tr('বকেয়া', 'Due'), taka(c.due)]].map(([a, b], n) => <div key={a}><dt className="text-sm text-soft">{a}</dt><dd className={n === 4 && c.due > 0 ? 'text-lg font-bold text-bad' : 'text-lg font-bold'}>{b}</dd></div>)}
            </dl>
            {c.advance > 0 && isBoss(boot) && <Button className="mb-7" onClick={() => setBack(true)}>{tr('অগ্রিম ফেরত দিন', 'Give the advance back')}</Button>}
            {c.files.length > 0 && <Part title={tr('ব্রাইডাল ফাইল', 'Bridal files')}><ul className="divide-y divide-line border-y border-line bg-white">{c.files.map((f) => <li key={f.id}><Link to={`/bridal/${f.id}`} className="flex min-h-12 items-center justify-between gap-3 px-4 hover:bg-wash"><span className="font-medium">{tr(`ফাইল নং ${num(f.number)}`, `File no. ${f.number}`)}</span><FileTag status={f.status} /></Link></li>)}</ul></Part>}
            <div className="grid gap-x-9 desk:grid-cols-2">
              <Part title={tr('বুকিং', 'Bookings')}>{c.bookings.length ? <ul className="divide-y divide-line border-y border-line bg-white">{c.bookings.map((b) => <li key={b.id}><button type="button" onClick={() => setOpen(b.id)} className="flex min-h-13 w-full items-center justify-between gap-3 px-4 py-2 text-left hover:bg-wash"><span className="leading-snug"><span className="block font-medium">{dayLabel(b.day)}, {clock(b.starts_at)}</span><span className="block text-sm text-soft">{b.items.map((i) => i.name).join(', ')}</span></span><StatusTag status={b.status} /></button></li>)}</ul> : <Empty title={tr('কোনো বুকিং নেই', 'No bookings')} />}</Part>
              <Part title={tr('বিল', 'Bills')}>{c.bills.length ? <BillRows bills={c.bills} /> : <Empty title={tr('কোনো বিল নেই', 'No bills')} />}</Part>
            </div>
            {edit && <Edit old={c} onClose={() => setEdit(false)} />}
            {back && <GiveBack customer={c} onClose={() => setBack(false)} />}
          </>
        )}</Loaded>
        {open !== null && <BookingSheet id={open} onClose={() => setOpen(null)} />}
      </Body>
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
