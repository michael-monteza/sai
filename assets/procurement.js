'use strict';
/* Suppliers & Contracts page, plus the "Contracts & financial" tab of the device window.
   Money is only sent by the server to roles holding assets.financial.read, so everything here also hides it when it is absent.
   Uses helpers from ui.js / grid.js (api, act, toast, formModal, modal, confirmModal, DataGrid, pageHead, E, can, fmtN). */

const CONTRACT_TYPES = { warranty: 'Warranty', support: 'Support', maintenance: 'Maintenance', lease: 'Lease', license: 'Software license' };
const VENDOR_CATEGORIES = { hardware: 'Hardware', software: 'Software', cloud: 'Cloud / SaaS', services: 'Services', telecom: 'Telecom', other: 'Other' };
const RENEWAL_STATUS = { active: 'Active', renewing: 'Renewing', renewed: 'Renewed', cancelled: 'Cancelled' };
const money = (v, cur) => v === null || v === undefined || v === '' ? '' : `${E(cur || '')} ${Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
const dueLeft = c => c.days_left === null || c.days_left === undefined ? '<span class="text-secondary">no end date</span>'
  : +c.days_left < 0 ? `<span class="pill p-bad">ENDED</span> <span class="small">${E(String(c.end_date).slice(0, 10))}</span>`
  : `<span class="pill ${+c.days_left <= 90 ? 'p-warn' : 'p-ok'}">${+c.days_left <= 90 ? 'ENDS IN ' + c.days_left + ' D' : 'ACTIVE'}</span> <span class="small">${E(String(c.end_date).slice(0, 10))}</span>`;

function supplierForm(s) {
  formPage({ title: s ? 'Edit supplier' : 'New supplier', icon: 'fa-truck', sub: 'Suppliers & Contracts', back: formBack('#procurement'), backLabel: 'Back to Suppliers & Contracts', values: s || {},
    fields: [{ name: 'name', label: 'Name', required: true, maxlength: 150 }, { name: 'contact_name', label: 'Contact', col: 6, maxlength: 150 }, { name: 'contact_email', label: 'Contact email', type: 'email', col: 6, maxlength: 190 },
      { name: 'phone', label: 'Phone', col: 6, maxlength: 60 }, { name: 'account_number', label: 'Our account number', col: 6, maxlength: 100 },
      { name: 'category', label: 'Category', type: 'select', col: 3, options: [['', '(none)']].concat(Object.entries(VENDOR_CATEGORIES)) },
      { name: 'status', label: 'Status', type: 'select', col: 3, options: [['active', 'Active'], ['under_review', 'Under review'], ['inactive', 'Inactive']] },
      { name: 'risk', label: 'Risk', type: 'select', col: 3, options: [['', '(not rated)'], ['low', 'Low'], ['medium', 'Medium'], ['high', 'High']] },
      { name: 'next_review', label: 'Next review', type: 'date', col: 3 },
      { name: 'website', label: 'Website', maxlength: 255, placeholder: 'https://' }, { name: 'notes', label: 'Notes', maxlength: 500 }],
    save: v => api('POST', s ? 'assets/suppliers/' + s.id : 'assets/suppliers', v), done: () => { toast('Supplier saved', 'success'); } });
}
FORMS.supplier = async arg => {
  S.procTab = 'suppliers';
  const sr = await api('GET', 'assets/suppliers'), s = arg ? sr.data.find(x => +x.id === +arg) : null;
  if (arg && !s) { toast('Supplier not found', 'danger'); leaveTo('#procurement'); return; }
  supplierForm(s);
};

function contractForm(c, ctx) {
  const fields = [{ name: 'title', label: 'Title', required: true, maxlength: 150 },
    { name: 'contract_type', label: 'Type', type: 'select', col: 4, options: Object.entries(CONTRACT_TYPES) },
    { name: 'supplier_id', label: 'Supplier', type: 'select', col: 4, options: [['', '(none)']].concat(ctx.suppliers.map(s => [s.id, s.name])) },
    { name: 'contract_number', label: 'Contract number', col: 4, maxlength: 100 },
    { name: 'start_date', label: 'Start', type: 'date', col: 4 }, { name: 'end_date', label: 'End', type: 'date', col: 4 },
    { name: 'renewal_notice_days', label: 'Renewal notice (days)', type: 'number', nullable: true, col: 4 }];
  fields.push({ name: 'renewal_status', label: 'Renewal status', type: 'select', col: 4, options: Object.entries(RENEWAL_STATUS) },
    { name: 'renewal_owner', label: 'Handled by', col: 4, maxlength: 100, help: 'A name or team, not a login.' },
    { name: 'auto_renew', label: 'Renews automatically', type: 'select', col: 4, options: [['0', 'No'], ['1', 'Yes']] });
  fields.push({ name: 'lease_end_action', label: 'At the end of a lease', type: 'select', col: ctx.money ? 6 : 12, options: [['', '(not decided)'], ['return', 'Return the devices'], ['buy', 'Buy them out'], ['extend', 'Extend the lease']], help: 'Only used when the type is Lease.' });
  if (ctx.money) fields.push({ name: 'buyout_cost', label: `Buy-out cost (${ctx.currency})`, type: 'number', nullable: true, col: 6 });
  if (ctx.money) fields.push({ name: 'cost', label: `Cost (${ctx.currency})`, type: 'number', nullable: true, col: 6 });
  fields.push({ name: 'document_url', label: 'Contract document link', col: ctx.money ? 6 : 12, maxlength: 500, placeholder: 'https://', help: 'A link to where the signed contract is kept. Files are not stored here.' }, { name: 'notes', label: 'Notes', maxlength: 500 });
  formPage({ title: c ? 'Edit contract' : 'New contract', icon: 'fa-file-contract', sub: 'Suppliers & Contracts', back: formBack('#procurement'), backLabel: 'Back to Suppliers & Contracts', values: c || { contract_type: 'support', renewal_status: 'active', auto_renew: '0' }, fields,
    save: v => api('POST', c ? 'assets/contracts/' + c.id : 'assets/contracts', v),
    done: () => { toast('Contract saved', 'success'); } });
}
FORMS.contract = async arg => {
  S.procTab = 'contracts';
  const [cr, sr] = await Promise.all([api('GET', 'assets/contracts'), api('GET', 'assets/suppliers')]), c = arg ? cr.data.find(x => +x.id === +arg) : null;
  if (arg && !c) { toast('Contract not found', 'danger'); leaveTo('#procurement'); return; }
  contractForm(c, { suppliers: sr.data, money: cr.money, currency: cr.currency });
};

/** Choose which assets a contract covers: a page of its own (#f/contractassets/{id}) with the same unsaved-change guard as the forms. */
FORMS.contractassets = async arg => {
  S.procTab = 'contracts';
  const [cr, a] = await Promise.all([api('GET', 'assets/contracts'), api('GET', 'assets')]), c = cr.data.find(x => +x.id === +arg);
  if (!c) { toast('Contract not found', 'danger'); leaveTo('#procurement'); return; }
  const back = formBack('#procurement'), start = new Set((c.assets || []).map(x => +x.id)), have = new Set(start);
  const list = a.assets.filter(x => x.state !== 'ignored').sort((x, y) => x.hostname.localeCompare(y.hostname));
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Suppliers &amp; Contracts</a>${pageHead(`<i class="fa-solid fa-link me-2 text-info"></i>Assets covered by ${E(c.title)}`, 'Suppliers & Contracts')}
    <div class="card p-3 mb-3"><input class="form-control form-control-sm mb-2" id="caQ" placeholder="Filter ${list.length} asset(s)"><div id="caList"></div><div class="small text-secondary mt-2" id="caN"></div></div>
    <div class="form-bar d-flex gap-2 justify-content-end"><button class="btn btn-sm btn-outline-secondary" id="caCancel" type="button">Cancel</button><button class="btn btn-sm btn-info" id="caOk" type="button"><i class="fa-solid fa-floppy-disk"></i> Save</button></div>`;
  S.formHash = location.hash; S.dirty = null;
  const changed = () => have.size !== start.size || [...have].some(x => !start.has(x));
  const draw = () => {
    const q = $('#caQ').value.toLowerCase();
    $('#caList').innerHTML = list.filter(x => !q || (x.hostname + ' ' + (x.asset_tag || '') + ' ' + (x.serial_number || '')).toLowerCase().includes(q)).slice(0, 300)
      .map(x => `<div class="form-check"><input class="form-check-input" type="checkbox" id="ca${x.id}" data-id="${x.id}" ${have.has(+x.id) ? 'checked' : ''}><label class="form-check-label small" for="ca${x.id}">${E(x.hostname)} <span class="text-secondary">${E(x.asset_tag || '')} ${E(x.serial_number || '')}</span></label></div>`).join('') || '<div class="text-secondary small">No assets match.</div>';
    $('#caList').querySelectorAll('input').forEach(i => i.onchange = () => { i.checked ? have.add(+i.dataset.id) : have.delete(+i.dataset.id); S.dirty = changed() ? { page: true } : null; $('#caN').textContent = have.size + ' selected'; });
    $('#caN').textContent = have.size + ' selected';
  };
  $('#caQ').oninput = draw; draw();
  $('#caCancel').onclick = () => leaveTo(back);
  $('#caOk').onclick = async () => { if (await act(() => api('POST', `assets/contracts/${c.id}/assets`, { asset_ids: [...have] }))) { S.dirty = null; toast('Covered assets saved', 'success'); leaveTo(back); } };
};
async function procurementView() {
  const [cr, sr] = await Promise.all([api('GET', 'assets/contracts'), api('GET', 'assets/suppliers')]);
  if (S.procTab === 'renewals') return renewalsView();
  const tab = S.procTab || 'contracts', w = can('assets.write'), ctx = { suppliers: sr.data, money: cr.money, currency: cr.currency };
  const tb = (k, l, n) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-ptab="${k}" type="button">${l} <span class="pill p-mute">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('Suppliers &amp; Contracts', 'Who you buy from and the warranty, support, maintenance, lease and licence contracts that cover your assets.',
    w ? `<button class="btn btn-sm btn-info" id="pNew"><i class="fa-solid fa-plus"></i> ${tab === 'contracts' ? 'New contract' : 'New supplier'}</button>` : '') +
    `<ul class="nav nav-tabs mb-3">${tb('contracts', 'Contracts', cr.data.length)}${tb('renewals', 'Renewals', cr.data.filter(c => c.renewal_status !== 'cancelled' && c.days_left !== null && +c.days_left <= 90).length)}${tb('suppliers', 'Vendors', sr.data.length)}</ul><div class="card"><div id="pGrid"></div></div>`;
  document.querySelectorAll('[data-ptab]').forEach(b => b.onclick = () => { S.procTab = b.dataset.ptab; procurementView(); });
  const reload = () => procurementView();
  if (w) $('#pNew').onclick = () => openForm(tab === 'contracts' ? 'contract' : 'supplier');
  if (tab === 'contracts') {
    const cols = [{ key: 'title', label: 'Contract', filter: 'text', render: c => `<span class="fw-semibold text-white">${E(c.title)}</span><div class="small text-secondary">${E(c.contract_number || '')}</div>` },
      { key: 'contract_type', label: 'Type', filter: 'select', text: c => CONTRACT_TYPES[c.contract_type], render: c => E(CONTRACT_TYPES[c.contract_type]) },
      { key: 'supplier_name', label: 'Supplier', filter: 'select', text: c => c.supplier_name || 'none', render: c => E(c.supplier_name || '') || '<span class="text-secondary">-</span>' },
      { key: 'days_left', label: 'Ends', nowrap: true, num: true, render: dueLeft },
      { key: 'renewal_status', label: 'Renewal', filter: 'select', text: c => RENEWAL_STATUS[c.renewal_status], render: c => E(RENEWAL_STATUS[c.renewal_status]) + (+c.auto_renew ? ' <span class="pill p-mute">AUTO</span>' : '') },
      { key: 'asset_count', label: 'Assets', num: true, render: c => fmtN(c.asset_count) }];
    if (cr.money) cols.push({ key: 'cost', label: 'Cost', num: true, render: c => money(c.cost, cr.currency) || '<span class="text-secondary">-</span>' });
    cols.push({ key: 'document_url', label: 'Document', render: c => c.document_url ? `<a href="${E(c.document_url)}" target="_blank" rel="noopener noreferrer">Open</a>` : '' });
    new DataGrid({ el: '#pGrid', id: 'contracts', rows: cr.data, rowKey: 'id', exportName: 'contracts', sort: { key: 'days_left', dir: 'asc' }, columns: cols, empty: 'No contracts yet.',
      actions: c => w ? [{ inline: true, key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'renew', label: 'Renew', icon: 'fa-rotate' }, { key: 'assets', label: 'Covered assets', icon: 'fa-link' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [],
      onAction: async (k, c) => {
        if (k === 'edit') openForm('contract', c.id); else if (k === 'renew') renewContract(c, procurementView); else if (k === 'assets') openForm('contractassets', c.id);
        else if (await confirmModal({ title: 'Delete contract', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(c.title)}</b>? The assets it covered are not affected.</p>` })) { if (await act(() => api('DELETE', 'assets/contracts/' + c.id))) { toast('Contract deleted', 'success'); reload(); } }
      } });
  } else {
    new DataGrid({ el: '#pGrid', id: 'suppliers', rows: sr.data, rowKey: 'id', exportName: 'suppliers', sort: { key: 'name', dir: 'asc' }, empty: 'No suppliers yet.',
      columns: [{ key: 'name', label: 'Supplier', filter: 'text', render: s => `<span class="fw-semibold text-white">${E(s.name)}</span>` },
        { key: 'contact_name', label: 'Contact', render: s => E(s.contact_name || '') + (s.contact_email ? `<div class="small text-secondary">${E(s.contact_email)}</div>` : '') },
        { key: 'phone', label: 'Phone', render: s => E(s.phone || '') }, { key: 'account_number', label: 'Account', render: s => E(s.account_number || '') },
        { key: 'website', label: 'Website', render: s => s.website ? `<a href="${E(s.website)}" target="_blank" rel="noopener noreferrer">${E(s.website)}</a>` : '' },
        { key: 'category', label: 'Category', filter: 'select', text: s => VENDOR_CATEGORIES[s.category] || 'none', render: s => E(VENDOR_CATEGORIES[s.category] || '') || '<span class="text-secondary">-</span>' },
        { key: 'status', label: 'Status', filter: 'select', text: s => ({ active: 'Active', under_review: 'Under review', inactive: 'Inactive' })[s.status], render: s => s.status === 'active' ? '<span class="pill p-ok">ACTIVE</span>' : s.status === 'under_review' ? '<span class="pill p-warn">UNDER REVIEW</span>' : '<span class="pill p-mute">INACTIVE</span>' },
        { key: 'risk', label: 'Risk', filter: 'select', text: s => s.risk || 'not rated', render: s => s.risk ? `<span class="pill ${s.risk === 'high' ? 'p-bad' : s.risk === 'medium' ? 'p-warn' : 'p-ok'}">${s.risk.toUpperCase()}</span>` : '<span class="text-secondary">-</span>' },
        { key: 'review_days', label: 'Next review', nowrap: true, num: true, render: s => s.next_review ? `${E(String(s.next_review).slice(0, 10))} ${+s.review_days < 0 ? '<span class="pill p-bad">OVERDUE</span>' : +s.review_days <= 30 ? '<span class="pill p-warn">DUE SOON</span>' : ''}` : '<span class="text-secondary">-</span>' },
        { key: 'next_contract_end', label: 'Next contract ends', nowrap: true, render: s => s.next_contract_end ? E(String(s.next_contract_end).slice(0, 10)) : '<span class="text-secondary">-</span>' },
        { key: 'asset_count', label: 'Assets', num: true, render: s => fmtN(s.asset_count) }, { key: 'contract_count', label: 'Contracts', num: true, render: s => fmtN(s.contract_count) }],
      actions: s => w ? [{ inline: true, key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [],
      onAction: async (k, s) => {
        if (k === 'edit') openForm('supplier', s.id);
        else if (await confirmModal({ title: 'Delete vendor', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(s.name)}</b>? Assets and contracts keep their details but lose the supplier link.</p>` })) { if (await act(() => api('DELETE', 'assets/suppliers/' + s.id))) { toast('Supplier deleted', 'success'); reload(); } }
      } });
  }
}
TABS.procurement = procurementView;

/** "Contracts & financial" tab of the device window. */
async function assetFinanceTab(body, asset, onChange) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  const fin = can('assets.financial.read'), w = can('assets.write');
  try {
    const [cr, f, sr] = await Promise.all([api('GET', 'assets/contracts?asset_id=' + asset.id), fin ? api('GET', `assets/${asset.id}/financial`) : null, fin ? api('GET', 'assets/suppliers') : null]);
    const d = f && f.data, dep = d && d.depreciation, cur = d ? d.currency : cr.currency;
    const dv = (k, v) => `<tr><th class="text-secondary fw-normal" style="width:42%">${k}</th><td>${v === null || v === undefined || v === '' ? '<span class="text-secondary">-</span>' : v}</td></tr>`;
    const sup = d && sr.data.find(x => +x.id === +d.supplier_id);
    body.innerHTML = `<div class="row g-3"><div class="col-lg-6"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Financial</div>
      ${fin ? `<table class="table table-sm mb-2"><tbody>${dv('Supplier', E(sup ? sup.name : ''))}${dv('Purchase cost', money(d.cost, cur))}${dv('Salvage value', money(d.salvage_value, cur))}${dv('Depreciation', d.depreciation_method === 'none' ? 'None' : 'Straight-line')}
        ${dv('Accumulated depreciation', money(dep.accumulated, cur))}${dv('Book value today', dep.book_value === null ? '' : `<b>${money(dep.book_value, cur)}</b>` + (dep.fully_depreciated ? ' <span class="pill p-mute">FULLY DEPRECIATED</span>' : ''))}
        ${dv('PO number', E(d.po_number))}${dv('Invoice number', E(d.invoice_number))}${dv('GL code', E(d.gl_code))}</tbody></table>
        <div class="small text-secondary mb-2">Book value is calculated from cost, salvage value, in-service (or purchase) date and useful life. It is never stored.</div>
        ${w ? '<button class="btn btn-sm btn-outline-info" id="finEdit"><i class="fa-solid fa-pen"></i> Edit financial details</button>' : ''}`
        : '<div class="text-secondary small p-2">Financial details are only shown to roles with the financial permission.</div>'}</div>
      <div class="col-lg-6"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Contracts covering this asset</div>
      ${cr.data.length ? `<table class="table table-sm"><thead><tr><th>Contract</th><th>Type</th><th>Ends</th></tr></thead><tbody>${cr.data.map(c => `<tr><td>${E(c.title)}<div class="small text-secondary">${E(c.supplier_name || '')}</div></td><td>${E(CONTRACT_TYPES[c.contract_type])}</td><td>${dueLeft(c)}</td></tr>`).join('')}</tbody></table>`
        : '<div class="text-secondary small p-2">No contract covers this asset.</div>'}
      <a href="#procurement" class="small">Manage suppliers and contracts</a></div></div>`;
    const b = body.querySelector('#finEdit');
    if (b) b.onclick = () => openForm('financial', asset.id);
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}

/** Financial details of one asset: a form page (#f/financial/{asset id}) that returns to the record's Contracts & financial tab. */
FORMS.financial = async arg => {
  const id = +arg, [f, sr] = await Promise.all([api('GET', `assets/${id}/financial`), api('GET', 'assets/suppliers')]), d = f.data, cur = d.currency;
  return formPage({ title: 'Financial details', icon: 'fa-coins', sub: 'Asset record', back: '#asset/' + id + '/finance', backLabel: 'Back to the asset', values: d,
    fields: [{ name: 'supplier_id', label: 'Supplier', type: 'select', col: 6, options: [['', '(none)']].concat(sr.data.map(s => [s.id, s.name])) },
      { name: 'depreciation_method', label: 'Depreciation', type: 'select', col: 6, options: [['straight_line', 'Straight-line'], ['none', 'None']] },
      { name: 'cost', label: `Purchase cost (${cur})`, type: 'number', nullable: true, col: 6 }, { name: 'salvage_value', label: `Salvage value (${cur})`, type: 'number', nullable: true, col: 6 },
      { name: 'po_number', label: 'PO number', col: 4, maxlength: 100 }, { name: 'invoice_number', label: 'Invoice number', col: 4, maxlength: 100 }, { name: 'gl_code', label: 'GL code', col: 4, maxlength: 60 }],
    note: 'Useful life and the in-service / purchase dates are on the asset\'s Edit details form.',
    save: v => api('POST', `assets/${id}/financial`, v), done: () => { toast('Financial details saved', 'success'); } });
};

/** Renew: asks for the new end date (and cost, for roles that may see money), then the server closes the renewal and reminders start over. */
async function renewContract(c, after) {
  const money = can('assets.financial.read');
  const next = c.end_date ? new Date(new Date(String(c.end_date).slice(0, 10) + 'T00:00:00Z').getTime() + 365 * 864e5).toISOString().slice(0, 10) : '';
  const ok = await confirmModal({ title: 'Renew contract', icon: 'fa-rotate', button: 'Renew', body: `<p class="small">Set the new end date for <b>${E(c.title)}</b>. Its renewal status goes back to Active and reminders start again for the new date.</p>
    <label class="form-label small">New end date</label><input type="date" id="rnEnd" class="form-control form-control-sm mb-2" value="${E(next)}">
    ${money ? '<label class="form-label small">New cost (optional)</label><input type="number" min="0" step="0.01" id="rnCost" class="form-control form-control-sm">' : ''}` });
  if (!ok) return;
  const body = { end_date: $('#rnEnd').value }; if (money && $('#rnCost') && $('#rnCost').value !== '') body.cost = $('#rnCost').value;
  if (await act(() => api('POST', `assets/contracts/${c.id}/renew`, body))) { toast('Contract renewed', 'success'); after(); }
}

/** Renewal calendar: tiles by urgency, then the contracts grouped by the month they end, with the notice date of each. */
async function renewalsView() {
  const [d, sr] = await Promise.all([api('GET', 'assets/renewals?days=' + (S.renDays || 365)), api('GET', 'assets/suppliers')]), s = d.summary, w = can('assets.write');
  const tile = (label, n, cls) => `<div class="col-6 col-md-3 col-xl"><div class="card p-3"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : ''}">${fmtN(n)}</div></div></div>`;
  const stagePill = r => r.stage === 'ended' ? `<span class="pill p-bad">ENDED ${-r.days_left} D AGO</span>` : r.stage === 'notice' ? `<span class="pill p-bad">NOTICE DUE</span> <span class="small">${r.days_left} d left</span>` : r.days_left <= 30 ? `<span class="pill p-bad">${r.days_left} D LEFT</span>` : r.days_left <= 90 ? `<span class="pill p-warn">${r.days_left} D LEFT</span>` : `<span class="pill p-info">${r.days_left} D LEFT</span>`;
  const months = {}; d.data.forEach(r => (months[String(r.end_date).slice(0, 7)] ||= []).push(r));
  const label = k => new Date(k + '-01T00:00:00Z').toLocaleDateString(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' });
  $('#view').innerHTML = pageHead('Suppliers &amp; Contracts', 'Contracts that end, or need a renewal notice, in the coming months. Reminders go to your SIEM or webhooks with the daily job <code>tools/contract-alerts.php</code> (event type contract.renewal).') +
    `<ul class="nav nav-tabs mb-3">${[['contracts', 'Contracts'], ['renewals', 'Renewals'], ['suppliers', 'Vendors']].map(([k, l]) => `<li class="nav-item"><button class="nav-link ${k === 'renewals' ? 'active' : ''}" data-ptab="${k}" type="button">${l}</button></li>`).join('')}</ul>
    <div class="row g-2 mb-3">${tile('Ended, not renewed', s.ended, 'text-danger')}${tile('Notice date reached', s.notice, 'text-danger')}${tile('Ending in 30 days', s.d30, 'text-warning')}${tile('Ending in 31-90 days', s.d90, 'text-info')}${tile('Vendor reviews due (30 d)', s.review_due, 'text-warning')}</div>
    <div class="d-flex gap-2 align-items-center mb-2"><label class="small text-secondary">Look ahead</label><select id="renDays" class="form-select form-select-sm w-auto">${[90, 180, 365, 730].map(n => `<option value="${n}" ${n === d.days ? 'selected' : ''}>${n} days</option>`).join('')}</select></div>
    ${Object.keys(months).length ? Object.keys(months).sort().map(k => `<div class="card mb-2"><div class="card-header small fw-semibold">${E(label(k))} <span class="pill p-mute">${months[k].length}</span></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Contract</th><th>Vendor</th><th>Ends</th><th>Notice by</th><th>Status</th><th>Handled by</th><th></th></tr></thead><tbody>
      ${months[k].map(r => `<tr><td><span class="fw-semibold text-white">${E(r.title)}</span><div class="small text-secondary">${E(CONTRACT_TYPES[r.contract_type] || '')} ${E(r.contract_number || '')}</div></td><td>${E(r.supplier_name || '') || '-'}</td><td class="text-nowrap">${E(String(r.end_date).slice(0, 10))}</td><td class="text-nowrap">${r.notice_date ? E(r.notice_date) : '<span class="text-secondary">-</span>'}</td>
        <td>${stagePill(r)} ${+r.auto_renew ? '<span class="pill p-mute">AUTO</span>' : ''} ${r.renewal_status === 'renewing' ? '<span class="pill p-info">RENEWING</span>' : ''}</td><td>${E(r.renewal_owner || '') || '-'}</td>
        <td class="text-nowrap">${w ? `<button class="btn btn-sm btn-outline-info" data-rn="${r.id}">Renew</button> <button class="btn btn-sm btn-outline-secondary" data-ri="${r.id}" data-st="${r.renewal_status === 'renewing' ? 'active' : 'renewing'}">${r.renewal_status === 'renewing' ? 'Not yet' : 'Mark renewing'}</button> <button class="btn btn-sm btn-outline-danger" data-rc="${r.id}">Not renewing</button>` : ''}</td></tr>`).join('')}</tbody></table></div></div>`).join('')
      : '<div class="card p-3 text-secondary">No contracts end in this period. Contracts without an end date are not shown.</div>'}`;
  document.querySelectorAll('[data-ptab]').forEach(b => b.onclick = () => { S.procTab = b.dataset.ptab; procurementView(); });
  $('#renDays').onchange = e => { S.renDays = +e.target.value; renewalsView(); };
  const find = id => d.data.find(x => +x.id === +id);
  document.querySelectorAll('[data-rn]').forEach(b => b.onclick = () => renewContract(find(b.dataset.rn), renewalsView));
  document.querySelectorAll('[data-ri]').forEach(b => b.onclick = async () => { if (await act(() => api('POST', `assets/contracts/${b.dataset.ri}/status`, { renewal_status: b.dataset.st }))) renewalsView(); });
  document.querySelectorAll('[data-rc]').forEach(b => b.onclick = async () => {
    const c = find(b.dataset.rc);
    if (await confirmModal({ title: 'Not renewing', icon: 'fa-ban', danger: true, button: 'Mark as cancelled', body: `<p class="small mb-0">Mark <b>${E(c.title)}</b> as cancelled? It leaves the renewal calendar and stops sending reminders. You can set it back on its edit page.</p>` }) && await act(() => api('POST', `assets/contracts/${c.id}/status`, { renewal_status: 'cancelled' }))) renewalsView();
  });
}
