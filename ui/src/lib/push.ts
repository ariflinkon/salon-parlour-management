import { post } from './api'

/** Whether this browser can be told something while the page is closed. On an iPhone only once the page is on the home screen. */
export const canPush = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window

const bytes = (key: string) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0))

/** Null when there is no service worker: the page then runs from the workshop, not from a server. */
const worker = async () => (await navigator.serviceWorker.getRegistration()) ?? null
export const subscription = async () => (canPush() ? (await (await worker())?.pushManager.getSubscription()) ?? null : null)

/** Asks the person, and gives the address of this browser to the server. False when they said no. */
export async function startPush(key: string): Promise<boolean> {
  if ((await Notification.requestPermission()) !== 'granted') return false
  const at = await worker()
  if (!at) return false
  const old = await at.pushManager.getSubscription()
  // A subscription made with another key would never get anything.
  if (old) await old.unsubscribe()
  const made = await at.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: bytes(key) })
  const { endpoint, keys } = made.toJSON()
  try { await post('push', { endpoint, keys }) } catch (e) { await made.unsubscribe(); throw e }
  return true
}
export async function stopPush() {
  const now = await subscription()
  if (!now) return
  await post('push/leave', { endpoint: now.endpoint })
  await now.unsubscribe()
}
