import { Printer } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { createPortal } from 'react-dom'
import { useBoot } from '../lib/boot'
import { clock, date, num, percent, phone, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Bill, GiftCard, Settings } from '../lib/types'
import { methodWord } from '../lib/words'
import { Button, Choice, cx, useWork } from './ui'

type Size = Settings['receipt_size']
const WIDTH: Record<Size, number> = { '58': 58, '80': 80, a4: 210 }

export function Paper({ bill: b, size }: { bill: Partial<Bill>; size: Size }) {
  const boot = useBoot()
  const { salon, settings } = boot
  const big = size === 'a4'
  const line = (label: string, value: string, strong?: boolean) => <div className={cx('flex justify-between gap-2', strong && 'font-bold', strong && (big ? 'text-[13pt]' : 'text-[10.5pt]'))}><span>{label}</span><span className="whitespace-nowrap">{value}</span></div>
  const when = b.issued_at
  const hand = (b.discount ?? 0) - (b.offers ?? []).reduce((n, o) => n + o.amount, 0)
  return (
    // Printed in black only: a thermal printer has no other colour.
    <div className={cx('bg-white text-black', big ? 'p-[16mm] text-[11pt]' : size === '80' ? 'p-[4mm] text-[9pt] leading-snug' : 'p-[2.5mm] text-[8pt] leading-snug')} style={{ width: `${WIDTH[size]}mm` }}>
      <div className={cx(big ? 'flex items-start justify-between border-b-2 border-black pb-4' : 'text-center')}>
        <div>
          {salon.logo && <img src={salon.logo} alt="" className={cx('object-contain grayscale', big ? 'mb-2 h-[18mm] object-left' : 'mx-auto mb-1 h-[12mm]')} />}
          <p className={cx('font-bold', big ? 'text-[17pt]' : 'text-[12pt] leading-tight')}>{salon.name}</p>
          {boot.branches.length > 1 && <p>{boot.branch.name}</p>}
          {(boot.branch.address ?? salon.address) && <p>{boot.branch.address ?? salon.address}</p>}
          {(boot.branch.phone ?? salon.phone) && <p>{phone(boot.branch.phone ?? salon.phone)}</p>}
          {settings.vat.on && settings.vat.bin && <p>BIN {settings.vat.bin}</p>}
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
              <td className={cx('pr-2', big && 'py-1.5')}>{i.name}{!big && i.qty > 1 && ` × ${num(i.qty)}`}{i.by_pass && tr(' (প্যাকেজ থেকে)', ' (from the package)')}{big && i.staff.length > 0 && <span className="block text-[9pt]">{i.staff.map((s) => s.name).join(', ')}</span>}</td>
              {big && <><td className="py-1.5 text-right">{num(i.qty)}</td><td className="py-1.5 text-right">{taka(i.unit_price)}</td></>}
              <td className={cx('text-right whitespace-nowrap', big && 'py-1.5')}>{taka(i.unit_price * i.qty)}</td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className={cx(big ? 'ml-auto w-[75mm] space-y-1' : 'border-t border-dashed border-black pt-1')}>
        {(!!b.discount || !!b.added) && line(tr('মোট', 'Subtotal'), taka(b.subtotal!))}
        {(b.offers ?? []).map((o) => <div key={o.kind}>{line(o.kind === 'points' ? tr('পয়েন্ট', 'Points') : o.name, '−' + taka(o.amount))}</div>)}
        {hand > 0 && line(tr('ছাড়', 'Discount'), '−' + taka(hand))}
        {!!b.vat && !!b.added && line(`VAT ${percent(settings.vat.rate)}`, taka(b.vat))}
        {line(tr('সর্বমোট', 'Total'), taka(b.total!), true)}
        {!!b.vat && !b.added && line(tr('এর মধ্যে VAT', 'VAT in it'), taka(b.vat))}
        {!!b.tips && line(tr('টিপস', 'Tips'), taka(b.tips))}
        {(b.payments ?? []).filter((p) => p.amount > 0 && p.kind !== 'tip').map((p) => <div key={p.id}>{line(methodWord(p.method), taka(p.amount))}</div>)}
        {!!b.refunded && line(tr('ফেরত', 'Refunded'), taka(b.refunded))}
        {!!b.due && line(tr('বকেয়া', 'Due'), taka(b.due), true)}
      </div>
      {(b.cards ?? []).map((c) => <p key={c.id} className="mt-2 border border-black px-2 py-1 text-center">{tr('গিফট কার্ড', 'Gift card')} {taka(c.value)}<span className="block font-bold tracking-widest">{c.code}</span>{c.ends_on && tr(`${date(c.ends_on, true)} পর্যন্ত`, `until ${date(c.ends_on, true)}`)}</p>)}
      <p className={cx('text-center', big ? 'mt-14' : 'mt-2 border-t border-dashed border-black pt-1.5')}>{settings.receipt_note || tr('ধন্যবাদ, আবার আসবেন।', 'Thank you. Please come again.')}</p>
    </div>
  )
}

/** A gift card on a postcard, with the salon's own name and logo. */
export function GiftPaper({ card: c }: { card: GiftCard }) {
  const { salon, branch } = useBoot()
  return (
    <div className="flex h-[104mm] w-[148mm] flex-col justify-between border-[1.2mm] border-double border-black bg-white p-[9mm] text-[10.5pt] text-black">
      <div className="flex items-start justify-between gap-4"><div><p className="text-[17pt] leading-tight font-bold">{salon.name}</p><p>{tr('গিফট কার্ড', 'Gift card')}</p></div>{salon.logo && <img src={salon.logo} alt="" className="h-[16mm] max-w-[34mm] object-contain" />}</div>
      <div>{c.to_name && <p className="text-[13pt] font-semibold">{c.to_name}</p>}{c.message && <p className="mt-1 whitespace-pre-line">{c.message}</p>}</div>
      <div className="flex items-end justify-between gap-4 border-t border-black pt-[3mm]"><p className="text-[24pt] leading-none font-bold">{taka(c.value)}</p><div className="text-right"><p className="text-[14pt] leading-tight font-bold tracking-[0.18em]">{c.code}</p><p className="text-[8.5pt]">{c.ends_on && tr(`${date(c.ends_on, true)} পর্যন্ত। `, `Good until ${date(c.ends_on, true)}. `)}{phone(branch.phone ?? salon.phone)}</p></div></div>
    </div>
  )
}

/** The place for what is printed: it stands beside the app, and on paper it is all there is. */
export function usePrint() {
  const [place] = useState(() => document.createElement('div'))
  useEffect(() => {
    let all = document.getElementById('print')
    if (!all) { all = document.createElement('div'); all.id = 'print'; document.body.append(all) }
    all.append(place)
    return () => place.remove()
  }, [place])
  /** Only what this place holds is printed, though the page may have more papers. A phone goes on at once, so `done` waits for the printer. */
  const print = (page: string, margin = '0', done?: () => void) => {
    if (__APP__) {
      // The page of a phone has no window.print, so our plugin opens the print window of the phone with the same page.
      place.dataset.now = ''
      const [width, height] = [...page.matchAll(/([\d.]+)mm/g)].map((m) => Number(m[1]))
      const style = document.createElement('style')
      style.textContent = `@page { margin: ${margin} }`
      document.head.append(style)
      void import('../lib/app').then((m) => m.Paper.print({ name: document.title, width, height })).catch(() => {}).finally(() => { style.remove(); delete place.dataset.now; done?.() })
      return
    }
    const style = document.createElement('style')
    style.textContent = `@page { size: ${page}; margin: ${margin} }`
    document.head.append(style)
    place.dataset.now = ''
    window.addEventListener('afterprint', () => { style.remove(); delete place.dataset.now; done?.() }, { once: true })
    window.print()
  }
  return [place, print] as const
}

/** The Bluetooth printer of the phone app, once one was chosen on the page "this device". The print window of a phone does not know those. */
function useSmallPrinter(bill: Partial<Bill>) {
  const boot = useBoot()
  const [busy, work] = useWork()
  const [to, setTo] = useState<{ name: string } | null>(null)
  useEffect(() => { if (__APP__) void import('../lib/printer').then((m) => setTo(m.canPrint() ? m.printer() : null)) }, [])
  if (!__APP__ || !to) return null
  return { busy, go: () => { void work(async () => {
    const [{ printer, send }, { bytesOf, draw, receiptLines }] = await Promise.all([import('../lib/printer'), import('../lib/roll')])
    const at = printer()
    if (at) await send(at, bytesOf(await draw(receiptLines(boot, bill), at.roll, boot.salon.logo)))
  }); return true } }
}

/** The receipt as it comes out of the printer, with its size, and the button for it. */
export function ReceiptPrint({ bill, now }: { bill: Partial<Bill>; now?: boolean }) {
  const boot = useBoot()
  const [size, setSize] = useState<Size>(boot.settings.receipt_size)
  const paper = useRef<HTMLDivElement>(null)
  const [place, open] = usePrint()
  const small = useSmallPrinter(bill)
  // A roll has no page height, so the page gets the height of the receipt.
  const print = () => small?.go() ?? open(size === 'a4' ? 'A4' : `${WIDTH[size]}mm ${Math.ceil((paper.current!.offsetHeight / 96) * 25.4) + 4}mm`)
  useEffect(() => { if (now) { const t = setTimeout(() => void document.fonts.ready.then(print), 250); return () => clearTimeout(t) } }, [])
  return (
    <>
      <div className="mb-3 flex flex-wrap items-center gap-2">
        {!small && <Choice small label={tr('কাগজের মাপ', 'Paper size')} value={size} onChange={setSize} options={[{ value: '58', label: tr('৫৮ মি.মি.', '58 mm') }, { value: '80', label: tr('৮০ মি.মি.', '80 mm') }, { value: 'a4', label: 'A4' }]} />}
        <Button small look="main" icon={Printer} busy={small?.busy} onClick={print}>{tr('প্রিন্ট', 'Print')}</Button>
        {small && <Button small onClick={() => open('A4')}>{tr('A4 বা PDF', 'A4 or PDF')}</Button>}
      </div>
      <div className="overflow-x-auto border border-rule bg-[#ece4e7] p-3 [scrollbar-width:thin]"><div ref={paper} className={cx('mx-auto w-fit', size === 'a4' && '[zoom:0.45]')}><Paper bill={bill} size={size} /></div></div>
      {createPortal(<Paper bill={bill} size={small ? 'a4' : size} />, place)}
    </>
  )
}
