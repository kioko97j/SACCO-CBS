import { useState } from 'react'
import { Download, FileUp, Lock, Pencil, Play, Printer, Trash2, UserPlus } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { download } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { date, money } from '../../lib/format'
import { useOptions } from '../../components/pickers'
import { Badge, Button, Card, Empty, KV, Loading, Modal, PageHeader, Stat, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, useSubmit } from '../../components/forms'
import { SlipModal } from '../../components/print'

const empName = (e) => (e ? [e.first_name, e.other_names, e.last_name].filter(Boolean).join(' ') : '')

const employeeFields = [
  { name: 'first_name', label: 'First name', type: 'text', required: true }, { name: 'last_name', label: 'Last name', type: 'text', required: true },
  { name: 'other_names', label: 'Other names', type: 'text' }, { name: 'id_number', label: 'ID number', type: 'text' },
  { name: 'gender', label: 'Gender', type: 'select', options: ['male', 'female'] }, { name: 'date_of_birth', label: 'Date of birth', type: 'date' },
  { name: 'phone', label: 'Phone', type: 'text' }, { name: 'email', label: 'Email', type: 'text' },
  { name: 'branch_id', label: 'Branch', type: 'ref', source: 'branches', required: true }, { name: 'department_id', label: 'Department', type: 'ref', source: 'departments', required: true },
  { name: 'designation_id', label: 'Designation', type: 'ref', source: 'designations', required: true },
  { name: 'employment_type', label: 'Employee type', type: 'select', options: ['permanent', 'contract', 'casual', 'intern'], required: true },
  { name: 'employment_date', label: 'Employment date', type: 'date', required: true }, { name: 'contract_end_date', label: 'Contract end date', type: 'date', show: (v) => v.employment_type !== 'permanent' },
  { name: 'blood_group', label: 'Blood group', type: 'select', options: ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] },
  { name: 'kra_pin', label: 'KRA P.I.N', type: 'text', help: 'Format A123456789Z' }, { name: 'nssf_no', label: 'N.S.S.F number', type: 'text' }, { name: 'shif_no', label: 'S.H.I.F number', type: 'text' },
  { name: 'user_id', label: 'System user (for file tracking and notifications)', type: 'ref', source: 'users' },
  { name: 'member', label: 'Member record (staff who are members)', type: 'member', help: 'Links SACCO deductions (deposits, loan repayments) to the member\'s accounts.' },
  { name: 'pay_mode', label: 'Pay salary to', type: 'select', options: ['savings', 'bank'], required: true },
  { name: 'savings_account_id', label: 'FOSA savings account', type: 'account', memberFrom: 'member', productType: 'savings', show: (v) => v.pay_mode === 'savings' },
  { name: 'bank_name', label: 'Bank', type: 'text', show: (v) => v.pay_mode === 'bank' }, { name: 'bank_account_no', label: 'Bank account number', type: 'text', show: (v) => v.pay_mode === 'bank' },
  { name: 'online_notifications', label: 'Receives online notifications (e.g. cash withdrawal authorisation)', type: 'boolean' },
  { name: 'status', label: 'Status', type: 'select', options: ['active', 'suspended', 'terminated'] }, { name: 'termination_date', label: 'Termination date', type: 'date', show: (v) => v.status === 'terminated' },
  { name: 'is_locked', label: 'Locked (left out of payroll and the system)', type: 'boolean' }, { name: 'remarks', label: 'Remarks', type: 'textarea' },
]

function EmployeeForm({ employee, onClose }) {
  const initial = employee
    ? { ...employee, member: employee.member ? { id: employee.member.id, member_no: employee.member.member_no, name: `${employee.member.first_name} ${employee.member.last_name}` } : null, online_notifications: !!employee.online_notifications, is_locked: !!employee.is_locked }
    : { employment_type: 'permanent', pay_mode: 'savings', status: 'active' }
  return (
    <FormModal open onClose={onClose} size="lg" title={employee ? `Edit employee ${employee.employee_no}` : 'Register employee'} method={employee ? 'put' : 'post'}
      url={employee ? `/hr/employees/${employee.id}` : '/hr/employees'} invalidate={['/hr']} submitLabel={employee ? 'Update' : 'Create'} initial={initial}
      fields={employee ? employeeFields : employeeFields.filter((f) => !['status', 'termination_date'].includes(f.name))}
      transform={({ member, ...b }) => ({ ...b, member_id: member ?? null })} />
  )
}

function EmployeeView({ id, onClose, onEdit }) {
  const { can } = useAuth()
  const { data } = useGet(`/hr/employees/${id}`)
  const [tab, setTab] = useState('details')
  const [slip, setSlip] = useState(null)
  if (!data) return <Modal open onClose={onClose} title="Employee"><Loading /></Modal>
  const e = data.employee
  return (
    <Modal open onClose={onClose} size="lg" title={`${e.employee_no} · ${empName(e)}`}
      footer={<><Button variant="secondary" onClick={onClose}>Close</Button>{can('hr.employees.edit') && <Button icon={Pencil} onClick={() => onEdit(e)}>Edit</Button>}</>}>
      <Tabs tabs={[['details', 'Particulars'], ['docs', `Documents (${data.documents.length})`], ['pay', `Payslips (${data.payslips.length})`]]} value={tab} onChange={setTab} />
      {tab === 'details' && (
        <KV cols={3} items={[
          ['Status', <Badge key="s" value={e.status} />], ['Department', e.department?.name], ['Designation', e.designation?.name], ['Branch', e.branch?.name],
          ['Employee type', e.employment_type], ['Employment date', date(e.employment_date)], ['ID number', e.id_number], ['Phone', e.phone], ['Email', e.email],
          ['KRA PIN', e.kra_pin], ['NSSF', e.nssf_no], ['SHIF', e.shif_no], ['Blood group', e.blood_group],
          ['Member', e.member ? `${e.member.member_no} ${e.member.first_name} ${e.member.last_name}` : 'Not a member'],
          ['Salary paid to', e.pay_mode === 'savings' ? `FOSA ${e.savings_account?.account_no || '—'}` : `${e.bank_name || ''} ${e.bank_account_no || ''}`],
          ['Salary group', e.salary_card?.group?.name || 'No salary card'], ['System user', data.user ? `${data.user.name} (${data.user.username})` : '—'],
          ['Online notifications', e.online_notifications ? 'Yes' : 'No'], ['Locked', e.is_locked ? 'Yes' : 'No'],
        ]} />
      )}
      {tab === 'docs' && <Table columns={[{ key: 'title', label: 'Title' }, { key: 'description', label: 'Description' }, { key: 'created_at', label: 'Uploaded', type: 'date' },
        { key: '_d', label: '', render: (d) => <Button size="sm" variant="ghost" icon={Download} onClick={() => download(`/hr/documents/${d.id}/download`)}>PDF</Button> }]} rows={data.documents} empty="No documents" />}
      {tab === 'pay' && <Table onRowClick={(p) => setSlip(p.id)} columns={[{ key: 'period', label: 'Period', render: (p) => `${p.period?.month}/${p.period?.year}` }, { key: 'gross', label: 'Gross', type: 'money' },
        { key: 'paye', label: 'PAYE', type: 'money' }, { key: 'total_deductions', label: 'Deductions', type: 'money' }, { key: 'net', label: 'Net pay', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.payslips} empty="No payslips yet" />}
      {slip && <Payslip id={slip} onClose={() => setSlip(null)} />}
    </Modal>
  )
}

export function Employees() {
  const { can } = useAuth()
  const [form, setForm] = useState(null)
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Human Resources · Operations" title="Employees" subtitle="Staff register. Link staff who are members so salary and SACCO deductions go to their own accounts."
        actions={can('hr.employees.create') && <Button icon={UserPlus} onClick={() => setForm('new')}>Register employee</Button>} />
      <ListCard url="/hr/employees" onRowClick={(e) => setView(e.id)}
        filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['active', 'suspended', 'terminated']} placeholder="All statuses" />}
        columns={[{ key: 'employee_no', label: 'Employee #' }, { key: 'full_name', label: 'Name' }, { key: 'department.name', label: 'Department' }, { key: 'designation.name', label: 'Designation' },
          { key: 'branch.name', label: 'Branch' }, { key: 'employment_type', label: 'Type' }, { key: 'employment_date', label: 'Employed', type: 'date' },
          { key: 'status', label: 'Status', type: 'status' }, { key: 'is_locked', label: 'Locked', type: 'boolean' }]} />
      {view && <EmployeeView id={view} onClose={() => setView(null)} onEdit={(e) => { setView(null); setForm(e) }} />}
      {form && <EmployeeForm employee={form === 'new' ? null : form} onClose={() => setForm(null)} />}
    </div>
  )
}

export function EmployeeDocuments() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const del = useAction('delete', '/hr/documents', { invalidate: ['/hr'] })
  return (
    <div>
      <PageHeader crumbs="Human Resources · Operations" title="Employee Documents" subtitle="Scanned PDF copies only: CVs, contracts, letters."
        actions={can('hr.employee_documents.create') && <Button icon={FileUp} onClick={() => setOpen(true)}>Upload document</Button>} />
      <ListCard url="/hr/documents"
        columns={[{ key: 'employee', label: 'Employee', render: (d) => d.employee ? `${d.employee.employee_no} ${d.employee.full_name}` : '—' }, { key: 'title', label: 'Title' }, { key: 'description', label: 'Description' },
          { key: 'original_name', label: 'File' }, { key: 'created_at', label: 'Uploaded', type: 'datetime' },
          { key: '_a', label: '', render: (d) => (
            <div className="flex justify-end gap-1">
              <Button size="sm" variant="ghost" icon={Download} onClick={() => download(`/hr/documents/${d.id}/download`)} aria-label="Download" />
              {can('hr.employee_documents.delete') && <Button size="sm" variant="ghost" icon={Trash2} onClick={() => confirm('Delete this document?') && del.mutate({ _url: `/hr/documents/${d.id}` })} aria-label="Delete" />}
            </div>
          ) }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Upload employee document" url="/hr/documents" invalidate={['/hr']} submitLabel="Create"
        fields={[{ name: 'file', label: 'Document (scanned PDF)', type: 'file', accept: 'application/pdf', required: true, span: 2 }, { name: 'employee_id', label: 'Employee', type: 'ref', source: 'employees', required: true },
          { name: 'title', label: 'Title', type: 'text', required: true }, { name: 'description', label: 'Description', type: 'textarea' }]} />
    </div>
  )
}

function CheckList({ source, value, onChange }) {
  const { data = [] } = useOptions(source)
  const all = data.length > 0 && data.every((o) => value.includes(o.id))
  return (
    <div>
      <label className="mb-1 flex items-center gap-2 border-b border-ofc-200 pb-1 text-[12px] font-semibold text-ofc-800">
        <input type="checkbox" checked={all} onChange={() => onChange(all ? [] : data.map((o) => o.id))} /> Toggle selection
      </label>
      <div className="max-h-60 overflow-y-auto">
        {data.map((o) => (
          <label key={o.id} className="flex items-center gap-2 py-0.5 text-[13px] hover:bg-ofc-100">
            <input type="checkbox" checked={value.includes(o.id)} onChange={() => onChange(value.includes(o.id) ? value.filter((x) => x !== o.id) : [...value, o.id])} /> {o.label}
          </label>
        ))}
      </div>
    </div>
  )
}

/** Salary processing: pick a period, choose salary groups / branches / departments, process, review, then submit for posting and closing. */
export function Payroll() {
  const { can } = useAuth()
  const { data: periods = [] } = useOptions('salary_periods')
  const [pid, setPid] = useState(null)
  const id = pid ?? periods.find((p) => p.status !== 'closed')?.id ?? periods[0]?.id
  const { data, isLoading } = useGet(id ? `/hr/payroll/${id}` : null)
  const [tab, setTab] = useState('groups')
  const [sel, setSel] = useState({ salary_group_ids: [], branch_ids: [], department_ids: [] })
  const [slip, setSlip] = useState(null)
  const [closing, setClosing] = useState(false)
  const proc = useSubmit({ url: `/hr/payroll/${id}/process`, invalidate: ['/hr', '/options'] })
  const p = data?.period
  const editable = p && ['open', 'processed'].includes(p.status)
  return (
    <div>
      <PageHeader crumbs="Human Resources · Operations" title="Salary Processing" subtitle="Payroll is computed from salary cards and statutory rates. Closing posts one journal and needs a second officer's approval. A closed period cannot be reopened." />
      <Card className="mb-3" bodyClass="p-3">
        <div className="flex flex-wrap items-end gap-3">
          <label className="block w-64"><span className="label">Salary period</span>
            <select className="input" value={id ?? ''} onChange={(e) => setPid(+e.target.value)}>{periods.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}</select>
          </label>
          {p && <><div className="text-[13px]">Personal relief <b>{money(p.tax_relief)}</b></div><div className="text-[13px]">Max pension relief <b>{money(p.max_pension_relief)}</b></div><Badge value={p.status} /></>}
          {data?.pending_close && <Badge color="amber">Waiting for approval to post</Badge>}
        </div>
        {!periods.length && <p className="mt-2 text-[13px] text-slate-500">Create a salary period first (Human Resources › Operations › Salary Periods).</p>}
      </Card>
      {isLoading && <Loading />}
      {data && (
        <>
          <div className="mb-3 grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
            <Stat label="Payslips" value={data.totals.count} /><Stat label="Gross pay" value={money(data.totals.gross)} /><Stat label="PAYE" value={money(data.totals.paye)} />
            <Stat label="Deductions" value={money(data.totals.deductions)} /><Stat label="Net pay" value={money(data.totals.net)} tone="good" /><Stat label="Employer cost" value={money(data.totals.employer_cost)} />
          </div>
          <Tabs tabs={[['groups', 'Salary groups'], ['branches', 'Branches'], ['departments', 'Departments'], ['slips', `Employees / payslips (${data.payslips.length})`]]} value={tab} onChange={setTab} />
          <Card bodyClass={tab === 'slips' ? '' : 'p-3'}>
            {tab === 'groups' && <CheckList source="salary_groups" value={sel.salary_group_ids} onChange={(v) => setSel({ ...sel, salary_group_ids: v })} />}
            {tab === 'branches' && <><p className="mb-2 text-xs text-slate-500">Leave all unticked to include every branch.</p><CheckList source="branches" value={sel.branch_ids} onChange={(v) => setSel({ ...sel, branch_ids: v })} /></>}
            {tab === 'departments' && <><p className="mb-2 text-xs text-slate-500">Leave all unticked to include every department.</p><CheckList source="departments" value={sel.department_ids} onChange={(v) => setSel({ ...sel, department_ids: v })} /></>}
            {tab === 'slips' && <Table onRowClick={(s) => setSlip(s.id)} empty="Not processed yet"
              columns={[{ key: 'employee.employee_no', label: 'Employee #' }, { key: 'employee', label: 'Name', render: (s) => empName(s.employee) }, { key: 'basic', label: 'Basic', type: 'money' }, { key: 'gross', label: 'Gross', type: 'money' },
                { key: 'taxable', label: 'Taxable', type: 'money' }, { key: 'paye', label: 'PAYE', type: 'money' }, { key: 'total_deductions', label: 'Deductions', type: 'money' }, { key: 'net', label: 'Net pay', type: 'money' },
                { key: 'status', label: 'Status', render: (s) => <span title={s.warning || ''}><Badge value={s.status} color={s.status === 'warning' ? 'amber' : undefined} /></span> }]}
              rows={data.payslips} />}
          </Card>
          {editable && can('hr.payroll.run') && (
            <div className="action-bar mt-3 justify-end rounded-[4px] border border-ofc-400">
              <span className="mr-auto text-xs text-ofc-900">{sel.salary_group_ids.length ? `${sel.salary_group_ids.length} salary group(s) selected` : 'Choose at least one salary group'}</span>
              <Button icon={Play} loading={proc.busy} disabled={!sel.salary_group_ids.length} onClick={() => proc.submit(sel).then((r) => r && setTab('slips'))}>{p.status === 'processed' ? 'Process again' : 'Process'}</Button>
              {p.status === 'processed' && <Button icon={Lock} onClick={() => setClosing(true)}>Close period</Button>}
            </div>
          )}
        </>
      )}
      {closing && <FormModal open onClose={() => setClosing(false)} title={`Close salary period ${p.label}`} url={`/hr/payroll/${id}/close`} invalidate={['/hr', '/options']} submitLabel="Submit for approval"
        fields={[{ name: 'remarks', label: 'Remarks', type: 'textarea' }]}>
        <p className="mb-3 rounded-[3px] border border-amber-300 bg-amber-50 px-3 py-2 text-[13px] text-amber-900">When approved, the payroll journal is posted (net pay into FOSA accounts or salaries payable, statutory deductions to their payables, SACCO deductions to members' accounts) and the period is closed for good.</p>
      </FormModal>}
      {slip && <Payslip id={slip} onClose={() => setSlip(null)} />}
    </div>
  )
}

/** Printable payslip. */
export function Payslip({ id, onClose }) {
  const { data: s } = useGet(`/hr/payslips/${id}`)
  if (!s) return null
  const lines = (t) => s.lines.filter((l) => l.type === t)
  const block = (title, rows, total) => (
    <div className="mt-2">
      <div className="border-b border-dashed border-slate-400 text-[12px] font-bold uppercase">{title}</div>
      <table className="w-full text-[12px]"><tbody>
        {rows.map((l) => <tr key={l.id}><td className="py-[1px]">{l.name}</td><td className="text-right tabular-nums">{money(l.amount)}</td></tr>)}
        {total !== undefined && <tr className="font-bold"><td className="border-t border-slate-400 py-[1px]">Total</td><td className="border-t border-slate-400 text-right tabular-nums">{money(total)}</td></tr>}
      </tbody></table>
    </div>
  )
  const e = s.employee
  return (
    <SlipModal open onClose={onClose} title="Pay slip" institution={s.institution} branch={s.institution_address} heading={`Pay Slip · ${s.period?.label}`}>
      <table className="mt-2 w-full text-[12px]"><tbody>
        {[['Employee #', e.employee_no], ['Name', empName(e)], ['Department', e.department?.name], ['Designation', e.designation?.name], ['KRA PIN', e.kra_pin], ['NSSF / SHIF', `${e.nssf_no || '—'} / ${e.shif_no || '—'}`]].map(([k, v]) => <tr key={k}><td className="w-[40%]">{k}</td><td>: {v}</td></tr>)}
      </tbody></table>
      {block('Earnings', lines('earning'), s.gross)}
      {block('Deductions', lines('deduction'), s.total_deductions)}
      <table className="mt-2 w-full text-[12px]"><tbody>
        <tr><td>Taxable pay</td><td className="text-right tabular-nums">{money(s.taxable)}</td></tr>
        <tr className="text-[13px] font-bold"><td>NET PAY</td><td className="text-right tabular-nums">{money(s.net)}</td></tr>
      </tbody></table>
      {lines('employer').length > 0 && block('Employer contributions (not deducted)', lines('employer'))}
      {s.warning && <p className="mt-2 text-[11px] italic">Note: {s.warning}</p>}
    </SlipModal>
  )
}

export function Payslips() {
  const { data: periods = [] } = useOptions('salary_periods')
  const [pid, setPid] = useState(null)
  const [slip, setSlip] = useState(null)
  const id = pid ?? periods[0]?.id
  return (
    <div>
      <PageHeader crumbs="Human Resources · Operations" title="Pay Slips" subtitle="Choose a salary period, then a salary card to view and print its payslip." />
      <div className="mb-3 w-64"><span className="label">Salary period</span>
        <select className="input" value={id ?? ''} onChange={(e) => setPid(+e.target.value)}>{periods.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}</select>
      </div>
      {id ? (
        <ListCard url="/hr/payslips" params={{ salary_period_id: id }} searchable={false} onRowClick={(s) => setSlip(s.id)}
          columns={[{ key: 'employee.employee_no', label: 'Employee #' }, { key: 'employee', label: 'Name', render: (s) => empName(s.employee) }, { key: 'gross', label: 'Gross', type: 'money' },
            { key: 'paye', label: 'PAYE', type: 'money' }, { key: 'total_deductions', label: 'Deductions', type: 'money' }, { key: 'net', label: 'Net pay', type: 'money' }, { key: 'status', label: 'Status', type: 'status' },
            { key: '_p', label: '', render: () => <Printer className="ml-auto size-4 text-ofc-500" /> }]} />
      ) : <Empty text="No salary periods yet" />}
      {slip && <Payslip id={slip} onClose={() => setSlip(null)} />}
    </div>
  )
}

