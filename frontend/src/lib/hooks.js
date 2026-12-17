import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { api, errorMessage } from './api'

/** GET with react-query. key defaults to [url, params]. */
export function useGet(url, params = {}, options = {}) {
  return useQuery({
    queryKey: [url, params],
    queryFn: async () => (await api.get(url, { params })).data,
    enabled: !!url && (options.enabled ?? true),
    ...options,
  })
}

/**
 * Mutation that toasts the server message and invalidates queries whose first key starts with any of `invalidate`.
 * Usage: const m = useAction('post', '/loans'); m.mutate(body)
 */
export function useAction(method, url, { invalidate = [], onSuccess, silent } = {}) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async (vars = {}) => {
      const { _url, ...body } = vars
      return (await api.request({ method, url: _url || url, data: body })).data
    },
    onSuccess: (data, vars) => {
      if (!silent) toast.success(data?.message || 'Saved')
      const prefixes = invalidate.length ? invalidate : [url?.split('/').slice(0, 2).join('/')]
      qc.invalidateQueries({ predicate: (q) => typeof q.queryKey[0] === 'string' && prefixes.some((p) => q.queryKey[0].startsWith(p)) })
      qc.invalidateQueries({ queryKey: ['/approvals'] })
      onSuccess?.(data, vars)
    },
    onError: (e) => toast.error(errorMessage(e)),
  })
}
