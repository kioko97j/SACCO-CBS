import { useState } from 'react'
import { ArrowDownToLine, ArrowUpFromLine, Check, DoorClosed, DoorOpen, KeyRound, Printer, Plus } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { api, errorMessage } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { datetime, money } from '../../lib/format'
import { Badge, Button, Card, Field, KV, Loading, Modal, PageHeader, Pagination, Stat, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormGrid, FormModal, ListCard, memberCol, toBody, useSubmit } from '../../components/forms'
import { SlipLines, SlipModal, SlipSection, Signatures, amountInWords } from '../../components/print'

/** Denomination count grid; value = { "1000": qty, ... } */
function Denominations({ list, value, onChange }) {
  const total = Object.entries(value || {}).reduce((s, [d, q]) => s + +d * (+q || 0), 0)
  return (
    <div>
      <div className="grid grid-cols-5 gap-2">
        {list.map((d) => (
          <label key={d} className="block">
            <span className="text-[11px] text-slate-500">{d >= 50 ? `KES ${d}` : `${d} coin`}</span>
            <input type="number" min="0" className="input px-2 py-1 text-right" value={value?.[d] ?? ''} onChange={(e) => onChange({ ...value, [d]: e.target.value === '' ? undefined : +e.target.value })} />
          </label>
        ))}
      </div>
      <div className="mt-2 text-right text-sm">Counted total <b>{money(total)}</b></div>
    </div>
  )
}
const clean = (d) => Object.fromEntries(Object.entries(d || {}).filter(([, q]) => q > 0))

function Receipt({ id, onClose }) {
  const { data: r } = useGet(`/teller/receipts/${id}`)
  return (
    <Modal open onClose={onClose} size="sm" title="Receipt" footer={<Button icon={Printer} onClick={() => window.print()}>Print</Button>}>
      {!r ? <Loading /> : (
        <div className="print-area space-y-2 font-mono text-xs">
          <div className="text-center text-sm font-bold">{r.institution}</div>
          <div className="text-center">{r.type === 'withdrawal' ? 'CASH WITHDRAWAL' : 'CASH DEPOSIT'}</div>
          <hr />
          <KV cols={2} items={[['Receipt', r.receipt_no], ['Date', datetime(r.created_at)], ['Member', `${r.member?.member_no} ${r.member?.first_name} ${r.member?.last_name}`], ['For', r.target_type], ['Amount', money(r.amount)], ['Charge', money(r.charge)], ['Till', r.till?.code], ['Served by', r.user?.name], ['Depositor', r.depositor_name]]} />
          <hr /><div className="text-center text-[10px]">Thank you. Keep this receipt.</div>
        </div>
      )}
    </Modal>
  )
}

export function Counter() {
  const { data, isLoading } = useGet('/teller/my-till')
  const [mode, setMode] = useState('deposit')
  const [receipt, setReceipt] = useState(null)
  const [closing, setClosing] = useState(false)
  const confirmT = useAction('post', '/teller/transfers', { invalidate: ['/teller'] })
  if (isLoading) return <Loading />
  if (!data.till) return <Card className="mx-auto mt-10 max-w-lg text-center text-sm text-slate-600">{data.message}</Card>
  const { till, session, summary } = data
  const isOpen = till.status === 'open'
  return (
    <div className="space-y-5">
      <PageHeader crumbs="Teller · Operations" title={<span className="flex items-center gap-3">Teller Counter · Till {till.code} <Badge value={till.status} /></span>} subtitle={`${till.branch?.name} · cash limit ${money(till.max_cash)}`}
        actions={isOpen && <Button variant="secondary" icon={DoorClosed} onClick={() => setClosing(true)}>Close till</Button>} />
      <div className="grid gap-4 sm:grid-cols-4">
        <Stat label="Cash in till" value={money(till.balance)} tone={+till.balance > +till.max_cash ? 'bad' : 'default'} sub={+till.balance > +till.max_cash ? 'Above limit: transfer excess to vault' : undefined} />
        <Stat label="Deposits today" value={money(summary.deposits)} /><Stat label="Withdrawals today" value={money(summary.withdrawals)} /><Stat label="Transactions" value={summary.count} />
      </div>
      {data.incoming_transfers.length > 0 && (
        <Card title="Incoming cash transfers (confirm after counting)" bodyClass="">
          <Table dense columns={[{ key: 'from_type', label: 'From' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'created_at', label: 'Sent', type: 'datetime' }, { key: '_a', label: '', render: (t) => <Button size="sm" icon={Check} onClick={() => confirmT.mutate({ _url: `/teller/transfers/${t.id}/confirm` })}>Confirm receipt</Button> }]} rows={data.incoming_transfers} />
        </Card>
      )}
      {!isOpen ? <OpenTill list={data.denominations} session={session} /> : (
        <div className="grid gap-5 xl:grid-cols-[1fr_1.2fr]">
          <Card>
            <Tabs tabs={[['deposit', 'Cash deposit'], ['withdraw', 'Cash withdrawal']]} value={mode} onChange={setMode} />
            {mode === 'deposit' ? <DepositForm key="d" list={data.denominations} onDone={setReceipt} /> : <WithdrawForm key="w" list={data.denominations} limit={data.limits} onDone={setReceipt} />}
          </Card>
          <Card title="Today's transactions" bodyClass="max-h-[36rem] overflow-y-auto">
            <Table dense onRowClick={(t) => setReceipt(t.id)} columns={[{ key: 'receipt_no', label: 'Receipt' }, memberCol(), { key: 'type', label: 'Type' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'large_cash_flag', label: 'Large', render: (t) => t.large_cash_flag ? <Badge color="amber">CTR</Badge> : '' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.transactions} empty="No transactions yet" />
          </Card>
        </div>
      )}
      {receipt && <Receipt id={receipt} onClose={() => setReceipt(null)} />}
      {closing && <CloseTill list={data.denominations} expected={till.balance} onClose={() => setClosing(false)} />}
    </div>
  )
}

function OpenTill({ list, session }) {
  const [d, setD] = useState({})
  const open = useAction('post', '/teller/open', { invalidate: ['/teller'] })
  return (
    <Card title="Open till" className="max-w-2xl">
      <p className="mb-3 text-sm text-slate-500">Count the opening cash by denomination. {session && `Last session closed with ${money(session.counted_closing)} (difference ${money(session.difference)}).`}</p>
      <Denominations list={list} value={d} onChange={setD} />
      <div className="mt-4 flex justify-end"><Button icon={DoorOpen} loading={open.isPending} onClick={() => open.mutate({ denominations: clean(d) })}>Open till</Button></div>
    </Card>
  )
}

function CloseTill({ list, expected, onClose }) {
  const [d, setD] = useState({})
  const [ret, setRet] = useState(true)
  const close = useAction('post', '/teller/close', { invalidate: ['/teller'], onSuccess: onClose })
  return (
    <Modal open onClose={onClose} size="lg" title="Close till & cash count" footer={<><label className="mr-auto flex items-center gap-2 text-sm"><input type="checkbox" checked={ret} onChange={(e) => setRet(e.target.checked)} className="accent-brand-700" />Return cash to vault</label><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={close.isPending} onClick={() => close.mutate({ denominations: clean(d), return_to_vault: ret })}>Close till</Button></>}>
      <p className="mb-3 text-sm text-slate-500">System expects <b>{money(expected)}</b>. Shortages and excesses post to suspense and need supervisor approval.</p>
      <Denominations list={list} value={d} onChange={setD} />
    </Modal>
  )
}

function DepositForm({ list, onDone }) {
  const [v, setV] = useState({ target: { target: 'default' } })
  const [k, setK] = useState(0)
  const [denoms, setDenoms] = useState({})
  const set = (a, b) => setV((s) => ({ ...s, [a]: b }))
  const fields = [{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'target', label: 'Deposit to', type: 'target', memberFrom: 'member_id' }, { name: 'amount', label: 'Amount', type: 'money', required: true },
    { name: 'depositor_name', label: 'Depositor name (if not member)' }, { name: 'depositor_id_no', label: 'Depositor ID no' }, { name: 'source_of_funds', label: 'Source of funds (required above CTR threshold)', span: 2 }]
  const { submit, busy, errors } = useSubmit({ url: '/teller/deposit', invalidate: ['/teller', '/accounts', '/loans'], onDone: (d) => { onDone(d.transaction.id); setV({ target: { target: 'default' } }); setDenoms({}); setK(k + 1) } })
  return (
    <div key={k} className="space-y-4">
      <FormGrid fields={fields} values={v} set={set} errors={errors} />
      <details className="rounded-md border border-slate-200 p-3"><summary className="cursor-pointer text-sm text-slate-600">Denominations (optional)</summary><div className="mt-3"><Denominations list={list} value={denoms} onChange={setDenoms} /></div></details>
      <div className="flex justify-end"><Button icon={ArrowDownToLine} loading={busy} onClick={() => submit({ ...toBody(fields, v), denominations: Object.keys(clean(denoms)).length ? clean(denoms) : undefined })}>Receive deposit</Button></div>
    </div>
  )
}

function WithdrawForm({ list, limit, onDone }) {
  const [v, setV] = useState({})
  const [k, setK] = useState(0)
  const [quote, setQuote] = useState(null)
  const [denoms, setDenoms] = useState({})
  const set = (a, b) => { setV((s) => ({ ...s, [a]: b })); setQuote(null) }
  const fields = [{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'Savings account', type: 'account', productType: 'savings', memberFrom: 'member', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }]
  const { submit, busy, errors } = useSubmit({ url: '/teller/withdraw', invalidate: ['/teller', '/accounts'], onDone: (d) => { d.transaction && onDone(d.transaction.id); setV({}); setDenoms({}); setK(k + 1) } })
  const getQuote = async () => {
    try { setQuote((await api.post('/teller/quote-withdrawal', { account_id: v.account_id, amount: v.amount })).data) } catch (e) { setQuote({ error: errorMessage(e) }) }
  }
  return (
    <div key={k} className="space-y-4">
      <FormGrid fields={fields} values={v} set={set} errors={errors} />
      {limit && <p className="text-xs text-slate-500">Your limits: {money(limit.per_transaction)} per transaction, {money(limit.daily)} per day. Larger amounts go to a supervisor for approval.</p>}
      <div className="flex items-center gap-3">
        <Button size="sm" variant="secondary" disabled={!v.account_id || !v.amount} onClick={getQuote}>Check charge</Button>
        {quote && (quote.error ? <span className="text-sm text-rose-600">{quote.error}</span> : <span className="text-sm">Charge <b>{money(quote.charge?.total ?? quote.charge)}</b> · available <b>{money(quote.available)}</b></span>)}
      </div>
      <details className="rounded-md border border-slate-200 p-3"><summary className="cursor-pointer text-sm text-slate-600">Denominations paid out (optional)</summary><div className="mt-3"><Denominations list={list} value={denoms} onChange={setDenoms} /></div></details>
      <Field error={errors.id_verified?.[0]}><label className="flex items-center gap-2 text-sm"><input type="checkbox" className="accent-brand-700" checked={!!v.id_verified} onChange={(e) => set('id_verified', e.target.checked)} />I have verified the member's original ID and signature</label></Field>
      <div className="flex justify-end"><Button icon={ArrowUpFromLine} loading={busy} onClick={() => submit({ account_id: v.account_id, amount: v.amount, id_verified: !!v.id_verified, denominations: Object.keys(clean(denoms)).length ? clean(denoms) : undefined })}>Pay withdrawal</Button></div>
    </div>
  )
}

export function TillManagement() {
  const { data, isLoading } = useGet('/teller/overview')
  const [date, setDate] = useState('')
  const { data: journal } = useGet('/teller/journal', date ? { date } : {})
  if (isLoading) return <Loading />
  return (
    <div className="space-y-5">
      <PageHeader crumbs="Teller · Operations" title="Till Open/Close" subtitle="Supervisor view of all tills, vaults and till sessions. Tellers open and close their own till from the counter." />
      <div className="grid gap-5 xl:grid-cols-2">
        <Card title="Tills" bodyClass=""><Table dense columns={[{ key: 'code', label: 'Till' }, { key: 'user.name', label: 'Teller' }, { key: 'branch.name', label: 'Branch' }, { key: 'balance', label: 'Cash', type: 'money' }, { key: 'max_cash', label: 'Limit', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.tills} /></Card>
        <Card title="Vaults" bodyClass=""><Table dense columns={[{ key: 'name', label: 'Vault' }, { key: 'branch.name', label: 'Branch' }, { key: 'balance', label: 'Cash', type: 'money' }]} rows={data.vaults} /></Card>
      </div>
      <Card title="Till sessions" bodyClass=""><Table dense columns={[{ key: 'till.code', label: 'Till' }, { key: 'user.name', label: 'Teller' }, { key: 'business_date', label: 'Date', type: 'date' }, { key: 'opening_balance', label: 'Opening', type: 'money' }, { key: 'expected_closing', label: 'Expected', type: 'money' }, { key: 'counted_closing', label: 'Counted', type: 'money' }, { key: 'difference', label: 'Difference', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.sessions} /></Card>
      <Card title="Teller journal" bodyClass="" actions={<input type="date" className="input w-auto" value={date} onChange={(e) => setDate(e.target.value)} />}>
        <Table dense columns={[{ key: 'receipt_no', label: 'Receipt' }, { key: 'till.code', label: 'Till' }, { key: 'user.name', label: 'Teller' }, memberCol(), { key: 'type', label: 'Type' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'charge', label: 'Charge', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Time', type: 'datetime' }]} rows={journal?.data} />
      </Card>
    </div>
  )
}

const DENOMS = [1000, 500, 200, 100, 50, 40, 20, 10, 5, 1]
const KINDS = [
  ['bank>vault', 'Bank to Treasury'], ['vault>till', 'Treasury to Teller'], ['till>vault', 'Teller to Treasury'], ['vault>bank', 'Treasury to Bank'], ['vault>vault', 'Treasury to Treasury'],
]

/** Treasury cash management: bank <-> treasury (vault), treasury <-> teller, treasury <-> treasury, with dual control and printed slips. */
export function CashTransfers() {
  const { can, user } = useAuth()
  const [tab, setTab] = useState('pending')
  const [open, setOpen] = useState(false)
  const [slip, setSlip] = useState(null)
  const [range, setRange] = useState({ from: '', to: '' })
  const { data, isLoading } = useGet('/teller/overview')
  const act = useAction('post', '/teller/transfers', { invalidate: ['/teller'] })
  const cat = useGet(tab === 'catalogue' ? '/teller/transfers' : null, { per_page: 100, ...range })
  if (isLoading) return <Loading />
  const pending = data.transfers.filter((t) => t.status === 'pending')
  const cols = [
    { key: 'created_at', label: 'Date', type: 'datetime' }, { key: 'kind', label: 'Transaction', render: (t) => KINDS.find(([k]) => k === `${t.from_type}>${t.to_type}`)?.[1] || 'Transfer' },
    { key: 'from_label', label: 'From' }, { key: 'to_label', label: 'To' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'reference', label: 'Reference' },
    { key: 'status', label: 'Status', type: 'status' },
    { key: '_a', label: '', render: (t) => (
      <div className="flex justify-end gap-1">
        {t.status === 'pending' && can('teller.cash_transfers.create') && t.initiated_by !== user.id && <Button size="sm" icon={Check} onClick={() => act.mutate({ _url: `/teller/transfers/${t.id}/confirm` })}>Receive</Button>}
        {t.status === 'pending' && can('teller.cash_transfers.create') && <Button size="sm" variant="secondary" onClick={() => confirm('Reject this cash transfer?') && act.mutate({ _url: `/teller/transfers/${t.id}/reject` })}>Reject</Button>}
        <Button size="sm" variant="ghost" icon={Printer} onClick={() => setSlip(t.id)} aria-label="Print slip" />
      </div>
    ) },
  ]
  return (
    <div>
      <PageHeader crumbs="Front Office · Treasury" title="Treasury & Cash Management" subtitle="Bank ↔ Treasury ↔ Teller cash under dual control: the receiving custodian counts and confirms. Every movement prints a signed slip."
        actions={can('teller.cash_transfers.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New cash movement</Button>} />
      <div className="mb-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        {data.vaults.map((v) => <Stat key={`v${v.id}`} label={`Treasury · ${v.name}`} value={money(v.balance)} sub={v.branch?.name} />)}
        {data.tills.map((t) => <Stat key={`t${t.id}`} label={`Teller · ${t.code}`} value={money(t.balance)} sub={`${t.user?.name || 'Unassigned'} · ${t.status}`} />)}
      </div>
      <Tabs tabs={[['pending', `Awaiting confirmation (${pending.length})`], ['recent', 'Recent movements'], ['catalogue', 'Fiscal catalogue']]} value={tab} onChange={setTab} />
      {tab === 'catalogue' ? (
        <Card bodyClass="" title="Fiscal catalogue" actions={<div className="flex items-center gap-2 text-xs"><span>From</span><input type="date" className="input w-auto py-0.5" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} /><span>to</span><input type="date" className="input w-auto py-0.5" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} /></div>}>
          <Table columns={cols} rows={cat.data?.data} loading={cat.isLoading} empty="No cash movements in this period" />
          <Pagination page={cat.data} onPage={() => {}} />
        </Card>
      ) : (
        <Card bodyClass=""><Table columns={cols} rows={tab === 'pending' ? pending : data.transfers} empty={tab === 'pending' ? 'Nothing waiting for confirmation' : 'No cash movements'} /></Card>
      )}
      {open && <TransferForm data={data} onClose={() => setOpen(false)} />}
      {slip && <TransferSlip id={slip} onClose={() => setSlip(null)} />}
    </div>
  )
}

function TransferForm({ data, onClose }) {
  const [v, setV] = useState({ kind: 'bank>vault', tally: 'count', denominations: {} })
  const set = (k, x) => setV((s) => ({ ...s, [k]: x }))
  const [from, to] = v.kind.split('>')
  const total = Object.entries(v.denominations || {}).reduce((s, [d, q]) => s + +d * (+q || 0), 0)
  const amount = v.tally === 'count' ? total : +v.amount || 0
  const { submit, busy, errors } = useSubmit({ url: '/teller/transfers', invalidate: ['/teller'], onDone: onClose })
  const pick = (type, key) => {
    const opts = type === 'vault' ? data.vaults.map((x) => [x.id, x.name]) : type === 'till' ? data.tills.map((x) => [x.id, `${x.code} · ${x.user?.name || 'unassigned'} (${x.status})`]) : data.banks.map((x) => [x.id, `${x.bank_name} ${x.account_no}`])
    const label = { vault: 'Treasury', till: 'Teller', bank: 'Bank' }[type]
    return (
      <Field label={`${key === 'from_id' ? 'From' : 'To'} ${label} *`} error={errors[key]?.[0]}>
        <select className="input" value={v[key] ?? ''} onChange={(e) => set(key, +e.target.value || null)}>
          <option value="">Select…</option>{opts.map(([id, l]) => <option key={id} value={id}>{l}</option>)}
        </select>
      </Field>
    )
  }
  const go = () => submit({ from_type: from, from_id: v.from_id, to_type: to, to_id: v.to_id, amount, reference: v.reference, denominations: v.tally === 'count' ? clean(v.denominations) : null })
  return (
    <Modal open onClose={onClose} size="lg" title="Cash management" footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button onClick={go} loading={busy} disabled={amount <= 0}>Update</Button></>}>
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Transaction type *" className="sm:col-span-2">
          <select className="input font-semibold text-ofc-700" value={v.kind} onChange={(e) => setV((s) => ({ ...s, kind: e.target.value, from_id: null, to_id: null }))}>
            {KINDS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
          </select>
        </Field>
        {pick(from, 'from_id')}
        {pick(to, 'to_id')}
        <Field label="Reference" hint="Cheque number or anything that identifies the movement"><input className="input" value={v.reference ?? ''} onChange={(e) => set('reference', e.target.value)} /></Field>
        <Field label="Tally">
          <div className="flex gap-4 py-1.5 text-[13px]">
            {[['count', 'Tally by count'], ['total', 'Tally by total']].map(([k, l]) => <label key={k} className="flex items-center gap-1.5"><input type="radio" checked={v.tally === k} onChange={() => set('tally', k)} /> {l}</label>)}
          </div>
        </Field>
        <div className="sm:col-span-2 rounded-[4px] border border-ofc-300 bg-ofc-50 p-3">
          {v.tally === 'count' ? <Denominations list={DENOMS} value={v.denominations} onChange={(d) => set('denominations', d)} />
            : <Field label="Total amount *" error={errors.amount?.[0]}><input type="number" className="input text-right" value={v.amount ?? ''} onChange={(e) => set('amount', e.target.value)} /></Field>}
        </div>
        <div className="sm:col-span-2 text-right text-[13px]">Total amount: <b className="text-ofc-700">KES {money(amount)}</b></div>
      </div>
    </Modal>
  )
}

function TransferSlip({ id, onClose }) {
  const { data: t } = useGet(`/teller/transfers/${id}/slip`)
  if (!t) return null
  const den = t.denominations || {}
  return (
    <SlipModal open onClose={onClose} title="Transaction summary" institution={t.institution} branch={t.branch} heading="Transaction Summary">
      <SlipLines rows={[['Cash Management', t.kind], ['From', t.from_label], ['To', t.to_label]]} />
      {Object.keys(den).length > 0 && (
        <SlipSection title="Denominations">
          <SlipLines rows={DENOMS.map((d) => [`${d}X`, money(d * (den[d] || 0))])} />
        </SlipSection>
      )}
      <div className="mt-2" />
      <SlipLines rows={[['Transaction Amount', money(t.amount)], ['Reference', t.reference || '—'], ['Amount in Words', amountInWords(t.amount)], ['Status', t.status]]} />
      <Signatures names={t.from_type === 'bank' || t.to_type === 'bank' ? ['Head Office', 'Custodian 1', 'Custodian 2', 'Approved By', 'Verified By'] : ['Treasury', 'Teller', 'Custodian 1', 'Custodian 2', 'Verified By']} />
      <div className="mt-3 text-[12px]">Transacted By : {t.initiated_by_name}{t.confirmed_by_name ? `   ·   Confirmed By : ${t.confirmed_by_name}` : ''}</div>
      <div className="mt-1 break-all text-[10px] text-slate-500">Ref #{String(t.id).padStart(8, '0')}-{t.journal_id || 'PENDING'}</div>
    </SlipModal>
  )
}

/** Cash withdrawal requests: a member gives notice for a large withdrawal; a supervisor authorises or rejects it. */
export function WithdrawalNotices() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [decide, setDecide] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Front Office · Treasury" title="Cash Withdrawal Requests" subtitle="Notice for large cash withdrawals so the treasury can order cash. Another officer authorises or rejects each request."
        actions={can('teller.withdrawal_notices.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New request</Button>} />
      <ListCard url="/withdrawal-notices" searchable={false}
        filters={(p, set) => (<>
          <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['pending', 'authorized', 'rejected', 'paid']} placeholder="All statuses" />
          <span className="text-xs text-slate-500">From</span><input type="date" className="input w-auto py-1" value={p.from || ''} onChange={(e) => set('from', e.target.value || undefined)} />
          <span className="text-xs text-slate-500">to</span><input type="date" className="input w-auto py-1" value={p.to || ''} onChange={(e) => set('to', e.target.value || undefined)} />
        </>)}
        columns={[{ key: 'notice_date', label: 'Requested', type: 'date' }, memberCol(), { key: 'account.account_no', label: 'Account' }, { key: 'amount', label: 'Amount', type: 'money' },
          { key: 'available_on', label: 'Available on', type: 'date' }, { key: 'remarks', label: 'Remarks' }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (n) => (
            <div className="flex justify-end gap-1">
              {n.status === 'pending' && can('teller.withdrawal_notices.approve') && <Button size="sm" icon={KeyRound} onClick={() => setDecide(n)}>Authorise / reject</Button>}
              {n.status === 'authorized' && can('teller.withdrawal_notices.create') && <Button size="sm" variant="secondary" onClick={() => setDecide({ ...n, paid: true })}>Mark paid</Button>}
            </div>
          ) }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="New cash withdrawal request" url="/withdrawal-notices" invalidate={['/withdrawal-notices']} submitLabel="Create"
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'Savings account', type: 'account', memberFrom: 'member', productType: 'savings', required: true },
          { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'remarks', label: 'Remarks', type: 'textarea' }]}
        transform={(b) => ({ account_id: b.account_id, amount: b.amount, remarks: b.remarks })} />
      {decide && (
        <FormModal open onClose={() => setDecide(null)} title={decide.paid ? 'Mark request as paid' : 'Authorise cash withdrawal request'} url={`/withdrawal-notices/${decide.id}/decide`} invalidate={['/withdrawal-notices']}
          submitLabel="Update" initial={{ decision: decide.paid ? 'paid' : 'authorized' }}
          fields={[{ name: 'decision', label: 'Option', type: 'select', options: decide.paid ? ['paid'] : ['authorized', 'rejected'], required: true }, { name: 'remarks', label: 'Remarks', type: 'textarea' }]}>
          <KV cols={3} items={[['Member', `${decide.member?.member_no} ${decide.member?.first_name} ${decide.member?.last_name}`], ['Account', decide.account?.account_no], ['Amount', money(decide.amount)]]} />
          <div className="mb-3" />
        </FormModal>
      )}
    </div>
  )
}
