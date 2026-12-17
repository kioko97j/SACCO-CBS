import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { Plus, Printer, Unlock, Calculator } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { api, errorMessage } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { date, money, today } from '../../lib/format'
import { Badge, Button, Card, KV, Loading, PageHeader, Stat, Table } from '../../components/ui'
import { FilterSelect, FormGrid, FormModal, ListCard, memberCol, toBody, useSubmit } from '../../components/forms'
import ReportTable from '../../components/ReportTable'

const accountCols = [
  { key: 'account_no', label: 'Account', render: (a) => <b>{a.account_no}</b> }, memberCol(), { key: 'product_name', label: 'Product' },
  { key: 'balance', label: 'Balance', type: 'money' }, { key: 'hold_amount', label: 'Hold', type: 'money' }, { key: 'available_balance', label: 'Available', type: 'money' },
  { key: 'last_transaction_at', label: 'Last activity', type: 'date' }, { key: 'status', label: 'Status', type: 'status' },
]

/** Inline form card (not a modal) for counter-style operations. */
function InlineForm({ title, subtitle, fields, url, submitLabel, invalidate = [], initial = {}, transform, note }) {
  const [values, setValues] = useState(initial)
  const [key, setKey] = useState(0)
  const { submit, busy, errors } = useSubmit({ url, invalidate, onDone: () => { setValues(initial); setKey(key + 1) } })
  const set = (k, v) => setValues((s) => ({ ...s, [k]: v }))
  return (
    <Card title={title} className="max-w-3xl">
      {subtitle && <p className="-mt-1 mb-4 text-sm text-slate-500">{subtitle}</p>}
      <FormGrid key={key} fields={fields} values={values} set={set} errors={errors} />
      {note?.(values)}
      <div className="mt-5 flex justify-end"><Button loading={busy} onClick={() => { const b = toBody(fields, values); submit(transform ? transform(b, values) : b) }}>{submitLabel}</Button></div>
    </Card>
  )
}

// ------------------------------------------------------------------ Shares
export function SharePurchase() {
  return (
    <div>
      <PageHeader crumbs="Share Capital · Operations" title="Buy Shares" subtitle="Move funds from the member's FOSA savings to share capital. Cash and M-Pesa purchases are done at the teller or via paybill reference #SHR." />
      <InlineForm title="Purchase from savings" url="/transfers" invalidate={['/accounts']} submitLabel="Buy shares"
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'from_account_id', label: 'Debit savings account', type: 'account', productType: 'savings', memberFrom: 'member', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'narration', label: 'Narration' }]}
        transform={(b) => ({ from_account_id: b.from_account_id, amount: b.amount, narration: b.narration, target: 'share' })} />
    </div>
  )
}

export function ShareTransfers() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="Share Capital · Operations" title="Share Transfers" subtitle="Shares are non-withdrawable; they move between members subject to approval and the transfer fee."
        actions={can('shares.share_transfers.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New transfer</Button>} />
      <ListCard url="/share-transfers" searchable={false} columns={[memberCol('from_member', 'From'), memberCol('to_member', 'To'), { key: 'amount', label: 'Amount', type: 'money' }, { key: 'fee', label: 'Fee', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Requested', type: 'date' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Share transfer" url="/share-transfers" invalidate={['/share-transfers']} submitLabel="Submit for approval"
        fields={[{ name: 'from_member_id', label: 'From member', type: 'member', required: true }, { name: 'to_member_id', label: 'To member', type: 'member', required: true }, { name: 'amount', label: 'Share value to transfer', type: 'money', required: true }]} />
    </div>
  )
}

// ------------------------------------------------------------------ Deposits
export function Contributions() {
  const [month, setMonth] = useState(today().slice(0, 7))
  const { data, isLoading } = useGet('/contributions', { month })
  return (
    <div>
      <PageHeader crumbs="Member Deposits · Operations" title="Contributions Monitor" subtitle="Members whose monthly deposit contribution is short of the agreed amount."
        actions={<input type="month" className="input" value={month} onChange={(e) => setMonth(e.target.value)} />} />
      <Card bodyClass="">{isLoading ? <Loading /> : <ReportTable report={data} />}</Card>
    </div>
  )
}

export function ContributionChanges() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="Member Deposits · Operations" title="Contribution Variations" subtitle="Changes to a member's monthly contribution (minimum per product applies; check-off schedules update from the effective date)."
        actions={can('deposits.contribution_changes.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New variation</Button>} />
      <ListCard url="/contribution-changes" columns={[memberCol(), { key: 'old_amount', label: 'Old', type: 'money' }, { key: 'new_amount', label: 'New', type: 'money' }, { key: 'effective_date', label: 'Effective', type: 'date' }, { key: 'channel', label: 'Channel' }, { key: 'status', label: 'Status', type: 'status' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Contribution variation" url="/contribution-changes" invalidate={['/contribution-changes']} initial={{ effective_date: today() }}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'new_amount', label: 'New monthly amount', type: 'money', required: true }, { name: 'effective_date', label: 'Effective date', type: 'date', required: true }]} />
    </div>
  )
}

export function StandingOrders() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const upd = useAction('put', '/standing-orders', { invalidate: ['/standing-orders'] })
  return (
    <div>
      <PageHeader crumbs="Member Deposits · Operations" title="Standing Orders" subtitle="Executed by end-of-day on the chosen day of month from FOSA savings."
        actions={can('deposits.standing_orders.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New standing order</Button>} />
      <ListCard url="/standing-orders" columns={[memberCol(), { key: 'from_account.account_no', label: 'From account' }, { key: 'to_type', label: 'To' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'day_of_month', label: 'Day', type: 'number' }, { key: 'start_date', label: 'Start', type: 'date' }, { key: 'end_date', label: 'End', type: 'date' }, { key: 'last_run_date', label: 'Last run', type: 'date' }, { key: 'status', label: 'Status', type: 'status' },
        { key: '_a', label: '', render: (s) => can('deposits.standing_orders.edit') && s.status !== 'cancelled' && <FilterSelect value="" placeholder="Change…" options={['active', 'suspended', 'cancelled'].filter((x) => x !== s.status)} onChange={(v) => v && upd.mutate({ _url: `/standing-orders/${s.id}`, status: v })} /> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="New standing order" url="/standing-orders" invalidate={['/standing-orders']} initial={{ start_date: today(), day_of_month: 28, to: { target: 'deposit' } }}
        transform={(b) => ({ ...b, to_type: b.target, to_id: b.target_id })}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'from_account_id', label: 'From savings account', type: 'account', productType: 'savings', memberFrom: 'member_id', required: true },
          { name: 'to', label: 'Pay to', type: 'target', memberFrom: 'member_id', exclude: ['default', 'registration'] }, { name: 'amount', label: 'Amount', type: 'money', required: true },
          { name: 'day_of_month', label: 'Day of month (1–28)', type: 'number', required: true }, { name: 'start_date', label: 'Start date', type: 'date', required: true }, { name: 'end_date', label: 'End date', type: 'date' }]} />
    </div>
  )
}

// ------------------------------------------------------------------ Savings
export function SavingsAccounts() {
  const { can } = useAuth()
  const nav = useNavigate()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="Savings (FOSA) · Operations" title="Savings Accounts" subtitle="Withdrawable FOSA accounts: ordinary, target/holiday and junior savers."
        actions={can('savings.savings_accounts.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Open account</Button>} />
      <ListCard url="/accounts" params={{ product_type: 'savings' }} columns={accountCols} onRowClick={(a) => nav(`/accounts/view/${a.id}`)}
        filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['active', 'dormant', 'frozen', 'closed']} placeholder="All statuses" />} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Open savings account" url="/accounts" invalidate={['/accounts']}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'savings_product_id', label: 'Product', type: 'ref', source: 'savings_products', required: true }, { name: 'name', label: 'Account name (optional)' },
          { name: 'target_amount', label: 'Target amount (target savers)', type: 'money' }, { name: 'target_date', label: 'Target date', type: 'date' }, { name: 'mandate', label: 'Signing mandate', type: 'textarea' }]} />
    </div>
  )
}

export function Holds() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const release = useAction('post', '/holds', { invalidate: ['/holds', '/accounts'] })
  return (
    <div>
      <PageHeader crumbs="Savings (FOSA) · Operations" title="Holds & Liens" subtitle="Amounts blocked from withdrawal (court orders, pending B2C payouts, loan liens)."
        actions={can('savings.holds.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Place hold</Button>} />
      <ListCard url="/holds" columns={[{ key: 'account.account_no', label: 'Account' }, memberCol('account.member'), { key: 'amount', label: 'Amount', type: 'money' }, { key: 'reason', label: 'Reason' }, { key: 'reference', label: 'Reference' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Placed', type: 'date' },
        { key: '_a', label: '', render: (h) => h.status === 'active' && can('savings.holds.delete') && <Button size="sm" variant="ghost" icon={Unlock} onClick={() => confirm('Release this hold?') && release.mutate({ _url: `/holds/${h.id}/release` })}>Release</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Place hold" url="/holds" invalidate={['/holds', '/accounts']}
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'Account', type: 'account', memberFrom: 'member', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'reference', label: 'Reference' }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]}
        transform={(b) => ({ account_id: b.account_id, amount: b.amount, reason: b.reason, reference: b.reference })} />
    </div>
  )
}

export function Transfers() {
  return (
    <div>
      <PageHeader crumbs="Savings (FOSA) · Operations" title="Internal Transfers" subtitle="From FOSA savings to the member's deposits, shares, another account, a loan, or another member's account." />
      <InlineForm title="Transfer funds" url="/transfers" invalidate={['/accounts', '/loans']} submitLabel="Transfer" initial={{ to: { target: 'deposit' } }}
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'from_account_id', label: 'Debit account', type: 'account', productType: 'savings', memberFrom: 'member', required: true },
          { name: 'to', label: 'Credit', type: 'target', memberFrom: 'member', exclude: ['default', 'registration'] }, { name: 'to_member', label: "Other member (only for 'Specific account' of another member)", type: 'member', show: (v) => v.to?.target === 'account' },
          { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'narration', label: 'Narration' }]}
        transform={(b) => ({ from_account_id: b.from_account_id, target: b.target, target_id: b.target_id, to_member_id: b.to_member, amount: b.amount, narration: b.narration })} />
    </div>
  )
}

// ------------------------------------------------------------------ Fixed deposits
export function FixedDeposits() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [quote, setQuote] = useState(null)
  const brk = useAction('post', '/fixed-deposits', { invalidate: ['/fixed-deposits'] })
  const instr = useAction('put', '/fixed-deposits', { invalidate: ['/fixed-deposits'] })
  const getQuote = async (v) => {
    try { setQuote((await api.post('/fixed-deposits/quote', { fd_product_id: v.fd_product_id, amount: v.amount, term_months: v.term_months })).data) } catch (e) { setQuote({ error: errorMessage(e) }) }
  }
  return (
    <div>
      <PageHeader crumbs="Fixed Deposits · Operations" title="Fixed Deposits" subtitle="Term deposits with rate matrix, WHT on interest, maturity instructions and premature break penalties."
        actions={can('fd.fixed_deposits.create') && <Button icon={Plus} onClick={() => { setQuote(null); setOpen(true) }}>Book FD</Button>} />
      <ListCard url="/fixed-deposits" filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['pending', 'active', 'matured', 'broken', 'closed']} placeholder="All statuses" />}
        columns={[{ key: 'fd_no', label: 'FD no', render: (f) => <b>{f.fd_no}</b> }, memberCol(), { key: 'product.name', label: 'Product' }, { key: 'principal', label: 'Principal', type: 'money' }, { key: 'rate', label: 'Rate %', type: 'number' }, { key: 'term_months', label: 'Months', type: 'number' },
          { key: 'start_date', label: 'Start', type: 'date' }, { key: 'maturity_date', label: 'Matures', type: 'date' }, { key: 'accrued_interest', label: 'Accrued', type: 'money' }, { key: 'maturity_instruction', label: 'At maturity' }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (f) => f.status === 'active' && can('fd.fixed_deposits.edit') && (
            <div className="flex gap-1">
              <FilterSelect value="" placeholder="Instruction…" options={['rollover_principal', 'rollover_all', 'pay_fosa', 'pay_mpesa', 'pay_bank']} onChange={(v) => v && instr.mutate({ _url: `/fixed-deposits/${f.id}/instruction`, maturity_instruction: v })} />
              <Button size="sm" variant="ghost" onClick={() => { const reason = prompt('Reason for premature break (penalty applies):'); reason && brk.mutate({ _url: `/fixed-deposits/${f.id}/break`, reason }) }}>Break</Button>
            </div>) }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Book fixed deposit" url="/fixed-deposits" invalidate={['/fixed-deposits', '/accounts']} submitLabel="Submit" initial={{ funding: 'fosa', maturity_instruction: 'pay_fosa', term_months: 12 }}
        fields={[{ name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'fd_product_id', label: 'Product', type: 'ref', source: 'fd_products', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'term_months', label: 'Term (months)', type: 'number', required: true },
          { name: 'funding', label: 'Funding', type: 'select', options: ['fosa', 'mpesa'], required: true }, { name: 'funding_account_id', label: 'Debit savings account', type: 'account', productType: 'savings', memberFrom: 'member_id', show: (v) => v.funding === 'fosa' },
          { name: 'maturity_instruction', label: 'Maturity instruction', type: 'select', options: ['rollover_principal', 'rollover_all', 'pay_fosa', 'pay_mpesa', 'pay_bank'] }, { name: 'rate', label: 'Override rate % (needs approval)', type: 'percent' }]}>
        {(v) => (
          <div className="mb-4 rounded-md bg-slate-50 p-3 text-sm">
            <div className="flex items-center justify-between"><span className="text-slate-500">Quotation</span><Button size="sm" variant="secondary" icon={Calculator} disabled={!v.fd_product_id || !v.amount || !v.term_months} onClick={() => getQuote(v)}>Quote</Button></div>
            {quote?.error && <p className="mt-2 text-rose-600">{quote.error}</p>}
            {quote && !quote.error && <div className="mt-2"><KV cols={4} items={[['Rate', `${quote.rate}%`], ['Gross interest', money(quote.gross_interest)], ['WHT', money(quote.wht)], ['Maturity value', money(quote.maturity_value)]]} /></div>}
          </div>
        )}
      </FormModal>
    </div>
  )
}

// ------------------------------------------------------------------ Statement
export function Statement() {
  const { id } = useParams()
  const { can } = useAuth()
  const [range, setRange] = useState({ from: '', to: '' })
  const [statusOpen, setStatusOpen] = useState(false)
  const params = Object.fromEntries(Object.entries(range).filter(([, v]) => v))
  const { data, isLoading } = useGet(`/accounts/${id}/statement`, params)
  if (isLoading) return <Loading />
  const a = data.account
  return (
    <div className="space-y-5">
      <PageHeader crumbs={<Link to={`/members/view/${a.member_id}`}>← {a.member?.member_no} {a.member?.full_name}</Link>} title={<span className="flex items-center gap-3">{a.account_no} · {a.product_name} <Badge value={a.status} /></span>}
        actions={<>
          <input type="date" className="input w-auto no-print" value={range.from || data.from} onChange={(e) => setRange({ ...range, from: e.target.value })} />
          <input type="date" className="input w-auto no-print" value={range.to || data.to} onChange={(e) => setRange({ ...range, to: e.target.value })} />
          {a.product_type === 'savings' && can('savings.savings_accounts.edit') && <Button variant="secondary" className="no-print" onClick={() => setStatusOpen(true)}>Status</Button>}
          <Button variant="secondary" icon={Printer} className="no-print" onClick={() => window.print()}>Print</Button>
        </>} />
      <div className="grid gap-4 sm:grid-cols-4">
        <Stat label="Balance" value={money(a.balance)} /><Stat label="On hold" value={money(a.hold_amount)} /><Stat label="Pledged" value={money(a.pledged_amount)} /><Stat label="Available" value={money(a.available_balance)} tone="good" />
      </div>
      <Card bodyClass="" title={`Statement ${date(data.from)} – ${date(data.to)}`}>
        <Table dense columns={[{ key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'description', label: 'Description' }, { key: 'reference', label: 'Reference' }, { key: 'channel', label: 'Channel' }, { key: 'debit', label: 'Debit', type: 'money' }, { key: 'credit', label: 'Credit', type: 'money' }, { key: 'balance_after', label: 'Balance', type: 'money' }]}
          rows={[{ id: 'open', description: 'Opening balance', balance_after: data.opening_balance, bold: true }, ...data.transactions]}
          footer={<tr><td className="td" colSpan={4}>Totals · closing balance {money(data.closing_balance)}</td><td className="td num">{money(data.totals.debit)}</td><td className="td num">{money(data.totals.credit)}</td><td className="td num">{money(data.closing_balance)}</td></tr>} />
      </Card>
      <FormModal open={statusOpen} onClose={() => setStatusOpen(false)} title="Change account status" url={`/accounts/${a.id}/status`} invalidate={['/accounts']} initial={{ status: a.status }}
        fields={[{ name: 'status', label: 'Status', type: 'select', options: ['active', 'frozen', 'dormant', 'closed'], required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />
    </div>
  )
}


