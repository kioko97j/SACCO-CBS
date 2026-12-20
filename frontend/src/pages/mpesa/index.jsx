import { useState } from 'react'
import { FlaskConical, RefreshCw, Search, Send, Undo2, Upload, Wallet, Link2 } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { datetime, money } from '../../lib/format'
import { Badge, Button, Card, KV, Loading, Modal, PageHeader, Stat, Table } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, memberCol } from '../../components/forms'

const txCols = [
  { key: 'trans_id', label: 'Receipt', render: (t) => <b className="font-mono text-xs">{t.trans_id}</b> }, { key: 'trans_time', label: 'Time', type: 'datetime' },
  { key: 'msisdn', label: 'Phone' }, { key: 'payer_name', label: 'Payer' }, { key: 'bill_ref', label: 'Account ref' }, { key: 'amount', label: 'Amount', type: 'money' },
  memberCol(), { key: 'resolved_target', label: 'Posted to' }, { key: 'status', label: 'Status', type: 'status' },
]

function Overview() {
  const { can } = useAuth()
  const { data } = useGet('/mpesa/overview')
  const act = useAction('post', '/mpesa/shortcodes', { invalidate: ['/mpesa'] })
  if (!data) return null
  return (
    <div className="mb-5 space-y-4">
      <div className="grid gap-4 sm:grid-cols-4">
        <Stat label="Received today" value={money(data.today.amount)} sub={`${data.today.count} receipts`} />
        <Stat label="In suspense" value={money(data.suspense.amount)} sub={`${data.suspense.count} unidentified`} tone={data.suspense.count ? 'warn' : 'default'} />
        <Stat label="B2C pending" value={data.b2c_pending} /><Stat label="STK pending" value={data.stk_pending} />
      </div>
      <Card bodyClass="" title="Shortcodes">
        <Table dense columns={[{ key: 'shortcode', label: 'Shortcode' }, { key: 'name', label: 'Name' }, { key: 'type', label: 'Type' }, { key: 'environment', label: 'Environment' },
          { key: 'last_balance', label: 'Last balance', render: (s) => <span className={s.type === 'b2c' && +s.last_balance < data.float_alert ? 'font-semibold text-rose-600' : ''}>{money(s.last_balance)}</span> }, { key: 'balance_checked_at', label: 'Checked', type: 'datetime' }, { key: 'urls_registered_at', label: 'C2B URLs registered', type: 'datetime' },
          { key: '_a', label: '', render: (s) => can('mpesa.mpesa_shortcodes.edit') && <div className="flex justify-end gap-1">
            {s.type !== 'b2c' && <Button size="sm" variant="ghost" icon={Link2} onClick={() => act.mutate({ _url: `/mpesa/shortcodes/${s.id}/register-urls` })}>Register URLs</Button>}
            <Button size="sm" variant="ghost" icon={RefreshCw} onClick={() => act.mutate({ _url: `/mpesa/shortcodes/${s.id}/balance` })}>Balance</Button></div> }]} rows={data.shortcodes} />
      </Card>
    </div>
  )
}

export function Receipts() {
  const { can, user } = useAuth()
  const [sim, setSim] = useState(false)
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="M-Pesa · Operations" title="M-Pesa Receipts" subtitle="Paybill and STK receipts. A paybill payment is credited to the FOSA savings account whose number the member enters as the account. New applicants pay the registration fee with their ID number. Anything else goes to suspense."
        actions={user.institution.mpesa_simulation && can('mpesa.mpesa_reconciliation.create') && <Button variant="secondary" icon={FlaskConical} onClick={() => setSim(true)}>Simulate C2B payment</Button>} />
      <Overview />
      <ListCard url="/mpesa/transactions" onRowClick={(t) => setView(t.id)} filters={(p, set) => <>
        <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['posted', 'suspense', 'allocated', 'refunded', 'duplicate']} placeholder="All statuses" />
        <input type="date" className="input w-auto" value={p.from || ''} onChange={(e) => set('from', e.target.value)} />
        <input type="date" className="input w-auto" value={p.to || ''} onChange={(e) => set('to', e.target.value)} />
      </>} columns={txCols} />
      <FormModal open={sim} onClose={() => setSim(false)} title="Simulate paybill payment (sandbox)" url="/mpesa/simulate" invalidate={['/mpesa', '/accounts', '/loans']} submitLabel="Send" initial={{ msisdn: '254711000001' }}
        fields={[{ name: 'bill_ref', label: 'Account reference', required: true, help: 'FOSA savings account number, e.g. 01ORD00000033, or the ID number for an applicant\'s registration fee' }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'msisdn', label: 'Phone', required: true }, { name: 'name', label: 'Payer name' }]} />
      {view && <TxView id={view} onClose={() => setView(null)} />}
    </div>
  )
}

function TxView({ id, onClose }) {
  const { data: t } = useGet(`/mpesa/transactions/${id}`)
  return (
    <Modal open onClose={onClose} size="lg" title={t ? `Receipt ${t.trans_id}` : 'Receipt'}>
      {!t ? <Loading /> : (
        <div className="space-y-4">
          <KV cols={3} items={[['Amount', money(t.amount)], ['Phone', t.msisdn], ['Payer', t.payer_name], ['Account ref', t.bill_ref], ['Shortcode', t.shortcode], ['Status', <Badge key="s" value={t.status} />], ['Member', t.member ? `${t.member.member_no} ${t.member.first_name} ${t.member.last_name}` : '—'], ['Posted to', t.resolved_target], ['Notes', t.notes]]} />
          {t.journal && <Table dense columns={[{ key: 'gl', label: 'GL', render: (l) => `${l.gl_account.code} ${l.gl_account.name}` }, { key: 'debit', label: 'Debit', type: 'money' }, { key: 'credit', label: 'Credit', type: 'money' }]} rows={t.journal.lines} />}
          <pre className="max-h-48 overflow-auto rounded bg-slate-900 p-3 text-xs text-slate-100">{JSON.stringify(t.raw, null, 2)}</pre>
        </div>
      )}
    </Modal>
  )
}

export function Stk() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const query = useAction('post', '/mpesa/stk', { invalidate: ['/mpesa'] })
  return (
    <div>
      <PageHeader crumbs="M-Pesa · Operations" title="STK Push" subtitle="Prompt the member's phone to pay; the callback posts to the chosen account."
        actions={can('mpesa.stk_push.create') && <Button icon={Send} onClick={() => setOpen(true)}>New STK push</Button>} />
      <ListCard url="/mpesa/stk" columns={[{ key: 'internal_ref', label: 'Ref' }, memberCol(), { key: 'phone', label: 'Phone' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'target_type', label: 'For' }, { key: 'channel', label: 'Channel' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'result_desc', label: 'Result' }, { key: 'mpesa_receipt', label: 'Receipt' }, { key: 'created_at', label: 'Sent', type: 'datetime' },
        { key: '_a', label: '', render: (s) => s.status === 'pending' && can('mpesa.stk_push.create') && <Button size="sm" variant="ghost" icon={Search} onClick={() => query.mutate({ _url: `/mpesa/stk/${s.id}/query` })}>Query</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="STK push" url="/mpesa/stk" invalidate={['/mpesa']} submitLabel="Send prompt" initial={{ target: { target: 'deposit' } }}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'target', label: 'Pay to', type: 'target', memberFrom: 'member_id' }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'phone', label: 'Phone (default: member phone)' }]} />
    </div>
  )
}

export function Suspense() {
  const { can } = useAuth()
  const [tx, setTx] = useState(null)
  const [refund, setRefund] = useState(null)
  return (
    <div>
      <PageHeader crumbs="M-Pesa · Operations" title="M-Pesa Suspense" subtitle="Payments with an unrecognised account reference. Allocate to the right member (maker-checker) or refund." />
      <ListCard url="/mpesa/transactions" params={{ status: 'suspense' }} columns={[...txCols.slice(0, 6), { key: 'created_at', label: 'Age', render: (t) => `${Math.max(0, Math.floor((Date.now() - new Date(t.created_at)) / 864e5))} days` },
        { key: '_a', label: '', render: (t) => can('mpesa.suspense.create') && <div className="flex gap-1"><Button size="sm" onClick={() => setTx(t)}>Allocate</Button><Button size="sm" variant="ghost" icon={Undo2} onClick={() => setRefund(t)}>Refund</Button></div> }]} empty="Suspense is clear" />
      {tx && <Allocate tx={tx} onClose={() => setTx(null)} />}
      {refund && <FormModal open onClose={() => setRefund(null)} title={`Refund ${refund.trans_id} · ${money(refund.amount)}`} url={`/mpesa/transactions/${refund.id}/refund`} invalidate={['/mpesa']} submitLabel="Submit for approval" initial={{ method: 'b2c' }}
        fields={[{ name: 'method', label: 'Method', type: 'select', options: ['b2c', 'reversal'], required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />}
    </div>
  )
}

function Allocate({ tx, onClose }) {
  const { data: sugg = [] } = useGet(`/mpesa/transactions/${tx.id}/suggestions`)
  const [key, setKey] = useState(0)
  const [initial, setInitial] = useState({ target: { target: 'default' } })
  return (
    <FormModal key={key} open onClose={onClose} title={`Allocate ${tx.trans_id} · ${money(tx.amount)}`} url={`/mpesa/transactions/${tx.id}/allocate`} invalidate={['/mpesa']} submitLabel="Submit for approval" initial={initial}
      fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'target', label: 'Post to', type: 'target', memberFrom: 'member_id' }, { name: 'reason', label: 'Reason / evidence', type: 'textarea', required: true }]}>
      <div className="mb-4 rounded-md bg-slate-50 p-3 text-sm">
        <div className="text-xs text-slate-500">From {tx.payer_name} · {tx.msisdn} · ref “{tx.bill_ref}”</div>
        {sugg.length > 0 && <div className="mt-2"><div className="mb-1 text-xs font-semibold text-slate-600">Suggested members</div>
          {sugg.map((m) => <button key={m.id} type="button" onClick={() => { setInitial({ ...initial, member_id: { ...m, name: `${m.first_name} ${m.last_name}` } }); setKey(key + 1) }} className="mr-2 mb-1 rounded-full bg-surface px-2.5 py-1 text-xs ring-1 ring-slate-200 hover:ring-brand-400">{m.member_no} · {m.first_name} {m.last_name} · {m.phone}</button>)}
        </div>}
      </div>
    </FormModal>
  )
}

export function B2c() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const status = useAction('post', '/mpesa/b2c', { invalidate: ['/mpesa'] })
  return (
    <div>
      <PageHeader crumbs="M-Pesa · Operations" title="B2C Payouts" subtitle="Withdrawals to M-Pesa, loan and dividend payouts. Funds are held until the result callback confirms."
        actions={can('mpesa.b2c.create') && <Button icon={Wallet} onClick={() => setOpen(true)}>Withdraw to M-Pesa</Button>} />
      <ListCard url="/mpesa/b2c" filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['pending', 'pending_approval', 'sent', 'success', 'failed', 'reversed']} placeholder="All statuses" />}
        columns={[{ key: 'internal_ref', label: 'Ref' }, memberCol(), { key: 'phone', label: 'Phone' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'charge', label: 'Charge', type: 'money' }, { key: 'originator_type', label: 'For' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'mpesa_receipt', label: 'Receipt' }, { key: 'result_desc', label: 'Result' }, { key: 'created_at', label: 'Created', type: 'datetime' },
          { key: '_a', label: '', render: (b) => ['sent', 'pending'].includes(b.status) && <Button size="sm" variant="ghost" icon={Search} onClick={() => status.mutate({ _url: `/mpesa/b2c/${b.id}/status` })}>Status</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Withdraw savings to M-Pesa" url="/mpesa/withdraw" invalidate={['/mpesa', '/accounts']} submitLabel="Send"
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'Savings account', type: 'account', productType: 'savings', memberFrom: 'member', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }]}
        transform={(b) => ({ account_id: b.account_id, amount: b.amount })} />
    </div>
  )
}

export function Reconciliation() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [status, setStatus] = useState()
  const { data, isLoading } = useGet('/mpesa/reconciliation', status ? { status } : {})
  const recover = useAction('post', '/mpesa/statement', { invalidate: ['/mpesa'] })
  if (isLoading) return <Loading />
  return (
    <div className="space-y-5">
      <PageHeader crumbs="M-Pesa · Operations" title="M-Pesa Reconciliation" subtitle="Upload the Safaricom statement; lines are matched by receipt number. Missing callbacks can be recovered."
        actions={can('mpesa.mpesa_reconciliation.create') && <Button icon={Upload} onClick={() => setOpen(true)}>Upload statement</Button>} />
      <div className="grid gap-4 sm:grid-cols-4">
        {data.summary.map((s) => <Stat key={s.match_status} label={s.match_status.replace(/_/g, ' ')} value={money(s.amount)} sub={`${s.n} lines`} tone={s.match_status === 'matched' ? 'good' : 'warn'} />)}
      </div>
      <Card bodyClass="" title="Statement lines" actions={<FilterSelect value={status} onChange={setStatus} options={['matched', 'missing_in_cbs', 'amount_mismatch', 'recovered']} placeholder="All" />}>
        <Table dense columns={[{ key: 'receipt_no', label: 'Receipt' }, { key: 'completion_time', label: 'Time', type: 'datetime' }, { key: 'details', label: 'Details' }, { key: 'paid_in', label: 'Paid in', type: 'money' }, { key: 'withdrawn', label: 'Withdrawn', type: 'money' }, { key: 'match_status', label: 'Match', type: 'status' },
          { key: '_a', label: '', render: (l) => l.match_status === 'missing_in_cbs' && can('mpesa.mpesa_reconciliation.create') && <Button size="sm" variant="secondary" onClick={() => recover.mutate({ _url: `/mpesa/statement/${l.id}/recover` })}>Recover</Button> }]} rows={data.lines.data} empty="No statement uploaded" />
      </Card>
      <Card bodyClass="" title="In CBS but not on statement">
        <Table dense columns={[{ key: 'trans_id', label: 'Receipt' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Received', render: (t) => datetime(t.created_at) }]} rows={data.missing_in_statement} empty="Nothing outstanding" />
      </Card>
      <FormModal open={open} onClose={() => setOpen(false)} title="Upload M-Pesa statement" url="/mpesa/statement" invalidate={['/mpesa']} submitLabel="Upload"
        fields={[{ name: 'shortcode', label: 'Shortcode', type: 'ref', source: 'mpesa_shortcodes', value_key: 'code', required: true }, { name: 'file', label: 'Statement CSV (Receipt No, Completion Time, Details, Paid In, Withdrawn, Balance)', type: 'file', accept: '.csv,.txt', span: 2 }]} />
    </div>
  )
}


