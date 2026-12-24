import { useQuery } from '@tanstack/react-query'
import { ArrowRight, ArrowRightLeft, Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { addMonths, date, monthName, num, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Method } from '../lib/types'
import { methodWord } from '../lib/words'
import { NOBODY, PersonPick } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { SpendSheet, type Kind, type MonthlyPlan } from '../parts/Spend'
import { Ask, Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Stepper, Tabs, Tag, useWork, Whole, type Tone } from '../parts/ui'
import { MoveMoney } from './Cash'

interface Spent { id: number; expense_kind_id: number | null; expense_plan_id: number | null; month: string | null; is_vat: boolean; method: Method; amount: number; to_name: string | null; trx: string | null; note: string | null; undoes: number | null; day: string; undone: boolean; by: string | null }
interface Book { month: string; kinds: (Kind & { is_active: boolean })[]; plans: MonthlyPlan[]; rows: Spent[]; transfers: { id: number; from: Method; to: Method; amount: number; fee: number; note: string | null; day: string }[]; total: number }
const TABS = () => [['month', tr('মাসের খরচ', 'This month')], ['cheques', tr('চেক', 'Cheques')], ['kinds', tr('খরচের ধরন', 'Kinds')]] as const

export default function Expenses() {
  const boot = useBoot()
  const [params, setParams] = useSearchParams()
  const tab = params.get('tab') ?? 'month'
  return (
    <>
      <Bar title={tr('খরচ ও চেক', 'Expenses and cheques')} />
      <Tabs label={tr('পাতার ভাগ', 'Parts of the page')} value={tab} onChange={(t) => setParams({ tab: t }, { replace: true })} tabs={TABS().map(([k, name]) => [k as string, k === 'cheques' && boot.alerts.cheques ? <>{name} <span className="ml-1 rounded bg-accent px-1.5 text-xs font-bold text-white">{num(boot.alerts.cheques)}</span></> : name] as const)} />
      <Body>{{ month: <Month />, cheques: <Cheques />, kinds: <Kinds /> }[tab] ?? <Month />}</Body>
    </>
  )
}
const useBook = (month: string) => useQuery({ queryKey: ['expenses', month], queryFn: () => get<Book>('expenses', { month }) })

// ---------------------------------------------------------------- a month

function Month() {
  const boot = useBoot()
  const refresh = useRefresh()
  const [month, setMonth] = useState(today().slice(0, 7))
  const [ask, setAsk] = useState<'spend' | 'vat' | 'plan' | 'move' | null>(null)
  const [pay, setPay] = useState<MonthlyPlan | null>(null)
  const [edit, setEdit] = useState<MonthlyPlan | null>(null)
  const [out, setOut] = useState<Spent | null>(null)
  const query = useBook(month)
  const now = month === today().slice(0, 7)
  return (
    <>
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><Stepper name={monthName(month)} onStep={(n) => setMonth(addMonths(month, n))} last={now} /><div className="flex flex-wrap gap-2"><Button look="main" icon={Plus} onClick={() => setAsk('spend')}>{tr('খরচ লিখুন', 'Write an expense')}</Button><Button icon={ArrowRightLeft} onClick={() => setAsk('move')}>{tr('টাকা সরান', 'Move money')}</Button>{boot.settings.vat.on && <Button onClick={() => setAsk('vat')}>{tr('VAT জমা', 'Hand over VAT')}</Button>}</div></div>
      <Loaded query={query}>{({ kinds, plans, rows, transfers, total }) => {
        const kind = (id: number | null) => { const k = kinds.find((x) => x.id === id); return k ? named(k) : '' }
        const live = rows.filter((r) => !r.is_vat)
        const sums = kinds.map((k) => ({ k, n: live.filter((r) => r.expense_kind_id === k.id).reduce((s, r) => s + r.amount, 0) })).filter((x) => x.n > 0).sort((a, b) => b.n - a.n)
        const late = (p: MonthlyPlan) => !p.paid && `${month}-${String(p.due_day).padStart(2, '0')}` < today()
        return (
          <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_340px]">
            <div className="min-w-0 max-desk:order-2">
              <Part title={tr('লেখা খরচ', 'What was spent')}>{rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => (
                <li key={r.id} className={cx('flex items-start justify-between gap-3 px-4 py-2.5', (r.undone || !!r.undoes) && 'text-soft')}>
                  <span className="leading-snug"><span className="font-medium">{r.is_vat ? tr('VAT জমা', 'VAT handed over') : plans.find((p) => p.id === r.expense_plan_id)?.name ?? kind(r.expense_kind_id)}{r.to_name && `, ${r.to_name}`}</span><span className="block text-sm text-soft">{[date(r.day), methodWord(r.method), r.trx, r.note, r.by].filter(Boolean).join(' · ')}</span>{r.undone && <Tag tone="bad">{tr('ফিরিয়ে নেওয়া', 'Taken back')}</Tag>}{r.undoes && <Tag tone="plain">{tr('ভুল সংশোধন', 'Correction')}</Tag>}</span>
                  <span className="shrink-0 text-right"><span className={cx('font-semibold', r.undone && 'line-through')}>{taka(r.amount)}</span>{!r.undone && !r.undoes && <button type="button" onClick={() => setOut(r)} className="block min-h-8 w-full text-right text-sm text-brand underline underline-offset-2">{tr('ভুল হয়েছে', 'Mistake')}</button>}</span>
                </li>))}</ul> : <Empty title={tr('এই মাসে কোনো খরচ লেখা হয়নি', 'Nothing was written this month')} />}</Part>
              {transfers.length > 0 && <Part title={tr('সরানো টাকা', 'Moved money')}><ul className="divide-y divide-line border-y border-line bg-white">{transfers.map((t) => <li key={t.id} className="flex items-start justify-between gap-3 px-4 py-2.5"><span className="leading-snug"><span className="flex flex-wrap items-center gap-1.5 font-medium">{methodWord(t.from)}<ArrowRight size={16} className="text-accent" aria-label={tr('থেকে', 'to')} />{methodWord(t.to)}</span><span className="block text-sm text-soft">{[date(t.day), t.fee > 0 && tr(`চার্জ ${taka(t.fee)}`, `fee ${taka(t.fee)}`), t.note].filter(Boolean).join(' · ')}</span></span><span className="shrink-0 font-semibold">{taka(t.amount)}</span></li>)}</ul></Part>}
            </div>
            <div className="min-w-0">
              <Part title={tr('এ মাসে মোট', 'This month')}><Rows><Row strong label={tr('খরচ', 'Spent')}>{taka(total)}</Row>{sums.map(({ k, n }) => <Row key={k.id} label={named(k)}>{taka(n)}</Row>)}{transfers.some((t) => t.fee) && <Row label={tr('টাকা পাঠানোর চার্জ', 'Fees')}>{taka(transfers.reduce((n, t) => n + t.fee, 0))}</Row>}</Rows><p className="mt-1.5 text-sm text-soft">{tr('বেতন ও মাল কেনা এখানে নেই, সেগুলো লাভের হিসাবে আলাদা থাকে।', 'Wages and goods are not here; they stand on their own in the profit.')}</p></Part>
              <Part title={tr('প্রতি মাসের বাঁধা খরচ', 'Every month')} extra={<Button small icon={Plus} onClick={() => setAsk('plan')}>{tr('যোগ করুন', 'Add')}</Button>}>
                {plans.length ? <ul className="divide-y divide-line border-y border-line bg-white">{plans.filter((p) => p.is_active || p.paid).map((p) => <li key={p.id} className="flex items-center gap-2 px-4 py-2.5"><span className="grow leading-snug"><span className="font-medium">{p.name}</span><span className={cx('block text-sm', late(p) ? 'font-medium text-bad' : 'text-soft')}>{[p.amount && taka(p.amount), tr(`${num(p.due_day)} তারিখের মধ্যে`, `by day ${p.due_day}`)].filter(Boolean).join(', ')}</span></span>{p.paid ? <Tag tone="ok">{tr('দেওয়া হয়েছে', 'Paid')}</Tag> : <Button small look={late(p) ? 'main' : 'line'} onClick={() => setPay(p)}>{tr('দিলাম', 'Paid it')}</Button>}<Button small look="quiet" icon={Pencil} aria-label={tr(`${p.name} বদলান`, `Change ${p.name}`)} onClick={() => setEdit(p)} /></li>)}</ul> : <Empty title={tr('কিছু যোগ করা হয়নি', 'Nothing yet')}>{tr('দোকান ভাড়া, বিদ্যুৎ বিল বা ইন্টারনেট যোগ করলে প্রতি মাসে মনে করিয়ে দেবে।', 'Add the rent, electricity or internet and you are reminded every month.')}</Empty>}
              </Part>
            </div>
            {ask === 'spend' && <SpendSheet kinds={kinds} onClose={() => setAsk(null)} />}
            {ask === 'vat' && <SpendSheet vat kinds={kinds} onClose={() => setAsk(null)} />}
            {ask === 'move' && <MoveMoney onClose={() => setAsk(null)} />}
            {pay && <SpendSheet kinds={kinds} plan={pay} month={month} onClose={() => setPay(null)} />}
            {(ask === 'plan' || edit) && <MonthlyEdit old={edit ?? undefined} kinds={kinds} onClose={() => { setAsk(null); setEdit(null) }} />}
            {out && <Ask title={tr('খরচটি ফিরিয়ে নেবেন?', 'Take the expense back?')} text={tr(`${taka(out.amount)} আবার ${methodWord(out.method)}-এ যোগ হবে। আগের লেখাটি কাটা অবস্থায় থাকবে, মুছবে না।`, `${taka(out.amount)} goes back to ${methodWord(out.method)}. The first entry stays, struck through.`)} reason={tr('কারণ', 'Reason')} yes={tr('ফিরিয়ে নিন', 'Take it back')} danger onYes={async (reason) => { await post(`expenses/${out.id}/undo`, { reason }); await refresh() }} onClose={() => setOut(null)} />}
          </div>
        )
      }}</Loaded>
    </>
  )
}

function MonthlyEdit({ old, kinds, onClose }: { old?: MonthlyPlan; kinds: Kind[]; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ name: old?.name ?? '', expense_kind_id: old?.expense_kind_id ?? 0, amount: old?.amount ?? null as number | null, due_day: (old?.due_day ?? 5) as number | null, is_active: old?.is_active ?? true })
  const set = (c: Partial<typeof r>) => setR((o) => ({ ...o, ...c }))
  return (
    <Sheet side={false} title={old ? old.name : tr('প্রতি মাসের খরচ', 'A monthly expense')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.name.trim() || !r.expense_kind_id || !r.due_day || r.due_day > 28} onClick={() => work(async () => { const body = { ...r, name: r.name.trim() }; await (old ? put(`expense-plans/${old.id}`, body) : post('expense-plans', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={r.name} maxLength={120} placeholder={tr('দোকান ভাড়া', 'Rent of the shop')} onChange={(e) => set({ name: e.target.value })} /></Field>
        <Field label={tr('ধরন', 'Kind')}><Select value={r.expense_kind_id} onChange={(e) => set({ expense_kind_id: +e.target.value })}><option value={0}>{tr('বাছুন', 'Choose')}</option>{kinds.filter((k) => k.is_active !== false).map((k) => <option key={k.id} value={k.id}>{named(k)}</option>)}</Select></Field>
        <Field label={tr('কত টাকা', 'Amount')} hint={tr('প্রতি মাসে বদলালে খালি রাখুন।', 'Leave it empty when it changes every month.')}><Money value={r.amount} onChange={(amount) => set({ amount })} /></Field>
        <Field label={tr('মাসের কত তারিখের মধ্যে (১ থেকে ২৮)', 'Due by which day (1 to 28)')}><Whole value={r.due_day} onChange={(due_day) => set({ due_day })} /></Field>
        {old && <Check checked={r.is_active} onChange={(is_active) => set({ is_active })}>{tr('এখনো চলছে', 'Still running')}</Check>}
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- the kinds

function Kinds() {
  const query = useBook(today().slice(0, 7))
  const [open, setOpen] = useState<Book['kinds'][number] | 'new' | null>(null)
  return (
    <div className="max-w-xl">
      <Part title={tr('খরচের ধরন', 'Kinds of expense')} extra={<Button small look="main" icon={Plus} onClick={() => setOpen('new')}>{tr('নতুন ধরন', 'New kind')}</Button>}>
        <Loaded query={query}>{({ kinds }) => <ul className="divide-y divide-line border-y border-line bg-white">{kinds.map((k) => <li key={k.id}><button type="button" onClick={() => setOpen(k)} className="flex min-h-12 w-full items-center justify-between gap-3 px-4 text-left hover:bg-wash"><span className={cx('font-medium', !k.is_active && 'text-soft')}>{named(k)}</span>{!k.is_active && <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag>}</button></li>)}</ul>}</Loaded>
      </Part>
      {open && <KindEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
    </div>
  )
}
function KindEdit({ old, onClose }: { old?: Book['kinds'][number]; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ name: old?.name ?? '', is_active: old?.is_active ?? true })
  return (
    <Sheet side={false} title={old ? named(old) : tr('নতুন ধরন', 'New kind')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.name.trim()} onClick={() => work(async () => { const body = { ...r, name: r.name.trim() }; await (old ? put(`expense-kinds/${old.id}`, body) : post('expense-kinds', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <Field label={tr('নাম', 'Name')}><Input value={r.name} maxLength={80} onChange={(e) => setR({ ...r, name: e.target.value })} autoFocus /></Field>
      {old && <Check checked={r.is_active} onChange={(is_active) => setR({ ...r, is_active })} hint={tr('বন্ধ করলে নতুন খরচে দেখাবে না, আগের হিসাব থাকবে।', 'When off it is not offered any more; the past stays.')}>{tr('চালু', 'In use')}</Check>}
    </Sheet>
  )
}

// ---------------------------------------------------------------- cheques

interface Cheque { id: number; way: 'in' | 'out'; bank: string | null; number: string; amount: number; status: 'waiting' | 'cleared' | 'bounced' | 'cancelled'; note: string | null; who: string | null; due_on: string; done_on: string | null }
const chequeTag = (c: Cheque): [Tone, string] => c.status === 'waiting' ? (c.due_on <= today() ? ['bad', tr('আজ বা আগের', 'Due')] : ['wait', tr('অপেক্ষায়', 'Waiting')]) : ({ cleared: ['ok', tr('পাস হয়েছে', 'Cleared')], bounced: ['bad', tr('বাউন্স', 'Bounced')], cancelled: ['plain', tr('বাতিল', 'Cancelled')] } as Record<string, [Tone, string]>)[c.status]!

function Cheques() {
  const [add, setAdd] = useState(false)
  const [open, setOpen] = useState<Cheque | null>(null)
  const query = useQuery({ queryKey: ['cheques'], queryFn: () => get<{ kinds: Kind[]; cheques: Cheque[] }>('cheques') })
  const row = (c: Cheque) => { const [tone, word] = chequeTag(c); return <li key={c.id}><button type="button" disabled={c.status !== 'waiting'} onClick={() => setOpen(c)} className="flex w-full items-start justify-between gap-3 px-4 py-2.5 text-left enabled:hover:bg-wash"><span className="leading-snug"><span className="font-medium">{c.who}</span><span className="block text-sm text-soft">{[tr(`চেক ${c.number}`, `Cheque ${c.number}`), c.bank, c.status === 'waiting' ? date(c.due_on, true) : c.done_on && date(c.done_on, true), c.note].filter(Boolean).join(' · ')}</span></span><span className="shrink-0 text-right"><span className="block font-semibold">{taka(c.amount)}</span><Tag tone={tone}>{word}</Tag></span></button></li> }
  return (
    <>
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3"><p className="max-w-xl text-soft">{tr('চেক পাস হওয়ার আগে টাকা হিসাবে ধরা হয় না। তারিখ এলে মেনুতে সংখ্যা দেখাবে।', 'A cheque counts as money only when it has cleared. When its day comes, the menu shows it.')}</p><Button look="main" icon={Plus} onClick={() => setAdd(true)}>{tr('চেক লিখুন', 'Enter a cheque')}</Button></div>
      <Loaded query={query}>{({ kinds, cheques }) => {
        const [wait, done] = [cheques.filter((c) => c.status === 'waiting'), cheques.filter((c) => c.status !== 'waiting')]
        const [get, give] = [wait.filter((c) => c.way === 'in'), wait.filter((c) => c.way === 'out')]
        const list = (rows: Cheque[], none: string) => rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map(row)}</ul> : <Empty title={none} />
        return <><div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2"><Part title={tr('পাব', 'To receive')} extra={get.length > 0 && <span className="font-semibold">{taka(get.reduce((n, c) => n + c.amount, 0))}</span>}>{list(get, tr('পাওয়ার মতো চেক নেই', 'None to receive'))}</Part><Part title={tr('দেব', 'To pay')} extra={give.length > 0 && <span className="font-semibold">{taka(give.reduce((n, c) => n + c.amount, 0))}</span>}>{list(give, tr('দেওয়া চেক বাকি নেই', 'None to pay'))}</Part></div>
          {done.length > 0 && <Part title={tr('শেষ হওয়া চেক', 'Finished')}>{list(done, '')}</Part>}
          {add && <ChequeNew kinds={kinds} onClose={() => setAdd(false)} />}</>
      }}</Loaded>
      {open && <ChequeDone cheque={open} onClose={() => setOpen(null)} />}
    </>
  )
}
function ChequeNew({ kinds, onClose }: { kinds: Kind[]; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [person, setPerson] = useState(NOBODY)
  const [r, setR] = useState({ way: 'in' as 'in' | 'out', to: '', to_name: '', bank: '', number: '', amount: null as number | null, due_on: today(), note: '' })
  const set = (c: Partial<typeof r>) => setR((o) => ({ ...o, ...c }))
  const suppliers = useQuery({ queryKey: ['suppliers'], queryFn: () => get<{ suppliers: { id: number; name: string; is_active: boolean; owed: number }[] }>('suppliers'), enabled: r.way === 'out' })
  const ok = r.number.trim() && r.amount && r.amount >= 100 && r.due_on && (r.way === 'in' ? person.id : r.to)
  const save = () => work(async () => {
    const [what, id] = r.to.split(':')
    await post('cheques', { uuid: key, way: r.way, ...(r.way === 'in' ? { customer_id: person.id } : what === 's' ? { supplier_id: +id! } : { expense_kind_id: +id!, to_name: r.to_name.trim() || null }), bank: r.bank.trim() || null, number: r.number.trim(), amount: r.amount, due_on: r.due_on, note: r.note.trim() || null })
    await refresh(); onClose()
  })
  return (
    <Sheet title={tr('চেক লিখুন', 'Enter a cheque')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!ok} onClick={save}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Choice label={tr('পেলেন না দিলেন', 'Received or given')} value={r.way} onChange={(way) => set({ way })} options={[{ value: 'in', label: tr('কাস্টমার দিয়েছেন', 'From a customer') }, { value: 'out', label: tr('আমি দিয়েছি', 'I gave it') }]} />
        {r.way === 'in' ? <div><p className="mb-1 text-sm font-medium">{tr('কোন কাস্টমার', 'Which customer')}</p><PersonPick value={person} onChange={setPerson} />{!person.id && (person.name || person.phone) && <p className="mt-1 text-xs text-bad">{tr('তালিকা থেকে একজন কাস্টমার বাছুন।', 'Choose a customer from the list.')}</p>}<p className="mt-1 text-xs text-soft">{tr('পাস হলে আগে তাঁর পুরনো বকেয়া শোধ হবে, বাকিটা অগ্রিম জমা থাকবে।', 'When it clears, old dues are settled first and the rest is kept in advance.')}</p></div>
          : <><Field label={tr('কাকে বা কীসের জন্য', 'To whom or what for')}><Select value={r.to} onChange={(e) => set({ to: e.target.value })}><option value="">{tr('বাছুন', 'Choose')}</option><optgroup label={tr('সাপ্লায়ার', 'Suppliers')}>{suppliers.data?.suppliers.filter((s) => s.is_active).map((s) => <option key={s.id} value={`s:${s.id}`}>{s.name}{s.owed > 0 && ` (${tr('বাকি', 'owed')} ${taka(s.owed)})`}</option>)}</optgroup><optgroup label={tr('খরচ', 'Expenses')}>{kinds.map((k) => <option key={k.id} value={`k:${k.id}`}>{named(k)}</option>)}</optgroup></Select></Field>
            {r.to.startsWith('k') && <Field label={tr('কার নামে', 'Made out to')}><Input value={r.to_name} maxLength={120} onChange={(e) => set({ to_name: e.target.value })} /></Field>}</>}
        <Field label={tr('টাকা', 'Amount')}><Money value={r.amount} onChange={(amount) => set({ amount })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('চেক নম্বর', 'Cheque number')}><Input value={r.number} maxLength={40} onChange={(e) => set({ number: e.target.value })} /></Field><Field label={tr('ব্যাংক', 'Bank')}><Input value={r.bank} maxLength={80} onChange={(e) => set({ bank: e.target.value })} /></Field></div>
        <Field label={tr('চেকের তারিখ', 'Date on the cheque')}><Input type="date" value={r.due_on} onChange={(e) => set({ due_on: e.target.value })} /></Field>
        <Field label={tr('নোট', 'Note')}><Input value={r.note} maxLength={190} onChange={(e) => set({ note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}
function ChequeDone({ cheque: c, onClose }: { cheque: Cheque; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [status, setStatus] = useState<'cleared' | 'bounced' | 'cancelled'>('cleared')
  const [day, setDay] = useState(today())
  const [note, setNote] = useState('')
  return (
    <Sheet side={false} title={tr(`চেক ${c.number}`, `Cheque ${c.number}`)} onClose={onClose} foot={<Button look={status === 'cleared' ? 'main' : 'danger'} className="grow" busy={busy} disabled={status === 'cleared' ? !day : status === 'cancelled' && note.trim().length < 3} onClick={() => work(async () => { await post(`cheques/${c.id}`, { status, ...(status === 'cleared' && { day }), note: note.trim() || null }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <p className="font-medium">{c.who}, {taka(c.amount)}</p>
        <Choice label={tr('কী হলো', 'What happened')} value={status} onChange={setStatus} options={[{ value: 'cleared', label: tr('পাস হয়েছে', 'Cleared') }, { value: 'bounced', label: tr('বাউন্স', 'Bounced') }, { value: 'cancelled', label: tr('বাতিল', 'Cancelled') }]} />
        {status === 'cleared' ? <Field label={tr('কবে পাস হয়েছে', 'When')}><Input type="date" max={today()} value={day} onChange={(e) => setDay(e.target.value)} /></Field> : <Field label={status === 'cancelled' ? tr('কারণ', 'Reason') : tr('নোট', 'Note')}><Input value={note} maxLength={190} onChange={(e) => setNote(e.target.value)} /></Field>}
        <p className="text-sm text-soft">{status === 'cleared' ? c.way === 'in' ? tr('টাকা ব্যাংকে যোগ হবে, কাস্টমারের বকেয়া কমবে।', 'The money goes to the bank and the dues go down.') : tr('টাকা ব্যাংক থেকে কমবে।', 'The money leaves the bank.') : tr('কোনো টাকা হিসাবে ধরা হবে না।', 'No money is counted.')}</p>
      </div>
    </Sheet>
  )
}
