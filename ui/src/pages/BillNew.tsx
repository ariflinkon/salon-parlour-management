import { useQuery } from '@tanstack/react-query'
import { Gem, Gift, Plus, TicketCheck, Trash2, TriangleAlert, UserPlus, X } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { get, uuid } from '../lib/api'
import { canDo, levelLimit, memberOf, serviceOf, useBoot, useRefresh, workers } from '../lib/boot'
import { clock, date, now, num, percent, taka } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { byLength, equalShares, givenAway, levelOf, offerFits, passPrices, priceOf, sums, type Line, type Pay, type Sold } from '../lib/money'
import { kept, submit } from '../lib/offline'
import type { Bill, Booking, Customer, GiftCard, Length, Member, Method, PassItem, Product, Service, Token, Wallet } from '../lib/types'
import { LENGTHS, lengthWord, METHODS, methodWord } from '../lib/words'
import { NOBODY, personBody, personError, personOf, PersonPick, ServicePick, type Person } from '../parts/pick'
import { SellSheet } from '../parts/Sell'
import { Bar, Body } from '../parts/Shell'
import { Button, Choice, cx, Input, Loaded, Money, Part, Row, Rows, Select, Tag, useToast, useWork, Whole } from '../parts/ui'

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
  const [query] = useSearchParams()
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
  const [typed, setLines] = useState<Line[]>(() => ((agreed ? [...booking!.items].sort((a, b) => a.id - b.id) : booking?.items) ?? token?.services.map((s) => ({ service_id: s.id, length: s.length, member_id: token.member_id, price: null })) ?? [])
    .flatMap((i) => { const s = serviceOf(boot, i.service_id); return s ? [serviceLine(s, i.length || '', i.member_id, i.price)] : [] }))
  const [person, setPerson] = useState<Person>(() => (booking ? personOf(booking.customer) : token ? (token.customer ? personOf(token.customer) : { ...NOBODY, name: token.name ?? '' }) : query.get('customer') ? personOf({ id: +query.get('customer')!, name: query.get('name') ?? '', phone: query.get('phone') || null, gender: null, note: null, is_blocked: false }) : NOBODY))
  const [off, setOff] = useState<{ kind: 'taka' | 'percent'; value: number | null; reason: string }>({ kind: 'taka', value: null, reason: '' })
  const [tips, setTips] = useState<Record<number, number | null>>({})
  const [pays, setPays] = useState<Pay[]>([{ key: 'first', method: 'cash', amount: 0, trx: '' }])
  const [touched, setTouched] = useState(false)
  const [later, setLater] = useState(false)
  const [sold, setSold] = useState<Sold[]>(() => { const plan = boot.plans.find((p) => String(p.id) === query.get('plan')); return plan ? [{ key: uuid(), kind: plan.kind, plan_id: plan.id, name: plan.name, price: plan.price }] : [] })
  const [selling, setSelling] = useState(!booking && !token && query.get('sell') === '1')
  const [offerId, setOffer] = useState<number | null>(null)
  const [points, setPoints] = useState<number | null>(null)

  const known = useQuery({ queryKey: ['wallet', person.id], queryFn: () => get<{ wallet: Wallet }>(`customers/${person.id}/wallet`), enabled: !!person.id, retry: false })
  const wallet = person.id ? known.data?.wallet : undefined
  const lines = useMemo(() => (agreed ? typed : passPrices(typed, wallet?.passes ?? [])), [typed, wallet])
  const people = [...new Set(lines.flatMap((l) => l.staff.map((s) => s.member_id)))]
  const tipRows = people.map((id) => ({ member_id: id, amount: tips[id] ?? 0 })).filter((t) => t.amount > 0)
  const advance = (agreed ? null : wallet?.advance) ?? booking?.advance ?? 0
  const goods = lines.reduce((n, l) => n + (l.pass_item_id ? 0 : (l.price ?? 0) * l.qty), 0)
  const offers = agreed ? [] : boot.offers.filter((o) => offerFits(o, goods, { birthday: !!wallet?.birthday, new: person.id ? !!wallet?.new : !!(person.name.trim() || person.phone.trim()) }, now()) && (o.service_ids === null || lines.some((l) => l.service_id && !l.pass_item_id && o.service_ids!.includes(l.service_id))))
  const offer = offers.find((o) => o.id === offerId)
  const all = sums({ lines, sold, travel: travel ?? 0, off: agreed ? { taka: agreed.discount } : off.kind === 'taka' ? { taka: off.value ?? 0 } : { percent: off.value ?? 0 }, member: agreed ? null : wallet?.member, offer, points: agreed ? 0 : points ?? 0, vat: boot.settings.vat, settled: !!agreed, tips: tipRows.map((t) => t.amount), payments: pays })
  const discount = all.byHand
  // One payment follows the total until somebody types an amount; what was paid in advance is used first.
  useEffect(() => {
    if (touched) return
    const use = Math.min(advance, all.payable - all.tip)
    setPays((old) => {
      const first = old.find((p) => p.method !== 'advance') ?? { key: 'first', method: 'cash' as Method, amount: 0, trx: '' }
      return [...(use ? [{ key: 'advance', method: 'advance' as Method, amount: use, trx: '' }] : []), { ...first, amount: later ? 0 : all.payable - use }]
    })
  }, [touched, all.payable, all.tip, advance, later])

  const limit = levelLimit(boot)
  const soldFor = sold.reduce((n, s) => n + s.price, 0)
  const given = agreed ? givenAway(lines.slice(fixed), 0) : givenAway(lines, discount, { list: wayList + soldFor, price: (travel ?? 0) + soldFor })
  // More cash than the bill is change for the customer, not income.
  const cash = pays.filter((p) => p.method === 'cash').reduce((n, p) => n + p.amount, 0)
  const over = Math.max(0, all.paid - all.payable)
  const change = Math.min(over, cash)
  // What has expired is refused by the server too; here it is known also without internet.
  const stale = lines.flatMap((l) => { const p = boot.products.find((x) => x.id === l.product_id); return p?.expired && p.stock < l.qty * 1000 ? [p.stock > 0 ? tr(`"${p.name}" ভালো আছে ${num(Math.floor(p.stock / 1000))}টি, বাকির মেয়াদ শেষ`, `Only ${Math.floor(p.stock / 1000)} of "${p.name}" are good, the rest has expired`) : tr(`"${p.name}"-এর মেয়াদ শেষ, বিক্রি করা যাবে না`, `"${p.name}" has expired and cannot be sold`)] : l.service_id && boot.stopped[l.service_id] ? [tr(`"${l.name}" কাজে লাগে "${boot.stopped[l.service_id]}", যার মেয়াদ শেষ`, `"${l.name}" needs "${boot.stopped[l.service_id]}", which has expired`)] : [] })[0]
  const need = !lines.length && !sold.length ? tr('সার্ভিস বা পণ্য যোগ করুন', 'Add a service or a product') : lines.some((l) => l.price === null) ? tr('দাম লিখুন', 'Enter the price')
    : lines.some((l) => l.service_id && !l.staff.length) ? tr('কে কাজ করেছেন বাছুন', 'Choose who did the work') : lines.some((l) => l.staff.length && l.staff.reduce((n, s) => n + s.share, 0) !== 10000) ? tr('ভাগের যোগফল ১০০% হতে হবে', 'The shares must add up to 100 %')
    : stale ? stale : discount > all.base ? tr('ছাড় বিলের চেয়ে বেশি', 'The discount is more than the bill') : limit !== null && given > limit ? tr(`আপনি সর্বোচ্চ ${num(limit / 100)}% ছাড় দিতে পারেন`, `You may give up to ${limit / 100} % off`)
    : personError(person) ?? (over > change ? tr('পেমেন্ট বিলের চেয়ে বেশি', 'The payments are more than the bill') : !person.id && !person.name.trim() && !person.phone.trim() && sold.some((s) => s.kind !== 'gift') ? tr('প্যাকেজ বা মেম্বারশিপ কার নামে, কাস্টমার বাছুন', 'Choose who gets the package or membership') : all.due > 0 && !person.id && !person.name.trim() && !person.phone.trim() ? tr('বকেয়া রাখতে কাস্টমারের নাম দিন', 'Enter a customer for the amount due') : pays.some((p) => p.method === 'gift' && !p.most) ? tr('গিফট কার্ডের কোড দিন', 'Enter the code of the gift card') : pays.some((p) => p.method === 'gift' && p.amount > (p.most ?? 0)) ? tr('গিফট কার্ডে এত টাকা নেই', 'The gift card does not have that much') : null)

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
    const payments = pays.map((p) => { const less = p.method === 'cash' ? Math.min(back, p.amount) : 0; back -= less; return { method: p.method, amount: p.amount - less, trx: p.trx.trim() || null, ...(p.method === 'gift' && { code: p.code }) } }).filter((p) => p.amount > 0)
    const body = {
      uuid: key, ...personBody(person), booking_id: booking?.id, token_uuid: token?.uuid, ...(agreed ? {} : { discount, discount_reason: off.reason.trim() || null, offer_id: offer?.id ?? null, points: all.points, member: !!wallet?.member, sell: sold.map((s) => (s.kind === 'gift' ? { gift: s.price, to_name: s.to_name?.trim() || null, message: s.message?.trim() || null } : { plan_id: s.plan_id })), ...(wayList > 0 && { travel: travel ?? 0 }) }), tips: tipRows, payments,
      items: lines.map((l) => ({ service_id: l.service_id, product_id: l.product_id, qty: l.qty, unit_price: l.price, ...(l.pass_item_id && { pass_item_id: l.pass_item_id }), ...(l.length && { length: l.length }), staff: l.staff })),
    }
    const paid = payments.reduce((n, p) => n + p.amount, 0)
    // The same as the server would answer, for a receipt without internet.
    const draft: Partial<Bill> = { uuid: key, status: 'issued', customer: person.name || person.phone ? ({ name: person.name || person.phone, phone: person.phone } as Customer) : null, subtotal: all.subtotal, discount: all.discount, vat: all.vat, added: all.added, offers: all.rules, tips: all.tip, total: all.total, paid: paid - all.tip + all.covered, refunded: 0, due: all.payable - paid,
      items: [...lines.map((l, id) => ({ id, kind: l.service_id ? 'service' as const : 'product' as const, name: l.name, qty: l.qty, unit_price: l.price!, discount: 0, total: l.price! * l.qty, refunded: 0, by_pass: !!l.pass_item_id, staff: l.staff.map((s) => ({ ...s, name: memberOf(boot, s.member_id)?.name ?? '' })) })),
        ...(travel ? [{ id: -1, kind: 'travel' as const, name: 'যাতায়াত', qty: 1, unit_price: travel, discount: 0, total: travel, refunded: 0, staff: [] }] : []),
        ...sold.map((s, n) => ({ id: -2 - n, kind: s.kind, name: s.name, qty: 1, unit_price: s.price, discount: 0, total: s.price, refunded: 0, staff: [] }))],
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
              {lines.length > 0 && <ul className="mb-3 divide-y divide-line border-y border-rule bg-white">{lines.map((l, n) => <LineRow key={l.key} line={l} fixed={n < fixed} passes={(agreed ? [] : wallet?.passes ?? []).flatMap((p) => p.items).filter((i) => i.service_id === l.service_id)} taken={(id) => lines.filter((x) => x.pass_item_id === id).length} set={(c) => set(l.key, c)} reprice={(c) => set(l.key, reprice(l, c))} drop={() => setLines((old) => old.filter((x) => x.key !== l.key))} />)}</ul>}
              {wayList > 0 && <div className="mb-3 flex items-center justify-between gap-3 border-y border-line bg-white px-3 py-2"><span className="font-semibold">{tr('যাতায়াত', 'Travel')}</span>{agreed ? <span className="pr-2 font-medium">{taka(wayList)}</span> : <Money aria-label={tr('যাতায়াত', 'Travel')} className="w-32" value={travel} onChange={setTravel} />}</div>}
              {sold.length > 0 && <ul className="mb-3 divide-y divide-line border-y border-line bg-white">{sold.map((s) => <li key={s.key} className="flex items-center gap-3 px-3 py-2">{s.kind === 'gift' ? <Gift size={19} className="shrink-0 text-accent" aria-hidden /> : <Gem size={19} className="shrink-0 text-accent" aria-hidden />}<span className="grow leading-snug font-semibold">{s.name}{s.to_name && <span className="font-normal text-soft"> ({s.to_name})</span>}<span className="block text-sm font-normal text-soft">{tr('এখন টাকা, সেবা পরে। আয় হবে ব্যবহারের সময়।', 'Paid now, used later. It becomes income when it is used.')}</span></span><span className="font-medium whitespace-nowrap">{taka(s.price)}</span><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => setSold(sold.filter((x) => x.key !== s.key))} /></li>)}</ul>}
              <ServicePick picked={lines.flatMap((l) => l.service_id ?? [])} onPick={addService} onProduct={addProduct} />
              {!agreed && <Button className="mt-3" icon={Gift} onClick={() => setSelling(true)}>{tr('প্যাকেজ, মেম্বারশিপ বা গিফট কার্ড বিক্রি', 'Sell a package, membership or gift card')}</Button>}
            </Part>
            <Part title={tr('কাস্টমার', 'Customer')}>
              {agreed ? <p className="border-y border-line bg-white px-4 py-2.5"><span className="font-semibold">{person.name}</span> <Link to={`/bridal/${booking!.event!.file_id}`} className="ml-2 text-sm font-medium text-brand underline underline-offset-2">{tr('ব্রাইডাল ফাইল', 'Bridal file')}</Link></p> : <PersonPick value={person} onChange={(p) => { setPerson(p); setTouched(false) }} />}
              {!agreed && wallet && <div className="mt-2 flex flex-wrap gap-2 empty:hidden">
                {wallet.member && <Tag tone="ok">{tr(`${wallet.member.name}, ${percent(wallet.member.discount)} ছাড়`, `${wallet.member.name}, ${percent(wallet.member.discount)} off`)}</Tag>}
                {wallet.birthday && <Tag tone="run">{tr('জন্মদিন কাছেই', 'Birthday around now')}</Tag>}
                {boot.settings.points.on && wallet.points > 0 && <Tag tone="plain">{tr(`${num(wallet.points)} পয়েন্ট`, `${wallet.points} points`)}</Tag>}
              </div>}
              {wallet?.allergy && <p className="mt-2 flex items-start gap-2 bg-bad-wash px-3 py-2 text-sm font-medium text-bad"><TriangleAlert size={18} className="mt-0.5 shrink-0" aria-hidden />{tr('এলার্জি', 'Allergy')}: {wallet.allergy}</p>}
              {!agreed && !!wallet?.due && <p className="mt-2 text-sm font-medium text-bad">{tr(`আগের বকেয়া ${taka(wallet.due)}`, `Still owes ${taka(wallet.due)}`)}</p>}
              {advance > 0 && <p className="mt-2 text-sm font-medium text-ok">{agreed ? tr(`এই ফাইলে জমা আছে ${taka(advance)}`, `${taka(advance)} is held in this file`) : tr(`অগ্রিম জমা আছে ${taka(advance)}`, `Has ${taka(advance)} in advance`)}</p>}
            </Part>
          </div>

          <div>
            <Part title={tr('ছাড় ও টিপস', 'Discount and tips')}>
              {offers.length > 0 && <div className="mb-3"><p className="mb-1 text-sm font-medium">{tr('চলতি অফার', 'Offers that count now')}</p><Choice wrap small label={tr('অফার', 'Offer')} value={offer?.id ?? null} onChange={setOffer} options={[{ value: null as number | null, label: tr('কোনোটি নয়', 'None') }, ...offers.map((o) => ({ value: o.id as number | null, label: `${o.name} (${o.percent ? percent(o.percent) : taka(o.amount!)})` }))]} />
                {offer && wallet?.member && all.rules[0]?.kind === 'member' && <p className="mt-1 text-xs text-soft">{tr('মেম্বারের ছাড় বেশি, তাই সেটিই ধরা হয়েছে।', 'The discount of the member is larger, so that one counts.')}</p>}</div>}
              {boot.settings.points.on && !agreed && !!wallet?.points && goods > 0 && <div className="mb-3 grid grid-cols-[1fr_7rem_auto] items-center gap-2"><span className="text-sm font-medium">{tr('পয়েন্ট ব্যবহার', 'Use points')}<span className="block text-xs font-normal text-soft">{tr('১ পয়েন্টে ৳১', '1 point is ৳1')}</span></span><Whole aria-label={tr('কত পয়েন্ট', 'How many points')} value={points === null ? null : all.points} onChange={(n) => setPoints(n === null ? null : Math.min(n, wallet.points))} /><Button small onClick={() => setPoints(Math.min(wallet.points, all.most))}>{tr('যত আছে', 'All')}</Button></div>}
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
                      <Select aria-label={tr('কীভাবে দিলেন', 'Paid with')} value={p.method} onChange={(e) => pay(p.key, { method: e.target.value as Method, code: undefined, most: undefined })}>{METHODS.map((m) => <option key={m} value={m}>{methodWord(m)}</option>)}{(advance > 0 || p.method === 'advance') && <option value="advance">{methodWord('advance')}</option>}{!agreed && <option value="gift">{methodWord('gift')}</option>}</Select>
                      <Money aria-label={tr('টাকা', 'Amount')} value={p.amount} onChange={(n) => pay(p.key, { amount: n ?? 0 })} />
                      <Button look="quiet" small icon={X} disabled={pays.length === 1} aria-label={tr('বাদ দিন', 'Remove')} onClick={() => { setTouched(true); setPays((old) => old.filter((x) => x.key !== p.key)) }} />
                    </div>
                    {p.method === 'gift' && <CardCode row={p} set={(c) => pay(p.key, c)} due={all.due + p.amount} />}
                    {!['cash', 'advance', 'gift'].includes(p.method) && p.amount > 0 && <Input className="mt-1" aria-label="TrxID" placeholder={p.method === 'card' ? tr('কার্ড স্লিপ নম্বর (না দিলেও চলে)', 'Slip number (optional)') : tr('TrxID (না দিলেও চলে)', 'TrxID (optional)')} value={p.trx} maxLength={60} onChange={(e) => pay(p.key, { trx: e.target.value })} />}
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
              {all.rules.map((r) => <Row key={r.kind} label={r.kind === 'points' ? tr(`${num(all.points)} পয়েন্ট`, `${all.points} points`) : r.name}>−{taka(r.amount)}</Row>)}
              {discount > 0 && <Row label={tr('ছাড়', 'Discount')}>−{taka(discount)}</Row>}
              {all.vat > 0 && <Row label={`VAT ${percent(boot.settings.vat.rate)}${all.added ? '' : tr(' (দামের ভেতরে)', ' (in the prices)')}`}>{taka(all.vat)}</Row>}
              {all.covered > 0 && <Row label={tr('প্যাকেজ থেকে', 'From the package')}>−{taka(all.covered)}</Row>}
              {all.tip > 0 && <Row label={tr('টিপস', 'Tips')}>{taka(all.tip)}</Row>}
              <Row strong label={tr('দিতে হবে', 'To pay')}>{taka(all.payable)}</Row>
              {change > 0 && <Row strong tone="ok" label={tr('ফেরত দিন', 'Give back')}>{taka(change)}</Row>}
              {all.due > 0 && <Row strong tone="bad" label={tr('বকেয়া থাকবে', 'Stays due')}>{taka(all.due)}</Row>}
            </Rows>
            <Button look="main" busy={busy} disabled={!!need || (!!person.id && known.isLoading)} onClick={save} className="mt-4 min-h-13 w-full text-lg">{tr('বিল করুন', 'Make the bill')}</Button>
            {need && <p className={cx('mt-2 text-center text-sm', need === stale ? 'font-semibold text-bad' : 'text-soft')}>{need}</p>}
          </div>
        </div>
        {selling && <SellSheet onClose={() => setSelling(false)} onAdd={(s) => { setSold((old) => [...old, s]); setSelling(false) }} />}
      </Body>
    </>
  )
}

/** The code of a gift card is looked up before anything is taken from it. */
function CardCode({ row, set, due }: { row: Pay; set: (c: Partial<Pay>) => void; due: number }) {
  const [busy, work] = useWork()
  const [code, setCode] = useState(row.code ?? '')
  const [card, setCard] = useState<GiftCard | null>(null)
  return (
    <div className="mt-1">
      <div className="flex gap-2"><Input aria-label={tr('গিফট কার্ডের কোড', 'Code of the gift card')} placeholder={tr('গিফট কার্ডের কোড', 'Code of the gift card')} autoCapitalize="characters" autoComplete="off" value={code} maxLength={30} onChange={(e) => { setCode(e.target.value); setCard(null); set({ code: undefined, most: undefined }) }} /><Button busy={busy} disabled={code.trim().length < 4} onClick={() => work(async () => { const found = (await get<{ card: GiftCard }>('gift-card', { code: code.trim() })).card; setCard(found); const good = found.status === 'live'; set({ code: found.code, most: good ? found.left : 0, amount: good ? Math.max(0, Math.min(found.left, due)) : 0 }) })}>{tr('দেখুন', 'Look up')}</Button></div>
      {card && <p className={cx('mt-1 text-sm font-medium', card.status === 'live' && card.left > 0 ? 'text-ok' : 'text-bad')}>{card.status !== 'live' ? tr('এই কার্ড আর চালু নেই।', 'This card is no longer good.') : tr(`কার্ডে আছে ${taka(card.left)}`, `${taka(card.left)} left on the card`)}{card.status === 'live' && card.ends_on && tr(`, মেয়াদ ${date(card.ends_on, true)}`, `, good until ${date(card.ends_on, true)}`)}</p>}
    </div>
  )
}

function LineRow({ line: l, fixed, passes, taken, set, reprice, drop }: { line: Line; fixed: boolean; passes: PassItem[]; taken: (id: number) => number; set: (c: Partial<Line>) => void; reprice: (c: Partial<Line>) => void; drop: () => void }) {
  const boot = useBoot()
  const service = serviceOf(boot, l.service_id)
  const pass = l.pass_item_id ? passes.find((p) => p.id === l.pass_item_id) : passes.find((p) => taken(p.id) < p.left)
  const able = useMemo(() => workers(boot).filter((m) => !l.service_id || canDo(m, l.service_id)), [boot, l.service_id])
  const free = (own?: number): Member[] => able.filter((m) => m.id === own || !l.staff.some((s) => s.member_id === m.id))
  const people = (ids: number[]) => (fixed ? set : reprice)({ staff: equalShares(ids) })
  return (
    <li className="px-3 py-3">
      <div className="flex items-start gap-2"><p className="grow pt-1.5 leading-snug font-semibold">{l.name}</p>{fixed ? <span className="pt-1.5 pr-2 font-medium">{taka(l.price ?? 0)}</span> : l.pass_item_id ? <><span className="pt-1.5 font-medium text-ok">{taka(l.price ?? 0)}</span><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={drop} /></> : <><Money aria-label={tr('দাম', 'Price')} className="w-32 shrink-0" value={l.price} onChange={(price) => set({ price, own: true })} /><Button look="quiet" small icon={Trash2} aria-label={tr('বাদ দিন', 'Remove')} onClick={drop} className="mt-1" /></>}</div>
      {pass && <Button small icon={TicketCheck} className={cx('mt-2', !!l.pass_item_id && 'border-ok! bg-ok-wash! text-ok!')} aria-pressed={!!l.pass_item_id} onClick={() => (l.pass_item_id ? set({ pass_item_id: undefined, price: priceOf(service!, l.length, levelOf(boot.members, l.staff[0]?.member_id)), list: priceOf(service!, l.length, levelOf(boot.members, l.staff[0]?.member_id)), own: false }) : set({ pass_item_id: pass.id }))}>{l.pass_item_id ? tr(`প্যাকেজ থেকে নেওয়া হচ্ছে, এরপর বাকি ${num(Math.max(0, pass.left - taken(pass.id)))}`, `Taken from the package, ${Math.max(0, pass.left - taken(pass.id))} left after it`) : tr(`প্যাকেজ থেকে নিন (বাকি ${num(pass.left - taken(pass.id))})`, `Take from the package (${pass.left - taken(pass.id)} left)`)}</Button>}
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
