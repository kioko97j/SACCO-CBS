import { useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { AlertTriangle, FileUp, LogOut, Pencil, Plus, UserCheck, FileDown, Send } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { toast } from 'sonner'
import { api, download, errorMessage } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { date, money } from '../../lib/format'
import { Badge, Button, Card, KV, Loading, Modal, PageHeader, Stat, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormGrid, FormModal, ListCard, toBody, useSubmit } from '../../components/forms'

const SECTIONS = {
  'Personal details': [
    { name: 'member_type', label: 'Member type', type: 'select', options: ['individual', 'group', 'corporate', 'junior'] },
    { name: 'category_id', label: 'Category', type: 'ref', source: 'member_categories' },
    { name: 'first_name', label: 'First name', required: true }, { name: 'middle_name', label: 'Middle name' }, { name: 'last_name', label: 'Last name', required: true },
    { name: 'group_name', label: 'Group / company name', show: (v) => ['group', 'corporate'].includes(v.member_type) },
    { name: 'guardian_name', label: 'Guardian (junior account)', show: (v) => v.member_type === 'junior' },
    { name: 'id_type', label: 'ID type', type: 'ref', source: 'lookup:id_type', value_key: 'code' }, { name: 'id_number', label: 'ID / passport number', required: true },
    { name: 'kra_pin', label: 'KRA PIN' }, { name: 'date_of_birth', label: 'Date of birth', type: 'date' },
    { name: 'gender', label: 'Gender', type: 'select', options: ['male', 'female'] }, { name: 'marital_status', label: 'Marital status', type: 'select', options: ['single', 'married', 'divorced', 'widowed'] },
  ],
  Contact: [
    { name: 'phone', label: 'Mobile (M-Pesa) number', required: true, help: 'Used for SMS, M-Pesa and channel login' }, { name: 'alt_phone', label: 'Alternative phone' }, { name: 'email', label: 'Email' },
    { name: 'postal_address', label: 'Postal address' }, { name: 'physical_address', label: 'Physical address' }, { name: 'county', label: 'County', type: 'ref', source: 'lookup:county', value_key: 'name' },
    { name: 'branch_id', label: 'Home branch', type: 'ref', source: 'branches' },
  ],
  'Employment & contributions': [
    { name: 'occupation', label: 'Occupation', type: 'ref', source: 'lookup:occupation', value_key: 'name' }, { name: 'employer_id', label: 'Employer (check-off)', type: 'ref', source: 'employers' },
    { name: 'payroll_no', label: 'Payroll number' }, { name: 'gross_salary', label: 'Gross salary', type: 'money' }, { name: 'net_salary', label: 'Net salary', type: 'money' },
    { name: 'monthly_contribution', label: 'Monthly deposit contribution', type: 'money' }, { name: 'recruited_by', label: 'Recruited by' },
  ],
  'KYC & compliance': [
    { name: 'source_of_funds', label: 'Source of funds' }, { name: 'is_pep', label: 'Politically exposed person', type: 'boolean' },
    { name: 'is_staff', label: 'Staff member (insider)', type: 'boolean' }, { name: 'is_board_member', label: 'Board member (insider)', type: 'boolean' },
    { name: 'marketing_consent', label: 'Consents to marketing messages', type: 'boolean' },
  ],
  'Nominees & next of kin': [
    { name: 'nominees', label: 'Nominee percentages must total 100%', type: 'rows', columns: [
      { name: 'type', label: 'Type', type: 'select', options: ['nominee', 'next_of_kin'] }, { name: 'name', label: 'Name' },
      { name: 'relationship', label: 'Relationship', type: 'ref', source: 'lookup:relationship', value_key: 'name' }, { name: 'id_number', label: 'ID no' },
      { name: 'phone', label: 'Phone' }, { name: 'percentage', label: '%', type: 'number' },
    ] },
  ],
}
const ALL_FIELDS = Object.values(SECTIONS).flat()

function MemberForm({ member, onClose }) {
  const nav = useNavigate()
  const [tab, setTab] = useState('Personal details')
  const [values, setValues] = useState(member ? { ...member, nominees: member.nominees || [] } : { member_type: 'individual', nominees: [], data_consent: false })
  const [dups, setDups] = useState(null)
  const set = (k, v) => setValues((s) => ({ ...s, [k]: v }))
  const { submit, busy, errors } = useSubmit({ method: member ? 'put' : 'post', url: member ? `/members/${member.id}` : '/members', invalidate: ['/members'],
    onDone: (d) => { onClose(); if (!member && d.member) nav(`/members/view/${d.member.id}`) } })
  const go = async () => {
    const body = toBody(ALL_FIELDS, values)
    if (!member) {
      if (!values.data_consent) return alert('The applicant must consent to processing of personal data (Data Protection Act 2019).')
      if (dups === null) {
        try {
          const { data } = await api.post('/members/duplicates', body)
          if (data.length) return setDups(data)
        } catch (e) {
          return toast.error(errorMessage(e))
        }
      }
      body.data_consent = true
    }
    submit(body)
  }
  const errTabs = Object.entries(SECTIONS).filter(([, fs]) => fs.some((f) => Object.keys(errors).some((e) => e.split('.')[0] === f.name))).map(([k]) => k)
  return (
    <Modal open onClose={onClose} size="lg" title={member ? `Change request · ${member.member_no}` : 'Register member'}
      footer={<>{!member && <label className="mr-auto flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" className="accent-brand-700" checked={values.data_consent} onChange={(e) => set('data_consent', e.target.checked)} />Applicant consents to data processing (DPA 2019)</label>}
        <Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={busy} onClick={go}>{member ? 'Submit for approval' : dups ? 'Register anyway' : 'Register'}</Button></>}>
      {dups?.length > 0 && (
        <div className="mb-4 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
          <div className="mb-1 flex items-center gap-2 font-semibold"><AlertTriangle className="size-4" /> Possible duplicate</div>
          {dups.map((d) => <div key={d.id}>{d.member_no || 'Applicant'} · {d.first_name} {d.last_name} · ID {d.id_number} · {d.phone}</div>)}
        </div>
      )}
      <Tabs tabs={Object.keys(SECTIONS).map((k) => [k, errTabs.includes(k) ? `${k} ⚠` : k])} value={tab} onChange={setTab} />
      <FormGrid fields={SECTIONS[tab]} values={values} set={set} errors={errors} />
      {member && <p className="mt-4 text-xs text-slate-500">Sensitive changes (phone, employer, nominees, ID) are applied only after a checker approves.</p>}
    </Modal>
  )
}

export function Members() {
  const { can } = useAuth()
  const nav = useNavigate()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="Membership · Operations" title="Members" subtitle="Applications become active after approval and payment of the registration fee."
        actions={can('members.members.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Register member</Button>} />
      <ListCard url="/members" onRowClick={(m) => nav(`/members/view/${m.id}`)}
        filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['applicant', 'active', 'dormant', 'suspended', 'exit_in_progress', 'withdrawn', 'deceased', 'rejected']} placeholder="All statuses" />}
        columns={[
          { key: 'member_no', label: 'Member no', render: (m) => <b>{m.member_no || '—'}</b> }, { key: 'full_name', label: 'Name' }, { key: 'id_number', label: 'ID no' }, { key: 'phone', label: 'Phone' },
          { key: 'employer.name', label: 'Employer' }, { key: 'branch.name', label: 'Branch' }, { key: 'joined_date', label: 'Joined', type: 'date' }, { key: 'status', label: 'Status', type: 'status' },
        ]} />
      {open && <MemberForm onClose={() => setOpen(false)} />}
    </div>
  )
}

export function Member360() {
  const { id } = useParams()
  const nav = useNavigate()
  const { can } = useAuth()
  const { data, isLoading } = useGet(`/members/${id}`)
  const [tab, setTab] = useState('accounts')
  const [modal, setModal] = useState(null)
  if (isLoading) return <Loading />
  const { member: m, summary } = data
  const close = () => setModal(null)
  return (
    <div className="space-y-5">
      <PageHeader crumbs={<Link to="/members/operations/members">← Members</Link>} title={<span className="flex items-center gap-3">{m.full_name} <Badge value={m.status} /></span>}
        subtitle={`${m.member_no || 'Applicant'} · ID ${m.id_number} · ${m.phone}${m.is_staff || m.is_board_member ? ' · INSIDER' : ''}${m.is_pep ? ' · PEP' : ''}`}
        actions={<>
          {can('members.members.edit') && <Button variant="secondary" icon={Pencil} onClick={() => setModal('edit')}>Change details</Button>}
          {can('members.members.edit') && <Button variant="secondary" icon={UserCheck} onClick={() => setModal('status')}>Status</Button>}
          {can('members.members.edit') && <Button variant="secondary" icon={FileUp} onClick={() => setModal('doc')}>Upload document</Button>}
          {can('members.member_exits.create') && m.status === 'active' && <Button variant="danger" icon={LogOut} onClick={() => setModal('exit')}>Exit notice</Button>}
        </>} />
      {data.pending_approvals.length > 0 && (
        <div className="rounded-md border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
          Pending approval: {data.pending_approvals.map((a) => <Link key={a.id} to={`/approvals/${a.id}`} className="mr-3 underline">{a.title}</Link>)}
        </div>
      )}
      <div className="grid gap-4 sm:grid-cols-3 xl:grid-cols-5">
        <Stat label="Share capital" value={money(summary.shares)} /><Stat label="Deposits (BOSA)" value={money(summary.deposits)} /><Stat label="Savings (FOSA)" value={money(summary.savings)} />
        <Stat label="Loans outstanding" value={money(summary.loans)} tone={summary.loans > 0 ? 'warn' : 'default'} /><Stat label="Guaranteed for others" value={money(summary.guaranteed)} />
      </div>
      <Card>
        <KV cols={4} items={[['Category', m.category?.name], ['Branch', m.branch?.name], ['Employer', m.employer?.name], ['Payroll no', m.payroll_no], ['KRA PIN', m.kra_pin], ['Date of birth', date(m.date_of_birth)],
          ['Joined', date(m.joined_date)], ['Monthly contribution', money(m.monthly_contribution)], ['Net salary', money(m.net_salary)], ['AML risk', m.aml_risk], ['Email', m.email], ['Digital channels', m.channel_user ? `${m.channel_user.status} · last ${m.channel_user.last_channel || '—'}` : 'Not registered']]} />
      </Card>
      <Tabs tabs={[['accounts', `Accounts (${data.accounts.length})`], ['loans', `Loans (${data.loans.length})`], ['guarantees', `Guarantees given (${data.guarantees_given.length})`], ['guarantors', 'My guarantors'], ['fds', 'Fixed deposits'], ['nominees', 'Nominees'], ['documents', 'Documents'], ['exit', 'Exit']]} value={tab} onChange={setTab} />
      <Card bodyClass="">
        {tab === 'accounts' && <Table columns={[{ key: 'account_no', label: 'Account' }, { key: 'product_name', label: 'Product' }, { key: 'product_type', label: 'Type' }, { key: 'balance', label: 'Balance', type: 'money' }, { key: 'hold_amount', label: 'On hold', type: 'money' }, { key: 'pledged_amount', label: 'Pledged', type: 'money' }, { key: 'available_balance', label: 'Available', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.accounts} onRowClick={(a) => nav(`/accounts/view/${a.id}`)} />}
        {tab === 'loans' && <Table columns={[{ key: 'loan_no', label: 'Loan' }, { key: 'product.name', label: 'Product' }, { key: 'amount_approved', label: 'Approved', type: 'money' }, { key: 'principal_balance', label: 'Principal bal', type: 'money' }, { key: 'arrears_amount', label: 'Arrears', type: 'money' }, { key: 'days_in_arrears', label: 'Days', type: 'number' }, { key: 'risk_class', label: 'Class', type: 'status' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.loans} onRowClick={(l) => nav(`/loans/view/${l.id}`)} />}
        {tab === 'guarantees' && <Table columns={[{ key: 'loan.loan_no', label: 'Loan' }, { key: 'borrower', label: 'Borrower', render: (g) => g.loan?.member?.full_name }, { key: 'amount', label: 'Guaranteed', type: 'money' }, { key: 'released_amount', label: 'Released', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.guarantees_given} />}
        {tab === 'guarantors' && <Table columns={[{ key: 'g', label: 'Guarantor', render: (g) => `${g.guarantor?.member_no} ${g.guarantor?.first_name} ${g.guarantor?.last_name}` }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.guarantors} />}
        {tab === 'fds' && <Table columns={[{ key: 'fd_no', label: 'FD' }, { key: 'product.name', label: 'Product' }, { key: 'principal', label: 'Principal', type: 'money' }, { key: 'rate', label: 'Rate %', type: 'number' }, { key: 'maturity_date', label: 'Matures', type: 'date' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.fixed_deposits} />}
        {tab === 'nominees' && <Table columns={[{ key: 'type', label: 'Type' }, { key: 'name', label: 'Name' }, { key: 'relationship', label: 'Relationship' }, { key: 'id_number', label: 'ID' }, { key: 'phone', label: 'Phone' }, { key: 'percentage', label: '%', type: 'number' }]} rows={m.nominees} />}
        {tab === 'documents' && <Table columns={[{ key: 'document_type', label: 'Document' }, { key: 'original_name', label: 'File' }, { key: 'created_at', label: 'Uploaded', type: 'datetime' }, { key: '_d', label: '', render: (d) => <Button size="sm" variant="ghost" icon={FileDown} onClick={() => download(`/member-documents/${d.id}`)}>Download</Button> }]} rows={m.documents} />}
        {tab === 'exit' && <ExitPanel member={m} exit={data.exit} />}
      </Card>
      {modal === 'edit' && <MemberForm member={m} onClose={close} />}
      <FormModal open={modal === 'status'} onClose={close} title="Change member status" url={`/members/${m.id}/status`} invalidate={['/members']} initial={{ status: m.status }}
        fields={[{ name: 'status', label: 'Status', type: 'select', options: ['active', 'suspended', 'dormant', 'deceased'], required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />
      <FormModal open={modal === 'doc'} onClose={close} title="Upload KYC document" url={`/members/${m.id}/documents`} invalidate={['/members']} submitLabel="Upload"
        fields={[{ name: 'document_type', label: 'Document type', type: 'ref', source: 'lookup:document_type', value_key: 'name', required: true }, { name: 'file', label: 'File (PDF/JPG/PNG, max 5MB)', type: 'file', accept: '.pdf,.jpg,.jpeg,.png', required: true, span: 2 }]} />
      <FormModal open={modal === 'exit'} onClose={close} title="Record exit notice" url={`/members/${m.id}/exit`} invalidate={['/members', '/member-exits']} submitLabel="Record notice"
        fields={[{ name: 'exit_type', label: 'Exit type', type: 'select', options: ['withdrawal', 'deceased', 'expulsion'], required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />
    </div>
  )
}

function ExitPanel({ member, exit }) {
  const { can } = useAuth()
  const { data: c, isLoading } = useGet(exit ? `/members/${member.id}/exit-computation` : null)
  const submit = useAction('post', `/member-exits/${exit?.id}/submit`, { invalidate: ['/members', '/member-exits'] })
  if (!exit) return <p className="p-4 text-sm text-slate-500">No exit notice on record.</p>
  return (
    <div className="space-y-4 p-4">
      <KV cols={4} items={[['Exit type', exit.exit_type], ['Notice date', date(exit.notice_date)], ['Earliest exit', date(exit.earliest_exit_date)], ['Status', <Badge key="s" value={exit.status} />]]} />
      {isLoading ? <Loading /> : c && (
        <>
          <KV cols={4} items={[['Deposits', money(c.deposits)], ['Savings', money(c.savings)], ['Loans outstanding', money(c.loans_outstanding)], ['Active guarantees', money(c.active_guarantees)], ['Exit fee', money(c.exit_fee)], ['Net refund', <b key="n">{money(c.net_refund)}</b>], ['Shares', money(c.shares)]]} />
          <p className="text-xs text-slate-500">{c.share_treatment}</p>
          {c.blocking.length > 0 && <div className="rounded-md bg-rose-50 p-3 text-sm text-rose-700">{c.blocking.map((b) => <div key={b}>• {b}</div>)}</div>}
          {exit.status === 'notice' && can('members.member_exits.create') && <Button icon={Send} disabled={c.blocking.length > 0} loading={submit.isPending} onClick={() => submit.mutate()}>Submit settlement for approval</Button>}
        </>
      )}
    </div>
  )
}

export function Exits() {
  const nav = useNavigate()
  return (
    <div>
      <PageHeader crumbs="Membership · Operations" title="Member Exits" subtitle="Notice period, offsetting of loans against deposits, guarantor release and refund approval." />
      <ListCard url="/member-exits" onRowClick={(e) => nav(`/members/view/${e.member_id}`)} columns={[
        { key: 'member', label: 'Member', render: (e) => `${e.member?.member_no} ${e.member?.first_name} ${e.member?.last_name}` }, { key: 'exit_type', label: 'Type' },
        { key: 'notice_date', label: 'Notice', type: 'date' }, { key: 'earliest_exit_date', label: 'Earliest exit', type: 'date' }, { key: 'net_refund', label: 'Net refund', type: 'money' }, { key: 'status', label: 'Status', type: 'status' },
      ]} />
    </div>
  )
}


