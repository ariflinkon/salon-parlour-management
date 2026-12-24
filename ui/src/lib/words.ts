import { tr } from './i18n'
import type { EventKind, FileStatus, LeaveKind, Length, Level, Method, Role, Status } from './types'

export const LENGTHS: Length[] = ['short', 'medium', 'long', 'extra']
export const LEVELS: Level[] = ['junior', 'senior', 'expert']
export const METHODS: Exclude<Method, 'advance' | 'gift' | 'pass'>[] = ['cash', 'bkash', 'nagad', 'rocket', 'card', 'bank']

export const statusWord = (s: Status) => ({
  requested: tr('অনুরোধ', 'Request'), confirmed: tr('নিশ্চিত', 'Confirmed'), serving: tr('চলছে', 'In progress'), done: tr('শেষ', 'Done'), cancelled: tr('বাতিল', 'Cancelled'), no_show: tr('আসেননি', 'No-show'),
})[s]
export const EVENTS: EventKind[] = ['trial', 'mehedi', 'holud', 'akd', 'wedding', 'reception', 'other']
/** The days that count for the limit of brides a day, as on the server. */
export const BIG: EventKind[] = ['holud', 'akd', 'wedding', 'reception']
export const eventWord = (e: EventKind) => ({ trial: tr('ট্রায়াল', 'Trial'), mehedi: tr('মেহেদি', 'Mehedi'), holud: tr('হলুদ', 'Holud'), akd: tr('আকদ', 'Akd'), wedding: tr('বিয়ে', 'Wedding'), reception: tr('বউভাত', 'Reception'), other: tr('অন্য অনুষ্ঠান', 'Other event') })[e]
export const fileWord = (s: FileStatus) => ({ quote: tr('কোটেশন', 'Quotation'), booked: tr('বুক করা', 'Booked'), done: tr('শেষ', 'Done'), cancelled: tr('বাতিল', 'Cancelled') })[s]
export const lengthWord = (l: Length) => ({ short: tr('ছোট চুল', 'Short hair'), medium: tr('মাঝারি চুল', 'Medium hair'), long: tr('লম্বা চুল', 'Long hair'), extra: tr('অতিরিক্ত লম্বা', 'Extra long') })[l]
export const levelWord = (l: Level) => ({ junior: tr('জুনিয়র', 'Junior'), senior: tr('সিনিয়র', 'Senior'), expert: tr('এক্সপার্ট', 'Expert') })[l]
export const roleWord = (r: Role) => ({ owner: tr('মালিক', 'Owner'), manager: tr('ম্যানেজার', 'Manager'), reception: tr('রিসেপশন', 'Reception'), staff: tr('স্টাফ', 'Staff') })[r]
export const leaveWord = (k: LeaveKind) => ({ casual: tr('সাধারণ ছুটি', 'Casual leave'), sick: tr('অসুস্থতার ছুটি', 'Sick leave'), festival: tr('উৎসবের ছুটি', 'Festival leave'), other: tr('অন্য ছুটি', 'Other leave') })[k]
export const testWord = (t: 'waiting' | 'ok' | 'reaction' | 'none') => ({ waiting: tr('প্যাচ টেস্টের ফল এখনো লেখা হয়নি', 'The patch test has no result yet'), ok: tr('প্যাচ টেস্টে সমস্যা হয়নি', 'The patch test was fine'), reaction: tr('প্যাচ টেস্টে রিঅ্যাকশন হয়েছিল', 'The patch test showed a reaction'), none: tr('এই কাজের আগে প্যাচ টেস্ট দরকার, এখনো করা হয়নি', 'This needs a patch test first, and none was made') })[t]
/** The parts of a pay slip in the order they are read, and whether they are taken off. */
export const PAY_PARTS = ['salary', 'absent', 'overtime', 'commission', 'target', 'tips', 'board', 'bonus', 'extra', 'cut', 'advance', 'carried'] as const
export const OFF: readonly string[] = ['absent', 'cut', 'advance']
export const payWord = (p: (typeof PAY_PARTS)[number]) => ({ salary: tr('বেতন', 'Salary'), absent: tr('অনুপস্থিতি', 'Days away'), overtime: tr('ওভারটাইম', 'Overtime'), commission: tr('কমিশন', 'Commission'), target: tr('টার্গেট বোনাস', 'Target bonus'), tips: tr('টিপস', 'Tips'), board: tr('থাকা-খাওয়া', 'Food and lodging'),
  bonus: tr('বোনাস', 'Bonus'), extra: tr('বাড়তি', 'Extra'), cut: tr('কাটা', 'Taken off'), advance: tr('অগ্রিম থেকে কাটা', 'Advance taken off'), carried: tr('পরের মাসে কাটা হবে', 'Carried to the next month') })[p]
export const methodWord = (m: Method) => ({ cash: tr('ক্যাশ', 'Cash'), bkash: tr('বিকাশ', 'bKash'), nagad: tr('নগদ (Nagad)', 'Nagad'), rocket: tr('রকেট', 'Rocket'), card: tr('কার্ড', 'Card'), bank: tr('ব্যাংক / বাংলা QR', 'Bank / Bangla QR'), advance: tr('অগ্রিম থেকে', 'From advance'), gift: tr('গিফট কার্ড', 'Gift card'), pass: tr('প্যাকেজ থেকে', 'From the package') })[m]
