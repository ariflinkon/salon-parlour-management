import { useQuery, useQueryClient } from '@tanstack/react-query'
import { createContext, useContext, useEffect, useSyncExternalStore, type ReactNode } from 'react'
import { get, isOnline, onOnline } from './api'
import { getLang, named, onLang } from './i18n'
import { kept, onWaiting, send, startOutbox, waiting, whenSent } from './offline'
import type { Boot, Member, Place, Service } from './types'

const Context = createContext<Boot | null>(null)

export function useBoot(): Boot {
  return useContext(Context)!
}
export const BootProvider = Context.Provider
export const useLang = () => useSyncExternalStore(onLang, getLang)
export const useOnline = () => useSyncExternalStore(onOnline, isOnline)
export const useWaiting = () => useSyncExternalStore(onWaiting, waiting)

export const useBootQuery = () => useQuery({ queryKey: ['boot'], queryFn: () => kept('boot', () => get<Boot>('boot')), staleTime: 60_000, refetchInterval: 5 * 60_000, retry: false })

/** Everything that a change may have touched is asked again. */
export function useRefresh() {
  const client = useQueryClient()
  return () => client.invalidateQueries()
}

export function Sync({ boot, children }: { boot: Boot; children: ReactNode }) {
  const refresh = useRefresh()
  const desk = boot.me.role !== 'staff'
  useEffect(() => {
    if (!desk) return
    whenSent(() => void refresh())
    void startOutbox(boot)
    const timer = setInterval(() => { if (waiting().some((w) => !w.problem)) void send() }, 12_000)
    const back = () => void send()
    window.addEventListener('online', back)
    return () => { clearInterval(timer); window.removeEventListener('online', back) }
    // Once for each salon and person.
  }, [boot.branch.id, boot.me.id])
  return children
}

// ---------------------------------------------------------------- lookups

export const isDesk = (boot: Boot) => boot.me.role !== 'staff'
export const isBoss = (boot: Boot) => boot.me.role === 'owner' || boot.me.role === 'manager'
/** Whether this person settles the wages of others. */
export const paysStaff = (boot: Boot) => boot.me.pays
export const isOwner = (boot: Boot) => boot.me.role === 'owner'
export const memberOf = (boot: Boot, id: number | null | undefined): Member | undefined => boot.members.find((m) => m.id === id)
export const serviceOf = (boot: Boot, id: number | null | undefined): Service | undefined => boot.services.find((s) => s.id === id)
/** A booking keeps the name of its day; in English the name of the list is shown if it has one. */
export const itemName = (boot: Boot, i: { service_id: number | null; name: string }) => { const s = serviceOf(boot, i.service_id); return s ? named({ name: i.name, name_en: s.name_en }) : i.name }
export const placeOf = (boot: Boot, id: number | null | undefined): Place | undefined => boot.places.find((p) => p.id === id)
export const workers = (boot: Boot) => boot.members.filter((m) => m.is_active && m.takes_bookings)
/** An empty list means the person does everything. */
export const canDo = (m: Member, service: number) => m.service_ids.length === 0 || m.service_ids.includes(service)
/** How much this person may give away, in hundredths of a percent. The owner has no limit. */
export const levelLimit = (boot: Boot): number | null => (boot.me.role === 'manager' || boot.me.role === 'reception' ? boot.settings.discount_limit[boot.me.role] : null)
