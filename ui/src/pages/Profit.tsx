import { useQuery } from '@tanstack/react-query'
import { Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { get, post, put } from '../lib/api'
import { isOwner, useBoot, useRefresh } from '../lib/boot'
import { addMonths, cleanPhone, date, monthName, num, percent, phone, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Method } from '../lib/types'
import { methodWord } from '../lib/words'
import { PaySheet } from '../parts/Pay'
import { Bar, Body } from '../parts/Shell'
import { Ask, Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Sheet, Tabs, Tag, useWork } from '../parts/ui'

interface PnL {
  sheet: { income: Record<'service' | 'product' | 'other' | 'club' | 'discount' | 'refund' | 'vat', number>; costs: Record<'goods' | 'materials' | 'waste' | 'counted' | 'wages' | 'expenses' | 'cash', number>; kinds: { id: number | null; name: string; name_en: string | null; amount: number }[]; sales: number; cost: number; net: number }
  standing: { has: Record<string, number>; owes: Record<string, number> }
  months: { month: string; sales: number; cost: number; net: number }[]
}
type What = 'service' | 'member' | 'product' | 'place' | 'branch'
interface Line { id: number; name: string; count: number; sale: number; cost: number; commission: number; profit: number }

export default function Profit() {
  const boot = useBoot()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'sheet'
  const tabs = [['sheet', tr('লাভ-ক্ষতি', 'Profit and loss')], ['by', tr('কীসে কত লাভ', 'Where it comes from')], ['now', tr('হাতে ও বাকি', 'Have and owe')], ...(isOwner(boot) ? [['partners', tr('অংশীদার', 'Partners')]] : [])] as [string, string][]
  const month = today().slice(0, 7)
  const [span, setSpan] = useState({ from: `${month}-01`, to: today() })
  const [all, setAll] = useState(false)
  const last = addMonths(month, -1)
  const ends = (m: string) => new Date(Date.UTC(+m.slice(0, 4), +m.slice(5, 7), 0)).toISOString().slice(0, 10)
  const spans = [[tr('আজ', 'Today'), today(), today()], [tr('এই মাস', 'This month'), `${month}-01`, today()], [tr('গত মাস', 'Last month'), `${last}-01`, ends(last)], [tr('এই বছর', 'This year'), `${month.slice(0, 4)}-01-01`, today()]] as const
  const query = { from: span.from, to: span.to, ...(all && { all: 1 }) }
  const right = span.from && span.to && span.from <= span.to
  return (
    <>
      <Bar title={tr('লাভের হিসাব', 'Profit')} />
      <Tabs label={tr('পাতার ভাগ', 'Parts of the page')} value={tab} onChange={(t) => setParams({ tab: t }, { replace: true })} tabs={tabs} />
      <Body>
        {(tab === 'sheet' || tab === 'by') && <div className="mb-6 flex flex-wrap items-center gap-3">
          <Choice small label={tr('কোন সময়ের', 'Which time')} value={spans.find(([, a, b]) => a === span.from && b === span.to)?.[0] ?? null} onChange={(n) => { const s = spans.find(([name]) => name === n)!; setSpan({ from: s[1], to: s[2] }) }} options={spans.map(([name]) => ({ value: name as string | null, label: name }))} />
          <div className="flex items-center gap-2"><Input type="date" aria-label={tr('কবে থেকে', 'From')} className="min-h-9! w-36!" max={today()} value={span.from} onChange={(e) => setSpan({ ...span, from: e.target.value })} /><span className="text-soft">–</span><Input type="date" aria-label={tr('কবে পর্যন্ত', 'To')} className="min-h-9! w-36!" value={span.to} onChange={(e) => setSpan({ ...span, to: e.target.value })} /></div>
        </div>}
        {boot.branches.length > 1 && tab !== 'partners' && <div className="mb-5"><Choice small wrap label={tr('কোন শাখার', 'Which branch')} value={all ? 'all' : 'one'} onChange={(v) => setAll(v === 'all')} options={[{ value: 'one', label: boot.branch.name }, { value: 'all', label: tr('সব শাখা মিলে', 'All branches') }]} /></div>}
        {tab === 'partners' && isOwner(boot) ? <Partners /> : tab === 'by' ? right && <By query={query} /> : right && <Whole query={query} now={tab === 'now'} />}
      </Body>
    </>
  )
}

function Whole({ query, now }: { query: { from: string; to: string }; now: boolean }) {
  const q = useQuery({ queryKey: ['profit', query], queryFn: () => get<PnL>('profit', query), placeholderData: (old) => old })
  return <Loaded query={q}>{({ sheet: s, standing, months }) => {
    if (now) return <Standing {...standing} />
    const income = [['service', tr('সার্ভিস', 'Services')], ['product', tr('পণ্য বিক্রি', 'Products')], ['other', tr('যাতায়াত, ভাড়া ও ফি', 'Travel, rentals and fees')], ['club', tr('মেম্বারশিপ ও মেয়াদ শেষ প্যাকেজ', 'Memberships and expired packages')], ['discount', tr('ছাড়', 'Discounts')], ['refund', tr('ফেরত', 'Refunds')], ['vat', tr('দামের ভেতরের VAT', 'VAT inside the prices')]] as const
    const costs = [['goods', tr('বিক্রি হওয়া পণ্যের কেনা দাম', 'Goods sold')], ['materials', tr('কাজে লাগা মাল', 'Materials used')], ['waste', tr('নষ্ট ও বাদ যাওয়া মাল', 'Goods taken off')], ['counted', tr('স্টক গোনায় কম-বেশি', 'Differences in the stock')], ['wages', tr('বেতন ও কমিশন', 'Wages and commission')], ['cash', tr('ক্যাশে কম-বেশি', 'Differences in the drawer')]] as const
    const most = Math.max(1, ...months.map((m) => Math.abs(m.net)))
    return (
      <>
        <div className="mb-7 grid border-y border-rule bg-white sm:grid-cols-3 sm:divide-x sm:divide-line max-sm:divide-y max-sm:divide-line">
          {[[tr('আয়', 'Income'), s.sales], [tr('খরচ', 'Costs'), s.cost], [s.net < 0 ? tr('ক্ষতি', 'Loss') : tr('লাভ', 'Profit'), s.net]].map(([name, n], i) => <div key={String(name)} className="px-5 py-4"><p className="text-sm text-soft">{name}</p><p className={cx('narrow text-2xl font-bold', i === 2 && (s.net < 0 ? 'text-bad' : 'text-ok'))}>{taka(Number(n))}</p></div>)}
        </div>
        {query.to >= `${today().slice(0, 7)}-01` && <p className="-mt-4 mb-7 text-sm text-wait">{tr('এ মাসের বেতন ও কমিশন এখনো বাদ যায়নি। মাস শেষে স্লিপ অনুমোদন হলে লাভ কমবে।', 'Wages and commission of this month are not taken off yet. The profit gets smaller when the slips are approved.')}</p>}
        <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
          <Part title={tr('আয়', 'Income')}><Rows>{income.filter(([k]) => s.income[k]).map(([k, name]) => <Row key={k} label={name}>{taka(s.income[k])}</Row>)}<Row strong label={tr('মোট আয়', 'Income')}>{taka(s.sales)}</Row></Rows></Part>
          <Part title={tr('খরচ', 'Costs')}><Rows>{costs.filter(([k]) => s.costs[k]).map(([k, name]) => <Row key={k} label={name}>{taka(s.costs[k])}</Row>)}{s.kinds.map((k) => <Row key={k.id ?? 0} label={named(k)}>{taka(k.amount)}</Row>)}<Row strong label={tr('মোট খরচ', 'Costs')}>{taka(s.cost)}</Row></Rows></Part>
        </div>
        <Part title={tr('মাসে মাসে', 'Month by month')}>
          <div className="overflow-x-auto border-y border-line bg-white"><table className="w-full"><thead><tr className="border-b border-line text-sm whitespace-nowrap text-soft"><th className="px-4 py-2 text-left font-medium">{tr('মাস', 'Month')}</th><th className="px-4 py-2 text-right font-medium">{tr('আয়', 'Income')}</th><th className="px-4 py-2 text-right font-medium">{tr('খরচ', 'Costs')}</th><th className="px-4 py-2 text-right font-medium">{tr('লাভ', 'Profit')}</th><th aria-hidden className="w-[38%] max-sm:hidden" /></tr></thead>
            <tbody className="divide-y divide-line">{months.map((m) => <tr key={m.month}><td className="px-4 py-2 whitespace-nowrap">{monthName(m.month)}</td><td className="px-4 py-2 text-right whitespace-nowrap">{taka(m.sales)}</td><td className="px-4 py-2 text-right whitespace-nowrap">{taka(m.cost)}</td><td className={cx('px-4 py-2 text-right font-semibold whitespace-nowrap', m.net < 0 && 'text-bad')}>{taka(m.net)}</td>
              <td aria-hidden className="px-4 max-sm:hidden"><span className="grid grid-cols-2"><span className="flex h-3.5 justify-end border-r border-soft">{m.net < 0 && <span className="rounded-l bg-bad" style={{ width: `${(-m.net / most) * 100}%` }} />}</span><span className="flex h-3.5">{m.net > 0 && <span className="rounded-r bg-brand" style={{ width: `${(m.net / most) * 100}%` }} />}</span></span></td></tr>)}</tbody></table></div>
          <p className="mt-2 max-w-2xl text-sm text-soft">{tr('প্যাকেজ, মেম্বারশিপ, গিফট কার্ড ও অগ্রিমের টাকা সেবা দেওয়ার আগে আয়ে ধরা হয় না। বেতন ধরা হয় স্লিপ অনুমোদন হলে।', 'Packages, memberships, gift cards and advances count only when the service is given. Wages count when a slip is approved.')}</p>
        </Part>
      </>
    )
  }}</Loaded>
}

function Standing({ has, owes }: PnL['standing']) {
  const word = (k: string) => ({ receivable: tr('কাস্টমারের বকেয়া', 'Dues of customers'), stock: tr('স্টকের মাল (কেনা দামে)', 'Stock at cost'), staff_advances: tr('কর্মচারীর নেওয়া অগ্রিম', 'Advances to staff'), payables: tr('সাপ্লায়ার পাবেন', 'Suppliers'), advances: tr('কাস্টমারের অগ্রিম জমা', 'Advances of customers'), passes: tr('প্যাকেজের বাকি সেবা', 'Packages'), memberships: tr('মেম্বারশিপের বাকি মেয়াদ', 'Memberships'), gifts: tr('গিফট কার্ড', 'Gift cards'), rental_deposits: tr('ভাড়ার জামানত', 'Rental deposits'), wages_payable: tr('বেতন বাকি', 'Wages'), tips_payable: tr('টিপস বাকি', 'Tips'), vat_payable: tr('জমা দিতে হবে এমন VAT', 'VAT'), partners: tr('অংশীদাররা পাবেন', 'Partners') } as Record<string, string>)[k] ?? methodWord(k as Method)
  const list = (rows: Record<string, number>) => <Rows>{Object.entries(rows).map(([k, n]) => <Row key={k} label={word(k)} tone={n < 0 ? 'bad' : undefined}>{taka(n)}</Row>)}<Row strong label={tr('মোট', 'Together')}>{taka(Object.values(rows).reduce((a, b) => a + b, 0))}</Row></Rows>
  return <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2"><Part title={tr('পার্লারের যা আছে', 'What the salon has')}>{list(has)}</Part><Part title={tr('অন্যরা যা পাবেন', 'What it owes')}>{list(owes)}</Part><p className="max-w-2xl text-sm text-soft desk:col-span-2">{tr('এই মুহূর্তের হিসাব। চেয়ার, আয়না বা সাজসজ্জার দাম এখানে ধরা হয়নি।', 'As it stands now. Chairs, mirrors and furnishing are not counted.')}</p></div>
}

function By({ query }: { query: { from: string; to: string } }) {
  const boot = useBoot()
  const [what, setWhat] = useState<What>('service')
  const q = useQuery({ queryKey: ['profit-by', what, query], queryFn: () => get<{ rows: Line[] }>('profit/by', { what, ...query }) })
  const options = [['service', tr('সার্ভিস', 'Service')], ['member', tr('স্টাফ', 'Staff')], ['product', tr('পণ্য', 'Product')], ['place', tr('চেয়ার ও রুম', 'Chair and room')], ...(boot.branches.length > 1 ? [['branch', tr('শাখা', 'Branch')]] : [])] as [What, string][]
  return (
    <>
      <div className="mb-4"><Choice wrap small label={tr('কী অনুযায়ী', 'By what')} value={what} onChange={setWhat} options={options.map(([value, label]) => ({ value, label }))} /></div>
      <Loaded query={q}>{({ rows }) => rows.length ? (
        <div className="overflow-x-auto border-y border-line bg-white"><table className="w-full"><thead><tr className="border-b border-line text-sm whitespace-nowrap text-soft">{[options.find(([k]) => k === what)![1], tr('কতবার', 'Times'), tr('বিক্রি', 'Sales'), what === 'product' ? tr('কেনা দাম', 'Cost') : tr('মালের খরচ', 'Materials'), tr('কমিশন', 'Commission'), tr('লাভ', 'Profit')].map((h, n) => <th key={h} className={cx('px-4 py-2 font-medium', n ? 'text-right' : 'text-left')}>{h}</th>)}</tr></thead>
          <tbody className="divide-y divide-line">{rows.map((r) => <tr key={r.id}><td className="min-w-40 px-4 py-2 font-medium">{r.name}</td>{[num(r.count), taka(r.sale), taka(r.cost), taka(r.commission)].map((v, n) => <td key={n} className="px-4 py-2 text-right whitespace-nowrap">{v}</td>)}<td className={cx('px-4 py-2 text-right font-semibold whitespace-nowrap', r.profit < 0 && 'text-bad')}>{taka(r.profit)}</td></tr>)}</tbody></table></div>
      ) : <Empty title={tr('এই সময়ে কোনো বিক্রি নেই', 'No sales in this time')} />}</Loaded>
      <p className="mt-3 max-w-2xl text-sm text-soft">{tr('বিক্রি থেকে মালের খরচ ও কমিশন বাদ দিয়ে। দোকান ভাড়া, বিদ্যুৎ ও বাঁধা বেতন এখানে ভাগ করা হয়নি, কারণ কার ভাগে কত তা অনুমান করতে হতো।', 'Sales less materials and commission. Rent, electricity and fixed salaries are not shared out, since that would be a guess.')}</p>
    </>
  )
}

// ---------------------------------------------------------------- partners

interface Partner { id: number; name: string; phone: string | null; share: number; is_active: boolean; in: number; out: number; profit: number; balance: number }
interface Move { id: number; partner_id: number; kind: 'in' | 'out' | 'share'; method: Method | null; amount: number; note: string | null; undoes: number | null; day: string; undone: boolean }
interface Book { partners: Partner[]; moves: Move[]; shares: { id: number; month: string; profit: number }[]; last: { month: string; profit: number; shared: boolean } }
function Partners() {
  const refresh = useRefresh()
  const [edit, setEdit] = useState<Partner | 'new' | null>(null)
  const [money, setMoney] = useState<{ who: Partner; kind: 'in' | 'out' } | null>(null)
  const [undo, setUndo] = useState<Move | null>(null)
  const [share, setShare] = useState<'do' | Book['shares'][number] | null>(null)
  const query = useQuery({ queryKey: ['partners'], queryFn: () => get<Book>('partners') })
  return (
    <Loaded query={query}>{({ partners, moves, shares, last }) => {
      const total = partners.filter((p) => p.is_active).reduce((n, p) => n + p.share, 0)
      return (
        <>
          <Part title={tr('অংশীদার', 'Partners')} extra={<Button small look="main" icon={Plus} onClick={() => setEdit('new')}>{tr('অংশীদার যোগ', 'Add a partner')}</Button>}>
            {partners.length ? <ul className="divide-y divide-line border-y border-line bg-white">{partners.map((p) => (
              <li key={p.id} className={cx('px-4 py-3', !p.is_active && 'text-soft')}>
                <div className="flex flex-wrap items-start justify-between gap-3"><div className="leading-snug"><p className="text-lg font-semibold">{p.name} <span className="text-base font-normal text-accent">{percent(p.share)}</span></p><p className="text-sm text-soft">{[phone(p.phone), tr(`দিয়েছেন ${taka(p.in)}`, `Put in ${taka(p.in)}`), tr(`তুলেছেন ${taka(p.out)}`, `Took out ${taka(p.out)}`), tr(`লাভের ভাগ ${taka(p.profit)}`, `Share of profit ${taka(p.profit)}`)].filter(Boolean).join(' · ')}</p></div><p className="sm:text-right"><span className="block text-sm text-soft">{tr('পাবেন', 'Is owed')}</span><span className={cx('text-lg font-bold', p.balance < 0 && 'text-bad')}>{taka(p.balance)}</span></p></div>
                <div className="mt-2 flex flex-wrap gap-2">{p.is_active && <><Button small onClick={() => setMoney({ who: p, kind: 'in' })}>{tr('টাকা দিলেন', 'Puts money in')}</Button><Button small onClick={() => setMoney({ who: p, kind: 'out' })}>{tr('টাকা তুললেন', 'Takes money out')}</Button></>}<Button small look="quiet" icon={Pencil} onClick={() => setEdit(p)}>{tr('বদলান', 'Change')}</Button></div>
              </li>))}</ul> : <Empty title={tr('কোনো অংশীদার নেই', 'No partners')}>{tr('ব্যবসা একার হলে এই পাতা লাগবে না।', 'Not needed when the business is yours alone.')}</Empty>}
          </Part>
          {partners.length > 0 && <Part title={tr('লাভ ভাগ', 'Sharing the profit')}>
            <div className="flex flex-wrap items-center justify-between gap-3 border-y border-line bg-white px-4 py-3"><p className="leading-snug"><span className="font-semibold">{monthName(last.month)}</span><span className="block text-sm text-soft">{last.profit < 0 ? tr(`ক্ষতি ${taka(-last.profit)}`, `Loss ${taka(-last.profit)}`) : tr(`লাভ ${taka(last.profit)}`, `Profit ${taka(last.profit)}`)}</span></p>
              {last.shared ? <Tag tone="ok">{tr('ভাগ হয়েছে', 'Shared')}</Tag> : total !== 10000 ? <p className="text-sm text-wait">{tr(`সবার ভাগ মিলে এখন ${percent(total)}। ১০০% হলে ভাগ করা যাবে।`, `The shares add up to ${percent(total)}. They must be 100%.`)}</p> : <Button look="main" onClick={() => setShare('do')}>{tr('এই মাসের লাভ ভাগ করুন', 'Share this month')}</Button>}</div>
            {shares.length > 0 && <ul className="divide-y divide-line border-b border-line bg-white">{shares.map((s) => <li key={s.id} className="flex min-h-12 items-center justify-between gap-3 px-4"><span>{monthName(s.month)}</span><span className="flex items-center gap-3"><span className="font-semibold">{taka(s.profit)}</span><Button small look="quiet" onClick={() => setShare(s)}>{tr('ফিরিয়ে নিন', 'Take back')}</Button></span></li>)}</ul>}
          </Part>}
          {moves.length > 0 && <Part title={tr('টাকার লেনদেন', 'Money in and out')}><ul className="divide-y divide-line border-y border-line bg-white">{moves.map((m) => <li key={m.id} className={cx('flex items-start justify-between gap-3 px-4 py-2.5', (m.undone || !!m.undoes) && 'text-soft')}><span className="leading-snug"><span className="font-medium">{partners.find((p) => p.id === m.partner_id)?.name}</span>, {m.kind === 'in' ? tr('দিয়েছেন', 'put in') : m.kind === 'out' ? tr('তুলেছেন', 'took out') : tr('লাভের ভাগ', 'share of the profit')}<span className="block text-sm text-soft">{[date(m.day, true), m.method && methodWord(m.method), m.note, m.undone && tr('ফিরিয়ে নেওয়া', 'taken back'), m.undoes && tr('ভুল সংশোধন', 'correction')].filter(Boolean).join(' · ')}</span></span><span className="shrink-0 text-right"><span className={cx('font-semibold', m.undone && 'line-through')}>{taka(m.amount)}</span>{m.kind !== 'share' && !m.undone && !m.undoes && <button type="button" onClick={() => setUndo(m)} className="block min-h-8 w-full text-right text-sm text-brand underline underline-offset-2">{tr('ভুল হয়েছে', 'Mistake')}</button>}</span></li>)}</ul></Part>}
          {edit && <PartnerEdit old={edit === 'new' ? undefined : edit} left={10000 - total + (edit !== 'new' && edit.is_active ? edit.share : 0)} onClose={() => setEdit(null)} />}
          {money && <PaySheet out={money.kind === 'out'} title={money.kind === 'in' ? tr(`${money.who.name} টাকা দিলেন`, `${money.who.name} puts money in`) : tr(`${money.who.name} টাকা তুললেন`, `${money.who.name} takes money out`)} start={null} note={tr('নোট', 'Note')} hint={tr('এটি আয় বা খরচ নয়, শুধু তাঁর হিসাবে লেখা হবে।', 'Neither income nor cost; it only goes on their account.')} onPay={async ({ trx, note, ...b }) => { await post(`partners/${money.who.id}/money`, { ...b, kind: money.kind, note: [trx, note].filter(Boolean).join(', ') || null }); await refresh() }} onClose={() => setMoney(null)} />}
          {undo && <Ask title={tr('লেনদেনটি ফিরিয়ে নেবেন?', 'Take it back?')} text={taka(Math.abs(undo.amount))} reason={tr('কারণ', 'Reason')} yes={tr('ফিরিয়ে নিন', 'Take it back')} danger onYes={async (reason) => { await post(`partner-moves/${undo.id}/undo`, { reason }); await refresh() }} onClose={() => setUndo(null)} />}
          {share === 'do' && <Ask title={tr(`${monthName(last.month)}-এর লাভ ভাগ`, `Share the profit of ${monthName(last.month)}`)} yes={tr('ভাগ করুন', 'Share it')} text={tr('প্রত্যেকের হিসাবে তাঁর ভাগ যোগ হবে। টাকা হাতে দেবেন আলাদা করে। ভাগের পরে ঐ মাসের খরচ লিখলে আগে ভাগ ফিরিয়ে নিয়ে আবার করুন।', 'Each share goes on their account; paying it out is separate. If an expense of that month comes later, take the sharing back and do it again.')} onYes={async () => { await post('profit-shares', { month: last.month }); await refresh() }} onClose={() => setShare(null)}><Rows>{partners.filter((p) => p.is_active && p.share).map((p) => <Row key={p.id} label={`${p.name}, ${percent(p.share)}`}>{taka(Math.trunc((last.profit * p.share) / 10000))}</Row>)}</Rows></Ask>}
          {share && share !== 'do' && <Ask title={tr(`${monthName(share.month)}-এর ভাগ ফিরিয়ে নেবেন?`, `Take back the sharing of ${monthName(share.month)}?`)} reason={tr('কারণ', 'Reason')} yes={tr('ফিরিয়ে নিন', 'Take it back')} danger onYes={async (reason) => { await post(`profit-shares/${share.id}/undo`, { reason }); await refresh() }} onClose={() => setShare(null)} />}
        </>
      )
    }}</Loaded>
  )
}
function PartnerEdit({ old, left, onClose }: { old?: Partner; left: number; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ name: old?.name ?? '', phone: old?.phone ?? '', share: (old?.share ?? Math.max(0, left)) as number | null, is_active: old?.is_active ?? true })
  const over = r.is_active && (r.share ?? 0) > left
  const bad = !!r.phone.trim() && !cleanPhone(r.phone)
  return (
    <Sheet side={false} title={old ? old.name : tr('অংশীদার যোগ', 'Add a partner')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.name.trim() || r.share === null || over || bad} onClick={() => work(async () => { const body = { ...r, name: r.name.trim(), phone: r.phone.trim() || null }; await (old ? put(`partners/${old.id}`, body) : post('partners', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={r.name} maxLength={120} onChange={(e) => setR({ ...r, name: e.target.value })} /></Field>
        <Field label={tr('মোবাইল', 'Mobile')} error={bad && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')}><Input inputMode="tel" value={r.phone} maxLength={20} onChange={(e) => setR({ ...r, phone: e.target.value })} /></Field>
        <Field label={tr('লাভের ভাগ', 'Share of the profit')} error={over && tr(`সর্বোচ্চ ${percent(left)} দেওয়া যাবে।`, `At most ${percent(left)}.`)}><Money sign="%" value={r.share} onChange={(share) => setR({ ...r, share })} /></Field>
        {old && <Check checked={r.is_active} onChange={(is_active) => setR({ ...r, is_active })}>{tr('এখনো অংশীদার', 'Still a partner')}</Check>}
      </div>
    </Sheet>
  )
}
