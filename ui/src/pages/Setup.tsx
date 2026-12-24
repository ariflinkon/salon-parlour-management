import { ArrowDown, ArrowUp, Plus } from 'lucide-react'
import { useState } from 'react'
import { post, put } from '../lib/api'
import { isOwner, useBoot, useRefresh } from '../lib/boot'
import { cleanPhone, minutes, num, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Gender, Hours, Length, Level, Member, Place, Product, Role, Service } from '../lib/types'
import { LENGTHS, LEVELS, lengthWord, levelWord, roleWord } from '../lib/words'
import { HoursEdit } from '../parts/HoursEdit'
import { priceText } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Button, Check, Choice, cx, Empty, Field, Input, Money, Part, Select, Sheet, Tag, useToast, useWork, Whole } from '../parts/ui'

const Off = () => <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag>

// ---------------------------------------------------------------- services and prices

export function Services() {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [open, setOpen] = useState<Service | 'new' | null>(null)
  const missing = boot.services.filter((s) => s.is_active && s.price === null && !s.prices.length).length
  const [fill, setFill] = useState(false)
  const [prices, setPrices] = useState<Record<number, number | null>>({})
  const save = () => work(async () => {
    const rows = Object.entries(prices).map(([id, price]) => ({ id: +id, price }))
    if (rows.length) await post('prices', { prices: rows })
    await refresh()
    setPrices({})
    setFill(false)
    say(tr('দাম সংরক্ষণ হয়েছে।', 'The prices were saved.'))
  })
  return (
    <>
      <Bar title={tr('সার্ভিস ও দাম', 'Services and prices')} />
      <Body>
        <div className="mb-5 flex flex-wrap items-center gap-2">
          {missing > 0 && !fill && <p className="grow text-wait">{tr(`${num(missing)}টি সার্ভিসের দাম এখনো দেওয়া হয়নি। বিলের সময় হাতে লিখতে হবে।`, `${missing} services have no price yet. It must be typed in on every bill.`)}</p>}
          {fill ? <><Button look="main" busy={busy} onClick={save}>{tr('সব দাম সংরক্ষণ করুন', 'Save all prices')}</Button><Button onClick={() => { setFill(false); setPrices({}) }}>{tr('বাতিল', 'Cancel')}</Button></> : <>
            <Button look={missing ? 'main' : 'line'} onClick={() => setFill(true)}>{tr('একসাথে দাম লিখুন', 'Enter many prices')}</Button>
            <Button icon={Plus} onClick={() => setOpen('new')}>{tr('নতুন সার্ভিস', 'New service')}</Button></>}
        </div>
        {boot.categories.map((c) => {
          const rows = boot.services.filter((s) => s.category_id === c.id)
          return rows.length > 0 && (
            <Part key={c.id} title={named(c)}>
              <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((s) => (
                <li key={s.id} className={cx('flex min-h-13 items-center gap-3 px-4 py-1.5', !s.is_active && 'text-soft')}>
                  <button type="button" onClick={() => setOpen(s)} className="grow text-left leading-snug hover:text-brand"><span className="font-medium">{named(s)}</span> {!s.is_active && <Off />}<span className="block text-sm text-soft">{minutes(s.work_min)}{s.wait_min > 0 && tr(` কাজ, ${minutes(s.wait_min)} অপেক্ষা`, ` work, ${minutes(s.wait_min)} waiting`)}{s.finish_min > 0 && tr(`, ${minutes(s.finish_min)} শেষের কাজ`, `, ${minutes(s.finish_min)} finishing`)}{!s.is_online && tr(' · অনলাইনে নেই', ' · not online')}</span></button>
                  {fill ? <Money aria-label={tr(`${s.name}-এর দাম`, `Price of ${named(s)}`)} className="w-32" value={s.id in prices ? prices[s.id]! : s.price} onChange={(p) => setPrices((all) => ({ ...all, [s.id]: p }))} /> : <span className={cx('text-right font-medium', s.price === null && !s.prices.length && 'text-wait')}>{priceText(s)}</span>}
                </li>
              ))}</ul>
            </Part>
          )
        })}
      </Body>
      {open && <ServiceEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
    </>
  )
}

function ServiceEdit({ old, onClose }: { old?: Service; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [s, setS] = useState<Omit<Service, 'id' | 'sort'>>(() => old ?? { category_id: boot.categories[0]?.id ?? 0, name: '', name_en: '', work_min: 30, wait_min: 0, finish_min: 0, place: 'chair', price: null, price_by: 'one', is_online: true, is_active: true, prices: [] })
  const [category, setCategory] = useState('')
  const set = (c: Partial<typeof s>) => setS((x) => ({ ...x, ...c }))
  const cell = (length: Length | '', level: Level | '') => s.prices.find((p) => p.length === length && p.level === level)?.price ?? null
  const setCell = (length: Length | '', level: Level | '', price: number | null) => set({ prices: [...s.prices.filter((p) => p.length !== length || p.level !== level), ...(price === null ? [] : [{ length, level, price }])] })
  const lengths: (Length | '')[] = s.price_by === 'length' || s.price_by === 'both' ? LENGTHS : ['']
  const levels: (Level | '')[] = s.price_by === 'level' || s.price_by === 'both' ? LEVELS : ['']
  const five = [s.work_min, s.wait_min, s.finish_min].every((m) => m % 5 === 0) && s.work_min >= 5
  return (
    <Sheet title={old ? tr('সার্ভিস বদলান', 'Change the service') : tr('নতুন সার্ভিস', 'New service')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!s.name.trim() || !five || (!s.category_id && !category.trim())} onClick={() => work(async () => {
      const body = { ...s, category_id: s.category_id || null, category: category.trim() || null, prices: s.price_by === 'one' ? [] : s.prices.filter((p) => lengths.includes(p.length as Length) && levels.includes(p.level as Level)).map((p) => ({ length: p.length || null, level: p.level || null, price: p.price })) }
      await (old ? put(`services/${old.id}`, body) : post('services', body)); await refresh(); onClose()
    })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={s.name} maxLength={120} onChange={(e) => set({ name: e.target.value })} /></Field>
        <Field label={tr('ইংরেজি নাম (না দিলেও চলে)', 'English name (optional)')}><Input value={s.name_en ?? ''} maxLength={120} onChange={(e) => set({ name_en: e.target.value })} /></Field>
        <Field label={tr('ধরন', 'Category')}><Select value={s.category_id} onChange={(e) => set({ category_id: +e.target.value })}>{boot.categories.map((c) => <option key={c.id} value={c.id}>{named(c)}</option>)}<option value={0}>{tr('নতুন ধরন লিখুন', 'A new category')}</option></Select></Field>
        {!s.category_id && <Field label={tr('নতুন ধরনের নাম', 'Name of the new category')}><Input value={category} maxLength={80} onChange={(e) => setCategory(e.target.value)} /></Field>}
        <div>
          <div className="grid grid-cols-3 gap-2">
            <Field label={tr('কাজ (মিনিট)', 'Work (min)')}><Whole value={s.work_min} onChange={(n) => set({ work_min: n ?? 0 })} /></Field>
            <Field label={tr('অপেক্ষা', 'Waiting')}><Whole value={s.wait_min} onChange={(n) => set({ wait_min: n ?? 0 })} /></Field>
            <Field label={tr('শেষের কাজ', 'Finishing')}><Whole value={s.finish_min} onChange={(n) => set({ finish_min: n ?? 0 })} /></Field>
          </div>
          <p className={cx('mt-1 text-xs', five ? 'text-soft' : 'font-medium text-bad')}>{five ? tr('রং বা মাস্ক বসার সময়টুকু "অপেক্ষা" ঘরে লিখুন। তখন স্টাফ অন্য কাস্টমারের কাজ করতে পারবেন, চেয়ার আটকে থাকবে।', 'Enter the time a colour or mask needs as "waiting". The person can serve somebody else then; the chair stays taken.') : tr('সময় ৫ মিনিটের গুণে লিখুন।', 'Use steps of 5 minutes.')}</p>
        </div>
        <div><p className="mb-1 text-sm font-medium">{tr('কোথায় হয়', 'Where')}</p><Choice small label={tr('কোথায় হয়', 'Where')} value={s.place} onChange={(place) => set({ place })} options={[{ value: 'chair', label: tr('চেয়ারে', 'On a chair') }, { value: 'room', label: tr('রুমে', 'In a room') }, { value: 'none', label: tr('যেকোনো জায়গায়', 'Anywhere') }]} /></div>
        <div><p className="mb-1 text-sm font-medium">{tr('দাম কীভাবে বদলায়', 'What the price depends on')}</p><Choice small wrap label={tr('দাম কীভাবে বদলায়', 'What the price depends on')} value={s.price_by} onChange={(price_by) => set({ price_by })} options={[{ value: 'one', label: tr('একই দাম', 'One price') }, { value: 'length', label: tr('চুলের দৈর্ঘ্য', 'Hair length') }, { value: 'level', label: tr('স্টাফের লেভেল', 'Level of staff') }, { value: 'both', label: tr('দুটোই', 'Both') }]} /></div>
        <Field label={s.price_by === 'one' ? tr('দাম', 'Price') : tr('সাধারণ দাম (নিচে খালি রাখলে এটি)', 'Usual price (where a field below is empty)')}><Money value={s.price} onChange={(price) => set({ price })} /></Field>
        {s.price_by !== 'one' && (
          <div className="overflow-x-auto"><table className="w-full text-sm"><thead><tr><th />{levels.map((l) => <th key={l} className="px-1 pb-1 text-left font-medium">{l ? levelWord(l) : tr('দাম', 'Price')}</th>)}</tr></thead>
            <tbody>{lengths.map((h) => <tr key={h}><th className="pr-2 text-left font-medium">{h ? lengthWord(h) : ''}</th>{levels.map((l) => <td key={l} className="min-w-24 p-0.5"><Money aria-label={[h && lengthWord(h), l && levelWord(l)].filter(Boolean).join(', ')} value={cell(h, l)} onChange={(p) => setCell(h, l, p)} /></td>)}</tr>)}</tbody></table></div>
        )}
        <div><Check checked={s.is_online} onChange={(is_online) => set({ is_online })}>{tr('অনলাইন বুকিং পেজে দেখান', 'Show on the booking page')}</Check><Check checked={s.is_active} onChange={(is_active) => set({ is_active })} hint={tr('বন্ধ করলে নতুন বুকিং ও বিলে আসবে না, পুরনো হিসাব থাকবে।', 'Off means not in new bookings and bills; old records stay.')}>{tr('সার্ভিসটি চালু আছে', 'The service is offered')}</Check></div>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- people

export function People() {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [open, setOpen] = useState<Member | 'new' | null>(null)
  const move = (n: number, by: number) => work(async () => { const ids = boot.members.map((m) => m.id); ids.splice(n + by, 0, ...ids.splice(n, 1)); await post('members/sort', { ids }); await refresh() })
  return (
    <>
      <Bar title={tr('কর্মচারী', 'Staff')} />
      <Body>
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><p className="max-w-xl text-soft">{tr('এখানকার ক্রমেই বুকিং বোর্ডের কলাম সাজানো থাকে। যাঁর PIN আছে তিনি যুক্ত করা ডিভাইসে ঢুকতে পারবেন।', 'The board shows its columns in this order. Whoever has a PIN can sign in on a device you let in.')}</p><Button look="main" icon={Plus} onClick={() => setOpen('new')}>{tr('কর্মচারী যোগ করুন', 'Add a person')}</Button></div>
        <ul className="divide-y divide-line border-y border-line bg-white">{boot.members.map((m, n) => (
          <li key={m.id} className="flex min-h-14 items-center gap-2 px-4 py-1.5">
            <button type="button" onClick={() => setOpen(m)} disabled={!isOwner(boot) && (m.role === 'owner' || m.role === 'manager')} className="grow text-left leading-snug enabled:hover:text-brand"><span className="font-semibold">{m.name}</span> {!m.is_active && <Off />}<span className="block text-sm text-soft">{[roleWord(m.role), m.takes_bookings && levelWord(m.level), m.has_pin ? tr('PIN আছে', 'Has a PIN') : m.role !== 'owner' && tr('PIN নেই', 'No PIN')].filter(Boolean).join(' · ')}</span></button>
            <Button look="quiet" small icon={ArrowUp} disabled={busy || n === 0} aria-label={tr('উপরে নিন', 'Move up')} onClick={() => move(n, -1)} /><Button look="quiet" small icon={ArrowDown} disabled={busy || n === boot.members.length - 1} aria-label={tr('নিচে নিন', 'Move down')} onClick={() => move(n, 1)} />
          </li>
        ))}</ul>
      </Body>
      {open && <MemberEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
    </>
  )
}

function MemberEdit({ old, onClose }: { old?: Member; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [m, setM] = useState(() => ({ name: old?.name ?? '', role: old?.role ?? ('staff' as Role), gender: old?.gender ?? (null as Gender | null), level: old?.level ?? ('senior' as Level), phone: old?.phone ?? '', takes_bookings: old?.takes_bookings ?? true, is_active: old?.is_active ?? true, hours: old?.hours ?? (null as Hours | null), service_ids: old?.service_ids ?? ([] as number[]) }))
  const [pin, setPin] = useState('')
  const set = (c: Partial<typeof m>) => setM((x) => ({ ...x, ...c }))
  const roles: Role[] = old?.role === 'owner' ? ['owner'] : isOwner(boot) ? ['staff', 'reception', 'manager'] : ['staff', 'reception']
  const badPhone = !!m.phone.trim() && !cleanPhone(m.phone)
  const services = boot.services.filter((s) => s.is_active || m.service_ids.includes(s.id))
  return (
    <Sheet title={old ? old.name : tr('নতুন কর্মচারী', 'New person')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!m.name.trim() || badPhone || (!!pin && !/^\d{4,6}$/.test(pin))} onClick={() => work(async () => { const body = { ...m, phone: m.phone.trim() || null, pin: pin || null }; await (old ? put(`members/${old.id}`, body) : post('members', body)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={m.name} maxLength={80} onChange={(e) => set({ name: e.target.value })} /></Field>
        {roles.length > 1 && <div><p className="mb-1 text-sm font-medium">{tr('ভূমিকা', 'Role')}</p><Choice small label={tr('ভূমিকা', 'Role')} value={m.role} onChange={(role) => set({ role, takes_bookings: role === 'staff' })} options={roles.map((r) => ({ value: r, label: roleWord(r) }))} />
          <p className="mt-1 text-xs text-soft">{{ staff: tr('শুধু নিজের কাজের তালিকা দেখবেন। কাস্টমারের নম্বর, দাম বা আয় দেখবেন না।', 'Sees only their own work. No numbers of customers, no prices, no income.'), reception: tr('বুকিং, ওয়াক-ইন, বিল ও আজকের হিসাব। বিল বাতিল বা দাম বদলাতে পারবেন না।', 'Bookings, walk-ins, bills and today\'s sheet. Cannot void bills or change prices.'), manager: tr('সব কাজ, শুধু সেটিংস ছাড়া।', 'Everything except the settings.'), owner: '' }[m.role]}</p></div>}
        <Field label={old?.has_pin ? tr('নতুন PIN (না বদলালে খালি রাখুন)', 'New PIN (empty keeps the old one)') : 'PIN'} hint={tr('৪ থেকে ৬ সংখ্যা। এটি দিয়ে যুক্ত করা ডিভাইসে ঢোকা যাবে।', '4 to 6 digits, for signing in on a device you let in.')}><Input inputMode="numeric" autoComplete="new-password" value={pin} maxLength={6} onChange={(e) => setPin(e.target.value.replace(/[০-৯]/g, (d) => String('০১২৩৪৫৬৭৮৯'.indexOf(d))).replace(/\D/g, ''))} /></Field>
        <Field label={tr('মোবাইল নম্বর', 'Mobile number')} error={badPhone && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')}><Input inputMode="tel" value={m.phone} maxLength={20} onChange={(e) => set({ phone: e.target.value })} /></Field>
        <Choice small label={tr('নারী বা পুরুষ', 'Woman or man')} value={m.gender} onChange={(gender) => set({ gender })} options={[{ value: null, label: tr('বলা নেই', 'Not said') }, { value: 'female', label: tr('নারী', 'Woman') }, { value: 'male', label: tr('পুরুষ', 'Man') }]} />
        <Check checked={m.takes_bookings} onChange={(takes_bookings) => set({ takes_bookings })}>{tr('কাস্টমারের কাজ করেন, বোর্ডে কলাম থাকবে', 'Serves customers and has a column on the board')}</Check>
        {m.takes_bookings && <>
          <div><p className="mb-1 text-sm font-medium">{tr('লেভেল', 'Level')}</p><Choice small label={tr('লেভেল', 'Level')} value={m.level} onChange={(level) => set({ level })} options={LEVELS.map((l) => ({ value: l, label: levelWord(l) }))} /></div>
          <details><summary className="min-h-9 font-medium">{tr('কোন কোন কাজ পারেন', 'What they can do')} <span className="text-sm font-normal text-soft">{m.service_ids.length ? num(m.service_ids.length) : tr('সব', 'Everything')}</span></summary>
            <p className="text-xs text-soft">{tr('কিছু না বাছলে সব কাজ পারেন ধরা হবে।', 'With nothing chosen they can do everything.')}</p>
            <div className="mt-1 max-h-72 divide-y divide-line overflow-y-auto border-y border-line bg-white px-3">{services.map((s) => <Check key={s.id} checked={m.service_ids.includes(s.id)} onChange={(on) => set({ service_ids: on ? [...m.service_ids, s.id] : m.service_ids.filter((x) => x !== s.id) })}>{named(s)}</Check>)}</div></details>
          <Check checked={m.hours !== null} onChange={(on) => set({ hours: on ? boot.branch.hours : null })}>{tr('আলাদা কাজের সময় বা সাপ্তাহিক ছুটি', 'Own working hours or day off')}</Check>
          {m.hours && <HoursEdit value={m.hours} onChange={(hours) => set({ hours })} />}
        </>}
        {old && old.role !== 'owner' && <Check checked={m.is_active} onChange={(is_active) => set({ is_active })} hint={tr('বন্ধ করলে আর ঢুকতে পারবেন না। পুরনো কাজ ও হিসাব থাকবে।', 'Off means they can no longer sign in. Their past work stays.')}>{tr('এখনো কাজ করেন', 'Still works here')}</Check>}
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- chairs and rooms

export function Places() {
  const boot = useBoot()
  const [open, setOpen] = useState<Place | 'new' | null>(null)
  return (
    <>
      <Bar title={tr('চেয়ার ও রুম', 'Chairs and rooms')} />
      <Body>
        <div className="mb-4 flex flex-wrap items-center justify-between gap-3"><p className="max-w-xl text-soft">{tr('একই চেয়ার বা রুমে একই সময়ে দুজনের বুকিং হবে না।', 'A chair or room is never booked for two customers at the same time.')}</p><Button look="main" icon={Plus} onClick={() => setOpen('new')}>{tr('যোগ করুন', 'Add')}</Button></div>
        {(['chair', 'room'] as const).map((kind) => { const rows = boot.places.filter((p) => p.kind === kind); return rows.length > 0 && <Part key={kind} title={kind === 'chair' ? tr('চেয়ার', 'Chairs') : tr('রুম', 'Rooms')}><ul className="divide-y divide-line border-y border-line bg-white">{rows.map((p) => <li key={p.id}><button type="button" onClick={() => setOpen(p)} className="flex min-h-12 w-full items-center gap-3 px-4 text-left font-medium hover:bg-wash">{p.name}{!p.is_active && <Off />}</button></li>)}</ul></Part> })}
      </Body>
      {open && <PlaceEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
    </>
  )
}
function PlaceEdit({ old, onClose }: { old?: Place; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [p, setP] = useState({ name: old?.name ?? '', kind: old?.kind ?? ('chair' as Place['kind']), is_active: old?.is_active ?? true })
  return (
    <Sheet side={false} title={old ? old.name : tr('চেয়ার বা রুম যোগ', 'Add a chair or room')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!p.name.trim()} onClick={() => work(async () => { await (old ? put(`places/${old.id}`, p) : post('places', p)); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={p.name} maxLength={60} onChange={(e) => setP({ ...p, name: e.target.value })} /></Field>
        {!old && <Choice label={tr('ধরন', 'Kind')} value={p.kind} onChange={(kind) => setP({ ...p, kind })} options={[{ value: 'chair', label: tr('চেয়ার', 'Chair') }, { value: 'room', label: tr('রুম', 'Room') }]} />}
        {old && <Check checked={p.is_active} onChange={(is_active) => setP({ ...p, is_active })}>{tr('ব্যবহার হচ্ছে', 'In use')}</Check>}
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- products

export function Products() {
  const boot = useBoot()
  const [open, setOpen] = useState<Product | 'new' | null>(null)
  const [stock, setStock] = useState<Product | null>(null)
  return (
    <>
      <Bar title={tr('পণ্য', 'Products')} />
      <Body>
        <div className="mb-4 flex justify-end"><Button look="main" icon={Plus} onClick={() => setOpen('new')}>{tr('পণ্য যোগ করুন', 'Add a product')}</Button></div>
        {boot.products.length ? <ul className="divide-y divide-line border-y border-line bg-white">{boot.products.map((p) => (
          <li key={p.id} className="flex min-h-13 flex-wrap items-center gap-x-4 px-4 py-1.5">
            <button type="button" onClick={() => setOpen(p)} className="min-w-40 grow text-left leading-snug hover:text-brand"><span className="font-medium">{p.name}</span> {!p.is_active && <Off />}{p.barcode && <span className="block text-sm text-soft">{p.barcode}</span>}</button>
            <span className={cx('text-sm', p.stock <= 0 ? 'font-semibold text-bad' : 'text-soft')}>{tr(`স্টক ${num(p.stock / 1000)}`, `Stock ${p.stock / 1000}`)}</span><span className="w-20 text-right font-medium">{taka(p.price)}</span>
            <Button small onClick={() => setStock(p)}>{tr('স্টক', 'Stock')}</Button>
          </li>))}</ul> : <Empty title={tr('এখনো কোনো পণ্য নেই', 'No products yet')}>{tr('যে শ্যাম্পু, সিরাম বা কসমেটিকস বিক্রি করেন তা যোগ করলে বিলে বাছা যাবে এবং স্টক কমবে।', 'Add the shampoos, serums or cosmetics you sell, to put them on bills and keep their stock.')}</Empty>}
      </Body>
      {open && <ProductEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
      {stock && <StockEdit product={stock} onClose={() => setStock(null)} />}
    </>
  )
}
function ProductEdit({ old, onClose }: { old?: Product; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [p, setP] = useState({ name: old?.name ?? '', barcode: old?.barcode ?? '', price: old?.price ?? (null as number | null), is_active: old?.is_active ?? true, stock: null as number | null })
  return (
    <Sheet side={false} title={old ? old.name : tr('পণ্য যোগ', 'Add a product')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!p.name.trim() || p.price === null} onClick={() => work(async () => { const { stock, ...rest } = { ...p, barcode: p.barcode.trim() || null }; await (old ? put(`products/${old.id}`, rest) : post('products', { ...rest, stock })); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={p.name} maxLength={120} onChange={(e) => setP({ ...p, name: e.target.value })} /></Field>
        <Field label={tr('বিক্রির দাম', 'Selling price')}><Money value={p.price} onChange={(price) => setP({ ...p, price })} /></Field>
        <Field label={tr('বারকোড (না দিলেও চলে)', 'Barcode (optional)')} hint={tr('এই ঘরে ক্লিক করে স্ক্যানার দিয়ে স্ক্যান করা যায়।', 'Click here and use the scanner.')}><Input value={p.barcode} maxLength={60} onChange={(e) => setP({ ...p, barcode: e.target.value })} /></Field>
        {!old && <Field label={tr('এখন কয়টি আছে', 'Pieces in stock now')}><Whole value={p.stock} onChange={(stock) => setP({ ...p, stock })} /></Field>}
        {old && <Check checked={p.is_active} onChange={(is_active) => setP({ ...p, is_active })}>{tr('বিক্রি হচ্ছে', 'For sale')}</Check>}
      </div>
    </Sheet>
  )
}
function StockEdit({ product, onClose }: { product: Product; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [kind, setKind] = useState<'in' | 'adjust'>('in')
  const [n, setN] = useState<number | null>(null)
  const [note, setNote] = useState('')
  const now = product.stock / 1000
  const qty = kind === 'in' ? n ?? 0 : n === null ? 0 : n - now
  return (
    <Sheet side={false} title={tr(`${product.name}: স্টক`, `${product.name}: stock`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!qty || (kind === 'adjust' && !note.trim())} onClick={() => work(async () => { await post(`products/${product.id}/stock`, { kind, qty, note: note.trim() || null }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <p>{tr(`খাতায় আছে ${num(now)}টি`, `${now} in the books`)}</p>
        <Choice label={tr('কী হয়েছে', 'What happened')} value={kind} onChange={(k) => { setKind(k); setN(null) }} options={[{ value: 'in', label: tr('নতুন এসেছে', 'New ones came') }, { value: 'adjust', label: tr('গুনে মেলানো', 'Counted') }]} />
        <Field label={kind === 'in' ? tr('কয়টি এসেছে', 'How many came') : tr('গুনে কয়টি পেলেন', 'How many you counted')}><Whole value={n} onChange={setN} /></Field>
        <Field label={kind === 'in' ? tr('নোট (না দিলেও চলে)', 'Note (optional)') : tr('কেন কম বা বেশি', 'Why it differs')}><Input value={note} maxLength={190} onChange={(e) => setNote(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}
