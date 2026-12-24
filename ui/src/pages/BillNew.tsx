import { useQuery } from '@tanstack/react-query'
import { Plus, Trash2, UserPlus, X } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { get, uuid } from '../lib/api'
import { canDo, levelLimit, memberOf, serviceOf, useBoot, useRefresh, workers } from '../lib/boot'
import { clock, num, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { byLength, equalShares, givenAway, levelOf, priceOf, sums, type Line, type Pay } from '../lib/money'
import { kept, submit } from '../lib/offline'
import type { Bill, Booking, Customer, Length, Member, Method, Product, Service, Token } from '../lib/types'
import { LENGTHS, lengthWord, METHODS, methodWord } from '../lib/words'
import { NOBODY, personBody, personError, personOf, PersonPick, ServicePick, type Person } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Button, Choice, cx, Input, Loaded, Money, Part, Row, Rows, Select, useToast, useWork, Whole } from '../parts/ui'

export default function BillNew() {
  const [query] = useSearchParams()
  const [booking, token] = [query.get('booking'), query.get('token')]
  const from = useQuery({ queryKey: ['booking', booking], queryFn: () => get<{ booking: Booking }>(`bookings/${booking}`), enabled: !!booking, refetchOnWindowFocus: false, retry: false })
  const list = useQuery({ queryKey: ['tokens'], queryFn: () => kept('tokens', () => get<{ tokens: Token[] }>('tokens')), enabled: !!token, retry: false })
  if (booking) return <Loaded query={from}>{(d) => <Counter key={d.booking.id} booking={d.booking} />}</Loaded>
  if (token) return <Loaded query={list}>{(d) => <Counter key={token} token={d.tokens.find((t) => t.uuid === token)} />}</Loaded>
  return <Counter />
}

function Counter({ booking, token }: { booking?: Booking; token?: Token }) {
  const boot = useBoot()
  const navigate = useNavigate()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const serviceLine = (s: Service, length: Length | '', member: number | null, price?: number | null): Line => {
    const list = priceOf(s, length, levelOf(boot.members, member))
    return { key: uuid(), service_id: s.id, name: named(s), length, qty: 1, price: price ?? list, own: price != null && price !== list, list, staff: member ? [{ member_id: member, share: 10000 }] : [] }
  }
  // In a bridal file the services, prices and the discount are what the bride agreed to. Only more may be sold on top.
  const agreed = booking?.agreed ?? null
  const fixed = agreed ? booking!.items.length : 0
  const [travel, setTravel] = useState<number | null>(agreed ? agreed.charge : booking?.visit?.charge ?? 0)
  const wayList = agreed ? agreed.charge : booking?.visit?.charge ?? 0
  const [lines, setLines] = useState<Line[]>(() => ((agreed ? [...booking!.items].sort((a, b) => a.id - b.id) : booking?.items) ?? token?.services.map((s) => ({ service_id: s.id, length: s.length, member_id: token.member_id, price: null })) ?? [])
    .flatMap((i) => { const s = serviceOf(boot, i.service_id); return s ? [serviceLine(s, i.length || '', i.member_id, i.price)] : [] }))
  const [person, setPerson] = useState<Person>(() => (booking ? personOf(booking.customer) : token ? (token.customer ? personOf(token.customer) : { ...NOBODY, name: token.name ?? '' }) : NOBODY))
  const [off, setOff] = useState<{ kind: 'taka' | 'percent'; value: number | null; reason: string }>({ kind: 'taka', value: null, reason: '' })
  const [tips, setTips] = useState<Record<number, number | null>>({})
  const [pays, setPays] = useState<Pay[]>([{ key: 'first', method: 'cash', amount: 0, trx: '' }])
  const [touched, setTouched] = useState(false)
  const [later, setLater] = useState(false)

  const subtotal = lines.reduce((n, l) => n + (l.price ?? 0) * l.qty, 0)
  const discount = agreed ? agreed.discount : off.kind === 'taka' ? off.value ?? 0 : Math.round((subtotal * Math.min(100, off.value ?? 0)) / 100)
  const people = [...new Set(lines.flatMap((l) => l.staff.map((s) => s.member_id)))]
  const tipRows = people.map((id) => ({ member_id: id, amount: tips[id] ?? 0 })).filter((t) => t.amount > 0)
  const known = useQuery({ queryKey: ['customer', person.id], queryFn: () => get<{ customer: Customer & { advance: number; due: number } }>(`customers/${person.id}`), enabled: !!person.id, retry: false })
  const advance = (agreed ? null : known.data?.customer.advance) ?? booking?.advance ?? 0
  const all = sums(lines, discount, tipRows.map((t) => t.amount), pays, travel ?? 0)
  // One payment follows the total until somebody types an amount; what was paid in advance is used first.
  useEffect(() => {
    if (touched) return
    const use = Math.min(advance, all.total)
    setPays((old) => {
      const first = old.find((p) => p.method !== 'advance') ?? { key: 'first', method: 'cash' as Method, amount: 0, trx: '' }
      return [...(use ? [{ key: 'advance', method: 'advance' as Method, amount: use, trx: '' }] : []), { ...first, amount: later ? 0 : all.payable - use }]
    })
  }, [touched, all.payable, all.total, advance, later])

  const limit = levelLimit(boot)
  const given = agreed ? givenAway(lines.slice(fixed), 0) : givenAway(lines, discount, { list: wayList, price: travel ?? 0 })
  // More cash than the bill is change for the customer, not income.
  const cash = pays.filter((p) => p.method === 'cash').reduce((n, p) => n + p.amount, 0)
  const over = Math.max(0, all.paid - all.payable)
  const change = Math.min(over, cash)
  // What has expired is refused by the server too; here it is known also without internet.
  const stale = lines.flatMap((l) => { const p = boot.products.find((x) => x.id === l.product_id); return p?.expired && p.stock < l.qty * 1000 ? [p.stock > 0 ? tr(`"${p.name}" ভালো আছে ${num(Math.floor(p.stock / 1000))}টি, বাকির মেয়াদ শেষ`, `Only ${Math.floor(p.stock / 1000)} of "${p.name}" are good, the rest has expired`) : tr(`"${p.name}"-এর মেয়াদ শেষ, বিক্রি করা যাবে না`, `"${p.name}" has expired and cannot be sold`)] : l.service_id && boot.stopped[l.service_id] ? [tr(`"${l.name}" কাজে লাগে "${boot.stopped[l.service_id]}", যার মেয়াদ শেষ`, `"${l.name}" needs "${boot.stopped[l.service_id]}", which has expired`)] : [] })[0]
  const need = !lines.length ? tr('সার্ভিস বা পণ্য যোগ করুন', 'Add a service or a product') : lines.some((l) => l.price === null) ? tr('দাম লিখুন', 'Enter the price')
    : lines.some((l) => l.service_id && !l.staff.length) ? tr('কে কাজ করেছেন বাছুন', 'Choose who did the work') : lines.some((l) => l.staff.length && l.staff.reduce((n, s) => n + s.share, 0) !== 10000) ? tr('ভাগের যোগফল ১০০% হতে হবে', 'The shares must add up to 100 %')
    
    : stale ? stale : discount > subtotal ? tr('ছাড় বিলের চেয়ে বেশি', 'The discount is more than the bill') : limit !== null && given > limit ? tr(`আপনি সর্বোচ্চ ${num(limit / 100)}% ছাড় দিতে পারেন`, `You may give up to ${limit / 100} % off`)
    : personError(person) ?? (over > change ? tr('পেমেন্ট বিলের চেয়ে বেশি', 'The payments are more than the bill') : all.due > 0 && !person.id && !person.name.trim() && !person.phone.trim() ? tr('বকেয়া রাখতে কাস্টমারের নাম দিন', 'Enter a customer for the amount due') : null)

  const set = (k: string, change: Partial<Line>) => setLines((old) => old.map((l) => (l.key === k ? { ...l, ...change } : l)))
  const reprice = (l: Line, change: Partial<Line>): Partial<Line> => {
    const next = { ...l, ...change }
    const s = serviceOf(boot, l.service_id)
    if (!s) return change
    const list = priceOf(s, next.length, levelOf(boot.members, next.staff[0]?.member_id))
    return { ...change, list, ...(!l.own && { price: list }) }
  }
  const addService = (s: Service) => setLines((old) => [...old, serviceLine(s, '', old.findLast((l) => l.staff[0])?.staff[0]?.member_id && canDo(memberOf(boot, old.findLast((l) => l.staff[0])!.staff[0]!.member_id)!, s.id) ? old.findLast((l) => l.staff[0])!.staff[0]!.member_id : null)])
  const addProduct = (p: Product) => setLines((old) => (old.some((l) => l.product_id === p.id) ? old.map((l) => (l.product_id === p.id ? { ...l, qty: l.qty + 1 } : l)) : [...old, { key: uuid(), product_id: p.id, name: p.name, length: '', qty: 1, price: p.price, own: false, list: p.price, staff: [] }]))
  const pay = (k: string, change: Partial<Pay>) => { if ('amount' in change) setTouched(true); setPays((old) => old.map((p) => (p.key === k ? { ...p, ...change } : p))) }

  const save = () => work(async () => {
    let back = change
    const payments = pays.map((p) => { const less = p.method === 'cash' ? Math.min(back, p.amount) : 0; back -= less; return { method: p.method, amount: p.amount - less, trx: p.trx.trim() || null } }).filter((p) => p.amount > 0)
    const body = {
      uuid: key, ...personBody(person), booking_id: booking?.id, token_uuid: token?.uuid, ...(agreed ? {} : { discount, discount_reason: off.reason.trim() || null, ...(wayList > 0 && { travel: travel ?? 0 }) }), tips: tipRows, payments,
      items: lines.map((l) => ({ service_id: l.service_id, product_id: l.product_id, qty: l.qty, unit_price: l.price, ...(l.length && { length: l.length }), staff: l.staff })),
    }
    const paid = payments.reduce((n, p) => n + p.amount, 0)
    // The same as the server would answer, for a receipt without internet.
    const draft: Partial<Bill> = { uuid: key, status: 'issued', customer: person.name || person.phone ? ({ name: person.name || person.phone, phone: person.phone } as Customer) : null, subtotal: all.subtotal, discount, tips: all.tip, total: all.total, paid: paid - all.tip, refunded: 0, due: all.payable - paid,
      items: [...lines.map((l, id) => ({ id, kind: l.service_id ? 'service' as const : 'product' as const, name: l.name, qty: l.qty, unit_price: l.price!, discount: 0, total: l.price! * l.qty, refunded: 0, staff: l.staff.map((s) => ({ ...s, name: memberOf(boot, s.member_id)?.name ?? '' })) })),
        ...(travel ? [{ id: -1, kind: 'travel' as const, name: 'যাতায়াত', qty: 1, unit_price: travel, discount: 0, total: travel, refunded: 0, staff: [] }] : [])],
      tip_lines: tipRows.map((t) => ({ ...t, name: memberOf(boot, t.member_id)?.name ?? '' })), payments: payments.map((p, id) => ({ id, kind: 'bill', at: '', ...p })) }
    const done = await submit<{ bill: Bill }>('bill', body, { name: person.name || person.phone, total: taka(all.payable), bill: draft }, boot.me.name)
    void refresh()
    if ('sent' in done) navigate(`/bills/${done.sent.bill.id}?new=1`, { replace: true })
    else { say(tr('ইন্টারনেট নেই। বিলটি জমা রইল, সংযোগ ফিরলে নিজে থেকেই যাবে।', 'There is no internet. The bill is kept and sent by itself later.')); navigate(`/outbox/${key}`, { replace: true }) }
  })

  return (
    <>
      <Bar title={booking ? tr('বুকিংয়ের বিল', 'Bill of a booking') : tr('নতুন বিল', 'New bill')} back="/bills" />
      <Body>
        <div className="grid gap-x-9 grid-cols-1 desk:grid-cols-[minmax(0,1fr)_390px]">
          <div>
            <Part title={tr('সার্ভিস ও পণ্য', 'Services and products')} extra={booking && <span className="text-sm text-soft">{clock(booking.starts_at)}</span>}>
              {lines.length > 0 && <ul className="mb-3 divide-y divide-line border-y border-rule bg-white">{lines.map((l, n) => <LineRow key={l.key} line={l} fixed={n < fixed} set={(c) => set(l.key, c)} reprice={(c) => set(l.key, reprice(l, c))} drop={() => setLines((old) => old.filter((x) => x.key !== l.key))} />)}</ul>}
              {wayList > 0 && <div className="mb-3 flex items-center justify-between gap-3 border-y border-line bg-white px-3 py-2"><span className="font-semibold">{tr('যাতায়াত', 'Travel')}</span>{agreed ? <span className="pr-2 font-medium">{taka(wayList)}</span> : <Money aria-label={tr('যাতায়াত', 'Travel')} className="w-32" value={travel} onChange={setTravel} />}</div>}
              <ServicePick picked={lines.flatMap((l) => l.service_id ?? [])} onPick={addService} onProduct={addProduct} />
            </Part>
            <Part title={tr('কাস্টমার', 'Customer')}>
              {agreed ? <p className="border-y border-line bg-white px-4 py-2.5"><span className="font-semibold">{person.name}</span> <Link to={`/bridal/${booking!.event!.file_id}`} className="ml-2 text-sm font-medium text-brand underline underline-offset-2">{tr('ব্রাইডাল ফাইল', 'Bridal file')}</Link></p> : <PersonPick value={person} onChange={(p) => { setPerson(p); setTouched(false) }} />}
              {!agreed && !!known.data?.customer.due && <p className="mt-2 text-sm font-medium text-bad">{tr(`আগের বকেয়া ${taka(known.data.customer.due)}`, `Still owes ${taka(known.data.customer.due)}`)}</p>}
              {advance > 0 && <p className="mt-2 text-sm font-medium text-ok">{agreed ? tr(`এই ফাইলে জমা আছে ${taka(advance)}`, `${taka(advance)} is held in this file`) : tr(`অগ্রিম জমা আছে ${taka(advance)}`, `Has ${taka(advance)} in advance`)}</p>}
            </Part>
          </div>

          <div>
            <Part title={tr('ছাড় ও টিপস', 'Discount and tips')}>
              {agreed ? discount > 0 && <p className="text-sm text-soft">{tr(`কোটেশনের ছাড় ${taka(discount)}`, `Discount of the quotation: ${taka(discount)}`)}</p> : <div className="grid grid-cols-[auto_1fr] items-end gap-2">
                <Choice label={tr('ছাড়ের ধরন', 'Kind of discount')} value={off.kind} onChange={(kind) => setOff({ ...off, kind, value: null })} options={[{ value: 'taka', label: '৳' }, { value: 'percent', label: '%' }]} />
                {off.kind === 'taka' ? <Money aria-label={tr('ছাড়', 'Discount')} placeholder={tr('ছাড়', 'Discount')} value={off.value} onChange={(value) => setOff({ ...off, value })} /> : <Whole aria-label={tr('ছাড় শতকরা', 'Discount in percent')} placeholder={tr('শতকরা ছাড়', 'Percent off')} value={off.value} onChange={(value) => setOff({ ...off, value })} />}
              </div>}
              {!agreed && discount > 0 && <Input className="mt-2" aria-label={tr('ছাড়ের কারণ', 'Reason for the discount')} placeholder={tr('ছাড়ের কারণ', 'Reason for the discount')} value={off.reason} maxLength={190} onChange={(e) => setOff({ ...off, reason: e.target.value })} />}
              {limit !== null && <p className={cx('mt-1 text-xs', given > limit ? 'font-medium text-bad' : 'text-soft')}>{tr(`আপনার সীমা ${num(limit / 100)}%। এখন ${num(Math.round(given / 10) / 10)}%।`, `Your limit is ${limit / 100} %. Now ${Math.round(given / 10) / 10} %.`)}</p>}
              {people.map((id) => <div key={id} className="mt-2 grid grid-cols-[1fr_8rem] items-center gap-2"><span className="text-sm">{tr(`${memberOf(boot, id)?.name}-এর টিপস`, `Tip for ${memberOf(boot, id)?.name}`)}</span><Money aria-label={tr('টিপস', 'Tip')} value={tips[id] ?? null} onChange={(n) => setTips({ ...tips, [id]: n })} /></div>)}
            </Part>
            <Part title={tr('পেমেন্ট', 'Payment')}>
              <div className="space-y-2">
                {pays.map((p) => (
                  <div key={p.key}>
                    <div className="grid grid-cols-[1fr_9rem_auto] items-center gap-2">
                      <Select aria-label={tr('কীভাবে দিলেন', 'Paid with')} value={p.method} onChange={(e) => pay(p.key, { method: e.target.value as Method })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}{(advance > 0 || p.method === 'advance') && <option value="advance">{methodWord('advance')}</option>}</Select>
                      <Money aria-label={tr('টাকা', 'Amount')} value={p.amount} onChange={(n) => pay(p.key, { amount: n ?? 0 })} />
                      <Button look="quiet" small icon={X} disabled={pays.length === 1} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => { setTouched(true); setPays((old) => old.filter((x) => x.key !== p.key)) }} />
                    </div>
                    {!['cash', 'advance'].includes(p.method) && p.amount > 0 && <Input className="mt-1" aria-label="TrxID" placeholder={p.method === 'card' ? tr('কার্ড স্লিপ নম্বর (না দিলেও চলে)', 'Slip number (optional)') : tr('TrxID (না দিলেও চলে)', 'TrxID (optional)')} value={p.trx} maxLength={60} onChange={(e) => pay(p.key, { trx: e.target.value })} />}
                  </div>
                ))}
                <div className="flex flex-wrap gap-2">
                  <Button small icon={Plus} onClick={() => { setTouched(true); setPays((old) => [...old, { key: uuid(), method: old.some((p) => p.method === 'bkash') ? 'cash' : 'bkash', amount: Math.max(0, all.due), trx: '' }]) }}>{tr('আরেকভাবে পেমেন্ট', 'Another payment')}</Button>
                  <Button small onClick={() => { setTouched(false); setLater(!later) }}>{later ? tr('পুরো টাকা নিন', 'Take it all') : tr('পুরোটা বকেয়া', 'Pays later')}</Button>
                </div>
              </div>
            </Part>
            <Rows>
              <Row label={tr('মোট', 'Subtotal')}>{taka(all.subtotal)}</Row>
              {discount > 0 && <Row label={tr('ছাড়', 'Discount')}>−{taka(discount)}</Row>}
              {all.tip > 0 && <Row label={tr('টিপস', 'Tips')}>{taka(all.tip)}</Row>}
              <Row strong label={tr('দিতে হবে', 'To pay')}>{taka(all.payable)}</Row>
              {change > 0 && <Row strong tone="ok" label={tr('ফেরত দিন', 'Give back')}>{taka(change)}</Row>}
              {all.due > 0 && <Row strong tone="bad" label={tr('বকেয়া থাকবে', 'Stays due')}>{taka(all.due)}</Row>}
            </Rows>
            <Button look="main" busy={busy} disabled={!!need} onClick={save} className="mt-4 min-h-13 w-full text-lg">{tr('বিল করুন', 'Make the bill')}</Button>
            {need && <p className={cx('mt-2 text-center text-sm', need === stale ? 'font-semibold text-bad' : 'text-soft')}>{need}</p>}
          </div>
        </div>
      </Body>
    </>
  )
}

function LineRow({ line: l, fixed, set, reprice, drop }: { line: Line; fixed: boolean; set: (c: Partial<Line>) => void; reprice: (c: Partial<Line>) => void; drop: () => void }) {
  const boot = useBoot()
  const service = serviceOf(boot, l.service_id)
  const able = useMemo(() => workers(boot).filter((m) => !l.service_id || canDo(m, l.service_id)), [boot, l.service_id])
  const free = (own?: number): Member[] => able.filter((m) => m.id === own || !l.staff.some((s) => s.member_id === m.id))
  const people = (ids: number[]) => (fixed ? set : reprice)({ staff: equalShares(ids) })
  return (
    <li className="px-3 py-3">
      <div className="flex items-start gap-2"><p className="grow pt-1.5 leading-snug font-semibold">{l.name}</p>{fixed ? <span className="pt-1.5 pr-2 font-medium">{taka(l.price ?? 0)}</span> : <><Money aria-label={tr('দাম', 'Price')} className="w-32 shrink-0" value={l.price} onChange={(price) => set({ price, own: true })} /><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={drop} className="mt-1" /></>}</div>
      <div className="mt-2 flex flex-wrap items-center gap-2">
        {l.product_id && <><Button small aria-label={tr('কমান', 'Less')} disabled={l.qty < 2} onClick={() => set({ qty: l.qty - 1 })}>−</Button><span className="min-w-8 text-center font-semibold">{num(l.qty)}</span><Button small aria-label={tr('বাড়ান', 'More')} onClick={() => set({ qty: l.qty + 1 })}>+</Button><span className="text-sm text-soft">{taka((l.price ?? 0) * l.qty)}</span></>}
        {service && !fixed && byLength(service) && <Select aria-label={tr('চুলের দৈর্ঘ্য', 'Hair length')} className="w-auto!" value={l.length} onChange={(e) => reprice({ length: e.target.value as Length | '' })}><option value="">{tr('চুলের দৈর্ঘ্য', 'Hair length')}</option>{LENGTHS.map((x) => <option key={x} value={x}>{lengthWord(x)}</option>)}</Select>}
        {(l.staff.length ? l.staff : [{ member_id: 0, share: 10000 }]).map((s, n) => (
          <div key={n} className="flex items-center gap-1">
            <Select aria-label={tr('কে করেছেন', 'Who did it')} className={cx('w-auto! max-w-48', !!l.service_id && !s.member_id && 'border-wait!')} value={s.member_id || ''} onChange={(e) => people(+e.target.value ? [...l.staff.filter((_, x) => x < n).map((x) => x.member_id), +e.target.value, ...l.staff.filter((_, x) => x > n).map((x) => x.member_id)] : l.staff.filter((_, x) => x !== n).map((x) => x.member_id))}>
              <option value="">{l.product_id ? tr('কে বিক্রি করলেন', 'Who sold it') : tr('কে করেছেন', 'Who did it')}</option>{free(s.member_id).map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
            </Select>
            {l.staff.length > 1 && <><Whole aria-label={tr('ভাগ, শতকরা', 'Share in percent')} className="w-16!" value={Math.round(s.share / 100)} onChange={(v) => set({ staff: l.staff.map((x, i) => (i === n ? { ...x, share: Math.min(100, v ?? 0) * 100 } : l.staff.length === 2 ? { ...x, share: 10000 - Math.min(100, v ?? 0) * 100 } : x)) })} /><span className="text-sm">%</span></>}
          </div>
        ))}
        {l.staff.length > 0 && l.staff.length < 4 && free().length > 0 && <Button look="quiet" small icon={UserPlus} aria-label={tr('আরেকজন কর্মচারী', 'Another person')} title={tr('আরেকজন কর্মচারী', 'Another person')} onClick={() => people([...l.staff.map((s) => s.member_id), free()[0]!.id])} />}
      </div>
    </li>
  )
}
