import { Table } from './ui'
import { money } from '../lib/format'

/** Renders a ReportService result {columns:[{key,label,type}], rows, totals}. */
export default function ReportTable({ report, onRowClick, dense = true }) {
  if (!report) return null
  const columns = report.columns.map((c) => ({ key: c.key, label: c.label, type: c.type === 'percent' ? 'number' : c.type }))
  const totals = report.totals && Object.keys(report.totals).length > 0
  return (
    <Table dense={dense} columns={columns} rows={report.rows} onRowClick={onRowClick} empty="No data for the selected parameters"
      footer={totals && (
        <tr>
          {report.columns.map((c, i) => (
            <td key={c.key} className={`td ${c.type === 'money' || c.type === 'number' ? 'num' : ''}`}>
              {report.totals[c.key] !== undefined ? (c.type === 'money' ? money(report.totals[c.key]) : report.totals[c.key]) : i === 0 ? 'Total' : ''}
            </td>
          ))}
        </tr>
      )} />
  )
}
