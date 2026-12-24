import { useQuery, useQueryClient } from '@tanstack/react-query'
import { BellRing } from 'lucide-react'
import { useEffect, useState } from 'react'
import { Link } from 'react-router'
import { get, post } from '../lib/api'
import { useBoot } from '../lib/boot'
import { clock, dayLabel, num, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import { canPush, startPush, stopPush, subscription } from '../lib/push'
import { Bar, Body } from '../parts/Shell'
import { Button, cx, Empty, Loaded, Part, useToast, useWork } from '../parts/ui'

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
  const query = useQuery({ queryKey: ['notices'], queryFn: () => get<{ key: string; rows: Notice[] }>('notices'), staleTime: Infinity, gcTime: 0 })
  const fresh = query.data?.rows.some((r) => r.new)
  // They are seen now. The marks stay on this visit, only the number in the menu goes.
  useEffect(() => { if (fresh) void post('notices/read').then(() => client.invalidateQueries({ queryKey: ['boot'] }), () => {}) }, [fresh])
  return (
    <>
      <Bar title={tr('সতর্কতা', 'Notices')} />
      <Body>
        <Loaded query={query}>{({ key, rows }) => (
          <>
            <Push of={key} />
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

function Push({ of }: { of: string }) {
  const say = useToast()
  const [on, setOn] = useState<boolean | null>(null)
  const [busy, work] = useWork()
  useEffect(() => { void subscription().then((s) => setOn(!!s), () => setOn(false)) }, [])
  if (!canPush()) return <p className="mb-6 border-l-4 border-accent bg-white px-4 py-3 text-soft">{tr('এই ব্রাউজারে পেজ বন্ধ থাকলে নোটিফিকেশন আসবে না। iPhone হলে আগে শেয়ার মেনু থেকে "Add to Home Screen" করে সেখান থেকে খুলুন।', 'This browser cannot show notifications while the page is closed. On an iPhone, first choose "Add to Home Screen" and open it from there.')}</p>
  if (on === null) return null
  return (
    <Part title={tr('এই ডিভাইসে নোটিফিকেশন', 'Notifications on this device')}>
      <div className="flex flex-wrap items-center justify-between gap-3 border-y border-line bg-white px-4 py-3"><p>{on ? tr('চালু আছে। অ্যাপ বন্ধ থাকলেও জানাবে।', 'On. You are told even when the app is closed.') : tr('বন্ধ আছে। চালু করলে অ্যাপ না খুলেও জানতে পারবেন।', 'Off. Turn it on to be told without opening the app.')}</p>
        {on ? <Button small busy={busy} onClick={() => work(async () => { await stopPush(); setOn(false) })}>{tr('বন্ধ করুন', 'Turn off')}</Button> : <Button small look="main" icon={BellRing} busy={busy} onClick={() => work(async () => { const yes = await startPush(of); setOn(yes); yes ? say(tr('নোটিফিকেশন চালু হয়েছে।', 'Notifications are on.')) : say(tr('ব্রাউজার অনুমতি দেয়নি। ব্রাউজারের সাইট সেটিংস থেকে নোটিফিকেশন চালু করুন।', 'The browser did not allow it. Allow notifications in its site settings.'), 'bad') })}>{tr('চালু করুন', 'Turn on')}</Button>}</div>
    </Part>
  )
}
