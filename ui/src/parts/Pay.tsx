import { useState, type ReactNode } from 'react'
import { uuid } from '../lib/api'
import { taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Method } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { Button, Field, Input, Money, Select, Sheet, useWork } from './ui'

/** One payment: how much, how, and its TrxID. The key stays the same while the sheet is open, so a second tap is not a second payment. */
export function PaySheet({ title, hint, start, most, out, note, onPay, onClose }: { title: string; /** Money that leaves the salon. */ out?: boolean; /** Asks for a word about it. */ note?: string; hint?: ReactNode; start: number | null; most?: number; onPay: (body: { uuid: string; method: Method; amount: number; trx: string | null; note?: string | null }) => Promise<unknown>; onClose: () => void }) {
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState(start)
  const [method, setMethod] = useState<Method>('cash')
  const [trx, setTrx] = useState('')
  const [word, setWord] = useState('')
  const over = most !== undefined && (amount ?? 0) > most
  return (
    <Sheet side={false} title={title} onClose={onClose} foot={<Button look="main" busy={busy} disabled={!amount || amount < 100 || over} className="grow" onClick={() => work(async () => { await onPay({ uuid: key, method, amount: amount!, trx: trx.trim() || null, ...(note && { note: word.trim() || null }) }); onClose() })}>{amount ? (out ? tr(`${taka(amount)} দিন`, `Pay ${taka(amount)}`) : tr(`${taka(amount)} জমা নিন`, `Take ${taka(amount)}`)) : out ? tr('দিন', 'Pay') : tr('জমা নিন', 'Take it')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('টাকা', 'Amount')} hint={hint} error={over && tr(`সর্বোচ্চ ${taka(most!)}`, `At most ${taka(most!)}`)}><Money value={amount} onChange={setAmount} autoFocus /></Field>
        <Field label={out ? tr('কীভাবে দিচ্ছেন', 'Paid with') : tr('কীভাবে দিলেন', 'Paid with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
        {method !== 'cash' && <Field label="TrxID"><Input value={trx} maxLength={60} autoCapitalize="characters" onChange={(e) => setTrx(e.target.value)} /></Field>}
        {note && <Field label={note}><Input value={word} maxLength={190} onChange={(e) => setWord(e.target.value)} /></Field>}
      </div>
    </Sheet>
  )
}
