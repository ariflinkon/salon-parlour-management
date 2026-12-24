import { useQuery } from '@tanstack/react-query'
import { Check as Tick, Plus } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { get, post, put } from '../lib/api'
import { isOwner, useBoot, useRefresh } from '../lib/boot'
import { addDays, addMonths, clock, date, dayLabel, dayName, hhmm, minutes, monthName, num, shortClock, today, weekday } from '../lib/format'
import { tr } from '../lib/i18n'
import type { LeaveKind, LeaveRow, Span } from '../lib/types'
import { leaveWord } from '../lib/words'
import { Bar, Body } from '../parts/Shell'
import { Button, Check, Choice, cx, Empty, Field, Input, Loaded, Part, Select, Sheet, Stepper, Tabs, Tag, useToast, useWork, Whole } from '../parts/ui'

type Status = 'present' | 'half' | 'absent'
interface Mark { status: Status; in: string | null; out: string | null; overtime_min: number | null; beyond: number; late: number; note: string | null }
interface DayRow { member_id: number; name: string; hours: Span | null; leave: { id: number; kind: LeaveKind; is_paid: boolean } | null; mark: Mark | null }
const markWord = (s: Status) => ({ present: tr('উপস্থিত', 'Present'), half: tr('আধাবেলা', 'Half day'), absent: tr('অনুপস্থিত', 'Absent') })[s]
const toneOf = { present: 'ok', half: 'wait', absent: 'bad' } as const
export const span = (h: Span | null) => (h ? `${clock(h.from)} – ${clock(h.to)}` : tr('ছুটির দিন', 'Day off'))
export const leaveDays = (l: { from_day: string; to_day: string }) => 1 + Math.round((Date.parse(l.to_day) - Date.parse(l.from_day)) / 86400_000)
export const leaveSpan = (l: { from_day: string; to_day: string }) => (l.from_day === l.to_day ? dayLabel(l.from_day) : `${date(l.from_day)} – ${date(l.to_day)}`) + ` (${tr(`${num(leaveDays(l))} দিন`, `${leaveDays(l)} days`)})`

export default function DutyPage() {
  const [query, setQuery] = useSearchParams()
  const tab = query.get('tab') ?? 'day'
  const leaves = useLeaves()
  const asked = leaves.data?.leaves.filter((l) => l.status === 'asked').length ?? 0
  return (
    <>
      <Bar title={tr('হাজিরা ও ছুটি', 'Attendance and leave')} />
      <Tabs label={tr('হাজিরার ভাগ', 'Parts of attendance')} value={tab} onChange={(t) => setQuery({ tab: t }, { replace: true })} tabs={[['day', tr('দিনের হাজিরা', 'Day')], ['month', tr('পুরো মাস', 'Month')], ['shifts', tr('শিফট', 'Shifts')], ['leaves', <>{tr('ছুটি', 'Leave')}{asked > 0 && <span className="ml-1.5 rounded bg-accent px-1.5 text-xs font-bold text-white">{num(asked)}</span>}</>]]} />
      <Body wide={tab === 'month' || tab === 'shifts'}>{{ day: <DayTab />, month: <MonthTab />, shifts: <ShiftTab />, leaves: <LeaveTab /> }[tab] ?? <DayTab />}</Body>
    </>
  )
}

// ---------------------------------------------------------------- one day

function DayTab() {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [day, setDay] = useState(today())
  const [edit, setEdit] = useState<DayRow | null>(null)
  const query = useQuery({ queryKey: ['duty', day], queryFn: () => get<{ rows: DayRow[] }>('duty', { day }) })
  return (
    <>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
        <Stepper name={dayLabel(day)} last={day >= today()} onStep={(by) => setDay(addDays(day, by))} />
        {query.data?.rows.some((r) => !r.mark && !r.leave && r.hours) && <Button icon={Tick} busy={busy} onClick={() => work(async () => { await post('duty/present', { day }); await refresh() })}>{tr('বাকি সবাই উপস্থিত', 'All others are present')}</Button>}
      </div>
      <Loaded query={query}>{({ rows }) => rows.length ? (
        <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => (
          <li key={r.member_id}><button type="button" onClick={() => setEdit(r)} className="grid min-h-14 w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-3 px-4 py-2 text-left hover:bg-wash">
            <span className="leading-snug"><span className="font-semibold">{r.name}</span><span className="block text-sm text-soft">{span(r.hours)}</span>
              {r.mark && (r.mark.in || r.mark.out || r.mark.note) && <span className="block text-sm">{[r.mark.in && tr(`এসেছেন ${clock(`${day}T${r.mark.in}`)}`, `In ${clock(`${day}T${r.mark.in}`)}`), r.mark.out && tr(`গেছেন ${clock(`${day}T${r.mark.out}`)}`, `Out ${clock(`${day}T${r.mark.out}`)}`), r.mark.note].filter(Boolean).join(', ')}</span>}</span>
            <span className="flex flex-col items-end gap-1">
              {r.mark ? <Tag tone={toneOf[r.mark.status]}>{markWord(r.mark.status)}</Tag> : r.leave ? <Tag tone="run">{leaveWord(r.leave.kind)}</Tag> : r.hours ? <span className="text-sm text-soft">{tr('লেখা হয়নি', 'Not marked')}</span> : null}
              {r.mark && r.mark.late > 10 && <span className="text-xs font-medium text-wait">{tr(`${minutes(r.mark.late)} দেরি`, `${minutes(r.mark.late)} late`)}</span>}
              {r.mark && r.mark.beyond > 0 && r.mark.overtime_min === null && <span className="text-xs font-medium text-run">{tr(`${minutes(r.mark.beyond)} বেশি থেকেছেন`, `${minutes(r.mark.beyond)} after the shift`)}</span>}
              {!!r.mark?.overtime_min && <span className="text-xs font-medium text-ok">{tr(`ওভারটাইম ${minutes(r.mark.overtime_min)}`, `Overtime ${minutes(r.mark.overtime_min)}`)}</span>}
            </span>
          </button></li>
        ))}</ul>
      ) : <NoStaff />}</Loaded>
      {edit && <MarkEdit row={edit} day={day} onClose={() => setEdit(null)} />}
    </>
  )
}
const NoStaff = () => <Empty title={tr('এখনো কোনো কর্মচারী যোগ করা হয়নি', 'No staff yet')}><Link to="/people" className="font-semibold text-brand underline">{tr('কর্মচারী যোগ করুন', 'Add staff')}</Link></Empty>

function MarkEdit({ row, day, onClose }: { row: DayRow; day: string; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const old = row.mark
  const [m, setM] = useState({ status: (old?.status ?? 'present') as Status, in: old?.in ?? '', out: old?.out ?? '', overtime_min: old ? old.overtime_min ?? (old.beyond || null) : null, note: old?.note ?? '' })
  const set = (c: Partial<typeof m>) => setM((x) => ({ ...x, ...c }))
  const mine = row.member_id === boot.me.id && !isOwner(boot)
  const send = (body: object) => work(async () => { await put(`duty/${row.member_id}`, { day, ...body }); await refresh(); onClose() })
  return (
    <Sheet side={false} title={row.name} onClose={onClose} foot={!mine && <><Button look="main" className="grow" busy={busy} disabled={(m.overtime_min ?? 0) > 960} onClick={() => send({ status: m.status, in: m.in || null, out: m.out || null, overtime_min: m.overtime_min ?? (old?.out || m.out ? 0 : null), note: m.note.trim() || null })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>{old && <Button look="danger" busy={busy} onClick={() => send({ status: null })}>{tr('মুছুন', 'Clear')}</Button>}</>}>
      <div className="space-y-4">
        <p className="text-sm text-soft">{dayLabel(day)}, {span(row.hours)}</p>
        {mine && <p className="text-wait">{tr('নিজের হাজিরা নিজে বদলানো যায় না। মালিককে বলুন।', 'You cannot change your own attendance. Ask the owner.')}</p>}
        <Choice small label={tr('হাজিরা', 'Attendance')} value={m.status} onChange={(status) => set({ status })} options={(['present', 'half', 'absent'] as const).map((s) => ({ value: s, label: markWord(s) }))} />
        {m.status !== 'absent' && <>
          <div className="grid grid-cols-2 gap-3"><Field label={tr('কখন এসেছেন', 'Came at')}><Input type="time" value={m.in} onChange={(e) => set({ in: e.target.value })} /></Field><Field label={tr('কখন গেছেন', 'Left at')}><Input type="time" value={m.out} onChange={(e) => set({ out: e.target.value })} /></Field></div>
          <Field label={tr('ওভারটাইম (মিনিট)', 'Overtime (minutes)')} hint={old && old.beyond > 0 ? tr(`শিফটের পরে ${minutes(old.beyond)} ছিলেন। যতটুকুর টাকা দেবেন ততটুকু রাখুন।`, `Stayed ${minutes(old.beyond)} after the shift. Keep what you will pay for.`) : tr('এখানে যা লিখবেন শুধু তার টাকা বেতনে যোগ হবে।', 'Only what is written here is added to the wages.')}><Whole value={m.overtime_min} onChange={(overtime_min) => set({ overtime_min })} /></Field>
        </>}
        <Field label={tr('মন্তব্য', 'Note')}><Input value={m.note} maxLength={160} onChange={(e) => set({ note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- a month

/** On a phone the month opens at today. */
const middle = (cell: HTMLElement | null) => { const box = cell?.closest('div'); if (box) box.scrollLeft = cell!.offsetLeft - box.clientWidth / 2 }
type Cell = Status | 'leave' | 'off' | null
function MonthTab() {
  const [month, setMonth] = useState(today().slice(0, 7))
  const query = useQuery({ queryKey: ['duty-month', month], queryFn: () => get<{ days: number; rows: { member_id: number; name: string; days: Cell[]; late: number; overtime_min: number }[] }>('duty/month', { month }) })
  const letter = (c: Cell) => (c === null ? '' : { present: tr('উ', 'P'), half: tr('আ', 'H'), absent: tr('অ', 'A'), leave: tr('ছু', 'L'), off: '–' }[c])
  const look = { present: 'text-ok', half: 'bg-wait-wash text-wait font-semibold', absent: 'bg-bad-wash text-bad font-semibold', leave: 'bg-run-wash text-run font-semibold', off: 'text-rule' }
  const count = (days: Cell[], c: Cell) => days.filter((d) => d === c).length
  return (
    <>
      <div className="mb-4 flex flex-wrap items-center gap-x-6 gap-y-2"><Stepper name={monthName(month)} last={month >= today().slice(0, 7)} onStep={(by) => setMonth(addMonths(month, by))} />
        <p className="text-sm text-soft">{tr('উ উপস্থিত, আ আধাবেলা, অ অনুপস্থিত, ছু ছুটি, – সাপ্তাহিক বন্ধ', 'P present, H half day, A absent, L leave, – day off')}</p></div>
      <Loaded query={query}>{({ days, rows }) => rows.length ? (
        <div className="scroll-thin overflow-x-auto border-y border-rule bg-white"><table className="w-full border-collapse text-sm whitespace-nowrap">
          <thead><tr className="border-b border-rule bg-ground"><th className="sticky left-0 min-w-32 bg-ground px-3 py-2 text-left font-semibold">{tr('নাম', 'Name')}</th>{Array.from({ length: days }, (_, n) => { const d = `${month}-${String(n + 1).padStart(2, '0')}`; return <th key={n} ref={d === today() ? middle : undefined} className={cx('min-w-7 px-0.5 text-center font-medium', d === today() && 'text-accent')}>{num(n + 1)}</th> })}{[tr('উপস্থিত', 'Present'), tr('অনুপস্থিত', 'Absent'), tr('ছুটি', 'Leave'), tr('দেরি', 'Late'), tr('ওভারটাইম', 'Overtime')].map((h) => <th key={h} className="px-2 text-right font-medium">{h}</th>)}</tr></thead>
          <tbody className="divide-y divide-line">{rows.map((r) => <tr key={r.member_id}><th className="sticky left-0 max-w-40 bg-white px-3 py-2 text-left font-medium">{r.name}</th>{r.days.map((c, n) => <td key={n} className={cx('border-l border-line text-center', c && look[c])}>{letter(c)}</td>)}
            <td className="border-l border-rule px-2 text-right">{num(count(r.days, 'present') + count(r.days, 'half') / 2)}</td><td className="px-2 text-right">{num(count(r.days, 'absent') + count(r.days, 'half') / 2)}</td><td className="px-2 text-right">{num(count(r.days, 'leave'))}</td><td className="px-2 text-right">{num(r.late)}</td><td className="px-2 text-right whitespace-nowrap">{r.overtime_min ? minutes(r.overtime_min) : '–'}</td></tr>)}</tbody>
        </table></div>
      ) : <NoStaff />}</Loaded>
    </>
  )
}

// ---------------------------------------------------------------- shifts

interface Shift { id: number; name: string; from: number; to: number; is_active: boolean }
interface WeekCell { set: boolean; shift_id: number | null; hours: Span | null; leave: boolean }
interface Week { shifts: Shift[]; days: string[]; rows: { member_id: number; name: string; days: WeekCell[] }[] }

/** The week in Bangladesh begins on Saturday. */
const weekStart = (day: string) => addDays(day, -((weekday(day) + 1) % 7))
function ShiftTab() {
  const [from, setFrom] = useState(weekStart(today()))
  const [edit, setEdit] = useState<Shift | 'new' | null>(null)
  const [give, setGive] = useState<{ member?: number; day?: string } | null>(null)
  const query = useQuery({ queryKey: ['week', from], queryFn: () => get<Week>('duty/week', { from }) })
  return (
    <Loaded query={query}>{({ shifts, days, rows }) => (
      <>
        <Part title={tr('শিফটের তালিকা', 'Shifts')} extra={<Button small icon={Plus} onClick={() => setEdit('new')}>{tr('নতুন শিফট', 'New shift')}</Button>}>
          {shifts.length ? <ul className="flex flex-wrap gap-2">{shifts.map((s) => <li key={s.id}><button type="button" onClick={() => setEdit(s)} className={cx('min-h-11 rounded border border-rule bg-white px-4 py-1 text-left leading-tight hover:border-brand hover:text-brand', !s.is_active && 'text-soft line-through')}><span className="block font-semibold">{s.name}</span><span className="text-sm text-soft">{clock(s.from)} – {clock(s.to)}</span></button></li>)}</ul>
            : <p className="max-w-2xl text-soft">{tr('সবাই একই সময়ে কাজ করলে শিফট লাগবে না: পার্লার খোলার সময় বা কর্মচারীর নিজের সময়ই ধরা হবে। আলাদা সময়ে এলে এখানে সকাল বা বিকালের শিফট বানান।', 'If everybody works the same hours you need no shifts: the opening hours, or the person\'s own hours, count. Make a morning or an afternoon shift when hours differ.')}</p>}
        </Part>
        <div className="mb-3 flex flex-wrap items-center justify-between gap-3"><Stepper name={`${date(days[0]!)} – ${date(days[6]!)}`} onStep={(by) => setFrom(addDays(from, 7 * by))} /><Button look="main" onClick={() => setGive({})}>{tr('শিফট বা ছুটির দিন দিন', 'Give a shift or a day off')}</Button></div>
        {rows.length ? (
          <div className="scroll-thin overflow-x-auto border-y border-rule bg-white"><table className="w-full border-collapse text-sm whitespace-nowrap">
            <thead><tr className="border-b border-rule bg-ground"><th className="sticky left-0 min-w-32 bg-ground px-3 py-2 text-left font-semibold">{tr('নাম', 'Name')}</th>{days.map((d) => <th key={d} className={cx('min-w-24 px-2 text-left font-medium', d === today() && 'text-accent')}>{dayName(weekday(d))}<span className="block text-xs font-normal">{date(d)}</span></th>)}</tr></thead>
            <tbody className="divide-y divide-line">{rows.map((r) => <tr key={r.member_id}><th className="sticky left-0 max-w-40 bg-white px-3 py-2 text-left font-medium">{r.name}</th>{r.days.map((c, n) => {
              const shift = shifts.find((s) => s.id === c.shift_id)
              const past = days[n]! < today()
              return <td key={n} className="border-l border-line p-0"><button type="button" disabled={past} onClick={() => setGive({ member: r.member_id, day: days[n] })} className={cx('min-h-13 w-full px-2 py-1 text-left leading-tight enabled:hover:bg-wash disabled:cursor-default', c.leave ? 'bg-run-wash text-run' : c.set ? 'font-semibold' : 'text-soft', past && 'opacity-60')}>{c.leave ? tr('ছুটিতে', 'On leave') : <>{shift && <span className="block">{shift.name}</span>}<span className={cx(shift && 'text-xs font-normal')}>{c.hours ? `${shortClock(c.hours.from)}–${shortClock(c.hours.to)}` : tr('বন্ধ', 'Off')}</span></>}</button></td>
            })}</tr>)}</tbody>
          </table></div>
        ) : <NoStaff />}
        {edit && <ShiftEdit old={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} />}
        {give && <Give week={{ shifts, days, rows }} start={give} onClose={() => setGive(null)} />}
      </>
    )}</Loaded>
  )
}
const mins = (t: string) => +t.slice(0, 2) * 60 + +t.slice(3)
function ShiftEdit({ old, onClose }: { old?: Shift; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [s, setS] = useState(old ?? { name: '', from: 600, to: 960, is_active: true })
  return (
    <Sheet side={false} title={old ? tr('শিফট বদলান', 'Change the shift') : tr('নতুন শিফট', 'New shift')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!s.name.trim() || s.to <= s.from} onClick={() => work(async () => { const body = { name: s.name.trim(), from: s.from, to: s.to, is_active: s.is_active }; await (old ? put(`duty/shifts/${old.id}`, body) : post('duty/shifts', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={s.name} maxLength={60} placeholder={tr('সকালের শিফট', 'Morning shift')} onChange={(e) => setS({ ...s, name: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('শুরু', 'From')}><Input type="time" step={300} value={hhmm(s.from)} onChange={(e) => e.target.value && setS({ ...s, from: mins(e.target.value) })} /></Field><Field label={tr('শেষ', 'Until')} error={s.to <= s.from && tr('শুরুর পরে হতে হবে।', 'Must be after the start.')}><Input type="time" step={300} value={hhmm(Math.min(s.to, 1435))} onChange={(e) => e.target.value && setS({ ...s, to: mins(e.target.value) })} /></Field></div>
        {old && <><Check checked={s.is_active} onChange={(is_active) => setS({ ...s, is_active })}>{tr('শিফটটি চালু আছে', 'The shift is in use')}</Check><p className="text-sm text-soft">{tr('সময় বদলালে আগামীকাল থেকে দেওয়া শিফটগুলোও বদলাবে।', 'New hours also count for shifts given from tomorrow on.')}</p></>}
      </div>
    </Sheet>
  )
}
function Give({ week, start, onClose }: { week: Week; start: { member?: number; day?: string }; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const active = week.shifts.filter((s) => s.is_active)
  const [what, setWhat] = useState<string>(active[0] ? String(active[0].id) : 'off')
  const [people, setPeople] = useState<number[]>(start.member ? [start.member] : [])
  const open = week.days.filter((d) => d >= today())
  const [days, setDays] = useState<string[]>(start.day ? [start.day] : [])
  const flip = <T,>(all: T[], one: T) => (all.includes(one) ? all.filter((x) => x !== one) : [...all, one])
  return (
    <Sheet title={tr('শিফট বা ছুটির দিন', 'Shift or day off')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!people.length || !days.length} onClick={() => work(async () => { await post('duty/roster', { member_ids: people, days, what: what === 'off' || what === 'usual' ? what : 'shift', shift_id: what === 'off' || what === 'usual' ? null : +what }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-5">
        <Choice wrap label={tr('কী দেবেন', 'What')} value={what} onChange={setWhat} options={[...active.map((s) => ({ value: String(s.id), label: `${s.name} (${shortClock(s.from)}–${shortClock(s.to)})` })), { value: 'off', label: tr('ছুটির দিন', 'Day off') }, { value: 'usual', label: tr('নিজের নিয়মিত সময়', 'Their usual hours') }]} />
        <div><p className="mb-1 text-sm font-medium">{tr('কোন দিন', 'Which days')}</p>{open.length ? <div className="flex flex-wrap gap-2">{open.map((d) => <Button key={d} small look={days.includes(d) ? 'main' : 'line'} aria-pressed={days.includes(d)} onClick={() => setDays(flip(days, d))}>{dayName(weekday(d))}, {date(d)}</Button>)}</div> : <p className="text-soft">{tr('এই সপ্তাহ শেষ। সামনের সপ্তাহে যান।', 'This week is over. Go to the next one.')}</p>}</div>
        <div><p className="mb-1 text-sm font-medium">{tr('কার', 'Who')}</p><div className="divide-y divide-line border-y border-line bg-white px-3">{week.rows.map((r) => <Check key={r.member_id} checked={people.includes(r.member_id)} onChange={() => setPeople(flip(people, r.member_id))}>{r.name}</Check>)}</div></div>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- leave

interface AskedLeave extends LeaveRow { member_id: number; name: string; year: number; booked: number }
interface Booked { booking_id: number; name: string; customer: string | null; starts_at: string }
const useLeaves = () => useQuery({ queryKey: ['leaves'], queryFn: () => get<{ leaves: AskedLeave[] }>('duty/leaves') })
export const LeaveTag = ({ status }: { status: LeaveRow['status'] }) => <Tag tone={({ asked: 'wait', approved: 'ok', refused: 'bad' } as const)[status]}>{{ asked: tr('অপেক্ষমাণ', 'Waiting'), approved: tr('মঞ্জুর', 'Approved'), refused: tr('দেওয়া হয়নি', 'Refused') }[status]}</Tag>

function LeaveTab() {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [add, setAdd] = useState(false)
  const [open, setOpen] = useState<AskedLeave | null>(null)
  const [left, setLeft] = useState<Booked[]>([])
  const query = useLeaves()
  const decide = (l: AskedLeave, status: string, is_paid = l.is_paid) => work(async () => { const { booked } = await post<{ booked: Booked[] }>(`duty/leaves/${l.id}`, { status, is_paid }); await refresh(); setOpen(null); setLeft(booked) })
  return (
    <>
      <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><p className="max-w-xl text-soft">{tr('মঞ্জুর করা ছুটির দিনে তাঁকে আর বুক করা যাবে না, বোর্ডে "ছুটিতে" দেখাবে।', 'On days of approved leave nobody can book them, and the board says so.')}</p><Button look="main" icon={Plus} onClick={() => setAdd(true)}>{tr('ছুটি লিখুন', 'Add leave')}</Button></div>
      <Loaded query={query}>{({ leaves }) => leaves.length ? (
        <ul className="divide-y divide-line border-y border-line bg-white">{leaves.map((l) => (
          <li key={l.id}><button type="button" onClick={() => setOpen(l)} className="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-2 text-left leading-snug hover:bg-wash"><span><span className="font-semibold">{l.name}</span><span className="block text-sm">{leaveSpan(l)}</span><span className="block text-sm text-soft">{leaveWord(l.kind)}{!l.is_paid && tr(', বিনা বেতনে', ', unpaid')}{l.reason && ` · ${l.reason}`}</span></span><LeaveTag status={l.status} /></button></li>
        ))}</ul>
      ) : <Empty title={tr('কোনো ছুটি নেই', 'No leave')}>{tr('কর্মচারী নিজের অ্যাপ থেকে ছুটি চাইলে এখানে আসবে।', 'When somebody asks for leave in their app it shows here.')}</Empty>}</Loaded>
      {open && <LeaveView leave={open} busy={busy} mine={open.member_id === boot.me.id && !isOwner(boot)} onDecide={(s, paid) => decide(open, s, paid)} onClose={() => setOpen(null)} />}
      {add && <LeaveAdd onDone={setLeft} onClose={() => setAdd(false)} />}
      {left.length > 0 && <Sheet title={tr('এই দিনগুলোতে বুকিং আছে', 'There are bookings on these days')} onClose={() => setLeft([])}><p className="mb-3">{tr('ছুটি মঞ্জুর হয়েছে। নিচের কাজগুলো অন্য কাউকে দিন অথবা সময় বদলান।', 'The leave is approved. Give this work to somebody else or move it.')}</p><ul className="divide-y divide-line border-y border-line bg-white">{left.map((b, n) => <li key={n}><Link to={`/bookings/${b.booking_id}/edit`} className="block px-4 py-2 leading-snug hover:bg-wash"><span className="font-semibold">{b.customer ?? tr('নাম ছাড়া', 'No name')}</span>, {b.name}<span className="block text-sm text-soft">{dayLabel(b.starts_at.slice(0, 10))}, {clock(b.starts_at)}</span></Link></li>)}</ul></Sheet>}
    </>
  )
}
function LeaveView({ leave: l, busy, mine, onDecide, onClose }: { leave: AskedLeave; busy: boolean; mine: boolean; onDecide: (status: string, paid: boolean) => void; onClose: () => void }) {
  const [paid, setPaid] = useState(l.is_paid)
  const navigate = useNavigate()
  return (
    <Sheet side={false} title={l.name} onClose={onClose} foot={mine ? undefined : l.status === 'approved' ? <Button look="danger" busy={busy} className="grow" onClick={() => onDecide('dropped', paid)}>{tr('ছুটি তুলে নিন', 'Drop the leave')}</Button> : <><Button look="main" busy={busy} className="grow" onClick={() => onDecide('approved', paid)}>{tr('মঞ্জুর করুন', 'Approve')}</Button>{l.status === 'asked' && <Button look="danger" busy={busy} onClick={() => onDecide('refused', paid)}>{tr('দেব না', 'Refuse')}</Button>}</>}>
      <p className="text-lg font-semibold">{leaveSpan(l)}</p><p>{leaveWord(l.kind)}</p>{l.reason && <p className="mt-2 border-l-4 border-accent pl-2">{l.reason}</p>}
      <p className="mt-3 text-sm text-soft">{tr(`এ বছর এখন পর্যন্ত মঞ্জুর হয়েছে ${num(l.year)} দিন।`, `${l.year} days approved so far this year.`)}</p>
      {l.booked > 0 && <p className="mt-2 bg-wait-wash px-3 py-2 text-sm text-wait">{tr(`এই দিনগুলোতে তাঁর ${num(l.booked)}টি কাজ বুক করা আছে।`, `${l.booked} services are booked with them on these days.`)} <button type="button" className="font-semibold underline" onClick={() => navigate(`/?day=${l.from_day}`)}>{tr('বোর্ডে দেখুন', 'See the board')}</button></p>}
      {l.status !== 'approved' && !mine && <Check checked={paid} onChange={setPaid} hint={tr('টিক না থাকলে এই দিনগুলোর বেতন কাটা হবে।', 'Without the tick these days are taken off the salary.')}>{tr('বেতনসহ ছুটি', 'With pay')}</Check>}
    </Sheet>
  )
}
export function LeaveFields({ value: v, onChange }: { value: { from_day: string; to_day: string; kind: LeaveKind; reason: string }; onChange: (v: { from_day: string; to_day: string; kind: LeaveKind; reason: string }) => void }) {
  return (
    <>
      <div className="grid grid-cols-2 gap-3"><Field label={tr('প্রথম দিন', 'First day')}><Input type="date" value={v.from_day} onChange={(e) => e.target.value && onChange({ ...v, from_day: e.target.value, to_day: v.to_day < e.target.value ? e.target.value : v.to_day })} /></Field><Field label={tr('শেষ দিন', 'Last day')}><Input type="date" min={v.from_day} value={v.to_day} onChange={(e) => e.target.value && onChange({ ...v, to_day: e.target.value })} /></Field></div>
      <Field label={tr('ছুটির ধরন', 'Kind of leave')}><Select value={v.kind} onChange={(e) => onChange({ ...v, kind: e.target.value as LeaveKind })}>{(['casual', 'sick', 'festival', 'other'] as const).map((k) => <option key={k} value={k}>{leaveWord(k)}</option>)}</Select></Field>
      <Field label={tr('কারণ (না দিলেও চলে)', 'Reason (optional)')}><Input value={v.reason} maxLength={200} onChange={(e) => onChange({ ...v, reason: e.target.value })} /></Field>
    </>
  )
}
function LeaveAdd({ onDone, onClose }: { onDone: (b: Booked[]) => void; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const people = boot.members.filter((m) => m.is_active && m.role !== 'owner' && m.id !== boot.me.id)
  const [who, setWho] = useState(0)
  const [v, setV] = useState({ from_day: today(), to_day: today(), kind: 'casual' as LeaveKind, reason: '' })
  const [paid, setPaid] = useState(true)
  return (
    <Sheet title={tr('ছুটি লিখুন', 'Add leave')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!who || v.to_day < v.from_day} onClick={() => work(async () => { const { booked } = await post<{ booked: Booked[] }>('duty/leaves', { ...v, member_id: who, reason: v.reason.trim() || null, is_paid: paid }); await refresh(); say(tr('ছুটি লেখা হয়েছে।', 'The leave was added.')); onClose(); onDone(booked) })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কার ছুটি', 'Who')}><Select value={who} onChange={(e) => setWho(+e.target.value)}><option value={0}>{tr('বাছুন', 'Choose')}</option>{people.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
        <LeaveFields value={v} onChange={setV} />
        <Check checked={paid} onChange={setPaid} hint={tr('টিক না থাকলে এই দিনগুলোর বেতন কাটা হবে।', 'Without the tick these days are taken off the salary.')}>{tr('বেতনসহ ছুটি', 'With pay')}</Check>
      </div>
    </Sheet>
  )
}
