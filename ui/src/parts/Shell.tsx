import { useQuery } from '@tanstack/react-query'
import { Armchair, BadgePercent, BellRing, Building2, Calculator, CalendarCheck, ChartColumnStacked, ChartNoAxesCombined, Images, NotebookPen, ShieldAlert, Smartphone, UserRoundCheck, CalendarDays, CalendarPlus, ChevronLeft, ChevronRight, ClipboardList, CloudOff, Clock3, Crown, FolderCheck, Gem, HandCoins, House, Inbox, ListChecks, Languages, LogOut, Menu, MonitorSmartphone, Package, Plus, ReceiptText, Scissors, Settings, Star, UserRoundPlus, UsersRound, Wallet, WalletCards, IdCard, type LucideIcon } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { NavLink, useLocation, useNavigate } from 'react-router'
import { BASE, get, keys, post } from '../lib/api'
import { isBoss, isDesk, isOwner, paysStaff, useBoot, useOnline, useWaiting } from '../lib/boot'
import { num } from '../lib/format'
import { getLang, setLang, tr } from '../lib/i18n'
import { forget } from '../lib/offline'
import { forgetPush, push } from '../lib/push'
import type { Boot, Booking } from '../lib/types'
import { roleWord } from '../lib/words'
import { useEnter } from './branch'
import { Logo } from './Mark'
import { Button, cx, Sheet, show, useWork } from './ui'

interface Page { to: string; icon: LucideIcon; name: string; badge?: number }
const KEY = 'salon_sidebar'

export const useRequests = (on: boolean) => useQuery({ queryKey: ['requests'], queryFn: () => get<{ bookings: Booking[] }>('requests'), refetchInterval: 30_000, enabled: on })

function pages(boot: Boot, requests: number): Page[][] {
  const mine: Page = { to: '/my', icon: Wallet, name: tr('আমার হিসাব ও ছুটি', 'My pay and leave') }
  if (!isDesk(boot)) return [[{ to: '/', icon: CalendarDays, name: tr('আমার কাজ', 'My work') }, mine]]
  return [
    [
      { to: '/', icon: CalendarDays, name: tr('বুকিং বোর্ড', 'Booking board') },
      { to: '/queue', icon: ClipboardList, name: tr('ওয়াক-ইন ও টোকেন', 'Walk-ins') },
      { to: '/requests', icon: Inbox, name: tr('অনলাইন অনুরোধ', 'Online requests'), badge: requests },
      { to: '/reminders', icon: BellRing, name: tr('আজ মনে করিয়ে দিন', 'Remind today') },
      { to: '/waitlist', icon: Clock3, name: tr('অপেক্ষমাণ তালিকা', 'Waitlist') },
      ...(boot.bridal || boot.bridal_files ? [{ to: '/bridal', icon: Gem, name: tr('ব্রাইডাল', 'Bridal') }, { to: '/visits', icon: House, name: tr('হোম সার্ভিস', 'Home service') }] : []),
    ],
    [
      { to: '/bills', icon: ReceiptText, name: tr('বিল ও বকেয়া', 'Bills and dues') },
      { to: '/day', icon: WalletCards, name: tr('দিনের হিসাব', 'Day sheet') },
      { to: '/cash', icon: Calculator, name: tr('ক্যাশ মেলানো', 'Cash count') },
      ...(isBoss(boot) ? [{ to: '/expenses', icon: NotebookPen, name: tr('খরচ ও চেক', 'Expenses, cheques'), badge: boot.alerts.cheques }] : []),
      ...(paysStaff(boot) ? [{ to: '/profit', icon: ChartNoAxesCombined, name: tr('লাভের হিসাব', 'Profit') }] : []),
    ],
    [
      { to: '/customers', icon: UsersRound, name: tr('কাস্টমার', 'Customers') },
      { to: '/comeback', icon: UserRoundCheck, name: tr('আবার ডাকুন', 'Ask them back') },
      ...(isBoss(boot) ? [{ to: '/club', icon: BadgePercent, name: tr('প্যাকেজ ও অফার', 'Packages and offers') }] : []),
      { to: '/gallery', icon: Images, name: tr('প্রচারের গ্যালারি', 'Promotion gallery') },
      { to: '/rentals', icon: Crown, name: tr('গয়না ও ড্রেস ভাড়া', 'Rentals'), badge: boot.alerts.rentals },
    ],
    [
      ...(boot.helps?.includes('forecast') ? [{ to: '/forecast', icon: ChartColumnStacked, name: tr('ব্যস্ত দিনের পূর্বাভাস', 'Busy days ahead') }] : []),
      ...(isBoss(boot) ? [{ to: '/duty', icon: CalendarCheck, name: tr('হাজিরা ও ছুটি', 'Attendance and leave') }] : []),
      ...(paysStaff(boot) ? [{ to: '/pay', icon: HandCoins, name: tr('বেতন ও কমিশন', 'Wages and commission') }] : []),
      ...(isBoss(boot) ? [{ to: '/quality', icon: Star, name: tr('কাজের মান', 'Quality of work') }] : []),
      ...(isOwner(boot) ? [] : [mine]),
    ],
    isBoss(boot) ? [
      { to: '/stock', icon: Package, name: tr('স্টক ও পণ্য', 'Stock and products'), badge: boot.alerts.stock },
      { to: '/papers', icon: FolderCheck, name: tr('কাগজপত্র ও পরিদর্শন', 'Papers and inspection'), badge: boot.alerts.papers },
    ] : [],
    isBoss(boot) ? [
      { to: '/services', icon: Scissors, name: tr('সার্ভিস ও দাম', 'Services and prices') },
      { to: '/people', icon: IdCard, name: tr('কর্মচারী', 'Staff') },
      { to: '/places', icon: Armchair, name: tr('চেয়ার ও রুম', 'Chairs and rooms') },
      ...(boot.bridal ? [{ to: '/bridal-setup', icon: ListChecks, name: tr('ব্রাইডাল ও হোম সেটআপ', 'Bridal and home setup') }] : []),
      ...(isOwner(boot) ? [{ to: '/branches', icon: Building2, name: tr('শাখা ও বদলি', 'Branches') }, { to: '/notices', icon: ShieldAlert, name: tr('সতর্কতা', 'Notices'), badge: boot.alerts.notices }, { to: '/settings', icon: Settings, name: tr('সেটিংস', 'Settings') }] : []),
    ] : [],
  ]
}
/** The owner goes from one branch to another here; for everybody else there is only their own. */
function BranchPick() {
  const boot = useBoot()
  const [busy, enter] = useEnter()
  const open = boot.branches.filter((b) => b.is_active)
  if (open.length < 2) return null
  return (
    <div className="relative mx-5 my-1"><Building2 size={17} aria-hidden className="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2" />
      <select aria-label={tr('কোন শাখা দেখছেন', 'Which branch')} disabled={busy} value={boot.branch.id} onChange={(e) => { const b = open.find((x) => x.id === +e.target.value); if (b) void enter(b) }} className="min-h-10 w-full rounded border border-white/35 bg-brand pr-2 pl-8 text-white">{open.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</select></div>
  )
}
export const quickActions = (boot: Boot) => [
  { to: '/bookings/new', icon: CalendarPlus, name: tr('নতুন বুকিং', 'New booking') },
  { to: '/queue?new=1', icon: UserRoundPlus, name: tr('ওয়াক-ইন', 'Walk-in') },
  { to: '/bills/new', icon: ReceiptText, name: tr('বিল করুন', 'Make a bill') },
  ...(boot.bridal ? [{ to: '/bridal/new', icon: Gem, name: tr('ব্রাইডাল বুকিং', 'Bridal booking') }] : []),
  { to: '/day', icon: WalletCards, name: tr('দিনের হিসাব', 'Day sheet') },
]

export function useLeave() {
  const waiting = useWaiting()
  const [ask, setAsk] = useState(false)
  const [busy, work] = useWork()
  const go = () => work(async () => {
    const { next } = await post<{ next: string | null }>('leave', { push: await push.address().catch(() => null) })
    await forget()
    if (!__APP__) return location.assign(next ?? (BASE || '/'))
    forgetPush()
    await keys.keep('login', null)
    const app = await import('../lib/app')
    await app.setLock(null)
    // The browser of the phone is still signed in to the account, and whoever has the phone could walk in again.
    if (next) await app.signOutThere(next).catch(() => {})
    location.assign('/')
  })
  return { busy, leave: () => (waiting.length ? setAsk(true) : void go()), dialog: ask && (
    <Sheet side={false} title={tr('সিঙ্ক বাকি আছে', 'Not everything is sent')} onClose={() => setAsk(false)} foot={<><Button look="danger" busy={busy} onClick={go}>{tr('তবু বের হন', 'Sign out anyway')}</Button><Button onClick={() => setAsk(false)}>{tr('ফিরে যান', 'Go back')}</Button></>}>
      <p>{tr(`${num(waiting.length)}টি কাজ এখনো সার্ভারে যায়নি। এগুলো এই ডিভাইসে থাকবে এবং এই পার্লারের কেউ আবার ঢুকলে নিজে থেকেই যাবে।`, `${waiting.length} entries have not reached the server. They stay on this device and are sent when somebody of this salon signs in again.`)}</p>
    </Sheet>
  ) }
}

export function Shell({ children }: { children: ReactNode }) {
  const boot = useBoot()
  const desk = isDesk(boot)
  const [small, setSmall] = useState(() => localStorage.getItem(KEY) === 'small')
  const [more, setMore] = useState(false)
  const [quick, setQuick] = useState(false)
  const requests = useRequests(desk).data?.bookings.length ?? 0
  const groups = pages(boot, requests).filter((g) => g.length)
  const { leave, busy, dialog } = useLeave()
  const { pathname } = useLocation()
  const navigate = useNavigate()
  useEffect(() => { setMore(false); setQuick(false) }, [pathname])
  const toggle = () => setSmall((was) => { localStorage.setItem(KEY, was ? 'wide' : 'small'); return !was })

  const item = ({ to, icon: Icon, name, badge }: Page, folded: boolean) => (
    <NavLink key={to} to={to} end={to === '/'} ref={!folded && pathname === to ? show : undefined} title={folded ? name : undefined} aria-label={folded ? name : undefined}
      className={({ isActive }) => cx('relative flex min-h-10 items-center gap-3 text-[15.5px] text-white/85 transition-colors hover:bg-white/10 hover:text-white', folded ? 'justify-center' : 'pr-3 pl-5', isActive && 'bg-white/14 font-semibold text-white before:absolute before:inset-y-0 before:left-0 before:w-1 before:bg-accent')}>
      <Icon size={20} strokeWidth={1.8} aria-hidden className="shrink-0" />
      {!folded && <span className="grow leading-tight">{name}</span>}
      {!!badge && <span className={cx('min-w-5 rounded bg-accent px-1 text-center text-xs font-bold text-white', folded && 'absolute top-0.5 right-2')}>{num(badge)}</span>}
    </NavLink>
  )
  const foot = (folded: boolean) => (
    <div className={cx('border-t border-white/15 py-2 text-[15.5px] text-white/85', folded && 'text-center')}>
      {!folded && <p className="px-5 py-1 leading-tight"><span className="block font-semibold text-white">{boot.me.name}</span><span className="text-xs text-white/70">{roleWord(boot.me.role)} · {boot.salon.name}</span></p>}
      {!folded && <BranchPick />}
      {item({ to: '/device', icon: Smartphone, name: tr('এই ডিভাইস', 'This device') }, folded)}
      {[{ icon: Languages, name: getLang() === 'bn' ? 'English' : 'বাংলা', go: () => setLang(getLang() === 'bn' ? 'en' : 'bn') }, { icon: LogOut, name: tr('বের হন', 'Sign out'), go: leave }].map(({ icon: Icon, name, go }) => (
        <button key={name} type="button" onClick={go} disabled={busy} title={folded ? name : undefined} aria-label={name} className={cx('flex min-h-10 w-full items-center gap-3 hover:bg-white/10 hover:text-white', folded ? 'justify-center' : 'px-5')}>
          <Icon size={20} strokeWidth={1.8} aria-hidden />{!folded && name}
        </button>
      ))}
    </div>
  )
  // The owner looks after the money, the counter after the queue.
  const tab = (to: string, name: string) => ({ ...groups.flat().find((p) => p.to === to)!, name })
  const tabs = !desk ? null : isOwner(boot) ? [tab('/', tr('বোর্ড', 'Board')), tab('/day', tr('হিসাব', 'Accounts')), null, tab('/notices', tr('সতর্কতা', 'Notices'))] : [tab('/', tr('বোর্ড', 'Board')), tab('/queue', tr('ওয়াক-ইন', 'Walk-ins')), null, tab('/bills', tr('বিল', 'Bills'))]

  return (
    <div className="flex min-h-dvh pt-[env(safe-area-inset-top)]">
      {/* Behind the clock and the battery of a phone. */}
      <div aria-hidden className="fixed inset-x-0 top-0 z-40 h-[env(safe-area-inset-top)] bg-brand" />
      <aside className={cx('sticky top-0 z-30 hidden h-dvh shrink-0 bg-brand transition-[width] duration-150 desk:block', small ? 'w-16' : 'w-60')}>
        <div className="flex h-full flex-col">
          <div className={cx('flex h-16 shrink-0 items-center text-white', small ? 'justify-center' : 'px-5')}><Logo dark short={small} /></div>
          <nav aria-label={tr('মেনু', 'Menu')} className="grow overflow-y-auto pb-3 [scrollbar-width:none]">
            {groups.map((group, n) => <div key={n} className={cx(n > 0 && 'mt-2 border-t border-white/15 pt-2')}>{group.map((p) => item(p, small))}</div>)}
          </nav>
          {foot(small)}
        </div>
        <button type="button" onClick={toggle} aria-expanded={!small} aria-label={small ? tr('মেনু বড় করুন', 'Widen the menu') : tr('মেনু ছোট করুন', 'Narrow the menu')}
          className="absolute top-1/2 right-0 flex h-12 w-6 translate-x-1/2 -translate-y-1/2 items-center justify-center rounded border border-rule bg-white text-brand hover:border-brand">
          {small ? <ChevronRight size={18} aria-hidden /> : <ChevronLeft size={18} aria-hidden />}
        </button>
      </aside>

      <div className={cx('min-w-0 grow', 'max-desk:pb-[calc(4.25rem+env(safe-area-inset-bottom))]')}>
        {!boot.running && (
          <div className="flex flex-wrap items-center gap-x-4 gap-y-1 bg-wait-wash px-5 py-2 text-sm text-wait">
            <span className="font-medium">{tr('প্যাকেজের মেয়াদ শেষ। আগের সব তথ্য দেখা যাবে, নতুন কাজ যোগ করা যাবে না।', 'The package has ended. Everything can be seen, nothing new can be added.')}</span>
            {!__APP__ && boot.package?.url && <a href={boot.package.url} className="font-semibold underline">{tr('নবায়ন করুন', 'Renew')}</a>}
          </div>
        )}
        {boot.salon.demo && <div className="bg-wash px-5 py-1.5 text-xs text-brand">{tr('এটি ডেমো। এখানকার নাম, নম্বর ও হিসাব সবই বানানো।', 'This is a demo. All names, numbers and accounts here are made up.')}</div>}
        {children}
      </div>

      {tabs && (
        <nav aria-label={tr('মেনু', 'Menu')} className="fixed inset-x-0 bottom-0 z-30 grid grid-cols-5 border-t border-rule bg-white pb-[env(safe-area-inset-bottom)] desk:hidden">
          {tabs.map((p) => p === null
            ? <button key="quick" type="button" onClick={() => setQuick(true)} className="flex min-h-16 flex-col items-center justify-center gap-0.5 bg-brand text-xs font-semibold text-white"><Plus size={24} aria-hidden />{tr('নতুন', 'New')}</button>
            : <NavLink key={p.to} to={p.to} end={p.to === '/'} className={({ isActive }) => cx('relative flex min-h-16 flex-col items-center justify-center gap-0.5 text-xs', isActive ? 'font-semibold text-brand' : 'text-soft')}><p.icon size={22} strokeWidth={1.8} aria-hidden /><span className="narrow">{p.name}</span>{!!p.badge && <span className="absolute top-1.5 right-[18%] min-w-5 rounded bg-accent px-1 text-center text-xs leading-5 font-bold text-white">{num(p.badge)}</span>}</NavLink>)}
          <button type="button" onClick={() => setMore(true)} className="relative flex min-h-16 flex-col items-center justify-center gap-0.5 text-xs text-soft"><Menu size={22} strokeWidth={1.8} aria-hidden />{tr('আরও', 'More')}{requests > 0 && <span className="absolute top-2 right-[24%] size-2.5 bg-accent" />}</button>
        </nav>
      )}
      {!desk && (
        <nav aria-label={tr('মেনু', 'Menu')} className="fixed inset-x-0 bottom-0 z-30 grid grid-cols-3 border-t border-rule bg-white pb-[env(safe-area-inset-bottom)] desk:hidden">
          {groups[0]!.map((p) => <NavLink key={p.to} to={p.to} end className={({ isActive }) => cx('flex min-h-16 flex-col items-center justify-center gap-0.5 text-xs', isActive ? 'font-semibold text-brand' : 'text-soft')}><p.icon size={22} strokeWidth={1.8} aria-hidden /><span className="narrow">{p.to === '/' ? tr('আমার কাজ', 'My work') : tr('আমার হিসাব', 'My pay')}</span></NavLink>)}
          <NavLink to="/device" className={({ isActive }) => cx('flex min-h-16 flex-col items-center justify-center gap-0.5 text-xs', isActive ? 'font-semibold text-brand' : 'text-soft')}><Smartphone size={22} strokeWidth={1.8} aria-hidden />{tr('এই ডিভাইস', 'This device')}</NavLink>
        </nav>
      )}

      {quick && (
        <Sheet title={tr('কুইক অ্যাকশন', 'Quick actions')} onClose={() => setQuick(false)}>
          <div className="divide-y divide-line border-y border-line bg-white">
            {quickActions(boot).map((a) => <button key={a.to} type="button" onClick={() => { setQuick(false); navigate(a.to) }} className="flex min-h-14 w-full items-center gap-4 px-4 text-left font-semibold"><a.icon size={22} className="text-accent" aria-hidden />{a.name}</button>)}
          </div>
        </Sheet>
      )}
      {more && (
        <Sheet title={<Logo />} onClose={() => setMore(false)}>
          <div className="-mx-5 -my-4 min-h-full bg-brand pt-2 text-white">
            {groups.map((group, n) => <div key={n} className={cx(n > 0 && 'mt-2 border-t border-white/15 pt-2')}>{group.map((p) => item(p, false))}</div>)}
            <div className="mt-2">{foot(false)}</div>
          </div>
        </Sheet>
      )}
      {dialog}
    </div>
  )
}

/** The bar above every page: where one is, the quick actions, and whether everything has reached the server. */
export function Bar({ title, children, back }: { title: ReactNode; children?: ReactNode; back?: string }) {
  const boot = useBoot()
  const online = useOnline()
  const waiting = useWaiting()
  const navigate = useNavigate()
  const bad = waiting.filter((w) => w.problem).length
  return (
    <header className="sticky top-[env(safe-area-inset-top)] z-20 flex min-h-16 flex-wrap items-center gap-x-3 gap-y-2 border-b border-rule bg-ground/97 px-4 py-2 desk:px-7">
      {back && <Button look="quiet" small icon={ChevronLeft} aria-label={tr('ফিরে যান', 'Go back')} onClick={() => (history.state?.idx > 0 ? navigate(-1) : navigate(back))} className="-ml-2" />}
      <h1 className="mr-auto text-xl">{title}</h1>
      {(!online || waiting.length > 0) && (
        <button type="button" onClick={() => navigate('/outbox')} className={cx('flex min-h-9 items-center gap-2 rounded px-3 text-sm font-semibold', bad ? 'bg-bad-wash text-bad' : 'bg-wait-wash text-wait')}>
          {online ? <MonitorSmartphone size={17} aria-hidden /> : <CloudOff size={17} aria-hidden />}
          {!online ? tr('অফলাইন', 'Offline') : tr('পাঠানো বাকি', 'To send')}{waiting.length > 0 && ` (${num(waiting.length)})`}
        </button>
      )}
      {children}
      {isDesk(boot) && (
        <div className="hidden items-center gap-2 border-l border-rule pl-3 xl:flex">
          {quickActions(boot).map((a, n) => <Button key={a.to} small look={n === 0 ? 'main' : 'line'} icon={a.icon} onClick={() => navigate(a.to)}>{a.name}</Button>)}
        </div>
      )}
      {isDesk(boot) && <QuickMenu />}
    </header>
  )
}
function QuickMenu() {
  const boot = useBoot()
  const [open, setOpen] = useState(false)
  const navigate = useNavigate()
  return (
    <div className="relative hidden desk:block xl:hidden" onBlur={(e) => { if (!e.currentTarget.contains(e.relatedTarget)) setOpen(false) }}>
      <Button small look="main" icon={Plus} aria-expanded={open} onClick={() => setOpen(!open)}>{tr('কুইক অ্যাকশন', 'Quick actions')}</Button>
      {open && <div className="absolute top-full right-0 z-40 mt-1 w-56 divide-y divide-line rounded border border-rule bg-white">
        {quickActions(boot).map((a) => <button key={a.to} type="button" onClick={() => { setOpen(false); navigate(a.to) }} className="flex min-h-11 w-full items-center gap-3 px-3 text-left font-medium hover:bg-wash hover:text-brand"><a.icon size={18} className="text-accent" aria-hidden />{a.name}</button>)}
      </div>}
    </div>
  )
}
export const Body = ({ children, wide }: { children: ReactNode; wide?: boolean }) => <main className={cx('px-4 py-5 desk:px-7', !wide && 'max-w-[1120px]')}>{children}</main>
