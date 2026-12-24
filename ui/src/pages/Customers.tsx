import { useInfiniteQuery } from '@tanstack/react-query'
import { Search, UserPlus } from 'lucide-react'
import { useDeferredValue, useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { get, post, put } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { cleanPhone, date, monthWord, num, phone } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Customer, Gender } from '../lib/types'
import { NOBODY, PersonPick, type Person } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Area, Button, Check, Choice, Empty, Field, Input, Loaded, Select, Sheet, Tag, useWork } from '../parts/ui'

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

export function Edit({ old, sent, first, onClose, onSaved }: { old?: Customer; /** Who sent them here. */ sent?: { id: number; name: string } | null; /** Before the first bill it can still be written down. */ first?: boolean; onClose: () => void; onSaved?: (c: Customer) => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [day, setDay] = useState({ m: old?.birthday?.slice(0, 2) ?? '', d: old?.birthday?.slice(3) ?? '' })
  const [by, setBy] = useState<Person>(sent ? { id: sent.id, name: sent.name, phone: '' } : NOBODY)
  const [row, setRow] = useState({ wants_offers: old?.wants_offers ?? true, name: old?.name ?? '', phone: old?.phone ?? '', gender: old?.gender ?? (null as Gender | null), note: old?.note ?? '', is_blocked: old?.is_blocked ?? false })
  const bad = !!row.phone.trim() && !cleanPhone(row.phone)
  return (
    <Sheet title={old ? tr('কাস্টমারের তথ্য', 'About the customer') : tr('নতুন কাস্টমার', 'New customer')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.name.trim() || bad || !!day.m !== !!day.d} onClick={() => work(async () => { const body = { ...row, phone: row.phone.trim() || null, note: row.note.trim() || null, birthday: day.m && day.d ? `${day.m}-${day.d}` : null, ...((first || !old) && { referred_by: by.id }) }; const { customer } = await (old ? put<{ customer: Customer }>(`customers/${old.id}`, body) : post<{ customer: Customer }>('customers', body)); await refresh(); onClose(); onSaved?.(customer) })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={row.name} maxLength={120} onChange={(e) => setRow({ ...row, name: e.target.value })} /></Field>
        <Field label={tr('মোবাইল নম্বর', 'Mobile number')} error={bad && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')}><Input inputMode="tel" value={row.phone} maxLength={20} onChange={(e) => setRow({ ...row, phone: e.target.value })} /></Field>
        <Choice label={tr('নারী বা পুরুষ', 'Woman or man')} value={row.gender} onChange={(gender) => setRow({ ...row, gender })} options={[{ value: null, label: tr('বলা নেই', 'Not said') }, { value: 'female', label: tr('নারী', 'Woman') }, { value: 'male', label: tr('পুরুষ', 'Man') }]} />
        <Field label={tr('নোট', 'Note')} hint={tr('স্টাফ এটি দেখবেন না।', 'Staff do not see this.')}><Area value={row.note} maxLength={500} onChange={(e) => setRow({ ...row, note: e.target.value })} /></Field>
        <div><p className="mb-1 text-sm font-medium">{tr('জন্মদিন', 'Birthday')}</p><div className="grid grid-cols-2 gap-2">
          <Select aria-label={tr('জন্মদিনের দিন', 'Day of the birthday')} value={day.d} onChange={(e) => setDay({ ...day, d: e.target.value })}><option value="">{tr('দিন', 'Day')}</option>{Array.from({ length: day.m === '02' ? 29 : ['04', '06', '09', '11'].includes(day.m) ? 30 : 31 }, (_, n) => String(n + 1).padStart(2, '0')).map((d) => <option key={d} value={d}>{num(+d)}</option>)}</Select>
          <Select aria-label={tr('জন্মদিনের মাস', 'Month of the birthday')} value={day.m} onChange={(e) => setDay({ m: e.target.value, d: +day.d > 28 ? '' : day.d })}><option value="">{tr('মাস', 'Month')}</option>{Array.from({ length: 12 }, (_, n) => String(n + 1).padStart(2, '0')).map((m) => <option key={m} value={m}>{monthWord(+m)}</option>)}</Select></div></div>
        {boot.settings.points.on && (first || !old) && <div><p className="mb-1 text-sm font-medium">{tr('কে পাঠিয়েছেন (না দিলেও চলে)', 'Who sent them (optional)')}</p><PersonPick value={by} onChange={setBy} /><p className="mt-1 text-xs text-soft">{tr('প্রথম বিল হলে দুজনেই পয়েন্ট পাবেন।', 'Both get points with the first bill.')}</p></div>}
        <Check checked={row.wants_offers} onChange={(wants_offers) => setRow({ ...row, wants_offers })} hint={tr('টিক তুলে দিলে "আবার ডাকুন" তালিকায় আসবেন না।', 'Without the tick they are not on the list "Invite again".')}>{tr('অফার ও আমন্ত্রণ পাঠানো যাবে', 'May be sent offers and invitations')}</Check>
        {old && <Check checked={row.is_blocked} onChange={(is_blocked) => setRow({ ...row, is_blocked })} hint={tr('এই নম্বর থেকে অনলাইনে আর অনুরোধ আসবে না। কাস্টমার কারণটি জানবেন না।', 'This number can no longer ask for a time online. The customer is not told why.')}>{tr('অনলাইন বুকিং থেকে ব্লক করুন', 'Block from online booking')}</Check>}
      </div>
    </Sheet>
  )
}
