import { Delete } from 'lucide-react'
import { useEffect, type ReactNode } from 'react'
import { num } from '../lib/format'
import { tr } from '../lib/i18n'
import { cx } from './ui'

/** The digits of a PIN, large enough for a thumb. The keyboard works too. */
export function Keys({ pin, onPin, onGo, corner }: { pin: string; onPin: (pin: string) => void; onGo: () => void; corner: ReactNode }) {
  const add = (d: string) => pin.length < 6 && onPin(pin + d)
  useEffect(() => {
    const key = (e: KeyboardEvent) => { if (/^\d$/.test(e.key)) add(e.key); else if (e.key === 'Backspace') onPin(pin.slice(0, -1)); else if (e.key === 'Enter' && !(e.target instanceof HTMLButtonElement)) onGo() }
    window.addEventListener('keydown', key)
    return () => window.removeEventListener('keydown', key)
  })
  return (
    <div className="grid grid-cols-3 border-t border-l border-line">
      {['1', '2', '3', '4', '5', '6', '7', '8', '9'].map((d) => <button key={d} type="button" className={KEY} onClick={() => add(d)}>{num(d)}</button>)}
      {corner}
      <button type="button" className={KEY} onClick={() => add('0')}>{num('0')}</button>
      <button type="button" className={KEY} aria-label={tr('মুছুন', 'Delete')} onClick={() => onPin(pin.slice(0, -1))}><Delete size={24} aria-hidden /></button>
    </div>
  )
}
export const KEY = 'flex min-h-16 items-center justify-center border-r border-b border-line bg-white text-2xl font-semibold hover:bg-wash active:bg-wash'
export const Dots = ({ n }: { n: number }) => <div className="my-4 flex justify-center gap-3" role="status" aria-label={tr(`${num(n)}টি সংখ্যা দেওয়া হয়েছে`, `${n} digits entered`)}>{Array.from({ length: Math.max(4, n) }, (_, i) => <span key={i} className={cx('size-3.5 border-2 border-brand', i < n && 'bg-brand')} />)}</div>
