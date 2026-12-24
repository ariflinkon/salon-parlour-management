import { useQuery } from '@tanstack/react-query'
import { ClipboardCheck, PackageOpen, PackagePlus, Pencil, Plus, Search, Tag as TagIcon, Trash2, Truck } from 'lucide-react'
import { useDeferredValue, useState, type ReactNode } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { serviceOf, useBoot, useRefresh } from '../lib/boot'
import { addDays, amount, clock, date, latin, num, percent, taka, today, unitWord } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { byLength, range } from '../lib/money'
import type { BranchRow, Length, Product, Service, Unit } from '../lib/types'
import { LENGTHS, lengthWord } from '../lib/words'
import { LabelSheet, type Label } from '../parts/Labels'
import { Bar, Body } from '../parts/Shell'
import { Button, Check, Choice, cx, Empty, Field, Input, Loaded, Money, Part, Qty, Row, Rows, Select, Sheet, Tabs, Tag, useToast, useWork, Whole } from '../parts/ui'
import { Purchases, Suppliers } from './Buy'

export interface Good extends Omit<Product, 'stock' | 'expired'> { open_days: number | null; min_qty: number | null; brand: string | null; importer: string | null; country: string | null; approval: string | null }
interface GoodRow extends Good { qty: number; opened: number; expired: number; worth: number; low: boolean }
interface Watch { product_id: number; name: string; unit: Unit; qty: number; until: string; expired: boolean; batch_id: number; code: string | null; container_id: number | null; number: number | null }
interface Shelf { products: GoodRow[]; watch: Watch[] }

export const useShelf = () => useQuery({ queryKey: ['stock'], queryFn: () => get<Shelf>('stock') })
const purposeWord = (p: Good['purpose']) => ({ sale: tr('বিক্রির', 'For sale'), work: tr('কাজে লাগে', 'For work'), both: tr('দুটোই', 'Both') })[p]
/** "2 packs and 40 grams": people count packs, not grams. */
export const inPacks = (qty: number, p: { unit: Unit; pack: number }) => {
  if (p.pack === 1 || qty < p.pack * 1000) return amount(qty, p.unit)
  const packs = Math.floor(qty / (p.pack * 1000))
  const rest = qty - packs * p.pack * 1000
  return tr(`${num(packs)} প্যাক`, `${packs} packs`) + (rest ? ` + ${amount(rest, p.unit)}` : '')
}
const TABS = () => [['goods', tr('পণ্য', 'Products')], ['watch', tr('মেয়াদ ও কম স্টক', 'Expiry and low stock')], ['recipes', tr('রেসিপি ও খরচ', 'Recipes and cost')], ['used', tr('কত লেগেছে', 'What was used')], ['purchases', tr('কেনাকাটা', 'Purchases')], ['suppliers', tr('সাপ্লায়ার', 'Suppliers')]] as const

export default function StockPage() {
  const [query, setQuery] = useSearchParams()
  const tab = (query.get('tab') ?? 'goods') as ReturnType<typeof TABS>[number][0]
  return (
    <>
      <Bar title={tr('স্টক ও পণ্য', 'Stock and products')} />
      <Tabs label={tr('স্টকের ভাগ', 'Parts of the stock')} value={tab} onChange={(key) => setQuery({ tab: key }, { replace: true })} tabs={TABS()} />
      <Body>{{ goods: <Goods />, watch: <WatchList />, recipes: <Recipes />, used: <Used />, purchases: <Purchases />, suppliers: <Suppliers /> }[tab]}</Body>
    </>
  )
}

function Goods() {
  const shelf = useShelf()
  const navigate = useNavigate()
  const [text, setText] = useState('')
  const [kind, setKind] = useState<'all' | 'sale' | 'work'>('all')
  const [open, setOpen] = useState(false)
  const q = useDeferredValue(latin(text).trim().toLowerCase())
  return (
    <>
      <div className="mb-4 flex flex-wrap gap-2">
        <div className="relative min-w-56 grow"><Search size={18} aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft" /><Input type="search" className="pl-10!" aria-label={tr('পণ্য খুঁজুন', 'Search products')} placeholder={tr('নাম, ব্র্যান্ড বা বারকোড', 'Name, brand or barcode')} value={text} onChange={(e) => setText(e.target.value)} /></div>
        <Choice label={tr('কোন পণ্য', 'Which products')} value={kind} onChange={setKind} options={[{ value: 'all', label: tr('সব', 'All') }, { value: 'sale', label: tr('বিক্রির', 'For sale') }, { value: 'work', label: tr('কাজের', 'For work') }]} />
        <Button icon={PackagePlus} onClick={() => navigate('/purchases/new')}>{tr('মাল কিনলাম', 'Enter a purchase')}</Button>
        <Button look="main" icon={Plus} onClick={() => setOpen(true)}>{tr('পণ্য যোগ', 'Add a product')}</Button>
      </div>
      <Loaded query={shelf}>{({ products }) => {
        const rows = products.filter((p) => (kind === 'all' || p.purpose === kind || p.purpose === 'both') && (!q || [p.name, p.brand, p.barcode].some((t) => t && latin(t).toLowerCase().includes(q))))
        if (!products.length) return <Empty title={tr('এখনো কোনো পণ্য নেই', 'No products yet')}>{tr('যা বিক্রি করেন (শ্যাম্পু, সিরাম) আর যা কাজে লাগে (কালার, ক্রিম) দুটোই যোগ করুন। তখন কোন কাজে কত খরচ হলো তা দেখা যাবে।', 'Add what you sell (shampoo, serum) and what you use (colour, cream). Then you see what every service really costs.')}</Empty>
        return (
          <>
            <p className="mb-2 text-sm text-soft">{tr(`স্টকের মোট কেনা দাম ${taka(products.reduce((n, p) => n + p.worth, 0))}`, `The stock cost ${taka(products.reduce((n, p) => n + p.worth, 0))}`)}</p>
            {rows.length ? <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((p) => (
              <li key={p.id}><Link to={`/stock/${p.id}`} className="grid min-h-14 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 px-4 py-2 hover:bg-wash">
                <span className="leading-snug"><span className={cx('font-medium', !p.is_active && 'text-soft')}>{p.name}</span>{!p.is_active && <> <Tag tone="plain">{tr('বন্ধ', 'Off')}</Tag></>}<span className="block text-sm text-soft">{[p.brand, purposeWord(p.purpose), p.pack > 1 && tr(`${num(p.pack)} ${unitWord(p.unit)}-এর প্যাক`, `pack of ${p.pack} ${unitWord(p.unit)}`), p.purpose !== 'work' && taka(p.price)].filter(Boolean).join(' · ')}</span></span>
                <span className="text-right leading-snug"><span className={cx('block font-semibold', p.qty <= 0 && 'text-bad')}>{inPacks(p.qty, p)}</span>{p.expired > 0 ? <Tag tone="bad">{tr('মেয়াদ শেষ আছে', 'Some expired')}</Tag> : p.low ? <Tag tone="wait">{tr('কম আছে', 'Low')}</Tag> : p.opened > 0 && <span className="text-xs text-soft">{tr(`খোলা ${amount(p.opened, p.unit)}`, `${amount(p.opened, p.unit)} open`)}</span>}</span>
              </Link></li>))}</ul> : <Empty title={tr('এই নামে কিছু পাওয়া যায়নি', 'Nothing with this name')} />}
          </>
        )
      }}</Loaded>
      {open && <GoodEdit onClose={() => setOpen(false)} onSaved={(id) => navigate(`/stock/${id}`)} />}
    </>
  )
}

export function GoodEdit({ old, used, onClose, onSaved }: { old?: Good; used?: boolean; onClose: () => void; onSaved?: (id: number) => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [p, setP] = useState<Omit<Good, 'id' | 'price'> & { price: number | null }>(() => old ?? { name: '', barcode: null, price: null, is_active: true, purpose: 'sale', unit: 'piece', pack: 1, open_days: null, min_qty: null, brand: null, importer: null, country: null, approval: null })
  const set = (c: Partial<typeof p>) => setP((x) => ({ ...x, ...c }))
  const words = (key: 'barcode' | 'brand' | 'importer' | 'country' | 'approval', label: string, most: number, hint?: ReactNode) => <Field label={label} hint={hint}><Input value={p[key] ?? ''} maxLength={most} onChange={(e) => set({ [key]: e.target.value })} /></Field>
  const sold = p.purpose !== 'work'
  return (
    <Sheet title={old ? old.name : tr('পণ্য যোগ', 'Add a product')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!p.name.trim() || (sold && p.price === null) || !p.pack} onClick={() => work(async () => {
      const body = { ...Object.fromEntries(Object.entries(p).map(([k, v]) => [k, typeof v === 'string' ? v.trim() || null : v])), price: sold ? p.price : p.price ?? 0 }
      const { id } = await (old ? put<{ id: number }>(`products/${old.id}`, body) : post<{ id: number }>('products', body)); await refresh(); onClose(); onSaved?.(id)
    })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={p.name} maxLength={120} onChange={(e) => set({ name: e.target.value })} /></Field>
        <div><p className="mb-1 text-sm font-medium">{tr('কী কাজে', 'What it is for')}</p><Choice label={tr('কী কাজে', 'What it is for')} value={p.purpose} onChange={(purpose) => set({ purpose })} options={[{ value: 'sale', label: tr('বিক্রির', 'For sale') }, { value: 'work', label: tr('কাজে লাগে', 'For work') }, { value: 'both', label: tr('দুটোই', 'Both') }]} /></div>
        <div className="grid grid-cols-2 gap-3">
          <Field label={tr('কীসে মাপা হয়', 'Measured in')}><Select value={p.unit} disabled={used} onChange={(e) => set({ unit: e.target.value as Unit, pack: e.target.value === 'piece' ? 1 : p.pack })}>{(['piece', 'g', 'ml'] as const).map((u) => <option key={u} value={u}>{unitWord(u)}</option>)}</Select></Field>
          <Field label={p.unit === 'piece' ? tr('এক প্যাকে কয়টি', 'Pieces in a pack') : tr(`এক প্যাকে কত ${unitWord(p.unit)}`, `${unitWord(p.unit)} in a pack`)}><Whole value={p.pack || null} disabled={used} onChange={(pack) => set({ pack: pack ?? 0 })} /></Field>
        </div>
        <p className="-mt-2 text-xs text-soft">{used ? tr('স্টক লেখা হয়ে গেছে, তাই একক ও প্যাক আর বদলানো যায় না।', 'Stock was entered already, so the unit and the pack stay.') : tr('যেমন ১০০ গ্রামের কালার টিউব: একক গ্রাম, প্যাক ১০০। বিক্রি সব সময় পুরো প্যাক হিসেবে হয়।', 'A colour tube of 100 g: unit g, pack 100. Whole packs are sold.')}</p>
        {sold && <Field label={tr('এক প্যাকের বিক্রির দাম', 'Selling price of a pack')}><Money value={p.price} onChange={(price) => set({ price })} /></Field>}
        <div className="grid grid-cols-2 gap-3">
          <Field label={tr('কত কমলে জানাবে', 'Tell me when below')}><Qty unit={p.unit} value={p.min_qty} onChange={(min_qty) => set({ min_qty })} /></Field>
          <Field label={tr('খোলার পর কত দিন ভালো', 'Days good after opening')}><Whole value={p.open_days} onChange={(open_days) => set({ open_days: open_days || null })} /></Field>
        </div>
        {words('barcode', tr('বারকোড (না দিলেও চলে)', 'Barcode (optional)'), 60, tr('এই ঘরে ক্লিক করে স্ক্যানার দিয়ে স্ক্যান করা যায়।', 'Click here and use the scanner.'))}
        <details open={!!(p.brand || p.importer || p.country || p.approval)}><summary className="min-h-9 font-medium">{tr('পরিদর্শনের জন্য তথ্য', 'For an inspection')}</summary>
          <div className="mt-2 space-y-4">
            <div className="grid grid-cols-2 gap-3">{words('brand', tr('ব্র্যান্ড', 'Brand'), 80)}{words('country', tr('কোন দেশের', 'Country'), 60)}</div>
            {words('importer', tr('আমদানিকারক বা প্রস্তুতকারক', 'Importer or maker'), 160, tr('প্যাকের গায়ের স্টিকারে লেখা থাকে।', 'It stands on the sticker of the pack.'))}
            {words('approval', tr('BSTI বা DGDA নম্বর', 'BSTI or DGDA number'), 80)}
          </div>
        </details>
        {old && <Check checked={p.is_active} onChange={(is_active) => set({ is_active })}>{tr('পণ্যটি চালু আছে', 'In use')}</Check>}
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- one product

interface Source { batch_id: number | null; code: string | null; expires_on: string | null; came_on: string | null; supplier: string | null; left: number; worth: number; container: { id: number; number: number; opened_on: string; use_by: string | null; by: string | null } | null }
interface OneGood { product: Good; sources: Source[]; missing: number; moves: { id: number; qty: number; cost: number; kind: string; ref_type: string | null; ref_id: number | null; note: string | null; who: string | null; at: string }[]; services: number[] }
const moveWord = (k: string) => ({ in: tr('এসেছে', 'Came in'), sale: tr('বিক্রি', 'Sold'), return: tr('কাস্টমার ফেরত দিয়েছেন', 'Returned by a customer'), void: tr('বাতিল', 'Voided'), use: tr('কাজে লেগেছে', 'Used at work'), unuse: tr('কাজের হিসাব ঠিক করা', 'Use put right'), waste: tr('বাদ দেওয়া', 'Taken off'), adjust: tr('গুনে মেলানো', 'Counted'), move: tr('শাখা বদলি', 'Between branches'), settle: tr('আগের বিক্রির সাথে মেলানো', 'Matched with earlier sales') })[k] ?? k
const REASONS = () => [['expired', tr('মেয়াদ শেষ', 'Expired')], ['damaged', tr('নষ্ট বা ভাঙা', 'Damaged')], ['lost', tr('হারিয়ে গেছে', 'Lost')], ['tester', tr('টেস্টার বা উপহার', 'Tester or gift')], ['supplier', tr('সাপ্লায়ারকে ফেরত', 'Back to the supplier')]] as const
export const wasteWord = (note: string | null) => { const [why, ...rest] = (note ?? '').split(': '); const word = REASONS().find(([k]) => k === why)?.[1]; return word ? [word, rest.join(': ')].filter(Boolean).join(', ') : note }

export function GoodPage() {
  const { id } = useParams()
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [ask, setAsk] = useState<'edit' | 'add' | 'count' | null>(null)
  const [out, setOut] = useState<Source | null>(null)
  const [batch, setBatch] = useState<Source | null>(null)
  const [label, setLabel] = useState<Label | null>(null)
  const [away, setAway] = useState<Source | null>(null)
  const elsewhere = boot.branches.filter((b) => b.is_active && b.id !== boot.branch.id)
  const query = useQuery({ queryKey: ['stock', id], queryFn: () => get<OneGood>(`stock/${id}`) })
  return (
    <>
      <Bar title={query.data?.product.name ?? tr('পণ্য', 'Product')} back="/stock" />
      <Body>
        <Loaded query={query}>{({ product: p, sources, missing, moves, services }) => {
          const bad = (s: Source) => { const until = s.container ? s.container.use_by : s.expires_on; return until !== null && until < today() }
          const good = sources.filter((s) => !bad(s)).reduce((n, s) => n + s.left, 0) - missing
          const opens = p.unit !== 'piece' || p.open_days !== null
          return (
            <>
              <div className="mb-6 flex flex-wrap gap-2">
                <Button look="main" icon={PackagePlus} onClick={() => navigate(`/purchases/new?product=${p.id}`)}>{tr('মাল কিনলাম', 'Enter a purchase')}</Button>
                <Button onClick={() => setAsk('add')}>{tr('আগে থেকে ছিল', 'It was here already')}</Button>
                <Button icon={ClipboardCheck} onClick={() => setAsk('count')}>{tr('গুনে মেলান', 'Count it')}</Button>
                <Button icon={Pencil} onClick={() => setAsk('edit')}>{tr('তথ্য বদলান', 'Change')}</Button>
              </div>
              {missing > 0 && <p className="mb-5 bg-wait-wash px-4 py-2.5 text-wait">{tr(`${amount(missing, p.unit)} বিক্রি বা ব্যবহার হয়েছে, কিন্তু কবে এসেছে তা লেখা হয়নি। চালান লিখলে নিজে থেকেই মিলে যাবে।`, `${amount(missing, p.unit)} went out before anybody entered that it came in. Enter the purchase and it is matched.`)}</p>}
              <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_340px]">
                <div className="min-w-0">
                  <Part title={tr('তাকে যা আছে', 'On the shelf')} extra={<span className="text-sm text-soft">{tr('উপরেরটি আগে বের হবে', 'The first goes out first')}</span>}>
                    {sources.length ? <ul className="divide-y divide-line border-y border-line bg-white">{sources.map((s) => (
                      <li key={`${s.batch_id}-${s.container?.id}`} className="px-4 py-3">
                        <div className="flex items-start justify-between gap-3 leading-snug">
                          <div><p className="font-semibold">{s.container ? tr(`খোলা কৌটা ${num(s.container.number)}`, `Open pack ${s.container.number}`) : s.batch_id ? tr('না খোলা', 'Unopened') : tr('ব্যাচ লেখা নেই', 'Without a batch')}{s.code && <span className="font-normal text-soft"> · {tr('ব্যাচ', 'batch')} {s.code}</span>}</p>
                            <p className="text-sm text-soft">{s.container ? [tr(`খুলেছে ${date(s.container.opened_on)}`, `Opened ${date(s.container.opened_on)}`), s.container.by, s.container.use_by && tr(`ব্যবহার করুন ${date(s.container.use_by, true)} পর্যন্ত`, `use until ${date(s.container.use_by, true)}`)].filter(Boolean).join(', ') : [s.expires_on && tr(`মেয়াদ ${date(s.expires_on, true)}`, `Expires ${date(s.expires_on, true)}`), s.came_on && tr(`এসেছে ${date(s.came_on, true)}`, `came ${date(s.came_on, true)}`), s.supplier].filter(Boolean).join(', ')}</p></div>
                          <div className="shrink-0 text-right"><p className="font-semibold">{s.container ? amount(s.left, p.unit) : inPacks(s.left, p)}</p><p className="text-sm text-soft">{taka(s.worth)}</p>{bad(s) && <Tag tone="bad">{tr('মেয়াদ শেষ', 'Expired')}</Tag>}</div>
                        </div>
                        {s.batch_id && <div className="mt-2 flex flex-wrap gap-2">
                          <Button small icon={TagIcon} onClick={() => setLabel({ name: p.name, code: s.code, expires_on: s.expires_on, container: s.container })}>{tr('লেবেল', 'Label')}</Button>
                          {s.container ? <Button small busy={busy} onClick={() => work(async () => { await post(`containers/${s.container!.id}/finish`, { thrown: false }); await refresh() })}>{tr('কৌটা শেষ', 'It is empty')}</Button>
                            : <>{opens && !bad(s) && <Button small icon={PackageOpen} busy={busy} onClick={() => work(async () => { const { container } = await post<{ container: NonNullable<Source['container']> }>(`batches/${s.batch_id}/open`); await refresh(); setLabel({ name: p.name, code: s.code, expires_on: s.expires_on, container }) })}>{tr('খুলুন', 'Open one')}</Button>}<Button small icon={Pencil} onClick={() => setBatch(s)}>{tr('ব্যাচ ও মেয়াদ', 'Batch and expiry')}</Button>{elsewhere.length > 0 && s.left >= p.pack * 1000 && <Button small icon={Truck} onClick={() => setAway(s)}>{tr('অন্য শাখায়', 'To another branch')}</Button>}</>}
                          <Button small look="quiet" icon={Trash2} onClick={() => setOut(s)}>{tr('বাদ দিন', 'Take off')}</Button>
                        </div>}
                      </li>))}</ul> : <Empty title={tr('স্টকে কিছু নেই', 'Nothing on the shelf')}>{tr('নতুন মাল এলে "মাল কিনলাম" চাপুন। অ্যাপ নেওয়ার আগে থেকেই থাকলে "আগে থেকে ছিল" চাপুন।', 'Press "Enter a purchase" for new goods, or "It was here already" for what you had before.')}</Empty>}
                  </Part>
                </div>
                <div className="min-w-0">
                  <Part title={tr('হিসাব', 'Figures')}><Rows>
                    <Row strong label={tr('ভালো আছে', 'Good')} tone={good <= 0 ? 'bad' : undefined}>{inPacks(good, p)}</Row>
                    {p.min_qty !== null && <Row label={tr('কমলে জানাবে', 'Low below')}>{amount(p.min_qty, p.unit)}</Row>}
                    {p.purpose !== 'work' && <Row label={tr('বিক্রির দাম', 'Selling price')}>{taka(p.price)}</Row>}
                    {p.open_days !== null && <Row label={tr('খোলার পর', 'After opening')}>{tr(`${num(p.open_days)} দিন`, `${p.open_days} days`)}</Row>}
                    {p.brand && <Row label={tr('ব্র্যান্ড', 'Brand')}>{p.brand}{p.country && `, ${p.country}`}</Row>}
                    {p.importer && <Row label={tr('আমদানিকারক', 'Importer')}>{p.importer}</Row>}
                    {p.approval && <Row label="BSTI/DGDA">{p.approval}</Row>}
                  </Rows></Part>
                  {services.length > 0 && <Part title={tr('যেসব সার্ভিসে লাগে', 'Used in')}><ul className="divide-y divide-line border-y border-line bg-white">{services.map((s) => { const one = serviceOf(boot, s); return one && <li key={s} className="px-4 py-2">{named(one)}</li> })}</ul></Part>}
                </div>
              </div>
              <Part title={tr('আসা-যাওয়া', 'In and out')}>{moves.length ? <ul className="divide-y divide-line border-y border-line bg-white">{moves.map((m) => (
                <li key={m.id} className="flex items-start justify-between gap-3 px-4 py-2 leading-snug"><span><span className="font-medium">{moveWord(m.kind)}</span>{m.ref_type === 'bill' && m.ref_id && <> <Link to={`/bills/${m.ref_id}`} className="text-sm font-medium text-brand underline underline-offset-2">{tr('বিল দেখুন', 'See the bill')}</Link></>}<span className="block text-sm text-soft">{[date(m.at.slice(0, 10)), clock(m.at), m.who, m.kind === 'waste' ? wasteWord(m.note) : m.note].filter(Boolean).join(', ')}</span></span>
                  <span className="shrink-0 text-right"><span className={cx('block font-semibold', m.qty > 0 ? 'text-ok' : 'text-ink')}>{m.qty > 0 && '+'}{amount(m.qty, p.unit)}</span><span className="text-sm text-soft">{taka(Math.abs(m.cost))}</span></span></li>))}</ul> : <Empty title={tr('এখনো কিছু আসেনি', 'Nothing yet')} />}</Part>
              {ask === 'edit' && <GoodEdit old={p} used={moves.length > 0} onClose={() => setAsk(null)} />}
              {ask === 'add' && <AddStock product={p} onClose={() => setAsk(null)} />}
              {ask === 'count' && <Count product={p} now={sources.reduce((n, s) => n + s.left, 0) - missing} onClose={() => setAsk(null)} />}
              {out && <Out product={p} source={out} onClose={() => setOut(null)} />}
              {batch && <BatchEdit source={batch} onClose={() => setBatch(null)} />}
              {away && <SendAway product={p} source={away} to={elsewhere} onClose={() => setAway(null)} />}
              {label && <LabelSheet label={label} onClose={() => setLabel(null)} />}
            </>
          )
        }}</Loaded>
      </Body>
    </>
  )
}

function SendAway({ product: p, source: s, to, onClose }: { product: Good; source: Source; to: BranchRow[]; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const most = Math.floor(s.left / (p.pack * 1000))
  const [r, setR] = useState({ branch_id: to.length === 1 ? to[0]!.id : 0, packs: null as number | null, note: '' })
  const over = (r.packs ?? 0) > most
  return (
    <Sheet side={false} title={tr('অন্য শাখায় পাঠান', 'Send to another branch')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.branch_id || !r.packs || over} onClick={() => work(async () => { await post(`batches/${s.batch_id}/branch`, { uuid: key, ...r, note: r.note.trim() || null }); await refresh(); say(tr('পাঠানো লেখা হয়েছে।', 'It was recorded.')); onClose() })}>{tr('পাঠান', 'Send')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('কোন শাখায়', 'To which branch')}><Select value={r.branch_id} onChange={(e) => setR({ ...r, branch_id: +e.target.value })}><option value={0}>{tr('বাছুন', 'Choose')}</option>{to.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select></Field>
        <Field label={p.pack > 1 ? tr('কয় প্যাক', 'How many packs') : tr('কয়টি', 'How many')} hint={tr(`না খোলা আছে ${num(most)}`, `${most} unopened`)} error={over && tr(`সর্বোচ্চ ${num(most)}`, `At most ${most}`)}><Whole value={r.packs} onChange={(packs) => setR({ ...r, packs })} /></Field>
        <Field label={tr('নোট', 'Note')}><Input value={r.note} maxLength={190} onChange={(e) => setR({ ...r, note: e.target.value })} /></Field>
        <p className="text-sm text-soft">{tr('ব্যাচ, মেয়াদ ও কেনা দাম একই থাকবে।', 'Batch, expiry and cost stay the same.')}</p>
      </div>
    </Sheet>
  )
}

function AddStock({ product: p, onClose }: { product: Good; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ packs: null as number | null, cost: null as number | null, code: '', expires_on: '' })
  return (
    <Sheet side={false} title={tr('আগে থেকে যা ছিল', 'What was here already')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!r.packs} onClick={() => work(async () => { await post(`stock/${p.id}/add`, { packs: r.packs, cost: r.cost ?? 0, code: r.code.trim() || null, expires_on: r.expires_on || null }); await refresh(); onClose() })}>{tr('স্টকে তুলুন', 'Put on the shelf')}</Button>}>
      <div className="space-y-4">
        <Field label={p.pack > 1 ? tr(`কয় প্যাক (${num(p.pack)} ${unitWord(p.unit)} করে)`, `How many packs of ${p.pack} ${unitWord(p.unit)}`) : tr('কয়টি', 'How many')}><Whole value={r.packs} onChange={(packs) => setR({ ...r, packs })} /></Field>
        <Field label={tr('সব মিলিয়ে কেনা দাম', 'What they cost together')} hint={tr('না জানলে আনুমানিক লিখুন। খালি রাখলে কাজের খরচ শূন্য দেখাবে।', 'Estimate it when unknown. Empty means services seem to cost nothing.')}><Money value={r.cost} onChange={(cost) => setR({ ...r, cost })} /></Field>
        <BatchFields value={r} onChange={(c) => setR({ ...r, ...c })} />
      </div>
    </Sheet>
  )
}
export function BatchFields({ value, onChange }: { value: { code: string; expires_on: string }; onChange: (c: Partial<{ code: string; expires_on: string }>) => void }) {
  return <div className="grid grid-cols-2 gap-3"><Field label={tr('ব্যাচ নম্বর', 'Batch number')}><Input value={value.code} maxLength={60} onChange={(e) => onChange({ code: e.target.value })} /></Field><Field label={tr('মেয়াদ', 'Expires')}><Input type="date" value={value.expires_on} onChange={(e) => onChange({ expires_on: e.target.value })} /></Field></div>
}
function BatchEdit({ source: s, onClose }: { source: Source; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [r, setR] = useState({ code: s.code ?? '', expires_on: s.expires_on ?? '' })
  return (
    <Sheet side={false} title={tr('ব্যাচ ও মেয়াদ', 'Batch and expiry')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} onClick={() => work(async () => { await put(`batches/${s.batch_id}`, { code: r.code.trim() || null, expires_on: r.expires_on || null }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <BatchFields value={r} onChange={(c) => setR({ ...r, ...c })} />
      <p className="mt-3 text-sm text-soft">{tr('শুধু ভুল লেখা ঠিক করার জন্য। কে কখন মেয়াদ বদলেছেন তা রেকর্ডে থাকবে।', 'Only to correct a mistake. Who changed the date is kept in the record.')}</p>
    </Sheet>
  )
}
function Count({ product: p, now, onClose }: { product: Good; now: number; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [qty, setQty] = useState<number | null>(null)
  const [note, setNote] = useState('')
  const diff = qty === null ? 0 : qty - now
  return (
    <Sheet side={false} title={tr('গুনে মেলান', 'Count it')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!diff || note.trim().length < 3} onClick={() => work(async () => { await post(`stock/${p.id}/count`, { qty, note: note.trim() }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <p>{tr(`খাতায় আছে ${amount(now, p.unit)}, খোলা কৌটাসহ।`, `${amount(now, p.unit)} in the books, with open packs.`)}</p>
        <Field label={tr('গুনে বা মেপে কত পেলেন', 'What you counted')} hint={qty !== null && diff !== 0 && (diff < 0 ? tr(`${amount(-diff, p.unit)} কম`, `${amount(-diff, p.unit)} missing`) : tr(`${amount(diff, p.unit)} বেশি`, `${amount(diff, p.unit)} more`))}><Qty unit={p.unit} value={qty} onChange={setQty} /></Field>
        <Field label={tr('কেন কম বা বেশি', 'Why it differs')}><Input value={note} maxLength={190} onChange={(e) => setNote(e.target.value)} /></Field>
      </div>
    </Sheet>
  )
}
function Out({ product: p, source: s, onClose }: { product: Pick<Good, 'name' | 'unit' | 'pack'>; source: Pick<Source, 'batch_id' | 'left' | 'supplier'> & { container: { id: number } | null; expired?: boolean }; onClose: () => void }) {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [r, setR] = useState({ qty: s.left as number | null, why: 'expired' as ReturnType<typeof REASONS>[number][0], note: '' })
  return (
    <Sheet side={false} title={tr('স্টক থেকে বাদ', 'Take off the shelf')} onClose={onClose} foot={<Button look="danger" className="grow" busy={busy} disabled={!r.qty || r.qty > s.left} onClick={() => work(async () => { await post(`batches/${s.batch_id}/out`, { qty: r.qty, why: r.why, note: r.note.trim() || null, container_id: s.container?.id ?? null }); await refresh(); say(tr('স্টক থেকে বাদ হয়েছে।', 'It was taken off.')); onClose() })}>{tr('বাদ দিন', 'Take off')}</Button>}>
      <div className="space-y-4">
        <p className="font-medium">{p.name}</p>
        <Field label={tr('কারণ', 'Reason')}><Select value={r.why} onChange={(e) => setR({ ...r, why: e.target.value as typeof r.why })}>{REASONS().filter(([k]) => k !== 'supplier' || (s.supplier && !s.container)).map(([k, w]) => <option key={k} value={k}>{w}</option>)}</Select></Field>
        <Field label={tr('কতটুকু', 'How much')} error={(r.qty ?? 0) > s.left && tr(`আছে ${amount(s.left, p.unit)}`, `There are ${amount(s.left, p.unit)}`)}><Qty unit={p.unit} value={r.qty} onChange={(qty) => setR({ ...r, qty })} /></Field>
        <Field label={tr('নোট (না দিলেও চলে)', 'Note (optional)')}><Input value={r.note} maxLength={150} onChange={(e) => setR({ ...r, note: e.target.value })} /></Field>
        {r.why === 'supplier' && <p className="text-sm text-soft">{tr(`কেনা দাম ${s.supplier}-এর বাকি থেকে কমবে।`, `What it cost is taken off what ${s.supplier} is owed.`)}</p>}
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- what needs a look

function WatchList() {
  const shelf = useShelf()
  const boot = useBoot()
  const navigate = useNavigate()
  const [out, setOut] = useState<Watch | null>(null)
  return (
    <Loaded query={shelf}>{({ watch, products }) => {
      const low = products.filter((p) => p.low)
      const line = (w: Watch) => (
        <li key={`${w.batch_id}-${w.container_id}`} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 px-4 py-2.5 leading-snug">
          <div className="min-w-48 grow"><Link to={`/stock/${w.product_id}`} className="font-medium hover:text-brand">{w.name}</Link><p className="text-sm text-soft">{[amount(w.qty, w.unit), w.number && tr(`খোলা কৌটা ${num(w.number)}`, `open pack ${w.number}`), w.code && tr(`ব্যাচ ${w.code}`, `batch ${w.code}`)].filter(Boolean).join(', ')}</p></div>
          <Tag tone={w.expired ? 'bad' : 'wait'}>{w.expired ? tr(`শেষ হয়েছে ${date(w.until, true)}`, `Expired ${date(w.until, true)}`) : tr(`${date(w.until, true)} পর্যন্ত`, `Until ${date(w.until, true)}`)}</Tag>
          <Button small icon={Trash2} onClick={() => setOut(w)}>{tr('বাদ দিন', 'Take off')}</Button>
        </li>)
      const [old, soon] = [watch.filter((w) => w.expired), watch.filter((w) => !w.expired)]
      return (
        <>
          <Part title={tr('মেয়াদ শেষ', 'Expired')}>{old.length ? <><p className="mb-2 text-sm text-soft">{tr('এগুলো বিলে বা কাজে আর নেওয়া যাবে না। তাক থেকে সরিয়ে "বাদ দিন" চাপুন।', 'These can no longer be sold or used. Take them off the shelf and press "Take off".')}</p><ul className="divide-y divide-line border-y border-line bg-white">{old.map(line)}</ul></> : <Empty title={tr('মেয়াদ শেষ হওয়া কিছু নেই', 'Nothing has expired')} />}</Part>
          <Part title={tr(`আগামী ${num(boot.settings.expiry_days)} দিনে শেষ হবে`, `Expires within ${boot.settings.expiry_days} days`)}>{soon.length ? <ul className="divide-y divide-line border-y border-line bg-white">{soon.map(line)}</ul> : <Empty title={tr('কিছু নেই', 'Nothing')} />}</Part>
          <Part title={tr('কম আছে', 'Low stock')} extra={low.length > 0 && <Button small look="main" icon={PackagePlus} onClick={() => navigate(`/purchases/new?product=${low.map((p) => p.id).join(',')}`)}>{tr('এগুলো কিনলাম', 'Buy these')}</Button>}>{low.length ? <ul className="divide-y divide-line border-y border-line bg-white">{low.map((p) => <li key={p.id} className="flex items-center justify-between gap-3 px-4 py-2.5"><Link to={`/stock/${p.id}`} className="font-medium hover:text-brand">{p.name}</Link><span className="text-right text-sm"><span className="font-semibold text-wait">{inPacks(p.qty, p)}</span><span className="block text-soft">{tr(`রাখার কথা ${amount(p.min_qty!, p.unit)}`, `should be ${amount(p.min_qty!, p.unit)}`)}</span></span></li>)}</ul> : <Empty title={tr('সব পণ্য যথেষ্ট আছে', 'Enough of everything')}>{tr('পণ্যের তথ্যে "কত কমলে জানাবে" লিখে রাখলে এখানে দেখা যাবে।', 'Set "Tell me when below" on a product to see it here.')}</Empty>}</Part>
          {out && <Out product={{ name: out.name, unit: out.unit, pack: 1 }} source={{ batch_id: out.batch_id, left: out.qty, supplier: null, container: out.container_id ? { id: out.container_id } : null }} onClose={() => setOut(null)} />}
        </>
      )
    }}</Loaded>
  )
}

// ---------------------------------------------------------------- recipes

interface Line { product_id: number; length: Length | ''; qty: number }
interface Book { recipes: Record<number, Line[]>; costs: Record<number, number> }
const useBook = () => useQuery({ queryKey: ['stock', 'recipes'], queryFn: () => get<Book>('stock/recipes') })
/** What the materials of a service cost for one length of hair, by the last price paid. */
const costOf = (lines: Line[], costs: Book['costs'], length: Length | '') => [...new Set(lines.map((l) => l.product_id))].reduce((n, id) => {
  const mine = lines.filter((l) => l.product_id === id)
  const qty = (mine.find((l) => l.length === length) ?? mine.find((l) => l.length === ''))?.qty ?? 0
  return n + Math.round((qty * (costs[id] ?? 0)) / 1_000_000)
}, 0)
function costRange(s: Service, lines: Line[], costs: Book['costs']) {
  const all = (byLength(s) ? LENGTHS : ['' as const]).map((l) => costOf(lines, costs, l))
  return [Math.min(...all), Math.max(...all)] as const
}

function Recipes() {
  const boot = useBoot()
  const book = useBook()
  const [query, setQuery] = useSearchParams()
  const [open, setOpen] = useState<Service | null>(() => serviceOf(boot, Number(query.get('service'))) ?? null)
  const work = boot.products.some((p) => p.purpose !== 'sale' && p.is_active)
  if (!work) return <Empty title={tr('কাজে লাগে এমন কোনো পণ্য নেই', 'No products for work yet')}>{tr('আগে কালার, ক্রিম বা শ্যাম্পুর মতো পণ্য "কাজে লাগে" হিসেবে যোগ করুন। তারপর কোন সার্ভিসে কত লাগে এখানে লিখবেন।', 'First add products such as colour or cream as "for work". Then say here how much each service takes.')}</Empty>
  return (
    <>
      <p className="mb-4 max-w-2xl text-soft">{tr('কোন কাজে কোন পণ্য কত লাগে একবার লিখে রাখুন। বিল হলেই স্টক কমবে আর কাজটির আসল খরচ জানা যাবে।', 'Say once what a service takes. With every bill the stock goes down, and you see what the work really cost.')}</p>
      <Loaded query={book}>{({ recipes, costs }) => boot.categories.map((c) => {
        const rows = boot.services.filter((s) => s.category_id === c.id && s.is_active)
        return rows.length > 0 && <Part key={c.id} title={named(c)}><ul className="divide-y divide-line border-y border-line bg-white">{rows.map((s) => {
          const lines = recipes[s.id] ?? []
          const [low, high] = costRange(s, lines, costs)
          const price = range(s)
          return <li key={s.id}><button type="button" onClick={() => setOpen(s)} className="flex min-h-13 w-full items-center justify-between gap-3 px-4 py-2 text-left hover:bg-wash"><span className="leading-snug"><span className="font-medium">{named(s)}</span><span className="block text-sm text-soft">{lines.length ? [...new Set(lines.map((l) => boot.products.find((p) => p.id === l.product_id)?.name))].join(', ') : tr('রেসিপি নেই', 'No recipe')}</span></span>
            {lines.length > 0 && <span className="shrink-0 text-right leading-snug"><span className="block font-semibold">{low === high ? taka(low) : `${taka(low)} – ${taka(high)}`}</span>{price && price[1] > 0 && <span className="text-sm text-soft">{tr(`দামের ${percent(Math.round((high * 100) / price[1]) * 100)}`, `${percent(Math.round((high * 100) / price[1]) * 100)} of the price`)}</span>}</span>}</button></li>
        })}</ul></Part>
      })}</Loaded>
      {open && book.data && <RecipeEdit service={open} old={book.data.recipes[open.id] ?? []} costs={book.data.costs} onClose={() => { setOpen(null); query.get('service') && setQuery({ tab: 'recipes' }, { replace: true }) }} />}
    </>
  )
}
function RecipeEdit({ service: s, old, costs, onClose }: { service: Service; old: Line[]; costs: Book['costs']; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [rows, setRows] = useState<Record<number, Partial<Record<Length | '', number | null>>>>(() => old.reduce<Record<number, Partial<Record<Length | '', number>>>>((all, l) => ({ ...all, [l.product_id]: { ...all[l.product_id], [l.length]: l.qty } }), {}))
  const lines: Line[] = Object.entries(rows).flatMap(([id, by]) => Object.entries(by).flatMap(([length, qty]) => (qty === null || qty === undefined ? [] : [{ product_id: +id, length: length as Length | '', qty }])))
  const goods = boot.products.filter((p) => p.purpose !== 'sale' && (p.is_active || rows[p.id]))
  const [low, high] = costRange(s, lines, costs)
  const set = (id: number, length: Length | '', qty: number | null) => setRows((all) => ({ ...all, [id]: { ...all[id], [length]: qty } }))
  return (
    <Sheet title={tr(`${named(s)}: রেসিপি`, `${named(s)}: recipe`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} onClick={() => work(async () => { await put(`services/${s.id}/recipe`, { rows: lines.map((l) => ({ ...l, length: l.length || null })) }); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        {Object.keys(rows).map(Number).map((id) => {
          const p = goods.find((g) => g.id === id)
          return p && <div key={id} className="border-y border-line bg-white px-4 py-3">
            <div className="mb-2 flex items-center justify-between gap-2"><p className="font-semibold">{p.name}</p><Button look="quiet" small icon={Trash2} aria-label={tr(`${p.name} বাদ দিন`, `Remove ${p.name}`)} onClick={() => setRows((all) => Object.fromEntries(Object.entries(all).filter(([k]) => +k !== id)))} /></div>
            <Field label={byLength(s) ? tr('সাধারণ পরিমাণ', 'Usual amount') : tr('কতটুকু লাগে', 'How much it takes')}><Qty unit={p.unit} value={rows[id]?.[''] ?? null} onChange={(q) => set(id, '', q)} /></Field>
            {byLength(s) && <div className="mt-2 grid grid-cols-2 gap-2">{LENGTHS.map((l) => <Field key={l} label={lengthWord(l)}><Qty unit={p.unit} value={rows[id]?.[l] ?? null} onChange={(q) => set(id, l, q)} /></Field>)}</div>}
          </div>
        })}
        <Select aria-label={tr('পণ্য যোগ করুন', 'Add a product')} value="" onChange={(e) => set(+e.target.value, '', null)}><option value="">{tr('পণ্য যোগ করুন', 'Add a product')}</option>{goods.filter((g) => !rows[g.id]).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}</Select>
        {byLength(s) && lines.length > 0 && <p className="text-sm text-soft">{tr('যে দৈর্ঘ্যের ঘর খালি, সেখানে সাধারণ পরিমাণ ধরা হবে।', 'Where a length is empty, the usual amount counts.')}</p>}
        <Rows><Row strong label={tr('পণ্যের খরচ', 'Cost of materials')}>{low === high ? taka(low) : `${taka(low)} – ${taka(high)}`}</Row></Rows>
        <p className="text-sm text-soft">{tr('শেষ কেনা দাম ধরে হিসাব। বিলে আসল ব্যাচের দাম ধরা হয়।', 'By the last price paid. A bill takes the price of the batch it really used.')}</p>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- what was used

interface UsedReport {
  products: { product_id: number; name: string; unit: Unit; planned: number; used: number; cost: number }[]
  services: { service_id: number; name: string; times: number; cost: number; income: number }[]
  over: { id: number; day: string; who: string | null; service: string; product: string; unit: Unit; planned: number; used: number; reason: string | null; bill_id: number | null }[]
}
function Used() {
  const [days, setDays] = useState(30)
  const query = useQuery({ queryKey: ['stock', 'used', days], queryFn: () => get<UsedReport>('stock/used', { from: addDays(today(), 1 - days), to: today() }) })
  const head = (names: string[]) => <thead><tr className="border-b border-rule bg-ground text-sm">{names.map((h, n) => <th key={h} className={cx('px-4 py-2 font-medium', n ? 'text-right' : 'text-left')}>{h}</th>)}</tr></thead>
  const table = 'scroll-thin overflow-x-auto border-y border-rule bg-white'
  return (
    <>
      <div className="mb-5 w-fit"><Choice small label={tr('কত দিনের', 'Period')} value={days} onChange={setDays} options={[{ value: 7, label: tr('৭ দিন', '7 days') }, { value: 30, label: tr('৩০ দিন', '30 days') }, { value: 90, label: tr('৯০ দিন', '90 days') }]} /></div>
      <Loaded query={query}>{(r) => !r.products.length ? <Empty title={tr('এই সময়ে কাজে কিছু লাগেনি', 'Nothing was used in this period')}>{tr('"রেসিপি ও খরচ" অংশে সার্ভিসের রেসিপি লিখলে বিলের সাথে সাথে এখানে হিসাব আসবে।', 'Write recipes under "Recipes and cost"; every bill then adds to this page.')}</Empty> : (
        <>
          <Part title={tr('সার্ভিস অনুযায়ী খরচ', 'Cost by service')}><div className={table}><table className="w-full whitespace-nowrap">{head([tr('সার্ভিস', 'Service'), tr('কয়বার', 'Times'), tr('আয়', 'Income'), tr('পণ্যের খরচ', 'Materials'), tr('আয়ের কত ভাগ', 'Of income')])}<tbody className="divide-y divide-line">{r.services.map((s) => <tr key={s.service_id}><td className="px-4 py-2.5 font-medium">{s.name}</td><td className="px-4 text-right">{num(s.times)}</td><td className="px-4 text-right">{taka(s.income)}</td><td className="px-4 text-right font-semibold">{taka(s.cost)}</td><td className="px-4 text-right">{s.income ? percent(Math.round((s.cost * 100) / s.income) * 100) : '–'}</td></tr>)}</tbody></table></div></Part>
          <Part title={tr('পণ্য অনুযায়ী', 'By product')}><div className={table}><table className="w-full whitespace-nowrap">{head([tr('পণ্য', 'Product'), tr('লাগার কথা', 'Planned'), tr('লেগেছে', 'Used'), tr('খরচ', 'Cost')])}<tbody className="divide-y divide-line">{r.products.map((p) => <tr key={p.product_id}><td className="px-4 py-2.5 font-medium">{p.name}</td><td className="px-4 text-right">{amount(p.planned, p.unit)}</td><td className={cx('px-4 text-right', p.planned > 0 && p.used > p.planned && 'font-semibold text-wait')}>{amount(p.used, p.unit)}</td><td className="px-4 text-right font-semibold">{taka(p.cost)}</td></tr>)}</tbody></table></div></Part>
          <Part title={tr('রেসিপির চেয়ে বেশি লেগেছে', 'More than the recipe')}>{r.over.length ? <ul className="divide-y divide-line border-y border-line bg-white">{r.over.map((o) => <li key={o.id} className="flex items-start justify-between gap-3 px-4 py-2.5 leading-snug"><span><span className="font-medium">{o.product}</span><span className="block text-sm">{o.reason ?? tr('কারণ লেখা নেই', 'No reason given')}</span><span className="block text-sm text-soft">{[o.service, o.who, date(o.day)].filter(Boolean).join(', ')}{o.bill_id && <>, <Link to={`/bills/${o.bill_id}`} className="font-medium text-brand underline underline-offset-2">{tr('বিল', 'bill')}</Link></>}</span></span><span className="shrink-0 text-right"><span className="block font-semibold text-wait">{amount(o.used, o.unit)}</span><span className="text-sm text-soft">{tr(`কথা ছিল ${amount(o.planned, o.unit)}`, `planned ${amount(o.planned, o.unit)}`)}</span></span></li>)}</ul> : <Empty title={tr('কোথাও বেশি লাগেনি', 'Nowhere')} />}</Part>
        </>
      )}</Loaded>
    </>
  )
}
