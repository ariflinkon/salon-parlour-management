import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { post, put } from '../lib/api'
import { isOwner, serviceOf, useBoot, useRefresh } from '../lib/boot'
import { cleanPhone, minutes, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { priceOf } from '../lib/money'
import type { AreaRow, EventKind, Package } from '../lib/types'
import { EVENTS, eventWord } from '../lib/words'
import { ServicePick } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Area, Button, Check, Choice, cx, Empty, Field, Input, Money, Part, Sheet, Tag, useToast, useWork, Whole } from '../parts/ui'

const Off = () => <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag>
const sumOf = (p: Pick<Package, 'items'>) => p.items.reduce((n, i) => n + i.price, 0)

/** Packages, areas and, for the owner, the rules of bridal work and home visits. */
export default function BridalSetup() {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [pack, setPack] = useState<Package | 'new' | null>(null)
  const [area, setArea] = useState<AreaRow | 'new' | null>(null)
  const ready = boot.services.some((s) => s.name === 'বিয়ের মেকআপ')
  return (
    <>
      <Bar title={tr('ব্রাইডাল ও হোম সেটআপ', 'Bridal and home setup')} />
      <Body><div className="max-w-3xl">
        {!ready && <div className="mb-7 border-l-4 border-accent bg-white px-4 py-3"><p className="font-semibold">{tr('তালিকায় ব্রাইডাল সার্ভিস নেই', 'There are no bridal services in your list')}</p><p className="mb-3 text-sm text-soft">{tr('বিয়ে, হলুদ, আকদ, বউভাত ও ট্রায়াল মেকআপ একসাথে যোগ হবে। পরে দাম দেবেন।', 'Adds make-up for the wedding, holud, akd, reception and trial. You set the prices.')}</p><Button look="main" busy={busy} onClick={() => work(async () => { await post('bridal-services'); await refresh() })}>{tr('রেডি তালিকা যোগ করুন', 'Add the ready list')}</Button></div>}
        <Part title={tr('ব্রাইডাল প্যাকেজ', 'Bridal packages')} extra={<Button small icon={Plus} onClick={() => setPack('new')}>{tr('নতুন প্যাকেজ', 'New package')}</Button>}>
          {boot.packages.length ? <ul className="divide-y divide-line border-y border-line bg-white">{boot.packages.map((p) => <li key={p.id}><button type="button" onClick={() => setPack(p)} className={cx('flex w-full items-center gap-4 px-4 py-2.5 text-left hover:bg-wash', !p.is_active && 'text-soft')}><span className="grow leading-snug"><span className="font-semibold">{p.name}</span> {!p.is_active && <Off />}<span className="block text-sm text-soft">{EVENTS.filter((e) => p.items.some((i) => i.event === e)).map((e) => `${eventWord(e)}: ${p.items.filter((i) => i.event === e).map((i) => serviceOf(boot, i.service_id)).map((s) => (s ? named(s) : '')).join(', ')}`).join(' · ')}</span></span><span className="font-semibold">{taka(sumOf(p))}</span></button></li>)}</ul>
            : <Empty title={tr('এখনো কোনো প্যাকেজ নেই', 'No packages yet')}>{tr('প্যাকেজ বানিয়ে রাখলে কোটেশন এক ক্লিকে ভরে যায়।', 'With packages a quotation is filled in with one click.')}</Empty>}
        </Part>
        <Part title={tr('হোম সার্ভিসের এলাকা', 'Areas for home visits')} extra={<Button small icon={Plus} onClick={() => setArea('new')}>{tr('নতুন এলাকা', 'New area')}</Button>}>
          {boot.areas.length ? <ul className="divide-y divide-line border-y border-line bg-white">{boot.areas.map((a) => <li key={a.id}><button type="button" onClick={() => setArea(a)} className={cx('flex min-h-12 w-full items-center gap-4 px-4 text-left hover:bg-wash', !a.is_active && 'text-soft')}><span className="grow font-medium">{a.name} {!a.is_active && <Off />}</span><span className="text-sm text-soft">{tr(`যেতে ${minutes(a.travel_min)}`, `${minutes(a.travel_min)} one way`)}</span><span className="w-20 text-right font-semibold">{taka(a.charge)}</span></button></li>)}</ul>
            : <Empty title={tr('এখনো কোনো এলাকা নেই', 'No areas yet')}>{tr('কোন এলাকায় যেতে কত টাকা ও কত সময়, লিখে রাখুন। স্টাফের যাওয়া-আসার সময়ও তখন বোর্ডে আটকে থাকবে।', 'Enter what each area costs and how long it takes. The way there and back is then kept free on the board.')}</Empty>}
        </Part>
        {isOwner(boot) && <Rules />}
      </div></Body>
      {pack && <PackageEdit old={pack === 'new' ? undefined : pack} onClose={() => setPack(null)} />}
      {area && <AreaEdit old={area === 'new' ? undefined : area} onClose={() => setArea(null)} />}
    </>
  )
}

function Rules() {
  const { settings: s } = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ most: s.bridal_per_day, advance: (s.bridal_advance / 100) as number | null, days: s.quote_days as number | null, terms: s.bridal_terms, checks: s.bridal_checks.join('\n'), kit: s.home_kit.join('\n'), name: s.home_contact.name ?? '', phone: s.home_contact.phone ?? '' })
  const set = (c: Partial<typeof row>) => setRow((r) => ({ ...r, ...c }))
  const lines = (text: string) => text.split('\n').map((t) => t.trim()).filter(Boolean)
  const badPhone = !!row.phone.trim() && !cleanPhone(row.phone)
  const bad = row.most === 0 || (row.advance ?? 0) > 100 || !row.days || Object.values(row.terms).some((t) => !t.trim()) || badPhone
  return (
    <>
      <Part title={tr('ব্রাইডাল নিয়ম', 'Bridal rules')}>
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-3">
            <Field label={tr('দিনে সর্বোচ্চ কয়জন ব্রাইড', 'Most brides a day')} hint={tr('খালি রাখলে সীমা নেই', 'Empty: no limit')}><Whole value={row.most} onChange={(most) => set({ most })} /></Field>
            <Field label={tr('অগ্রিম, শতকরা', 'Advance in percent')}><Whole value={row.advance} onChange={(advance) => set({ advance })} /></Field>
            <Field label={tr('কোটেশনের মেয়াদ, দিন', 'Quotation stands, days')}><Whole value={row.days} onChange={(days) => set({ days })} /></Field>
          </div>
          {([['cancel', tr('বাতিলের শর্ত', 'Terms of cancelling')], ['change', tr('তারিখ বদলের শর্ত', 'Terms of changing the date')], ['refund', tr('টাকা ফেরতের শর্ত', 'Terms of refunds')]] as const).map(([k, name]) => <Field key={k} label={name}><Area value={row.terms[k]} maxLength={1000} onChange={(e) => set({ terms: { ...row.terms, [k]: e.target.value } })} /></Field>)}
          <Field label={tr('প্রতি ফাইলের কাজের তালিকা', 'Checklist of every file')} hint={tr('এক লাইনে একটি', 'One in each line')}><Area rows={6} value={row.checks} onChange={(e) => set({ checks: e.target.value })} /></Field>
        </div>
      </Part>
      <Part title={tr('হোম সার্ভিসের নিয়ম', 'Rules of home visits')}>
        <div className="space-y-4">
          <Field label={tr('সাথে যা যাবে', 'What goes along')} hint={tr('এক লাইনে একটি', 'One in each line')}><Area rows={6} value={row.kit} onChange={(e) => set({ kit: e.target.value })} /></Field>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label={tr('বিপদে স্টাফ কাকে ফোন করবেন', 'Whom staff call in an emergency')}><Input value={row.name} maxLength={80} onChange={(e) => set({ name: e.target.value })} /></Field>
            <Field label={tr('তাঁর মোবাইল', 'Their mobile')} error={badPhone && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')} hint={tr('বাসায় কাজে গেলে স্টাফ এই নম্বর দেখবেন', 'Staff on a home visit see this number')}><Input inputMode="tel" value={row.phone} maxLength={20} onChange={(e) => set({ phone: e.target.value })} /></Field>
          </div>
          <Button look="main" busy={busy} disabled={bad} onClick={() => work(async () => { await put('settings', { bridal_per_day: row.most, bridal_advance: (row.advance ?? 0) * 100, quote_days: row.days, bridal_terms: row.terms, bridal_checks: lines(row.checks), home_kit: lines(row.kit), home_contact: { name: row.name.trim() || null, phone: row.phone.trim() || null } }); await refresh(); say(tr('সংরক্ষণ হয়েছে।', 'Saved.')) })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>
        </div>
      </Part>
    </>
  )
}

function AreaEdit({ old, onClose }: { old?: AreaRow; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ name: old?.name ?? '', charge: old?.charge ?? (null as number | null), travel_min: old?.travel_min ?? (30 as number | null), is_active: old?.is_active ?? true })
  return (
    <Sheet title={old ? tr('এলাকা বদলান', 'Change the area') : tr('নতুন এলাকা', 'New area')} side={false} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!row.name.trim() || row.travel_min === null || row.travel_min > 480} onClick={() => work(async () => { const body = { ...row, name: row.name.trim(), charge: row.charge ?? 0 }; await (old ? put(`areas/${old.id}`, body) : post('areas', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('এলাকার নাম', 'Name of the area')}><Input value={row.name} maxLength={80} onChange={(e) => setRow({ ...row, name: e.target.value })} /></Field>
        <div className="grid grid-cols-2 gap-3"><Field label={tr('যাতায়াত খরচ', 'Travel charge')}><Money value={row.charge} onChange={(charge) => setRow({ ...row, charge })} /></Field><Field label={tr('যেতে কত মিনিট', 'Minutes one way')}><Whole value={row.travel_min} onChange={(travel_min) => setRow({ ...row, travel_min })} /></Field></div>
        <Check checked={row.is_active} onChange={(is_active) => setRow({ ...row, is_active })}>{tr('এই এলাকায় এখন যাই', 'We go there now')}</Check>
      </div>
    </Sheet>
  )
}

function PackageEdit({ old, onClose }: { old?: Package; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState<Omit<Package, 'id'>>(() => old ?? { name: '', note: null, is_active: true, items: [] })
  const [event, setEvent] = useState<EventKind>('wedding')
  const items = row.items.map((i, n) => ({ ...i, n })).filter((i) => i.event === event)
  return (
    <Sheet title={old ? tr('প্যাকেজ বদলান', 'Change the package') : tr('নতুন প্যাকেজ', 'New package')} wide onClose={onClose} foot={<><p className="mr-auto self-center text-lg font-semibold">{taka(sumOf(row))}</p><Button look="main" busy={busy} disabled={!row.name.trim() || !row.items.length} onClick={() => work(async () => { const body = { ...row, name: row.name.trim() }; await (old ? put(`packages/${old.id}`, body) : post('packages', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button></>}>
      <div className="space-y-4">
        <Field label={tr('প্যাকেজের নাম', 'Name of the package')}><Input value={row.name} maxLength={120} onChange={(e) => setRow({ ...row, name: e.target.value })} /></Field>
        <Choice small label={tr('অনুষ্ঠান', 'Event')} value={event} onChange={setEvent} options={EVENTS.map((e) => ({ value: e, label: <>{eventWord(e)}{row.items.some((i) => i.event === e) && <span aria-hidden> •</span>}</> }))} />
        {items.length > 0 && <ul className="divide-y divide-line border-y border-line bg-white">{items.map((i) => { const s = serviceOf(boot, i.service_id); return <li key={i.n} className="flex items-center gap-2 py-1.5 pr-1 pl-3"><span className="grow font-medium">{s && named(s)}</span><Money aria-label={tr('প্যাকেজে দাম', 'Price in the package')} className="w-32" value={i.price} onChange={(price) => setRow({ ...row, items: row.items.map((x, n) => (n === i.n ? { ...x, price: price ?? 0 } : x)) })} /><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setRow({ ...row, items: row.items.filter((_, n) => n !== i.n) })} /></li> })}</ul>}
        <ServicePick picked={items.map((i) => i.service_id)} onPick={(s) => setRow({ ...row, items: [...row.items, { event, service_id: s.id, for_whom: null, price: priceOf(s, '', '') ?? 0 }] })} />
        <Check checked={row.is_active} onChange={(is_active) => setRow({ ...row, is_active })}>{tr('এখন চালু', 'Offered now')}</Check>
      </div>
    </Sheet>
  )
}
