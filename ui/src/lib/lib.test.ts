import { describe, expect, it } from 'vitest'
import { at, cleanPhone, clock, grouped, poisha } from './format.ts'
import { equalShares, givenAway, priceOf, sums, type Line } from './money.ts'
import type { Service } from './types.ts'

const line = (price: number, qty = 1, list = price): Line => ({ key: 'a', name: 'x', length: '', qty, price, own: false, list, staff: [] })

describe('money', () => {
  it('reads what people type', () => {
    expect([poisha('১,২৫০'), poisha('৳ 99.5'), poisha('0'), poisha(''), poisha('abc'), poisha('1.234')]).toEqual([125000, 9950, 0, null, null, null])
    expect([grouped(123456750), grouped(99900), grouped(-150000)]).toEqual(['12,34,567.50', '999', '-1,500'])
  })
  it('adds up a bill', () => {
    const got = sums([line(200000), line(30000, 2)], 26000, [10000], [{ key: '1', method: 'cash', amount: 200000, trx: '' }])
    expect(got).toEqual({ subtotal: 260000, total: 234000, tip: 10000, payable: 244000, paid: 200000, due: 44000 })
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
