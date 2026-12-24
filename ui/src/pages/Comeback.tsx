import { useQuery } from '@tanstack/react-query'
import { CalendarPlus, MessageCircle } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { get, post } from '../lib/api'
import { isBoss, useBoot, useRefresh } from '../lib/boot'
import { date, dayLabel, num, phone, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { comebackText, share } from '../lib/share'
import type { Customer } from '../lib/types'
import { Bar, Body } from '../parts/Shell'
import { Button, Empty, Field, Loaded, Select, Tabs, Tag } from '../parts/ui'

type Kind = 'again' | 'away' | 'birthday'
interface Line { customer: Customer; asked_on: string | null; day: string; spent?: number; visits?: number; service?: string; service_id?: number; due_on?: string }
const TABS = () => [['again', tr('আবার করার সময় হয়েছে', 'Time to come again')], ['away', tr('অনেকদিন আসেনি', 'Not here for long')], ['birthday', tr('জন্মদিন', 'Birthdays')]] as const

/** Whom to ask back, and the message for it. The salon sends it from its own WhatsApp. */
export default function Comeback() {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const [params, setParams] = useSearchParams()
  const kind = (TABS().find(([k]) => k === params.get('tab'))?.[0] ?? 'again') as Kind
  const [offerId, setOffer] = useState(0)
  const query = useQuery({ queryKey: ['comeback', kind], queryFn: () => get<{ days: number; rows: Line[] }>('comeback', { kind }) })
  // An offer that has ended is no invitation, and one for a birthday belongs on that list only.
  const offers = boot.offers.filter((o) => o.is_active && (!o.to_day || o.to_day >= today()) && o.who !== 'new' && (o.who === 'all' || kind === 'birthday'))
  const offer = offers.find((o) => o.id === offerId)
  const tell = async (r: Line) => {
    share(kind, r.customer.phone, comebackText(boot, kind, r.customer, { service: r.service, day: r.day }, offer))
    await post('comeback', { kind, customer_id: r.customer.id, service_id: r.service_id ?? null }).then(refresh, () => {})
  }
  const about = (r: Line) => kind === 'again' ? tr(`${r.service}, শেষ ${date(r.day, true)}। ${r.due_on! < today() ? `সময় হয়েছিল ${date(r.due_on!)}` : r.due_on === today() ? 'আজ সময় হয়েছে' : `সময় হবে ${date(r.due_on!)}`}`, `${r.service}, last on ${date(r.day, true)}. Due ${date(r.due_on!)}`)
    : kind === 'away' ? tr(`শেষ এসেছেন ${date(r.day, true)} · ${num(r.visits!)} বার · মোট ${taka(r.spent!)}`, `Last here ${date(r.day, true)} · ${r.visits} visits · ${taka(r.spent!)} in all`) : dayLabel(r.day)
  return (
    <>
      <Bar title={tr('আবার ডাকুন', 'Ask them back')} />
      <Tabs label={tr('তালিকা', 'Lists')} value={kind} onChange={(t) => setParams({ tab: t }, { replace: true })} tabs={TABS()} />
      <Body>
        <Loaded query={query}>{({ days, rows }) => (
          <>
            <div className="mb-5 flex flex-wrap items-end justify-between gap-4">
              <p className="max-w-xl text-soft">{{ again: tr('যেসব সার্ভিস নিয়মিত লাগে, সেগুলোর সময় হয়ে গেছে বা তিন দিনের মধ্যে হবে।', 'Services that are needed regularly and are due now or within three days.'), away: tr(`${num(days)} দিনের বেশি আসেননি। বেশি খরচ করা কাস্টমার আগে।`, `Not here for more than ${days} days. Those who spent most come first.`), birthday: tr('গত ৩ দিন থেকে সামনের ১৪ দিনের জন্মদিন।', 'Birthdays from 3 days ago to 14 days ahead.') }[kind]}</p>
              {boot.share && rows.length > 0 && offers.length > 0 && <Field label={tr('মেসেজে অফার যোগ করুন', 'Add an offer to the message')} className="w-full sm:w-72"><Select value={offerId} onChange={(e) => setOffer(+e.target.value)}><option value={0}>{tr('অফার ছাড়া', 'No offer')}</option>{offers.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</Select></Field>}
            </div>
            {rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => (
              <li key={`${r.customer.id}-${r.service_id}`} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                <div className="min-w-56 grow basis-72 leading-snug"><p><Link to={`/customers/${r.customer.id}`} className="font-semibold text-brand underline underline-offset-2">{r.customer.name}</Link> <a href={`tel:${r.customer.phone}`} className="ml-1 text-sm whitespace-nowrap text-soft">{phone(r.customer.phone)}</a></p><p className="text-sm text-soft">{about(r)}</p></div>
                {r.asked_on && <Tag tone="plain">{tr(`জানানো হয়েছে ${date(r.asked_on)}`, `Asked ${date(r.asked_on)}`)}</Tag>}
                <div className="flex gap-2">{boot.share && <Button small look={r.asked_on ? 'line' : 'main'} icon={MessageCircle} onClick={() => void tell(r)}>{tr('WhatsApp-এ শেয়ার', 'Share on WhatsApp')}</Button>}<Button small icon={CalendarPlus} aria-label={tr('বুকিং দিন', 'Book')} onClick={() => navigate(`/bookings/new?customer=${r.customer.id}&name=${encodeURIComponent(r.customer.name)}&phone=${r.customer.phone ?? ''}`)} /></div>
              </li>))}</ul>
              : <Empty title={tr('এখন কেউ নেই', 'Nobody right now')}>{kind === 'again' ? tr('সার্ভিসের পাতায় "কত দিন পর আবার" লিখে দিলে সময় হলে কাস্টমারের নাম এখানে আসবে।', 'Say on the page of a service after how many days it is due again, and customers show here in time.') : kind === 'birthday' ? tr('কাস্টমারের পাতায় জন্মদিন লিখলে সময়মতো এখানে দেখা যাবে।', 'Birthdays written with the customers show here in time.') : ''}</Empty>}
            <p className="mt-4 max-w-2xl text-sm text-soft">{tr('যাঁরা মেসেজ চান না, ব্লক করা বা সামনে বুকিং আছে, তাঁদের দেখানো হয় না। বোতাম চাপলে আপনার নিজের WhatsApp খুলবে, পাঠাবেন আপনি।', 'Whoever wants no messages, is blocked or has a booking ahead is left out. The button opens your own WhatsApp, and you press send.')}{isBoss(boot) && kind === 'away' && boot.me.role === 'owner' && <> <Link to="/settings?tab=club" className="font-medium text-brand underline underline-offset-2">{tr('কত দিন তা বদলান', 'Change the days')}</Link></>}</p>
          </>
        )}</Loaded>
      </Body>
    </>
  )
}
