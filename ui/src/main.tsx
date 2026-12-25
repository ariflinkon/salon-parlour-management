import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { lazy, StrictMode, Suspense, useEffect } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router'
import './index.css'
import { ApiError, BASE, keys, PATH, whenSignedOut } from './lib/api'
import { BootProvider, isBoss, isDesk, isOwner, paysStaff, Sync, useBootQuery, useLang } from './lib/boot'
import { forget } from './lib/offline'
import type { Boot } from './lib/types'
import Board from './pages/Board'
import BookingForm from './pages/BookingForm'
import BillNew from './pages/BillNew'
import { Bills, BillView, OutboxBill } from './pages/Bills'
import { Customers } from './pages/Customers'
import DayPage from './pages/DayPage'
import Door, { Join } from './pages/Door'
import { Outbox, Reminders, Requests, Waitlist } from './pages/Lists'
import MyDay from './pages/MyDay'
import Queue from './pages/Queue'
import { BrandContext, useBrand, useBrandColours } from './parts/brand'
import { Shell } from './parts/Shell'
import { Failed, Loading, ToastProvider } from './parts/ui'

// Customers load only their own pages, and the counter does not wait for the pages of the owner.
const BookPage = lazy(() => import('./public/BookPage'))
const AskPage = lazy(() => import('./public/BookPage').then((m) => ({ default: m.AskPage })))
const Tv = lazy(() => import('./public/Tv'))
const Services = lazy(() => import('./pages/Setup').then((m) => ({ default: m.Services })))
const People = lazy(() => import('./pages/Setup').then((m) => ({ default: m.People })))
const Places = lazy(() => import('./pages/Setup').then((m) => ({ default: m.Places })))
const StockPage = lazy(() => import('./pages/Stock'))
const GoodPage = lazy(() => import('./pages/Stock').then((m) => ({ default: m.GoodPage })))
const PurchaseNew = lazy(() => import('./pages/Buy').then((m) => ({ default: m.PurchaseNew })))
const PurchaseView = lazy(() => import('./pages/Buy').then((m) => ({ default: m.PurchaseView })))
const SupplierPage = lazy(() => import('./pages/Buy').then((m) => ({ default: m.SupplierPage })))
const Rentals = lazy(() => import('./pages/Rentals'))
const RentalView = lazy(() => import('./pages/Rentals').then((m) => ({ default: m.RentalView })))
const Papers = lazy(() => import('./pages/Papers'))
const InspectionPage = lazy(() => import('./pages/Papers').then((m) => ({ default: m.InspectionPage })))
const QuotePage = lazy(() => import('./public/QuotePage'))
const BridalList = lazy(() => import('./pages/Bridal').then((m) => ({ default: m.BridalList })))
const BridalView = lazy(() => import('./pages/Bridal').then((m) => ({ default: m.BridalView })))
const BridalForm = lazy(() => import('./pages/BridalForm'))
const BridalSetup = lazy(() => import('./pages/BridalSetup'))
const Visits = lazy(() => import('./pages/Visits'))
const DutyPage = lazy(() => import('./pages/Duty'))
const PayList = lazy(() => import('./pages/Pay').then((m) => ({ default: m.PayList })))
const PayMember = lazy(() => import('./pages/Pay').then((m) => ({ default: m.PayMember })))
const QualityPage = lazy(() => import('./pages/Quality'))
const MyPay = lazy(() => import('./pages/MyPay'))
const RatePage = lazy(() => import('./public/RatePage'))
const CustomerPage = lazy(() => import('./pages/Customer'))
const Gallery = lazy(() => import('./pages/Customer').then((m) => ({ default: m.Gallery })))
const Comeback = lazy(() => import('./pages/Comeback'))
const Club = lazy(() => import('./pages/Club'))
const Cash = lazy(() => import('./pages/Cash'))
const Expenses = lazy(() => import('./pages/Expenses'))
const Forecast = lazy(() => import('./pages/Forecast'))
const Profit = lazy(() => import('./pages/Profit'))
const Branches = lazy(() => import('./pages/Branches'))
const Notices = lazy(() => import('./pages/Notices'))
const DevicePage = lazy(() => import('./pages/Device'))
// Only in the phone app: the lock, the back button and what a notification opens.
const PhoneGate = __APP__ ? lazy(() => import('./parts/PhoneGate')) : null
const SettingsPage = lazy(() => import('./pages/SettingsPage'))

// "always": without internet a question is asked too, and answered from what was kept.
const client = new QueryClient({ defaultOptions: { queries: { networkMode: 'always', retry: 1, staleTime: 5_000 }, mutations: { networkMode: 'always' } } })

function Salon() {
  const boot = useBootQuery()
  useEffect(() => whenSignedOut((path) => { void forget(); if (__APP__) void keys.keep('login', null); client.removeQueries({ predicate: (q) => q.queryKey[0] !== 'boot' && q.queryKey[0] !== 'door' })
    // The question of the start itself already leads to the door; asking it again would go round for ever.
    if (path !== 'boot') void client.resetQueries({ queryKey: ['boot'] }) }), [])
  if (boot.error instanceof ApiError && boot.error.status === 401) return <Door />
  if (!boot.data) return boot.error ? <Failed error={boot.error} again={() => boot.refetch()} /> : <Loading />
  return <Inside boot={boot.data} />
}
function Inside({ boot }: { boot: Boot }) {
  useBrandColours(boot.brand)
  return (
    <BootProvider value={boot}>
      <BrandContext value={boot.brand}>
        <Title />
        <Sync boot={boot}>
          <Shell>
            <Suspense fallback={<Loading />}>
              {isDesk(boot) ? (
                <Routes>
                  <Route index element={<Board />} />
                  <Route path="bookings/new" element={<BookingForm />} />
                  <Route path="bookings/:id/edit" element={<BookingForm />} />
                  <Route path="queue" element={<Queue />} />
                  <Route path="requests" element={<Requests />} />
                  <Route path="reminders" element={<Reminders />} />
                  <Route path="waitlist" element={<Waitlist />} />
                  <Route path="outbox" element={<Outbox />} />
                  <Route path="outbox/:id" element={<OutboxBill />} />
                  <Route path="bills" element={<Bills />} />
                  <Route path="bills/new" element={<BillNew />} />
                  <Route path="bills/:id" element={<BillView />} />
                  <Route path="day" element={<DayPage />} />
                  <Route path="customers" element={<Customers />} />
                  <Route path="customers/:id" element={<CustomerPage />} />
                  <Route path="comeback" element={<Comeback />} />
                  <Route path="gallery" element={<Gallery />} />
                  <Route path="cash" element={<Cash />} />
                  <Route path="rentals" element={<Rentals />} />
                  <Route path="rentals/:id" element={<RentalView />} />
                  {(boot.bridal || boot.bridal_files) && <><Route path="bridal" element={<BridalList />} /><Route path="bridal/new" element={<BridalForm />} /><Route path="bridal/:id" element={<BridalView />} /><Route path="bridal/:id/edit" element={<BridalForm />} /><Route path="visits" element={<Visits />} /></>}
                  {isBoss(boot) && boot.bridal && <Route path="bridal-setup" element={<BridalSetup />} />}
                  {isBoss(boot) && <><Route path="services" element={<Services />} /><Route path="people" element={<People />} /><Route path="places" element={<Places />} /></>}
                  {isBoss(boot) && <><Route path="stock" element={<StockPage />} /><Route path="stock/:id" element={<GoodPage />} /><Route path="purchases/new" element={<PurchaseNew />} /><Route path="purchases/:id" element={<PurchaseView />} /><Route path="suppliers/:id" element={<SupplierPage />} /><Route path="papers" element={<Papers />} /><Route path="inspection" element={<InspectionPage />} /></>}
                  {isBoss(boot) && <><Route path="duty" element={<DutyPage />} /><Route path="quality" element={<QualityPage />} /></>}
                  {paysStaff(boot) && <><Route path="pay" element={<PayList />} /><Route path="pay/:id" element={<PayMember />} /><Route path="profit" element={<Profit />} /></>}
                  {boot.helps?.includes('forecast') && <Route path="forecast" element={<Forecast />} />}
                  {isBoss(boot) && <><Route path="club" element={<Club />} /><Route path="expenses" element={<Expenses />} /></>}
                  <Route path="device" element={<DevicePage />} />
                  {!isOwner(boot) && <Route path="my" element={<MyPay />} />}
                  {isOwner(boot) && <><Route path="settings" element={<SettingsPage />} /><Route path="branches" element={<Branches />} /><Route path="notices" element={<Notices />} /></>}
                  <Route path="*" element={<Navigate to="/" replace />} />
                </Routes>
              ) : <Routes><Route index element={<MyDay />} /><Route path="my" element={<MyPay />} /><Route path="device" element={<DevicePage />} /><Route path="*" element={<Navigate to="/" replace />} /></Routes>}
            </Suspense>
          </Shell>
        </Sync>
      </BrandContext>
    </BootProvider>
  )
}
function Title() {
  const { title } = useBrand()
  useEffect(() => { document.title = title }, [title])
  return null
}

function App() {
  const lang = useLang()
  useEffect(() => { document.documentElement.lang = lang }, [lang])
  return (
    // A new language draws everything anew: the words are chosen while drawing.
    <ToastProvider key={lang}>
      <Suspense>{PhoneGate && <PhoneGate />}</Suspense>
      <Suspense fallback={<Loading />}>
        <Routes>
          <Route path="b/:slug" element={<BookPage />} />
          <Route path="b/:slug/:code" element={<AskPage />} />
          <Route path="q/:code" element={<QuotePage />} />
          <Route path="r/:code" element={<RatePage />} />
          <Route path="tv/:key" element={<Tv />} />
          <Route path="join/:code" element={<Join />} />
          <Route path="*" element={<Salon />} />
        </Routes>
      </Suspense>
    </ToastProvider>
  )
}

// The service worker answers for /salon/ and not for /salon, so the first page keeps its slash and opens without internet too.
if (PATH && location.pathname === PATH) history.replaceState(null, '', `${PATH}/${location.search}`)

if (__APP__) await (await import('./lib/app')).start()

createRoot(document.getElementById('root')!).render(<StrictMode><QueryClientProvider client={client}><BrowserRouter basename={`${PATH}/`}><App /></BrowserRouter></QueryClientProvider></StrictMode>)

if (!__APP__ && 'serviceWorker' in navigator && import.meta.env.PROD) void navigator.serviceWorker.register(`${BASE}/sw.js`).catch(() => {})
