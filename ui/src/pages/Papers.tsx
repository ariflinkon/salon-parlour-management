import { useQuery } from '@tanstack/react-query'
import { FileCheck2, Pencil, Plus, Printer, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { createPortal } from 'react-dom'
import { useNavigate } from 'react-router'
import { del, get, post } from '../lib/api'
import { useBoot, useRefresh } from '../lib/boot'
import { amount, clock, date, num, phone, taka, unitWord } from '../lib/format'
import { named, tr } from '../lib/i18n'
import type { Service } from '../lib/types'
import { PickPicture } from '../parts/File'
import { Photo } from '../parts/Photo'
import { priceText } from '../parts/pick'
import { usePrint } from '../parts/Receipt'
import { Bar, Body } from '../parts/Shell'
import { Ask, Button, cx, Empty, Field, Input, Loaded, Part, Select, Sheet, Tag, useWork } from '../parts/ui'
import type { Good } from './Stock'

type Kind = 'trade' | 'vat' | 'fire' | 'other'
interface Paper { id: number; uuid: string; kind: Kind; name: string | null; number: string | null; expires_on: string | null; picture: boolean; days: number | null }
const kindWord = (k: Kind) => ({ trade: tr('ট্রেড লাইসেন্স', 'Trade licence'), vat: tr('ভ্যাট বা BIN সনদ', 'VAT or BIN certificate'), fire: tr('ফায়ার লাইসেন্স', 'Fire licence'), other: tr('অন্য কাগজ', 'Another paper') })[k]
const paperName = (p: Paper) => (p.kind === 'other' ? p.name : [kindWord(p.kind), p.name].filter(Boolean).join(', '))
const Until = ({ p }: { p: Paper }) => (p.days === null ? null : p.days < 0 ? <Tag tone="bad">{tr(`মেয়াদ শেষ ${num(-p.days)} দিন আগে`, `Ran out ${-p.days} days ago`)}</Tag> : p.days <= 30 ? <Tag tone="wait">{tr(`${num(p.days)} দিন বাকি, নবায়ন করুন`, `${p.days} days left, renew it`)}</Tag> : <Tag tone="ok">{tr('চালু', 'Valid')}</Tag>)

export default function Papers() {
  const navigate = useNavigate()
  const [open, setOpen] = useState<Paper | 'new' | null>(null)
  const [look, setLook] = useState<Paper | null>(null)
  const query = useQuery({ queryKey: ['papers'], queryFn: () => get<{ papers: Paper[] }>('papers') })
  return (
    <>
      <Bar title={tr('কাগজপত্র ও পরিদর্শন', 'Papers and inspection')} />
      <Body>
        <div className="mb-7 flex flex-wrap items-center justify-between gap-4 border-l-4 border-accent bg-white px-5 py-4"><div className="max-w-xl"><p className="font-semibold">{tr('পরিদর্শক এলে এক চাপে সব কাগজ', 'Everything an inspector asks for')}</p><p className="text-sm text-soft">{tr('ক্রয় রসিদ, আমদানিকারকের তথ্য, মেয়াদের তালিকা, ট্রেড লাইসেন্স ও সার্ভিসের মূল্য তালিকা একসাথে তৈরি হবে।', 'Purchase receipts, importers, expiry list, trade licence and price list in one file.')}</p></div><Button look="main" icon={FileCheck2} onClick={() => navigate('/inspection')}>{tr('পরিদর্শন ফাইল', 'Inspection file')}</Button></div>
        <Part title={tr('লাইসেন্স ও সনদ', 'Licences')} extra={<Button small icon={Plus} onClick={() => setOpen('new')}>{tr('যোগ করুন', 'Add')}</Button>}>
          <Loaded query={query}>{({ papers }) => papers.length ? <ul className="divide-y divide-line border-y border-line bg-white">{papers.map((p) => (
            <li key={p.id} className="flex items-center gap-3 px-4 py-3">
              {p.picture ? <button type="button" onClick={() => setLook(p)} aria-label={tr('বড় করে দেখুন', 'Enlarge')}><Photo path={`papers/${p.uuid}/picture`} alt={paperName(p) ?? ''} className="h-16 w-12 border border-rule object-cover" /></button> : <span className="flex h-16 w-12 items-center justify-center border border-dashed border-rule text-center text-xs text-soft">{tr('ছবি নেই', 'No picture')}</span>}
              <div className="min-w-0 grow leading-snug"><p className="font-medium">{paperName(p)}</p><p className="text-sm text-soft">{[p.number && tr(`নং ${p.number}`, `No. ${p.number}`), p.expires_on && tr(`মেয়াদ ${date(p.expires_on, true)}`, `until ${date(p.expires_on, true)}`)].filter(Boolean).join(', ')}</p><span className="desk:hidden"><Until p={p} /></span></div>
              <span className="hidden desk:block"><Until p={p} /></span><Button small icon={Pencil} aria-label={tr('বদলান', 'Change')} onClick={() => setOpen(p)} />
            </li>))}</ul> : <Empty title={tr('এখনো কোনো কাগজ রাখা হয়নি', 'No papers yet')}>{tr('ট্রেড লাইসেন্সের নম্বর, মেয়াদ ও ছবি রাখুন। মেয়াদ শেষ হওয়ার ৩০ দিন আগে মেনুতে জানানো হবে।', 'Keep the number, last day and a picture of the trade licence. The menu tells you 30 days before it runs out.')}</Empty>}</Loaded>
        </Part>
      </Body>
      {open && <PaperEdit old={open === 'new' ? undefined : open} onClose={() => setOpen(null)} />}
      {look && <Sheet side={false} title={paperName(look)} onClose={() => setLook(null)}><Photo path={`papers/${look.uuid}/picture`} alt={paperName(look) ?? ''} className="mx-auto max-h-[72dvh] min-h-40 max-w-full object-contain" /></Sheet>}
    </>
  )
}
function PaperEdit({ old, onClose }: { old?: Paper; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [p, setP] = useState({ kind: old?.kind ?? ('trade' as Kind), name: old?.name ?? '', number: old?.number ?? '', expires_on: old?.expires_on ?? '' })
  const [file, setFile] = useState<File | null>(null)
  const [drop, setDrop] = useState(false)
  return (
    <Sheet side={false} title={old ? paperName(old) : tr('কাগজ যোগ', 'Add a paper')} onClose={onClose} foot={<><Button look="main" className="grow" busy={busy} disabled={p.kind === 'other' && !p.name.trim()} onClick={() => work(async () => { const body = new FormData(); for (const [k, v] of Object.entries(p)) body.append(k, v.trim()); file && body.append('file', file); await post(old ? `papers/${old.id}` : 'papers', body); await refresh(); onClose() })}>{tr('সংরক্ষণ করুন', 'Save')}</Button>{old && <Button look="danger" icon={Trash2} aria-label={tr('মুছুন', 'Delete')} onClick={() => setDrop(true)} />}</>}>
      <div className="space-y-4">
        <Field label={tr('কোন কাগজ', 'Which paper')}><Select value={p.kind} onChange={(e) => setP({ ...p, kind: e.target.value as Kind })}>{(['trade', 'vat', 'fire', 'other'] as const).map((k) => <option key={k} value={k}>{kindWord(k)}</option>)}</Select></Field>
        {p.kind === 'other' && <Field label={tr('কাগজের নাম', 'Name of the paper')}><Input value={p.name} maxLength={120} onChange={(e) => setP({ ...p, name: e.target.value })} /></Field>}
        <Field label={tr('নম্বর', 'Number')}><Input value={p.number} maxLength={80} onChange={(e) => setP({ ...p, number: e.target.value })} /></Field>
        <Field label={tr('মেয়াদ কবে শেষ', 'Valid until')}><Input type="date" value={p.expires_on} onChange={(e) => setP({ ...p, expires_on: e.target.value })} /></Field>
        <div className="flex flex-wrap items-center gap-3"><PickPicture onPick={setFile}>{old?.picture || file ? tr('ছবি বদলান', 'Change the picture') : tr('ছবি দিন', 'Add a picture')}</PickPicture>{file && <span className="text-sm text-ok">{tr('ছবি বাছা হয়েছে', 'A picture was chosen')}</span>}</div>
        <p className="text-sm text-soft">{tr('ছবি এনক্রিপ্ট হয়ে থাকে, শুধু মালিক ও ম্যানেজার দেখতে পারেন।', 'The picture is kept encrypted; only the owner and managers see it.')}</p>
      </div>
      {drop && old && <Ask title={tr('কাগজটি মুছবেন?', 'Delete the paper?')} yes={tr('মুছুন', 'Delete')} danger onYes={async () => { await del(`papers/${old.id}`); await refresh(); onClose() }} onClose={() => setDrop(false)} />}
    </Sheet>
  )
}

// ---------------------------------------------------------------- the file for an inspector

interface Inspection {
  made_at: string; papers: Paper[]; products: Good[]
  batches: { product_id: number; code: string | null; expires_on: string | null; opened_on: string | null; use_by: string | null; left: number; expired: boolean }[]
  purchases: { id: number; number: number; day: string; invoice: string | null; total: number; supplier: string; phone: string | null; address: string | null; items: string[]; papers: string[] }[]
  thrown: { product_id: number; day: string; qty: number }[]; services: Service[]
}
export function InspectionPage() {
  const query = useQuery({ queryKey: ['inspection'], queryFn: () => get<Inspection>('inspection') })
  const [place, print] = usePrint()
  const [pictures, setPictures] = useState(true)
  return (
    <>
      <Bar title={tr('পরিদর্শন ফাইল', 'Inspection file')} back="/papers" />
      <Body wide><Loaded query={query}>{(d) => {
        const missing = [!d.papers.some((p) => p.kind === 'trade' && (p.days ?? 0) >= 0) && tr('চালু ট্রেড লাইসেন্স নেই', 'No valid trade licence'), d.batches.some((b) => b.expired) && tr('তাকে মেয়াদ শেষ হওয়া পণ্য আছে, সরিয়ে ফেলুন', 'Expired products are on the shelf; take them off'), d.purchases.some((p) => !p.papers.length) && tr(`${num(d.purchases.filter((p) => !p.papers.length).length)}টি কেনাকাটার রসিদের ছবি নেই`, `${d.purchases.filter((p) => !p.papers.length).length} purchases have no picture of the receipt`),
          d.products.some((p) => !p.importer) && tr(`${num(d.products.filter((p) => !p.importer).length)}টি পণ্যের আমদানিকারকের নাম লেখা নেই`, `${d.products.filter((p) => !p.importer).length} products have no importer`), d.services.some((s) => s.price === null && !s.prices.length) && tr('কিছু সার্ভিসের দাম লেখা নেই', 'Some services have no price')].filter(Boolean)
        return (
          <>
            {missing.length > 0 && <div className="mb-5 max-w-3xl bg-wait-wash px-5 py-3 text-wait"><p className="font-semibold">{tr('দেখানোর আগে ঠিক করুন', 'Put right before you show it')}</p><ul className="mt-1 list-disc pl-5">{missing.map((m) => <li key={String(m)}>{m}</li>)}</ul></div>}
            <div className="mb-4 flex flex-wrap items-center gap-4"><Button look="main" icon={Printer} onClick={() => print('A4', '14mm')}>{tr('প্রিন্ট বা PDF', 'Print or PDF')}</Button><label className="flex items-center gap-2"><input type="checkbox" className="size-5 accent-brand" checked={pictures} onChange={(e) => setPictures(e.target.checked)} />{tr('লাইসেন্স ও রসিদের ছবি সহ', 'With pictures of licences and receipts')}</label></div>
            <div className="overflow-x-auto border border-rule bg-[#ece4e7] p-4"><div className="mx-auto w-fit max-desk:[zoom:0.45]"><InspectionFile d={d} pictures={pictures} /></div></div>
            {createPortal(<InspectionFile d={d} pictures={pictures} />, place)}
          </>
        )
      }}</Loaded></Body>
    </>
  )
}

function InspectionFile({ d, pictures }: { d: Inspection; pictures: boolean }) {
  const boot = useBoot()
  const { salon } = boot
  const name = (id: number) => d.products.find((p) => p.id === id)?.name ?? ''
  const unit = (id: number) => d.products.find((p) => p.id === id)?.unit ?? 'piece'
  const h = 'mt-7 mb-2 border-b border-black pb-1 text-[12.5pt] font-bold break-after-avoid'
  const table = (heads: string[], rows: (string | null | undefined)[][]) => rows.length ? <table className="w-full border-collapse text-[9pt]"><thead><tr className="border-b border-black text-left">{heads.map((x) => <th key={x} className="py-1 pr-2 whitespace-nowrap">{x}</th>)}</tr></thead><tbody>{rows.map((r, n) => <tr key={n} className="break-inside-avoid border-b border-black/25 align-top">{r.map((c, i) => <td key={i} className={cx('py-1 pr-2', (c?.length ?? 0) < 20 && 'whitespace-nowrap')}>{c || '–'}</td>)}</tr>)}</tbody></table> : <p>{tr('নেই', 'None')}</p>
  const paper = (p: Paper) => [paperName(p), p.number, p.expires_on && date(p.expires_on, true)]
  const shots = pictures ? [...d.papers.filter((p) => p.picture).map((p) => ({ uuid: p.uuid, text: paperName(p) ?? '' })), ...d.purchases.flatMap((p) => p.papers.map((uuid) => ({ uuid, text: tr(`ক্রয় রসিদ, ${p.supplier}, ${date(p.day, true)}`, `Purchase receipt, ${p.supplier}, ${date(p.day, true)}`) })))] : []
  return (
    <div className="w-[210mm] bg-white p-[14mm] print:w-auto print:p-0 text-[10pt] leading-snug text-black">
      <div className="flex items-start justify-between border-b-2 border-black pb-3"><div>{salon.logo && <img src={salon.logo} alt="" className="mb-2 h-[16mm] object-contain object-left grayscale" />}<p className="text-[16pt] font-bold">{salon.name}</p><p>{[salon.address, phone(salon.phone)].filter(Boolean).join(', ')}</p></div><div className="text-right"><p className="text-[13pt] font-bold">{tr('পরিদর্শন ফাইল', 'Inspection file')}</p><p>{date(d.made_at.slice(0, 10), true)}, {clock(d.made_at)}</p></div></div>
      <h2 className={h}>{tr('১. লাইসেন্স ও সনদ', '1. Licences')}</h2>{table([tr('কাগজ', 'Paper'), tr('নম্বর', 'Number'), tr('মেয়াদ', 'Valid until')], d.papers.map(paper))}
      <h2 className={h}>{tr('২. পণ্য ও আমদানিকারক', '2. Products and importers')}</h2>{table([tr('পণ্য', 'Product'), tr('ব্র্যান্ড', 'Brand'), tr('আমদানিকারক বা প্রস্তুতকারক', 'Importer or maker'), tr('দেশ', 'Country'), 'BSTI/DGDA'], d.products.map((p) => [p.name + (p.pack > 1 ? ` (${num(p.pack)} ${unitWord(p.unit)})` : ''), p.brand, p.importer, p.country, p.approval]))}
      <h2 className={h}>{tr('৩. মেয়াদের তালিকা', '3. Expiry list')}</h2>{table([tr('পণ্য', 'Product'), tr('ব্যাচ', 'Batch'), tr('আছে', 'In stock'), tr('প্যাকের মেয়াদ', 'Expires'), tr('খোলা হয়েছে', 'Opened'), tr('ব্যবহারের শেষ দিন', 'Use by')], d.batches.map((b) => [name(b.product_id) + (b.expired ? tr(' (মেয়াদ শেষ)', ' (EXPIRED)') : ''), b.code, amount(b.left, unit(b.product_id)), b.expires_on && date(b.expires_on, true), b.opened_on && date(b.opened_on, true), b.use_by && date(b.use_by, true)]))}
      {d.thrown.length > 0 && <><p className="mt-3 mb-1 font-bold">{tr('মেয়াদ শেষ বলে ফেলে দেওয়া হয়েছে', 'Thrown away because it had expired')}</p>{table([tr('পণ্য', 'Product'), tr('কবে', 'When'), tr('কতটুকু', 'How much')], d.thrown.map((t) => [name(t.product_id), date(t.day, true), amount(t.qty, unit(t.product_id))]))}</>}
      <h2 className={h}>{tr('৪. এক বছরের কেনাকাটা', '4. Purchases of one year')}</h2>{table([tr('তারিখ', 'Date'), tr('সাপ্লায়ার', 'Supplier'), tr('চালান', 'Invoice'), tr('পণ্য', 'Goods'), tr('টাকা', 'Amount')], d.purchases.map((p) => [date(p.day, true), [p.supplier, p.address, phone(p.phone)].filter(Boolean).join(', '), p.invoice, p.items.join(', '), taka(p.total)]))}
      <h2 className={h}>{tr('৫. সার্ভিসের মূল্য তালিকা', '5. Price list')}</h2><div className="columns-2 gap-[8mm] text-[9pt]">{d.services.map((s) => <p key={s.id} className="flex break-inside-avoid justify-between gap-2 border-b border-black/25 py-0.5"><span>{named(s)}</span><span className="whitespace-nowrap">{priceText(s)}</span></p>)}</div>
      {shots.length > 0 && <><h2 className={h}>{tr('৬. কাগজের ছবি', '6. Pictures')}</h2><div className="grid grid-cols-2 gap-[6mm]">{shots.map((s) => <figure key={s.uuid} className="break-inside-avoid"><Photo path={`papers/${s.uuid}/picture`} alt={s.text} className="h-[110mm] w-full border border-black/30 object-contain" /><figcaption className="mt-1 text-[9pt]">{s.text}</figcaption></figure>)}</div></>}
    </div>
  )
}
