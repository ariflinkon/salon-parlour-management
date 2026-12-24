import { get, post } from './api'

/** Notifications while the app is closed: through the browser on the website, through Google or Apple in the phone app. Everybody allows them for themselves, on each device. */
interface Way { can(): Promise<boolean>; on(): Promise<boolean>; start(): Promise<boolean>; stop(): Promise<void>; address(): Promise<string | null> }
interface Server { key: string; fcm: boolean; apns: boolean }

const bytes = (key: string) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0))
/** Null when there is no service worker: the page then runs from the workshop, not from a server. */
const worker = async () => (await navigator.serviceWorker.getRegistration()) ?? null
const hasPush = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
const subscription = async () => (hasPush() ? (await (await worker())?.pushManager.getSubscription()) ?? null : null)

const browser: Way = {
  /** On an iPhone only once the page is on the home screen. */
  can: async () => hasPush(),
  on: async () => !!(await subscription()),
  address: async () => (await subscription())?.endpoint ?? null,
  async start() {
    const { key } = await get<Server>('push')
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
  },
  async stop() {
    const now = await subscription()
    if (!now) return
    await post('push/leave', { endpoint: now.endpoint })
    await now.unsubscribe()
  },
}

const TOKEN = 'salon_push'
const phone: Way = {
  async can() {
    const { PLATFORM } = await import('./app')
    if (PLATFORM === 'web' || (PLATFORM === 'android' && !__FCM__)) return false
    const server = await get<Server>('push').catch(() => null)
    return !!server && (PLATFORM === 'ios' ? server.apns : server.fcm)
  },
  on: async () => !!localStorage.getItem(TOKEN),
  address: async () => localStorage.getItem(TOKEN),
  async start() {
    const [{ PushNotifications }, { PLATFORM }] = await Promise.all([import('@capacitor/push-notifications'), import('./app')])
    if ((await PushNotifications.requestPermissions()).receive !== 'granted') return false
    if (PLATFORM === 'android') await PushNotifications.createChannel({ id: 'salon', name: 'সেলুনের খবর', importance: 4, visibility: 1 })
    const token = await new Promise<string>((yes, no) => {
      void PushNotifications.addListener('registration', (t) => yes(t.value))
      void PushNotifications.addListener('registrationError', (e) => no(new Error(e.error)))
      setTimeout(() => no(new Error('No token came.')), 20_000)
      void PushNotifications.register()
    })
    await post('push', { kind: PLATFORM === 'ios' ? 'apns' : 'fcm', endpoint: token })
    localStorage.setItem(TOKEN, token)
    return true
  },
  async stop() {
    const token = localStorage.getItem(TOKEN)
    if (token) await post('push/leave', { endpoint: token })
    localStorage.removeItem(TOKEN)
    await import('@capacitor/push-notifications').then((m) => m.PushNotifications.unregister()).catch(() => {})
  },
}

export const push: Way = __APP__ ? phone : browser
/** Google and Apple give a phone a new address now and then. */
export async function renewPush() {
  if (localStorage.getItem(TOKEN) && (await phone.can())) await phone.start().catch(() => {})
}
export const forgetPush = () => localStorage.removeItem(TOKEN)
