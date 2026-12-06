'use strict';
/* IP Addresses (IPAM): subnets, the addresses seen in each, conflicts, free ranges and reservations. Addresses come from scans and network discovery.
   Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN). */

const ipamBack = () => formBack('#ipam');
const IP_STATE = { in_use: ['p-info', 'IN USE'], conflict: ['p-bad', 'CONFLICT'], reserved: ['p-vio', 'RESERVED'] };
const ipBar = s => `<div class="progress" style="height:6px;min-width:80px"><div class="progress-bar ${s.percent >= 100 ? 'bg-danger' : s.percent >= 90 ? 'bg-warning' : ''}" style="width:${Math.min(100, s.percent)}%"></div></div>`;

/** #f/subnet/{id} edits a subnet; #f/subnet/new starts one; #f/subnet/new-10.1.2.0_24 starts one with the network filled in. */
FORMS.subnet = async arg => {
  const [ov, lc] = await Promise.all([api('GET', 'ipam'), api('GET', 'locations').catch(() => ({ data: [] }))]), add = String(arg).startsWith('new');
  const s = add ? null : ov.subnets.find(x => +x.id === +arg);
  if (!add && !s) { toast('Subnet not found', 'danger'); leaveTo('#ipam'); return; }
  const pre = add && String(arg).length > 4 ? { cidr: String(arg).slice(4).replace('_', '/') } : {};
  formPage({ title: s ? 'Edit subnet' : 'New subnet', icon: 'fa-network-wired', sub: 'IP Addresses', back: ipamBack(), backLabel: 'Back to IP Addresses', values: s ? { ...s } : pre,
    fields: [{ name: 'name', label: 'Name', required: true, col: 6, maxlength: 100 }, { name: 'cidr', label: 'Network (CIDR)', required: true, col: 6, placeholder: '10.1.2.0/24', help: '/16 to /30, written with the network address.' },
      { name: 'site_id', label: 'Site', type: 'select', col: 4, options: [['', '(none)']].concat(lc.data.map(x => [x.id, x.name])) }, { name: 'vlan', label: 'VLAN', type: 'number', nullable: true, col: 2 }, { name: 'gateway', label: 'Gateway', col: 3, maxlength: 15 }, { name: 'purpose', label: 'Purpose', col: 3, maxlength: 100 },
      { name: 'dhcp_start', label: 'DHCP range: first', col: 3, maxlength: 15 }, { name: 'dhcp_end', label: 'DHCP range: last', col: 3, maxlength: 15 }, { name: 'notes', label: 'Notes', col: 6, maxlength: 300 }],
    save: v => api('POST', s ? 'ipam/subnets/' + s.id : 'ipam/subnets', v), done: () => { toast('Subnet saved', 'success'); } });
};

FORMS.ipreserve = async arg => {
  const [d, a] = await Promise.all([api('GET', 'ipam/subnets/' + arg), api('GET', 'assets')]), s = d.subnet;
  formPage({ title: `Reserve an address in ${s.name}`, icon: 'fa-lock', sub: 'IP Addresses', back: '#f/subnetview/' + arg, backLabel: 'Back to the subnet', values: { ip: d.free[0] ? d.free[0].from : '' },
    fields: [{ name: 'ip', label: 'Address', required: true, col: 5, maxlength: 15 }, { name: 'label', label: 'What it is for', required: true, col: 7, maxlength: 100, placeholder: 'e.g. Core switch, printer pool' },
      { name: 'asset_id', label: 'Device (optional)', type: 'select', options: [['', '(none)']].concat(a.assets.filter(x => x.state !== 'ignored').sort((x, y) => x.hostname.localeCompare(y.hostname)).map(x => [x.id, x.hostname])) }],
    note: 'A reservation documents a static or held address. It is refused when a scan sees a different device using that address.',
    save: v => api('POST', `ipam/subnets/${arg}/reserve`, { ...v, asset_id: v.asset_id || null }), done: () => { toast('Address reserved', 'success'); } });
};

FORMS.subnetview = async arg => {
  const d = await api('GET', 'ipam/subnets/' + arg), s = d.subnet, w = can('assets.write'), back = formBack('#ipam');
  const used = d.addresses.filter(x => x.state !== 'reserved').length;
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to IP Addresses</a>
    ${pageHead(`<i class="fa-solid fa-network-wired me-2 text-info"></i>${E(s.name)} <span class="mono small">${E(s.cidr)}</span>`, `${s.site_name ? E(s.site_name) + ', ' : ''}${s.vlan ? 'VLAN ' + s.vlan + ', ' : ''}${s.gateway ? 'gateway ' + E(s.gateway) + ', ' : ''}${fmtN(used)} address(es) seen of ${fmtN(s.usable)} usable, ${fmtN(d.free_count)} free`, w ? '<button class="btn btn-sm btn-info" id="ipRes"><i class="fa-solid fa-lock"></i> Reserve an address</button>' : '')}
    <div class="row g-3"><div class="col-lg-8"><div class="card"><div id="ipGrid"></div></div></div>
    <div class="col-lg-4"><div class="card p-3"><div class="small text-uppercase text-info fw-semibold mb-2">Free ranges</div>${d.free.length ? d.free.map(f => `<div class="small mono">${E(f.from)}${f.count > 1 ? ' - ' + E(f.to) : ''} <span class="text-secondary">(${fmtN(f.count)}${f.dhcp ? ', DHCP pool' : ''})</span></div>`).join('') : '<div class="small text-secondary">No free addresses.</div>'}${d.free_count > d.free.reduce((n, f) => n + f.count, 0) ? '<div class="small text-secondary mt-1">More free ranges exist than are listed.</div>' : ''}</div></div></div>`;
  if ($('#ipRes')) $('#ipRes').onclick = () => openForm('ipreserve', s.id);
  new DataGrid({ el: '#ipGrid', id: 'ip-' + s.id, rows: d.addresses.map(x => ({ ...x, host: x.entries.map(e => e.hostname).filter(Boolean)[0] || (x.reservation ? x.reservation.label : '') })), rowKey: 'ip', exportName: 'addresses-' + s.cidr.replace('/', '-'), empty: 'No addresses seen or reserved yet. Scans and network discovery fill this in.',
    columns: [{ key: 'ip', label: 'Address', filter: 'text', render: x => `<span class="mono">${E(x.ip)}</span>${x.dhcp ? ' <span class="pill p-mute">DHCP</span>' : ''}` }, { key: 'state', label: 'State', filter: 'select', text: x => IP_STATE[x.state][1], render: x => `<span class="pill ${IP_STATE[x.state][0]}">${IP_STATE[x.state][1]}</span>` },
      { key: 'host', label: 'Device / label', render: x => x.entries.length ? x.entries.map(e => e.asset_id ? `<a href="#asset/${e.asset_id}">${E(e.hostname || '#' + e.asset_id)}</a>` : E(e.hostname || e.mac || '?')).filter((v, i, a) => a.indexOf(v) === i).join(', ') + (x.reservation ? ` <span class="small text-secondary">${E(x.reservation.label)}</span>` : '') : E(x.reservation ? x.reservation.label : '') },
      { key: 'src', label: 'Seen by', render: x => [...new Set(x.entries.map(e => e.source === 'scan' ? 'scan' : 'discovery'))].join(', ') || '-' }],
    actions: x => w && x.reservation ? [{ inline: true, key: 'unres', label: 'Release', icon: 'fa-lock-open' }] : [],
    onAction: async (k, x) => { if (await act(() => api('POST', `ipam/reservations/${x.reservation.id}/delete`, {}))) { toast('Reservation released', 'success'); FORMS.subnetview(arg); } } });
};

async function ipamView() {
  const d = await api('GET', 'ipam'), w = can('assets.write');
  const tile = (label, n, cls) => `<div class="col-6 col-md-3"><div class="card p-3"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : ''}">${fmtN(n)}</div></div></div>`;
  $('#view').innerHTML = pageHead('IP Addresses', 'Subnets and the addresses seen in them. Addresses come from the adapters reported by scans and from network discovery; nothing here scans the network.', w ? '<button class="btn btn-sm btn-info" id="sNew"><i class="fa-solid fa-plus"></i> New subnet</button>' : '') +
    `<div class="row g-2 mb-3">${tile('Subnets', d.subnets.length, '')}${tile('Address conflicts', d.conflicts, 'text-danger')}${tile('Subnets 90% full or more', d.nearly_full, 'text-warning')}${tile('Addresses in no subnet', d.orphans.length, 'text-info')}</div><div class="card mb-3"><div id="sGrid"></div></div>
    ${d.orphans.length ? `<div class="card p-3"><div class="small text-uppercase text-info fw-semibold mb-2">Addresses in no subnet</div><div class="small text-secondary mb-2">Seen by scans or discovery but not inside any subnet above. Create the subnet to bring them under management.</div>
      ${[...new Set(d.orphans.map(o => o.suggest))].slice(0, 20).map(c => `<div class="small d-flex gap-2 align-items-center mb-1"><span class="mono">${E(c)}</span><span class="text-secondary">${d.orphans.filter(o => o.suggest === c).length} address(es)</span>${w ? `<a href="#f/subnet/new-${E(c.replace('/', '_'))}">Create subnet</a>` : ''}</div>`).join('')}</div>` : ''}`;
  if ($('#sNew')) $('#sNew').onclick = () => openForm('subnet', 'new');
  new DataGrid({ el: '#sGrid', id: 'ipam-subnets', rows: d.subnets, rowKey: 'id', exportName: 'subnets', sort: { key: 'cidr', dir: 'asc' }, empty: 'No subnets yet.', onRowClick: s => openForm('subnetview', s.id),
    columns: [{ key: 'name', label: 'Subnet', filter: 'text', render: s => `<span class="fw-semibold text-white">${E(s.name)}</span><div class="small text-secondary">${E(s.purpose || '')}</div>` }, { key: 'cidr', label: 'Network', render: s => `<span class="mono">${E(s.cidr)}</span>` },
      { key: 'site_name', label: 'Site', filter: 'select', text: s => s.site_name || 'none', render: s => E(s.site_name || '') || '-' }, { key: 'vlan', label: 'VLAN', num: true, render: s => s.vlan || '' },
      { key: 'percent', label: 'Use', num: true, render: s => `${ipBar(s)}<div class="small text-secondary">${fmtN(s.used)} seen${s.reserved ? ', ' + fmtN(s.reserved) + ' reserved' : ''} / ${fmtN(s.usable)}</div>` },
      { key: 'conflicts', label: 'Conflicts', num: true, render: s => s.conflicts ? `<span class="pill p-bad">${fmtN(s.conflicts)}</span>` : '0' }],
    actions: s => [{ inline: true, key: 'open', label: 'Open', icon: 'fa-folder-open' }, ...(w ? [{ key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [])],
    onAction: async (k, s) => {
      if (k === 'open') return openForm('subnetview', s.id); if (k === 'edit') return openForm('subnet', s.id);
      if (await confirmModal({ title: 'Delete subnet', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(s.name)}</b> (${E(s.cidr)})? Its reservations are removed. Addresses seen by scans are not affected.</p>` }) && await act(() => api('POST', `ipam/subnets/${s.id}/delete`, {}))) { toast('Subnet deleted', 'success'); ipamView(); }
    } });
}
TABS.ipam = ipamView;
