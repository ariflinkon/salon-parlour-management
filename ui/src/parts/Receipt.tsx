import { Printer } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useBoot } from '../lib/boot'
import { clock, date, num, phone, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Bill, Settings } from '../lib/types'
import { methodWord } from '../lib/words'
import { Button, Choice, cx } from './ui'

type Size = Settings['receipt_size']
const WIDTH: Record<Size, number> = { '58': 58, '80': 80, a4: 210 }

export function Paper({ bill: b, size }: { bill: Partial<Bill>; size: Size }) {
  const boot = useBoot()
  const { salon, settings } = boot
  const big = size === 'a4'
  const line = (label: string, value: string, strong?: boolean) => <div className={cx('flex justify-between gap-2', strong && 'font-bold', strong && (big ? 'text-[13pt]' : 'text-[10.5pt]'))}><span>{label}</span><span className="whitespace-nowrap">{value}</span></div>
  const when = b.issued_at
  return (
    // Printed in black only: a thermal printer has no other colour.
    <div className={cx('bg-white text-black', big ? 'p-[16mm] text-[11pt]' : size === '80' ? 'p-[4mm] text-[9pt] leading-snug' : 'p-[2.5mm] text-[8pt] leading-snug')} style={{ width: `${WIDTH[size]}mm` }}>
      <div className={cx(big ? 'flex items-start justify-between border-b-2 border-black pb-4' : 'text-center')}>
        <div>
          {salon.logo && <img src={salon.logo} alt="" className={cx('object-contain grayscale', big ? 'mb-2 h-[18mm] object-left' : 'mx-auto mb-1 h-[12mm]')} />}
          <p className={cx('font-bold', big ? 'text-[17pt]' : 'text-[12pt] leading-tight')}>{salon.name}</p>
          {salon.address && <p>{salon.address}</p>}
          {salon.phone && <p>{phone(salon.phone)}</p>}
        </div>
        <div className={cx(big ? 'text-right' : 'mt-1 border-y border-dashed border-black py-1')}>
          <p className="font-bold">{b.number ? tr(`বিল নং ${num(b.number)}`, `Bill no. ${b.number}`) : tr('অফলাইন বিল', 'Offline bill') + ' ' + num((b.uuid ?? '').slice(-4).toUpperCase())}</p>
          {when && <p>{date(when.slice(0, 10), true)}, {clock(when)}</p>}
          {b.customer && <p>{b.customer.name}</p>}
          {b.status === 'void' && <p className="font-bold">{tr('বাতিল', 'VOID')}</p>}
        </div>
      </div>
      <table className={cx('w-full border-collapse', big ? 'my-5' : 'my-1.5')}>
        {big && <thead><tr className="border-b border-black text-left"><th className="py-1.5">{tr('বিবরণ', 'Item')}</th><th className="text-right">{tr('পরিমাণ', 'Qty')}</th><th className="text-right">{tr('দর', 'Price')}</th><th className="text-right">{tr('টাকা', 'Amount')}</th></tr></thead>}
        <tbody>
          {(b.items ?? []).map((i) => (
            <tr key={i.id} className={cx('align-top', big && 'border-b border-black/25')}>
              <td className={cx('pr-2', big && 'py-1.5')}>{i.name}{!big && i.qty > 1 && ` × ${num(i.qty)}`}{big && i.staff.length > 0 && <span className="block text-[9pt]">{i.staff.map((s) => s.name).join(', ')}</span>}</td>
              {big && <><td className="py-1.5 text-right">{num(i.qty)}</td><td className="py-1.5 text-right">{taka(i.unit_price)}</td></>}
              <td className={cx('text-right whitespace-nowrap', big && 'py-1.5')}>{taka(i.unit_price * i.qty)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className={cx(big ? 'ml-auto w-[75mm] space-y-1' : 'border-t border-dashed border-black pt-1')}>
        {!!b.discount && line(tr('মোট', 'Subtotal'), taka(b.subtotal!))}
        {!!b.discount && line(tr('ছাড়', 'Discount'), '−' + taka(b.discount))}
        {line(tr('সর্বমোট', 'Total'), taka(b.total!), true)}
        {!!b.tips && line(tr('টিপস', 'Tips'), taka(b.tips))}
        {(b.payments ?? []).filter((p) => p.amount > 0 && p.kind !== 'tip').map((p) => <div key={p.id}>{line(methodWord(p.method), taka(p.amount))}</div>)}
        {!!b.refunded && line(tr('ফেরত', 'Refunded'), taka(b.refunded))}
        {!!b.due && line(tr('বকেয়া', 'Due'), taka(b.due), true)}
      </div>
      <p className={cx('text-center', big ? 'mt-14' : 'mt-2 border-t border-dashed border-black pt-1.5')}>{settings.receipt_note || tr('ধন্যবাদ, আবার আসবেন।', 'Thank you. Please come again.')}</p>
    </div>
  )
}

/** The place for what is printed: it stands beside the app, and on paper it is all there is. */
export function usePrint() {
  const [place] = useState(() => { let d = document.getElementById('print'); if (!d) { d = document.createElement('div'); d.id = 'print'; document.body.append(d) } return d })
  const print = (page: string, margin = '0') => {
    const style = document.createElement('style')
    style.textContent = `@page { size: ${page}; margin: ${margin} }`
    document.head.append(style)
    window.addEventListener('afterprint', () => style.remove(), { once: true })
    window.print()
  }
  return [place, print] as const
}

/** The receipt as it comes out of the printer, with its size, and the button for it. */
export function ReceiptPrint({ bill, now }: { bill: Partial<Bill>; now?: boolean }) {
  const boot = useBoot()
  const [size, setSize] = useState<Size>(boot.settings.receipt_size)
  const paper = useRef<HTMLDivElement>(null)
  const [place, open] = usePrint()
  // A roll has no page height, so the page gets the height of the receipt.
  const print = () => open(size === 'a4' ? 'A4' : `${WIDTH[size]}mm ${Math.ceil((paper.current!.offsetHeight / 96) * 25.4) + 4}mm`)
  useEffect(() => { if (now) { const t = setTimeout(() => void document.fonts.ready.then(print), 250); return () => clearTimeout(t) } }, [])
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        <Choice small label={tr('কাগজের মাপ', 'Paper size')} value={size} onChange={setSize} options={[{ value: '58', label: tr('৫৮ মি.মি.', '58 mm') }, { value: '80', label: tr('৮০ মি.মি.', '80 mm') }, { value: 'a4', label: 'A4' }]} />
        <Button small look="main" icon={Printer} onClick={print}>{tr('প্রিন্ট', 'Print')}</Button>
      </div>
      <div className="overflow-x-auto border border-rule bg-[#ece4e7] p-3 [scrollbar-width:thin]"><div ref={paper} className={cx('mx-auto w-fit', size === 'a4' && '[zoom:0.45]')}><Paper bill={bill} size={size} /></div></div>
      {createPortal(<Paper bill={bill} size={size} />, place)}
    </>
  )
}
