import { useQuery } from '@tanstack/react-query'
import { Copy, House, Plus, Trash2 } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { canDo, levelLimit, memberOf, serviceOf, useBoot, useRefresh, workers } from '../lib/boot'
import { addDays, clock, date, dayLabel, minutes, minutesOf, num, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { priceOf } from '../lib/money'
import type { BridalFile, EventKind, Package, Service } from '../lib/types'
import { BIG, EVENTS, eventWord } from '../lib/words'
import { NOBODY, personBody, personError, personOf, PersonPick, ServicePick, type Person } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Area, Button, Check, cx, Field, Input, Loaded, Money, Part, Row, Rows, Select, useToast, useWork, Whole } from '../parts/ui'

interface Item { key: string; service_id: number; for_whom: string; price: number | null; member_id: number | null; minutes: number | null; time: string }
interface Event { key: string; id?: number; kind: EventKind; day: string; time: string; ready: string; at_home: boolean; area_id: number | null; address: string; charge: number | null; note: string; items: Item[]; closed: boolean }
interface Due { day: string; amount: number | null }

export default function BridalForm() {
  const { id } = useParams()
  const query = useQuery({ queryKey: ['bridal', id], queryFn: () => get<{ file: BridalFile }>(`bridal/${id}`), enabled: !!id, refetchOnWindowFocus: false, staleTime: Infinity })
  if (!id) return <Form />
  return <Loaded query={query}>{(d) => <Form key={d.file.version} old={d.file} />}</Loaded>
}

function Form({ old }: { old?: BridalFile }) {
  const boot = useBoot()
  const [query] = useSearchParams()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [person, setPerson] = useState<Person>(() => (old ? personOf(old.customer) : { ...NOBODY, id: +(query.get('customer') ?? 0) || null, name: query.get('name') ?? '', phone: query.get('phone') ?? '' }))
  const [pack, setPack] = useState<number | null>(old?.package_id ?? null)
  const [events, setEvents] = useState<Event[]>(() => old?.days.map((d) => ({ key: uuid(), id: d.id, kind: d.kind, day: d.starts_at.slice(0, 10), time: d.starts_at.slice(11), ready: d.ready_at?.slice(11) ?? '', at_home: d.at_home, area_id: d.area_id, address: d.address ?? '', charge: d.charge, note: d.note ?? '', closed: d.closed,
    items: d.items.map((i) => ({ key: uuid(), service_id: i.service_id, for_whom: i.for_whom ?? '', price: i.price, member_id: i.member_id, minutes: i.minutes, time: i.fixed ? i.starts_at?.slice(11) ?? '' : '' })) })) ?? [])
  const [discount, setDiscount] = useState<number | null>(old?.discount || null)
  const [note, setNote] = useState(old?.note ?? '')
  const [until, setUntil] = useState(old ? old.valid_until ?? '' : addDays(today(), boot.settings.quote_days))
  const [terms, setTerms] = useState(old?.terms ?? boot.settings.bridal_terms)
  const [own, setOwn] = useState<Due[] | null>(old?.dues.length ? old.dues : null)
  const [picking, setPicking] = useState<string | null>(null)

  const priced = (s: Service, kind: EventKind, member: number | null) => boot.packages.find((p) => p.id === pack)?.items.find((i) => i.event === kind && i.service_id === s.id)?.price ?? priceOf(s, '', memberOf(boot, member)?.level)
  const line = (s: Service, kind: EventKind, more: Partial<Item> = {}): Item => ({ key: uuid(), service_id: s.id, for_whom: '', price: priced(s, kind, null), member_id: null, minutes: s.work_min, time: '', ...more })
  const last = events.at(-1)
  const blank = (kind: EventKind, items: Item[] = []): Event => ({ key: uuid(), kind, day: '', time: kind === 'trial' || kind === 'mehedi' ? '11:00' : '14:00', ready: '', at_home: last?.at_home ?? false, area_id: last?.area_id ?? null, address: last?.address ?? '', charge: last?.at_home ? last.charge : null, note: '', items, closed: false })
  const change = (k: string, c: Partial<Event>) => setEvents((all) => all.map((e) => (e.key === k ? { ...e, ...c } : e)))
  const set = (e: Event, k: string, c: Partial<Item>) => change(e.key, { items: e.items.map((i) => (i.key === k ? { ...i, ...c } : i)) })

  /** A package fills in its events. What was entered for another kind of event stays. */
  const choose = (p: Package | undefined) => {
    setPack(p?.id ?? null)
    if (!p) return
    setEvents((all) => {
      const next = [...all]
      for (const kind of EVENTS) {
        const items = p.items.filter((i) => i.event === kind).flatMap((i) => { const s = serviceOf(boot, i.service_id); return s ? [line(s, kind, { price: i.price, for_whom: i.for_whom ?? '' })] : [] })
        if (!items.length) continue
        const at = next.findIndex((e) => e.kind === kind && !e.closed)
        if (at >= 0) next[at] = { ...next[at]!, items }
        else next.push(blank(kind, items))
      }
      return next.sort((a, b) => EVENTS.indexOf(a.kind) - EVENTS.indexOf(b.kind))
    })
  }

  const services = events.reduce((n, e) => n + e.items.reduce((m, i) => m + (i.price ?? 0), 0), 0)
  const travel = events.reduce((n, e) => n + (e.at_home ? e.charge ?? 0 : 0), 0)
  const all = Math.max(0, services - (discount ?? 0) + travel)
  // Until somebody types: a part now, the rest on the last day.
  const planned = useMemo<Due[]>(() => {
    const end = events.map((e) => e.day).filter(Boolean).sort().at(-1) ?? today()
    const first = end <= today() && events.some((e) => e.day) ? 0 : Math.min(all, Math.round((all * boot.settings.bridal_advance) / 10000 / 50000) * 50000)
    return all ? [...(first ? [{ day: today(), amount: first }] : []), ...(all - first ? [{ day: end, amount: all - first }] : [])] : []
  }, [all, events])
  const dues = own ?? planned
  const sum = dues.reduce((n, d) => n + (d.amount ?? 0), 0)
  const list = events.reduce((n, e) => n + e.items.reduce((m, i) => { const s = serviceOf(boot, i.service_id); return m + ((s && priced(s, e.kind, i.member_id)) ?? i.price ?? 0) }, 0), 0)
  const given = events.reduce((n, e) => n + e.items.reduce((m, i) => { const s = serviceOf(boot, i.service_id); return m + Math.max(0, ((s && priced(s, e.kind, i.member_id)) ?? i.price ?? 0) - (i.price ?? 0)) }, 0), discount ?? 0)
  const limit = levelLimit(boot)

  const big = [...new Set(events.filter((e) => e.day && BIG.includes(e.kind)).map((e) => e.day))].sort()
  const full = useQuery({ queryKey: ['bridal-days', big, old?.id], queryFn: () => get<{ most: number | null; days: Record<string, number> }>('bridal/days', { days: big, file: old?.id }), enabled: big.length > 0, retry: false })
  const left = (day: string) => (full.data?.most != null && day in full.data.days ? full.data.most - full.data.days[day]! : null)

  const need = !person.id && !person.name.trim() ? tr('কনের নাম লিখুন', 'Enter the name of the bride') : personError(person) ?? (!events.length ? tr('অন্তত একটি অনুষ্ঠান যোগ করুন', 'Add at least one event')
    : events.some((e) => !e.day || !e.time) ? tr(`${eventWord(events.find((e) => !e.day || !e.time)!.kind)}-এর তারিখ ও সময় দিন`, `Enter the date and time of: ${eventWord(events.find((e) => !e.day || !e.time)!.kind)}`)
    : events.some((e) => !e.items.length) ? tr(`${eventWord(events.find((e) => !e.items.length)!.kind)}-এর সার্ভিস বাছুন`, `Choose the services of: ${eventWord(events.find((e) => !e.items.length)!.kind)}`)
    : events.some((e) => e.items.some((i) => i.price === null)) ? tr('সব সার্ভিসের দাম লিখুন', 'Enter every price')
    : events.some((e) => e.at_home && !e.address.trim()) ? tr('বাসার ঠিকানা লিখুন', 'Enter the address') : (discount ?? 0) > services ? tr('ছাড় সার্ভিসের দামের চেয়ে বেশি', 'The discount is more than the services')
    : Object.values(terms).some((t) => !t.trim()) ? tr('তিনটি শর্তই লিখুন', 'Enter all three terms') : own && sum !== all ? tr(`কিস্তির যোগফল ${taka(sum)}, মোট ${taka(all)}`, `The instalments are ${taka(sum)}, the total is ${taka(all)}`) : null)

  const save = () => work(async () => {
    const body = { ...personBody(person), package_id: pack, discount: discount ?? 0, note: note.trim() || null, valid_until: until || null, terms, dues,
      events: events.map((e) => ({ id: e.id, kind: e.kind, starts_at: `${e.day}T${e.time}`, ready_at: e.ready ? `${e.day}T${e.ready}` : null, at_home: e.at_home, area_id: e.at_home ? e.area_id : null, address: e.at_home ? e.address.trim() : null, charge: e.at_home ? e.charge ?? 0 : 0, note: e.note.trim() || null,
        items: e.items.map((i) => ({ service_id: i.service_id, for_whom: i.for_whom.trim() || null, price: i.price, member_id: i.member_id, minutes: i.minutes ?? undefined, starts_at: i.time ? `${e.day}T${i.time}` : null })) })) }
    const { file } = await (old ? put<{ file: BridalFile }>(`bridal/${old.id}`, { ...body, version: old.version }) : post<{ file: BridalFile }>('bridal', { ...body, uuid: key }))
    await refresh()
    say(old ? tr('ফাইলটি সংরক্ষণ হয়েছে।', 'The file was saved.') : tr('কোটেশন তৈরি হয়েছে। এবার কনেকে পাঠান।', 'The quotation is ready. Now send it.'))
    navigate(`/bridal/${file.id}`, { replace: true })
  })

  const packages = boot.packages.filter((p) => p.is_active || p.id === pack)
  return (
    <>
      <Bar title={old ? tr(`ফাইল নং ${num(old.number)} বদলান`, `Change file no. ${old.number}`) : tr('ব্রাইডাল বুকিং', 'Bridal booking')} back="/bridal" />
      <Body>
        <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_360px]">
          <div className="min-w-0">
            <Part title={tr('কনে', 'The bride')}>{old && (old.status !== 'quote' || old.money.held > 0) ? <p className="border-y border-line bg-white px-4 py-2.5 font-semibold">{old.customer.name}</p> : <PersonPick value={person} onChange={setPerson} need />}</Part>
            {packages.length > 0 && <Part title={tr('প্যাকেজ', 'Package')}><Select aria-label={tr('প্যাকেজ', 'Package')} value={pack ?? ''} onChange={(e) => choose(packages.find((p) => p.id === +e.target.value))}><option value="">{tr('প্যাকেজ ছাড়া, নিজে সাজাব', 'Without a package')}</option>{packages.map((p) => <option key={p.id} value={p.id}>{p.name} ({taka(p.items.reduce((n, i) => n + i.price, 0))})</option>)}</Select></Part>}
            <Part title={tr('অনুষ্ঠান', 'Events')}>
              <div className="space-y-5">
                {events.map((e) => <EventBlock key={e.key} event={e} left={left(e.day)} change={(c) => change(e.key, c)} set={(k, c) => set(e, k, c)} picking={picking === e.key} pick={() => setPicking(picking === e.key ? null : e.key)}
                  add={(s, more) => change(e.key, { items: [...e.items, line(s, e.kind, more)] })} reprice={(i, member_id) => { const s = serviceOf(boot, i.service_id)!; set(e, i.key, { member_id, ...(i.price === priced(s, e.kind, i.member_id) && { price: priced(s, e.kind, member_id) }) }) }} drop={() => setEvents(events.filter((x) => x.key !== e.key))} />)}
                <div><p className="mb-2 text-sm text-soft">{tr('কোন অনুষ্ঠান যোগ করবেন?', 'Which event to add?')}</p><div className="flex flex-wrap gap-2">{EVENTS.filter((k) => k === 'other' || k === 'trial' || !events.some((e) => e.kind === k)).map((k) => <Button key={k} small icon={Plus} onClick={() => { const e = blank(k); setEvents([...events, e]); setPicking(e.key) }}>{eventWord(k)}</Button>)}</div></div>
              </div>
            </Part>
            <Part title={tr('শর্ত', 'Terms')}>
              <p className="mb-3 text-sm text-soft">{tr('কনে সম্মতি দিলে এই লেখা তারিখসহ সংরক্ষিত থাকবে, পরে আর বদলাবে না।', 'When the bride agrees, this text is kept with the date and never changes.')}</p>
              <div className="space-y-3">{([['cancel', tr('বাতিল করলে', 'When cancelled')], ['change', tr('তারিখ বদলালে', 'When the date changes')], ['refund', tr('টাকা ফেরত', 'Refunds')]] as const).map(([k, name]) => <Field key={k} label={name}><Area value={terms[k]} maxLength={1000} onChange={(e) => setTerms({ ...terms, [k]: e.target.value })} /></Field>)}</div>
            </Part>
            <Part title={tr('নোট', 'Note')}><Area aria-label={tr('নোট', 'Note')} value={note} maxLength={1000} placeholder={tr('শুধু আপনারা দেখবেন, কোটেশনে থাকবে না', 'Only for you, not on the quotation')} onChange={(e) => setNote(e.target.value)} /></Part>
          </div>

          <div>
            <div className="desk:sticky desk:top-20">
              <Part title={tr('হিসাব', 'The sum')}>
                <Rows>
                  {events.map((e) => <Row key={e.key} label={<>{eventWord(e.kind)}{e.day && <span className="text-sm"> {date(e.day)}</span>}</>}>{taka(e.items.reduce((n, i) => n + (i.price ?? 0), 0))}</Row>)}
                  {travel > 0 && <Row label={tr('যাতায়াত', 'Travel')}>{taka(travel)}</Row>}
                  <div className="flex items-center justify-between gap-4 px-4 py-2"><span className="text-soft">{tr('ছাড়', 'Discount')}</span><Money aria-label={tr('ছাড়', 'Discount')} className="w-36" value={discount} onChange={setDiscount} /></div>
                  <Row strong label={tr('মোট', 'Total')}>{taka(all)}</Row>
                </Rows>
                {limit !== null && given * 10000 > limit * list && <p className="mt-2 text-sm font-medium text-bad">{tr(`আপনি সর্বোচ্চ ${num(limit / 100)}% ছাড় দিতে পারেন।`, `You may give up to ${limit / 100} % off.`)}</p>}
              </Part>
              <Part title={tr('কিস্তি', 'Instalments')} extra={own && <Button small look="quiet" onClick={() => setOwn(null)}>{tr('নিজে থেকে সাজান', 'Plan it for me')}</Button>}>
                <div className="space-y-2">
                  {dues.map((d, n) => (
                    <div key={n} className="grid grid-cols-[minmax(0,1fr)_8.5rem_auto] items-center gap-1.5">
                      <Input type="date" className="px-2!" aria-label={tr('কবে', 'When')} value={d.day} onChange={(e) => e.target.value && setOwn(dues.map((x, i) => (i === n ? { ...x, day: e.target.value } : x)))} />
                      <Money aria-label={tr('টাকা', 'Amount')} value={d.amount} onChange={(amount) => setOwn(dues.map((x, i) => (i === n ? { ...x, amount } : x)))} />
                      <Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} disabled={dues.length < 2} onClick={() => setOwn(dues.filter((_, i) => i !== n))} />
                    </div>
                  ))}
                  <div className="flex flex-wrap gap-2">
                    <Button small icon={Plus} disabled={!all} onClick={() => setOwn([...dues, { day: dues.at(-1)?.day ?? today(), amount: Math.max(0, all - sum) || null }])}>{tr('আরেকটি কিস্তি', 'Another one')}</Button>
                    {own && sum !== all && dues.length > 0 && all - sum + (dues.at(-1)!.amount ?? 0) > 0 && <Button small onClick={() => setOwn(dues.map((x, i) => (i === dues.length - 1 ? { ...x, amount: all - sum + (x.amount ?? 0) } : x)))}>{tr('বাকিটা শেষ কিস্তিতে', 'The rest in the last one')}</Button>}
                  </div>
                </div>
              </Part>
              <Field label={tr('এই দাম কত দিন থাকবে', 'These prices stand until')} className="mb-5"><Input type="date" min={today()} value={until} onChange={(e) => setUntil(e.target.value)} /></Field>
              <Button look="main" busy={busy} disabled={!!need} onClick={save} className="min-h-13 w-full text-lg">{old ? tr('সংরক্ষণ করুন', 'Save') : tr('কোটেশন তৈরি করুন', 'Make the quotation')}</Button>
              <p className="mt-2 text-center text-sm text-soft">{need ?? (old?.status === 'booked' ? tr('বুক করা সময়ও সাথে সাথে বদলাবে।', 'The booked times change with it.') : tr('কোটেশনে কারও সময় আটকায় না। কনে রাজি হলে বুক করবেন।', 'A quotation holds no time. Book it when the bride agrees.'))}</p>
            </div>
          </div>
        </div>
        <datalist id="whom">{[tr('কনে', 'Bride'), tr('মা', 'Mother'), tr('শাশুড়ি', 'Mother-in-law'), tr('বোন', 'Sister'), tr('ভাবি', 'Sister-in-law'), tr('বান্ধবী', 'Friend'), tr('বর', 'Groom')].map((w) => <option key={w} value={w} />)}</datalist>
      </Body>
    </>
  )
}

function EventBlock({ event: e, left, change, set, add, reprice, drop, picking, pick }: { event: Event; left: number | null; change: (c: Partial<Event>) => void; set: (key: string, c: Partial<Item>) => void; add: (s: Service, more?: Partial<Item>) => void; reprice: (i: Item, member: number | null) => void; drop: () => void; picking: boolean; pick: () => void }) {
  const boot = useBoot()
  const members = workers(boot)
  const areas = boot.areas.filter((a) => a.is_active || a.id === e.area_id)
  let at = e.time ? minutesOf(`${today()}T${e.time}`) : null
  const rows = e.items.map((i) => {
    const s = serviceOf(boot, i.service_id)
    const start = i.time ? minutesOf(`${today()}T${i.time}`) : at
    const end = start === null ? null : start + (i.minutes ?? s?.work_min ?? 0) + (s?.wait_min ?? 0) + (s?.finish_min ?? 0)
    at = end
    return { i, s, start, end }
  })
  const end = Math.max(0, ...rows.map((r) => r.end ?? 0))
  return (
    <section className="border-t-3 border-brand bg-white" aria-label={eventWord(e.kind)}>
      <header className="flex items-center gap-3 border-b border-line py-1.5 pr-1.5 pl-4">
        <h3 className="grow text-lg">{eventWord(e.kind)}{e.day && <span className="ml-2 text-base font-normal text-soft">{dayLabel(e.day)}</span>}</h3>
        {e.closed ? <span className="py-2 pr-3 text-sm text-soft">{tr('কাজ হয়ে গেছে, আর বদলাবে না', 'Done, no longer changes')}</span> : <Button look="quiet" small icon={Trash2} aria-label={tr('অনুষ্ঠান বাদ দিন', 'Remove the event')} onClick={drop} />}
      </header>
      <fieldset disabled={e.closed} className="min-w-0 space-y-4 px-4 py-4">
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <Field label={tr('তারিখ', 'Date')} className="max-sm:col-span-2"><Input type="date" min={today()} value={e.day} onChange={(x) => change({ day: x.target.value })} /></Field>
          <Field label={tr('কাজ শুরু', 'Work begins')}><Input type="time" step={300} value={e.time} onChange={(x) => change({ time: x.target.value })} /></Field>
          <Field label={tr('কনে তৈরি থাকবেন', 'Bride ready at')} error={!!e.ready && end > minutesOf(`${today()}T${e.ready}`) && tr(`কাজ শেষ হবে ${clock(end)}`, `The work ends at ${clock(end)}`)}><Input type="time" step={300} value={e.ready} onChange={(x) => change({ ready: x.target.value })} /></Field>
        </div>
        {left !== null && BIG.includes(e.kind) && e.day && <p className={cx('text-sm font-medium', left > 0 ? 'text-ok' : 'text-bad')}>{left > 0 ? tr(`এই দিনে আর ${num(left)} জন ব্রাইড নেওয়া যাবে।`, `${left} more bride(s) can be taken on this day.`) : tr('এই দিনে আর ব্রাইড নেওয়া যাবে না।', 'No more brides can be taken on this day.')}</p>}

        {rows.length > 0 && (
          <ol className="divide-y divide-line border-y border-line">
            {rows.map(({ i, s, start, end }) => s && (
              <li key={i.key} className="py-3">
                <div className="flex items-start gap-1"><p className="grow pt-1 leading-snug font-semibold">{named(s)}{start !== null && end !== null && <span className="block text-sm font-normal text-soft">{clock(start)} – {clock(end)}</span>}</p>
                  <Money aria-label={tr('দাম', 'Price')} className="w-32 shrink-0" value={i.price} onChange={(price) => set(i.key, { price })} />
                  <Button look="quiet" small icon={Copy} aria-label={tr('আরেকজনের জন্য একই সার্ভিস', 'The same for one more person')} title={tr('আরেকজনের জন্য', 'For one more')} onClick={() => add(s, { price: i.price, minutes: i.minutes })} />
                  <Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => change({ items: e.items.filter((x) => x.key !== i.key) })} /></div>
                <div className="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-[1fr_1.3fr_5.5rem_8rem]">
                  <Small label={tr('কার জন্য', 'For whom')}><Input list="whom" placeholder={tr('কনে', 'Bride')} value={i.for_whom} maxLength={80} onChange={(x) => set(i.key, { for_whom: x.target.value })} /></Small>
                  <Small label={tr('কে করবেন', 'Who does it')}><Select value={i.member_id ?? ''} onChange={(x) => reprice(i, +x.target.value || null)}><option value="">{tr('যিনি ফাঁকা', 'Whoever is free')}</option>{members.filter((m) => canDo(m, i.service_id)).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Small>
                  <Small label={tr('মিনিট', 'Minutes')}><Whole value={i.minutes} onChange={(n) => set(i.key, { minutes: n })} /></Small>
                  <Small label={tr('আলাদা শুরুর সময়', 'Own start')}><Input type="time" step={300} title={tr('না দিলে আগেরটির পর শুরু হবে', 'Empty: after the one before')} value={i.time} onChange={(x) => set(i.key, { time: x.target.value })} /></Small>
                </div>
              </li>
            ))}
          </ol>
        )}
        {picking ? <div className="space-y-2"><ServicePick picked={e.items.map((i) => i.service_id)} onPick={(s) => add(s)} /><Button small onClick={pick}>{tr('বাছা শেষ', 'Done choosing')}</Button></div> : <Button small icon={Plus} onClick={pick}>{tr('সার্ভিস যোগ করুন', 'Add services')}</Button>}

        <div className="border-t border-line pt-2">
          <Check checked={e.at_home} onChange={(at_home) => change({ at_home, ...(at_home && !e.area_id && areas[0] ? { area_id: areas[0].id, charge: e.charge || areas[0].charge } : {}) })}><House size={17} aria-hidden className="mr-1.5 inline text-accent" />{tr('কনের বাসায় বা ভেন্যুতে গিয়ে', 'At her home or the venue')}</Check>
          {e.at_home && (
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label={tr('এলাকা', 'Area')} hint={areas.find((a) => a.id === e.area_id) && tr(`যেতে ${minutes(areas.find((a) => a.id === e.area_id)!.travel_min)}`, `${minutes(areas.find((a) => a.id === e.area_id)!.travel_min)} one way`)}><Select value={e.area_id ?? ''} onChange={(x) => { const a = areas.find((a) => a.id === +x.target.value); change({ area_id: a?.id ?? null, charge: a?.charge ?? e.charge }) }}><option value="">{tr('তালিকার বাইরে', 'Not in the list')}</option>{areas.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select></Field>
              <Field label={tr('যাতায়াত খরচ', 'Travel charge')}><Money value={e.charge} onChange={(charge) => change({ charge })} /></Field>
              <Field label={tr('ঠিকানা', 'Address')} className="sm:col-span-2"><Area value={e.address} maxLength={400} onChange={(x) => change({ address: x.target.value })} /></Field>
            </div>
          )}
        </div>
        <Input aria-label={tr('অনুষ্ঠানের নোট', 'Note for this event')} placeholder={tr('নোট: শাড়ির রং, থিম, কে সাথে থাকবেন', 'Note: colour of the saree, theme, who comes along')} value={e.note} maxLength={500} onChange={(x) => change({ note: x.target.value })} />
      </fieldset>
    </section>
  )
}
const Small = ({ label, children }: { label: string; children: React.ReactNode }) => <label className="block min-w-0"><span className="block text-xs text-soft">{label}</span>{children}</label>
