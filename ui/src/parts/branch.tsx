import { useQueryClient } from '@tanstack/react-query'
import { post } from '../lib/api'
import { useWaiting } from '../lib/boot'
import { tr } from '../lib/i18n'
import type { BranchRow } from '../lib/types'
import { useToast, useWork } from './ui'

/** Goes to another branch on this device. What has not been sent yet belongs to the branch it was made in, so it goes first. */
export function useEnter() {
  const client = useQueryClient()
  const waiting = useWaiting()
  const say = useToast()
  const [busy, work] = useWork()
  const enter = (b: BranchRow) => work(async () => {
    if (waiting.length) return say(tr('আগে পাঠানো বাকি কাজগুলো শেষ হতে দিন, তারপর শাখা বদলান।', 'Let the waiting entries be sent first, then change the branch.'), 'bad')
    await post(`branches/${b.id}/enter`)
    await client.invalidateQueries()
    say(tr(`এখন ${b.name} দেখছেন।`, `You are looking at ${b.name} now.`))
  })
  return [busy, enter] as const
}
