import { ApiError } from './api'
import { base64, Paper, PLATFORM } from './app'
import type { Roll } from './roll'

/** The Bluetooth printer of this phone. Android talks to the paired ones as nearly all of them expect (classic serial); an iPhone can only use those with Bluetooth LE. */
export interface Printer { id: string; name: string; roll: Roll }
const KEY = 'salon_printer'

export function printer(): Printer | null {
  try { return JSON.parse(localStorage.getItem(KEY) ?? 'null') } catch { return null }
}
export const keepPrinter = (p: Printer | null) => (p ? localStorage.setItem(KEY, JSON.stringify(p)) : localStorage.removeItem(KEY))
export const canPrint = () => PLATFORM !== 'web'

const failed = (code: string, bn: string, en: string) => new ApiError(1, code, bn, en)
const told = (e: unknown) => {
  const code = (e as { code?: string }).code
  if (code === 'DENIED') return failed(code, 'Bluetooth ব্যবহারের অনুমতি দেওয়া হয়নি। ফোনের সেটিংস থেকে অনুমতি দিন।', 'Bluetooth is not allowed. Allow it in the settings of the phone.')
  if (code === 'OFF') return failed(code, 'ফোনের Bluetooth বন্ধ। চালু করে আবার চেষ্টা করুন।', 'Bluetooth is off. Turn it on and try again.')
  return failed('PRINTER', 'প্রিন্টারে পাঠানো যায়নি। প্রিন্টার চালু ও কাছে আছে কি না দেখুন।', 'The printer did not answer. Check that it is on and near.')
}

/** The printers to choose from. An iPhone shows its own window and gives back the chosen one. */
export async function findPrinters(): Promise<{ id: string; name: string }[]> {
  try {
    if (PLATFORM === 'android') return (await Paper.printers()).printers
    const { BleClient } = await import('@capacitor-community/bluetooth-le')
    await BleClient.initialize()
    const one = await BleClient.requestDevice({ optionalServices: SERVICES })
    return [{ id: one.deviceId, name: one.name || 'Printer' }]
  } catch (e) {
    if (/cancel/i.test(String((e as Error).message))) return []
    throw told(e)
  }
}

// The services small receipt printers use, most common first.
const SERVICES = ['000018f0-0000-1000-8000-00805f9b34fb', '0000ff00-0000-1000-8000-00805f9b34fb', '0000ffe0-0000-1000-8000-00805f9b34fb', '0000fee7-0000-1000-8000-00805f9b34fb', '49535343-fe7d-4ae5-8fa9-9fafd205e455', 'e7810a71-73ae-499d-8c15-faa9aef0c3f2']

export async function send(to: Printer, bytes: Uint8Array) {
  try {
    if (PLATFORM === 'android') return await Paper.write({ id: to.id, data: base64(bytes) })
    const { BleClient } = await import('@capacitor-community/bluetooth-le')
    await BleClient.initialize()
    await BleClient.connect(to.id, undefined, { timeout: 10_000 })
    try {
      const services = (await BleClient.getServices(to.id)).sort((a, b) => (SERVICES.indexOf(a.uuid) + 99) % 99 - (SERVICES.indexOf(b.uuid) + 99) % 99)
      const at = services.flatMap((s) => s.characteristics.map((c) => ({ service: s.uuid, ...c }))).find((c) => c.properties.writeWithoutResponse || c.properties.write)
      if (!at) throw new Error('No place to write to.')
      const step = Math.min(180, Math.max(20, (await BleClient.getMtu(to.id).catch(() => 23)) - 3))
      for (let i = 0; i < bytes.length; i += step) {
        const part = new DataView(bytes.slice(i, i + step).buffer)
        // With an answer to each piece the printer sets the pace itself.
        if (at.properties.write) await BleClient.write(to.id, at.service, at.uuid, part)
        else { await BleClient.writeWithoutResponse(to.id, at.service, at.uuid, part); await new Promise((go) => setTimeout(go, 12)) }
      }
    } finally { await BleClient.disconnect(to.id).catch(() => {}) }
  } catch (e) { throw told(e) }
}
