import { useEffect, useState } from 'react'
import clsx from 'clsx'
import { Loader2, X, ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight, Search, Inbox } from 'lucide-react'
import { money, date, datetime, label as humanize } from '../lib/format'

export function Button({ variant = 'primary', size = 'md', loading, className, children, icon: Icon, ...p }) {
  const v = {
    primary: 'radiant border border-transparent bg-brand-600 text-white shadow-sm disabled:opacity-50',
    secondary: 'border border-ofc-300 bg-surface text-ofc-900 shadow-sm hover:border-accent-400 hover:bg-accent-50 disabled:opacity-50',
    danger: 'border border-transparent bg-danger text-white shadow-sm hover:brightness-110 disabled:opacity-50',
    ghost: 'border border-transparent text-ofc-800 hover:border-accent-300 hover:bg-accent-50 disabled:opacity-50',
    success: 'border border-transparent bg-success text-white shadow-sm hover:brightness-110 disabled:opacity-50',
  }[variant]
  const s = { sm: 'px-2 py-0.5 text-xs', md: 'px-3.5 py-[5px] text-[13px]', lg: 'px-5 py-2 text-sm' }[size]
  return (
    <button className={clsx('inline-flex items-center justify-center gap-1.5 rounded-md font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-ofc-400/60 disabled:cursor-not-allowed', v, s, className)} disabled={loading || p.disabled} {...p}>
      {loading ? <Loader2 className="size-4 animate-spin" /> : Icon ? <Icon className="size-4" /> : null}
      {children}
    </button>
  )
}

export const Card = ({ className, title, actions, children, bodyClass }) => (
  <div className={clsx('card', className)}>
    {(title || actions) && (
      <div className="card-head flex items-center justify-between gap-3 px-3 py-1.5">
        <h3 className="text-[13px] font-semibold text-ofc-900">{title}</h3>
        <div className="flex items-center gap-2">{actions}</div>
      </div>
    )}
    <div className={clsx(bodyClass ?? 'p-4')}>{children}</div>
  </div>
)

const statusColors = {
  active: 'emerald', approved: 'emerald', posted: 'emerald', disbursed: 'emerald', paid: 'emerald', success: 'emerald', matched: 'emerald', open: 'emerald', confirmed: 'emerald', accepted: 'emerald', sent: 'emerald', closed: 'slate', completed: 'emerald', allocated: 'emerald', performing: 'emerald', online: 'emerald',
  pending: 'amber', applied: 'amber', appraised: 'sky', pending_approval: 'amber', awaiting_approval: 'amber', applicant: 'amber', queued: 'amber', draft: 'slate', computed: 'sky', notice: 'amber', uploaded: 'sky', watch: 'amber', offer_accepted: 'sky', received: 'sky', batched: 'sky', closing: 'amber', variance: 'amber',
  rejected: 'rose', failed: 'rose', suspense: 'rose', frozen: 'rose', blocked: 'rose', locked: 'slate', written_off: 'rose', cancelled: 'slate', reversed: 'slate', dormant: 'slate', suspended: 'rose', withdrawn: 'slate', deceased: 'slate', substandard: 'orange', doubtful: 'rose', loss: 'rose', unmatched: 'rose', missing_in_cbs: 'rose', exit_in_progress: 'amber', declined: 'rose', broken: 'slate', released: 'slate', refunded: 'slate',
}
const colorClass = {
  emerald: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', amber: 'bg-amber-50 text-amber-700 ring-amber-600/20', rose: 'bg-rose-50 text-rose-700 ring-rose-600/20',
  slate: 'bg-slate-100 text-slate-600 ring-slate-500/20', sky: 'bg-sky-50 text-sky-700 ring-sky-600/20', orange: 'bg-orange-50 text-orange-700 ring-orange-600/20', violet: 'bg-violet-50 text-violet-700 ring-violet-600/20',
}
export function Badge({ value, color, children }) {
  const c = color || statusColors[value] || 'slate'
  return <span className={clsx('inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset', colorClass[c])}>{children ?? humanize(value)}</span>
}

export function Modal({ open, onClose, title, children, footer, size = 'md' }) {
  useEffect(() => {
    if (!open) return
    const h = (e) => e.key === 'Escape' && onClose?.()
    window.addEventListener('keydown', h)
    return () => window.removeEventListener('keydown', h)
  }, [open, onClose])
  if (!open) return null
  const w = { sm: 'max-w-md', md: 'max-w-2xl', lg: 'max-w-4xl', xl: 'max-w-6xl' }[size]
  return (
    <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ofc-900/30 p-4 pt-[6vh]" onMouseDown={(e) => e.target === e.currentTarget && onClose?.()}>
      <div className={clsx('w-full overflow-hidden rounded-lg border border-ofc-300 bg-surface shadow-2xl', w)}>
        <div className="pane-head flex items-center justify-between border-b border-ofc-300 px-3 py-1.5">
          <h2 className="text-[13px] font-semibold">{title}</h2>
          <button onClick={onClose} className="rounded-md p-0.5 text-ofc-700 hover:bg-danger hover:text-white" aria-label="Close"><X className="size-4" /></button>
        </div>
        <div className="max-h-[72vh] overflow-y-auto px-4 py-3">{children}</div>
        {footer && <div className="action-bar justify-end">{footer}</div>}
      </div>
    </div>
  )
}

export const Field = ({ label, hint, error, children, className }) => (
  <label className={clsx('block', className)}>
    {label && <span className="label">{label}</span>}
    {children}
    {hint && !error && <span className="mt-1 block text-xs text-slate-400">{hint}</span>}
    {error && <span className="mt-1 block text-xs text-rose-600">{error}</span>}
  </label>
)
export const Input = (p) => <input className="input" {...p} />
export const Textarea = (p) => <textarea className="input min-h-20" {...p} />
export function Select({ options = [], placeholder = 'Select…', ...p }) {
  return (
    <select className="input" {...p}>
      <option value="">{placeholder}</option>
      {options.map((o) => {
        const [v, l] = typeof o === 'object' ? [o.value ?? o.id, o.label ?? o.name] : [o, humanize(o)]
        return <option key={v} value={v}>{l}</option>
      })}
    </select>
  )
}

export const Spinner = ({ className }) => <Loader2 className={clsx('size-5 animate-spin text-brand-600', className)} />
export const Loading = () => <div className="flex items-center justify-center py-16"><Spinner className="size-7" /></div>
export const Empty = ({ text = 'Nothing here yet' }) => (
  <div className="flex flex-col items-center justify-center gap-2 py-12 text-slate-400"><Inbox className="size-8" /><span className="text-sm">{text}</span></div>
)

export const PageHeader = ({ title, subtitle, actions, crumbs }) => (
  <div className="mb-3 flex flex-wrap items-end justify-between gap-3 border-b border-ofc-300 pb-2">
    <div>
      {crumbs && <div className="text-[11px] font-semibold uppercase tracking-wide text-ofc-600">{crumbs}</div>}
      <h1 className="text-[17px] font-semibold text-ofc-900">{title}</h1>
      {subtitle && <p className="mt-0.5 text-[13px] text-slate-500">{subtitle}</p>}
    </div>
    <div className="flex flex-wrap items-center gap-2">{actions}</div>
  </div>
)

export function Tabs({ tabs, value, onChange }) {
  return (
    <div className="mb-3 flex gap-0.5 overflow-x-auto overflow-y-hidden border-b border-ofc-300 [scrollbar-width:none]">
      {tabs.map((t) => {
        const [k, l] = Array.isArray(t) ? t : [t, humanize(t)]
        return (
          <button key={k} onClick={() => onChange(k)} className={clsx('-mb-px whitespace-nowrap rounded-t-[4px] border px-3 py-1 text-[13px] transition', value === k ? 'border-ofc-300 border-b-surface bg-surface font-semibold text-ofc-900' : 'border-transparent bg-ofc-50 text-ofc-800 hover:bg-accent-100')}>{l}</button>
        )
      })}
    </div>
  )
}

export const Stat = ({ label, value, sub, tone = 'default', icon: Icon }) => (
  <div className="card p-3">
    <div className="flex items-start justify-between">
      <div className="text-[11px] font-semibold uppercase tracking-wide text-ofc-700">{label}</div>
      {Icon && <Icon className="size-4 text-slate-400" />}
    </div>
    <div className={clsx('mt-1.5 text-2xl font-semibold tabular-nums', { default: 'text-slate-900', good: 'text-emerald-700', bad: 'text-rose-700', warn: 'text-amber-700' }[tone])}>{value}</div>
    {sub && <div className="mt-0.5 text-xs text-slate-500">{sub}</div>}
  </div>
)

export const KV = ({ items, cols = 3 }) => (
  <dl className={clsx('grid gap-x-6 gap-y-3 text-sm', { 2: 'sm:grid-cols-2', 3: 'sm:grid-cols-3', 4: 'sm:grid-cols-4' }[cols])}>
    {items.filter(Boolean).map(([k, v]) => (
      <div key={k}><dt className="text-xs text-slate-500">{k}</dt><dd className="font-medium text-slate-800">{v ?? '—'}</dd></div>
    ))}
  </dl>
)

/** Format a cell by type: money | date | datetime | status | boolean | number | text */
export function Cell({ type, value }) {
  if (value === null || value === undefined || value === '') return <span className="text-slate-300">—</span>
  switch (type) {
    case 'money': return <span className="tabular-nums">{money(value)}</span>
    case 'number': return <span className="tabular-nums">{value}</span>
    case 'date': return date(value)
    case 'datetime': return datetime(value)
    case 'status': return <Badge value={value} />
    case 'boolean': return value ? <Badge color="emerald">Yes</Badge> : <Badge color="slate">No</Badge>
    default: return typeof value === 'object' ? JSON.stringify(value) : String(value)
  }
}

/**
 * Table for API data. columns: [{key, label, type, render(row), align}]
 * page: Laravel paginator ({data, current_page, last_page, total}) or a plain array.
 */
export function Table({ columns, rows, onRowClick, loading, empty, footer, dense }) {
  if (loading) return <Loading />
  if (!rows?.length) return <Empty text={empty} />
  return (
    <div className="overflow-x-auto">
      <table className="min-w-full divide-y divide-ofc-100">
        <thead>
          <tr>{columns.map((c) => <th key={c.key} className={clsx('th', (c.type === 'money' || c.type === 'number' || c.align === 'right') && 'text-right')}>{c.label ?? humanize(c.key)}</th>)}</tr>
        </thead>
        <tbody className="divide-y divide-ofc-100">
          {rows.map((r, i) => (
            <tr key={r.id ?? i} onClick={onRowClick ? () => onRowClick(r) : undefined} className={clsx('hover:bg-ofc-100', onRowClick && 'cursor-pointer', r.bold && 'font-semibold bg-ofc-50')}>
              {columns.map((c) => (
                <td key={c.key} className={clsx('td', dense && 'py-1.5', (c.type === 'money' || c.type === 'number' || c.align === 'right') && 'num')}>
                  {c.render ? c.render(r) : <Cell type={c.type} value={c.key.split('.').reduce((o, k) => o?.[k], r)} />}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
        {footer && <tfoot className="border-t-2 border-ofc-300 bg-ofc-50 font-semibold">{footer}</tfoot>}
      </table>
    </div>
  )
}

export function Pagination({ page, onPage }) {
  if (!page?.total) return null
  const cur = page.current_page || 1
  const last = page.last_page || 1
  const nav = 'rounded-md p-0.5 text-ofc-800 enabled:hover:bg-accent-100 disabled:opacity-35'
  return (
    <div className="action-bar justify-between text-xs text-ofc-900">
      <span>{page.total} record{page.total === 1 ? '' : 's'}</span>
      {last > 1 && (
        <div className="flex items-center gap-1 rounded-md border border-ofc-300 bg-surface/70 px-1.5 py-0.5">
          <button className={nav} disabled={cur <= 1} onClick={() => onPage(1)} aria-label="First page"><ChevronsLeft className="size-4" /></button>
          <button className={nav} disabled={cur <= 1} onClick={() => onPage(cur - 1)} aria-label="Previous page"><ChevronLeft className="size-4" /></button>
          <span className="px-1.5 font-semibold">Page {cur} of {last}</span>
          <button className={nav} disabled={cur >= last} onClick={() => onPage(cur + 1)} aria-label="Next page"><ChevronRight className="size-4" /></button>
          <button className={nav} disabled={cur >= last} onClick={() => onPage(last)} aria-label="Last page"><ChevronsRight className="size-4" /></button>
        </div>
      )}
    </div>
  )
}

export function SearchBox({ value, onChange, placeholder = 'Search…' }) {
  const [v, setV] = useState(value || '')
  useEffect(() => {
    const t = setTimeout(() => v !== value && onChange(v), 350)
    return () => clearTimeout(t)
  }, [v]) // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <div className="relative">
 <Search className="pointer-events-none absolute left-2 top-[7px] size-4 text-ofc-500" />
      <input className="input w-64 pl-7" value={v} onChange={(e) => setV(e.target.value)} placeholder={placeholder} />
    </div>
  )
}
