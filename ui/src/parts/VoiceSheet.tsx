import { Mic, Square } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { post } from '../lib/api'
import { useOnline } from '../lib/boot'
import { tr } from '../lib/i18n'
import { canListen, listen, type Ear, type Trouble } from '../lib/listen'
import { Area, Button, cx, Field, Sheet, useWork } from './ui'

export interface Understood { items: { service_id: number; member_id: number | null }[]; day: string | null; time: string | null; name: string | null; phone: string | null; note: string | null }

const troubles = (): Record<Trouble, string> => ({
  denied: tr('মাইক্রোফোনের অনুমতি নেই। সেটিংস থেকে অনুমতি দিন, বা নিচে লিখুন।', 'The microphone is not allowed. Allow it in the settings, or type below.'),
  internet: tr('কথা লেখার জন্য ইন্টারনেট লাগে। সংযোগ দেখে আবার চেষ্টা করুন।', 'Writing down speech needs internet. Check the connection and try again.'),
  failed: tr('কথা শোনা যায়নি। আবার বলুন, বা নিচে লিখুন।', 'Nothing could be heard. Say it again, or type below.'),
})

/** Say a booking in one sentence. It fills in the form and books nothing by itself. */
export function VoiceSheet({ onDone, onClose }: { onDone: (found: Understood) => void; onClose: () => void }) {
  const online = useOnline()
  const [busy, work] = useWork()
  const [can, setCan] = useState<boolean | null>(null)
  const [on, setOn] = useState(false)
  const [text, setText] = useState('')
  const [problem, setProblem] = useState<string | null>(null)
  const ear = useRef<Ear | null>(null)
  const here = useRef(true)
  useEffect(() => { here.current = true; void canListen().then(setCan, () => setCan(false)); return () => { here.current = false; ear.current?.stop() } }, [])

  const start = async () => {
    setProblem(null); setText(''); setOn(true)
    try {
      ear.current = await listen((t) => { if (here.current) setText(t.slice(0, 600)) }, (trouble) => { if (!here.current) return; setOn(false); ear.current = null; if (trouble) setProblem(troubles()[trouble]) })
      if (!here.current) ear.current?.stop()
    } catch { setOn(false); setProblem(troubles().failed) }
  }
  const fill = () => work(async () => {
    ear.current?.stop()
    const found = await post<Understood>('bookings/heard', { text: text.trim() })
    if (!found.items.length && !found.day && !found.time && !found.name && !found.phone) return setProblem(tr('কোনো সার্ভিস, দিন বা নাম বোঝা যায়নি। আরেকটু পরিষ্কার করে বলুন।', 'No service, day or name was understood. Say it a little more clearly.'))
    onDone(found)
  })
  return (
    <Sheet side={false} title={tr('বলে বুকিং দিন', 'Book by voice')} onClose={onClose} foot={<><Button look="main" busy={busy} disabled={on || text.trim().length < 3 || !online} onClick={fill}>{tr('ফর্ম পূরণ করুন', 'Fill in the form')}</Button><Button onClick={onClose}>{tr('বাতিল', 'Cancel')}</Button></>}>
      <p className="text-soft">{tr('যেমন: "রিমা আপার জন্য কাল বিকেল সাড়ে চারটায় সাদিয়ার কাছে গোল্ড ফেসিয়াল"।', 'Such as: "Gold facial with Sadia for Rima tomorrow at half past four".')}</p>
      {can && (
        <button type="button" onClick={() => (on ? ear.current?.stop() : void start())} disabled={busy || !online} aria-pressed={on}
          className={cx('mt-4 flex min-h-16 w-full items-center justify-center gap-3 rounded border text-lg font-semibold disabled:opacity-50', on ? 'border-bad bg-bad text-white' : 'border-brand bg-white text-brand hover:bg-wash')}>
          {on ? <Square size={22} aria-hidden /> : <Mic size={24} aria-hidden />}{on ? tr('শুনছি। বলা শেষ হলে চাপুন', 'Listening. Press when done') : text ? tr('আবার বলুন', 'Say it again') : tr('চাপ দিয়ে বলুন', 'Press and speak')}
        </button>
      )}
      {can === false && <p className="mt-4 rounded bg-wait-wash px-3 py-2 text-sm text-wait">{tr('এই ব্রাউজার কথা লিখতে পারে না। নিচে লিখুন, বা কিবোর্ডের মাইক ব্যবহার করুন।', 'This browser cannot write down speech. Type below, or use the microphone of your keyboard.')}</p>}
      <Field label={tr('যা বলা হলো', 'What was said')} hint={tr('ভুল হলে এখানে ঠিক করে নিন।', 'Correct it here if something is wrong.')} className="mt-4"><Area rows={3} value={text} maxLength={600} readOnly={on} onChange={(e) => setText(e.target.value)} /></Field>
      <p role="status" className={cx(problem && 'mt-3 rounded bg-bad-wash px-3 py-2 text-sm text-bad')}>{problem}</p>
      {!online && <p className="mt-3 rounded bg-wait-wash px-3 py-2 text-sm text-wait">{tr('ইন্টারনেট নেই। এখন ফর্মে লিখে বুকিং দিন।', 'There is no internet. Fill in the form by hand for now.')}</p>}
      <p className="mt-4 text-sm text-soft">{tr('কথাটি বোঝার জন্য একটি AI সেবায় যায়, মোবাইল নম্বর বাদ দিয়ে। আমাদের সার্ভারে রাখা হয় না, আর আপনি নিশ্চিত না করলে বুকিং হয় না।', 'The sentence goes to an AI service to be understood, without the mobile number. It is not kept on our server, and nothing is booked until you confirm.')}</p>
    </Sheet>
  )
}
