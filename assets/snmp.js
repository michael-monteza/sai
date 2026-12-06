'use strict';
/* SNMP Devices: approved private ranges polled with a read-only community (SNMP v2c GET), and the devices that answered.
   Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN, fmtDT). */

/** #f/snmptarget/{id} edits a target; #f/snmptarget/new starts one. */
FORMS.snmptarget = async arg => {
  const d = await api('GET', 'snmp'), add = String(arg) === 'new', t = add ? null : d.targets.find(x => +x.id === +arg);
  if (!add && !t) { toast('Target not found', 'danger'); leaveTo('#snmp'); return; }
  formPage({ title: t ? 'Edit SNMP target' : 'New SNMP target', icon: 'fa-tower-broadcast', sub: 'SNMP Devices', back: formBack('#snmp'), backLabel: 'Back to SNMP Devices', values: t ? { ...t, enabled: !!+t.enabled, community: '' } : { port: 161, enabled: true },
    fields: [{ name: 'name', label: 'Name', required: true, col: 6, maxlength: 100 }, { name: 'cidr', label: 'Range (CIDR)', required: true, col: 4, placeholder: '10.1.2.0/24', help: 'A private IPv4 network from /20 to /30 written with its network address.' }, { name: 'port', label: 'Port', type: 'number', col: 2 },
      { name: 'community', label: 'Read-only community', type: 'password', col: 6, required: !t, help: t ? 'Leave empty to keep the stored one. It is kept encrypted and never shown again.' : 'Use a read-only community. It is kept encrypted and never shown again.' },
      { name: 'authorization_note', label: 'Who authorised polling this range', required: true, col: 6, maxlength: 500, placeholder: 'e.g. Network team, ticket 1234' }, { name: 'enabled', label: 'Enabled', type: 'checkbox', col: 3 }],
    note: 'Polling only reads (SNMP v2c GET); nothing is changed on a device. Devices that answer become or update assets; unknown ones are added as Discovered assets for review.',
    save: v => api('POST', t ? 'snmp/targets/' + t.id : 'snmp/targets', { ...v, enabled: !!v.enabled }), done: () => { toast('Target saved', 'success'); } });
};

async function snmpView() {
  const d = await api('GET', 'snmp'), w = can('assets.network.scan');
  $('#view').innerHTML = pageHead('SNMP Devices', 'Switches, routers, printers, UPS units and other devices that answer SNMP. Polling reads a few standard values (name, description, serial, uptime) with a read-only community. The job <code>php tools/snmp-poll.php</code> polls on a schedule.', w ? '<button class="btn btn-sm btn-info" id="sNew"><i class="fa-solid fa-plus"></i> New target</button>' : '') +
    '<div class="card mb-3"><div class="p-2 small text-uppercase text-info fw-semibold">Targets</div><div id="tGrid"></div></div><div class="card"><div class="p-2 small text-uppercase text-info fw-semibold">Devices that answered</div><div id="dGrid"></div></div>';
  if ($('#sNew')) $('#sNew').onclick = () => openForm('snmptarget', 'new');
  new DataGrid({ el: '#tGrid', id: 'snmp-targets', rows: d.targets, rowKey: 'id', exportName: 'snmp-targets', empty: 'No targets yet.',
    columns: [{ key: 'name', label: 'Target', filter: 'text' }, { key: 'cidr', label: 'Range', render: t => `<span class="mono">${E(t.cidr)}</span>` }, { key: 'enabled', label: 'On', render: t => +t.enabled ? 'Yes' : '<span class="text-secondary">No</span>' },
      { key: 'authorized_by', label: 'Authorised by', render: t => `${E(t.authorized_by)}<div class="small text-secondary">${E(t.authorization_note)}</div>` }, { key: 'last_run_at', label: 'Last polled', render: t => t.last_run_at ? fmtDT(t.last_run_at) : 'never' }, { key: 'devices', label: 'Devices', num: true }],
    actions: t => w ? [{ inline: true, key: 'run', label: 'Poll now', icon: 'fa-play' }, { key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [],
    onAction: async (k, t) => {
      if (k === 'edit') return openForm('snmptarget', t.id);
      if (k === 'run') { const r = await act(() => api('POST', `snmp/targets/${t.id}/run`, {})); if (r) { toast(`Found ${r.found}, new ${r.created}`, 'success'); snmpView(); } return; }
      if (await confirmModal({ title: 'Delete target', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(t.name)}</b> (${E(t.cidr)})? The devices and assets it found stay.</p>` }) && await act(() => api('POST', `snmp/targets/${t.id}/delete`, {}))) { toast('Target deleted', 'success'); snmpView(); }
    } });
  new DataGrid({ el: '#dGrid', id: 'snmp-devices', rows: d.devices, rowKey: 'id', exportName: 'snmp-devices', empty: 'Nothing has answered yet.',
    columns: [{ key: 'ip', label: 'Address', filter: 'text', render: x => `<span class="mono">${E(x.ip)}</span>` }, { key: 'sys_name', label: 'Name', filter: 'text', render: x => x.asset_id ? `<a href="#asset/${x.asset_id}">${E(x.sys_name || x.hostname || '#' + x.asset_id)}</a>` : E(x.sys_name || '') },
      { key: 'vendor', label: 'Vendor', filter: 'select', text: x => x.vendor || 'unknown', render: x => E(x.vendor || '') }, { key: 'sys_descr', label: 'Description', render: x => `<span class="small">${E((x.sys_descr || '').slice(0, 90))}</span>` },
      { key: 'serial', label: 'Serial', render: x => E(x.serial || '') }, { key: 'uptime_days', label: 'Up (days)', num: true, render: x => x.uptime_days ?? '' }, { key: 'target_name', label: 'Target', filter: 'select', text: x => x.target_name || 'none', render: x => E(x.target_name || '') }, { key: 'last_seen', label: 'Last answered', render: x => fmtDT(x.last_seen) }] });
}
TABS.snmp = snmpView;
