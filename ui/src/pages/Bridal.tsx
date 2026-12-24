import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { Banknote, CalendarCheck, Car, Crown, Check, ImagePlus, MessageCircle, PenLine, Pencil, Plus, ReceiptText, Search, Trash2, X } from 'lucide-react'
import { useDeferredValue, useRef, useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { api, del, get, post, put, uuid } from '../lib/api'
import { isBoss, memberOf, useBoot, useRefresh } from '../lib/boot'
import { clock, date, dayLabel, dayName, minutesOf, num, phone, taka, today, weekday } from '../lib/format'
import { tr } from '../lib/i18n'
import { fileText, share } from '../lib/share'
import type { BridalFile, Customer, EventDay, FileHead, FileStatus, Method } from '../lib/types'
import { eventWord, fileWord, METHODS, methodWord } from '../lib/words'
import { PaySheet } from '../parts/Pay'
import { Photo } from '../parts/Photo'
import { Bar, Body } from '../parts/Shell'
import { Ask, Button, cx, Empty, Field, FileTag, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, StatusTag, Tag, useToast, useWork } from '../parts/ui'

interface Late { id: number; number: number; customer: Customer; amount: number }

export function BridalList() {
  const boot = useBoot()
  const navigate = useNavigate()
  const [query, setQuery] = useSearchParams()
  const status = (query.get('status') ?? 'booked') as FileStatus
  const [text, setText] = useState('')
  const q = useDeferredValue(text.trim())
  const list = useInfiniteQuery({ queryKey: ['bridal-list', status, q], initialPageParam: 1, queryFn: ({ pageParam }) => get<{ files: FileHead[]; more: boolean; late: Late[] }>('bridal', { status, q, page: pageParam }), getNextPageParam: (last, all) => (last.more ? all.length + 1 : undefined) })
  const late = list.data?.pages[0]?.late ?? []
  return (
    <>
      <Bar title={tr('ব্রাইডাল', 'Bridal')} />
      <Body>
        {late.length > 0 && <Part title={tr('কিস্তির তারিখ পেরিয়েছে', 'Instalments that are due')}><ul className="divide-y divide-line border-y border-line bg-bad-wash">{late.map((l) => <li key={l.id}><Link to={`/bridal/${l.id}`} className="flex min-h-12 items-center gap-3 px-4 hover:underline"><span className="grow font-medium">{l.customer.name} <span className="text-sm font-normal text-soft">{phone(l.customer.phone)}</span></span><span className="font-semibold text-bad">{taka(l.amount)}</span></Link></li>)}</ul></Part>}
        <div className="mb-4 flex flex-wrap items-center gap-2">
          <nav aria-label={tr('কোন ফাইল', 'Which files')} className="flex grow gap-5 overflow-x-auto border-b border-line [scrollbar-width:none]">{(['booked', 'quote', 'done', 'cancelled'] as const).map((s) => <button key={s} type="button" aria-current={s === status ? 'page' : undefined} onClick={() => setQuery({ status: s }, { replace: true })} className={cx('min-h-11 shrink-0 border-b-2', s === status ? 'border-brand font-semibold text-brand' : 'border-transparent text-soft hover:text-ink')}>{fileWord(s)}</button>)}</nav>
          <div className="relative max-sm:grow"><Search size={18} aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft" /><Input type="search" className="pl-10!" aria-label={tr('নাম বা মোবাইল', 'Name or mobile')} placeholder={tr('নাম বা মোবাইল', 'Name or mobile')} value={text} onChange={(e) => setText(e.target.value)} /></div>
          {boot.bridal && <Button look="main" icon={Plus} className="xl:hidden" onClick={() => navigate('/bridal/new')}>{tr('নতুন', 'New')}</Button>}
        </div>
        <Loaded query={list}>{(d) => {
          const files = d.pages.flatMap((p) => p.files)
          return files.length ? <>
            <ul className="divide-y divide-line border-y border-rule bg-white">{files.map((f) => <FileRow key={f.id} file={f} />)}</ul>
            {list.hasNextPage && <Button className="mt-4" busy={list.isFetchingNextPage} onClick={() => list.fetchNextPage()}>{tr('আরও দেখুন', 'Show more')}</Button>}
          </> : <Empty title={{ booked: tr('এখনো কোনো ব্রাইডাল বুক করা নেই', 'No bridal bookings yet'), quote: tr('অপেক্ষায় কোনো কোটেশন নেই', 'No open quotations'), done: tr('শেষ হওয়া ফাইল নেই', 'No finished files'), cancelled: tr('বাতিল হওয়া ফাইল নেই', 'No cancelled files') }[status]}>{status === 'booked' && boot.bridal && tr('ব্রাইডাল বুকিং থেকে কোটেশন বানান। কনে রাজি হলে সব অনুষ্ঠানের সময় একসাথে বুক হবে।', 'Make a quotation first. When the bride agrees, all her days are booked together.')}</Empty>
        }}</Loaded>
      </Body>
    </>
  )
}

function FileRow({ file: f }: { file: FileHead }) {
  const next = f.events.find((e) => e.starts_at.slice(0, 10) >= today()) ?? f.events.at(-1)
  const day = next?.starts_at.slice(0, 10)
  return (
    <li><Link to={`/bridal/${f.id}`} className="grid grid-cols-[4.5rem_minmax(0,1fr)] items-center gap-x-4 gap-y-1 px-4 py-3 hover:bg-wash sm:grid-cols-[4.5rem_minmax(0,1fr)_auto]">
      {day && <span className="self-start border-r border-line pr-3 text-center leading-tight"><span className="narrow block text-2xl font-bold text-brand">{num(+day.slice(8))}</span><span className="block text-xs">{date(day).replace(/^\S+ /, '')}</span><span className="block text-xs text-soft">{dayName(weekday(day), false)}</span></span>}
      <span className="leading-snug"><span className="font-semibold">{f.customer.name}</span> <span className="text-sm text-soft">{tr(`নং ${num(f.number)}`, `no. ${f.number}`)}</span><span className="block text-sm text-soft">{f.events.map((e) => `${eventWord(e.kind)} ${date(e.starts_at.slice(0, 10))}`).join(' · ')}</span></span>
      <span className="flex items-center gap-3 max-sm:col-start-2 sm:flex-col sm:items-end sm:gap-0.5"><span className="font-semibold">{taka(f.money.total)}</span>{f.status === 'quote' ? (f.accepted?.current ? <Tag tone="ok">{tr('কনে রাজি', 'Agreed')}</Tag> : <Tag tone="wait">{tr('সম্মতির অপেক্ষা', 'Not agreed yet')}</Tag>) : f.money.remaining > 0 ? <span className="text-sm text-bad">{tr(`বাকি ${taka(f.money.remaining)}`, `${taka(f.money.remaining)} left`)}</span> : <FileTag status={f.status} />}</span>
    </Link></li>
  )
}

// ---------------------------------------------------------------- one file

export function BridalView() {
  const { id } = useParams()
  const query = useQuery({ queryKey: ['bridal', id], queryFn: () => get<{ file: BridalFile }>(`bridal/${id}`) })
  return <><Bar title={query.data ? tr(`ব্রাইডাল ফাইল নং ${num(query.data.file.number)}`, `Bridal file no. ${query.data.file.number}`) : tr('ব্রাইডাল ফাইল', 'Bridal file')} back="/bridal" /><Body><Loaded query={query}>{(d) => <File file={d.file} />}</Loaded></Body></>
}

function File({ file: f }: { file: BridalFile }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [ask, setAsk] = useState<'accept' | 'pay' | 'cancel' | 'back' | null>(null)
  const open = f.status === 'quote' || f.status === 'booked'
  const yes = !!f.accepted?.current
  const old = f.status === 'quote' && !!f.valid_until && f.valid_until < today()
  const tell = (event: 'quote' | 'instalment') => share(event, f.customer.phone, fileText(boot, event, f))
  let left = f.money.paid
  const plan = f.dues.map((d) => { left -= d.amount; return { ...d, short: Math.min(d.amount, Math.max(0, -left)) } })
  const next = plan.find((d) => d.short > 0)
  const change = (job: Promise<unknown>) => job.then(refresh)
  return (
    <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_360px]">
      <div className="min-w-0">
        <div className="mb-1 flex flex-wrap items-center gap-3"><h2 className="text-2xl"><Link to={`/customers/${f.customer.id}`} className="hover:text-brand">{f.customer.name}</Link></h2><FileTag status={f.status} /></div>
        {f.customer.phone && <p><a href={`tel:${f.customer.phone}`} className="font-medium text-brand underline underline-offset-2">{phone(f.customer.phone)}</a></p>}
        {f.cancel_reason && <p className="mt-1 text-bad">{tr('কারণ', 'Reason')}: {f.cancel_reason}</p>}
        {f.note && <p className="mt-3 border-l-4 border-accent bg-white px-3 py-2 whitespace-pre-line">{f.note}</p>}

        {open && (
          <div className={cx('mt-4 border-l-4 bg-white px-4 py-3', yes ? 'border-ok' : 'border-wait')}>
            <p className={cx('font-semibold', yes ? 'text-ok' : 'text-wait')}>{yes ? tr('কনে দাম ও শর্তে রাজি', 'The bride has agreed to price and terms') : f.accepted ? tr('সম্মতির পর ফাইলটি বদলেছে, আবার সম্মতি লাগবে', 'Changed since she agreed; she has to agree again') : old ? tr('কোটেশনের মেয়াদ শেষ। বদলে নতুন তারিখ দিন।', 'The quotation has run out. Change its last day.') : tr('কনের সম্মতি এখনো পাওয়া যায়নি', 'The bride has not agreed yet')}</p>
            <p className="text-sm text-soft">{f.accepted ? tr(`${f.accepted.name}, ${date(f.accepted.at.slice(0, 10), true)}, ${clock(f.accepted.at)}, ${f.accepted.how === 'online' ? 'নিজের ফোন থেকে' : 'কাউন্টারে'}`, `${f.accepted.name}, ${date(f.accepted.at.slice(0, 10), true)}, ${clock(f.accepted.at)}, ${f.accepted.how === 'online' ? 'from her phone' : 'at the counter'}`) : tr('লিংকে গিয়ে তিনি দাম ও শর্ত দেখে সম্মতি দেবেন। লেখাগুলো তারিখসহ থেকে যাবে।', 'With the link she sees prices and terms and agrees. The text is kept with the date.')}</p>
            <div className="mt-3 flex flex-wrap gap-2">
              {f.status === 'quote' && yes && boot.bridal && <Button look="main" icon={CalendarCheck} busy={busy} onClick={() => work(async () => { await change(post(`bridal/${f.id}/book`, { version: f.version })); say(tr('সব অনুষ্ঠানের সময় বুক হয়েছে।', 'All days are booked.')) })}>{tr('সব অনুষ্ঠান বুক করুন', 'Book all days')}</Button>}
              {!yes && !old && boot.share && <Button look="main" icon={MessageCircle} onClick={() => tell('quote')}>{tr('WhatsApp-এ কোটেশন পাঠান', 'Send the quotation on WhatsApp')}</Button>}
              {!yes && !old && <Button icon={PenLine} onClick={() => setAsk('accept')}>{tr('সামনে আছেন, সম্মতি নিন', 'She is here: note her consent')}</Button>}
              <Button onClick={() => window.open(`${window.__SALON__?.base ?? ''}/q/${f.code}`, '_blank', 'noopener')}>{tr('কনে যা দেখবেন', 'What she sees')}</Button>
            </div>
          </div>
        )}

        <div className="mt-6">{f.days.map((d) => <Day key={d.id} day={d} file={f} />)}</div>
        {(f.status !== 'cancelled' || f.photos.length > 0) && <Ideas file={f} />}
      </div>

      <div>
        <Part title={tr('টাকার হিসাব', 'Money')}>
          <Rows>
            {f.discount > 0 && f.status !== 'cancelled' && <Row label={tr('ছাড়', 'Discount')}>{taka(f.discount)}</Row>}
            <Row label={tr('মোট', 'Total')}>{taka(f.money.total)}</Row><Row label={tr('পেয়েছি', 'Received')} tone="ok">{taka(f.money.paid)}</Row>
            <Row strong tone={f.money.remaining ? 'bad' : 'ok'} label={tr('বাকি', 'Remaining')}>{taka(f.money.remaining)}</Row>
          </Rows>
          {f.money.held > 0 && <p className="mt-1.5 text-sm text-soft">{tr(`এর মধ্যে ${taka(f.money.held)} কনের জমা। অনুষ্ঠানের বিল হলে তবেই আয় হবে।`, `${taka(f.money.held)} of it is still hers. It becomes income with the bill of each day.`)}</p>}
          <div className="mt-3 flex flex-wrap gap-2">
            {f.money.remaining > 0 && f.accepted && <Button look="main" icon={Banknote} onClick={() => setAsk('pay')}>{f.money.paid ? tr('কিস্তি নিন', 'Take an instalment') : tr('অগ্রিম নিন', 'Take the advance')}</Button>}
            {boot.share && f.money.paid > 0 && f.status !== 'cancelled' && <Button icon={MessageCircle} onClick={() => tell('instalment')}>{tr('হিসাব পাঠান', 'Send the sums')}</Button>}
            {f.money.over > 0 && isBoss(boot) && f.status !== 'cancelled' && <Button onClick={() => setAsk('back')}>{tr(`বাড়তি ${taka(f.money.over)} ফেরত`, `Give back ${taka(f.money.over)}`)}</Button>}
          </div>
        </Part>
        {plan.length > 0 && f.status !== 'cancelled' && <Part title={tr('কিস্তি', 'Instalments')}><Rows>{plan.map((d, n) => <Row key={n} label={date(d.day, true)}>{taka(d.amount)} <span className="ml-2">{d.short === 0 ? <Tag tone="ok">{tr('পেয়েছি', 'Received')}</Tag> : d.day <= today() ? <Tag tone="bad">{d.short < d.amount ? tr(`${taka(d.short)} বাকি`, `${taka(d.short)} left`) : tr('সময় হয়েছে', 'Due')}</Tag> : <Tag tone="wait">{tr('সামনে', 'Later')}</Tag>}</span></Row>)}</Rows></Part>}
        {f.payments.length > 0 && <Part title={tr('যা যা পেয়েছি', 'Payments')}><Rows>{f.payments.map((p) => <Row key={p.id} label={<>{date(p.day)} <span className="text-sm">{methodWord(p.method)}{p.trx && ` ${p.trx}`}</span></>}><span className={cx(p.amount < 0 && 'text-bad')}>{taka(p.amount)}</span></Row>)}{f.bills.map((b) => <Row key={`b${b.id}`} label={<Link to={`/bills/${b.id}`} className="text-brand underline underline-offset-2">{tr(`বিল নং ${num(b.number)}`, `Bill no. ${b.number}`)}</Link>}><span className={cx(b.status === 'void' && 'line-through')}>{taka(b.total)}</span></Row>)}</Rows></Part>}
        {f.status !== 'cancelled' && <Checks file={f} />}
        <Part title={tr('শর্ত', 'Terms')}><div className="space-y-2 border-y border-line bg-white px-4 py-3 text-sm">{Object.values(f.terms).map((t, n) => <p key={n} className="whitespace-pre-line">{t}</p>)}</div></Part>
        {f.status === 'booked' && <Button className="mb-5" icon={Crown} onClick={() => navigate(`/rentals?new=1&customer=${f.customer.id}&name=${encodeURIComponent(f.customer.name)}&phone=${f.customer.phone ?? ''}&file=${f.id}&day=${(f.days.find((d) => d.starts_at.slice(0, 10) >= today())?.starts_at ?? today()).slice(0, 10)}`)}>{tr('গয়না বা ড্রেস ভাড়া দিন', 'Rent jewellery or a dress')}</Button>}
        {open && <div className="flex flex-wrap gap-2"><Button icon={Pencil} onClick={() => navigate(`/bridal/${f.id}/edit`)}>{tr('ফাইল বদলান', 'Change the file')}</Button>{(isBoss(boot) || (f.status === 'quote' && !f.money.held)) && <Button look="danger" icon={X} onClick={() => setAsk('cancel')}>{tr('বাতিল করুন', 'Cancel it')}</Button>}</div>}
      </div>

      {ask === 'accept' && <Accept file={f} onClose={() => setAsk(null)} />}
      {ask === 'pay' && <PaySheet title={f.money.paid ? tr('কিস্তি নিন', 'Take an instalment') : tr('অগ্রিম নিন', 'Take the advance')} start={next?.short ?? f.money.remaining} most={f.money.remaining} hint={tr(`মোট বাকি ${taka(f.money.remaining)}`, `${taka(f.money.remaining)} remains`)} onPay={async (body) => { await change(post(`bridal/${f.id}/pay`, body)); say(tr('টাকা জমা হয়েছে।', 'The payment was recorded.')) }} onClose={() => setAsk(null)} />}
      {ask === 'cancel' && <Cancel file={f} onClose={() => setAsk(null)} />}
      {ask === 'back' && <Back file={f} onClose={() => setAsk(null)} />}
    </div>
  )
}

/** One day of the bride as it will go: when the team leaves, each service in turn, and when she has to be ready. */
function Day({ day: d, file: f }: { day: EventDay; file: BridalFile }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const on = d.starts_at.slice(0, 10)
  let at = minutesOf(d.starts_at)
  const rows = d.items.map((i) => { const start = i.starts_at ? minutesOf(i.starts_at) : at; const end = i.ends_at ? minutesOf(i.ends_at) : start + i.minutes; at = end; return { ...i, start, end } })
  const way = d.visit?.travel_min ?? boot.areas.find((a) => a.id === d.area_id)?.travel_min ?? 0
  const last = Math.max(...rows.map((r) => r.end))
  return (
    <section className="mb-7" aria-label={eventWord(d.kind)}>
      <header className="mb-2 flex flex-wrap items-baseline gap-x-3"><h3 className="text-lg text-brand">{eventWord(d.kind)}</h3><p className="font-medium">{dayLabel(on)}</p>{d.booking_status && <StatusTag status={d.booking_status} />}<p className="ml-auto font-semibold">{taka(d.sum.total)}</p></header>
      {d.at_home && <p className="mb-2 text-sm"><Car size={16} aria-hidden className="mr-1.5 inline text-accent" />{[boot.areas.find((a) => a.id === d.area_id)?.name, d.address].filter(Boolean).join(', ')}{d.charge > 0 && <span className="text-soft"> ({tr(`যাতায়াত ${taka(d.charge)}`, `travel ${taka(d.charge)}`)})</span>}</p>}
      {d.note && <p className="mb-2 border-l-4 border-accent bg-white px-3 py-1.5">{d.note}</p>}
      <ol className="border-y border-line bg-white py-1">
        {d.at_home && way > 0 && <Step time={minutesOf(d.starts_at) - way} soft>{tr('টিম রওনা দেবে', 'The team leaves')}</Step>}
        {rows.map((r) => <Step key={r.id} time={r.start} end={r.end}><span className="font-semibold">{r.name}</span>{r.for_whom && <span> ({r.for_whom})</span>}<span className="block text-sm text-soft">{memberOf(boot, r.member_id)?.name ?? tr('স্টাফ ঠিক হয়নি', 'No staff yet')} · {taka(r.price)}</span></Step>)}
        {d.ready_at && <Step time={minutesOf(d.ready_at)} strong late={last > minutesOf(d.ready_at)}>{tr('কনে তৈরি', 'The bride is ready')}{last > minutesOf(d.ready_at) && <span className="block text-sm font-normal">{tr(`কাজ শেষ হবে ${clock(last)}, সময় কম পড়বে`, `The work ends at ${clock(last)}: too late`)}</span>}</Step>}
      </ol>
      {(d.booking_id && f.status !== 'cancelled' || d.sum.bill_id) && <div className="mt-2 flex flex-wrap gap-2">
        {d.sum.bill_id ? <Button small icon={ReceiptText} onClick={() => navigate(`/bills/${d.sum.bill_id}`)}>{tr('বিল দেখুন', 'See the bill')}</Button> : on <= today() && <Button small look="main" icon={ReceiptText} onClick={() => navigate(`/bills/new?booking=${d.booking_id}`)}>{tr('এই অনুষ্ঠানের বিল', 'Bill of this day')}</Button>}
        <Button small onClick={() => navigate(`/?day=${on}`)}>{tr('বোর্ডে দেখুন', 'See the board')}</Button>
      </div>}
    </section>
  )
}
const Step = ({ time, end, soft, strong, late, children }: { time: number; end?: number; soft?: boolean; strong?: boolean; late?: boolean; children: React.ReactNode }) => (
  <li className={cx('grid grid-cols-[6.5rem_1rem_minmax(0,1fr)] gap-x-2 px-3 leading-snug', soft && 'text-soft', strong && 'font-semibold', late && 'text-bad')}>
    <span className="py-1.5 text-right">{clock((time + 1440) % 1440)}{end !== undefined && <span className="block text-xs text-soft">{clock(end)}</span>}</span>
    <span aria-hidden className="relative before:absolute before:inset-y-0 before:left-1/2 before:w-px before:bg-rule"><span className={cx('absolute top-3.5 left-1/2 size-2 -translate-1/2', late ? 'bg-bad' : strong ? 'bg-ok' : soft ? 'border border-rule bg-white' : 'bg-accent')} /></span>
    <span className="py-1.5">{children}</span>
  </li>
)

function Checks({ file: f }: { file: BridalFile }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [text, setText] = useState('')
  const [who, setWho] = useState(0)
  const done = f.checks.filter((c) => c.done_at).length
  const change = (job: Promise<unknown>) => work(() => job.then(refresh))
  const add = () => text.trim() && work(async () => { await post(`bridal/${f.id}/checks`, { text: text.trim(), member_id: who || null }); setText(''); await refresh() })
  return (
    <Part title={tr('কাজের তালিকা', 'Checklist')} extra={f.checks.length > 0 && <span className="text-sm text-soft">{tr(`${num(f.checks.length)}টির ${num(done)}টি শেষ`, `${done} of ${f.checks.length} done`)}</span>}>
      <ul className="divide-y divide-line border-y border-line bg-white">{f.checks.map((c) => (
        <li key={c.id} className="flex items-start gap-2 py-1 pr-1 pl-3">
          <label className="flex min-h-9 grow items-start gap-3 py-1.5"><input type="checkbox" className="mt-0.5 size-5 shrink-0 accent-brand" checked={!!c.done_at} disabled={busy} onChange={(e) => void change(put(`bridal/${f.id}/checks/${c.id}`, { done: e.target.checked }))} /><span className="leading-snug"><span className={cx(c.done_at && 'text-soft line-through')}>{c.text}</span>{c.member_id && <span className="block text-sm text-accent">{memberOf(boot, c.member_id)?.name}</span>}</span></label>
          <Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => void change(del(`bridal/${f.id}/checks/${c.id}`))} />
        </li>))}</ul>
      <form className="mt-2 grid grid-cols-[minmax(0,1fr)_auto] gap-2" onSubmit={(e) => { e.preventDefault(); void add() }}>
        <Input aria-label={tr('নতুন কাজ', 'New job')} placeholder={tr('নতুন কাজ লিখুন', 'Add a job')} value={text} maxLength={160} onChange={(e) => setText(e.target.value)} /><Button type="submit" icon={Plus} busy={busy} disabled={!text.trim()} aria-label={tr('যোগ করুন', 'Add')} />
        {text.trim() && <Select aria-label={tr('কার দায়িত্ব', 'Whose job')} value={who} onChange={(e) => setWho(+e.target.value)}><option value={0}>{tr('কার দায়িত্ব (না দিলেও চলে)', 'Whose job (optional)')}</option>{boot.members.filter((m) => m.is_active).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select>}
      </form>
    </Part>
  )
}

function Ideas({ file: f }: { file: BridalFile }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const input = useRef<HTMLInputElement>(null)
  const [open, setOpen] = useState<string | null>(null)
  const send = (files: FileList | null) => work(async () => { for (const file of files ?? []) { const body = new FormData(); body.append('file', file); await api('POST', `bridal/${f.id}/photos`, body) } await refresh() })
  return (
    <Part title={tr('পছন্দের সাজের ছবি', 'Pictures of looks she likes')} extra={f.status !== 'cancelled' && <Button small icon={ImagePlus} busy={busy} onClick={() => input.current?.click()}>{tr('ছবি দিন', 'Add pictures')}</Button>}>
      <input ref={input} type="file" multiple accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(e) => { void send(e.target.files); e.target.value = '' }} />
      {f.photos.length ? <ul className="grid grid-cols-3 gap-2 sm:grid-cols-5">{f.photos.map((p, n) => <li key={p.uuid}><button type="button" onClick={() => setOpen(p.uuid)} className="block w-full"><Photo uuid={p.uuid} alt={p.note ?? tr(`পছন্দের ছবি ${num(n + 1)}`, `Look ${n + 1}`)} className="aspect-[3/4] w-full object-cover" /></button></li>)}</ul>
        : <p className="border-y border-line bg-white px-4 py-4 text-sm text-soft">{tr('কনে যে সাজ চান তার ছবি এখানে রাখুন। তালা দেওয়া থাকে, শুধু আপনারা আর তাঁর কাজের স্টাফ দেখবেন।', 'Keep pictures of the look she wants here. They are locked: only the counter and the staff who work on her see them.')}</p>}
      {open && <Sheet title={tr('পছন্দের ছবি', 'A look she likes')} side={false} onClose={() => setOpen(null)} foot={<Button look="danger" icon={Trash2} busy={busy} onClick={() => work(async () => { await del(`photos/${open}`); setOpen(null); await refresh() })}>{tr('ছবি মুছে দিন', 'Delete the picture')}</Button>}><Photo uuid={open} alt={tr('পছন্দের ছবি', 'A look she likes')} className="mx-auto max-h-[68dvh] min-h-40 max-w-full object-contain" /></Sheet>}
    </Part>
  )
}

function Accept({ file: f, onClose }: { file: BridalFile; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [name, setName] = useState(f.customer.name)
  return (
    <Sheet title={tr('কনের সম্মতি', 'Consent of the bride')} side={false} onClose={onClose} foot={<Button look="main" icon={Check} busy={busy} disabled={name.trim().length < 2} className="grow" onClick={() => work(async () => { await post(`bridal/${f.id}/accept`, { name: name.trim() }); await refresh(); onClose() })}>{tr('পড়ে শুনিয়েছি, তিনি রাজি', 'I read it out and she agrees')}</Button>}>
      <div className="space-y-4">
        <p>{tr(`মোট ${taka(f.money.total)}। নিচের শর্তগুলো তাঁকে পড়ে শোনান বা স্ক্রিনে দেখান।`, `${taka(f.money.total)} in all. Read the terms to her or show them on the screen.`)}</p>
        <div className="space-y-2 border-l-4 border-accent bg-white px-4 py-3">{Object.values(f.terms).map((t, n) => <p key={n} className="whitespace-pre-line">{t}</p>)}</div>
        <Field label={tr('কে সম্মতি দিলেন', 'Who agrees')}><Input value={name} maxLength={120} onChange={(e) => setName(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}

const Way = ({ value, onChange }: { value: Method; onChange: (m: Method) => void }) => <Field label={tr('কীভাবে ফেরত দিচ্ছেন', 'Given back with')}><Select value={value} onChange={(e) => onChange(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>

function Cancel({ file: f, onClose }: { file: BridalFile; onClose: () => void }) {
  const refresh = useRefresh()
  const [key] = useState(uuid)
  const [keep, setKeep] = useState<number | null>(null)
  const [back, setBack] = useState<number | null>(null)
  const [method, setMethod] = useState<Method>('cash')
  const rest = f.money.held - (keep ?? 0) - (back ?? 0)
  return (
    <Ask title={tr('ব্রাইডাল ফাইল বাতিল', 'Cancel the bridal file')} text={f.status === 'booked' ? tr('যেসব অনুষ্ঠান বাকি, সেগুলোর স্টাফ ও চেয়ার খালি হয়ে যাবে।', 'Staff and chairs of the days to come become free.') : undefined} reason={tr('কারণ', 'Reason')} yes={tr('বাতিল করুন', 'Cancel it')} danger
      onYes={async (reason) => { await post(`bridal/${f.id}/cancel`, { uuid: key, reason, keep: keep ?? 0, return: back ?? 0, method }); await refresh() }} onClose={onClose}>
      {f.money.held > 0 && <>
        <p className="border-l-4 border-accent bg-white px-4 py-2 text-sm whitespace-pre-line">{f.terms.cancel}{'\n'}{f.terms.refund}</p>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('শর্ত মতো রেখে দিচ্ছি', 'Kept by the terms')}><Money value={keep} onChange={setKeep} /></Field><Field label={tr('ফেরত দিচ্ছি', 'Given back now')}><Money value={back} onChange={setBack} /></Field></div>
        {!!back && <Way value={method} onChange={setMethod} />}
        <p className={cx('text-sm', rest < 0 ? 'font-medium text-bad' : 'text-soft')}>{rest < 0 ? tr(`জমা আছে মাত্র ${taka(f.money.held)}`, `Only ${taka(f.money.held)} is held`) : tr(`জমা ${taka(f.money.held)}। বাকি ${taka(rest)} কাস্টমারের নামে অগ্রিম থাকবে।`, `${taka(f.money.held)} is held. The remaining ${taka(rest)} stays with the customer as an advance.`)}</p>
      </>}
    </Ask>
  )
}

function Back({ file: f, onClose }: { file: BridalFile; onClose: () => void }) {
  const refresh = useRefresh()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(f.money.over)
  const [method, setMethod] = useState<Method>('cash')
  return <Ask title={tr('বাড়তি টাকা ফেরত', 'Give back what is too much')} yes={tr('ফেরত দিন', 'Give it back')} reason={tr('কারণ', 'Reason')} onYes={async (reason) => { await post(`bridal/${f.id}/return`, { uuid: key, method, amount, reason }); await refresh() }} onClose={onClose}><Field label={tr('টাকা', 'Amount')}><Money value={amount} onChange={setAmount} /></Field><Way value={method} onChange={setMethod} /></Ask>
}
