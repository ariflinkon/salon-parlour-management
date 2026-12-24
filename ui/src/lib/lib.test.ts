import { describe, expect, it } from 'vitest'
import { at, cleanPhone, clock, grouped, poisha } from './format.ts'
import { equalShares, givenAway, offerFits, passPrices, priceOf, split, sums, type Line } from './money.ts'
import { raster } from './roll.ts'
import type { OfferRule, Pass, Service } from './types.ts'

const line = (price: number, qty = 1, list = price): Line => ({ key: 'a', name: 'x', length: '', qty, price, own: false, list, staff: [] })

describe('money', () => {
  it('reads what people type', () => {
    expect([poisha('১,২৫০'), poisha('৳ 99.5'), poisha('0'), poisha(''), poisha('abc'), poisha('1.234')]).toEqual([125000, 9950, 0, null, null, null])
    expect([grouped(123456750), grouped(99900), grouped(-150000)]).toEqual(['12,34,567.50', '999', '-1,500'])
  })
  it('adds up a bill', () => {
    const got = sums({ lines: [line(200000), line(30000, 2)], off: { taka: 26000 }, tips: [10000], payments: [{ key: '1', method: 'cash', amount: 200000, trx: '' }] })
    expect(got).toMatchObject({ subtotal: 260000, discount: 26000, total: 234000, tip: 10000, payable: 244000, paid: 200000, due: 44000, vat: 0 })
  })
  it('takes the better of a membership and an offer, then points, then what was given by hand', () => {
    const [cut, serum] = [{ ...line(100000), service_id: 1 }, { ...line(50000), product_id: 9 }]
    const offer: OfferRule = { name: 'o', percent: 2000, amount: null, min_total: 0, service_ids: [1], who: 'all', from_day: null, to_day: null, weekdays: null, from_min: null, to_min: null }
    const got = sums({ lines: [cut, serum], member: { name: 'm', discount: 1000, products_too: false, ends_on: '' }, offer, points: 50, off: { percent: 10 } })
    expect(got.rules.map((r) => [r.kind, r.amount])).toEqual([['offer', 20000], ['points', 5000]])
    expect([got.byHand, got.total, got.most]).toEqual([12500, 112500, 1300])
    // Points never take off more than the bill.
    expect(sums({ lines: [line(12050)], points: 500 })).toMatchObject({ points: 120, total: 50 })
  })
  it('takes a package for work that was paid before, and the rest of the rounding at the end', () => {
    const pass = { items: [{ id: 5, left: 3, worth: 100000 }] } as Pass
    const used = (n: number): Line => ({ ...line(150000), key: String(n), service_id: 1, pass_item_id: 5 })
    const lines = passPrices([used(1), used(2), used(3), used(4)], [pass])
    expect(lines.map((l) => [l.price, l.pass_item_id])).toEqual([[33333, 5], [33333, 5], [33334, 5], [150000, undefined]])
    expect(sums({ lines: lines.slice(0, 1), sold: [{ key: 'g', kind: 'gift', name: 'g', price: 200000 }] })).toMatchObject({ covered: 33333, payable: 200000, total: 233333 })
  })
  it('puts the VAT on top or inside', () => {
    const vat = { on: true, rate: 1500, inside: false, bin: null }
    expect(sums({ lines: [line(100000)], off: { taka: 10000 }, travel: 20000, vat })).toMatchObject({ vat: 16500, added: 16500, total: 126500 })
    expect(sums({ lines: [line(115000)], vat: { ...vat, inside: true } })).toMatchObject({ vat: 15000, added: 0, total: 115000 })
    expect(split(100, [1, 1, 1])).toEqual([34, 33, 33])
  })
  it('knows when an offer counts', () => {
    const off: OfferRule = { name: 'o', percent: 1000, amount: null, min_total: 50000, service_ids: null, who: 'new', from_day: null, to_day: '2026-12-31', weekdays: [4], from_min: 600, to_min: 900 }
    const fits = (time: string, total = 50000, isNew = true) => offerFits(off, total, { birthday: false, new: isNew }, time)
    expect([fits('2026-12-24T14:59'), fits('2026-12-24T15:00'), fits('2026-12-25T14:00'), fits('2027-01-07T14:00'), fits('2026-12-24T14:00', 49900), fits('2026-12-24T14:00', 50000, false)]).toEqual([true, false, false, false, false, false])
  })
  it('counts a lower price as a discount', () => {
    expect(givenAway([line(100000)], 10000)).toBe(1000)
    expect(givenAway([line(80000, 1, 100000)], 0)).toBe(2000)
    expect(givenAway([line(120000, 1, 100000)], 0)).toBe(0)
  })
  it('shares out exactly 100 %', () => {
    for (const n of [1, 2, 3, 7]) expect(equalShares([...Array(n).keys()]).reduce((a, s) => a + s.share, 0)).toBe(10000)
  })
  it('finds the price by hair and person', () => {
    const s = { price_by: 'both', price: 500, prices: [{ length: 'long', level: 'expert', price: 900 }] } as Service
    expect([priceOf(s, 'long', 'expert'), priceOf(s, 'short', 'expert'), priceOf({ ...s, price_by: 'one' }, 'long', 'expert')]).toEqual([900, 500, 500])
  })
})
describe('people and time', () => {
  it('knows a mobile number', () => {
    expect([cleanPhone('+880 1712-345678'), cleanPhone('০১৭১২৩৪৫৬৭৮'), cleanPhone('0171234567'), cleanPhone('02345678901')]).toEqual(['01712345678', '01712345678', null, null])
  })
  it('says the time as people do', () => {
    expect([clock('2026-12-24T14:30'), clock('2026-12-24T09:05'), clock(0)]).toEqual(['দুপুর ২:৩০', 'সকাল ৯:০৫', 'রাত ১২:০০'])
    expect(at('2026-12-31', 1450)).toBe('2027-01-01T00:10')
  })
})

describe('the small printer', () => {
  it('gets the receipt as dots, in strips, with its size before each', () => {
    const [wide, high] = [16, 3]
    const pixels = new Uint8ClampedArray(wide * high * 4).fill(255)
    pixels.set([0, 0, 0], 0)                                                  // the first dot of the first row
    pixels.set([0, 0, 0], (2 * wide + 15) * 4)                                // the last of the last
    expect([...raster(pixels, wide, high, 2)]).toEqual([0x1b, 0x40, 0x1d, 0x76, 0x30, 0, 2, 0, 2, 0, 0x80, 0, 0, 0, 0x1d, 0x76, 0x30, 0, 2, 0, 1, 0, 0, 1, 0x1b, 0x64, 4, 0x1d, 0x56, 0x42, 0])
  })
})
