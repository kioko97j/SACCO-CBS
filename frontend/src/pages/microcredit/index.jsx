import { useState } from 'react'
import { Pencil, Plus, Split, UserMinus, UserPlus, Users } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { money } from '../../lib/format'
import { MemberPicker, OptionSelect, TARGETS } from '../../components/pickers'
import { Badge, Button, Field, KV, Loading, Modal, PageHeader, Stat, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, useSubmit } from '../../components/forms'

const groupFields = [
  { name: 'name', label: 'Group name', type: 'text', required: true, span: 2 }, { name: 'credit_officer_id', label: 'Credit officer', type: 'ref', source: 'credit_officers' },
  { name: 'branch_id', label: 'Branch', type: 'ref', source: 'branches' }, { name: 'registration_date', label: 'Registration date', type: 'date' },
  { name: 'meeting_frequency', label: 'Meets', type: 'select', options: ['weekly', 'fortnightly', 'monthly'], required: true },
  { name: 'meeting_day', label: 'Meeting day', type: 'select', options: ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] },
  { name: 'meeting_place', label: 'Meeting place', type: 'text' }, { name: 'status', label: 'Status', type: 'select', options: ['active', 'dormant', 'closed'] },
  { name: 'remarks', label: 'Remarks', type: 'textarea' },
]

/** Spread one group receipt across members: each line goes to the member's default order, deposits, shares, savings or a loan. */
function Apportion({ group, members, onClose }) {
  const active = members.filter((m) => m.is_active)
  const [head, setHead] = useState({ amount: '', debit_gl_id: null, reference: '' })
  const [lines, setLines] = useState(() => active.map((m) => ({ member_id: m.member_id, target: 'default', amount: '' })))
  const go = useSubmit({ url: `/groups/${group.id}/apportion`, invalidate: ['/groups', '/apportionments'], onDone: onClose })
  const sum = lines.reduce((s, l) => s + (+l.amount || 0), 0)
  const diff = Math.round(((+head.amount || 0) - sum) * 100) / 100
  const setLine = (i, k, v) => setLines((ls) => ls.map((l, j) => (j === i ? { ...l, [k]: v } : l)))
  const targets = TARGETS.filter((t) => ['default', 'deposit', 'share', 'savings'].includes(t.value))
  return (
    <Modal open onClose={onClose} size="xl" title={`Group apportionment · ${group.group_no} ${group.name}`}
      footer={<><span className={`mr-auto text-[13px] ${diff ? 'text-rose-700' : 'text-emerald-700'}`}>Allocated {money(sum)} · {diff ? `difference ${money(diff)}` : 'balanced'}</span><Button variant="secondary" onClick={onClose}>Cancel</Button>
        <Button loading={go.busy} disabled={!+head.amount || diff !== 0 || !head.debit_gl_id} onClick={() => go.submit({ ...head, lines: lines.filter((l) => +l.amount > 0).map((l) => ({ ...l, amount: +l.amount })) })}>Post apportionment</Button></>}>
      <div className="mb-3 grid gap-3 sm:grid-cols-3">
        <Field label="Amount received *"><input type="number" className="input text-right" value={head.amount} onChange={(e) => setHead({ ...head, amount: e.target.value })} /></Field>
        <Field label="Received into (GL) *" hint="Bank, cash or M-Pesa account the money came into"><OptionSelect source="gl" value={head.debit_gl_id} onChange={(v) => setHead({ ...head, debit_gl_id: v })} /></Field>
        <Field label="Reference"><input className="input" value={head.reference} onChange={(e) => setHead({ ...head, reference: e.target.value })} /></Field>
      </div>
      <Table dense rows={lines.map((l, i) => ({ ...l, i, m: active[i] }))}
        columns={[{ key: 'no', label: 'Member #', render: (l) => l.m.member?.member_no }, { key: 'name', label: 'Name', render: (l) => `${l.m.member?.first_name} ${l.m.member?.last_name}` },
          { key: 'role', label: 'Role', render: (l) => l.m.role }, { key: 'arrears', label: 'Loan arrears', type: 'money', render: (l) => money(l.m.arrears) },
          { key: 'target', label: 'Apply to', render: (l) => <select className="input py-0.5" value={l.target} onChange={(e) => setLine(l.i, 'target', e.target.value)}>{targets.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}</select> },
          { key: 'amount', label: 'Amount', align: 'right', render: (l) => <input type="number" min="0" className="input w-32 py-0.5 text-right" value={l.amount} onChange={(e) => setLine(l.i, 'amount', e.target.value)} /> }]} />
    </Modal>
  )
}

function GroupView({ id, onClose, onEdit }) {
  const { can } = useAuth()
  const { data } = useGet(`/groups/${id}`)
  const [tab, setTab] = useState('members')
  const [m, setM] = useState(null)
  const [role, setRole] = useState('member')
  const [apportion, setApportion] = useState(false)
  const add = useAction('post', `/groups/${id}/members`, { invalidate: ['/groups'] })
  const rm = useAction('delete', `/groups/${id}/members`, { invalidate: ['/groups'] })
  if (!data) return <Modal open onClose={onClose} title="Group"><Loading /></Modal>
  const g = data.group
  const active = data.members.filter((x) => x.is_active)
  const total = (k) => active.reduce((s, x) => s + +x[k], 0)
  return (
    <Modal open onClose={onClose} size="xl" title={`${g.group_no} · ${g.name}`}
      footer={<><Button variant="secondary" onClick={onClose}>Close</Button>{can('microcredit.groups.edit') && <Button variant="secondary" icon={Pencil} onClick={() => onEdit(g)}>Edit</Button>}
        {can('microcredit.apportionment.create') && active.length > 0 && <Button icon={Split} onClick={() => setApportion(true)}>Apportion receipt</Button>}</>}>
      <KV cols={4} items={[['Status', <Badge key="s" value={g.status} />], ['Credit officer', g.officer?.name], ['Branch', g.branch?.name], ['Meets', [g.meeting_frequency, g.meeting_day].filter(Boolean).join(' · ')], ['Meeting place', g.meeting_place]]} />
      <div className="my-3 grid gap-3 sm:grid-cols-4">
        <Stat label="Active members" value={active.length} /><Stat label="Deposits" value={money(total('deposits'))} /><Stat label="Loan balance" value={money(total('loan_balance'))} /><Stat label="Arrears" value={money(total('arrears'))} tone={total('arrears') > 0 ? 'bad' : 'default'} />
      </div>
      <Tabs tabs={[['members', 'Members'], ['apportionments', 'Apportionments']]} value={tab} onChange={setTab} />
      {tab === 'members' && (
        <>
          {can('microcredit.groups.edit') && (
            <div className="mb-2 flex flex-wrap items-end gap-2 rounded-[4px] border border-ofc-200 bg-ofc-50 p-2">
              <div className="min-w-72 flex-1"><MemberPicker value={m} onChange={setM} /></div>
              <select className="input w-40" value={role} onChange={(e) => setRole(e.target.value)}>{['member', 'chairperson', 'secretary', 'treasurer'].map((r) => <option key={r}>{r}</option>)}</select>
              <Button icon={UserPlus} disabled={!m} loading={add.isPending} onClick={() => add.mutate({ member_id: m.id, role }, { onSuccess: () => setM(null) })}>Add member</Button>
            </div>
          )}
          <Table dense rows={data.members} empty="No members yet"
            columns={[{ key: 'member.member_no', label: 'Member #' }, { key: 'name', label: 'Name', render: (x) => `${x.member?.first_name} ${x.member?.last_name}` }, { key: 'role', label: 'Role' },
              { key: 'deposits', label: 'Deposits', type: 'money' }, { key: 'savings', label: 'Savings', type: 'money' }, { key: 'loan_balance', label: 'Loan balance', type: 'money' }, { key: 'arrears', label: 'Arrears', type: 'money' },
              { key: 'is_active', label: 'Active', type: 'boolean' },
              { key: '_a', label: '', render: (x) => x.is_active && can('microcredit.groups.edit') && <Button size="sm" variant="ghost" icon={UserMinus} onClick={() => confirm('Remove this member from the group?') && rm.mutate({ _url: `/groups/${id}/members/${x.member_id}` })} aria-label="Remove" /> }]} />
        </>
      )}
      {tab === 'apportionments' && <Table dense rows={data.apportionments} empty="No apportionments yet"
        columns={[{ key: 'apportionment_no', label: 'No.' }, { key: 'business_date', label: 'Date', type: 'date' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'reference', label: 'Reference' }, { key: 'lines', label: 'Members', render: (a) => a.lines?.length }]} />}
      {apportion && <Apportion group={g} members={data.members} onClose={() => setApportion(false)} />}
    </Modal>
  )
}

export function Groups() {
  const { can } = useAuth()
  const [form, setForm] = useState(null)
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Micro-Credit · Operations" title="Groups" subtitle="Solidarity groups with officials, a credit officer and meeting schedule. A group's collections are apportioned to members in one posting."
        actions={can('microcredit.groups.create') && <Button icon={Plus} onClick={() => setForm('new')}>New group</Button>} />
      <ListCard url="/groups" onRowClick={(g) => setView(g.id)}
        filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['active', 'dormant', 'closed']} placeholder="All statuses" />}
        columns={[{ key: 'group_no', label: 'Group #' }, { key: 'name', label: 'Name' }, { key: 'officer.name', label: 'Credit officer' }, { key: 'branch.name', label: 'Branch' },
          { key: 'meeting_day', label: 'Meets', render: (g) => [g.meeting_frequency, g.meeting_day].filter(Boolean).join(' · ') }, { key: 'members_count', label: 'Members', type: 'number' },
          { key: 'status', label: 'Status', type: 'status' }, { key: '_i', label: '', render: () => <Users className="ml-auto size-4 text-ofc-500" /> }]} />
      {view && <GroupView id={view} onClose={() => setView(null)} onEdit={(g) => { setView(null); setForm(g) }} />}
      {form && <FormModal open onClose={() => setForm(null)} title={form === 'new' ? 'New group' : `Edit ${form.group_no}`} method={form === 'new' ? 'post' : 'put'}
        url={form === 'new' ? '/groups' : `/groups/${form.id}`} invalidate={['/groups']} submitLabel={form === 'new' ? 'Create' : 'Update'}
        initial={form === 'new' ? { meeting_frequency: 'weekly' } : form} fields={form === 'new' ? groupFields.filter((f) => f.name !== 'status') : groupFields} />}
    </div>
  )
}

export function Apportionments() {
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Micro-Credit · Operations" title="Group Apportionments" subtitle="Collections received from a group and how they were spread to members. Post a new one from the group." />
      <ListCard url="/apportionments" onRowClick={setView}
        columns={[{ key: 'apportionment_no', label: 'No.' }, { key: 'business_date', label: 'Date', type: 'date' }, { key: 'group', label: 'Group', render: (a) => `${a.group?.group_no} ${a.group?.name}` },
          { key: 'amount', label: 'Amount', type: 'money' }, { key: 'reference', label: 'Reference' }, { key: 'lines', label: 'Members', render: (a) => a.lines?.length }]} />
      {view && (
        <Modal open onClose={() => setView(null)} title={`Apportionment ${view.apportionment_no}`}>
          <KV cols={3} items={[['Group', view.group?.name], ['Amount', money(view.amount)], ['Reference', view.reference]]} />
          <div className="mt-3"><Table dense rows={view.lines} columns={[{ key: 'member_id', label: 'Member id' }, { key: 'target', label: 'Applied to' }, { key: 'amount', label: 'Amount', type: 'money' }]} /></div>
        </Modal>
      )}
    </div>
  )
}
