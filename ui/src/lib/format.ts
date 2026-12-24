import { getLang, tr } from './i18n'
import type { Unit } from './types'

const BN = '০১২৩৪৫৬৭৮৯'

/** Digits in the language of the app. */
export const num = (value: string | number) => (getLang() === 'bn' ? String(value).replace(/\d/g, (d) => BN[+d]!) : String(value))
/** What somebody typed, with Latin digits. */
export const latin = (text: string) => text.replace(/[০-৯]/g, (d) => String(BN.indexOf(d)))

/** 1234567.5 taka as 12,34,567.50 */
export function grouped(poisha: number): string {
  const whole = String(Math.floor(Math.abs(poisha) / 100))
  const head = whole.slice(0, -3)
  const rest = Math.abs(poisha) % 100
  return (poisha < 0 ? '-' : '') + (head ? head.replace(/\B(?=(\d{2})+$)/g, ',') + ',' : '') + whole.slice(-3) + (rest ? '.' + String(rest).padStart(2, '0') : '')
}
export const taka = (poisha: number) => (poisha < 0 ? '−' : '') + '৳' + num(grouped(Math.abs(poisha)))

/** Text of a money field as poisha. Null when it is empty or no amount. */
export function poisha(text: string): number | null {
  const clean = latin(text).replace(/[,৳\s]/g, '')
  return /^\d{1,9}(\.\d{0,2})?$/.test(clean) ? Math.round(parseFloat(clean) * 100) : null
}
export const asInput = (amount: number | null) => (amount === null ? '' : num(amount % 100 ? (amount / 100).toFixed(2) : String(amount / 100)))
export function whole(text: string): number | null {
  const clean = latin(text).trim()
  return /^\d{1,9}$/.test(clean) ? parseInt(clean, 10) : null
}

/** Thousandths of a unit as people say it: 62500 of g is 62.5 grams. */
export const amount = (qty: number, unit: Unit) => `${qty < 0 ? '−' : ''}${num(Math.abs(qty) / 1000)}${unit === 'piece' ? tr('টি', ' pcs') : ' ' + unitWord(unit)}`
export const unitWord = (unit: Unit) => ({ piece: tr('টি', 'pcs'), g: tr('গ্রাম', 'g'), ml: tr('মি.লি.', 'ml') })[unit]
/** Text of a quantity as thousandths, or null. */
export function thousandths(text: string): number | null {
  const clean = latin(text).replace(/[,\s]/g, '')
  return /^\d{1,7}(\.\d{0,3})?$/.test(clean) ? Math.round(parseFloat(clean) * 1000) : null
}

// ---------------------------------------------------------------- time. The server speaks the local time of the salon: "2026-12-24T14:30".

const pad = (n: number) => String(n).padStart(2, '0')
/** Dhaka has no summer time, so its clock is always six hours ahead of UTC, wherever the device is. */
const dhaka = () => new Date(Date.now() + 6 * 3600_000)
export const now = () => dhaka().toISOString().slice(0, 16)
export const today = () => now().slice(0, 10)
export const minutesNow = () => minutesOf(now())
export const minutesOf = (time: string) => +time.slice(11, 13) * 60 + +time.slice(14, 16)
export const hhmm = (minutes: number) => `${pad(Math.floor(minutes / 60))}:${pad(minutes % 60)}`
export const at = (day: string, minutes: number) => (minutes >= 1440 ? `${addDays(day, 1)}T${hhmm(minutes - 1440)}` : `${day}T${hhmm(minutes)}`)
export const addDays = (day: string, n: number) => new Date(Date.parse(day + 'T00:00:00Z') + n * 86400_000).toISOString().slice(0, 10)
export const weekday = (day: string) => new Date(day + 'T00:00:00Z').getUTCDay()

const DAYS = [['রবি', 'Sun'], ['সোম', 'Mon'], ['মঙ্গল', 'Tue'], ['বুধ', 'Wed'], ['বৃহস্পতি', 'Thu'], ['শুক্র', 'Fri'], ['শনি', 'Sat']] as const
const MONTHS = [['জানুয়ারি', 'Jan'], ['ফেব্রুয়ারি', 'Feb'], ['মার্চ', 'Mar'], ['এপ্রিল', 'Apr'], ['মে', 'May'], ['জুন', 'Jun'], ['জুলাই', 'Jul'], ['আগস্ট', 'Aug'], ['সেপ্টেম্বর', 'Sep'], ['অক্টোবর', 'Oct'], ['নভেম্বর', 'Nov'], ['ডিসেম্বর', 'Dec']] as const
export const dayName = (n: number, long = true) => (getLang() === 'bn' ? DAYS[n]![0] + (long ? 'বার' : '') : DAYS[n]![1])
export const date = (day: string, year = false) => `${num(+day.slice(8, 10))} ${tr(...(MONTHS[+day.slice(5, 7) - 1] as [string, string]))}${year ? ' ' + num(day.slice(0, 4)) : ''}`
export const monthWord = (n: number) => tr(...(MONTHS[n - 1] as [string, string]))
/** "2026-12" as December 2026. */
export const monthName = (month: string) => `${tr(...(MONTHS[+month.slice(5, 7) - 1] as [string, string]))} ${num(month.slice(0, 4))}`
export const addMonths = (month: string, n: number) => { const all = +month.slice(0, 4) * 12 + +month.slice(5, 7) - 1 + n; return `${Math.floor(all / 12)}-${pad((all % 12) + 1)}` }
/** Hundredths of a percent, as people write it: 1250 is 12.5%. */
export const percent = (n: number) => `${num(n / 100)}%`
export function dayLabel(day: string) {
  const away = Math.round((Date.parse(day) - Date.parse(today())) / 86400_000)
  const near = away === 0 ? tr('আজ', 'Today') : away === 1 ? tr('আগামীকাল', 'Tomorrow') : away === -1 ? tr('গতকাল', 'Yesterday') : null
  return `${near ?? dayName(weekday(day))}, ${date(day, day.slice(0, 4) !== today().slice(0, 4))}`
}
export function clock(time: string | number): string {
  const minutes = (typeof time === 'number' ? time : minutesOf(time)) % 1440
  const h = Math.floor(minutes / 60)
  const text = `${h % 12 || 12}:${pad(minutes % 60)}`
  if (getLang() === 'en') return `${text} ${h < 12 ? 'AM' : 'PM'}`
  const part = h < 4 ? 'রাত' : h < 6 ? 'ভোর' : h < 12 ? 'সকাল' : h < 15 ? 'দুপুর' : h < 18 ? 'বিকাল' : h < 20 ? 'সন্ধ্যা' : 'রাত'
  return `${part} ${num(text)}`
}
/** Without the part of the day, for the board where the hour column already says it. */
export const shortClock = (time: string | number) => {
  const minutes = (typeof time === 'number' ? time : minutesOf(time)) % 1440
  return num(`${Math.floor(minutes / 60) % 12 || 12}:${pad(minutes % 60)}`)
}
export function minutes(n: number) {
  const [h, m] = [Math.floor(n / 60), n % 60]
  return [h ? tr(`${num(h)} ঘণ্টা`, `${h} h`) : '', m || !h ? tr(`${num(m)} মিনিট`, `${m} min`) : ''].filter(Boolean).join(' ')
}
export const phone = (n: string | null | undefined) => (n ? num(n.length === 11 ? `${n.slice(0, 5)}-${n.slice(5)}` : n) : '')
/** The number as the server keeps it, or null: 01XXXXXXXXX. */
export function cleanPhone(text: string): string | null {
  const digits = latin(text).replace(/\D/g, '').replace(/^(00)?88(?=01)/, '')
  return /^01[3-9]\d{8}$/.test(digits) ? digits : null
}
