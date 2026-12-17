import { useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { Bar, BarChart, CartesianGrid, Cell, Line, LineChart, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { AlertTriangle, Banknote, BarChart3, CheckCircle2, Coins, Download, FileBarChart, Landmark, Percent, PiggyBank, Play, Printer, Smartphone, Table as TableIcon, Target, TrendingDown, TrendingUp, Users, Wallet } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { download } from '../../lib/api'
import { useGet } from '../../lib/hooks'
import { compact, date, datetime, label as humanize, money, today } from '../../lib/format'
import { OptionSelect } from '../../components/pickers'
import { Button, Card, Field, Loading, PageHeader, Stat, Table, Tabs } from '../../components/ui'
import { useTheme } from '../../lib/theme'
import ReportTable from '../../components/ReportTable'

// Chart colours: categorical slots of the validated reference palette, stepped separately for light and dark.
const PALETTES = {
  light: { series: ['#257de0', '#f47230', '#00b894', '#f2a600'], grid: '#e6e8f0', axis: '#64748b', cursor: 'rgba(100,116,139,0.10)', surface: '#ffffff', bad: '#dc3c3d' },
  dark: { series: ['#338ced', '#e76624', '#00a888', '#d28e05'], grid: '#2a2f40', axis: '#8fa0a7', cursor: 'rgba(143,160,167,0.14)', surface: '#181b27', bad: '#dc3c3d' },
}
const usePalette = () => PALETTES[useTheme()]

function ChartTip({ active, payload, label, fmt = money }) {
  if (!active || !payload?.length) return null
  return (
    <div className="rounded-md border border-ofc-200 bg-surface px-3 py-2 text-xs shadow-lg">
      <div className="mb-1 font-semibold text-slate-800">{label}</div>
      {payload.map((p) => (
        <div key={p.dataKey} className="flex items-center gap-2 text-slate-600">
          <span className="size-2.5 rounded-sm" style={{ background: p.payload?.fill || p.color }} />{p.name}: <b className="ml-auto pl-3 tabular-nums text-slate-900">{fmt(p.value)}</b>
        </div>
      ))}
    </div>
  )
}

const Legend2 = ({ items }) => (
  <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-600">
    {items.map(([name, color]) => <span key={name} className="flex items-center gap-1.5"><span className="size-2.5 rounded-sm" style={{ background: color }} />{name}</span>)}
  </div>
)

/** Card holding a chart, with a Table toggle that shows the same figures as rows (accessible view). */
function ChartCard({ title, subtitle, rows, columns, legend, height = 'h-56', children, className }) {
  const [table, setTable] = useState(false)
  return (
    <Card className={className} bodyClass="p-3" title={title}
      actions={rows && <button onClick={() => setTable(!table)} className="flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[11.5px] text-ofc-700 hover:bg-accent-100">{table ? <><BarChart3 className="size-3.5" /> Chart</> : <><TableIcon className="size-3.5" /> Table</>}</button>}>
      {subtitle && <p className="mb-2 text-xs text-slate-500">{subtitle}</p>}
      {legend && !table && <div className="mb-2"><Legend2 items={legend} /></div>}
      {table ? <div className="max-h-72 overflow-auto"><Table dense columns={columns} rows={rows} /></div> : <div className={height}><ResponsiveContainer>{children}</ResponsiveContainer></div>}
    </Card>
  )
}

const axisProps = (c) => ({ tick: { fontSize: 11, fill: c.axis }, tickLine: false, axisLine: false })

function TrendCard({ title, data, dataKey, kind = 'line', fmt = money }) {
  const c = usePalette()
  const s1 = c.series[0]
  return (
    <ChartCard title={title} rows={data} columns={[{ key: 'month', label: 'Month' }, { key: dataKey, label: title, align: 'right', render: (r) => fmt(r[dataKey]) }]}>
      {kind === 'line' ? (
        <LineChart data={data} margin={{ top: 8, right: 12, left: 0, bottom: 0 }}>
          <CartesianGrid vertical={false} stroke={c.grid} />
          <XAxis dataKey="month" {...axisProps(c)} />
          <YAxis {...axisProps(c)} tickFormatter={compact} width={48} />
          <Tooltip content={<ChartTip fmt={fmt} />} cursor={{ stroke: c.axis, strokeDasharray: '3 3' }} />
          <Line type="monotone" dataKey={dataKey} name={title} stroke={s1} strokeWidth={2} dot={{ r: 4, fill: s1, stroke: c.surface, strokeWidth: 2 }} activeDot={{ r: 6, stroke: c.surface, strokeWidth: 2 }} />
        </LineChart>
      ) : (
        <BarChart data={data} margin={{ top: 8, right: 12, left: 0, bottom: 0 }} barCategoryGap="30%">
          <CartesianGrid vertical={false} stroke={c.grid} />
          <XAxis dataKey="month" {...axisProps(c)} />
          <YAxis {...axisProps(c)} tickFormatter={compact} width={48} />
          <Tooltip content={<ChartTip fmt={fmt} />} cursor={{ fill: c.cursor }} />
          <Bar dataKey={dataKey} name={title} fill={s1} radius={[4, 4, 0, 0]} maxBarSize={36} />
        </BarChart>
      )}
    </ChartCard>
  )
}

/** Two series side by side per month (same unit, one axis). */
function GroupedBars({ title, subtitle, data, series, fmt = money }) {
  const c = usePalette()
  const colors = series.map((_, i) => c.series[i])
  return (
    <ChartCard title={title} subtitle={subtitle} legend={series.map(([, name], i) => [name, colors[i]])} rows={data}
      columns={[{ key: 'month', label: 'Month' }, ...series.map(([k, name]) => ({ key: k, label: name, align: 'right', render: (r) => fmt(r[k]) }))]}>
      <BarChart data={data} margin={{ top: 8, right: 12, left: 0, bottom: 0 }} barCategoryGap="22%" barGap={2}>
        <CartesianGrid vertical={false} stroke={c.grid} />
        <XAxis dataKey="month" {...axisProps(c)} />
        <YAxis {...axisProps(c)} tickFormatter={compact} width={48} />
        <Tooltip content={<ChartTip fmt={fmt} />} cursor={{ fill: c.cursor }} />
        {series.map(([k, name], i) => <Bar key={k} dataKey={k} name={name} fill={colors[i]} radius={[4, 4, 0, 0]} maxBarSize={22} />)}
      </BarChart>
    </ChartCard>
  )
}

/** Horizontal bars for one measure across categories, values labelled at the bar ends. */
function HBar({ title, subtitle, data, nameKey, valueKey = 'amount', valueName = 'Amount', fmt = money, height = 'h-56', colorBy, legend }) {
  const c = usePalette()
  return (
    <ChartCard title={title} subtitle={subtitle} height={height} rows={data} legend={legend?.(c)}
      columns={[{ key: nameKey, label: '' }, { key: valueKey, label: valueName, align: 'right', render: (r) => fmt(r[valueKey]) }]}>
      <BarChart data={data} layout="vertical" margin={{ top: 4, right: 56, left: 8, bottom: 0 }} barCategoryGap="25%">
        <CartesianGrid horizontal={false} stroke={c.grid} />
        <XAxis type="number" {...axisProps(c)} tickFormatter={compact} allowDecimals={fmt === money} />
        <YAxis type="category" dataKey={nameKey} {...axisProps(c)} width={118} />
        <Tooltip content={<ChartTip fmt={fmt} />} cursor={{ fill: c.cursor }} />
        <Bar dataKey={valueKey} name={valueName} fill={c.series[0]} radius={[0, 4, 4, 0]} maxBarSize={22}
          label={{ position: 'right', fontSize: 11, fill: c.axis, formatter: (v) => (v ? (fmt === money ? compact(v) : fmt(v)) : '') }}>
          {colorBy && data.map((d, i) => <Cell key={i} fill={colorBy(d, c)} />)}
        </Bar>
      </BarChart>
    </ChartCard>
  )
}

function Ratio({ label, value, min, max }) {
  const ok = max !== undefined ? value <= max : value >= min
  const Icon = ok ? CheckCircle2 : AlertTriangle
  const pct = Math.max(2, Math.min(100, (value / ((max ?? min) * 2 || 1)) * 100))
  return (
    <div className="card p-4">
      <div className="text-[11px] font-semibold uppercase tracking-wide text-ofc-700">{label}</div>
      <div className="mt-1.5 flex items-baseline gap-2"><span className="text-2xl font-semibold tabular-nums text-slate-900">{value}%</span>
        <span className={`inline-flex items-center gap-1 text-xs font-medium ${ok ? 'text-emerald-700' : 'text-rose-700'}`}><Icon className="size-3.5" />{ok ? 'Compliant' : 'Breach'}</span></div>
      <div className="relative mt-2 h-1.5 rounded-full bg-slate-100">
        <div className={`h-full rounded-full ${ok ? 'bg-emerald-500' : 'bg-rose-500'}`} style={{ width: `${pct}%` }} />
        <div className="absolute inset-y-[-3px] left-1/2 w-px bg-slate-500" title="Limit" />
      </div>
      <div className="mt-1 text-xs text-slate-500">{max !== undefined ? `Limit: at most ${max}%` : `Limit: at least ${min}%`} (marker)</div>
    </div>
  )
}

function Overview({ data }) {
  const k = data.kpis
  const t = data.thresholds
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <Stat label="Total assets" value={compact(k.total_assets)} sub={money(k.total_assets)} icon={Landmark} />
        <Stat label="Member deposits" value={compact(k.deposits)} sub={money(k.deposits)} icon={PiggyBank} />
        <Stat label="Share capital" value={compact(k.share_capital)} sub={money(k.share_capital)} icon={Coins} />
        <Stat label="FOSA savings" value={compact(k.savings)} sub={money(k.savings)} icon={Wallet} />
        <Stat label="Loan portfolio" value={compact(k.loans)} sub={money(k.loans)} icon={Banknote} />
      </div>
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Ratio label="Core capital / assets" value={k.core_to_assets} min={t.core_to_assets} />
        <Ratio label="Core capital / deposits" value={k.core_to_deposits} min={t.core_to_deposits} />
        <Ratio label="Liquidity ratio" value={k.liquidity_ratio} min={t.liquidity_ratio} />
        <Ratio label="Portfolio at risk (30)" value={k.par30} max={t.par30} />
      </div>
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
        <Stat label="Active members" value={k.members_active} sub={`${k.active_ratio}% active of ${k.members_total}`} icon={Users} />
        <Stat label="NPL" value={`${k.npl}%`} tone={k.npl > 5 ? 'bad' : 'default'} />
        <Stat label="Loan / deposit" value={`${k.loan_to_deposit}%`} />
        <Stat label="Cost / income" value={`${k.cost_to_income}%`} />
        <Stat label="M-Pesa today" value={compact(k.mpesa_today)} sub={k.suspense_count ? `${k.suspense_count} in suspense (${money(k.suspense_amount)})` : 'Suspense clear'} tone={k.suspense_count ? 'warn' : 'default'} />
        <Stat label="Pipeline" value={k.loans_pending} sub={`${k.approvals_pending} approvals pending · ${k.avg_turnaround_days} days avg TAT`} />
      </div>
      <div className="grid gap-4 lg:grid-cols-2 xl:grid-cols-3">
        <TrendCard title="Deposit growth" data={data.trend} dataKey="deposits" />
        <TrendCard title="M-Pesa collections" data={data.trend} dataKey="mpesa" kind="bar" />
        <TrendCard title="Members joined" data={data.trend} dataKey="members" kind="bar" fmt={(v) => v} />
        <HBar title="Funding mix" subtitle="Member balances by product" data={data.analytics.funding_mix} nameKey="name" valueName="Balance" />
        <HBar title="Portfolio by product" data={data.portfolio_by_product} nameKey="name" valueName="Principal" />
        <HBar title="Portfolio by risk class" data={data.portfolio_by_class} nameKey="class" valueName="Principal" />
      </div>
    </div>
  )
}

function LoansRisk({ data }) {
  const a = data.analytics
  const k = a.kpis
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Stat label="Collection efficiency (90 days)" value={k.collection_efficiency === null ? '—' : `${k.collection_efficiency}%`} sub="Paid ÷ due on installments that fell due" tone={k.collection_efficiency !== null && k.collection_efficiency < 90 ? 'warn' : 'default'} icon={Target} />
        <Stat label="Interest yield (12 months)" value={`${k.portfolio_yield}%`} sub="Interest collected ÷ current portfolio" icon={Percent} />
        <Stat label="Average loan" value={compact(k.avg_loan)} sub={money(k.avg_loan)} icon={Banknote} />
        <Stat label="Members borrowing" value={`${k.borrowers_ratio}%`} sub="Members with a running loan" icon={Users} />
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <GroupedBars title="Disbursements vs collections" subtitle="Last 12 months" data={a.flows} series={[['disbursed', 'Disbursed'], ['collected', 'Repayments collected']]} />
        <HBar title="Arrears ageing" subtitle="Principal outstanding by days in arrears" data={a.ageing} nameKey="bucket" valueKey="balance" valueName="Principal"
          colorBy={(d, c) => (d.bucket === 'Current' ? c.series[0] : c.series[1])} legend={(c) => [['Current', c.series[0]], ['In arrears', c.series[1]]]} />
        <HBar title="Loan pipeline" subtitle="Applications by stage (number of loans)" data={a.pipeline} nameKey="stage" valueKey="count" valueName="Loans" fmt={(v) => v} />
        <HBar title="Portfolio by risk class" data={data.portfolio_by_class} nameKey="class" valueName="Principal" />
      </div>
      <Card title="Arrears ageing detail" bodyClass="">
        <Table dense columns={[{ key: 'bucket', label: 'Days in arrears' }, { key: 'loans', label: 'Loans', type: 'number' }, { key: 'balance', label: 'Principal outstanding', type: 'money' }, { key: 'arrears', label: 'Amount in arrears', type: 'money' }]} rows={a.ageing} />
      </Card>
    </div>
  )
}

function BranchShare({ value, total }) {
  const p = total ? (value / total) * 100 : 0
  return <div className="flex items-center gap-2"><div className="h-1.5 w-28 overflow-hidden rounded-full bg-slate-100"><div className="h-full rounded-full bg-brand-500" style={{ width: `${p}%` }} /></div><span className="text-xs tabular-nums">{p.toFixed(0)}%</span></div>
}

function SavingsMembers({ data }) {
  const a = data.analytics
  const k = a.kpis
  const total = a.branches.reduce((s, x) => s + +x.loans, 0)
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Stat label="Net savings inflow (12 months)" value={compact(k.net_flow_12m)} sub={money(k.net_flow_12m)} tone={k.net_flow_12m < 0 ? 'bad' : 'good'} icon={TrendingUp} />
        <Stat label="Average balance per member" value={compact(k.avg_deposit)} sub="Deposits and savings" icon={PiggyBank} />
        <Stat label="Active members" value={data.kpis.members_active} sub={`${data.kpis.active_ratio}% of members are active`} icon={Users} />
        <Stat label="Transactions (90 days)" value={a.channels.reduce((s, r) => s + r.count, 0)} sub={`Across ${a.channels.length} channels`} icon={Smartphone} />
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <GroupedBars title="Savings inflows vs outflows" subtitle="Deposits, savings and shares · last 12 months" data={a.flows} series={[['savings_in', 'Money in'], ['savings_out', 'Money out']]} />
        <HBar title="Channel mix" subtitle="Value of member account transactions · last 90 days" data={a.channels} nameKey="channel" valueName="Value" />
        <HBar title="Members by age" data={a.ages} nameKey="band" valueKey="members" valueName="Members" fmt={(v) => v} />
        <HBar title="Members by gender" data={a.gender} nameKey="gender" valueKey="members" valueName="Members" fmt={(v) => v} />
      </div>
      <Card title="Branch performance" bodyClass="">
        <Table dense rows={a.branches} columns={[{ key: 'branch', label: 'Branch' }, { key: 'members', label: 'Members', type: 'number' }, { key: 'deposits', label: 'Deposits & savings', type: 'money' },
          { key: 'loans', label: 'Loan portfolio', type: 'money' }, { key: 'share', label: 'Share of portfolio', render: (b) => <BranchShare value={+b.loans} total={total} /> },
          { key: 'par30', label: 'PAR 30', align: 'right', render: (b) => <span className={b.par30 > data.thresholds.par30 ? 'font-semibold text-rose-700' : ''}>{b.par30}%</span> }]} />
      </Card>
    </div>
  )
}

function Financial({ data }) {
  const a = data.analytics
  const c = usePalette()
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Stat label="Surplus year to date" value={compact(a.kpis.surplus_ytd)} sub={money(a.kpis.surplus_ytd)} tone={a.kpis.surplus_ytd < 0 ? 'bad' : 'good'} icon={a.kpis.surplus_ytd < 0 ? TrendingDown : TrendingUp} />
        <Stat label="Cost / income" value={`${data.kpis.cost_to_income}%`} sub="Year to date" />
        <Stat label="Interest collected (12 months)" value={compact(a.flows.reduce((s, r) => s + +r.interest, 0))} icon={Percent} />
        <Stat label="Total assets" value={compact(data.kpis.total_assets)} sub={money(data.kpis.total_assets)} icon={Landmark} />
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <GroupedBars title="Income vs expenses" subtitle="Last 6 months, from the general ledger" data={a.income} series={[['income', 'Income'], ['expense', 'Expenses']]} />
        <ChartCard title="Monthly surplus / (deficit)" subtitle="Income less expenses" rows={a.income} columns={[{ key: 'month', label: 'Month' }, { key: 'surplus', label: 'Surplus', type: 'money' }]}
          legend={[['Surplus', c.series[0]], ['Deficit', c.bad]]}>
          <BarChart data={a.income} margin={{ top: 8, right: 12, left: 0, bottom: 0 }} barCategoryGap="30%">
            <CartesianGrid vertical={false} stroke={c.grid} />
            <XAxis dataKey="month" {...axisProps(c)} />
            <YAxis {...axisProps(c)} tickFormatter={compact} width={52} />
            <ReferenceLine y={0} stroke={c.axis} />
            <Tooltip content={<ChartTip />} cursor={{ fill: c.cursor }} />
            <Bar dataKey="surplus" name="Surplus" radius={4} maxBarSize={36}>{a.income.map((r, i) => <Cell key={i} fill={r.surplus < 0 ? c.bad : c.series[0]} />)}</Bar>
          </BarChart>
        </ChartCard>
        <TrendCard title="Loans disbursed" data={data.trend} dataKey="disbursed" kind="bar" />
        <HBar title="Funding mix" subtitle="Member balances by product" data={a.funding_mix} nameKey="name" valueName="Balance" />
      </div>
    </div>
  )
}

export function Dashboard() {
  const { data, isLoading, dataUpdatedAt } = useGet('/dashboard')
  const [tab, setTab] = useState(() => sessionStorage.getItem('cbs.dash') || 'overview')
  const pick = (t) => { setTab(t); sessionStorage.setItem('cbs.dash', t) }
  if (isLoading || !data) return <Loading />
  return (
    <div className="space-y-4">
      <PageHeader title="Dashboard" subtitle={`Position as at ${date(data.business_date)} · ${data.licence === 'DT' ? 'Deposit-taking SACCO' : 'Non-withdrawable DT SACCO'} · refreshed ${datetime(dataUpdatedAt)}`} />
      <Tabs tabs={[['overview', 'Overview'], ['loans', 'Loans & risk'], ['savings', 'Savings & members'], ['financial', 'Financial performance']]} value={tab} onChange={pick} />
      {tab === 'overview' && <Overview data={data} />}
      {tab === 'loans' && <LoansRisk data={data} />}
      {tab === 'savings' && <SavingsMembers data={data} />}
      {tab === 'financial' && <Financial data={data} />}
    </div>
  )
}

// ------------------------------------------------------------------ Reports
function Catalogue({ filter, title, subtitle }) {
  const { data = [], isLoading } = useGet('/reports')
  if (isLoading) return <Loading />
  const rows = data.filter(filter || (() => true))
  const groups = [...new Set(rows.map((r) => r.group))]
  return (
    <div>
      <PageHeader crumbs="Reports & Analytics · Operations" title={title} subtitle={subtitle} />
      <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
        {groups.map((g) => (
          <Card key={g} title={g} bodyClass="p-2">
            {rows.filter((r) => r.group === g).map((r) => (
              <Link key={r.key} to={`/reports/run/${r.key}`} className="flex items-center gap-2 rounded-md px-2 py-2 text-sm text-slate-700 hover:bg-brand-50 hover:text-brand-800"><FileBarChart className="size-4 text-slate-400" />{r.title}</Link>
            ))}
          </Card>
        ))}
      </div>
      {!rows.length && <Card><p className="text-sm text-slate-500">No reports are assigned to your role.</p></Card>}
    </div>
  )
}
export const Reports = () => <Catalogue title="Reports" subtitle="Financial, regulatory, membership, savings, loans, channel and administration reports. Each can be exported to CSV or printed." />
export const Regulatory = () => <Catalogue filter={(r) => r.group.startsWith('Regulatory')} title="SASRA Returns" subtitle="Prudential returns: capital adequacy, liquidity, risk classification, deposits, insider lending and tax schedules." />

function ParamInput({ type, value, onChange }) {
  if (type === 'gl') return <OptionSelect source="gl" value={value} onChange={onChange} />
  return <input className="input" type={{ date: 'date', month: 'month', number: 'number' }[type] || 'text'} value={value ?? ''} onChange={(e) => onChange(e.target.value)} />
}

export function ReportViewer() {
  const { key } = useParams()
  const { can } = useAuth()
  const { data: cat = [] } = useGet('/reports')
  const meta = cat.find((r) => r.key === key)
  const defs = Array.isArray(meta?.params) ? {} : meta?.params || {}
  const [params, setParams] = useState({})
  const [run, setRun] = useState(null)
  const { data: report, isFetching, error } = useGet(run ? `/reports/${key}` : null, run || {})
  const defaults = Object.fromEntries(Object.entries(defs).map(([k, t]) => [k, t === 'date' ? (k === 'from' ? today().slice(0, 8) + '01' : today()) : t === 'month' ? today().slice(0, 7) : t === 'number' ? new Date().getFullYear() : '']))
  const values = { ...defaults, ...params }
  if (!meta) return <Loading />
  return (
    <div className="space-y-5">
      <PageHeader crumbs={<Link to="/reports/operations/reports" className="no-print">← Reports</Link>} title={meta.title}
        subtitle={report ? `${report.sacco} · generated ${datetime(report.generated_at)}` : meta.group}
        actions={report && <div className="no-print flex gap-2">
          {can('reports.reports.export') && <Button variant="secondary" icon={Download} onClick={() => download(`/reports/${key}/export`, run)}>CSV</Button>}
          <Button variant="secondary" icon={Printer} onClick={() => window.print()}>Print</Button></div>} />
      <Card className="no-print">
        <div className="flex flex-wrap items-end gap-3">
          {Object.entries(defs).map(([k, t]) => <Field key={k} label={humanize(k)} className="w-56"><ParamInput type={t} value={values[k]} onChange={(v) => setParams({ ...params, [k]: v })} /></Field>)}
          <Button icon={Play} loading={isFetching} onClick={() => setRun({ ...values, _t: Date.now() })}>Run report</Button>
        </div>
        {error && <p className="mt-2 text-sm text-rose-600">{error.response?.data?.message || error.message}</p>}
      </Card>
      {report && <Card bodyClass="">{<ReportTable report={report} />}</Card>}
    </div>
  )
}
