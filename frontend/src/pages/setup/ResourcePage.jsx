import { useMemo, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { Plus, Pencil, Trash2, ShieldCheck } from 'lucide-react'
import { toast } from 'sonner'
import { api, errorMessage } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { useOptions } from '../../components/pickers'
import { Badge, Button, Card, Cell, Field, Loading, Modal, PageHeader, Pagination, SearchBox, Table, Tabs } from '../../components/ui'
import { label as humanize } from '../../lib/format'
import FieldInput from './FieldInput'

/** Show a ref/gl id as its label in the list. */
function RefLabel({ source, value, valueKey = 'id' }) {
  const { data = [] } = useOptions(source)
  const o = data.find((x) => String(x[valueKey]) === String(value))
  return o ? o.label : value ?? <span className="text-slate-300">—</span>
}

const cellType = (f) => ({ money: 'money', percent: 'number', number: 'number', boolean: 'boolean', date: 'date' }[f?.type] || (f?.name === 'status' ? 'status' : 'text'))

/** Generic SETUP screen driven by /api/setup/{resource}/schema. Every setup table in every module uses it. */
export default function ResourcePage({ resource, embedded }) {
  const [params, setParams] = useState({ page: 1, search: '' })
  const [editing, setEditing] = useState(null)
  const schema = useGet(`/setup/${resource}/schema`)
  const list = useGet(`/setup/${resource}`, params)
  const del = useAction('delete', `/setup/${resource}`, { invalidate: [`/setup/${resource}`] })
  const s = schema.data
  const fields = useMemo(() => Object.fromEntries((s?.fields || []).map((f) => [f.name, f])), [s])
  if (schema.isLoading) return <Loading />
  if (!s) return null

  const columns = s.columns.map((c) => {
    const f = fields[c]
    return {
      key: c, label: f?.label || humanize(c), type: cellType(f),
      render: f?.type === 'member'
        ? (r) => (r.member ? <span><b className="font-medium">{r.member.member_no}</b> {r.member.full_name}</span> : r[c])
        : f && (f.type === 'ref' || f.type === 'gl') ? (r) => <RefLabel source={f.type === 'gl' ? 'gl' : f.source} value={r[c]} valueKey={f.value_key} /> : undefined,
    }
  })
  if (s.can.edit || s.can.delete) {
    columns.push({
      key: '_a', label: '', align: 'right', render: (r) => (
        <div className="flex justify-end gap-1" onClick={(e) => e.stopPropagation()}>
          {s.can.edit && <Button size="sm" variant="ghost" icon={Pencil} onClick={() => setEditing(r.id)} aria-label="Edit" />}
          {s.can.delete && <Button size="sm" variant="ghost" icon={Trash2} onClick={() => confirm('Delete this record?') && del.mutate({ _url: `/setup/${resource}/${r.id}` })} aria-label="Delete" />}
        </div>
      ),
    })
  }

  return (
    <div>
      {!embedded && (
        <PageHeader title={s.title} crumbs="Setup" subtitle={s.maker_checker ? 'Changes are queued for approval by a second administrator.' : undefined}
          actions={<>{s.maker_checker && <Badge color="violet"><ShieldCheck className="mr-1 size-3" />Maker-checker on</Badge>}{s.can.create && <Button icon={Plus} onClick={() => setEditing('new')}>New</Button>}</>} />
      )}
      <Card bodyClass="" title={embedded ? s.title : undefined} actions={embedded && s.can.create ? <Button size="sm" icon={Plus} onClick={() => setEditing('new')}>New</Button> : undefined}>
        <div className="flex items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5">
          <SearchBox value={params.search} onChange={(v) => setParams({ ...params, search: v, page: 1 })} />
        </div>
        <Table columns={columns} rows={list.data?.data} loading={list.isLoading} onRowClick={s.can.edit ? (r) => setEditing(r.id) : undefined} />
        <Pagination page={list.data} onPage={(p) => setParams({ ...params, page: p })} />
      </Card>
      {editing && <ResourceForm resource={resource} schema={s} id={editing === 'new' ? null : editing} onClose={() => setEditing(null)} />}
    </div>
  )
}

function ResourceForm({ resource, schema, id, onClose }) {
  const qc = useQueryClient()
  const existing = useGet(id ? `/setup/${resource}/${id}` : null)
  const [data, setData] = useState(null)
  const [section, setSection] = useState(schema.sections?.[0])
  const [errors, setErrors] = useState({})
  const [busy, setBusy] = useState(false)
  const initial = useMemo(() => {
    if (id && !existing.data) return null
    if (id) return existing.data
    return Object.fromEntries(schema.fields.filter((f) => f.default !== undefined).map((f) => [f.name, f.default]))
  }, [id, existing.data, schema.fields])
  const form = data ?? initial
  if (!form) return <Modal open onClose={onClose} title="Loading…"><Loading /></Modal>
  const set = (k, v) => setData((d) => ({ ...(d ?? form), [k]: v }))

  const save = async () => {
    setBusy(true)
    setErrors({})
    try {
      const payload = Object.fromEntries(schema.fields.map((f) => [f.name, form[f.name] ?? (f.type === 'boolean' ? false : null)]))
      const res = id ? await api.put(`/setup/${resource}/${id}`, payload) : await api.post(`/setup/${resource}`, payload)
      toast.success(res.data.message)
      qc.invalidateQueries({ predicate: (q) => typeof q.queryKey[0] === 'string' && (q.queryKey[0].startsWith(`/setup/${resource}`) || q.queryKey[0] === '/options' || q.queryKey[0].startsWith('/approvals')) })
      onClose()
    } catch (e) {
      setErrors(e.response?.data?.errors || {})
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  const visible = schema.fields.filter((f) => !schema.sections || (f.section || schema.sections[0]) === section)
  return (
    <Modal open onClose={onClose} size={schema.sections || schema.fields.some((f) => f.type === 'rows') ? 'lg' : 'md'} title={`${id ? 'Edit' : 'New'} · ${schema.title}`}
      footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button onClick={save} loading={busy}>{schema.maker_checker ? 'Submit for approval' : 'Save'}</Button></>}>
      {schema.sections && <Tabs tabs={schema.sections.map((x) => [x, x])} value={section} onChange={setSection} />}
      <div className="grid gap-4 sm:grid-cols-2">
        {visible.map((f) => (
          <Field key={f.name} label={`${f.label}${f.required ? ' *' : ''}`} hint={f.help} error={errors[f.name]?.[0]} className={['rows', 'json', 'secret', 'textarea', 'multiselect', 'tags', 'member'].includes(f.type) ? 'sm:col-span-2' : ''}>
            <FieldInput field={f} value={form[f.name]} onChange={(v) => set(f.name, v)} />
          </Field>
        ))}
      </div>
    </Modal>
  )
}

export { Cell }
