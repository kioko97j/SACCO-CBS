import { useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { History, Link2, Send, Undo2, Inbox, Unlink } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { useOptions, MemberPicker } from '../../components/pickers'
import { Badge, Button, Card, Empty, Field, Modal, PageHeader, Pagination, SearchBox, Table, Tabs } from '../../components/ui'
import { FilterSelect, useSubmit } from '../../components/forms'

/** Table column with a tick box per row and a "toggle all" header. */
function useTicks(rows = [], key = 'id') {
  const [sel, setSel] = useState([])
  const ids = rows.map((r) => r[key])
  const all = ids.length > 0 && ids.every((i) => sel.includes(i))
  const col = {
    key: '_tick', label: <input type="checkbox" aria-label="Toggle selection" checked={all} onChange={() => setSel(all ? [] : ids)} />,
    render: (r) => <input type="checkbox" aria-label="Select" checked={sel.includes(r[key])} onClick={(e) => e.stopPropagation()} onChange={() => setSel((s) => (s.includes(r[key]) ? s.filter((x) => x !== r[key]) : [...s, r[key]]))} />,
  }
  return { sel: sel.filter((i) => ids.includes(i)), setSel, col }
}

export function StationLinkage() {
  const { can } = useAuth()
  const { data: stations = [] } = useOptions('stations')
  const [sid, setSid] = useState(null)
  const [params, setParams] = useState({ page: 1, search: '' })
  const [m, setM] = useState(null)
  const id = sid ?? stations[0]?.id
  const { data, isLoading } = useGet(id ? '/registry/station-members' : null, { station_id: id, ...params })
  const link = useAction('post', '/registry/station-link', { invalidate: ['/registry'] })
  return (
    <div>
      <PageHeader crumbs="Registry · Operations" title="Station Linkage" subtitle="Link members to their work stations (and through the zone, to the employer) for check-off and delegate elections." />
      <div className="mb-3 grid gap-3 lg:grid-cols-[18rem_1fr]">
        <Card title="Stations" bodyClass="max-h-[65vh] overflow-y-auto">
          {stations.length ? stations.map((s) => (
            <button key={s.id} onClick={() => { setSid(s.id); setParams({ page: 1, search: '' }) }} className={`block w-full border-b border-ofc-100 px-3 py-1.5 text-left text-[13px] ${s.id === id ? 'bg-accent-100 font-semibold' : 'hover:bg-ofc-100'}`}>{s.label}</button>
          )) : <Empty text="Create zones and stations under Registry › Setup" />}
        </Card>
        <Card bodyClass="" title={data ? `${data.station.name}${data.station.zone ? ` · ${data.station.zone.name}` : ''}${data.employer ? ` · ${data.employer.name}` : ''}` : 'Members'}>
          {can('registry.station_linkage.edit') && id && (
            <div className="flex flex-wrap items-end gap-2 border-b border-ofc-200 bg-ofc-50 px-3 py-2">
              <div className="min-w-72 flex-1"><MemberPicker value={m} onChange={setM} /></div>
              <Button icon={Link2} disabled={!m} loading={link.isPending} onClick={() => link.mutate({ member_id: m.id, station_id: id }, { onSuccess: () => setM(null) })}>Link to station</Button>
            </div>
          )}
          <div className="border-b border-ofc-200 px-3 py-1.5"><SearchBox value={params.search} onChange={(v) => setParams({ page: 1, search: v })} /></div>
          <Table loading={isLoading} rows={data?.data} empty="No members linked to this station"
            columns={[{ key: 'member_no', label: 'Member #' }, { key: 'full_name', label: 'Name', render: (r) => `${r.first_name} ${r.last_name}` }, { key: 'payroll_no', label: 'Payroll #' },
              { key: 'phone', label: 'Phone' }, { key: 'status', label: 'Status', type: 'status' },
              { key: '_a', label: '', render: (r) => can('registry.station_linkage.edit') && <Button size="sm" variant="ghost" icon={Unlink} onClick={() => confirm(`Remove ${r.first_name} ${r.last_name} from this station?`) && link.mutate({ member_id: r.id, station_id: null })}>Unlink</Button> }]} />
          {data && <Pagination page={data} onPage={(p) => setParams({ ...params, page: p })} />}
        </Card>
      </div>
    </div>
  )
}

function FileHistory({ file, onClose }) {
  const { data, isLoading } = useGet(`/registry/files/${file.id}/history`)
  return (
    <Modal open onClose={onClose} size="lg" title={`File movement · ${file.file_no} · ${file.member_name}`}>
      <Table loading={isLoading} rows={data} empty="This file has never left the registry"
        columns={[{ key: 'dispatched_at', label: 'Dispatched', type: 'datetime' }, { key: 'from', label: 'From' }, { key: 'to', label: 'To' }, { key: 'dispatched_by_name', label: 'By' },
          { key: 'carrier', label: 'Carrier' }, { key: 'received_at', label: 'Received', type: 'datetime' }, { key: 'received_by_name', label: 'Received by' }, { key: 'remarks', label: 'Remarks' }, { key: 'status', label: 'Status', type: 'status' }]} />
    </Modal>
  )
}

const fileCols = [{ key: 'file_no', label: 'File #' }, { key: 'member_no', label: 'Member #' }, { key: 'member_name', label: 'Member' }, { key: 'department.name', label: 'Now with' },
  { key: 'status', label: 'Status', render: (f) => <Badge value={f.status} color={{ in_registry: 'emerald', in_transit: 'amber', out: 'sky' }[f.status]}>{f.status.replace(/_/g, ' ')}</Badge> }]

function FilesList({ status, render }) {
  const [params, setParams] = useState({ page: 1, search: '', status, department_id: undefined })
  const { data, isLoading } = useGet('/registry/files', { per_page: 50, ...params })
  const set = (k, v) => setParams((p) => ({ ...p, [k]: v, page: 1 }))
  return render({ data, isLoading, params, set, page: (p) => setParams({ ...params, page: p }) })
}

function DispatchTab() {
  const [to, setTo] = useState({ to_department_id: '', carrier: '', remarks: '' })
  const { data: depts = [] } = useOptions('departments')
  const go = useSubmit({ url: '/registry/dispatch', invalidate: ['/registry'] })
  return (
    <FilesList render={({ data, isLoading, params, set, page }) => <DispatchInner {...{ data, isLoading, params, set, page, to, setTo, depts, go }} />} />
  )
}

function DispatchInner({ data, isLoading, params, set, page, to, setTo, depts, go }) {
  const t = useTicks(data?.data)
  const rows = data?.data || []
  const send = () => go.submit({ items: rows.filter((f) => t.sel.includes(f.id)).map((f) => ({ member_id: f.member_id, to_department_id: +to.to_department_id, carrier: to.carrier || null, remarks: to.remarks || null })) }).then((r) => r && t.setSel([]))
  return (
    <Card bodyClass="">
      <div className="flex flex-wrap items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5">
        <SearchBox value={params.search} onChange={(v) => set('search', v)} placeholder="File #, member #, payroll # or name…" />
        <FilterSelect value={params.status} onChange={(v) => set('status', v)} options={['in_registry', 'out', 'in_transit']} placeholder="Any location" />
      </div>
      <Table columns={[t.col, ...fileCols]} rows={rows} loading={isLoading} empty="No files" />
      <Pagination page={data} onPage={page} />
      <div className="grid gap-3 border-t border-ofc-200 p-3 sm:grid-cols-4">
        <Field label="Send to department *"><select className="input" value={to.to_department_id} onChange={(e) => setTo({ ...to, to_department_id: e.target.value })}><option value="">Select…</option>{depts.map((d) => <option key={d.id} value={d.id}>{d.label}</option>)}</select></Field>
        <Field label="Carried by"><input className="input" value={to.carrier} onChange={(e) => setTo({ ...to, carrier: e.target.value })} /></Field>
        <Field label="Remarks" className="sm:col-span-2"><input className="input" value={to.remarks} onChange={(e) => setTo({ ...to, remarks: e.target.value })} /></Field>
      </div>
      <div className="action-bar justify-end"><span className="mr-auto text-xs">{t.sel.length} file(s) selected</span><Button icon={Send} loading={go.busy} disabled={!t.sel.length || !to.to_department_id} onClick={send}>Dispatch</Button></div>
    </Card>
  )
}

function ReceiveTab() {
  const { data, isLoading } = useGet('/registry/incoming')
  const t = useTicks(data?.data)
  const go = useSubmit({ url: '/registry/receive', invalidate: ['/registry'] })
  return (
    <Card bodyClass="" title={`Files coming to ${data?.department || 'your department'}`}>
      <Table columns={[t.col, { key: 'file_no', label: 'File #' }, { key: 'member_no', label: 'Member #' }, { key: 'member_name', label: 'Member' }, { key: 'from', label: 'From' }, { key: 'to', label: 'To' },
        { key: 'carrier', label: 'Carrier' }, { key: 'dispatched_at', label: 'Dispatched', type: 'datetime' }, { key: 'remarks', label: 'Remarks' }]} rows={data?.data} loading={isLoading} empty="No files in transit to you" />
      <div className="action-bar justify-end"><span className="mr-auto text-xs">{t.sel.length} file(s) selected</span><Button icon={Inbox} loading={go.busy} disabled={!t.sel.length} onClick={() => go.submit({ movement_ids: t.sel }).then((r) => r && t.setSel([]))}>Receive</Button></div>
    </Card>
  )
}

function RecallTab() {
  const go = useSubmit({ url: '/registry/recall', invalidate: ['/registry'] })
  return (
    <FilesList status="out" render={({ data, isLoading, params, set, page }) => <RecallInner {...{ data, isLoading, params, set, page, go }} />} />
  )
}

function RecallInner({ data, isLoading, params, set, page, go }) {
  const t = useTicks(data?.data)
  return (
    <Card bodyClass="" title="Files out of the registry">
      <div className="flex flex-wrap items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5"><SearchBox value={params.search} onChange={(v) => set('search', v)} /></div>
      <Table columns={[t.col, ...fileCols]} rows={data?.data} loading={isLoading} empty="All files are in the registry" />
      <Pagination page={data} onPage={page} />
      <div className="action-bar justify-end"><span className="mr-auto text-xs">Only registry staff can recall files.</span><Button icon={Undo2} loading={go.busy} disabled={!t.sel.length} onClick={() => go.submit({ file_ids: t.sel }).then((r) => r && t.setSel([]))}>Recall</Button></div>
    </Card>
  )
}

function CatalogueTab() {
  const [hist, setHist] = useState(null)
  const { data: depts = [] } = useOptions('departments')
  return (
    <FilesList render={({ data, isLoading, params, set, page }) => (
      <Card bodyClass="">
        <div className="flex flex-wrap items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5">
          <SearchBox value={params.search} onChange={(v) => set('search', v)} placeholder="File #, member #, payroll # or name…" />
          <FilterSelect value={params.status} onChange={(v) => set('status', v)} options={['in_registry', 'out', 'in_transit']} placeholder="Any location" />
          <FilterSelect value={params.department_id} onChange={(v) => set('department_id', v)} options={depts.map((d) => [d.id, d.label])} placeholder="Any department" />
        </div>
        <Table onRowClick={setHist} columns={[...fileCols, { key: 'last_movement.dispatched_at', label: 'Last moved', type: 'datetime' }, { key: '_h', label: '', render: () => <History className="ml-auto size-4 text-ofc-500" /> }]} rows={data?.data} loading={isLoading} empty="No files" />
        <Pagination page={data} onPage={page} />
        {hist && <FileHistory file={hist} onClose={() => setHist(null)} />}
      </Card>
    )} />
  )
}

/** Member file tracking: registry dispatches files to departments, departments receive and pass them on, registry recalls them. */
export function FileTracking() {
  const { can } = useAuth()
  const [sp, setSp] = useSearchParams()
  const tabs = [can('registry.file_tracking.create') && ['dispatch', 'Dispatch'], can('registry.file_tracking.edit') && ['receive', 'Receive'], can('registry.file_tracking.edit') && ['recall', 'Recall'], ['catalogue', 'Catalogue']].filter(Boolean)
  const tab = tabs.some(([k]) => k === sp.get('tab')) ? sp.get('tab') : tabs[0][0]
  return (
    <div>
      <PageHeader crumbs="Registry · Operations" title="File Tracking" subtitle="Where every member file is. A file in transit can only be received by the department it was sent to." />
      <Tabs tabs={tabs} value={tab} onChange={(t) => setSp({ tab: t })} />
      {tab === 'dispatch' && <DispatchTab />}
      {tab === 'receive' && <ReceiveTab />}
      {tab === 'recall' && <RecallTab />}
      {tab === 'catalogue' && <CatalogueTab />}
    </div>
  )
}
