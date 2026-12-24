import { BellRing } from 'lucide-react'
import { useEffect, useState } from 'react'
import { tr } from '../lib/i18n'
import { push } from '../lib/push'
import { Button, useToast, useWork } from './ui'

/** Notifications while the app is closed, for this person on this device. */
export function PushSwitch() {
  const say = useToast()
  const [now, setNow] = useState<'on' | 'off' | 'never' | null>(null)
  const [busy, work] = useWork()
  useEffect(() => { void push.can().then(async (can) => setNow(!can ? 'never' : (await push.on()) ? 'on' : 'off'), () => setNow('never')) }, [])
  if (now === null) return null
  // The phone app only offers what its server can do. A browser says what to do about it.
  if (now === 'never') return __APP__ ? null : <p className="mb-6 border-l-4 border-accent bg-white px-4 py-3 text-soft">{tr('এই ব্রাউজারে পেজ বন্ধ থাকলে নোটিফিকেশন আসবে না। iPhone হলে আগে শেয়ার মেনু থেকে "Add to Home Screen" করে সেখান থেকে খুলুন।', 'This browser cannot show notifications while the page is closed. On an iPhone, first choose "Add to Home Screen" and open it from there.')}</p>
  const start = () => work(async () => {
    const yes = await push.start()
    setNow(yes ? 'on' : 'off')
    if (yes) say(tr('নোটিফিকেশন চালু হয়েছে।', 'Notifications are on.'))
    else say(__APP__ ? tr('অনুমতি দেওয়া হয়নি। ফোনের সেটিংস থেকে এই অ্যাপের নোটিফিকেশন চালু করুন।', 'It was not allowed. Allow notifications of this app in the settings of the phone.') : tr('ব্রাউজার অনুমতি দেয়নি। ব্রাউজারের সাইট সেটিংস থেকে নোটিফিকেশন চালু করুন।', 'The browser did not allow it. Allow notifications in its site settings.'), 'bad')
  })
  return (
    <div className="mb-6 flex flex-wrap items-center justify-between gap-3 border-y border-line bg-white px-4 py-3">
      <p><span className="font-semibold">{tr('এই ডিভাইসে নোটিফিকেশন', 'Notifications on this device')}</span><span className="block text-sm text-soft">{now === 'on' ? tr('চালু আছে। অ্যাপ বন্ধ থাকলেও জানাবে।', 'On. You are told even when the app is closed.') : tr('বন্ধ আছে। চালু করলে অ্যাপ না খুলেও জানতে পারবেন।', 'Off. Turn it on to be told without opening the app.')}</span></p>
      {now === 'on' ? <Button small busy={busy} onClick={() => work(async () => { await push.stop(); setNow('off') })}>{tr('বন্ধ করুন', 'Turn off')}</Button> : <Button small look="main" icon={BellRing} busy={busy} onClick={start}>{tr('চালু করুন', 'Turn on')}</Button>}
    </div>
  )
}
