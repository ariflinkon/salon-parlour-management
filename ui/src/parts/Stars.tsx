import { Star } from 'lucide-react'
import { num } from '../lib/format'
import { tr } from '../lib/i18n'
import { cx } from './ui'

export const Stars = ({ n, className }: { n: number; className?: string }) => <span className={cx('inline-flex text-accent', className)} role="img" aria-label={tr(`৫-এর মধ্যে ${num(n)}`, `${n} of 5`)}>{[1, 2, 3, 4, 5].map((x) => <Star key={x} size={16} aria-hidden fill={x <= n ? 'currentColor' : 'none'} strokeWidth={1.6} />)}</span>

const word = (n: number) => [tr('খুব খারাপ', 'Very poor'), tr('ভালো হয়নি', 'Poor'), tr('মোটামুটি', 'Fair'), tr('ভালো', 'Good'), tr('খুব ভালো', 'Very good')][n - 1]

/** Five stars to press for each service, large enough for a thumb. */
export function StarPick({ items, value, onChange }: { items: { id: number; name: string; staff: string[] }[]; value: Record<number, number>; onChange: (v: Record<number, number>) => void }) {
  return (
    <ul className="divide-y divide-line border-y border-line bg-white">{items.map((i) => (
      <li key={i.id} className="px-4 py-3"><p className="text-lg font-semibold">{i.name}</p><p className="text-sm text-soft">{i.staff.join(', ')}</p>
        <div role="radiogroup" aria-label={i.name} className="mt-1 -ml-2 flex flex-wrap items-center">{[1, 2, 3, 4, 5].map((n) => <button key={n} type="button" role="radio" aria-checked={value[i.id] === n} aria-label={tr(`${num(n)} তারা, ${word(n)}`, `${n} stars, ${word(n)}`)} onClick={() => onChange({ ...value, [i.id]: n })} className="p-2 text-accent"><Star size={30} aria-hidden strokeWidth={1.5} fill={n <= (value[i.id] ?? 0) ? 'currentColor' : 'none'} /></button>)}<span className={cx('ml-2 font-medium', !value[i.id] && 'invisible')}>{word(value[i.id] ?? 1)}</span></div></li>
    ))}</ul>
  )
}
