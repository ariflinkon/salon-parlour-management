import { useQuery } from '@tanstack/react-query'
import { Calculator } from 'lucide-react'
import { useState } from 'react'
import { Link } from 'react-router'
import { get } from '../lib/api'
import { isBoss, useBoot } from '../lib/boot'
import { dayLabel, num, taka, today } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Method, Status } from '../lib/types'
import { methodWord, statusWord } from '../lib/words'
import { Bar, Body } from '../parts/Shell'
import { Empty, Input, Loaded, Part, Row, Rows } from '../parts/ui'

interface Sheet {
  day: string
  methods: { method: Method; in: number; out: number; net: number }[]
  received: number; advances: number; dues: number; tips: number; returned: number
  income: { service: number; product: number; other: number; discount: number; refund: number; club: number; vat: number; net: number }
  new_due: number; advance_change: number; prepaid: number; vat: number; bills: number; voids: number; bookings: Partial<Record<Status, number>>; tokens: number
  more: { kind: 'rental' | 'supplier' | 'purchase' | 'slip' | 'staff' | 'expense' | 'transfer' | 'closing' | 'partner'; method: Method; amount: number }[]
  people?: { member_id: number; name: string; count: number; amount: number }[]
}

export default function DayPage() {
  const boot = useBoot()
  const [day, setDay] = useState(today())
  const sheet = useQuery({ queryKey: ['day', day], queryFn: () => get<Sheet>('day', { day }) })
  return (
    <>
      <Bar title={tr('দিনের হিসাব', 'Day sheet')}><Link to="/cash" className="inline-flex min-h-9 items-center gap-2 rounded border border-rule bg-white px-3 text-sm font-semibold hover:border-brand hover:text-brand"><Calculator size={17} aria-hidden />{tr('ক্যাশ মেলান', 'Count the cash')}</Link></Bar>
      <Body>
        <div className="mb-5 flex items-center justify-between gap-3"><p className="text-lg font-semibold">{dayLabel(day)}</p>{isBoss(boot) && <Input type="date" aria-label={tr('দিন', 'Day')} className="w-44!" max={today()} value={day} onChange={(e) => e.target.value && setDay(e.target.value)} />}</div>
        <Loaded query={sheet}>{(s) => (
          <>
            <div className="mb-7 grid border-y border-rule bg-white sm:grid-cols-3 sm:divide-x sm:divide-line max-sm:divide-y max-sm:divide-line">
              {[[tr('হাতে আসা টাকা', 'Money received'), s.received, tr('সব মাধ্যম মিলিয়ে, ফেরত বাদে', 'All methods, less what was paid back')], [tr('আজকের আয়', 'Income of the day'), s.income.net, tr('ছাড় ও ফেরত বাদে, অগ্রিম ছাড়া', 'After discounts and refunds, without advances')], [tr('নতুন বকেয়া', 'Change in dues'), s.new_due, tr('দিন শেষে বকেয়া কত বাড়ল বা কমল', 'How much more or less is owed')]].map(([label, amount, hint]) => (
                <div key={String(label)} className="px-5 py-4"><p className="text-sm text-soft">{label}</p><p className="narrow text-2xl font-bold">{taka(Number(amount))}</p><p className="text-xs text-soft">{hint}</p></div>
              ))}
            </div>
            <div className="grid gap-x-9 desk:grid-cols-2">
              <div>
                <Part title={tr('কোন মাধ্যমে কত', 'By method')}>{s.methods.length ? <Rows>{s.methods.map((m) => <Row key={m.method} label={methodWord(m.method)}>{m.out < 0 && <span className="mr-3 text-sm text-bad">{tr(`ফেরত ${taka(-m.out)}`, `Out ${taka(-m.out)}`)}</span>}{taka(m.net)}</Row>)}</Rows> : <Empty title={tr('এই দিনে টাকা আসেনি', 'No money on this day')} />}</Part>
                {s.more.length > 0 && <Part title={tr('অন্য লেনদেন', 'Other money')}><Rows>{s.more.map((m) => <Row key={m.kind + m.method} label={<>{{ rental: tr('ভাড়ার জামানত', 'Deposits for rentals'), supplier: tr('সাপ্লায়ার', 'Suppliers'), purchase: tr('কেনাকাটা', 'Purchases'), slip: tr('বেতন', 'Wages'), staff: tr('কর্মচারী', 'Staff'), expense: tr('খরচ', 'Expenses'), transfer: tr('সরানো টাকা', 'Moved money'), closing: tr('ক্যাশ গোনা', 'Cash count'), partner: tr('অংশীদার', 'Partners') }[m.kind]} <span className="text-sm">{methodWord(m.method)}</span></>} tone={m.amount < 0 ? 'bad' : undefined}>{taka(m.amount)}</Row>)}</Rows><p className="mt-1.5 text-sm text-soft">{tr('এগুলো আয় বা উপরের টাকার মধ্যে ধরা হয়নি।', 'Not counted in the income or the money above.')}</p></Part>}
                <Part title={tr('টাকার মধ্যে আছে', 'Part of this money')}><Rows><Row label={tr('অগ্রিম', 'Advances')}>{taka(s.advances)}</Row><Row label={tr('পুরনো বকেয়া আদায়', 'Dues collected')}>{taka(s.dues)}</Row><Row label={tr('টিপস (কর্মচারীর)', 'Tips (of the staff)')}>{taka(s.tips)}</Row><Row label={tr('ফেরত দেওয়া', 'Paid back')}>{taka(s.returned)}</Row></Rows></Part>
              </div>
              <div>
                <Part title={tr('আয়ের হিসাব', 'Income')}><Rows><Row label={tr('সার্ভিস', 'Services')}>{taka(s.income.service)}</Row><Row label={tr('পণ্য', 'Products')}>{taka(s.income.product)}</Row>{s.income.other !== 0 && <Row label={tr('যাতায়াত, ভাড়া ও ফি', 'Travel, rentals and fees')}>{taka(s.income.other)}</Row>}{s.income.club !== 0 && <Row label={tr('মেম্বারশিপ ও মেয়াদ শেষ প্যাকেজ', 'Memberships and expired packages')}>{taka(s.income.club)}</Row>}<Row label={tr('ছাড়', 'Discounts')}>{taka(-s.income.discount)}</Row><Row label={tr('ফেরত', 'Refunds')}>{taka(-s.income.refund)}</Row>{s.income.vat !== 0 && <Row label={tr('দামের ভেতরের VAT', 'VAT inside the prices')}>{taka(-s.income.vat)}</Row>}<Row strong label={tr('আয়', 'Income')}>{taka(s.income.net)}</Row></Rows>{(s.prepaid !== 0 || s.vat !== 0) && <Rows className="border-t-0">{s.prepaid !== 0 && <Row label={tr('আগে টাকা, পরে সেবা (দায়)', 'Paid for later service (owed)')}>{taka(s.prepaid)}</Row>}{s.vat !== 0 && <Row label={tr('VAT (সরকারের)', 'VAT (not yours)')}>{taka(s.vat)}</Row>}</Rows>}</Part>
                <Part title={tr('কাজ', 'Work')}><Rows><Row label={tr('বিল', 'Bills')}>{num(s.bills)}{s.voids > 0 && <span className="ml-2 text-sm text-bad">{tr(`বাতিল ${num(s.voids)}`, `Void ${s.voids}`)}</span>}</Row><Row label={tr('ওয়াক-ইন', 'Walk-ins')}>{num(s.tokens)}</Row>{Object.entries(s.bookings).map(([k, n]) => <Row key={k} label={tr(`বুকিং, ${statusWord(k as Status)}`, `Bookings, ${statusWord(k as Status)}`)}>{num(n)}</Row>)}</Rows></Part>
              </div>
            </div>
            {s.people && s.people.length > 0 && <Part title={tr('কর্মচারী অনুযায়ী কাজ', 'Work by person')}><Rows>{s.people.map((p) => <Row key={p.member_id} label={<>{p.name} <span className="text-sm">({num(p.count)})</span></>}>{taka(p.amount)}</Row>)}</Rows></Part>}
          </>
        )}</Loaded>
      </Body>
    </>
  )
}
