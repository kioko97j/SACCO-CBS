import { useState } from 'react'
import { ArrowDownToLine, ArrowUpFromLine, Plus } from 'lucide-react'
import { useAuth } from '../../auth/AuthContext'
import { Badge, Button, PageHeader } from '../../components/ui'
import { FilterSelect, FormModal, ListCard } from '../../components/forms'
import { useOptions } from '../../components/pickers'

const itemFields = [
  { name: 'code', label: 'Item code', type: 'text', required: true }, { name: 'name', label: 'Item name', type: 'text', required: true },
  { name: 'inventory_category_id', label: 'Category', type: 'ref', source: 'inventory_categories', required: true }, { name: 'supplier_id', label: 'Default supplier', type: 'ref', source: 'suppliers' },
  { name: 'package_type_id', label: 'Package type', type: 'ref', source: 'package_types' }, { name: 'unit_id', label: 'Unit of measure', type: 'ref', source: 'units_of_measure' },
  { name: 'units_per_pack', label: 'Units per pack', type: 'number' }, { name: 'lead_days', label: 'Lead time (days)', type: 'number' },
  { name: 'reorder_point', label: 'Re-order level', type: 'number', help: 'Flag for re-ordering when stock falls to this level' }, { name: 'economic_order', label: 'Economic order quantity', type: 'number' },
  { name: 'max_order', label: 'Maximum order', type: 'number' }, { name: 'is_active', label: 'Active', type: 'boolean' },
  { name: 'stock_gl_id', label: 'Stock GL (overrides category)', type: 'gl' }, { name: 'expense_gl_id', label: 'Expense GL (overrides category)', type: 'gl' },
]

export function Inventory() {
  const { can } = useAuth()
  const [form, setForm] = useState(null)
  const { data: cats = [] } = useOptions('inventory_categories')
  return (
    <div>
      <PageHeader crumbs="Control · Stores" title="Inventory Catalogue" subtitle="Stock items with re-order levels. Quantities and average cost change only through stock receipts and issues."
        actions={can('stores.inventory.create') && <Button icon={Plus} onClick={() => setForm('new')}>New item</Button>} />
      <ListCard url="/stores/items" onRowClick={can('stores.inventory.edit') ? (i) => setForm(i) : undefined}
        filters={(p, set) => (<>
          <FilterSelect value={p.inventory_category_id} onChange={(v) => set('inventory_category_id', v)} options={cats.map((c) => [c.id, c.label])} placeholder="All categories" />
          <label className="flex items-center gap-1.5 text-[13px]"><input type="checkbox" checked={!!p.reorder} onChange={(e) => set('reorder', e.target.checked ? 1 : undefined)} /> Needs re-ordering</label>
        </>)}
        columns={[{ key: 'code', label: 'Code' }, { key: 'name', label: 'Item' }, { key: 'category.name', label: 'Category' }, { key: 'unit.name', label: 'Unit' },
          { key: 'quantity_on_hand', label: 'On hand', type: 'number' }, { key: 'reorder_point', label: 'Re-order at', type: 'number' }, { key: 'average_cost', label: 'Avg cost', type: 'money' },
          { key: 'stock_value', label: 'Stock value', type: 'money' },
          { key: 'needs_reorder', label: '', render: (i) => (i.needs_reorder ? <Badge color="amber">Re-order</Badge> : !i.is_active ? <Badge color="slate">Inactive</Badge> : null) }]} />
      {form && <FormModal open onClose={() => setForm(null)} size="lg" title={form === 'new' ? 'New inventory item' : `Edit ${form.code}`} method={form === 'new' ? 'post' : 'put'}
        url={form === 'new' ? '/stores/items' : `/stores/items/${form.id}`} invalidate={['/stores', '/options']} submitLabel={form === 'new' ? 'Create' : 'Update'}
        initial={form === 'new' ? { is_active: true, units_per_pack: 1 } : { ...form, is_active: !!form.is_active }} fields={itemFields} />}
    </div>
  )
}

const receiptFields = [
  { name: 'inventory_item_id', label: 'Item', type: 'ref', source: 'inventory_items', required: true, span: 2 }, { name: 'quantity', label: 'Quantity received', type: 'number', required: true },
  { name: 'unit_cost', label: 'Unit cost', type: 'money', required: true }, { name: 'supplier_id', label: 'Supplier', type: 'ref', source: 'suppliers' },
  { name: 'payment', label: 'Payment', type: 'select', options: [['credit', 'On credit (supplier payable)'], ['paid', 'Paid now']], required: true },
  { name: 'payment_gl_id', label: 'Paid from (GL)', type: 'gl', show: (v) => v.payment === 'paid' }, { name: 'reference', label: 'Delivery note / invoice #', type: 'text' },
  { name: 'remarks', label: 'Remarks', type: 'textarea' },
]
const issueFields = [
  { name: 'inventory_item_id', label: 'Item', type: 'ref', source: 'inventory_items', required: true, span: 2 }, { name: 'quantity', label: 'Quantity issued', type: 'number', required: true },
  { name: 'department_id', label: 'Issued to department', type: 'ref', source: 'departments' }, { name: 'cost_centre_id', label: 'Cost centre', type: 'ref', source: 'cost_centres' },
  { name: 'reference', label: 'Requisition #', type: 'text' }, { name: 'remarks', label: 'Remarks', type: 'textarea' },
]

export function StockMovements() {
  const { can } = useAuth()
  const [form, setForm] = useState(null)
  return (
    <div>
      <PageHeader crumbs="Control · Stores" title="Stock Movements" subtitle="Receipts post to stock and the supplier (or the paying account) at cost; issues expense stock at the weighted average cost."
        actions={can('stores.stock_movements.create') && <><Button variant="secondary" icon={ArrowUpFromLine} onClick={() => setForm('issue')}>Issue stock</Button><Button icon={ArrowDownToLine} onClick={() => setForm('receipt')}>Receive stock</Button></>} />
      <ListCard url="/stores/movements"
        filters={(p, set) => <FilterSelect value={p.type} onChange={(v) => set('type', v)} options={['receipt', 'issue']} placeholder="Receipts and issues" />}
        columns={[{ key: 'movement_no', label: 'No.' }, { key: 'created_at', label: 'Date', type: 'datetime' }, { key: 'type', label: 'Type', type: 'status' }, { key: 'item', label: 'Item', render: (m) => `${m.item?.code} ${m.item?.name}` },
          { key: 'quantity', label: 'Qty', type: 'number' }, { key: 'unit_cost', label: 'Unit cost', type: 'money' }, { key: 'total', label: 'Value', type: 'money' }, { key: 'balance_after', label: 'Balance', type: 'number' },
          { key: 'reference', label: 'Reference' }]} />
      {form && <FormModal open onClose={() => setForm(null)} title={form === 'receipt' ? 'Receive stock' : 'Issue stock'} url="/stores/movements" invalidate={['/stores']} submitLabel="Post"
        initial={form === 'receipt' ? { payment: 'credit' } : {}} fields={form === 'receipt' ? receiptFields : issueFields} transform={(b) => ({ ...b, type: form })} />}
    </div>
  )
}
