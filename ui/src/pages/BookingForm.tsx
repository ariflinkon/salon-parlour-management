import { useQuery } from '@tanstack/react-query'
import { ArrowDown, ArrowUp, House, Mic, Repeat, Trash2 } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { get, put, uuid } from '../lib/api'
import { canDo, memberOf, serviceOf, useBoot, useOnline, useRefresh, workers } from '../lib/boot'
import { addDays, clock, dayLabel, hhmm, minutes, minutesOf, num, shortClock, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { byLength, priceOf } from '../lib/money'
import { drop, submit, waiting } from '../lib/offline'
import type { Booking, Gender, Length } from '../lib/types'
import { LENGTHS, lengthWord, levelWord } from '../lib/words'
import { personBody, personError, personOf, PersonPick, ServicePick, type Person } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { VoiceSheet, type Understood } from '../parts/VoiceSheet'
import { Area, Button, Check, Choice, cx, Field, Input, Loaded, Money, Part, Select, useToast, useWork, Whole } from '../parts/ui'

interface Home { area_id: number | null; address: string; contact: string; travel_min: number | null; charge: number | null }
interface Item { key: string; service_id: number; member_id: number | null; place_id: number | null; length: Length | ''; price?: number | null }

export default function BookingForm() {
  const { id } = useParams()
  const query = useQuery({ queryKey: ['booking', id], queryFn: () => get<{ booking: Booking }>(`bookings/${id}`), enabled: !!id, refetchOnWindowFocus: false })
  if (!id) return <Form />
  return <Loaded query={query}>{(d) => <Form key={d.booking.id} old={d.booking} />}</Loaded>
}

function Form({ old }: { old?: Booking }) {
  const boot = useBoot()
  const online = useOnline()
  const [query] = useSearchParams()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  // A booking made offline that could not be kept comes back here to get another time.
  const [again] = useState(() => waiting().find((w) => w.uuid === query.get('again')))
  const before = again?.body as { items?: Item[]; note?: string; name?: string; phone?: string; customer_id?: number; start?: string; home?: Home | null } | undefined
  const [items, setItems] = useState<Item[]>(() => old ? old.items.map((i) => ({ key: uuid(), service_id: i.service_id, member_id: i.member_id, place_id: i.place_id, length: i.length || '', price: i.price }))
    : before?.items?.map((i) => ({ ...i, key: uuid(), length: i.length ?? '', member_id: i.member_id ?? null, place_id: i.place_id ?? null }))
    ?? (query.get('services') ?? '').split(',').filter(Boolean).map((s) => ({ key: uuid(), service_id: +s, member_id: +(query.get('member') ?? 0) || null, place_id: null, length: '' })))
  const [person, setPerson] = useState<Person>(() => old ? personOf(old.customer) : { id: before?.customer_id ?? (+(query.get('customer') ?? 0) || null), name: before?.name ?? query.get('name') ?? '', phone: before?.phone ?? query.get('phone') ?? '' })
  const [day, setDay] = useState(old?.day ?? before?.start?.slice(0, 10) ?? query.get('day') ?? today())
  const [time, setTime] = useState<string | null>(old ? old.starts_at.slice(11) : again ? null : query.get('time'))
  const [gender, setGender] = useState<Gender | null>(old?.want_gender ?? null)
  const [note, setNote] = useState(old?.note ?? before?.note ?? '')
  const [repeat, setRepeat] = useState<{ unit: 'week' | 'month'; every: number; times: number } | null>(null)
  const areas = boot.areas.filter((a) => a.is_active || a.id === old?.visit?.area_id)
  const at = (id: number | null): Pick<Home, 'area_id' | 'travel_min' | 'charge'> => { const a = areas.find((x) => x.id === id); return { area_id: a?.id ?? null, travel_min: a?.travel_min ?? 30, charge: a?.charge ?? 0 } }
  const [home, setHome] = useState<Home | null>(() => old?.visit ? { ...old.visit, contact: old.visit.contact ?? '' } : before?.home ? { ...before.home, contact: before.home.contact ?? '' } : boot.bridal && query.get('home') ? { ...at(areas[0]?.id ?? null), address: '', contact: '' } : null)
  const [picking, setPicking] = useState(!items.length)
  const [speaking, setSpeaking] = useState(false)
  const first = +(query.get('member') ?? 0) || null

  const members = workers(boot)
  const genders = new Set(members.map((m) => m.gender).filter(Boolean)).size > 1
  const set = (key: string, change: Partial<Item>) => setItems((all) => all.map((i) => (i.key === key ? { ...i, ...change } : i)))
  const move = (n: number, by: number) => setItems((all) => { const next = [...all]; next.splice(n + by, 0, ...next.splice(n, 1)); return next })
  const length = items.reduce((n, i) => { const s = serviceOf(boot, i.service_id); return n + (s ? s.work_min + s.wait_min + s.finish_min : 0) }, 0)
  const chosen = [...new Set(items.map((i) => i.member_id))]
  const sum = items.reduce((n, i) => { const s = serviceOf(boot, i.service_id); return n + (i.price ?? (s ? priceOf(s, i.length, memberOf(boot, i.member_id)?.level) : 0) ?? 0) }, 0)

  const times = useQuery({
    queryKey: ['times', day, items.map((i) => i.service_id), chosen, gender, home?.travel_min, !!home],
    queryFn: () => get<{ times: string[] }>('times', { day, services: items.map((i) => i.service_id), member_id: chosen.length === 1 ? chosen[0] : null, gender, travel: home ? home.travel_min ?? 0 : null }),
    enabled: items.length > 0, staleTime: 10_000, retry: false,
  })
  const free = times.data?.times ?? []
  const parts = useMemo(() => ([[tr('সকাল', 'Morning'), 0, 720], [tr('দুপুর ও বিকাল', 'Afternoon'), 720, 1080], [tr('সন্ধ্যা', 'Evening'), 1080, 1440]] as const)
    .map(([name, from, to]) => ({ name, rows: free.filter((t) => { const m = minutesOf('0000-00-00T' + t); return m >= from && m < to }) })).filter((p) => p.rows.length), [free])
  useEffect(() => { if (query.get('time') && !old && !again && first && items.length === 0) setPicking(true) }, [])

  const need = !items.length ? tr('অন্তত একটি সার্ভিস বাছুন', 'Choose at least one service') : !person.id && !person.name.trim() && !person.phone.trim() ? tr('কাস্টমারের নাম বা নম্বর দিন', 'Enter a name or number') : personError(person) ?? (home && home.address.trim().length < 5 ? tr('বাসার ঠিকানা লিখুন', 'Enter the address') : !time ? tr('সময় বাছুন', 'Choose a time') : null)

  // Only a proposal: it stands in the form, and whoever is at the counter looks at it.
  const heard = (found: Understood) => {
    setSpeaking(false)
    if (found.items.length) { setItems(found.items.map((i) => ({ key: uuid(), service_id: i.service_id, member_id: i.member_id, place_id: null, length: '' }))); setPicking(false) }
    if (found.day) setDay(found.day)
    if (found.time) setTime(found.time)
    if (found.name || found.phone) setPerson({ id: null, name: found.name ?? '', phone: found.phone ?? '' })
    if (found.note) setNote(found.note)
    say(tr('যা বোঝা গেছে বসানো হয়েছে। মিলিয়ে দেখে নিশ্চিত করুন।', 'What was understood is filled in. Check it before you confirm.'))
  }

  const save = () => work(async () => {
    const body = { start: `${day}T${time}`, want_gender: gender, note: note.trim() || null, ...personBody(person),
      ...(home ? { home: { area_id: home.area_id, address: home.address.trim(), contact: home.contact.trim() || null, travel_min: home.travel_min ?? 0, charge: home.charge ?? 0 } } : old?.visit ? { home: null } : {}),
      items: items.map((i) => ({ service_id: i.service_id, ...(i.member_id && { member_id: i.member_id }), ...(i.place_id && !home && { place_id: i.place_id }), ...(i.length && { length: i.length }), ...(old && i.price != null && { price: i.price }) })) }
    if (old) {
      await put(`bookings/${old.id}`, { ...body, version: old.version })
      say(tr('বুকিং বদলানো হয়েছে।', 'The booking was changed.'))
    } else {
      const done = await submit<{ booking: Booking; made: number; left_out: string[] }>('booking', { ...body, uuid: uuid(), ...(repeat && { repeat }), ...(query.get('waiting') && { waiting_id: +query.get('waiting')! }) },
        { name: person.name || person.phone, start: body.start, minutes: length, member_id: items[0]!.member_id, services: items.map((i) => serviceOf(boot, i.service_id)?.name) }, boot.me.name)
      if (again) await drop(again.uuid)
      if ('kept' in done) say(tr('ইন্টারনেট নেই। বুকিংটি অপেক্ষমাণ, সংযোগ ফিরলে নিশ্চিত হবে।', 'There is no internet. The booking waits and is confirmed when it is back.'))
      else if (repeat) say(done.sent.left_out.length ? tr(`${num(done.sent.made)}টি বুকিং হয়েছে। সময় খালি না থাকায় বাদ: ${done.sent.left_out.map((d) => dayLabel(d)).join('; ')}`, `${done.sent.made} bookings made. Left out, the time was taken: ${done.sent.left_out.map((d) => dayLabel(d)).join('; ')}`) : tr(`${num(done.sent.made)}টি বুকিং হয়েছে।`, `${done.sent.made} bookings made.`))
      else say(tr('বুকিং নিশ্চিত হয়েছে।', 'The booking is confirmed.'))
    }
    void refresh()
    navigate(`/?day=${day}`, { replace: true })
  })

  return (
    <>
      <Bar title={old ? tr('বুকিং বদলান', 'Change the booking') : tr('নতুন বুকিং', 'New booking')} back="/" />
      <Body>
        {!old && boot.helps?.includes('voice') && <Button icon={Mic} className="mb-5 w-full sm:w-auto" onClick={() => setSpeaking(true)}>{tr('বলে বুকিং দিন', 'Book by voice')}</Button>}
        {speaking && <VoiceSheet onDone={heard} onClose={() => setSpeaking(false)} />}
        <div className="grid gap-x-9 grid-cols-1 desk:grid-cols-[minmax(0,1fr)_400px]">
          <div>
            <Part title={tr('সার্ভিস', 'Services')} extra={items.length > 0 && <span className="text-sm text-soft">{minutes(length)}{sum > 0 && ` · ${taka(sum)}`}</span>}>
              {items.length > 0 && (
                <ol className="mb-3 divide-y divide-line border-y border-rule bg-white">
                  {items.map((item, n) => {
                    const s = serviceOf(boot, item.service_id)
                    if (!s) return null
                    const able = members.filter((m) => canDo(m, s.id) && (!gender || m.gender === gender || m.id === item.member_id))
                    const price = item.price ?? priceOf(s, item.length, memberOf(boot, item.member_id)?.level)
                    return (
                      <li key={item.key} className="px-3 py-3">
                        <div className="flex items-start gap-2">
                          <div className="grow leading-snug"><p className="font-semibold">{named(s)}</p><p className="text-sm text-soft">{minutes(s.work_min + s.wait_min + s.finish_min)}{s.wait_min > 0 && tr(` (মাঝে ${minutes(s.wait_min)} অপেক্ষা)`, ` (${minutes(s.wait_min)} waiting in between)`)}{price !== null && ` · ${taka(price)}`}</p></div>
                          {items.length > 1 && <>
                            <Button look="quiet" small icon={ArrowUp} disabled={n === 0} aria-label={tr('আগে নিন', 'Earlier')} onClick={() => move(n, -1)} />
                            <Button look="quiet" small icon={ArrowDown} disabled={n === items.length - 1} aria-label={tr('পরে নিন', 'Later')} onClick={() => move(n, 1)} />
                          </>}
                          <Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setItems((all) => all.filter((i) => i.key !== item.key))} />
                        </div>
                        <div className="mt-2 grid gap-2 sm:grid-cols-2">
                          <Select aria-label={tr('কে করবেন', 'Who does it')} value={item.member_id ?? ''} onChange={(e) => set(item.key, { member_id: +e.target.value || null, price: undefined })}>
                            <option value="">{tr('যিনি ফাঁকা আছেন', 'Whoever is free')}</option>
                            {able.map((m) => <option key={m.id} value={m.id}>{m.name} ({levelWord(m.level)})</option>)}
                          </Select>
                          {byLength(s) && <Select aria-label={tr('চুলের দৈর্ঘ্য', 'Hair length')} value={item.length} onChange={(e) => set(item.key, { length: e.target.value as Length | '', price: undefined })}>
                            <option value="">{tr('চুলের দৈর্ঘ্য', 'Hair length')}</option>
                            {LENGTHS.map((l) => <option key={l} value={l}>{lengthWord(l)}</option>)}
                          </Select>}
                          {s.place !== 'none' && !home && <Select aria-label={tr('চেয়ার বা রুম', 'Chair or room')} value={item.place_id ?? ''} onChange={(e) => set(item.key, { place_id: +e.target.value || null })}>
                            <option value="">{s.place === 'chair' ? tr('যে চেয়ার খালি', 'Any free chair') : tr('যে রুম খালি', 'Any free room')}</option>
                            {boot.places.filter((p) => p.is_active && p.kind === s.place).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                          </Select>}
                        </div>
                      </li>
                    )
                  })}
                </ol>
              )}
              {picking ? <ServicePick picked={items.map((i) => i.service_id)} onPick={(s) => { setItems((all) => [...all, { key: uuid(), service_id: s.id, member_id: first && canDo(memberOf(boot, first)!, s.id) ? first : null, place_id: null, length: '' }]) }} />
                : <Button onClick={() => setPicking(true)}>{tr('আরও সার্ভিস যোগ করুন', 'Add another service')}</Button>}
            </Part>
            <Part title={tr('কাস্টমার', 'Customer')}>
              <PersonPick value={person} onChange={setPerson} need />
              {genders && <div className="mt-4"><p className="mb-1 text-sm font-medium">{tr('কার হাতে কাজ চান', 'Preferred staff')}</p><Choice small label={tr('কার হাতে কাজ চান', 'Preferred staff')} value={gender} onChange={setGender} options={[{ value: null, label: tr('যে কেউ', 'Anybody') }, { value: 'female', label: tr('নারী স্টাফ', 'A woman') }, { value: 'male', label: tr('পুরুষ স্টাফ', 'A man') }]} /></div>}
              {(boot.bridal || home) && <div className="mt-4 border-y border-line bg-white px-4 py-1">
                <Check checked={!!home} onChange={(on) => setHome(on ? { ...at(areas[0]?.id ?? null), address: '', contact: '' } : null)}><House size={17} aria-hidden className="mr-1.5 inline text-accent" />{tr('হোম সার্ভিস, কাস্টমারের বাসায়', 'Home service, at their home')}</Check>
                {home && <div className="grid grid-cols-2 gap-3 pb-3">
                  <Field label={tr('এলাকা', 'Area')} className="col-span-2"><Select value={home.area_id ?? ''} onChange={(e) => setHome({ ...home, ...at(+e.target.value || null) })}><option value="">{tr('তালিকার বাইরে', 'Not in the list')}</option>{areas.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}</Select></Field>
                  <Field label={tr('ঠিকানা', 'Address')} className="col-span-2"><Area value={home.address} maxLength={400} onChange={(e) => setHome({ ...home, address: e.target.value })} /></Field>
                  <Field label={tr('যেতে কত মিনিট', 'Minutes one way')} hint={tr('যাওয়া-আসার সময়ও আটকে থাকবে', 'The way there and back is kept free')}><Whole value={home.travel_min} onChange={(travel_min) => setHome({ ...home, travel_min: travel_min === null ? null : Math.min(480, travel_min) })} /></Field>
                  <Field label={tr('যাতায়াত খরচ', 'Travel charge')}><Money value={home.charge} onChange={(charge) => setHome({ ...home, charge })} /></Field>
                  <Field label={tr('জরুরি যোগাযোগ', 'Emergency contact')} hint={tr('সেখানে আর কাকে ফোন করা যায়। শুধু কাউন্টার দেখবে।', 'Whom else to call there. Only the counter sees it.')} className="col-span-2"><Input value={home.contact} maxLength={120} onChange={(e) => setHome({ ...home, contact: e.target.value })} /></Field>
                </div>}
              </div>}
              <Field label={tr('নোট', 'Note')} className="mt-4"><Area value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} /></Field>
            </Part>
          </div>

          <div>
            <Part title={tr('দিন ও সময়', 'Day and time')}>
              <div className="flex gap-2">
                <Input type="date" aria-label={tr('দিন', 'Day')} value={day} min={old ? undefined : today()} onChange={(e) => e.target.value && setDay(e.target.value)} />
                <Button onClick={() => setDay(addDays(day, 1))}>{tr('পরের দিন', 'Next day')}</Button>
              </div>
              <p className="mt-2 font-semibold">{dayLabel(day)}{time && `, ${clock('0000-00-00T' + time)}`}</p>
              {!old && time && free.length > 0 && !free.includes(time) && <p className="mt-1 text-sm text-wait">{tr('এই সময়টি ফাঁকা তালিকায় নেই। নিশ্চিত করার সময় আবার দেখা হবে।', 'This time is not in the list of free times. It is checked again when you confirm.')}</p>}
              {!items.length ? <p className="mt-2 text-sm text-soft">{tr('সার্ভিস বাছলে ফাঁকা সময় দেখা যাবে।', 'Free times are shown once a service is chosen.')}</p>
                : !online || times.error ? <p className="mt-2 rounded bg-wait-wash px-3 py-2 text-sm text-wait">{tr('ইন্টারনেট নেই, তাই ফাঁকা সময় জানা যাচ্ছে না। সময় লিখে দিন, সংযোগ ফিরলে নিশ্চিত হবে।', 'Without internet the free times are not known. Enter a time; it is confirmed when the internet is back.')}</p>
                : times.isPending ? <p className="mt-2 text-sm text-soft">{tr('ফাঁকা সময় দেখা হচ্ছে…', 'Looking for free times…')}</p>
                : !free.length ? <p className="mt-2 rounded bg-wait-wash px-3 py-2 text-sm text-wait">{tr('এই দিনে এতগুলো সার্ভিসের জন্য একটানা ফাঁকা সময় নেই। অন্য দিন দেখুন বা অপেক্ষমাণ তালিকায় রাখুন।', 'No free time for all this on this day. Try another day or use the waitlist.')}</p>
                : <div className="scroll-thin mt-3 max-h-80 space-y-3 overflow-y-auto pr-1">{parts.map((p) => (
                  <div key={p.name}><p className="mb-1 text-xs font-semibold text-accent">{p.name}</p>
                    <div className="grid grid-cols-5 gap-1.5">{p.rows.map((t) => <button key={t} type="button" aria-pressed={t === time} onClick={() => setTime(t)} className={cx('min-h-10 rounded border text-sm font-medium', t === time ? 'border-brand bg-brand text-white' : 'border-rule bg-white hover:border-brand hover:text-brand')}>{shortClock('0000-00-00T' + t)}</button>)}</div>
                  </div>))}</div>}
              <Field label={tr('অন্য সময় লিখুন', 'Enter another time')} hint={tr('কাজের সময়ের বাইরেও দেওয়া যায়।', 'Outside the opening hours is possible too.')} className="mt-3">
                <Input type="time" step={300} value={time ?? ''} onChange={(e) => { const [h, m] = e.target.value.split(':').map(Number); setTime(e.target.value ? hhmm(h! * 60 + Math.floor(m! / 5) * 5) : null) }} />
              </Field>
            </Part>
            {!old && (
              <Part title={tr('নিয়মিত বুকিং', 'Repeated booking')}>
                {repeat ? (
                  <div className="space-y-3">
                    <Choice small label={tr('কত পর পর', 'How often')} value={`${repeat.every}${repeat.unit}`} onChange={(v) => setRepeat({ ...repeat, every: parseInt(v), unit: v.endsWith('week') ? 'week' : 'month' })} options={[{ value: '1week', label: tr('প্রতি সপ্তাহ', 'Weekly') }, { value: '2week', label: tr('২ সপ্তাহ', '2 weeks') }, { value: '1month', label: tr('প্রতি মাস', 'Monthly') }]} />
                    <div className="flex items-end gap-2"><Field label={tr('মোট কতবার (২ থেকে ২৬)', 'How many times (2 to 26)')} className="grow"><Whole value={repeat.times} onChange={(n) => setRepeat({ ...repeat, times: Math.min(26, n ?? 2) })} /></Field><Button look="quiet" onClick={() => setRepeat(null)}>{tr('একবারই', 'Only once')}</Button></div>
                  </div>
                ) : <Button icon={Repeat} disabled={!online} onClick={() => setRepeat({ unit: 'month', every: 1, times: 3 })}>{tr('বারবার বুক করুন', 'Repeat this booking')}</Button>}
              </Part>
            )}
          </div>
        </div>
        <div className="sticky bottom-0 -mx-4 flex items-center gap-3 border-t border-rule bg-ground px-4 py-3 max-desk:bottom-[calc(4rem+env(safe-area-inset-bottom))] desk:-mx-7 desk:px-7">
          <Button look="main" busy={busy} disabled={!!need || (!!repeat && repeat.times < 2)} onClick={save}>{old ? tr('সংরক্ষণ করুন', 'Save') : tr('বুকিং নিশ্চিত করুন', 'Confirm the booking')}</Button>
          <p className="text-sm text-soft">{need ?? `${dayLabel(day)}, ${clock('0000-00-00T' + time)}`}</p>
        </div>
      </Body>
    </>
  )
}
