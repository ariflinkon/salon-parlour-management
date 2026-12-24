import { useState } from 'react'
import { post, uuid } from '../lib/api'
import { isBoss, useBoot, useRefresh } from '../lib/boot'
import { monthName, taka, today } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { Button, Field, Input, Money, Select, Sheet, useToast, useWork } from './ui'

export interface Kind { id: number; name: string; name_en: string | null; is_active?: boolean }
export interface MonthlyPlan { id: number; name: string; expense_kind_id: number; amount: number | null; due_day: number; is_active: boolean; paid: boolean }

/** One expense: a kind, a monthly one such as the rent, or VAT that is handed over. The reception writes down only cash of today. */
export function SpendSheet({ kinds, plan, month, vat, onClose }: { kinds: Kind[]; plan?: MonthlyPlan; month?: string; vat?: boolean; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [r, setR] = useState({ kind: 0, amount: plan?.amount ?? null as number | null, method: 'cash' as Method, day: today(), to_name: '', trx: '', note: '' })
  const set = (c: Partial<typeof r>) => setR((o) => ({ ...o, ...c }))
  const boss = isBoss(boot)
  const what = plan ? { expense_plan_id: plan.id, month } : vat ? { is_vat: true } : { expense_kind_id: r.kind }
  return (
    <Sheet side={false} title={plan ? `${plan.name}, ${monthName(month!)}` : vat ? tr('VAT জমা দিলাম', 'VAT handed over') : tr('খরচ লিখুন', 'Write down an expense')} onClose={onClose}
      foot={<Button look="main" className="grow" busy={busy} disabled={!r.amount || r.amount < 100 || !r.day || (!plan && !vat && !r.kind)} onClick={() => work(async () => { await post('expenses', { uuid: key, ...what, method: r.method, amount: r.amount, day: r.day, to_name: r.to_name.trim() || null, trx: r.trx.trim() || null, note: r.note.trim() || null }); await refresh(); say(tr('খরচ লেখা হয়েছে।', 'It was recorded.')); onClose() })}>{r.amount ? tr(`${taka(r.amount)} লিখুন`, `Record ${taka(r.amount)}`) : tr('লিখুন', 'Record')}</Button>}>
      <div className="space-y-4">
        {!plan && !vat && <Field label={tr('কীসের খরচ', 'What for')}><Select value={r.kind} onChange={(e) => set({ kind: +e.target.value })}><option value={0}>{tr('বাছুন', 'Choose')}</option>{kinds.filter((k) => k.is_active !== false).map((k) => <option key={k.id} value={k.id}>{named(k)}</option>)}</Select></Field>}
        <Field label={tr('টাকা', 'Amount')}><Money value={r.amount} onChange={(amount) => set({ amount })} /></Field>
        {boss && <div className="grid grid-cols-2 gap-3"><Field label={tr('কীভাবে দিলেন', 'Paid with')}><Select value={r.method} onChange={(e) => set({ method: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field><Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={r.day} onChange={(e) => set({ day: e.target.value })} /></Field></div>}
        {r.method !== 'cash' && <Field label="TrxID"><Input value={r.trx} maxLength={60} autoCapitalize="characters" onChange={(e) => set({ trx: e.target.value })} /></Field>}
        {!vat && <Field label={tr('কাকে দিলেন (না দিলেও চলে)', 'Paid to (optional)')}><Input value={r.to_name} maxLength={120} onChange={(e) => set({ to_name: e.target.value })} /></Field>}
        <Field label={tr('নোট (না দিলেও চলে)', 'Note (optional)')}><Input value={r.note} maxLength={190} onChange={(e) => set({ note: e.target.value })} /></Field>
        {!boss && <p className="text-sm text-soft">{tr('টাকা আজকের ক্যাশ বাক্স থেকে কমবে।', 'It is taken from the drawer today.')}</p>}
      </div>
    </Sheet>
  )
}
