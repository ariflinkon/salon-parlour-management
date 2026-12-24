import { useQuery } from '@tanstack/react-query'
import { ArrowRightLeft, Calculator, Plus } from 'lucide-react'
import { useState } from 'react'
import { get, post, uuid } from '../lib/api'
import { isBoss, isOwner, useBoot, useRefresh } from '../lib/boot'
import { clock, date, num, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { Bar, Body } from '../parts/Shell'
import { SpendSheet, type Kind } from '../parts/Spend'
import { Button, Choice, cx, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Tag, useToast, useWork, Whole } from '../parts/ui'

interface Closing { id: number; expected: number; counted: number; diff: number; is_first: boolean; notes: Record<string, number> | null; taken: number; taken_to: 'bank' | 'owner' | null; note: string | null; day: string; at: string; by: string | null }
interface Drawer { expected: number; closings: Closing[]; kinds: Kind[]; partners: { id: number; name: string }[] }
const NOTES = [1000, 500, 200, 100, 50, 20, 10, 5, 2, 1]

const Diff = ({ c }: { c: Closing }) => c.is_first ? <Tag tone="plain">{tr('শুরুর টাকা', 'Opening money')}</Tag> : c.diff === 0 ? <Tag tone="ok">{tr('মিলেছে', 'It matches')}</Tag> : <Tag tone="bad">{c.diff < 0 ? tr(`${taka(-c.diff)} কম`, `${taka(-c.diff)} short`) : tr(`${taka(c.diff)} বেশি`, `${taka(c.diff)} over`)}</Tag>

export default function Cash() {
  const boot = useBoot()
  const [ask, setAsk] = useState<'count' | 'spend' | 'move' | null>(null)
  const [open, setOpen] = useState<Closing | null>(null)
  const query = useQuery({ queryKey: ['cash'], queryFn: () => get<Drawer>('cash') })
  return (
    <>
      <Bar title={tr('ক্যাশ মেলানো', 'Cash count')} />
      <Body>
        <Loaded query={query}>{({ expected, closings, kinds, partners }) => (
          <>
            <div className="mb-7 flex flex-wrap items-center justify-between gap-4 border-y border-rule bg-white px-5 py-4">
              <div><p className="text-sm text-soft">{closings.length ? tr('হিসাবমতে এখন ক্যাশ বাক্সে থাকার কথা', 'The drawer should hold') : tr('এখনো একবারও গোনা হয়নি', 'Not counted yet')}</p><p className="narrow text-3xl font-bold">{taka(expected)}</p>{closings[0] && <p className="text-sm text-soft">{tr(`শেষ গোনা ${date(closings[0].day)}, ${clock(closings[0].at)}`, `Last counted ${date(closings[0].day)}, ${clock(closings[0].at)}`)}</p>}</div>
              <div className="flex flex-wrap gap-2"><Button look="main" icon={Calculator} onClick={() => setAsk('count')}>{tr('টাকা গুনুন', 'Count it')}</Button><Button icon={Plus} onClick={() => setAsk('spend')}>{tr('খরচ লিখুন', 'Write an expense')}</Button>{isBoss(boot) && <Button icon={ArrowRightLeft} onClick={() => setAsk('move')}>{tr('টাকা সরান', 'Move money')}</Button>}</div>
            </div>
            {!closings.length && <p className="mb-6 max-w-2xl text-soft">{tr('প্রথমবার যা গুনবেন সেটিই শুরুর টাকা ধরা হবে। এরপর প্রতিদিন দোকান বন্ধের আগে গুনলে কম-বেশি সাথে সাথে ধরা পড়বে।', 'What you count first is the opening money. Count every evening after that, and anything missing shows at once.')}</p>}
            {closings.length > 0 && <Part title={isBoss(boot) ? tr('আগের গোনা', 'Earlier counts') : tr('শেষ গোনা', 'The last count')}><ul className="divide-y divide-line border-y border-line bg-white">{closings.map((c) => (
              <li key={c.id}><button type="button" onClick={() => setOpen(c)} className="flex min-h-13 w-full items-center justify-between gap-3 px-4 py-2 text-left hover:bg-wash"><span className="leading-snug"><span className="font-medium">{date(c.day, true)}</span><span className="block text-sm text-soft">{[clock(c.at), c.by, c.taken > 0 && (c.taken_to === 'bank' ? tr(`${taka(c.taken)} ব্যাংকে`, `${taka(c.taken)} to the bank`) : tr(`${taka(c.taken)} মালিক নিয়েছেন`, `${taka(c.taken)} to the owner`)), c.note].filter(Boolean).join(' · ')}</span></span><span className="shrink-0 text-right"><span className="block font-semibold">{taka(c.counted)}</span><Diff c={c} /></span></button></li>))}</ul></Part>}
            {ask === 'count' && <Count expected={expected} first={!closings.length} partners={partners} onClose={() => setAsk(null)} />}
            {ask === 'spend' && <SpendSheet kinds={kinds} onClose={() => setAsk(null)} />}
            {ask === 'move' && <MoveMoney onClose={() => setAsk(null)} />}
          </>
        )}</Loaded>
        {open && <Sheet side={false} title={`${date(open.day, true)}, ${clock(open.at)}`} onClose={() => setOpen(null)}>
          <Rows>{open.notes && NOTES.filter((n) => open.notes![n]).map((n) => <Row key={n} label={`৳${num(n)} × ${num(open.notes![n]!)}`}>{taka(n * open.notes![n]! * 100)}</Row>)}<Row strong label={tr('গোনা হয়েছে', 'Counted')}>{taka(open.counted)}</Row>{!open.is_first && <Row label={tr('হিসাবমতে', 'Expected')}>{taka(open.expected)}</Row>}{open.taken > 0 && <Row label={open.taken_to === 'bank' ? tr('ব্যাংকে গেছে', 'To the bank') : tr('মালিক নিয়েছেন', 'To the owner')}>{taka(open.taken)}</Row>}<Row label={tr('বাক্সে রইল', 'Left in the drawer')}>{taka(open.counted - open.taken)}</Row></Rows>
          <p className="mt-3 flex items-center gap-2"><Diff c={open} />{open.note}</p>
        </Sheet>}
      </Body>
    </>
  )
}

function Count({ expected, first, partners, onClose }: { expected: number; first: boolean; partners: Drawer['partners']; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [way, setWay] = useState<'notes' | 'sum'>('notes')
  const [notes, setNotes] = useState<Record<number, number | null>>({})
  const [sum, setSum] = useState<number | null>(null)
  const [taken, setTaken] = useState<number | null>(null)
  const [to, setTo] = useState<'owner' | 'bank'>('owner')
  const [partner, setPartner] = useState(0)
  const [note, setNote] = useState('')
  const counted = way === 'sum' ? sum : NOTES.some((n) => notes[n] != null) ? NOTES.reduce((s, n) => s + n * (notes[n] ?? 0) * 100, 0) : null
  const diff = (counted ?? 0) - expected
  const over = (taken ?? 0) > (counted ?? 0)
  return (
    <Sheet title={first ? tr('শুরুর টাকা গুনুন', 'Count the opening money') : tr('টাকা গুনুন', 'Count the money')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={counted === null || over} onClick={() => work(async () => {
      await post('cash/close', { uuid: key, counted, notes: way === 'notes' ? Object.fromEntries(NOTES.filter((n) => notes[n]).map((n) => [n, notes[n]])) : null, ...(taken && { taken, taken_to: to, partner_id: to === 'owner' && partner ? partner : null }), note: note.trim() || null })
      await refresh(); say(tr('ক্যাশের হিসাব লেখা হয়েছে।', 'The count was recorded.')); onClose() })}>{tr('গোনা শেষ', 'Finish the count')}</Button>}>
      <div className="space-y-5">
        <Choice label={tr('কীভাবে গুনবেন', 'How to count')} value={way} onChange={setWay} options={[{ value: 'notes', label: tr('নোট ধরে', 'By notes') }, { value: 'sum', label: tr('মোট টাকা', 'Only the sum') }]} />
        {way === 'sum' ? <Field label={tr('মোট কত টাকা', 'Money in the drawer')}><Money value={sum} onChange={setSum} autoFocus /></Field>
          : <ul className="divide-y divide-line border-y border-line bg-white">{NOTES.map((n) => <li key={n} className="grid grid-cols-[4.5rem_1fr_6rem] items-center gap-3 px-4 py-1.5"><span className="font-semibold">৳{num(n)}</span><Whole aria-label={tr(`৳${num(n)} কয়টি`, `How many of ৳${n}`)} value={notes[n] ?? null} onChange={(c) => setNotes({ ...notes, [n]: c })} /><span className={cx('text-right', !notes[n] && 'text-soft')}>{taka(n * (notes[n] ?? 0) * 100)}</span></li>)}</ul>}
        {counted !== null && <Rows><Row strong label={tr('গোনা হয়েছে', 'Counted')}>{taka(counted)}</Row>{!first && <><Row label={tr('হিসাবমতে থাকার কথা', 'Expected')}>{taka(expected)}</Row><Row tone={diff ? 'bad' : 'ok'} label={diff === 0 ? tr('মিলেছে', 'It matches') : diff < 0 ? tr('কম আছে', 'Short') : tr('বেশি আছে', 'Over')}>{diff !== 0 && taka(Math.abs(diff))}</Row></>}</Rows>}
        {!first && counted !== null && diff !== 0 && <p className="text-sm text-soft">{tr('কম বা বেশি হলে আগে আবার গুনুন, আর আজকের সব খরচ লেখা হয়েছে কি না দেখুন। তারপরও না মিললে যা আছে তাই লিখুন।', 'Count again first, and see that every expense of today is written down. If it still differs, record what is there.')}</p>}
        <Field label={tr('বাক্স থেকে কত তুলে নিচ্ছেন (না নিলে খালি)', 'Taken out of the drawer (or empty)')} error={over && tr('যা গোনা হয়েছে তার বেশি তোলা যায় না।', 'That is more than was counted.')}><Money value={taken} onChange={setTaken} /></Field>
        {!!taken && <Choice label={tr('কোথায় গেল', 'Where to')} value={to} onChange={setTo} options={[{ value: 'owner', label: tr('মালিকের কাছে', 'To the owner') }, { value: 'bank', label: tr('ব্যাংকে জমা', 'To the bank') }]} />}
        {!!taken && to === 'owner' && isOwner(boot) && partners.length > 0 && <Field label={tr('কোন অংশীদার নিলেন', 'Which partner')}><Select value={partner} onChange={(e) => setPartner(+e.target.value)}><option value={0}>{tr('নির্দিষ্ট কেউ নন', 'Nobody in particular')}</option>{partners.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>}
        {!!taken && counted !== null && !over && <p className="font-medium">{tr(`বাক্সে থাকবে ${taka(counted - taken)}`, `${taka(counted - taken)} stays in the drawer`)}</p>}
        <Field label={tr('নোট', 'Note')}><Input value={note} maxLength={190} onChange={(e) => setNote(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}

/** From the wallet to the bank, from the bank to the drawer. */
export function MoveMoney({ onClose }: { onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [r, setR] = useState({ from: 'bkash' as Method, to: 'bank' as Method, amount: null as number | null, fee: null as number | null, day: today(), note: '' })
  const set = (c: Partial<typeof r>) => setR((o) => ({ ...o, ...c }))
  const pick = (k: 'from' | 'to', name: string) => <Field label={name}><Select value={r[k]} onChange={(e) => set({ [k]: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
  return (
    <Sheet side={false} title={tr('টাকা সরান', 'Move money')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.amount || r.amount < 100 || r.from === r.to || !r.day} onClick={() => work(async () => { await post('transfers', { uuid: key, ...r, fee: r.fee ?? 0, note: r.note.trim() || null }); await refresh(); say(tr('লেখা হয়েছে।', 'It was recorded.')); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <div className="grid grid-cols-2 gap-3">{pick('from', tr('কোথা থেকে', 'From'))}{pick('to', tr('কোথায়', 'To'))}</div>
        {r.from === r.to && <p className="text-sm text-bad">{tr('দুইটি আলাদা হতে হবে।', 'The two must differ.')}</p>}
        <Field label={tr('কত টাকা', 'Amount')} hint={tr('যেখানে পৌঁছাল সেখানে যা জমা হলো।', 'What arrived.')}><Money value={r.amount} onChange={(amount) => set({ amount })} /></Field>
        <Field label={tr('চার্জ কত কাটল (না কাটলে খালি)', 'Fee (or empty)')}><Money value={r.fee} onChange={(fee) => set({ fee })} /></Field>
        <Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={r.day} onChange={(e) => set({ day: e.target.value })} /></Field>
        <Field label={tr('নোট', 'Note')}><Input value={r.note} maxLength={190} onChange={(e) => set({ note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}
