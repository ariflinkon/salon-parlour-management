import { clock, date, dayName } from './format'
import { tr } from './i18n'
import type { OfferRule } from './types'

/** When an offer runs, in words. */
export const whenText = (o: Pick<OfferRule, 'from_day' | 'to_day' | 'weekdays' | 'from_min' | 'to_min'>) => [
  o.from_day && o.to_day ? tr(`${date(o.from_day)} থেকে ${date(o.to_day)}`, `${date(o.from_day)} to ${date(o.to_day)}`) : o.to_day ? tr(`${date(o.to_day)} পর্যন্ত`, `until ${date(o.to_day)}`) : o.from_day && tr(`${date(o.from_day)} থেকে`, `from ${date(o.from_day)}`),
  o.weekdays && o.weekdays.map((d) => dayName(d, false)).join(', '), (o.from_min !== null || o.to_min !== null) && tr(`${clock(o.from_min ?? 0)} থেকে ${clock(o.to_min ?? 1439)}`, `${clock(o.from_min ?? 0)} to ${clock(o.to_min ?? 1439)}`),
].filter(Boolean).join(', ')
