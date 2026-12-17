import { Moon, Sun } from 'lucide-react'
import clsx from 'clsx'
import { toggleTheme, useTheme } from '../lib/theme'

/** Sun / moon button that switches between light and dark mode. */
export default function ThemeToggle({ className, withLabel }) {
  const dark = useTheme() === 'dark'
  const label = dark ? 'Switch to light mode' : 'Switch to dark mode'
  return (
    <button type="button" onClick={toggleTheme} title={label} aria-label={label}
      className={clsx('inline-flex items-center gap-1.5 rounded-md p-1 transition hover:bg-accent-100', className)}>
      {dark ? <Sun className="size-4" /> : <Moon className="size-4" />}
      {withLabel && <span className="text-[12.5px]">{dark ? 'Light mode' : 'Dark mode'}</span>}
    </button>
  )
}
