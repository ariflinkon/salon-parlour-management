import { useQuery } from '@tanstack/react-query'
import { Check, ChevronLeft, ChevronRight, LogIn, LogOut, MapPin, Phone, Play, TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import { get, post } from '../lib/api'
import { useRefresh } from '../lib/boot'
import { addDays, amount, clock, date, dayLabel, minutes, minutesOf, phone, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { kept } from '../lib/offline'
import type { EventKind, Length, Status, Visit } from '../lib/types'
import { eventWord, lengthWord, testWord } from '../lib/words'
import { Photo } from '../parts/Photo'
import { Bar, Body } from '../parts/Shell'
import { UsesEdit, usesBody, type Good, type UseRow } from '../parts/Uses'
import { Button, cx, Empty, Loaded, Part, Sheet, StatusTag, useWork } from '../parts/ui'

interface MyVisit { id: number; area: string | null; address: string | null; travel_min: number; kit: Visit['kit']; team: string[]; arrived: string | null; back: string | null }
interface Work {
  id: number; booking_id: number; service: string; length: Length | '' | null; place: string | null; starts_at: string; ends_at: string; work_min: number; wait_min: number; finish_min: number; status: Status; version: number; note: string | null; customer: string | null
  care: { allergy?: string; skin?: string; formula?: { day: string; text: string }; test?: 'waiting' | 'ok' | 'reaction' | 'none' } | null
  uses: UseRow[]
  for_whom: string | null; event: { kind: EventKind; ready_at: string | null; photos: string[] } | null; visit: MyVisit | null
}
interface Mine { goods: Good[]; clock?: { may: boolean; in: string | null; out: string | null }; items: Work[]; jobs: { id: number; text: string; day: string | null }[]; help: { name: string | null; phone: string | null } | null }

export default function MyDay() {
  const [day, setDay] = useState(today())
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [look, setLook] = useState<string | null>(null)
  const [weigh, setWeigh] = useState<{ item: Work; end: boolean } | null>(null)
  const query = useQuery({ queryKey: ['my', day], queryFn: () => kept(`my:${day}`, () => get<Mine>('my/day', { day })), refetchInterval: 30_000, retry: false })
  const to = (i: Work, status: string) => work(async () => { await post(`my/bookings/${i.booking_id}/status`, { status, version: i.version }); await refresh() })
  return (
    <>
      <Bar title={tr('আমার কাজ', 'My work')} />
      <Body>
        <div className="mb-4 flex items-center gap-2"><Button small icon={ChevronLeft} aria-label={tr('আগের দিন', 'Day before')} onClick={() => setDay(addDays(day, -1))} /><p className="grow text-center text-lg font-semibold">{dayLabel(day)}</p><Button small icon={ChevronRight} aria-label={tr('পরের দিন', 'Day after')} onClick={() => setDay(addDays(day, 1))} /></div>
        <Loaded query={query}>{({ items, jobs, help, goods, clock: c }) => <>
          {day === today() && c && (c.may || c.in) && (
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3 border-l-4 border-accent bg-white px-4 py-3">
              <p className="font-medium">{c.in ? <>{tr(`এসেছেন ${clock(`${day}T${c.in}`)}`, `Here since ${clock(`${day}T${c.in}`)}`)}{c.out && tr(`, গেছেন ${clock(`${day}T${c.out}`)}`, `, left at ${clock(`${day}T${c.out}`)}`)}</> : tr('আজকের হাজিরা এখনো দেননি।', 'You have not said yet that you are here.')}</p>
              {c.may && <Button look={c.in ? 'line' : 'main'} icon={c.in ? LogOut : LogIn} busy={busy} onClick={() => work(async () => { await post('my/clock', { kind: c.in ? 'out' : 'in' }); await refresh() })}>{!c.in ? tr('এসেছি', 'I am here') : c.out ? tr('এখন যাচ্ছি', 'Leaving now instead') : tr('যাচ্ছি', 'I am leaving')}</Button>}
            </div>
          )}
          {!items.length ? <Empty title={tr('এই দিনে আপনার কোনো কাজ নেই', 'You have no work on this day')} /> : (
            <ol className="divide-y divide-line border-y border-rule bg-white">{items.map((i, n) => {
              // Where to go and the pictures stand once, with the first service of the booking.
              const first = items.findIndex((x) => x.booking_id === i.booking_id) === n
              return (
                <li key={i.id} className="grid grid-cols-[5.5rem_minmax(0,1fr)] gap-3 px-4 py-3.5">
                  <div className="border-r border-line leading-snug"><p className="font-bold">{clock(i.starts_at)}</p><p className="text-sm text-soft">{clock(i.ends_at)}</p></div>
                  <div className="leading-snug">
                    {i.event && first && <p className="font-semibold text-brand">{eventWord(i.event.kind)}{i.event.ready_at && tr(`, কনে তৈরি থাকবেন ${clock(i.event.ready_at)}`, `, the bride is ready at ${clock(i.event.ready_at)}`)}</p>}
                    <div className="flex flex-wrap items-center justify-between gap-2"><p className="text-lg font-semibold">{i.service}{i.for_whom && <span className="text-base font-normal"> ({i.for_whom})</span>}</p><StatusTag status={i.status} /></div>
                    <p>{[i.customer, i.length && lengthWord(i.length), i.place].filter(Boolean).join(' · ')}</p>
                    {i.wait_min > 0 && <p className="text-sm text-soft">{tr(`${minutes(i.work_min)} কাজ, ${minutes(i.wait_min)} অপেক্ষা, ${minutes(i.finish_min)} শেষের কাজ`, `${minutes(i.work_min)} work, ${minutes(i.wait_min)} waiting, ${minutes(i.finish_min)} finishing`)}</p>}
                    {i.note && first && <p className="mt-1 border-l-4 border-accent pl-2">{i.note}</p>}
                    {i.care && <Caution care={i.status === 'done' && i.care.test !== 'reaction' ? { ...i.care, test: undefined } : i.care} />}
                    {first && !!i.event?.photos.length && <ul className="mt-2 flex gap-2 overflow-x-auto">{i.event.photos.map((p) => <li key={p} className="shrink-0"><button type="button" onClick={() => setLook(p)} aria-label={tr('পছন্দের ছবি বড় করুন', 'Enlarge the picture')}><Photo uuid={p} alt={tr('কনের পছন্দের সাজ', 'A look the bride likes')} className="h-28 w-21 object-cover" /></button></li>)}</ul>}
                    {first && i.visit && <Going visit={i.visit} day={day} start={i.starts_at} help={help} />}
                    {i.uses.some((u) => u.used !== null) && <p className="mt-1 text-sm text-soft">{tr('লেগেছে', 'Used')}: {i.uses.filter((u) => u.used !== null).map((u) => { const g = goods.find((x) => x.id === u.product_id); return g ? `${g.name} ${amount(u.used!, g.unit)}` : '' }).join(', ')}</p>}
                    {day === today() && (i.status === 'confirmed' ? <Button look="main" icon={Play} busy={busy} className="mt-3" onClick={() => to(i, 'serving')}>{tr('কাজ শুরু', 'Start')}</Button> : i.status === 'serving' ? <Button look="main" icon={Check} busy={busy} className="mt-3" onClick={() => (i.uses.length ? setWeigh({ item: i, end: true }) : to(i, 'done'))}>{tr('কাজ শেষ', 'Finished')}</Button> : null)}
                    {(day === today() || day === addDays(today(), -1)) && goods.length > 0 && (i.status === 'serving' || i.status === 'done') && <Button look="quiet" className={cx('mt-3', i.status === 'done' && '-ml-4')} onClick={() => setWeigh({ item: i, end: false })}>{tr('কী কতটুকু লেগেছে', 'What it took')}</Button>}
                  </div>
                </li>
              )
            })}</ol>
          )}
          {jobs.length > 0 && <div className="mt-7"><Part title={tr('আপনার আরও দায়িত্ব', 'More to do for you')}><ul className="divide-y divide-line border-y border-line bg-white">{jobs.map((j) => <li key={j.id} className="flex items-center gap-3 px-4 py-2"><span className="grow leading-snug">{j.text}{j.day && <span className="block text-sm text-soft">{tr(`ব্রাইডাল, ${dayLabel(j.day)}`, `Bridal, ${dayLabel(j.day)}`)}</span>}</span><Button small icon={Check} busy={busy} onClick={() => work(async () => { await post(`my/jobs/${j.id}`); await refresh() })}>{tr('হয়েছে', 'Done')}</Button></li>)}</ul></Part></div>}
          {weigh && <Weigh {...weigh} goods={goods} onClose={() => setWeigh(null)} onEnd={() => to(weigh.item, 'done')} />}
        </>}</Loaded>
        {look && <Sheet title={tr('কনের পছন্দের সাজ', 'A look the bride likes')} side={false} onClose={() => setLook(null)}><Photo uuid={look} alt={tr('কনের পছন্দের সাজ', 'A look the bride likes')} className="mx-auto max-h-[68dvh] min-h-40 max-w-full object-contain" /></Sheet>}
      </Body>
    </>
  )
}

/** What one must know before touching the skin or mixing the colour. */
const Caution = ({ care: c }: { care: NonNullable<Work['care']> }) => (
  <div className="mt-2 space-y-1.5">
    {c.allergy && <p className="flex items-start gap-2 bg-bad-wash px-3 py-1.5 font-medium text-bad"><TriangleAlert size={18} className="mt-0.5 shrink-0" aria-hidden />{tr('এলার্জি', 'Allergy')}: {c.allergy}</p>}
    {c.test && <p className={cx('px-3 py-1.5 text-sm font-medium', c.test === 'ok' ? 'bg-ok-wash text-ok' : c.test === 'reaction' ? 'bg-bad-wash text-bad' : 'bg-wait-wash text-wait')}>{testWord(c.test)}</p>}
    {c.skin && <p className="text-sm">{tr('ত্বক ও চুল', 'Skin and hair')}: {c.skin}</p>}
    {c.formula && <p className="border-l-4 border-accent pl-2 text-sm"><span className="font-medium">{tr(`শেষ ফর্মুলা, ${date(c.formula.day, true)}`, `Last formula, ${date(c.formula.day, true)}`)}</span><span className="block whitespace-pre-line">{c.formula.text}</span></p>}
  </div>
)

/** At the end of the work: as the recipe says, or as it was weighed. */
function Weigh({ item, end, goods, onClose, onEnd }: { item: Work; end: boolean; goods: Good[]; onClose: () => void; onEnd: () => Promise<unknown> }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [rows, setRows] = useState<UseRow[]>(() => item.uses.map((u) => ({ ...u, used: u.used ?? u.planned })))
  const save = () => work(async () => { await post(`my/work/${item.id}/uses`, usesBody(rows)); end ? await onEnd() : await refresh(); onClose() })
  return (
    <Sheet title={tr(`${item.service}: কী কতটুকু লেগেছে`, `${item.service}: what it took`)} onClose={onClose} foot={<><Button look="main" className="grow" busy={busy} disabled={!rows.some((r) => r.used !== null)} onClick={save}>{end ? tr('লিখে কাজ শেষ করুন', 'Save and finish') : tr('সংরক্ষণ করুন', 'Save')}</Button>{end && <Button busy={busy} onClick={() => work(async () => { await onEnd(); onClose() })}>{tr('রেসিপি মতোই লেগেছে', 'As in the recipe')}</Button>}</>}>
      <UsesEdit rows={rows} goods={goods} onChange={setRows} />
      <p className="mt-3 text-sm text-soft">{tr('মেপে লিখলে স্টক ঠিক থাকে। অনেক বেশি লাগলে কারণ লিখতে হবে।', 'Weighing keeps the stock right. When it took much more, say why.')}</p>
    </Sheet>
  )
}

function Going({ visit: v, day, start, help }: { visit: MyVisit; day: string; start: string; help: Mine['help'] }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const send = (body: Record<string, unknown>) => work(async () => { await post(`my/visits/${v.id}`, body); await refresh() })
  const near = day === today() || day === addDays(today(), -1)
  return (
    <div className="mt-3 border-t border-line pt-3">
      <p className="font-semibold"><MapPin size={17} aria-hidden className="mr-1 inline text-accent" />{tr('হোম সার্ভিস', 'Home service')}{v.area && `, ${v.area}`}</p>
      {v.address ? <p>{v.address} <a href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(v.address)}`} target="_blank" rel="noopener noreferrer" className="font-medium whitespace-nowrap text-brand underline underline-offset-2">{tr('ম্যাপে দেখুন', 'On the map')}</a></p> : <p className="text-sm text-soft">{tr('ঠিকানা কাজের আগের দিন থেকে দেখা যাবে।', 'The address is shown from the day before.')}</p>}
      <p className="text-sm text-soft">{v.travel_min > 0 && tr(`রওনা দিন ${clock((minutesOf(start) - v.travel_min + 1440) % 1440)}`, `Leave at ${clock((minutesOf(start) - v.travel_min + 1440) % 1440)}`)}{v.team.length > 1 && ` · ${tr('টিম', 'Team')}: ${v.team.join(', ')}`}</p>
      {v.kit.length > 0 && <><p className="mt-3 text-sm font-semibold">{tr('সাথে যা নেবেন', 'Take with you')}</p><ul>{v.kit.map((k, n) => <li key={n}><label className="flex min-h-10 items-center gap-3"><input type="checkbox" className="size-5 accent-brand" checked={k.done} disabled={busy} onChange={(e) => void send({ kind: 'kit', kit: v.kit.map((x, i) => (i === n ? e.target.checked : x.done)) })} /><span className={cx(k.done && 'text-soft line-through')}>{k.text}</span></label></li>)}</ul></>}
      <div className="mt-2 flex flex-wrap items-center gap-2">
        {v.arrived && <span className="text-sm">{tr(`পৌঁছেছেন ${clock(`${day}T${v.arrived}`)}`, `There at ${clock(`${day}T${v.arrived}`)}`)}</span>}{v.back && <span className="text-sm">{tr(`ফিরেছেন ${clock(`${day}T${v.back}`)}`, `Back at ${clock(`${day}T${v.back}`)}`)}</span>}
        {near && !v.back && <Button busy={busy} icon={Check} onClick={() => send({ kind: v.arrived ? 'back' : 'arrived' })}>{v.arrived ? tr('আমি ফিরেছি', 'I am back') : tr('আমি পৌঁছেছি', 'I am there')}</Button>}
        {help?.phone && <a href={`tel:${help.phone}`} className="inline-flex min-h-11 items-center gap-2 rounded border border-bad px-4 font-semibold text-bad hover:bg-bad-wash"><Phone size={17} aria-hidden />{tr(`বিপদে ফোন: ${help.name ?? phone(help.phone)}`, `Emergency: ${help.name ?? phone(help.phone)}`)}</a>}
      </div>
    </div>
  )
}
