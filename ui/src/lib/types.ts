export type Role = 'owner' | 'manager' | 'reception' | 'staff'
export type Status = 'requested' | 'confirmed' | 'serving' | 'done' | 'cancelled' | 'no_show'
export type Length = 'short' | 'medium' | 'long' | 'extra'
export type Level = 'junior' | 'senior' | 'expert'
export type Method = 'cash' | 'bkash' | 'nagad' | 'rocket' | 'card' | 'bank' | 'advance'
export type Gender = 'female' | 'male'
export type Hours = ({ from: number; to: number } | null)[]

export interface Brand {
  name: string
  name_en: string
  pictures: Record<'light' | 'dark' | 'icon' | 'favicon' | 'mail', string | null>
  colours: Record<'main' | 'accent' | 'deep' | 'ground' | 'ink', string>
}
export interface Member {
  id: number
  name: string
  role: Role
  gender: Gender | null
  level: Level
  takes_bookings: boolean
  is_active: boolean
  hours: Hours | null
  sort: number
  service_ids: number[]
  phone?: string | null
  has_pin?: boolean
}
export interface Category { id: number; name: string; name_en: string | null; sort: number }
export interface Service {
  id: number
  category_id: number
  name: string
  name_en: string | null
  work_min: number
  wait_min: number
  finish_min: number
  place: 'chair' | 'room' | 'none'
  price: number | null
  price_by: 'one' | 'length' | 'level' | 'both'
  is_online: boolean
  is_active: boolean
  sort: number
  prices: { length: string; level: string; price: number }[]
}
export interface Place { id: number; name: string; kind: 'chair' | 'room'; is_active: boolean; sort: number }
export type Unit = 'piece' | 'g' | 'ml'
/** Quantities are thousandths of a unit. The stock here is what can be sold: whole packs that are still good. */
export interface Product { id: number; name: string; barcode: string | null; price: number; is_active: boolean; purpose: 'sale' | 'work' | 'both'; unit: Unit; pack: number; stock: number; expired: boolean }
export interface Use { product_id: number; name: string; unit: Unit; planned: number; used: number; reason: string | null; by_recipe: boolean; cost?: number }
export interface Settings {
  overuse: number
  expiry_days: number
  receipt_size: '58' | '80' | 'a4'
  receipt_note: string | null
  discount_limit: { reception: number; manager: number }
  online: boolean
  online_prices: boolean
  online_staff: boolean
  online_days: number
  online_notice: number
  online_note: string | null
  deposit: number
  wallets: { bkash: string | null; nagad: string | null; qr: string | null }
  step: number
  bridal_per_day: number | null
  bridal_advance: number
  quote_days: number
  bridal_terms: Terms
  bridal_checks: string[]
  home_kit: string[]
  home_contact: { name: string | null; phone: string | null }
  commission_on: 'net' | 'gross'
  clock: 'counter' | 'any' | 'off'
  manager_pay: boolean
}
export interface Terms { cancel: string; change: string; refund: string }
/** Where the salon goes to: what the way costs and how long it takes. */
export interface AreaRow { id: number; name: string; charge: number; travel_min: number; is_active: boolean }
export type EventKind = 'trial' | 'mehedi' | 'holud' | 'akd' | 'wedding' | 'reception' | 'other'
export interface Package { id: number; name: string; note: string | null; is_active: boolean; items: { event: EventKind; service_id: number; for_whom: string | null; price: number }[] }
export interface Boot {
  me: { id: number; name: string; role: Role; by_pin: boolean; /** Whether they settle the wages of others. */ pays: boolean }
  brand: Brand
  salon: { name: string; kind: string; phone: string | null; address: string | null; logo: string | null; demo: boolean }
  running: boolean
  branch: { id: number; name: string; hours: Hours; closed_dates: string[] }
  members: Member[]
  // Only for the counter: owner, manager, reception.
  settings: Settings
  /** Services that wait for a product of which only expired stock is left, with its name. */
  stopped: Record<number, string>
  /** What somebody should look at: things not brought back, stock and papers. */
  alerts: { rentals: number; stock?: number; papers?: number }
  slug: string
  share: boolean
  texts: Record<ShareEvent, string>
  categories: Category[]
  services: Service[]
  places: Place[]
  products: Product[]
  /** Whether the package has bridal and home service, and whether there are files from before. */
  bridal: boolean
  bridal_files: boolean
  areas: AreaRow[]
  packages: Package[]
  auto?: ('sms' | 'whatsapp')[]
  tv_key: string
  package?: { name: string | null; trial: boolean; status: string | null; ends_at: number | null; url: string } | null
}
export type ShareEvent = 'confirm' | 'reminder' | 'receipt' | 'due' | 'quote' | 'instalment' | 'rate' | 'rental'
export interface Customer {
  id: number
  name: string
  phone: string | null
  gender: Gender | null
  note: string | null
  is_blocked: boolean
  visits?: number
  last_visit?: string | null
}
export interface BookingItem {
  id: number
  service_id: number
  name: string
  member_id: number | null
  place_id: number | null
  length: Length | '' | null
  starts_at: string
  work_min: number
  wait_min: number
  finish_min: number
  price: number | null
}
export interface Deposit { id: number; method: Method; trx: string; amount: number; status: 'waiting' | 'verified' | 'refused' }
export interface Booking {
  id: number
  uuid: string
  code: string
  source: 'counter' | 'online' | 'walkin' | 'bridal'
  status: Status
  day: string
  starts_at: string
  ends_at: string
  want_gender: Gender | null
  note: string | null
  cancel_reason: string | null
  series: boolean
  reminded_at: string | null
  version: number
  customer: Customer | null
  items: BookingItem[]
  deposits: Deposit[]
  visit: Visit | null
  event: { file_id: number; kind: EventKind } | null
  /** What a bride agreed to pay for this event. */
  agreed?: { gross: number; discount: number; charge: number; total: number } | null
  bill_id?: number | null
  advance?: number
  no_shows?: number
}
export interface Visit { id: number; area_id: number | null; area: string | null; address: string; contact: string | null; travel_min: number; charge: number; kit: { text: string; done: boolean }[]; checks: { member_id: number; kind: 'arrived' | 'back'; at: string }[] }

export type FileStatus = 'quote' | 'booked' | 'done' | 'cancelled'
export interface FileHead {
  id: number
  number: number
  code: string
  status: FileStatus
  customer: Customer
  accepted: { name: string; how: 'online' | 'counter'; at: string; current: boolean } | null
  money: { total: number; held: number; paid: number; remaining: number; over: number }
  valid_until: string | null
  events: { id: number; kind: EventKind; starts_at: string; at_home: boolean }[]
}
export interface EventItem { id: number; service_id: number; name: string; for_whom: string | null; price: number; minutes: number; member_id: number | null; starts_at: string | null; ends_at: string | null; fixed: boolean }
export interface EventDay {
  id: number
  kind: EventKind
  starts_at: string
  ready_at: string | null
  at_home: boolean
  area_id: number | null
  address: string | null
  charge: number
  note: string | null
  booking_id: number | null
  booking_status: Status | null
  closed: boolean
  visit: Visit | null
  sum: { gross: number; discount: number; charge: number; total: number; due: number; bill_id: number | null }
  items: EventItem[]
}
export interface BridalFile extends FileHead {
  version: number
  package_id: number | null
  discount: number
  terms: Terms
  note: string | null
  cancel_reason: string | null
  created_at: string
  days: EventDay[]
  dues: { day: string; amount: number }[]
  checks: { id: number; text: string; member_id: number | null; done_at: string | null }[]
  photos: { uuid: string; note: string | null }[]
  payments: { id: number; kind: string; method: Method; amount: number; trx: string | null; day: string }[]
  bills: { id: number; number: number; status: 'issued' | 'void'; total: number }[]
}
export interface Block { id: number; member_id: number | null; place_id: number | null; starts_at: string; ends_at: string; reason: string | null }
export interface Span { from: number; to: number }
/** away: who is on leave or absent; duty: shifts that were set for this very day, null for a day off. */
export interface Day { day: string; open: Span | null; bookings: Booking[]; blocks: Block[]; away?: Record<number, 'leave' | 'absent'>; duty?: Record<number, Span | null> }

export type LeaveKind = 'casual' | 'sick' | 'festival' | 'other'
export interface LeaveRow { id: number; kind: LeaveKind; is_paid: boolean; status: 'asked' | 'approved' | 'refused'; reason: string | null; from_day: string; to_day: string }
/** The parts of a pay slip, in poisha. */
export interface PayParts { salary: number; absent: number; overtime: number; commission: number; target: number; tips: number; board: number; bonus: number; extra: number; cut: number; advance: number; carried: number; net: number }
export interface PayFacts { days: number; employed: number; worked: number; half: number; absent: number; leave: number; unpaid: number; unmarked: number; undecided: number; overtime_min: number; overtime_rate: number; salary: number; commission_now: number; commission_before: number; sales?: number }
export interface StaffPay { id: number; kind: 'advance' | 'tips' | 'salary'; method: Method; amount: number; trx: string | null; note: string | null; undoes: number | null; day: string; undone?: boolean }
export interface PaySlip extends PayParts { id: number; number: number; month: string; facts: PayFacts; made_at: string; due: number; payments: StaffPay[] }
export interface Token {
  id: number
  uuid: string
  number: number
  name: string | null
  customer: Customer | null
  services: { id: number; length: Length | '' }[]
  member_id: number | null
  want_gender: Gender | null
  status: 'waiting' | 'serving' | 'done' | 'left'
  wait: number | null
  full?: boolean
  created_at: string
  called_at: string | null
  booking_id: number | null
  served_by?: number[]
  bill_id?: number | null
}
export interface BillHead {
  id: number
  uuid: string
  bridal_file_id?: number | null
  number: number
  status: 'issued' | 'void'
  issued_at: string
  customer: Customer | null
  subtotal: number
  discount: number
  tips: number
  total: number
  paid: number
  refunded: number
  due: number
  was_offline: boolean
}
export interface BillLine { id: number; service_id?: number | null; uses?: Use[]; kind: 'service' | 'product' | 'travel' | 'fee' | 'rental'; name: string; qty: number; unit_price: number; discount: number; total: number; refunded: number; staff: { member_id: number; name: string; share: number }[]; redos?: { day: string; by: string; reason: string }[] }
export interface Bill extends BillHead {
  booking_id: number | null
  discount_reason: string | null
  void_reason: string | null
  voided_at: string | null
  made_by: string | null
  can_rate?: boolean
  rating?: { at: string; source: 'online' | 'counter'; comment: string | null; stars: Record<number, number> } | null
  items: BillLine[]
  tip_lines: { member_id: number; name: string; amount: number }[]
  payments: { id: number; kind: 'bill' | 'due' | 'tip' | 'refund' | 'void' | 'advance'; method: Method; amount: number; trx: string | null; at: string }[]
  advance: number
}
