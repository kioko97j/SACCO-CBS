import { useEffect, useState } from 'react'
import { Save, ShieldCheck } from 'lucide-react'
import { useAction, useGet } from '../../lib/hooks'
import { OptionSelect } from '../../components/pickers'
import { Badge, Button, Card, Loading, PageHeader } from '../../components/ui'
import { label as humanize } from '../../lib/format'
import ResourcePage from './ResourcePage'

/** String settings that only accept a fixed vocabulary. */
const CHOICES = {
  'institution.licence_category': ['DT', 'NWDT'],
  'dividends.computation_basis': ['weighted_monthly', 'closing_balance'],
  'dividends.default_payout': ['fosa', 'capitalise', 'mpesa', 'bank'],
  'collections.writeoff_min_class': ['substandard', 'doubtful', 'loss'],
}

function SettingInput({ s, value, onChange, disabled }) {
  if (s.type === 'boolean') {
    return (
      <label className="inline-flex cursor-pointer items-center gap-2">
        <input type="checkbox" disabled={disabled} className="size-4 accent-brand-700" checked={value === true || value === '1' || value === 1} onChange={(e) => onChange(e.target.checked)} />
        <span className="text-sm text-slate-600">{value === true || value === '1' || value === 1 ? 'Enabled' : 'Disabled'}</span>
      </label>
    )
  }
  if (s.type === 'gl') return <OptionSelect source="gl" value={value ? Number(value) : null} onChange={onChange} disabled={disabled} />
  const choices = CHOICES[s.key] || s.options
  if (choices) {
    return (
      <select className="input" value={value ?? ''} disabled={disabled} onChange={(e) => onChange(e.target.value)}>
        {choices.map((c) => <option key={c} value={c}>{humanize(c)}</option>)}
      </select>
    )
  }
  if (s.type === 'json') {
    return <textarea className="input min-h-20 font-mono text-xs" disabled={disabled} value={typeof value === 'string' ? value : JSON.stringify(value)} onChange={(e) => { try { onChange(JSON.parse(e.target.value)) } catch { onChange(e.target.value) } }} />
  }
  return <input className="input" disabled={disabled} type={s.type === 'number' ? 'number' : s.type === 'date' ? 'date' : 'text'} step="any" value={value ?? ''} onChange={(e) => onChange(e.target.value)} />
}

/** SETUP screen backed by key/value settings (institution, security, GL mapping, M-Pesa rules...). */
export default function SettingsPage({ entry }) {
  const screen = entry.code
  const { data, isLoading } = useGet(`/settings/${screen}`)
  const [values, setValues] = useState({})
  const save = useAction('put', `/settings/${screen}`, { invalidate: [`/settings/${screen}`] })
  useEffect(() => { if (data) setValues(Object.fromEntries(data.settings.map((s) => [s.key, s.value]))) }, [data])
  if (isLoading) return <Loading />

  const groups = [...new Set(data.settings.map((s) => s.group))]
  const changed = Object.fromEntries(data.settings.filter((s) => JSON.stringify(values[s.key]) !== JSON.stringify(s.value)).map((s) => [s.key, values[s.key]]))
  const dirty = Object.keys(changed).length

  return (
    <div className="space-y-5">
      <PageHeader title={entry.label} crumbs="Setup" subtitle="Parameters set by the System Administrator. Every change is written to the audit trail."
        actions={<>{data.maker_checker && <Badge color="violet"><ShieldCheck className="mr-1 size-3" />Maker-checker on</Badge>}
          {data.can_edit && <Button icon={Save} disabled={!dirty} loading={save.isPending} onClick={() => save.mutate({ values: changed })}>{dirty ? `Save ${dirty} change${dirty > 1 ? 's' : ''}` : 'Saved'}</Button>}</>} />
      {groups.map((g) => (
        <Card key={g} title={humanize(g)} bodyClass="divide-y divide-slate-100">
          {data.settings.filter((s) => s.group === g).map((s) => (
            <div key={s.key} className="grid gap-2 px-4 py-3 sm:grid-cols-[1fr_minmax(0,22rem)] sm:items-center">
              <div>
                <div className="text-sm font-medium text-slate-800">{s.label}</div>
                <div className="text-xs text-slate-400">{s.description || s.key}</div>
              </div>
              <SettingInput s={s} value={values[s.key]} disabled={!data.can_edit} onChange={(v) => setValues((x) => ({ ...x, [s.key]: v }))} />
            </div>
          ))}
        </Card>
      ))}
      {!data.settings.length && <Card><p className="text-sm text-slate-500">No parameters configured for this screen.</p></Card>}
      {entry.resource && <ResourcePage resource={entry.resource} embedded />}
    </div>
  )
}
