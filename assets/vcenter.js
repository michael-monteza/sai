'use strict';
/* VMware: vCenter targets (private https address, read-only account) and the hosts and virtual machines imported from them.
   Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN, fmtDT). */

/** #f/vctarget/{id} edits a vCenter; #f/vctarget/new adds one. */
FORMS.vctarget = async arg => {
  const d = await api('GET', 'vcenter'), add = String(arg) === 'new', t = add ? null : d.targets.find(x => +x.id === +arg);
  if (!add && !t) { toast('vCenter not found', 'danger'); leaveTo('#vcenter'); return; }
  formPage({ title: t ? 'Edit vCenter' : 'New vCenter', icon: 'fa-cloud', sub: 'VMware', back: formBack('#vcenter'), backLabel: 'Back to VMware', values: t ? { ...t, enabled: !!+t.enabled, verify_tls: !!+t.verify_tls, password: '' } : { enabled: true, verify_tls: true },
    fields: [{ name: 'name', label: 'Name', required: true, col: 5, maxlength: 100 }, { name: 'url', label: 'Address', required: true, col: 7, placeholder: 'https://vcenter.corp.local', help: 'https only, on a private network address.' },
      { name: 'username', label: 'Read-only user', required: true, col: 6, maxlength: 150, placeholder: 'svc-saip@vsphere.local' },
      { name: 'password', label: 'Password', type: 'password', col: 6, required: !t, help: t ? 'Leave empty to keep the stored one. It is kept encrypted and never shown again.' : 'It is kept encrypted and never shown again.' },
      { name: 'authorization_note', label: 'Who authorised reading this vCenter', required: true, col: 6, maxlength: 500, placeholder: 'e.g. Infrastructure team, ticket 1234' },
      { name: 'verify_tls', label: 'Check the certificate', type: 'checkbox', col: 3 }, { name: 'enabled', label: 'Enabled', type: 'checkbox', col: 3 }],
    note: 'Only reads: the import logs in, lists hosts and virtual machines (vSphere 7.0 or later) and logs out. Give it a read-only role. Machines become or match assets (by MAC address, then name) and each host is linked as the parent of its machines.',
    save: v => api('POST', t ? 'vcenter/targets/' + t.id : 'vcenter/targets', { ...v, enabled: !!v.enabled, verify_tls: !!v.verify_tls }), done: () => { toast('vCenter saved', 'success'); } });
};

async function vcenterView() {
  const d = await api('GET', 'vcenter'), w = can('assets.network.scan');
  $('#view').innerHTML = pageHead('VMware', 'Hosts and virtual machines read from vCenter through its read-only REST API. They become assets, and each host is linked as the parent of its machines (see Dependencies and the Asset Map). The job <code>php tools/vcenter-poll.php</code> imports on a schedule.', w ? '<button class="btn btn-sm btn-info" id="vNew"><i class="fa-solid fa-plus"></i> New vCenter</button>' : '') +
    '<div class="card mb-3"><div class="p-2 small text-uppercase text-info fw-semibold">vCenters</div><div id="vtGrid"></div></div><div class="card"><div class="p-2 small text-uppercase text-info fw-semibold">Hosts and virtual machines</div><div id="voGrid"></div></div>';
  if ($('#vNew')) $('#vNew').onclick = () => openForm('vctarget', 'new');
  new DataGrid({ el: '#vtGrid', id: 'vc-targets', rows: d.targets, rowKey: 'id', exportName: 'vcenters', empty: 'No vCenter yet.',
    columns: [{ key: 'name', label: 'Name', filter: 'text' }, { key: 'url', label: 'Address', render: t => `<span class="mono">${E(t.url)}</span>` }, { key: 'enabled', label: 'On', render: t => +t.enabled ? 'Yes' : '<span class="text-secondary">No</span>' },
      { key: 'authorized_by', label: 'Authorised by', render: t => `${E(t.authorized_by)}<div class="small text-secondary">${E(t.authorization_note)}</div>` },
      { key: 'last_status', label: 'Last import', render: t => !t.last_run_at ? 'never' : (t.last_status === 'ok' ? `${fmtDT(t.last_run_at)}<div class="small text-secondary">${+t.last_hosts} hosts, ${+t.last_vms} VMs</div>` : `<span class="text-danger">Failed</span> ${fmtDT(t.last_run_at)}<div class="small text-danger">${E(t.last_error || '')}</div>`) }],
    actions: t => w ? [{ inline: true, key: 'run', label: 'Import now', icon: 'fa-play' }, { key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [],
    onAction: async (k, t) => {
      if (k === 'edit') return openForm('vctarget', t.id);
      if (k === 'run') { const r = await act(() => api('POST', `vcenter/targets/${t.id}/run`, {})); if (r) toast(`${r.hosts} hosts, ${r.vms} VMs, new ${r.created}, links ${r.linked}`, 'success'); vcenterView(); return; }
      if (await confirmModal({ title: 'Delete vCenter', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(t.name)}</b>? The assets and links it created stay.</p>` }) && await act(() => api('POST', `vcenter/targets/${t.id}/delete`, {}))) { toast('vCenter deleted', 'success'); vcenterView(); }
    } });
  new DataGrid({ el: '#voGrid', id: 'vc-objects', rows: d.objects, rowKey: 'id', exportName: 'vmware-objects', empty: 'Nothing imported yet.',
    columns: [{ key: 'kind', label: 'Kind', filter: 'select', text: o => o.kind === 'host' ? 'Host' : 'Virtual machine', render: o => o.kind === 'host' ? 'Host' : 'VM' },
      { key: 'name', label: 'Name', filter: 'text', render: o => o.asset_id ? `<a href="#asset/${o.asset_id}">${E(o.name)}</a>` : E(o.name) },
      { key: 'power_state', label: 'Power', filter: 'select', text: o => o.power_state || 'unknown', render: o => E(String(o.power_state || '').replace('POWERED_', '').toLowerCase()) },
      { key: 'host_name', label: 'Runs on', filter: 'select', text: o => o.host_name || '', render: o => E(o.host_name || '') }, { key: 'cpu_count', label: 'vCPU', num: true, render: o => o.cpu_count ?? '' },
      { key: 'memory_mb', label: 'Memory (GB)', num: true, render: o => o.memory_mb ? fmtN(Math.round(o.memory_mb / 1024 * 10) / 10) : '' }, { key: 'guest_os', label: 'Guest OS', render: o => E(o.guest_os || '') }, { key: 'ip', label: 'Address', render: o => `<span class="mono">${E(o.ip || '')}</span>` },
      { key: 'last_seen', label: 'Last seen', render: o => +o.missing ? `<span class="text-warning">Not in last import</span>` : fmtDT(o.last_seen) }] });
}
TABS.vcenter = vcenterView;
