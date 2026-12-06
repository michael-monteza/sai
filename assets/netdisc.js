'use strict';
/* Network discovery page (administrators): approved address ranges with a recorded authorization, and the hosts the discovery agent found.
   Uses helpers from ui.js / grid.js (api, act, toast, formModal, confirmModal, DataGrid, pageHead, E, fmtN, fmtDT). */

function scopeForm(s) {
  formPage({ title: s ? 'Edit approved range' : 'Approve a range to scan', icon: 'fa-satellite-dish', sub: 'Network discovery', back: formBack('#netdisc'), backLabel: 'Back to Network discovery', values: s || { rate_per_sec: 20, enabled: 1 },
    fields: [{ name: 'name', label: 'Name', required: true, maxlength: 100, placeholder: 'Head office LAN' },
      s ? { name: 'cidr', label: 'Range', readonly: true, col: 6 } : { name: 'cidr', label: 'Range (private network, /20 to /30)', required: true, col: 6, maxlength: 18, placeholder: '10.1.2.0/24' },
      { name: 'rate_per_sec', label: 'Probes per second (1 to 100)', type: 'number', col: 3 },
      { name: 'enabled', label: 'Enabled', type: 'select', col: 3, options: [[1, 'Yes'], [0, 'No (paused)']] },
      { name: 'authorization_note', label: 'Authorization (who approved scanning this network, and when or why)', required: true, maxlength: 500, placeholder: 'Approved by the IT manager, ticket 1234, 3 December' }],
    note: 'Scanning a network you do not manage may be unlawful. Only approve ranges you are allowed to scan. The range cannot be edited later: approve a new one instead.',
    save: v => api('POST', s ? 'assets/network/scopes/' + s.id : 'assets/network/scopes', { ...v, enabled: +v.enabled === 1 }), done: () => { toast('Range saved', 'success'); } });
}
FORMS.range = async arg => {
  const sr = await api('GET', 'assets/network/scopes'), s = arg ? sr.data.find(x => +x.id === +arg) : null;
  if (arg && !s) { toast('Range not found', 'danger'); leaveTo('#netdisc'); return; }
  scopeForm(s);
};

async function netdiscView() {
  const [sr, hr] = await Promise.all([act(() => api('GET', 'assets/network/scopes')), act(() => api('GET', 'assets/network/hosts'))]); if (!sr || !hr) return;
  $('#view').innerHTML = pageHead('Network discovery', 'Finds devices that have no collector. Ranges must be approved here first; the discovery agent (Discover-Network.ps1) only scans approved ranges.',
    '<button class="btn btn-sm btn-info" id="nsNew"><i class="fa-solid fa-plus"></i> Approve a range</button>') +
    `<div class="alert alert-info small py-2">Run <span class="mono">Discover-Network.ps1</span> from <b>one</b> designated host with a token created under Integrations (&ldquo;Network discovery agent&rdquo;). It probes live hosts, open TCP ports and HTTPS certificates only, never logs in, and never scans outside an approved range. Unknown devices appear as <b>Discovered</b> assets for you to review.</div>
     <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-2">Approved ranges</div><div class="card mb-3"><div id="nsGrid"></div></div>
     <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-2">Hosts found (${fmtN(hr.data.length)})</div><div class="card"><div id="nhGrid"></div></div>`;
  const reload = () => netdiscView();
  $('#nsNew').onclick = () => openForm('range');
  new DataGrid({ el: '#nsGrid', id: 'netscopes', rows: sr.data, rowKey: 'id', exportName: 'network-ranges', sort: { key: 'name', dir: 'asc' }, empty: 'No range approved yet.',
    columns: [{ key: 'name', label: 'Name', filter: 'text', render: s => `<span class="fw-semibold text-white">${E(s.name)}</span>` }, { key: 'cidr', label: 'Range', render: s => `<span class="mono">${E(s.cidr)}</span>` },
      { key: 'enabled', label: 'State', render: s => +s.enabled ? '<span class="pill p-ok">ENABLED</span>' : '<span class="pill p-mute">PAUSED</span>' }, { key: 'rate_per_sec', label: 'Per second', num: true },
      { key: 'authorization_note', label: 'Authorization', render: s => `${E(s.authorization_note)}<div class="small text-secondary">${E(s.authorized_by)} &middot; ${fmtDT(s.authorized_at)}</div>` },
      { key: 'last_run_at', label: 'Last scan', render: s => s.last_run_at ? `${fmtDT(s.last_run_at)}<div class="small text-secondary">${fmtN(s.last_hosts)} host(s)</div>` : '<span class="text-secondary">never</span>' }],
    actions: () => [{ inline: true, key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Remove approval', icon: 'fa-trash', danger: true }],
    onAction: async (k, s) => {
      if (k === 'edit') openForm('range', s.id);
      else if (await confirmModal({ title: 'Remove approval', icon: 'fa-trash', danger: true, button: 'Remove', body: `<p class="small mb-0">The agent will stop scanning <b>${E(s.cidr)}</b>. Hosts already found stay in the register.</p>` })) { if (await act(() => api('DELETE', 'assets/network/scopes/' + s.id))) { toast('Approval removed', 'success'); reload(); } }
    } });
  new DataGrid({ el: '#nhGrid', id: 'nethosts', rows: hr.data, rowKey: 'id', exportName: 'network-hosts', sort: { key: 'ip', dir: 'asc' }, empty: 'Nothing found yet.',
    columns: [{ key: 'ip', label: 'Address', filter: 'text', render: h => `<span class="mono">${E(h.ip)}</span>` }, { key: 'hostname', label: 'DNS name', filter: 'text', render: h => E(h.hostname || '') },
      { key: 'mac', label: 'MAC', render: h => `<span class="mono small">${E(h.mac || '')}</span>` },
      { key: 'asset_name', label: 'Device', filter: 'text', render: h => h.asset_id ? `<a href="#asset/${h.asset_id}">${E(h.asset_name)}</a> <span class="pill ${h.asset_state === 'managed' ? 'p-ok' : 'p-warn'}">${E(String(h.asset_state).toUpperCase())}</span>` : '' },
      { key: 'open_ports', label: 'Open ports', text: h => h.open_ports.map(p => p.port).join(' '), render: h => `<span class="mono small">${E(h.open_ports.map(p => p.port).join(', '))}</span>` },
      { key: 'tls', label: 'HTTPS certificate', text: h => h.tls.map(c => c.subject).join(' '), render: h => h.tls.map(c => `<div class="small">${E(c.subject || '')} <span class="text-secondary">until ${E(c.not_after || '?')}</span></div>`).join('') },
      { key: 'last_seen', label: 'Last seen', render: h => fmtDT(h.last_seen) }] });
}
TABS.netdisc = netdiscView;
