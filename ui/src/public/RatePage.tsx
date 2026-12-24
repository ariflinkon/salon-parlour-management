import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams } from 'react-router'
import { ApiError, get, post } from '../lib/api'
import { dayLabel } from '../lib/format'
import { tr } from '../lib/i18n'
import type { Brand } from '../lib/types'
import { StarPick } from '../parts/Stars'
import { Area, Button, Empty, Field, Loaded, useWork } from '../parts/ui'
import { Frame, type Salon } from './BookPage'

interface Page { brand: Brand; salon: Salon; day: string; done: boolean; open: boolean; items: { id: number; name: string; staff: string[] }[] }
export default function RatePage() {
  const { code } = useParams()
  const page = useQuery({ queryKey: ['rate', code], queryFn: () => get<Page>(`public/r/${code}`), refetchOnWindowFocus: false, retry: (n, e) => n < 2 && !(e instanceof ApiError && e.status === 404) })
  if (page.error instanceof ApiError && page.error.status === 404) return <div className="flex min-h-dvh items-center justify-center p-6"><Empty title={tr('এই লিংকটি পাওয়া যায়নি', 'This link was not found')} /></div>
  return <Loaded query={page}>{(p) => <Frame salon={p.salon} brand={p.brand}><Form p={p} code={code!} again={() => page.refetch()} /></Frame>}</Loaded>
}

function Form({ p, code, again }: { p: Page; code: string; again: () => Promise<unknown> }) {
  const [busy, work] = useWork()
  const [stars, setStars] = useState<Record<number, number>>({})
  const [comment, setComment] = useState('')
  if (p.done) return <div role="status" className="border-l-4 border-ok bg-white px-5 py-4"><p className="text-lg font-semibold text-ok">{tr('ধন্যবাদ, আপনার মতামত পৌঁছেছে।', 'Thank you, your answer has arrived.')}</p><p>{tr('কোনো কাজ ঠিক না হয়ে থাকলে পার্লারে ফোন করে জানাতে পারেন।', 'If something was not right you can also call the salon.')}</p></div>
  if (!p.open) return <Empty title={tr('মতামত দেওয়ার সময় শেষ', 'It is too late to rate this')} />
  return (
    <>
      <h2 className="text-2xl">{tr('কাজ কেমন লাগল?', 'How was it?')}</h2>
      <p className="mb-4 text-soft">{tr(`${dayLabel(p.day)} আপনার যে কাজগুলো হয়েছে। এই মতামত শুধু পার্লার দেখবে।`, `What was done for you on ${dayLabel(p.day)}. Only the salon sees your answer.`)}</p>
      <StarPick items={p.items} value={stars} onChange={setStars} />
      <Field className="mt-5" label={tr('কিছু বলতে চাইলে', 'Anything to add')}><Area rows={3} maxLength={600} value={comment} onChange={(e) => setComment(e.target.value)} /></Field>
      <Button look="main" className="mt-4 w-full" busy={busy} disabled={!Object.keys(stars).length} onClick={() => work(async () => { await post(`public/r/${code}`, { stars, comment: comment.trim() || null }); await again() })}>{tr('মতামত পাঠান', 'Send')}</Button>
    </>
  )
}
