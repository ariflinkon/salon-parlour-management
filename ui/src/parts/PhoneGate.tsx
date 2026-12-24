import { App } from '@capacitor/app'
import { Fingerprint } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { askFinger, byFinger, locked, NATIVE, PATIENCE, ready, tryPin } from '../lib/app'
import { tr } from '../lib/i18n'
import { renewPush } from '../lib/push'
import { Dots, KEY, Keys } from './Keys'
import { Logo } from './Mark'
import { Button, cx } from './ui'

/** Around the pages of the phone app: the lock, the back button of Android, and what a pressed notification opens. */
export default function PhoneGate() {
  const [shut, setShut] = useState(locked)
  const navigate = useNavigate()
  const at = useRef(useLocation())
  at.current = useLocation()
  useEffect(() => {
    void ready()
    let left = 0
    const hooks = [
      App.addListener('appStateChange', ({ isActive }) => { if (!isActive) left = Date.now(); else if (left && Date.now() - left > PATIENCE && locked()) setShut(true) }),
      App.addListener('backButton', () => {
        const top = [...document.querySelectorAll('dialog[open]')].at(-1)
        // Whatever lies on top closes first; the lock does not. On the first page the app steps back and stays as it is.
        if (top) top.dispatchEvent(new Event('cancel', { cancelable: true }))
        else if (at.current.pathname !== '/') { if (history.state?.idx > 0) navigate(-1); else navigate('/') } else void App.minimizeApp()
      }),
    ]
    if (NATIVE && (__FCM__ || /iPhone|iPad/.test(navigator.userAgent))) {
      void import('@capacitor/push-notifications').then(({ PushNotifications }) => { hooks.push(PushNotifications.addListener('pushNotificationActionPerformed', ({ notification }) => { const path = notification.data?.path; if (typeof path === 'string' && /^[a-z/-]*$/.test(path)) navigate(`/${path}`) })) })
      void renewPush()
    }
    return () => hooks.forEach((h) => void h.then((x) => x.remove()))
  }, [])
  return shut ? <LockScreen onOpen={() => setShut(false)} /> : null
}

function LockScreen({ onOpen }: { onOpen: () => void }) {
  const box = useRef<HTMLDialogElement>(null)
  const [pin, setPin] = useState('')
  const [wrong, setWrong] = useState(false)
  const finger = () => void askFinger(tr('অ্যাপ খুলতে আঙুলের ছাপ দিন', 'Open the app'), tr('PIN দেব', 'Use the PIN')).then((yes) => { if (yes) onOpen() })
  useEffect(() => { box.current!.showModal(); box.current!.focus(); if (byFinger()) finger(); return () => box.current?.close() }, [])
  const go = async () => {
    if (pin.length < 4) return
    const right = await tryPin(pin)
    if (right === null) return location.assign('/')                        // too many: signed out
    if (right) return onOpen()
    setWrong(true)
    setPin('')
  }
  return (
    <dialog ref={box} tabIndex={-1} onCancel={(e) => e.preventDefault()} className="fixed inset-0 h-dvh max-h-none w-screen max-w-none bg-ground p-0 text-ink outline-none open:grid open:grid-rows-[auto_1fr]">
      <div className="bg-brand px-5 pt-[calc(0.75rem+env(safe-area-inset-top))] pb-3 text-white"><Logo dark /></div>
      <div className="mx-auto w-full max-w-xs self-center px-2 pb-[env(safe-area-inset-bottom)]">
        <h1 className="text-center text-xl">{tr('অ্যাপ লক করা আছে', 'The app is locked')}</h1>
        <Dots n={pin.length} />
        <p role="alert" className="mb-3 min-h-6 text-center text-sm font-medium text-bad">{wrong && tr('PIN ঠিক নেই। ৫ বার ভুল হলে আবার লগইন করতে হবে।', 'Wrong PIN. After 5 wrong tries you have to sign in again.')}</p>
        <Keys pin={pin} onPin={(p) => { setWrong(false); setPin(p) }} onGo={() => void go()} corner={byFinger() ? <button type="button" className={cx(KEY, 'text-brand')} aria-label={tr('আঙুলের ছাপ বা চেহারা', 'Fingerprint or face')} onClick={finger}><Fingerprint size={28} aria-hidden /></button> : <span className={KEY} />} />
        <Button look="main" className="mt-4 min-h-13 w-full text-lg" disabled={pin.length < 4} onClick={() => void go()}>{tr('খুলুন', 'Open')}</Button>
      </div>
    </dialog>
  )
}
