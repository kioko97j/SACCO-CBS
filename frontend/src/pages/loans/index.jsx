import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { CheckCircle2, XCircle, Plus, Calculator, Send, Banknote, Trash2, ClipboardCheck, RefreshCw, Wallet, Ban, ShieldCheck, Printer } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { api, errorMessage } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { money } from '../../lib/format'
import { MemberPicker } from '../../components/pickers'
import { SlipLines, SlipModal, SlipSection, Signatures } from '../../components/print'
import { Badge, Button, Card, Field, KV, Loading, Modal, PageHeader, Stat, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormGrid, FormModal, ListCard, memberCol, useSubmit } from '../../components/forms'

const STATUSES = ['applied', 'appraised', 'pending_approval', 'approved', 'offer_accepted', 'disbursed', 'closed', 'rejected', 'cancelled', 'written_off']
const loanCols = [
  { key: 'loan_no', label: 'Loan', render: (l) => <b>{l.loan_no}</b> }, memberCol(), { key: 'product.name', label: 'Product' },
  { key: 'amount_applied', label: 'Applied', type: 'money' }, { key: 'amount_approved', label: 'Approved', type: 'money' }, { key: 'period_months', label: 'Months', type: 'number' },
  { key: 'principal_balance', label: 'Balance', type: 'money' }, { key: 'days_in_arrears', label: 'DPD', type: 'number' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'application_date', label: 'Applied on', type: 'date' },
]

function LoanList({ crumbs, title, subtitle, status, actions, extraFilters = true }) {
  const nav = useNavigate()
  return (
    <div>
      <PageHeader crumbs={crumbs} title={title} subtitle={subtitle} actions={actions} />
      <ListCard url="/loans" params={status ? { status } : {}} columns={loanCols} onRowClick={(l) => nav(`/loans/view/${l.id}`)}
        filters={extraFilters ? (p, set) => <>
          {!status && <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={STATUSES} placeholder="All statuses" />}
          <FilterSelect value={p.in_arrears} onChange={(v) => set('in_arrears', v)} options={[['1', 'In arrears only']]} placeholder="Any arrears" />
        </> : undefined} />
    </div>
  )
}

export function Applications() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  return (
    <>
      <LoanList crumbs="Loans · Operations" title="Loan Applications" subtitle="Application → guarantors → appraisal → approval (by amount band) → disbursement."
        actions={can('loans.loan_applications.create') && <Button icon={Plus} onClick={() => setOpen(true)}>New application</Button>} />
      {open && <LoanApply onClose={() => setOpen(false)} />}
    </>
  )
}
export const Appraisal = () => <LoanList crumbs="Loans · Operations" title="Appraisal" subtitle="Applications awaiting credit appraisal (eligibility, security cover, one-third rule, CRB) and submission for approval." status="applied,appraised" />
export const Disbursement = () => <LoanList crumbs="Loans · Operations" title="Disbursement" subtitle="Approved loans ready to pay out to FOSA, M-Pesa, bank or a third party." status="approved,offer_accepted" />
export const Repayments = () => <LoanList crumbs="Loans · Operations" title="Repayments" subtitle="Open a loan to receive a repayment or settle it early. Check-off, M-Pesa (#LN) and standing orders post automatically." status="disbursed" />
export const Restructure = () => <LoanList crumbs="Loans · Operations" title="Rescheduling" subtitle="Disbursed loans; open one to request a new repayment period (approval required, restructured loans stay classified per SASRA)." status="disbursed" />
export const Guarantors = () => <LoanList crumbs="Loans · Operations" title="Guarantors" subtitle="Applications still collecting guarantees. Open a loan to add guarantors or record their acceptance." status="applied" />

export function LoanApproval() {
  const nav = useNavigate()
  return (
    <div>
      <PageHeader crumbs="Loans · Operations" title="Loan Approval" subtitle="Loans in the approval workflow. Approvers act from the approval inbox; levels follow the amount band (Credit Manager → Committee → Board)." />
      <ListCard url="/approvals" params={{ box: 'pending', type: 'loan_approval' }} onRowClick={(a) => nav(`/approvals/${a.id}`)} columns={[
        { key: 'title', label: 'Loan' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'current_level', label: 'Level', render: (a) => `${a.current_level} / ${(a.levels || []).length || 1}` },
        { key: 'is_insider', label: 'Insider', type: 'boolean' }, { key: 'maker.name', label: 'Submitted by' }, { key: 'created_at', label: 'Submitted', type: 'datetime' },
      ]} empty="No loans awaiting approval" />
    </div>
  )
}

// ------------------------------------------------------------------ Application form
function Eligibility({ e }) {
  if (!e) return null
  if (e.error) return <p className="text-sm text-rose-600">{e.error}</p>
  return (
    <div className="rounded-md border border-slate-200 p-3">
      <div className="mb-2 flex items-center justify-between">
        <span className="text-sm font-semibold">{e.eligible ? <span className="text-emerald-700">Eligible</span> : <span className="text-rose-700">Not eligible</span>} · max {money(e.max_amount)}</span>
        <span className="text-xs text-slate-500">Deposits {money(e.deposits)} × {e.multiplier} · free {money(e.free_deposits)}{e.credit_score ? ` · score ${e.credit_score}` : ''}</span>
      </div>
      <div className="grid gap-1 sm:grid-cols-2">
        {e.checks.map((c) => <div key={c.check} className="flex items-center gap-1.5 text-xs">{c.passed ? <CheckCircle2 className="size-3.5 text-emerald-600" /> : <XCircle className="size-3.5 text-rose-600" />}<span>{c.check}</span><span className="text-slate-400">— {c.detail}</span></div>)}
      </div>
    </div>
  )
}

function Schedule({ calc }) {
  if (!calc) return null
  if (calc.error) return <p className="text-sm text-rose-600">{calc.error}</p>
  return (
    <div className="space-y-3">
      <KV cols={4} items={[['Installment', money(calc.summary.installment)], ['Total interest', money(calc.summary.total_interest)], ['Charges at disbursement', money(calc.breakdown?.charges_total)], ['Net to member', money(calc.breakdown?.net)], ['Total repayable', money(calc.summary.total_repayable)], ['Total cost of credit', money(calc.summary.total_cost_of_credit)]]} />
      <div className="max-h-52 overflow-y-auto rounded border border-slate-100">
        <Table dense columns={[{ key: 'installment_no', label: '#' }, { key: 'due_date', label: 'Due', type: 'date' }, { key: 'principal_due', label: 'Principal', type: 'money' }, { key: 'interest_due', label: 'Interest', type: 'money' }, { key: 'total_due', label: 'Total', type: 'money' }]} rows={calc.schedule.map((s) => ({ ...s, id: s.installment_no }))} />
      </div>
    </div>
  )
}

function LoanApply({ onClose }) {
  const nav = useNavigate()
  const [v, setV] = useState({ repayment_method: 'checkoff', disbursement_channel: 'fosa' })
  const [guarantors, setGuarantors] = useState([])
  const [elig, setElig] = useState(null)
  const [calc, setCalc] = useState(null)
  const set = (k, x) => setV((s) => ({ ...s, [k]: x }))
  const { submit, busy, errors } = useSubmit({ url: '/loans', invalidate: ['/loans'], onDone: (d) => { onClose(); d.loan && nav(`/loans/view/${d.loan.id}`) } })
  const check = async () => {
    try { setElig((await api.post('/loans/eligibility', { member_id: v.member?.id, loan_product_id: v.loan_product_id })).data) } catch (e) { setElig({ error: errorMessage(e) }) }
  }
  const calculate = async () => {
    try { setCalc((await api.post('/loans/calculator', { loan_product_id: v.loan_product_id, amount: v.amount, period_months: v.period_months })).data) } catch (e) { setCalc({ error: errorMessage(e) }) }
  }
  const fields = [
    { name: 'loan_product_id', label: 'Loan product', type: 'ref', source: 'loan_products', required: true },
    { name: 'purpose', label: 'Purpose', type: 'ref', source: 'lookup:loan_purpose', value_key: 'name' },
    { name: 'amount', label: 'Amount applied', type: 'money', required: true }, { name: 'period_months', label: 'Period (months)', type: 'number', required: true },
    { name: 'repayment_method', label: 'Repayment method', type: 'select', options: ['checkoff', 'mpesa', 'standing_order', 'salary'] },
    { name: 'disbursement_channel', label: 'Disburse to', type: 'select', options: ['fosa', 'mpesa', 'bank', 'third_party'] },
  ]
  return (
    <Modal open onClose={onClose} size="lg" title="New loan application"
      footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={busy} onClick={() => submit({ ...Object.fromEntries(fields.map((f) => [f.name, v[f.name]])), member_id: v.member?.id, guarantors: guarantors.filter((g) => g.member).map((g) => ({ member_id: g.member.id, amount: g.amount })) })}>Submit application</Button></>}>
      <div className="space-y-4">
        <Field label="Member *" error={errors.member_id?.[0]}><MemberPicker value={v.member} onChange={(m) => { set('member', m); setElig(null) }} /></Field>
        <FormGrid fields={fields} values={v} set={set} errors={errors} />
        <div className="flex gap-2">
          <Button size="sm" variant="secondary" icon={ShieldCheck} disabled={!v.member || !v.loan_product_id} onClick={check}>Check eligibility</Button>
          <Button size="sm" variant="secondary" icon={Calculator} disabled={!v.loan_product_id || !v.amount || !v.period_months} onClick={calculate}>Repayment schedule</Button>
        </div>
        <Eligibility e={elig} />
        <Schedule calc={calc} />
        <div>
          <div className="mb-2 flex items-center justify-between"><span className="label mb-0">Guarantors</span><Button size="sm" variant="ghost" icon={Plus} onClick={() => setGuarantors([...guarantors, { member: null, amount: '' }])}>Add guarantor</Button></div>
          {guarantors.map((g, i) => (
            <div key={i} className="mb-2 grid grid-cols-[1fr_10rem_auto] gap-2">
              <MemberPicker value={g.member} onChange={(m) => setGuarantors(guarantors.map((x, j) => (j === i ? { ...x, member: m } : x)))} />
              <input type="number" className="input" placeholder="Amount" value={g.amount} onChange={(e) => setGuarantors(guarantors.map((x, j) => (j === i ? { ...x, amount: e.target.value } : x)))} />
              <button onClick={() => setGuarantors(guarantors.filter((_, j) => j !== i))} className="text-slate-400 hover:text-rose-600" aria-label="Remove guarantor"><Trash2 className="size-4" /></button>
            </div>
          ))}
          {errors.guarantors && <p className="text-xs text-rose-600">{errors.guarantors[0]}</p>}
          <p className="text-xs text-slate-500">Guarantors are notified by SMS and accept via USSD, app, portal or at the branch.</p>
        </div>
      </div>
    </Modal>
  )
}

// ------------------------------------------------------------------ Loan view
/** Printable Loan Appraisal Summary for the credit committee file. */
function AppraisalSummary({ l, onClose }) {
  const { user } = useAuth()
  const ap = l.appraisal || {}
  const e = ap.eligibility || {}
  const yn = (b) => (b ? 'Yes' : 'No')
  return (
    <SlipModal open onClose={onClose} size="lg" title="Loan appraisal summary" institution={user.institution?.name} heading="Loan Appraisal Summary">
      <SlipSection title="Registration">
        <SlipLines rows={[['Member', `${l.member.member_no} ${l.member.full_name}`], ['Loan number', l.loan_no], ['Product', l.product.name], ['Purpose', l.purpose],
          ['Amount applied', money(l.amount_applied)], ['Amount recommended', money(l.amount_recommended)], ['Period', `${l.period_months} months`],
          ['Interest', `${+l.interest_rate}% ${(l.product.rate_basis || '').replace(/_/g, ' ')} · ${l.interest_method}`], ['Installment', money(l.installment_amount)], ['Loan officer', l.officer?.name]]} />
      </SlipSection>
      <SlipSection title="Qualification">
        <SlipLines rows={[['Eligible', yn(e.eligible)], ['Deposits', money(e.deposits)], ['Free deposits', money(e.free_deposits)], ['Multiplier', e.multiplier], ['Maximum qualifying', money(e.max_amount)],
          ...(e.checks || []).map((c) => [c.check, `${c.passed ? 'PASS' : 'FAIL'} — ${c.detail}`])]} />
      </SlipSection>
      {ap.affordability && (
        <SlipSection title="Appraisal (one-third rule)">
          <SlipLines rows={[['Gross pay', money(ap.affordability.gross_pay)], ['Basic pay', money(ap.affordability.basic_pay)], ['Net pay', money(ap.affordability.net_pay)],
            ['Existing deductions', money(ap.affordability.existing_deductions)], ['Proposed installment', money(ap.affordability.proposed_installment)],
            ['Net after loan', money(ap.affordability.net_after_loan)], ['Rule', ap.affordability.one_third_rule_passed ? 'Passed' : 'FAILED'], ['CRB', `${ap.crb?.score ?? '—'} / ${ap.crb?.listing ?? '—'}`]]} />
        </SlipSection>
      )}
      <SlipSection title="Guarantors & security">
        <table className="w-full text-[12px]"><tbody>
          {l.guarantors.map((g) => <tr key={g.id}><td>{g.guarantor.member_no}</td><td>{g.guarantor.full_name}</td><td className="text-right">{money(g.amount)}</td><td className="pl-2">{g.status}</td></tr>)}
          {!l.guarantors.length && <tr><td>No guarantors</td></tr>}
        </tbody></table>
        {ap.security && <SlipLines rows={[['Total cover', money(ap.security.total_cover)], ['Covered', yn(ap.security.covered)], ['Collateral', money(ap.security.collateral)]]} />}
      </SlipSection>
      <SlipSection title="Resolution">
        <SlipLines rows={[['Officer comments', l.officer_comments || '—'], ['Committee decision', '']]} />
        <div className="mt-2 h-10 border-b border-dashed border-slate-400" />
      </SlipSection>
      <Signatures names={['Appraised By', 'Credit Manager', 'Committee Chair', 'Committee Secretary']} />
    </SlipModal>
  )
}

export function LoanView() {
  const { id } = useParams()
  const { can } = useAuth()
  const { data: l, isLoading } = useGet(`/loans/${id}`)
  const [tab, setTab] = useState('appraisal')
  const [modal, setModal] = useState(null)
  const inv = { invalidate: ['/loans', '/members'] }
  const submit = useAction('post', `/loans/${id}/submit`, inv)
  const cancel = useAction('post', `/loans/${id}/cancel`, inv)
  const respond = useAction('post', '/guarantors', inv)
  const removeG = useAction('delete', '/guarantors', inv)
  const recalc = useAction('post', `/loans/${id}/recalculate`, inv)
  if (isLoading) return <Loading />
  const close = () => setModal(null)
  const ap = l.appraisal || {}
  const open = ['applied', 'appraised'].includes(l.status)
  return (
    <div className="space-y-5">
      <PageHeader crumbs={<Link to={`/members/view/${l.member_id}`}>← {l.member.member_no} {l.member.full_name}</Link>} title={<span className="flex items-center gap-3">{l.loan_no} · {l.product.name} <Badge value={l.status} />{l.is_insider && <Badge color="violet">Insider</Badge>}{l.risk_class && l.status === 'disbursed' && <Badge value={l.risk_class} />}</span>}
        subtitle={`${l.purpose || ''} · ${+l.interest_rate}% ${(l.product.rate_basis || "").replace(/_/g, " ")} · ${l.interest_method} · ${l.period_months} months · via ${l.channel}`}
        actions={<>
          {ap.eligibility && <Button variant="ghost" icon={Printer} onClick={() => setModal('summary')}>Appraisal summary</Button>}
          {open && can('loans.guarantors.edit', 'loans.loan_applications.create') && <Button variant="secondary" icon={Plus} onClick={() => setModal('guarantor')}>Guarantor</Button>}
          {open && can('loans.loan_applications.create') && <Button variant="secondary" onClick={() => setModal('collateral')}>Collateral</Button>}
          {open && can('loans.appraisal.edit') && <Button variant="secondary" icon={ClipboardCheck} onClick={() => setModal('appraise')}>Appraise</Button>}
          {l.status === 'appraised' && can('loans.appraisal.edit') && <Button icon={Send} loading={submit.isPending} onClick={() => submit.mutate()}>Submit for approval</Button>}
          {open && can('loans.loan_applications.create') && <Button variant="ghost" icon={Ban} onClick={() => confirm('Cancel this application?') && cancel.mutate()}>Cancel</Button>}
          {['approved', 'offer_accepted'].includes(l.status) && can('loans.disbursement.create') && <Button icon={Banknote} onClick={() => setModal('disburse')}>Disburse</Button>}
          {l.status === 'disbursed' && can('loans.repayments.create') && <><Button icon={Wallet} onClick={() => setModal('repay')}>Repayment</Button><Button variant="secondary" onClick={() => setModal('payoff')}>Pay off</Button></>}
          {l.status === 'disbursed' && can('loans.restructure.create') && <Button variant="secondary" icon={RefreshCw} onClick={() => setModal('restructure')}>Reschedule</Button>}
        </>} />
      <div className="grid gap-4 sm:grid-cols-3 xl:grid-cols-6">
        <Stat label="Applied" value={money(l.amount_applied)} /><Stat label="Recommended" value={money(l.amount_recommended)} /><Stat label="Approved" value={money(l.amount_approved)} />
        <Stat label="Installment" value={money(l.installment_amount)} /><Stat label="Outstanding" value={money(l.total_outstanding)} tone={l.status === 'disbursed' ? 'warn' : 'default'} />
        <Stat label="Arrears" value={money(l.arrears_amount)} sub={`${l.days_in_arrears} days`} tone={l.days_in_arrears > 30 ? 'bad' : 'default'} />
      </div>
      {l.breakdown && <Card title="Disbursement breakdown"><KV cols={4} items={[['Principal', money(l.breakdown.amount)], ['Charges', money(l.breakdown.charges_total)], ['Insurance', money(l.breakdown.insurance)], ['Top-up clearance', money(l.breakdown.topup_clearance)], ['Net to member', <b key="n">{money(l.breakdown.net)}</b>]]} /></Card>}
      {l.settlement && <Card title="Early settlement quote"><KV cols={4} items={[['Principal', money(l.settlement.principal)], ['Interest', money(l.settlement.interest)], ['Accrued interest', money(l.settlement.accrued_interest)], ['Penalty', money(l.settlement.penalty)], ['Insurance', money(l.settlement.insurance)], ['Early repayment fee', money(l.settlement.early_repayment_fee)], ['Total to settle', <b key="t">{money(l.settlement.total)}</b>]]} /></Card>}
      <Tabs tabs={[['appraisal', 'Appraisal'], ['schedule', `Schedule (${l.schedules.length})`], ['guarantors', `Guarantors (${l.guarantors.length})`], ['collateral', 'Collateral'], ['transactions', 'Transactions'], ['recovery', 'Recovery actions']]} value={tab} onChange={setTab} />
      <Card bodyClass={tab === 'appraisal' ? 'p-4' : ''}>
        {tab === 'appraisal' && (ap.eligibility ? (
          <div className="space-y-5">
            <Eligibility e={ap.eligibility} />
            {ap.security && <div><h4 className="mb-2 text-xs font-semibold uppercase text-slate-500">Security cover</h4><KV cols={4} items={[['Own free deposits', money(ap.security.own_free_deposits)], ['Guarantees', money(ap.security.guarantees)], ['Collateral', money(ap.security.collateral)], ['Total cover', money(ap.security.total_cover)], ['Covered', ap.security.covered ? 'Yes' : 'No'], ['Guarantors accepted', `${ap.security.guarantors_accepted} of min ${ap.security.min_guarantors}`]]} /></div>}
            {ap.affordability && <div><h4 className="mb-2 text-xs font-semibold uppercase text-slate-500">Affordability (one-third rule)</h4><KV cols={4} items={[['Gross pay', money(ap.affordability.gross_pay)], ['Basic pay', money(ap.affordability.basic_pay)], ['Net pay', money(ap.affordability.net_pay)], ['Existing deductions', money(ap.affordability.existing_deductions)], ['Proposed installment', money(ap.affordability.proposed_installment)], ['Net after loan', money(ap.affordability.net_after_loan)], ['Rule', ap.affordability.one_third_rule_passed ? 'Passed' : 'FAILED']]} /></div>}
            <KV cols={4} items={[['CRB score', ap.crb?.score ?? '—'], ['CRB listing', ap.crb?.listing ?? '—'], ['Appraised by', ap.appraised_by], ['Appraised at', ap.appraised_at], ['Officer comments', l.officer_comments]]} />
          </div>
        ) : <p className="text-sm text-slate-500">Not yet appraised.</p>)}
        {tab === 'schedule' && <>
          {l.status === 'disbursed' && can('loans.appraisal.edit') && <div className="flex justify-end p-2"><Button size="sm" variant="ghost" icon={RefreshCw} onClick={() => recalc.mutate()}>Recalculate</Button></div>}
          <Table dense columns={[{ key: 'installment_no', label: '#' }, { key: 'due_date', label: 'Due', type: 'date' }, { key: 'opening_balance', label: 'Opening', type: 'money' }, { key: 'principal_due', label: 'Principal', type: 'money' }, { key: 'interest_due', label: 'Interest', type: 'money' }, { key: 'total_due', label: 'Total', type: 'money' }, { key: 'principal_paid', label: 'Principal paid', type: 'money' }, { key: 'interest_paid', label: 'Interest paid', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={l.schedules} />
        </>}
        {tab === 'guarantors' && <Table columns={[{ key: 'g', label: 'Guarantor', render: (g) => `${g.guarantor.member_no} ${g.guarantor.full_name}` }, { key: 'guarantor.phone', label: 'Phone' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'released_amount', label: 'Released', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'response_channel', label: 'Via' },
          { key: '_a', label: '', render: (g) => open && g.status === 'pending' && can('loans.guarantors.edit', 'loans.loan_applications.create') && <div className="flex gap-1">
            <Button size="sm" variant="success" onClick={() => respond.mutate({ _url: `/guarantors/${g.id}/respond`, accept: true })}>Accept</Button>
            <Button size="sm" variant="secondary" onClick={() => respond.mutate({ _url: `/guarantors/${g.id}/respond`, accept: false })}>Decline</Button>
            <Button size="sm" variant="ghost" icon={Trash2} onClick={() => removeG.mutate({ _url: `/guarantors/${g.id}` })} /></div> }]} rows={l.guarantors} />}
        {tab === 'collateral' && <Table columns={[{ key: 'type', label: 'Type' }, { key: 'description', label: 'Description' }, { key: 'reference', label: 'Reference' }, { key: 'market_value', label: 'Market value', type: 'money' }, { key: 'forced_sale_value', label: 'Forced sale value', type: 'money' }]} rows={l.collaterals} />}
        {tab === 'transactions' && <Table dense columns={[{ key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'type', label: 'Type' }, { key: 'description', label: 'Description' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'principal', label: 'Principal', type: 'money' }, { key: 'interest', label: 'Interest', type: 'money' }, { key: 'penalty', label: 'Penalty', type: 'money' }, { key: 'balance_after', label: 'Balance', type: 'money' }, { key: 'channel', label: 'Channel' }, { key: 'reference', label: 'Ref' }]} rows={l.transactions} />}
        {tab === 'recovery' && <Table columns={[{ key: 'created_at', label: 'Date', type: 'date' }, { key: 'action_type', label: 'Action' }, { key: 'notes', label: 'Notes' }, { key: 'promise_date', label: 'Promise date', type: 'date' }, { key: 'promise_amount', label: 'Promise', type: 'money' }, { key: 'promise_status', label: 'Status', type: 'status' }]} rows={l.recovery_actions} />}
      </Card>

      {modal === 'summary' && <AppraisalSummary l={l} onClose={close} />}
      <FormModal open={modal === 'guarantor'} onClose={close} title="Add guarantor" url={`/loans/${id}/guarantors`} invalidate={['/loans']} fields={[{ name: 'member_id', label: 'Guarantor', type: 'member', required: true }, { name: 'amount', label: 'Amount guaranteed', type: 'money', required: true }]} />
      <FormModal open={modal === 'collateral'} onClose={close} title="Add collateral" url={`/loans/${id}/collateral`} invalidate={['/loans']}
        fields={[{ name: 'type', label: 'Type', type: 'select', options: ['title_deed', 'logbook', 'fixed_deposit', 'other'], required: true }, { name: 'reference', label: 'Reference (title / reg no)' }, { name: 'market_value', label: 'Market value', type: 'money', required: true }, { name: 'forced_sale_value', label: 'Forced sale value', type: 'money', required: true }, { name: 'description', label: 'Description', type: 'textarea', required: true }]} />
      <FormModal open={modal === 'appraise'} onClose={close} title={`Appraise ${l.loan_no}`} url={`/loans/${id}/appraise`} invalidate={['/loans']} submitLabel="Run appraisal"
        initial={{ amount_recommended: l.amount_recommended || l.amount_applied, period_months: l.period_months, gross_pay: ap.affordability?.gross_pay ?? l.member.net_salary, basic_pay: ap.affordability?.basic_pay, net_pay: ap.affordability?.net_pay ?? l.member.net_salary, officer_comments: l.officer_comments }}
        fields={[{ name: 'amount_recommended', label: 'Amount recommended', type: 'money' }, { name: 'period_months', label: 'Period (months)', type: 'number' }, { name: 'gross_pay', label: 'Gross pay (payslip)', type: 'money' }, { name: 'basic_pay', label: 'Basic pay', type: 'money' }, { name: 'net_pay', label: 'Current net pay', type: 'money' }, { name: 'officer_comments', label: 'Officer comments', type: 'textarea' }]} />
      <FormModal open={modal === 'disburse'} onClose={close} title={`Disburse ${l.loan_no}`} url={`/loans/${id}/disburse`} invalidate={['/loans', '/accounts']} submitLabel="Disburse" initial={{ channel: l.disbursement_channel || 'fosa' }}
        fields={[{ name: 'channel', label: 'Channel', type: 'select', options: ['fosa', 'mpesa', 'bank', 'third_party'], required: true }, { name: 'bank_gl_id', label: 'Bank GL (bank/third party)', type: 'gl', show: (v) => ['bank', 'third_party'].includes(v.channel) }, { name: 'reference', label: 'Reference' }, { name: 'details', label: 'Beneficiary details', type: 'textarea', show: (v) => ['bank', 'third_party'].includes(v.channel) }]} />
      <FormModal open={modal === 'repay'} onClose={close} title={`Repayment · ${l.loan_no}`} url={`/loans/${id}/repay`} invalidate={['/loans']} submitLabel="Post repayment"
        fields={[{ name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'debit_gl_id', label: 'Received into (bank/cash GL)', type: 'gl', required: true }, { name: 'reference', label: 'Reference / receipt no', required: true }, { name: 'date', label: 'Value date', type: 'date' }]} />
      <FormModal open={modal === 'payoff'} onClose={close} title={`Early settlement · ${l.loan_no}`} url={`/loans/${id}/payoff`} invalidate={['/loans', '/accounts']} submitLabel={`Settle ${money(l.settlement?.total)}`} initial={{ source: 'savings', member: { id: l.member_id } }}
        fields={[{ name: 'source', label: 'Pay from', type: 'select', options: ['savings', 'gl'], required: true }, { name: 'account_id', label: 'Savings account', type: 'account', productType: 'savings', memberFrom: 'member', show: (v) => v.source === 'savings' }, { name: 'debit_gl_id', label: 'Bank/cash GL', type: 'gl', show: (v) => v.source === 'gl' }, { name: 'reference', label: 'Reference' }]}
        transform={(b) => ({ source: b.source, account_id: b.account_id, debit_gl_id: b.debit_gl_id, reference: b.reference })} />
      <FormModal open={modal === 'restructure'} onClose={close} title={`Reschedule ${l.loan_no}`} url={`/loans/${id}/restructure`} invalidate={['/loans']} submitLabel="Submit for approval"
        fields={[{ name: 'period', label: 'New remaining period (months)', type: 'number', required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />
    </div>
  )
}


