import { clock, date, num, percent, phone, taka } from './format'
import { tr } from './i18n'
import type { Bill, Boot } from './types'
import { methodWord } from './words'

/**
 * A receipt for a small Bluetooth printer. These have no Bangla letters, so the receipt is drawn as a picture, in the dots of the printer,
 * and sent as one (ESC/POS "GS v 0"), which every 58 and 80 mm printer understands.
 */
export type Roll = '58' | '80'
const DOTS: Record<Roll, number> = { '58': 384, '80': 576 }

type Line = { text: string; size?: number; bold?: boolean; space?: number } | { left: string; right: string; bold?: boolean } | { rule: true } | { box: string[] }

export function receiptLines(boot: Boot, b: Partial<Bill>): Line[] {
  const { salon, branch, settings } = boot
  const hand = (b.discount ?? 0) - (b.offers ?? []).reduce((n, o) => n + o.amount, 0)
  const lines: (Line | false | null | undefined | '' | 0)[] = [
    { text: salon.name, size: 34, bold: true },
    boot.branches.length > 1 && { text: branch.name },
    (branch.address ?? salon.address) && { text: (branch.address ?? salon.address)! },
    (branch.phone ?? salon.phone) && { text: phone(branch.phone ?? salon.phone) },
    settings.vat.on && settings.vat.bin && { text: `BIN ${settings.vat.bin}` },
    { rule: true },
    { text: b.number ? tr(`বিল নং ${num(b.number)}`, `Bill no. ${b.number}`) : `${tr('অফলাইন বিল', 'Offline bill')} ${num((b.uuid ?? '').slice(-4).toUpperCase())}`, bold: true },
    b.issued_at && { text: `${date(b.issued_at.slice(0, 10), true)}, ${clock(b.issued_at)}` },
    b.customer && { text: b.customer.name },
    b.status === 'void' && { text: tr('বাতিল', 'VOID'), bold: true, size: 32 },
    { rule: true },
    ...(b.items ?? []).map((i) => ({ left: `${i.name}${i.qty > 1 ? ` × ${num(i.qty)}` : ''}${i.by_pass ? tr(' (প্যাকেজ থেকে)', ' (from the package)') : ''}`, right: taka(i.unit_price * i.qty) })),
    { rule: true },
    (!!b.discount || !!b.added) && { left: tr('মোট', 'Subtotal'), right: taka(b.subtotal!) },
    ...(b.offers ?? []).map((o) => ({ left: o.kind === 'points' ? tr('পয়েন্ট', 'Points') : o.name, right: '−' + taka(o.amount) })),
    hand > 0 && { left: tr('ছাড়', 'Discount'), right: '−' + taka(hand) },
    !!b.vat && !!b.added && { left: `VAT ${percent(settings.vat.rate)}`, right: taka(b.vat) },
    { left: tr('সর্বমোট', 'Total'), right: taka(b.total!), bold: true },
    !!b.vat && !b.added && { left: tr('এর মধ্যে VAT', 'VAT in it'), right: taka(b.vat) },
    !!b.tips && { left: tr('টিপস', 'Tips'), right: taka(b.tips) },
    ...(b.payments ?? []).filter((p) => p.amount > 0 && p.kind !== 'tip').map((p) => ({ left: methodWord(p.method), right: taka(p.amount) })),
    !!b.refunded && { left: tr('ফেরত', 'Refunded'), right: taka(b.refunded) },
    !!b.due && { left: tr('বকেয়া', 'Due'), right: taka(b.due), bold: true },
    ...(b.cards ?? []).map((c) => ({ box: [`${tr('গিফট কার্ড', 'Gift card')} ${taka(c.value)}`, c.code, ...(c.ends_on ? [tr(`${date(c.ends_on, true)} পর্যন্ত`, `until ${date(c.ends_on, true)}`)] : [])] })),
    { rule: true },
    { text: settings.receipt_note || tr('ধন্যবাদ, আবার আসবেন।', 'Thank you. Please come again.'), space: 6 },
  ]
  return lines.filter((l): l is Line => !!l)
}
export const testLines = (salon: string): Line[] => [{ text: salon, size: 34, bold: true }, { rule: true }, { left: tr('পরীক্ষামূলক প্রিন্ট', 'Test print'), right: taka(125000) }, { left: tr('যুক্তাক্ষর: ক্ষ জ্ঞ ষ্ণ স্ত্র', 'Letters'), right: '১২৩৪৫' }, { rule: true }, { text: tr('লেখা পরিষ্কার এলে প্রিন্টার তৈরি।', 'If this is clear, the printer is ready.') }]

const loaded = (src: string) => new Promise<HTMLImageElement | null>((done) => { const i = new Image(); i.crossOrigin = 'anonymous'; i.onload = () => done(i); i.onerror = () => done(null); i.src = src })

/** Draws the lines in black on white, as wide as the paper. */
export async function draw(lines: Line[], roll: Roll, logo?: string | null): Promise<HTMLCanvasElement> {
  const wide = DOTS[roll]
  const base = roll === '58' ? 24 : 26
  const font = (size: number, bold?: boolean) => `${bold ? 700 : 500} ${size}px "Anek Bangla Variable", "Noto Sans Bengali", sans-serif`
  await Promise.all([document.fonts.load(font(base), 'বিল ৳'), document.fonts.load(font(base, true), 'বিল ৳')])
  const picture = logo ? await loaded(logo) : null
  const canvas = document.createElement('canvas')
  const pen = canvas.getContext('2d', { willReadFrequently: true })!
  const wrap = (text: string, room: number) => {
    const rows: string[] = []
    let row = ''
    for (const word of text.split(/\s+/)) {
      if (row && pen.measureText(`${row} ${word}`).width > room) { rows.push(row); row = word } else row = row ? `${row} ${word}` : word
    }
    return [...rows, row]
  }
  // Once to measure, once to draw: a canvas forgets everything when its size changes.
  const go = (paint: boolean) => {
    let y = 8
    pen.fillStyle = '#000'
    pen.textBaseline = 'alphabetic'
    const text = (value: string, x: number, size: number, align: CanvasTextAlign) => { pen.textAlign = align; if (paint) pen.fillText(value, x, y + size) }
    if (picture) {
      const [h, w] = [96, Math.min(wide * 0.7, (96 * picture.width) / picture.height)]
      if (paint) pen.drawImage(picture, (wide - w) / 2, y, w, (w * picture.height) / picture.width)
      y += h + 6
    }
    for (const line of lines) {
      if ('rule' in line) { y += 9; if (paint) for (let x = 0; x < wide; x += 10) pen.fillRect(x, y, 6, 2); y += 9 }
      else if ('left' in line) {
        const size = line.bold ? base + 3 : base
        pen.font = font(size, line.bold)
        const right = pen.measureText(line.right).width
        wrap(line.left, wide - right - 16).forEach((row, n) => { text(row, 0, size, 'left'); if (!n) text(line.right, wide, size, 'right'); y += Math.round(size * 1.4) })
      } else if ('box' in line) {
        const top = (y += 6)
        pen.font = font(base, true)
        y += 6
        for (const row of line.box) { text(row, wide / 2, base, 'center'); y += Math.round(base * 1.4) }
        y += 6
        if (paint) { pen.lineWidth = 2; pen.strokeRect(1, top, wide - 2, y - top) }
        y += 6
      } else {
        const size = line.size ?? base
        y += line.space ?? 0
        pen.font = font(size, line.bold)
        for (const row of wrap(line.text, wide)) { text(row, wide / 2, size, 'center'); y += Math.round(size * 1.35) }
      }
    }
    return y + 8
  }
  canvas.width = wide
  canvas.height = go(false)
  pen.fillStyle = '#fff'
  pen.fillRect(0, 0, wide, canvas.height)
  go(true)
  return canvas
}

/** Black and white dots in strips the memory of a small printer can hold, then some paper to tear off. */
export function raster(pixels: Uint8ClampedArray, wide: number, high: number, strip = 128): Uint8Array {
  const row = Math.ceil(wide / 8)
  const out: number[] = [0x1b, 0x40]                                        // start afresh
  for (let from = 0; from < high; from += strip) {
    const rows = Math.min(strip, high - from)
    out.push(0x1d, 0x76, 0x30, 0, row & 255, row >> 8, rows & 255, rows >> 8)
    for (let y = from; y < from + rows; y++) {
      for (let b = 0; b < row; b++) {
        let dots = 0
        for (let bit = 0; bit < 8; bit++) {
          const at = (y * wide + b * 8 + bit) * 4
          if (b * 8 + bit < wide && 0.3 * pixels[at]! + 0.59 * pixels[at + 1]! + 0.11 * pixels[at + 2]! < 150) dots |= 0x80 >> bit
        }
        out.push(dots)
      }
    }
  }
  out.push(0x1b, 0x64, 4, 0x1d, 0x56, 0x42, 0)                              // four lines on, and a cut where there is a knife
  return Uint8Array.from(out)
}
export const bytesOf = (canvas: HTMLCanvasElement) => raster(canvas.getContext('2d')!.getImageData(0, 0, canvas.width, canvas.height).data, canvas.width, canvas.height)
