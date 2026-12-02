'use strict';
/**
 * Assets & Workstations: one register of every device. A device found by an agent also shows its observed AI activity.
 * Replaces the former Workstations page (same columns, history, event log, mapping and delete actions).
 * Depends on helpers from ui.js / app.js / grid.js (DataGrid, formModal, wsHistory, openComputerEvents, deleteCollectors) at call time.
 */
const ASSET_STATE = { managed: ['p-ok', 'MANAGED'], discovered: ['p-warn', 'DISCOVERED'], ignored: ['p-mute', 'IGNORED'] };
const ASSET_SOURCE = { agent: ['p-info', 'AGENT'], network: ['p-vio', 'NETWORK'], imported: ['p-mute', 'IMPORTED'] };
const AGENT_PILL = { authorized: 'p-ok', pending: 'p-warn', suspended: 'p-mute', revoked: 'p-bad' };

async function assetsView() {
  const d = await api('GET', 'assets');
  const tab = S.assetTab || 'all', sum = d.summary, w = can('assets.write'), dlt = can('collectors.delete');
  const rows = d.assets.filter(r => tab === 'all' || r.state === tab);
  const tabBtn = (k, label, n) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-atab="${k}" type="button">${label} <span class="pill p-mute">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('Assets &amp; Workstations',
    'Every device in one list. Devices with an agent also show their observed AI activity (last 30 days). Computer name is the identifier; no Windows usernames are collected.') + DISCLAIMER + `
    <ul class="nav nav-tabs mb-3">${tabBtn('all', 'All', sum.managed + sum.discovered)}${tabBtn('managed', 'Managed', sum.managed)}${tabBtn('discovered', 'Discovered', sum.discovered)}</ul>
    <div class="card"><div id="assetGrid"></div></div>`;
  document.querySelectorAll('[data-atab]').forEach(b => b.onclick = () => { S.assetTab = b.dataset.atab; assetsView(); });

  const edit = r => formModal({ title: `Edit ${r.hostname}`, icon: 'fa-desktop', values: r,
    note: 'Department mapping groups this device in adoption analytics. The host name comes from the device and cannot be edited.' + (d.pii ? ' Name and email are personal data: they are only shown to roles allowed to see them, and changes are logged without the values.' : ''),
    fields: [{ name: 'hostname', label: 'Host name', readonly: true, col: 6 }, { name: 'asset_type', label: 'Type', col: 6, maxlength: 40 },
      { name: 'department', label: 'Department', col: 6, maxlength: 100 }, { name: 'business_unit', label: 'Business unit', col: 6, maxlength: 100 },
      { name: 'employee_reference', label: 'Employee / asset reference', maxlength: 100 }]
      .concat(d.pii ? [{ name: 'employee_name', label: 'Employee name', col: 6, maxlength: 150 }, { name: 'employee_email', label: 'Employee email', type: 'email', col: 6, maxlength: 190 }] : []),
    save: v => api('POST', 'assets/' + r.id, v), done: () => { toast('Asset updated', 'success'); assetsView(); } });

  const withAgent = rs => rs.filter(r => r.collector_id);
  const cols = [
    { key: 'hostname', label: 'Asset', filter: 'text', render: r => `<span class="fw-semibold text-white">${E(r.hostname)}</span><div class="small text-secondary">${E(r.asset_type)}${r.serial_number ? ' &middot; <span class="mono">' + E(r.serial_number) + '</span>' : ''}</div>` },
    { key: 'department', label: 'Department', filter: 'select', text: r => r.department || 'Unmapped', render: r => E(r.department) || '<span class="text-secondary">unmapped</span>' },
    { key: 'state', label: 'State', filter: 'select', render: r => `<span class="pill ${ASSET_STATE[r.state][0]}">${ASSET_STATE[r.state][1]}</span>` },
    { key: 'source', label: 'Found by', filter: 'select', render: r => `<span class="pill ${ASSET_SOURCE[r.source][0]}">${ASSET_SOURCE[r.source][1]}</span>` },
    { key: 'collector_status', label: 'Agent', filter: 'select', text: r => r.collector_status || 'no agent', render: r => r.collector_id ? `<span class="pill ${AGENT_PILL[r.collector_status] || 'p-mute'}">${E(r.collector_status).toUpperCase()}</span>` : '<span class="pill p-mute">NO AGENT</span>' }];
  if (d.pii) cols.push({ key: 'employee_name', label: 'Employee', text: r => [r.employee_name, r.employee_email].filter(Boolean).join(' '), render: r => r.employee_name || r.employee_email ? `${E(r.employee_name || '')}<div class="small text-secondary">${E(r.employee_email || '')}</div>` : '<span class="text-secondary">-</span>' });
  const num = (key, label, fmt) => ({ key, label, num: true, render: r => r.collector_id ? (fmt ? fmt(r) : fmtN(r[key])) : '<span class="text-secondary" title="No agent, so AI use here is not observed">-</span>' });
  cols.push(num('services_30d', 'AI services'), num('events_30d', 'Events'), num('shadow_events_30d', 'Shadow events'), num('active_days_30d', 'Active days'),
    { key: 'last_event', label: 'Last event', nowrap: true, render: r => r.collector_id ? `<span class="small">${fmtDT(r.last_event)}</span>` : '<span class="text-secondary">-</span>' });

  new DataGrid({ el: '#assetGrid', id: 'assets', rows, rowKey: 'id', exportName: 'assets', sort: { key: 'events_30d', dir: 'desc' },
    onRowClick: r => r.collector_id ? wsHistory(r.hostname, r) : (w ? edit(r) : null), columns: cols,
    empty: tab === 'all' ? 'No devices yet. Install the collector on a Windows PC to register it.' : 'No devices in this view.',
    actions: r => [].concat(r.collector_id ? [{ inline: true, key: 'history', label: 'View history', icon: 'fa-eye' }, { inline: true, key: 'events', label: 'View event log', icon: 'fa-list' }] : [],
      w ? [{ inline: true, key: 'edit', label: 'Edit details', icon: 'fa-pen' }] : [],
      dlt && r.collector_id ? [{ key: 'clear', label: 'Clear collected data', icon: 'fa-eraser' }, { inline: true, key: 'delete', label: 'Delete agent', icon: 'fa-trash', danger: true }] : []),
    onAction: async (k, r) => { if (k === 'history') wsHistory(r.hostname, r); else if (k === 'events') openComputerEvents(r.hostname); else if (k === 'edit') edit(r); else if (await deleteCollectors([r], k === 'clear')) assetsView(); },
    bulk: dlt ? [{ label: 'Clear collected data', icon: 'fa-eraser', fn: async rs => { rs = withAgent(rs); if (rs.length && await deleteCollectors(rs, true)) assetsView(); } },
      { label: 'Delete agents', icon: 'fa-trash', danger: true, fn: async rs => { rs = withAgent(rs); if (rs.length && await deleteCollectors(rs, false)) assetsView(); } }] : null });
}
