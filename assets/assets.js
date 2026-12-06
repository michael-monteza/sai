'use strict';
/**
 * Assets & Workstations: one register of every device. A device found by an agent also shows its observed AI activity.
 * Replaces the former Workstations page (same columns, history, event log, mapping and delete actions) and adds triage:
 * Adopt / Ignore / Restore, Link (an agent device that looks like an already recorded asset) and the Review Queue.
 * Depends on helpers from ui.js / app.js / grid.js (DataGrid, formModal, confirmModal, wsHistory, openComputerEvents, deleteCollectors) at call time.
 */
const ASSET_STATE = { managed: ['p-ok', 'MANAGED'], discovered: ['p-warn', 'DISCOVERED'], ignored: ['p-mute', 'IGNORED'] };
const ASSET_SOURCE = { agent: ['p-info', 'AGENT'], network: ['p-vio', 'NETWORK'], imported: ['p-mute', 'IMPORTED'], purchase: ['p-ok', 'PURCHASED'] };
const AGENT_PILL = { authorized: 'p-ok', pending: 'p-warn', suspended: 'p-mute', revoked: 'p-bad' };
const MATCH_BY = { serial: 'serial number', guid: 'machine GUID', mac: 'MAC address', hostname: 'host name' };

/** Sidebar badges: Discovered devices waiting for a decision, and possible duplicates in the Review Queue. */
async function refreshAssetBadges() {
  if (!can('assets.read') || !document.getElementById('bAssetNew')) return;
  try { const s = await api('GET', 'assets/summary'); $('#bAssetNew').textContent = s.discovered || ''; if ($('#bConf')) $('#bConf').textContent = s.conflicts || ''; } catch { /* badges are optional */ }
}

/** Adopt, ignore or restore the selected assets (only those in the right state are changed). */
async function assetBulk(action, rows, then) {
  const r = await act(() => api('POST', 'assets/bulk', { action, ids: rows.map(x => x.id) }));
  if (!r) return;
  const verb = { adopt: 'adopted', ignore: 'ignored', restore: 'restored' }[action];
  toast(r.changed ? `${r.changed} asset${r.changed > 1 ? 's' : ''} ${verb}${r.skipped ? `, ${r.skipped} skipped (not in the right state)` : ''}` : 'Nothing to change: the selected assets are not in the right state', r.changed ? 'success' : 'info');
  refreshAssetBadges(); then();
}

/** Confirm and link a Discovered agent device to the asset it matches. */
async function assetLink(r, then) {
  const p = r.proposal; if (!p) return;
  const ok = await confirmModal({ title: 'Link to existing asset', icon: 'fa-link', button: 'Link them',
    body: `<p class="small"><b>${E(r.hostname)}</b> (found by its agent) and <b>${E(p.hostname)}</b> (already in your register) have the same <b>${MATCH_BY[p.by]}</b>${p.by === 'hostname' ? ', which is a weak match' : ''}.</p>
      <p class="small mb-0">Linking makes them one asset: <b>${E(p.hostname)}</b> keeps its details, gains the agent and the AI activity, and becomes Managed.${p.count > 1 ? ` <span class="text-warning">${p.count} assets matched; this is the first.</span>` : ''}</p>` });
  if (!ok) return;
  if (await act(() => api('POST', `assets/${r.id}/link`, { target_id: p.id }))) { toast('Linked. AI activity now shows on ' + p.hostname, 'success'); refreshAssetBadges(); then(); }
}

/** key -> {label, icon, category label} from the catalog returned by GET assets/types. */
function typeMap(tc) { const m = {}; tc.categories.forEach(c => c.types.forEach(t => { m[t.key] = { label: t.label, icon: t.icon, cat: c.label }; })); return m; }
/** Icon + label for an asset's type; unclassified assets show their old free text with a hint. */
function typeChip(TY, r) {
  const t = TY[r.type_key];
  return t ? `<i class="fa-solid ${E(t.icon)} me-1 text-info"></i>${E(t.label)}${r.type_source === 'guess' ? ` <span class="small text-secondary" title="Detected by rule: ${E(r.type_rule || '')}. Choose a type to lock it.">(guess)</span>` : ''}` : `<i class="fa-solid fa-circle-question me-1 text-warning"></i>${r.asset_type ? E(r.asset_type) + ' <span class="small text-secondary">(unclassified)</span>' : '<span class="text-secondary">Unclassified</span>'}`;
}
function bulkSetType(rs, tc, after) {
  const m = openPanel(`Set type for ${rs.length} asset${rs.length > 1 ? 's' : ''}`, `<select id="bsType" class="form-select form-select-sm">${tc.categories.map(c => `<optgroup label="${E(c.label)}">${c.types.map(t => `<option value="${E(t.key)}">${E(t.label)}</option>`).join('')}</optgroup>`).join('')}</select>`, '<button class="btn btn-info btn-sm" id="bsGo">Apply</button>');
  $('#bsGo', m.el).onclick = () => act(async () => { await api('POST', 'assets/bulk', { action: 'set_type', ids: rs.map(r => r.id), type_key: $('#bsType', m.el).value }); m.close(); toast(`${rs.length} updated`, 'success'); after(); });
}

async function assetsView() {
  const [d, tc] = await Promise.all([api('GET', 'assets?state=all'), api('GET', 'assets/types')]), TY = typeMap(tc), cat = S.assetCat || '';
  const pre = takePreset('assets'); if (pre === 'discovered') S.assetTab = 'discovered'; else if (pre === 'notscanned' || pre === 'silent' || pre === 'warranty' || pre === 'deviation') S.assetTab = pre === 'deviation' ? 'all' : 'managed';
  const tab = S.assetTab || 'all', sum = d.summary, w = can('assets.write'), dlt = can('collectors.delete'), cw = can('collectors.write');
  const inTab = r => tab === 'all' ? r.state !== 'ignored' : r.state === tab, catN = f => d.assets.filter(r => inTab(r) && f(r)).length;
  const rows = d.assets.filter(r => inTab(r) && (!cat || (cat === '_none' ? !r.type_key : r.category === cat)));
  const catChip = (k, label, icon, n) => `<button class="btn btn-sm ${cat === k ? 'btn-info' : 'btn-outline-secondary'} me-1 mb-1" data-acat="${k}" type="button"><i class="fa-solid ${icon} me-1"></i>${E(label)} <b>${fmtN(n)}</b></button>`;
  const catBar = `<div class="mb-2">${catChip('', 'All types', 'fa-layer-group', catN(() => true))}${tc.categories.map(c => [c, catN(r => r.category === c.key)]).filter(([, n]) => n > 0).map(([c, n]) => catChip(c.key, c.label, c.icon, n)).join('')}${catN(r => !r.type_key) ? catChip('_none', 'Unclassified', 'fa-circle-question', catN(r => !r.type_key)) : ''}</div>`;
  const tabBtn = (k, label, n) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-atab="${k}" type="button">${label} <span class="pill ${k === 'discovered' && n ? 'p-warn' : 'p-mute'}">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('Assets &amp; Workstations',
    'Every device in one list. Managed is your official register; Discovered devices are waiting for you to adopt, link or ignore them. Devices with an agent also show their observed AI activity (last 30 days). No Windows usernames are collected.') + DISCLAIMER + `
    <div class="disclaimer mb-3"><b>Rule:</b> AI use is only observed on devices with an approved agent. A device without one shows no activity because it is <b>not scanned</b>, not because it is clean.</div>
    ${sum.deviations ? `<div class="alert alert-danger small py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i><b>${fmtN(sum.deviations)} device${sum.deviations > 1 ? 's' : ''} deviate from the managed state</b> (memory, storage, OS or licensed software differs from what was authorised). <a href="#assets" data-preset="assets:deviation">Show them</a></div>` : ''}<ul class="nav nav-tabs mb-3">${tabBtn('all', 'All', sum.managed + sum.discovered)}${tabBtn('managed', 'Managed', sum.managed)}${tabBtn('discovered', 'Discovered', sum.discovered)}${sum.ignored ? tabBtn('ignored', 'Ignored', sum.ignored) : ''}</ul>
    ${catBar}<div class="card"><div id="assetGrid"></div></div>`;
  document.querySelectorAll('[data-acat]').forEach(b => b.onclick = () => { S.assetCat = b.dataset.acat; assetsView(); });
  document.querySelectorAll('[data-atab]').forEach(b => b.onclick = () => { S.assetTab = b.dataset.atab; assetsView(); });
  const reload = () => assetsView();

  const edit = r => { location.hash = '#asset/' + r.id + '/edit'; };

  const withAgent = rs => rs.filter(r => r.collector_id);
  const cols = [
    { key: 'hostname', label: 'Asset', filter: 'text', render: r => `<span class="fw-semibold text-white">${E(r.hostname)}</span><div class="small text-secondary">${typeChip(TY, r)}${r.serial_number ? ' &middot; <span class="mono">' + E(r.serial_number) + '</span>' : ''}</div>${r.proposal ? `<div class="small"><span class="pill p-warn">POSSIBLE MATCH</span> <span class="text-secondary">${E(r.proposal.hostname)}</span></div>` : ''}` },
    { key: 'type_key', label: 'Type', filter: 'select', text: r => (TY[r.type_key] || {}).label || 'Unclassified', render: r => typeChip(TY, r) },
    { key: 'asset_tag', label: 'Tag', filter: 'text', nowrap: true, render: r => r.asset_tag ? `<span class="mono">${E(r.asset_tag)}</span>` : '<span class="text-secondary" title="Tags are assigned when a device becomes Managed">-</span>' },
    { key: 'department', label: 'Department', filter: 'select', text: r => r.department || 'Unmapped', render: r => E(r.department) || '<span class="text-secondary">unmapped</span>' },
    { key: 'lifecycle_status', label: 'Lifecycle', filter: 'select', text: r => (LC_STATUS[r.lifecycle_status] || [0, r.lifecycle_status])[1], render: r => lcPill(r.lifecycle_status) },
    { key: 'deviations', label: 'Managed state', filter: 'select', text: r => +r.deviations > 0 ? 'Deviation' : r.state === 'managed' ? 'OK' : '', render: r => +r.deviations > 0 ? deviationPill(r.deviations) : '<span class="text-secondary">&ndash;</span>' },
    { key: 'state', label: 'State', filter: 'select', render: r => `<span class="pill ${ASSET_STATE[r.state][0]}">${ASSET_STATE[r.state][1]}</span>` },
    { key: 'source', label: 'Found by', filter: 'select', render: r => `<span class="pill ${ASSET_SOURCE[r.source][0]}">${ASSET_SOURCE[r.source][1]}</span>` },
    { key: 'collector_status', label: 'Agent', filter: 'select', text: r => r.collector_status || 'no agent', render: r => r.collector_id ? `<span class="pill ${AGENT_PILL[r.collector_status] || 'p-mute'}">${E(r.collector_status).toUpperCase()}</span>` : '<span class="pill p-mute">NO AGENT</span>' }];
  if (d.pii) cols.push({ key: 'employee_name', label: 'Employee', text: r => [r.employee_name, r.employee_email].filter(Boolean).join(' '), render: r => r.employee_name || r.employee_email ? `${E(r.employee_name || '')}<div class="small text-secondary">${E(r.employee_email || '')}</div>` : '<span class="text-secondary">-</span>' });
  const notScanned = r => !r.collector_id || r.collector_status !== 'authorized';
  const num = (key, label) => ({ key, label, num: true, render: r => notScanned(r) && !+r[key] ? `<span class="text-secondary" title="${r.collector_id ? 'Agent not authorized yet' : 'No agent, so AI use here is not observed'}">-</span>` : fmtN(r[key]) });
  cols.push(num('services_30d', 'AI services'), num('events_30d', 'Events'), num('shadow_events_30d', 'Shadow events'), num('active_days_30d', 'Active days'),
    { key: 'last_event', label: 'Last event', nowrap: true, render: r => r.collector_id ? `<span class="small">${fmtDT(r.last_event)}</span>` : '<span class="text-secondary">-</span>' });

  const aPre = { notscanned: ['managed devices with no approved agent (AI use not observed)', r => r.state === 'managed' && notScanned(r)],
    warranty: ['managed devices with warranty ended or ending within 90 days', r => r.state === 'managed' && !!r.warranty_expiry && Date.parse(String(r.warranty_expiry).slice(0, 10)) < Date.now() + 90 * 864e5],
    silent: ['agents silent for 7 days or more', r => r.state === 'managed' && r.collector_status === 'authorized' && (!r.collector_last_seen || Date.parse(r.collector_last_seen.replace(' ', 'T') + 'Z') < Date.now() - 7 * 864e5)],
    deviation: ['devices that deviate from their managed state', r => +r.deviations > 0] }[pre];
  new DataGrid({ el: '#assetGrid', id: 'assets', rows, rowKey: 'id', preset: aPre ? { label: aPre[0], fn: aPre[1] } : null, exportName: 'assets', sort: { key: 'events_30d', dir: 'desc' },
    onRowClick: r => { location.hash = '#asset/' + r.id; }, columns: cols,
    empty: tab === 'all' ? 'No devices yet. Install the collector on a Windows PC to register it.' : 'No devices in this view.',
    actions: r => [].concat(
      w && r.state === 'discovered' && r.proposal ? [{ inline: true, key: 'link', label: 'Link to ' + r.proposal.hostname, icon: 'fa-link' }] : [],
      w && r.state === 'discovered' && !r.proposal ? [{ inline: true, key: 'adopt', label: 'Adopt as managed', icon: 'fa-circle-check' }] : [],
      w && r.state === 'discovered' && r.proposal ? [{ key: 'adopt', label: 'Adopt as a separate device', icon: 'fa-circle-check' }] : [],
      w && r.state === 'discovered' ? [{ key: 'ignore', label: 'Ignore (hide)', icon: 'fa-eye-slash' }] : [],
      w && r.state === 'ignored' ? [{ inline: true, key: 'restore', label: 'Restore to Discovered', icon: 'fa-rotate-left' }] : [],
      cw && r.collector_id && r.collector_status === 'pending' ? [{ inline: true, key: 'authorize', label: 'Authorize agent', icon: 'fa-check' }] : [],
      [{ inline: true, key: 'inventory', label: 'Open device details', icon: 'fa-eye' }],
      w ? [{ inline: true, key: 'edit', label: 'Edit details', icon: 'fa-pen' }] : [],
      r.state === 'managed' ? [{ key: 'lifecycle', label: 'Lifecycle documents', icon: 'fa-file-signature' }] : [],
      dlt && r.collector_id ? [{ key: 'clear', label: 'Clear collected data', icon: 'fa-eraser' }, { key: 'delete', label: 'Delete agent', icon: 'fa-trash', danger: true }] : []),
    onAction: async (k, r) => {
      if (k === 'history') wsHistory(r.computer_name, r); else if (k === 'events') openComputerEvents(r.computer_name); else if (k === 'edit') edit(r); else if (k === 'lifecycle') { location.hash = '#asset/' + r.id + '/lifecycle'; } else if (k === 'inventory') { location.hash = '#asset/' + r.id; }
      else if (k === 'link') assetLink(r, reload); else if (k === 'adopt' || k === 'ignore' || k === 'restore') assetBulk(k, [r], reload);
      else if (k === 'authorize') { if (await act(() => api('POST', 'collectors/' + r.collector_id, { action: 'authorize' }))) { toast('Agent authorized. It will be scanned from its next run.', 'success'); reload(); } }
      else if (await deleteCollectors([r], k === 'clear')) { refreshAssetBadges(); reload(); }
    },
    bulk: [].concat(w ? [{ label: 'Set type', icon: 'fa-shapes', fn: rs => bulkSetType(rs, tc, reload) }] : [], can('assets.lifecycle') ? [{ label: 'Issue lifecycle document', icon: 'fa-file-signature', fn: rs => { rs = rs.filter(x => x.state === 'managed'); if (!rs.length) { toast('Select managed assets (adopt discovered ones first)', 'danger'); return; } openForm('lifecycle', rs.map(x => x.id).join(',')); } }] : [], w ? [{ label: 'Adopt as managed', icon: 'fa-circle-check', fn: rs => assetBulk('adopt', rs, reload) }, { label: 'Ignore', icon: 'fa-eye-slash', fn: rs => assetBulk('ignore', rs, reload) }, { label: 'Restore', icon: 'fa-rotate-left', fn: rs => assetBulk('restore', rs, reload) }] : [],
      dlt ? [{ label: 'Clear collected data', icon: 'fa-eraser', fn: async rs => { rs = withAgent(rs); if (rs.length && await deleteCollectors(rs, true)) reload(); } },
        { label: 'Delete agents', icon: 'fa-trash', danger: true, fn: async rs => { rs = withAgent(rs); if (rs.length && await deleteCollectors(rs, false)) { refreshAssetBadges(); reload(); } } }] : []) });
  refreshAssetBadges();
}

/** Review Queue: agent devices that look like an asset already in the register. Nothing is merged until an administrator decides. */
async function reviewView() {
  const d = await api('GET', 'assets?state=all'), w = can('assets.write');
  const items = d.assets.filter(r => r.proposal && r.state === 'discovered');
  const side = (title, name, lines) => `<div class="col-md-6"><div class="card p-3 h-100"><div class="small text-secondary">${title}</div><div class="fw-semibold text-white">${E(name)}</div>${lines.filter(Boolean).map(l => `<div class="small text-secondary">${l}</div>`).join('')}</div></div>`;
  $('#view').innerHTML = pageHead('Review Queue', 'An agent device that looks like an asset already in your register is never merged on its own. You decide whether they are the same device.') +
    (items.length ? items.map(r => { const p = r.proposal; return `<div class="card p-3 mb-3"><div class="mb-2"><span class="pill ${p.by === 'hostname' ? 'p-warn' : 'p-info'}">SAME ${MATCH_BY[p.by].toUpperCase()}</span>${p.by === 'hostname' ? ' <span class="small text-secondary">weak match: two devices can share a name</span>' : ''}${p.count > 1 ? ` <span class="small text-warning">${p.count} assets matched</span>` : ''}</div>
      <div class="row g-3">${side('FOUND BY AGENT', r.hostname, [E(r.asset_type), r.serial_number ? 'Serial <span class="mono">' + E(r.serial_number) + '</span>' : '', r.mac_address ? 'MAC <span class="mono">' + E(r.mac_address) + '</span>' : '', 'Agent ' + E(r.collector_status || '')])}
      ${side('ALREADY IN THE REGISTER', p.hostname, [E(ASSET_SOURCE[p.source][1].toLowerCase()), p.department ? 'Department ' + E(p.department) : '', p.serial_number ? 'Serial <span class="mono">' + E(p.serial_number) + '</span>' : ''])}</div>
      ${w ? `<div class="d-flex gap-2 mt-3 flex-wrap"><button class="btn btn-sm btn-info" data-rl="${r.id}"><i class="fa-solid fa-link"></i> Same device, link them</button><button class="btn btn-sm btn-outline-secondary" data-ra="${r.id}">Different device, keep separate</button></div>` : ''}</div>`; }).join('')
      : '<div class="card p-4 text-center text-secondary">No conflicts. Nothing is waiting for your decision.</div>');
  const byId = id => items.find(x => x.id === +id);
  document.querySelectorAll('[data-rl]').forEach(b => b.onclick = () => assetLink(byId(b.dataset.rl), reviewView));
  document.querySelectorAll('[data-ra]').forEach(b => b.onclick = () => assetBulk('adopt', [byId(b.dataset.ra)], reviewView));
  refreshAssetBadges();
}


/** Import Assets: upload a spreadsheet, check the preview, confirm. Nothing is saved until you confirm, and a whole import can be undone. */
const IMPORT_ACTION = { new: ['p-ok', 'NEW'], update: ['p-info', 'UPDATE'], skip: ['p-mute', 'SKIP'], error: ['p-bad', 'ERROR'] };
const IMPORT_STATUS = { preview: ['p-warn', 'PREVIEW'], applied: ['p-ok', 'APPLIED'], undone: ['p-mute', 'UNDONE'] };
async function importView(prev) {
  const h = (await api('GET', 'assets/import')).data;
  $('#view').innerHTML = pageHead('Import Assets', 'Bring in devices that have no agent (for example from a purchase list or CMDB export). Imported devices become Managed and are shown as not scanned.') + `
    <div class="card p-3 mb-3"><div class="row g-3 align-items-end">
      <div class="col-md-6"><label class="form-label small">Spreadsheet (.csv or .xlsx, up to 5,000 rows, 5 MB)</label><input type="file" class="form-control form-control-sm" id="impFile" accept=".csv,.xlsx,.txt"></div>
      <div class="col-md-6 d-flex gap-2 flex-wrap"><button class="btn btn-sm btn-info" id="impGo"><i class="fa-solid fa-magnifying-glass"></i> Check file</button>
        <a class="btn btn-sm btn-outline-secondary" href="${dl('assets/import/template')}"><i class="fa-solid fa-download"></i> CSV template</a><a class="btn btn-sm btn-outline-secondary" href="${dl('assets/import/template?format=xlsx')}"><i class="fa-solid fa-file-excel"></i> Excel template</a></div></div>
      <div class="small text-secondary mt-2">Only <b>hostname</b> is required. A value already in the register is never overwritten; empty fields are filled in. A device found by an agent is not touched: it appears in the <a href="#review">Review Queue</a> to link. Employee name and email are personal data and are only imported for roles allowed to handle them. Cost, PO and invoice numbers need the financial permission. Supplier and contract number must already exist under <a href="#procurement">Procurement</a> to be linked.</div></div>
    <div class="card p-3 mb-3"><div class="fw-semibold text-white mb-1">Hardware &amp; software scan files</div><div class="small text-secondary mb-2">Attach inventory scan files (.json) to assets. Each file is matched by serial number, machine GUID, then host name. Devices with an agent do not need this.</div>
      <div class="d-flex gap-2 flex-wrap"><input type="file" class="form-control form-control-sm" style="max-width:420px" id="scanFiles" accept=".json" multiple><button class="btn btn-sm btn-info" id="scanGo"><i class="fa-solid fa-upload"></i> Attach scans</button></div></div>
    <div id="impPrev"></div>
    <div class="card"><div class="p-3 pb-0 fw-semibold text-white">Import history</div><div id="impHist"></div></div>`;
  const sheet = $('#impPrev');
  const showPrev = p => {
    const b = p.batch, ok = b.new + b.update;
    sheet.innerHTML = `<div class="card p-3 mb-3"><div class="d-flex flex-wrap gap-2 align-items-center mb-2"><span class="fw-semibold text-white">${E(b.filename)}</span>
      <span class="pill p-ok">${b.new} NEW</span><span class="pill p-info">${b.update} UPDATE</span><span class="pill p-mute">${b.skip} SKIP</span>${b.error ? `<span class="pill p-bad">${b.error} ERROR</span>` : ''}</div>
      ${(p.warnings || []).map(w => `<div class="small text-warning mb-1">${E(w)}</div>`).join('')}
      <div id="impRows"></div>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-sm btn-info" id="impOk" ${ok ? '' : 'disabled'}>Import ${ok} device(s)</button><button class="btn btn-sm btn-outline-secondary" id="impNo">Cancel</button></div>
      ${b.error ? '<div class="small text-secondary mt-2">Rows with errors are skipped. Fix them in the spreadsheet and import again.</div>' : ''}</div>`;
    new DataGrid({ el: '#impRows', id: 'importPreview', rows: p.rows, rowKey: 'row', exportName: 'import-preview', pageSize: 10, columns: [
      { key: 'row', label: 'Row', num: true }, { key: 'action', label: 'Result', filter: 'select', render: r => `<span class="pill ${IMPORT_ACTION[r.action][0]}">${IMPORT_ACTION[r.action][1]}</span>` },
      { key: 'hostname', label: 'Host name', filter: 'text', render: r => E(r.hostname) }, { key: 'serial_number', label: 'Serial', render: r => r.serial_number ? `<span class="mono">${E(r.serial_number)}</span>` : '-' },
      { key: 'asset_type', label: 'Type', render: r => E(r.asset_type) || '-' }, { key: 'department', label: 'Department', render: r => E(r.department) || '-' },
      { key: 'message', label: 'Note', render: r => `<span class="small text-secondary">${E(r.message)}</span>` }] });
    $('#impNo').onclick = async () => { await act(() => api('POST', `assets/import/${b.id}/cancel`)); importView(); };
    $('#impOk').onclick = async () => {
      if (!await confirmModal({ title: 'Import assets', body: `<p>${b.new} new device(s) will be added as Managed and ${b.update} existing one(s) will have empty fields filled in.</p><p class="small text-secondary mb-0">You can undo the whole import afterwards from the history.</p>`, button: 'Import', icon: 'fa-upload' })) return;
      const r = await act(() => api('POST', `assets/import/${b.id}/confirm`)); if (!r) return;
      toast(`Imported: ${r.data.new} added, ${r.data.update} updated`, 'success'); refreshAssetBadges(); importView();
    };
  };
  if (prev) showPrev(prev);
  $('#scanGo').onclick = async () => { const fs = [...$('#scanFiles').files]; if (!fs.length) { toast('Choose scan files first', 'danger'); return; } for (const f of fs) await uploadScan(f); $('#scanFiles').value = ''; };
  $('#impGo').onclick = async () => {
    const f = $('#impFile').files[0]; if (!f) { toast('Choose a file first', 'danger'); return; }
    const fd = new FormData(); fd.append('file', f);
    const r = await act(async () => {
      const x = await fetch(`${BASE}/api/v1/console/assets/import`, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-Token': S.csrf }, credentials: 'same-origin', body: fd });
      if (x.status === 401) { location.href = BASE + '/login'; throw new Error('signed out'); }
      const j = await x.json().catch(() => ({})); if (!x.ok) throw new Error(j.error?.message || 'Upload failed'); return j;
    });
    if (r) showPrev(r.data);
  };
  new DataGrid({ el: '#impHist', id: 'importHistory', rows: h, rowKey: 'id', exportName: 'asset-imports', columns: [
    { key: 'id', label: '#', num: true }, { key: 'filename', label: 'File', filter: 'text', render: r => E(r.filename) },
    { key: 'status', label: 'Status', filter: 'select', render: r => `<span class="pill ${IMPORT_STATUS[r.status][0]}">${IMPORT_STATUS[r.status][1]}</span>` },
    { key: 'rows_new', label: 'Added', num: true }, { key: 'rows_update', label: 'Updated', num: true }, { key: 'rows_skip', label: 'Skipped', num: true }, { key: 'rows_error', label: 'Errors', num: true },
    { key: 'created_by', label: 'By', render: r => E(r.created_by) }, { key: 'created_at', label: 'When', nowrap: true, render: r => fmtDT(r.created_at) }],
    empty: 'No imports yet.',
    actions: r => r.status === 'applied' ? [{ inline: true, key: 'undo', label: 'Undo import', icon: 'fa-rotate-left' }] : [],
    onAction: async (k, r) => {
      if (!await confirmModal({ title: 'Undo import', body: `<p>Devices added by <b>${E(r.filename)}</b> are removed, unless they have since received an agent. Fields it filled in are put back, unless someone has changed them since.</p>`, button: 'Undo import', danger: true, icon: 'fa-rotate-left' })) return;
      const u = await act(() => api('POST', `assets/import/${r.id}/undo`)); if (!u) return;
      toast(`Undone: ${u.data.removed} removed, ${u.data.restored} restored${u.data.kept ? `, ${u.data.kept} kept` : ''}`, 'success'); refreshAssetBadges(); importView();
    } });
}


/** Lifecycle documents: allocation, transfer, return, turnover, pull-out and disposal forms with numbering and PDF. */
const LC_STATUS = { in_stock: ['p-mute', 'IN STOCK'], assigned: ['p-ok', 'ASSIGNED'], transferred: ['p-info', 'TRANSFERRED'], returned: ['p-warn', 'RETURNED'], pullout_approved: ['p-warn', 'PULL-OUT'], disposed: ['p-bad', 'DISPOSED'], retired: ['p-mute', 'RETIRED'] };
const LC_TYPES = { allocation: 'Allocation', transfer: 'Transfer', return: 'Return', turnover_single: 'Turnover (single asset)', turnover_offboarding: 'Turnover (offboarding, all assets)', pullout: 'Pull-out authorization', disposal: 'Disposal' };
const pick = (name, label, list) => ({ name, label, type: 'select', col: 4, options: [['', '(not set)']].concat(list) });
const ASSET_LISTS = { environment: ['Production', 'Test', 'Development', 'Disaster recovery'], use_policy: ['Office', 'Home', 'Shared', 'Kiosk', 'Lab'], service_level: ['Critical', 'High', 'Standard', 'Low'],
  sensitivity: ['Public', 'Internal', 'Confidential', 'Restricted / PII'], security_risk: ['Low', 'Medium', 'High', 'Critical'], regulatory_risk: ['Low', 'Medium', 'High', 'Critical'] };
const lcPill = s => `<span class="pill ${(LC_STATUS[s] || ['p-mute'])[0]}">${(LC_STATUS[s] || [0, E(s)])[1]}</span>`;

/** The "issue a document" form, as a page (#f/lifecycle/{asset ids | off | empty}). assets: rows it covers; choose: ask which single asset first (managed lists them). */
function lifecycleForm(assets, choose, managed) {
  const pii = can('assets.pii.read');
  return formPage({ title: 'Issue lifecycle document', icon: 'fa-file-signature', sub: 'Lifecycle documents', back: formBack('#lifecycle'), backLabel: 'Back', submit: 'Issue document', submitIcon: 'fa-file-circle-check', values: { event_date: new Date().toISOString().slice(0, 10), doc_type: assets.length || choose ? 'allocation' : 'turnover_offboarding' },
    note: `Applies to: <b>${choose ? 'the asset chosen above' : assets.length ? assets.map(a => E(a.hostname)).slice(0, 6).join(', ') + (assets.length > 6 ? ' and ' + (assets.length - 6) + ' more' : '') : 'all assets held by the employee reference below'}</b>. Issuing changes each asset's lifecycle status straight away. A document cannot be edited afterwards, only cancelled. ${pii ? 'Names and emails are personal data and appear only for roles allowed to see them.' : ''}`,
    fields: (choose ? [{ name: 'asset_id', label: 'Asset', type: 'select', col: 12, options: managed.map(x => [x.id, `${x.hostname} (${LC_STATUS[x.lifecycle_status][1].toLowerCase()})`]) }] : []).concat([{ name: 'doc_type', label: 'Document type', type: 'select', col: 6, options: Object.entries(LC_TYPES) }, { name: 'event_date', label: 'Date', type: 'date', col: 6 },
      { name: 'from_reference', label: 'Employee reference leaving (turnover offboarding only)', col: 12, maxlength: 100 },
      { name: 'to_reference', label: 'Receiving employee reference', col: pii ? 4 : 6, maxlength: 100, help: 'Allocation and transfer' }])
      .concat(pii ? [{ name: 'to_name', label: 'Receiving employee name', col: 4, maxlength: 150 }, { name: 'to_email', label: 'Receiving employee email', type: 'email', col: 4, maxlength: 190 }] : [])
      .concat([{ name: 'to_location', label: 'New location', col: 6, maxlength: 100 }, { name: 'condition_rating', label: 'Condition', col: 6, maxlength: 30, placeholder: 'e.g. Good' },
        { name: 'accessories', label: 'Accessories', maxlength: 500 }, { name: 'notes', label: 'Notes', maxlength: 1000 },
        { name: 'pullout_valid_from', label: 'Pull-out valid from', type: 'date', col: 6 }, { name: 'pullout_valid_to', label: 'Pull-out valid to', type: 'date', col: 6 },
        { name: 'disposal_reason', label: 'Disposal reason', col: 6, maxlength: 150 }, { name: 'outcome', label: 'Final status', type: 'select', col: 3, options: [['disposed', 'Disposed'], ['retired', 'Retired']] }, { name: 'salvage_value', label: 'Salvage value', type: 'number', col: 3 },
        { name: 'releasing_officer', label: 'Releasing officer', col: 4, maxlength: 150 }, { name: 'approving_officer', label: 'Approving officer', col: 4, maxlength: 150 }, { name: 'security_officer', label: 'Security officer', col: 4, maxlength: 150 }]),
    save: v => { const ids = choose ? [+v.asset_id] : assets.map(a => a.id); delete v.asset_id; const b = { ...v, asset_ids: ids }; if (b.salvage_value === 0 || Number.isNaN(b.salvage_value)) delete b.salvage_value; Object.keys(b).forEach(k => b[k] === '' && delete b[k]); return api('POST', 'assets/lifecycle', b); },
    done: r => { toast(`Issued ${r.data.document_number} for ${r.data.assets} asset(s)`, 'success'); } });
}
FORMS.lifecycle = async arg => {
  const a = await api('GET', 'assets?state=managed');
  if (arg === 'off') return lifecycleForm([], false);
  if (!arg) return lifecycleForm([], true, a.assets);
  const ids = arg.split(',').map(Number), rows = a.assets.filter(x => ids.includes(+x.id));
  if (!rows.length) { toast('Those assets are not Managed, so no document can be issued for them', 'danger'); leaveTo(formBack('#lifecycle')); return; }
  return lifecycleForm(rows, false);
};
FORMS.lccancel = async arg => {
  const d = await api('GET', 'assets/lifecycle'), r = d.data.find(x => +x.id === +arg);
  if (!r) { toast('Document not found', 'danger'); leaveTo(formBack('#lifecycle')); return; }
  return formPage({ title: `Cancel ${r.document_number}`, icon: 'fa-ban', sub: 'Lifecycle documents', back: formBack('#lifecycle'), backLabel: 'Back', submit: 'Cancel document', submitIcon: 'fa-ban', note: 'Cancelling records why but does not undo the status change it made. Issue a new document to correct an asset.',
    fields: [{ name: 'reason', label: 'Reason', required: true, maxlength: 300 }], save: v => api('POST', `assets/lifecycle/${r.id}/cancel`, v), done: () => { toast('Document cancelled', 'success'); } });
};
const lcCols = (withAssets = true) => [
  { key: 'document_number', label: 'Document', filter: 'text', render: r => `<span class="mono fw-semibold text-white">${E(r.document_number)}</span>${r.status === 'cancelled' ? ' <span class="pill p-bad">CANCELLED</span>' : ''}` },
  { key: 'doc_type', label: 'Type', filter: 'select', text: r => LC_TYPES[r.doc_type], render: r => E(LC_TYPES[r.doc_type]) },
  { key: 'event_date', label: 'Date', nowrap: true, render: r => E(r.event_date) }]
  .concat(withAssets ? [{ key: 'hostnames', label: 'Assets', render: r => `<span class="small">${E((r.hostnames || '').slice(0, 80))}${(r.hostnames || '').length > 80 ? '&hellip;' : ''}</span> <span class="text-secondary small">(${r.asset_count})</span>` }] : [])
  .concat([{ key: 'to_reference', label: 'To', render: r => E([r.to_reference, r.to_name].filter(Boolean).join(' / ')) || '-' }, { key: 'created_by', label: 'Issued by', render: r => E(r.created_by) }]);

const lcActions = r => [{ inline: true, key: 'pdf', label: 'Download PDF', icon: 'fa-file-pdf' }].concat(can('assets.lifecycle') && r.status === 'issued' ? [{ key: 'cancel', label: 'Cancel document', icon: 'fa-ban', danger: true }] : []);
const lcOnAction = reload => async (k, r) => {
  if (k === 'pdf') { window.open(dl(`assets/lifecycle/${r.id}/pdf`), '_blank'); return; }
  openForm('lccancel', r.id);
};


async function lifecycleView() {
  const d = await api('GET', 'assets/lifecycle');
  $('#view').innerHTML = pageHead('Lifecycle Documents', 'Numbered forms for allocating, transferring, returning, pulling out and disposing of assets. Each one updates the asset\'s lifecycle status and has a printable PDF.') + `
    <div class="d-flex gap-2 mb-3 flex-wrap">${can('assets.lifecycle') ? '<button class="btn btn-sm btn-info" id="lcNew"><i class="fa-solid fa-plus"></i> New document</button><button class="btn btn-sm btn-outline-secondary" id="lcOff"><i class="fa-solid fa-user-minus"></i> Offboarding turnover</button>' : ''}<a class="btn btn-sm btn-outline-secondary" href="#assets">Select assets in the register to issue a document</a></div>
    <div class="card"><div id="lcGrid"></div></div>`;
  const reload = () => lifecycleView();
  if (can('assets.lifecycle')) {
    $('#lcOff').onclick = () => openForm('lifecycle', 'off');
    $('#lcNew').onclick = () => openForm('lifecycle');
  }
  new DataGrid({ el: '#lcGrid', id: 'lifecycleDocs', rows: d.data, rowKey: 'id', exportName: 'lifecycle-documents', empty: 'No lifecycle documents yet.', columns: lcCols(), actions: lcActions, onAction: lcOnAction(reload) });
}


/** Hardware & software inventory of one asset, in a modal with tabs. Data comes from the collector (daily) or an uploaded scan file. */
async function assetEditForm(r) {
  return formPage({ title: `Edit ${r.hostname}`, icon: 'fa-desktop', sub: 'Asset record', back: '#asset/' + r.id, backLabel: 'Back to the asset', values: { ...r, under_change_control: +r.under_change_control === 1 },
    note: 'Status, assigned user and location are not edited here: they change only through a lifecycle document (allocation, transfer, return), so every change has a numbered paper trail. The host name comes from the device.',
    fields: [{ section: 'Identification' },
      { name: 'hostname', label: 'Host name', readonly: true, col: 4 }, { name: 'asset_tag', label: 'Asset tag', col: 4, maxlength: 40, help: r.asset_tag ? 'Can be changed, never removed.' : 'Assigned automatically once the asset is Managed.' }, { name: 'barcode', label: 'Barcode', col: 4, maxlength: 100 },
      { name: 'type_key', label: 'Type', type: 'select', col: 4, options: [['', r.type_key ? '- choose -' : (r.asset_type ? `${r.asset_type} (unclassified)` : 'Unclassified')]].concat((await api('GET', 'assets/types')).categories.flatMap(c => c.types.map(t => [t.key, `${c.label} / ${t.label}`]))) }, { name: 'subtype', label: 'Subtype', col: 4, maxlength: 60 }, { name: 'rfid', label: 'RFID', col: 4, maxlength: 100 },
      { name: 'manufacturer', label: 'Manufacturer', col: 4, maxlength: 100 }, { name: 'model', label: 'Model', col: 4, maxlength: 150 }, { name: 'part_number', label: 'Part number', col: 4, maxlength: 100 },
      { name: 'catalog_item', label: 'Catalog item', col: 12, maxlength: 150 },
      { section: 'Ownership and cost centre' },
      { name: 'owner', label: 'Owner (accountable)', col: 4, maxlength: 150 }, { name: 'department', label: 'Department', col: 4, maxlength: 100 }, { name: 'business_unit', label: 'Business unit', col: 4, maxlength: 100 },
      { name: 'cost_center', label: 'Cost centre', col: 4, maxlength: 60 }, { name: 'site', label: 'Site', col: 4, maxlength: 100 }, { name: 'room', label: 'Room', col: 4, maxlength: 100 },
      { section: 'Classification' },
      pick('environment', 'Environment', ASSET_LISTS.environment), pick('use_policy', 'Use policy', ASSET_LISTS.use_policy), pick('service_level', 'Service level', ASSET_LISTS.service_level),
      pick('sensitivity', 'Data sensitivity', ASSET_LISTS.sensitivity), pick('security_risk', 'Security risk', ASSET_LISTS.security_risk), pick('regulatory_risk', 'Regulatory risk', ASSET_LISTS.regulatory_risk),
      { name: 'under_change_control', label: 'Under change control', type: 'checkbox', col: 12 },
      { section: 'Purchase, service life and warranty' },
      { name: 'vendor', label: 'Vendor / supplier', col: 4, maxlength: 150 }, { name: 'purchase_date', label: 'Purchase date', type: 'date', col: 4 }, { name: 'in_service_date', label: 'In-service date', type: 'date', col: 4 },
      { name: 'useful_life_months', label: 'Useful life (months)', type: 'number', nullable: true, col: 4 }, { name: 'end_of_life_date', label: 'End-of-life date', type: 'date', col: 4 }, { name: 'retired_date', label: 'Retired date', type: 'date', readonly: true, col: 4, help: 'Set by the retirement / disposal document.' },
      { name: 'warranty_start', label: 'Warranty start', type: 'date', col: 4 }, { name: 'warranty_term_months', label: 'Warranty term (months)', type: 'number', nullable: true, col: 4 }, { name: 'warranty_expiry', label: 'Warranty expiry', type: 'date', col: 4, help: 'Left empty, it is worked out from start + term.' },
      { section: 'Notes' }, { name: 'notes', label: 'Notes', type: 'textarea', rows: 2, maxlength: 500 }],
    save: v => { delete v.hostname; delete v.retired_date; return api('POST', 'assets/' + r.id, v); }, done: () => { toast('Asset updated', 'success'); } });
}

async function assetInventory(asset, opts = {}) {
  const r = await act(() => api('GET', `assets/${asset.id}/inventory`)); if (!r) return;
  const d = r.data, hw = d.hardware, it = d.items || {};
  const kv = (k, v) => v === null || v === undefined || v === '' ? '' : `<tr><th class="text-secondary fw-normal" style="width:34%">${k}</th><td>${E(v)}</td></tr>`;
  const yn = v => v === null || v === undefined ? 'unknown' : (+v ? 'yes' : 'no');
  const list = (rows, heads) => rows && rows.length ? `<div class="table-responsive"><table class="table table-sm mb-3"><thead><tr>${heads.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>` : '';
  const dv = (k, v) => `<tr><th>${k}</th><td>${v === null || v === undefined || v === '' ? '<span class="text-secondary">-</span>' : v}</td></tr>`;
  const dd = v => v ? E(String(v).slice(0, 10)) : '';
  const today = new Date(), parse = v => v ? new Date(String(v).slice(0, 10) + 'T00:00:00') : null;
  const span = (from, to) => { if (!from) return ''; let mo = (to.getFullYear() - from.getFullYear()) * 12 + to.getMonth() - from.getMonth() - (to.getDate() < from.getDate() ? 1 : 0); if (mo < 0) return ''; const y = Math.floor(mo / 12); mo %= 12; return [y ? y + ' yr' : '', mo || !y ? mo + ' mo' : ''].filter(Boolean).join(' '); };
  const born = parse(asset.in_service_date) || parse(asset.purchase_date), wx = parse(asset.warranty_expiry), eol = parse(asset.end_of_life_date);
  const wState = !wx ? '' : wx < today ? '<span class="pill p-bad">EXPIRED</span> ' + dd(asset.warranty_expiry) : `<span class="pill ${(wx - today) / 864e5 <= 90 ? 'p-warn' : 'p-ok'}">${(wx - today) / 864e5 <= 90 ? 'EXPIRES SOON' : 'IN WARRANTY'}</span> until ${dd(asset.warranty_expiry)}`;
  const lock = ' <i class="fa-solid fa-lock text-secondary small" title="Changes only through a lifecycle document"></i>';
  const sect = (t, rows, note) => `<div class="col-lg-6"><div class="rec-sect"><div class="rec-sect-h">${t}</div><table class="table table-sm mb-0"><tbody>${rows.join('')}</tbody></table>${note ? `<div class="rec-sect-n">${note.replace(/ class="small text-secondary mb-3"/, '')}</div>` : ''}</div></div>`;
  const detailsTab = `<div class="row g-3">
    ${sect('Identification', [dv('Asset tag', asset.asset_tag && `<span class="mono">${E(asset.asset_tag)}</span>`), dv('Host name', E(asset.hostname)), dv('Type', E([asset.asset_type, asset.subtype].filter(Boolean).join(' / '))), dv('Manufacturer / model', E([asset.manufacturer, asset.model].filter(Boolean).join(' '))), dv('Serial number', asset.serial_number && `<span class="mono">${E(asset.serial_number)}</span>`), dv('Part number', E(asset.part_number)), dv('Catalog item', E(asset.catalog_item)), dv('Barcode / RFID', E([asset.barcode, asset.rfid].filter(Boolean).join(' / ')))])}
    ${sect('Ownership and location', [dv('Lifecycle status' + lock, lcPill(asset.lifecycle_status)), dv('Assigned user' + lock, asset.employee_name || asset.employee_email ? E([asset.employee_name, asset.employee_email].filter(Boolean).join(' - ')) : ''), dv('Location' + lock, E(asset.location)), dv('Owner', E(asset.owner)), dv('Department', E(asset.department)), dv('Business unit', E(asset.business_unit)), dv('Cost centre', E(asset.cost_center)), dv('Site / room', E([asset.site, asset.room].filter(Boolean).join(' / ')))],
      '<div class="small text-secondary mb-3"><i class="fa-solid fa-lock"></i> Status, assigned user and location are set by lifecycle documents (allocation, transfer, return).</div>')}
    ${sect('Classification', [dv('Environment', E(asset.environment)), dv('Use policy', E(asset.use_policy)), dv('Service level', E(asset.service_level)), dv('Data sensitivity', E(asset.sensitivity)), dv('Security risk', E(asset.security_risk)), dv('Regulatory risk', E(asset.regulatory_risk)), dv('Under change control', +asset.under_change_control ? 'Yes' : 'No')])}
    ${sect('Purchase, service life and warranty', [dv('Vendor / supplier', E(asset.vendor)), dv('Purchase date', dd(asset.purchase_date)), dv('In-service date', dd(asset.in_service_date)), dv('Age', born ? E(span(born, today)) : ''), dv('Useful life', asset.useful_life_months ? E(asset.useful_life_months + ' months') : ''), dv('End-of-life date', dd(asset.end_of_life_date) + (eol && eol < today ? ' <span class="pill p-bad">PAST</span>' : '')), dv('Warranty', wState), dv('Warranty term', asset.warranty_term_months ? E(asset.warranty_term_months + ' months') : ''), dv('Retired date', dd(asset.retired_date))])}
  </div>${asset.notes ? `<div class="small text-secondary">Notes: ${E(asset.notes)}</div>` : ''}`;
  const tabs = {
    details: (+asset.deviations > 0 ? `<div class="alert alert-danger small py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i><b>${asset.deviations} deviation${asset.deviations > 1 ? 's' : ''} from the managed state.</b> <a href="#asset/${asset.id}/baseline">See Managed vs Discovered</a></div>` : '') + detailsTab,
    hardware: hw ? `<table class="table table-sm"><tbody>${kv('Manufacturer', hw.manufacturer)}${kv('Model', hw.model)}${kv('Type', hw.machine_type)}${kv('CPU', hw.cpu ? hw.cpu + (hw.cpu_cores ? ` (${hw.cpu_cores} cores)` : '') : '')}${kv('Memory', hw.ram_mb ? Math.round(hw.ram_mb / 1024 * 10) / 10 + ' GB' : '')}${kv('BIOS', hw.bios_version)}${kv('OS version', [hw.os_version, hw.os_build && 'build ' + hw.os_build].filter(Boolean).join(' '))}${kv('Domain', hw.domain)}${kv('TPM present', yn(hw.tpm_present))}${kv('Secure Boot', yn(hw.secure_boot))}${kv('Source', hw.source)}</tbody></table>
      ${list((it.disk || []).map(x => `<tr><td>${E(x.name)}</td><td>${E(x.detail[0] || '')}</td><td>${E(x.detail[1])} GB</td><td>${E(x.detail[2])} GB free</td></tr>`), ['Disk', 'Label', 'Size', 'Free'])}` : '',
    software: `<input class="form-control form-control-sm mb-2" id="invSw" placeholder="Filter ${d.software.length} item(s)"><div id="invSwList"></div>`,
    patches: list(d.patches.map(p => `<tr class="${+p.is_active ? '' : 'text-secondary'}"><td class="mono">${E(p.hotfix_id)}</td><td>${E(p.description || '')}</td><td>${E(p.installed_on || '')}</td></tr>`), ['Update', 'Description', 'Installed']),
    security: list((it.bitlocker || []).map(x => `<tr><td>${E(x.name)}</td><td>${E(x.detail[0] || '')}</td><td>${E(x.detail[1] ?? '')}%</td></tr>`), ['BitLocker volume', 'Protection', 'Encrypted'])
      + list((it.antivirus || []).map(x => `<tr><td>${E(x.name)}</td><td class="mono">${E(x.detail[0] || '')}</td></tr>`), ['Antivirus', 'State code'])
      + list((it.firewall || []).map(x => `<tr><td>${E(x.name)}</td><td>${x.detail[0] ? '<span class="pill p-ok">ON</span>' : '<span class="pill p-bad">OFF</span>'}</td></tr>`), ['Firewall profile', 'State'])
      + list((it.local_admin || []).map(x => `<tr><td>${E(x.name)}</td><td>${E(x.detail[0] || '')}</td></tr>`), ['Local administrator', 'Type'])
      + list((it.port || []).map(x => `<tr><td class="mono">${E(x.name)}</td><td>${E(x.detail[0] || '')}</td><td>${E(x.detail[1] || '')}</td></tr>`), ['Listening port', 'Address', 'Process']),
    network: list((it.network || []).map(x => `<tr><td>${E(x.name)}</td><td class="mono">${E(x.detail[0] || '')}</td><td class="mono">${E(x.detail[1] || '')}</td><td>${E(x.detail[2] || '')}</td></tr>`), ['Adapter', 'MAC', 'IP address', 'Gateway'])
  };
  // Services and certificates (security detail) and the scan status of each category.
  const svc = d.services || [], certs = d.certificates || [], st = d.scan_status || [], runs = d.scan_runs || [];
  const scanPill = s => `<span class="pill ${{ ok: 'p-ok', skipped: 'p-mute', failed: 'p-bad', complete: 'p-ok', partial: 'p-warn' }[s] || 'p-mute'}">${E(String(s).toUpperCase())}</span>`;
  const secOnly = '<div class="text-secondary p-3">Your role does not include security detail. Ask an administrator.</div>';
  const noScan = '<div class="text-secondary p-3">Not scanned yet. The collector (Security or Full preset) or <span class="mono">Scan-Inventory.ps1 -Scan Security</span> reports this.</div>';
  tabs.services = !can('assets.security.read') ? secOnly : !svc.length ? noScan : `<input class="form-control form-control-sm mb-2" id="svcQ" placeholder="Filter ${svc.length} service(s)"><div id="svcList"></div>`;
  tabs.certificates = !can('assets.security.read') ? secOnly : !certs.length ? noScan : list(certs.map(c => {
    const dl = c.days_left === null ? null : +c.days_left, pill = dl === null ? '' : dl < 0 ? '<span class="pill p-bad">EXPIRED</span>' : dl <= 30 ? `<span class="pill p-warn">${dl} D LEFT</span>` : `<span class="pill p-ok">VALID</span>`;
    return `<tr class="${+c.is_active ? '' : 'text-secondary'}"><td>${E(c.subject || '')}<div class="small text-secondary">${E(c.issuer || '')}${+c.self_signed ? ' &middot; self-signed' : ''}</div></td><td class="small">${E(String(c.store || '').replace('LocalMachine\\', ''))}</td><td class="small text-nowrap">${E(String(c.not_after || '').slice(0, 10))} ${pill}</td><td class="small">${c.key_size ? E(c.key_size) : ''}</td><td class="mono small">${E(String(c.thumbprint).slice(0, 12))}&hellip;</td></tr>`; }),
    ['Subject / issuer', 'Store', 'Expires', 'Key', 'Thumbprint']);
  const cts = d.containers || [];
  tabs.containers = list(cts.map(c => { const p = String(c.detail || '').split('|'), run = String(p[0]).toLowerCase() === 'running'; return `<tr class="${run ? '' : 'text-secondary'}"><td>${E(c.name)}</td><td>${run ? '<span class="pill p-ok">RUNNING</span>' : '<span class="pill p-mute">' + E(String(p[0] || 'unknown').toUpperCase()) + '</span>'}</td><td class="mono small">${E(p[1] || '')}</td><td class="small">${E(p[2] || '')}</td></tr>`; }), ['Container', 'State', 'Image', 'Ports']);
  const scanBanner = () => d.scan_requested_at ? `<div class="alert alert-info small py-2"><i class="fa-solid fa-hourglass-half me-1"></i> Scan requested. Waiting for the agent to check in; this clears when the scan arrives.</div>` : '';
  tabs.scans = scanBanner() + (st.length ? list(st.map(s => `<tr><td>${E(s.category)}</td><td>${scanPill(s.status)}</td><td>${fmtN(s.items)}</td><td class="small">${fmtDT(s.last_run_at)}</td><td class="small">${s.last_ok_at ? fmtDT(s.last_ok_at) : '<span class="text-secondary">never</span>'}</td><td class="small text-secondary">${E(s.reason || '')}</td></tr>`), ['Category', 'Last result', 'Items', 'Last run', 'Last success', 'Note'])
    : '<div class="text-secondary p-3">No scan report yet. Collector 2.3.0 and Scan-Inventory.ps1 send one with every scan.</div>')
    + (runs.length ? `<div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Recent scans</div>` + list(runs.map(r => `<tr><td class="small">${fmtDT(r.received_at)}</td><td>${E(r.agent_type)}${r.agent_version ? ' ' + E(r.agent_version) : ''}</td><td>${E(r.preset || '')}</td><td>${scanPill(r.status)}</td><td>${fmtN(r.items)}</td><td class="small">${r.duration_ms ? (r.duration_ms / 1000).toFixed(1) + ' s' : ''}</td></tr>`), ['When', 'Sent by', 'Preset', 'Result', 'Items', 'Duration']) : '');
  const names = { details: 'Details', finance: 'Contracts & financial', baseline: `Managed vs Discovered${+(asset.deviations || 0) ? ' (' + asset.deviations + ')' : ''}`, hardware: 'Hardware', software: `Software (${d.software.filter(s => +s.is_active).length})`, patches: `Updates (${d.patches.length})`, security: 'Security', network: 'Network', services: `Services${svc.length ? ' (' + svc.filter(x => +x.is_active).length + ')' : ''}`, certificates: `Certificates${certs.length ? ' (' + certs.filter(x => +x.is_active).length + ')' : ''}`, scans: 'Scans' };
  const agent = !!asset.collector_id;   // AI tabs only exist for devices that have an agent
  if (agent) { names.ai = 'AI details'; names.events = 'AI usage events'; }
  if (cts.length) names.containers = `Containers (${cts.length})`;
  names.dependencies = 'Dependencies'; if (can('services.read')) names.bservices = 'Business services'; if (can('assets.security.read')) names.connections = 'Connections';
  { names.lifecycle = 'Lifecycle'; names.relationships = 'Relationships'; names.attachments = 'Documents'; if (can('assets.identity.read')) names.accounts = 'Accounts'; if (can('audit.read')) names.history = 'History'; }
  const aiName = asset.computer_name || asset.hostname; let aiHist = null;
  const empty = '<div class="text-secondary p-3">Nothing reported yet. The collector sends a snapshot once a day, or upload a scan file.</div>';
  // Tabs are grouped (Overview, Hardware and software, Security, Operations, AI, Records); a role only sees the tabs it may use, and empty groups drop out.
  const GROUPS = [['Overview', ['details', 'baseline', 'finance']], ['Hardware & software', ['hardware', 'software', 'patches']], ['Security', ['security', 'services', 'certificates', 'network', 'connections']],
    ['Operations', ['scans', 'containers', 'dependencies', 'bservices', 'accounts']], ['AI', ['ai', 'events']], ['Records', ['lifecycle', 'relationships', 'attachments', 'history']]];
  const groups = GROUPS.map(([g, ks]) => [g, ks.filter(k => names[k])]).filter(([, ks]) => ks.length);
  const groupOf = k => Math.max(0, groups.findIndex(([, ks]) => ks.includes(k)));
  const firstTab = names[opts.tab] ? opts.tab : 'details';   // #asset/20/security opens Security; a tab this role cannot see falls back to Details
  const w = can('assets.write');
  const m = assetPageMount(`<i class="fa-solid fa-desktop me-2 text-info"></i>${E(asset.hostname)}`,
    `<div id="invBody"></div>`,
    `${w ? '<button class="btn btn-sm btn-info" id="invEdit" type="button"><i class="fa-solid fa-pen"></i> Edit details</button>' : ''}${w && asset.collector_id ? '<button class="btn btn-sm btn-outline-info" id="invScan" type="button" title="Ask the agent on this device to scan at its next check-in"><i class="fa-solid fa-satellite-dish"></i> Scan now</button>' : ''}${w ? '<button class="btn btn-sm btn-outline-info" id="invUp" type="button"><i class="fa-solid fa-upload"></i> Upload scan file</button><input type="file" id="invFile" accept=".json" hidden>' : ''}`, `${hw ? `<div class="small text-secondary rec-scan">Last scan ${fmtDT(hw.scanned_at)} (${E(hw.source)})</div>` : ''}<ul class="nav nav-tabs mb-2" id="grpNav">${groups.map(([g], i) => `<li class="nav-item"><button class="nav-link" data-grp="${i}" type="button">${E(g)}</button></li>`).join('')}</ul><ul class="nav nav-pills small mb-3" id="subNav"></ul>`);
  const show = k => {
    const gi = groupOf(k), ks = groups[gi][1], sub = $('#subNav', m.el);
    m.el.querySelectorAll('[data-grp]').forEach(b => b.classList.toggle('active', +b.dataset.grp === gi));
    sub.hidden = ks.length < 2;
    sub.innerHTML = ks.map(x => `<li class="nav-item"><button class="nav-link py-1 ${x === k ? 'active' : ''}" data-itab="${x}" type="button">${names[x]}</button></li>`).join('');
    sub.querySelectorAll('[data-itab]').forEach(b => b.onclick = () => show(b.dataset.itab));
    history.replaceState(null, '', `#asset/${asset.id}/${k}`); S.curHash = location.hash;   // the tab is part of the address; no history entry per tab
    const body = $('#invBody', m.el); body.innerHTML = tabs[k] || empty;
    if (k === 'ai') { body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>'; (aiHist ? Promise.resolve(aiHist) : api('GET', 'workstations/history?name=' + encodeURIComponent(aiName))).then(h => { aiHist = h; if (m.el.querySelector('[data-itab=ai].active')) wsAiPanel(body, h); }).catch(e => toast(e.message, 'danger')); }
    if (k === 'finance') assetFinanceTab(body, asset);
    if (k === 'baseline') assetBaselineTab(body, asset);
    if (k === 'dependencies') assetDepsTab(body, asset);
    if (k === 'bservices') assetBServicesTab(body, asset);
    if (k === 'connections') assetConnectionsTab(body, asset);
    if (k === 'accounts') assetAccountsTab(body, asset);
    if (['lifecycle', 'relationships', 'attachments', 'history'].includes(k)) assetRecordTab(k, body, asset, () => show(k));
    if (k === 'events') { body.innerHTML = ''; activityPanel(body, { computer: aiName }).catch(e => toast(e.message, 'danger')); }
    if (k === 'services' && $('#svcQ', m.el)) {
      const draw = () => { const q = $('#svcQ', m.el).value.toLowerCase(); const rows = svc.filter(s => !q || (s.name + ' ' + (s.display_name || '') + ' ' + (s.run_as || '')).toLowerCase().includes(q)).slice(0, 500);
        $('#svcList', m.el).innerHTML = list(rows.map(s => `<tr class="${+s.is_active ? '' : 'text-secondary'}"><td>${E(s.display_name || s.name)}<div class="small text-secondary mono">${E(s.name)}${+s.is_active ? '' : ' &middot; REMOVED'}</div></td><td><span class="pill ${s.state === 'Running' ? 'p-ok' : 'p-mute'}">${E(s.state || '')}</span></td><td class="small">${E(s.start_mode || '')}</td><td class="small">${E(s.run_as || '')}</td></tr>`), ['Service', 'State', 'Starts', 'Runs as']) || '<div class="text-secondary">No service matches.</div>'; };
      $('#svcQ', m.el).oninput = draw; draw();
    }
    if (k === 'software') {
      const draw = () => { const q = $('#invSw', m.el).value.toLowerCase(); const rows = d.software.filter(s => !q || (s.name + ' ' + (s.publisher || '')).toLowerCase().includes(q)).slice(0, 400);
        $('#invSwList', m.el).innerHTML = list(rows.map(s => `<tr class="${+s.is_active ? '' : 'text-secondary'}"><td>${E(s.name)}${+s.is_active ? '' : ' <span class="pill p-mute">REMOVED</span>'}</td><td>${E(s.version)}</td><td>${E(s.publisher || '')}</td></tr>`), ['Name', 'Version', 'Publisher']) || '<div class="text-secondary">No software matches.</div>'; };
      $('#invSw', m.el).oninput = draw; draw();
    }
  };
  m.el.querySelectorAll('[data-grp]').forEach(b => b.onclick = () => show(groups[+b.dataset.grp][1][0]));
  show(firstTab);
  if (w) $('#invEdit', m.el).onclick = () => { location.hash = '#asset/' + asset.id + '/edit'; };
  if ($('#invScan', m.el)) $('#invScan', m.el).onclick = async () => {
    try { await api('POST', `assets/${asset.id}/scan-now`); toast('Scan requested. The agent scans at its next check-in (usually within 15 minutes).', 'success'); d.scan_requested_at = new Date().toISOString(); tabs.scans = scanBanner() + tabs.scans.replace(/^<div class="alert[\s\S]*?<\/div>/, ''); if (m.el.querySelector('[data-itab=scans].active')) show('scans'); }
    catch (e) { toast(e.message, 'danger'); }
  };
  if (w) {
    $('#invUp', m.el).onclick = () => $('#invFile', m.el).click();
    $('#invFile', m.el).onchange = async e => { const f = e.target.files[0]; if (!f) return; const x = await uploadScan(f, asset.id); if (x) assetRecord(); };
  }
}

/** Uploads one scan file (JSON). assetId optional: without it the server matches by serial number, machine GUID, then host name. */
async function uploadScan(file, assetId) {
  const fd = new FormData(); fd.append('file', file); if (assetId) fd.append('asset_id', assetId);
  const r = await act(async () => {
    const x = await fetch(`${BASE}/api/v1/console/assets/inventory/upload`, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-Token': S.csrf }, credentials: 'same-origin', body: fd });
    if (x.status === 401) { location.href = BASE + '/login'; throw new Error('signed out'); }
    const j = await x.json().catch(() => ({})); if (!x.ok) throw new Error(j.error?.message || 'Upload failed'); return j;
  });
  if (r) toast(`Scan attached to ${r.data.hostname} (${r.data.software} software, ${r.data.patches} updates)`, 'success');
  return r;
}
