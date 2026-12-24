import { useQuery } from '@tanstack/react-query'
import { Banknote, Gift, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router'
import { get, post, uuid } from '../lib/api'
import { isOwner, useBoot, useRefresh } from '../lib/boot'
import { addMonths, date, monthName, num, percent, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { PayFacts, PayParts, PaySlip, StaffPay } from '../lib/types'
import { methodWord } from '../lib/words'
import { PaySheet } from '../parts/Pay'
import { PayRows, SlipPrint } from '../parts/PaySlip'
import { Bar, Body } from '../parts/Shell'
import { Ask, Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Stepper, Tabs, Tag, useToast, useWork } from '../parts/ui'

const thisMonth = () => today().slice(0, 7)

// ---------------------------------------------------------------- everybody

interface Line extends PayParts { member_id: number; name: string; owed: number; slip: { id: number; number: number; due: number } | null }

export function PayList() {
  const [query, setQuery] = useSearchParams()
  const tab = query.get('tab') ?? 'month'
  return (
    <>
      <Bar title={tr('বেতন ও কমিশন', 'Wages and commission')} />
      <Tabs label={tr('বেতনের ভাগ', 'Parts of the wages')} value={tab} onChange={(t) => setQuery({ tab: t }, { replace: true })} tabs={[['month', tr('মাসের বেতন', 'Wages of a month')], ['rates', tr('কমিশনের হার', 'Commission rates')], ['targets', tr('টার্গেট', 'Targets')]]} />
      <Body>{tab === 'rates' ? <Rates /> : tab === 'targets' ? <Targets /> : <Month />}</Body>
    </>
  )
}

function Month() {
  const [query, setQuery] = useSearchParams()
  const month = query.get('month') ?? thisMonth()
  const [bonus, setBonus] = useState(false)
  const list = useQuery({ queryKey: ['pay', month], queryFn: () => get<{ rows: Line[] }>('pay', { month }) })
  return (
    <>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><Stepper name={monthName(month)} last={month >= thisMonth()} onStep={(by) => setQuery({ month: addMonths(month, by) }, { replace: true })} /><Button icon={Gift} onClick={() => setBonus(true)}>{tr('উৎসব বোনাস দিন', 'Give a festival bonus')}</Button></div>
      <Loaded query={list}>{({ rows }) => {
        if (!rows.length) return <Empty title={tr('এখনো কোনো কর্মচারী যোগ করা হয়নি', 'No staff yet')}><Link to="/people" className="font-semibold text-brand underline">{tr('কর্মচারী যোগ করুন', 'Add staff')}</Link></Empty>
        const left = rows.reduce((n, r) => n + (r.slip ? r.slip.due : r.net), 0)
        return (
          <>
            <ul className="divide-y divide-line border-y border-rule bg-white">{rows.map((r) => (
              <li key={r.member_id}><Link to={`/pay/${r.member_id}?month=${month}`} className="grid min-h-16 grid-cols-[minmax(0,1fr)_auto] items-center gap-3 px-4 py-2 hover:bg-wash">
                <span className="leading-snug"><span className="font-semibold">{r.name}</span><span className="block text-sm text-soft">{[r.salary > 0 && tr(`বেতন ${taka(r.salary)}`, `Salary ${taka(r.salary)}`), r.commission !== 0 && tr(`কমিশন ${taka(r.commission)}`, `commission ${taka(r.commission)}`), r.target > 0 && tr(`টার্গেট ${taka(r.target)}`, `target ${taka(r.target)}`), r.tips !== 0 && tr(`টিপস ${taka(r.tips)}`, `tips ${taka(r.tips)}`), r.advance > 0 && tr(`অগ্রিম −${taka(r.advance)}`, `advance −${taka(r.advance)}`)].filter(Boolean).join(', ') || tr('বেতন এখনো ঠিক করা হয়নি', 'No salary set yet')}</span></span>
                <span className="text-right"><span className="block text-lg font-semibold">{taka(r.net)}</span>{!r.slip ? <span className="text-sm text-soft">{month === thisMonth() ? tr('মাস চলছে', 'Month is running') : <span className="text-wait">{tr('অনুমোদন বাকি', 'To approve')}</span>}</span> : r.slip.due > 0 ? <Tag tone="wait">{tr(`বাকি ${taka(r.slip.due)}`, `Left ${taka(r.slip.due)}`)}</Tag> : <Tag tone="ok">{tr('দেওয়া হয়েছে', 'Paid')}</Tag>}</span>
              </Link></li>
            ))}</ul>
            <Rows className="border-t-0"><Row strong label={tr('দিতে বাকি', 'Still to pay')}>{taka(left)}</Row></Rows>
            {month === thisMonth() && <p className="mt-2 text-sm text-soft">{tr('চলতি মাসে পুরো মাসের বেতন ও আজ পর্যন্ত কমিশন ধরা আছে।', 'The running month counts the whole salary and the commission until today.')}</p>}
          </>
        )
      }}</Loaded>
      {bonus && list.data && <Bonus month={month} rows={list.data.rows} onClose={() => setBonus(false)} />}
    </>
  )
}

function Bonus({ month, rows, onClose }: { month: string; rows: Line[]; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const able = rows.filter((r) => isOwner(boot) || r.member_id !== boot.me.id)
  const [by, setBy] = useState<'percent' | 'amount'>('percent')
  const [n, setN] = useState<number | null>(5000)
  const [reason, setReason] = useState(tr('ঈদ বোনাস', 'Eid bonus'))
  const [people, setPeople] = useState(able.filter((r) => r.salary > 0).map((r) => r.member_id))
  return (
    <Sheet title={tr(`উৎসব বোনাস, ${monthName(month)}`, `Festival bonus, ${monthName(month)}`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!n || !people.length || reason.trim().length < 2} onClick={() => work(async () => { const { given } = await post<{ given: number }>('pay/bonus', { uuid: key, month, reason: reason.trim(), [by]: n, member_ids: people }); await refresh(); say(tr(`${num(given)} জনের বোনাস যোগ হয়েছে।`, `A bonus was added for ${given} people.`)); onClose() })}>{tr(`${num(people.length)} জনকে দিন`, `Give it to ${people.length}`)}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কিসের বোনাস', 'What for')}><Input value={reason} maxLength={160} onChange={(e) => setReason(e.target.value)} /></Field>
        <Choice small label={tr('হিসাব', 'How')} value={by} onChange={(v) => { setBy(v); setN(null) }} options={[{ value: 'percent', label: tr('বেতনের শতাংশ', 'Percent of the salary') }, { value: 'amount', label: tr('সবার সমান টাকা', 'The same for all') }]} />
        <Field label={by === 'percent' ? tr('বেতনের কত শতাংশ', 'Percent of the salary') : tr('জনপ্রতি টাকা', 'For each')}><Money sign={by === 'percent' ? '%' : '৳'} value={n} onChange={setN} /></Field>
        <div className="divide-y divide-line border-y border-line bg-white px-3">{able.map((r) => <Check key={r.member_id} checked={people.includes(r.member_id)} onChange={(on) => setPeople(on ? [...people, r.member_id] : people.filter((x) => x !== r.member_id))}>{r.name}</Check>)}</div>
        <p className="text-sm text-soft">{tr('বোনাস এই মাসের স্লিপে যোগ হবে। মাসের স্লিপ আগেই অনুমোদন হয়ে থাকলে পরের স্লিপে যাবে।', 'The bonus goes on the slip of this month, or on the next one when this month is approved already.')}</p>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- one person

interface Term { id: number; starts_on: string; salary: number; overtime: number; board: number; cut_absent: boolean }
interface Entry { id: number; kind: 'bonus' | 'extra' | 'cut'; amount: number; reason: string; undone: boolean }
interface Earned { id: number; kind: string; bill_id: number; number: number; day: string; name: string; base: number; percent: number | null; flat: number | null; amount: number }
interface Person { month: string; name: string; role: string; figure: (PayParts & { facts: PayFacts; owed: number }) | null; slip: PaySlip | null; owed: number; tips: number; terms: Term[]; entries: Entry[]; payments: StaffPay[]; commission: Earned[]; slips: { month: string; net: number; due: number }[] }

export function PayMember() {
  const { id } = useParams()
  const boot = useBoot()
  const [query, setQuery] = useSearchParams()
  const month = query.get('month') ?? thisMonth()
  const refresh = useRefresh()
  const [ask, setAsk] = useState<'terms' | 'entry' | 'advance' | 'back' | 'tips' | 'approve' | 'pay' | 'void' | null>(null)
  const [undo, setUndo] = useState<StaffPay | null>(null)
  const [drop, setDrop] = useState<Entry | null>(null)
  const page = useQuery({ queryKey: ['pay', month, id], queryFn: () => get<Person>(`pay/${id}`, { month }) })
  const mine = +id! === boot.me.id && !isOwner(boot)
  const close = () => setAsk(null)
  const send = async (path: string, body: object) => { await post(path, body); await refresh() }
  const payName = (k: StaffPay['kind'], amount: number) => ({ advance: amount < 0 ? tr('অগ্রিম ফেরত', 'Advance given back') : tr('অগ্রিম', 'Advance'), tips: tr('টিপস', 'Tips'), salary: tr('বেতন', 'Wages') })[k]
  return (
    <>
      <Bar title={page.data?.name ?? tr('বেতন', 'Wages')} back={`/pay?month=${month}`} />
      <Body>
        <div className="mb-4"><Stepper name={monthName(month)} last={month >= thisMonth()} onStep={(by) => setQuery({ month: addMonths(month, by) }, { replace: true })} /></div>
        <Loaded query={page}>{(p) => {
          const now = p.slip ?? p.figure!
          const f = now.facts
          const term = p.terms.find((t) => t.starts_on <= today())
          return (
            <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_390px]">
              <div className="min-w-0">
                <Part title={p.slip ? tr(`স্লিপ নং ${num(p.slip.number)}`, `Slip no. ${p.slip.number}`) : tr('এ মাসের হিসাব', 'This month')} extra={p.slip ? (p.slip.due > 0 ? <Tag tone="wait">{tr(`বাকি ${taka(p.slip.due)}`, `Left ${taka(p.slip.due)}`)}</Tag> : <Tag tone="ok">{tr('দেওয়া হয়েছে', 'Paid')}</Tag>) : <Tag tone="plain">{tr('অনুমোদন হয়নি', 'Not approved')}</Tag>}>
                  <PayRows pay={now} facts={f} />
                  {!p.slip && <ul className="mt-2 space-y-1 text-sm text-wait">
                    {f.unmarked > 0 && <li>{tr(`${num(f.unmarked)} দিনের হাজিরা লেখা হয়নি। এগুলোর জন্য বেতন কাটা হয়নি।`, `${f.unmarked} days have no attendance. Nothing was taken off for them.`)}</li>}
                    {f.undecided > 0 && <li>{tr(`${num(f.undecided)} দিন শিফটের পরে ছিলেন, ওভারটাইম ঠিক করা হয়নি।`, `On ${f.undecided} days they stayed after the shift and the overtime is not decided.`)} <Link to="/duty" className="font-semibold underline">{tr('হাজিরা দেখুন', 'See attendance')}</Link></li>}
                  </ul>}
                  {!mine && <div className="mt-4 flex flex-wrap gap-2">
                    {p.slip ? <>{p.slip.due > 0 && <Button look="main" icon={Banknote} onClick={() => setAsk('pay')}>{tr('বেতন দিন', 'Pay the wages')}</Button>}<SlipPrint slip={p.slip} name={p.name} /><Button look="danger" icon={Trash2} onClick={() => setAsk('void')}>{tr('স্লিপ বাতিল', 'Void the slip')}</Button></>
                      : <Button look="main" onClick={() => setAsk('approve')}>{tr('বেতন অনুমোদন করুন', 'Approve the wages')}</Button>}
                  </div>}
                  {mine && <p className="mt-3 text-sm text-soft">{tr('নিজের বেতন অনুমোদন করতে মালিককে বলুন।', 'Ask the owner to approve your own wages.')}</p>}
                </Part>
                <Part title={tr('বোনাস, বাড়তি ও কাটা', 'Bonus, extra and taken off')} extra={!mine && <Button small icon={Plus} onClick={() => setAsk('entry')}>{tr('যোগ করুন', 'Add')}</Button>}>
                  {p.entries.length ? <ul className="divide-y divide-line border-y border-line bg-white">{p.entries.map((e) => <li key={e.id} className={cx('flex min-h-12 items-center gap-3 px-4 py-1.5', e.undone && 'text-soft line-through')}><span className="grow leading-snug">{e.reason}<span className="block text-sm text-soft">{{ bonus: tr('বোনাস', 'Bonus'), extra: tr('বাড়তি', 'Extra'), cut: tr('কাটা', 'Taken off') }[e.kind]}</span></span><span className={cx('font-medium', e.kind === 'cut' && 'text-bad')}>{taka(e.kind === 'cut' ? -e.amount : e.amount)}</span>{!e.undone && !mine && <Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Take back')} onClick={() => setDrop(e)} />}</li>)}</ul> : <p className="text-soft">{tr('এ মাসে কিছু নেই।', 'Nothing this month.')}</p>}
                </Part>
                <Part title={tr('কমিশন কোন কাজে', 'Where the commission comes from')}>
                  {p.commission.length ? <ul className="divide-y divide-line border-y border-line bg-white">{p.commission.map((l) => <li key={l.id}><Link to={`/bills/${l.bill_id}`} className="flex items-center justify-between gap-3 px-4 py-2 leading-snug hover:bg-wash"><span className="min-w-0"><span className="font-medium">{l.name}</span><span className="block text-sm text-soft">{date(l.day)}, {tr(`বিল ${num(l.number)}`, `bill ${l.number}`)}{l.kind !== 'bill' && `, ${{ refund: tr('ফেরত', 'refund'), void: tr('বাতিল', 'void'), rate: tr('হার বদলেছে', 'new rate'), redo: tr('আবার করা কাজ', 'done again') }[l.kind]}`}</span></span><span className="text-right"><span className={cx('font-medium', l.amount < 0 && 'text-bad')}>{taka(l.amount)}</span><span className="block text-sm whitespace-nowrap text-soft">{l.percent !== null ? tr(`${taka(l.base)}-এর ${percent(l.percent)}`, `${percent(l.percent)} of ${taka(l.base)}`) : l.flat !== null ? tr(`প্রতিটি ${taka(l.flat)}`, `${taka(l.flat)} each`) : l.kind === 'bill' ? tr('হার নেই', 'no rate') : ''}</span></span></Link></li>)}</ul> : <p className="text-soft">{tr('এ মাসে কমিশনের কাজ নেই।', 'No commission this month.')} <Link to="/pay?tab=rates" className="font-semibold text-brand underline">{tr('কমিশনের হার দেখুন', 'See the rates')}</Link></p>}
                </Part>
              </div>
              <div className="min-w-0">
                <Part title={tr('অগ্রিম ও টিপস', 'Advance and tips')}>
                  <Rows><Row label={tr('অগ্রিম নেওয়া আছে', 'Advance taken')}>{taka(p.owed)}</Row><Row label={tr('টিপস জমা আছে', 'Tips kept for them')}>{taka(p.tips)}</Row></Rows>
                  {!mine && <div className="mt-3 flex flex-wrap gap-2"><Button small onClick={() => setAsk('advance')}>{tr('অগ্রিম দিন', 'Give an advance')}</Button>{p.owed > 0 && <Button small onClick={() => setAsk('back')}>{tr('অগ্রিম ফেরত নিন', 'Take it back')}</Button>}{p.tips > 0 && <Button small onClick={() => setAsk('tips')}>{tr('টিপস দিয়ে দিন', 'Hand over the tips')}</Button>}</div>}
                </Part>
                <Part title={tr('বেতন ও শর্ত', 'Salary and terms')} extra={!mine && <Button small onClick={() => setAsk('terms')}>{term ? tr('বদলান', 'Change') : tr('বেতন ঠিক করুন', 'Set the salary')}</Button>}>
                  {term ? <Rows><Row label={tr('মাসিক বেতন', 'Monthly salary')}>{taka(term.salary)}</Row><Row label={tr('ওভারটাইম, ঘণ্টায়', 'Overtime, an hour')}>{term.overtime ? taka(term.overtime) : tr('নেই', 'None')}</Row><Row label={tr('থাকা-খাওয়া, মাসে', 'Food and lodging, a month')}>{term.board > 0 ? tr(`${taka(term.board)} ভাতা`, `${taka(term.board)} paid`) : term.board < 0 ? tr(`${taka(-term.board)} কাটা হয়`, `${taka(-term.board)} taken off`) : tr('নেই', 'None')}</Row><Row label={tr('অনুপস্থিত থাকলে', 'When absent')}>{term.cut_absent ? tr('বেতন কাটা হয়', 'Taken off') : tr('কাটা হয় না', 'Not taken off')}</Row></Rows> : <p className="text-soft">{tr('শুধু কমিশনে কাজ করলে বেতন না দিলেও চলবে।', 'Without a salary they are paid by commission only.')}</p>}
                  {p.terms.length > 1 && <details className="mt-2"><summary className="min-h-9 text-sm font-medium">{tr('আগের ও সামনের বেতন', 'Earlier and coming salaries')}</summary><Rows>{p.terms.map((t) => <Row key={t.id} label={tr(`${date(t.starts_on, true)} থেকে`, `from ${date(t.starts_on, true)}`)}>{taka(t.salary)}</Row>)}</Rows></details>}
                </Part>
                <Part title={tr('দেওয়া টাকা', 'Money given')}>
                  {p.payments.length ? <ul className="divide-y divide-line border-y border-line bg-white">{p.payments.map((x) => <li key={x.id} className={cx('flex min-h-12 items-center gap-2 px-4 py-1.5', (x.undone || !!x.undoes) && 'text-soft')}><span className="grow leading-snug">{x.undoes ? tr('ফিরিয়ে নেওয়া', 'Taken back') : payName(x.kind, x.amount)}<span className="block text-sm text-soft">{date(x.day)}, {methodWord(x.method)}{x.trx && ` ${x.trx}`}{x.note && ` · ${x.note}`}</span></span><span className={cx('font-medium', x.undone && 'line-through')}>{taka(x.amount)}</span>{!x.undone && !x.undoes && !mine && <Button look="quiet" small icon={Trash2} aria-label={tr('ফিরিয়ে নিন', 'Take back')} onClick={() => setUndo(x)} />}</li>)}</ul> : <p className="text-soft">{tr('এখনো কিছু দেওয়া হয়নি।', 'Nothing yet.')}</p>}
                </Part>
                {p.slips.length > 0 && <Part title={tr('আগের স্লিপ', 'Slips')}><Rows>{p.slips.map((s) => <Row key={s.month} label={<button type="button" className="font-medium text-brand underline underline-offset-2" onClick={() => setQuery({ month: s.month })}>{monthName(s.month)}</button>}>{taka(s.net)}{s.due > 0 && <span className="ml-2 text-sm text-wait">{tr(`বাকি ${taka(s.due)}`, `left ${taka(s.due)}`)}</span>}</Row>)}</Rows></Part>}
              </div>
              {ask === 'terms' && <Terms id={+id!} old={term} onClose={close} />}
              {ask === 'entry' && <EntryAdd id={+id!} month={month} onClose={close} />}
              {ask === 'approve' && <Approve id={+id!} month={month} figure={p.figure!} onClose={close} />}
              {ask === 'advance' && <PaySheet out title={tr('অগ্রিম দিন', 'Give an advance')} hint={tr('বেতনের স্লিপ থেকে নিজে থেকেই কাটা হবে, কত কাটবে তা তখন কমানো যাবে।', 'It is taken off the next slip; how much can be lowered then.')} note={tr('কেন (না দিলেও চলে)', 'What for (optional)')} start={null} onPay={(b) => send(`pay/${id}/advance`, b)} onClose={close} />}
              {ask === 'back' && <PaySheet title={tr('অগ্রিম ফেরত নিন', 'Take the advance back')} start={p.owed} most={p.owed} onPay={(b) => send(`pay/${id}/advance`, { ...b, back: true })} onClose={close} />}
              {ask === 'tips' && <PaySheet out title={tr('টিপস দিয়ে দিন', 'Hand over the tips')} start={p.tips} most={p.tips} onPay={(b) => send(`pay/${id}/tips`, b)} onClose={close} />}
              {ask === 'pay' && p.slip && <PaySheet out title={tr('বেতন দিন', 'Pay the wages')} start={p.slip.due} most={p.slip.due} onPay={(b) => send(`pay/slips/${p.slip!.id}/pay`, b)} onClose={close} />}
              {ask === 'void' && p.slip && <Ask title={tr('স্লিপ বাতিল', 'Void the slip')} text={tr('স্লিপটি বাতিল হলে মাসটি আবার হিসাব করে অনুমোদন করা যাবে। টাকা দেওয়া হয়ে থাকলে আগে সেটি ফিরিয়ে নিন।', 'After that the month can be worked out and approved again. Take back payments on it first.')} reason={tr('কারণ', 'Reason')} danger yes={tr('বাতিল করুন', 'Void it')} onYes={(reason) => send(`pay/slips/${p.slip!.id}/void`, { reason })} onClose={close} />}
              {undo && <Ask title={tr('পেমেন্ট ফিরিয়ে নিন', 'Take the payment back')} text={tr(`${payName(undo.kind, undo.amount)} ${taka(undo.amount)}, ${date(undo.day)}। হিসাব থেকে উল্টে যাবে, দুটি লেখাই থাকবে।`, `${payName(undo.kind, undo.amount)} ${taka(undo.amount)}, ${date(undo.day)}. It is reversed; both rows stay.`)} reason={tr('কারণ', 'Reason')} danger yes={tr('ফিরিয়ে নিন', 'Take it back')} onYes={(reason) => send(`pay/payments/${undo.id}/undo`, { reason })} onClose={() => setUndo(null)} />}
              {drop && <Ask title={tr('বাদ দেবেন?', 'Take it back?')} text={`${drop.reason}, ${taka(drop.amount)}`} danger yes={tr('বাদ দিন', 'Take back')} onYes={() => send(`pay/entries/${drop.id}/undo`, {})} onClose={() => setDrop(null)} />}
            </div>
          )
        }}</Loaded>
      </Body>
    </>
  )
}

function Terms({ id, old, onClose }: { id: number; old?: Term; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [t, setT] = useState({ starts_on: `${thisMonth()}-01`, salary: old?.salary ?? (null as number | null), overtime: old?.overtime || (null as number | null), board: Math.abs(old?.board ?? 0) || (null as number | null), way: (old?.board ?? 0) < 0 ? 'cut' as const : 'give' as 'cut' | 'give', cut_absent: old?.cut_absent ?? true })
  const set = (c: Partial<typeof t>) => setT((x) => ({ ...x, ...c }))
  return (
    <Sheet title={tr('বেতন ও শর্ত', 'Salary and terms')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={t.salary === null || !t.starts_on} onClick={() => work(async () => { await post(`pay/${id}/terms`, { starts_on: t.starts_on, salary: t.salary, overtime: t.overtime ?? 0, board: (t.way === 'cut' ? -1 : 1) * (t.board ?? 0), cut_absent: t.cut_absent }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কবে থেকে', 'From')} hint={tr('মাসের মাঝখান থেকে হলে দুই হারের বেতন দিন ধরে ভাগ হবে।', 'In the middle of a month both salaries count by the day.')}><Input type="date" value={t.starts_on} onChange={(e) => set({ starts_on: e.target.value })} /></Field>
        <Field label={tr('মাসিক বেতন', 'Monthly salary')} hint={tr('চাকরি শেষ হলে সেই তারিখ থেকে ০ লিখুন।', 'When somebody leaves, enter 0 from that day.')}><Money value={t.salary} onChange={(salary) => set({ salary })} /></Field>
        <Field label={tr('ওভারটাইম, প্রতি ঘণ্টা', 'Overtime, an hour')}><Money value={t.overtime} onChange={(overtime) => set({ overtime })} /></Field>
        <Field label={tr('থাকা-খাওয়া, প্রতি মাস', 'Food and lodging, a month')}><Money value={t.board} onChange={(board) => set({ board })} /></Field>
        {!!t.board && <Choice small label={tr('থাকা-খাওয়া', 'Food and lodging')} value={t.way} onChange={(way) => set({ way })} options={[{ value: 'give', label: tr('ভাতা হিসেবে দেন', 'Paid to them') }, { value: 'cut', label: tr('বেতন থেকে কাটেন', 'Taken off') }]} />}
        <Check checked={t.cut_absent} onChange={(cut_absent) => set({ cut_absent })} hint={tr('এক দিনের জন্য মাসিক বেতনের ৩০ ভাগের ১ ভাগ।', 'A thirtieth of the monthly salary for a day.')}>{tr('অনুপস্থিত থাকলে বেতন কাটুন', 'Take off days of absence')}</Check>
      </div>
    </Sheet>
  )
}

function EntryAdd({ id, month, onClose }: { id: number; month: string; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [e, setE] = useState({ kind: 'bonus' as Entry['kind'], amount: null as number | null, reason: '' })
  return (
    <Sheet side={false} title={monthName(month)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!e.amount || e.reason.trim().length < 2} onClick={() => work(async () => { await post(`pay/${id}/entries`, { uuid: key, month, kind: e.kind, amount: e.amount, reason: e.reason.trim() }); await refresh(); onClose() })}>{tr('যোগ করুন', 'Add')}</Button>}>
      <div className="space-y-4">
        <Choice small label={tr('কী', 'What')} value={e.kind} onChange={(kind) => setE({ ...e, kind })} options={[{ value: 'bonus', label: tr('বোনাস', 'Bonus') }, { value: 'extra', label: tr('বাড়তি', 'Extra') }, { value: 'cut', label: tr('কাটা', 'Take off') }]} />
        <Field label={tr('টাকা', 'Amount')}><Money value={e.amount} onChange={(amount) => setE({ ...e, amount })} /></Field>
        <Field label={tr('কারণ', 'Reason')} hint={tr('কর্মচারী নিজের স্লিপেও মোট টাকাটি দেখবেন।', 'They see the sum on their own slip as well.')}><Input value={e.reason} maxLength={160} onChange={(x) => setE({ ...e, reason: x.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

function Approve({ id, month, figure: f, onClose }: { id: number; month: string; figure: PayParts & { facts: PayFacts; owed: number }; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [advance, setAdvance] = useState<number | null>(f.advance)
  const gross = f.net + f.advance
  const most = Math.min(f.owed, gross)
  const early = month === thisMonth()
  return (
    <Sheet side={false} title={tr(`${monthName(month)}-এর বেতন`, `Wages of ${monthName(month)}`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={(advance ?? 0) > most} onClick={() => work(async () => { await post(`pay/${id}/slip`, { uuid: key, month, advance: advance ?? 0 }); await refresh(); onClose() })}>{tr(`${taka(gross - (advance ?? 0))} অনুমোদন করুন`, `Approve ${taka(gross - (advance ?? 0))}`)}</Button>}>
      <div className="space-y-4">
        <Rows><Row label={tr('অগ্রিম কাটার আগে', 'Before the advance')}>{taka(gross)}</Row>{f.owed > 0 && <Row label={tr('অগ্রিম নেওয়া আছে', 'Advance taken')}>{taka(f.owed)}</Row>}<Row strong label={tr('হাতে পাবেন', 'To be paid')}>{taka(gross - (advance ?? 0))}</Row></Rows>
        {f.owed > 0 && <Field label={tr('এই মাসে কত কাটবেন', 'How much to take off now')} hint={tr('বাকি অগ্রিম পরের মাসে থাকবে।', 'The rest stays for the next month.')} error={(advance ?? 0) > most && tr(`সর্বোচ্চ ${taka(most)}`, `At most ${taka(most)}`)}><Money value={advance} onChange={setAdvance} /></Field>}
        {early && <p className="bg-wait-wash px-3 py-2 text-sm text-wait">{tr('মাস এখনো শেষ হয়নি। এখন অনুমোদন করলে এরপরের কমিশন ও টিপস পরের মাসের স্লিপে যাবে, আর এরপরের অনুপস্থিতি এই মাসে কাটা হবে না।', 'The month is not over. After approving now, later commission and tips go on the next slip, and later days of absence are not taken off.')}</p>}
        <p className="text-sm text-soft">{tr('অনুমোদনের পর স্লিপ বদলানো যায় না, ভুল হলে বাতিল করে আবার করা যায়।', 'An approved slip cannot be changed; it can be voided and made again.')}</p>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- rates

interface Rate { id: number; member_id: number | null; kind: 'service' | 'product'; service_category_id: number | null; service_id: number | null; product_id: number | null; percent: number | null; flat: number | null; starts_on: string; state: 'now' | 'next' | 'past' }
interface Plan { id: number; member_id: number | null; slabs: { from: number; percent: number }[]; whole: boolean; starts_on: string }
const useRules = () => useQuery({ queryKey: ['pay-rules'], queryFn: () => get<{ rates: Rate[]; targets: Plan[]; commission_on: 'net' | 'gross' }>('pay/rules') })

function Rates() {
  const boot = useBoot()
  const query = useRules()
  const [open, setOpen] = useState<Partial<Rate> | null>(null)
  const what = (r: Rate) => {
    const service = boot.services.find((s) => s.id === r.service_id), category = boot.categories.find((c) => c.id === r.service_category_id)
    return service ? named(service) : category ? named(category) : r.product_id ? boot.products.find((p) => p.id === r.product_id)?.name ?? '' : r.kind === 'product' ? tr('সব পণ্য বিক্রি', 'All products') : tr('সব সার্ভিস', 'All services')
  }
  const how = (r: Rate) => (r.percent !== null ? percent(r.percent) : r.flat !== null ? tr(`প্রতিটি ${taka(r.flat)}`, `${taka(r.flat)} each`) : tr('আলাদা হার নেই', 'No own rate'))
  return (
    <Loaded query={query}>{({ rates, commission_on }) => {
      const now = rates.filter((r) => r.state === 'now' && (r.percent !== null || r.flat !== null))
      const people = [null, ...boot.members.filter((m) => now.some((r) => r.member_id === m.id)).map((m) => m.id)]
      const list = (rows: Rate[], who?: boolean) => <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => <li key={r.id}><button type="button" onClick={() => setOpen(r)} className="flex min-h-12 w-full items-center justify-between gap-3 px-4 py-1.5 text-left leading-snug hover:bg-wash"><span><span className="font-medium">{who && `${boot.members.find((m) => m.id === r.member_id)?.name ?? tr('সবাই', 'Everybody')}: `}{what(r)}</span><span className="block text-sm text-soft">{tr(`${date(r.starts_on, true)} থেকে`, `from ${date(r.starts_on, true)}`)}</span></span><span className="font-semibold whitespace-nowrap">{how(r)}</span></button></li>)}</ul>
      const next = rates.filter((r) => r.state === 'next'), past = rates.filter((r) => r.state === 'past')
      return (
        <>
          <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><p className="max-w-2xl text-soft">{commission_on === 'net' ? tr('কমিশন ছাড়ের পরের দামের ওপর।', 'Commission is taken of the price after the discount.') : tr('কমিশন ছাড়ের আগের দামের ওপর।', 'Commission is taken of the price before the discount.')} {isOwner(boot) && <Link to="/settings?tab=staff" className="font-medium text-brand underline underline-offset-2">{tr('বদলান', 'Change')}</Link>} {tr('একজনের নিজের হার সবার হারের আগে, আর নির্দিষ্ট সার্ভিসের হার ধরনের হারের আগে গোনা হয়।', 'A person\'s own rate goes before the one for everybody, and one for a service before one for its category.')}</p><Button look="main" icon={Plus} onClick={() => setOpen({})}>{tr('নতুন হার', 'New rate')}</Button></div>
          {now.length ? people.map((id) => { const rows = now.filter((r) => r.member_id === id); return rows.length > 0 && <Part key={id ?? 0} title={id === null ? tr('সবার জন্য', 'For everybody') : boot.members.find((m) => m.id === id)?.name}>{list(rows)}</Part> }) : <Empty title={tr('এখনো কোনো কমিশন নেই', 'No commission yet')}>{tr('যেমন: সব সার্ভিসে ২০%, পণ্য বিক্রিতে ৫%। চলতি মাসের শুরু থেকে দিলে আগের বিলগুলোর কমিশনও হিসাব হবে।', 'For example 20% of all services and 5% of products. Starting at the first of the month also counts the bills made since then.')}</Empty>}
          {next.length > 0 && <Part title={tr('সামনে থেকে কার্যকর', 'Coming')}>{list(next, true)}</Part>}
          {past.length > 0 && <details><summary className="min-h-11 font-medium">{tr(`আগের হার (${num(past.length)})`, `Earlier rates (${past.length})`)}</summary>{list(past, true)}</details>}
          {open && <RateEdit old={open} onClose={() => setOpen(null)} />}
        </>
      )
    }}</Loaded>
  )
}
function RateEdit({ old, onClose }: { old: Partial<Rate>; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const fresh = !old.id
  const [r, setR] = useState({ member_id: old.member_id ?? 0, kind: old.kind ?? 'service', target: old.service_id ? `s${old.service_id}` : old.service_category_id ? `c${old.service_category_id}` : old.product_id ? `p${old.product_id}` : '', way: (old.flat ?? null) !== null ? 'flat' as const : 'percent' as 'flat' | 'percent', n: old.percent ?? old.flat ?? (null as number | null), starts_on: fresh ? `${thisMonth()}-01` : today() })
  const set = (c: Partial<typeof r>) => setR((x) => ({ ...x, ...c }))
  const people = boot.members.filter((m) => m.is_active && (isOwner(boot) || m.id !== boot.me.id))
  const save = (none: boolean) => work(async () => {
    const at = r.target ? +r.target.slice(1) : null
    const { changed } = await post<{ changed: number }>('pay/rates', { member_id: r.member_id || null, kind: r.kind, service_id: r.target[0] === 's' ? at : null, service_category_id: r.target[0] === 'c' ? at : null, product_id: r.target[0] === 'p' ? at : null, percent: !none && r.way === 'percent' ? r.n : null, flat: !none && r.way === 'flat' ? r.n : null, starts_on: r.starts_on })
    await refresh(); say(changed ? tr(`সংরক্ষণ হয়েছে। আগের ${num(changed)}টি কাজের কমিশন মিলিয়ে নেওয়া হয়েছে।`, `Saved. The commission of ${changed} earlier services was put right.`) : tr('সংরক্ষণ হয়েছে।', 'Saved.')); onClose()
  })
  return (
    <Sheet title={fresh ? tr('নতুন হার', 'New rate') : tr('হার বদলান', 'Change the rate')} onClose={onClose} foot={<><Button look="main" className="grow" busy={busy} disabled={r.n === null || !r.starts_on || (r.way === 'percent' && r.n > 10000)} onClick={() => save(false)}>{tr('সংরক্ষণ করুন', 'Save')}</Button>{!fresh && <Button look="danger" busy={busy} disabled={!r.starts_on} onClick={() => save(true)}>{tr('এই হার বন্ধ করুন', 'End this rate')}</Button>}</>}>
      <div className="space-y-4">
        <Field label={tr('কার জন্য', 'For whom')}><Select disabled={!fresh} value={r.member_id} onChange={(e) => set({ member_id: +e.target.value })}><option value={0}>{tr('সবাই', 'Everybody')}</option>{people.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
        {fresh && <Choice small label={tr('কিসে', 'What of')} value={r.kind} onChange={(kind) => set({ kind, target: '' })} options={[{ value: 'service', label: tr('সার্ভিস', 'Services') }, { value: 'product', label: tr('পণ্য বিক্রি', 'Product sales') }]} />}
        <Field label={r.kind === 'service' ? tr('কোন সার্ভিস', 'Which services') : tr('কোন পণ্য', 'Which products')}><Select disabled={!fresh} value={r.target} onChange={(e) => set({ target: e.target.value })}>
          <option value="">{r.kind === 'service' ? tr('সব সার্ভিস', 'All services') : tr('সব পণ্য', 'All products')}</option>
          {r.kind === 'service' ? <><optgroup label={tr('ধরন', 'Categories')}>{boot.categories.map((c) => <option key={c.id} value={`c${c.id}`}>{named(c)}</option>)}</optgroup><optgroup label={tr('একটি সার্ভিস', 'One service')}>{boot.services.filter((s) => s.is_active || `s${s.id}` === r.target).map((s) => <option key={s.id} value={`s${s.id}`}>{named(s)}</option>)}</optgroup></> : boot.products.map((p) => <option key={p.id} value={`p${p.id}`}>{p.name}</option>)}
        </Select></Field>
        <Choice small label={tr('হিসাব', 'How')} value={r.way} onChange={(way) => set({ way, n: null })} options={[{ value: 'percent', label: tr('শতাংশ', 'Percent') }, { value: 'flat', label: tr('প্রতিটি কাজে টাকা', 'An amount each') }]} />
        <Field label={r.way === 'percent' ? tr('কমিশন কত শতাংশ', 'Commission in percent') : tr('প্রতিটিতে কত টাকা', 'Amount for each')} error={r.way === 'percent' && (r.n ?? 0) > 10000 && tr('১০০% এর বেশি হবে না।', 'Not more than 100%.')}><Money sign={r.way === 'percent' ? '%' : '৳'} value={r.n} onChange={(n) => set({ n })} /></Field>
        <Field label={tr('কবে থেকে কার্যকর', 'From which day')} hint={r.starts_on < today() ? tr('এই তারিখ থেকে করা বিলগুলোর কমিশন নতুন হারে মিলিয়ে নেওয়া হবে।', 'The bills made since that day get the new rate.') : tr('এর আগের বিলের কমিশন বদলাবে না।', 'Bills before it do not change.')}><Input type="date" min={`${addMonths(thisMonth(), -1)}-01`} value={r.starts_on} onChange={(e) => set({ starts_on: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- targets

function Targets() {
  const boot = useBoot()
  const query = useRules()
  const [open, setOpen] = useState<Partial<Plan> | null>(null)
  return (
    <Loaded query={query}>{({ targets }) => {
      // The newest plan of each person that has begun, and those that are to come.
      const now = targets.filter((p, n) => p.starts_on > today() || targets.findIndex((x) => x.member_id === p.member_id && x.starts_on <= today()) === n).filter((p) => p.slabs.length || p.starts_on > today())
      return (
        <>
          <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><p className="max-w-2xl text-soft">{tr('মাসে নির্দিষ্ট টাকার বেশি কাজ বা বিক্রি করলে সাধারণ কমিশনের সাথে এই বোনাস যোগ হয়।', 'Whoever sells more than a step in a month gets this on top of the usual commission.')}</p><Button look="main" icon={Plus} onClick={() => setOpen({})}>{tr('নতুন টার্গেট', 'New target')}</Button></div>
          {now.length ? now.map((p) => (
            <Part key={p.id} title={p.member_id === null ? tr('সবার জন্য', 'For everybody') : boot.members.find((m) => m.id === p.member_id)?.name} extra={<Button small onClick={() => setOpen(p)}>{tr('বদলান', 'Change')}</Button>}>
              {p.slabs.length ? <Rows>{p.slabs.map((s) => <Row key={s.from} label={tr(`${taka(s.from)} এর বেশি হলে`, `Above ${taka(s.from)}`)}>{percent(s.percent)}</Row>)}</Rows> : <p>{tr('টার্গেট বন্ধ', 'No target')}</p>}
              <p className="mt-1 text-sm text-soft">{tr(`${monthName(p.starts_on.slice(0, 7))} থেকে, `, `From ${monthName(p.starts_on.slice(0, 7))}, `)}{p.whole ? tr('পুরো মাসের বিক্রির ওপর', 'of all sales of the month') : tr('ধাপের ওপরের অংশের ওপর', 'of what is above the step')}</p>
            </Part>
          )) : <Empty title={tr('এখনো কোনো টার্গেট নেই', 'No targets yet')}>{tr('যেমন: মাসে ৳৫০,০০০ এর বেশি হলে বাড়তি অংশের ওপর আরও ২%।', 'For example 2% more of everything above ৳50,000 a month.')}</Empty>}
          {open && <TargetEdit old={open} onClose={() => setOpen(null)} />}
        </>
      )
    }}</Loaded>
  )
}
function TargetEdit({ old, onClose }: { old: Partial<Plan>; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [member, setMember] = useState(old.member_id ?? 0)
  const [month, setMonth] = useState(old.starts_on && old.starts_on.slice(0, 7) > thisMonth() ? old.starts_on.slice(0, 7) : thisMonth())
  const [whole, setWhole] = useState(old.whole ?? false)
  const [slabs, setSlabs] = useState<{ from: number | null; percent: number | null }[]>(old.slabs?.length ? old.slabs : [{ from: null, percent: null }])
  const bad = slabs.some((s) => s.from === null || !s.percent || s.percent > 10000) || new Set(slabs.map((s) => s.from)).size !== slabs.length
  const save = (rows: typeof slabs) => work(async () => { await post('pay/targets', { member_id: member || null, month, whole, slabs: rows }); await refresh(); onClose() })
  return (
    <Sheet title={tr('টার্গেট', 'Target')} onClose={onClose} foot={<><Button look="main" className="grow" busy={busy} disabled={bad} onClick={() => save(slabs)}>{tr('সংরক্ষণ করুন', 'Save')}</Button>{old.id && !!old.slabs?.length && <Button look="danger" busy={busy} onClick={() => save([])}>{tr('টার্গেট বন্ধ করুন', 'End the target')}</Button>}</>}>
      <div className="space-y-4">
        <Field label={tr('কার জন্য', 'For whom')}><Select disabled={!!old.id} value={member} onChange={(e) => setMember(+e.target.value)}><option value={0}>{tr('সবাই', 'Everybody')}</option>{boot.members.filter((m) => m.is_active && (isOwner(boot) || m.id !== boot.me.id)).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
        <Field label={tr('কোন মাস থেকে', 'From which month')}><Select value={month} onChange={(e) => setMonth(e.target.value)}>{[0, 1, 2, 3].map((n) => addMonths(thisMonth(), n)).map((m) => <option key={m} value={m}>{monthName(m)}</option>)}</Select></Field>
        <div className="space-y-2">{slabs.map((s, n) => (
          <div key={n} className="grid grid-cols-[1fr_7rem_auto] items-end gap-2"><Field label={n === 0 ? tr('মাসে এত টাকার বেশি হলে', 'Sales above') : ''}><Money value={s.from} onChange={(from) => setSlabs(slabs.map((x, i) => (i === n ? { ...x, from } : x)))} /></Field><Field label={n === 0 ? tr('বোনাস', 'Bonus') : ''}><Money sign="%" value={s.percent} onChange={(p) => setSlabs(slabs.map((x, i) => (i === n ? { ...x, percent: p } : x)))} /></Field><Button look="quiet" icon={Trash2} disabled={slabs.length === 1} aria-label={tr('ধাপ বাদ দিন', 'Remove the step')} onClick={() => setSlabs(slabs.filter((_, i) => i !== n))} /></div>
        ))}{slabs.length < 8 && <Button small icon={Plus} onClick={() => setSlabs([...slabs, { from: null, percent: null }])}>{tr('আরেকটি ধাপ', 'Another step')}</Button>}</div>
        <Choice wrap label={tr('কিসের ওপর', 'What of')} value={whole ? 1 : 0} onChange={(v) => setWhole(v === 1)} options={[{ value: 0, label: tr('শুধু ধাপের ওপরের অংশে', 'Only of what is above') }, { value: 1, label: tr('পুরো মাসের বিক্রিতে', 'Of all sales of the month') }]} />
        <p className="text-sm text-soft">{tr('সার্ভিস ও পণ্য দুটোই গোনা হয়, ছাড় ও ফেরত বাদে। একসাথে কাজ করলে যার যার ভাগ।', 'Services and products both count, less discounts and refunds; shared work counts by share.')}</p>
      </div>
    </Sheet>
  )
}
