import { useState } from 'react'
import { Plus, Trash2, X } from 'lucide-react'
import { MemberPicker, OptionSelect, useOptions } from '../../components/pickers'
import { useGet } from '../../lib/hooks'
import { Button, Textarea } from '../../components/ui'
import { label as humanize } from '../../lib/format'

/** Renders one field from config/setup_resources.php by its type. */
export default function FieldInput({ field: f, value, onChange }) {
  switch (f.type) {
    case 'textarea':
      return <Textarea value={value ?? ''} onChange={(e) => onChange(e.target.value)} />
    case 'number': case 'money': case 'percent':
      return (
        <div className="relative">
          <input type="number" step="any" className="input pr-12" value={value ?? ''} onChange={(e) => onChange(e.target.value === '' ? null : e.target.value)} />
          {f.type !== 'number' && <span className="pointer-events-none absolute right-3 top-2 text-xs text-slate-400">{f.type === 'money' ? 'KES' : '%'}</span>}
        </div>
      )
    case 'boolean':
      return (
        <label className="inline-flex cursor-pointer items-center gap-2 py-1.5">
          <input type="checkbox" className="size-4 rounded border-slate-300 text-brand-700 accent-brand-700" checked={!!value} onChange={(e) => onChange(e.target.checked)} />
          <span className="text-sm text-slate-600">{value ? 'Yes' : 'No'}</span>
        </label>
      )
    case 'date':
      return <input type="date" className="input" value={value ? String(value).slice(0, 10) : ''} onChange={(e) => onChange(e.target.value || null)} />
    case 'select':
      return (
        <select className="input" value={value ?? ''} onChange={(e) => onChange(e.target.value || null)}>
          <option value="">Select…</option>
          {(f.options || []).map((o) => (Array.isArray(o) ? <option key={o[0]} value={o[0]}>{o[1]}</option> : <option key={o} value={o}>{humanize(o)}</option>))}
        </select>
      )
    case 'gl':
      return <OptionSelect source="gl" value={value} onChange={onChange} placeholder="Select GL account…" />
    case 'member':
      return <MemberIdInput value={value} onChange={onChange} />
    case 'ref':
      return <OptionSelect source={f.source} value={value} onChange={onChange} valueKey={f.value_key || 'id'} />
    case 'multiselect':
      return <MultiSelect f={f} value={value || []} onChange={onChange} />
    case 'tags':
      return <Tags value={value || []} onChange={onChange} />
    case 'secret':
      return (
        <div className="grid gap-2 sm:grid-cols-2">
          {(f.keys || []).map((k) => (
            <div key={k}>
              <span className="mb-0.5 block text-[11px] text-slate-500">{humanize(k)}</span>
              <input type="password" autoComplete="new-password" className="input" placeholder={value?.[k] ? '•••••• saved (leave blank to keep)' : 'not set'} onChange={(e) => onChange({ ...(value || {}), [k]: e.target.value })} />
            </div>
          ))}
        </div>
      )
    case 'json':
      return <JsonInput value={value} onChange={onChange} />
    case 'rows':
      return <Rows f={f} value={value || []} onChange={onChange} />
    default:
      return <input className="input" value={value ?? ''} onChange={(e) => onChange(e.target.value)} />
  }
}

function MultiSelect({ f, value, onChange }) {
  const { data = [] } = useOptions(f.source)
  const opts = f.source ? data.map((o) => ({ v: o[f.value_key || 'id'], l: o.label })) : (f.options || []).map((o) => ({ v: o, l: humanize(o) }))
  const toggle = (v) => onChange(value.includes(v) ? value.filter((x) => x !== v) : [...value, v])
  return (
    <div className="flex flex-wrap gap-1.5 rounded-md border border-slate-200 p-2">
      {opts.map((o) => (
        <button type="button" key={o.v} onClick={() => toggle(o.v)} className={`rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset transition ${value.includes(o.v) ? 'bg-brand-700 text-white ring-brand-700' : 'bg-surface text-slate-600 ring-slate-300 hover:bg-slate-50'}`}>{o.l}</button>
      ))}
      {!opts.length && <span className="text-xs text-slate-400">No options</span>}
    </div>
  )
}

function Tags({ value, onChange }) {
  const [t, setT] = useState('')
  const add = () => { if (t.trim()) { onChange([...value, t.trim()]); setT('') } }
  return (
    <div className="flex flex-wrap items-center gap-1.5 rounded-md border border-slate-300 bg-surface p-1.5">
      {value.map((v, i) => (
        <span key={i} className="inline-flex items-center gap-1 rounded bg-slate-100 px-2 py-0.5 text-xs">{v}<button type="button" onClick={() => onChange(value.filter((_, j) => j !== i))}><X className="size-3" /></button></span>
      ))}
      <input className="min-w-24 flex-1 px-1 text-sm outline-none" value={t} onChange={(e) => setT(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add() } }} onBlur={add} placeholder="Type and press Enter" />
    </div>
  )
}

function JsonInput({ value, onChange }) {
  const [text, setText] = useState(() => (value ? JSON.stringify(value, null, 2) : ''))
  const [bad, setBad] = useState(false)
  return (
    <div>
      <textarea className={`input min-h-28 font-mono text-xs ${bad ? 'border-rose-400' : ''}`} value={text} onChange={(e) => {
        setText(e.target.value)
        try { onChange(e.target.value.trim() ? JSON.parse(e.target.value) : null); setBad(false) } catch { setBad(true) }
      }} />
      {bad && <span className="text-xs text-rose-600">Invalid JSON</span>}
    </div>
  )
}

/** Repeating sub-table (e.g. workflow levels, interest tiers, tariff bands). */
function Rows({ f, value, onChange }) {
  const set = (i, k, v) => onChange(value.map((r, j) => (j === i ? { ...r, [k]: v } : r)))
  return (
    <div className="overflow-x-auto rounded-md border border-slate-200">
      <table className="min-w-full text-sm">
        <thead className="bg-slate-50"><tr>{f.columns.map((c) => <th key={c.name} className="th">{c.label}</th>)}<th className="w-8" /></tr></thead>
        <tbody>
          {value.map((r, i) => (
            <tr key={i} className="border-t border-slate-100">
              {f.columns.map((c) => <td key={c.name} className="p-1.5 align-top min-w-32"><FieldInput field={c} value={r[c.name]} onChange={(v) => set(i, c.name, v)} /></td>)}
              <td className="p-1.5"><button type="button" onClick={() => onChange(value.filter((_, j) => j !== i))} className="text-slate-400 hover:text-rose-600" aria-label="Remove row"><Trash2 className="size-4" /></button></td>
            </tr>
          ))}
        </tbody>
      </table>
      <div className="border-t border-slate-100 p-1.5"><Button type="button" size="sm" variant="ghost" icon={Plus} onClick={() => onChange([...value, {}])}>Add row</Button></div>
    </div>
  )
}

/** Member picker that stores the member id (used by setup tables such as delegates). */
function MemberIdInput({ value, onChange }) {
  const { data } = useGet(value ? '/members/lookup' : null, { id: value })
  const m = value ? data?.[0] : null
  if (value && !m) return <div className="input text-slate-400">Loading member…</div>
  return <MemberPicker value={m} onChange={(x) => onChange(x?.id ?? null)} />
}
