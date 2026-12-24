import { useQuery } from '@tanstack/react-query'
import { Banknote, Pencil, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { get, post, put, uuid } from '../lib/api'
import { useRefresh } from '../lib/boot'
import { cleanPhone, date, num, phone, taka, today, unitWord } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Method, Unit } from '../lib/types'
import { METHODS, methodWord } from '../lib/words'
import { PickPicture } from '../parts/File'
import { LabelSheet, type Label } from '../parts/Labels'
import { Photo } from '../parts/Photo'
import { Bar, Body } from '../parts/Shell'
import { Area, Ask, Button, Check, cx, Empty, Field, Input, Loaded, Money, Part, Row, Rows, Select, Sheet, Tag, useToast, useWork, Whole } from '../parts/ui'
import { BatchFields, GoodEdit, inPacks, useShelf } from './Stock'

interface Supplier { id: number; name: string; phone: string | null; address: string | null; note: string | null; is_active: boolean; owed: number }
interface Head { id: number; number: number; supplier_id: number; supplier: string; invoice: string | null; total: number; status: 'live' | 'void'; day: string }
interface Payment { id: number; method: Method | 'goods'; amount: number; trx: string | null; note: string | null; undoes: number | null; day: string; undone: boolean }
interface Purchase extends Head { extra: number; note: string | null; void_reason: string | null; made_by: string | null; paid: number; items: { batch_id: number; product_id: number; name: string; unit: Unit; pack: number; qty: number; cost: number; code: string | null; expires_on: string | null }[]; papers: string[] }

const useSuppliers = () => useQuery({ queryKey: ['suppliers'], queryFn: () => get<{ suppliers: Supplier[] }>('suppliers') })
const Owed = ({ n }: { n: number }) => (n > 0 ? <span className="font-semibold text-bad">{tr(`বাকি ${taka(n)}`, `Owed ${taka(n)}`)}</span> : n < 0 ? <span className="font-semibold text-ok">{tr(`জমা ${taka(-n)}`, `Holds ${taka(-n)}`)}</span> : <span className="text-sm text-soft">{tr('বাকি নেই', 'Nothing owed')}</span>)

function PurchaseRows({ rows, plain }: { rows: Head[]; plain?: boolean }) {
  return <ul className="divide-y divide-line border-y border-line bg-white">{rows.map((p) => <li key={p.id}><Link to={`/purchases/${p.id}`} className="grid min-h-13 grid-cols-[3.25rem_1fr_auto] items-center gap-3 px-4 py-2 hover:bg-wash"><span className="font-bold text-accent">{num(p.number)}</span><span className="leading-snug"><span className="block font-medium">{plain ? date(p.day, true) : p.supplier}</span><span className="block text-sm text-soft">{[!plain && date(p.day, true), p.invoice && tr(`চালান ${p.invoice}`, `invoice ${p.invoice}`)].filter(Boolean).join(', ')}</span></span><span className="text-right"><span className={cx('font-semibold', p.status === 'void' && 'text-soft line-through')}>{taka(p.total)}</span>{p.status === 'void' && <span className="block"><Tag tone="bad">{tr('বাতিল', 'Void')}</Tag></span>}</span></Link></li>)}</ul>
}

export function Purchases() {
  const navigate = useNavigate()
  const query = useQuery({ queryKey: ['purchases'], queryFn: () => get<{ purchases: Head[] }>('purchases') })
  return (
    <>
      <div className="mb-4 flex justify-end"><Button look="main" icon={Plus} onClick={() => navigate('/purchases/new')}>{tr('মাল কিনলাম', 'Enter a purchase')}</Button></div>
      <Loaded query={query}>{({ purchases }) => purchases.length ? <PurchaseRows rows={purchases} /> : <Empty title={tr('এখনো কোনো কেনাকাটা লেখা হয়নি', 'No purchases yet')}>{tr('কার কাছ থেকে কী কিনলেন, কত টাকা, কোন ব্যাচ ও মেয়াদ একবারে লিখে রাখুন। রসিদের ছবিও রাখা যায়।', 'Write down what you bought from whom, the price, batch and expiry. A picture of the receipt can be kept too.')}</Empty>}</Loaded>
    </>
  )
}

export function Suppliers() {
  const query = useSuppliers()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  return (
    <>
      <div className="mb-4 flex justify-end"><Button look="main" icon={Plus} onClick={() => setOpen(true)}>{tr('সাপ্লায়ার যোগ', 'Add a supplier')}</Button></div>
      <Loaded query={query}>{({ suppliers }) => suppliers.length ? <ul className="divide-y divide-line border-y border-line bg-white">{suppliers.map((s) => <li key={s.id}><Link to={`/suppliers/${s.id}`} className="flex min-h-13 items-center justify-between gap-3 px-4 py-2 hover:bg-wash"><span className="leading-snug"><span className={cx('font-medium', !s.is_active && 'text-soft')}>{s.name}</span><span className="block text-sm text-soft">{phone(s.phone)}</span></span><Owed n={s.owed} /></Link></li>)}</ul> : <Empty title={tr('এখনো কোনো সাপ্লায়ার নেই', 'No suppliers yet')} />}</Loaded>
      {open && <SupplierEdit onClose={() => setOpen(false)} onSaved={(id) => navigate(`/suppliers/${id}`)} />}
    </>
  )
}
function SupplierEdit({ old, onClose, onSaved }: { old?: Supplier; onClose: () => void; onSaved?: (id: number) => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [s, setS] = useState({ name: old?.name ?? '', phone: old?.phone ?? '', address: old?.address ?? '', note: old?.note ?? '', is_active: old?.is_active ?? true })
  const bad = !!s.phone.trim() && !cleanPhone(s.phone)
  return (
    <Sheet side={false} title={old ? old.name : tr('সাপ্লায়ার যোগ', 'Add a supplier')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!s.name.trim() || bad} onClick={() => work(async () => { const body = { ...s, name: s.name.trim(), phone: s.phone.trim() || null, address: s.address.trim() || null, note: s.note.trim() || null }; const { id } = await (old ? put<{ id: number }>(`suppliers/${old.id}`, body) : post<{ id: number }>('suppliers', body)); await refresh(); onClose(); onSaved?.(id) })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('নাম', 'Name')}><Input value={s.name} maxLength={120} onChange={(e) => setS({ ...s, name: e.target.value })} /></Field>
        <Field label={tr('মোবাইল নম্বর', 'Mobile number')} error={bad && tr('১১ সংখ্যার মোবাইল নম্বর দিন।', 'Enter a mobile number of 11 digits.')}><Input inputMode="tel" value={s.phone} maxLength={20} onChange={(e) => setS({ ...s, phone: e.target.value })} /></Field>
        <Field label={tr('ঠিকানা', 'Address')} hint={tr('পরিদর্শন ফাইলে থাকবে।', 'It stands in the inspection file.')}><Input value={s.address} maxLength={200} onChange={(e) => setS({ ...s, address: e.target.value })} /></Field>
        <Field label={tr('নোট', 'Note')}><Area value={s.note} maxLength={300} onChange={(e) => setS({ ...s, note: e.target.value })} /></Field>
        {old && <Check checked={s.is_active} onChange={(is_active) => setS({ ...s, is_active })}>{tr('এখনো কেনা হয়', 'Still in use')}</Check>}
      </div>
    </Sheet>
  )
}

export function SupplierPage() {
  const { id } = useParams()
  const refresh = useRefresh()
  const [ask, setAsk] = useState<'pay' | 'edit' | null>(null)
  const [undo, setUndo] = useState<Payment | null>(null)
  const query = useQuery({ queryKey: ['suppliers', id], queryFn: () => get<{ supplier: Supplier; purchases: Head[]; payments: Payment[] }>(`suppliers/${id}`) })
  return (
    <>
      <Bar title={query.data?.supplier.name ?? tr('সাপ্লায়ার', 'Supplier')} back="/stock?tab=suppliers" />
      <Body><Loaded query={query}>{({ supplier: s, purchases, payments }) => (
        <>
          <div className="mb-5 flex flex-wrap items-center gap-3"><div className="mr-auto text-lg"><Owed n={s.owed} /></div>{s.phone && <a href={`tel:${s.phone}`} className="font-semibold text-brand underline underline-offset-2">{phone(s.phone)}</a>}<Button icon={Pencil} onClick={() => setAsk('edit')}>{tr('তথ্য বদলান', 'Change')}</Button><Button look="main" icon={Banknote} onClick={() => setAsk('pay')}>{tr('টাকা দিন', 'Pay')}</Button></div>
          {(s.address || s.note) && <p className="mb-5 border-l-4 border-accent bg-white px-4 py-2">{[s.address, s.note].filter(Boolean).join('. ')}</p>}
          <div className="grid grid-cols-1 gap-x-9 desk:grid-cols-2">
            <Part title={tr('কেনাকাটা', 'Purchases')}>{purchases.length ? <PurchaseRows rows={purchases} plain /> : <Empty title={tr('এখনো কিছু কেনা হয়নি', 'Nothing bought yet')} />}</Part>
            <Part title={tr('টাকা দেওয়া', 'Payments')}>{payments.length ? <ul className="divide-y divide-line border-y border-line bg-white">{payments.map((p) => <li key={p.id} className="flex items-center justify-between gap-3 px-4 py-2 leading-snug"><span><span className="font-medium">{p.undoes ? tr('ফিরিয়ে নেওয়া', 'Taken back') : p.method === 'goods' ? tr('মাল ফেরত', 'Goods returned') : methodWord(p.method)}</span>{p.trx && <span className="text-sm text-soft"> {p.trx}</span>}<span className="block text-sm text-soft">{[date(p.day, true), p.note].filter(Boolean).join(', ')}</span></span><span className="flex shrink-0 items-center gap-2"><span className={cx('font-semibold', p.undone && 'text-soft line-through')}>{taka(p.amount)}</span>{!p.undoes && !p.undone && p.method !== 'goods' && <Button small look="quiet" onClick={() => setUndo(p)}>{tr('ভুল হয়েছে', 'Mistake')}</Button>}</span></li>)}</ul> : <Empty title={tr('এখনো টাকা দেওয়া হয়নি', 'Nothing paid yet')} />}</Part>
          </div>
          {ask === 'edit' && <SupplierEdit old={s} onClose={() => setAsk(null)} />}
          {ask === 'pay' && <PaySupplier supplier={s} onClose={() => setAsk(null)} />}
          {undo && <Ask title={tr('টাকা দেওয়া ফিরিয়ে নিন', 'Take the payment back')} text={tr(`${taka(undo.amount)} দেওয়ার হিসাব উল্টে যাবে। আগের লেখা মুছবে না।`, `The payment of ${taka(undo.amount)} is reversed. The first entry stays.`)} reason={tr('কারণ', 'Reason')} yes={tr('ফিরিয়ে নিন', 'Take it back')} danger onYes={async (reason) => { await post(`supplier-payments/${undo.id}/undo`, { reason }); await refresh() }} onClose={() => setUndo(null)} />}
        </>
      )}</Loaded></Body>
    </>
  )
}
function PaySupplier({ supplier, onClose }: { supplier: Supplier; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [p, setP] = useState({ amount: (supplier.owed > 0 ? supplier.owed : null) as number | null, method: 'cash' as Method, trx: '', note: '' })
  return (
    <Sheet side={false} title={tr('সাপ্লায়ারকে টাকা দিন', 'Pay the supplier')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!p.amount} onClick={() => work(async () => { await post(`suppliers/${supplier.id}/pay`, { uuid: key, ...p, trx: p.trx.trim() || null, note: p.note.trim() || null }); await refresh(); onClose() })}>{p.amount ? tr(`${taka(p.amount)} দিন`, `Pay ${taka(p.amount)}`) : tr('টাকা দিন', 'Pay')}</Button>}>
      <div className="space-y-4">
        <Field label={tr('টাকা', 'Amount')} hint={p.amount && p.amount > Math.max(0, supplier.owed) ? tr(`${taka(p.amount - Math.max(0, supplier.owed))} অগ্রিম হিসেবে তাঁর কাছে জমা থাকবে।`, `${taka(p.amount - Math.max(0, supplier.owed))} stays with them as an advance.`) : undefined}><Money value={p.amount} onChange={(amount) => setP({ ...p, amount })} /></Field>
        <Field label={tr('কীভাবে দিলেন', 'Paid with')}><Select value={p.method} onChange={(e) => setP({ ...p, method: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select></Field>
        {p.method !== 'cash' && <Field label="TrxID"><Input value={p.trx} maxLength={60} onChange={(e) => setP({ ...p, trx: e.target.value })} /></Field>}
        <Field label={tr('নোট (না দিলেও চলে)', 'Note (optional)')}><Input value={p.note} maxLength={190} onChange={(e) => setP({ ...p, note: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}

// ---------------------------------------------------------------- one purchase

interface Item { key: string; product_id: number; packs: number | null; cost: number | null; code: string; expires_on: string }
const item = (product_id = 0): Item => ({ key: uuid(), product_id, packs: null, cost: null, code: '', expires_on: '' })

export function PurchaseNew() {
  const [query] = useSearchParams()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const shelf = useShelf()
  const suppliers = useSuppliers()
  const [head, setHead] = useState({ supplier_id: 0, day: today(), invoice: '', extra: null as number | null, sign: 1 as 1 | -1, note: '' })
  const [items, setItems] = useState<Item[]>(() => { const ids = (query.get('product') ?? '').split(',').map(Number).filter(Boolean); return ids.length ? ids.map(item) : [item()] })
  const [paid, setPaid] = useState({ method: 'cash' as Method, amount: null as number | null, trx: '' })
  const [adding, setAdding] = useState<'supplier' | string | null>(null)
  const set = (k: string, c: Partial<Item>) => setItems((old) => old.map((i) => (i.key === k ? { ...i, ...c } : i)))
  const total = items.reduce((n, i) => n + (i.cost ?? 0), 0) + head.sign * (head.extra ?? 0)
  const old = items.some((i) => i.expires_on && i.expires_on < today())
  const need = !head.supplier_id ? tr('সাপ্লায়ার বাছুন', 'Choose the supplier') : items.some((i) => !i.product_id || !i.packs || i.cost === null) ? tr('প্রতিটি পণ্যের পরিমাণ ও দাম লিখুন', 'Enter how many and the price of each product') : total < 0 ? tr('ছাড় দামের চেয়ে বেশি', 'The discount is more than the price') : (paid.amount ?? 0) > total ? tr('দেওয়া টাকা চালানের চেয়ে বেশি', 'More paid than the total') : null
  return (
    <>
      <Bar title={tr('মাল কেনা', 'A purchase')} back="/stock?tab=purchases" />
      <Body><div className="grid grid-cols-1 gap-x-9 desk:grid-cols-[minmax(0,1fr)_360px]">
        <div className="min-w-0">
          <Part title={tr('কার কাছ থেকে', 'From whom')}>
            <div className="grid gap-3 sm:grid-cols-2">
              <Field label={tr('সাপ্লায়ার', 'Supplier')}><Select value={head.supplier_id} onChange={(e) => (e.target.value === 'new' ? setAdding('supplier') : setHead({ ...head, supplier_id: +e.target.value }))}><option value={0}>{tr('বাছুন', 'Choose')}</option>{suppliers.data?.suppliers.filter((s) => s.is_active).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}<option value="new">{tr('নতুন সাপ্লায়ার', 'A new supplier')}</option></Select></Field>
              <Field label={tr('কবে', 'When')}><Input type="date" max={today()} value={head.day} onChange={(e) => e.target.value && setHead({ ...head, day: e.target.value })} /></Field>
              <Field label={tr('চালান বা রসিদ নম্বর', 'Invoice number')}><Input value={head.invoice} maxLength={60} onChange={(e) => setHead({ ...head, invoice: e.target.value })} /></Field>
              <Field label={tr('নোট', 'Note')}><Input value={head.note} maxLength={300} onChange={(e) => setHead({ ...head, note: e.target.value })} /></Field>
            </div>
          </Part>
          <Part title={tr('কী কী কিনলেন', 'What was bought')}>
            <ul className="space-y-3">{items.map((i) => {
              const p = shelf.data?.products.find((x) => x.id === i.product_id)
              return (
                <li key={i.key} className="border-y border-rule bg-white px-4 py-3">
                  <div className="flex items-end gap-2"><Field label={tr('পণ্য', 'Product')} className="grow"><Select value={i.product_id} onChange={(e) => (e.target.value === 'new' ? setAdding(i.key) : set(i.key, { product_id: +e.target.value }))}><option value={0}>{tr('বাছুন', 'Choose')}</option>{shelf.data?.products.filter((x) => x.is_active || x.id === i.product_id).map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}<option value="new">{tr('নতুন পণ্য', 'A new product')}</option></Select></Field><Button look="quiet" icon={Trash2} disabled={items.length === 1} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setItems((all) => all.filter((x) => x.key !== i.key))} /></div>
                  <div className="mt-3 grid gap-3 sm:grid-cols-2">
                    <div className="grid grid-cols-2 gap-3"><Field label={p && p.pack > 1 ? tr(`কয় প্যাক (${num(p.pack)} ${unitWord(p.unit)})`, `Packs of ${p.pack} ${unitWord(p.unit)}`) : tr('কয়টি', 'How many')}><Whole value={i.packs} onChange={(packs) => set(i.key, { packs })} /></Field><Field label={tr('মোট দাম', 'Price together')} hint={i.packs && i.cost ? tr(`প্রতিটি ${taka(Math.round(i.cost / i.packs))}`, `${taka(Math.round(i.cost / i.packs))} each`) : undefined}><Money value={i.cost} onChange={(cost) => set(i.key, { cost })} /></Field></div>
                    <BatchFields value={i} onChange={(c) => set(i.key, c)} />
                  </div>
                </li>)
            })}</ul>
            <Button className="mt-3" icon={Plus} onClick={() => setItems([...items, item()])}>{tr('আরেকটি পণ্য', 'Another product')}</Button>
            {old && <p className="mt-3 font-medium text-bad">{tr('একটি পণ্যের মেয়াদ এর মধ্যেই শেষ। তারিখটি আবার দেখুন, অথবা মাল ফেরত দিন।', 'One of them has expired already. Check the date, or send it back.')}</p>}
          </Part>
        </div>
        <div className="min-w-0">
          <Part title={tr('টাকা', 'Money')}>
            <div className="space-y-4">
              <div className="grid grid-cols-[1fr_9rem] gap-2"><Select aria-label={tr('খরচ বা ছাড়', 'Cost or discount')} value={head.sign} onChange={(e) => setHead({ ...head, sign: +e.target.value as 1 | -1 })}><option value={1}>{tr('পরিবহন খরচ', 'Transport')}</option><option value={-1}>{tr('ছাড়', 'Discount')}</option></Select><Money aria-label={tr('খরচ বা ছাড়ের টাকা', 'Amount')} value={head.extra} onChange={(extra) => setHead({ ...head, extra })} /></div>
              <p className="-mt-2 text-xs text-soft">{tr('এটি পণ্যগুলোর দামে ভাগ হয়ে যাবে, তাই আসল খরচ ঠিক থাকবে।', 'It is shared over the goods, so the real cost is right.')}</p>
              <div className="grid grid-cols-[1fr_9rem] gap-2"><Select aria-label={tr('কীভাবে দিলেন', 'Paid with')} value={paid.method} onChange={(e) => setPaid({ ...paid, method: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}</Select><Money aria-label={tr('এখন কত দিলেন', 'Paid now')} placeholder={tr('এখন দিলেন', 'Paid now')} value={paid.amount} onChange={(amount) => setPaid({ ...paid, amount })} /></div>
              {paid.method !== 'cash' && !!paid.amount && <Input aria-label="TrxID" placeholder="TrxID" value={paid.trx} maxLength={60} onChange={(e) => setPaid({ ...paid, trx: e.target.value })} />}
              <Button small disabled={total <= 0} onClick={() => setPaid({ ...paid, amount: total })}>{tr('পুরো টাকা দিয়েছি', 'Paid in full')}</Button>
              <Rows><Row strong label={tr('চালানের মোট', 'Total')}>{taka(total)}</Row>{!!paid.amount && <Row label={tr('এখন দিলেন', 'Paid now')}>{taka(paid.amount)}</Row>}{total - (paid.amount ?? 0) > 0 && <Row tone="bad" label={tr('বাকি থাকবে', 'Stays owed')}>{taka(total - (paid.amount ?? 0))}</Row>}</Rows>
              <Button look="main" className="min-h-13 w-full text-lg" busy={busy} disabled={!!need} onClick={() => work(async () => {
                const { id } = await post<{ id: number }>('purchases', { uuid: key, supplier_id: head.supplier_id, day: head.day, invoice: head.invoice.trim() || null, extra: head.sign * (head.extra ?? 0), note: head.note.trim() || null, items: items.map((i) => ({ product_id: i.product_id, packs: i.packs, cost: i.cost, code: i.code.trim() || null, expires_on: i.expires_on || null })), paid: paid.amount ? { ...paid, trx: paid.trx.trim() || null } : null })
                await refresh(); navigate(`/purchases/${id}`, { replace: true })
              })}>{tr('স্টকে তুলুন', 'Put on the shelf')}</Button>
              {need && <p className="text-center text-sm text-soft">{need}</p>}
            </div>
          </Part>
        </div>
      </div></Body>
      {adding === 'supplier' && <SupplierEdit onClose={() => setAdding(null)} onSaved={(supplier_id) => setHead({ ...head, supplier_id })} />}
      {adding && adding !== 'supplier' && <GoodEdit onClose={() => setAdding(null)} onSaved={(product_id) => set(adding, { product_id })} />}
    </>
  )
}

export function PurchaseView() {
  const { id } = useParams()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [ask, setAsk] = useState(false)
  const [look, setLook] = useState<string | null>(null)
  const [label, setLabel] = useState<Label | null>(null)
  const query = useQuery({ queryKey: ['purchase', id], queryFn: () => get<{ purchase: Purchase }>(`purchases/${id}`) })
  return (
    <>
      <Bar title={query.data ? tr(`কেনাকাটা নং ${num(query.data.purchase.number)}`, `Purchase no. ${query.data.purchase.number}`) : tr('কেনাকাটা', 'Purchase')} back="/stock?tab=purchases" />
      <Body><Loaded query={query}>{({ purchase: p }) => (
        <div className="max-w-3xl">
          <div className="mb-5 flex flex-wrap items-center gap-3"><Link to={`/suppliers/${p.supplier_id}`} className="text-lg font-semibold hover:text-brand">{p.supplier}</Link>{p.status === 'void' && <Tag tone="bad">{tr('বাতিল', 'Void')}</Tag>}<span className="mr-auto text-sm text-soft">{[date(p.day, true), p.invoice && tr(`চালান ${p.invoice}`, `invoice ${p.invoice}`), p.made_by].filter(Boolean).join(', ')}</span></div>
          {p.void_reason && <p className="mb-4 text-bad">{tr('বাতিলের কারণ', 'Reason of the void')}: {p.void_reason}</p>}
          {p.note && <p className="mb-4 border-l-4 border-accent bg-white px-4 py-2">{p.note}</p>}
          <Part title={tr('পণ্য', 'Goods')}>
            <ul className="divide-y divide-line border-y border-line bg-white">{p.items.map((i) => <li key={i.batch_id} className="flex items-start justify-between gap-3 px-4 py-2.5 leading-snug"><span><Link to={`/stock/${i.product_id}`} className="font-medium hover:text-brand">{i.name}</Link><span className="block text-sm text-soft">{[inPacks(i.qty, i), i.code && tr(`ব্যাচ ${i.code}`, `batch ${i.code}`), i.expires_on && tr(`মেয়াদ ${date(i.expires_on, true)}`, `expires ${date(i.expires_on, true)}`)].filter(Boolean).join(', ')}</span>{p.status === 'live' && <button type="button" onClick={() => setLabel({ name: i.name, code: i.code, expires_on: i.expires_on })} className="min-h-8 text-sm font-medium text-brand underline underline-offset-2">{tr('লেবেল প্রিন্ট', 'Print labels')}</button>}</span><span className="shrink-0 font-medium">{taka(i.cost)}</span></li>)}</ul>
            <Rows className="border-t-0">{p.extra !== 0 && <Row label={p.extra > 0 ? tr('এর মধ্যে পরিবহন', 'With transport of') : tr('ছাড় বাদে', 'After a discount of')}>{taka(Math.abs(p.extra))}</Row>}<Row strong label={tr('মোট', 'Total')}>{taka(p.total)}</Row><Row label={tr('কেনার সময় দেওয়া', 'Paid with it')}>{taka(p.paid)}</Row></Rows>
          </Part>
          <Part title={tr('রসিদের ছবি', 'Pictures of the receipt')} extra={p.papers.length < 10 && <PickPicture small busy={busy} onPick={(file) => work(async () => { const body = new FormData(); body.append('file', file); await post(`purchases/${p.id}/receipt`, body); await refresh(); say(tr('ছবি রাখা হয়েছে।', 'The picture was kept.')) })}>{tr('ছবি দিন', 'Add a picture')}</PickPicture>}>
            {p.papers.length ? <ul className="flex flex-wrap gap-3">{p.papers.map((u) => <li key={u}><button type="button" onClick={() => setLook(u)} aria-label={tr('রসিদ বড় করে দেখুন', 'Enlarge the receipt')}><Photo path={`papers/${u}/picture`} alt={tr('রসিদ', 'Receipt')} className="h-40 w-30 border border-rule object-cover" /></button></li>)}</ul> : <Empty title={tr('রসিদের ছবি নেই', 'No picture')}>{tr('পরিদর্শনের সময় ক্রয় রসিদ দেখাতে হয়। এখনই ছবি তুলে রাখুন।', 'An inspector asks for purchase receipts. Take a picture now.')}</Empty>}
          </Part>
          {p.status === 'live' && <Button look="danger" icon={Trash2} onClick={() => setAsk(true)}>{tr('কেনাকাটা বাতিল', 'Void the purchase')}</Button>}
          {ask && <Ask title={tr('কেনাকাটা বাতিল', 'Void the purchase')} text={tr('স্টক থেকে এই পণ্যগুলো উঠে যাবে। টাকা দিয়ে থাকলে তা সাপ্লায়ারের কাছে জমা হিসেবে থাকবে।', 'The goods leave the stock. Money already paid stays with the supplier.')} reason={tr('কারণ', 'Reason')} yes={tr('বাতিল করুন', 'Void it')} danger onYes={async (reason) => { await post(`purchases/${p.id}/void`, { reason }); await refresh() }} onClose={() => setAsk(false)} />}
          {look && <Sheet title={tr('রসিদ', 'Receipt')} side={false} onClose={() => setLook(null)}><Photo path={`papers/${look}/picture`} alt={tr('রসিদ', 'Receipt')} className="mx-auto max-h-[72dvh] min-h-40 max-w-full object-contain" /></Sheet>}
          {label && <LabelSheet label={label} onClose={() => setLabel(null)} />}
        </div>
      )}</Loaded></Body>
    </>
  )
}
