import { useQuery } from '@tanstack/react-query'
import { Check, ChevronLeft, ChevronRight, MapPin, Phone, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { get, post } from '../lib/api'
import { itemName, memberOf, useBoot, useRefresh } from '../lib/boot'
import { addDays, clock, dayLabel, minutes, minutesNow, minutesOf, phone, today } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Booking, Visit } from '../lib/types'
import { eventWord } from '../lib/words'
import { Bar, Body } from '../parts/Shell'
import { Button, cx, Empty, Input, Loaded, Part, StatusTag, Tag, useWork } from '../parts/ui'

const mapOf = (address: string) => `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(address)}`

export default function Visits() {
  const boot = useBoot()
  const navigate = useNavigate()
  const [day, setDay] = useState(today())
  const query = useQuery({ queryKey: ['visits', day], queryFn: () => get<{ bookings: Booking[]; next: Booking[] }>('visits', { day }), refetchInterval: 30_000 })
  return (
    <>
      <Bar title={tr('হোম সার্ভিস', 'Home service')} />
      <Body>
        <div className="mb-5 flex flex-wrap items-center gap-2"><Button small icon={ChevronLeft} aria-label={tr('আগের দিন', 'Day before')} onClick={() => setDay(addDays(day, -1))} /><p className="min-w-44 text-center text-lg font-semibold">{dayLabel(day)}</p><Button small icon={ChevronRight} aria-label={tr('পরের দিন', 'Day after')} onClick={() => setDay(addDays(day, 1))} />
          {boot.bridal && <Button look="main" icon={Plus} className="ml-auto" onClick={() => navigate(`/bookings/new?home=1&day=${day < today() ? today() : day}`)}>{tr('হোম সার্ভিস বুকিং', 'Book a home visit')}</Button>}</div>
        <Loaded query={query}>{(d) => <>
          {d.bookings.length ? <div className="space-y-6">{d.bookings.map((b) => <OneVisit key={b.id} booking={b} visit={b.visit!} />)}</div> : <Empty title={tr('এই দিনে কারও বাসায় যাওয়ার নেই', 'No home visits on this day')} />}
          {d.next.length > 0 && <Part title={<span className="mt-8 block">{tr('সামনের দিনগুলোয়', 'Coming up')}</span>}><ul className="divide-y divide-line border-y border-line bg-white">{d.next.map((b) => <li key={b.id}><button type="button" onClick={() => setDay(b.day)} className="flex min-h-12 w-full flex-wrap items-center gap-x-4 px-4 py-2 text-left hover:bg-wash"><span className="w-72 font-medium">{dayLabel(b.day)}, {clock(b.starts_at)}</span><span className="grow">{b.customer?.name}</span><span className="text-sm text-soft">{b.visit?.area}</span></button></li>)}</ul></Part>}
        </>}</Loaded>
      </Body>
    </>
  )
}

function OneVisit({ booking: b, visit: v }: { booking: Booking; visit: Visit }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [text, setText] = useState('')
  const kit = (next: Visit['kit']) => work(async () => { await post(`visits/${v.id}/kit`, { kit: next }); await refresh() })
  const team = [...new Set(b.items.map((i) => i.member_id).filter((m): m is number => m !== null))]
  const at = (member: number, kind: 'arrived' | 'back') => v.checks.find((c) => c.member_id === member && c.kind === kind)?.at
  const near = b.day === today() || b.day === addDays(today(), -1)
  // Half an hour after they should have been there or back, somebody ought to call.
  const late = (time: number) => b.day < today() || (b.day === today() && minutesNow() > time + 30)
  return (
    <article className="border-t-3 border-brand bg-white px-4 py-4">
      <header className="flex flex-wrap items-baseline gap-x-3 gap-y-1"><h2 className="text-lg">{clock(b.starts_at)}, {b.customer?.name}</h2><StatusTag status={b.status} />{b.event && <Link to={`/bridal/${b.event.file_id}`} className="text-sm font-semibold text-brand underline underline-offset-2">{tr(`ব্রাইডাল: ${eventWord(b.event.kind)}`, `Bridal: ${eventWord(b.event.kind)}`)}</Link>}</header>
      <p className="text-soft">{b.items.map((i) => itemName(boot, i)).join(', ')}</p>
      <div className="mt-3 grid gap-x-9 gap-y-4 sm:grid-cols-2">
        <div>
          <p><MapPin size={17} aria-hidden className="mr-1.5 inline text-accent" />{[v.area, v.address].filter(Boolean).join(', ')} <a href={mapOf(v.address)} target="_blank" rel="noopener noreferrer" className="font-medium whitespace-nowrap text-brand underline underline-offset-2">{tr('ম্যাপে দেখুন', 'On the map')}</a></p>
          {b.customer?.phone && <p className="mt-1"><Phone size={17} aria-hidden className="mr-1.5 inline text-accent" /><a href={`tel:${b.customer.phone}`} className="font-medium text-brand underline underline-offset-2">{phone(b.customer.phone)}</a></p>}
          {v.contact && <p className="mt-1 text-sm">{tr('জরুরি যোগাযোগ', 'In an emergency')}: {v.contact}</p>}
          {v.travel_min > 0 && <p className="mt-1 text-sm text-soft">{tr(`রওনা ${clock((minutesOf(b.starts_at) - v.travel_min + 1440) % 1440)}, যেতে ${minutes(v.travel_min)}`, `Leave at ${clock((minutesOf(b.starts_at) - v.travel_min + 1440) % 1440)}, ${minutes(v.travel_min)} one way`)}</p>}
          <h3 className="mt-4 mb-1 font-semibold">{tr('টিম', 'Team')}</h3>
          <ul className="divide-y divide-line border-y border-line">{team.map((m) => {
            const [there, back] = [at(m, 'arrived'), at(m, 'back')]
            const check = (kind: 'arrived' | 'back') => work(async () => { await post(`visits/${v.id}/check`, { member_id: m, kind }); await refresh() })
            return <li key={m} className="flex min-h-11 flex-wrap items-center gap-2 py-1.5"><span className="grow font-medium">{memberOf(boot, m)?.name}</span>
              {there ? <Tag tone={back ? 'plain' : 'run'}>{tr(`পৌঁছেছেন ${clock(there)}`, `There ${clock(there)}`)}</Tag> : late(minutesOf(b.starts_at)) ? <Tag tone="bad">{tr('পৌঁছানোর খবর নেই', 'Not heard of')}</Tag> : <Tag tone="wait">{tr('এখনো যাননি', 'Not there yet')}</Tag>}
              {back ? <Tag tone="ok">{tr(`ফিরেছেন ${clock(back)}`, `Back ${clock(back)}`)}</Tag> : there && late(minutesOf(b.ends_at) + v.travel_min) && <Tag tone="bad">{tr('ফেরার খবর নেই', 'Not back yet')}</Tag>}
              {near && !back && <Button small busy={busy} onClick={() => check(there ? 'back' : 'arrived')}>{there ? tr('ফিরেছেন', 'Is back') : tr('পৌঁছেছেন', 'Is there')}</Button>}</li>
          })}</ul>
        </div>
        <div>
          <h3 className="mb-1 font-semibold">{tr('সাথে যা যাবে', 'What goes along')}</h3>
          <ul className="border-y border-line">{v.kit.map((k, n) => <li key={n} className="flex items-center border-b border-line last:border-b-0"><label className="flex min-h-10 grow items-center gap-3"><input type="checkbox" className="size-5 accent-brand" checked={k.done} disabled={busy} onChange={(e) => void kit(v.kit.map((x, i) => (i === n ? { ...x, done: e.target.checked } : x)))} /><span className={cx(k.done && 'text-soft line-through')}>{k.text}</span></label><Button small look="quiet" icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => void kit(v.kit.filter((_, i) => i !== n))} /></li>)}</ul>
          <form className="mt-2 flex gap-2" onSubmit={(e) => { e.preventDefault(); if (text.trim()) void kit([...v.kit, { text: text.trim(), done: false }]).then(() => setText('')) }}><Input aria-label={tr('আরও কিছু', 'Something more')} placeholder={tr('আরও কিছু লিখুন', 'Add something')} value={text} maxLength={80} onChange={(e) => setText(e.target.value)} /><Button type="submit" icon={v.kit.length ? Plus : Check} busy={busy} disabled={!text.trim()} aria-label={tr('যোগ করুন', 'Add')} /></form>
        </div>
      </div>
    </article>
  )
}
