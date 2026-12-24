import { useQuery } from '@tanstack/react-query'
import { Check, ChevronDown, MapPin, Phone, Plus } from 'lucide-react'
import { useMemo, useState, type ReactNode } from 'react'
import { useNavigate, useParams, useSearchParams } from 'react-router'
import { ApiError, get, post, problem, uuid } from '../lib/api'
import { addDays, cleanPhone, clock, date, dayLabel, dayName, minutes, minutesOf, percent, phone, shortClock, taka, today, weekday } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Brand, Gender, Hours, Length, Method, OfferRule, Status } from '../lib/types'
import { LENGTHS, lengthWord, methodWord } from '../lib/words'
import { LangButton } from '../pages/Door'
import { Photo } from '../parts/Photo'
import { whenText } from '../lib/offer'
import { BrandContext, useBrand, useBrandColours } from '../parts/brand'
import { Area, Button, Choice, cx, Empty, Field, Input, Loaded, Money, Tag, useToast, useWork } from '../parts/ui'

export interface Salon { name: string; phone: string | null; address: string | null; logo: string | null; note?: string | null }
export interface Wallets { bkash: string | null; nagad: string | null; qr: string | null }
interface Page {
  brand: Brand; salon: Salon; takes: boolean; days: number; deposit: number; wallets: Wallets; hours: Hours; closed_dates: string[]; ticket: string; genders: boolean
  categories: { id: number; name: string; name_en: string | null }[]
  services: { id: number; category_id: number; name: string; name_en: string | null; minutes: number; by_length: boolean; price: [number, number] | null }[]
  people: { id: number; name: string; service_ids: number[] }[]
  branch: number; branches: { id: number; name: string; address: string | null }[]; offers: OfferRule[]; gallery: { uuid: string; kind: 'before' | 'after'; service_id: number | null }[]
}

/** The page of a salon is the salon's: its logo and name are large, the product stands small at the foot. */
export function Frame({ salon, brand, children }: { salon: Salon; brand: Brand; children: ReactNode }) {
  useBrandColours(brand)
  return (
    <BrandContext value={brand}>
      <div className="min-h-dvh">
        <header className="border-b-4 border-accent bg-brand text-white">
          <div className="mx-auto flex max-w-3xl items-start gap-4 px-5 pt-4 pb-6">
            {salon.logo && <img src={salon.logo} alt="" className="size-16 shrink-0 bg-white object-contain p-1" />}
            <div className="grow"><h1 className="text-2xl">{salon.name}</h1>
              {salon.address && <p className="mt-1 flex items-start gap-1.5 text-sm text-white/85"><MapPin size={16} className="mt-1 shrink-0" aria-hidden />{salon.address}</p>}
              {salon.phone && <a href={`tel:${salon.phone}`} className="mt-0.5 flex items-center gap-1.5 text-sm font-medium text-white"><Phone size={16} aria-hidden />{phone(salon.phone)}</a>}</div>
            <LangButton light />
          </div>
        </header>
        <main className="mx-auto max-w-3xl px-5 py-6">{children}</main>
        <Foot />
      </div>
    </BrandContext>
  )
}
const Foot = () => { const { name } = useBrand(); return <footer className="mx-auto max-w-3xl border-t border-line px-5 py-5 text-sm text-soft">{tr(`${name} দিয়ে চলছে`, `Runs on ${name}`)}</footer> }
const Missing = () => <div className="flex min-h-dvh items-center justify-center p-6"><Empty title={tr('এই ঠিকানায় কোনো পার্লার নেই', 'There is no salon at this address')}>{tr('লিংকটি ঠিক আছে কি না পার্লারে জেনে নিন।', 'Ask the salon for the right link.')}</Empty></div>

const priceOf = (p: [number, number] | null) => (p === null ? '' : p[0] === p[1] ? taka(p[0]) : tr(`${taka(p[0])} থেকে`, `from ${taka(p[0])}`))

export default function BookPage() {
  const { slug } = useParams()
  const [params, setParams] = useSearchParams()
  const branch = params.get('branch')
  // The ticket inside says when the page was opened, so the page is not asked for again while somebody fills it in.
  const page = useQuery({ queryKey: ['public', slug, 'page', branch], queryFn: () => get<Page>(`public/${slug}`, { branch }), staleTime: Infinity, refetchOnWindowFocus: false, retry: (n, e) => n < 2 && !(e instanceof ApiError && e.status === 404) })
  if (page.error instanceof ApiError && page.error.status === 404) return <Missing />
  return <Loaded query={page}>{(p) => <Frame salon={p.salon} brand={p.brand}>{p.branches.length > 1 && <Branches page={p} onPick={(id) => setParams({ branch: String(id) }, { replace: true })} />}<Form key={p.branch} page={p} slug={slug!} reload={() => page.refetch()} /></Frame>}</Loaded>
}

const Branches = ({ page, onPick }: { page: Page; onPick: (id: number) => void }) => (
  <section className="mb-8"><h2 className="mb-2 text-xl">{tr('কোন শাখায় আসবেন', 'Which branch')}</h2><div role="radiogroup" aria-label={tr('শাখা', 'Branches')} className="divide-y divide-line border-y border-rule bg-white">{page.branches.map((b) => { const on = b.id === page.branch; return <button key={b.id} type="button" role="radio" aria-checked={on} onClick={() => onPick(b.id)} className={cx('flex min-h-13 w-full items-center gap-3 px-4 py-2 text-left hover:bg-wash', on && 'bg-wash')}><span className={cx('size-5 shrink-0 rounded-full border-2', on ? 'border-brand bg-brand ring-3 ring-white ring-inset' : 'border-rule')} aria-hidden /><span className="leading-snug"><span className="font-semibold">{b.name}</span>{b.address && <span className="block text-sm text-soft">{b.address}</span>}</span></button> })}</div></section>
)
/** What the salon offers now, in its own words and with the exact conditions. */
const Offers = ({ page }: { page: Page }) => (
  <section className="mb-9"><h2 className="mb-2 text-xl">{tr('এখনকার অফার', 'Offers')}</h2><ul className="divide-y divide-line border-y border-line bg-white">{page.offers.map((o, n) => <li key={n} className="flex items-baseline gap-4 px-4 py-2.5"><span className="narrow w-18 shrink-0 text-xl font-bold text-accent">{o.percent ? percent(o.percent) : taka(o.amount!)}</span><span className="leading-snug"><span className="font-semibold">{o.name}</span><span className="block text-sm text-soft">{[o.min_total > 0 && tr(`${taka(o.min_total)} বা বেশি বিলে`, `on ${taka(o.min_total)} or more`), o.service_ids?.map((id) => page.services.find((s) => s.id === id)).filter((s) => !!s).map((s) => named(s)).join(', '), o.who === 'birthday' ? tr('জন্মদিনের আগে-পরে ৭ দিন', 'within 7 days of your birthday') : o.who === 'new' && tr('প্রথমবার এলে', 'on your first visit'), whenText(o)].filter(Boolean).join(' · ') || tr('সব সার্ভিসে', 'on every service')}</span></span></li>)}</ul></section>
)
/** Real work of this salon: only pictures whose owner allowed it. */
const Gallery = ({ page, slug }: { page: Page; slug: string }) => (
  <section className="mb-9"><h2 className="mb-2 text-xl">{tr('আমাদের কাজ', 'Our work')}</h2><ul className="scroll-thin -mx-5 flex gap-3 overflow-x-auto px-5 pb-2">{page.gallery.map((p) => { const s = page.services.find((x) => x.id === p.service_id); const word = p.kind === 'before' ? tr('আগে', 'Before') : tr('পরে', 'After'); return <li key={p.uuid} className="w-36 shrink-0"><Photo path={`public/${slug}/gallery/${p.uuid}`} alt={[word, s && named(s)].filter(Boolean).join(', ')} className="aspect-[3/4] w-full object-cover" /><p className="mt-1 text-sm leading-snug"><span className="font-semibold">{word}</span>{s && <span className="text-soft"> {named(s)}</span>}</p></li> })}</ul></section>
)

const Step = ({ n, title, children, extra }: { n: string; title: string; children: ReactNode; extra?: ReactNode }) => <section className="mb-9"><h2 className="mb-3 flex items-baseline gap-3 text-xl"><span className="narrow font-bold text-accent">{n}</span>{title}<span className="ml-auto text-sm font-normal text-soft">{extra}</span></h2>{children}</section>

function Form({ page, slug, reload }: { page: Page; slug: string; reload: () => Promise<unknown> }) {
  const navigate = useNavigate()
  const say = useToast()
  const [picked, setPicked] = useState<number[]>([])
  const [length, setLength] = useState<Length | null>(null)
  const [member, setMember] = useState<number | null>(null)
  const [gender, setGender] = useState<Gender | null>(null)
  const [day, setDay] = useState(today())
  const [time, setTime] = useState<string | null>(null)
  const [who, setWho] = useState({ name: '', phone: '', note: '', website: '' })
  const [key] = useState(uuid)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const services = picked.map((id) => page.services.find((s) => s.id === id)!)
  const people = page.people.filter((p) => picked.every((id) => !p.service_ids.length || p.service_ids.includes(id)))
  const chosen = people.some((p) => p.id === member) ? member : null
  const times = useQuery({ queryKey: ['public', slug, 'times', page.branch, day, picked, chosen, gender], queryFn: () => get<{ times: string[] }>(`public/${slug}/times`, { branch: page.branch, day, services: picked, member_id: chosen, gender: chosen ? null : gender }), enabled: picked.length > 0 && page.takes })
  const days = useMemo(() => Array.from({ length: Math.min(page.days, 90) + 1 }, (_, n) => addDays(today(), n)).filter((d) => page.hours[weekday(d)] && !page.closed_dates.includes(d)), [page])
  const free = times.data?.times ?? []
  const groups = ([[tr('সকাল', 'Morning'), 0, 720], [tr('দুপুর ও বিকাল', 'Afternoon'), 720, 1080], [tr('সন্ধ্যা', 'Evening'), 1080, 1440]] as const).map(([name, a, b]) => ({ name, rows: free.filter((t) => { const m = minutesOf('0000-00-00T' + t); return m >= a && m < b }) })).filter((g) => g.rows.length)
  const picks = time && free.includes(time) ? time : null
  const byLength = services.some((s) => s.by_length)
  const need = !picked.length ? tr('সার্ভিস বাছুন', 'Choose a service') : byLength && !length ? tr('চুলের দৈর্ঘ্য বাছুন', 'Choose the hair length') : !picks ? tr('সময় বাছুন', 'Choose a time') : who.name.trim().length < 2 ? tr('নাম লিখুন', 'Enter your name') : !cleanPhone(who.phone) ? tr('১১ সংখ্যার মোবাইল নম্বর দিন', 'Enter a mobile number of 11 digits') : null
  const low = services.reduce((n, s) => n + (s.price?.[0] ?? 0), 0)

  const send = async () => {
    setBusy(true)
    setError('')
    try {
      const { code } = await post<{ code: string }>(`public/${slug}/requests`, { branch: page.branch, uuid: key, ticket: page.ticket, name: who.name.trim(), phone: cleanPhone(who.phone), note: who.note.trim() || null, website: who.website, start: `${day}T${picks}`, services: picked, length: byLength ? length : null, member_id: chosen, gender: chosen ? null : gender })
      navigate(`/b/${slug}/${code}`)
    } catch (e) {
      setError(problem(e))
      say(problem(e), 'bad')
      if (e instanceof ApiError && e.code === 'BUSY') { setTime(null); void times.refetch() }
      if (e instanceof ApiError && e.code === 'AGAIN') void reload()
    } finally { setBusy(false) }
  }

  if (!page.takes) return <><Empty title={tr('এখন অনলাইনে বুকিং নেওয়া হচ্ছে না', 'Online booking is closed now')}>{page.salon.phone && <a href={`tel:${page.salon.phone}`} className="font-semibold text-brand underline">{tr(`ফোন করুন: ${phone(page.salon.phone)}`, `Call ${page.salon.phone}`)}</a>}</Empty></>
  return (
    <>
      {page.salon.note && <p className="mb-7 border-l-4 border-accent bg-white px-4 py-2.5 whitespace-pre-line">{page.salon.note}</p>}
      {page.offers.length > 0 && <Offers page={page} />}
      {page.gallery.length > 0 && <Gallery page={page} slug={slug} />}
      <Step n={tr('১', '1')} title={tr('কী করাতে চান', 'What would you like')} extra={services.length > 0 && minutes(services.reduce((n, s) => n + s.minutes, 0))}>
        <div className="border-y border-rule bg-white">
          {page.categories.map((c, n) => { const rows = page.services.filter((s) => s.category_id === c.id); return (
            <details key={c.id} open={page.categories.length < 4 || n === 0 || undefined} className="group border-b border-line last:border-b-0">
              <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 font-semibold group-open:text-brand [&::-webkit-details-marker]:hidden">{named(c)}<span className="ml-auto text-right text-sm font-normal text-soft"><span className="mr-2">{rows.filter((s) => picked.includes(s.id)).map(named).join(', ')}</span></span><ChevronDown size={18} className="shrink-0 text-accent group-open:rotate-180" aria-hidden /></summary>
              {rows.map((s) => { const on = picked.includes(s.id); return (
                <button key={s.id} type="button" aria-pressed={on} disabled={!on && picked.length >= 6} onClick={() => { setPicked(on ? picked.filter((x) => x !== s.id) : [...picked, s.id]); setTime(null) }} className={cx('flex min-h-13 w-full items-center gap-3 border-t border-line px-4 py-2 text-left hover:bg-wash disabled:opacity-50', on && 'bg-wash')}>
                  <span className={cx('flex size-6 shrink-0 items-center justify-center rounded border', on ? 'border-brand bg-brand text-white' : 'border-rule text-accent')}>{on ? <Check size={16} aria-hidden /> : <Plus size={16} aria-hidden />}</span>
                  <span className="grow leading-snug"><span className="font-medium">{named(s)}</span><span className="block text-sm text-soft">{minutes(s.minutes)}</span></span><span className="font-medium whitespace-nowrap">{priceOf(s.price)}</span>
                </button>) })}
            </details>) })}
        </div>
        {byLength && <div className="mt-4"><p className="mb-1.5 font-medium">{tr('চুলের দৈর্ঘ্য', 'Hair length')}</p><Choice wrap small label={tr('চুলের দৈর্ঘ্য', 'Hair length')} value={length} onChange={setLength} options={LENGTHS.map((l) => ({ value: l as Length | null, label: lengthWord(l) }))} /></div>}
      </Step>
      <Step n={tr('২', '2')} title={tr('কবে, কখন', 'When')}>
        {picked.length > 0 && (people.length > 1 || page.genders) && (
          <div className="mb-4 space-y-3">
            {page.genders && !chosen && <Choice wrap small label={tr('কার হাতে কাজ চান', 'Preferred staff')} value={gender} onChange={setGender} options={[{ value: null, label: tr('যে কেউ', 'Anybody') }, { value: 'female', label: tr('নারী স্টাফ', 'A woman') }, { value: 'male', label: tr('পুরুষ স্টাফ', 'A man') }]} />}
            {people.length > 1 && !gender && <Choice wrap small label={tr('পছন্দের স্টাফ', 'Preferred person')} value={chosen} onChange={setMember} options={[{ value: null as number | null, label: tr('যিনি ফাঁকা', 'Whoever is free') }, ...people.map((p) => ({ value: p.id as number | null, label: p.name }))]} />}
          </div>
        )}
        <div className="scroll-thin -mx-5 flex gap-2 overflow-x-auto px-5 pb-2">{days.map((d) => <button key={d} type="button" aria-pressed={d === day} onClick={() => { setDay(d); setTime(null) }} className={cx('min-w-19 shrink-0 rounded border px-2 py-1.5 text-center leading-tight', d === day ? 'border-brand bg-brand text-white' : 'border-rule bg-white hover:border-brand')}><span className="block text-xs">{d === today() ? tr('আজ', 'Today') : dayName(weekday(d), false)}</span><span className="narrow block font-semibold">{date(d)}</span></button>)}</div>
        <div className="mt-3">
          {!picked.length ? <p className="text-soft">{tr('আগে সার্ভিস বাছুন, তারপর ফাঁকা সময় দেখা যাবে।', 'Choose a service first to see the free times.')}</p> : times.isPending ? <p className="text-soft">{tr('ফাঁকা সময় দেখা হচ্ছে…', 'Looking for free times…')}</p> : times.error ? <p className="text-bad">{problem(times.error)}</p>
            : !free.length ? <p className="rounded bg-wait-wash px-4 py-3 text-wait">{tr(`${dayLabel(day)} আর ফাঁকা সময় নেই। অন্য দিন দেখুন।`, `No free time on ${dayLabel(day)}. Try another day.`)}</p>
            : <div className="space-y-4">{groups.map((g) => <div key={g.name}><p className="mb-1.5 text-sm font-semibold text-accent">{g.name}</p><div className="grid grid-cols-4 gap-2 sm:grid-cols-7">{g.rows.map((t) => <button key={t} type="button" aria-pressed={t === picks} onClick={() => setTime(t)} className={cx('min-h-11 rounded border font-medium', t === picks ? 'border-brand bg-brand text-white' : 'border-rule bg-white hover:border-brand hover:text-brand')}>{shortClock('0000-00-00T' + t)}</button>)}</div></div>)}</div>}
        </div>
      </Step>
      <Step n={tr('৩', '3')} title={tr('আপনার পরিচয়', 'About you')}>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label={tr('নাম', 'Name')}><Input autoComplete="name" value={who.name} maxLength={80} onChange={(e) => setWho({ ...who, name: e.target.value })} /></Field>
          <Field label={tr('মোবাইল নম্বর', 'Mobile number')} hint={tr('পার্লার দরকার হলে এই নম্বরে জানাবে।', 'The salon calls this number if needed.')}><Input inputMode="tel" autoComplete="tel" value={who.phone} maxLength={20} placeholder="01XXXXXXXXX" onChange={(e) => setWho({ ...who, phone: e.target.value })} /></Field>
          <Field label={tr('কিছু বলার থাকলে (না দিলেও চলে)', 'Anything to add (optional)')} className="sm:col-span-2"><Area value={who.note} maxLength={300} onChange={(e) => setWho({ ...who, note: e.target.value })} /></Field>
          {/* Machines fill in every field; people do not see this one. */}
          <div aria-hidden className="absolute -left-[9999px]"><label>Website<input tabIndex={-1} autoComplete="off" value={who.website} onChange={(e) => setWho({ ...who, website: e.target.value })} /></label></div>
        </div>
      </Step>
      <div className="border-t border-rule pt-5">
        {picks && <p className="mb-1 text-lg font-semibold">{dayLabel(day)}, {clock('0000-00-00T' + picks)}</p>}
        {services.length > 0 && <p className="mb-3 text-soft">{services.map(named).join(', ')}{low > 0 && ` · ${tr(`আনুমানিক ${taka(low)}`, `about ${taka(low)}`)}`}</p>}
        {page.deposit > 0 && <p className="mb-3">{tr(`এই পার্লার ${taka(page.deposit)} অগ্রিম চায়। অনুরোধ পাঠানোর পরের পাতায় দিতে পারবেন।`, `This salon asks for ${taka(page.deposit)} in advance. You can pay on the next page.`)}</p>}
        <Button look="main" busy={busy} disabled={!!need} className="min-h-13 w-full text-lg sm:w-auto sm:px-8" onClick={send}>{tr('বুকিংয়ের অনুরোধ পাঠান', 'Send the request')}</Button>
        <p className={cx('mt-2 text-sm', error ? 'font-medium text-bad' : 'text-soft')}>{error || need || tr('পার্লার গ্রহণ করলে তবেই বুকিং নিশ্চিত হবে।', 'It is a booking once the salon accepts it.')}</p>
      </div>
    </>
  )
}

interface Asked { brand: Brand; salon: Salon; status: Status; starts_at: string; services: string[]; reason: string | null; ask: number; wallets: Wallets; deposit: { status: 'waiting' | 'verified' | 'refused'; amount: number; method: Method; trx: string } | null }

export function AskPage() {
  const { slug, code } = useParams()
  const page = useQuery({ queryKey: ['asked', code], queryFn: () => get<Asked>(`public/${slug}/requests/${code}`), refetchInterval: 20_000, retry: (n, e) => n < 2 && !(e instanceof ApiError && e.status === 404) })
  const navigate = useNavigate()
  if (page.error instanceof ApiError && page.error.status === 404) return <Missing />
  return (
    <Loaded query={page}>{(p) => {
      const [title, text, tone] = ({
        requested: [tr('অনুরোধ পাঠানো হয়েছে', 'Your request was sent'), tr('পার্লার এখনো গ্রহণ করেনি। এই পাতাটি খোলা রাখুন বা লিংকটি রেখে দিন, গ্রহণ করলে এখানেই দেখাবে।', 'The salon has not accepted it yet. Keep this page or its link; the answer shows here.'), 'wait'],
        confirmed: [tr('বুকিং নিশ্চিত হয়েছে', 'Your booking is confirmed'), tr('সময়মতো চলে আসুন। আসতে না পারলে আগে ফোন করে জানান।', 'Please be on time, and call before if you cannot come.'), 'ok'],
        serving: [tr('আপনার কাজ চলছে', 'You are being served'), '', 'run'], done: [tr('কাজ শেষ হয়েছে', 'Done'), tr('ধন্যবাদ, আবার আসবেন।', 'Thank you. Please come again.'), 'plain'],
        cancelled: [tr('বুকিং হয়নি', 'There is no booking'), p.reason ? tr(`কারণ: ${p.reason}`, `Reason: ${p.reason}`) : '', 'bad'], no_show: [tr('আপনি আসতে পারেননি', 'You could not come'), '', 'bad'],
      } as const)[p.status]
      return (
        <Frame salon={p.salon} brand={p.brand}>
          <div role="status" className={cx('mb-6 border-l-4 bg-white px-5 py-4', { wait: 'border-wait', ok: 'border-ok', run: 'border-run', plain: 'border-rule', bad: 'border-bad' }[tone])}>
            <p className={cx('text-xl font-semibold', { wait: 'text-wait', ok: 'text-ok', run: 'text-run', plain: '', bad: 'text-bad' }[tone])}>{title}</p>
            <p className="mt-2 text-lg font-semibold">{dayLabel(p.starts_at.slice(0, 10))}, {clock(p.starts_at)}</p><p>{p.services.join(', ')}</p>{text && <p className="mt-2 text-soft">{text}</p>}
          </div>
          {(p.status === 'requested' || p.status === 'confirmed') && <Pay page={p} path={`public/${slug}/requests/${code}`} done={() => page.refetch()} />}
          <Button onClick={() => navigate(`/b/${slug}`)}>{tr('আরেকটি বুকিং', 'Another booking')}</Button>
        </Frame>
      )
    }}</Loaded>
  )
}

function Pay({ page: p, path, done }: { page: Asked; path: string; done: () => Promise<unknown> }) {
  const [busy, work] = useWork()
  const ways = ([['bkash', p.wallets.bkash], ['nagad', p.wallets.nagad], ['bank', p.wallets.qr]] as const).filter(([, v]) => v)
  const [method, setMethod] = useState<Method>(ways[0]?.[0] ?? 'bkash')
  const [trx, setTrx] = useState('')
  const [amount, setAmount] = useState<number | null>(p.ask || null)
  if (p.deposit && p.deposit.status !== 'refused') return <p className="mb-6 flex flex-wrap items-center gap-3 border-y border-line bg-white px-5 py-3">{tr(`অগ্রিম ${taka(p.deposit.amount)}, TrxID ${p.deposit.trx}`, `Advance ${taka(p.deposit.amount)}, TrxID ${p.deposit.trx}`)}{p.deposit.status === 'verified' ? <Tag tone="ok">{tr('পার্লার টাকা পেয়েছে', 'Received')}</Tag> : <Tag tone="wait">{tr('পার্লার মিলিয়ে দেখছে', 'Being checked')}</Tag>}</p>
  if (!p.ask || !ways.length) return null
  const to = ways.find(([m]) => m === method)?.[1]
  return (
    <section className="mb-8 border-y border-rule bg-white px-5 py-5">
      <h2 className="mb-1 text-xl">{tr(`${taka(p.ask)} অগ্রিম দিন`, `Pay ${taka(p.ask)} in advance`)}</h2>
      {p.deposit?.status === 'refused' && <p className="mb-2 font-medium text-bad">{tr('আগের TrxID-তে টাকা পাওয়া যায়নি। আবার দেখে লিখুন।', 'No money was found for the TrxID you sent. Check it and enter it again.')}</p>}
      <p className="mb-4 text-soft">{tr('টাকা সরাসরি পার্লারের নম্বরে পাঠান, তারপর TrxID লিখে দিন। পার্লার মিলিয়ে দেখবে।', 'Send the money straight to the salon, then enter the TrxID. The salon checks it.')}</p>
      <Choice wrap small label={tr('কীভাবে দেবেন', 'How to pay')} value={method} onChange={setMethod} options={ways.map(([m]) => ({ value: m as Method, label: m === 'bank' ? tr('বাংলা QR', 'Bangla QR') : methodWord(m) }))} />
      {method === 'bank' ? <img src={to!} alt={tr('বাংলা QR', 'Bangla QR')} className="mt-4 w-56 border border-rule" /> : <p className="mt-4 text-xl font-bold select-all">{to && phone(to)}</p>}
      <div className="mt-4 grid items-end gap-3 sm:grid-cols-[10rem_1fr_auto]">
        <Field label={tr('কত পাঠালেন', 'Amount sent')}><Money value={amount} onChange={setAmount} /></Field>
        <Field label="TrxID"><Input value={trx} maxLength={30} autoCapitalize="characters" autoComplete="off" onChange={(e) => setTrx(e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, ''))} /></Field>
        <Button look="main" busy={busy} disabled={trx.length < 6 || !amount || amount < 1000} onClick={() => work(async () => { await post(`${path}/deposit`, { method, trx, amount }); await done() })}>{tr('TrxID পাঠান', 'Send the TrxID')}</Button>
      </div>
    </section>
  )
}
