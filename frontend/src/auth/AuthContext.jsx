import { createContext, useCallback, useContext, useEffect, useState } from 'react'
import { api } from '../lib/api'

const AuthContext = createContext(null)

/** Staff session: token, profile, permission codes and the permission-filtered module menu. */
export function AuthProvider({ children }) {
  const [user, setUser] = useState(null)
  const onPortal = window.location.pathname.startsWith('/portal')
  const [loading, setLoading] = useState(!onPortal && !!localStorage.getItem('cbs.token'))

  const refresh = useCallback(async () => {
    try {
      const { data } = await api.get('/auth/me')
      setUser(data.user)
    } catch {
      setUser(null)
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    if (!window.location.pathname.startsWith('/portal') && localStorage.getItem('cbs.token')) refresh()
    const out = () => setUser(null)
    const mustChange = () => setUser((u) => (u ? { ...u, must_change_password: true } : u))
    window.addEventListener('cbs:logout', out)
    window.addEventListener('cbs:must-change-password', mustChange)
    return () => {
      window.removeEventListener('cbs:logout', out)
      window.removeEventListener('cbs:must-change-password', mustChange)
    }
  }, [refresh])

  const signIn = (token, profile) => {
    localStorage.setItem('cbs.token', token)
    setUser(profile)
  }
  const signOut = async () => {
    try { await api.post('/auth/logout') } catch { /* already logged out */ }
    localStorage.removeItem('cbs.token')
    setUser(null)
  }
  /** can('loans.loan_applications.create') or can('loans.loan_applications') (= .view) */
  const can = useCallback((...codes) => {
    if (!user) return false
    const mine = user.permissions || []
    return codes.some((c) => mine.includes(c.split('.').length === 2 ? `${c}.view` : c))
  }, [user])

  return <AuthContext.Provider value={{ user, loading, signIn, signOut, refresh, can }}>{children}</AuthContext.Provider>
}

export const useAuth = () => useContext(AuthContext)
