import { useEffect, useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ArrowLeftRight, Banknote, CheckCircle2, KeyRound, Landmark, LogOut, Smartphone, Wallet, XCircle, FileText } from 'lucide-react'
import { api, errorMessage } from '../../lib/api'
import { date, money } from '../../lib/format'
import { Badge, Button, Card, Field, Loading, Modal, Table } from '../../components/ui'
import ThemeToggle from '../../components/ThemeToggle'

const TOKEN = 'cbs.portal.token'
const useP = (url, opts = {}) => useQuery({ queryKey: ['portal', url], queryFn: async () => (await api.get(url)).data, enabled: !!url, ...opts })

/** Run a portal action, toast the result, refresh the member's data. */
function usePortalAction() {
  const qc = useQueryClient()
  const [busy, setBusy] = useState(false)
  const run = async (url, body, after) => {
    setBusy(true)
    try {
      const { data } = await api.post(url, body)
      toast.success(data.message || 'Done')
      qc.invalidateQueries({ queryKey: ['portal'] })
      after?.(data)
      return data
    } catch (e) {
      toast.error(errorMessage(e))
    } finally {
      setBusy(false)
    }
  }
  return { run, busy }
}

const In = ({ label, ...p }) => <Field label={label}><input className="input" {...p} /></Field>
const Pin = (p) => <In label="Your 4-digit PIN" type="password" inputMode="numeric" maxLength={4} autoComplete="current-password" {...p} />

export default function Portal() {
  const [token, setToken] = useState(localStorage.getItem(TOKEN))
  useEffect(() => {
    const out = () => setToken(null)
    window.addEventListener('cbs:portal-logout', out)
    return () => window.removeEventListener('cbs:portal-logout', out)
  }, [])
  return (
    <div className="relative min-h-full bg-gradient-to-br from-[#262b45] via-[#2f2f6b] to-[#4338ca] pb-10">
      <ThemeToggle className="absolute right-3 top-3 z-10 text-white hover:bg-white/10" />
      {token ? <App onLogout={() => { localStorage.removeItem(TOKEN); setToken(null) }} /> : <Login onLogin={(t) => { localStorage.setItem(TOKEN, t); setToken(t) }} />}
    </div>
  )
}

function Login({ onLogin }) {
  const [mode, setMode] = useState('login')
  const [f, setF] = useState({ identifier: '', pin: '', otp: '', pin_confirmation: '' })
  const [otpSent, setOtpSent] = useState(false)
  const [busy, setBusy] = useState(false)
  const set = (k) => (e) => { const v = e.target.value; setF((x) => ({ ...x, [k]: v })) }
  const go = async (fn) => { setBusy(true); try { await fn() } catch (e) { toast.error(errorMessage(e)) } finally { setBusy(false) } }
  const login = () => go(async () => { const { data } = await api.post('/portal/login', { identifier: f.identifier, pin: f.pin, channel: 'portal' }); onLogin(data.token) })
  const requestOtp = () => go(async () => {
    const { data } = await api.post('/portal/request-otp', { identifier: f.identifier })
    toast.success(data.message)
    if (data.dev_otp) toast.info(`Sandbox OTP: ${data.dev_otp}`, { duration: 20000 })
    setOtpSent(true)
  })
  const activate = () => go(async () => { const { data } = await api.post('/portal/activate', f); toast.success(data.message); setMode('login'); setOtpSent(false) })
  return (
    <div className="flex min-h-screen items-center justify-center p-4">
      <div className="w-full max-w-sm">
        <div className="mb-6 text-center text-white"><Landmark className="mx-auto mb-2 size-10 text-brand-200" /><h1 className="text-xl font-semibold">Member Portal</h1><p className="text-sm text-brand-200">Balances, statements, M-Pesa deposits, withdrawals and loans</p></div>
        <div className="card space-y-4 p-6">
          <In label="Member number, ID number or phone" value={f.identifier} onChange={set('identifier')} autoFocus />
          {mode === 'login' ? (
            <>
              <Pin value={f.pin} onChange={set('pin')} onKeyDown={(e) => e.key === 'Enter' && login()} />
              <Button className="w-full" loading={busy} onClick={login}>Log in</Button>
              <button className="w-full text-center text-sm text-brand-700 hover:underline" onClick={() => setMode('activate')}>First time or forgot PIN? Activate</button>
            </>
          ) : (
            <>
              {!otpSent ? <Button className="w-full" loading={busy} onClick={requestOtp}>Send verification code (SMS)</Button> : (
                <>
                  <In label="Verification code" value={f.otp} onChange={set('otp')} inputMode="numeric" />
                  <In label="Choose a 4-digit PIN" type="password" maxLength={4} inputMode="numeric" value={f.pin} onChange={set('pin')} />
                  <In label="Confirm PIN" type="password" maxLength={4} inputMode="numeric" value={f.pin_confirmation} onChange={set('pin_confirmation')} />
                  <Button className="w-full" loading={busy} onClick={activate}>Activate</Button>
                </>
              )}
              <button className="w-full text-center text-sm text-brand-700 hover:underline" onClick={() => { setMode('login'); setOtpSent(false) }}>Back to log in</button>
            </>
          )}
        </div>
        <p className="mt-4 text-center text-xs text-brand-200/70">Never share your PIN or verification code. The SACCO will never ask for them.</p>
      </div>
    </div>
  )
}

const TARGETS = [['deposit', 'Deposits (BOSA)'], ['share', 'Share capital'], ['savings', 'FOSA savings'], ['loan', 'Loan repayment'], ['default', 'Let the SACCO allocate']]

function App({ onLogout }) {
  const { data, isLoading } = useP('/portal/me')
  const [modal, setModal] = useState(null)
  const [stmt, setStmt] = useState(null)
  const [loan, setLoan] = useState(null)
  const { run, busy } = usePortalAction()
  if (isLoading || !data) return <div className="pt-20"><Loading /></div>
  const m = data.member
  const savings = data.accounts.filter((a) => a.product_type === 'savings')
  const sum = (t) => data.accounts.filter((a) => a.product_type === t).reduce((s, a) => s + +a.balance, 0)
  const logout = async () => { try { await api.post('/portal/logout') } catch { /* ignore */ } onLogout() }
  return (
    <div className="mx-auto max-w-3xl px-4">
      <header className="flex items-center justify-between py-5 text-white">
        <div><div className="text-sm text-brand-200">Welcome,</div><div className="text-lg font-semibold">{m.full_name}</div><div className="text-xs text-brand-200">{m.member_no} · {m.branch}</div></div>
        <div className="flex gap-1">
          <button onClick={() => setModal('pin')} className="rounded-md p-2 text-brand-100 hover:bg-surface/10" aria-label="Change PIN"><KeyRound className="size-5" /></button>
          <button onClick={logout} className="rounded-md p-2 text-brand-100 hover:bg-surface/10" aria-label="Log out"><LogOut className="size-5" /></button>
        </div>
      </header>
      <div className="grid grid-cols-3 gap-3">
        {[['Deposits', sum('deposit')], ['Shares', sum('share')], ['Savings', sum('savings')]].map(([l, v]) => (
          <div key={l} className="rounded-xl bg-surface/10 p-3 text-white ring-1 ring-surface/10"><div className="text-xs text-brand-200">{l}</div><div className="mt-1 text-lg font-semibold tabular-nums">{money(v)}</div></div>
        ))}
      </div>
      <div className="mt-4 grid grid-cols-4 gap-3">
        {[['stk', 'Deposit', Smartphone], ['withdraw', 'Withdraw', Banknote], ['transfer', 'Transfer', ArrowLeftRight], ['loan', 'Get loan', Wallet]].map(([k, l, I]) => (
          <button key={k} onClick={() => setModal(k)} className="flex flex-col items-center gap-1.5 rounded-xl bg-surface p-3 text-xs font-medium text-brand-800 shadow-sm hover:bg-brand-50"><I className="size-5" />{l}</button>
        ))}
      </div>
      <div className="mt-5 space-y-4">
        {data.guarantee_requests.length > 0 && <GuaranteeRequests items={data.guarantee_requests} />}
        <Card title="My accounts" bodyClass="">
          <Table dense onRowClick={(a) => setStmt(a.id)} columns={[{ key: 'account_no', label: 'Account' }, { key: 'product_name', label: 'Product' }, { key: 'balance', label: 'Balance', type: 'money' }, { key: 'available_balance', label: 'Available', type: 'money' }]} rows={data.accounts} />
        </Card>
        <Card title="My loans" bodyClass="">
          <Table dense onRowClick={(l) => setLoan(l.id)} columns={[{ key: 'loan_no', label: 'Loan' }, { key: 'product.name', label: 'Product' }, { key: 'total_outstanding', label: 'Outstanding', type: 'money' }, { key: 'next', label: 'Next due', render: (l) => l.next_due ? `${money(l.next_due.total_due)} on ${date(l.next_due.due_date)}` : '—' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data.loans} empty="No active loans" />
        </Card>
        {data.guarantees.length > 0 && <Card title="Loans I guarantee" bodyClass=""><Table dense columns={[{ key: 'loan.loan_no', label: 'Loan' }, { key: 'b', label: 'Borrower', render: (g) => `${g.loan?.member?.first_name} ${g.loan?.member?.last_name}` }, { key: 'amount', label: 'Guaranteed', type: 'money' }, { key: 'loan.status', label: 'Status', type: 'status' }]} rows={data.guarantees} /></Card>}
        <p className="text-center text-xs text-brand-200/80">Deposit by M-Pesa Paybill <b>{data.paybill}</b>, account number: your FOSA savings account number.</p>
      </div>

      {modal === 'stk' && <ActionModal title="Deposit via M-Pesa" onClose={() => setModal(null)} busy={busy} submitLabel="Send M-Pesa prompt" initial={{ target: 'deposit', phone: m.phone }}
        onSubmit={(v) => run('/portal/stk', { target: v.target, target_id: v.target === 'loan' ? v.loan_id : undefined, amount: v.amount, phone: v.phone }, () => setModal(null))}
        render={(v, set) => <>
          <Field label="Pay to"><select className="input" value={v.target} onChange={(e) => set('target', e.target.value)}>{TARGETS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></Field>
          {v.target === 'loan' && <LoanPick loans={data.loans} v={v} set={set} />}
          <In label="Amount (KES)" type="number" value={v.amount || ''} onChange={(e) => set('amount', e.target.value)} />
          <In label="M-Pesa phone" value={v.phone} onChange={(e) => set('phone', e.target.value)} />
        </>} />}
      {modal === 'withdraw' && <ActionModal title="Withdraw to M-Pesa" onClose={() => setModal(null)} busy={busy} submitLabel="Withdraw" initial={{ account_id: savings[0]?.id }}
        onSubmit={(v) => run('/portal/withdraw', v, () => setModal(null))}
        render={(v, set) => <>
          <AccountPick accounts={savings} v={v} set={set} name="account_id" />
          <In label="Amount (KES)" type="number" value={v.amount || ''} onChange={(e) => set('amount', e.target.value)} />
          <p className="text-xs text-slate-500">Sent to {m.phone}. Withdrawal charges apply per the tariff.</p>
          <Pin value={v.pin || ''} onChange={(e) => set('pin', e.target.value)} />
        </>} />}
      {modal === 'transfer' && <ActionModal title="Transfer from savings" onClose={() => setModal(null)} busy={busy} submitLabel="Transfer" initial={{ from_account_id: savings[0]?.id, target: 'deposit' }}
        onSubmit={(v) => run('/portal/transfer', { from_account_id: v.from_account_id, target: v.target, target_id: v.target === 'loan' ? v.loan_id : undefined, amount: v.amount, pin: v.pin }, () => setModal(null))}
        render={(v, set) => <>
          <AccountPick accounts={savings} v={v} set={set} name="from_account_id" />
          <Field label="To"><select className="input" value={v.target} onChange={(e) => set('target', e.target.value)}>{TARGETS.filter(([k]) => ['deposit', 'share', 'loan'].includes(k)).map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></Field>
          {v.target === 'loan' && <LoanPick loans={data.loans} v={v} set={set} />}
          <In label="Amount (KES)" type="number" value={v.amount || ''} onChange={(e) => set('amount', e.target.value)} />
          <Pin value={v.pin || ''} onChange={(e) => set('pin', e.target.value)} />
        </>} />}
      {modal === 'loan' && <LoanApply onClose={() => setModal(null)} />}
      {modal === 'pin' && <ActionModal title="Change PIN" onClose={() => setModal(null)} busy={busy} submitLabel="Change PIN" initial={{}}
        onSubmit={(v) => run('/portal/change-pin', v, () => setModal(null))}
        render={(v, set) => <>
          <In label="Current PIN" type="password" maxLength={4} value={v.current_pin || ''} onChange={(e) => set('current_pin', e.target.value)} />
          <In label="New PIN" type="password" maxLength={4} value={v.pin || ''} onChange={(e) => set('pin', e.target.value)} />
          <In label="Confirm new PIN" type="password" maxLength={4} value={v.pin_confirmation || ''} onChange={(e) => set('pin_confirmation', e.target.value)} />
        </>} />}
      {stmt && <StatementModal id={stmt} onClose={() => setStmt(null)} />}
      {loan && <LoanModal id={loan} onClose={() => setLoan(null)} />}
    </div>
  )
}

const AccountPick = ({ accounts, v, set, name }) => (
  <Field label="From account"><select className="input" value={v[name] ?? ''} onChange={(e) => set(name, Number(e.target.value))}>{accounts.map((a) => <option key={a.id} value={a.id}>{a.account_no} · {a.product_name} · avail {money(a.available_balance)}</option>)}</select></Field>
)
const LoanPick = ({ loans, v, set }) => (
  <Field label="Loan"><select className="input" value={v.loan_id ?? ''} onChange={(e) => set('loan_id', Number(e.target.value) || undefined)}><option value="">Oldest loan first</option>{loans.filter((l) => l.status === 'disbursed').map((l) => <option key={l.id} value={l.id}>{l.loan_no} · {l.product?.name} · {money(l.total_outstanding)}</option>)}</select></Field>
)

function ActionModal({ title, onClose, onSubmit, render, initial, busy, submitLabel }) {
  const [v, setV] = useState(initial)
  const set = (k, x) => setV((s) => ({ ...s, [k]: x }))
  return (
    <Modal open onClose={onClose} size="sm" title={title} footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={busy} onClick={() => onSubmit(v)}>{submitLabel}</Button></>}>
      <div className="space-y-4">{render(v, set)}</div>
    </Modal>
  )
}

function GuaranteeRequests({ items }) {
  const [pin, setPin] = useState('')
  const { run, busy } = usePortalAction()
  return (
    <Card title="Guarantee requests">
      <div className="space-y-3">
        {items.map((g) => (
          <div key={g.id} className="flex flex-wrap items-center gap-2 rounded-md bg-amber-50 p-3 text-sm">
            <span className="flex-1"><b>{g.loan?.member?.first_name} {g.loan?.member?.last_name}</b> asks you to guarantee <b>{money(g.amount)}</b> on loan {g.loan?.loan_no}</span>
            <input className="input w-24" type="password" maxLength={4} placeholder="PIN" value={pin} onChange={(e) => setPin(e.target.value)} />
            <Button size="sm" variant="success" icon={CheckCircle2} loading={busy} onClick={() => run(`/portal/guarantees/${g.id}`, { accept: true, pin })}>Accept</Button>
            <Button size="sm" variant="secondary" icon={XCircle} loading={busy} onClick={() => run(`/portal/guarantees/${g.id}`, { accept: false, pin })}>Decline</Button>
          </div>
        ))}
      </div>
    </Card>
  )
}

function LoanApply({ onClose }) {
  const { data: products = [] } = useP('/portal/loan-products')
  const [v, setV] = useState({})
  const [elig, setElig] = useState(null)
  const { run, busy } = usePortalAction()
  const p = products.find((x) => x.id === v.loan_product_id)
  const set = (k, x) => setV((s) => ({ ...s, [k]: x }))
  useEffect(() => {
    if (!v.loan_product_id) return
    api.post('/portal/eligibility', { loan_product_id: v.loan_product_id }).then((r) => setElig(r.data)).catch((e) => setElig({ error: errorMessage(e) }))
  }, [v.loan_product_id])
  return (
    <Modal open onClose={onClose} size="sm" title="Apply for a loan" footer={<><Button variant="secondary" onClick={onClose}>Cancel</Button><Button loading={busy} disabled={!elig?.eligible} onClick={() => run('/portal/loans', v, onClose)}>Apply</Button></>}>
      <div className="space-y-4">
        <Field label="Loan product"><select className="input" value={v.loan_product_id ?? ''} onChange={(e) => set('loan_product_id', Number(e.target.value) || undefined)}><option value="">Select…</option>{products.map((x) => <option key={x.id} value={x.id}>{x.name} · {x.interest_rate}% · up to {x.max_period} months</option>)}</select></Field>
        {elig && (elig.error ? <p className="text-sm text-rose-600">{elig.error}</p> : (
          <div className={`rounded-md p-3 text-sm ${elig.eligible ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'}`}>
            {elig.eligible ? <>You qualify for up to <b>{money(elig.max_amount)}</b>.</> : <>Not eligible: {elig.checks.filter((c) => !c.passed).map((c) => c.check).join(', ')}</>}
          </div>
        ))}
        {p && <>
          <In label={`Amount (KES ${money(p.min_amount)} – ${money(Math.min(+p.max_amount, elig?.max_amount ?? Infinity))})`} type="number" value={v.amount || ''} onChange={(e) => set('amount', e.target.value)} />
          <In label={`Period (${p.min_period}–${p.max_period} months)`} type="number" value={v.period_months || ''} onChange={(e) => set('period_months', e.target.value)} />
          <In label="Purpose" value={v.purpose || ''} onChange={(e) => set('purpose', e.target.value)} />
          {p.requires_guarantors && <p className="text-xs text-amber-700">This product needs {p.min_guarantors} guarantor(s); the SACCO will contact you to add them.</p>}
          <Pin value={v.pin || ''} onChange={(e) => set('pin', e.target.value)} />
        </>}
      </div>
    </Modal>
  )
}

function StatementModal({ id, onClose }) {
  const { data } = useP(`/portal/accounts/${id}/statement`)
  return (
    <Modal open onClose={onClose} size="lg" title={data ? `${data.account.account_no} · ${data.account.product_name}` : 'Statement'}>
      {!data ? <Loading /> : <>
        <div className="mb-3 flex gap-6 text-sm"><span>Balance <b>{money(data.account.balance)}</b></span><span>Available <b>{money(data.account.available_balance)}</b></span></div>
        <Table dense columns={[{ key: 'transaction_date', label: 'Date', type: 'date' }, { key: 'description', label: 'Details' }, { key: 'debit', label: 'Out', type: 'money' }, { key: 'credit', label: 'In', type: 'money' }, { key: 'balance_after', label: 'Balance', type: 'money' }]} rows={data.transactions} empty="No transactions in the last 3 months" />
      </>}
    </Modal>
  )
}

function LoanModal({ id, onClose }) {
  const { data: l } = useP(`/portal/loans/${id}`)
  return (
    <Modal open onClose={onClose} size="lg" title={l ? `${l.loan_no} · ${l.product.name}` : 'Loan'}>
      {!l ? <Loading /> : <div className="space-y-4">
        <div className="flex flex-wrap gap-6 text-sm"><span>Status <Badge value={l.status} /></span><span>Outstanding <b>{money(l.total_outstanding)}</b></span><span>Installment <b>{money(l.installment_amount)}</b></span><span>Arrears <b>{money(l.arrears_amount)}</b></span></div>
        <Table dense columns={[{ key: 'installment_no', label: '#' }, { key: 'due_date', label: 'Due', type: 'date' }, { key: 'total_due', label: 'Amount', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={l.schedules} empty="Schedule is generated at disbursement" />
        <div className="flex items-center gap-1.5 text-xs text-slate-500"><FileText className="size-3.5" />To repay, deposit to your FOSA savings account through the Paybill, or visit any branch.</div>
      </div>}
    </Modal>
  )
}


