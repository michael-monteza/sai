/* Services discovery: services detected on devices from scan data (Windows services, listening ports, installed software, server roles).
   Nothing is final until a person accepts it. Dismissed suggestions stay dismissed. */
const SVC_CONF = { high: ['p-ok', 'HIGH'], medium: ['p-warn', 'MEDIUM'], low: ['p-mute', 'LOW'] };
async function servicesView() {
  const tab = S.svcTab || 'new', w = can('services.write');
  const [d, set] = await Promise.all([api('GET', 'services/suggestions'), api('GET', 'services/setting')]);
  const sum = d.summary, rows = d.data.filter(r => tab === 'all' ? true : r.status === tab);
  const tb = (k, label, n) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-st="${k}" type="button">${label} <span class="pill ${k === 'new' && n ? 'p-warn' : 'p-mute'}">${fmtN(n)}</span></button></li>`;
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-diagram-project text-info"></i> Discovered services',
    'Services that run on your devices, recognised from scans (Windows services, listening ports, installed software and, if switched on, server roles). Review each suggestion: accept what is real, dismiss what is not.',
    w ? '<button class="btn btn-sm btn-info" id="svRun"><i class="fa-solid fa-play"></i> Run detection now</button>' : '') +
    `<ul class="nav nav-tabs mb-2">${tb('new', 'To review', sum.new_count)}${tb('accepted', 'Accepted', sum.accepted)}${tb('dismissed', 'Dismissed', sum.dismissed)}</ul>
    <div class="card"><div id="svGrid"></div></div>
    <div class="card p-3 mt-3"><h6><i class="fa-solid fa-server me-2 text-info"></i>Server roles, shares and zones</h6>
      <p class="small text-secondary mb-2">Scans can also read installed Windows features, IIS sites, <b>share names</b> (not paths), DHCP scopes and DNS zones. This is off by default. When on, agents must be told to send it: set <code>"collectRoles": true</code> in the collector config, or run Scan-Inventory with <code>-IncludeRoles</code>. Switching it off deletes what was stored.</p>
      <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="svRoles" ${set.data.roles_enabled ? 'checked' : ''} ${w ? '' : 'disabled'}><label class="form-check-label" for="svRoles">Store server roles, shares and zones for this company</label></div></div>
    <div class="card p-3 mt-3"><h6><i class="fa-solid fa-book me-2 text-info"></i>Rule library</h6><div id="svRules" class="small text-secondary">Loading...</div></div>`;
  document.querySelectorAll('[data-st]').forEach(b => b.onclick = () => { S.svcTab = b.dataset.st; servicesView(); });
  const act1 = (action, rs) => act(async () => { await api('POST', 'services/suggestions/bulk', { action, ids: rs.map(r => r.id) }); toast(`${rs.length} ${action === 'accept' ? 'accepted' : action === 'dismiss' ? 'dismissed' : 'reopened'}`, 'success'); servicesView(); });
  new DataGrid({ el: '#svGrid', id: 'svc-suggestions', rows, rowKey: 'id', exportName: 'discovered-services', sort: { key: 'label', dir: 'asc' },
    empty: tab === 'new' ? 'Nothing to review. Suggestions appear after devices are scanned (Services and Ports categories, and software).' : 'Nothing here.',
    columns: [{ key: 'label', label: 'Service', filter: 'text', render: r => `<b class="text-white">${E(r.label)}</b>` }, { key: 'category', label: 'Category', filter: 'select' },
      { key: 'hostname', label: 'Device', filter: 'text', render: r => `<a href="#asset/${r.asset_id}">${E(r.hostname)}</a>` },
      { key: 'confidence', label: 'Confidence', filter: 'select', render: r => `<span class="pill ${SVC_CONF[r.confidence][0]}">${SVC_CONF[r.confidence][1]}</span>` },
      { key: 'evidence', label: 'Evidence', render: r => `<span class="small">${E(r.evidence)}</span>${+r.active ? '' : ' <span class="pill p-warn" title="The latest scan no longer shows this evidence">NOT SEEN</span>'}` },
      { key: 'last_seen', label: 'Last seen', nowrap: true, render: r => `<span class="small">${fmtDT(r.last_seen)}</span>` }],
    actions: r => w ? (r.status === 'new' ? [{ inline: true, key: 'accept', label: 'Accept', icon: 'fa-check' }, { inline: true, key: 'dismiss', label: 'Dismiss', icon: 'fa-xmark' }] : [{ inline: true, key: 'reopen', label: 'Move back to review', icon: 'fa-rotate-left' }]) : [],
    onAction: (k, r) => act1(k, [r]),
    bulk: w ? (tab === 'new' ? [{ label: 'Accept and add to a business service', icon: 'fa-diagram-project', fn: rs => mapSuggestionsToService(rs, servicesView) }, { label: 'Accept', icon: 'fa-check', fn: rs => act1('accept', rs) }, { label: 'Dismiss', icon: 'fa-xmark', fn: rs => act1('dismiss', rs) }] : [{ label: 'Move back to review', icon: 'fa-rotate-left', fn: rs => act1('reopen', rs) }]) : null });
  if ($('#svRun')) $('#svRun').onclick = () => act(async () => { const r = await api('POST', 'services/detect', {}); toast(`Detection done: ${r.new} new, ${r.updated} updated, ${r.removed} removed`, 'success'); servicesView(); });
  if ($('#svRoles')) $('#svRoles').onchange = e => act(async () => {
    if (!e.target.checked && !await confirmModal({ title: 'Stop storing server roles', icon: 'fa-triangle-exclamation', danger: true, button: 'Switch off and delete', body: '<p class="small">Stored roles, share names and DHCP/DNS data of this company will be deleted.</p>' })) { e.target.checked = true; return; }
    const r = await api('POST', 'services/setting', { roles_enabled: e.target.checked }); toast(r.data.roles_enabled ? 'Role collection is on' : `Role collection is off (${r.data.removed} stored item(s) deleted)`, 'success'); servicesView();
  });
  api('GET', 'services/rules').then(r => { const el = $('#svRules'); if (el) el.innerHTML = `<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Service</th><th>Category</th><th>Recognised by</th></tr></thead><tbody>${r.data.map(x => `<tr><td>${E(x.label)}</td><td>${E(x.category)}</td><td class="mono small">${E(x.signals.join(' | '))}</td></tr>`).join('')}</tbody></table></div>`; });
}
TABS.services = servicesView;
