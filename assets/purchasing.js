'use strict';
/* Purchasing: asset requests with approval, purchase orders with lines, and receiving that adds in-stock assets to the register.
   Money (estimated and unit cost) is only sent by the server to roles holding assets.financial.read; this page hides it when absent.
   Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN) and money() from procurement.js. */

const REQ_PILL = { submitted: 'p-warn', approved: 'p-info', rejected: 'p-bad', ordered: 'p-info', fulfilled: 'p-ok', cancelled: 'p-mute' };
const PO_PILL = { draft: 'p-mute', ordered: 'p-info', partial: 'p-warn', received: 'p-ok', cancelled: 'p-mute' };
const typeOptions = async () => {
  const t = await api('GET', 'assets/types');
  return [['', '(not set)']].concat((t.categories || []).flatMap(c => c.types.map(x => [x.key, `${c.label}: ${x.label}`])));
};

FORMS.assetrequest = async () => {
  S.purTab = 'requests';
  const [types, r] = await Promise.all([typeOptions(), api('GET', 'purchasing/requests')]);
  const f = [{ name: 'title', label: 'What is needed', required: true, maxlength: 150, placeholder: 'e.g. 10 laptops for the new finance team' },
    { name: 'type_key', label: 'Type', type: 'select', col: 6, options: types }, { name: 'quantity', label: 'Quantity', type: 'number', col: 3 }, { name: 'needed_by', label: 'Needed by', type: 'date', col: 3 }];
  if (r.money) f.push({ name: 'est_cost', label: `Estimated cost per unit (${r.currency})`, type: 'number', nullable: true, col: 6 });
  f.push({ name: 'department', label: 'Department', col: r.money ? 6 : 12, maxlength: 100 }, { name: 'justification', label: 'Why it is needed', type: 'textarea', maxlength: 500 });
  formPage({ title: 'New asset request', icon: 'fa-cart-plus', sub: 'Purchasing', back: formBack('#purchasing'), backLabel: 'Back to Purchasing', values: { quantity: 1 }, fields: f,
    note: 'A request is decided by someone with the lifecycle permission; nobody can decide on their own request.',
    save: v => api('POST', 'purchasing/requests', v), done: () => { toast('Request submitted', 'success'); } });
};

/** New purchase order. Extra lines go in the box, one per line: description | quantity | unit cost (cost is optional and only for roles that may see money). */
FORMS.purchaseorder = async arg => {
  S.purTab = 'orders';
  const [types, sr, rq] = await Promise.all([typeOptions(), api('GET', 'assets/suppliers'), api('GET', 'purchasing/requests')]);
  const approved = rq.data.filter(x => x.status === 'approved'), pre = arg ? approved.find(x => +x.id === +arg) : null;
  const f = [{ name: 'request_id', label: 'From request', type: 'select', col: 6, options: [['', '(none)']].concat(approved.map(x => [x.id, `${x.req_number}: ${x.title} (x${x.quantity})`])), help: 'An approved request fills in the first line when it is left empty below.' },
    { name: 'supplier_id', label: 'Supplier', type: 'select', col: 6, options: [['', '(none)']].concat(sr.data.map(s => [s.id, s.name])) },
    { name: 'po_number', label: 'PO number', col: 4, maxlength: 40, help: 'Leave empty to number it automatically.' }, { name: 'expected_date', label: 'Expected delivery', type: 'date', col: 4 }, { name: 'notes', label: 'Notes', col: 4, maxlength: 500 },
    { name: 'l_description', label: 'First line: item', maxlength: 200 }, { name: 'l_type_key', label: 'Type', type: 'select', col: 4, options: types },
    { name: 'l_manufacturer', label: 'Manufacturer', col: 4, maxlength: 100 }, { name: 'l_model', label: 'Model', col: 4, maxlength: 150 },
    { name: 'l_quantity', label: 'Quantity', type: 'number', col: 4 }];
  if (rq.money) f.push({ name: 'l_unit_cost', label: `Unit cost (${rq.currency})`, type: 'number', nullable: true, col: 4 });
  f.push({ name: 'more', label: 'More lines (optional)', type: 'textarea', rows: 3, placeholder: 'Docking station | 10 | 120.00' });
  formPage({ title: 'New purchase order', icon: 'fa-file-invoice', sub: 'Purchasing', back: formBack('#purchasing'), backLabel: 'Back to Purchasing', values: { request_id: pre ? pre.id : '', l_quantity: 1 }, fields: f,
    save: v => {
      const lines = [];
      if (v.l_description) lines.push({ description: v.l_description, type_key: v.l_type_key, manufacturer: v.l_manufacturer, model: v.l_model, quantity: v.l_quantity, unit_cost: v.l_unit_cost });
      String(v.more || '').split('\n').map(x => x.trim()).filter(Boolean).forEach(x => { const [d, q, c] = x.split('|').map(y => y.trim()); lines.push({ description: d, quantity: q || 1, unit_cost: c || null }); });
      return api('POST', 'purchasing/orders', { request_id: v.request_id || null, supplier_id: v.supplier_id || null, po_number: v.po_number, expected_date: v.expected_date, notes: v.notes, lines });
    }, done: () => { toast('Purchase order created', 'success'); } });
};

FORMS.poreceive = async arg => {
  S.purTab = 'orders';
  const d = await api('GET', 'purchasing/orders/' + arg), left = d.lines.filter(l => +l.received_qty < +l.quantity);
  if (!left.length || !['ordered', 'partial'].includes(d.order.status)) { toast('Nothing left to receive on this order', 'warning'); leaveTo('#purchasing'); return; }
  formPage({ title: `Receive items for ${d.order.po_number}`, icon: 'fa-box-open', sub: 'Purchasing', back: formBack('#purchasing'), backLabel: 'Back to Purchasing', values: { line_id: left[0].id, qty: +left[0].quantity - +left[0].received_qty, received_on: new Date().toISOString().slice(0, 10) },
    fields: [{ name: 'line_id', label: 'Line', type: 'select', options: left.map(l => [l.id, `${l.description} (${+l.quantity - +l.received_qty} still to arrive)`]) },
      { name: 'qty', label: 'Quantity received', type: 'number', col: 6 }, { name: 'received_on', label: 'Received on', type: 'date', col: 6 },
      { name: 'serials', label: 'Serial numbers (optional, one per line)', type: 'textarea', rows: 5, help: 'One asset is created per unit, in stock and tagged. Serial numbers already in the register are refused.' },
      { name: 'note', label: 'Note', maxlength: 300 }],
    save: v => api('POST', `purchasing/orders/${arg}/receive`, { line_id: +v.line_id, qty: +v.qty, received_on: v.received_on, note: v.note, serials: String(v.serials || '').split('\n').map(x => x.trim()).filter(Boolean) }),
    done: r => { toast(`${r.asset_ids.length} asset(s) added in stock`, 'success'); } });
};

async function purchasingView() {
  const tab = S.purTab || 'requests', w = can('assets.write'), dec = can('assets.lifecycle');
  const [rq, po] = await Promise.all([api('GET', 'purchasing/requests'), api('GET', 'purchasing/orders')]);
  const open = rq.data.filter(x => x.status === 'submitted').length, ordersOpen = po.data.filter(x => ['ordered', 'partial'].includes(x.status)).length;
  const tb = (k, l, n) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-pt="${k}" type="button">${l} <span class="pill p-mute">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('Purchasing', 'Request hardware, get it approved, order it and receive it: every unit received becomes a tagged asset in stock, linked to its purchase order and supplier.',
    w ? `<button class="btn btn-sm btn-info" id="pNew"><i class="fa-solid fa-plus"></i> ${tab === 'requests' ? 'New request' : 'New purchase order'}</button>` : '') +
    `<ul class="nav nav-tabs mb-3">${tb('requests', 'Requests', rq.data.length)}${tb('orders', 'Purchase orders', po.data.length)}</ul>
    <div class="small text-secondary mb-2">${fmtN(open)} request(s) waiting for a decision, ${fmtN(ordersOpen)} order(s) waiting for delivery.</div><div class="card"><div id="pGrid"></div></div>`;
  document.querySelectorAll('[data-pt]').forEach(b => b.onclick = () => { S.purTab = b.dataset.pt; purchasingView(); });
  if (w) $('#pNew').onclick = () => openForm(tab === 'requests' ? 'assetrequest' : 'purchaseorder');
  const reload = () => purchasingView();
  if (tab === 'requests') {
    const cols = [{ key: 'req_number', label: 'Request', filter: 'text', render: r => `<span class="mono">${E(r.req_number)}</span>` }, { key: 'title', label: 'What', filter: 'text', render: r => `<span class="fw-semibold text-white">${E(r.title)}</span><div class="small text-secondary">${E(r.type_label || '')} x${fmtN(r.quantity)} ${E(r.department || '')}</div>` },
      { key: 'requested_by', label: 'Requested by', filter: 'select' }, { key: 'needed_by', label: 'Needed by', render: r => E(String(r.needed_by || '').slice(0, 10)) },
      { key: 'status', label: 'Status', filter: 'select', text: r => rq.statuses[r.status], render: r => `<span class="pill ${REQ_PILL[r.status]}">${E(rq.statuses[r.status]).toUpperCase()}</span>${r.po_number ? ` <span class="small mono">${E(r.po_number)}</span>` : ''}` }];
    if (rq.money) cols.push({ key: 'est_cost', label: 'Est. per unit', num: true, render: r => money(r.est_cost, rq.currency) || '-' });
    new DataGrid({ el: '#pGrid', id: 'pur-requests', rows: rq.data, rowKey: 'id', exportName: 'asset-requests', sort: { key: 'req_number', dir: 'desc' }, columns: cols, empty: 'No requests yet.',
      actions: r => [...(dec && r.status === 'submitted' ? [{ inline: true, key: 'approve', label: 'Approve', icon: 'fa-check' }, { key: 'reject', label: 'Reject', icon: 'fa-xmark', danger: true }] : []),
        ...(w && r.status === 'approved' ? [{ inline: true, key: 'order', label: 'Create order', icon: 'fa-file-invoice' }] : []), ...(w && ['submitted', 'approved'].includes(r.status) ? [{ key: 'cancel', label: 'Cancel', icon: 'fa-ban', danger: true }] : [])],
      onAction: async (k, r) => {
        if (k === 'order') return openForm('purchaseorder', r.id);
        const verb = { approve: 'Approve', reject: 'Reject', cancel: 'Cancel' }[k];
        if (!await confirmModal({ title: `${verb} request`, icon: 'fa-clipboard-check', danger: k !== 'approve', button: verb, body: `<p class="small">${verb} <b>${E(r.req_number)}: ${E(r.title)}</b>?</p>${k === 'cancel' ? '' : '<label class="form-label small">Note (optional)</label><input id="dnote" class="form-control form-control-sm" maxlength="300">'}` })) return;
        const note = $('#dnote') ? $('#dnote').value : '';
        if (await act(() => k === 'cancel' ? api('POST', `purchasing/requests/${r.id}/cancel`, {}) : api('POST', `purchasing/requests/${r.id}/decide`, { decision: k, note }))) { toast(`Request ${k === 'approve' ? 'approved' : k === 'reject' ? 'rejected' : 'cancelled'}`, 'success'); reload(); }
      } });
  } else {
    const cols = [{ key: 'po_number', label: 'Order', filter: 'text', render: p => `<span class="mono fw-semibold text-white">${E(p.po_number)}</span>` }, { key: 'supplier_name', label: 'Supplier', filter: 'select', text: p => p.supplier_name || 'none', render: p => E(p.supplier_name || '') || '-' },
      { key: 'status', label: 'Status', filter: 'select', text: p => po.statuses[p.status], render: p => `<span class="pill ${PO_PILL[p.status]}">${E(po.statuses[p.status]).toUpperCase()}</span>` },
      { key: 'received', label: 'Received', num: true, render: p => `${fmtN(p.received)} / ${fmtN(p.qty)}` },
      { key: 'days_to_expected', label: 'Expected', nowrap: true, num: true, render: p => p.expected_date ? `${E(String(p.expected_date).slice(0, 10))}${p.days_to_expected !== null && +p.days_to_expected < 0 ? ' <span class="pill p-bad">LATE</span>' : ''}` : '-' }];
    if (po.money) cols.push({ key: 'total', label: 'Total', num: true, render: p => money(p.total, po.currency) || '-' });
    new DataGrid({ el: '#pGrid', id: 'pur-orders', rows: po.data, rowKey: 'id', exportName: 'purchase-orders', sort: { key: 'po_number', dir: 'desc' }, columns: cols, empty: 'No purchase orders yet.',
      actions: p => w ? [...(p.status === 'draft' ? [{ inline: true, key: 'place', label: 'Place order', icon: 'fa-paper-plane' }] : []), ...(['ordered', 'partial'].includes(p.status) ? [{ inline: true, key: 'receive', label: 'Receive', icon: 'fa-box-open' }] : []),
        { key: 'view', label: 'Lines and receipts', icon: 'fa-list' }, ...(['draft', 'ordered'].includes(p.status) ? [{ key: 'cancel', label: 'Cancel order', icon: 'fa-ban', danger: true }] : [])] : [{ inline: true, key: 'view', label: 'Lines and receipts', icon: 'fa-list' }],
      onRowClick: p => openForm('podetail', p.id),
      onAction: async (k, p) => {
        if (k === 'receive') return openForm('poreceive', p.id); if (k === 'view') return openForm('podetail', p.id);
        const verb = k === 'place' ? 'Place order' : 'Cancel order';
        if (await confirmModal({ title: verb, icon: 'fa-file-invoice', danger: k === 'cancel', button: verb, body: `<p class="small mb-0">${verb} <b>${E(p.po_number)}</b>?${k === 'cancel' ? ' A linked request goes back to Approved so it can be ordered again.' : ' It is then waiting for delivery.'}</p>` }) && await act(() => api('POST', `purchasing/orders/${p.id}/${k}`, {}))) { toast(k === 'place' ? 'Order placed' : 'Order cancelled', 'success'); reload(); }
      } });
  }
}
TABS.purchasing = purchasingView;

/** Read-only page for one order: lines, what arrived, and the assets it created. */
FORMS.podetail = async arg => {
  S.purTab = 'orders';
  const d = await api('GET', 'purchasing/orders/' + arg), o = d.order, back = formBack('#purchasing');
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Purchasing</a>${pageHead(`${E(o.po_number)} <span class="pill ${PO_PILL[o.status]}">${E(o.status).toUpperCase()}</span>`, `${E(o.supplier_name || 'No supplier')}${o.expected_date ? ' - expected ' + E(String(o.expected_date).slice(0, 10)) : ''}${o.notes ? ' - ' + E(o.notes) : ''}`)}
    <div class="card mb-3"><table class="table table-sm mb-0"><thead><tr><th>Item</th><th>Type</th><th class="text-end">Ordered</th><th class="text-end">Received</th>${d.money ? '<th class="text-end">Unit cost</th>' : ''}</tr></thead><tbody>
      ${d.lines.map(l => `<tr><td>${E(l.description)}<div class="small text-secondary">${E([l.manufacturer, l.model].filter(Boolean).join(' '))}</div></td><td>${E(l.type_label || '')}</td><td class="text-end">${fmtN(l.quantity)}</td><td class="text-end">${fmtN(l.received_qty)}</td>${d.money ? `<td class="text-end">${E(l.unit_cost === null ? '' : Number(l.unit_cost).toFixed(2))}</td>` : ''}</tr>`).join('')}</tbody></table></div>
    <div class="row g-3"><div class="col-lg-6"><div class="card p-3"><div class="small text-uppercase text-info fw-semibold mb-2">Receipts</div>${d.receipts.length ? d.receipts.map(r => `<div class="small">${E(String(r.received_on).slice(0, 10))}: ${fmtN(r.qty)} received by ${E(r.received_by)} ${E(r.note || '')}</div>`).join('') : '<div class="small text-secondary">Nothing received yet.</div>'}</div></div>
    <div class="col-lg-6"><div class="card p-3"><div class="small text-uppercase text-info fw-semibold mb-2">Assets created</div>${d.assets.length ? d.assets.map(a => `<div class="small"><a href="#asset/${a.id}">${E(a.asset_tag || '#' + a.id)}</a> ${E(a.serial_number || '')}</div>`).join('') : '<div class="small text-secondary">None yet.</div>'}</div></div></div>`;
};
