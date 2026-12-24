import { tr } from './i18n'
import type { Brand } from './types'

declare global {
  interface Window { __SALON__?: { base: string; brand: Brand } }
}

/** Where the server is. The page says so itself; the phone app got it when it was built. */
export const BASE: string = window.__SALON__?.base ?? import.meta.env.VITE_BASE ?? ''
export const PATH = __APP__ ? '' : new URL(BASE || '/', location.href).pathname.replace(/\/$/, '')
/** For links that go to customers. */
export const SITE = BASE || location.origin

/** The phone app has no cookie. It keeps its keys itself (lib/app.ts) and sends them along. */
export const keys: { login?: string; device?: string; keep: (name: 'login' | 'device', key: string | null) => Promise<void> } = { keep: async () => {} }
const KEYS: Record<string, 'login' | 'device'> = { join: 'device', pin: 'login', enter: 'login', demo: 'login' }
const head = (): Record<string, string> => ({ 'X-Salon': '1', ...(__APP__ && { 'X-Salon-App': '1', ...(keys.login && { Authorization: `Bearer ${keys.login}` }), ...(keys.device && { 'X-Salon-Device': keys.device }) }) })

export class ApiError extends Error {
  constructor(readonly status: number, readonly code: string, readonly bn: string, readonly en: string, readonly fields: Record<string, string[]> = {}) {
    super(en)
  }
  get text() { return tr(this.bn, this.en) }
  /** The server was not reached at all. */
  get offline() { return this.status === 0 }
}

let online = true
const listeners = new Set<() => void>()
export const isOnline = () => online
export function onOnline(call: () => void) {
  listeners.add(call)
  return () => { listeners.delete(call) }
}
function reached(yes: boolean) {
  if (online === yes) return
  online = yes
  listeners.forEach((call) => call())
}
window.addEventListener('offline', () => reached(false))

let onSignedOut: (path: string) => void = () => {}
export const whenSignedOut = (call: (path: string) => void) => { onSignedOut = call }

type Method = 'GET' | 'POST' | 'PUT' | 'DELETE'

export async function api<T = { ok: true }>(method: Method, path: string, body?: object | FormData): Promise<T> {
  let answer: Response
  try {
    answer = await fetch(`${BASE}/api/${path}`, {
      method, credentials: 'same-origin', signal: AbortSignal.timeout(body instanceof FormData ? 60_000 : 15_000),
      headers: { Accept: 'application/json', ...head(), ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}) },
      body: body instanceof FormData ? body : body && JSON.stringify(body),
    })
  } catch {
    reached(false)
    throw new ApiError(0, 'OFFLINE', 'ইন্টারনেট নেই। সংযোগ ফিরলে আবার চেষ্টা করুন।', 'There is no internet. Try again when it is back.')
  }
  reached(true)
  const data = await answer.json().catch(() => null)
  if (answer.ok && data !== null) {
    if (__APP__ && KEYS[path] && typeof data.key === 'string') await keys.keep(KEYS[path], data.key)
    return data as T
  }
  const error = data?.error
  if (error) {
    if (answer.status === 401 && error.code === 'SIGNED_OUT') onSignedOut(path)
    throw new ApiError(answer.status, error.code, error.bn, error.en)
  }
  if (answer.status === 422) throw new ApiError(422, 'FIELDS', 'কিছু ঘর ঠিকমতো পূরণ হয়নি। দেখে আবার চেষ্টা করুন।', 'Some fields are not right. Check them and try again.', data?.errors ?? {})
  if (answer.status === 404) throw new ApiError(404, 'NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.')
  if (answer.status === 403) throw new ApiError(403, 'NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.')
  if (answer.status === 429) throw new ApiError(429, 'SLOW', 'অনেকবার চেষ্টা হয়েছে। একটু পরে আবার করুন।', 'Too many tries. Wait a little.')
  throw new ApiError(answer.status, 'SERVER', 'সার্ভারে সমস্যা হয়েছে। একটু পরে আবার চেষ্টা করুন।', 'Something went wrong on the server. Try again in a moment.')
}

export const get = <T>(path: string, query: Record<string, string | number | undefined | null | (string | number)[]> = {}) => {
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(query)) {
    if (Array.isArray(value)) value.forEach((v) => params.append(`${key}[]`, String(v)))
    else if (value !== undefined && value !== null && value !== '') params.set(key, String(value))
  }
  return api<T>('GET', path + (params.size ? `?${params}` : ''))
}
export const post = <T = { ok: true }>(path: string, body: object | FormData = {}) => api<T>('POST', path, body)
export const put = <T = { ok: true }>(path: string, body: object = {}) => api<T>('PUT', path, body)
export const del = (path: string) => api('DELETE', path)

export const problem = (e: unknown) => (e instanceof ApiError ? e.text : tr('কাজটি হয়নি। আবার চেষ্টা করুন।', 'That did not work. Try again.'))
/** An iPhone app may lack randomUUID, as its pages have an address of their own kind. */
export const uuid = () => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (+c ^ (crypto.getRandomValues(new Uint8Array(1))[0]! & (15 >> (+c / 4)))).toString(16))

const blob = async (path: string, code: string, bn: string, en: string): Promise<Blob> => {
  const answer = await fetch(`${BASE}/api/${path}`, { credentials: 'same-origin', headers: head(), signal: AbortSignal.timeout(120_000) })
  if (!answer.ok) throw new ApiError(answer.status, code, bn, en)
  return answer.blob()
}
/** A picture that only somebody signed in may see. */
export const picture = (path: string) => blob(path, 'PICTURE', 'ছবিটি দেখা যাচ্ছে না।', 'The picture cannot be shown.')
/** A file for the computer or the phone. */
export const download = async (path: string, name: string) => save(await blob(path, 'FILE', 'ফাইলটি নামানো যায়নি। আবার চেষ্টা করুন।', 'The file could not be downloaded. Try again.'), name)
export async function save(file: Blob, name: string) {
  if (__APP__) return (await import('./app')).give(file, name)
  const link = document.createElement('a')
  link.href = URL.createObjectURL(file)
  link.download = name
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 60_000)
}
