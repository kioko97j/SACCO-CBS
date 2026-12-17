import { useState } from 'react'
import { Download, Scale, Send, Upload } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { download } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { date, money } from '../../lib/format'
import { OptionSelect } from '../../components/pickers'
import { Badge, Button, KV, Loading, Modal, PageHeader, Table } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, memberCol } from '../../components/forms'

export function Statements() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [line, setLine] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Bank Integration · Operations" title="Bank Statements" subtitle="Imported bank lines. Member deposits with a recognisable reference auto-allocate; others go to bank suspense."
        actions={can('bank.bank_statements.create') && <Button icon={Upload} onClick={() => setOpen(true)}>Import statement</Button>} />
      <ListCard url="/bank/lines" filters={(p, set) => <>
        <div className="w-72"><OptionSelect source="bank_accounts" value={p.bank_account_id} onChange={(v) => set('bank_account_id', v)} placeholder="All bank accounts" /></div>
        <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['unmatched', 'matched', 'allocated', 'suspense', 'pending_approval']} placeholder="All statuses" />
      </>} columns={[{ key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'reference', label: 'Reference' }, { key: 'narration', label: 'Narration' }, { key: 'debit', label: 'Debit', type: 'money' }, { key: 'credit', label: 'Credit', type: 'money' }, { key: 'balance', label: 'Balance', type: 'money' }, memberCol(), { key: 'resolved_target', label: 'Posted to' }, { key: 'status', label: 'Status', type: 'status' },
        { key: '_a', label: '', render: (l) => ['unmatched', 'suspense'].includes(l.status) && +l.credit > 0 && can('bank.bank_statements.create') && <Button size="sm" onClick={() => setLine(l)}>Allocate</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Import bank statement" url="/bank/import" invalidate={['/bank']} submitLabel="Import"
        fields={[{ name: 'bank_account_id', label: 'Bank account', type: 'ref', source: 'bank_accounts', required: true }, { name: 'file', label: 'CSV with columns date, reference, narration, debit, credit, balance', type: 'file', accept: '.csv,.txt', span: 2 }]} />
      {line && <FormModal open onClose={() => setLine(null)} title={`Allocate ${line.reference} · ${money(line.credit)}`} url={`/bank/lines/${line.id}/allocate`} invalidate={['/bank']} submitLabel="Submit for approval" initial={{ target: { target: 'default' } }}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'target', label: 'Post to', type: 'target', memberFrom: 'member_id' }]} />}
    </div>
  )
}

export function BankReconciliation() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Bank Integration · Operations" title="Bank Reconciliation" subtitle="Statement balance vs GL with unpresented payments, uncredited deposits and bank-only items; approved by a checker."
        actions={can('bank.bank_reconciliation.create') && <Button icon={Scale} onClick={() => setOpen(true)}>New reconciliation</Button>} />
      <ListCard url="/bank/reconciliations" searchable={false} onRowClick={(r) => setView(r.id)} columns={[{ key: 'bank', label: 'Bank account', render: (r) => `${r.bank_account?.bank_name} ${r.bank_account?.account_no}` }, { key: 'statement_date', label: 'Statement date', type: 'date' }, { key: 'statement_balance', label: 'Statement', type: 'money' }, { key: 'gl_balance', label: 'GL', type: 'money' }, { key: 'difference', label: 'Difference', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Prepare bank reconciliation" url="/bank/reconciliations" invalidate={['/bank']} submitLabel="Prepare"
        fields={[{ name: 'bank_account_id', label: 'Bank account', type: 'ref', source: 'bank_accounts', required: true }, { name: 'statement_date', label: 'Statement date', type: 'date', required: true }, { name: 'statement_balance', label: 'Closing balance per bank statement', type: 'money', required: true }]} />
      {view && <RecView id={view} canSubmit={can('bank.bank_reconciliation.create')} onClose={() => setView(null)} />}
    </div>
  )
}

function RecView({ id, canSubmit, onClose }) {
  const { data: r } = useGet(`/bank/reconciliations/${id}`)
  const submit = useAction('post', `/bank/reconciliations/${id}/submit`, { invalidate: ['/bank'], onSuccess: onClose })
  const itemCols = [{ key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'journal_no', label: 'Journal / ref', render: (x) => x.journal_no || x.reference }, { key: 'narration', label: 'Narration' }, { key: 'debit', label: 'Debit', type: 'money' }, { key: 'credit', label: 'Credit', type: 'money' }]
  return (
    <Modal open onClose={onClose} size="xl" title="Bank reconciliation statement" footer={r?.status === 'draft' && canSubmit && <Button icon={Send} loading={submit.isPending} onClick={() => submit.mutate()}>Submit for approval</Button>}>
      {!r ? <Loading /> : (
        <div className="space-y-5">
          <KV cols={4} items={[['Bank', `${r.bank_account.bank_name} ${r.bank_account.account_no}`], ['Date', date(r.statement_date)], ['Balance per statement', money(r.statement_balance)], ['Balance per GL', money(r.gl_balance)], ['Unexplained difference', <span key="d" className={+r.difference === 0 ? 'text-emerald-700' : 'text-rose-600'}>{money(r.difference)}</span>], ['Status', <Badge key="s" value={r.status} />]]} />
          {[['unpresented_payments', 'Less: unpresented payments (in books, not bank)'], ['uncredited_deposits', 'Add: uncredited deposits (in books, not bank)'], ['bank_only', 'Items in bank not in books']].map(([k, t]) => (
            <div key={k}><h4 className="mb-1 text-xs font-semibold uppercase text-slate-500">{t}</h4><Table dense columns={itemCols} rows={r.items?.[k] || []} empty="None" /></div>
          ))}
        </div>
      )}
    </Modal>
  )
}

export function Outbound() {
  const { can } = useAuth()
  const [exp, setExp] = useState(false)
  const mark = useAction('post', '/bank/outbound', { invalidate: ['/bank'] })
  return (
    <div>
      <PageHeader crumbs="Bank Integration · Operations" title="Outbound Payments" subtitle="EFT/RTGS payments (loan disbursements to bank, supplier payments). Export a batch file for the bank and mark results."
        actions={can('bank.outbound_payments.create') && <Button icon={Download} onClick={() => setExp(true)}>Export batch</Button>} />
      <ListCard url="/bank/outbound" filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['pending', 'batched', 'paid', 'failed']} placeholder="All statuses" />}
        columns={[{ key: 'reference', label: 'Reference' }, { key: 'payment_type', label: 'Type' }, { key: 'beneficiary_name', label: 'Beneficiary' }, { key: 'beneficiary_bank', label: 'Bank' }, { key: 'beneficiary_account', label: 'Account' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'purpose', label: 'Purpose' }, { key: 'batch_no', label: 'Batch' }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (o) => o.status === 'batched' && can('bank.outbound_payments.create') && <div className="flex gap-1"><Button size="sm" variant="success" onClick={() => mark.mutate({ _url: `/bank/outbound/${o.id}/mark`, status: 'paid' })}>Paid</Button><Button size="sm" variant="secondary" onClick={() => mark.mutate({ _url: `/bank/outbound/${o.id}/mark`, status: 'failed' })}>Failed</Button></div> }]} />
      {exp && <ExportBatch onClose={() => setExp(false)} />}
    </div>
  )
}

function ExportBatch({ onClose }) {
  const [acc, setAcc] = useState(null)
  return (
    <Modal open onClose={onClose} title="Export payment batch" footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={!acc} onClick={() => download('/bank/outbound/export', { bank_account_id: acc }, 'post').then((ok) => ok && onClose())}>Download file</Button></>}>
      <OptionSelect source="bank_accounts" value={acc} onChange={setAcc} placeholder="Pay from bank account…" />
      <p className="mt-2 text-xs text-slate-500">All pending payments are included and marked as batched.</p>
    </Modal>
  )
}
