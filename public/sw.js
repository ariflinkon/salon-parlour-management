/*
 * Lets the app open without internet. It keeps the page and the built files, never an answer of the API:
 * what the app remembers of the salon it keeps itself, and throws away on signing out.
 */
const KEEP = 'salon-files'
const ROOT = new URL('./', self.location).href
const LIST = ROOT + 'build/manifest.json'
const PAGE = ROOT + '?page'

async function refresh(page) {
  const kept = await caches.open(KEEP)
  const answer = await fetch(LIST, { cache: 'no-cache' })
  if (!answer.ok) return
  const [text, before] = [await answer.text(), await kept.match(LIST).then((r) => r?.text())]
  if (text !== before) {
    const files = new Set(Object.values(JSON.parse(text)).flatMap((f) => [f.file, ...(f.css ?? []), ...(f.assets ?? [])]).map((f) => ROOT + 'build/' + f))
    const have = new Set((await kept.keys()).map((r) => r.url))
    await kept.addAll([...files].filter((f) => !have.has(f)))
    for (const url of have) if (url.startsWith(ROOT + 'build/') && !files.has(url) && url !== LIST) await kept.delete(url)
    await kept.put(LIST, new Response(text))
  }
  // The page last, so it never points to files that are not there.
  const fresh = page ?? (await fetch(ROOT))
  if (fresh.ok) await kept.put(PAGE, new Response(await fresh.text(), { headers: { 'Content-Type': 'text/html; charset=utf-8' } }))
}

self.addEventListener('install', (e) => e.waitUntil(refresh().then(() => self.skipWaiting())))
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()))
// What the owner is told while the app is closed. A press opens the page it is about.
self.addEventListener('push', (e) => {
  const { title, text, url, tag } = e.data?.json() ?? {}
  if (title) e.waitUntil(self.registration.showNotification(title, { body: text, tag, data: url }))
})
self.addEventListener('notificationclick', (e) => {
  e.notification.close()
  const url = String(e.notification.data ?? '')
  if (!url.startsWith(ROOT)) return
  e.waitUntil(self.clients.matchAll({ type: 'window' }).then((open) => open[0]?.navigate(url).then((c) => c?.focus()) ?? self.clients.openWindow(url)))
})
self.addEventListener('fetch', (e) => {
  const { request } = e
  if (request.method !== 'GET' || !request.url.startsWith(ROOT)) return
  const path = request.url.slice(ROOT.length)
  if (path.startsWith('build/')) {
    e.respondWith(caches.match(request.url).then((r) => r ?? fetch(request)))
  } else if (request.mode === 'navigate' && !/^(api|site|login|sso|demo)\b/.test(path)) {
    e.respondWith(fetch(request).then((r) => {
      if (r.ok && !r.redirected) e.waitUntil(refresh(r.clone()).catch(() => {}))
      return r
    }, () => caches.open(KEEP).then((kept) => kept.match(PAGE)).then((r) => r ?? Response.error())))
  }
})
