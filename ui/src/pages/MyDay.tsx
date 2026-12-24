import { useQuery } from '@tanstack/react-query'
import { Check, ChevronLeft, ChevronRight, Play } from 'lucide-react'
import { useState } from 'react'
import { get, post } from '../lib/api'
import { useRefresh } from '../lib/boot'
import { addDays, clock, dayLabel, minutes, today } from '../lib/format'
import { tr } from '../lib/i18n'
import { kept } from '../lib/offline'
import type { Length, Status } from '../lib/types'
import { lengthWord } from '../lib/words'
import { Bar, Body } from '../parts/Shell'
import { Button, Empty, Loaded, StatusTag, useWork } from '../parts/ui'

interface Work { id: number; booking_id: number; service: string; length: Length | '' | null; place: string | null; starts_at: string; ends_at: string; work_min: number; wait_min: number; finish_min: number; status: Status; version: number; note: string | null; customer: string | null }

export default function MyDay() {
  const [day, setDay] = useState(today())
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const query = useQuery({ queryKey: ['my', day], queryFn: () => kept(`my:${day}`, () => get<{ items: Work[] }>('my/day', { day })), refetchInterval: 30_000, retry: false })
  const to = (i: Work, status: string) => work(async () => { await post(`my/bookings/${i.booking_id}/status`, { status, version: i.version }); await refresh() })
  return (
    <>
      <Bar title={tr('আমার কাজ', 'My work')} />
      <Body>
        <div className="mb-4 flex items-center gap-2"><Button small icon={ChevronLeft} aria-label={tr('আগের দিন', 'Day before')} onClick={() => setDay(addDays(day, -1))} /><p className="grow text-center text-lg font-semibold">{dayLabel(day)}</p><Button small icon={ChevronRight} aria-label={tr('পরের দিন', 'Day after')} onClick={() => setDay(addDays(day, 1))} /></div>
        <Loaded query={query}>{({ items }) => !items.length ? <Empty title={tr('এই দিনে আপনার কোনো কাজ নেই', 'You have no work on this day')} /> : (
          <ol className="divide-y divide-line border-y border-rule bg-white">{items.map((i) => (
            <li key={i.id} className="grid grid-cols-[5.5rem_1fr] gap-3 px-4 py-3.5">
              <div className="border-r border-line leading-snug"><p className="font-bold">{clock(i.starts_at)}</p><p className="text-sm text-soft">{clock(i.ends_at)}</p></div>
              <div className="leading-snug">
                <div className="flex flex-wrap items-center justify-between gap-2"><p className="text-lg font-semibold">{i.service}</p><StatusTag status={i.status} /></div>
                <p>{[i.customer, i.length && lengthWord(i.length), i.place].filter(Boolean).join(' · ')}</p>
                {i.wait_min > 0 && <p className="text-sm text-soft">{tr(`${minutes(i.work_min)} কাজ, ${minutes(i.wait_min)} অপেক্ষা, ${minutes(i.finish_min)} শেষের কাজ`, `${minutes(i.work_min)} work, ${minutes(i.wait_min)} waiting, ${minutes(i.finish_min)} finishing`)}</p>}
                {i.note && <p className="mt-1 border-l-4 border-accent pl-2">{i.note}</p>}
                {day === today() && (i.status === 'confirmed' ? <Button look="main" icon={Play} busy={busy} className="mt-3" onClick={() => to(i, 'serving')}>{tr('কাজ শুরু', 'Start')}</Button> : i.status === 'serving' ? <Button look="main" icon={Check} busy={busy} className="mt-3" onClick={() => to(i, 'done')}>{tr('কাজ শেষ', 'Finished')}</Button> : null)}
              </div>
            </li>
          ))}</ol>
        )}</Loaded>
      </Body>
    </>
  )
}
