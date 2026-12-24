import { post } from './api'
import { clock, date, dayName, num, taka, weekday } from './format'
import type { BillHead, BillLine, Boot, Booking, ShareEvent } from './types'

/** The texts are Bangla whatever the language of the app is: they go to the customers. */
const fill = (text: string, values: Record<string, string>) => text.replace(/\{([a-z_]+)\}/g, (_, key: string) => values[key] ?? '').trim()

const salonOf = (boot: Boot) => ({ salon: boot.salon.name, address: boot.salon.address ? `\nঠিকানা: ${boot.salon.address}` : '', phone: boot.salon.phone ? `ফোন: ${boot.salon.phone}` : '' })

export const bookingText = (boot: Boot, event: 'confirm' | 'reminder', b: Pick<Booking, 'starts_at' | 'items' | 'customer'>) =>
  fill(boot.texts[event], { ...salonOf(boot), name: b.customer?.name ?? 'গ্রাহক', time: `${dayName(weekday(b.starts_at.slice(0, 10)))}, ${date(b.starts_at.slice(0, 10))}, ${clock(b.starts_at)}`, services: b.items.map((i) => i.name).join(', ') })

export const billText = (boot: Boot, event: 'receipt' | 'due', b: BillHead & { items?: BillLine[] }) =>
  fill(boot.texts[event], { ...salonOf(boot), name: b.customer?.name ?? 'গ্রাহক', number: num(b.number), date: date(b.issued_at.slice(0, 10), true), services: (b.items ?? []).map((i) => `${i.name}: ${taka(i.unit_price * i.qty)}`).join('\n'),
    total: taka(b.total), paid: taka(b.paid), due: b.due ? `\nবকেয়া: ${taka(b.due)}` : '', due_amount: taka(b.due) })

/** Opens WhatsApp of whoever sits here, with the text typed in. Nothing is sent before they press send there. */
export function share(event: ShareEvent, phone: string | null | undefined, text: string) {
  window.open(`https://wa.me/${phone ? '88' + phone : ''}?text=${encodeURIComponent(text)}`, '_blank', 'noopener')
  void post('share', { event }).catch(() => {})
}
