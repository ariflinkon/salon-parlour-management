import type { Length, Level, Member, Method, OfferRule, Pass, Service, Settings, Wallet } from './types.ts'

/** The sums of a bill, as the server makes them. The server counts again; this is what the counter sees while typing, and offline. */

export interface Line {
  key: string
  service_id?: number
  product_id?: number
  name: string
  length: Length | ''
  qty: number
  /** Poisha. Null while the salon has no price for it. */
  price: number | null
  /** Typed by hand, so choosing another person does not change it. */
  own: boolean
  list: number | null
  staff: { member_id: number; share: number }[]
  /** Taken from a package that was paid before. */
  pass_item_id?: number
}
/** What is paid now and used later: no discount and no VAT counts for it. */
export interface Sold { key: string; kind: 'pass' | 'member' | 'gift'; plan_id?: number; name: string; price: number; to_name?: string; message?: string }
export interface Pay { key: string; method: Method; amount: number; trx: string; /** Of a gift card. */ code?: string; most?: number }

export const byLength = (s: Service) => s.price_by === 'length' || s.price_by === 'both'
export const byLevel = (s: Service) => s.price_by === 'level' || s.price_by === 'both'

export function priceOf(service: Service, length: Length | '' | null, level: Level | '' | null | undefined): number | null {
  if (service.price_by === 'one') return service.price
  const [l, v] = [byLength(service) ? (length ?? '') : '', byLevel(service) ? (level ?? '') : '']
  return service.prices.find((p) => p.length === l && p.level === v)?.price ?? service.price
}
export function range(service: Service): [number, number] | null {
  const all = (service.price_by === 'one' ? [service.price] : [service.price, ...service.prices.map((p) => p.price)]).filter((p): p is number => p !== null)
  return all.length ? [Math.min(...all), Math.max(...all)] : null
}

/** Equal parts of 100 %, in hundredths of a percent; the first carries what does not divide. */
export function equalShares(ids: number[]) {
  const each = Math.floor(10000 / (ids.length || 1))
  return ids.map((member_id, n) => ({ member_id, share: n === 0 ? 10000 - each * (ids.length - 1) : each }))
}

/** Shares an amount out by weight in whole poisha, as the server does: what rounding leaves goes to whoever lost most by it. */
export function split(amount: number, weights: number[]): number[] {
  const all = weights.reduce((a, b) => a + b, 0)
  if (all <= 0) return weights.map(() => 0)
  const parts = weights.map((w) => Math.floor((amount * w) / all))
  const rest = weights.map((w, n) => [(amount * w) % all, n] as const).sort((a, b) => b[0] - a[0] || a[1] - b[1])
  for (const [, n] of rest.slice(0, amount - parts.reduce((a, b) => a + b, 0))) parts[n]!++
  return parts
}
const part = (amount: number, of10000: number) => Math.floor((amount * of10000 + 5000) / 10000)

/** One use of a package is worth its share of what is left of it, so the last one takes what rounding left. */
export function passPrices(lines: Line[], passes: Pass[]): Line[] {
  const left = new Map(passes.flatMap((p) => p.items.map((i) => [i.id, { qty: i.left, worth: i.worth }])))
  return lines.map((l) => {
    const one = l.pass_item_id ? left.get(l.pass_item_id) : undefined
    if (!one || one.qty < 1) return l.pass_item_id ? { ...l, pass_item_id: undefined } : l
    const price = one.qty > 1 ? Math.floor(one.worth / one.qty) : one.worth
    one.qty--
    one.worth -= price
    return { ...l, price, list: price }
  })
}

export interface Rule { kind: 'member' | 'offer' | 'points'; name: string; amount: number; parts: number[] }
interface Whole { lines: Line[]; sold?: Sold[]; travel?: number; /** Given by hand, in poisha or in percent of what is left after the rules. */ off?: { taka?: number; percent?: number }; member?: Wallet['member']; offer?: OfferRule | null; points?: number; vat?: Settings['vat']; /** The prices were agreed on before, so the VAT is a part of them. */ settled?: boolean; tips?: number[]; payments?: Pay[] }

/** A whole bill. The way to a customer is on it too, but no discount ever counts for it. */
export function sums({ lines, sold = [], travel = 0, off = {}, member, offer, points = 0, vat, settled, tips = [], payments = [] }: Whole) {
  const gross = lines.map((l) => (l.price ?? 0) * l.qty)
  let open = lines.map((l, n) => (l.pass_item_id ? 0 : gross[n]!))
  const each = (part: (l: Line, amount: number) => number) => lines.map((l, n) => part(l, open[n]!))
  const total = (parts: number[]) => parts.reduce((a, b) => a + b, 0)
  // A membership or one offer, whichever takes off more.
  const all: Rule[] = []
  if (member) { const parts = each((l, a) => (l.service_id || member.products_too ? part(a, member.discount) : 0)); all.push({ kind: 'member', name: member.name, amount: total(parts), parts }) }
  if (offer) {
    const fits = each((l, a) => (offer.service_ids === null || (l.service_id && offer.service_ids.includes(l.service_id)) ? a : 0))
    const parts = offer.percent ? fits.map((a) => part(a, offer.percent!)) : split(Math.min(offer.amount ?? 0, total(fits)), fits)
    all.push({ kind: 'offer', name: offer.name, amount: total(parts), parts })
  }
  const rules = all.sort((a, b) => b.amount - a.amount).slice(0, 1).filter((r) => r.amount > 0)
  if (rules[0]) open = open.map((a, n) => a - rules[0]!.parts[n]!)
  const most = Math.floor(total(open) / 100)                    // so many points could be used
  const used = Math.min(points, most)
  if (used > 0) { const parts = split(used * 100, open); rules.push({ kind: 'points', name: '', amount: used * 100, parts }); open = open.map((a, n) => a - parts[n]!) }
  const base = total(open)
  const byHand = off.taka ?? Math.round((base * Math.min(100, off.percent ?? 0)) / 100)
  const hand = split(Math.min(byHand, base), open)
  open = open.map((a, n) => a - hand[n]!)

  const rate = vat?.on ? vat.rate : 0
  let [tax, added] = [0, 0]
  for (const [net, inside] of [...lines.map((l, n) => (l.pass_item_id ? [gross[n]!, true] : [open[n]!, false]) as [number, boolean]), [travel, false] as [number, boolean]]) {
    const within = inside || settled || !!vat?.inside
    const one = within ? net - Math.floor((net * 10000 + Math.floor((10000 + rate) / 2)) / (10000 + rate)) : part(net, rate)
    tax += one
    if (!within) added += one
  }
  const subtotal = total(gross) + travel + sold.reduce((n, s) => n + s.price, 0)
  const discount = rules.reduce((n, r) => n + r.amount, 0) + byHand
  const [sum, tip, paid] = [Math.max(0, subtotal - discount) + added, total(tips), payments.reduce((n, p) => n + p.amount, 0)]
  const covered = lines.reduce((n, l, i) => n + (l.pass_item_id ? gross[i]! : 0), 0)
  return { subtotal, rules, base, byHand, discount, vat: tax, added, total: sum, tip, covered, payable: sum + tip - covered, paid, due: sum + tip - covered - paid, points: used, most }
}

/** Whether an offer counts now. "time" is the local time of the salon. */
export function offerFits(o: OfferRule & { is_active?: boolean }, total: number, who: { birthday: boolean; new: boolean }, time: string): boolean {
  const [day, minute] = [time.slice(0, 10), +time.slice(11, 13) * 60 + +time.slice(14, 16)]
  return o.is_active !== false && (!o.from_day || day >= o.from_day.slice(0, 10)) && (!o.to_day || day <= o.to_day.slice(0, 10)) && (!o.weekdays || o.weekdays.includes(new Date(day + 'T00:00:00Z').getUTCDay()))
    && (o.from_min === null || minute >= o.from_min) && (o.to_min === null || minute < o.to_min) && total >= o.min_total && (o.who === 'all' || who[o.who])
}

/** How much is given away against the price list, in hundredths of a percent. Selling below the list counts too. */
export function givenAway(lines: Line[], discount: number, travel = { list: 0, price: 0 }): number {
  const list = lines.reduce((n, l) => n + (l.list ?? l.price ?? 0) * l.qty, travel.list)
  const under = lines.reduce((n, l) => n + Math.max(0, (l.list ?? l.price ?? 0) - (l.price ?? 0)) * l.qty, Math.max(0, travel.list - travel.price))
  return list ? ((under + discount) * 10000) / list : 0
}

export const levelOf = (members: Member[], id: number | null | undefined) => members.find((m) => m.id === id)?.level
