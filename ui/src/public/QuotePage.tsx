import { useQuery } from '@tanstack/react-query'
import { Check as Tick } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { ApiError, get, post } from '../lib/api'
import { clock, date, dayLabel, num, phone, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Brand, EventKind, FileStatus, Terms } from '../lib/types'
import { eventWord } from '../lib/words'
import { Button, Check, cx, Empty, Field, Input, Loaded, Row, Rows, Tag, useWork } from '../parts/ui'
import { Frame, type Salon, type Wallets } from './BookPage'

interface Quote {
  brand: Brand; salon: Salon; wallets: Wallets; number: number; customer: string; status: FileStatus; valid_until: string | null; accepted: { name: string; at: string; current: boolean } | null
  events: { kind: EventKind; starts_at: string; ready_at: string | null; at_home: boolean; charge: number; total: number; items: { name: string; for_whom: string | null; price: number }[] }[]
  discount: number; total: number; paid: number; remaining: number; dues: { day: string; amount: number }[]; terms: Terms
}

/** What a bride sees: her days, the price, the terms, and the place to say yes. */
export default function QuotePage() {
  const { code } = useParams()
  const page = useQuery({ queryKey: ['quote', code], queryFn: () => get<Quote>(`public/q/${code}`), retry: (n, e) => n < 2 && !(e instanceof ApiError && e.status === 404) })
  if (page.error instanceof ApiError && page.error.status === 404) return <div className="flex min-h-dvh items-center justify-center p-6"><Empty title={tr('এই কোটেশন পাওয়া যায়নি', 'This quotation was not found')}>{tr('লিংকটি ঠিক আছে কি না পার্লারে জেনে নিন।', 'Ask the salon for the right link.')}</Empty></div>
  return <Loaded query={page}>{(q) => <Frame salon={q.salon} brand={q.brand}><Paper q={q} code={code!} again={() => page.refetch()} /></Frame>}</Loaded>
}

function Paper({ q, code, again }: { q: Quote; code: string; again: () => Promise<unknown> }) {
  const old = q.status === 'quote' && !!q.valid_until && q.valid_until < today()
  const yes = q.accepted?.current
  let left = q.paid
  return (
    <>
      <div className="mb-6 flex flex-wrap items-end justify-between gap-3 border-b-2 border-brand pb-3">
        <div><p className="text-sm text-soft">{tr(`ব্রাইডাল কোটেশন নং ${num(q.number)}`, `Bridal quotation no. ${q.number}`)}</p><h2 className="text-2xl">{q.customer}</h2></div>
        {q.status === 'booked' ? <Tag tone="ok">{tr('বুকিং নিশ্চিত', 'Booked')}</Tag> : q.status === 'done' ? <Tag tone="plain">{tr('সব অনুষ্ঠান শেষ', 'All events are done')}</Tag> : q.status === 'cancelled' ? <Tag tone="bad">{tr('বাতিল', 'Cancelled')}</Tag> : old ? <Tag tone="bad">{tr('মেয়াদ শেষ', 'Run out')}</Tag> : q.valid_until && <span className="text-sm text-soft">{tr(`এই দাম ${date(q.valid_until)} পর্যন্ত`, `Prices stand until ${date(q.valid_until)}`)}</span>}
      </div>
      <ol className="mb-7">
        {q.events.map((e, n) => (
          <li key={n} className="grid gap-x-6 border-b border-line py-4 first:pt-0 sm:grid-cols-[11rem_1fr]">
            <div className="mb-2 leading-snug"><p className="text-xl font-semibold text-brand">{eventWord(e.kind)}</p><p className="font-medium">{dayLabel(e.starts_at.slice(0, 10))}</p><p className="text-sm text-soft">{tr(`শুরু ${clock(e.starts_at)}`, `From ${clock(e.starts_at)}`)}{e.ready_at && <><br />{tr(`তৈরি ${clock(e.ready_at)}`, `Ready at ${clock(e.ready_at)}`)}</>}<br />{e.at_home ? tr('আপনার ঠিকানায়', 'At your address') : tr('পার্লারে', 'At the salon')}</p></div>
            <ul>{e.items.map((i, x) => <li key={x} className="flex justify-between gap-4 py-1"><span>{i.name}{i.for_whom && <span className="text-soft"> ({i.for_whom})</span>}</span><span className="whitespace-nowrap">{taka(i.price)}</span></li>)}{e.charge > 0 && <li className="flex justify-between gap-4 py-1"><span>{tr('যাতায়াত', 'Travel')}</span><span>{taka(e.charge)}</span></li>}</ul>
          </li>
        ))}
      </ol>
      <div className="mb-8 grid gap-6 sm:grid-cols-2">
        <Rows className="self-start">
          {q.discount > 0 && <Row label={tr('ছাড়', 'Discount')}>−{taka(q.discount)}</Row>}
          <Row strong label={tr('মোট', 'Total')}>{taka(q.total)}</Row>
          {q.paid > 0 && <><Row tone="ok" label={tr('দিয়েছেন', 'Paid')}>{taka(q.paid)}</Row><Row strong label={tr('বাকি', 'Remaining')}>{taka(q.remaining)}</Row></>}
        </Rows>
        {q.dues.length > 0 && q.status !== 'cancelled' && <div><p className="mb-1 font-semibold">{tr('কবে কত দেবেন', 'When to pay')}</p><Rows>{q.dues.map((d, n) => { left -= d.amount; return <Row key={n} label={date(d.day, true)}>{left >= 0 && <Tick size={17} aria-label={tr('দেওয়া হয়েছে', 'Paid')} className="mr-1.5 inline text-ok" />}{taka(d.amount)}</Row> })}</Rows></div>}
      </div>
      <section className="mb-8"><h2 className="mb-2 text-xl">{tr('শর্ত', 'Terms')}</h2>
        <dl className="space-y-3 border-l-4 border-accent bg-white px-5 py-4">{([['cancel', tr('বাতিল করলে', 'When cancelled')], ['change', tr('তারিখ বদলালে', 'When the date changes')], ['refund', tr('টাকা ফেরত', 'Refunds')]] as const).map(([k, name]) => <div key={k}><dt className="font-semibold">{name}</dt><dd className="whitespace-pre-line">{q.terms[k]}</dd></div>)}</dl></section>
      {yes ? (
        <div role="status" className="border-l-4 border-ok bg-white px-5 py-4"><p className="text-lg font-semibold text-ok">{tr('সম্মতি দেওয়া হয়েছে', 'Agreed')}</p><p>{tr(`${q.accepted!.name}, ${date(q.accepted!.at.slice(0, 10), true)}, ${clock(q.accepted!.at)}`, `${q.accepted!.name}, ${date(q.accepted!.at.slice(0, 10), true)}, ${clock(q.accepted!.at)}`)}</p>
          {q.status === 'quote' && <p className="mt-1 text-soft">{tr('পার্লার তারিখ নিশ্চিত করলে এই পাতাতেই দেখাবে।', 'When the salon confirms the dates, this page says so.')}</p>}</div>
      ) : (q.status === 'quote' || q.status === 'booked') && !old && <Agree q={q} code={code} again={again} />}
      {yes && q.remaining > 0 && (q.wallets.bkash || q.wallets.nagad || q.wallets.qr) && (
        <section className="mt-6 border-y border-line bg-white px-5 py-4"><h2 className="text-lg">{tr('টাকা পাঠাতে', 'To pay')}</h2><p className="mb-2 text-sm text-soft">{tr('সরাসরি পার্লারের নম্বরে পাঠান, তারপর TrxID পার্লারকে জানান।', 'Send it straight to the salon, then tell them the TrxID.')}</p>
          <div className="flex flex-wrap items-start gap-x-8 gap-y-3">{q.wallets.bkash && <p>{tr('বিকাশ', 'bKash')}<span className="block text-lg font-bold select-all">{phone(q.wallets.bkash)}</span></p>}{q.wallets.nagad && <p>{tr('নগদ (Nagad)', 'Nagad')}<span className="block text-lg font-bold select-all">{phone(q.wallets.nagad)}</span></p>}{q.wallets.qr && <img src={q.wallets.qr} alt={tr('বাংলা QR', 'Bangla QR')} className="w-40 border border-rule" />}</div></section>
      )}
    </>
  )
}

function Agree({ q, code, again }: { q: Quote; code: string; again: () => Promise<unknown> }) {
  const [busy, work] = useWork()
  const [name, setName] = useState(q.customer)
  const [on, setOn] = useState(false)
  return (
    <section className={cx('border-y border-rule bg-white px-5 py-5')}>
      <h2 className="text-xl">{tr('সম্মতি', 'Your agreement')}</h2>
      {q.accepted && <p className="mt-1 font-medium text-wait">{tr(`${date(q.accepted.at.slice(0, 10))} তারিখে সম্মতি দেওয়ার পর কোটেশনটি বদলেছে। আবার দেখে সম্মতি দিন।`, `The quotation has changed since you agreed on ${date(q.accepted.at.slice(0, 10))}. Please look at it and agree again.`)}</p>}
      <Check checked={on} onChange={setOn}>{tr(`আমি তারিখ, দাম ${taka(q.total)} ও উপরের শর্তগুলো পড়েছি এবং রাজি।`, `I have read the dates, the price of ${taka(q.total)} and the terms above, and I agree.`)}</Check>
      <div className="mt-2 grid items-end gap-3 sm:grid-cols-[1fr_auto]"><Field label={tr('আপনার নাম', 'Your name')}><Input value={name} maxLength={120} onChange={(e) => setName(e.target.value)} /></Field>
        <Button look="main" busy={busy} disabled={!on || name.trim().length < 2} onClick={() => work(async () => { try { await post(`public/q/${code}/accept`, { name: name.trim(), agree: true, total: q.total }) } finally { await again() } })}>{tr('সম্মতি দিন', 'Agree')}</Button></div>
    </section>
  )
}
