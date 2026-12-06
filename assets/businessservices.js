/* Business services: services > applications > components, the devices that run them (by role), a map, and the impact / single-point-of-failure check. */
const BS_CRIT = { low: 'p-mute', medium: 'p-info', high: 'p-warn', critical: 'p-bad' };
const bsPill = (c, t) => `<span class="pill ${BS_CRIT[c] || 'p-mute'}">${E(t || c).toUpperCase()}</span>`;
const LEVEL_PILL = { outage: ['p-bad', 'OUTAGE'], degraded: ['p-warn', 'DEGRADED'], indirect: ['p-info', 'INDIRECT'] };

async function bservicesView() {
  const d = await api('GET', 'bservices'), w = can('services.write');
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-diagram-project text-info"></i> Business services',
    'The services your business runs, the applications and components inside them, and the devices that run each one. A device that is the only one in its role is a single point of failure.',
    `<a class="btn btn-sm btn-outline-secondary" href="${dl('bservices/export')}"><i class="fa-solid fa-file-arrow-down"></i> Export CSV</a> ${w ? addBtn('Add service', 'bsAdd') : ''}`) + '<div class="card"><div id="bsGrid"></div></div>';
  new DataGrid({ el: '#bsGrid', id: 'bservices', rows: d.data, rowKey: 'id', exportName: 'business-services', sort: { key: 'name', dir: 'asc' }, onRowClick: r => { location.hash = '#bservice/' + r.id; },
    empty: 'No business services yet. Add one, then bind devices to it from here or from Discovered Services.',
    columns: [{ key: 'name', label: 'Service', filter: 'text', render: r => `<b class="text-white">${E(r.name)}</b>${r.parent_name ? `<div class="small text-secondary">in ${E(r.parent_name)}</div>` : ''}` },
      { key: 'kind', label: 'Kind', filter: 'select', text: r => d.kinds[r.kind], render: r => E(d.kinds[r.kind]) },
      { key: 'criticality', label: 'Criticality', filter: 'select', text: r => d.criticality[r.criticality], render: r => bsPill(r.criticality, d.criticality[r.criticality]) },
      { key: 'owner', label: 'Owner', render: r => E(r.owner) || '<span class="text-secondary">-</span>' }, { key: 'devices_total', label: 'Devices', num: true },
      { key: 'spof', label: 'Single points of failure', num: true, render: r => +r.spof ? `<span class="pill p-bad">${r.spof}</span>` : '<span class="text-secondary">0</span>' }] });
  if ($('#bsAdd')) $('#bsAdd').onclick = () => openForm('bservice', '');
}
TABS.bservices = bservicesView;

FORMS.bservice = async arg => {
  const d = await api('GET', 'bservices'), cur = arg ? d.data.find(x => +x.id === +arg) : null;
  if (arg && !cur) { toast('Service not found', 'danger'); leaveTo('#bservices'); return; }
  return formPage({ title: cur ? `Edit ${cur.name}` : 'Add service', icon: 'fa-diagram-project', sub: 'Business services', back: formBack('#bservices'), backLabel: 'Back to Business services', values: cur || { kind: 'service', criticality: 'medium' },
    fields: [{ name: 'name', label: 'Name', required: true, maxlength: 150, col: 8 }, { name: 'kind', label: 'Kind', type: 'select', col: 4, options: Object.entries(d.kinds) },
      { name: 'criticality', label: 'Criticality', type: 'select', col: 4, options: Object.entries(d.criticality) },
      { name: 'parent_id', label: 'Part of', type: 'select', col: 4, options: [['', '- top level -']].concat(d.data.filter(x => !cur || +x.id !== +cur.id).map(x => [x.id, x.name])) },
      { name: 'owner', label: 'Owner', maxlength: 150, col: 4 }, { name: 'description', label: 'Description', maxlength: 500 }],
    save: v => api('POST', cur ? 'bservices/' + cur.id : 'bservices', { ...v, parent_id: v.parent_id === '' ? null : +v.parent_id }),
    done: r => { toast(cur ? 'Service updated' : 'Service added', 'success'); return cur ? '#bservice/' + cur.id : '#bservice/' + r.id; } });
};

/** SVG map: the service on top, one column per role, the devices below; single points of failure in red, observed dependencies as lines. */
function bsMapSvg(m) {
  const roles = [...new Set(m.devices.map(x => x.role))], colW = 190, rowH = 52, W = Math.max(380, roles.length * colW + 20), pos = {};
  const byRole = r => [...new Map(m.devices.filter(x => x.role === r).map(x => [x.asset_id, x])).values()];
  const H = 130 + Math.max(1, ...roles.map(r => byRole(r).length)) * rowH;
  let s = `<rect x="${W / 2 - 110}" y="8" width="220" height="34" rx="8" fill="#2d307a"/><text x="${W / 2}" y="30" text-anchor="middle" fill="#fff" font-size="13" font-weight="600">${E(m.service.name)}</text>`;
  roles.forEach((r, i) => {
    const cx = 10 + i * colW + colW / 2;
    s += `<line x1="${W / 2}" y1="42" x2="${cx}" y2="72" stroke="#94a3b8"/><rect x="${cx - 70}" y="72" width="140" height="26" rx="13" fill="#e8eaf2"/><text x="${cx}" y="89" text-anchor="middle" font-size="12" fill="#1f2340">${E(m.roles[r] || r)}</text>`;
    byRole(r).forEach((x, j) => { const y = 112 + j * rowH; pos[x.asset_id] = pos[x.asset_id] || [cx, y + 17];
      s += `<line x1="${cx}" y1="98" x2="${cx}" y2="${y}" stroke="#cbd5e1"/><a href="#asset/${x.asset_id}"><rect x="${cx - 82}" y="${y}" width="164" height="36" rx="6" fill="#fff" stroke="${x.spof ? '#e11d48' : '#94a3b8'}" stroke-width="${x.spof ? 2 : 1}"/>
        <text x="${cx}" y="${y + 15}" text-anchor="middle" font-size="12" fill="#1f2340">${E(x.hostname)}</text><text x="${cx}" y="${y + 29}" text-anchor="middle" font-size="10" fill="${x.spof ? '#e11d48' : '#64748b'}">${x.spof ? 'single point of failure' : (x.port ? 'port ' + x.port : 'redundant')}</text></a>`; });
  });
  (m.dependencies || []).forEach(e => { if (pos[e.from] && pos[e.to]) s += `<path d="M${pos[e.from][0] + 86},${pos[e.from][1]} C${pos[e.from][0] + 130},${pos[e.from][1]} ${pos[e.to][0] + 130},${pos[e.to][1]} ${pos[e.to][0] + 86},${pos[e.to][1]}" fill="none" stroke="#ea7a1a" stroke-dasharray="4 3"><title>depends on${e.port ? ' (port ' + e.port + ')' : ''}</title></path>`; });
  return `<div class="table-responsive"><svg viewBox="0 0 ${W} ${H}" style="min-width:${W}px;max-width:100%" xmlns="http://www.w3.org/2000/svg">${s}</svg></div>`;
}

async function bserviceView() {
  const id = +(location.hash.split('/')[1] || 0), w = can('services.write'), dlt = can('services.delete');
  const [m, all, ass] = await Promise.all([api('GET', 'bservices/' + id), api('GET', 'bservices'), api('GET', 'assets')]);
  const s = m.service, back = '<a href="#bservices" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Business services</a>';
  const spofs = [...new Set(m.devices.filter(x => x.spof).map(x => x.hostname))];
  $('#view').innerHTML = back + pageHead(`<i class="fa-solid fa-diagram-project me-2 text-info"></i>${E(s.name)} ${bsPill(s.criticality, all.criticality[s.criticality])}`, `${E(all.kinds[s.kind])}${s.owner ? ' &middot; owner ' + E(s.owner) : ''}${s.description ? ' &middot; ' + E(s.description) : ''}`,
    `${w ? '<button class="btn btn-sm btn-outline-info" id="bsEdit"><i class="fa-solid fa-pen"></i> Edit</button>' : ''}${dlt ? ' <button class="btn btn-sm btn-outline-danger" id="bsDel"><i class="fa-solid fa-trash"></i> Delete</button>' : ''}`) +
    (spofs.length ? `<div class="alert alert-danger small py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i><b>${spofs.length} single point${spofs.length > 1 ? 's' : ''} of failure:</b> ${spofs.map(E).join(', ')} ${spofs.length > 1 ? 'are' : 'is'} the only device in ${spofs.length > 1 ? 'their roles' : 'its role'}.</div>` : '') +
    (m.children.length ? `<div class="mb-2 small">Contains: ${m.children.map(c => `<a class="pill p-info text-decoration-none me-1" href="#bservice/${c.id}">${E(c.name)}</a>`).join('')}</div>` : '') +
    `<div class="card p-3 mb-3"><h6>Map</h6>${m.devices.length ? bsMapSvg(m) : '<div class="text-secondary small">No devices yet. Add one below, or map discovered services from <a href="#services">Discovered Services</a>.</div>'}</div>
    <div class="card p-3"><h6>Devices</h6><div id="bsDevGrid"></div>
    ${w ? `<div class="row g-2 align-items-end border-top pt-2 mt-2"><div class="col-md-4"><label class="form-label small">Device</label><select id="bdA" class="form-select form-select-sm">${ass.assets.filter(a => a.state !== 'ignored').sort((a, b) => a.hostname.localeCompare(b.hostname)).map(a => `<option value="${a.id}">${E(a.hostname)}</option>`).join('')}</select></div>
      <div class="col-md-3"><label class="form-label small">Role</label><select id="bdR" class="form-select form-select-sm">${Object.entries(m.roles).map(([k, v]) => `<option value="${k}">${E(v)}</option>`).join('')}</select></div>
      <div class="col-md-2"><label class="form-label small">Port</label><input id="bdP" type="number" min="1" max="65535" class="form-control form-control-sm"></div>
      <div class="col-md-2"><label class="form-label small">Process</label><input id="bdPr" maxlength="100" class="form-control form-control-sm"></div>
      <div class="col-md-1"><button class="btn btn-sm btn-info w-100" id="bdAdd">Add</button></div></div>` : ''}</div>`;
  new DataGrid({ el: '#bsDevGrid', id: 'bsdev', rows: m.devices, rowKey: 'id', exportName: 'service-devices-' + s.name, empty: 'No devices bound.',
    columns: [{ key: 'hostname', label: 'Device', filter: 'text', render: r => `<a href="#asset/${r.asset_id}">${E(r.hostname)}</a>${+r.service_id !== id ? `<div class="small text-secondary">via ${E(r.service_name)}</div>` : ''}` },
      { key: 'role', label: 'Role', filter: 'select', text: r => m.roles[r.role] || r.role, render: r => E(m.roles[r.role] || r.role) }, { key: 'port', label: 'Port', num: true, render: r => r.port || '-' }, { key: 'process', label: 'Process', render: r => E(r.process) || '-' },
      { key: 'spof', label: 'Redundancy', filter: 'select', text: r => r.spof ? 'Single point of failure' : 'Redundant', render: r => r.spof ? '<span class="pill p-bad">SINGLE POINT OF FAILURE</span>' : '<span class="pill p-ok">REDUNDANT</span>' },
      { key: 'source', label: 'Added by', render: r => r.source === 'suggestion' ? 'Discovery' : 'Manual' }],
    actions: r => w && +r.service_id === id ? [{ inline: true, key: 'rm', label: 'Remove from this service', icon: 'fa-link-slash', danger: true }] : [],
    onAction: (k, r) => act(async () => { await api('POST', 'bservices/bindings/' + r.id + '/delete', {}); toast('Removed', 'success'); bserviceView(); }) });
  if ($('#bsEdit')) $('#bsEdit').onclick = () => openForm('bservice', id);
  if ($('#bsDel')) $('#bsDel').onclick = async () => { if (await confirmModal({ title: `Delete ${s.name}`, icon: 'fa-triangle-exclamation', danger: true, button: 'Delete service', body: '<p class="small">Its device links are removed. Services inside it move to the top level. Devices are not deleted.</p>' })) { if (await act(() => api('POST', `bservices/${id}/delete`, {}))) { toast('Service deleted', 'success'); location.hash = '#bservices'; } } };
  if ($('#bdAdd')) $('#bdAdd').onclick = () => act(async () => { await api('POST', `bservices/${id}/bindings`, { asset_id: +$('#bdA').value, role: $('#bdR').value, port: $('#bdP').value || null, process: $('#bdPr').value || null }); toast('Device added', 'success'); bserviceView(); });
}
TABS.bservice = bserviceView;

/** Asset record tab "Business services": what this device runs, what its failure would hit, open suggestions, and a quick add. */
async function assetBServicesTab(body, asset) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  const w = can('services.write'); let d, all;
  try { [d, all] = await Promise.all([api('GET', `assets/${asset.id}/bservices`), api('GET', 'bservices')]); } catch (e) { body.innerHTML = `<div class="text-danger p-3">${E(e.message)}</div>`; return; }
  const tbl = (head, rows) => `<table class="table table-sm"><thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows}</tbody></table>`;
  body.innerHTML = `<div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Runs for</div>
    ${d.bindings.length ? tbl(['Service', 'Role', 'Port', ''], d.bindings.map(b => `<tr><td><a href="#bservice/${b.service_id}">${E(b.service_name)}</a> ${bsPill(b.criticality)}</td><td>${E(d.roles[b.role] || b.role)}</td><td>${b.port || '-'}</td><td class="text-end">${w ? `<button class="btn btn-sm btn-outline-danger" data-ub="${b.id}"><i class="fa-solid fa-link-slash"></i></button>` : ''}</td></tr>`).join('')) : '<div class="text-secondary small mb-2">This device is not part of any business service yet.</div>'}
    ${w && all.data.length ? `<div class="row g-2 align-items-end mb-3"><div class="col-md-5"><select id="abS" class="form-select form-select-sm">${all.data.map(x => `<option value="${x.id}">${E(x.name)}</option>`).join('')}</select></div><div class="col-md-4"><select id="abR" class="form-select form-select-sm">${Object.entries(d.roles).map(([k, v]) => `<option value="${k}">${E(v)}</option>`).join('')}</select></div><div class="col-md-3"><button class="btn btn-sm btn-info w-100" id="abAdd">Add to service</button></div></div>` : ''}
    <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1 mt-3">If this device is down</div>
    ${d.impact.length ? tbl(['Service', 'Effect', 'Role / via'], d.impact.map(i => `<tr><td><a href="#bservice/${i.id}">${E(i.name)}</a> ${bsPill(i.criticality)}</td><td><span class="pill ${LEVEL_PILL[i.level][0]}">${LEVEL_PILL[i.level][1]}</span></td><td class="small">${i.via ? 'via ' + E(i.via) : E(d.roles[i.role] || i.role)}</td></tr>`).join('')) : '<div class="text-secondary small">No business service is affected, or none is mapped yet.</div>'}
    ${d.suggestions.length ? `<div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1 mt-3">Detected on this device</div>${tbl(['Service', 'Evidence', 'Status'], d.suggestions.map(x => `<tr><td>${E(x.label)}</td><td class="small">${E(x.evidence)}</td><td><span class="pill ${x.status === 'new' ? 'p-warn' : 'p-ok'}">${x.status === 'new' ? 'TO REVIEW' : 'ACCEPTED'}</span></td></tr>`).join(''))}` : ''}`;
  body.querySelectorAll('[data-ub]').forEach(b => b.onclick = () => act(async () => { await api('POST', 'bservices/bindings/' + b.dataset.ub + '/delete', {}); assetBServicesTab(body, asset); }));
  if ($('#abAdd', body)) $('#abAdd', body).onclick = () => act(async () => { await api('POST', `bservices/${$('#abS', body).value}/bindings`, { asset_id: asset.id, role: $('#abR', body).value }); toast('Added', 'success'); assetBServicesTab(body, asset); });
}

/** Discovered Services bulk action: accept the selected suggestions and bind their devices to one business service. */
async function mapSuggestionsToService(rs, after) {
  const all = await api('GET', 'bservices');
  if (!all.data.length) { toast('Create a business service first (Business services > Add service)', 'danger'); return; }
  const m = openPanel(`Add ${rs.length} detected service${rs.length > 1 ? 's' : ''} to a business service`, `<label class="form-label small">Business service</label><select id="msS" class="form-select form-select-sm">${all.data.map(x => `<option value="${x.id}">${E(x.name)}</option>`).join('')}</select><div class="small text-secondary mt-2">The suggestions are accepted and each device is bound with a role taken from the service type (database, web, ...). You can change roles afterwards.</div>`, '<button class="btn btn-info btn-sm" id="msGo">Accept and add</button>');
  $('#msGo', m.el).onclick = () => act(async () => { const r = await api('POST', 'bservices/map-suggestions', { ids: rs.map(x => x.id), service_id: +$('#msS', m.el).value }); m.close(); toast(`${r.bound} bound, ${r.already} already bound`, 'success'); after(); });
}
