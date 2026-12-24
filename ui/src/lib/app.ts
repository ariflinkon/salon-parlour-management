import { sha256 } from '@noble/hashes/sha2.js'
import { utf8ToBytes } from '@noble/hashes/utils.js'
import { SecureStorage } from '@aparajita/capacitor-secure-storage'
import { BiometricAuth } from '@aparajita/capacitor-biometric-auth'
import { App } from '@capacitor/app'
import { Browser } from '@capacitor/browser'
import { Capacitor, registerPlugin } from '@capacitor/core'
import { Directory, Filesystem } from '@capacitor/filesystem'
import { Share } from '@capacitor/share'
import { SplashScreen } from '@capacitor/splash-screen'
import { BASE, keys, post } from './api'

/** What only the phone app does: its keys, signing in through the browser of the phone, the lock, files and paper. The website never loads this. */
export const NATIVE = Capacitor.isNativePlatform()
export const PLATFORM = Capacitor.getPlatform() as 'android' | 'ios' | 'web'

/** Our own small plugin: PaperPlugin.java and PaperPlugin.swift. */
export const Paper = registerPlugin<{
  /** The Bluetooth printers paired with this phone. Android only. */
  printers(): Promise<{ printers: { id: string; name: string }[] }>
  write(options: { id: string; data: string }): Promise<void>
  /** The print window of the phone, with this page as it looks on paper. Millimetres; without a height the paper is chosen there. */
  print(options: { name: string; width?: number; height?: number }): Promise<void>
}>('Paper')

const base64 = (bytes: Uint8Array) => { let text = ''; for (let i = 0; i < bytes.length; i += 0x8000) text += String.fromCharCode(...bytes.subarray(i, i + 0x8000)); return btoa(text) }
export { base64 }
const random = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (b) => b.toString(16).padStart(2, '0')).join('')
const read = async (name: string) => SecureStorage.getItem(name).catch(() => null)

// ---------------------------------------------------------------- start

export async function start() {
  await SecureStorage.setKeyPrefix('salon_')
  // A new installation on an iPhone still finds what the one before left in the Keychain. It starts empty.
  if (!localStorage.getItem('salon_here')) { await SecureStorage.clear().catch(() => {}); localStorage.setItem('salon_here', '1') }
  const [login, device, kept] = await Promise.all([read('login'), read('device'), read('lock')])
  if (login) keys.login = login
  if (device) keys.device = device
  keys.keep = async (name, key) => {
    if (key) { keys[name] = key; await SecureStorage.setItem(name, key) } else { delete keys[name]; await SecureStorage.removeItem(name).catch(() => {}) }
  }
  lock = kept ? JSON.parse(kept) : null
  void App.addListener('appUrlOpen', ({ url }) => void back(url))
}
export const ready = () => SplashScreen.hide().catch(() => {})

// ---------------------------------------------------------------- signing in as the owner

/** What is told to the door when it did not work. */
let onBack: (problem: unknown) => void = () => {}
export const whenBack = (call: (problem: unknown) => void) => { onBack = call }

const challenge = (secret: string) => base64(sha256(utf8ToBytes(secret))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')

/** Google and Facebook refuse to sign anybody in inside an app's own window, so the browser of the phone does it and comes back with a code. */
export async function signIn() {
  const secret = random()
  // The phone may close the app while the browser is in front.
  await SecureStorage.setItem('secret', secret)
  await Browser.open({ url: `${BASE}/login?app=${challenge(secret)}` })
}

async function back(url: string) {
  const at = new URL(url)
  if (!url.startsWith('bd.salonparlour.app://in')) return
  void Browser.close().catch(() => {})
  const [code, secret] = [at.searchParams.get('code'), await read('secret')]
  if (!code || !secret) return onBack(null)
  await SecureStorage.removeItem('secret').catch(() => {})
  try {
    await post('enter', { code, secret })
    location.assign('/')
  } catch (e) { onBack(e) }
}
/** The account server has its own sign-in in the browser of the phone, which ends too. */
export const signOutThere = (url: string) => Browser.open({ url })

// ---------------------------------------------------------------- the lock

interface Lock { salt: string; hash: string; finger: boolean }
let lock: Lock | null = null
const TRIES = 5
/** In the background this long, and the app asks again. */
export const PATIENCE = 60_000

const sealed = (salt: string, pin: string) => { let h = utf8ToBytes(salt + pin); for (let i = 0; i < 2000; i++) h = sha256(h); return base64(h) }
export const locked = () => lock !== null
export const byFinger = () => lock?.finger ?? false
export async function setLock(pin: string | null, finger = false) {
  if (pin === null) { lock = null; await SecureStorage.removeItem('lock'); return }
  const salt = random()
  lock = { salt, hash: sealed(salt, pin), finger }
  await SecureStorage.setItem('lock', JSON.stringify(lock))
}
export async function setFinger(finger: boolean) {
  if (!lock) return
  lock = { ...lock, finger }
  await SecureStorage.setItem('lock', JSON.stringify(lock))
}
/** The wrong tries are kept, so closing the app does not start them again. Null when there were too many. */
export async function tryPin(pin: string): Promise<boolean | null> {
  if (!lock || sealed(lock.salt, pin) === lock.hash) { await SecureStorage.removeItem('misses').catch(() => {}); return true }
  const misses = Number((await read('misses')) ?? 0) + 1
  if (misses < TRIES) { await SecureStorage.setItem('misses', String(misses)); return false }
  await SecureStorage.removeItem('misses').catch(() => {})
  await setLock(null)
  await keys.keep('login', null)
  return null
}
export const canFinger = () => BiometricAuth.checkBiometry().then((c) => c.isAvailable, () => false)
export const askFinger = (reason: string, cancel: string) => BiometricAuth.authenticate({ reason, cancelTitle: cancel, androidTitle: reason }).then(() => true, () => false)

// ---------------------------------------------------------------- files

/** Phones have no download folder an app may write to, so the file is handed over: to keep, send or open. */
export async function give(file: Blob, name: string) {
  const { uri } = await Filesystem.writeFile({ path: name, directory: Directory.Cache, data: base64(new Uint8Array(await file.arrayBuffer())) })
  await Share.share({ title: name, files: [uri] }).catch((e: Error) => { if (!/cancel/i.test(e.message)) throw e })
}
