import { useState } from 'react'
import { Navigate } from 'react-router-dom'
import { Lock, ShieldCheck } from 'lucide-react'
import { api, errorMessage } from '../../lib/api'
import { useAuth } from '../../auth/AuthContext'
import ThemeToggle from '../../components/ThemeToggle'
import { Button, Input } from '../../components/ui'

export default function Login() {
  const { user, signIn } = useAuth()
  const [f, setF] = useState({ username: '', password: '', code: '' })
  const [otp, setOtp] = useState(null)
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  if (user) return <Navigate to="/" replace />

  const submit = async (e) => {
    e.preventDefault()
    setErr('')
    setBusy(true)
    try {
      const { data } = otp ? await api.post('/auth/verify-otp', f) : await api.post('/auth/login', f)
      if (data.otp_required) {
        setOtp(data)
        if (data.dev_code) setF((x) => ({ ...x, code: data.dev_code }))
      } else signIn(data.token, data.user)
    } catch (e2) {
      setErr(errorMessage(e2))
    } finally {
      setBusy(false)
    }
  }

  const field = (label, input) => (
    <label className="grid items-center gap-1 sm:grid-cols-[110px_1fr] sm:gap-3">
      <span className="text-[13px] text-ofc-900">{label}</span>
      {input}
    </label>
  )
  return (
    <div className="workspace relative flex min-h-full flex-col items-center justify-center p-6">
      <ThemeToggle withLabel className="absolute right-4 top-4 border border-ofc-300 bg-surface px-2.5 py-1.5 text-ofc-800 shadow-sm" />
      <form onSubmit={submit} className="flex w-full max-w-xl gap-6">
        <div className="hidden shrink-0 pt-2 sm:block">
          <div className="flex size-20 items-center justify-center rounded-2xl bg-gradient-to-b from-slate-50 to-slate-300 shadow-[0_8px_16px_rgba(31,65,108,0.25)] ring-1 ring-surface">
            <Lock className="size-11 text-slate-500" strokeWidth={1.6} />
          </div>
        </div>
        <div className="flex-1 space-y-3">
          <div>
            <h1 className="text-[22px] text-slate-900">Please log in to SACCO Core Banking™</h1>
            <p className="mt-0.5 text-[13px] text-slate-500">{otp ? otp.message : 'Use the username and password issued by your System Administrator. Passwords are case sensitive.'}</p>
          </div>
          {err && <div className="rounded-[3px] border border-rose-300 bg-rose-50 px-3 py-1.5 text-[13px] text-rose-700">{err}</div>}
          {!otp ? (
            <>
              {field('User name:', <Input autoFocus value={f.username} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, username: v })) }} autoComplete="username" required />)}
              {field('Password:', <Input type="password" value={f.password} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, password: v })) }} autoComplete="current-password" required />)}
            </>
          ) : (
            field('One-time code:', <Input autoFocus inputMode="numeric" value={f.code} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, code: v })) }} required />)
          )}
          <div className="flex justify-end">
            <Button type="submit" className="min-w-[110px] rounded-[10px]" loading={busy}>{otp ? 'Verify' : 'Login'}</Button>
          </div>
          <div className="flex items-center justify-between border-t border-ofc-200 pt-3 text-[12px] text-slate-500">
            <span className="flex items-center gap-1.5"><ShieldCheck className="size-3.5" /> Sessions are audited. Do not share your credentials.</span>
            <a className="text-ofc-700 underline" href="/portal">Member portal</a>
          </div>
        </div>
      </form>
    </div>
  )
}

