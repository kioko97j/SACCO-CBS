import { useSyncExternalStore } from 'react'

/**
 * Light / dark theme. The choice is kept in localStorage ('cbs.theme'); with no saved choice the
 * operating system setting is used. index.html applies it before the first paint (no flash).
 */
const KEY = 'cbs.theme'
const listeners = new Set()
const media = typeof window !== 'undefined' ? window.matchMedia('(prefers-color-scheme: dark)') : null

export const currentTheme = () => localStorage.getItem(KEY) || (media?.matches ? 'dark' : 'light')

function apply() {
  document.documentElement.classList.toggle('dark', currentTheme() === 'dark')
  listeners.forEach((l) => l())
}
media?.addEventListener('change', () => !localStorage.getItem(KEY) && apply())
window.addEventListener('storage', (e) => e.key === KEY && apply())

export function setTheme(t) {
  localStorage.setItem(KEY, t)
  apply()
}
export const toggleTheme = () => setTheme(currentTheme() === 'dark' ? 'light' : 'dark')

export function useTheme() {
  return useSyncExternalStore((l) => { listeners.add(l); return () => listeners.delete(l) }, currentTheme)
}
