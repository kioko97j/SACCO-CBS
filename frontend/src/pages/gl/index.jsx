import { useState } from 'react'
import { Plus, RotateCcw, Lock, Unlock, Trash2, Download } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { download } from '../../lib/api'
import { date, money, today } from '../../lib/format'
import { OptionSelect } from '../../components/pickers'
import { Badge, Button, Card, Field, KV, Loading, Modal, PageHeader, Table } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, useSubmit } from '../../components/forms'
import ReportTable from '../../components/ReportTable'

// ------------------------------------------------------------------ Journals
export function Journals() {
  const { can } = useAuth()
  const [view, setView] = useState(null)
  const [create, setCreate] = useState(false)
  return (
    <div>
      <PageHeader crumbs="General Ledger · Operations" title="Journals" subtitle="All postings are balanced double-entry. Manual journals are approved by a checker before they post."
        actions={can('gl.journals.create') && <Button icon={Plus} onClick={() => setCreate(true)}>Manual journal</Button>} />
      <ListCard url="/journals" onRowClick={(j) => setView(j.id)} filters={(p, set) => <>
        <input type="date" className="input w-auto" value={p.from || ''} onChange={(e) => set('from', e.target.value)} />
        <input type="date" className="input w-auto" value={p.to || ''} onChange={(e) => set('to', e.target.value)} />
        <FilterSelect value={p.source} onChange={(v) => set('source', v)} options={['manual', 'system', 'teller', 'mpesa', 'loan', 'checkoff', 'eod', 'bank', 'dividend', 'asset']} placeholder="All sources" />
      </>} columns={[
        { key: 'journal_no', label: 'Journal', render: (j) => <b>{j.journal_no}</b> }, { key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'narration', label: 'Narration' },
        { key: 'source', label: 'Source' }, { key: 'reference', label: 'Reference' }, { key: 'total', label: 'Amount', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'maker.name', label: 'Maker' },
      ]} />
      {view && <JournalView id={view} onClose={() => setView(null)} />}
      {create && <JournalForm onClose={() => setCreate(false)} />}
    </div>
  )
}

function JournalView({ id, onClose }) {
  const { can } = useAuth()
  const { data: j } = useGet(`/journals/${id}`)
  const [reason, setReason] = useState('')
  const reverse = useAction('post', `/journals/${id}/reverse`, { invalidate: ['/journals'], onSuccess: onClose })
  return (
    <Modal open onClose={onClose} size="lg" title={j ? `Journal ${j.journal_no}` : 'Journal'}
      footer={j?.status === 'posted' && !j.reversed_by_id && can('gl.journals.reverse') && <>
        <input className="input w-80" placeholder="Reason for reversal" value={reason} onChange={(e) => setReason(e.target.value)} />
        <Button variant="danger" icon={RotateCcw} loading={reverse.isPending} onClick={() => reverse.mutate({ reason })}>Reverse</Button>
      </>}>
      {!j ? <Loading /> : (
        <div className="space-y-4">
          <KV cols={4} items={[['Date', date(j.transaction_date)], ['Status', <Badge key="s" value={j.status} />], ['Source', j.source], ['Reference', j.reference], ['Maker', j.maker?.name], ['Checker', j.checker?.name], ['Branch', j.branch?.name], ['Narration', j.narration]]} />
          <Table dense columns={[{ key: 'gl', label: 'GL account', render: (l) => `${l.gl_account.code} – ${l.gl_account.name}` }, { key: 'narration', label: 'Narration' }, { key: 'debit', label: 'Debit', type: 'money' }, { key: 'credit', label: 'Credit', type: 'money' }]} rows={j.lines}
            footer={<tr><td className="td" colSpan={2}>Total</td><td className="td num">{money(j.lines.reduce((s, l) => s + +l.debit, 0))}</td><td className="td num">{money(j.lines.reduce((s, l) => s + +l.credit, 0))}</td></tr>} />
        </div>
      )}
    </Modal>
  )
}

function JournalForm({ onClose }) {
  const [h, setH] = useState({ date: today(), narration: '', reference: '' })
  const [lines, setLines] = useState([{ debit: '', credit: '' }, { debit: '', credit: '' }])
  const { submit, busy, errors } = useSubmit({ url: '/journals', invalidate: ['/journals'], onDone: onClose })
  const dr = lines.reduce((s, l) => s + (+l.debit || 0), 0)
  const cr = lines.reduce((s, l) => s + (+l.credit || 0), 0)
  const setL = (i, k, v) => setLines(lines.map((l, j) => (j === i ? { ...l, [k]: v } : l)))
  return (
    <Modal open onClose={onClose} size="xl" title="Manual journal"
      footer={<><span className={`mr-auto text-sm font-medium ${dr === cr && dr > 0 ? 'text-emerald-700' : 'text-rose-600'}`}>Debits {money(dr)} · Credits {money(cr)} {dr !== cr && `· out of balance ${money(Math.abs(dr - cr))}`}</span>
        <Button variant="secondary" onClick={onClose}>Cancel</Button><Button disabled={dr !== cr || dr === 0} loading={busy} onClick={() => submit({ ...h, lines: lines.filter((l) => l.gl_account_id) })}>Submit for approval</Button></>}>
      <div className="mb-4 grid gap-4 sm:grid-cols-3">
        <Field label="Date *" error={errors.date?.[0]}><input type="date" className="input" value={h.date} onChange={(e) => { const v = e.target.value; setH((x) => ({ ...x, date: v })) }} /></Field>
        <Field label="Reference"><input className="input" value={h.reference} onChange={(e) => { const v = e.target.value; setH((x) => ({ ...x, reference: v })) }} /></Field>
        <Field label="Narration *" error={errors.narration?.[0]}><input className="input" value={h.narration} onChange={(e) => { const v = e.target.value; setH((x) => ({ ...x, narration: v })) }} /></Field>
      </div>
      <table className="min-w-full text-sm">
        <thead><tr><th className="th">GL account</th><th className="th">Cost centre</th><th className="th">Line narration</th><th className="th text-right">Debit</th><th className="th text-right">Credit</th><th /></tr></thead>
        <tbody>
          {lines.map((l, i) => (
            <tr key={i}>
              <td className="p-1 w-80"><OptionSelect source="gl" value={l.gl_account_id} onChange={(v) => setL(i, 'gl_account_id', v)} /></td>
              <td className="p-1"><OptionSelect source="cost_centres" value={l.cost_centre_id} onChange={(v) => setL(i, 'cost_centre_id', v)} placeholder="—" /></td>
              <td className="p-1"><input className="input" value={l.narration || ''} onChange={(e) => setL(i, 'narration', e.target.value)} /></td>
              <td className="p-1 w-36"><input type="number" className="input text-right" value={l.debit} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, debit: e.target.value, credit: e.target.value ? '' : x.credit } : x)))} /></td>
              <td className="p-1 w-36"><input type="number" className="input text-right" value={l.credit} onChange={(e) => setLines(lines.map((x, j) => (j === i ? { ...x, credit: e.target.value, debit: e.target.value ? '' : x.debit } : x)))} /></td>
              <td className="p-1"><button onClick={() => setLines(lines.filter((_, j) => j !== i))} className="text-slate-400 hover:text-rose-600" aria-label="Remove line"><Trash2 className="size-4" /></button></td>
            </tr>
          ))}
        </tbody>
      </table>
      {errors.lines && <p className="mt-1 text-xs text-rose-600">{errors.lines[0]}</p>}
      <Button className="mt-2" size="sm" variant="ghost" icon={Plus} onClick={() => setLines([...lines, { debit: '', credit: '' }])}>Add line</Button>
    </Modal>
  )
}

// ------------------------------------------------------------------ Payment vouchers
export function Vouchers() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="General Ledger · Operations" title="Payment Vouchers" subtitle="Supplier and expense payments with withholding tax; posted after approval."
        actions={can('gl.vouchers.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New voucher</Button>} />
      <ListCard url="/vouchers" columns={[{ key: 'voucher_no', label: 'Voucher' }, { key: 'voucher_date', label: 'Date', type: 'date' }, { key: 'payee', label: 'Payee' }, { key: 'description', label: 'Description' }, { key: 'amount', label: 'Gross', type: 'money' }, { key: 'wht_amount', label: 'WHT', type: 'money' }, { key: 'net_amount', label: 'Net', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="New payment voucher" url="/vouchers" invalidate={['/vouchers']} submitLabel="Submit for approval" initial={{ voucher_date: today() }} fields={[
        { name: 'voucher_date', label: 'Date', type: 'date', required: true }, { name: 'payee', label: 'Payee', required: true }, { name: 'payee_pin', label: 'Payee KRA PIN' },
        { name: 'amount', label: 'Gross amount', type: 'money', required: true }, { name: 'expense_gl_id', label: 'Expense / debit GL', type: 'gl', required: true }, { name: 'payment_gl_id', label: 'Pay from (bank/cash GL)', type: 'gl', required: true },
        { name: 'wht_rate', label: 'Withholding tax rate', type: 'percent', help: 'e.g. 5 for professional fees' }, { name: 'description', label: 'Description', type: 'textarea', required: true },
      ]} />
    </div>
  )
}

// ------------------------------------------------------------------ Periods
export function Periods() {
  const { can } = useAuth()
  const { data = [], isLoading } = useGet('/periods')
  const act = useAction('post', '/periods', { invalidate: ['/periods'] })
  const year = useAction('post', '/year-end', { invalidate: ['/periods'] })
  if (isLoading) return <Loading />
  return (
    <div>
      <PageHeader crumbs="General Ledger · Operations" title="Period Close" subtitle="Closed periods accept no postings. Year-end transfers income and expenses to retained earnings."
        actions={can('gl.period_close.run') && <Button variant="secondary" onClick={() => { const y = prompt('Close financial year:', new Date().getFullYear() - 1); y && year.mutate({ year: +y }) }}>Year-end close</Button>} />
      <Card bodyClass="">
        <Table columns={[{ key: 'p', label: 'Period', render: (p) => <b>{p.year}-{String(p.month).padStart(2, '0')}</b> }, { key: 'start_date', label: 'From', type: 'date' }, { key: 'end_date', label: 'To', type: 'date' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'closed_at', label: 'Closed', type: 'datetime' },
          { key: '_a', label: '', align: 'right', render: (p) => can('gl.period_close.run') && (p.status === 'open'
            ? <Button size="sm" variant="secondary" icon={Lock} onClick={() => confirm('Close this period?') && act.mutate({ _url: `/periods/${p.id}/close` })}>Close</Button>
            : <Button size="sm" variant="ghost" icon={Unlock} onClick={() => confirm('Reopen? This is audited.') && act.mutate({ _url: `/periods/${p.id}/reopen` })}>Reopen</Button>) }]} rows={data} />
      </Card>
    </div>
  )
}

// ------------------------------------------------------------------ GL inquiry
export function Inquiry() {
  const [asAt, setAsAt] = useState(today())
  const [gl, setGl] = useState(null)
  const [range, setRange] = useState({ from: today().slice(0, 8) + '01', to: today() })
  const { data: chart = [], isLoading } = useGet('/gl/chart', { date: asAt })
  const { data: ledger, isFetching } = useGet(gl ? `/gl/${gl.id}/ledger` : null, range)
  return (
    <div className="space-y-5">
      <PageHeader crumbs="General Ledger · Operations" title="GL Inquiry" subtitle="Chart of accounts with balances; click an account for its ledger."
        actions={<Field><input type="date" className="input" value={asAt} onChange={(e) => setAsAt(e.target.value)} /></Field>} />
      <div className="grid gap-5 xl:grid-cols-2">
        <Card bodyClass="max-h-[70vh] overflow-y-auto">
          {isLoading ? <Loading /> : (
            <table className="min-w-full text-sm">
              <thead className="sticky top-0 bg-slate-50"><tr><th className="th">Code</th><th className="th">Account</th><th className="th">Type</th><th className="th text-right">Balance</th></tr></thead>
              <tbody>
                {chart.map((a) => (
                  <tr key={a.id} onClick={() => !a.is_header && setGl(a)} className={a.is_header ? 'bg-slate-50 font-semibold' : `cursor-pointer hover:bg-brand-50/50 ${gl?.id === a.id ? 'bg-brand-50' : ''}`}>
                    <td className="td font-mono text-xs">{a.code}</td><td className={`td ${a.parent_id ? 'pl-6' : ''}`}>{a.name} {a.is_control && <Badge color="violet">control</Badge>}</td><td className="td text-xs text-slate-500">{a.type}</td><td className="td num">{money(a.balance)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </Card>
        <Card bodyClass="" title={gl ? `${gl.code} – ${gl.name}` : 'Select an account'} actions={gl && <>
          <input type="date" className="input w-auto" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} />
          <input type="date" className="input w-auto" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} />
          <Button size="sm" variant="ghost" icon={Download} onClick={() => download('/reports/gl_detail/export', { ...range, gl_account_id: gl.id })} />
        </>}>
          {gl && (isFetching ? <Loading /> : <ReportTable report={ledger} />)}
        </Card>
      </div>
    </div>
  )
}


