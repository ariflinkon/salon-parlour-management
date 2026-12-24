import { ApiError, post } from './api'
import { box } from './box'
import type { Boot } from './types'

/**
 * Bills, walk-ins and bookings go on without internet. They wait here with the uuid they were made with, so sending one twice makes one.
 * A bill or a walk-in counts at once. A booking only asks: another device may have taken the time, so it is "waiting" until it was sent.
 */
export type Kind = 'bill' | 'token' | 'booking'
export interface Waiting {
  uuid: string
  kind: Kind
  /** The branch it was made in. Another salon on this device never sends it. */
  branch: number
  body: Record<string, unknown>
  /** What the screens show of it until it is sent. */
  show: Record<string, unknown>
  made_at: string
  by: string
  problem?: { code: string; bn: string; en: string }
}

// ---------------------------------------------------------------- what was seen last

/** Asks the server; without internet gives what it said last time. */
export async function kept<T extends object>(key: string, ask: () => Promise<T>): Promise<T & { stale?: true }> {
  try {
    const fresh = await ask()
    box().then((b) => b.keep(key, fresh)).catch(() => {})
    return fresh
  } catch (e) {
    if (!(e instanceof ApiError) || !e.offline) throw e
    const old = await box().then((b) => b.kept(key)).catch(() => undefined)
    if (old === undefined) throw e
    return { ...(old as T), stale: true }
  }
}
/** On signing out nothing of the salon stays on the device, except what still has to be sent. */
export const forget = () => box().then((b) => b.forget()).catch(() => {})

// ---------------------------------------------------------------- what waits to be sent

let list: Waiting[] = []
let branch = 0
const listeners = new Set<() => void>()
const tell = () => listeners.forEach((call) => call())
export const waiting = () => list
export function onWaiting(call: () => void) {
  listeners.add(call)
  return () => { listeners.delete(call) }
}
async function read() {
  const all = await box().then((b) => b.waiting()).catch(() => [] as Waiting[])
  list = all.filter((w) => w.branch === branch).sort((a, b) => a.made_at.localeCompare(b.made_at))
  tell()
}

export async function startOutbox(boot: Boot) {
  branch = boot.branch.id
  await read()
  void send()
}

const PATHS: Record<Kind, string> = { bill: 'bills', token: 'tokens', booking: 'bookings' }

/** Sends now, or keeps it when there is no internet. */
export async function submit<T>(kind: Kind, body: Record<string, unknown> & { uuid: string }, show: Record<string, unknown>, by: string): Promise<{ sent: T } | { kept: Waiting }> {
  try {
    return { sent: await post<T>(PATHS[kind], body) }
  } catch (e) {
    if (!(e instanceof ApiError) || !e.offline) throw e
    const made_at = new Date().toISOString()
    const row: Waiting = { uuid: body.uuid, kind, branch, show, made_at, by, body: kind === 'bill' ? { ...body, offline: true, issued_at: made_at } : body }
    await (await box()).put(row)
    await read()
    return { kept: row }
  }
}

let sending = false
let after = () => {}
export const whenSent = (call: () => void) => { after = call }

/** In the order they were made. Stops when the internet is gone again; what the server refuses stays with its reason, for a person to decide. */
export async function send() {
  if (sending || !branch) return
  sending = true
  let sent = 0
  try {
    await read()
    for (const row of list.filter((w) => !w.problem)) {
      try {
        await post(PATHS[row.kind], row.body)
        await (await box()).drop(row.uuid)
        sent++
      } catch (e) {
        if (!(e instanceof ApiError) || e.offline || [401, 402, 419, 429].includes(e.status) || e.status >= 500) break
        await (await box()).put({ ...row, problem: { code: e.code, bn: e.bn, en: e.en } })
      }
    }
  } finally {
    sending = false
    await read()
    sent && after()
  }
}
export async function again(row: Waiting) {
  const { problem: _, ...rest } = row
  await (await box()).put(rest)
  await send()
}
export async function drop(uuid: string) {
  await (await box()).drop(uuid)
  await read()
}
