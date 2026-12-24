import { Printer } from 'lucide-react'
import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useBoot } from '../lib/boot'
import { date, num } from '../lib/format'
import { tr } from '../lib/i18n'
import { usePrint } from './Receipt'
import { Button, Choice, cx, Field, Sheet, Whole } from './ui'

export interface Label { name: string; code?: string | null; expires_on?: string | null; container?: { number: number; opened_on: string; use_by: string | null } | null }
const SIZES = { '40x25': [40, 25], '50x30': [50, 30], '50x25': [50, 25] } as const
type Size = keyof typeof SIZES
const KEY = 'salon_label'

function Sticker({ label: l, size }: { label: Label; size: Size }) {
  const { salon } = useBoot()
  const [w, h] = SIZES[size]
  const row = (a: string, b: string, strong?: boolean) => <p className="flex justify-between gap-1"><span className="whitespace-nowrap">{a}</span><span className={cx('whitespace-nowrap', strong && 'font-bold')}>{b}</span></p>
  return (
    // Millimetres and black only, for a small thermal printer.
    <div className="flex flex-col justify-between overflow-hidden bg-white p-[1.5mm] text-[6.5pt] leading-[1.15] text-black" style={{ width: `${w}mm`, height: `${h}mm`, breakAfter: 'page' }}>
      <p className="line-clamp-2 text-[8pt] leading-[1.1] font-bold">{l.name}</p>
      <div>
        {l.container && row(tr('খোলা', 'Opened'), date(l.container.opened_on, true))}
        {(l.container ? l.container.use_by : l.expires_on) && <div className="text-[8pt]">{row(l.container ? tr('শেষ তারিখ', 'Use by') : tr('মেয়াদ', 'Expires'), date((l.container ? l.container.use_by : l.expires_on)!, true), true)}</div>}
        {l.code && row(tr('ব্যাচ', 'Batch'), l.code)}
        <p className="flex justify-between gap-1 border-t border-black pt-[0.4mm]"><span className="truncate">{salon.name}</span>{l.container && <span className="font-bold whitespace-nowrap">{tr(`কৌটা ${num(l.container.number)}`, `No. ${l.container.number}`)}</span>}</p>
      </div>
    </div>
  )
}

/** A sticker for a small pot or an open tube: what it is, and until when it may be used. */
export function LabelSheet({ label, onClose }: { label: Label; onClose: () => void }) {
  const [size, setSize] = useState<Size>(() => { const old = localStorage.getItem(KEY); return old && old in SIZES ? (old as Size) : '40x25' })
  const [copies, setCopies] = useState<number | null>(1)
  const [place, print] = usePrint()
  const [w, h] = SIZES[size]
  const many = Math.min(50, copies ?? 0)
  return (
    <Sheet side={false} title={tr('লেবেল প্রিন্ট', 'Print labels')} onClose={onClose} foot={<Button look="main" icon={Printer} className="grow" disabled={!many} onClick={() => print(`${w}mm ${h}mm`)}>{tr('প্রিন্ট করুন', 'Print')}</Button>}>
      <div className="space-y-4">
        <Choice small label={tr('লেবেলের মাপ', 'Size of the label')} value={size} onChange={(s) => { localStorage.setItem(KEY, s); setSize(s) }} options={(Object.keys(SIZES) as Size[]).map((s) => ({ value: s, label: tr(`${num(s.replace('x', '×'))} মি.মি.`, `${s.replace('x', '×')} mm`) }))} />
        <div className="flex justify-center border border-rule bg-[#ece4e7] p-4"><div className="[zoom:1.7]"><Sticker label={label} size={size} /></div></div>
        <Field label={tr('কয়টি লেবেল', 'How many')} hint={tr('লেবেল প্রিন্টারে একই মাপের রোল থাকতে হবে। সর্বোচ্চ ৫০টি।', 'The printer needs a roll of the same size. 50 at most.')}><Whole value={copies} onChange={setCopies} /></Field>
      </div>
      {createPortal(<>{Array.from({ length: many }, (_, n) => <Sticker key={n} label={label} size={size} />)}</>, place)}
    </Sheet>
  )
}
