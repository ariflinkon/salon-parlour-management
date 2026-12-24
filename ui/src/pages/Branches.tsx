import { useQuery } from '@tanstack/react-query'
import { ArrowRight, Pencil, Plus } from 'lucide-react'
import { useState } from 'react'
import { useNavigate } from 'react-router'
import { get, post, put } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { clock, date, num, phone, taka } from '../lib/format'
import { tr } from '../lib/i18n'
import type { BranchRow, Role } from '../lib/types'
import { roleWord } from '../lib/words'
import { useEnter } from '../parts/branch'
import { Bar, Body } from '../parts/Shell'
import { Area, Button, Check, cx, Empty, Field, Input, Loaded, Part, Select, Sheet, Tag, useWork } from '../parts/ui'

interface Person { id: number; name: string; role: Role; branch_id: number }
interface People { members: Person[]; moves: { id: number; product: string; packs: number; cost: number; from: string; to: string; by: string | null; at: string }[] }

export default function Branches() {
  const boot = useBoot()
  const navigate = useNavigate()
  const [edit, setEdit] = useState<BranchRow | 'new' | null>(null)
  const [move, setMove] = useState<Person | null>(null)
  const [busy, enter] = useEnter()
  const query = useQuery({ queryKey: ['branches'], queryFn: () => get<People>('branches/people') })
  const many = boot.branches.filter((b) => b.is_active).length > 1
  return (
    <>
      <Bar title={tr('শাখা ও বদলি', 'Branches and transfers')} />
      <Body>
        <Part title={tr('শাখা', 'Branches')} extra={<Button small look="main" icon={Plus} onClick={() => setEdit('new')}>{tr('নতুন শাখা', 'New branch')}</Button>}>
          <ul className="divide-y divide-line border-y border-line bg-white">{boot.branches.map((b) => (
            <li key={b.id} className={cx('flex flex-wrap items-center gap-3 px-4 py-3', !b.is_active && 'text-soft')}><div className="min-w-48 grow leading-snug"><p className="font-semibold">{b.name}</p><p className="text-sm text-soft">{[b.address, phone(b.phone)].filter(Boolean).join(' · ') || tr('ঠিকানা লেখা নেই, তাই পার্লারের ঠিকানা দেখাবে', 'No address, so that of the salon is shown')}</p></div>
              {!b.is_active ? <Tag tone="plain">{tr('বন্ধ', 'Closed')}</Tag> : b.id === boot.branch.id ? <Tag tone="ok">{tr('এখন দেখছেন', 'You are here')}</Tag> : <Button small busy={busy} onClick={() => enter(b)}>{tr('এই শাখায় যান', 'Go there')}</Button>}<Button small look="quiet" icon={Pencil} aria-label={tr(`${b.name} বদলান`, `Change ${b.name}`)} onClick={() => setEdit(b)} /></li>))}</ul>
          <p className="mt-2 max-w-2xl text-sm text-soft">{tr('প্রতিটি শাখার বোর্ড, বিল, ক্যাশ, স্টক ও কর্মচারী আলাদা। কাস্টমার, সার্ভিস, প্যাকেজ ও অফার সব শাখায় এক।', 'Each branch has its own board, bills, drawer, stock and staff. Customers, services, packages and offers are shared.')}</p>
        </Part>
        <Loaded query={query}>{({ members, moves }) => many || moves.length ? (
          <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
            <Part title={tr('কে কোন শাখায়', 'Who works where')}>{boot.branches.filter((b) => members.some((m) => m.branch_id === b.id)).map((b) => <div key={b.id} className="mb-4"><p className="mb-1 font-medium text-accent">{b.name}</p><ul className="divide-y divide-line border-y border-line bg-white">{members.filter((m) => m.branch_id === b.id).map((m) => <li key={m.id} className="flex min-h-12 items-center justify-between gap-3 px-4"><span><span className="font-medium">{m.name}</span> <span className="text-sm text-soft">{roleWord(m.role)}</span></span>{m.role !== 'owner' && many && <Button small onClick={() => setMove(m)}>{tr('বদলি', 'Transfer')}</Button>}</li>)}</ul></div>)}</Part>
            <Part title={tr('মাল বদলি', 'Stock between branches')} extra={many && <Button small onClick={() => navigate('/stock')}>{tr('স্টক থেকে পাঠান', 'Send from the stock')}</Button>}>{moves.length ? <ul className="divide-y divide-line border-y border-line bg-white">{moves.map((m) => <li key={m.id} className="flex items-start justify-between gap-3 px-4 py-2.5"><span className="leading-snug"><span className="font-medium">{m.product}, {tr(`${num(m.packs)} প্যাক`, `${m.packs} packs`)}</span><span className="flex flex-wrap items-center gap-1 text-sm">{m.from}<ArrowRight size={15} className="text-accent" aria-label={tr('থেকে', 'to')} />{m.to}</span><span className="block text-sm text-soft">{[date(m.at.slice(0, 10)), clock(m.at), m.by].filter(Boolean).join(', ')}</span></span><span className="shrink-0 text-soft">{taka(m.cost)}</span></li>)}</ul> : <Empty title={tr('এখনো মাল বদলি হয়নি', 'Nothing was sent yet')}>{tr('স্টকের পাতায় পণ্য খুলে না খোলা প্যাকের পাশে "অন্য শাখায়" চাপুন।', 'Open a product in the stock and press "To another branch" beside an unopened pack.')}</Empty>}</Part>
          </div>
        ) : null}</Loaded>
        {edit && <BranchEdit old={edit === 'new' ? undefined : edit} onClose={() => setEdit(null)} />}
        {move && <Transfer who={move} onClose={() => setMove(null)} />}
      </Body>
    </>
  )
}

function BranchEdit({ old, onClose }: { old?: BranchRow; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ name: old?.name ?? '', address: old?.address ?? '', phone: old?.phone ?? '', is_active: old?.is_active ?? true })
  return (
    <Sheet side={false} title={old ? old.name : tr('নতুন শাখা', 'New branch')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.name.trim()} onClick={() => work(async () => { const body = { ...r, name: r.name.trim(), address: r.address.trim() || null, phone: r.phone.trim() || null }; await (old ? put(`branches/${old.id}`, body) : post('branches', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('শাখার নাম', 'Name')}><Input value={r.name} maxLength={80} placeholder={tr('ধানমন্ডি শাখা', 'Dhanmondi branch')} onChange={(e) => setR({ ...r, name: e.target.value })} /></Field>
        <Field label={tr('ঠিকানা', 'Address')} hint={tr('এই শাখার রসিদ ও বুকিং পেজে থাকবে।', 'Shown on the receipts and the booking page of this branch.')}><Area value={r.address} maxLength={200} onChange={(e) => setR({ ...r, address: e.target.value })} /></Field>
        <Field label={tr('ফোন', 'Phone')}><Input inputMode="tel" value={r.phone} maxLength={20} onChange={(e) => setR({ ...r, phone: e.target.value })} /></Field>
        {old ? <Check checked={r.is_active} onChange={(is_active) => setR({ ...r, is_active })} hint={tr('বন্ধ করার আগে সবাইকে বদলি করতে হবে। পুরনো হিসাব থেকে যাবে।', 'Everybody must be transferred before it closes. The accounts stay.')}>{tr('শাখাটি চালু', 'The branch is open')}</Check> : <p className="text-sm text-soft">{tr('নতুন শাখায় কয়েকটি চেয়ার ও এখনকার সময়সূচি বসানো থাকবে, পরে সেখানে গিয়ে বদলাতে পারবেন।', 'It starts with a few chairs and the present opening hours, which you can change there.')}</p>}
      </div>
    </Sheet>
  )
}

function Transfer({ who, onClose }: { who: Person; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [to, setTo] = useState(0)
  return (
    <Sheet side={false} title={tr(`${who.name}-এর বদলি`, `Transfer ${who.name}`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!to} onClick={() => work(async () => { await post(`members/${who.id}/branch`, { branch_id: to }); await refresh(); onClose() })}>{tr('বদলি করুন', 'Transfer')}</Button>}>
      <Field label={tr('কোন শাখায়', 'To which branch')}><Select value={to} onChange={(e) => setTo(+e.target.value)}><option value={0}>{tr('বাছুন', 'Choose')}</option>{boot.branches.filter((b) => b.is_active && b.id !== who.branch_id).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field>
      <p className="mt-3 text-sm text-soft">{tr('আগের কাজ, কমিশন ও বেতন আগের শাখার হিসাবেই থাকবে। সামনে বুকিং থাকলে আগে সেগুলো অন্য কাউকে দিতে হবে।', 'Past work, commission and wages stay with the old branch. Bookings ahead must be given to somebody else first.')}</p>
    </Sheet>
  )
}
