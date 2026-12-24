import { useQuery } from '@tanstack/react-query'
import { MonitorPlay, Play, ReceiptText, RotateCcw, UserRoundPlus, UserX } from 'lucide-react'
import { useEffect, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router'
import { SITE, get, post, put, uuid } from '../lib/api'
import { canDo, memberOf, serviceOf, useBoot, useOnline, useRefresh, useWaiting, workers } from '../lib/boot'
import { clock, minutes, num } from '../lib/format'
import { named, tr } from '../lib/i18n'
import { byLength } from '../lib/money'
import { kept, submit } from '../lib/offline'
import type { Length, Token } from '../lib/types'
import { LENGTHS, lengthWord } from '../lib/words'
import { NOBODY, personBody, personError, PersonPick, ServicePick } from '../parts/pick'
import { Bar, Body } from '../parts/Shell'
import { Button, Choice, cx, Empty, Field, Loaded, Part, Select, Sheet, useToast, useWork } from '../parts/ui'

const Number = ({ n, tone }: { n: string; tone: string }) => <span className={cx('narrow flex size-13 shrink-0 items-center justify-center rounded text-2xl font-bold text-white', tone)}>{n}</span>

export default function Queue() {
  const boot = useBoot()
  const online = useOnline()
  const [query, setQuery] = useSearchParams()
  const [adding, setAdding] = useState(query.get('new') === '1')
  useEffect(() => { if (query.get('new') === '1') { setAdding(true); setQuery({}, { replace: true }) } }, [query])
  const [starting, setStarting] = useState<Token | null>(null)
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const navigate = useNavigate()
  const tokens = useQuery({ queryKey: ['tokens'], queryFn: () => kept('tokens', () => get<{ tokens: Token[] }>('tokens')), refetchInterval: 15_000, retry: false })
  const queued = useWaiting().filter((w) => w.kind === 'token')
  const billed = new Set(useWaiting().filter((w) => w.kind === 'bill').map((w) => w.body.token_uuid))
  const what = (t: Pick<Token, 'services'>) => t.services.map((s) => { const one = serviceOf(boot, s.id); return one ? named(one) + (s.length ? ` (${lengthWord(s.length)})` : '') : '' }).join(', ')
  return (
    <>
      <Bar title={tr('ওয়াক-ইন ও টোকেন', 'Walk-ins')}>
        <Button small icon={MonitorPlay} onClick={() => window.open(`${SITE}/tv/${boot.tv_key}`, '_blank', 'noopener')}><span className="max-sm:hidden">{tr('টিভি স্ক্রিন', 'TV screen')}</span></Button>
      </Bar>
      <Body>
        <Loaded query={tokens}>{({ tokens: all }) => {
          const wait = all.filter((t) => t.status === 'waiting' && !billed.has(t.uuid))
          const now = all.filter((t) => t.status === 'serving')
          const rest = all.filter((t) => t.status === 'done' || t.status === 'left')
          return (
            <>
              <Part title={tr(`অপেক্ষায় ${num(wait.length + queued.length)} জন`, `${wait.length + queued.length} waiting`)} extra={<Button look="main" icon={UserRoundPlus} onClick={() => setAdding(true)}>{tr('টোকেন দিন', 'Give a token')}</Button>}>
                {!wait.length && !queued.length ? <Empty title={tr('কেউ অপেক্ষায় নেই', 'Nobody is waiting')}>{tr('বুকিং ছাড়া কেউ এলে টোকেন দিন। সিরিয়াল ও কত মিনিট লাগবে তা নিজে থেকেই দেখাবে।', 'Give a token to whoever comes without a booking. Their turn and the waiting time are worked out.')}</Empty> : (
                  <ul className="divide-y divide-line border-y border-line bg-white">
                    {wait.map((t) => (
                      <li key={t.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                        <Number n={num(t.number)} tone="bg-wait" />
                        <div className="min-w-44 grow leading-snug"><p className="font-semibold">{t.name || tr('নাম নেই', 'No name')}</p><p className="text-sm text-soft">{what(t)}{t.member_id && ` · ${memberOf(boot, t.member_id)?.name}`}</p></div>
                        <p className={cx('text-sm font-semibold', t.full ? 'text-bad' : 'text-wait')}>{t.full ? tr('আজ আর সময় খালি নেই', 'No free time today') : t.wait === null ? '' : t.wait < 3 ? tr('এখনই বসতে পারবেন', 'Can sit down now') : tr(`আনুমানিক ${minutes(t.wait)}`, `About ${minutes(t.wait)}`)}</p>
                        <div className="flex gap-2">
                          {online ? <Button look="main" small icon={Play} onClick={() => setStarting(t)}>{tr('বসান', 'Seat')}</Button> : <Button look="main" small icon={ReceiptText} onClick={() => navigate(`/bills/new?token=${t.uuid}`)}>{tr('বিল করুন', 'Make the bill')}</Button>}
                          <Button look="quiet" small icon={UserX} busy={busy} disabled={!online} aria-label={tr('চলে গেছেন', 'Has left')} title={tr('চলে গেছেন', 'Has left')} onClick={() => work(async () => { await put(`tokens/${t.id}`, { status: 'left' }); await refresh() })} />
                        </div>
                      </li>
                    ))}
                    {queued.map((w) => (
                      <li key={w.uuid} className="flex flex-wrap items-center gap-4 px-4 py-3">
                        <Number n="–" tone="bg-soft" />
                        <div className="grow leading-snug"><p className="font-semibold">{String(w.show.name || tr('নাম নেই', 'No name'))}</p><p className="text-sm text-soft">{(w.show.services as string[]).join(', ')}</p></div>
                        <p className="text-sm font-semibold text-wait">{w.problem ? tr(w.problem.bn, w.problem.en) : tr('অফলাইন: সংযোগ ফিরলে নম্বর পাবে', 'Offline: gets its number when the internet is back')}</p>
                      </li>
                    ))}
                  </ul>
                )}
              </Part>
              {now.length > 0 && (
                <Part title={tr('কাজ চলছে', 'Being served')}>
                  <ul className="divide-y divide-line border-y border-line bg-white">
                    {now.map((t) => (
                      <li key={t.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
                        <Number n={num(t.number)} tone="bg-run" />
                        <div className="min-w-44 grow leading-snug"><p className="font-semibold">{t.name || tr('নাম নেই', 'No name')}</p><p className="text-sm text-soft">{what(t)} · {t.served_by?.map((m) => memberOf(boot, m)?.name).join(', ')}</p></div>
                        {t.called_at && <p className="text-sm text-run">{tr(`${clock(t.called_at)} থেকে`, `Since ${clock(t.called_at)}`)}</p>}
                        {t.bill_id ? <Button small onClick={() => navigate(`/bills/${t.bill_id}`)}>{tr('বিল দেখুন', 'See the bill')}</Button> : <Button small look="main" icon={ReceiptText} onClick={() => navigate(`/bills/new?booking=${t.booking_id}`)}>{tr('বিল করুন', 'Make the bill')}</Button>}
                      </li>
                    ))}
                  </ul>
                </Part>
              )}
              {rest.length > 0 && (
                <Part title={tr('আজ শেষ হয়েছে', 'Finished today')}>
                  <ul className="divide-y divide-line border-y border-line bg-white text-sm">
                    {rest.map((t) => (
                      <li key={t.id} className="flex min-h-11 items-center gap-3 px-4"><span className="w-9 font-bold">{num(t.number)}</span><span className="grow">{t.name || tr('নাম নেই', 'No name')} <span className="text-soft">{what(t)}</span></span>
                        {t.status === 'left' ? <><span className="text-bad">{tr('চলে গেছেন', 'Left')}</span><Button look="quiet" small icon={RotateCcw} busy={busy} onClick={() => work(async () => { await put(`tokens/${t.id}`, { status: 'waiting' }); await refresh() })}>{tr('ফিরেছেন', 'Came back')}</Button></>
                          : t.bill_id ? <Button look="quiet" small onClick={() => navigate(`/bills/${t.bill_id}`)}>{tr('বিল', 'Bill')}</Button> : <span className="text-soft">{tr('শেষ', 'Done')}</span>}
                      </li>
                    ))}
                  </ul>
                </Part>
              )}
            </>
          )
        }}</Loaded>
      </Body>
      {adding && <Add onClose={() => setAdding(false)} />}
      {starting && <Start token={starting} onClose={() => setStarting(null)} />}
    </>
  )
}

function Add({ onClose }: { onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const say = useToast()
  const [busy, work] = useWork()
  const [key] = useState(uuid)
  const [picked, setPicked] = useState<{ id: number; length: Length | '' }[]>([])
  const [person, setPerson] = useState(NOBODY)
  const [member, setMember] = useState<number | null>(null)
  const names = picked.map((p) => serviceOf(boot, p.id)!)
  const able = workers(boot).filter((m) => names.every((s) => canDo(m, s.id)))
  const save = () => work(async () => {
    const done = await submit<{ token: Token }>('token', { uuid: key, ...personBody(person), services: picked.map((p) => ({ id: p.id, ...(p.length && { length: p.length }) })), member_id: member }, { name: person.name, services: names.map((s) => s.name) }, boot.me.name)
    await refresh()
    say('sent' in done ? tr(`টোকেন নম্বর ${num(done.sent.token.number)}`, `Token number ${done.sent.token.number}`) : tr('ইন্টারনেট নেই। টোকেনটি জমা রইল, সংযোগ ফিরলে নম্বর পাবে।', 'There is no internet. The token is kept and gets its number later.'))
    onClose()
  })
  return (
    <Sheet title={tr('ওয়াক-ইন টোকেন', 'Token for a walk-in')} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} disabled={!picked.length || !!personError(person)} onClick={save}>{tr('টোকেন দিন', 'Give the token')}</Button>}>
      <div className="space-y-5">
        <ServicePick picked={picked.map((p) => p.id)} onPick={(s) => setPicked((all) => (all.some((p) => p.id === s.id) ? all.filter((p) => p.id !== s.id) : [...all, { id: s.id, length: '' }]))} />
        {names.filter(byLength).map((s) => <div key={s.id}><p className="mb-1 text-sm font-medium">{named(s)}</p><Choice small wrap label={tr('চুলের দৈর্ঘ্য', 'Hair length')} value={picked.find((p) => p.id === s.id)!.length} onChange={(length) => setPicked((all) => all.map((p) => (p.id === s.id ? { ...p, length } : p)))} options={LENGTHS.map((l) => ({ value: l as Length | '', label: lengthWord(l) }))} /></div>)}
        <PersonPick value={person} onChange={setPerson} />
        <Field label={tr('কার কাছে', 'With whom')}><Select value={member ?? ''} onChange={(e) => setMember(+e.target.value || null)}><option value="">{tr('যিনি আগে ফাঁকা হবেন', 'Whoever is free first')}</option>{able.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
      </div>
    </Sheet>
  )
}

function Start({ token, onClose }: { token: Token; onClose: () => void }) {
  const boot = useBoot()
  const refresh = useRefresh()
  const [busy, work] = useWork()
  const [member, setMember] = useState<number | null>(token.member_id)
  const [place, setPlace] = useState<number | null>(null)
  const kinds = new Set(token.services.map((s) => serviceOf(boot, s.id)?.place))
  const able = workers(boot).filter((m) => token.services.every((s) => canDo(m, s.id)))
  return (
    <Sheet side={false} title={tr(`টোকেন ${num(token.number)}: বসান`, `Token ${token.number}: seat`)} onClose={onClose} foot={<Button look="main" className="grow" busy={busy} onClick={() => work(async () => { await post(`tokens/${token.id}/start`, { member_id: member, place_id: place }); await refresh(); onClose() })}>{tr('কাজ শুরু করুন', 'Start')}</Button>}>
      <div className="space-y-4">
        <p>{token.name}</p>
        <Field label={tr('কে করবেন', 'Who does it')}><Select value={member ?? ''} onChange={(e) => setMember(+e.target.value || null)}><option value="">{tr('যিনি এখন ফাঁকা', 'Whoever is free now')}</option>{able.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}</Select></Field>
        <Field label={tr('চেয়ার বা রুম', 'Chair or room')}><Select value={place ?? ''} onChange={(e) => setPlace(+e.target.value || null)}><option value="">{tr('যেটি খালি', 'Any free one')}</option>{boot.places.filter((p) => p.is_active && kinds.has(p.kind)).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</Select></Field>
      </div>
    </Sheet>
  )
}
