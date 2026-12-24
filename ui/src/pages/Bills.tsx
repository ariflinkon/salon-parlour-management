import { useInfiniteQuery, useQuery } from '@tanstack/react-query'
import { Banknote, Gift, MessageCircle, Printer, RotateCcw, Search, Star, Trash2 } from 'lucide-react'
import { useDeferredValue, useState } from 'react'
import { createPortal } from 'react-dom'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { get, post, uuid } from '../lib/api'
import { isBoss, useBoot, useRefresh, useWaiting, workers } from '../lib/boot'
import { amount, clock, date, latin, num, phone, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { billText, giftText, rateText, share } from '../lib/share'
import type { Bill, BillHead, BillLine, GiftCard, Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { GiftPaper, ReceiptPrint, usePrint } from '../parts/Receipt'
import { Bar, Body } from '../parts/Shell'
import { StarPick, Stars } from '../parts/Stars'
import { LineUses } from '../parts/Uses'
import { Area, Ask, Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Tag, useToast, useWork, Whole } from '../parts/ui'

export const BillTag = ({ bill: b }: { bill: BillHead }) => (b.status === 'void' ? <Tag tone="bad">{tr('বাতিল', 'Void')}</Tag> : b.due > 0 ? <Tag tone="bad">{tr(`বকেয়া ${taka(b.due)}`, `Due ${taka(b.due)}`)}</Tag> : <Tag tone="ok">{tr('পরিশোধিত', 'Paid')}</Tag>)

export function BillRows({ bills }: { bills: BillHead[] }) {
  return (
    <ul className="divide-y divide-line border-y border-line bg-white">
      {bills.map((b) => (
        <li key={b.id}><Link to={`/bills/${b.id}`} className="grid min-h-13 grid-cols-[3.25rem_1fr_auto] items-center gap-x-3 px-4 py-2 hover:bg-wash">
          <span className="font-bold text-accent">{num(b.number)}</span>
          <span className="leading-snug"><span className="block font-medium">{b.customer?.name ?? tr('নাম ছাড়া', 'No name')}</span><span className="block text-sm text-soft">{date(b.issued_at.slice(0, 10))}, {clock(b.issued_at)}{b.customer?.phone && ` · ${phone(b.customer.phone)}`}</span></span>
          <span className="text-right"><span className={cx('block font-semibold', b.status === 'void' && 'text-soft line-through')}>{taka(b.total)}</span><BillTag bill={b} /></span>
        </Link></li>
      ))}
    </ul>
  )
}

export function Bills() {
  const [query, setQuery] = useSearchParams()
  const due = query.get('due') === '1'
  const [text, setText] = useState('')
  const q = useDeferredValue(latin(text).trim())
  const navigate = useNavigate()
  const list = useInfiniteQuery({ queryKey: ['bills', q, due], initialPageParam: 1, queryFn: ({ pageParam }) => get<{ bills: BillHead[]; more: boolean }>('bills', { q, due: due ? 1 : null, page: pageParam }), getNextPageParam: (last, all) => (last.more ? all.length + 1 : undefined) })
  return (
    <>
      <Bar title={tr('বিল ও বকেয়া', 'Bills and dues')} />
      <Body>
        <div className="mb-4 flex flex-wrap gap-2">
          <div className="relative min-w-56 grow"><Search size={18} aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft" /><Input type="search" className="pl-10!" aria-label={tr('বিল খুঁজুন', 'Search bills')} placeholder={tr('বিল নম্বর, নাম বা মোবাইল', 'Bill number, name or mobile')} value={text} onChange={(e) => setText(e.target.value)} /></div>
          <Choice label={tr('কোন বিল', 'Which bills')} value={due ? 1 : 0} onChange={(v) => setQuery(v ? { due: '1' } : {}, { replace: true })} options={[{ value: 0, label: tr('সব বিল', 'All bills') }, { value: 1, label: tr('শুধু বকেয়া', 'Only dues') }]} />
          <Button look="main" className="desk:hidden" onClick={() => navigate('/bills/new')}>{tr('বিল করুন', 'Make a bill')}</Button>
        </div>
        <Loaded query={list}>{(d) => {
          const rows = d.pages.flatMap((p) => p.bills)
          return rows.length ? <><BillRows bills={rows} />{list.hasNextPage && <Button className="mt-4" busy={list.isFetchingNextPage} onClick={() => list.fetchNextPage()}>{tr('আরও দেখুন', 'Show more')}</Button>}</> : <Empty title={due ? tr('কারও বকেয়া নেই', 'Nobody owes anything') : tr('কোনো বিল পাওয়া যায়নি', 'No bills found')} />
        }}</Loaded>
      </Body>
    </>
  )
}

export function BillView() {
  const { id } = useParams()
  const [query] = useSearchParams()
  const boot = useBoot()
  const refresh = useRefresh()
  const [ask, setAsk] = useState<'pay' | 'refund' | 'void' | 'rate' | null>(null)
  const [redo, setRedo] = useState<BillLine | null>(null)
  const [uses, setUses] = useState<BillLine | null>(null)
  const [busy, work] = useWork()
  const bill = useQuery({ queryKey: ['bill', id], queryFn: () => get<{ bill: Bill }>(`bills/${id}`) })
  return (
    <>
      <Bar title={bill.data ? tr(`বিল নং ${num(bill.data.bill.number)}`, `Bill no. ${bill.data.bill.number}`) : tr('বিল', 'Bill')} back="/bills" />
      <Body>
        <Loaded query={bill}>{({ bill: b }) => (
          <div className="grid gap-9 grid-cols-1 desk:grid-cols-[minmax(0,1fr)_390px]">
            <div>
              <div className="mb-4 flex flex-wrap items-center gap-3">
                <BillTag bill={b} />{b.was_offline && <Tag tone="plain">{tr('অফলাইনে করা', 'Made offline')}</Tag>}
                <span className="text-sm text-soft">{date(b.issued_at.slice(0, 10), true)}, {clock(b.issued_at)}{b.made_by && ` · ${b.made_by}`}</span>
              </div>
              {b.customer && <p className="mb-3 text-lg font-semibold"><Link to={`/customers/${b.customer.id}`} className="hover:text-brand">{b.customer.name}</Link> <span className="text-base font-normal text-soft">{phone(b.customer.phone)}</span></p>}
              {b.bridal_file_id && <p className="mb-3"><Link to={`/bridal/${b.bridal_file_id}`} className="font-medium text-brand underline underline-offset-2">{tr('ব্রাইডাল ফাইল দেখুন', 'See the bridal file')}</Link></p>}
              {b.void_reason && <p className="mb-3 text-bad">{tr('বাতিলের কারণ', 'Reason of the void')}: {b.void_reason}</p>}
              <div className="mb-6 flex flex-wrap gap-2">
                {b.status === 'issued' && b.due > 0 && <Button look="main" icon={Banknote} onClick={() => setAsk('pay')}>{tr('বকেয়া নিন', 'Take the due')}</Button>}
                {boot.share && b.status === 'issued' && <Button look={query.get('new') ? 'main' : 'line'} icon={MessageCircle} onClick={() => share('receipt', b.customer?.phone, billText(boot, 'receipt', b))}>{tr('WhatsApp-এ রসিদ', 'Receipt on WhatsApp')}</Button>}
                {boot.share && b.status === 'issued' && b.due > 0 && <Button icon={MessageCircle} onClick={() => share('due', b.customer?.phone, billText(boot, 'due', b))}>{tr('বকেয়ার কথা জানান', 'Remind of the due')}</Button>}
                {b.can_rate && !b.rating && b.items.some((i) => i.kind === 'service') && <>
                  {boot.share && <Button icon={Star} busy={busy} onClick={() => work(async () => { const { code } = await post<{ code: string }>(`bills/${b.id}/rating-link`); share('rate', b.customer?.phone, rateText(boot, b.customer?.name, code)) })}>{tr('মতামত চান', 'Ask for a rating')}</Button>}
                  <Button look="quiet" onClick={() => setAsk('rate')}>{tr('কাস্টমার মুখে বলেছেন', 'Told at the counter')}</Button></>}
                {isBoss(boot) && b.status === 'issued' && <><Button icon={RotateCcw} onClick={() => setAsk('refund')}>{tr('টাকা ফেরত', 'Refund')}</Button><Button look="danger" icon={Trash2} onClick={() => setAsk('void')}>{tr('বিল বাতিল', 'Void the bill')}</Button></>}
              </div>
              <Part title={tr('কী নিয়েছেন', 'What was sold')}>
                <ul className="divide-y divide-line border-y border-line bg-white">{b.items.map((i) => (
                  <li key={i.id} className="flex justify-between gap-3 px-4 py-2.5"><div className="leading-snug"><p className="font-medium">{i.name}{i.qty > 1 && ` × ${num(i.qty)}`}</p><p className="text-sm text-soft">{i.staff.map((s) => s.name + (i.staff.length > 1 ? ` ${num(s.share / 100)}%` : '')).join(', ')}{i.refunded > 0 && <span className="text-bad"> {tr(`ফেরত ${taka(i.refunded)}`, `Refunded ${taka(i.refunded)}`)}</span>}</p>
                    {b.rating?.stars[i.id] && <Stars n={b.rating.stars[i.id]!} />}
                    {i.redos?.map((r, n) => <p key={n} className="text-sm text-wait">{tr(`${date(r.day)} আবার করেছেন ${r.by}: ${r.reason}`, `Done again on ${date(r.day)} by ${r.by}: ${r.reason}`)}</p>)}
                    {!!i.uses?.length && <p className="text-sm text-soft">{tr('লেগেছে', 'Used')}: {i.uses.map((u) => `${u.name} ${amount(u.used, u.unit)}`).join(', ')}{isBoss(boot) && ` (${taka(i.uses.reduce((n, u) => n + (u.cost ?? 0), 0))})`}</p>}
                    {b.status === 'issued' && i.kind === 'service' && boot.products.some((p) => p.purpose !== 'sale') && <button type="button" onClick={() => setUses(i)} className="mr-4 min-h-8 text-sm font-medium text-brand underline underline-offset-2">{i.uses?.length ? tr('পণ্যের পরিমাণ ঠিক করুন', 'Correct what it took') : tr('কী পণ্য লেগেছে লিখুন', 'Say what it took')}</button>}
                    {isBoss(boot) && b.status === 'issued' && i.kind === 'service' && <button type="button" onClick={() => setRedo(i)} className="min-h-8 text-sm font-medium text-brand underline underline-offset-2">{tr('আবার করতে হয়েছে', 'Had to be done again')}</button>}</div><span className="shrink-0 text-right font-medium">{taka(i.unit_price * i.qty)}{i.by_pass && <span className="block text-sm font-normal text-ok">{tr('প্যাকেজ থেকে', 'From the package')}</span>}</span></li>
                ))}</ul>
                <Rows className="border-t-0">
                  {b.offers.map((o) => <Row key={o.kind} label={o.kind === 'points' ? tr(`${num(o.amount / 100)} পয়েন্ট`, `${o.amount / 100} points`) : o.name}>−{taka(o.amount)}</Row>)}
                  {b.discount > b.offers.reduce((n, o) => n + o.amount, 0) && <Row label={<>{tr('ছাড়', 'Discount')}{b.discount_reason && ` (${b.discount_reason})`}</>}>−{taka(b.discount - b.offers.reduce((n, o) => n + o.amount, 0))}</Row>}
                  {!!b.vat && <Row label={b.added ? 'VAT' : tr('দামের ভেতরে VAT', 'VAT in the prices')}>{taka(b.vat)}</Row>}
                  <Row strong label={tr('সর্বমোট', 'Total')}>{taka(b.total)}</Row>
                  {b.tip_lines.map((t) => <Row key={t.member_id} label={tr(`টিপস, ${t.name}`, `Tip, ${t.name}`)}>{taka(t.amount)}</Row>)}
                  {b.refunded > 0 && <Row label={tr('ফেরত', 'Refunded')}>{taka(b.refunded)}</Row>}
                  {b.due > 0 && <Row strong tone="bad" label={tr('বকেয়া', 'Due')}>{taka(b.due)}</Row>}
                </Rows>
                {b.rating?.comment && <p className="mt-3 border-l-4 border-accent bg-white px-4 py-2 whitespace-pre-line">{b.rating.comment}<span className="block text-sm text-soft">{tr('কাস্টমারের মতামত', 'From the customer')}, {date(b.rating.at.slice(0, 10))}</span></p>}
              </Part>
              {b.cards.length > 0 && <Part title={tr('গিফট কার্ড', 'Gift cards')}><ul className="divide-y divide-line border-y border-line bg-white">{b.cards.map((c) => <CardRow key={c.id} card={c} />)}</ul></Part>}
              <Part title={tr('টাকার লেনদেন', 'Payments')}>
                {b.payments.length ? <ul className="divide-y divide-line border-y border-line bg-white">{b.payments.map((p) => <li key={p.id} className="flex justify-between gap-3 px-4 py-2"><span>{methodWord(p.method)}{p.trx && <span className="text-sm text-soft"> {p.trx}</span>}<span className="block text-sm text-soft">{{ bill: tr('বিলের সময়', 'With the bill'), due: tr('বকেয়া পরিশোধ', 'Due paid'), tip: tr('টিপস', 'Tip'), refund: tr('ফেরত', 'Refund'), void: tr('বিল বাতিল', 'Void'), advance: tr('অগ্রিম', 'Advance') }[p.kind]}, {date(p.at.slice(0, 10))} {clock(p.at)}</span></span><span className={cx('font-medium', p.amount < 0 && 'text-bad')}>{taka(p.amount)}</span></li>)}</ul> : <Empty title={tr('এখনো টাকা দেওয়া হয়নি', 'Nothing was paid yet')} />}
              </Part>
            </div>
            <div><ReceiptPrint bill={b} /></div>
            {ask === 'rate' && <Rate bill={b} onClose={() => setAsk(null)} />}
            {uses && <LineUses line={uses} onClose={() => setUses(null)} />}
            {redo && <Redo line={redo} onClose={() => setRedo(null)} />}
            {ask === 'pay' && <PayDue bill={b} onClose={() => setAsk(null)} />}
            {ask === 'refund' && <Refund bill={b} onClose={() => setAsk(null)} />}
            {ask === 'void' && <Ask title={tr('বিল বাতিল', 'Void the bill')} text={tr(`${taka(b.paid)} যেভাবে নেওয়া হয়েছিল সেভাবেই হিসাব থেকে উল্টে যাবে, পণ্য স্টকে ফিরবে। বিলটি মুছবে না, বাতিল হিসেবে থাকবে।`, `The ${taka(b.paid)} is reversed the way it was paid, and products go back into stock. The bill is not deleted; it stays as void.`)} reason={tr('কারণ', 'Reason')} yes={tr('বাতিল করুন', 'Void it')} danger onYes={async (reason) => { await post(`bills/${b.id}/void`, { reason }); await refresh() }} onClose={() => setAsk(null)} />}
          </div>
        )}</Loaded>
      </Body>
    </>
  )
}

function CardRow({ card: c }: { card: GiftCard }) {
  const boot = useBoot()
  const [place, print] = usePrint()
  const [now, setNow] = useState(false)
  return (
    <li className="flex flex-wrap items-center gap-3 px-4 py-2.5">
      <Gift size={20} className="text-accent" aria-hidden />
      <span className="grow leading-snug"><span className="font-bold tracking-wider select-all">{c.code}</span>{c.to_name && ` · ${c.to_name}`}<span className="block text-sm text-soft">{tr(`${taka(c.value)}, বাকি ${taka(c.left)}`, `${taka(c.value)}, ${taka(c.left)} left`)}{c.ends_on && tr(`, মেয়াদ ${date(c.ends_on, true)}`, `, until ${date(c.ends_on, true)}`)}</span></span>
      {c.status === 'live' ? <><Button small icon={Printer} onClick={() => { setNow(true); setTimeout(() => print('148mm 105mm', '0', () => setNow(false)), 200) }}>{tr('কার্ড ছাপুন', 'Print the card')}</Button>{boot.share && <Button small icon={MessageCircle} onClick={() => share('gift', null, giftText(boot, c))}>{tr('WhatsApp-এ দিন', 'Send on WhatsApp')}</Button>}</> : <Tag tone="plain">{tr('শেষ', 'Ended')}</Tag>}
      {now && createPortal(<GiftPaper card={c} />, place)}
    </li>
  )
}

/** What the customer said at the counter, written down for them. */
function Rate({ bill, onClose }: { bill: Bill; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [stars, setStars] = useState<Record<number, number>>({})
  const [comment, setComment] = useState('')
  return (
    <Sheet title={tr('কাস্টমার যা বলেছেন', 'What the customer said')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!Object.keys(stars).length} onClick={() => work(async () => { await post(`bills/${bill.id}/rating`, { stars, comment: comment.trim() || null }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <StarPick items={bill.items.filter((i) => i.kind === 'service').map((i) => ({ id: i.id, name: i.name, staff: i.staff.map((s) => s.name) }))} value={stars} onChange={setStars} />
      <Field className="mt-4" label={tr('কথা', 'Words')}><Area value={comment} maxLength={600} onChange={(e) => setComment(e.target.value)} /></Field>
      <p className="mt-3 text-sm text-soft">{tr('একটি বিলের মতামত একবারই নেওয়া যায়, পরে বদলানো যায় না।', 'A bill is rated once, and it cannot be changed later.')}</p>
    </Sheet>
  )
}
function Redo({ line, onClose }: { line: BillLine; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [r, setR] = useState({ member_id: line.staff[0]?.member_id ?? 0, day: today(), reason: '', move: true })
  const same = line.staff.length === 1 && line.staff[0]!.member_id === r.member_id
  return (
    <Sheet side={false} title={tr('আবার করা কাজ', 'Work done again')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.member_id || r.reason.trim().length < 3 || !r.day} onClick={() => work(async () => { await post(`bill-items/${line.id}/redo`, { uuid: key, ...r, reason: r.reason.trim(), move: r.move && !same }); await refresh(); onClose() })}>{tr('লিখে রাখুন', 'Write it down')}</Button>}>
      <div className="space-y-4">
        <p>{line.name}, {line.staff.map((s) => s.name).join(', ')}</p>
        <Field label={tr('কী সমস্যা ছিল', 'What was wrong')}><Input value={r.reason} maxLength={200} onChange={(e) => setR({ ...r, reason: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('কে আবার করেছেন', 'Who did it again')}><Select value={r.member_id} onChange={(e) => setR({ ...r, member_id: +e.target.value })}>{workers(boot).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field><Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={r.day} onChange={(e) => setR({ ...r, day: e.target.value })} /></Field></div>
        {!same && <Check checked={r.move} onChange={(move) => setR({ ...r, move })} hint={tr('টিক না থাকলে আগের জনের কমিশন থেকে যাবে।', 'Without the tick the commission stays with the first person.')}>{tr('কমিশন যিনি আবার করেছেন তাঁকে দিন', 'Give the commission to whoever did it again')}</Check>}
      </div>
    </Sheet>
  )
}

function PayDue({ bill, onClose }: { bill: Bill; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(bill.due)
  const [method, setMethod] = useState<Method>('cash')
  const [trx, setTrx] = useState('')
  return (
    <Sheet side={false} title={tr('বকেয়া নিন', 'Take the due')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!amount || amount > bill.due} onClick={() => work(async () => { await post(`bills/${bill.id}/pay`, { uuid: key, method, amount, trx: trx.trim() || null }); await refresh(); say(tr('বকেয়া জমা হয়েছে।', 'The payment was recorded.')); onClose() })}>{tr('জমা নিন', 'Take it')}</Button>}>
      <div className="space-y-4">
        <p>{tr(`বকেয়া ${taka(bill.due)}`, `Due ${taka(bill.due)}`)}</p>
        <Field label={tr('টাকা', 'Amount')} error={amount && amount > bill.due ? tr('বকেয়ার চেয়ে বেশি', 'More than what is due') : undefined}><Money value={amount} onChange={setAmount} /></Field>
        <Field label={tr('কীভাবে দিলেন', 'Paid with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{[...METHODS, ...(bill.advance > 0 ? ['advance' as const] : [])].map((m) => <option key={m} value={m}>{methodWord(m)}{m === 'advance' && ` (${taka(bill.advance)})`}</option>)}</Select></Field>
        {!['cash', 'advance'].includes(method) && <Field label="TrxID"><Input value={trx} maxLength={60} onChange={(e) => setTrx(e.target.value)} /></Field>}
      </div>
    </Sheet>
  )
}

function Refund({ bill, onClose }: { bill: Bill; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [rows, setRows] = useState<Record<number, { amount: number | null; qty: number | null; restock: boolean }>>({})
  const [method, setMethod] = useState<Method>('cash')
  const [reason, setReason] = useState('')
  // What is paid before the service goes back from the page of the customer, with what is left of it.
  const lines = bill.items.filter((i) => !i.by_pass && !['pass', 'member', 'gift'].includes(i.kind)).map((i) => ({ i, left: i.total + (i.added ?? 0) - i.refunded, row: rows[i.id] }))
  const total = lines.reduce((n, l) => n + (l.row?.amount ?? 0), 0)
  const bad = lines.some((l) => (l.row?.amount ?? 0) > l.left)
  return (
    <Sheet title={tr('টাকা ফেরত', 'Refund')} onClose={onClose} foot={<Button look="danger" className="grow" busy={busy} disabled={!total || bad || reason.trim().length < 3} onClick={() => work(async () => {
      await post(`bills/${bill.id}/refund`, { uuid: key, method, reason: reason.trim(), lines: lines.filter((l) => l.row?.amount).map(({ i, row }) => ({ bill_item_id: i.id, amount: row!.amount, qty: row!.qty ?? 0, restock: row!.restock })) })
      await refresh(); say(tr('ফেরত লেখা হয়েছে।', 'The refund was recorded.')); onClose()
    })}>{total ? tr(`${taka(total)} ফেরত দিন`, `Refund ${taka(total)}`) : tr('ফেরত দিন', 'Refund')}</Button>}>
      <div className="space-y-4">
        {bill.due > 0 && <p className="text-sm text-soft">{tr(`এই বিলে ${taka(bill.due)} বকেয়া আছে। ফেরতের টাকা আগে বকেয়া থেকে কমবে, বাকিটা হাতে দিতে হবে।`, `This bill still has ${taka(bill.due)} due. The refund lowers that first; only the rest is paid out.`)}</p>}
        {lines.map(({ i, left, row }) => {
          const now = row ?? { amount: null, qty: null, restock: true }
          const set = (c: Partial<typeof now>) => setRows((all) => ({ ...all, [i.id]: { ...now, ...c } }))
          return (
            <div key={i.id} className="border-y border-line bg-white px-4 py-3">
              <div className="flex items-center justify-between gap-3"><span className="font-medium">{i.name}</span><span className="text-sm text-soft">{tr(`সর্বোচ্চ ${taka(left)}`, `At most ${taka(left)}`)}</span></div>
              {left > 0 && <div className="mt-2 grid grid-cols-2 gap-3"><Field label={tr('ফেরত টাকা', 'Amount')} error={(now.amount ?? 0) > left ? tr('এত ফেরত হবে না', 'Too much') : undefined}><Money value={now.amount} onChange={(amount) => set({ amount })} /></Field>
                {i.kind === 'product' && <Field label={tr('কয়টি ফেরত এল', 'Pieces back')}><Whole value={now.qty} onChange={(qty) => set({ qty, ...(qty && { amount: Math.min(left, Math.round(((i.total + (i.added ?? 0)) / i.qty) * qty)) }) })} /></Field>}</div>}
              {i.kind === 'product' && !!now.qty && <Check checked={now.restock} onChange={(restock) => set({ restock })}>{tr('স্টকে ফিরিয়ে রাখুন', 'Put it back into stock')}</Check>}
            </div>
          )
        })}
        <Field label={tr('কীভাবে ফেরত', 'Paid back with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{[...METHODS, ...(bill.customer ? ['advance' as const] : [])].map((m) => <option key={m} value={m}>{m === 'advance' ? tr('কাস্টমারের অগ্রিমে জমা', 'Keep as an advance of the customer') : methodWord(m)}</option>)}</Select></Field>
        <Field label={tr('কারণ', 'Reason')}><Input value={reason} maxLength={190} onChange={(e) => setReason(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}

/** The receipt of a bill that waits to be sent. */
export function OutboxBill() {
  const { id } = useParams()
  const row = useWaiting().find((w) => w.uuid === id)
  const navigate = useNavigate()
  const [first] = useState(row)
  const w = row ?? first
  const bill = w?.show.bill as Partial<Bill> | undefined
  return (
    <>
      <Bar title={tr('অফলাইন বিল', 'Offline bill')} back="/outbox" />
      <Body>{!w || !bill ? <Empty title={tr('এই বিল সার্ভারে পৌঁছে গেছে', 'This bill has reached the server')}><Button onClick={() => navigate('/bills')}>{tr('সব বিল', 'All bills')}</Button></Empty> : (
        <div className="max-w-md">
          <p className={cx('mb-4 rounded px-3 py-2 text-sm', row ? 'bg-wait-wash text-wait' : 'bg-ok-wash text-ok')}>{row ? tr('বিলটি এই ডিভাইসে জমা আছে। সংযোগ ফিরলে সার্ভারে যাবে এবং তখন বিল নম্বর পাবে।', 'The bill is kept on this device. It is sent when the internet is back and gets its number then.') : tr('বিলটি সার্ভারে পৌঁছে গেছে।', 'The bill has reached the server.')}</p>
          <ReceiptPrint bill={{ ...bill, issued_at: new Date(Date.parse(w.made_at) + 6 * 3600_000).toISOString().slice(0, 16) }} />
        </div>
      )}</Body>
    </>
  )
}
