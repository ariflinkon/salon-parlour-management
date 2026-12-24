import { Download, FileUp } from 'lucide-react'
import { useRef, useState } from 'react'
import { download, post } from '../lib/api'
import { useRefresh } from '../lib/boot'
import { num, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { Button, Choice, Field, Input, Part, useToast, useWork } from '../parts/ui'

type What = 'customers' | 'services' | 'products'
interface Look { saved: boolean; good: number; bad: { line: number; name: string; why: string; why_en: string }[]; bad_count: number }

/** Everything of the salon as Excel, and lists from an old book or program into it. */
export function DataTab() {
  const [busy, work] = useWork()
  const [span, setSpan] = useState({ from: `${today().slice(0, 7)}-01`, to: today() })
  const dated = span.from && span.to && span.from <= span.to
  const files: [string, string, boolean][] = [['bills', tr('বিল', 'Bills'), true], ['lines', tr('কোন বিলে কী কাজ', 'Lines of the bills'), true], ['expenses', tr('খরচ', 'Expenses'), true], ['customers', tr('কাস্টমার', 'Customers'), false], ['services', tr('সার্ভিস ও দাম', 'Services and prices'), false], ['stock', tr('স্টক', 'Stock'), false]]
  const fetch = (what: string, time: boolean) => work(() => download(`export/${what}${time ? `?from=${span.from}&to=${span.to}` : ''}`, `${what}-${today()}.xlsx`))
  return (
    <>
      <Part title={tr('Excel-এ নামান', 'Download as Excel')}>
        <div className="mb-3 grid grid-cols-2 gap-3"><Field label={tr('কবে থেকে', 'From')}><Input type="date" max={today()} value={span.from} onChange={(e) => setSpan({ ...span, from: e.target.value })} /></Field><Field label={tr('কবে পর্যন্ত', 'To')}><Input type="date" value={span.to} onChange={(e) => setSpan({ ...span, to: e.target.value })} /></Field></div>
        <div className="grid gap-2 sm:grid-cols-2">{files.map(([what, name, time]) => <Button key={what} icon={Download} busy={busy} disabled={time && !dated} className="justify-start!" onClick={() => fetch(what, time)}>{name}{!time && <span className="text-sm font-normal text-soft">{tr('(সব)', '(all)')}</span>}</Button>)}</div>
        <Button look="quiet" icon={Download} busy={busy} className="mt-2" onClick={() => fetch('all', false)}>{tr('শুরু থেকে সবকিছু এক ফাইলে', 'Everything since the start in one file')}</Button>
        <p className="mt-2 text-sm text-soft">{tr('ফাইলে কাস্টমারের ফোন নম্বর থাকে, তাই যাকে-তাকে দেবেন না। কে কবে নামিয়েছেন তা রেকর্ডে থাকে।', 'The files hold phone numbers of customers, so take care whom you give them to. Every download is kept in the record.')}</p>
      </Part>
      <Import />
    </>
  )
}

function Import() {
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [what, setWhat] = useState<What>('customers')
  const [file, setFile] = useState<File | null>(null)
  const [look, setLook] = useState<Look | null>(null)
  const input = useRef<HTMLInputElement>(null)
  const send = (f: File, save: boolean) => work(async () => {
    const body = new FormData()
    body.append('file', f)
    if (save) body.append('save', '1')
    const got = await post<Look>(`import/${what}`, body)
    if (!save) return setLook(got)
    await refresh(); setLook(null); setFile(null); say(tr(`${num(got.good)}টি তোলা হয়েছে।`, `${got.good} were added.`))
  })
  return (
    <Part title={tr('Excel থেকে তুলুন', 'Bring in from Excel')}>
      <Choice label={tr('কী তুলবেন', 'What to bring in')} value={what} onChange={(w) => { setWhat(w); setLook(null); setFile(null) }} options={[{ value: 'customers', label: tr('কাস্টমার', 'Customers') }, { value: 'services', label: tr('সার্ভিস', 'Services') }, { value: 'products', label: tr('পণ্য ও স্টক', 'Products, stock') }]} />
      <ol className="mt-4 space-y-3">
        <li className="flex flex-wrap items-center gap-3"><span className="grow">{tr('১. নমুনা ফাইল নামিয়ে সেখানে লিখুন। কলামের নাম বদলাবেন না।', '1. Download the sample and write into it. Keep the names of the columns.')}</span><Button small icon={Download} busy={busy} onClick={() => work(() => download(`import/${what}`, `${what}-sample.xlsx`))}>{tr('নমুনা', 'Sample')}</Button></li>
        <li className="flex flex-wrap items-center gap-3"><span className="grow">{tr('২. ফাইলটি দিন। আগে শুধু মিলিয়ে দেখানো হবে, কিছু সংরক্ষণ হবে না।', '2. Choose the file. First it is only checked, nothing is saved.')}</span>
          <input ref={input} type="file" accept=".xlsx" className="sr-only" tabIndex={-1} aria-hidden onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ''; if (f) { setFile(f); setLook(null); void send(f, false) } }} /><Button small icon={FileUp} busy={busy} onClick={() => input.current?.click()}>{file ? tr('অন্য ফাইল', 'Another file') : tr('ফাইল দিন', 'Choose the file')}</Button></li>
      </ol>
      {look && file && <div className="mt-4 border-y border-rule bg-white px-4 py-3" role="status">
        <p className="font-semibold">{file.name}</p><p className="text-ok">{tr(`${num(look.good)}টি তোলা যাবে`, `${look.good} can be added`)}</p>
        {look.bad_count > 0 && <><p className="text-bad">{tr(`${num(look.bad_count)}টি তোলা যাবে না`, `${look.bad_count} cannot`)}</p><ul className="scroll-thin mt-1 max-h-52 overflow-y-auto text-sm">{look.bad.map((b) => <li key={b.line}>{tr(`লাইন ${num(b.line)}`, `Line ${b.line}`)}{b.name && `, ${b.name}`}: {tr(b.why, b.why_en)}</li>)}</ul></>}
        {look.good > 0 && <Button look="main" className="mt-3" busy={busy} onClick={() => send(file, true)}>{tr(`${num(look.good)}টি তুলুন`, `Add ${look.good}`)}</Button>}
      </div>}
    </Part>
  )
}
