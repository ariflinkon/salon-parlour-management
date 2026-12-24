import { ChevronLeft, ChevronRight, X, type LucideIcon } from 'lucide-react'
import { createContext, useCallback, useContext, useEffect, useId, useMemo, useRef, useState, type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react'
import { createPortal } from 'react-dom'
import { asInput, num, poisha, thousandths, unitWord, whole } from '../lib/format'
import { tr } from '../lib/i18n'
import { problem } from '../lib/api'
import type { FileStatus, Status, Unit } from '../lib/types'
import { fileWord, statusWord } from '../lib/words'

export const cx = (...names: (string | false | null | undefined)[]) => names.filter(Boolean).join(' ')

// ---------------------------------------------------------------- buttons

const LOOKS = {
  main: 'bg-brand text-white border-brand hover:bg-deep hover:border-deep',
  line: 'bg-white text-ink border-rule hover:border-brand hover:text-brand',
  quiet: 'bg-transparent text-brand border-transparent hover:bg-wash',
  danger: 'bg-white text-bad border-bad/50 hover:bg-bad-wash hover:border-bad',
}
interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> { look?: keyof typeof LOOKS; small?: boolean; icon?: LucideIcon; busy?: boolean }
export function Button({ look = 'line', small, icon: Icon, busy, className, children, disabled, ...rest }: ButtonProps) {
  return (
    <button type="button" {...rest} disabled={disabled || busy} aria-busy={busy || undefined}
      className={cx('inline-flex shrink-0 items-center justify-center gap-2 rounded border font-semibold transition-colors disabled:cursor-not-allowed disabled:opacity-50', small ? 'min-h-9 text-sm' : 'min-h-11', children ? (small ? 'px-3' : 'px-4') : small ? 'w-9' : 'w-11', LOOKS[look], className)}>
      {Icon && <Icon size={small ? 17 : 19} strokeWidth={1.9} aria-hidden />}
      {children}
    </button>
  )
}

/** Runs something that may fail: busy meanwhile, and what went wrong is told. */
export function useWork() {
  const [busy, setBusy] = useState(false)
  const say = useToast()
  const on = useRef(false)
  const work = useCallback(async (job: () => Promise<unknown>) => {
    if (on.current) return
    on.current = true
    setBusy(true)
    try { await job() } catch (e) { say(problem(e), 'bad') } finally { on.current = false; setBusy(false) }
  }, [say])
  return [busy, work] as const
}

// ---------------------------------------------------------------- fields

const BOX = 'w-full min-h-11 rounded border border-rule bg-white px-3 text-base text-ink outline-offset-0 focus:border-brand focus:outline-2 focus:outline-brand/25 disabled:bg-ground disabled:text-soft aria-invalid:border-bad'

const Labelled = createContext<{ id?: string; describedby?: string; invalid?: boolean }>({})
export function Field({ label, hint, error, children, className }: { label: ReactNode; hint?: ReactNode; error?: ReactNode; children: ReactNode; className?: string }) {
  const id = useId()
  const value = useMemo(() => ({ id, describedby: hint || error ? id + 'h' : undefined, invalid: !!error }), [id, hint, error])
  return (
    <div className={className}>
      <label htmlFor={id} className="mb-1 block text-sm font-medium">{label}</label>
      <Labelled value={value}>{children}</Labelled>
      {(error || hint) && <p id={id + 'h'} className={cx('mt-1 text-xs', error ? 'font-medium text-bad' : 'text-soft')}>{error || hint}</p>}
    </div>
  )
}
const useField = () => {
  const f = useContext(Labelled)
  return { id: f.id, 'aria-describedby': f.describedby, 'aria-invalid': f.invalid || undefined }
}
export function Input({ className, ...rest }: InputHTMLAttributes<HTMLInputElement>) {
  return <input {...useField()} {...rest} className={cx(BOX, className)} />
}
export function Area({ className, ...rest }: TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea rows={2} {...useField()} {...rest} className={cx(BOX, 'py-2', className)} />
}
export function Select({ className, ...rest }: SelectHTMLAttributes<HTMLSelectElement>) {
  return <select {...useField()} {...rest} className={cx(BOX, 'pr-8', className)} />
}

interface AmountProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange'> { value: number | null; onChange: (value: number | null) => void; sign?: '৳' | '%' }
/** Keeps what is typed, tells the amount in poisha (or a percent in hundredths), and follows when the amount is changed from outside. */
export function Money({ value, onChange, className, sign = '৳', ...rest }: AmountProps) {
  const [text, setText] = useState(() => asInput(value))
  useEffect(() => { setText((now) => (poisha(now) === value ? now : asInput(value))) }, [value])
  return (
    <div className={cx('relative', className)}>
      <span aria-hidden className="absolute top-1/2 left-3 -translate-y-1/2 text-soft">{sign}</span>
      <Input inputMode="decimal" autoComplete="off" {...rest} value={text} className="pl-7 text-right" onChange={(e) => { setText(e.target.value); onChange(poisha(e.target.value)) }} onFocus={(e) => e.target.select()} onBlur={() => setText(asInput(value))} />
    </div>
  )
}
export function Whole({ value, onChange, ...rest }: AmountProps) {
  const [text, setText] = useState(() => (value === null ? '' : num(value)))
  useEffect(() => { setText((now) => (whole(now) === value ? now : value === null ? '' : num(value))) }, [value])
  return <Input inputMode="numeric" autoComplete="off" {...rest} value={text} onChange={(e) => { setText(e.target.value); onChange(whole(e.target.value)) }} onFocus={(e) => e.target.select()} />
}

/** A quantity in thousandths, typed in the unit itself. */
export function Qty({ value, onChange, unit, className, ...rest }: AmountProps & { unit: Unit }) {
  const write = (v: number | null) => (v === null ? '' : num(v / 1000))
  const [text, setText] = useState(() => write(value))
  useEffect(() => { setText((now) => (thousandths(now) === value ? now : write(value))) }, [value])
  return (
    <div className={cx('relative', className)}>
      <Input inputMode="decimal" autoComplete="off" {...rest} value={text} className="pr-14 text-right" onChange={(e) => { setText(e.target.value); onChange(thousandths(e.target.value)) }} onFocus={(e) => e.target.select()} onBlur={() => setText(write(value))} />
      <span aria-hidden className="absolute top-1/2 right-3 -translate-y-1/2 text-sm text-soft">{unitWord(unit)}</span>
    </div>
  )
}

export function Check({ checked, onChange, children, hint, disabled }: { checked: boolean; onChange: (on: boolean) => void; children: ReactNode; hint?: ReactNode; disabled?: boolean }) {
  return (
    <label className="flex min-h-11 items-start gap-3 py-2">
      <input type="checkbox" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} className="mt-0.5 size-5 shrink-0 accent-brand" />
      <span><span className="font-medium">{children}</span>{hint && <span className="block text-xs text-soft">{hint}</span>}</span>
    </label>
  )
}
/** A few choices next to each other. */
export function Choice<T extends string | number | null>({ value, onChange, options, label, small, wrap }: { value: T; onChange: (value: T) => void; options: { value: T; label: ReactNode; off?: boolean }[]; label: string; small?: boolean; wrap?: boolean }) {
  return (
    <div role="radiogroup" aria-label={label} className={cx('flex', wrap ? 'flex-wrap gap-2' : 'overflow-x-auto rounded border border-rule bg-white')}>
      {options.map((o) => (
        <button key={String(o.value)} type="button" role="radio" aria-checked={o.value === value} disabled={o.off} onClick={() => onChange(o.value)}
          className={cx('px-3 font-medium whitespace-nowrap transition-colors disabled:opacity-40', small ? 'min-h-9 text-sm' : 'min-h-11', wrap ? 'rounded border' : 'grow border-r border-line last:border-r-0',
            o.value === value ? 'border-brand bg-brand text-white' : cx('bg-white hover:text-brand', wrap && 'border-rule'))}>
          {o.label}
        </button>
      ))}
    </div>
  )
}

// ---------------------------------------------------------------- over the page

interface SheetProps { title: ReactNode; onClose: () => void; children: ReactNode; foot?: ReactNode; side?: boolean; wide?: boolean }
/** From the side on a computer, from below on a phone. The browser keeps the focus inside and closes it on Escape. */
export function Sheet({ title, onClose, children, foot, side = true, wide }: SheetProps) {
  const box = useRef<HTMLDialogElement>(null)
  useEffect(() => {
    const dialog = box.current!
    dialog.showModal()
    const page = document.documentElement
    const before = page.style.overflow
    page.style.overflow = 'hidden'
    return () => { page.style.overflow = before; dialog.close() }
  }, [])
  return createPortal(
    <dialog ref={box} onCancel={(e) => { e.preventDefault(); onClose() }} onMouseDown={(e) => { if (e.target === e.currentTarget) onClose() }}
      className={cx('fixed inset-0 h-dvh w-screen bg-transparent p-0 open:flex max-desk:items-end', side ? 'justify-end' : 'items-center justify-center')}>
      <div className={cx('panel flex w-full flex-col bg-ground text-ink max-desk:max-h-[94dvh]', side ? 'side desk:h-dvh' : 'desk:max-h-[90dvh]', wide ? 'desk:w-[760px]' : side ? 'desk:w-[480px]' : 'desk:w-[440px]')}>
        <header className="flex items-center gap-3 border-b border-rule bg-white py-2 pr-2 pl-5">
          <h2 className="grow text-lg">{title}</h2>
          <Button look="quiet" icon={X} onClick={onClose} aria-label={tr('বন্ধ করুন', 'Close')} />
        </header>
        <div className="scroll-thin grow overflow-y-auto overscroll-contain px-5 py-4">{children}</div>
        {foot && <footer className="flex flex-wrap gap-2 border-t border-rule bg-white px-5 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">{foot}</footer>}
      </div>
    </dialog>, document.body)
}

/** Asks before something that cannot be taken back, with a reason when one is needed. */
export function Ask({ title, text, yes, danger, reason, onYes, onClose, children }: { title: string; text?: ReactNode; yes: string; danger?: boolean; reason?: string; onYes: (reason: string) => Promise<unknown>; onClose: () => void; children?: ReactNode }) {
  const [why, setWhy] = useState('')
  const [busy, work] = useWork()
  return (
    <Sheet title={title} side={false} onClose={onClose} foot={<>
      <Button look={danger ? 'danger' : 'main'} busy={busy} disabled={!!reason && why.trim().length < 3} className="grow" onClick={() => work(async () => { await onYes(why.trim()); onClose() })}>{yes}</Button>
      <Button onClick={onClose}>{tr('ফিরে যান', 'Go back')}</Button>
    </>}>
      <div className="space-y-4">
        {text && <p>{text}</p>}
        {children}
        {reason && <Field label={reason}><Input value={why} maxLength={190} onChange={(e) => setWhy(e.target.value)} autoFocus /></Field>}
      </div>
    </Sheet>
  )
}

type Say = (text: string, look?: 'ok' | 'bad') => void
const Toasts = createContext<Say>(() => {})
export const useToast = () => useContext(Toasts)
export function ToastProvider({ children }: { children: ReactNode }) {
  const [now, setNow] = useState<{ id: number; text: string; look: 'ok' | 'bad' } | null>(null)
  const box = useRef<HTMLDivElement>(null)
  const say = useCallback<Say>((text, look = 'ok') => setNow({ id: Date.now(), text, look }), [])
  useEffect(() => {
    if (!now) return
    // A popover stands above an open dialog, which a plain element cannot.
    try { box.current?.hidePopover(); box.current?.showPopover() } catch { /* an old browser shows it in the page */ }
    const timer = setTimeout(() => setNow(null), now.look === 'bad' ? 6500 : 3200)
    return () => clearTimeout(timer)
  }, [now])
  return (
    <Toasts value={say}>
      {children}
      <div ref={box} popover="manual" role="status" aria-live="polite" className="fixed inset-x-4 top-auto bottom-20 mx-auto w-fit max-w-md border-0 bg-transparent p-0 desk:bottom-6">
        {now && (
          <div className={cx('flex items-start gap-3 rounded border-l-4 bg-ink py-3 pr-2 pl-4 text-white', now.look === 'bad' ? 'border-bad' : 'border-ok')}>
            <span className="grow">{now.text}</span>
            <button type="button" onClick={() => setNow(null)} aria-label={tr('বন্ধ করুন', 'Close')} className="p-1"><X size={18} /></button>
          </div>
        )}
      </div>
    </Toasts>
  )
}

// ---------------------------------------------------------------- small things

export type Tone = 'ok' | 'run' | 'wait' | 'bad' | 'plain'
export const toneOf: Record<Status, Tone> = { requested: 'wait', confirmed: 'ok', serving: 'run', done: 'plain', cancelled: 'bad', no_show: 'bad' }
const TONES: Record<Tone, string> = { ok: 'bg-ok-wash text-ok', run: 'bg-run-wash text-run', wait: 'bg-wait-wash text-wait', bad: 'bg-bad-wash text-bad', plain: 'bg-[#efe9eb] text-soft' }
export const Tag = ({ tone, children }: { tone: Tone; children: ReactNode }) => (
  <span className={cx('inline-flex items-center gap-1.5 rounded px-2 py-0.5 text-xs font-semibold whitespace-nowrap before:size-1.5 before:shrink-0 before:bg-current', TONES[tone])}>{children}</span>
)
export const FileTag = ({ status }: { status: FileStatus }) => <Tag tone={({ quote: 'wait', booked: 'ok', done: 'plain', cancelled: 'bad' } as const)[status]}>{fileWord(status)}</Tag>
export const StatusTag = ({ status }: { status: Status }) => <Tag tone={toneOf[status]}>{statusWord(status)}</Tag>

export function Empty({ title, children }: { title: string; children?: ReactNode }) {
  return <div className="border-y border-line bg-white px-5 py-10 text-center"><p className="font-semibold">{title}</p>{children && <div className="mx-auto mt-1 max-w-md text-sm text-soft">{children}</div>}</div>
}
export function Loading() {
  return <div role="status" className="space-y-px" aria-label={tr('লোড হচ্ছে', 'Loading')}>{[0, 1, 2, 3].map((n) => <div key={n} className="h-14 animate-pulse bg-[#f1eaed]" style={{ animationDelay: `${n * 90}ms` }} />)}</div>
}
export function Failed({ error, again }: { error: unknown; again: () => void }) {
  return <div className="border-y border-line bg-white px-5 py-10 text-center"><p className="mb-3">{problem(error)}</p><Button onClick={again}>{tr('আবার চেষ্টা করুন', 'Try again')}</Button></div>
}
/** What a query is doing, or its data. */
export function Loaded<T>({ query, children }: { query: { data: T | undefined; error: unknown; refetch: () => unknown }; children: (data: T) => ReactNode }) {
  return query.data !== undefined ? children(query.data) : query.error ? <Failed error={query.error} again={() => query.refetch()} /> : <Loading />
}
export function Part({ title, extra, children }: { title: ReactNode; extra?: ReactNode; children: ReactNode }) {
  return <section className="mb-7"><div className="mb-2 flex min-h-9 items-end justify-between gap-3"><h2 className="text-lg">{title}</h2>{extra}</div>{children}</section>
}
/** Brings the open tab or menu entry into view. */
export const show = (tab: HTMLElement | null) => tab?.scrollIntoView({ block: 'nearest', inline: 'center' })
/** The parts of one page. The address keeps which one is open. */
export function Tabs<T extends string>({ value, onChange, tabs, label }: { value: T; onChange: (tab: T) => void; tabs: readonly (readonly [T, ReactNode])[]; label: string }) {
  return (
    <nav aria-label={label} className="flex gap-5 overflow-x-auto border-b border-line bg-white px-4 [scrollbar-width:none] desk:px-7">
      {tabs.map(([key, name]) => <button key={key} type="button" ref={value === key ? show : undefined} aria-current={value === key ? 'page' : undefined} onClick={() => onChange(key)} className={cx('min-h-12 shrink-0 border-b-2', value === key ? 'border-brand font-semibold text-brand' : 'border-transparent text-soft hover:text-ink')}>{name}</button>)}
    </nav>
  )
}
/** One step back and forth, for a month or a week. */
export const Stepper = ({ name, onStep, last }: { name: ReactNode; onStep: (by: -1 | 1) => void; last?: boolean }) => (
  <div className="flex items-center gap-1"><Button small look="quiet" icon={ChevronLeft} aria-label={tr('আগের', 'Previous')} onClick={() => onStep(-1)} /><p className="min-w-36 text-center font-semibold">{name}</p><Button small look="quiet" icon={ChevronRight} aria-label={tr('পরের', 'Next')} disabled={last} onClick={() => onStep(1)} /></div>
)
/** Pairs in ruled lines, like a page of an account book. */
export const Rows = ({ children, className }: { children: ReactNode; className?: string }) => <dl className={cx('divide-y divide-line border-y border-line bg-white', className)}>{children}</dl>
export const Row = ({ label, children, strong, tone }: { label: ReactNode; children: ReactNode; strong?: boolean; tone?: 'bad' | 'ok' }) => (
  <div className={cx('flex items-baseline justify-between gap-4 px-4 py-2', strong && 'text-lg font-semibold', tone === 'bad' && 'text-bad', tone === 'ok' && 'text-ok')}><dt className={cx(!strong && !tone && 'text-soft')}>{label}</dt><dd className="text-right font-medium">{children}</dd></div>
)
