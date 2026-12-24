import { useQuery } from '@tanstack/react-query'
import { Check, MessageCircle, Pencil, Play, ReceiptText, RotateCcw, UserX, X } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router'
import { get, post, uuid } from '../lib/api'
import { memberOf, placeOf, useBoot, useRefresh, itemName } from '../lib/boot'
import { clock, dayLabel, minutes, num, phone, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { bookingText, share } from '../lib/share'
import type { Booking, Method } from '../lib/types'
import { lengthWord, METHODS, methodWord } from '../lib/words'
import { DepositCheck } from './DepositCheck'
import { Ask, Button, Field, Input, Loading, Money, Row, Rows, Select, Sheet, StatusTag, Tag, useToast, useWork } from './ui'

export function BookingSheet({ id, seed, onClose }: { id: number; seed?: Booking; onClose: () => void }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [ask, setAsk] = useState<'cancel' | 'no_show' | 'advance' | null>(null)
  const query = useQuery({ queryKey: ['booking', String(id)], queryFn: () => get<{ booking: Booking }>(`bookings/${id}`), retry: false })
  const b = query.data?.booking ?? seed
  if (!b) return <Sheet title={tr('বুকিং', 'Booking')} onClose={onClose}><Loading /></Sheet>
  const to = (status: string, reason?: string) => post(`bookings/${b.id}/status`, { status, reason, version: b.version }).then(refresh)
  const tell = (event: 'confirm' | 'reminder') => share(event, b.customer?.phone, bookingText(boot, event, b))
  const open = b.status === 'confirmed' || b.status === 'serving' || b.status === 'requested'
  const sum = b.items.reduce((n, i) => n + (i.price ?? 0), 0)
  return (
    <Sheet title={b.customer?.name ?? tr('নাম নেই', 'No name')} onClose={onClose} foot={<>
      {b.status === 'requested' && <>
        <Button look="main" icon={Check} busy={busy} className="grow" onClick={() => work(async () => { await to('confirmed'); say(tr('বুকিং গ্রহণ করা হয়েছে।', 'The booking was accepted.')) })}>{tr('গ্রহণ করুন', 'Accept')}</Button>
        <Button look="danger" icon={X} onClick={() => setAsk('cancel')}>{tr('ফিরিয়ে দিন', 'Decline')}</Button>
      </>}
      {b.status === 'confirmed' && b.day <= today() && <Button icon={Play} busy={busy} onClick={() => work(() => to('serving'))}>{tr('কাজ শুরু', 'Start')}</Button>}
      {(b.status === 'confirmed' || b.status === 'serving' || b.status === 'done') && !b.bill_id && b.day <= today() && <Button look="main" icon={ReceiptText} className="grow" onClick={() => navigate(`/bills/new?booking=${b.id}`)}>{tr('বিল করুন', 'Make the bill')}</Button>}
      {b.bill_id && <Button look="main" icon={ReceiptText} className="grow" onClick={() => navigate(`/bills/${b.bill_id}`)}>{tr('বিল দেখুন', 'See the bill')}</Button>}
      {b.status === 'confirmed' && boot.share && <Button icon={MessageCircle} onClick={() => tell('confirm')}>{tr('WhatsApp-এ শেয়ার', 'Share on WhatsApp')}</Button>}
      {(b.status === 'cancelled' || b.status === 'no_show') && <Button icon={RotateCcw} busy={busy} onClick={() => work(() => to('confirmed'))}>{tr('আবার চালু করুন', 'Bring it back')}</Button>}
    </>}>
      <div className="mb-4 flex flex-wrap items-center gap-2">
        <StatusTag status={b.status} />
        {b.source === 'online' && <Tag tone="plain">{tr('অনলাইন থেকে', 'From the web')}</Tag>}
        {b.source === 'walkin' && <Tag tone="plain">{tr('ওয়াক-ইন', 'Walk-in')}</Tag>}
        {b.series && <Tag tone="plain">{tr('নিয়মিত', 'Repeated')}</Tag>}
        {!!b.no_shows && <Tag tone="bad">{tr(`আগে ${num(b.no_shows)} বার আসেননি`, `No-show ${b.no_shows} times before`)}</Tag>}
      </div>
      <p className="text-lg font-semibold">{dayLabel(b.day)}, {clock(b.starts_at)}</p>
      {b.customer?.phone && <p><a href={`tel:${b.customer.phone}`} className="font-medium text-brand underline underline-offset-2">{phone(b.customer.phone)}</a></p>}
      {b.cancel_reason && <p className="mt-1 text-sm text-bad">{tr('কারণ', 'Reason')}: {b.cancel_reason}</p>}
      {b.want_gender && <p className="mt-1 text-sm text-soft">{b.want_gender === 'female' ? tr('নারী স্টাফ চেয়েছেন', 'Wants a woman') : tr('পুরুষ স্টাফ চেয়েছেন', 'Wants a man')}</p>}
      {b.note && <p className="mt-3 border-l-4 border-accent bg-white px-3 py-2">{b.note}</p>}

      <ul className="my-4 divide-y divide-line border-y border-line bg-white">
        {b.items.map((i) => (
          <li key={i.id} className="flex justify-between gap-3 px-4 py-2.5">
            <div className="leading-snug"><p className="font-semibold">{itemName(boot, i)}{i.length && <span className="font-normal text-soft"> ({lengthWord(i.length)})</span>}</p>
              <p className="text-sm text-soft">{[clock(i.starts_at), minutes(i.work_min + i.wait_min + i.finish_min), memberOf(boot, i.member_id)?.name ?? tr('স্টাফ ঠিক হয়নি', 'No staff yet'), placeOf(boot, i.place_id)?.name].filter(Boolean).join(' · ')}</p></div>
            {i.price !== null && <span className="shrink-0 whitespace-nowrap font-medium">{taka(i.price)}</span>}
          </li>
        ))}
      </ul>
      <Rows>
        {sum > 0 && <Row label={tr('আনুমানিক মোট', 'Expected total')}>{taka(sum)}</Row>}
        {!!b.advance && <Row label={tr('জমা অগ্রিম', 'Advance held')} tone="ok">{taka(b.advance)}</Row>}
      </Rows>
      {b.deposits.map((d) => <DepositCheck key={d.id} deposit={d} />)}
      {(open || b.status === 'done') && (
        <div className="mt-5 flex flex-wrap gap-2">
          {open && <Button small icon={Pencil} onClick={() => navigate(`/bookings/${b.id}/edit`)}>{tr('বদলান', 'Change')}</Button>}
          {b.status === 'confirmed' && b.customer && <Button small onClick={() => setAsk('advance')}>{tr('অগ্রিম নিন', 'Take an advance')}</Button>}
          {b.status === 'serving' && <Button small icon={Check} busy={busy} onClick={() => work(() => to('done'))}>{tr('কাজ শেষ', 'Finished')}</Button>}
          {b.status === 'serving' && <Button small busy={busy} onClick={() => work(() => to('confirmed'))}>{tr('শুরু হয়নি', 'Not started')}</Button>}
          {b.status === 'done' && !b.bill_id && <Button small busy={busy} onClick={() => work(() => to('serving'))}>{tr('কাজ আবার চালু', 'Not finished')}</Button>}
          {b.status === 'confirmed' && b.starts_at <= today() + 'T23:59' && <Button small look="danger" icon={UserX} onClick={() => setAsk('no_show')}>{tr('আসেননি', 'No-show')}</Button>}
          {b.status === 'confirmed' && <Button small look="danger" icon={X} onClick={() => setAsk('cancel')}>{tr('বাতিল করুন', 'Cancel it')}</Button>}
        </div>
      )}
      {ask === 'cancel' && <Ask title={tr('বুকিং বাতিল', 'Cancel the booking')} text={b.advance ? tr(`${taka(b.advance)} অগ্রিম কাস্টমারের নামে জমা থাকবে। ফেরত দিতে হলে কাস্টমারের পাতা থেকে দিন।`, `The advance of ${taka(b.advance)} stays with the customer. To give it back, use the page of the customer.`) : undefined} reason={tr('কারণ', 'Reason')} yes={tr('বাতিল করুন', 'Cancel it')} danger onYes={(why) => to('cancelled', why)} onClose={() => setAsk(null)} />}
      {ask === 'no_show' && <Ask title={tr('কাস্টমার আসেননি?', 'The customer did not come?')} text={tr('এটি কাস্টমারের রেকর্ডে থাকবে এবং সময়টি খালি হবে।', 'This is kept with the customer, and the time becomes free.')} yes={tr('আসেননি', 'No-show')} danger onYes={() => to('no_show')} onClose={() => setAsk(null)} />}
      {ask === 'advance' && <Advance booking={b} onClose={() => setAsk(null)} />}
    </Sheet>
  )
}

function Advance({ booking, onClose }: { booking: Booking; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [amount, setAmount] = useState<number | null>(null)
  const [method, setMethod] = useState<Method>('cash')
  const [trx, setTrx] = useState('')
  return (
    <Sheet side={false} title={tr('অগ্রিম নিন', 'Take an advance')} onClose={onClose} foot={<Button look="main" busy={busy} disabled={!amount || amount < 100} className="grow" onClick={() => work(async () => { await post(`bookings/${booking.id}/advance`, { uuid: key, method, amount, trx: trx.trim() || null }); await refresh(); say(tr('অগ্রিম জমা হয়েছে।', 'The advance was recorded.')); onClose() })}>{amount ? tr(`${taka(amount)} জমা নিন`, `Take ${taka(amount)}`) : tr('জমা নিন', 'Take it')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('টাকা', 'Amount')} hint={tr('কাজ শেষে বিল করার আগ পর্যন্ত এটি আয় নয়, কাস্টমারের জমা।', 'Until the bill is made this is money of the customer, not income.')}><Money value={amount} onChange={setAmount} autoFocus /></Field>
        <Field label={tr('কীভাবে দিলেন', 'Paid with')}><Select value={method} onChange={(e) => setMethod(e.target.value as Method)}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
        {method !== 'cash' && <Field label="TrxID"><Input value={trx} maxLength={60} autoCapitalize="characters" onChange={(e) => setTrx(e.target.value)} /></Field>}
      </div>
    </Sheet>
  )
}
