import type { Length, Level, Member, Method, Service } from './types.ts'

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
}
export interface Pay { key: string; method: Method; amount: number; trx: string }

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

/** The way to a customer is on the bill too, but no discount ever counts for it. */
export function sums(lines: Line[], discount: number, tips: number[], payments: Pay[], travel = 0) {
  const subtotal = lines.reduce((n, l) => n + (l.price ?? 0) * l.qty, travel)
  const total = Math.max(0, subtotal - discount)
  const tip = tips.reduce((a, b) => a + b, 0)
  const paid = payments.reduce((n, p) => n + p.amount, 0)
  return { subtotal, total, tip, payable: total + tip, paid, due: total + tip - paid }
}

/** How much is given away against the price list, in hundredths of a percent. Selling below the list counts too. */
export function givenAway(lines: Line[], discount: number, travel = { list: 0, price: 0 }): number {
  const list = lines.reduce((n, l) => n + (l.list ?? l.price ?? 0) * l.qty, travel.list)
  const under = lines.reduce((n, l) => n + Math.max(0, (l.list ?? l.price ?? 0) - (l.price ?? 0)) * l.qty, Math.max(0, travel.list - travel.price))
  return list ? ((under + discount) * 10000) / list : 0
}

export const levelOf = (members: Member[], id: number | null | undefined) => members.find((m) => m.id === id)?.level
