import { useQuery } from '@tanstack/react-query'
import { PartyPopper } from 'lucide-react'
import { Link } from 'react-router'
import { get } from '../lib/api'
import { dayLabel, hhmm, num, shortClock } from '../lib/format'
import { tr } from '../lib/i18n'
import { Bar, Body } from '../parts/Shell'
import { Empty, Loaded, Tag } from '../parts/ui'

interface Guess { visits: number; load: number | null; peak: { from: number; to: number } | null; level: 'busy' | 'usual' | 'quiet' }
interface Day { day: string; open: boolean; booked: number; feast: { name: string; name_en: string; in: number; moon: boolean } | null; guess: Guess | null; people?: number; away?: string[] }
interface Ahead { days: Day[]; usual: number | null; off: number | null; checked: number }

const feastText = (f: NonNullable<Day['feast']>) => f.in === 0 ? (f.moon ? tr(`${f.name} (চাঁদ দেখার উপর)`, `${f.name_en} (by the moon)`) : tr(f.name, f.name_en)) : tr(`${f.name} ${num(f.in)} দিন পরে${f.moon ? ' (চাঁদ দেখার উপর)' : ''}`, `${f.name_en} in ${f.in} days${f.moon ? ' (by the moon)' : ''}`)

/** Two weeks ahead, for who plans the shifts: what is booked and what usually still comes in. */
export default function Forecast() {
  const query = useQuery({ queryKey: ['forecast'], queryFn: () => get<Ahead>('forecast') })
  return (
    <>
      <Bar title={tr('ব্যস্ত দিনের পূর্বাভাস', 'Forecast of busy days')} />
      <Body>
        <Loaded query={query}>{({ days, usual, off, checked }) => {
          const known = days.some((d) => d.guess)
          const most = Math.max(1, ...days.map((d) => Math.max(d.booked, d.guess?.visits ?? 0)))
          return (
            <>
              <div className="mb-5 flex flex-wrap items-end justify-between gap-x-8 gap-y-3">
                <p className="max-w-xl text-soft">{known ? tr(`সাধারণত দিনে ${num(usual!)}টি বুকিং হয়। ${off === null ? '' : `গত ${num(checked)} দিনে এই হিসাব গড়ে ${num(off)}টি কম-বেশি হয়েছে।`}`, `A usual day has ${usual} bookings. ${off === null ? '' : `Over the last ${checked} days this was off by ${off} on average.`}`)
                  : tr('পূর্বাভাসের জন্য একই বারের অন্তত তিন সপ্তাহের বুকিং লাগে। ততদিন শুধু এখন পর্যন্ত হওয়া বুকিং দেখা যাবে।', 'A forecast needs bookings of at least three weeks. Until then only what is booked so far is shown.')}</p>
                <ul className="flex gap-5 text-sm">
                  <li className="flex items-center gap-2"><span aria-hidden className="size-3.5 rounded-xs bg-brand" />{tr('বুক করা আছে', 'Booked')}</li>
                  {known && <li className="flex items-center gap-2"><span aria-hidden className="size-3.5 rounded-xs border border-brand/60 bg-brand/25" />{tr('আরও আসতে পারে', 'May still come')}</li>}
                </ul>
              </div>
              {!days.some((d) => d.open) ? <Empty title={tr('সামনের দুই সপ্তাহ পার্লার বন্ধ', 'The salon is closed for the next two weeks')} /> : (
                <ol className="divide-y divide-line border-y border-line bg-white">{days.map((d) => {
                  const g = d.guess
                  const more = Math.max(0, (g?.visits ?? 0) - d.booked)
                  return (
                    <li key={d.day} className="grid items-center gap-x-6 gap-y-1.5 px-4 py-3 desk:grid-cols-[190px_minmax(0,1fr)_minmax(0,300px)]">
                      <div className="flex flex-wrap items-center gap-x-3 gap-y-1"><Link to={`/?day=${d.day}`} className="font-semibold text-brand underline underline-offset-2">{dayLabel(d.day)}</Link>{g?.level === 'busy' && <Tag tone="wait">{tr('ব্যস্ত', 'Busy')}</Tag>}{g?.level === 'quiet' && <Tag tone="run">{tr('ফাঁকা', 'Quiet')}</Tag>}</div>
                      {d.open ? (
                        <div className="flex items-center gap-3">
                          <div aria-hidden className="flex h-5 grow gap-0.5">
                            {d.booked > 0 && <span className="rounded-r-xs bg-brand" style={{ width: `${(d.booked / most) * 100}%` }} />}
                            {more > 0 && <span className="rounded-r-xs border border-brand/60 bg-brand/25" style={{ width: `${(more / most) * 100}%` }} />}
                          </div>
                          <p className="w-28 shrink-0 text-right leading-tight"><span className="font-semibold">{g ? tr(`${num(Math.max(g.visits, d.booked))}টি হতে পারে`, `about ${Math.max(g.visits, d.booked)}`) : tr(`${num(d.booked)}টি`, String(d.booked))}</span>{g && <span className="block text-sm text-soft">{tr(`${num(d.booked)}টি বুক করা`, `${d.booked} booked`)}</span>}</p>
                        </div>
                      ) : <p className="text-soft">{tr('বন্ধ', 'Closed')}</p>}
                      <div className="text-sm leading-snug text-soft">
                        {d.open && g && <p>{[g.peak && tr(`ভিড় বেশি ${shortClock('0000-00-00T' + hhmm(g.peak.from))}–${shortClock('0000-00-00T' + hhmm(g.peak.to))}`, `Fullest ${shortClock('0000-00-00T' + hhmm(g.peak.from))}–${shortClock('0000-00-00T' + hhmm(g.peak.to))}`), g.load === null ? null : tr(`স্টাফের সময়ের ${num(g.load)}%`, `${g.load}% of staff time`)].filter(Boolean).join(' · ')}</p>}
                        {d.open && <p>{d.people === 0 ? <span className="font-medium text-bad">{tr('সেদিন কোনো স্টাফ নেই', 'Nobody is on duty')}</span> : d.people !== undefined && tr(`${num(d.people)} জন স্টাফ`, `${d.people} staff`)}{!!d.away?.length && tr(`, ছুটিতে ${d.away.join(', ')}`, `, on leave ${d.away.join(', ')}`)}</p>}
                        {d.feast && <p className="font-medium text-accent"><PartyPopper size={15} aria-hidden className="mr-1.5 inline" />{feastText(d.feast)}</p>}
                      </div>
                    </li>
                  )
                })}</ol>
              )}
              <p className="mt-4 max-w-2xl text-sm text-soft">{tr('গত আট সপ্তাহের একই বারের বুকিং দেখে হিসাব করা। উৎসবের আগে সাধারণত ভিড় বাড়ে, সেটি সংখ্যায় ধরা নেই, শুধু মনে করিয়ে দেওয়া হয়। হিসাবটি এখানেই হয়, কোনো তথ্য বাইরে যায় না।', 'Reckoned from the same weekdays of the last eight weeks. Before a feast it is usually fuller; that is not in the numbers, only pointed out. It is worked out here and nothing leaves this system.')}</p>
            </>
          )
        }}</Loaded>
      </Body>
    </>
  )
}
