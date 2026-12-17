import { useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { api, errorMessage } from '../lib/api'
import { useGet } from '../lib/hooks'
import FieldInput from '../pages/setup/FieldInput'
import { AccountSelect, LoanSelect, MemberPicker, TargetPicker } from './pickers'
import { Button, Card, Field, Modal, Pagination, SearchBox, Table } from './ui'

const wide = ['rows', 'json', 'secret', 'textarea', 'multiselect', 'tags', 'target', 'member']

/**
 * Field renderer for operation forms. Adds member/account/loan/target/file to the setup field types.
 * `values` is the whole form so dependent pickers (account of the chosen member) can work.
 */
export function FormField({ f, values, set }) {
  const v = values[f.name]
  const memberId = f.memberFrom ? values[f.memberFrom]?.id ?? values[f.memberFrom] : undefined
  switch (f.type) {
    case 'member': return <MemberPicker value={v} onChange={(m) => set(f.name, m)} />
    case 'account': return <AccountSelect memberId={memberId} type={f.productType} value={v} onChange={(id) => set(f.name, id)} />
    case 'loan': return <LoanSelect memberId={memberId} value={v} onChange={(id) => set(f.name, id)} />
    case 'target': return <TargetPicker memberId={memberId} value={v} onChange={(t) => set(f.name, t)} exclude={f.exclude} />
    case 'file': return <input type="file" accept={f.accept} className="input py-1.5" onChange={(e) => set(f.name, e.target.files[0])} />
    case 'password': return <input type="password" className="input" value={v ?? ''} onChange={(e) => set(f.name, e.target.value)} />
    default: return <FieldInput field={f} value={v} onChange={(x) => set(f.name, x)} />
  }
}

/** Convert form values to an API body: member objects → ids, target pickers → target/target_id, files → FormData. */
export function toBody(fields, values) {
  const body = {}
  for (const f of fields) {
    if (f.show && !f.show(values)) continue
    const v = values[f.name]
    if (f.type === 'member') body[f.name] = v?.id ?? null
    else if (f.type === 'target') { body.target = v?.target || 'default'; body.target_id = v?.target_id ?? null }
    else if (f.type === 'boolean') body[f.name] = !!v
    else if (v !== undefined && v !== '') body[f.name] = v
  }
  if (fields.some((f) => f.type === 'file')) {
    const fd = new FormData()
    Object.entries(body).forEach(([k, v]) => v !== null && v !== undefined && fd.append(k, typeof v === 'boolean' ? (v ? 1 : 0) : v))
    return fd
  }
  return body
}

export function FormGrid({ fields, values, set, errors = {} }) {
  return (
    <div className="grid gap-4 sm:grid-cols-2">
      {fields.filter((f) => !f.show || f.show(values)).map((f) => (
        <Field key={f.name} label={f.label ? `${f.label}${f.required ? ' *' : ''}` : undefined} hint={f.help} error={errors[f.name]?.[0] || (f.type === 'target' && errors.target_id?.[0])}
          className={f.span === 1 ? '' : wide.includes(f.type) || f.span === 2 ? 'sm:col-span-2' : ''}>
          <FormField f={f} values={values} set={set} />
        </Field>
      ))}
    </div>
  )
}

/** Submit a form to the API, toast the message, invalidate lists. */
export function useSubmit({ method = 'post', url, invalidate = [], onDone }) {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const [errors, setErrors] = useState({})
  const submit = async (body, urlOverride) => {
    setBusy(true)
    setErrors({})
    try {
      const res = await api.request({ method, url: urlOverride || url, data: body })
      toast.success(res.data?.message || 'Saved')
      qc.invalidateQueries({ predicate: (q) => typeof q.queryKey[0] === 'string' && (invalidate.some((p) => q.queryKey[0].startsWith(p)) || q.queryKey[0].startsWith('/approvals')) })
      onDone?.(res.data)
      return res.data
    } catch (e) {
      setErrors(e.response?.data?.errors || {})
      toast.error(errorMessage(e))
      return null
    } finally {
      setBusy(false)
    }
  }
  return { submit, busy, errors }
}

/** A modal form. fields: [{name,label,type,required,options,source,memberFrom,show(values),help,span}] */
export function FormModal({ open, onClose, title, fields, initial = {}, method = 'post', url, invalidate = [], submitLabel = 'Submit', size, transform, onDone, children }) {
  const [values, setValues] = useState(initial)
  const { submit, busy, errors } = useSubmit({ method, url, invalidate, onDone: (d) => { onDone?.(d); onClose() } })
  if (!open) return null
  const set = (k, v) => setValues((s) => ({ ...s, [k]: v }))
  const go = (e) => {
    e?.preventDefault()
    const body = toBody(fields, values)
    submit(transform ? transform(body, values) : body)
  }
  return (
    <Modal open onClose={onClose} title={title} size={size}
      footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button onClick={go} loading={busy}>{submitLabel}</Button></>}>
      <form onSubmit={go}>
        {typeof children === 'function' ? children(values, set) : children}
        <FormGrid fields={fields} values={values} set={set} errors={errors} />
        <button type="submit" className="hidden" />
      </form>
    </Modal>
  )
}

/** Paged list from a Laravel paginator endpoint with search and optional filters. */
export function ListCard({ url, columns, params: fixed = {}, filters, onRowClick, title, actions, searchable = true, empty, dataKey }) {
  const [params, setParams] = useState({ page: 1, search: '' })
  const { data, isLoading } = useGet(url, { ...fixed, ...params })
  const page = dataKey ? data?.[dataKey] : data
  const rows = Array.isArray(page) ? page : page?.data
  return (
    <Card bodyClass="" title={title} actions={actions}>
      {(searchable || filters) && (
        <div className="flex flex-wrap items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5">
          {searchable && <SearchBox value={params.search} onChange={(v) => setParams({ ...params, search: v, page: 1 })} />}
          {filters?.(params, (k, v) => setParams({ ...params, [k]: v, page: 1 }))}
        </div>
      )}
      <Table columns={columns} rows={rows} loading={isLoading} onRowClick={onRowClick} empty={empty} />
      {!Array.isArray(page) && <Pagination page={page} onPage={(p) => setParams({ ...params, page: p })} />}
    </Card>
  )
}

/** Small select used in list filter bars. */
export const FilterSelect = ({ value, onChange, options, placeholder = 'All' }) => (
  <select className="input w-auto" value={value ?? ''} onChange={(e) => onChange(e.target.value || undefined)}>
    <option value="">{placeholder}</option>
    {options.map((o) => (Array.isArray(o) ? <option key={o[0]} value={o[0]}>{o[1]}</option> : <option key={o} value={o}>{o.replace(/_/g, ' ')}</option>))}
  </select>
)

/** Table column showing an eager-loaded member relation. */
export const memberCol = (key = 'member', label = 'Member') => ({
  key, label, render: (r) => {
    const m = key.split('.').reduce((o, k) => o?.[k], r)
    return m ? <span><b className="font-medium">{m.member_no}</b> <span className="text-slate-600">{m.first_name} {m.last_name}</span></span> : '—'
  },
})
