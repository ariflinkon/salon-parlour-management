import { useQuery } from '@tanstack/react-query'
import { Plus } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { del, get, post } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { addMonths, date, dayLabel, monthName, num, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { kept } from '../lib/offline'
import type { LeaveKind, LeaveRow, Method, PaySlip, Span } from '../lib/types'
import { leaveWord, methodWord } from '../lib/words'
import { PayRows } from '../parts/PaySlip'
import { Bar, Body } from '../parts/Shell'
import { Ask, Button, cx, Empty, Loaded, Part, Row, Rows, Sheet, Stepper, Tabs, Tag, useToast, useWork } from '../parts/ui'
import { LeaveFields, leaveSpan, LeaveTag, span } from './Duty'

interface Mine {
  commission: number; tips: number; owed: number; salary: number | null; slip: PaySlip | null
  lines: { id: number; day: string; name: string; kind: string; amount: number }[]
  target: { amount: number; reached: number | null; next: number | null; percent: number } | null
  advances: { id: number; day: string; method: Method; amount: number }[]
  slips: { month: string; net: number; due: number }[]
}

/** What somebody who works here sees of their own money and days. Nobody else's, and nothing of the customers. */
export default function MyPay() {
  const [query, setQuery] = useSearchParams()
  const tab = query.get('tab') ?? 'pay'
  return (
    <>
      <Bar title={tr('আমার হিসাব ও ছুটি', 'My pay and leave')} />
      <Tabs label={tr('আমার হিসাবের ভাগ', 'Parts of my page')} value={tab} onChange={(t) => setQuery({ tab: t }, { replace: true })} tabs={[['pay', tr('কমিশন ও বেতন', 'Commission and wages')], ['days', tr('কাজের দিন ও ছুটি', 'Working days and leave')]]} />
      <Body><div className="max-w-2xl">{tab === 'days' ? <Days /> : <Money />}</div></Body>
    </>
  )
}

function Money() {
  const [month, setMonth] = useState(today().slice(0, 7))
  const query = useQuery({ queryKey: ['my-pay', month], queryFn: () => kept(`my-pay:${month}`, () => get<Mine>('my/pay', { month })), retry: false })
  return (
    <>
      <div className="mb-4"><Stepper name={monthName(month)} last={month >= today().slice(0, 7)} onStep={(by) => setMonth(addMonths(month, by))} /></div>
      <Loaded query={query}>{(m) => {
        const days = [...new Set(m.lines.map((l) => l.day))]
        return (
          <>
            <Part title={m.slip ? tr('বেতনের স্লিপ', 'Pay slip') : tr('এ মাসে এখন পর্যন্ত', 'This month so far')} extra={m.slip && (m.slip.due > 0 ? <Tag tone="wait">{tr(`পাবেন ${taka(m.slip.due)}`, `Still ${taka(m.slip.due)}`)}</Tag> : <Tag tone="ok">{tr('পেয়েছেন', 'Paid')}</Tag>)}>
              {m.slip ? <PayRows pay={m.slip} facts={m.slip.facts} /> : <Rows><Row strong label={tr('কমিশন', 'Commission')}>{taka(m.commission)}</Row>{m.target && m.target.amount > 0 && <Row label={tr('টার্গেট বোনাস', 'Target bonus')}>{taka(m.target.amount)}</Row>}<Row label={tr('টিপস জমা আছে', 'Tips kept for you')}>{taka(m.tips)}</Row>{!!m.salary && <Row label={tr('মাসের বেতন', 'Salary of the month')}>{taka(m.salary)}</Row>}<Row label={tr('অগ্রিম নেওয়া আছে', 'Advance taken')}>{taka(m.owed)}</Row></Rows>}
              {m.target?.next && <div className="mt-3"><p className="mb-1 text-sm">{tr(`${taka(m.target.next)} টার্গেটের ${num(m.target.percent)}% হয়েছে`, `${m.target.percent}% of the target of ${taka(m.target.next)}`)}</p><div className="h-2.5 bg-line" role="progressbar" aria-valuenow={m.target.percent} aria-valuemin={0} aria-valuemax={100} aria-label={tr('টার্গেট', 'Target')}><div className="h-full bg-accent" style={{ width: `${m.target.percent}%` }} /></div></div>}
            </Part>
            <Part title={tr('কোন কাজে কত কমিশন', 'Commission by work')}>
              {days.length ? days.map((d) => { const rows = m.lines.filter((l) => l.day === d); return (
                <div key={d} className="mb-3"><p className="flex justify-between border-b border-rule px-1 pb-1 font-semibold"><span>{dayLabel(d)}</span><span>{taka(rows.reduce((n, l) => n + l.amount, 0))}</span></p>
                  <ul className="divide-y divide-line bg-white">{rows.map((l) => <li key={l.id} className="flex justify-between gap-3 px-4 py-1.5"><span>{l.name}{l.kind !== 'bill' && <span className="text-sm text-soft"> ({{ refund: tr('টাকা ফেরত', 'refunded'), void: tr('বিল বাতিল', 'bill void'), rate: tr('হার বদলেছে', 'new rate'), redo: tr('আবার করা কাজ', 'done again') }[l.kind]})</span>}</span><span className={cx('font-medium', l.amount < 0 && 'text-bad')}>{taka(l.amount)}</span></li>)}</ul></div>) }) : <Empty title={tr('এ মাসে এখনো কমিশন নেই', 'No commission this month yet')} />}
            </Part>
            {m.advances.length > 0 && <Part title={tr('অগ্রিমের হিসাব', 'Advances')}><Rows>{m.advances.map((a) => <Row key={a.id} label={`${date(a.day, true)}, ${methodWord(a.method)}`}>{a.amount < 0 ? tr(`ফেরত ${taka(-a.amount)}`, `Back ${taka(-a.amount)}`) : taka(a.amount)}</Row>)}</Rows></Part>}
            {m.slips.length > 0 && <Part title={tr('আগের স্লিপ', 'Earlier slips')}><Rows>{m.slips.map((s) => <Row key={s.month} label={<button type="button" className="min-h-9 font-medium text-brand underline underline-offset-2" onClick={() => setMonth(s.month)}>{monthName(s.month)}</button>}>{taka(s.net)}</Row>)}</Rows></Part>}
          </>
        )
      }}</Loaded>
    </>
  )
}

function Days() {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [add, setAdd] = useState(false)
  const [drop, setDrop] = useState<LeaveRow | null>(null)
  const [v, setV] = useState({ from_day: today(), to_day: today(), kind: 'casual' as LeaveKind, reason: '' })
  const query = useQuery({ queryKey: ['my-leaves', boot.me.id], queryFn: () => kept('my-leaves', () => get<{ leaves: LeaveRow[]; days: { day: string; hours: Span | null; leave: boolean }[] }>('my/leaves')), retry: false })
  return (
    <Loaded query={query}>{({ leaves, days }) => (
      <>
        <Part title={tr('আমার ছুটি', 'My leave')} extra={<Button look="main" small icon={Plus} onClick={() => setAdd(true)}>{tr('ছুটি চান', 'Ask for leave')}</Button>}>
          {leaves.length ? <ul className="divide-y divide-line border-y border-line bg-white">{leaves.map((l) => <li key={l.id} className="flex min-h-13 items-center justify-between gap-3 px-4 py-2 leading-snug"><span>{leaveSpan(l)}<span className="block text-sm text-soft">{leaveWord(l.kind)}{l.status === 'approved' && !l.is_paid && tr(', বিনা বেতনে', ', unpaid')}{l.reason && ` · ${l.reason}`}</span></span><span className="flex flex-col items-end gap-1"><LeaveTag status={l.status} />{l.status === 'asked' && <button type="button" className="text-sm font-medium text-bad underline" onClick={() => setDrop(l)}>{tr('তুলে নিন', 'Take back')}</button>}</span></li>)}</ul> : <p className="text-soft">{tr('আপনি এখনো ছুটি চাননি।', 'You have not asked for leave.')}</p>}
        </Part>
        <Part title={tr('সামনের ১৪ দিন', 'The next 14 days')}><Rows>{days.map((d) => <Row key={d.day} label={dayLabel(d.day)}>{d.leave ? <span className="text-run">{tr('ছুটি', 'Leave')}</span> : <span className={cx(!d.hours && 'text-soft')}>{span(d.hours)}</span>}</Row>)}</Rows></Part>
        {add && <Sheet title={tr('ছুটি চান', 'Ask for leave')} onClose={() => setAdd(false)} foot={<Button look="main" className="grow" busy={busy} disabled={v.to_day < v.from_day} onClick={() => work(async () => { await post('my/leaves', { ...v, reason: v.reason.trim() || null }); await refresh(); say(tr('ছুটির আবেদন পাঠানো হয়েছে।', 'Your request was sent.')); setAdd(false) })}>{tr('পাঠান', 'Send')}</Button>}><div className="space-y-4"><LeaveFields value={v} onChange={setV} /><p className="text-sm text-soft">{tr('মালিক বা ম্যানেজার মঞ্জুর করলে এখানেই দেখতে পাবেন।', 'You will see here when the owner or manager approves it.')}</p></div></Sheet>}
        {drop && <Ask title={tr('আবেদন তুলে নেবেন?', 'Take the request back?')} text={leaveSpan(drop)} danger yes={tr('তুলে নিন', 'Take back')} onYes={async () => { await del(`my/leaves/${drop.id}`); await refresh() }} onClose={() => setDrop(null)} />}
      </>
    )}</Loaded>
  )
}
