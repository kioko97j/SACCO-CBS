import { useState } from 'react'
import { Calculator, Download, KeyRound, Megaphone, Plus, Send, ShieldCheck, Trash, Wallet, MessageSquare, RotateCw, Play } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { download } from '../../lib/api'
import { useAction, useGet } from '../../lib/hooks'
import { date, money, today } from '../../lib/format'
import { Badge, Button, Card, KV, Loading, Modal, PageHeader, Pagination, Table, Tabs } from '../../components/ui'
import { FilterSelect, FormModal, ListCard, memberCol } from '../../components/forms'

// ------------------------------------------------------------------ Channels
export function ChannelUsers() {
  const { can } = useAuth()
  const [tab, setTab] = useState('users')
  const [status, setStatus] = useState(null)
  const reset = useAction('post', '/channel-users', { invalidate: ['/channel-users'] })
  return (
    <div>
      <PageHeader crumbs="Digital Channels · Operations" title="Channel Users" subtitle="Members registered for USSD, mobile app and web portal (PIN + OTP). Block, unblock or reset PINs." />
      <Tabs tabs={[['users', 'Registered members'], ['sessions', 'Channel activity']]} value={tab} onChange={setTab} />
      {tab === 'users' ? (
        <ListCard url="/channel-users" filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['pending', 'active', 'blocked']} placeholder="All statuses" />}
          columns={[memberCol(), { key: 'phone', label: 'Phone' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'failed_attempts', label: 'Failed PINs', type: 'number' }, { key: 'last_channel', label: 'Last channel' }, { key: 'last_login_at', label: 'Last login', type: 'datetime' },
            { key: '_a', label: '', render: (u) => can('channels.channel_users.edit') && <div className="flex justify-end gap-1">
              <Button size="sm" variant="secondary" onClick={() => setStatus(u)}>{u.status === 'blocked' ? 'Unblock' : 'Block'}</Button>
              <Button size="sm" variant="ghost" icon={KeyRound} onClick={() => confirm('Reset PIN? The member must re-activate.') && reset.mutate({ _url: `/channel-users/${u.id}/reset-pin` })}>Reset PIN</Button></div> }]} />
      ) : (
        <ListCard url="/channel-sessions" columns={[{ key: 'created_at', label: 'Time', type: 'datetime' }, { key: 'channel', label: 'Channel' }, { key: 'phone', label: 'Phone' }, { key: 'action', label: 'Action' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'ip_address', label: 'IP' }]} />
      )}
      {status && <FormModal open onClose={() => setStatus(null)} title={`${status.status === 'blocked' ? 'Unblock' : 'Block'} ${status.phone}`} url={`/channel-users/${status.id}/status`} invalidate={['/channel-users']} initial={{ status: status.status === 'blocked' ? 'active' : 'blocked' }}
        fields={[{ name: 'status', label: 'New status', type: 'select', options: ['active', 'blocked', 'pending'], required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />}
    </div>
  )
}

// ------------------------------------------------------------------ Dividends
export function Dividends() {
  const { can } = useAuth()
  const { data = [], isLoading } = useGet('/dividends')
  const [open, setOpen] = useState(false)
  const [view, setView] = useState(null)
  if (isLoading) return <Loading />
  return (
    <div>
      <PageHeader crumbs="Dividends · Operations" title="Dividend & Interest Runs" subtitle="Simulate, then compute final dividends on shares and interest on deposits (weighted monthly), deduct WHT and loan arrears, and pay out."
        actions={can('dividends.dividend_runs.create') && <Button icon={Calculator} onClick={() => setOpen(true)}>New computation</Button>} />
      <Card bodyClass="">
        <Table onRowClick={(r) => setView(r.id)} columns={[{ key: 'year', label: 'Year' }, { key: 'type', label: 'Type', type: 'status' }, { key: 'share_rate', label: 'Dividend %', type: 'number' }, { key: 'deposit_rate', label: 'Interest %', type: 'number' }, { key: 'member_count', label: 'Members', type: 'number' },
          { key: 'total_dividend', label: 'Dividend', type: 'money' }, { key: 'total_interest', label: 'Interest', type: 'money' }, { key: 'total_wht', label: 'WHT', type: 'money' }, { key: 'total_deductions', label: 'Deductions', type: 'money' }, { key: 'total_net', label: 'Net payable', type: 'money' }, { key: 'status', label: 'Status', type: 'status' }]} rows={data} empty="No runs yet" />
      </Card>
      <FormModal open={open} onClose={() => setOpen(false)} title="Compute dividends & interest" url="/dividends" invalidate={['/dividends']} submitLabel="Compute" initial={{ year: new Date().getFullYear() - 1, type: 'simulation' }}
        fields={[{ name: 'year', label: 'Financial year', type: 'number', required: true }, { name: 'type', label: 'Type', type: 'select', options: ['simulation', 'final'], required: true }, { name: 'share_rate', label: 'Dividend rate on shares', type: 'percent', required: true }, { name: 'deposit_rate', label: 'Interest rate on deposits', type: 'percent', required: true },
          { name: 'resolution_ref', label: 'AGM resolution reference', show: (v) => v.type === 'final', required: true }]} />
      {view && <DividendView id={view} onClose={() => setView(null)} />}
    </div>
  )
}

function DividendView({ id, onClose }) {
  const { can } = useAuth()
  const [page, setPage] = useState(1)
  const { data } = useGet(`/dividends/${id}`, { page })
  const submit = useAction('post', `/dividends/${id}/submit`, { invalidate: ['/dividends'] })
  const payout = useAction('post', `/dividends/${id}/payout`, { invalidate: ['/dividends'] })
  const r = data?.run
  return (
    <Modal open onClose={onClose} size="xl" title={r ? `${r.year} ${r.type} run` : 'Dividend run'}
      footer={r && <>
        <Button variant="secondary" icon={Download} onClick={() => download(`/dividends/${id}/export`)}>Export</Button>
        {r.type === 'final' && r.status === 'computed' && can('dividends.dividend_runs.create') && <Button icon={Send} loading={submit.isPending} onClick={() => submit.mutate()}>Submit for approval</Button>}
        {r.status === 'approved' && can('dividends.dividend_runs.create') && <Button icon={Wallet} loading={payout.isPending} onClick={() => confirm('Pay out now?') && payout.mutate()}>Pay out</Button>}
      </>}>
      {!data ? <Loading /> : (
        <div className="space-y-4">
          <KV cols={4} items={[['Basis', r.basis], ['Dividend WHT', `${r.dividend_wht_rate}%`], ['Interest WHT', `${r.interest_wht_rate}%`], ['Status', <Badge key="s" value={r.status} />], ['Total net', money(r.total_net)], ['Resolution', r.resolution_ref]]} />
          <Table dense columns={[memberCol(), { key: 'share_balance', label: 'Shares', type: 'money' }, { key: 'deposit_balance', label: 'Deposits (wtd)', type: 'money' }, { key: 'gross_dividend', label: 'Dividend', type: 'money' }, { key: 'gross_interest', label: 'Interest', type: 'money' }, { key: 'wht', label: 'WHT', render: (l) => money(+l.wht_dividend + +l.wht_interest) }, { key: 'deductions', label: 'Deductions', type: 'money' }, { key: 'net_amount', label: 'Net', type: 'money' }, { key: 'payout_option', label: 'Payout' }, { key: 'payout_status', label: 'Status', type: 'status' }]} rows={data.lines.data} />
          <Pagination page={data.lines} onPage={setPage} />
        </div>
      )}
    </Modal>
  )
}

// ------------------------------------------------------------------ Charge waivers
export function Waivers() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  return (
    <div>
      <PageHeader crumbs="Charges & Fees · Operations" title="Charge Waivers" subtitle="Waive or refund a charge; amounts above the charge's waiver limit need approval."
        actions={can('charges.waivers.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Request waiver</Button>} />
      <ListCard url="/waivers" columns={[{ key: 'charge.name', label: 'Charge' }, memberCol(), { key: 'reference', label: 'Reference' }, { key: 'amount', label: 'Amount', type: 'money' }, { key: 'reason', label: 'Reason' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Requested', type: 'date' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Charge waiver / refund" url="/waivers" invalidate={['/waivers']} submitLabel="Submit"
        fields={[{ name: 'charge_id', label: 'Charge', type: 'ref', source: 'charges', required: true }, { name: 'member_id', label: 'Member', type: 'member', required: true }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'reference', label: 'Transaction reference' }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />
    </div>
  )
}

// ------------------------------------------------------------------ Notifications
export function Messages() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const resend = useAction('post', '/messages', { invalidate: ['/messages'] })
  return (
    <div>
      <PageHeader crumbs="Notifications · Operations" title="Message Log" subtitle="Every SMS sent by the system (transaction alerts, OTPs, reminders) with delivery status."
        actions={can('notifications.messages.create') && <Button icon={MessageSquare} onClick={() => setOpen(true)}>Send SMS</Button>} />
      <ListCard url="/messages" filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['queued', 'sent', 'delivered', 'failed']} placeholder="All statuses" />}
        columns={[{ key: 'created_at', label: 'Time', type: 'datetime' }, { key: 'event', label: 'Event' }, { key: 'recipient', label: 'To' }, { key: 'message', label: 'Message', render: (m) => <span className="line-clamp-2 max-w-md text-xs">{m.message}</span> }, { key: 'status', label: 'Status', type: 'status' }, { key: 'attempts', label: 'Tries', type: 'number' },
          { key: '_a', label: '', render: (m) => m.status === 'failed' && can('notifications.messages.create') && <Button size="sm" variant="ghost" icon={RotateCw} onClick={() => resend.mutate({ _url: `/messages/${m.id}/resend` })}>Resend</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Send SMS" url="/messages" invalidate={['/messages']} submitLabel="Send"
        fields={[{ name: 'member_id', label: 'Member', type: 'member' }, { name: 'phone', label: 'Or phone number', show: (v) => !v.member_id }, { name: 'message', label: 'Message (max 480 characters)', type: 'textarea', required: true }]} />
    </div>
  )
}

export function Campaigns() {
  const { can } = useAuth()
  const { data = [], isLoading } = useGet('/campaigns')
  const [open, setOpen] = useState(false)
  if (isLoading) return <Loading />
  return (
    <div>
      <PageHeader crumbs="Notifications · Operations" title="Bulk Campaigns" subtitle="Marketing and AGM notices to members who consented (Data Protection Act). Campaigns are approved before sending."
        actions={can('notifications.campaigns.create') && <Button icon={Megaphone} onClick={() => setOpen(true)}>New campaign</Button>} />
      <Card bodyClass=""><Table columns={[{ key: 'name', label: 'Campaign' }, { key: 'message', label: 'Message', render: (c) => <span className="line-clamp-2 max-w-lg text-xs">{c.message}</span> }, { key: 'recipients', label: 'Recipients', type: 'number' }, { key: 'status', label: 'Status', type: 'status' }, { key: 'created_at', label: 'Created', type: 'datetime' }]} rows={data} empty="No campaigns" /></Card>
      <FormModal open={open} onClose={() => setOpen(false)} title="New SMS campaign" url="/campaigns" invalidate={['/campaigns']} submitLabel="Submit for approval"
        fields={[{ name: 'name', label: 'Campaign name', required: true }, { name: 'branch_id', label: 'Only branch', type: 'ref', source: 'branches' }, { name: 'category_id', label: 'Only category', type: 'ref', source: 'member_categories' }, { name: 'message', label: 'Message', type: 'textarea', required: true }]}
        transform={(b) => ({ name: b.name, message: b.message, segment: { branch_id: b.branch_id, category_id: b.category_id } })} />
    </div>
  )
}

// ------------------------------------------------------------------ Fixed assets
export function Assets() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const [view, setView] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Fixed Assets · Operations" title="Asset Register" subtitle="Tagged assets with cost, accumulated depreciation, location, custodian, verification and disposal."
        actions={can('assets.fixed_assets.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Acquire asset</Button>} />
      <ListCard url="/assets" onRowClick={(a) => setView(a.id)} filters={(p, set) => <FilterSelect value={p.status} onChange={(v) => set('status', v)} options={['active', 'disposed', 'written_off']} placeholder="All statuses" />}
        columns={[{ key: 'tag_no', label: 'Tag' }, { key: 'name', label: 'Asset' }, { key: 'category.name', label: 'Category' }, { key: 'branch.name', label: 'Branch' }, { key: 'acquisition_date', label: 'Acquired', type: 'date' }, { key: 'cost', label: 'Cost', type: 'money' }, { key: 'accumulated_depreciation', label: 'Acc. depn', type: 'money' }, { key: 'nbv', label: 'NBV', render: (a) => money(a.cost - a.accumulated_depreciation) }, { key: 'last_verified_at', label: 'Verified', type: 'date' }, { key: 'status', label: 'Status', type: 'status' }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Acquire asset" url="/assets" invalidate={['/assets']} submitLabel="Submit" initial={{ acquisition_date: today() }}
        fields={[{ name: 'name', label: 'Description', required: true }, { name: 'asset_category_id', label: 'Category', type: 'ref', source: 'asset_categories', required: true }, { name: 'acquisition_date', label: 'Acquisition date', type: 'date', required: true }, { name: 'cost', label: 'Cost', type: 'money', required: true },
          { name: 'residual_value', label: 'Residual value', type: 'money' }, { name: 'payment_gl_id', label: 'Paid from (bank/payable GL)', type: 'gl', required: true }, { name: 'branch_id', label: 'Branch', type: 'ref', source: 'branches' }, { name: 'location', label: 'Location' },
          { name: 'custodian_id', label: 'Custodian', type: 'ref', source: 'users' }, { name: 'serial_no', label: 'Serial no' }, { name: 'supplier', label: 'Supplier' }]} />
      {view && <AssetView id={view} onClose={() => setView(null)} />}
    </div>
  )
}

function AssetView({ id, onClose }) {
  const { can } = useAuth()
  const { data } = useGet(`/assets/${id}`)
  const [dispose, setDispose] = useState(false)
  const verify = useAction('post', `/assets/${id}/verify`, { invalidate: ['/assets'] })
  const a = data?.asset
  return (
    <Modal open onClose={onClose} size="lg" title={a ? `${a.tag_no} · ${a.name}` : 'Asset'}
      footer={a?.status === 'active' && can('assets.fixed_assets.edit') && <><Button variant="secondary" icon={ShieldCheck} onClick={() => verify.mutate()}>Mark verified</Button><Button variant="danger" icon={Trash} onClick={() => setDispose(true)}>Dispose</Button></>}>
      {!a ? <Loading /> : (
        <div className="space-y-4">
          <KV cols={3} items={[['Category', a.category?.name], ['Method', a.category?.depreciation_method], ['Rate', a.category?.rate && `${a.category.rate}%`], ['Cost', money(a.cost)], ['Accumulated depreciation', money(a.accumulated_depreciation)], ['Net book value', money(a.cost - a.accumulated_depreciation)], ['Location', a.location], ['Serial', a.serial_no], ['Supplier', a.supplier], ['Last verified', date(a.last_verified_at)], ['Status', <Badge key="s" value={a.status} />]]} />
          <Table dense columns={[{ key: 'period_date', label: 'Period', type: 'date' }, { key: 'amount', label: 'Depreciation', type: 'money' }, { key: 'journal_id', label: 'Journal' }]} rows={data.depreciation} empty="No depreciation yet" />
        </div>
      )}
      {dispose && <FormModal open onClose={() => setDispose(false)} title="Dispose asset" url={`/assets/${id}/dispose`} invalidate={['/assets']} submitLabel="Submit for approval"
        fields={[{ name: 'proceeds', label: 'Sale proceeds', type: 'money', required: true }, { name: 'receipt_gl_id', label: 'Proceeds received into (GL)', type: 'gl', required: true }, { name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />}
    </Modal>
  )
}

export function Depreciation() {
  const { can } = useAuth()
  const [d, setD] = useState('')
  const run = useAction('post', '/assets/depreciate', { invalidate: ['/assets'] })
  return (
    <div>
      <PageHeader crumbs="Fixed Assets · Operations" title="Depreciation" subtitle="Monthly depreciation per category method (straight line / reducing balance). Also runs automatically at month-end EOD." />
      <Card className="max-w-xl">
        <p className="mb-3 text-sm text-slate-600">Post depreciation for all active assets up to the selected month-end (default: end of the current business month). Assets already depreciated for the period are skipped.</p>
        <div className="flex items-center gap-2">
          <input type="date" className="input w-auto" value={d} onChange={(e) => setD(e.target.value)} />
          {can('assets.depreciation.run') && <Button icon={Play} loading={run.isPending} onClick={() => confirm('Post depreciation now?') && run.mutate(d ? { date: d } : {})}>Run depreciation</Button>}
        </div>
      </Card>
    </div>
  )
}
