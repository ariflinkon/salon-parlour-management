import { useQuery } from '@tanstack/react-query'
import { Copy, Download, MonitorPlay, Plus, Trash2 } from 'lucide-react'
import QRCode from 'qrcode'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router'
import { BASE, del, get, post, put } from '../lib/api'
import { DataTab } from './Data'
import { useBoot, useRefresh } from '../lib/boot'
import { cleanPhone, clock, date, latin, num, phone, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { HoursEdit, hoursRight } from '../parts/HoursEdit'
import { Bar, Body } from '../parts/Shell'
import { Area, Ask, Button, Check, Choice, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Tabs, useToast, useWork, Whole } from '../parts/ui'

const TABS = () => [['salon', tr('পার্লার', 'Salon')], ['hours', tr('সময়সূচি', 'Hours')], ['online', tr('অনলাইন বুকিং', 'Online booking')], ['bill', tr('বিল ও রসিদ', 'Bills')], ['club', tr('পয়েন্ট ও গিফট', 'Points and gifts')], ['staff', tr('কর্মচারী', 'Staff')], ['stock', tr('স্টক', 'Stock')], ['alerts', tr('সতর্কতা', 'Notices')], ['data', 'Excel'], ['devices', tr('ডিভাইস ও টিভি', 'Devices and TV')], ['log', tr('কাজের রেকর্ড', 'Record')]] as const

export default function SettingsPage() {
  const [query, setQuery] = useSearchParams()
  const tab = query.get('tab') ?? 'salon'
  return (
    <>
      <Bar title={tr('সেটিংস', 'Settings')} />
      <Tabs label={tr('সেটিংসের ভাগ', 'Parts of the settings')} value={tab} onChange={(key) => setQuery({ tab: key }, { replace: true })} tabs={TABS() as readonly (readonly [string, string])[]} />
      <Body><div className="max-w-2xl">{{ salon: <Salon />, hours: <HoursTab />, online: <Online />, bill: <BillTab />, club: <ClubTab />, alerts: <AlertTab />, data: <DataTab />, staff: <StaffTab />, stock: <StockTab />, devices: <Devices />, log: <Log /> }[tab] ?? <Salon />}</div></Body>
    </>
  )
}

function useSave() {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  return [busy, (job: () => Promise<unknown>) => work(async () => { await job(); await refresh(); say(tr('সংরক্ষণ হয়েছে।', 'Saved.')) })] as const
}
const Save = ({ busy, onClick, disabled }: { busy: boolean; onClick: () => void; disabled?: boolean }) => <Button look="main" busy={busy} disabled={disabled} onClick={onClick}>{tr('সংরক্ষণ করুন', 'Save')}</Button>

function Picture({ which, url, name, hint }: { which: 'logo' | 'qr'; url: string | null; name: string; hint: string }) {
  const [busy, save] = useSave()
  const file = useRef<HTMLInputElement>(null)
  const send = (picture: File | null) => save(async () => { const body = new FormData(); picture && body.append('file', picture); await post(`settings/pictures/${which}`, body) })
  return (
    <div className="flex items-center gap-4">
      <div className="flex size-24 shrink-0 items-center justify-center border border-rule bg-white p-1.5">{url ? <img src={url} alt={name} className="max-h-full max-w-full object-contain" /> : <span className="text-center text-xs text-soft">{tr('ছবি নেই', 'No picture')}</span>}</div>
      <div><p className="font-medium">{name}</p><p className="mb-2 text-xs text-soft">{hint}</p>
        <input ref={file} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ''; f && void send(f) }} />
        <div className="flex gap-2"><Button small busy={busy} onClick={() => file.current?.click()}>{url ? tr('বদলান', 'Change') : tr('ছবি দিন', 'Upload')}</Button>{url && <Button small look="quiet" busy={busy} onClick={() => send(null)}>{tr('সরান', 'Remove')}</Button>}</div></div>
    </div>
  )
}

function Salon() {
  const boot = useBoot()
  const [busy, save] = useSave()
  const [row, setRow] = useState({ name: boot.salon.name, phone: boot.salon.phone ?? '', address: boot.salon.address ?? '' })
  const p = boot.package
  return (
    <>
      <Part title={tr('পার্লারের তথ্য', 'About the salon')}>
        <div className="space-y-4">
          <Picture which="logo" url={boot.salon.logo} name={tr('আপনার লোগো', 'Your logo')} hint={tr('রসিদ ও বুকিং পেজে থাকবে। PNG বা JPG, সর্বোচ্চ ৪ MB।', 'Stands on receipts and the booking page. PNG or JPG, 4 MB at most.')} />
          <Field label={tr('নাম', 'Name')}><Input value={row.name} maxLength={120} onChange={(e) => setRow({ ...row, name: e.target.value })} /></Field>
          <Field label={tr('ফোন', 'Phone')}><Input inputMode="tel" value={row.phone} maxLength={20} onChange={(e) => setRow({ ...row, phone: e.target.value })} /></Field>
          <Field label={tr('ঠিকানা', 'Address')}><Area value={row.address} maxLength={300} onChange={(e) => setRow({ ...row, address: e.target.value })} /></Field>
          <Save busy={busy} disabled={!row.name.trim()} onClick={() => save(() => put('settings/salon', { name: row.name.trim(), phone: row.phone.trim() || null, address: row.address.trim() || null }))} />
        </div>
      </Part>
      {p && <Part title={tr('প্যাকেজ', 'Package')}><Rows><Row label={p.trial ? tr('ফ্রি ট্রায়াল', 'Free trial') : tr('প্যাকেজ', 'Package')}>{p.name ?? '–'}</Row>{p.ends_at && <Row label={tr('মেয়াদ', 'Ends')}>{date(new Date(p.ends_at * 1000 + 6 * 3600_000).toISOString().slice(0, 10), true)}</Row>}</Rows><a href={p.url} className="mt-3 inline-block font-semibold text-brand underline underline-offset-2">{tr('প্যাকেজ দেখুন বা বদলান', 'See or change the package')}</a></Part>}
      {boot.auto && <Messages />}
    </>
  )
}
/** Drawn only for a salon that has an automatic channel. */
function Messages() {
  const query = useQuery({ queryKey: ['messages'], queryFn: () => get<{ channels: { channel: string; quota: number | null; used: number }[] }>('settings/messages') })
  return <Part title={tr('অটো মেসেজ, এই মাসে', 'Automatic messages this month')}><Loaded query={query}>{(d) => <Rows>{d.channels.map((c) => <Row key={c.channel} label={{ sms: 'SMS', whatsapp: 'WhatsApp', email: 'Email' }[c.channel]}>{num(c.used)}{c.quota !== null && ` / ${num(c.quota)}`}</Row>)}</Rows>}</Loaded></Part>
}

function HoursTab() {
  const boot = useBoot()
  const [busy, save] = useSave()
  const [hours, setHours] = useState(boot.branch.hours)
  const [closed, setClosed] = useState(boot.branch.closed_dates.filter((d) => d >= today()).sort())
  const [day, setDay] = useState('')
  return (
    <>
      <Part title={tr('খোলা থাকার সময়', 'Opening hours')}><HoursEdit value={hours} onChange={setHours} /></Part>
      <Part title={tr('বিশেষ ছুটির দিন', 'Closed on these days')}>
        <div className="mb-3 flex gap-2"><Input type="date" className="w-48!" min={today()} aria-label={tr('ছুটির দিন', 'Closed day')} value={day} onChange={(e) => setDay(e.target.value)} /><Button icon={Plus} disabled={!day || closed.includes(day)} onClick={() => { setClosed([...closed, day].sort()); setDay('') }}>{tr('যোগ করুন', 'Add')}</Button></div>
        {closed.length > 0 && <ul className="flex flex-wrap gap-2">{closed.map((d) => <li key={d} className="flex items-center gap-1 rounded border border-rule bg-white pl-3">{date(d, true)}<Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setClosed(closed.filter((x) => x !== d))} /></li>)}</ul>}
      </Part>
      <Save busy={busy} disabled={!hoursRight(hours)} onClick={() => save(() => put('settings/hours', { hours, closed_dates: closed }))} />
      {!hoursRight(hours) && <p className="mt-2 text-sm text-bad">{tr('বন্ধের সময় খোলার সময়ের পরে হতে হবে।', 'Closing must be after opening.')}</p>}
    </>
  )
}

function Copyable({ text }: { text: string }) {
  const say = useToast()
  return <div className="flex gap-2"><Input readOnly value={text} onFocus={(e) => e.target.select()} aria-label={tr('লিংক', 'Link')} /><Button icon={Copy} onClick={() => void navigator.clipboard.writeText(text).then(() => say(tr('লিংক কপি হয়েছে।', 'The link was copied.')), () => say(tr('কপি হয়নি। লিংকটি ধরে কপি করুন।', 'Not copied. Select the link and copy it.'), 'bad'))}>{tr('কপি', 'Copy')}</Button></div>
}
export function Qr({ text, name, children }: { text: string; name: string; children?: ReactNode }) {
  const [url, setUrl] = useState('')
  useEffect(() => { void QRCode.toDataURL(text, { width: 900, margin: 2, errorCorrectionLevel: 'M' }).then(setUrl) }, [text])
  return <div className="flex flex-wrap items-center gap-5">{url && <img src={url} alt={tr('QR কোড', 'QR code')} className="size-40 border border-rule" />}<div className="space-y-2">{children}<a href={url} download={`${name}.png`} className="inline-flex min-h-11 items-center gap-2 rounded border border-rule bg-white px-4 font-semibold hover:border-brand hover:text-brand"><Download size={19} aria-hidden />{tr('QR ডাউনলোড', 'Download the QR')}</a></div></div>
}

function Online() {
  const boot = useBoot()
  const s = boot.settings
  const [busy, save] = useSave()
  const [slug, setSlug] = useState(boot.slug)
  const [row, setRow] = useState({ online: s.online, online_prices: s.online_prices, online_staff: s.online_staff, online_days: s.online_days as number | null, online_notice: s.online_notice, online_note: s.online_note ?? '', deposit: s.deposit as number | null, step: s.step })
  const [wallets, setWallets] = useState({ bkash: s.wallets.bkash ?? '', nagad: s.wallets.nagad ?? '' })
  const set = (c: Partial<typeof row>) => setRow((r) => ({ ...r, ...c }))
  const link = `${BASE}/b/${boot.slug}`
  const clean = slug.trim().toLowerCase()
  const good = /^[a-z0-9]+(-[a-z0-9]+)*$/.test(clean) && clean.length >= 3
  const bad = Object.values(wallets).some((w) => w.trim() && !cleanPhone(w))
  return (
    <>
      <Part title={tr('আপনার বুকিং পেজ', 'Your booking page')}>
        <div className="space-y-4">
          <Copyable text={link} />
          <Qr text={link} name={`booking-${boot.slug}`}><p className="max-w-60 text-sm text-soft">{tr('QR ছেপে কাউন্টার বা দরজায় রাখুন। লিংকটি Facebook পেজেও দিতে পারেন।', 'Print the QR for the counter or the door. The link can go on your Facebook page.')}</p></Qr>
          <Field label={tr('লিংকের শেষ অংশ', 'End of the link')} error={!good && tr('ছোট হাতের ইংরেজি অক্ষর, সংখ্যা ও মাঝে হাইফেন, কমপক্ষে ৩টি।', 'Small English letters, digits and hyphens in between, at least 3.')} hint={tr('বদলালে আগের লিংক ও ছাপানো QR আর কাজ করবে না।', 'After a change the old link and printed QR no longer work.')}><Input value={slug} maxLength={40} onChange={(e) => setSlug(e.target.value)} /></Field>
          {clean !== boot.slug && <Save busy={busy} disabled={!good} onClick={() => save(() => put('settings/salon', { slug: clean }))} />}
        </div>
      </Part>
      <Part title={tr('নিয়ম', 'Rules')}>
        <Check checked={row.online} onChange={(online) => set({ online })} hint={tr('অনুরোধ এলে আপনি গ্রহণ করলে তবেই বুকিং হবে।', 'A request becomes a booking only when you accept it.')}>{tr('অনলাইনে বুকিংয়ের অনুরোধ নিন', 'Take requests online')}</Check>
        <Check checked={row.online_prices} onChange={(online_prices) => set({ online_prices })}>{tr('দাম দেখান', 'Show prices')}</Check>
        <Check checked={row.online_staff} onChange={(online_staff) => set({ online_staff })}>{tr('কাস্টমার স্টাফ বেছে নিতে পারবেন', 'Customers may choose the person')}</Check>
        <div className="mt-3 grid gap-4 sm:grid-cols-3">
          <Field label={tr('কত দিন আগে পর্যন্ত', 'Days ahead')}><Whole value={row.online_days} onChange={(online_days) => set({ online_days })} /></Field>
          <Field label={tr('কমপক্ষে কত আগে', 'At least before')}><Select value={row.online_notice} onChange={(e) => set({ online_notice: +e.target.value })}>{[...new Set([0, 30, 60, 120, 240, 720, 1440, row.online_notice])].sort((a, b) => a - b).map((m) => <option key={m} value={m}>{m === 0 ? tr('সাথে সাথে', 'Right away') : m < 60 ? tr(`${num(m)} মিনিট`, `${m} min`) : tr(`${num(m / 60)} ঘণ্টা`, `${m / 60} h`)}</option>)}</Select></Field>
          <Field label={tr('কত মিনিট পর পর সময়', 'Times every')}><Select value={row.step} onChange={(e) => set({ step: +e.target.value })}>{[5, 10, 15, 20, 30, 60].map((m) => <option key={m} value={m}>{tr(`${num(m)} মিনিট`, `${m} min`)}</option>)}</Select></Field>
        </div>
        <Field label={tr('কাস্টমারের জন্য কথা', 'A word to customers')} className="mt-4"><Area value={row.online_note} maxLength={500} onChange={(e) => set({ online_note: e.target.value })} /></Field>
      </Part>
      <Part title={tr('অগ্রিম', 'Advance')}>
        <div className="space-y-4">
          <Field label={tr('কত টাকা অগ্রিম চান', 'How much to ask for')} hint={tr('খালি বা ০ রাখলে অগ্রিম চাওয়া হবে না।', 'Empty or 0 asks for nothing.')}><Money value={row.deposit} onChange={(deposit) => set({ deposit })} /></Field>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label={tr('বিকাশ নম্বর', 'bKash number')}><Input inputMode="tel" value={wallets.bkash} maxLength={20} onChange={(e) => setWallets({ ...wallets, bkash: e.target.value })} /></Field>
            <Field label={tr('নগদ (Nagad) নম্বর', 'Nagad number')}><Input inputMode="tel" value={wallets.nagad} maxLength={20} onChange={(e) => setWallets({ ...wallets, nagad: e.target.value })} /></Field>
          </div>
          {bad && <p className="text-sm text-bad">{tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter mobile numbers of 11 digits.')}</p>}
          <Picture which="qr" url={s.wallets.qr} name={tr('বাংলা QR', 'Bangla QR')} hint={tr('ব্যাংক বা ওয়ালেট থেকে পাওয়া QR-এর ছবি।', 'The picture of the QR from your bank or wallet.')} />
          <p className="text-sm text-soft">{tr('টাকা সরাসরি আপনার নম্বরে আসবে। কাস্টমার TrxID দেবেন, রিসেপশন মিলিয়ে দেখে গ্রহণ করবে।', 'The money goes straight to your number. The customer enters the TrxID and the reception checks it.')}</p>
        </div>
      </Part>
      <Save busy={busy} disabled={bad || !row.online_days || row.online_days > 90} onClick={() => save(() => put('settings', { ...row, online_note: row.online_note.trim() || null, deposit: row.deposit ?? 0, wallets: { bkash: wallets.bkash.trim() || null, nagad: wallets.nagad.trim() || null } }))} />
    </>
  )
}

function BillTab() {
  const boot = useBoot()
  const s = boot.settings
  const [busy, save] = useSave()
  const [row, setRow] = useState({ receipt_size: s.receipt_size, receipt_note: s.receipt_note ?? '', reception: (s.discount_limit.reception / 100) as number | null, manager: (s.discount_limit.manager / 100) as number | null })
  const [vat, setVat] = useState({ ...s.vat, rate: s.vat.rate as number | null, bin: s.vat.bin ?? '' })
  const bad = [row.reception, row.manager].some((n) => n === null || n > 100) || (vat.on && (!vat.rate || vat.rate > 10000))
  return (
    <>
      <Part title={tr('রসিদ', 'Receipt')}><div className="space-y-4">
        <Choice label={tr('কাগজের মাপ', 'Paper size')} value={row.receipt_size} onChange={(receipt_size) => setRow({ ...row, receipt_size })} options={[{ value: '58', label: tr('৫৮ মি.মি.', '58 mm') }, { value: '80', label: tr('৮০ মি.মি.', '80 mm') }, { value: 'a4', label: 'A4' }]} />
        <Field label={tr('রসিদের নিচের কথা', 'Last line of the receipt')}><Input value={row.receipt_note} maxLength={200} placeholder={tr('ধন্যবাদ, আবার আসবেন।', 'Thank you. Please come again.')} onChange={(e) => setRow({ ...row, receipt_note: e.target.value })} /></Field>
      </div></Part>
      <Part title={tr('কে কত শতাংশ ছাড় দিতে পারেন', 'Who may give how much off, in percent')}><div className="grid gap-4 sm:grid-cols-2">
        <Field label={tr('রিসেপশন', 'Reception')}><Whole value={row.reception} onChange={(reception) => setRow({ ...row, reception })} /></Field><Field label={tr('ম্যানেজার', 'Manager')}><Whole value={row.manager} onChange={(manager) => setRow({ ...row, manager })} /></Field></div>
        <p className="mt-2 text-sm text-soft">{tr('তালিকার দামের চেয়ে কমে বিক্রি করলেও ছাড় হিসেবে গোনা হবে। আপনার নিজের কোনো সীমা নেই।', 'Selling below the listed price counts as a discount too. You yourself have no limit.')}</p></Part>
      <Part title="VAT"><Check checked={vat.on} onChange={(on) => setVat({ ...vat, on })} hint={tr('VAT নিবন্ধন থাকলে তবেই চালু করুন।', 'Turn it on only when you are registered for VAT.')}>{tr('বিলে VAT হিসাব করুন', 'Charge VAT on bills')}</Check>
        {vat.on && <div className="mt-2 space-y-4"><div className="grid gap-4 sm:grid-cols-2"><Field label={tr('হার', 'Rate')}><Money sign="%" value={vat.rate} onChange={(rate) => setVat({ ...vat, rate })} /></Field><Field label={tr('BIN নম্বর', 'BIN')} hint={tr('রসিদে থাকবে।', 'Printed on the receipt.')}><Input value={vat.bin} maxLength={30} onChange={(e) => setVat({ ...vat, bin: e.target.value })} /></Field></div>
          <Choice wrap label={tr('দামের সাথে', 'With the price')} value={vat.inside ? 'in' : 'on'} onChange={(v) => setVat({ ...vat, inside: v === 'in' })} options={[{ value: 'on', label: tr('দামের ওপর যোগ হবে', 'Added to the price') }, { value: 'in', label: tr('দামের ভেতরেই আছে', 'Already inside the price') }]} />
          <p className="text-sm text-soft">{tr('VAT আয় নয়, সরকারের টাকা। জমা দেওয়ার আগ পর্যন্ত "হাতে ও বাকি" হিসাবে আলাদা দেখাবে। হার বদলালে শুধু নতুন বিলে লাগবে।', 'VAT is not income. Until you hand it over it is shown as owed. A new rate counts for new bills only.')}</p></div>}</Part>
      <Save busy={busy} disabled={bad} onClick={() => save(() => put('settings', { receipt_size: row.receipt_size, receipt_note: row.receipt_note.trim() || null, discount_limit: { reception: row.reception! * 100, manager: row.manager! * 100 }, vat: { on: vat.on, rate: vat.rate ?? 0, inside: vat.inside, bin: vat.bin.trim() || null } }))} />
    </>
  )
}

function ClubTab() {
  const s = useBoot().settings
  const [busy, save] = useSave()
  const [on, setOn] = useState(s.points.on)
  const [p, setP] = useState({ per: s.points.per as number | null, refer: s.points.refer as number | null, referred: s.points.referred as number | null })
  const [tops, setTops] = useState<{ from: number | null; points: number | null }[]>(s.topups)
  const [gift, setGift] = useState<number | null>(s.gift_months)
  const [away, setAway] = useState<number | null>(s.away_days)
  const bad = away === null || away < 7 || away > 730 || (gift ?? 0) > 120 || (on && tops.some((t) => !t.from || t.from < 10000 || !t.points))
  return (
    <>
      <Part title={tr('লয়্যালটি পয়েন্ট', 'Loyalty points')}>
        <Check checked={on} onChange={setOn} hint={tr('১ পয়েন্ট মানে পরের বিলে ৳১ ছাড়।', 'One point is ৳1 off a later bill.')}>{tr('পয়েন্ট চালু', 'Give points')}</Check>
        {on && <div className="mt-2 space-y-4">
          <Field label={tr('কত টাকার বিলে ১ পয়েন্ট', 'Taka for one point')} hint={p.per ? tr(`৳১,০০০ টাকার বিলে ${num(Math.floor(100000 / p.per))} পয়েন্ট।`, `${Math.floor(100000 / p.per)} points for a bill of ৳1,000.`) : tr('খালি রাখলে বিলে পয়েন্ট হবে না।', 'Empty gives no points for bills.')}><Money value={p.per} onChange={(per) => setP({ ...p, per })} /></Field>
          <div className="grid gap-4 sm:grid-cols-2"><Field label={tr('নতুন কাস্টমার আনলে কত পয়েন্ট', 'Points for bringing a new customer')}><Whole value={p.refer} onChange={(refer) => setP({ ...p, refer })} /></Field><Field label={tr('যিনি নতুন এলেন তিনি পাবেন', 'Points for the new customer')} hint={tr('দুইজনই পাবেন প্রথম বিলের পরে।', 'Both get them after the first bill.')}><Whole value={p.referred} onChange={(referred) => setP({ ...p, referred })} /></Field></div>
          <div><p className="mb-1 text-sm font-medium">{tr('বেশি টাকা জমা রাখলে বাড়তি পয়েন্ট', 'Extra points for a large top-up')}</p>
            {tops.map((t, n) => <div key={n} className="mb-2 flex items-center gap-2"><Money aria-label={tr('কত টাকা জমা দিলে', 'For a top-up of')} value={t.from} onChange={(from) => setTops(tops.map((x, i) => (i === n ? { ...x, from } : x)))} /><Whole aria-label={tr('কত পয়েন্ট', 'Points')} value={t.points} onChange={(points) => setTops(tops.map((x, i) => (i === n ? { ...x, points } : x)))} /><span className="shrink-0 text-sm text-soft">{tr('পয়েন্ট', 'points')}</span><Button small look="quiet" icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setTops(tops.filter((_, i) => i !== n))} /></div>)}
            {tops.length < 10 && <Button small icon={Plus} onClick={() => setTops([...tops, { from: 500000, points: 250 }])}>{tr('ধাপ যোগ করুন', 'Add a step')}</Button>}</div>
        </div>}
      </Part>
      <Part title={tr('গিফট কার্ড ও পুরনো কাস্টমার', 'Gift cards and old customers')}><div className="grid gap-4 sm:grid-cols-2">
        <Field label={tr('গিফট কার্ড কত মাস চলবে', 'Months a gift card is good for')} hint={tr('খালি রাখলে মেয়াদ থাকবে না।', 'Empty means for ever.')}><Whole value={gift || null} onChange={setGift} /></Field>
        <Field label={tr('কত দিন না এলে "অনেকদিন আসেনি"', 'Days until "not here for long"')} hint={tr('৭ থেকে ৭৩০ দিন।', '7 to 730 days.')}><Whole value={away} onChange={setAway} /></Field></div></Part>
      <Save busy={busy} disabled={bad} onClick={() => save(() => put('settings', { points: { on, per: p.per ?? 0, refer: p.refer ?? 0, referred: p.referred ?? 0 }, topups: tops, gift_months: gift ?? 0, away_days: away }))} />
    </>
  )
}

function AlertTab() {
  const s = useBoot().settings.alerts
  const [busy, save] = useSave()
  const [row, setRow] = useState(s)
  const bad = (row.discount !== null && (row.discount < 1 || row.discount > 10000))
  return (
    <Part title={tr('কখন আপনাকে জানাবে', 'When to tell you')}>
      <Check checked={row.void} onChange={(v) => setRow({ ...row, void: v })}>{tr('কেউ বিল বাতিল করলে', 'Somebody voids a bill')}</Check>
      <Check checked={row.refund} onChange={(refund) => setRow({ ...row, refund })}>{tr('কেউ টাকা ফেরত দিলে', 'Somebody gives a refund')}</Check>
      <Check checked={row.discount !== null} onChange={(on) => setRow({ ...row, discount: on ? 2000 : null })}>{tr('বড় ছাড় দিলে', 'A large discount')}</Check>
      {row.discount !== null && <Field label={tr('কত শতাংশ বা তার বেশি', 'Percent or more')} className="mb-3 ml-8 max-w-48"><Money sign="%" value={row.discount} onChange={(n) => setRow({ ...row, discount: n ?? 0 })} /></Field>}
      <Check checked={row.cash !== null} onChange={(on) => setRow({ ...row, cash: on ? 10000 : null })}>{tr('ক্যাশ না মিললে', 'The drawer does not match')}</Check>
      {row.cash !== null && <Field label={tr('কত টাকা বা তার বেশি তফাত', 'A difference of at least')} className="mb-3 ml-8 max-w-48"><Money value={row.cash} onChange={(n) => setRow({ ...row, cash: n ?? 0 })} /></Field>}
      <p className="mb-4 text-sm text-soft">{tr('সতর্কতা অ্যাপের "সতর্কতা" পাতায় আসে। সেখান থেকে ফোনের নোটিফিকেশনও চালু করা যায়।', 'They stand on the page "Notices", where notifications of the phone can be turned on too.')}</p>
      <Save busy={busy} disabled={bad} onClick={() => save(() => put('settings', { alerts: row }))} />
    </Part>
  )
}

function StaffTab() {
  const s = useBoot().settings
  const [busy, save] = useSave()
  const [row, setRow] = useState({ commission_on: s.commission_on, clock: s.clock, manager_pay: s.manager_pay })
  return (
    <>
      <Part title={tr('কমিশন কিসের ওপর', 'What commission is taken of')}>
        <Choice wrap label={tr('কমিশন কিসের ওপর', 'What commission is taken of')} value={row.commission_on} onChange={(commission_on) => setRow({ ...row, commission_on })} options={[{ value: 'net', label: tr('ছাড়ের পরের দামে', 'The price after the discount') }, { value: 'gross', label: tr('ছাড়ের আগের দামে', 'The price before the discount') }]} />
        <p className="mt-2 text-sm text-soft">{row.commission_on === 'net' ? tr('৳২,০০০ টাকার কাজে ১০% ছাড় দিলে কমিশন হবে ৳১,৮০০ টাকার ওপর।', 'With 10% off a service of ৳2,000, commission is taken of ৳1,800.') : tr('৳২,০০০ টাকার কাজে ১০% ছাড় দিলেও কমিশন হবে ৳২,০০০ টাকার ওপর।', 'With 10% off a service of ৳2,000, commission is still taken of ৳2,000.')} {tr('বদলালে এরপরের বিল থেকে কার্যকর হবে।', 'A change counts for bills made after it.')}</p>
      </Part>
      <Part title={tr('হাজিরা', 'Attendance')}>
        <Choice wrap label={tr('হাজিরা', 'Attendance')} value={row.clock} onChange={(clock) => setRow({ ...row, clock })} options={[{ value: 'counter', label: tr('কাউন্টারের ডিভাইসে', 'On the device at the counter') }, { value: 'any', label: tr('নিজের ফোনেও', 'Also on their own phone') }, { value: 'off', label: tr('শুধু ম্যানেজার লিখবেন', 'Only the manager writes it') }]} />
        <p className="mt-2 text-sm text-soft">{tr('কর্মচারী PIN দিয়ে ঢুকে "এসেছি" ও "যাচ্ছি" চাপবেন।', 'Staff sign in with their PIN and press "I am here" and "I am leaving".')}</p>
      </Part>
      <Part title={tr('বেতনের হিসাব', 'Wages')}><Check checked={row.manager_pay} onChange={(manager_pay) => setRow({ ...row, manager_pay })} hint={tr('নিজের বেতন তিনি কখনোই নিজে বদলাতে পারবেন না।', 'They can never change their own.')}>{tr('ম্যানেজার সবার বেতন ও কমিশন দেখতে ও দিতে পারবেন', 'A manager may see and settle the wages of everybody')}</Check></Part>
      <Save busy={busy} onClick={() => save(() => put('settings', row))} />
    </>
  )
}

function StockTab() {
  const s = useBoot().settings
  const [busy, save] = useSave()
  const [row, setRow] = useState({ overuse: (s.overuse / 100) as number | null, days: s.expiry_days as number | null })
  return (
    <Part title={tr('স্টকের সতর্কতা', 'Warnings of the stock')}>
      <div className="space-y-4">
        <Field label={tr('রেসিপির চেয়ে শতকরা কত বেশি লাগলে কারণ লিখতে হবে', 'Percent above the recipe that needs a reason')} hint={tr('২০ দিলে ৬০ গ্রামের জায়গায় ৭২ গ্রাম পর্যন্ত কারণ লাগবে না।', 'With 20, up to 72 g instead of 60 g needs none.')}><Whole value={row.overuse} onChange={(overuse) => setRow({ ...row, overuse })} /></Field>
        <Field label={tr('মেয়াদ শেষ হওয়ার কত দিন আগে জানাবে', 'Days before the expiry to tell you')}><Whole value={row.days} onChange={(days) => setRow({ ...row, days })} /></Field>
        <Save busy={busy} disabled={row.overuse === null || row.overuse > 100 || !row.days || row.days > 365} onClick={() => save(() => put('settings', { overuse: row.overuse! * 100, expiry_days: row.days }))} />
      </div>
    </Part>
  )
}

interface Device { id: number; name: string; member: string | null; branch: string | null; seen_at: string | null }
function Devices() {
  const boot = useBoot()
  const refresh = useRefresh()
  const [adding, setAdding] = useState(false)
  const [out, setOut] = useState<Device | null>(null)
  const [fresh, setFresh] = useState(false)
  const query = useQuery({ queryKey: ['devices'], queryFn: () => get<{ devices: Device[] }>('settings/devices'), refetchInterval: 15_000 })
  const many = boot.branches.filter((b) => b.is_active).length > 1
  const tv = `${BASE}/tv/${boot.tv_key}${many ? `?branch=${boot.branch.id}` : ''}`
  return (
    <>
      <Part title={tr('যেসব ডিভাইসে PIN দিয়ে ঢোকা যায়', 'Devices that open with a PIN')} extra={<Button small look="main" icon={Plus} onClick={() => setAdding(true)}>{tr('ডিভাইস যোগ', 'Add a device')}</Button>}>
        <Loaded query={query}>{({ devices }) => devices.length ? <ul className="divide-y divide-line border-y border-line bg-white">{devices.map((d) => <li key={d.id} className="flex min-h-13 items-center gap-3 px-4"><span className="grow leading-snug"><span className="font-medium">{d.name}</span>{d.member && <span className="text-sm text-soft"> ({d.member})</span>}{many && d.branch && <span className="text-sm text-soft">, {d.branch}</span>}<span className="block text-sm text-soft">{d.seen_at && tr(`শেষ ব্যবহার ${date(d.seen_at.slice(0, 10))}, ${clock(d.seen_at)}`, `Last used ${date(d.seen_at.slice(0, 10))}, ${clock(d.seen_at)}`)}</span></span><Button look="quiet" small icon={Trash2} aria-label={tr('ডিভাইস সরান', 'Remove the device')} onClick={() => setOut(d)} /></li>)}</ul>
          : <Empty title={tr('এখনো কোনো ডিভাইস যোগ করা হয়নি', 'No devices yet')}>{tr('কাউন্টারের কম্পিউটার, ট্যাব বা স্টাফের ফোন যোগ করুন। তারপর সেখানে নাম বেছে PIN দিলেই ঢোকা যাবে।', 'Add the computer at the counter, a tablet or phones of staff. There one picks a name and enters the PIN.')}</Empty>}</Loaded>
      </Part>
      <Part title={tr('অপেক্ষার ঘরের টিভি', 'TV in the waiting room')}>
        <p className="mb-3 text-soft">{tr('টিভির ব্রাউজারে এই লিংক খুলুন। শুধু টোকেন নম্বর দেখাবে, কারও নাম নয়।', 'Open this link in the browser of the TV. It shows token numbers only, never names.')}</p>
        <Copyable text={tv} /><div className="mt-3 flex gap-2"><Button icon={MonitorPlay} onClick={() => window.open(tv, '_blank', 'noopener')}>{tr('খুলে দেখুন', 'Open it')}</Button><Button look="quiet" onClick={() => setFresh(true)}>{tr('নতুন লিংক বানান', 'Make a new link')}</Button></div>
      </Part>
      {adding && <AddDevice onClose={() => { setAdding(false); void refresh() }} />}
      {out && <Ask title={tr('ডিভাইস সরাবেন?', 'Remove the device?')} text={tr(`${out.name}: এখানে যিনি ঢুকে আছেন তিনিও বের হয়ে যাবেন।`, `${out.name}: whoever is signed in there is signed out.`)} yes={tr('সরান', 'Remove')} danger onYes={async () => { await del(`settings/devices/${out.id}`); await refresh() }} onClose={() => setOut(null)} />}
      {fresh && <Ask title={tr('নতুন লিংক?', 'A new link?')} text={tr('আগের লিংক আর কাজ করবে না।', 'The old one stops working.')} yes={tr('বানান', 'Make it')} onYes={async () => { await post('settings/tv-key'); await refresh() }} onClose={() => setFresh(false)} />}
    </>
  )
}
function AddDevice({ onClose }: { onClose: () => void }) {
  const boot = useBoot()
  const [busy, work] = useWork()
  const [name, setName] = useState('')
  const [member, setMember] = useState(0)
  const [made, setMade] = useState<{ code: string; url: string } | null>(null)
  return (
    <Sheet title={tr('ডিভাইস যোগ', 'Add a device')} onClose={onClose} foot={made ? <Button look="main" className="grow" onClick={onClose}>{tr('হয়েছে', 'Done')}</Button> : <Button look="main" className="grow" busy={busy} disabled={!name.trim()} onClick={() => work(async () => setMade(await post('settings/devices', { name: name.trim(), member_id: member || null })))}>{tr('কোড বানান', 'Make a code')}</Button>}>
      {made ? <div className="space-y-4"><p>{tr('ঐ ডিভাইসের ক্যামেরায় QR স্ক্যান করুন, অথবা সেখানে অ্যাপ খুলে কোডটি লিখুন। কোড ৩০ মিনিট চলবে, একবারই কাজ করবে।', 'Scan the QR with that device, or open the app there and enter the code. It lasts 30 minutes and works once.')}</p><p className="text-center text-2xl font-bold tracking-[0.2em] select-all">{made.code}</p><Qr text={made.url} name="device" /></div>
        : <div className="space-y-4"><Field label={tr('ডিভাইসের নাম', 'Name of the device')}><Input value={name} maxLength={80} placeholder={tr('কাউন্টারের কম্পিউটার', 'Counter computer')} onChange={(e) => setName(e.target.value)} /></Field>
          <Field label={tr('কে ব্যবহার করবেন', 'Who uses it')} hint={tr('কারও নিজের ফোন হলে তাঁর নাম দিন, তখন শুধু তিনিই ঢুকতে পারবেন।', 'For somebody\'s own phone choose them; only they can sign in there.')}><Select value={member} onChange={(e) => setMember(+e.target.value)}><option value={0}>{tr('সবাই', 'Everybody')}</option>{boot.members.filter((m) => m.is_active && m.has_pin).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field></div>}
    </Sheet>
  )
}

interface Entry { id: number; at: string; who: string | null; action: string; subject: string | null; details: Record<string, unknown> | null }
function Log() {
  const query = useQuery({ queryKey: ['audits'], queryFn: () => get<{ rows: Entry[] }>('settings/audits') })
  const word = (a: string) => ({ 'bill.discount': tr('ছাড় দিয়েছেন', 'Gave a discount'), 'bill.refund': tr('টাকা ফেরত দিয়েছেন', 'Refunded'), 'bill.void': tr('বিল বাতিল করেছেন', 'Voided a bill'), 'booking.cancelled': tr('বুকিং বাতিল করেছেন', 'Cancelled a booking'), 'booking.no_show': tr('আসেননি লিখেছেন', 'Marked a no-show'), 'advance.return': tr('অগ্রিম ফেরত দিয়েছেন', 'Gave back an advance'),
    'bridal.cancel': tr('ব্রাইডাল ফাইল বাতিল করেছেন', 'Cancelled a bridal file'), 'photo.delete': tr('ছবি মুছেছেন', 'Deleted a picture'), 'member.add': tr('কর্মচারী যোগ করেছেন', 'Added a person'), 'member.change': tr('কর্মচারীর তথ্য বদলেছেন', 'Changed a person'), 'device.add': tr('ডিভাইস যোগ করেছেন', 'Added a device'), 'device.remove': tr('ডিভাইস সরিয়েছেন', 'Removed a device'), 'settings.wallets': tr('পেমেন্ট নম্বর বদলেছেন', 'Changed the payment numbers'), 'settings.qr': tr('বাংলা QR বদলেছেন', 'Changed the Bangla QR'), 'deposit.accept': tr('অগ্রিমের TrxID গ্রহণ করেছেন', 'Accepted a TrxID'), 'deposit.refuse': tr('TrxID ফিরিয়েছেন', 'Refused a TrxID'),
    'commission.rate': tr('কমিশনের হার দিয়েছেন', 'Set a commission rate'), 'commission.target': tr('টার্গেট দিয়েছেন', 'Set a target'), 'pay.terms': tr('বেতন ঠিক করেছেন', 'Set a salary'), 'pay.bonus': tr('বোনাস লিখেছেন', 'Added a bonus'), 'pay.extra': tr('বাড়তি টাকা লিখেছেন', 'Added something extra'), 'pay.cut': tr('বেতন থেকে কাটা লিখেছেন', 'Took something off the wages'),
    'slip.approve': tr('বেতন অনুমোদন করেছেন', 'Approved the wages'), 'slip.void': tr('বেতনের স্লিপ বাতিল করেছেন', 'Voided a pay slip'), 'staff.salary': tr('বেতন দিয়েছেন', 'Paid wages'), 'staff.advance': tr('কর্মচারীর অগ্রিম লিখেছেন', 'Recorded a staff advance'), 'staff.tips': tr('টিপস বুঝিয়ে দিয়েছেন', 'Handed over tips'), 'staff.undo': tr('কর্মচারীর পেমেন্ট ফিরিয়ে নিয়েছেন', 'Took back a staff payment'),
    'attendance.change': tr('হাজিরা বদলেছেন', 'Changed attendance'), 'attendance.clear': tr('হাজিরা মুছেছেন', 'Cleared attendance'), 'leave.approved': tr('ছুটি দিয়েছেন', 'Approved leave'), 'leave.refused': tr('ছুটি দেননি', 'Refused leave'), 'leave.dropped': tr('ছুটি তুলে নিয়েছেন', 'Dropped a leave'), 'work.redo': tr('আবার করা কাজ লিখেছেন', 'Recorded work done again'),
    'stock.waste': tr('স্টক থেকে বাদ দিয়েছেন', 'Took off the shelf'), 'stock.count': tr('স্টক গুনে মিলিয়েছেন', 'Counted the stock'), 'stock.expiry': tr('মেয়াদের তারিখ বদলেছেন', 'Changed an expiry date'), 'product.price': tr('পণ্যের দাম বদলেছেন', 'Changed the price of a product'), 'purchase.void': tr('কেনাকাটা বাতিল করেছেন', 'Voided a purchase'), 'supplier.undo': tr('সাপ্লায়ারের পেমেন্ট ফিরিয়ে নিয়েছেন', 'Took back a payment to a supplier'),
    'recipe.change': tr('রেসিপি বদলেছেন', 'Changed a recipe'), 'rental.charge': tr('ভাড়ার জামানত থেকে কেটেছেন', 'Charged for a rental'), 'paper.delete': tr('কাগজ মুছেছেন', 'Deleted a paper'),
    'customer.care': tr('এলার্জি বা ত্বকের তথ্য বদলেছেন', 'Changed allergy or skin notes'), 'photo.add': tr('কাস্টমারের ছবি যোগ করেছেন', 'Added a picture of a customer'), 'photo.consent': tr('ছবির অনুমতি বদলেছেন', 'Changed the consent for a picture'), 'points.fix': tr('পয়েন্ট ঠিক করেছেন', 'Corrected points'), 'pass.return': tr('প্যাকেজ ফেরত নিয়েছেন', 'Took back a package'), 'pass.extend': tr('প্যাকেজের মেয়াদ বাড়িয়েছেন', 'Extended a package'), 'offer.save': tr('অফার লিখেছেন', 'Saved an offer'),
    'cash.close': tr('ক্যাশ গুনেছেন', 'Counted the drawer'), 'expense.undo': tr('খরচ ফিরিয়ে নিয়েছেন', 'Took back an expense'), 'cheque.clear': tr('চেক পাস লিখেছেন', 'Cleared a cheque'), 'cheque.bounced': tr('চেক বাউন্স লিখেছেন', 'Marked a cheque as bounced'), 'cheque.cancelled': tr('চেক বাতিল করেছেন', 'Cancelled a cheque'), 'partner.in': tr('অংশীদারের দেওয়া টাকা লিখেছেন', 'Recorded money from a partner'), 'partner.out': tr('অংশীদারের তোলা টাকা লিখেছেন', 'Recorded money to a partner'), 'partner.undo': tr('অংশীদারের লেনদেন ফিরিয়ে নিয়েছেন', 'Took back money of a partner'),
    'profit.share': tr('লাভ ভাগ করেছেন', 'Shared the profit'), 'profit.undo': tr('লাভের ভাগ ফিরিয়ে নিয়েছেন', 'Took back the sharing'), 'branch.save': tr('শাখার তথ্য লিখেছেন', 'Saved a branch'), 'member.transfer': tr('কর্মচারী বদলি করেছেন', 'Transferred a person'), 'stock.transfer': tr('অন্য শাখায় মাল পাঠিয়েছেন', 'Sent stock to another branch'), 'data.export': tr('Excel নামিয়েছেন', 'Downloaded Excel'), 'data.import': tr('Excel থেকে তুলেছেন', 'Imported from Excel'),
    'settings.vat': tr('VAT-এর নিয়ম বদলেছেন', 'Changed the VAT rules'), 'settings.points': tr('পয়েন্টের নিয়ম বদলেছেন', 'Changed the rules for points'),
    'settings.commission_on': tr('কমিশনের নিয়ম বদলেছেন', 'Changed the rule of commission'), 'settings.manager_pay': tr('ম্যানেজারের বেতন দেখার অনুমতি বদলেছেন', 'Changed whether a manager sees wages') })[a] ?? a
  const sheets: Record<string, string> = { customers: tr('কাস্টমার', 'Customers'), bills: tr('বিল', 'Bills'), lines: tr('কোন বিলে কী কাজ', 'Lines of the bills'), services: tr('সার্ভিস ও দাম', 'Services'), products: tr('পণ্য ও স্টক', 'Products'), stock: tr('স্টক', 'Stock'), expenses: tr('খরচ', 'Expenses'), all: tr('সবকিছু', 'Everything') }
  return <Part title={tr('টাকা, বাতিল ও নিরাপত্তার কাজ', 'Money, voids and security')}><Loaded query={query}>{({ rows }) => rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((r) => <li key={r.id} className="px-4 py-2 leading-snug"><span className="font-medium">{r.who ?? tr('সিস্টেম', 'System')}</span> {word(r.action)} {r.subject && <span className="text-accent">{/^\d{11}$/.test(latin(r.subject)) ? phone(r.subject) : r.action.startsWith('data.') ? sheets[r.subject] ?? r.subject : num(r.subject)}</span>}<span className="block text-sm text-soft">{date(r.at.slice(0, 10))}, {clock(r.at)}{typeof r.details?.reason === 'string' && ` · ${r.details.reason}`}</span></li>)}</ul> : <Empty title={tr('এখনো কোনো রেকর্ড নেই', 'Nothing yet')} />}</Loaded></Part>
}
