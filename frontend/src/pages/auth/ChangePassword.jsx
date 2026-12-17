import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { api, errorMessage } from '../../lib/api'
import { useAuth } from '../../auth/AuthContext'
import { Button, Card, Field, Input, PageHeader } from '../../components/ui'

export default function ChangePassword({ forced }) {
  const { refresh, signOut } = useAuth()
  const nav = useNavigate()
  const [f, setF] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [busy, setBusy] = useState(false)
  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    try {
      await api.post('/auth/change-password', f)
      toast.success('Password changed')
      await refresh()
      nav('/')
    } catch (e2) {
      toast.error(errorMessage(e2))
    } finally {
      setBusy(false)
    }
  }
  const form = (
    <form onSubmit={submit} className="space-y-4">
      <Field label="Current password"><Input type="password" value={f.current_password} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, current_password: v })) }} required /></Field>
      <Field label="New password" hint="At least 8 characters with upper and lower case letters, a number and a symbol. Recent passwords cannot be reused.">
        <Input type="password" value={f.password} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, password: v })) }} required />
      </Field>
      <Field label="Confirm new password"><Input type="password" value={f.password_confirmation} onChange={(e) => { const v = e.target.value; setF((x) => ({ ...x, password_confirmation: v })) }} required /></Field>
      <div className="flex gap-2">
        <Button type="submit" loading={busy}>Change password</Button>
        {forced && <Button type="button" variant="ghost" onClick={signOut}>Sign out</Button>}
      </div>
    </form>
  )
  if (forced) {
    return (
      <div className="flex min-h-full items-center justify-center p-6">
        <div className="w-full max-w-md card p-6">
          <h1 className="mb-1 text-xl font-semibold">Change your password</h1>
          <p className="mb-5 text-sm text-slate-500">Your password was issued by the administrator or has expired. Set a new one to continue.</p>
          {form}
        </div>
      </div>
    )
  }
  return (
    <div className="max-w-lg">
      <PageHeader title="Change password" />
      <Card>{form}</Card>
    </div>
  )
}
