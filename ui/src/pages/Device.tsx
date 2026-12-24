import { Languages, LogOut } from 'lucide-react'
import { lazy, Suspense } from 'react'
import { isDesk, useBoot } from '../lib/boot'
import { getLang, setLang, tr } from '../lib/i18n'
import { roleWord } from '../lib/words'
import { PushSwitch } from '../parts/PushSwitch'
import { Bar, Body, useLeave } from '../parts/Shell'
import { Button, Choice, Part } from '../parts/ui'

const LockPart = __APP__ ? lazy(() => import('../parts/PhoneParts').then((m) => ({ default: m.LockPart }))) : null
const PrinterPart = __APP__ ? lazy(() => import('../parts/PhoneParts').then((m) => ({ default: m.PrinterPart }))) : null

/** What holds for this phone or browser only. */
export default function DevicePage() {
  const boot = useBoot()
  const { leave, busy, dialog } = useLeave()
  return (
    <>
      <Bar title={tr('এই ডিভাইস', 'This device')} />
      <Body>
        <PushSwitch />
        <Suspense>{LockPart && <LockPart />}{PrinterPart && isDesk(boot) && <PrinterPart />}</Suspense>
        <Part title={tr('ভাষা', 'Language')}><p className="mb-2 text-sm text-soft"><Languages size={17} aria-hidden className="mr-1.5 inline text-accent" />{tr('কাস্টমারের রসিদ ও মেসেজ বাংলাতেই থাকে।', 'Messages to customers stay in Bangla.')}</p><Choice label={tr('ভাষা', 'Language')} value={getLang()} onChange={setLang} options={[{ value: 'bn' as const, label: 'বাংলা' }, { value: 'en' as const, label: 'English' }]} /></Part>
        <Part title={tr('কে ঢুকেছেন', 'Who is signed in')}><div className="flex flex-wrap items-center justify-between gap-3 border-y border-line bg-white px-4 py-3"><p><span className="font-semibold">{boot.me.name}</span><span className="block text-sm text-soft">{roleWord(boot.me.role)}, {boot.salon.name}</span></p><Button small icon={LogOut} busy={busy} onClick={leave}>{tr('বের হন', 'Sign out')}</Button></div></Part>
      </Body>
      {dialog}
    </>
  )
}
