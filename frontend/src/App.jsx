import { lazy, Suspense } from 'react'
import { Navigate, Route, Routes, useParams } from 'react-router-dom'
import { ShieldAlert } from 'lucide-react'
import { useAuth } from './auth/AuthContext'
import AppLayout from './layout/AppLayout'
import Login from './pages/auth/Login'
import ChangePassword from './pages/auth/ChangePassword'
import { Card, Loading } from './components/ui'
import ResourcePage from './pages/setup/ResourcePage'
import SettingsPage from './pages/setup/SettingsPage'

/** Lazy-load a named export from a page module. */
/** Lazy screen. A chunk that fails to download (network blip, or a new build was deployed) is retried once, then the page reloads once. */
const load = (loader) => loader().catch(() => new Promise((r) => setTimeout(r, 600)).then(loader)).catch((e) => {
  if (!sessionStorage.getItem('cbs.reloaded')) { sessionStorage.setItem('cbs.reloaded', '1'); location.reload(); return new Promise(() => {}) }
  throw e
})
const L = (loader, name) => lazy(() => load(loader).then((m) => { sessionStorage.removeItem('cbs.reloaded'); return { default: m[name] } }))
const admin = () => import('./pages/admin/index.jsx')
const gl = () => import('./pages/gl/index.jsx')
const members = () => import('./pages/members/index.jsx')
const accounts = () => import('./pages/accounts/index.jsx')
const loans = () => import('./pages/loans/index.jsx')
const collections = () => import('./pages/collections/index.jsx')
const mpesa = () => import('./pages/mpesa/index.jsx')
const bank = () => import('./pages/bank/index.jsx')
const teller = () => import('./pages/teller/index.jsx')
const misc = () => import('./pages/misc/index.jsx')
const reports = () => import('./pages/reports/index.jsx')
const hr = () => import('./pages/hr/index.jsx')
const registry = () => import('./pages/registry/index.jsx')
const microcredit = () => import('./pages/microcredit/index.jsx')
const stores = () => import('./pages/stores/index.jsx')
const cheques = () => import('./pages/cheques/index.jsx')

const Dashboard = L(reports, 'Dashboard')
const ReportViewer = L(reports, 'ReportViewer')
const ApprovalDetail = L(admin, 'ApprovalDetail')
const Member360 = L(members, 'Member360')
const LoanView = L(loans, 'LoanView')
const Statement = L(accounts, 'Statement')
const Portal = lazy(() => import('./pages/portal/Portal.jsx'))

/** Every custom SETUP/OPERATIONS screen, keyed by permission code module.screen. */
const SCREENS = {
  'admin.users': L(admin, 'Users'), 'admin.roles': L(admin, 'Roles'), 'admin.approvals': L(admin, 'Approvals'), 'admin.eod': L(admin, 'Eod'), 'admin.audit': L(admin, 'Audit'),
  'gl.journals': L(gl, 'Journals'), 'gl.vouchers': L(gl, 'Vouchers'), 'gl.period_close': L(gl, 'Periods'), 'gl.gl_inquiry': L(gl, 'Inquiry'),
  'members.members': L(members, 'Members'), 'members.member_exits': L(members, 'Exits'),
  'shares.share_purchase': L(accounts, 'SharePurchase'), 'shares.share_transfers': L(accounts, 'ShareTransfers'),
  'deposits.contributions': L(accounts, 'Contributions'), 'deposits.contribution_changes': L(accounts, 'ContributionChanges'), 'deposits.standing_orders': L(accounts, 'StandingOrders'),
  'savings.savings_accounts': L(accounts, 'SavingsAccounts'), 'savings.holds': L(accounts, 'Holds'), 'savings.transfers': L(accounts, 'Transfers'),
  'fd.fixed_deposits': L(accounts, 'FixedDeposits'),
  'loans.loan_applications': L(loans, 'Applications'), 'loans.appraisal': L(loans, 'Appraisal'), 'loans.loan_approval': L(loans, 'LoanApproval'), 'loans.disbursement': L(loans, 'Disbursement'),
  'loans.repayments': L(loans, 'Repayments'), 'loans.restructure': L(loans, 'Restructure'), 'loans.guarantors': L(loans, 'Guarantors'),
  'collections.recovery': L(collections, 'Recovery'), 'collections.provisioning': L(collections, 'Provisioning'), 'collections.writeoffs': L(collections, 'Writeoffs'),
  'collections.guarantor_recovery': L(collections, 'GuarantorRecovery'), 'checkoff.checkoff_schedules': L(collections, 'Checkoff'),
  'mpesa.mpesa_transactions': L(mpesa, 'Receipts'), 'mpesa.stk_push': L(mpesa, 'Stk'), 'mpesa.suspense': L(mpesa, 'Suspense'), 'mpesa.b2c': L(mpesa, 'B2c'), 'mpesa.mpesa_reconciliation': L(mpesa, 'Reconciliation'),
  'bank.bank_statements': L(bank, 'Statements'), 'bank.bank_reconciliation': L(bank, 'BankReconciliation'), 'bank.outbound_payments': L(bank, 'Outbound'),
  'teller.teller': L(teller, 'Counter'), 'teller.till_management': L(teller, 'TillManagement'), 'teller.cash_transfers': L(teller, 'CashTransfers'), 'teller.withdrawal_notices': L(teller, 'WithdrawalNotices'),
  'hr.employees': L(hr, 'Employees'), 'hr.employee_documents': L(hr, 'EmployeeDocuments'), 'hr.payroll': L(hr, 'Payroll'), 'hr.payslips': L(hr, 'Payslips'),
  'registry.station_linkage': L(registry, 'StationLinkage'), 'registry.file_tracking': L(registry, 'FileTracking'),
  'microcredit.groups': L(microcredit, 'Groups'), 'microcredit.apportionment': L(microcredit, 'Apportionments'),
  'stores.inventory': L(stores, 'Inventory'), 'stores.stock_movements': L(stores, 'StockMovements'),
  'cheques.external_cheques': L(cheques, 'ExternalCheques'), 'cheques.inhouse_cheques': L(cheques, 'InhouseCheques'), 'cheques.cheque_books': L(cheques, 'ChequeBooks'),
  'channels.channel_users': L(misc, 'ChannelUsers'), 'dividends.dividend_runs': L(misc, 'Dividends'), 'charges.waivers': L(misc, 'Waivers'),
  'notifications.messages': L(misc, 'Messages'), 'notifications.campaigns': L(misc, 'Campaigns'), 'assets.fixed_assets': L(misc, 'Assets'), 'assets.depreciation': L(misc, 'Depreciation'),
  'reports.dashboard': Dashboard, 'reports.reports': L(reports, 'Reports'), 'reports.regulatory_returns': L(reports, 'Regulatory'),
}

export const Denied = ({ text = 'You do not have access to this screen. Ask the System Administrator to assign the right to your role.' }) => (
  <Card className="mx-auto mt-10 max-w-lg text-center"><ShieldAlert className="mx-auto mb-3 size-10 text-amber-500" /><p className="text-sm text-slate-600">{text}</p></Card>
)

/** Resolves /{module}/{setup|operations}/{screen} against the permission-filtered menu. */
function Screen() {
  const { module, part, screen } = useParams()
  const { user } = useAuth()
  const entry = user.menu?.find((m) => m.key === module)?.[part]?.find((e) => e.path === `/${module}/${part}/${screen}`)
  if (!entry) return <Denied />
  if (entry.kind === 'settings') return <SettingsPage key={entry.code} entry={entry} />
  if (entry.kind === 'resource') return <ResourcePage key={entry.resource} resource={entry.resource} />
  const C = SCREENS[entry.code]
  return C ? <C key={entry.code} entry={entry} /> : <Denied text="This screen is not available in this build." />
}

function Home() {
  const { can, user } = useAuth()
  if (can('reports.dashboard')) return <Dashboard />
  return (
    <Card className="mx-auto mt-10 max-w-xl">
      <h2 className="text-lg font-semibold">Welcome, {user.name}</h2>
      <p className="mt-1 text-sm text-slate-500">Choose a module on the left. Your menu shows only the screens your roles allow.</p>
    </Card>
  )
}

export default function App() {
  const { user, loading } = useAuth()
  const Approvals = SCREENS['admin.approvals']
  return (
    <Suspense fallback={<Loading />}>
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/portal/*" element={<Portal />} />
        <Route path="/*" element={loading ? <Loading /> : !user ? <Navigate to="/login" replace /> : user.must_change_password ? <ChangePassword forced /> : <AppLayout />}>
          <Route index element={<Home />} />
          <Route path="approvals" element={<Approvals />} />
          <Route path="approvals/:id" element={<ApprovalDetail />} />
          <Route path="members/view/:id" element={<Member360 />} />
          <Route path="loans/view/:id" element={<LoanView />} />
          <Route path="accounts/view/:id" element={<Statement />} />
          <Route path="reports/run/:key" element={<ReportViewer />} />
          <Route path="change-password" element={<ChangePassword />} />
          <Route path=":module/:part/:screen" element={<Screen />} />
          <Route path="*" element={<Denied text="Page not found." />} />
        </Route>
      </Routes>
    </Suspense>
  )
}

