import { tr } from './i18n'
import type { Length, Level, Method, Role, Status } from './types'

export const LENGTHS: Length[] = ['short', 'medium', 'long', 'extra']
export const LEVELS: Level[] = ['junior', 'senior', 'expert']
export const METHODS: Exclude<Method, 'advance'>[] = ['cash', 'bkash', 'nagad', 'rocket', 'card', 'bank']

export const statusWord = (s: Status) => ({
  requested: tr('অনুরোধ', 'Request'), confirmed: tr('নিশ্চিত', 'Confirmed'), serving: tr('চলছে', 'In progress'), done: tr('শেষ', 'Done'), cancelled: tr('বাতিল', 'Cancelled'), no_show: tr('আসেননি', 'No-show'),
})[s]
export const lengthWord = (l: Length) => ({ short: tr('ছোট চুল', 'Short hair'), medium: tr('মাঝারি চুল', 'Medium hair'), long: tr('লম্বা চুল', 'Long hair'), extra: tr('অতিরিক্ত লম্বা', 'Extra long') })[l]
export const levelWord = (l: Level) => ({ junior: tr('জুনিয়র', 'Junior'), senior: tr('সিনিয়র', 'Senior'), expert: tr('এক্সপার্ট', 'Expert') })[l]
export const roleWord = (r: Role) => ({ owner: tr('মালিক', 'Owner'), manager: tr('ম্যানেজার', 'Manager'), reception: tr('রিসেপশন', 'Reception'), staff: tr('স্টাফ', 'Staff') })[r]
export const methodWord = (m: Method) => ({ cash: tr('ক্যাশ', 'Cash'), bkash: tr('বিকাশ', 'bKash'), nagad: tr('নগদ (Nagad)', 'Nagad'), rocket: tr('রকেট', 'Rocket'), card: tr('কার্ড', 'Card'), bank: tr('ব্যাংক / বাংলা QR', 'Bank / Bangla QR'), advance: tr('অগ্রিম থেকে', 'From advance') })[m]
