import { Camera } from 'lucide-react'
import { useRef, type ReactNode } from 'react'
import { Button } from './ui'

/** A button that lets one choose or take a picture. */
export function PickPicture({ onPick, busy, small, children }: { onPick: (file: File) => void; busy?: boolean; small?: boolean; children: ReactNode }) {
  const input = useRef<HTMLInputElement>(null)
  return <><input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(e) => { const f = e.target.files?.[0]; e.target.value = ''; f && onPick(f) }} /><Button small={small} icon={Camera} busy={busy} onClick={() => input.current?.click()}>{children}</Button></>
}
