'use strict';
/* Stock & Audit: minimum stock levels, leases coming to an end, physical audits (stocktakes) and disposal records.
   Money (buy-out cost, sale proceeds) is only sent by the server to roles holding assets.financial.read. Uses helpers from ui.js / grid.js and money() from procurement.js. */

const END_ACTION = { return: 'Return', buy: 'Buy out', extend: 'Extend' };
const AUDIT_PILL = { pending: 'p-mute', found: 'p-ok', missing: 'p-bad', moved: 'p-warn' };

FORMS.audit = async () => {
  S.hwTab = 'audits';
  const a = await api('GET', 'hardware/audits');
  formPage({ title: 'Start an audit', icon: 'fa-clipboard-check', sub: 'Stock & Audit', back: formBack('#hardware'), backLabel: 'Back to Stock & Audit', values: {},
    fields: [{ name: 'name', label: 'Name', required: true, maxlength: 150, placeholder: 'e.g. Head office stocktake, Q1' },
      { name: 'location', label: 'Location', type: 'select', col: 6, options: [['', '(all locations)']].concat(a.locations.map(x => [x, x])) }, { name: 'department', label: 'Department', type: 'select', col: 6, options: [['', '(all departments)']].concat(a.departments.map(x => [x, x])) }],
    note: 'The audit takes a snapshot of the managed assets in scope (not disposed or retired), up to 5000. Assets themselves are never changed by an audit.',
    save: v => api('POST', 'hardware/audits', v), done: r => { toast(`Audit started with ${r.items} asset(s)`, 'success'); return '#f/auditview/' + r.id; } });
};

FORMS.disposal = async arg => {
  S.hwTab = 'disposals';
  const d = await api('GET', 'hardware/disposals'), r = d.data.find(x => +x.asset_id === +arg);
  if (!r) { toast('That asset is not disposed', 'warning'); leaveTo('#hardware'); return; }
  const f = [{ name: 'method', label: 'Method', type: 'select', col: 4, options: Object.entries(d.methods) }, { name: 'disposed_on', label: 'Disposed on', type: 'date', col: 4 },
    { name: 'data_wiped', label: 'Data wiped', type: 'select', col: 4, options: [['1', 'Yes'], ['0', 'No']], help: 'Required before a device is sold.' }];
  if (d.money) f.push({ name: 'proceeds', label: `Sale proceeds (${d.currency})`, type: 'number', nullable: true, col: 6 });
  f.push({ name: 'certificate_ref', label: 'Certificate / receipt reference', col: d.money ? 6 : 12, maxlength: 100 }, { name: 'note', label: 'Note', maxlength: 300 });
  formPage({ title: `Disposal record: ${r.hostname}`, icon: 'fa-recycle', sub: 'Stock & Audit', back: formBack('#hardware'), backLabel: 'Back to Stock & Audit', fields: f,
    values: { method: r.method || 'recycle', disposed_on: r.disposed_on ? String(r.disposed_on).slice(0, 10) : new Date().toISOString().slice(0, 10), data_wiped: String(+r.data_wiped || 0), proceeds: r.proceeds, certificate_ref: r.certificate_ref, note: r.note },
    save: v => api('POST', 'hardware/disposals', { ...v, asset_id: +arg }), done: () => { toast('Disposal recorded', 'success'); } });
};

/** One audit: counts, the items, and bulk Found / Missing / Found elsewhere while it is open. */
FORMS.auditview = async arg => {
  S.hwTab = 'audits';
  const d = await api('GET', 'hardware/audits/' + arg), au = d.audit, open = au.status === 'open', w = can('assets.write'), back = formBack('#hardware');
  const c = d.counts, pill = (k, n, l) => `<span class="pill ${AUDIT_PILL[k]} me-1">${fmtN(n)} ${l}</span>`;
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Stock &amp; Audit</a>
    ${pageHead(`${E(au.name)} <span class="pill ${open ? 'p-info' : 'p-mute'}">${open ? 'OPEN' : 'CLOSED'}</span>`, `${E(au.scope_location || 'All locations')}, ${E(au.scope_department || 'all departments')}. Started by ${E(au.created_by)}${au.closed_at ? ', closed by ' + E(au.closed_by) : ''}.`,
      open && can('assets.lifecycle') ? '<button class="btn btn-sm btn-info" id="auClose"><i class="fa-solid fa-lock"></i> Close audit</button>' : '')}
    <div class="mb-2">${pill('pending', c.pending, 'not checked')}${pill('found', c.found, 'found')}${pill('moved', c.moved, 'found elsewhere')}${pill('missing', c.missing, 'missing')}</div><div class="card"><div id="auGrid"></div></div>`;
  const mark = (result, rows) => act(async () => {
    let loc = null;
    if (result === 'moved') { if (!await confirmModal({ title: 'Found elsewhere', icon: 'fa-location-dot', button: 'Mark', body: '<label class="form-label small">Where was it found?</label><input id="hwLoc" class="form-control form-control-sm" maxlength="150">' })) return; loc = $('#hwLoc').value.trim(); if (!loc) { toast('Say where it was found', 'warning'); return; } }
    await api('POST', `hardware/audits/${arg}/check`, { item_ids: rows.map(r => r.id), result, found_location: loc }); toast(`${rows.length} marked`, 'success'); FORMS.auditview(arg);
  });
  new DataGrid({ el: '#auGrid', id: 'audit-' + arg, rows: d.items, rowKey: 'id', exportName: 'audit-' + au.id, sort: { key: 'result', dir: 'asc' }, empty: 'No items.',
    columns: [{ key: 'hostname', label: 'Asset', filter: 'text', render: r => `${r.asset_id ? `<a href="#asset/${r.asset_id}">${E(r.hostname)}</a>` : E(r.hostname)} <span class="small text-secondary mono">${E(r.asset_tag || '')}</span>` },
      { key: 'serial_number', label: 'Serial', render: r => E(r.serial_number || '') }, { key: 'expected_location', label: 'Expected place', filter: 'select', text: r => r.expected_location || 'none', render: r => E(r.expected_location || '') || '-' },
      { key: 'result', label: 'Result', filter: 'select', text: r => d.results[r.result], render: r => `<span class="pill ${AUDIT_PILL[r.result]}">${E(d.results[r.result]).toUpperCase()}</span>${r.found_location ? ` <span class="small">${E(r.found_location)}</span>` : ''}` },
      { key: 'checked_by', label: 'Checked by', render: r => E(r.checked_by || '') }],
    bulk: open && w ? [{ label: 'Found', icon: 'fa-check', fn: rs => mark('found', rs) }, { label: 'Found elsewhere', icon: 'fa-location-dot', fn: rs => mark('moved', rs) }, { label: 'Missing', icon: 'fa-circle-question', fn: rs => mark('missing', rs) }, { label: 'Not checked', icon: 'fa-rotate-left', fn: rs => mark('pending', rs) }] : [] });
  if ($('#auClose')) $('#auClose').onclick = async () => {
    const pend = c.pending;
    if (!await confirmModal({ title: 'Close audit', icon: 'fa-lock', danger: pend > 0, button: 'Close audit', body: `<p class="small mb-0">Close <b>${E(au.name)}</b>? ${pend ? `${fmtN(pend)} item(s) have not been checked and will be counted as <b>missing</b>.` : 'Everything has been checked.'} A closed audit cannot be changed. Assets themselves are not changed.</p>` })) return;
    if (await act(() => api('POST', `hardware/audits/${arg}/close`, { unchecked_missing: pend > 0 }))) { toast('Audit closed', 'success'); FORMS.auditview(arg); }
  };
};

async function hardwareView() {
  const tab = S.hwTab || 'stock', w = can('assets.write'), lc = can('assets.lifecycle');
  const [st, lz, au, di, ty] = await Promise.all([api('GET', 'hardware/stock'), api('GET', 'hardware/leases'), api('GET', 'hardware/audits'), api('GET', 'hardware/disposals'), api('GET', 'assets/types')]);
  const tb = (k, l, n, cls) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-ht="${k}" type="button">${l} <span class="pill ${n ? cls : 'p-mute'}">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('Stock &amp; Audit', 'Spare stock against the minimum you set, leases that end soon, physical audits of what is where, and the record of how disposed devices were handled.',
    tab === 'audits' && w ? '<button class="btn btn-sm btn-info" id="hNew"><i class="fa-solid fa-plus"></i> Start an audit</button>' : '') +
    `<ul class="nav nav-tabs mb-3">${tb('stock', 'Stock', st.short, 'p-bad')}${tb('leases', 'Leases', lz.data.length, 'p-info')}${tb('audits', 'Audits', au.data.filter(x => x.status === 'open').length, 'p-warn')}${tb('disposals', 'Disposals', di.undocumented, 'p-bad')}</ul><div class="card"><div id="hGrid"></div></div>`;
  document.querySelectorAll('[data-ht]').forEach(b => b.onclick = () => { S.hwTab = b.dataset.ht; hardwareView(); });
  if ($('#hNew')) $('#hNew').onclick = () => openForm('audit');
  const reload = () => hardwareView();
  if (tab === 'stock') {
    new DataGrid({ el: '#hGrid', id: 'hw-stock', rows: st.data, rowKey: 'label', exportName: 'stock', sort: { key: 'short', dir: 'desc' }, empty: 'No assets in stock and no minimums set.',
      columns: [{ key: 'label', label: 'Type', filter: 'text' }, { key: 'in_stock', label: 'In stock', num: true, render: r => fmtN(r.in_stock) }, { key: 'min_qty', label: 'Minimum', num: true, render: r => r.min_qty === null ? '<span class="text-secondary">-</span>' : fmtN(r.min_qty) },
        { key: 'short', label: 'Status', num: true, render: r => r.short ? `<span class="pill p-bad">${fmtN(r.short)} SHORT</span>` : r.min_qty === null ? '' : '<span class="pill p-ok">OK</span>' }],
      actions: r => w && r.type_key ? [{ inline: true, key: 'min', label: 'Set minimum', icon: 'fa-sliders' }] : [],
      onAction: async (k, r) => {
        if (!await confirmModal({ title: 'Minimum stock', icon: 'fa-sliders', button: 'Save', body: `<label class="form-label small">Minimum in stock for ${E(r.label)} (0 removes it)</label><input id="hwMin" type="number" min="0" class="form-control form-control-sm" value="${r.min_qty === null ? '' : r.min_qty}">` })) return; const v = $('#hwMin').value;
        if (await act(() => api('POST', 'hardware/stock/levels', { type_key: r.type_key, min_qty: v }))) { toast('Minimum saved', 'success'); reload(); }
      } });
    if (w) { const sel = ty.categories.flatMap(c => c.types.map(x => `<option value="${E(x.key)}">${E(c.label)}: ${E(x.label)}</option>`)).join('');
      $('#hGrid').insertAdjacentHTML('afterend', `<div class="card-body border-top d-flex gap-2 align-items-end flex-wrap"><div><label class="form-label small mb-0">Set a minimum for a type</label><select id="hmT" class="form-select form-select-sm">${sel}</select></div><div><label class="form-label small mb-0">Minimum</label><input id="hmN" type="number" min="0" class="form-control form-control-sm" style="width:6rem"></div><button class="btn btn-sm btn-outline-info" id="hmGo">Save</button></div>`);
      $('#hmGo').onclick = async () => { if (await act(() => api('POST', 'hardware/stock/levels', { type_key: $('#hmT').value, min_qty: $('#hmN').value }))) { toast('Minimum saved', 'success'); reload(); } }; }
  } else if (tab === 'leases') {
    const cols = [{ key: 'title', label: 'Lease', filter: 'text', render: r => `<span class="fw-semibold text-white">${E(r.title)}</span><div class="small text-secondary">${E(r.contract_number || '')}</div>` }, { key: 'supplier_name', label: 'Lessor', render: r => E(r.supplier_name || '') || '-' },
      { key: 'days_left', label: 'Ends', nowrap: true, num: true, render: dueLeft }, { key: 'lease_end_action', label: 'At the end', filter: 'select', text: r => END_ACTION[r.lease_end_action] || 'not decided', render: r => r.lease_end_action ? E(END_ACTION[r.lease_end_action]) : '<span class="pill p-warn">NOT DECIDED</span>' },
      { key: 'asset_count', label: 'Devices', num: true, render: r => fmtN(r.asset_count) }];
    if (lz.money) cols.push({ key: 'buyout_cost', label: 'Buy-out', num: true, render: r => money(r.buyout_cost, lz.currency) || '-' });
    new DataGrid({ el: '#hGrid', id: 'hw-leases', rows: lz.data, rowKey: 'id', exportName: 'leases', sort: { key: 'days_left', dir: 'asc' }, columns: cols, empty: 'No lease contracts. Add one under Suppliers & Contracts with the type Lease.',
      actions: r => w ? [{ inline: true, key: 'edit', label: 'Edit', icon: 'fa-pen' }] : [], onAction: (k, r) => openForm('contract', r.id) });
  } else if (tab === 'audits') {
    new DataGrid({ el: '#hGrid', id: 'hw-audits', rows: au.data, rowKey: 'id', exportName: 'audits', sort: { key: 'id', dir: 'desc' }, empty: 'No audits yet.', onRowClick: r => openForm('auditview', r.id),
      columns: [{ key: 'name', label: 'Audit', filter: 'text', render: r => `<span class="fw-semibold text-white">${E(r.name)}</span><div class="small text-secondary">${E(r.scope_location || 'All locations')}, ${E(r.scope_department || 'all departments')}</div>` },
        { key: 'status', label: 'Status', filter: 'select', render: r => r.status === 'open' ? '<span class="pill p-info">OPEN</span>' : '<span class="pill p-mute">CLOSED</span>' }, { key: 'total', label: 'Assets', num: true, render: r => fmtN(r.total) },
        { key: 'pending', label: 'Not checked', num: true, render: r => fmtN(r.pending) }, { key: 'missing', label: 'Missing', num: true, render: r => r.missing ? `<span class="pill p-bad">${fmtN(r.missing)}</span>` : '0' }, { key: 'created_by', label: 'Started by' }],
      actions: r => [{ inline: true, key: 'open', label: 'Open', icon: 'fa-folder-open' }], onAction: (k, r) => openForm('auditview', r.id) });
  } else {
    const cols = [{ key: 'hostname', label: 'Asset', filter: 'text', render: r => `<a href="#asset/${r.asset_id}">${E(r.hostname)}</a> <span class="small text-secondary mono">${E(r.asset_tag || '')}</span>` },
      { key: 'documented', label: 'Record', filter: 'select', text: r => r.documented ? 'Recorded' : 'Missing', render: r => r.documented ? `<span class="pill p-ok">${E(di.methods[r.method]).toUpperCase()}</span> <span class="small">${E(String(r.disposed_on).slice(0, 10))}</span>` : '<span class="pill p-bad">NO RECORD</span>' },
      { key: 'data_wiped', label: 'Data wiped', render: r => !r.documented ? '' : +r.data_wiped ? 'Yes' : '<span class="pill p-warn">NO</span>' }, { key: 'certificate_ref', label: 'Certificate', render: r => E(r.certificate_ref || '') }];
    if (di.money) cols.push({ key: 'proceeds', label: 'Proceeds', num: true, render: r => money(r.proceeds, di.currency) || '' });
    new DataGrid({ el: '#hGrid', id: 'hw-disposals', rows: di.data, rowKey: 'asset_id', exportName: 'disposals', sort: { key: 'documented', dir: 'asc' }, columns: cols, empty: 'No disposed assets. A disposal document (Lifecycle Documents) marks an asset as disposed.',
      actions: r => lc ? [{ inline: true, key: 'rec', label: r.documented ? 'Edit record' : 'Record disposal', icon: 'fa-recycle' }] : [], onAction: (k, r) => openForm('disposal', r.asset_id) });
  }
}
TABS.hardware = hardwareView;
