import type { PluginListenerHandle } from '@capacitor/core'

/** Writes down what is said, in Bangla: with the phone's own speech recognition in the app, with the browser's on the website. */
export interface Ear { stop(): void }
export type Trouble = 'denied' | 'internet' | 'failed'

interface Heard { results: ArrayLike<ArrayLike<{ transcript: string }>> }
interface BrowserEar { lang: string; continuous: boolean; interimResults: boolean; start(): void; stop(): void; onresult: (e: Heard) => void; onerror: (e: { error: string }) => void; onend: () => void }
const Recognition = () => { const w = window as unknown as Record<string, (new () => BrowserEar) | undefined>; return w.SpeechRecognition ?? w.webkitSpeechRecognition }

const plugin = async () => (await import('@capacitor-community/speech-recognition')).SpeechRecognition

export async function canListen(): Promise<boolean> {
  if (!__APP__) return !!Recognition()
  const [{ NATIVE }, speech] = [await import('./app'), await plugin()]
  return NATIVE && speech.available().then((a) => a.available, () => false)
}

/** onText gets everything said so far. onEnd comes once, also when the speaker falls silent. */
export async function listen(onText: (text: string) => void, onEnd: (trouble?: Trouble) => void): Promise<Ear> {
  if (__APP__) return listenApp(onText, onEnd)
  const ear = new (Recognition()!)()
  let trouble: Trouble | undefined
  Object.assign(ear, { lang: 'bn-BD', continuous: true, interimResults: true })
  ear.onresult = (e) => onText(Array.from(e.results, (r) => r[0]!.transcript).join(' ').replace(/\s+/g, ' ').trim())
  ear.onerror = (e) => { if (e.error !== 'no-speech' && e.error !== 'aborted') trouble = e.error === 'not-allowed' || e.error === 'service-not-allowed' ? 'denied' : e.error === 'network' ? 'internet' : 'failed' }
  ear.onend = () => onEnd(trouble)
  ear.start()
  return { stop: () => ear.stop() }
}

async function listenApp(onText: (text: string) => void, onEnd: (trouble?: Trouble) => void): Promise<Ear> {
  const speech = await plugin()
  if ((await speech.requestPermissions()).speechRecognition !== 'granted') { onEnd('denied'); return { stop: () => {} } }
  let over = false
  const heard: PluginListenerHandle[] = []
  const end = (trouble?: Trouble) => {
    if (over) return
    over = true
    // The last words can come just after the end.
    setTimeout(() => { heard.forEach((h) => void h.remove()); onEnd(trouble) }, 400)
  }
  heard.push(await speech.addListener('partialResults', ({ matches }) => { if (matches?.[0]) onText(matches[0]) }))
  heard.push(await speech.addListener('listeningState', ({ status }) => { if (status === 'stopped') end() }))
  speech.start({ language: 'bn-BD', partialResults: true, popup: false, maxResults: 1 }).catch(() => end('failed'))
  return { stop: () => { void speech.stop().catch(() => {}); end() } }
}
