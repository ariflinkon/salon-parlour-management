import { useQuery } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { get, isOnline } from '../lib/api'
import { clock, minutes, now, num } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Brand } from '../lib/types'
import { useBrandColours, START } from '../parts/brand'
import { cx, Empty } from '../parts/ui'

interface Screen { brand: Brand; salon: { name: string; logo: string | null }; serving: { number: number; place: string | null; at: number }[]; waiting: { number: number; wait: number | null }[] }

/** For the TV in the waiting room: large numbers, read from across the room, and nobody's name. */
export default function Tv() {
  const { key } = useParams()
  const branch = useSearchParams()[0].get('branch')
  const screen = useQuery({ queryKey: ['tv', key, branch], queryFn: () => get<Screen>(`public/tv/${key}`, { branch }), refetchInterval: 6_000, retry: false, refetchIntervalInBackground: true })
  const [time, setTime] = useState(now)
  useEffect(() => { const t = setInterval(() => setTime(now()), 10_000); return () => clearInterval(t) }, [])
  useBrandColours(screen.data?.brand ?? START)
  // A number that was just called is marked for a while.
  const known = useRef<Set<number> | null>(null)
  const [fresh, setFresh] = useState<number[]>([])
  const s = screen.data
  useEffect(() => {
    if (!s) return
    const called = s.serving.map((t) => t.number)
    const added = known.current ? called.filter((n) => !known.current!.has(n)) : []
    known.current = new Set(called)
    if (!added.length) return
    setFresh(added)
    const t = setTimeout(() => setFresh([]), 20_000)
    return () => clearTimeout(t)
  }, [s])
  if (!s) return <div className="flex min-h-dvh items-center justify-center">{screen.error && <Empty title={isOnline() ? tr('এই লিংকটি আর কাজ করে না', 'This link no longer works') : tr('ইন্টারনেট নেই, চেষ্টা চলছে', 'No internet, trying again')} />}</div>
  return (
    <div className="flex h-dvh flex-col overflow-hidden bg-ground">
      <header className="flex items-center gap-[1.5vw] border-b-[0.5vw] border-accent bg-brand px-[2.5vw] py-[1.4vh] text-white">
        {s.salon.logo && <img src={s.salon.logo} alt="" className="h-[8vh] bg-white object-contain p-1" />}
        <h1 className="grow text-[clamp(1.3rem,3vw,4rem)]">{s.salon.name}</h1>
        {screen.isError && <span className="text-[1.4vw]">{tr('সংযোগ নেই', 'No connection')}</span>}
        <time className="narrow text-[clamp(1.2rem,2.8vw,4rem)] font-bold">{clock(time)}</time>
      </header>
      <div className="grid min-h-0 grow grid-cols-[3fr_2fr]">
        <section className="overflow-hidden border-r border-rule bg-white p-[2.5vw]">
          <h2 className="mb-[2vh] text-[clamp(1.1rem,2.4vw,3.2rem)] text-run">{tr('এখন ডাকা হয়েছে', 'Now called')}</h2>
          {s.serving.length ? <ul className="grid grid-cols-2 gap-[1.5vw]">{s.serving.slice(0, 6).map((t) => <li key={t.number} className={cx('border-l-[0.7vw] px-[1.6vw] py-[1vh]', fresh.includes(t.number) ? 'border-accent bg-brand text-white' : 'border-run bg-run-wash')}><span className="narrow block text-[clamp(3rem,9.5vw,13rem)] leading-none font-bold">{num(t.number)}</span><span className="block text-[clamp(1rem,1.9vw,2.6rem)] leading-tight">{t.place ?? tr('কাউন্টারে আসুন', 'Come to the counter')}</span></li>)}</ul>
            : <p className="text-[clamp(1rem,2vw,2.6rem)] text-soft">{tr('একটু অপেক্ষা করুন, আপনার নম্বর এখানে দেখাবে।', 'Please wait, your number shows here.')}</p>}
        </section>
        <section className="overflow-hidden p-[2.5vw]">
          <h2 className="mb-[2vh] text-[clamp(1.1rem,2.4vw,3.2rem)] text-wait">{tr('এরপর', 'Next')}</h2>
          <ul className="divide-y divide-rule border-y border-rule">{s.waiting.slice(0, 7).map((t) => <li key={t.number} className="flex items-baseline justify-between py-[0.8vh]"><span className="narrow text-[clamp(1.8rem,4.4vw,6rem)] leading-tight font-bold">{num(t.number)}</span><span className="text-[clamp(0.9rem,1.8vw,2.4rem)] text-soft">{t.wait === null ? '' : t.wait < 3 ? tr('এখনই', 'Now') : tr(`আনুমানিক ${minutes(t.wait)}`, `about ${minutes(t.wait)}`)}</span></li>)}</ul>
          {s.waiting.length > 7 && <p className="mt-[1vh] text-[clamp(0.9rem,1.8vw,2.4rem)] text-soft">{tr(`আরও ${num(s.waiting.length - 7)} জন`, `${s.waiting.length - 7} more`)}</p>}
        </section>
      </div>
    </div>
  )
}
