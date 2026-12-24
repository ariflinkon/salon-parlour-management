import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect } from 'react'
import { Link } from 'react-router'
import { get, post } from '../lib/api'
import { useBoot } from '../lib/boot'
import { clock, dayLabel, num, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import { PushSwitch } from '../parts/PushSwitch'
import { Bar, Body } from '../parts/Shell'
import { cx, Empty, Loaded } from '../parts/ui'

interface Notice { id: number; kind: 'void' | 'refund' | 'discount' | 'cash' | 'expense'; data: { bill_id?: number; number?: number; amount?: number; of?: number; reason?: string | null; diff?: number; counted?: number; expected?: number }; who: string | null; branch: string | null; at: string; new: boolean }

function words({ kind, data: d }: Notice) {
  const money = taka(d.amount ?? 0)
  const bill = num(d.number ?? '')
  return {
    void: tr(`বিল নং ${bill} বাতিল করেছেন (${money})`, `Voided bill no. ${bill} (${money})`),
    refund: tr(`বিল নং ${bill} থেকে ${money} ফেরত দিয়েছেন`, `Refunded ${money} of bill no. ${bill}`),
    discount: tr(`বিল নং ${bill}-এ ${taka(d.of ?? 0)} টাকার কাজে ${money} ছাড় দিয়েছেন`, `Gave ${money} off ${taka(d.of ?? 0)} on bill no. ${bill}`),
    cash: (d.diff ?? 0) < 0 ? tr(`ক্যাশ গুনে ${taka(-(d.diff ?? 0))} কম পেয়েছেন`, `Counted the drawer: ${taka(-(d.diff ?? 0))} short`) : tr(`ক্যাশ গুনে ${taka(d.diff ?? 0)} বেশি পেয়েছেন`, `Counted the drawer: ${taka(d.diff ?? 0)} over`),
    expense: tr(`${money} টাকার খরচ ফিরিয়ে নিয়েছেন`, `Took back an expense of ${money}`),
  }[kind]
}

export default function Notices() {
  const boot = useBoot()
  const client = useQueryClient()
  const query = useQuery({ queryKey: ['notices'], queryFn: () => get<{ rows: Notice[] }>('notices'), staleTime: Infinity, gcTime: 0 })
  const fresh = query.data?.rows.some((r) => r.new)
  // They are seen now. The marks stay on this visit, only the number in the menu goes.
  useEffect(() => { if (fresh) void post('notices/read').then(() => client.invalidateQueries({ queryKey: ['boot'] }), () => {}) }, [fresh])
  return (
    <>
      <Bar title={tr('সতর্কতা', 'Notices')} />
      <Body>
        <Loaded query={query}>{({ rows }) => (
          <>
            <PushSwitch />
            {rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => (
              <li key={r.id} className={cx('border-l-4 px-4 py-3 leading-snug', r.new ? 'border-l-accent' : 'border-l-transparent')}><p><span className="font-semibold">{r.who ?? tr('সিস্টেম', 'System')}</span> {words(r)}</p>
                <p className="text-sm text-soft">{[dayLabel(r.at.slice(0, 10)), clock(r.at), boot.branches.length > 1 && r.branch, r.data.reason].filter(Boolean).join(' · ')}{r.data.bill_id && <> · <Link to={`/bills/${r.data.bill_id}`} className="font-medium text-brand underline underline-offset-2">{tr('বিল দেখুন', 'See the bill')}</Link></>}</p></li>))}</ul>
              : <Empty title={tr('এখনো কোনো সতর্কতা নেই', 'No notices')}>{tr('কেউ বিল বাতিল করলে, টাকা ফেরত দিলে, বড় ছাড় দিলে বা ক্যাশ না মিললে এখানে দেখা যাবে।', 'When somebody voids a bill, refunds, gives a large discount, or the drawer does not match, it shows here.')}</Empty>}
            <p className="mt-4 text-sm text-soft">{tr('আপনার নিজের করা কাজের জন্য সতর্কতা আসে না।', 'What you do yourself makes no notice.')} <Link to="/settings?tab=alerts" className="font-medium text-brand underline underline-offset-2">{tr('কোনগুলো জানাবে তা ঠিক করুন', 'Choose what to be told')}</Link></p>
          </>
        )}</Loaded>
      </Body>
    </>
  )
}
