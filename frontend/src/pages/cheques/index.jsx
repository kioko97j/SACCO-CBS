import { useState } from 'react'
import { Ban, Building2, CheckCheck, CircleX, Landmark, Plus, Printer, BookPlus } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { useAction, useGet } from '../../lib/hooks'
import { date, money } from '../../lib/format'
import { OptionSelect } from '../../components/pickers'
import { Button, Card, Modal, PageHeader, Pagination, SearchBox, Table, Tabs } from '../../components/ui'
import { FormModal, ListCard, memberCol, useSubmit } from '../../components/forms'
import { amountInWords, paddedAmount } from '../../components/print'

function useTicks(rows = []) {
  const [sel, setSel] = useState([])
  const ids = rows.map((r) => r.id)
  const all = ids.length > 0 && ids.every((i) => sel.includes(i))
  const col = {
    key: '_tick', label: <input type="checkbox" aria-label="Toggle selection" checked={all} onChange={() => setSel(all ? [] : ids)} />,
    render: (r) => <input type="checkbox" aria-label="Select" checked={sel.includes(r.id)} onClick={(e) => e.stopPropagation()} onChange={() => setSel((s) => (s.includes(r.id) ? s.filter((x) => x !== r.id) : [...s, r.id]))} />,
  }
  return { sel: sel.filter((i) => ids.includes(i)), setSel, col }
}

const extCols = [{ key: 'received_date', label: 'Received', type: 'date' }, { key: 'cheque_no', label: 'Cheque #' }, { key: 'type.name', label: 'Type' }, { key: 'drawer', label: 'Drawer' },
  { key: 'drawer_bank', label: 'Drawer bank' }, memberCol(), { key: 'account.account_no', label: 'Account' }, { key: 'amount', label: 'Amount', type: 'money' },
  { key: 'maturity_date', label: 'Matures', render: (c) => <span className={c.matured ? 'font-semibold text-emerald-700' : ''}>{date(c.maturity_date)}</span> }, { key: 'status', label: 'Status', type: 'status' }]

function ChequeList({ status, children }) {
  const [params, setParams] = useState({ page: 1, search: '' })
  const { data, isLoading } = useGet('/cheques/external', { status, ...params })
  return children({ data, isLoading, rows: data?.data || [], search: (
    <div className="flex items-center gap-3 border-b border-ofc-200 bg-ofc-50 px-3 py-1.5"><SearchBox value={params.search} onChange={(v) => setParams({ page: 1, search: v })} placeholder="Cheque #, drawer or bank…" /></div>
  ), pager: <Pagination page={data} onPage={(p) => setParams({ ...params, page: p })} /> })
}

function BankingTab() {
  const [bank, setBank] = useState(null)
  const go = useSubmit({ url: '/cheques/external/bank', invalidate: ['/cheques'] })
  return (
    <ChequeList status="received">{({ isLoading, rows, search, pager }) => <BankingInner {...{ isLoading, rows, search, pager, bank, setBank, go }} />}</ChequeList>
  )
}
function BankingInner({ isLoading, rows, search, pager, bank, setBank, go }) {
  const t = useTicks(rows)
  return (
    <Card bodyClass="" title="Cheques received, not yet banked">
      {search}
      <Table columns={[t.col, ...extCols]} rows={rows} loading={isLoading} empty="No cheques waiting to be banked" />
      {pager}
      <div className="action-bar justify-end">
        <span className="mr-auto text-xs">{t.sel.length} selected · {money(rows.filter((r) => t.sel.includes(r.id)).reduce((s, r) => s + +r.amount, 0))}</span>
        <div className="w-72"><OptionSelect source="bank_accounts" value={bank} onChange={setBank} placeholder="Bank account deposited into…" /></div>
        <Button icon={Landmark} disabled={!t.sel.length || !bank} loading={go.busy} onClick={() => go.submit({ ids: t.sel, bank_account_id: bank }).then((r) => r && t.setSel([]))}>Bank</Button>
      </div>
    </Card>
  )
}

function ClearanceTab() {
  const [reason, setReason] = useState(null)
  const go = useSubmit({ url: '/cheques/external/clearance', invalidate: ['/cheques'] })
  return (
    <ChequeList status="banked">{({ isLoading, rows, search, pager }) => <ClearanceInner {...{ isLoading, rows, search, pager, reason, setReason, go }} />}</ChequeList>
  )
}
function ClearanceInner({ isLoading, rows, search, pager, reason, setReason, go }) {
  const t = useTicks(rows)
  const send = (action) => go.submit({ ids: t.sel, action, unpay_reason_id: action === 'unpay' ? reason : null }).then((r) => r && t.setSel([]))
  return (
    <Card bodyClass="" title="Banked cheques awaiting clearance">
      {search}
      <Table columns={[t.col, ...extCols]} rows={rows} loading={isLoading} empty="No cheques in clearing" />
      {pager}
      <div className="action-bar justify-end">
        <span className="mr-auto text-xs">Paying releases the hold on the member's account. Unpaying reverses the credit and charges the unpaid-cheque fee.</span>
        <div className="w-64"><OptionSelect source="unpay_reasons" value={reason} onChange={setReason} placeholder="Reason for unpaying…" /></div>
        <Button variant="secondary" icon={CircleX} disabled={!t.sel.length || !reason} loading={go.busy} onClick={() => confirm(`Unpay ${t.sel.length} cheque(s)?`) && send('unpay')}>Unpay</Button>
        <Button icon={CheckCheck} disabled={!t.sel.length} loading={go.busy} onClick={() => send('pay')}>Pay (clear)</Button>
      </div>
    </Card>
  )
}

/** External (incoming) cheques: deposit to a member account with a hold, bank them, then clear or unpay. */
export function ExternalCheques() {
  const { can } = useAuth()
  const [tab, setTab] = useState('catalogue')
  const [open, setOpen] = useState(false)
  const tabs = [['catalogue', 'Catalogue'], can('cheques.external_cheques.edit') && ['banking', 'Banking'], can('cheques.external_cheques.edit') && ['clearance', 'Clearance']].filter(Boolean)
  return (
    <div>
      <PageHeader crumbs="Front Office · Cheques" title="External Cheques" subtitle="Cheques deposited by members. The amount is credited but held until the cheque matures and clears."
        actions={can('cheques.external_cheques.create') && <Button icon={Plus} onClick={() => setOpen(true)}>Receive cheque</Button>} />
      <Tabs tabs={tabs} value={tab} onChange={setTab} />
      {tab === 'catalogue' && <ListCard url="/cheques/external"
        filters={(p, set) => (<>
          <select className="input w-auto" value={p.status ?? ''} onChange={(e) => set('status', e.target.value || undefined)}><option value="">All statuses</option>{['received', 'banked', 'cleared', 'unpaid'].map((s) => <option key={s}>{s}</option>)}</select>
          <span className="text-xs text-slate-500">From</span><input type="date" className="input w-auto py-1" value={p.from || ''} onChange={(e) => set('from', e.target.value || undefined)} />
          <span className="text-xs text-slate-500">to</span><input type="date" className="input w-auto py-1" value={p.to || ''} onChange={(e) => set('to', e.target.value || undefined)} />
        </>)} columns={extCols} />}
      {tab === 'banking' && <BankingTab />}
      {tab === 'clearance' && <ClearanceTab />}
      <FormModal open={open} onClose={() => setOpen(false)} title="Receive external cheque" url="/cheques/external" invalidate={['/cheques', '/accounts', '/members']} submitLabel="Create"
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'Credit account', type: 'account', memberFrom: 'member', required: true },
          { name: 'cheque_type_id', label: 'Cheque type', type: 'ref', source: 'cheque_types', required: true, help: 'Sets the clearing days' }, { name: 'cheque_no', label: 'Cheque number', type: 'text', required: true },
          { name: 'drawer', label: 'Drawer', type: 'text', required: true }, { name: 'drawer_bank', label: 'Drawer bank', type: 'text', required: true },
          { name: 'drawer_branch', label: 'Drawer branch', type: 'text' }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'reference', label: 'Reference', type: 'text' }]}
        transform={(b) => ({ ...b, member: undefined })} />
    </div>
  )
}

/** The cheque as printed: date, payee, amount in words, padded figures. */
function ChequePrint({ id, onClose }) {
  const { data: c } = useGet(`/cheques/inhouse/${id}`)
  if (!c) return null
  return (
    <Modal open onClose={onClose} size="lg" title={`Cheque ${c.cheque_no}`} footer={<><Button variant="secondary" onClick={onClose}>Close</Button><Button icon={Printer} onClick={() => window.print()}>Print</Button></>}>
      <div className="print-slip mx-auto aspect-[2.3/1] max-w-[720px] rounded-[4px] border border-ofc-300 bg-gradient-to-br from-ofc-50 to-ofc-100 p-5 font-mono text-[13px] text-slate-900">
        <div className="flex justify-between"><b className="uppercase">{c.bank_account?.bank_name}</b><span>Date: {date(c.printed_at || c.created_at)}</span></div>
        <div className="mt-6">PAY: <span className="border-b border-slate-500 px-2 font-semibold">{c.payee}</span></div>
        <div className="mt-4 leading-6">KENYA SHILLINGS: <span className="border-b border-slate-500 px-2">{amountInWords(c.amount).replace(/\.$/, '')}</span></div>
        <div className="mt-4 flex justify-end"><span className="rounded-[3px] border-2 border-slate-700 px-3 py-1 text-base font-bold tracking-wider">KES {paddedAmount(c.amount)}</span></div>
        <div className="mt-6 flex items-end justify-between text-[11px]">
          <span>A/C {c.bank_account?.account_no} · {c.institution}</span>
          <span className="w-56 border-t border-slate-600 pt-1 text-center">Authorised signatory</span>
        </div>
        <div className="mt-2 text-center tracking-[0.3em]">⑈{String(c.cheque_no).padStart(6, '0')}⑈</div>
      </div>
    </Modal>
  )
}

/** In-house cheques: write (from a GL or a member's FOSA account), print on a bank cheque, mark paid, or cancel and reverse. */
export function InhouseCheques() {
  const { can } = useAuth()
  const [tab, setTab] = useState('written')
  const [write, setWrite] = useState(false)
  const [print, setPrint] = useState(null)
  const [show, setShow] = useState(null)
  const [cancel, setCancel] = useState(null)
  const paid = useAction('post', '/cheques/inhouse', { invalidate: ['/cheques'] })
  const status = { written: 'written', printed: 'printed', all: undefined }[tab]
  return (
    <div>
      <PageHeader crumbs="Front Office · Cheques" title="In-House Cheques" subtitle="Cheques the SACCO writes. Writing debits the source; printing assigns the cheque number; the bank paying it clears the payable."
        actions={can('cheques.inhouse_cheques.create') && <Button icon={Plus} onClick={() => setWrite(true)}>Write cheque</Button>} />
      <Tabs tabs={[['written', 'Printing'], ['printed', 'Printed (unpaid)'], ['all', 'Catalogue']]} value={tab} onChange={setTab} />
      <ListCard key={tab} url="/cheques/inhouse" params={status ? { status } : {}}
        columns={[{ key: 'voucher_no', label: 'Voucher #' }, { key: 'created_at', label: 'Written', type: 'date' }, { key: 'payee', label: 'Payee' }, { key: 'amount', label: 'Amount', type: 'money' },
          { key: 'source', label: 'Drawn from', render: (c) => (c.source === 'gl' ? `${c.gl_account?.code} ${c.gl_account?.name}` : `${c.account?.account_no} ${c.member ? `${c.member.first_name} ${c.member.last_name}` : ''}`) },
          { key: 'cheque_no', label: 'Cheque #' }, { key: 'bank_account', label: 'Bank', render: (c) => c.bank_account?.bank_name }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (c) => can('cheques.inhouse_cheques.edit') && (
            <div className="flex justify-end gap-1">
              {c.status === 'written' && <Button size="sm" icon={Printer} onClick={() => setPrint(c)}>Print</Button>}
              {c.status === 'printed' && <><Button size="sm" variant="ghost" icon={Printer} onClick={() => setShow(c.id)} aria-label="Reprint" /><Button size="sm" icon={Building2} onClick={() => confirm(`Has the bank paid cheque ${c.cheque_no}?`) && paid.mutate({ _url: `/cheques/inhouse/${c.id}/paid` })}>Paid</Button></>}
              {['written', 'printed'].includes(c.status) && <Button size="sm" variant="secondary" icon={Ban} onClick={() => setCancel(c)}>Cancel</Button>}
            </div>
          ) }]} />
      {write && <FormModal open onClose={() => setWrite(false)} title="Write cheque" url="/cheques/inhouse" invalidate={['/cheques']} submitLabel="Create" initial={{ source: 'gl', apply_charges: true }}
        fields={[{ name: 'source', label: 'Drawn from', type: 'select', options: [['gl', 'A GL account (SACCO payment)'], ['account', 'A member FOSA account']], required: true },
          { name: 'gl_account_id', label: 'GL account', type: 'gl', show: (v) => v.source === 'gl' }, { name: 'cost_centre_id', label: 'Cost centre', type: 'ref', source: 'cost_centres', show: (v) => v.source === 'gl' },
          { name: 'member', label: 'Member', type: 'member', show: (v) => v.source === 'account' }, { name: 'account_id', label: 'FOSA account', type: 'account', memberFrom: 'member', productType: 'savings', show: (v) => v.source === 'account' },
          { name: 'apply_charges', label: 'Charge the cheque writing fee', type: 'boolean', show: (v) => v.source === 'account' },
          { name: 'payee', label: 'Payee', type: 'text', required: true, span: 2 }, { name: 'amount', label: 'Amount', type: 'money', required: true }, { name: 'reference', label: 'Reference', type: 'text' }]}
        transform={(b) => ({ ...b, member: undefined })} />}
      {print && <FormModal open onClose={() => setPrint(null)} title={`Print ${print.voucher_no} · ${print.payee} · ${money(print.amount)}`} url={`/cheques/inhouse/${print.id}/print`} invalidate={['/cheques']} submitLabel="Print"
        fields={[{ name: 'bank_account_id', label: 'Bank account', type: 'ref', source: 'bank_accounts', required: true }, { name: 'cheque_no', label: 'Cheque leaf number', type: 'text', required: true }]}
        onDone={(r) => setShow(r.cheque.id)} />}
      {cancel && <FormModal open onClose={() => setCancel(null)} title={`Cancel ${cancel.voucher_no}`} url={`/cheques/inhouse/${cancel.id}/cancel`} invalidate={['/cheques']} submitLabel="Cancel cheque"
        fields={[{ name: 'reason', label: 'Reason', type: 'textarea', required: true }]} />}
      {show && <ChequePrint id={show} onClose={() => setShow(null)} />}
    </div>
  )
}

export function ChequeBooks() {
  const { can } = useAuth()
  const [open, setOpen] = useState(false)
  const cancel = useAction('post', '/cheque-books', { invalidate: ['/cheque-books'] })
  return (
    <div>
      <PageHeader crumbs="Front Office · Cheques" title="Cheque Books" subtitle="Cheque books issued on members' FOSA savings accounts. Leaf numbers cannot overlap another book on the same account."
        actions={can('cheques.cheque_books.create') && <Button icon={BookPlus} onClick={() => setOpen(true)}>Issue cheque book</Button>} />
      <ListCard url="/cheque-books" searchable={false}
        columns={[{ key: 'issued_on', label: 'Issued', type: 'date' }, memberCol(), { key: 'account.account_no', label: 'Account' }, { key: 'leaves', label: 'Leaves', type: 'number' },
          { key: 'range', label: 'Leaf numbers', render: (b) => `${b.first_no} – ${b.last_no}` }, { key: 'remarks', label: 'Remarks' }, { key: 'status', label: 'Status', type: 'status' },
          { key: '_a', label: '', render: (b) => b.status === 'issued' && can('cheques.cheque_books.edit') && <Button size="sm" variant="secondary" onClick={() => confirm('Cancel this cheque book?') && cancel.mutate({ _url: `/cheque-books/${b.id}/cancel` })}>Cancel</Button> }]} />
      <FormModal open={open} onClose={() => setOpen(false)} title="Issue cheque book" url="/cheque-books" invalidate={['/cheque-books']} submitLabel="Create" initial={{ leaves: 50 }}
        fields={[{ name: 'member', label: 'Member', type: 'member', required: true }, { name: 'account_id', label: 'FOSA account', type: 'account', memberFrom: 'member', productType: 'savings', required: true },
          { name: 'leaves', label: 'Number of leaves', type: 'number', required: true }, { name: 'first_no', label: 'First leaf number', type: 'number', required: true }, { name: 'remarks', label: 'Remarks', type: 'textarea' }]}
        transform={(b) => ({ ...b, member: undefined })} />
    </div>
  )
}

