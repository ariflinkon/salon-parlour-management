import { Bluetooth, Fingerprint, LockKeyhole, Printer as PrinterIcon } from 'lucide-react'
import { useEffect, useState } from 'react'
import { askFinger, byFinger, canFinger, locked, PLATFORM, setFinger, setLock } from '../lib/app'
import { useBoot } from '../lib/boot'
import { tr } from '../lib/i18n'
import { canPrint, findPrinters, keepPrinter, printer, send, type Printer } from '../lib/printer'
import { bytesOf, draw, testLines, type Roll } from '../lib/roll'
import { Button, Check, Choice, cx, Field, Input, Part, Sheet, useToast, useWork } from './ui'

/** What is set on this phone and nowhere else: its lock and its printer. */
export function LockPart() {
  const [on, setOn] = useState(locked)
  const [finger, setOnFinger] = useState(byFinger)
  const [can, setCan] = useState(false)
  const [asking, setAsking] = useState(false)
  const [busy, work] = useWork()
  useEffect(() => { void canFinger().then(setCan) }, [])
  return (
    <Part title={tr('অ্যাপ লক', 'App lock')}>
      <div className="divide-y divide-line border-y border-line bg-white">
        <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3"><p><LockKeyhole size={18} aria-hidden className="mr-2 inline text-accent" /><span className="font-semibold">{on ? tr('PIN লক চালু আছে', 'The PIN lock is on') : tr('PIN লক বন্ধ আছে', 'The PIN lock is off')}</span><span className="block text-sm text-soft">{tr('অ্যাপ এক মিনিটের বেশি আড়ালে থাকলে আবার PIN চাইবে।', 'Asks for the PIN again after more than a minute in the background.')}</span></p>
          <div className="flex gap-2">{on && <Button small busy={busy} onClick={() => work(async () => { await setLock(null); setOn(false); setOnFinger(false) })}>{tr('বন্ধ করুন', 'Turn off')}</Button>}<Button small look={on ? 'line' : 'main'} onClick={() => setAsking(true)}>{on ? tr('PIN বদলান', 'Change the PIN') : tr('চালু করুন', 'Turn on')}</Button></div></div>
        {on && can && <div className="px-4 py-3"><Check checked={finger} onChange={(yes) => void work(async () => { if (yes && !(await askFinger(tr('আঙুলের ছাপ চালু করুন', 'Turn on the fingerprint'), tr('বাতিল', 'Cancel')))) return; await setFinger(yes); setOnFinger(yes) })}><Fingerprint size={18} aria-hidden className="mr-2 inline text-accent" />{tr('আঙুলের ছাপ বা চেহারা দিয়েও খোলা যাবে', 'Open with a fingerprint or face too')}</Check></div>}
      </div>
      {asking && <NewPin onClose={() => setAsking(false)} onDone={() => { setOn(true); setAsking(false) }} />}
    </Part>
  )
}
function NewPin({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [one, setOne] = useState('')
  const [two, setTwo] = useState('')
  const [busy, work] = useWork()
  const digits = (set: (v: string) => void) => (e: { target: { value: string } }) => set(e.target.value.replace(/[০-৯]/g, (d) => String('০১২৩৪৫৬৭৮৯'.indexOf(d))).replace(/\D/g, '').slice(0, 6))
  const same = one === two
  return (
    <Sheet side={false} title={tr('অ্যাপের PIN', 'PIN of the app')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={one.length < 4 || !same} onClick={() => work(async () => { await setLock(one, byFinger()); onDone() })}>{tr('সেভ করুন', 'Save')}</Button>}>
      <div className="space-y-4">
        <p className="text-soft">{tr('৪ থেকে ৬ সংখ্যা। ভুলে গেলে আবার লগইন করলেই হবে, কোনো তথ্য হারাবে না।', '4 to 6 digits. If you forget it, sign in again; nothing is lost.')}</p>
        <Field label={tr('নতুন PIN', 'New PIN')}><Input type="password" inputMode="numeric" autoComplete="off" autoFocus value={one} onChange={digits(setOne)} /></Field>
        <Field label={tr('আবার লিখুন', 'Once more')} error={two.length >= one.length && !same ? tr('দুটি PIN মিলছে না।', 'The two are not the same.') : undefined}><Input type="password" inputMode="numeric" autoComplete="off" value={two} onChange={digits(setTwo)} /></Field>
      </div>
    </Sheet>
  )
}

export function PrinterPart() {
  const boot = useBoot()
  const say = useToast()
  const [now, setNow] = useState<Printer | null>(printer)
  const [found, setFound] = useState<{ id: string; name: string }[] | null>(null)
  const [busy, work] = useWork()
  if (!canPrint()) return null
  const keep = (p: Printer | null) => { keepPrinter(p); setNow(p) }
  const roll: Roll = now?.roll ?? (boot.settings.receipt_size === '80' ? '80' : '58')
  const look = () => work(async () => { const all = await findPrinters(); if (PLATFORM === 'ios') { if (all[0]) keep({ ...all[0], roll }) } else setFound(all) })
  return (
    <Part title={tr('রসিদ প্রিন্টার', 'Receipt printer')}>
      <div className="border-y border-line bg-white px-4 py-3">
        {now ? (
          <div className="space-y-3">
            <p><PrinterIcon size={18} aria-hidden className="mr-2 inline text-accent" /><span className="font-semibold">{now.name}</span></p>
            <Choice small label={tr('কাগজের মাপ', 'Paper size')} value={now.roll} onChange={(r) => keep({ ...now, roll: r })} options={[{ value: '58' as Roll, label: tr('৫৮ মি.মি.', '58 mm') }, { value: '80' as Roll, label: tr('৮০ মি.মি.', '80 mm') }]} />
            <div className="flex flex-wrap gap-2"><Button small look="main" busy={busy} onClick={() => work(async () => { await send(now, bytesOf(await draw(testLines(boot.salon.name), now.roll))); say(tr('প্রিন্টারে পাঠানো হয়েছে।', 'Sent to the printer.')) })}>{tr('পরীক্ষা করে দেখুন', 'Print a test')}</Button><Button small busy={busy} onClick={look}>{tr('অন্য প্রিন্টার', 'Another printer')}</Button><Button small look="quiet" onClick={() => keep(null)}>{tr('সরিয়ে দিন', 'Remove')}</Button></div>
          </div>
        ) : (
          <div className="flex flex-wrap items-center justify-between gap-3"><p className="grow basis-60"><span className="font-semibold">{tr('Bluetooth প্রিন্টার যুক্ত নেই', 'No Bluetooth printer')}</span><span className="block text-sm text-soft">{PLATFORM === 'ios' ? tr('প্রিন্টারটি Bluetooth LE হতে হবে। চালু করে কাছে রাখুন।', 'It has to be a Bluetooth LE printer. Turn it on and keep it near.') : tr('আগে ফোনের Bluetooth সেটিংসে প্রিন্টারটি পেয়ার করুন।', 'First pair the printer in the Bluetooth settings of the phone.')}</span></p>
            <Button small look="main" icon={Bluetooth} busy={busy} onClick={look}>{tr('প্রিন্টার বাছুন', 'Choose the printer')}</Button></div>
        )}
      </div>
      {found && (
        <Sheet side={false} title={tr('প্রিন্টার বাছুন', 'Choose the printer')} onClose={() => setFound(null)}>
          {found.length ? <ul className="divide-y divide-line border-y border-line bg-white">{found.map((p) => <li key={p.id}><button type="button" onClick={() => { keep({ ...p, roll }); setFound(null) }} className={cx('flex min-h-14 w-full items-center gap-3 px-4 text-left font-semibold hover:bg-wash', p.id === now?.id && 'text-brand')}><Bluetooth size={18} aria-hidden className="text-accent" />{p.name}</button></li>)}</ul>
            : <p>{tr('কোনো পেয়ার করা ডিভাইস পাওয়া যায়নি। ফোনের Bluetooth সেটিংসে প্রিন্টারটি পেয়ার করে আবার আসুন। PIN চাইলে সাধারণত ০০০০ বা ১২৩৪।', 'No paired device was found. Pair the printer in the Bluetooth settings of the phone and come back. The PIN is usually 0000 or 1234.')}</p>}
        </Sheet>
      )}
    </Part>
  )
}
