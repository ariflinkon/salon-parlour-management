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
export interface Product { id: number; name: string; barcode: string | null; price: number; is_active: boolean; stock: number }
export interface Settings {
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
}
export interface Boot {
  me: { id: number; name: string; role: Role; by_pin: boolean }
  brand: Brand
  salon: { name: string; kind: string; phone: string | null; address: string | null; logo: string | null; demo: boolean }
  running: boolean
  branch: { id: number; name: string; hours: Hours; closed_dates: string[] }
  members: Member[]
  // Only for the counter: owner, manager, reception.
  settings: Settings
  slug: string
  share: boolean
  texts: Record<ShareEvent, string>
  categories: Category[]
  services: Service[]
  places: Place[]
  products: Product[]
  auto?: ('sms' | 'whatsapp')[]
  tv_key: string
  package?: { name: string | null; trial: boolean; status: string | null; ends_at: number | null; url: string } | null
}
export type ShareEvent = 'confirm' | 'reminder' | 'receipt' | 'due'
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
  source: 'counter' | 'online' | 'walkin'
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
  bill_id?: number | null
  advance?: number
  no_shows?: number
}
export interface Block { id: number; member_id: number | null; place_id: number | null; starts_at: string; ends_at: string; reason: string | null }
export interface Day { day: string; open: { from: number; to: number } | null; bookings: Booking[]; blocks: Block[] }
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
export interface BillLine { id: number; kind: 'service' | 'product'; name: string; qty: number; unit_price: number; discount: number; total: number; refunded: number; staff: { member_id: number; name: string; share: number }[] }
export interface Bill extends BillHead {
  booking_id: number | null
  discount_reason: string | null
  void_reason: string | null
  voided_at: string | null
  made_by: string | null
  items: BillLine[]
  tip_lines: { member_id: number; name: string; amount: number }[]
  payments: { id: number; kind: 'bill' | 'due' | 'tip' | 'refund' | 'void' | 'advance'; method: Method; amount: number; trx: string | null; at: string }[]
  advance: number
}
