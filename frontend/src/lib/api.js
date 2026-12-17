import { toast } from 'sonner'
import axios from 'axios'

/** Axios client for the Laravel API. Staff and member portal keep separate tokens. */
export const api = axios.create({ baseURL: '/api', headers: { Accept: 'application/json' } })

/** Member-portal endpoints use the member token; everything else the staff token. */
export const tokenKey = (url = '') => (String(url).replace(/^\/?api/, '').replace(/^\/?/, '/').startsWith('/portal') ? 'cbs.portal.token' : 'cbs.token')

api.interceptors.request.use((config) => {
  const t = localStorage.getItem(tokenKey(config.url))
  if (t) config.headers.Authorization = `Bearer ${t}`
  return config
})

api.interceptors.response.use(
  (r) => r,
  (err) => {
    const status = err.response?.status
    const url = err.config?.url || ''
    if (status === 401 && !url.includes('login')) {
      localStorage.removeItem(tokenKey(url))
      window.dispatchEvent(new Event(tokenKey(url) === 'cbs.token' ? 'cbs:logout' : 'cbs:portal-logout'))
    }
    if (status === 423) window.dispatchEvent(new Event('cbs:must-change-password'))
    return Promise.reject(err)
  },
)

/** Human-readable error message from an API error (validation errors included). */
export function errorMessage(err) {
  if (!err?.response && err?.code !== 'ERR_CANCELED') return 'Cannot reach the server. Check that the backend (php artisan serve) is running, then try again.'
  const status = err.response?.status
  if ([502, 503, 504].includes(status) || (status === 500 && !err.response.data?.message)) return 'The server is not responding. Check that the backend (php artisan serve) and MySQL in XAMPP are running.'
  const d = err?.response?.data
  if (d?.errors) return Object.values(d.errors).flat().join(' ')
  return d?.message || err?.message || 'Something went wrong'
}

/** Download a file endpoint (CSV exports) with the auth header; errors are shown as a toast. */
export async function download(url, params = {}, method = 'get') {
  try {
    const res = await api.request({ url, method, params: method === 'get' ? params : undefined, data: method !== 'get' ? params : undefined, responseType: 'blob' })
    const name = res.headers['content-disposition']?.match(/filename="?([^"]+)"?/)?.[1] || 'export.csv'
    const href = URL.createObjectURL(res.data)
    const a = Object.assign(document.createElement('a'), { href, download: name })
    a.click()
    URL.revokeObjectURL(href)
    return true
  } catch (e) {
    let msg = e.message
    try { msg = JSON.parse(await e.response.data.text()).message || msg } catch { /* not JSON */ }
    toast.error(msg)
    return false
  }
}
