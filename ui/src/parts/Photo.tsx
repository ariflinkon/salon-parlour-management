import { ImageOff } from 'lucide-react'
import { useEffect, useState } from 'react'
import { picture } from '../lib/api'
import { tr } from '../lib/i18n'
import { cx } from './ui'

/** A locked picture. It is asked for like any other data and never has an address that somebody could pass on. */
export function Photo({ uuid, path = `photos/${uuid}`, alt, className }: { uuid?: string; path?: string; alt: string; className?: string }) {
  const [url, setUrl] = useState<string | null | undefined>()
  useEffect(() => {
    let [on, made] = [true, '']
    picture(path).then((blob) => { if (on) setUrl((made = URL.createObjectURL(blob))) }, () => on && setUrl(null))
    return () => { on = false; if (made) URL.revokeObjectURL(made) }
  }, [path])
  if (url) return <img src={url} alt={alt} className={className} />
  return <span role="img" aria-label={alt} className={cx('flex items-center justify-center bg-[#f1eaed]', url === undefined && 'animate-pulse', className)}>{url === null && <span className="text-center text-xs text-soft"><ImageOff size={20} className="mx-auto" aria-hidden />{tr('দেখা যাচ্ছে না', 'Not shown')}</span>}</span>
}
