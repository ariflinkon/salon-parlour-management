import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Languages } from 'lucide-react'
import { useEffect, useState, type FormEvent, type ReactNode } from 'react'
import { useNavigate, useParams } from 'react-router'
import { BASE, get, post, problem } from '../lib/api'
import { getLang, setLang, tr } from '../lib/i18n'
import type { Brand, Role } from '../lib/types'
import { roleWord } from '../lib/words'
import { BrandContext, START, useBrandColours } from '../parts/brand'
import { Dots, KEY, Keys } from '../parts/Keys'
import { Logo } from '../parts/Mark'
import { Button, cx, Field, Input, useWork } from '../parts/ui'

interface DoorDevice { name: string; salon: string; logo: string | null; people: { id: number; name: string; role: Role }[] }
interface DoorData { brand: Brand; demo: boolean; device: DoorDevice | null }

export const LangButton = ({ light }: { light?: boolean }) => <button type="button" onClick={() => setLang(getLang() === 'bn' ? 'en' : 'bn')} className={cx('flex min-h-10 items-center gap-2 px-2 text-sm font-medium', light ? 'text-white/85 hover:text-white' : 'text-soft hover:text-brand')}><Languages size={18} aria-hidden />{getLang() === 'bn' ? 'English' : 'বাংলা'}</button>

function Frame({ brand, children }: { brand: Brand; children: ReactNode }) {
  useBrandColours(brand)
  return (
    <BrandContext value={brand}>
      <div className="grid min-h-dvh max-desk:grid-rows-[auto_1fr] grid-cols-1 desk:grid-cols-[minmax(0,5fr)_minmax(0,6fr)]">
        <div className="flex flex-col justify-between bg-brand px-5 pt-[calc(0.75rem+env(safe-area-inset-top))] pb-3 text-white desk:px-12 desk:py-10">
          <div className="flex items-center justify-between"><Logo dark /><LangButton light /></div>
          <DayDrawing />
          <p className="hidden max-w-md text-lg text-white/85 desk:block">{tr('বুকিং, টোকেন, বিল আর দিনের হিসাব, এক জায়গায়।', 'Bookings, tokens, bills and the day sheet in one place.')}</p>
        </div>
        <main className="flex justify-center px-5 py-10 desk:items-center"><div className="w-full max-w-md">{children}</div></main>
      </div>
    </BrandContext>
  )
}
/** A page of the booking board, only lines and bars. */
const DayDrawing = () => (
  <svg viewBox="0 0 420 250" className="my-8 hidden w-full max-w-lg desk:block" aria-hidden>
    {[0, 1, 2, 3, 4, 5].map((n) => <line key={n} x1="0" x2="420" y1={20 + n * 42} y2={20 + n * 42} stroke="#fff" strokeOpacity=".22" />)}
    {[60, 180, 300].map((x) => <line key={x} x1={x} x2={x} y1="0" y2="250" stroke="#fff" strokeOpacity=".22" />)}
    {[[64, 22, 80], [64, 150, 60], [184, 64, 40], [184, 150, 82], [304, 22, 60], [304, 108, 40]].map(([x, y, h]) => <g key={`${x}${y}`}><rect x={x} y={y} width="110" height={h} fill="#fff" fillOpacity=".13" /><rect x={x} y={y} width="4" height={h} fill="var(--accent)" /></g>)}
    <line x1="0" x2="420" y1="136" y2="136" stroke="var(--accent)" strokeWidth="2" />
  </svg>
)

export default function Door() {
  const client = useQueryClient()
  const door = useQuery({ queryKey: ['door'], queryFn: () => get<DoorData>('door'), staleTime: 60_000 })
  const [who, setWho] = useState<DoorDevice['people'][number] | null>(null)
  const [joining, setJoining] = useState(false)
  const [code, setCode] = useState('')
  const [busy, work] = useWork()
  const wrong = new URLSearchParams(location.search).get('problem') === 'signin'
  const device = door.data?.device
  const join = (e: FormEvent) => { e.preventDefault(); void work(async () => { await post('join', { code: code.trim() }); setJoining(false); await client.invalidateQueries({ queryKey: ['door'] }) }) }
  return (
    <Frame brand={door.data?.brand ?? START}>
      {wrong && <p className="mb-5 rounded bg-bad-wash px-4 py-3 text-bad">{tr('ঢোকা সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.')}</p>}
      {door.error && !door.data && <p className="mb-5 rounded bg-wait-wash px-4 py-3 text-wait">{problem(door.error)}</p>}
      {who ? <Pin who={who} onBack={() => setWho(null)} onIn={() => { client.clear(); location.assign(__APP__ ? '/' : BASE || '/') }} />
        : device ? (
          <>
            {device.logo && <img src={device.logo} alt="" className="mb-3 h-14 object-contain object-left" />}
            <h1 className="text-2xl">{device.salon}</h1>
            <p className="mb-5 text-soft">{tr('আপনার নাম বেছে PIN দিন।', 'Choose your name and enter your PIN.')}</p>
            {device.people.length ? <ul className="divide-y divide-line border-y border-rule bg-white">{device.people.map((p) => <li key={p.id}><button type="button" onClick={() => setWho(p)} className="flex min-h-14 w-full items-center justify-between px-4 text-left hover:bg-wash"><span className="text-lg font-semibold">{p.name}</span><span className="text-sm text-soft">{roleWord(p.role)}</span></button></li>)}</ul>
              : <p className="border-y border-line bg-white px-4 py-6 text-soft">{tr('এখনো কারও PIN দেওয়া হয়নি। মালিক "কর্মচারী" পাতা থেকে PIN দেবেন।', 'Nobody has a PIN yet. The owner sets them on the staff page.')}</p>}
            <OwnerIn plain />
          </>
        ) : (
          <>
            <h1 className="mb-6 text-2xl">{tr('আপনার পার্লারে ঢুকুন', 'Open your salon')}</h1>
            <OwnerIn />
            <p className="mt-2 text-sm text-soft">{tr('Google, Facebook বা ইমেইল দিয়ে।', 'With Google, Facebook or e-mail.')}</p>
            <div className="my-7 border-t border-rule" />
            {joining ? <form onSubmit={join} className="space-y-3"><Field label={tr('মালিকের দেওয়া কোড', 'Code from the owner')}><Input value={code} maxLength={12} autoFocus autoCapitalize="characters" autoComplete="off" className="text-center text-xl! tracking-[0.2em] uppercase" onChange={(e) => setCode(e.target.value)} /></Field><Button type="submit" look="main" busy={busy} disabled={code.trim().length < 6} className="w-full">{tr('ডিভাইস যুক্ত করুন', 'Let this device in')}</Button></form>
              : <><p className="mb-2">{tr('কর্মচারী? মালিক এই ডিভাইসের জন্য একটি কোড দেবেন।', 'Staff? The owner gives you a code for this device.')}</p><Button className="w-full" onClick={() => setJoining(true)}>{tr('কোড দিয়ে ডিভাইস যুক্ত করুন', 'Let this device in with a code')}</Button></>}
          </>
        )}
      {door.data?.demo && (
        <div className="mt-8 border-t border-rule pt-5"><p className="mb-2 text-sm text-soft">{tr('ডেমো দেখুন, কোনো অ্যাকাউন্ট লাগবে না:', 'Look at a demo, no account needed:')}</p>
          <div className="flex flex-wrap gap-2">{[['ladies', tr('লেডিস পার্লার', 'Ladies parlour')], ['gents', tr('জেন্টস সেলুন', 'Gents salon')]].map(([k, n]) => <DemoIn key={k} kind={k!} name={n!} />)}</div></div>
      )}
    </Frame>
  )
}

function Pin({ who, onBack, onIn }: { who: { id: number; name: string }; onBack: () => void; onIn: () => void }) {
  const [pin, setPin] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const go = async () => {
    if (pin.length < 4 || busy) return
    setBusy(true)
    try { await post('pin', { member_id: who.id, pin }); onIn() } catch (e) { setError(problem(e)); setPin('') } finally { setBusy(false) }
  }
  return (
    <div className="mx-auto max-w-xs">
      <h1 className="text-center text-xl">{who.name}</h1>
      <Dots n={pin.length} />
      <p role="alert" className="mb-3 min-h-6 text-center text-sm font-medium text-bad">{error}</p>
      <Keys pin={pin} onPin={(p) => { setError(''); setPin(p) }} onGo={() => void go()} corner={<button type="button" className={cx(KEY, 'text-base!')} onClick={onBack}>{tr('অন্য নাম', 'Other name')}</button>} />
      <Button look="main" className="mt-4 min-h-13 w-full text-lg" busy={busy} disabled={pin.length < 4} onClick={go}>{tr('ঢুকুন', 'Sign in')}</Button>
    </div>
  )
}

/** To the account server. The phone app goes there in the browser of the phone and comes back by itself. */
function OwnerIn({ plain }: { plain?: boolean }) {
  const [busy, work] = useWork()
  const [wrong, setWrong] = useState('')
  useEffect(() => { if (__APP__) void import('../lib/app').then((m) => m.whenBack((e) => setWrong(e ? problem(e) : tr('ঢোকা সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.')))) }, [])
  const look = plain ? 'mt-6 inline-block font-semibold text-brand underline underline-offset-2' : 'flex min-h-13 w-full items-center justify-center rounded bg-brand px-4 text-lg font-semibold text-white hover:bg-deep'
  const name = tr('মালিক হিসেবে ঢুকুন', 'Sign in as the owner')
  if (!__APP__) return <a href={`${BASE}/login`} className={look}>{name}</a>
  return <><button type="button" disabled={busy} className={look} onClick={() => work(async () => { setWrong(''); await (await import('../lib/app')).signIn() })}>{name}</button>{wrong && <p role="alert" className="mt-3 rounded bg-bad-wash px-4 py-3 text-bad">{wrong}</p>}</>
}
function DemoIn({ kind, name }: { kind: string; name: string }) {
  const [busy, work] = useWork()
  const look = 'inline-flex min-h-11 items-center rounded border border-rule bg-white px-4 font-semibold hover:border-brand hover:text-brand'
  if (!__APP__) return <a href={`${BASE}/demo/${kind}`} className={look}>{name}</a>
  return <button type="button" disabled={busy} className={look} onClick={() => work(async () => { await post('demo', { kind, as: 'owner' }); location.assign('/') })}>{name}</button>
}

/** The page behind the QR of a new device. A tap is needed, so a preview of the link does not use the code up. */
export function Join() {
  const { code = '' } = useParams()
  const navigate = useNavigate()
  const client = useQueryClient()
  const [busy, work] = useWork()
  return (
    <Frame brand={START}>
      <h1 className="mb-2 text-2xl">{tr('এই ডিভাইস যুক্ত করুন', 'Let this device in')}</h1>
      <p className="mb-6 text-soft">{tr('একবার যুক্ত করলে এখানে নাম বেছে PIN দিয়ে ঢোকা যাবে।', 'After this, one can choose a name here and enter a PIN.')}</p>
      <Button look="main" busy={busy} className="min-h-13 w-full text-lg" onClick={() => work(async () => { await post('join', { code }); await client.invalidateQueries({ queryKey: ['door'] }); navigate('/', { replace: true }) })}>{tr('যুক্ত করুন', 'Let it in')}</Button>
    </Frame>
  )
}
