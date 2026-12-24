import { openDB, type DBSchema } from 'idb'
import type { Waiting } from './offline'

/** Where a device keeps what was seen last and what waits to be sent: IndexedDB in a browser, an encrypted SQLite file in the phone app. */
export interface Box {
  keep(key: string, value: unknown): Promise<unknown>
  kept(key: string): Promise<unknown>
  forget(): Promise<unknown>
  waiting(): Promise<Waiting[]>
  put(row: Waiting): Promise<unknown>
  drop(uuid: string): Promise<unknown>
}
interface Schema extends DBSchema {
  keep: { key: string; value: unknown }
  outbox: { key: string; value: Waiting }
}

async function browserBox(): Promise<Box> {
  const db = await openDB<Schema>('salon', 1, { upgrade: (d) => { d.createObjectStore('keep'); d.createObjectStore('outbox', { keyPath: 'uuid' }) } })
  return {
    keep: (key, value) => db.put('keep', value, key), kept: (key) => db.get('keep', key), forget: () => db.clear('keep'),
    waiting: () => db.getAll('outbox'), put: (row) => db.put('outbox', row), drop: (uuid) => db.delete('outbox', uuid),
  }
}

let opened: Promise<Box> | null = null
export const box = () => (opened ??= (__APP__ ? import('./sqlite').then((m) => m.phoneBox() ?? browserBox()) : browserBox()).catch((e) => { opened = null; throw e }))
