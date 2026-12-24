import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { Link } from 'react-router'
import { get } from '../lib/api'
import { addDays, clock, date, num, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { Bar, Body } from '../parts/Shell'
import { Stars } from '../parts/Stars'
import { Choice, cx, Empty, Loaded, Part } from '../parts/ui'

interface Person { member_id: number; name: string; works: number; rated: number; stars: number | null; low: number; redo: number; customers: number; back: number; same: number }
interface Report {
  people: Person[]
  comments: { bill_id: number; number: number; customer: string | null; comment: string | null; source: string; at: string; items: { name: string; stars: number; staff: string[] }[] }[]
  redos: { id: number; bill_id: number; number: number; name: string; staff: string[]; by: string; day: string; reason: string; moved: boolean }[]
}
export default function QualityPage() {
  const [days, setDays] = useState(90)
  const query = useQuery({ queryKey: ['quality', days], queryFn: () => get<Report>('quality', { from: addDays(today(), 1 - days), to: today() }) })
  const share = (a: number, b: number) => (b ? `${num(Math.round((100 * a) / b))}%` : '–')
  return (
    <>
      <Bar title={tr('কাজের মান', 'Quality of work')} />
      <Body>
        <div className="mb-5 w-fit"><Choice small label={tr('কত দিনের', 'Period')} value={days} onChange={setDays} options={[{ value: 30, label: tr('৩০ দিন', '30 days') }, { value: 90, label: tr('৯০ দিন', '90 days') }, { value: 365, label: tr('১ বছর', 'A year') }]} /></div>
        <Loaded query={query}>{(r) => (
          <>
            <Part title={tr('কর্মচারী অনুযায়ী', 'By person')}>
              {r.people.length ? <>
                <div className="scroll-thin overflow-x-auto border-y border-rule bg-white"><table className="w-full border-collapse whitespace-nowrap">
                  <thead><tr className="border-b border-rule bg-ground text-sm"><th className="px-4 py-2 text-left font-semibold">{tr('নাম', 'Name')}</th>{[tr('কাজ', 'Services'), tr('রেটিং', 'Rating'), tr('আবার করতে হয়েছে', 'Done again'), tr('কাস্টমার', 'Customers'), tr('ফিরেছেন', 'Came back'), tr('তাঁর কাছেই', 'To them')].map((h) => <th key={h} className="px-3 text-right font-medium">{h}</th>)}</tr></thead>
                  <tbody className="divide-y divide-line">{r.people.map((p) => <tr key={p.member_id}><th className="min-w-32 px-4 py-2.5 text-left font-semibold">{p.name}</th><td className="px-3 text-right">{num(p.works)}</td>
                    <td className="px-3 text-right whitespace-nowrap">{p.stars === null ? <span className="text-soft">–</span> : <><span className="font-semibold">{num(p.stars)}</span> <span className="text-sm text-soft">({num(p.rated)})</span>{p.low > 0 && <span className="block text-xs font-medium text-bad">{tr(`${num(p.low)}টি খারাপ`, `${p.low} poor`)}</span>}</>}</td>
                    <td className={cx('px-3 text-right', p.redo > 0 && 'font-semibold text-wait')}>{num(p.redo)}</td><td className="px-3 text-right">{num(p.customers)}</td><td className="px-3 text-right whitespace-nowrap">{num(p.back)} <span className="text-sm text-soft">({share(p.back, p.customers)})</span></td><td className="px-3 text-right whitespace-nowrap">{num(p.same)} <span className="text-sm text-soft">({share(p.same, p.customers)})</span></td></tr>)}</tbody>
                </table></div>
                <p className="mt-2 text-sm text-soft">{tr('ফিরেছেন: তাঁর কাছে কাজ করানোর পর যেসব কাস্টমার অন্য দিন আবার এসেছেন। নাম ছাড়া বিল গোনা হয় না।', 'Came back: customers who came again on another day after being served by them. Bills without a name are not counted.')}</p>
              </> : <Empty title={tr('এই সময়ে কোনো কাজ নেই', 'No work in this period')} />}
            </Part>
            <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
              <Part title={tr('কাস্টমার যা বলেছেন', 'What customers said')}>
                {r.comments.length ? <ul className="divide-y divide-line border-y border-line bg-white">{r.comments.map((c) => <li key={c.bill_id} className="px-4 py-3 leading-snug">{c.items.map((i, n) => <p key={n} className="flex flex-wrap items-center gap-x-2"><Stars n={i.stars} /><span className="font-medium">{i.name}</span><span className="text-sm text-soft">{i.staff.join(', ')}</span></p>)}{c.comment && <p className="mt-1 whitespace-pre-line">{c.comment}</p>}<p className="mt-1 text-sm text-soft">{c.customer ?? tr('নাম ছাড়া', 'No name')}, {date(c.at.slice(0, 10))}, {clock(c.at)}, <Link to={`/bills/${c.bill_id}`} className="font-medium text-brand underline underline-offset-2">{tr(`বিল ${num(c.number)}`, `bill ${c.number}`)}</Link>{c.source === 'counter' && tr(', কাউন্টারে বলেছেন', ', told at the counter')}</p></li>)}</ul>
                  : <Empty title={tr('এখনো কোনো মতামত নেই', 'No ratings yet')}>{tr('বিলের পাতা থেকে "মতামত চান" চাপলে কাস্টমারকে WhatsApp-এ লিংক পাঠাতে পারবেন।', 'On a bill, "Ask for a rating" sends the customer a link on WhatsApp.')}</Empty>}
              </Part>
              <Part title={tr('আবার করে দেওয়া কাজ', 'Work done again')}>
                {r.redos.length ? <ul className="divide-y divide-line border-y border-line bg-white">{r.redos.map((x) => <li key={x.id} className="px-4 py-3 leading-snug"><p className="font-medium">{x.name}</p><p>{x.reason}</p><p className="mt-1 text-sm text-soft">{tr(`আগে করেছিলেন ${x.staff.join(', ')}, আবার করেছেন ${x.by}`, `First by ${x.staff.join(', ')}, again by ${x.by}`)}{x.moved && tr(', কমিশন সরানো হয়েছে', ', commission moved')}<br />{date(x.day)}, <Link to={`/bills/${x.bill_id}`} className="font-medium text-brand underline underline-offset-2">{tr(`বিল ${num(x.number)}`, `bill ${x.number}`)}</Link></p></li>)}</ul>
                  : <Empty title={tr('কোনো কাজ আবার করতে হয়নি', 'Nothing had to be done again')}>{tr('কোনো কাজ আবার করে দিতে হলে সেই বিলের পাতায় লিখে রাখুন।', 'When something is done again, write it down on its bill.')}</Empty>}
              </Part>
            </div>
          </>
        )}</Loaded>
      </Body>
    </>
  )
}
