import { useQuery } from '@tanstack/react-query'
import { CalendarPlus, Check, MessageCircle, Trash2, X } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router'
import { del, get, post } from '../lib/api'
import { canDo, memberOf, serviceOf, useBoot, useRefresh, useWaiting, workers, itemName } from '../lib/boot'
import { addDays, clock, dayLabel, num, phone, shortClock, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { again, drop } from '../lib/offline'
import { bookingText, share } from '../lib/share'
import type { Booking, Customer } from '../lib/types'
import { BookingSheet } from '../parts/BookingSheet'
import { DepositCheck } from '../parts/DepositCheck'
import { NOBODY, personBody, personError, PersonPick, ServicePick } from '../parts/pick'
import { Bar, Body, useRequests } from '../parts/Shell'
import { Area, Ask, Button, Empty, Field, Input, Loaded, Part, Select, Sheet, StatusTag, Tag, useToast, useWork } from '../parts/ui'

// ---------------------------------------------------------------- requests from the web

export function Requests() {
  const boot = useBoot()
  const requests = useRequests(true)
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [open, setOpen] = useState<number | null>(null)
  const [no, setNo] = useState<Booking | null>(null)
  return (
    <>
      <Bar title={tr('অনলাইন অনুরোধ', 'Online requests')} />
      <Body>
        <Loaded query={requests}>{({ bookings }) => !bookings.length
          ? <Empty title={tr('নতুন কোনো অনুরোধ নেই', 'No new requests')}>{boot.settings.online ? tr('কাস্টমার আপনার বুকিং পেজ থেকে সময় চাইলে এখানে আসবে। আপনি গ্রহণ করলে তবেই বুকিং নিশ্চিত হবে।', 'When customers ask for a time on your booking page it comes here. It is a booking only after you accept it.') : tr('অনলাইন বুকিং এখন বন্ধ আছে। সেটিংস থেকে চালু করা যায়।', 'Online booking is off. It can be switched on in the settings.')}</Empty>
          : <ul className="space-y-3">{bookings.map((b) => (
            <li key={b.id} className="border-y border-rule bg-white px-4 py-3">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <button type="button" onClick={() => setOpen(b.id)} className="text-left leading-snug hover:text-brand">
                  <p className="text-lg font-semibold">{dayLabel(b.day)}, {clock(b.starts_at)}</p>
                  <p>{b.customer?.name} · {phone(b.customer?.phone)}</p>
                  <p className="text-sm text-soft">{b.items.map((i) => itemName(boot, i) + (i.member_id ? ` (${memberOf(boot, i.member_id)?.name})` : '')).join(', ')}</p>
                  {b.note && <p className="mt-1 text-sm">{b.note}</p>}
                </button>
                {b.status === 'requested' ? <div className="flex gap-2">
                  <Button look="main" icon={Check} busy={busy} onClick={() => work(async () => { await post(`bookings/${b.id}/status`, { status: 'confirmed', version: b.version }); await refresh(); say(tr('বুকিং গ্রহণ করা হয়েছে।', 'The booking was accepted.')) })}>{tr('গ্রহণ করুন', 'Accept')}</Button>
                  <Button look="danger" icon={X} onClick={() => setNo(b)}>{tr('ফিরিয়ে দিন', 'Decline')}</Button>
                </div> : <StatusTag status={b.status} />}
              </div>
              {b.deposits.filter((d) => d.status === 'waiting').map((d) => <DepositCheck key={d.id} deposit={d} />)}
            </li>))}</ul>}</Loaded>
      </Body>
      {open !== null && <BookingSheet id={open} onClose={() => setOpen(null)} />}
      {no && <Ask title={tr('অনুরোধ ফিরিয়ে দিন', 'Decline the request')} text={tr('কারণটি কাস্টমার তাঁর অনুরোধের পাতায় দেখবেন।', 'The customer sees the reason on the page of the request.')} reason={tr('কারণ', 'Reason')} yes={tr('ফিরিয়ে দিন', 'Decline')} danger onYes={async (reason) => { await post(`bookings/${no.id}/status`, { status: 'cancelled', reason, version: no.version }); await refresh() }} onClose={() => setNo(null)} />}
    </>
  )
}

// ---------------------------------------------------------------- remind today

export function Reminders() {
  const boot = useBoot()
  const [day, setDay] = useState(addDays(today(), 1))
  const refresh = useRefresh()
  const rows = useQuery({ queryKey: ['reminders', day], queryFn: () => get<{ bookings: Booking[] }>('reminders', { day }) })
  const [open, setOpen] = useState<number | null>(null)
  return (
    <>
      <Bar title={tr('আজ মনে করিয়ে দিন', 'Remind today')} />
      <Body>
        <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
          <p className="max-w-xl text-soft">{tr('যাঁদের বুকিং আছে, তাঁদের একজন একজন করে জানান। বাটন চাপলে আপনার WhatsApp খুলবে, লেখা তৈরি থাকবে, আপনি শুধু পাঠাবেন।', 'Tell each customer who has a booking. The button opens your WhatsApp with the text ready; you only press send.')}</p>
          <Input type="date" aria-label={tr('দিন', 'Day')} className="w-44!" value={day} min={today()} onChange={(e) => e.target.value && setDay(e.target.value)} />
        </div>
        <Loaded query={rows}>{({ bookings }) => !bookings.length ? <Empty title={tr(`${dayLabel(day)}: কোনো বুকিং নেই`, `${dayLabel(day)}: no bookings`)} /> : (
          <Part title={dayLabel(day)} extra={<span className="text-sm text-soft">{tr(`${num(bookings.filter((b) => b.reminded_at).length)}/${num(bookings.length)} জনকে জানানো হয়েছে`, `${bookings.filter((b) => b.reminded_at).length} of ${bookings.length} reminded`)}</span>}>
            <ul className="divide-y divide-line border-y border-line bg-white">
              {bookings.map((b) => (
                <li key={b.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2.5">
                  <span className="w-24 font-semibold">{clock(b.starts_at)}</span>
                  <button type="button" onClick={() => setOpen(b.id)} className="min-w-44 grow text-left leading-snug hover:text-brand"><span className="block font-medium">{b.customer?.name}</span><span className="block text-sm text-soft">{phone(b.customer?.phone) || tr('নম্বর নেই', 'No number')} · {b.items.map((i) => itemName(boot, i)).join(', ')}</span></button>
                  {b.reminded_at && <Tag tone="ok">{tr('জানানো হয়েছে', 'Reminded')}</Tag>}
                  {boot.share && b.customer?.phone && <Button small look={b.reminded_at ? 'line' : 'main'} icon={MessageCircle} onClick={() => { share('reminder', b.customer!.phone, bookingText(boot, 'reminder', b)); void post(`bookings/${b.id}/reminded`).then(refresh) }}>{tr('WhatsApp-এ শেয়ার', 'Share on WhatsApp')}</Button>}
                </li>
              ))}
            </ul>
          </Part>
        )}</Loaded>
      </Body>
      {open !== null && <BookingSheet id={open} onClose={() => setOpen(null)} />}
    </>
  )
}

// ---------------------------------------------------------------- waitlist

interface WaitRow { id: number; customer: Customer | null; services: number[]; member_id: number | null; day: string; from_min: number | null; to_min: number | null; note: string | null; free: string[] }

export function Waitlist() {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const [adding, setAdding] = useState(false)
  const [out, setOut] = useState<WaitRow | null>(null)
  const rows = useQuery({ queryKey: ['waitlist'], queryFn: () => get<{ rows: WaitRow[] }>('waitlist'), refetchInterval: 60_000 })
  return (
    <>
      <Bar title={tr('অপেক্ষমাণ তালিকা', 'Waitlist')} />
      <Body>
        <Part title={tr('সময় খালি হলে যাঁদের জানাবেন', 'Whom to tell when a time is free')} extra={<Button look="main" onClick={() => setAdding(true)}>{tr('নাম যোগ করুন', 'Add a name')}</Button>}>
          <Loaded query={rows}>{({ rows }) => !rows.length ? <Empty title={tr('তালিকা খালি', 'The list is empty')}>{tr('পছন্দের দিনে সময় না পেলে কাস্টমারকে এখানে রাখুন। কেউ বাতিল করলে এখানেই খালি সময় দেখা যাবে।', 'Put customers here who found no time on their day. When somebody cancels, the free time shows here.')}</Empty> : (
            <ul className="divide-y divide-line border-y border-line bg-white">
              {rows.map((r) => {
                const book = (t: string) => navigate(`/bookings/new?day=${r.day}&time=${t}&services=${r.services.join(',')}${r.member_id ? `&member=${r.member_id}` : ''}&customer=${r.customer?.id ?? ''}&name=${encodeURIComponent(r.customer?.name ?? '')}&phone=${r.customer?.phone ?? ''}&waiting=${r.id}`)
                return (
                  <li key={r.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                    <div className="min-w-52 grow leading-snug"><p className="font-semibold">{r.customer?.name} <span className="text-sm font-normal text-soft">{phone(r.customer?.phone)}</span></p>
                      <p className="text-sm text-soft">{dayLabel(r.day)}{r.from_min !== null && r.to_min !== null && `, ${clock(r.from_min)} – ${clock(r.to_min)}`} · {r.services.map((s) => { const one = serviceOf(boot, s); return one && named(one) }).filter(Boolean).join(', ')}{r.member_id && ` · ${memberOf(boot, r.member_id)?.name}`}</p>{r.note && <p className="text-sm">{r.note}</p>}</div>
                    {r.free.length ? <div className="flex flex-wrap items-center gap-2"><Tag tone="ok">{tr('সময় খালি', 'Free')}</Tag>{r.free.map((t) => <Button key={t} small icon={CalendarPlus} onClick={() => book(t)}>{shortClock('0000-00-00T' + t)}</Button>)}</div> : <Tag tone="wait">{tr('এখনো খালি নেই', 'Nothing free yet')}</Tag>}
                    <Button look="quiet" small icon={Trash2} aria-label={tr('তালিকা থেকে বাদ দিন', 'Take off the list')} onClick={() => setOut(r)} />
                  </li>
                )
              })}
            </ul>
          )}</Loaded>
        </Part>
      </Body>
      {adding && <AddWait onClose={() => setAdding(false)} />}
      {out && <Ask title={tr('তালিকা থেকে বাদ দেবেন?', 'Take off the list?')} text={out.customer?.name} yes={tr('বাদ দিন', 'Take off')} danger onYes={async () => { await del(`waitlist/${out.id}`); await refresh() }} onClose={() => setOut(null)} />}
    </>
  )
}

function AddWait({ onClose }: { onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [person, setPerson] = useState(NOBODY)
  const [services, setServices] = useState<number[]>([])
  const [row, setRow] = useState({ day: today(), from: '', to: '', member_id: 0, note: '' })
  const minutes = (t: string) => (t ? +t.slice(0, 2) * 60 + +t.slice(3) : null)
  const [a, b] = [minutes(row.from), minutes(row.to)]
  const ready = services.length > 0 && (person.id || (person.name.trim() && person.phone.trim() && !personError(person))) && (a === null) === (b === null) && (a === null || b! > a)
  return (
    <Sheet title={tr('অপেক্ষমাণ তালিকায় যোগ', 'Add to the waitlist')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!ready} onClick={() => work(async () => { await post('waitlist', { ...personBody(person), services, day: row.day, from_min: a, to_min: b, member_id: row.member_id || null, note: row.note.trim() || null }); await refresh(); onClose() })}>{tr('তালিকায় রাখুন', 'Put on the list')}</Button>}>
      <div className="space-y-4">
        <PersonPick value={person} onChange={setPerson} need />
        <ServicePick picked={services} onPick={(s) => setServices((all) => (all.includes(s.id) ? all.filter((x) => x !== s.id) : [...all, s.id]))} />
        <Field label={tr('কোন দিন', 'Which day')}><Input type="date" min={today()} value={row.day} onChange={(e) => e.target.value && setRow({ ...row, day: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-3">
          <Field label={tr('কখন থেকে (না দিলেও চলে)', 'From (optional)')}><Input type="time" value={row.from} onChange={(e) => setRow({ ...row, from: e.target.value })} /></Field>
          <Field label={tr('কখন পর্যন্ত', 'Until')}><Input type="time" value={row.to} onChange={(e) => setRow({ ...row, to: e.target.value })} /></Field>
        </div>
        <Field label={tr('কার কাছে', 'With whom')}><Select value={row.member_id} onChange={(e) => setRow({ ...row, member_id: +e.target.value })}><option value={0}>{tr('যে কেউ', 'Anybody')}</option>{workers(boot).filter((m) => services.every((s) => canDo(m, s))).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
        <Field label={tr('নোট', 'Note')}><Area value={row.note} maxLength={300} onChange={(e) => setRow({ ...row, note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- what has not reached the server

export function Outbox() {
  const rows = useWaiting()
  const navigate = useNavigate()
  const [busy, work] = useWork()
  const [out, setOut] = useState<(typeof rows)[number] | null>(null)
  const word = (k: string) => ({ bill: tr('বিল', 'Bill'), token: tr('ওয়াক-ইন', 'Walk-in'), booking: tr('বুকিং', 'Booking') })[k]
  return (
    <>
      <Bar title={tr('পাঠানো বাকি', 'Not sent yet')} back="/" />
      <Body>
        {!rows.length ? <Empty title={tr('সব কাজ সার্ভারে পৌঁছে গেছে', 'Everything has reached the server')}>{tr('ইন্টারনেট চলে গেলেও বিল, ওয়াক-ইন ও বুকিং করা যাবে। সেগুলো এখানে জমা থাকবে এবং সংযোগ ফিরলে নিজে থেকেই যাবে।', 'Bills, walk-ins and bookings go on without internet. They wait here and are sent by themselves when it is back.')}</Empty> : (
          <ul className="divide-y divide-line border-y border-line bg-white">
            {rows.map((w) => (
              <li key={w.uuid} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                <div className="min-w-52 grow leading-snug">
                  <p className="font-semibold">{word(w.kind)}{w.show.name ? `: ${w.show.name}` : ''}{w.show.total ? ` · ${w.show.total}` : ''}</p>
                  <p className="text-sm text-soft">{w.kind === 'booking' ? `${dayLabel(String(w.show.start).slice(0, 10))}, ${clock(String(w.show.start))}` : clock(new Date(Date.parse(w.made_at) + 6 * 3600_000).toISOString())} · {w.by}</p>
                  {w.problem && <p className="mt-1 text-sm font-medium text-bad">{tr(w.problem.bn, w.problem.en)}</p>}
                </div>
                {!w.problem && <Tag tone="wait">{tr('অপেক্ষমাণ', 'Waiting')}</Tag>}
                {w.kind === 'bill' && <Button small onClick={() => navigate(`/outbox/${w.uuid}`)}>{tr('রসিদ', 'Receipt')}</Button>}
                {w.problem && <><Button small look="main" busy={busy} onClick={() => (w.kind === 'booking' ? navigate(`/bookings/new?again=${w.uuid}`) : work(() => again(w)))}>{w.kind === 'booking' ? tr('অন্য সময় দিন', 'Choose another time') : tr('আবার পাঠান', 'Send again')}</Button>
                  <Button small look="danger" onClick={() => setOut(w)}>{tr('মুছুন', 'Delete')}</Button></>}
              </li>
            ))}
          </ul>
        )}
      </Body>
      {out && <Ask title={tr('মুছে ফেলবেন?', 'Delete it?')} text={tr('এটি সার্ভারে যায়নি। মুছলে আর ফেরত আনা যাবে না।', 'It never reached the server. Once deleted it is gone.')} yes={tr('মুছুন', 'Delete')} danger onYes={() => drop(out.uuid)} onClose={() => setOut(null)} />}
    </>
  )
}
