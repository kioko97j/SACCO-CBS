import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Calculator, Download, Phone, Plus, Send, Upload, UserCog, Gavel, FileText } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { download } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { money, label as humanize } from '../../lib/format'
import { Button, Card, KV, Loading, Modal, PageHeader, Table } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, memberCol } from '../../components/forms'
import { OptionSelect } from '../../components/pickers'

const CLASSES = ['performing', 'watch', 'substandard', 'doubtful', 'loss']

// ------------------------------------------------------------------ Recovery worklist
export function Recovery() {
  const { can } = useAuth()
  const nav = useNavigate()
  const [act, setAct] = useState(null)
  const [officer, setOfficer] = useState(null)
  const [wo, setWo] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Collections · Operations" title="Recovery Worklist" subtitle="Loans in arrears by days past due. Log calls, visits, SMS, promises to pay, demand letters and legal steps." />
      <ListCard url="/collections/worklist" onRowClick={(l) => nav(`/loans/view/${l.id}`)} filters={(p, set) => <>
        <FilterSelect value={p.class} onChange={(v) => set('class', v)} options={CLASSES} placeholder="All classes" />
        <FilterSelect value={p.mine} onChange={(v) => set('mine', v)} options={[['1', 'Assigned to me']]} placeholder="All officers" />
      </>} columns={[
        { key: 'loan_no', label: 'Loan', render: (l) => <b>{l.loan_no}</b> }, memberCol(), { key: 'member.phone', label: 'Phone' }, { key: 'product.name', label: 'Product' },
        { key: 'principal_balance', label: 'Balance', type: 'money' }, { key: 'arrears_amount', label: 'Arrears', type: 'money' }, { key: 'days_in_arrears', label: 'DPD', type: 'number' },
        { key: 'risk_class', label: 'Class', type: 'status' }, { key: 'officer.name', label: 'Officer' },
        { key: '_a', label: '', render: (l) => <div className="flex gap-1" onClick={(e) => e.stopPropagation()}>
          {can('collections.recovery.create') && <Button size="sm" variant="secondary" icon={Phone} onClick={() => setAct(l)}>Action</Button>}
          {can('collections.recovery.create') && <Button size="sm" variant="ghost" icon={UserCog} onClick={() => setOfficer(l)} title="Assign officer" />}
          {can('collections.writeoffs.create') && l.risk_class === 'loss' && <Button size="sm" variant="ghost" icon={Gavel} onClick={() => setWo(l)} title="Propose write-off" />}
        </div> },
      ]} empty="No loans in arrears" />
      {act && <FormModal open onClose={() => setAct(null)} title={`Recovery action · ${act.loan_no}`} url={`/collections/${act.id}/actions`} invalidate={['/collections', '/loans']} submitLabel="Save action" initial={{ action_type: 'call' }}
        fields={[{ name: 'action_type', label: 'Action', type: 'select', options: ['call', 'visit', 'sms', 'demand_letter', 'promise_to_pay', 'guarantor_notice', 'legal'], required: true },
          { name: 'promise_date', label: 'Promise date', type: 'date', show: (v) => v.action_type === 'promise_to_pay' }, { name: 'promise_amount', label: 'Promise amount', type: 'money', show: (v) => v.action_type === 'promise_to_pay' },
          { name: 'sms_text', label: 'SMS text (blank = arrears template)', type: 'textarea', show: (v) => v.action_type === 'sms' }, { name: 'notes', label: 'Notes', type: 'textarea' }]} />}
      {officer && <FormModal open onClose={() => setOfficer(null)} title={`Assign recovery officer · ${officer.loan_no}`} url={`/collections/${officer.id}/officer`} invalidate={['/collections']} submitLabel="Assign"
        fields={[{ name: 'recovery_officer_id', label: 'Officer', type: 'ref', source: 'users', required: true }]} />}
      {wo && <FormModal open onClose={() => setWo(null)} title={`Propose write-off · ${wo.loan_no}`} url={`/collections/${wo.id}/writeoff`} invalidate={['/collections', '/writeoffs']} submitLabel="Submit for approval"
        fields={[{ name: 'board_resolution', label: 'Board resolution reference', required: true }]} />}
    </div>
  )
}

// ------------------------------------------------------------------ Provisioning
export function Provisioning() {
  const { can } = useAuth()
  const { data = [], isLoading } = useGet('/provision-runs')
  const compute = useAction('post', '/provision-runs', { invalidate: ['/provision-runs'] })
  const submit = useAction('post', '/provision-runs', { invalidate: ['/provision-runs'] })
  const [view, setView] = useState(null)
  if (isLoading) return <Loading />
  return (
    <div>
      <PageHeader crumbs="Collections · Operations" title="Provisioning Run" subtitle="Computes required loan-loss provisions per SASRA risk class and posts the movement after approval."
        actions={can('collections.provisioning.run') && <Button icon={Calculator} loading={compute.isPending} onClick={() => compute.mutate()}>Compute provisions</Button>} />
      <Card bodyClass="">
        <Table onRowClick={setView} columns={[{ key: 'run_date', label: 'Date', type: 'date' }, { key: 'required_total', label: 'Required', type: 'money' }, { key: 'existing_total', label: 'Existing', type: 'money' }, { key: 'movement', label: 'Movement', type: 'money' }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (r) => r.status === 'draft' && can('collections.provisioning.run') && <Button size="sm" icon={Send} onClick={(e) => { e.stopPropagation(); submit.mutate({ _url: `/provision-runs/${r.id}/submit` }) }}>Submit</Button> }]} rows={data} empty="No provisioning runs yet" />
      </Card>
      <Modal open={!!view} onClose={() => setView(null)} title="Provision by class" size="lg">
        {view && <Table dense columns={[{ key: 'class', label: 'Class', type: 'status' }, { key: 'count', label: 'Loans', type: 'number' }, { key: 'principal', label: 'Principal', type: 'money' }, { key: 'percent', label: '%', type: 'number' }, { key: 'required', label: 'Required', type: 'money' }]} rows={view.summary} />}
      </Modal>
    </div>
  )
}

export function Writeoffs() {
  return (
    <div>
      <PageHeader crumbs="Collections · Operations" title="Write-offs" subtitle="Board-approved write-offs of loss loans; recoveries after write-off are tracked." />
      <ListCard url="/writeoffs" columns={[{ key: 'loan.loan_no', label: 'Loan' }, memberCol('loan.member'), { key: 'principal', label: 'Principal', type: 'money' }, { key: 'interest', label: 'Interest', type: 'money' }, { key: 'board_resolution', label: 'Resolution' }, { key: 'recovered', label: 'Recovered', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} empty="No write-offs" />
    </div>
  )
}

export function GuarantorRecovery() {
  const { can } = useAuth()
  const [loan, setLoan] = useState(null)
  const nav = useNavigate()
  return (
    <div>
      <PageHeader crumbs="Collections · Operations" title="Guarantor Recovery" subtitle="Offset the defaulter's deposits, then recover the balance from guarantors' pledged deposits pro-rata (after notice)." />
      <ListCard url="/collections/worklist" params={{ class: undefined }} onRowClick={(l) => setLoan(l)} columns={[{ key: 'loan_no', label: 'Loan' }, memberCol(), { key: 'principal_balance', label: 'Balance', type: 'money' }, { key: 'days_in_arrears', label: 'DPD', type: 'number' }, { key: 'risk_class', label: 'Class', type: 'status' }, { key: '_v', label: '', render: (l) => <Button size="sm" variant="ghost" onClick={(e) => { e.stopPropagation(); nav(`/loans/view/${l.id}`) }}>Open loan</Button> }]} />
      {loan && <RecoveryPlan loan={loan} canAct={can('collections.guarantor_recovery.create')} onClose={() => setLoan(null)} />}
    </div>
  )
}

function RecoveryPlan({ loan, canAct, onClose }) {
  const { data, isLoading } = useGet(`/collections/${loan.id}/guarantor-plan`)
  const [offset, setOffset] = useState('')
  const recover = useAction('post', `/collections/${loan.id}/guarantor-recovery`, { invalidate: ['/collections'], onSuccess: onClose })
  const off = useAction('post', `/collections/${loan.id}/offset`, { invalidate: ['/collections'] })
  return (
    <Modal open onClose={onClose} size="lg" title={`Recovery plan · ${loan.loan_no}`}>
      {isLoading ? <Loading /> : (
        <div className="space-y-4">
          <KV cols={3} items={[['Outstanding', money(data.outstanding)], ['Total pledged by guarantors', money(data.total_pledged)], ['Notice period', `${data.notice_days} days`]]} />
          <Table dense columns={[{ key: 'member_no', label: 'Member' }, { key: 'name', label: 'Guarantor' }, { key: 'pledged', label: 'Locked pledge', type: 'money' }, { key: 'share', label: 'Recovery share', type: 'money' }]} rows={data.plan.map((p) => ({ ...p, id: p.guarantor_id }))} />
          {canAct && <div className="flex flex-wrap items-end gap-2 border-t border-slate-100 pt-4">
            <input type="number" className="input w-48" placeholder="Offset amount" value={offset} onChange={(e) => setOffset(e.target.value)} />
            <Button variant="secondary" loading={off.isPending} onClick={() => off.mutate({ amount: offset })}>Offset borrower deposits</Button>
            <Button className="ml-auto" variant="danger" loading={recover.isPending} onClick={() => confirm('Submit guarantor recovery for approval?') && recover.mutate()}>Recover from guarantors</Button>
          </div>}
        </div>
      )}
    </Modal>
  )
}

// ------------------------------------------------------------------ Check-off
export function Checkoff() {
  const { can } = useAuth()
  const [modal, setModal] = useState(null)
  const [view, setView] = useState(null)
  const now = new Date()
  const period = { year: now.getFullYear(), month: now.getMonth() + 1 }
  return (
    <div>
      <PageHeader crumbs="Check-off · Operations" title="Check-off Schedules" subtitle="Generate expected deductions per employer, send to payroll, upload actuals, reconcile variances and post."
        actions={can('checkoff.checkoff_schedules.create') && <>
          <Button variant="secondary" icon={FileText} onClick={() => setModal('remit')}>Record remittance</Button>
          <Button variant="secondary" icon={Upload} onClick={() => setModal('upload')}>Upload actuals</Button>
          <Button icon={Plus} onClick={() => setModal('generate')}>Generate expected</Button>
        </>} />
      <ListCard url="/checkoff" searchable={false} onRowClick={(s) => setView(s.id)} filters={(p, set) => <div className="w-72"><OptionSelect source="employers" value={p.employer_id} onChange={(v) => set('employer_id', v)} placeholder="All employers" /></div>}
        columns={[{ key: 'employer.name', label: 'Employer' }, { key: 'period', label: 'Period', render: (s) => `${s.year}-${String(s.month).padStart(2, '0')}` }, { key: 'type', label: 'Type' }, { key: 'total_amount', label: 'Total', type: 'money' }, { key: 'bank_receipt_amount', label: 'Bank receipt', type: 'money' }, { key: 'bank_reference', label: 'Bank ref' }, { key: 'status', label: 'Status', type: 'status' }]} />
      <FormModal open={modal === 'generate'} onClose={() => setModal(null)} title="Generate expected deductions" url="/checkoff/generate" invalidate={['/checkoff']} submitLabel="Generate" initial={period}
        fields={[{ name: 'employer_id', label: 'Employer', type: 'ref', source: 'employers', required: true }, { name: 'year', label: 'Year', type: 'number', required: true }, { name: 'month', label: 'Month', type: 'number', required: true }]} />
      <FormModal open={modal === 'upload'} onClose={() => setModal(null)} title="Upload employer deductions" url="/checkoff/upload" invalidate={['/checkoff']} submitLabel="Upload & reconcile" initial={period}
        fields={[{ name: 'employer_id', label: 'Employer', type: 'ref', source: 'employers', required: true }, { name: 'year', label: 'Year', type: 'number', required: true }, { name: 'month', label: 'Month', type: 'number', required: true },
          { name: 'bank_amount', label: 'Amount received in bank', type: 'money' }, { name: 'bank_reference', label: 'Bank reference' }, { name: 'file', label: 'CSV with columns payroll_no,name,code,amount', type: 'file', accept: '.csv,.txt', span: 2 }]} />
      <FormModal open={modal === 'remit'} onClose={() => setModal(null)} title="Record employer remittance" url="/checkoff/remittance" invalidate={['/checkoff']} submitLabel="Post to clearing"
        fields={[{ name: 'employer_id', label: 'Employer', type: 'ref', source: 'employers', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'bank_gl_id', label: 'Bank GL', type: 'gl', required: true }, { name: 'reference', label: 'Reference', required: true }]} />
      {view && <ScheduleView id={view} onClose={() => setView(null)} />}
    </div>
  )
}

function ScheduleView({ id, onClose }) {
  const { can } = useAuth()
  const [status, setStatus] = useState()
  const { data, isLoading } = useGet(`/checkoff/${id}`, status ? { status } : {})
  const submit = useAction('post', `/checkoff/${id}/submit`, { invalidate: ['/checkoff'], onSuccess: onClose })
  return (
    <Modal open onClose={onClose} size="xl" title={data ? `${data.schedule.employer.name} · ${data.schedule.year}-${data.schedule.month} · ${humanize(data.schedule.type)}` : 'Schedule'}
      footer={data && <>
        <Button variant="secondary" icon={Download} onClick={() => download(`/checkoff/${id}/export`)}>Export CSV</Button>
        {data.schedule.type === 'actual' && ['uploaded', 'reconciled', 'draft'].includes(data.schedule.status) && can('checkoff.checkoff_schedules.create') && <Button icon={Send} loading={submit.isPending} onClick={() => submit.mutate()}>Submit posting for approval</Button>}
      </>}>
      {isLoading ? <Loading /> : (
        <div className="space-y-3">
          <div className="flex items-center gap-3">
            <KV cols={3} items={[['Expected', money(data.totals.expected)], ['Actual', money(data.totals.actual)], ['Variance', money(data.totals.variance)]]} />
            <div className="ml-auto"><FilterSelect value={status} onChange={setStatus} options={['matched', 'variance', 'unmatched', 'missing', 'pending', 'posted']} placeholder="All lines" /></div>
          </div>
          <div className="max-h-[55vh] overflow-y-auto">
            <Table dense columns={[{ key: 'payroll_no', label: 'Payroll' }, { key: 'name', label: 'Name' }, memberCol(), { key: 'deduction_code', label: 'Code' }, { key: 'target_type', label: 'For' }, { key: 'expected_amount', label: 'Expected', type: 'money' }, { key: 'actual_amount', label: 'Actual', type: 'money' }, { key: 'variance', label: 'Variance', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'variance_reason', label: 'Reason' }]} rows={data.lines} />
          </div>
        </div>
      )}
    </Modal>
  )
}

