'use strict';
/* Security menu: fleet posture (TPM, Secure Boot, firewall, antivirus, BitLocker), patches, and the report-backed views (certificates, exposed ports, privileged services, local administrators).
   Uses helpers from ui.js / grid.js (api, DataGrid, pageHead, E, fmtN, fmtDT). */

const SEC_YN = (v, good = true) => v === null || v === undefined ? '<span class="text-secondary">unknown</span>' : (!!v === good ? '<span class="pill p-ok">YES</span>' : '<span class="pill p-bad">NO</span>');
const SEC_STATE = s => s === null || s === undefined ? '<span class="text-secondary">unknown</span>' : s === 'on' ? '<span class="pill p-ok">ON</span>' : s === 'partial' ? '<span class="pill p-warn">PARTLY</span>' : '<span class="pill p-bad">OFF</span>';

async function secPostureView() {
  const d = await api('GET', 'security/posture'), s = d.summary;
  const tile = (key, label, n, cls) => `<div class="col-6 col-md-3 col-xl"><div class="card p-3 sec-tile" data-f="${key}" style="cursor:pointer"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : ''}">${fmtN(n)}</div></div></div>`;
  $('#view').innerHTML = pageHead('Security Posture', `What the latest scan of each managed device reported: TPM, Secure Boot, firewall, antivirus, BitLocker and patches. Devices that have not been scanned are not listed. A patch older than ${d.stale_days} days counts as stale. Click a tile to filter.`, '') +
    `<div class="row g-2 mb-3">${tile('', 'Devices scanned', s.devices, '')}${tile('No TPM', 'No TPM', s.no_tpm, 'text-warning')}${tile('Secure Boot off', 'Secure Boot off', s.secure_boot_off, 'text-warning')}${tile('Firewall', 'Firewall off or partly off', s.firewall_off, 'text-danger')}${tile('No antivirus', 'No antivirus reported', s.no_antivirus, 'text-danger')}${tile('BitLocker', 'BitLocker not protecting', s.bitlocker_off, 'text-warning')}${tile('No patch', 'Patches stale', s.patches_stale, 'text-warning')}</div>
    <div class="card"><div id="sGrid"></div></div>`;
  new DataGrid({ el: '#sGrid', id: 'sec-posture', rows: d.rows.map(r => ({ ...r, issue_n: r.issues.length, issue_text: r.issues.join(' | ') })), rowKey: 'id', exportName: 'security-posture', empty: 'No scanned devices yet.', sort: { key: 'issue_n', dir: 'desc' },
    columns: [{ key: 'hostname', label: 'Device', filter: 'text', render: r => `<a href="#asset/${r.id}/security">${E(r.hostname)}</a><div class="small text-secondary">${E(r.type)}</div>` }, { key: 'os', label: 'Operating system', filter: 'text', render: r => E(r.os || '') },
      { key: 'tpm', label: 'TPM', render: r => SEC_YN(r.tpm) }, { key: 'secure_boot', label: 'Secure Boot', render: r => SEC_YN(r.secure_boot) }, { key: 'firewall', label: 'Firewall', render: r => SEC_STATE(r.firewall) },
      { key: 'antivirus', label: 'Antivirus', render: r => r.antivirus.length ? E(r.antivirus.join(', ')) : '<span class="text-secondary">none reported</span>' }, { key: 'bitlocker', label: 'BitLocker', render: r => SEC_STATE(r.bitlocker) },
      { key: 'patch_days', label: 'Last patch', num: true, render: r => r.last_patch ? `${E(r.last_patch)} <span class="small text-secondary">(${r.patch_days} d)</span>` : '<span class="text-secondary">none</span>' },
      { key: 'issue_n', label: 'Findings', num: true, text: r => r.issue_text, render: r => r.issues.length ? r.issues.map(i => `<span class="pill p-warn me-1">${E(i)}</span>`).join('') : '<span class="pill p-ok">OK</span>' }] });
  document.querySelectorAll('.sec-tile').forEach(t => t.onclick = () => { const i = document.querySelector('#sGrid [data-dg="q"]'); if (i) { i.value = t.dataset.f; i.dispatchEvent(new Event('input', { bubbles: true })); } });
}
TABS.secposture = secPostureView;

async function patchesView() {
  const d = await api('GET', 'security/patches'), stale = d.devices.filter(x => x.patch_days !== null && x.patch_days > d.stale_days).length, none = d.devices.filter(x => !x.patches).length;
  const tile = (label, n, cls) => `<div class="col-6 col-md-3"><div class="card p-3"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : ''}">${fmtN(n)}</div></div></div>`;
  $('#view').innerHTML = pageHead('Patches', 'Hotfixes installed on managed devices, from scans. A device whose newest patch is older than ' + d.stale_days + ' days, or that reports no patches, needs attention.', '') +
    `<div class="row g-2 mb-3">${tile('Devices scanned', d.devices.length, '')}${tile('Newest patch is stale', stale, 'text-warning')}${tile('No patches reported', none, 'text-danger')}${tile('Different hotfixes', d.hotfixes.length, '')}</div>
    <div class="row g-3"><div class="col-lg-7"><div class="card"><div class="p-2 small text-uppercase text-info fw-semibold">Devices by newest patch</div><div id="pDev"></div></div></div>
    <div class="col-lg-5"><div class="card"><div class="p-2 small text-uppercase text-info fw-semibold">Hotfixes installed</div><div id="pFix"></div></div></div></div>`;
  new DataGrid({ el: '#pDev', id: 'sec-patch-dev', rows: d.devices, rowKey: 'id', exportName: 'patch-status', empty: 'No scanned devices.', sort: { key: 'patch_days', dir: 'desc' },
    columns: [{ key: 'hostname', label: 'Device', filter: 'text', render: r => `<a href="#asset/${r.id}/software">${E(r.hostname)}</a>` }, { key: 'os', label: 'Operating system', render: r => E(r.os || '') }, { key: 'patches', label: 'Patches', num: true },
      { key: 'patch_days', label: 'Newest patch', num: true, render: r => r.last_patch ? `${E(r.last_patch)} <span class="small ${r.patch_days > d.stale_days ? 'text-danger' : 'text-secondary'}">(${r.patch_days} d)</span>` : '<span class="text-secondary">none</span>' }] });
  new DataGrid({ el: '#pFix', id: 'sec-patch-fix', rows: d.hotfixes.map((h, i) => ({ _i: i, ...h })), rowKey: '_i', exportName: 'hotfixes', empty: 'No patches reported.', pageSize: 15,
    columns: [{ key: 'hotfix_id', label: 'Hotfix', filter: 'text' }, { key: 'description', label: 'Type', render: h => E(h.description || '') }, { key: 'devices', label: 'Devices', num: true }, { key: 'latest', label: 'Latest', render: h => E(h.latest || '') }] });
}
TABS.patches = patchesView;

/** A fleet view over one report (certificates, exposed ports, privileged services, local administrators). The report's own permission still applies. */
function secReportView(name, title, intro, days) {
  return async () => {
    const r = await api('GET', `reports/${name}${days ? '?days=' + days : ''}`);
    $('#view').innerHTML = pageHead(title, intro, `<a class="btn btn-sm btn-outline-info" href="${dl(`reports/${name}?${days ? 'days=' + days + '&' : ''}format=csv`)}"><i class="fa-solid fa-file-csv"></i> CSV</a>`) + '<div class="card"><div id="rGrid"></div></div>';
    new DataGrid({ el: '#rGrid', id: 'sec-' + name, rows: r.rows.map((x, i) => ({ _i: i, ...x })), rowKey: '_i', exportName: name, pageSize: 15, empty: 'Nothing to report.',
      columns: Object.entries(r.columns).map(([k, l]) => ({ key: k, label: String(l).replace('(UTC)', '(local time)'), filter: /status|store|kind|start_mode|type$/.test(k) ? 'select' : 'text',
        render: x => k === 'hostname' && x.asset_id ? `<a href="#asset/${x.asset_id}/security">${E(x[k])}</a>` : /^(self_signed|password_required)$/.test(k) ? (+x[k] ? 'Yes' : 'No') : /(not_after|last_logon|last_seen|last_run_at)$/.test(k) ? fmtDT(x[k]) : typeof x[k] === 'number' ? fmtN(x[k]) : E(x[k] ?? '') })) });
  };
}
TABS.certs = secReportView('certificate-expiry', 'Certificates', 'Machine certificates that have expired or expire within 90 days.', 90);
TABS.exposed = secReportView('exposed-ports', 'Exposed Ports', 'Devices listening on all addresses on remote-access or legacy ports (FTP, Telnet, RDP, VNC, SMB).');
TABS.privsvc = secReportView('privileged-services', 'Privileged Services', 'Running services that use LocalSystem or a named account instead of a low-privilege service account.');
TABS.localadmins = secReportView('local-administrators', 'Local Administrators', 'Enabled local accounts with administrator rights, other than the built-in Administrator. Account names are personal data: this needs the identity permission.');
