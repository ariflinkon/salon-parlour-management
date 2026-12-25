// Name, colours and icon of the Android app and the name of the iPhone app, as the super admin saved them: node brand.mjs https://…/salon
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
const base = (process.argv[2] ?? '').replace(/\/$/, '')
if (!base) throw new Error('Say which server: node brand.mjs https://…/salon')
const answer = await fetch(`${base}/api/door`, { headers: { Accept: 'application/json', 'X-Salon': '1' } })
if (!answer.ok) throw new Error(`The brand did not come: HTTP ${answer.status}`)
const { brand } = await answer.json()
const at = (path) => new URL(path, import.meta.url)
const change = (path, swaps) => { let text = readFileSync(at(path), 'utf8'); for (const [find, put] of swaps) text = text.replace(find, () => put); writeFileSync(at(path), text) }
const name = brand.name.replace(/[<>&"'\\]/g, '').trim()
const colours = { brand: brand.colours.main, brand_deep: brand.colours.deep, accent: brand.colours.accent }
if (!name || Object.values(colours).some((c) => !/^#[0-9a-f]{6}$/i.test(c))) throw new Error('The brand is not whole')
const res = 'android/app/src/main/res/'
change(`${res}values/strings.xml`, ['app_name', 'title_activity_main'].map((k) => [new RegExp(`<string name="${k}">.*?</string>`), `<string name="${k}">${name}</string>`]))
change(`${res}values/colors.xml`, Object.entries(colours).map(([k, c]) => [new RegExp(`<color name="${k}">.*?</color>`), `<color name="${k}">${c}</color>`]))
change('capacitor.config.ts', [[/appName: '.*?'/, `appName: '${name}'`], [/(?<=SplashScreen: \{.*backgroundColor: ')#[0-9a-f]{6}/i, colours.brand]])
const plist = 'ios/App/App/Info.plist'
if (existsSync(at(plist))) change(plist, [[/(?<=<key>CFBundleDisplayName<\/key>\s*<string>).*?(?=<\/string>)/, name]])
// The admin of the shop draws every icon as a PNG of 512 pixels. Without an icon the comb stays, in the colour above.
if (brand.pictures.icon && brand.pictures.app) {
  const file = await fetch(brand.pictures.app)
  if (!file.ok) throw new Error(`The icon did not come: HTTP ${file.status}`)
  mkdirSync(at(`${res}drawable-nodpi`), { recursive: true })
  writeFileSync(at(`${res}drawable-nodpi/brand_icon.png`), Buffer.from(await file.arrayBuffer()))
  for (const icon of ['ic_launcher', 'ic_launcher_round']) {
    writeFileSync(at(`${res}mipmap-anydpi-v26/${icon}.xml`), `<?xml version="1.0" encoding="utf-8"?>
<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@android:color/white" />
    <foreground><inset android:drawable="@drawable/brand_icon" android:inset="22%" /></foreground>
</adaptive-icon>
`)
  }
}
console.log(`${name}, ${colours.brand}${brand.pictures.icon ? ', own icon' : ''}`)
