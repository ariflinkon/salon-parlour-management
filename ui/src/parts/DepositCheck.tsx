import { useState } from 'react'
import { post } from '../lib/api'
import { useRefresh } from '../lib/boot'
import { taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Deposit } from '../lib/types'
import { methodWord } from '../lib/words'
import { Button, Field, Money, Tag, useToast, useWork } from './ui'

/** A TrxID a customer sent. Somebody looks into the wallet of the salon and says whether the money is there. */
export function DepositCheck({ deposit: d }: { deposit: Deposit }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [amount, setAmount] = useState<number | null>(d.amount)
  const answer = (accept: boolean) => work(async () => {
    await post(`deposits/${d.id}`, { accept, ...(accept && { amount }) })
    await refresh()
    say(accept ? tr('অগ্রিম জমা হয়েছে।', 'The advance was recorded.') : tr('TrxID বাতিল করা হয়েছে।', 'The TrxID was refused.'))
  })
  return (
    <div className="mt-4 border border-rule bg-white px-4 py-3">
      <div className="flex flex-wrap items-center justify-between gap-2"><p className="font-semibold">{methodWord(d.method)}: {taka(d.amount)}</p><Tag tone={d.status === 'waiting' ? 'wait' : d.status === 'verified' ? 'ok' : 'bad'}>{d.status === 'waiting' ? tr('যাচাই বাকি', 'To check') : d.status === 'verified' ? tr('যাচাই হয়েছে', 'Checked') : tr('পাওয়া যায়নি', 'Not found')}</Tag></div>
      <p className="mt-1">TrxID: <strong className="tracking-wide select-all">{d.trx}</strong></p>
      {d.status === 'waiting' && <>
        <p className="mt-1 text-sm text-soft">{tr('আপনার অ্যাপে এই TrxID ও টাকার অঙ্ক মিলিয়ে দেখুন।', 'Look for this TrxID and amount in your wallet app.')}</p>
        <div className="mt-2 flex flex-wrap items-end gap-2">
          <Field label={tr('আসলে পাওয়া টাকা', 'Amount received')} className="w-36"><Money value={amount} onChange={setAmount} /></Field>
          <Button look="main" busy={busy} disabled={!amount || amount < 100} onClick={() => answer(true)}>{tr('টাকা পেয়েছি', 'It has arrived')}</Button>
          <Button look="danger" busy={busy} onClick={() => answer(false)}>{tr('পাইনি', 'Not there')}</Button>
        </div>
      </>}
    </div>
  )
}
