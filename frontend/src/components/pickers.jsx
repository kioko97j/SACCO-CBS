import { useEffect, useRef, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { UserSearch, X } from 'lucide-react'
import { api } from '../lib/api'
import { useGet } from '../lib/hooks'
import { money } from '../lib/format'

/** Options from /api/options/{source} (gl, branches, users, roles, charges, lookup:type ...). */
export function useOptions(source) {
  return useQuery({ queryKey: ['/options', source], queryFn: async () => (await api.get(`/options/${source}`)).data, staleTime: 300000, enabled: !!source })
}

export function OptionSelect({ source, value, onChange, placeholder = 'Select…', valueKey = 'id', filter, ...p }) {
  const { data = [] } = useOptions(source)
  const rows = filter ? data.filter(filter) : data
  return (
    <select className="input" value={value ?? ''} onChange={(e) => onChange(e.target.value === '' ? null : valueKey === 'id' ? Number(e.target.value) : e.target.value)} {...p}>
      <option value="">{placeholder}</option>
      {rows.map((o) => <option key={o[valueKey]} value={o[valueKey]}>{o.label}</option>)}
    </select>
  )
}

/** Type-ahead member search (member no, ID, phone, name). value = member object or null. */
export function MemberPicker({ value, onChange, placeholder = 'Search member no, ID, phone or name…', autoFocus }) {
  const [q, setQ] = useState('')
  const [open, setOpen] = useState(false)
  const ref = useRef(null)
  const { data = [] } = useQuery({ queryKey: ['/members/lookup', q], queryFn: async () => (await api.get('/members/lookup', { params: { q } })).data, enabled: q.length >= 2 })
  useEffect(() => {
    const h = (e) => ref.current && !ref.current.contains(e.target) && setOpen(false)
    document.addEventListener('mousedown', h)
    return () => document.removeEventListener('mousedown', h)
  }, [])
  if (value) {
    return (
      <div className="flex items-center justify-between rounded-md border border-brand-200 bg-brand-50 px-3 py-2 text-sm">
        <span><b className="text-brand-800">{value.member_no || 'APPLICANT'}</b> · {value.name} <span className="text-slate-500">({value.id_number})</span></span>
        <button type="button" onClick={() => onChange(null)} className="text-slate-400 hover:text-slate-600" aria-label="Clear"><X className="size-4" /></button>
      </div>
    )
  }
  return (
    <div className="relative" ref={ref}>
      <UserSearch className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-slate-400" />
      <input className="input pl-8" autoFocus={autoFocus} value={q} placeholder={placeholder} onChange={(e) => { setQ(e.target.value); setOpen(true) }} onFocus={() => setOpen(true)} />
      {open && data.length > 0 && (
        <div className="absolute z-20 mt-1 max-h-72 w-full overflow-auto rounded-md border border-slate-200 bg-surface shadow-lg">
          {data.map((m) => (
            <button type="button" key={m.id} onClick={() => { onChange(m); setOpen(false); setQ('') }} className="flex w-full items-center justify-between px-3 py-2 text-left text-sm hover:bg-brand-50">
              <span><b>{m.member_no || 'APPLICANT'}</b> · {m.name}</span><span className="text-xs text-slate-500">{m.phone} · {m.status}</span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

/** A member's accounts (optionally one product type) as a select. */
export function AccountSelect({ memberId, type, value, onChange, placeholder = 'Select account…' }) {
  const { data } = useGet(memberId ? '/accounts' : null, { member_id: memberId, product_type: type, per_page: 50 })
  const rows = (data?.data || []).filter((a) => a.status !== 'closed')
  useEffect(() => {
    if (!value && rows.length === 1) onChange(rows[0].id, rows[0])
  }, [rows.length]) // eslint-disable-line react-hooks/exhaustive-deps
  return (
    <select className="input" value={value ?? ''} onChange={(e) => onChange(Number(e.target.value) || null, rows.find((a) => a.id === Number(e.target.value)))}>
      <option value="">{placeholder}</option>
      {rows.map((a) => <option key={a.id} value={a.id}>{a.account_no} · {a.product_name} · bal {money(a.balance)} · avail {money(a.available_balance)}</option>)}
    </select>
  )
}

/** A member's loans as a select. */
export function LoanSelect({ memberId, value, onChange, status = 'disbursed' }) {
  const { data } = useGet(memberId ? '/loans' : null, { member_id: memberId, status, per_page: 50 })
  const rows = data?.data || []
  return (
    <select className="input" value={value ?? ''} onChange={(e) => onChange(Number(e.target.value) || null)}>
      <option value="">Oldest loan in arrears first</option>
      {rows.map((l) => <option key={l.id} value={l.id}>{l.loan_no} · {l.product?.name} · bal {money(l.principal_balance)}</option>)}
    </select>
  )
}

export const TARGETS = [
  { value: 'default', label: 'Default allocation (shares → arrears → deposits)' },
  { value: 'deposit', label: 'BOSA deposits' },
  { value: 'share', label: 'Share capital' },
  { value: 'savings', label: 'FOSA savings' },
  { value: 'loan', label: 'Loan repayment' },
  { value: 'account', label: 'Specific account' },
  { value: 'registration', label: 'Registration fee' },
]

/** Target (where money goes) + the account/loan it needs. */
export function TargetPicker({ memberId, value, onChange, exclude = [] }) {
  const v = value || { target: 'default', target_id: null }
  return (
    <div className="grid gap-3 sm:grid-cols-2">
      <select className="input" value={v.target} onChange={(e) => onChange({ target: e.target.value, target_id: null })}>
        {TARGETS.filter((t) => !exclude.includes(t.value)).map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
      </select>
      {v.target === 'loan' && <LoanSelect memberId={memberId} value={v.target_id} onChange={(id) => onChange({ ...v, target_id: id })} />}
      {v.target === 'account' && <AccountSelect memberId={memberId} value={v.target_id} onChange={(id) => onChange({ ...v, target_id: id })} />}
    </div>
  )
}
