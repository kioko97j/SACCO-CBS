import { Printer } from 'lucide-react'
import { Button, Modal } from './ui'
import { money } from '../lib/format'

const ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen']
const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety']

function under1000(n) {
  const h = Math.floor(n / 100)
  const r = n % 100
  const parts = []
  if (h) parts.push(`${ONES[h]} Hundred`)
  if (r) parts.push(r < 20 ? ONES[r] : `${TENS[Math.floor(r / 10)]}${r % 10 ? ` ${ONES[r % 10]}` : ''}`)
  return parts.join(' ')
}

function words(n) {
  if (n === 0) return 'Zero'
  const scales = [[1e9, 'Billion'], [1e6, 'Million'], [1e3, 'Thousand']]
  const parts = []
  let rest = n
  for (const [v, name] of scales) {
    if (rest >= v) {
      parts.push(`${under1000(Math.floor(rest / v))} ${name}`)
      rest %= v
    }
  }
  if (rest) parts.push(under1000(rest))
  return parts.join(' ')
}

/** 400000.5 -> "Four Hundred Thousand Shillings and Fifty Cents Only." */
export function amountInWords(amount) {
  const v = Math.round(Number(amount || 0) * 100)
  const shillings = Math.floor(v / 100)
  const cents = v % 100
  return `${words(shillings)} Shillings and ${cents ? words(cents) : 'Zero'} Cents Only.`
}

/** "XXXXXXXX33,744.00XXX": amount padded so nothing can be added in front of or after it on a cheque. */
export const paddedAmount = (amount, width = 20) => {
  const s = money(amount)
  const left = Math.max(0, width - s.length - 3)
  return `${'X'.repeat(left)}${s}XXX`
}

/** Two-column label : value lines in a monospace slip. */
export const SlipLines = ({ rows }) => (
  <table className="w-full text-[12px]">
    <tbody>
      {rows.filter(Boolean).map(([k, v], i) => (
        <tr key={i}><td className="w-[42%] py-[1px] pr-2 align-top">{k}</td><td className="py-[1px] align-top">: {v ?? ''}</td></tr>
      ))}
    </tbody>
  </table>
)

export const SlipSection = ({ title, children }) => (
  <div className="mt-2">
    <div className="mb-0.5 border-b border-dashed border-slate-400 text-[12px] font-bold uppercase">{title}</div>
    {children}
  </div>
)

export const Signatures = ({ names }) => (
  <div className="mt-3 space-y-3 text-[12px]">
    {names.map((n) => <div key={n} className="flex gap-2"><span className="w-[42%]">{n} Sign</span><span className="flex-1 border-b border-slate-500">&nbsp;</span></div>)}
  </div>
)

/** Printable slip in a modal. Printing shows only the slip. */
export function SlipModal({ open, onClose, title, institution, branch, heading, children, size = 'md' }) {
  if (!open) return null
  return (
    <Modal open onClose={onClose} title={title} size={size} footer={<><Button variant="secondary" onClick={onClose}>Close</Button><Button icon={Printer} onClick={() => window.print()}>Print</Button></>}>
      <div className="print-slip mx-auto max-w-[560px] bg-surface font-mono text-slate-900">
        <div className="text-center text-[13px] font-bold uppercase">{institution}</div>
        {branch && <div className="text-center text-[12px]">{branch}</div>}
        <div className="mt-1 text-center text-[13px] font-bold underline">{heading}</div>
        <div className="text-center text-[11px]">{new Date().toLocaleString('en-GB', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit' })}</div>
        {children}
      </div>
    </Modal>
  )
}
