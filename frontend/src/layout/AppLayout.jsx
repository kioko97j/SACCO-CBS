import { Suspense, useEffect, useMemo, useState } from 'react'
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom'
import clsx from 'clsx'
import {
  Shield, BookOpen, Users, PieChart, PiggyBank, Wallet, Lock, Banknote, AlertTriangle, Building2, Smartphone, Landmark, Coins, Globe, Gift, Receipt,
  MessageSquare, Box, BarChart3, LayoutDashboard, Inbox, LogOut, ChevronDown, ChevronUp, ChevronLeft, ChevronRight, CalendarDays, KeyRound, Briefcase, FolderOpen,
  UsersRound, Package, FileCheck2, X, Settings2, PlayCircle, Folder, FileText, Home as HomeIcon, Vault, FileClock, Send, Search, ListChecks, UserCog,
  ShieldCheck, ScrollText, Clock, MapPin, Calculator, Mail, Moon, Loader2,
} from 'lucide-react'
import ThemeToggle from '../components/ThemeToggle'
import { useAuth } from '../auth/AuthContext'
import { useGet } from '../lib/hooks'
import { api, errorMessage } from '../lib/api'
import { date } from '../lib/format'

export const moduleIcons = {
  shield: Shield, book: BookOpen, users: Users, pie: PieChart, piggy: PiggyBank, wallet: Wallet, lock: Lock, banknote: Banknote, alert: AlertTriangle, building: Building2,
  smartphone: Smartphone, landmark: Landmark, coins: Coins, globe: Globe, gift: Gift, receipt: Receipt, message: MessageSquare, box: Box, chart: BarChart3,
  briefcase: Briefcase, folder: FolderOpen, group: UsersRound, package: Package, cheque: FileCheck2,
}

/** Module areas shown as the buttons at the foot of the navigation pane (each groups one or more permission modules). */
const AREAS = [
  { key: 'administration', name: 'Administration Module', icon: Shield, modules: ['admin'] },
  { key: 'frontoffice', name: 'Front Office Module', icon: Coins, modules: ['teller', 'cheques', 'fd', 'mpesa'] },
  { key: 'loans', name: 'Loan Origination Module', icon: Banknote, modules: ['loans', 'collections', 'checkoff'] },
  { key: 'accounts', name: 'Accounts Module', icon: BookOpen, modules: ['gl', 'savings', 'deposits', 'shares', 'charges', 'dividends', 'bank'] },
  { key: 'registry', name: 'Registry Module', icon: FolderOpen, modules: ['members', 'registry', 'channels'] },
  { key: 'dashboard', name: 'Dashboard Module', icon: LayoutDashboard, modules: ['reports', 'notifications'] },
  { key: 'hr', name: 'Human Resources Module', icon: Briefcase, modules: ['hr'] },
  { key: 'microcredit', name: 'Microcredit Module', icon: UsersRound, modules: ['microcredit'] },
  { key: 'control', name: 'Control Module', icon: Package, modules: ['assets', 'stores'] },
]

/** Ribbon shortcuts: [permission code, label, icon, query]. Shown only when the user's menu has the screen. */
const RIBBON = [
  { label: 'Accounts', items: [['gl.gl_inquiry', 'G/L Transactions', BookOpen], ['gl.journals', 'System Transactions', ScrollText], ['reports.reports', 'Reports', BarChart3]] },
  { label: 'Tellering', items: [['teller.teller', 'Front Office Transaction', Coins], ['teller.cash_transfers', 'Treasury', Vault], ['teller.withdrawal_notices', 'Withdrawal Requests', FileClock]] },
  { label: 'Customers', items: [['members.members', 'Register', Users], ['registry.station_linkage', 'Station Linkage', MapPin], ['savings.savings_accounts', 'Customer Accounts', Wallet]] },
  { label: 'File Tracking', items: [['registry.file_tracking', 'Receive', Inbox, '?tab=receive'], ['registry.file_tracking', 'Dispatch', Send, '?tab=dispatch'], ['registry.file_tracking', 'Catalogue', Search, '?tab=catalogue']] },
  { label: 'Loaning', items: [['loans.loan_applications', 'Registration', ListChecks], ['loans.appraisal', 'Appraisal', Calculator], ['loans.loan_approval', 'Approval', ShieldCheck]] },
  { label: 'Messaging', items: [['notifications.messages', 'SMS Alerts', MessageSquare], ['notifications.campaigns', 'Bulk Campaigns', Mail], ['mpesa.mpesa_transactions', 'M-Pesa Receipts', Smartphone]] },
  { label: 'Security', items: [['admin.roles', 'System Roles', ShieldCheck], ['admin.users', 'System Users', UserCog], ['admin.audit', 'Audit Logs', ScrollText]] },
  { label: 'Utilities', items: [['admin.institution', 'System Settings', Settings2], ['admin.eod', 'End of Day', Moon], ['__password', 'Change Password', KeyRound]] },
]

const TABS_KEY = 'cbs.tabs'
const LOCK_KEY = 'cbs.locked'

function useMenuIndex(menu) {
  return useMemo(() => {
    const byCode = {}
    const byPath = {}
    for (const m of menu) {
      for (const part of ['setup', 'operations']) {
        for (const e of m[part]) {
          byCode[e.code] = e
          byPath[e.path] = { ...e, module: m.name, moduleKey: m.key, part }
        }
      }
    }
    return { byCode, byPath }
  }, [menu])
}

/** Title for a tab from the route. */
function titleFor(pathname, byPath) {
  if (byPath[pathname]) return byPath[pathname].label
  const p = pathname.split('/').filter(Boolean)
  if (!p.length) return 'Home'
  if (p[0] === 'approvals') return p[1] ? `Approval #${p[1]}` : 'Approval Inbox'
  if (p[0] === 'members' && p[1] === 'view') return `Member #${p[2]}`
  if (p[0] === 'loans' && p[1] === 'view') return `Loan #${p[2]}`
  if (p[0] === 'accounts' && p[1] === 'view') return `Statement #${p[2]}`
  if (p[0] === 'reports' && p[1] === 'run') return `Report: ${p[2].replace(/_/g, ' ')}`
  if (p[0] === 'change-password') return 'Change Password'
  return pathname
}

function TreeNode({ label, icon: Icon = Folder, children, depth = 0, defaultOpen = true }) {
  const [open, setOpen] = useState(defaultOpen)
  return (
    <div>
      <button onClick={() => setOpen(!open)} className="flex w-full items-center gap-1 rounded-md py-[3px] pr-2 text-left text-[13px] text-ofc-900 hover:bg-ofc-100" style={{ paddingLeft: 4 + depth * 14 }}>
        {open ? <ChevronDown className="size-3 shrink-0 text-ofc-600" /> : <ChevronRight className="size-3 shrink-0 text-ofc-600" />}
        <Icon className="size-3.5 shrink-0 text-ofc-600" />
        <span className="truncate">{label}</span>
      </button>
      {open && children}
    </div>
  )
}

function TreeLeaf({ entry, depth, active }) {
  return (
    <Link to={entry.path} className={clsx('flex items-center gap-1.5 rounded-md border py-[3px] pr-2 text-[13px]', active ? 'border-accent-300 bg-accent-100 font-semibold text-ofc-900' : 'border-transparent text-ofc-800 hover:border-ofc-300 hover:bg-ofc-100')}
      style={{ paddingLeft: 18 + depth * 14 }}>
      <FileText className="size-3.5 shrink-0 text-ofc-500" />
      <span className="truncate">{entry.label}</span>
    </Link>
  )
}

/** Navigate > Setup / Operations > module > screens, for the selected module area. */
function NavTree({ area, menu, pathname }) {
  const mods = menu.filter((m) => area.modules.includes(m.key))
  const single = mods.length === 1
  const part = (key, label, Icon) => {
    const withItems = mods.filter((m) => m[key].length)
    if (!withItems.length) return null
    return (
      <TreeNode label={label} icon={Icon} depth={1}>
        {withItems.map((m) => (single
          ? m[key].map((e) => <TreeLeaf key={e.path} entry={e} depth={2} active={pathname === e.path} />)
          : (
            <TreeNode key={m.key} label={m.name} depth={2} icon={moduleIcons[m.icon] || Folder} defaultOpen={m[key].some((e) => e.path === pathname) || withItems.length <= 2}>
              {m[key].map((e) => <TreeLeaf key={e.path} entry={e} depth={3} active={pathname === e.path} />)}
            </TreeNode>
          )))}
      </TreeNode>
    )
  }
  if (!mods.length) return <p className="px-3 py-4 text-xs text-slate-500">You have no screens in this module.</p>
  return (
    <TreeNode label="Navigate" icon={Settings2}>
      {part('setup', 'Setup', Settings2)}
      {part('operations', 'Operations', PlayCircle)}
    </TreeNode>
  )
}

/** Locks the workstation until the user re-enters their password (the session stays signed in). */
function LockScreen({ user, onUnlock, onSignOut }) {
  const [pw, setPw] = useState('')
  const [err, setErr] = useState('')
  const [busy, setBusy] = useState(false)
  const go = async (e) => {
    e.preventDefault()
    setBusy(true)
    setErr('')
    try {
      await api.post('/auth/unlock', { password: pw })
      onUnlock()
    } catch (ex) {
      setErr(errorMessage(ex))
    } finally {
      setBusy(false)
    }
  }
  return (
    <div className="workspace fixed inset-0 z-[100] flex items-center justify-center">
      <form onSubmit={go} className="w-full max-w-md rounded-md border border-ofc-300 bg-surface/90 shadow-xl">
        <div className="pane-head flex items-center gap-2 border-b border-ofc-300 px-3 py-1.5 text-[13px] font-semibold"><Lock className="size-4" /> Workstation locked</div>
        <div className="space-y-3 px-5 py-4">
          <p className="text-[13px] text-slate-600">Locked by <b>{user.name}</b> ({user.username}). Enter your password to continue.</p>
          <input type="password" autoFocus className="input" value={pw} onChange={(e) => setPw(e.target.value)} placeholder="Password" />
          {err && <p className="text-xs text-rose-600">{err}</p>}
        </div>
        <div className="action-bar justify-between">
          <button type="button" onClick={onSignOut} className="text-xs font-medium text-ofc-800 hover:underline">Sign out instead</button>
          <button className="inline-flex items-center gap-1.5 rounded-md bg-brand-600 px-4 py-[5px] hover:bg-brand-700 text-[13px] font-semibold text-white" disabled={busy || !pw}>
            {busy && <Loader2 className="size-4 animate-spin" />} Unlock
          </button>
        </div>
      </form>
    </div>
  )
}

export default function AppLayout() {
  const { user, signOut, can } = useAuth()
  const loc = useLocation()
  const nav = useNavigate()
  const menu = useMemo(() => user.menu || [], [user.menu])
  const { byCode, byPath } = useMenuIndex(menu)
  const inst = user.institution

  // Areas the user can see (plus any module not mapped to an area)
  const areas = useMemo(() => {
    const keys = menu.map((m) => m.key)
    const mapped = AREAS.flatMap((a) => a.modules)
    const list = AREAS.filter((a) => a.modules.some((k) => keys.includes(k)))
    const other = keys.filter((k) => !mapped.includes(k))
    if (other.length) list.push({ key: 'other', name: 'Other Modules', icon: Box, modules: other })
    return list
  }, [menu])
  const routeModule = loc.pathname.split('/')[1]
  const routeArea = areas.find((a) => a.modules.includes(routeModule))
  const [areaKey, setAreaKey] = useState(routeArea?.key || areas[0]?.key)
  useEffect(() => {
    if (routeArea) setAreaKey(routeArea.key)
  }, [routeArea?.key]) // eslint-disable-line react-hooks/exhaustive-deps
  const area = areas.find((a) => a.key === areaKey) || areas[0]

  const [ribbon, setRibbon] = useState(() => localStorage.getItem('cbs.ribbon') !== 'hidden')
  const [pane, setPane] = useState(() => localStorage.getItem('cbs.pane') !== 'hidden')
  const [fewer, setFewer] = useState(() => localStorage.getItem('cbs.fewer') === '1')
  const [fileMenu, setFileMenu] = useState(false)
  const [locked, setLocked] = useState(() => sessionStorage.getItem(LOCK_KEY) === '1')
  useEffect(() => localStorage.setItem('cbs.ribbon', ribbon ? 'shown' : 'hidden'), [ribbon])
  useEffect(() => localStorage.setItem('cbs.pane', pane ? 'shown' : 'hidden'), [pane])
  useEffect(() => localStorage.setItem('cbs.fewer', fewer ? '1' : '0'), [fewer])
  const lock = () => { sessionStorage.setItem(LOCK_KEY, '1'); setLocked(true); setFileMenu(false) }
  const unlock = () => { sessionStorage.removeItem(LOCK_KEY); setLocked(false) }

  // Document tabs: every screen opens in its own tab
  const [tabs, setTabs] = useState(() => {
    try { return JSON.parse(sessionStorage.getItem(TABS_KEY)) || [] } catch { return [] }
  })
  const current = loc.pathname + loc.search
  useEffect(() => {
    if (loc.pathname === '/') return
    setTabs((t) => {
      const i = t.findIndex((x) => x.path === loc.pathname)
      const tab = { path: loc.pathname, search: loc.search, title: titleFor(loc.pathname, byPath) }
      const next = i >= 0 ? t.map((x, j) => (j === i ? tab : x)) : [...t, tab]
      return next.length > 12 ? next.slice(next.length - 12) : next
    })
  }, [loc.pathname, loc.search, byPath])
  useEffect(() => sessionStorage.setItem(TABS_KEY, JSON.stringify(tabs)), [tabs])
  const closeTab = (path, e) => {
    e?.preventDefault()
    e?.stopPropagation()
    const i = tabs.findIndex((x) => x.path === path)
    const rest = tabs.filter((x) => x.path !== path)
    setTabs(rest)
    if (loc.pathname === path) {
      const n = rest[Math.min(i, rest.length - 1)]
      nav(n ? n.path + (n.search || '') : '/')
    }
  }

  const { data: inbox } = useGet('/approvals', { box: 'inbox' }, { refetchInterval: 60000, enabled: can('admin.approvals.approve') })
  const ribbonGroups = RIBBON.map((g) => ({ ...g, items: g.items.filter(([code]) => code === '__password' || byCode[code]) })).filter((g) => g.items.length)
  const go = (code, query = '') => nav(code === '__password' ? '/change-password' : byCode[code].path + query)
  const crumb = byPath[loc.pathname]

  return (
    <div className="flex h-full flex-col overflow-hidden">
      {locked && <LockScreen user={user} onUnlock={unlock} onSignOut={signOut} />}

      {/* Title bar */}
      <div className="no-print relative flex h-9 shrink-0 items-center bg-chrome px-2 text-chrome-fg">
        <div className="flex items-center gap-0.5">
          <button onClick={lock} title="Lock workstation" className="rounded-md p-1 hover:bg-ofc-100"><Lock className="size-3.5" /></button>
          <button onClick={signOut} title="Log out" className="rounded-md p-1 hover:bg-ofc-100"><LogOut className="size-3.5" /></button>
        </div>
        <div className="pointer-events-none absolute inset-x-0 flex items-center justify-center gap-2 text-[13px]"><span className="flex size-5 items-center justify-center radiant rounded-md text-[11px] font-bold text-white shadow-sm">S</span><span className="font-semibold">SACCO Core Banking™</span><span className="text-ofc-500">·</span><span className="text-ofc-600">{inst.short_name || inst.name}</span></div>
        <div className="ml-auto flex items-center gap-2 text-[11.5px]">
          <span className="hidden items-center gap-1 sm:flex"><CalendarDays className="size-3.5" /> {date(inst.business_date)}</span>
          <ThemeToggle className="relative text-chrome-fg hover:bg-ofc-100" />
        </div>
      </div>

      <div className="accent-line no-print shrink-0" />

      {/* Ribbon tabs */}
      <div className="no-print flex h-[30px] shrink-0 items-end gap-1 border-b border-ofc-200 bg-chrome-2 px-2 text-chrome-fg">
        <div className="relative">
          <button onClick={() => setFileMenu(!fileMenu)} className="radiant mb-[3px] h-[23px] rounded-md bg-brand-600 px-4 text-[12.5px] font-semibold text-white shadow-sm">File</button>
          {fileMenu && (
            <div className="absolute left-0 top-full z-50 w-56 rounded-b-md border border-ofc-300 bg-surface py-1 text-slate-800 shadow-xl" onMouseLeave={() => setFileMenu(false)}>
              <Link to="/" onClick={() => setFileMenu(false)} className="flex items-center gap-2 px-3 py-1.5 text-[13px] hover:bg-accent-100"><HomeIcon className="size-4" /> Home</Link>
              <Link to="/change-password" onClick={() => setFileMenu(false)} className="flex items-center gap-2 px-3 py-1.5 text-[13px] hover:bg-accent-100"><KeyRound className="size-4" /> Change password</Link>
              <button onClick={lock} className="flex w-full items-center gap-2 px-3 py-1.5 text-[13px] hover:bg-accent-100"><Lock className="size-4" /> Lock</button>
              <ThemeToggle withLabel className="w-full rounded-none px-3 py-1.5 text-slate-800" />
              <div className="my-1 border-t border-ofc-200" />
              <button onClick={() => confirm('Are you sure you want to log out?') && signOut()} className="flex w-full items-center gap-2 px-3 py-1.5 text-[13px] text-rose-700 hover:bg-rose-50"><LogOut className="size-4" /> Log out</button>
            </div>
          )}
        </div>
        <button onClick={() => setRibbon(true)} className="-mb-px h-[26px] rounded-t-md border border-b-0 border-ofc-200 bg-surface px-4 text-[12.5px] font-semibold text-brand-700">Home</button>
        <div className="ml-auto flex items-center gap-1 pb-0.5">
          {can('admin.approvals.approve') && (
            <Link to="/approvals" className="flex items-center gap-1 rounded-md px-2 py-0.5 text-[12px] text-chrome-fg hover:bg-ofc-100">
              <Inbox className="size-3.5" /> Approvals {inbox?.total > 0 && <span className="rounded-full bg-amber-500 px-1.5 text-[10px] font-bold text-white">{inbox.total}</span>}
            </Link>
          )}
          <button onClick={() => setRibbon(!ribbon)} title={ribbon ? 'Hide the ribbon' : 'Show the ribbon'} className="rounded-md p-0.5 hover:bg-ofc-100">
            {ribbon ? <ChevronUp className="size-4" /> : <ChevronDown className="size-4" />}
          </button>
        </div>
      </div>

      {/* Ribbon body */}
      {ribbon && (
        <div className="ribbon-body no-print flex shrink-0 overflow-x-auto border-b border-ofc-200 [scrollbar-width:thin]">
          {ribbonGroups.map((g) => (
            <div key={g.label} className="flex shrink-0 flex-col border-r border-ofc-300 px-1 pt-1">
              <div className="flex flex-1 flex-col">
                {g.items.map(([code, label, Icon, query]) => (
                  <button key={label} onClick={() => go(code, query)} className="ribbon-btn"><Icon className="size-3.5 text-ofc-600" /> {label}</button>
                ))}
              </div>
              <div className="pb-0.5 pt-0.5 text-center text-[11px] text-ofc-700">{g.label}</div>
            </div>
          ))}
        </div>
      )}

      <div className="flex min-h-0 flex-1">
        {/* Navigation pane */}
        {pane ? (
          <aside className="nav-pane no-print flex w-64 shrink-0 flex-col border-r border-ofc-200">
            <div className="pane-head flex items-center justify-between border-b border-ofc-300 px-2 py-1">
              <span className="truncate text-[14px] font-bold">{area?.name}</span>
              <button onClick={() => setPane(false)} title="Hide the navigation pane" className="rounded-md p-0.5 hover:bg-accent-100"><ChevronLeft className="size-4" /></button>
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto px-1 py-1.5">
              {area?.key === 'dashboard' && can('reports.dashboard') && (
                <Link to="/" className={clsx('mb-0.5 flex items-center gap-1.5 rounded-md border px-2 py-[3px] text-[13px]', loc.pathname === '/' ? 'border-accent-400 bg-accent-100' : 'border-transparent hover:bg-ofc-100')}>
                  <LayoutDashboard className="size-3.5 text-ofc-600" /> Dashboard
                </Link>
              )}
              {area && <NavTree area={area} menu={menu} pathname={loc.pathname} />}
            </div>
            <div className="h-1.5 shrink-0 cursor-default border-t border-ofc-200 bg-ofc-100" />
            {fewer ? (
              <div className="flex shrink-0 flex-wrap gap-0.5 bg-ofc-50 p-1">
                {areas.map((a) => (
                  <button key={a.key} onClick={() => setAreaKey(a.key)} title={a.name} className={clsx('rounded-md p-1.5', a.key === area?.key ? 'bg-accent-300' : 'hover:bg-accent-100')}><a.icon className="size-4 text-ofc-800" /></button>
                ))}
              </div>
            ) : (
              <div className="max-h-[45%] shrink-0 overflow-y-auto">
                {areas.map((a) => (
                  <button key={a.key} onClick={() => setAreaKey(a.key)} className={clsx('module-btn', a.key === area?.key && 'module-btn-active')}>
                    <a.icon className="size-4 text-ofc-700" /> {a.name}
                  </button>
                ))}
              </div>
            )}
            <button onClick={() => setFewer(!fewer)} className="flex shrink-0 items-center justify-center gap-1 border-t border-ofc-300 bg-ofc-200 py-0.5 text-[11px] text-ofc-800 hover:bg-accent-100">
              {fewer ? <><ChevronUp className="size-3" /> Show more buttons</> : <><ChevronDown className="size-3" /> Show fewer buttons</>}
            </button>
          </aside>
        ) : (
          <button onClick={() => setPane(true)} title="Show the navigation pane" className="no-print flex w-7 shrink-0 flex-col items-center gap-2 border-r border-ofc-200 bg-ofc-50 py-2 text-ofc-900 hover:bg-accent-100">
            <ChevronRight className="size-4" />
            <span className="text-[12px] font-semibold [writing-mode:vertical-rl] rotate-180">Folders</span>
          </button>
        )}

        {/* Document area */}
        <div className="flex min-w-0 flex-1 flex-col">
          <div className="no-print flex h-[27px] shrink-0 items-end gap-0.5 overflow-x-auto border-b border-ofc-300 bg-ofc-200 px-1 [scrollbar-width:none]">
            <Link to="/" className={clsx('flex h-[24px] items-center gap-1 rounded-t-md border border-b-0 px-2 text-[12.5px]', loc.pathname === '/' ? 'border-ofc-300 bg-surface font-semibold text-ofc-900' : 'border-transparent text-ofc-800 hover:bg-accent-100')}>
              <HomeIcon className="size-3.5" />
            </Link>
            {tabs.map((t) => {
              const active = t.path === loc.pathname
              return (
                <Link key={t.path} to={t.path + (t.search || '')} title={t.title}
                  className={clsx('group flex h-[24px] max-w-[220px] shrink-0 items-center gap-1.5 rounded-t-md border border-b-0 pl-2 pr-1 text-[12.5px]', active ? 'border-ofc-300 bg-surface font-semibold text-ofc-900' : 'border-ofc-300 bg-gradient-to-b from-ofc-50 to-ofc-200 text-ofc-800 hover:bg-accent-100')}
                  onAuxClick={(e) => e.button === 1 && closeTab(t.path, e)}>
                  <FileText className="size-3.5 shrink-0 text-ofc-500" />
                  <span className="truncate">{t.title}</span>
                  <span role="button" tabIndex={-1} onClick={(e) => closeTab(t.path, e)} className="rounded-[2px] p-0.5 text-ofc-600 opacity-60 hover:bg-rose-600 hover:text-white hover:opacity-100" aria-label={`Close ${t.title}`}><X className="size-3" /></span>
                </Link>
              )
            })}
          </div>
          <main className="workspace min-h-0 flex-1 overflow-y-auto p-3 lg:p-4" key={current}>
            {crumb && <div className="no-print mb-1 text-[11px] text-ofc-600">{crumb.module} › {crumb.part === 'setup' ? 'Setup' : 'Operations'} › {crumb.label}</div>}
            <Suspense fallback={<div className="py-16 text-center text-sm text-slate-400">Loading…</div>}><Outlet /></Suspense>
          </main>
        </div>
      </div>

      {/* Status bar */}
      <div className="no-print flex h-[24px] shrink-0 items-center gap-4 border-t border-ofc-200 bg-chrome px-2 text-[11.5px] text-ofc-700">
        <span className="flex items-center gap-1"><UsersRound className="size-3" /> {user.name} ({user.username})</span>
        <span className="hidden md:inline">{user.is_system_admin ? 'System Administrator' : user.roles.join(', ')}</span>
        {user.branch && <span className="hidden sm:inline">Branch: {user.branch.name}</span>}
        <span className="flex items-center gap-1"><Clock className="size-3" /> Business date {date(inst.business_date)}</span>
        {inst.mpesa_simulation && <span className="rounded-md bg-amber-200 px-1.5 font-semibold text-amber-900">M-Pesa simulation</span>}
        <span className="ml-auto hidden lg:inline">{inst.name} · {inst.licence_category === 'DT' ? 'Deposit-Taking' : 'Non-Withdrawable DT'}</span>
      </div>
    </div>
  )
}
