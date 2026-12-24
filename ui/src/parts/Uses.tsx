import { useState } from 'react'
import { post } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { amount, num } from '../lib/format'
import { tr } from '../lib/i18n'
import type { BillLine, Unit } from '../lib/types'
import { Button, Field, Input, Qty, Select, Sheet, useWork } from './ui'

export interface UseRow { product_id: number; planned: number; used: number | null; reason: string | null }
export interface Good { id: number; name: string; unit: Unit }

/** What was taken for one service. More than the recipe allows needs a reason, which the server asks for as well. */
export function UsesEdit({ rows, goods, onChange, limit }: { rows: UseRow[]; goods: Good[]; onChange: (rows: UseRow[]) => void; limit?: number }) {
  const set = (id: number, c: Partial<UseRow>) => onChange(rows.map((r) => (r.product_id === id ? { ...r, ...c } : r)))
  const more = goods.filter((g) => !rows.some((r) => r.product_id === g.id))
  return (
    <div className="space-y-4">
      {rows.map((r) => {
        const good = goods.find((g) => g.id === r.product_id)
        if (!good) return null
        const over = r.planned > 0 && (r.used ?? 0) > (limit === undefined ? r.planned : r.planned * (1 + limit / 10000))
        return (
          <div key={r.product_id} className="border-y border-line bg-white px-4 py-3">
            <Field label={<span className="text-base font-semibold">{good.name}</span>} hint={r.planned > 0 ? tr(`রেসিপিতে ${amount(r.planned, good.unit)}`, `Recipe: ${amount(r.planned, good.unit)}`) : tr('রেসিপিতে নেই', 'Not in the recipe')}><Qty unit={good.unit} value={r.used} onChange={(used) => set(r.product_id, { used })} /></Field>
            {(over || r.reason) && <Field className="mt-2" label={tr('বেশি লাগার কারণ', 'Why it was more')}><Input value={r.reason ?? ''} maxLength={190} placeholder={tr('যেমন: চুল খুব ঘন', 'For example: very thick hair')} onChange={(e) => set(r.product_id, { reason: e.target.value })} /></Field>}
          </div>
        )
      })}
      {more.length > 0 && <Select aria-label={tr('আরেকটি পণ্য', 'Another product')} value="" onChange={(e) => onChange([...rows, { product_id: +e.target.value, planned: 0, used: null, reason: null }])}><option value="">{rows.length ? tr('আরেকটি পণ্য যোগ করুন', 'Add another product') : tr('কোন পণ্য লেগেছে', 'Which product was used')}</option>{more.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}</Select>}
    </div>
  )
}
export const usesBody = (rows: UseRow[]) => ({ rows: rows.filter((r) => r.used !== null).map((r) => ({ product_id: r.product_id, used: r.used, reason: r.reason?.trim() || null })) })

/** Put right on a bill, at the counter. */
export function LineUses({ line, onClose }: { line: BillLine; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [rows, setRows] = useState<UseRow[]>(() => (line.uses ?? []).map((u) => ({ ...u })))
  return (
    <Sheet title={tr(`${line.name}: কী লেগেছে`, `${line.name}: what it took`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!rows.some((r) => r.used !== null)} onClick={() => work(async () => { await post(`bill-items/${line.id}/uses`, usesBody(rows)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <UsesEdit rows={rows} onChange={setRows} limit={boot.settings.overuse} goods={boot.products.filter((p) => p.purpose !== 'sale' && (p.is_active || rows.some((r) => r.product_id === p.id)))} />
      <p className="mt-3 text-sm text-soft">{tr(`রেসিপির চেয়ে ${num(boot.settings.overuse / 100)}%-এর বেশি লাগলে কারণ লিখতে হবে। স্টক সাথে সাথে ঠিক হয়ে যাবে।`, `More than ${boot.settings.overuse / 100}% above the recipe needs a reason. The stock follows at once.`)}</p>
    </Sheet>
  )
}
