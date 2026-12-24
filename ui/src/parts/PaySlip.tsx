import { Printer } from 'lucide-react'
import { createPortal } from 'react-dom'
import { useBoot } from '../lib/boot'
import { date, minutes, monthName, num, phone, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { PayFacts, PayParts, PaySlip } from '../lib/types'
import { OFF, PAY_PARTS, methodWord, payWord } from '../lib/words'
import { usePrint } from './Receipt'
import { Button, Row, Rows } from './ui'

/** What stands behind an amount: days, hours, and what came late from an earlier month. */
function why(part: (typeof PAY_PARTS)[number], f: PayFacts): string | null {
  if (part === 'salary' && f.employed > 0 && f.employed < f.days) return tr(`${num(f.employed)} দিনের`, `${f.employed} days`)
  if (part === 'absent') return [f.absent && tr(`${num(f.absent)} দিন অনুপস্থিত`, `${f.absent} days absent`), f.half && tr(`${num(f.half)} দিন আধাবেলা`, `${f.half} half days`), f.unpaid && tr(`${num(f.unpaid)} দিন বিনা বেতনে ছুটি`, `${f.unpaid} days of unpaid leave`)].filter(Boolean).join(', ') || null
  if (part === 'overtime' && f.overtime_min) return tr(`${minutes(f.overtime_min)}, ঘণ্টায় ${taka(f.overtime_rate)}`, `${minutes(f.overtime_min)} at ${taka(f.overtime_rate)} an hour`)
  if (part === 'commission' && f.commission_before) return tr(`আগের মাসের ${taka(f.commission_before)} সহ`, `with ${taka(f.commission_before)} from before`)
  return null
}

export function PayRows({ pay, facts }: { pay: PayParts; facts: PayFacts }) {
  return (
    <Rows>
      {PAY_PARTS.filter((p) => pay[p] !== 0 || p === 'salary').map((p) => {
        const amount = OFF.includes(p) ? -pay[p] : pay[p]
        const note = why(p, facts)
        return <Row key={p} label={<>{payWord(p)}{note && <span className="block text-xs">{note}</span>}</>}><span className={amount < 0 ? 'text-bad' : undefined}>{taka(amount)}</span></Row>
      })}
      <Row strong label={tr('হাতে পাবেন', 'To be paid')}>{taka(pay.net)}</Row>
    </Rows>
  )
}

/** The slip on paper, half a page of A4 so that it can be signed. */
export function SlipPrint({ slip: s, name }: { slip: PaySlip; name: string }) {
  const { salon } = useBoot()
  const [place, print] = usePrint()
  const paid = s.payments.reduce((n, p) => n + p.amount, 0)
  return (
    <>
      <Button icon={Printer} onClick={() => print('A4')}>{tr('স্লিপ প্রিন্ট', 'Print the slip')}</Button>
      {createPortal(
        <div className="w-[210mm] bg-white p-[16mm] text-[11pt] text-black">
          <div className="flex items-start justify-between border-b-2 border-black pb-3"><div>{salon.logo && <img src={salon.logo} alt="" className="mb-2 h-[16mm] object-contain object-left grayscale" />}<p className="text-[16pt] font-bold">{salon.name}</p><p>{[salon.address, phone(salon.phone)].filter(Boolean).join(', ')}</p></div>
            <div className="text-right"><p className="text-[13pt] font-bold">{tr('বেতনের স্লিপ', 'Pay slip')}</p><p>{monthName(s.month)}</p><p>{tr(`নং ${num(s.number)}`, `No. ${s.number}`)}, {date(s.made_at.slice(0, 10), true)}</p></div></div>
          <p className="my-4 text-[13pt] font-bold">{name}</p>
          <table className="w-full border-collapse"><tbody>{PAY_PARTS.filter((p) => s[p] !== 0 || p === 'salary').map((p) => { const note = why(p, s.facts); return <tr key={p} className="border-b border-black/25"><td className="py-1.5">{payWord(p)}{note && ` (${note})`}</td><td className="text-right">{taka(OFF.includes(p) ? -s[p] : s[p])}</td></tr> })}
            <tr className="text-[13pt] font-bold"><td className="pt-3">{tr('হাতে পাবেন', 'To be paid')}</td><td className="pt-3 text-right">{taka(s.net)}</td></tr>
            {s.payments.filter((p) => p.amount !== 0).map((p) => <tr key={p.id}><td className="pt-1">{date(p.day)}, {methodWord(p.method)}{p.trx && ` ${p.trx}`}</td><td className="text-right">{taka(p.amount)}</td></tr>)}
            {paid > 0 && s.due > 0 && <tr className="font-bold"><td className="pt-1">{tr('বাকি', 'Left')}</td><td className="text-right">{taka(s.due)}</td></tr>}</tbody></table>
          <div className="mt-24 flex justify-between"><p className="w-[60mm] border-t border-black pt-1 text-center">{tr('কর্মচারীর সই', 'Signature of the employee')}</p><p className="w-[60mm] border-t border-black pt-1 text-center">{tr('মালিকের সই', 'Signature of the owner')}</p></div>
        </div>, place)}
    </>
  )
}
