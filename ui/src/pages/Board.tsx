import { useQuery } from '@tanstack/react-query'
import { Armchair, ChevronLeft, ChevronRight, CloudOff, Coffee, Gem, House, UsersRound } from 'lucide-react'
import { useEffect, useMemo, useRef, useState, type PointerEvent as Press } from 'react'
import { useNavigate, useSearchParams } from 'react-router'
import { del, get, post } from '../lib/api'
import { itemName, placeOf, useBoot, useRefresh, useWaiting, workers } from '../lib/boot'
import { addDays, at, clock, dayLabel, hhmm, minutesNow, minutesOf, num, shortClock, today, weekday } from '../lib/format'
import { tr } from '../lib/i18n'
import { kept } from '../lib/offline'
import type { Block, Booking, BookingItem, Day } from '../lib/types'
import { levelWord, statusWord } from '../lib/words'
import { BookingSheet } from '../parts/BookingSheet'
import { Bar } from '../parts/Shell'
import { Ask, Button, Choice, cx, Field, Input, Loaded, Sheet, toneOf, useToast, useWork, type Tone } from '../parts/ui'

const PX = 1.55                                                     // of one minute
const LOOK: Record<Tone, string> = {
  ok: 'bg-ok-wash border-ok text-ok', run: 'bg-run-wash border-run text-run', wait: 'bg-wait-wash border-wait text-wait', bad: 'bg-bad-wash border-bad text-bad', plain: 'bg-[#eee7ea] border-[#a3949a] text-soft',
}
interface Column { id: number; name: string; under: string; kind: 'member' | 'place' }
interface Drag { item: BookingItem; booking: Booking; column: number; start: number; grab: number; moved: boolean }

const total = (i: BookingItem) => i.work_min + i.wait_min + i.finish_min
export const useDay = (day: string) => useQuery({ queryKey: ['board', day], queryFn: () => kept(`day:${day}`, () => get<Day>('board', { day })), refetchInterval: 15_000, retry: false })

export default function Board() {
  const [query, setQuery] = useSearchParams()
  const day = /^\d{4}-\d\d-\d\d$/.test(query.get('day') ?? '') ? query.get('day')! : today()
  const setDay = (d: string) => setQuery(d === today() ? {} : { day: d }, { replace: true })
  const [by, setBy] = useState<'member' | 'place'>('member')
  const [open, setOpen] = useState<number | null>(null)
  const board = useDay(day)
  const data = board.data
  const off = data?.bookings.filter((b) => b.status === 'cancelled' || b.status === 'no_show') ?? []
  return (
    <>
      <Bar title={tr('বুকিং বোর্ড', 'Booking board')} />
      <div className="flex flex-wrap items-center gap-2 border-b border-line bg-white px-4 py-2 desk:px-7">
        <Button small icon={ChevronLeft} aria-label={tr('আগের দিন', 'Day before')} onClick={() => setDay(addDays(day, -1))} />
        <label className="relative flex min-h-9 min-w-44 items-center justify-center rounded border border-rule bg-white px-3 max-sm:min-w-36 max-sm:grow max-sm:px-2 font-semibold hover:border-brand">
          {dayLabel(day)}
          <input type="date" value={day} onChange={(e) => e.target.value && setDay(e.target.value)} onClick={(e) => e.currentTarget.showPicker?.()} aria-label={tr('দিন বাছুন', 'Choose the day')} className="absolute inset-0 cursor-pointer opacity-0" />
        </label>
        <Button small icon={ChevronRight} aria-label={tr('পরের দিন', 'Day after')} onClick={() => setDay(addDays(day, 1))} />
        {day !== today() && <Button small look="quiet" onClick={() => setDay(today())}>{tr('আজ', 'Today')}</Button>}
        <div className="ml-auto flex items-center gap-4">
          <Legend />
          <Choice small label={tr('বোর্ড সাজান', 'Arrange the board')} value={by} onChange={setBy} options={[{ value: 'member', label: <span className="flex items-center gap-1.5"><UsersRound size={16} aria-hidden /><span className="max-sm:sr-only">{tr('স্টাফ', 'Staff')}</span></span> }, { value: 'place', label: <span className="flex items-center gap-1.5"><Armchair size={16} aria-hidden /><span className="max-sm:sr-only">{tr('চেয়ার', 'Chairs')}</span></span> }]} />
        </div>
      </div>
      {data && 'stale' in data && <p className="flex items-center gap-2 bg-wait-wash px-4 py-1.5 text-sm text-wait desk:px-7"><CloudOff size={16} aria-hidden />{tr('ইন্টারনেট নেই। শেষবার যা দেখা গিয়েছিল তা দেখাচ্ছে।', 'There is no internet. This is how it was seen last.')}</p>}
      <Loaded query={board}>{(d) => <Grid key={day + by} data={d} by={by} onOpen={setOpen} />}</Loaded>
      {off.length > 0 && (
        <details className="border-t border-rule bg-white px-4 py-3 desk:px-7">
          <summary className="font-medium">{tr(`বাতিল ও আসেননি: ${num(off.length)}`, `Cancelled and no-show: ${off.length}`)}</summary>
          <ul className="mt-2 divide-y divide-line">{off.map((b) => <li key={b.id}><button type="button" onClick={() => setOpen(b.id)} className="flex min-h-11 w-full flex-wrap items-center gap-x-4 text-left hover:text-brand"><span className="w-24">{clock(b.starts_at)}</span><span className="font-medium">{b.customer?.name}</span><span className="text-sm text-soft">{b.items.map((i) => i.name).join(', ')}</span><span className="text-sm text-bad">{statusWord(b.status)}</span></button></li>)}</ul>
        </details>
      )}
      {open !== null && <BookingSheet id={open} seed={data?.bookings.find((b) => b.id === open)} onClose={() => setOpen(null)} />}
    </>
  )
}

const Legend = () => (
  <ul className="hidden gap-3 text-xs text-soft 2xl:flex">
    {(['confirmed', 'serving', 'requested', 'done'] as const).map((s) => <li key={s} className="flex items-center gap-1.5"><span className={cx('h-3.5 w-1', { ok: 'bg-ok', run: 'bg-run', wait: 'bg-wait', plain: 'bg-[#a3949a]', bad: '' }[toneOf[s]])} />{statusWord(s)}</li>)}
    <li className="flex items-center gap-1.5"><span className="hatch size-3.5 border border-rule text-ink" />{tr('রং বসার সময়', 'Setting time')}</li>
    <li className="flex items-center gap-1"><Gem size={14} aria-hidden />{tr('ব্রাইডাল', 'Bridal')}</li>
    <li className="flex items-center gap-1"><House size={14} aria-hidden />{tr('হোম', 'Home')}</li>
  </ul>
)

function Grid({ data, by, onOpen }: { data: Day; by: 'member' | 'place'; onOpen: (id: number) => void }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const queued = useWaiting().filter((w) => w.kind === 'booking' && String(w.body.start).startsWith(data.day))
  const shown = data.bookings.filter((b) => b.status !== 'cancelled' && b.status !== 'no_show')
  const [moving, setMoving] = useState<{ id: number; start: string; member_id: number | null; place_id: number | null } | null>(null)
  // Until the server has answered, the service stands where it was dropped.
  const rows = useMemo(() => shown.flatMap((booking) => booking.items.map((i) => ({ booking, item: moving?.id === i.id ? { ...i, starts_at: moving.start, member_id: moving.member_id, place_id: moving.place_id } : i }))), [data, moving])

  const columns: Column[] = useMemo(() => {
    if (by === 'place') return boot.places.filter((p) => p.is_active || rows.some((r) => r.item.place_id === p.id)).map((p) => ({ id: p.id, name: p.name, under: p.kind === 'chair' ? tr('চেয়ার', 'Chair') : tr('রুম', 'Room'), kind: 'place' }))
    const on = workers(boot)
    // Somebody who left still has a column on the days they worked.
    const more = boot.members.filter((m) => !on.includes(m) && rows.some((r) => r.item.member_id === m.id))
    return [...on, ...more].map((m) => ({ id: m.id, name: m.name, under: levelWord(m.level), kind: 'member' }))
  }, [by, boot, rows])

  const starts = rows.map((r) => minutesOf(r.item.starts_at))
  const ends = rows.map((r) => minutesOf(r.item.starts_at) + total(r.item))
  const open = data.open ?? { from: 600, to: 1200 }
  const from = Math.floor(Math.min(open.from, ...starts) / 60) * 60
  const to = Math.min(1440, Math.ceil(Math.max(open.to, ...ends) / 60) * 60)
  const hours = Array.from({ length: (to - from) / 60 }, (_, n) => from + n * 60)

  const box = useRef<HTMLDivElement>(null)
  const [now, setNow] = useState(minutesNow)
  const isToday = data.day === today()
  useEffect(() => { const t = setInterval(() => setNow(minutesNow()), 30_000); return () => clearInterval(t) }, [])
  useEffect(() => { box.current?.scrollTo({ top: Math.max(0, ((isToday ? now - 70 : open.from) - from) * PX) }) }, [])

  // ------------------------------------------------ dragging
  const [drag, setDrag] = useState<Drag | null>(null)
  const live = useRef<Drag | null>(null)
  const press = (e: Press<HTMLElement>, item: BookingItem, booking: Booking) => {
    if (e.button !== 0 || !['confirmed', 'serving', 'requested'].includes(booking.status)) return
    const target = e.currentTarget
    const [x, y, touch] = [e.clientX, e.clientY, e.pointerType !== 'mouse']
    const heads = [...box.current!.querySelectorAll<HTMLElement>('[data-column]')]
    const grab = e.clientY - target.getBoundingClientRect().top
    let on = false
    const begin = () => {
      on = true
      live.current = { item, booking, column: (by === 'member' ? item.member_id : item.place_id) ?? columns[0]!.id, start: minutesOf(item.starts_at), grab, moved: false }
      setDrag(live.current)
      navigator.vibrate?.(15)
    }
    // A finger scrolls first; holding it still picks the booking up.
    const hold = touch ? setTimeout(begin, 380) : undefined
    const follow = (e: PointerEvent) => {
      if (!on) {
        if (Math.hypot(e.clientX - x, e.clientY - y) < 6) return
        if (touch) return stop()
        begin()
      }
      const under = heads.find((h) => { const r = h.getBoundingClientRect(); return e.clientX >= r.left && e.clientX < r.right })
      const top = heads[0]!.getBoundingClientRect().top
      const start = Math.max(from, Math.min(to - 5, from + Math.round((e.clientY - grab - top) / PX / 5) * 5))
      live.current = { ...live.current!, column: under ? +under.dataset.column! : live.current!.column, start, moved: true }
      setDrag(live.current)
      const pane = box.current!.getBoundingClientRect()
      box.current!.scrollBy({ top: e.clientY > pane.bottom - 45 ? 14 : e.clientY < pane.top + 85 ? -14 : 0, left: e.clientX > pane.right - 30 ? 14 : e.clientX < pane.left + 75 ? -14 : 0 })
    }
    const still = (e: TouchEvent) => { if (on) e.preventDefault() }
    const stop = () => {
      clearTimeout(hold)
      window.removeEventListener('pointermove', follow)
      window.removeEventListener('pointerup', up)
      window.removeEventListener('pointercancel', stop)
      window.removeEventListener('touchmove', still)
      window.removeEventListener('keydown', escape)
      live.current = null
      setDrag(null)
    }
    const escape = (e: KeyboardEvent) => { if (e.key === 'Escape') { dropped.current = true; stop() } }
    const up = () => {
      const last = live.current
      stop()
      if (last?.moved) { dropped.current = true; setTimeout(() => { dropped.current = false }, 50); void put(last) }
    }
    window.addEventListener('pointermove', follow)
    window.addEventListener('pointerup', up)
    window.addEventListener('pointercancel', stop)
    window.addEventListener('touchmove', still, { passive: false })
    window.addEventListener('keydown', escape)
  }
  const dropped = useRef(false)
  const put = async ({ item, booking, column, start }: Drag) => {
    const place = { member_id: by === 'member' ? column : item.member_id, place_id: by === 'place' ? column : item.place_id }
    const time = at(data.day, start)
    if (time === item.starts_at && place.member_id === item.member_id && place.place_id === item.place_id) return
    setMoving({ id: item.id, start: time, ...place })
    try {
      const { booking: moved } = await post<{ booking: Booking }>(`booking-items/${item.id}/move`, { start: time, ...(by === 'member' ? { member_id: column } : { place_id: column }), version: booking.version })
      const seat = moved.items.find((i) => i.id === item.id)?.place_id
      say([booking.customer?.name ?? tr('বুকিং', 'Booking'), clock(time), columns.find((c) => c.id === column)?.name, by === 'member' && seat !== item.place_id && placeOf(boot, seat)?.name].filter(Boolean).join(' · '))
    } catch (e) {
      say((e as { text?: string }).text ?? tr('সরানো যায়নি।', 'It was not moved.'), 'bad')
    }
    await refresh()
    setMoving(null)
  }

  const [pause, setPause] = useState<Column | null>(null)
  const [block, setBlock] = useState<Block | null>(null)
  const add = (e: React.MouseEvent<HTMLElement>, c: Column) => {
    if (e.target !== e.currentTarget || dropped.current) return
    const minute = from + Math.floor((e.clientY - e.currentTarget.getBoundingClientRect().top) / PX / 15) * 15
    navigate(`/bookings/new?day=${data.day}&time=${hhmm(minute)}${c.kind === 'member' ? `&member=${c.id}` : ''}`)
  }

  if (!columns.length) return <div className="px-4 py-14 text-center"><p className="font-semibold">{by === 'member' ? tr('এখনো কোনো কর্মচারী যোগ করা হয়নি।', 'No staff yet.') : tr('এখনো কোনো চেয়ার যোগ করা হয়নি।', 'No chairs yet.')}</p><Button look="main" className="mt-3" onClick={() => navigate(by === 'member' ? '/people' : '/places')}>{by === 'member' ? tr('কর্মচারী যোগ করুন', 'Add staff') : tr('চেয়ার যোগ করুন', 'Add chairs')}</Button></div>

  const ghost = drag?.moved ? drag : null
  const awayOf = (c: Column) => (c.kind !== 'member' ? null : data.away?.[c.id] === 'leave' ? tr('ছুটিতে', 'On leave') : data.away?.[c.id] === 'absent' ? tr('অনুপস্থিত', 'Absent') : null)
  return (
    <>
      {!data.open && <p className="bg-wait-wash px-4 py-1.5 text-sm font-medium text-wait desk:px-7">{tr('এই দিন পার্লার বন্ধ।', 'The salon is closed on this day.')}</p>}
      {queued.length > 0 && <ul className="border-b border-line bg-wait-wash px-4 py-1.5 text-sm text-wait desk:px-7">{queued.map((w) => <li key={w.uuid}><strong>{tr('অপেক্ষমাণ', 'Waiting')}:</strong> {clock(String(w.show.start))}, {String(w.show.name)} ({(w.show.services as string[]).join(', ')}){w.problem && ` · ${tr(w.problem.bn, w.problem.en)}`}</li>)}</ul>}
      <div ref={box} className="scroll-thin relative h-[calc(100dvh-8rem)] overflow-auto overscroll-contain bg-white max-desk:h-[calc(100dvh-12.2rem-env(safe-area-inset-top)-env(safe-area-inset-bottom))]">
        <div className="grid min-w-full" style={{ gridTemplateColumns: `56px repeat(${columns.length}, minmax(clamp(124px, 15vw, 172px), 1fr))` }}>
          <div className="sticky top-0 left-0 z-20 border-r border-b border-rule bg-ground" />
          {columns.map((c) => (
            <button key={c.id} type="button" onClick={() => setPause(c)} title={tr('বিরতি বা ছুটি দিন', 'Add a break or leave')} className="group sticky top-0 z-10 flex items-center justify-between gap-1 border-r border-b border-line border-b-rule bg-ground px-2.5 py-1.5 text-left leading-tight">
              <span className="min-w-0"><span className="block truncate font-semibold">{c.name}</span><span className={cx('block text-xs', awayOf(c) ? 'font-semibold text-wait' : 'text-soft')}>{awayOf(c) ?? c.under}</span></span>
              <Coffee size={16} aria-hidden className="shrink-0 text-rule group-hover:text-accent" />
            </button>
          ))}
          <div className="sticky left-0 z-10 border-r border-rule bg-ground" style={{ height: (to - from) * PX }}>
            {hours.map((h) => <div key={h} className="narrow border-t border-line pr-1.5 text-right text-xs leading-tight text-soft first:border-t-0" style={{ height: 60 * PX }}><HourName h={h} /></div>)}
            {isToday && now >= from && now <= to && <span className="narrow absolute right-0 z-10 -translate-y-1/2 rounded-l bg-accent px-1 text-xs font-semibold text-white" style={{ top: (now - from) * PX }}>{shortClock(now)}</span>}
          </div>
          {columns.map((c) => {
            const mine = rows.filter((r) => (c.kind === 'member' ? r.item.member_id : r.item.place_id) === c.id)
            const waits = c.kind === 'member' ? mine.filter((r) => r.item.wait_min > 0).map((r) => { const s = minutesOf(r.item.starts_at) + r.item.work_min; return [r.item.id, s, s + r.item.wait_min] as const }) : []
            const own = c.kind === 'member' ? boot.members.find((m) => m.id === c.id)?.hours : null
            const works = c.kind === 'member' && data.away?.[c.id] ? null : c.kind === 'member' && data.duty && c.id in data.duty ? data.duty[c.id] : data.open && own ? own[weekday(data.day)] ?? null : data.open
            return (
              <div key={c.id} data-column={c.id} onClick={(e) => add(e, c)} className="relative cursor-copy border-r border-line"
                style={{ height: (to - from) * PX, backgroundImage: `linear-gradient(to bottom, var(--color-line) 1px, transparent 1px), linear-gradient(to bottom, #f5eff1 1px, transparent 1px)`, backgroundSize: `100% ${60 * PX}px, 100% ${15 * PX}px` }}>
                {[[from, works ? Math.max(from, works.from) : to], ...(works ? [[Math.min(to, works.to), to]] : [])].map(([a, b], n) => b! > a! && <div key={n} className="pointer-events-none absolute inset-x-0 bg-[#ece4e7]/70" style={{ top: (a! - from) * PX, height: (b! - a!) * PX }} />)}
                {data.blocks.filter((b) => (c.kind === 'member' ? b.member_id : b.place_id) === c.id).map((b) => {
                  const a = b.starts_at.slice(0, 10) < data.day ? from : Math.max(from, minutesOf(b.starts_at))
                  const z = b.ends_at.slice(0, 10) > data.day ? to : Math.min(to, minutesOf(b.ends_at))
                  return z > a && <button key={b.id} type="button" onClick={() => setBlock(b)} className="hatch absolute inset-x-0 flex items-start gap-1.5 border-y border-rule bg-[#efe8eb] px-2 py-0.5 text-left text-xs font-medium text-soft" style={{ top: (a - from) * PX, height: (z - a) * PX }}><Coffee size={14} className="mt-0.5 shrink-0" aria-hidden /><span className="bg-[#efe8eb] px-0.5">{b.reason || tr('বিরতি', 'Break')}</span></button>
                })}
                {mine.map(({ item, booking }) => {
                  const s = minutesOf(item.starts_at)
                  const inside = waits.some(([id, a, b]) => id !== item.id && s < b && s + total(item) > a)
                  return <Card key={item.id} item={item} booking={booking} top={(s - from) * PX} whole={c.kind === 'place'} inside={inside} faded={drag?.item.id === item.id && drag.moved} onPress={(e) => press(e, item, booking)} onOpen={() => { if (!dropped.current) onOpen(booking.id) }} under={c.kind === 'place' ? boot.members.find((m) => m.id === item.member_id)?.name : placeOf(boot, item.place_id)?.name} />
                })}
                {ghost && ghost.column === c.id && <div className="pointer-events-none absolute inset-x-0.5 z-20 border-2 border-brand bg-wash/90 px-2 py-0.5 text-sm font-semibold text-brand" style={{ top: (ghost.start - from) * PX, height: Math.max(26, total(ghost.item) * PX) }}>{shortClock(ghost.start)} – {shortClock(ghost.start + total(ghost.item))}</div>}
                {isToday && now >= from && now <= to && <div className="pointer-events-none absolute inset-x-0 z-[1] border-t-2 border-accent" style={{ top: (now - from) * PX }} />}
              </div>
            )
          })}
        </div>
      </div>
      {pause && <Pause column={pause} day={data.day} onClose={() => setPause(null)} />}
      {block && <Ask title={block.reason || tr('বিরতি', 'Break')} text={`${clock(block.starts_at)} – ${clock(block.ends_at)}`} yes={tr('বিরতি তুলে নিন', 'Remove the break')} danger onYes={async () => { await del(`blocks/${block.id}`); await refresh() }} onClose={() => setBlock(null)} />}
    </>
  )
}

const HourName = ({ h }: { h: number }) => { const [a, b] = clock(h).split(' '); return a && /[0-9০-৯]/.test(a) ? <>{a.split(':')[0]}<br />{b}</> : <><span className="font-semibold text-ink">{b!.split(':')[0]}টা</span><br />{a}</> }

function Card({ item, booking, top, whole, inside, faded, onPress, onOpen, under }: { item: BookingItem; booking: Booking; top: number; whole: boolean; inside: boolean; faded: boolean; onPress: (e: Press<HTMLElement>) => void; onOpen: () => void; under?: string }) {
  const boot = useBoot()
  const tone = toneOf[booking.status]
  const height = total(item) * PX
  const split = !whole && item.wait_min > 0
  const first = split ? item.work_min * PX : height
  const mark = 'mr-0.5 -mt-0.5 inline size-3.5'
  const marks = <>{booking.event && <Gem aria-hidden className={mark} />}{booking.visit && <House aria-hidden className={mark} />}</>
  const text = (
    <>
      <span className={cx('narrow block truncate font-semibold text-ink', first < 20 ? '-mt-0.5 text-[0.7rem] leading-none' : 'text-sm leading-tight')}>{marks}{first >= 40 ? booking.customer?.name ?? tr('নাম নেই', 'No name') : `${shortClock(item.starts_at)} ${booking.customer?.name ?? ''}`}</span>
      {first >= 40 && <span className="narrow block truncate text-xs leading-tight text-ink/80">{itemName(boot, item)}</span>}
      {first >= 62 && <span className="narrow block truncate text-xs leading-tight">{shortClock(item.starts_at)} · {statusWord(booking.status)}</span>}
      {first >= 82 && under && <span className="narrow block truncate text-xs leading-tight text-soft">{under}</span>}
    </>
  )
  const label = `${booking.customer?.name ?? ''}, ${itemName(boot, item)}, ${clock(item.starts_at)}, ${statusWord(booking.status)}${booking.event ? tr(', ব্রাইডাল', ', bridal') : ''}${booking.visit ? tr(', হোম সার্ভিস', ', home service') : ''}`
  const part = cx('absolute inset-x-0 border-l-4 text-left', LOOK[tone], booking.status === 'requested' && 'border border-l-4 border-dashed')
  return (
    <div className={cx('pointer-events-none absolute right-0.5', inside ? 'left-[24%] z-[3]' : 'left-0.5 z-[2]', faded && 'opacity-35')} style={{ top, height }}>
      <button type="button" aria-label={label} onPointerDown={onPress} onClick={onOpen} onContextMenu={(e) => e.preventDefault()} className={cx(part, 'pointer-events-auto top-0 flex cursor-grab flex-col justify-start overflow-hidden px-1.5 py-0.5 select-none hover:brightness-97')} style={{ height: first - 1.5 }}>{text}</button>
      {split && <>
        <div className={cx(part, 'hatch border-l-4 border-dotted bg-white/60')} style={{ top: first, height: item.wait_min * PX - 1 }}><span className="narrow block px-1.5 text-xs">{item.wait_min >= 20 && tr('অপেক্ষা', 'Setting')}</span></div>
        {item.finish_min > 0 && <button type="button" tabIndex={-1} onClick={onOpen} className={cx(part, 'pointer-events-auto overflow-hidden px-1.5')} style={{ top: first + item.wait_min * PX, height: item.finish_min * PX - 1.5 }}><span className={cx('narrow block truncate font-semibold text-ink', item.finish_min * PX < 20 ? 'text-[0.7rem] leading-none' : 'text-xs leading-tight')}>{booking.customer?.name}</span></button>}
      </>}
    </div>
  )
}

/** Lunch, a leave of some days, a broken chair. */
function Pause({ column, day, onClose }: { column: Column; day: string; onClose: () => void }) {
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [row, setRow] = useState({ day, from: '14:00', last: day, to: '14:30', reason: '' })
  const set = (change: Partial<typeof row>) => setRow((r) => ({ ...r, ...change }))
  const [a, b] = [`${row.day}T${row.from}`, `${row.last}T${row.to}`]
  return (
    <Sheet side={false} title={column.kind === 'member' ? tr(`${column.name}: বিরতি বা ছুটি`, `${column.name}: break or leave`) : tr(`${column.name}: বন্ধ রাখুন`, `${column.name}: keep closed`)} onClose={onClose}
      foot={<Button look="main" busy={busy} disabled={b <= a} className="grow" onClick={() => work(async () => { await post('blocks', { [`${column.kind}_id`]: column.id, starts_at: a, ends_at: b, reason: row.reason.trim() || null }); await refresh(); onClose() })}>{tr('সময় আটকে রাখুন', 'Block the time')}</Button>}>
      <div className="grid grid-cols-2 gap-3">
        <Field label={tr('শুরুর দিন', 'From')}><Input type="date" value={row.day} onChange={(e) => set({ day: e.target.value, last: e.target.value > row.last ? e.target.value : row.last })} /></Field>
        <Field label={tr('সময়', 'Time')}><Input type="time" step={300} value={row.from} onChange={(e) => set({ from: e.target.value })} /></Field>
        <Field label={tr('শেষ দিন', 'Until')}><Input type="date" min={row.day} value={row.last} onChange={(e) => set({ last: e.target.value })} /></Field>
        <Field label={tr('সময়', 'Time')}><Input type="time" step={300} value={row.to} onChange={(e) => set({ to: e.target.value })} /></Field>
        <Field label={tr('কারণ', 'Reason')} className="col-span-2"><Input value={row.reason} maxLength={120} placeholder={tr('দুপুরের খাবার, ছুটি, মেরামত', 'Lunch, leave, repair')} onChange={(e) => set({ reason: e.target.value })} /></Field>
      </div>
    </Sheet>
  )
}
