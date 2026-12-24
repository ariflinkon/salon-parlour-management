import { BASE, post } from './api'
import { clock, date, dayName, num, taka, weekday } from './format'
import type { BillHead, BillLine, Boot, Booking, BridalFile, Customer, EventKind, GiftCard, Offer, Pass, ShareEvent } from './types'

/** The texts are Bangla whatever the language of the app is: they go to the customers. */
const fill = (text: string, values: Record<string, string>) => text.replace(/\{([a-z_]+)\}/g, (_, key: string) => values[key] ?? '').trim()

const salonOf = (boot: Boot) => ({ salon: boot.salon.name, address: boot.salon.address ? `\nঠিকানা: ${boot.salon.address}` : '', phone: boot.salon.phone ? `ফোন: ${boot.salon.phone}` : '' })

export const bookingText = (boot: Boot, event: 'confirm' | 'reminder', b: Pick<Booking, 'starts_at' | 'items' | 'customer'>) =>
  fill(boot.texts[event], { ...salonOf(boot), name: b.customer?.name ?? 'গ্রাহক', time: `${dayName(weekday(b.starts_at.slice(0, 10)))}, ${date(b.starts_at.slice(0, 10))}, ${clock(b.starts_at)}`, services: b.items.map((i) => i.name).join(', ') })

export const billText = (boot: Boot, event: 'receipt' | 'due', b: BillHead & { items?: BillLine[] }) =>
  fill(boot.texts[event], { ...salonOf(boot), name: b.customer?.name ?? 'গ্রাহক', number: num(b.number), date: date(b.issued_at.slice(0, 10), true), services: (b.items ?? []).map((i) => `${i.name}: ${i.by_pass ? 'প্যাকেজ থেকে' : taka(i.unit_price * i.qty)}`).join('\n'),
    total: taka(b.total), paid: taka(b.paid), due: b.due ? `\nবকেয়া: ${taka(b.due)}` : '', due_amount: taka(b.due) })

export const rateText = (boot: Boot, name: string | undefined, code: string) => fill(boot.texts.rate, { ...salonOf(boot), name: name ?? 'গ্রাহক', link: `${BASE || location.origin}/r/${code}` })

export const rentalText = (boot: Boot, r: { name: string; items: string[]; day: string; held: number }) => fill(boot.texts.rental, { ...salonOf(boot), name: r.name, items: r.items.join(', '), day: `${dayName(weekday(r.day))}, ${date(r.day)}`, held: r.held ? `\nজামানত জমা আছে ${taka(r.held)}।` : '' })

const EVENT: Record<EventKind, string> = { trial: 'ট্রায়াল', mehedi: 'মেহেদি', holud: 'হলুদ', akd: 'আকদ', wedding: 'বিয়ে', reception: 'বউভাত', other: 'অনুষ্ঠান' }
export const quoteLink = (f: { code: string }) => `${BASE || location.origin}/q/${f.code}`
export const fileText = (boot: Boot, event: 'quote' | 'instalment', f: BridalFile) => {
  let left = f.money.paid
  const next = f.dues.find((d) => (left -= d.amount) < 0)
  return fill(boot.texts[event], { ...salonOf(boot), name: f.customer.name, link: quoteLink(f), events: f.days.map((d) => `${EVENT[d.kind]}: ${date(d.starts_at.slice(0, 10))}, ${clock(d.starts_at)}`).join('\n'), total: taka(f.money.total), paid: taka(f.money.paid), remaining: taka(f.money.remaining),
    next: next && f.money.remaining ? `\nপরের কিস্তি: ${date(next.day)}, ${taka(Math.min(next.amount, -left))}` : '' })
}

const until = (day: string | null) => (day ? `\nমেয়াদ: ${date(day, true)} পর্যন্ত` : '')
export const giftText = (boot: Boot, c: GiftCard) => fill(boot.texts.gift, { ...salonOf(boot), to: c.to_name ? `প্রিয় ${c.to_name},\n` : '', value: taka(c.left), code: c.code, until: until(c.ends_on), message: c.message ? `\n"${c.message}"` : '' })
export const passText = (boot: Boot, name: string, p: Pass) => fill(boot.texts.pass, { ...salonOf(boot), name, pass: p.name, left: p.items.map((i) => `${i.name} ${num(i.left)} বার`).join(', '), until: p.ends_on ? ` (${date(p.ends_on, true)} পর্যন্ত)` : '' })
/** An invitation to come again, with the offer that was chosen for it. */
export const comebackText = (boot: Boot, event: 'away' | 'again' | 'birthday', c: Customer, more: { service?: string; day?: string }, offer?: Offer) =>
  fill(boot.texts[event], { ...salonOf(boot), name: c.name, service: more.service ?? '', day: more.day ? date(more.day) : '', offer: offer ? `\nআপনার জন্য: ${offer.name}, ${offer.percent ? `${num(offer.percent / 100)}%` : taka(offer.amount!)} ছাড়।` : '', link: `${BASE || location.origin}/b/${boot.slug}` })

/** Opens WhatsApp of whoever sits here, with the text typed in. Nothing is sent before they press send there. */
export function share(event: ShareEvent, phone: string | null | undefined, text: string) {
  window.open(`https://wa.me/${phone ? '88' + phone : ''}?text=${encodeURIComponent(text)}`, '_blank', 'noopener')
  void post('share', { event }).catch(() => {})
}
