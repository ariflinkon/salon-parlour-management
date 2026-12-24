import { Capacitor } from '@capacitor/core'
import { CapacitorSQLite, SQLiteConnection } from '@capacitor-community/sqlite'
import type { Box } from './box'

/** The file is encrypted with a secret made on this phone, which the plugin keeps in the Keystore or the Keychain. Null where there is no SQLite: the app tried out in a browser. */
export function phoneBox(): Promise<Box> | null {
  return Capacitor.isNativePlatform() ? open() : null
}

async function open(): Promise<Box> {
  const all = new SQLiteConnection(CapacitorSQLite)
  if (!(await all.isSecretStored()).result) await all.setEncryptionSecret(Array.from(crypto.getRandomValues(new Uint8Array(32)), (b) => b.toString(16).padStart(2, '0')).join(''))
  // After the page was loaded again the plugin still holds the old connection. This closes it.
  await all.checkConnectionsConsistency().catch(() => {})
  const db = (await all.isConnection('salon', false)).result ? await all.retrieveConnection('salon', false) : await all.createConnection('salon', true, 'secret', 1, false)
  await db.open()
  await db.execute('CREATE TABLE IF NOT EXISTS keep (name TEXT PRIMARY KEY NOT NULL, value TEXT NOT NULL); CREATE TABLE IF NOT EXISTS outbox (uuid TEXT PRIMARY KEY NOT NULL, value TEXT NOT NULL);')
  const rows = async (sql: string, values: string[] = []) => ((await db.query(sql, values)).values ?? []).map((r: { value: string }) => JSON.parse(r.value))
  return {
    keep: (key, value) => db.run('INSERT OR REPLACE INTO keep (name, value) VALUES (?, ?)', [key, JSON.stringify(value)]),
    kept: async (key) => (await rows('SELECT value FROM keep WHERE name = ?', [key]))[0],
    forget: () => db.run('DELETE FROM keep', []),
    waiting: () => rows('SELECT value FROM outbox'),
    put: (row) => db.run('INSERT OR REPLACE INTO outbox (uuid, value) VALUES (?, ?)', [row.uuid, JSON.stringify(row)]),
    drop: (uuid) => db.run('DELETE FROM outbox WHERE uuid = ?', [uuid]),
  }
}
