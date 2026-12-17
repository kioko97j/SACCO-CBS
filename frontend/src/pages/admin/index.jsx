import { useEffect, useMemo, useState } from 'react'
import { useNavigate, useParams, Link } from 'react-router-dom'
import { Check, KeyRound, Play, Plus, Save, Unlock, X, AlertTriangle, CheckCircle2 } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { date, datetime, label as humanize, money } from '../../lib/format'
import { Badge, Button, Card, Field, KV, Loading, Modal, PageHeader, Table, Tabs, Textarea } from '../../components/ui'
import { FilterSelect, FormModal, ListCard } from '../../components/forms'

// ------------------------------------------------------------------ Users
const userFields = (edit) => [
  { name: 'name', label: 'Full name', required: true },
  !edit && { name: 'username', label: 'Username', required: true },
  { name: 'email', label: 'Email', required: true },
  { name: 'staff_no', label: 'Staff number' },
  { name: 'phone', label: 'Phone (for OTP)' },
  { name: 'branch_id', label: 'Branch', type: 'ref', source: 'branches' },
  { name: 'valid_from', label: 'Access valid from', type: 'date' },
  { name: 'valid_to', label: 'Access valid to', type: 'date', help: 'Leave blank for permanent staff' },
  { name: 'two_factor_enabled', label: 'Require SMS OTP at login', type: 'boolean' },
  edit && { name: 'is_active', label: 'Active', type: 'boolean' },
  { name: 'role_ids', label: 'Roles', type: 'multiselect', source: 'roles', help: 'Segregation-of-duties rules are checked on save' },
].filter(Boolean)

export function Users() {
  const { can } = useAuth()
  const [form, setForm] = useState(null)
  const [temp, setTemp] = useState(null)
  const reset = useAction('post', '/users', { invalidate: ['/users'], onSuccess: (d) => d.temporary_password && setTemp(d.temporary_password) })
  const unlock = useAction('post', '/users', { invalidate: ['/users'] })
  const columns = [
    { key: 'username', label: 'Username', render: (u) => <b>{u.username}</b> },
    { key: 'name', label: 'Name' },
    { key: 'roles', label: 'Roles', render: (u) => u.is_system_admin ? <Badge color="violet">System Administrator</Badge> : <div className="flex flex-wrap gap-1">{u.roles.map((r) => <Badge key={r.id} color="sky">{r.name}</Badge>)}</div> },
    { key: 'branch.name', label: 'Branch' },
    { key: 'status', label: 'Status', render: (u) => u.locked_until && new Date(u.locked_until) > new Date() ? <Badge value="locked" /> : <Badge value={u.is_active ? 'active' : 'pending_approval'}>{u.is_active ? 'Active' : 'Inactive'}</Badge> },
    { key: 'last_login_at', label: 'Last login', type: 'datetime' },
    { key: '_a', label: '', align: 'right', render: (u) => can('admin.users.edit') && (
      <div className="flex justify-end gap-1" onClick={(e) => e.stopPropagation()}>
        <Button size="sm" variant="ghost" icon={KeyRound} title="Reset password" onClick={() => confirm(`Reset password for ${u.username}?`) && reset.mutate({ _url: `/users/${u.id}/reset-password` })} />
        {u.locked_until && <Button size="sm" variant="ghost" icon={Unlock} title="Unlock" onClick={() => unlock.mutate({ _url: `/users/${u.id}/unlock` })} />}
      </div>
    ) },
  ]
  return (
    <div>
      <PageHeader crumbs="Administration · Setup" title="Users" subtitle="New users and role changes are activated only after a second administrator approves (maker-checker)."
        actions={can('admin.users.create') && <Button icon={Plus} onClick={() => setForm({})}>New user</Button>} />
      <ListCard url="/users" columns={columns} onRowClick={can('admin.users.edit') ? (u) => setForm({ ...u, role_ids: u.roles.map((r) => r.id) }) : undefined} />
      {form && (
        <FormModal open title={form.id ? `Edit ${form.username}` : 'New user'} fields={userFields(!!form.id)} initial={form} onClose={() => setForm(null)}
          method={form.id ? 'put' : 'post'} url={form.id ? `/users/${form.id}` : '/users'} invalidate={['/users']} submitLabel="Submit for approval"
          onDone={(d) => d.temporary_password && setTemp(d.temporary_password)} />
      )}
      <Modal open={!!temp} onClose={() => setTemp(null)} title="Temporary password" footer={<Button onClick={() => setTemp(null)}>Done</Button>}>
        <p className="text-sm text-slate-600">Give this one-time password to the user privately. They must change it at first login. It will not be shown again.</p>
        <div className="mt-3 rounded-md bg-slate-900 px-4 py-3 text-center font-mono text-lg tracking-wider text-white select-all">{temp}</div>
      </Modal>
    </div>
  )
}

// ------------------------------------------------------------------ Roles & permission matrix
export function Roles() {
  const { can } = useAuth()
  const { data: roles = [], isLoading } = useGet('/roles')
  const [roleId, setRoleId] = useState(null)
  const [form, setForm] = useState(null)
  useEffect(() => { if (!roleId && roles.length) setRoleId(roles[0].id) }, [roles, roleId])
  if (isLoading) return <Loading />
  return (
    <div>
      <PageHeader crumbs="Administration · Setup" title="Roles & Permissions" subtitle="Grant rights per module, per screen and per action. Matrix changes are approved by a second administrator."
        actions={can('admin.roles.create') && <Button icon={Plus} onClick={() => setForm({})}>New role</Button>} />
      <div className="grid gap-5 lg:grid-cols-[16rem_1fr]">
        <Card bodyClass="p-2">
          {roles.map((r) => (
            <button key={r.id} onClick={() => setRoleId(r.id)} className={`flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm ${roleId === r.id ? 'bg-brand-50 font-semibold text-brand-800' : 'hover:bg-slate-50'}`}>
              <span>{r.name}<span className="block text-[11px] font-normal text-slate-400">{r.users_count} users · {r.permissions_count} rights</span></span>
              {can('admin.roles.edit') && <span onClick={(e) => { e.stopPropagation(); setForm(r) }} className="text-xs text-slate-400 hover:text-brand-700">edit</span>}
            </button>
          ))}
        </Card>
        {roleId && <Matrix key={roleId} roleId={roleId} canEdit={can('admin.roles.edit')} />}
      </div>
      {form && (
        <FormModal open title={form.id ? `Edit role ${form.name}` : 'New role'} initial={form} onClose={() => setForm(null)} method={form.id ? 'put' : 'post'} url={form.id ? `/roles/${form.id}` : '/roles'} invalidate={['/roles']} submitLabel="Save"
          fields={[!form.id && { name: 'code', label: 'Code', required: true, help: 'e.g. LOANS_OFFICER' }, { name: 'name', label: 'Name', required: true }, { name: 'description', label: 'Description', type: 'textarea' }].filter(Boolean)} />
      )}
    </div>
  )
}

function Matrix({ roleId, canEdit }) {
  const { data, isLoading } = useGet(`/roles/${roleId}/matrix`)
  const [granted, setGranted] = useState(new Set())
  const [part, setPart] = useState('operations')
  const save = useAction('put', `/roles/${roleId}/matrix`, { invalidate: ['/roles'] })
  const initial = useMemo(() => {
    const s = new Set()
    data?.modules.forEach((m) => ['setup', 'operations'].forEach((p) => m[p].forEach((sc) => sc.actions.forEach((a) => a.granted && s.add(a.id)))))
    return s
  }, [data])
  useEffect(() => setGranted(new Set(initial)), [initial])
  if (isLoading) return <Loading />
  const toggle = (ids, on) => setGranted((g) => { const n = new Set(g); ids.forEach((id) => (on ? n.add(id) : n.delete(id))); return n })
  const dirty = granted.size !== initial.size || [...granted].some((id) => !initial.has(id))
  const actions = data.actions
  return (
    <Card bodyClass="" title={<span>Rights for <b>{data.role.name}</b></span>} actions={<>
      {data.pending_change && <Badge color="amber">Change pending approval</Badge>}
      {canEdit && !data.role.is_system_admin && <Button size="sm" icon={Save} disabled={!dirty} loading={save.isPending} onClick={() => save.mutate({ permission_ids: [...granted] })}>Submit changes</Button>}
    </>}>
      <div className="px-4 pt-3"><Tabs tabs={[['operations', 'Operations'], ['setup', 'Setup']]} value={part} onChange={setPart} /></div>
      <div className="overflow-x-auto">
        <table className="min-w-full text-sm">
          <thead className="sticky top-0 bg-slate-50"><tr><th className="th">Screen</th>{actions.map((a) => <th key={a} className="th text-center">{a}</th>)}</tr></thead>
          <tbody>
            {data.modules.filter((m) => m[part].length).map((m) => {
              const ids = m[part].flatMap((s) => s.actions.map((a) => a.id))
              const all = ids.every((id) => granted.has(id))
              return [
                <tr key={m.key} className="bg-brand-50/50"><td colSpan={actions.length + 1} className="px-3 py-1.5 text-xs font-semibold uppercase tracking-wide text-brand-800">
                  <label className="inline-flex items-center gap-2"><input type="checkbox" disabled={!canEdit} checked={all} onChange={(e) => toggle(ids, e.target.checked)} className="accent-brand-700" />{m.no}. {m.name}</label>
                </td></tr>,
                ...m[part].map((s) => (
                  <tr key={m.key + s.key} className="border-t border-slate-100 hover:bg-slate-50/60">
                    <td className="px-3 py-1.5 pl-8">{s.label}</td>
                    {actions.map((a) => {
                      const p = s.actions.find((x) => x.action === a)
                      return <td key={a} className="px-2 py-1.5 text-center">{p ? <input type="checkbox" title={p.code} disabled={!canEdit} checked={granted.has(p.id)} onChange={(e) => toggle([p.id], e.target.checked)} className="size-4 accent-brand-700" /> : <span className="text-slate-200">·</span>}</td>
                    })}
                  </tr>
                )),
              ]
            })}
          </tbody>
        </table>
      </div>
    </Card>
  )
}

// ------------------------------------------------------------------ Approvals
const approvalColumns = [
  { key: 'id', label: '#' },
  { key: 'title', label: 'Request', render: (a) => <div><div className="font-medium">{a.title}</div><div className="text-xs text-slate-400">{humanize(a.type)}</div></div> },
  { key: 'amount', label: 'Amount', type: 'money' },
  { key: 'maker.name', label: 'Maker' },
  { key: 'current_level', label: 'Level', render: (a) => `${a.current_level ?? 1} / ${(a.levels || []).length || 1}` },
  { key: 'status', label: 'Status', type: 'status' },
  { key: 'created_at', label: 'Submitted', type: 'datetime' },
]
export function Approvals() {
  const { can } = useAuth()
  const nav = useNavigate()
  const [box, setBox] = useState(can('admin.approvals.approve') ? 'inbox' : 'mine')
  const tabs = [can('admin.approvals.approve') && ['inbox', 'Awaiting my action'], ['mine', 'My submissions'], can('admin.approvals.view') && ['pending', 'All pending'], can('admin.approvals.view') && ['all', 'History']].filter(Boolean)
  return (
    <div>
      <PageHeader crumbs="Maker-checker" title="Approvals" subtitle="Every financial or sensitive change waits here. A maker can never approve their own request." />
      <Tabs tabs={tabs} value={box} onChange={setBox} />
      <ListCard key={box} url="/approvals" params={{ box }} columns={approvalColumns} onRowClick={(a) => nav(`/approvals/${a.id}`)} empty="No requests" />
    </div>
  )
}

function Payload({ value }) {
  if (value === null || value === undefined) return null
  if (typeof value !== 'object') return String(value)
  return (
    <table className="w-full text-xs">
      <tbody>
        {Object.entries(value).map(([k, v]) => (
          <tr key={k} className="border-t border-slate-100 align-top">
            <td className="w-48 py-1 pr-3 text-slate-500">{humanize(k)}</td>
            <td className="py-1 font-mono text-slate-800 break-all">{v && typeof v === 'object' ? <pre className="whitespace-pre-wrap">{JSON.stringify(v, null, 1)}</pre> : String(v ?? '—')}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

export function ApprovalDetail() {
  const { id } = useParams()
  const nav = useNavigate()
  const { user } = useAuth()
  const { data: a, isLoading } = useGet(`/approvals/${id}`)
  const [comments, setComments] = useState('')
  const opts = { invalidate: ['/approvals', '/'], onSuccess: () => nav('/approvals') }
  const approve = useAction('post', `/approvals/${id}/approve`, opts)
  const reject = useAction('post', `/approvals/${id}/reject`, opts)
  const cancel = useAction('post', `/approvals/${id}/cancel`, opts)
  if (isLoading) return <Loading />
  return (
    <div className="mx-auto max-w-4xl space-y-5">
      <PageHeader crumbs={<Link to="/approvals">← Approvals</Link>} title={a.title} subtitle={`${humanize(a.type)} · submitted by ${a.maker?.name} on ${datetime(a.created_at)}`} actions={<Badge value={a.status} />} />
      <Card title="Request">
        <KV cols={3} items={[['Reference', `#${a.id}`], ['Amount', a.amount ? money(a.amount) : '—'], ['Insider', a.is_insider ? 'Yes' : 'No'], ['Current level', a.current_level], ['Approval path', a.level_roles.map((l) => l.role).join(' → ') || 'Single approver'], ['Result', a.result]]} />
      </Card>
      <Card title="Details submitted"><Payload value={a.payload} /></Card>
      <Card title="Approval history" bodyClass="">
        <Table dense columns={[{ key: 'level', label: 'Level' }, { key: 'user.name', label: 'By' }, { key: 'action', label: 'Action', type: 'status' }, { key: 'comments', label: 'Comments' }, { key: 'created_at', label: 'When', type: 'datetime' }]} rows={a.actions} empty="No actions yet" />
      </Card>
      {a.status === 'pending' && (
        <Card title="Your decision">
          {a.can_act ? (
            <div className="space-y-3">
              <Field label="Comments (required to reject)"><Textarea value={comments} onChange={(e) => setComments(e.target.value)} /></Field>
              <div className="flex gap-2">
                <Button variant="success" icon={Check} loading={approve.isPending} onClick={() => approve.mutate({ comments })}>Approve</Button>
                <Button variant="danger" icon={X} loading={reject.isPending} onClick={() => reject.mutate({ comments })}>Reject</Button>
              </div>
            </div>
          ) : a.maker_id === user.id ? (
            <div className="flex items-center justify-between"><p className="text-sm text-slate-500">You submitted this request; another authorised user must approve it.</p><Button variant="secondary" onClick={() => cancel.mutate()} loading={cancel.isPending}>Withdraw request</Button></div>
          ) : <p className="text-sm text-slate-500">You are not an approver for the current level of this request.</p>}
        </Card>
      )}
    </div>
  )
}

// ------------------------------------------------------------------ End of day
export function Eod() {
  const { can } = useAuth()
  const { data, isLoading } = useGet('/eod')
  const run = useAction('post', '/eod/run', { invalidate: ['/eod', '/auth', '/dashboard'], onSuccess: () => setTimeout(() => window.location.reload(), 800) })
  if (isLoading) return <Loading />
  const blocking = data.checks
  return (
    <div className="space-y-5">
      <PageHeader crumbs="Administration · Operations" title="End of Day" subtitle={`Current business date ${date(data.business_date)}. EOD accrues interest, ages arrears, applies penalties, matures deposits and rolls the date.`}
        actions={can('admin.eod.run') && <>
          <Button icon={Play} disabled={blocking.length > 0} loading={run.isPending} onClick={() => confirm('Run end of day now?') && run.mutate()}>Run EOD</Button>
          {blocking.length > 0 && <Button variant="danger" onClick={() => confirm('Force EOD despite failed checks? This is audited.') && run.mutate({ force: true })}>Force</Button>}
        </>} />
      <Card title="Pre-EOD checks" bodyClass="divide-y divide-slate-100">
        {data.checks.map((c, i) => (
          <div key={i} className="flex items-center gap-3 px-4 py-2.5 text-sm"><AlertTriangle className="size-4 text-amber-500" /><span className="flex-1">{c}</span></div>
        ))}
        {!data.checks.length && <p className="flex items-center gap-2 p-4 text-sm text-emerald-700"><CheckCircle2 className="size-4" /> All pre-EOD checks passed.</p>}
      </Card>
      <Card title="Run history" bodyClass="">
        <Table columns={[{ key: 'business_date', label: 'Business date', type: 'date' }, { key: 'type', label: 'Type' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'runner.name', label: 'Run by' }, { key: 'started_at', label: 'Started', type: 'datetime' }, { key: 'finished_at', label: 'Finished', type: 'datetime' }, { key: 'jobs', label: 'Jobs', render: (r) => <span className="text-xs text-slate-500">{r.jobs && Object.entries(r.jobs).map(([k, v]) => `${humanize(k)}: ${typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · ')}{r.exceptions && <span className="block text-rose-600">{r.exceptions}</span>}</span> }]} rows={data.runs} />
      </Card>
    </div>
  )
}

// ------------------------------------------------------------------ Audit trail
export function Audit() {
  const [row, setRow] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Administration · Operations" title="Audit Trail" subtitle="Immutable log of every create, change, approval, login and posting (who, what, when, from where)." />
      <ListCard url="/audit" onRowClick={setRow} filters={(p, set) => <>
        <input type="date" className="input w-auto" value={p.from || ''} onChange={(e) => set('from', e.target.value)} />
        <input type="date" className="input w-auto" value={p.to || ''} onChange={(e) => set('to', e.target.value)} />
        <FilterSelect value={p.event} onChange={(v) => set('event', v)} options={['created', 'updated', 'deleted', 'login', 'login_failed', 'logout', 'approved', 'rejected', 'password_reset']} placeholder="All events" />
      </>} columns={[
        { key: 'created_at', label: 'When', type: 'datetime' }, { key: 'user.username', label: 'User' }, { key: 'event', label: 'Event', type: 'status' }, { key: 'module', label: 'Module' },
        { key: 'auditable_type', label: 'Record', render: (r) => r.auditable_type ? `${r.auditable_type.split('\\').pop()} #${r.auditable_id}` : '—' }, { key: 'description', label: 'Description' }, { key: 'ip_address', label: 'IP' },
      ]} />
      <Modal open={!!row} onClose={() => setRow(null)} title={`Audit #${row?.id}`} size="lg">
        {row && <div className="grid gap-4 sm:grid-cols-2"><div><h4 className="mb-1 text-xs font-semibold uppercase text-slate-500">Before</h4><Payload value={row.old_values} /></div><div><h4 className="mb-1 text-xs font-semibold uppercase text-slate-500">After</h4><Payload value={row.new_values} /></div><div className="sm:col-span-2 text-xs text-slate-500">{row.user_agent}</div></div>}
      </Modal>
    </div>
  )
}

export { Payload }
