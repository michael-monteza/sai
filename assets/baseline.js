/* Managed baseline versus discovered configuration (asset record tab "Managed vs Discovered").
 * Discovered values come from the scanner and are read-only. Managed values change only through a form that asks for a change reference and a reason. */

const BL_SEV = { high: 'p-bad', medium: 'p-warn', low: 'p-mute' };
const blShow = (r, v) => v === null || v === undefined || v === '' ? '' : r.type === 'bool' ? (+v ? (r.key === 'managed' ? 'Required' : 'On') : (r.key === 'managed' ? 'Not required' : 'Off')) : String(v);
const blPill = s => `<span class="pill ${{ match: 'p-ok', deviation: 'p-bad', unset: 'p-mute', unscanned: 'p-mute' }[s]}">${{ match: 'MATCH', deviation: 'DEVIATION', unset: 'NOT IN BASELINE', unscanned: 'NOT REPORTED' }[s]}</span>`;
/** Small pill for lists: the number of open deviations, or nothing. */
const deviationPill = n => +n > 0 ? `<span class="pill p-bad" title="${+n} deviation(s) from the managed state">${+n} DEVIATION${+n > 1 ? 'S' : ''}</span>` : '';

const BL_CHANGE_FIELDS = [
  { name: 'change_ref', label: 'Change reference', required: true, maxlength: 60, col: 4, placeholder: 'CHG-1042', help: 'Ticket or request number that authorises this change.' },
  { name: 'reason', label: 'Reason', required: true, maxlength: 300, col: 8, help: 'Why the managed state is changing. Both are kept in the change log and the audit trail.' }];

async function assetBaselineTab(body, asset) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  try {
    const r = await api('GET', `assets/${asset.id}/baseline`), id = asset.id, ed = r.can_edit, nd = r.deviations.length;
    const lock = '<i class="fa-solid fa-lock small text-secondary" title="Read-only"></i>';
    const groups = [...new Set(r.rows.map(x => x.group))];
    const banner = !r.has_baseline
      ? `<div class="alert alert-info small py-2 d-flex flex-wrap align-items-center gap-2"><span><b>No managed baseline yet.</b> Record what this device is <i>authorised</i> to be (memory, storage, OS, licensed software). The scanner then compares every scan with it and flags any difference at once.</span>
          ${ed ? (r.scanned_at ? `<button class="btn btn-sm btn-info ms-auto" id="blInit" type="button"><i class="fa-solid fa-camera"></i> Create baseline from the last scan</button>` : '<span class="text-secondary ms-auto">Scan the device first to copy its values.</span>') : ''}
          ${ed ? '<button class="btn btn-sm btn-outline-info" id="blEdit0" type="button"><i class="fa-solid fa-pen"></i> Enter values</button>' : ''}</div>`
      : nd ? `<div class="alert alert-danger small py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i><b>${nd} deviation${nd > 1 ? 's' : ''} from the managed state.</b> The device differs from what was authorised. Check that the change was approved; if it was, accept it with a change reference, otherwise restore the device.
          <div class="mt-1 d-flex flex-wrap gap-1">${r.deviations.map(d => `<span class="pill ${BL_SEV[d.severity]}">${E(blLabel(r, d.field))}${d.detail ? ': ' + E(d.detail) : ''}</span>`).join('')}</div></div>`
        : '<div class="alert alert-success small py-2 mb-2"><i class="fa-solid fa-circle-check me-1"></i><b>Matches the managed state.</b> No deviations at the last scan.</div>';
    const rowsHtml = groups.map(g => `<tr><td colspan="5" class="small text-uppercase text-info fw-semibold bg-light">${E(g)}</td></tr>` + r.rows.filter(x => x.group === g).map(x => {
      const m = blShow({ ...x, key: 'managed' }, x.managed), d = blShow({ ...x, key: 'found' }, x.discovered);
      return `<tr ${x.status === 'deviation' ? 'style="background:rgba(225,29,72,.07)"' : ''}><td>${E(x.label)}</td><td>${m ? E(m) : '<span class="text-secondary">&ndash;</span>'}</td><td>${d ? E(d) : '<span class="text-secondary">&ndash;</span>'}</td><td>${blPill(x.status)}</td>
        <td class="text-end">${ed && x.status === 'deviation' ? `<button class="btn btn-sm btn-outline-info py-0" data-acc="${x.field}" type="button" title="The change was authorised: make the managed value equal what the scanner found">Accept discovered</button>` : ''}</td></tr>`;
    }).join('')).join('');
    const lic = r.software, stat = { ok: ['p-ok', 'LICENSED'], not_installed: ['p-mute', 'NOT INSTALLED'], expired: ['p-bad', 'LICENCE EXPIRED'] };
    const licHtml = lic.length ? `<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>Product</th><th>Type</th><th>Reference</th><th>Expires</th><th>Status</th><th></th></tr></thead><tbody>${lic.map(l => `<tr><td>${E(l.name === '*' ? 'All software from ' + (l.publisher || '') : l.name)}${l.publisher && l.name !== '*' ? `<div class="small text-secondary">${E(l.publisher)}</div>` : ''}</td><td>${E(r.license_types[l.license_type] || l.license_type)}</td><td class="mono small">${E(l.license_ref || '')}</td><td class="small">${E(l.expires_on || '')}</td>
        <td><span class="pill ${stat[l.status][0]}">${stat[l.status][1]}</span>${l.installed ? ` <span class="small text-secondary">${l.installed} found</span>` : ''}</td><td class="text-end">${ed ? `<button class="btn btn-sm btn-outline-secondary py-0" data-rm="${l.id}" type="button">Remove</button>` : ''}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="text-secondary small p-2">No licensed products listed.</div>';
    const unl = r.unlisted.length ? `<div class="alert alert-danger small py-2 mt-2 mb-0"><b>${r.unlisted.length} installed product(s) are not in the licensed list:</b> ${r.unlisted.slice(0, 25).map(E).join(', ')}${r.unlisted.length > 25 ? ' &hellip;' : ''}</div>` : '';
    const chg = r.changes.length ? `<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>When</th><th>By</th><th>Field</th><th>From</th><th>To</th><th>Change ref</th><th>Reason</th></tr></thead><tbody>${r.changes.map(c => `<tr><td class="small text-nowrap">${fmtDT(c.changed_at)}</td><td class="small">${E(c.changed_by)}${c.origin !== 'manual' ? `<div class="text-secondary">${c.origin === 'initial' ? 'initial baseline' : 'accepted from scan'}</div>` : ''}</td><td>${E(blLabel(r, c.field))}</td><td class="small">${E(c.old_value ?? '')}</td><td class="small">${E(c.new_value ?? '')}</td><td class="mono small">${E(c.change_ref)}</td><td class="small">${E(c.reason)}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="text-secondary small p-2">No changes recorded yet.</div>';
    const head = (t, extra = '') => `<div class="rec-sect-h d-flex align-items-center">${t}${extra}</div>`;
    body.innerHTML = `${banner}
      <div class="rec-sect mb-3">${head('Managed vs discovered', `<span class="ms-auto d-flex gap-2">${ed && r.has_baseline ? '<button class="btn btn-sm btn-info py-0" id="blEdit" type="button"><i class="fa-solid fa-pen"></i> Edit managed values</button>' : ''}</span>`)}
        <div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th style="width:24%">Field</th><th style="width:28%"><i class="fa-solid fa-clipboard-check text-info"></i> Managed <span class="small text-secondary fw-normal">authorised, changes are controlled</span></th>
          <th style="width:28%">${lock} Discovered <span class="small text-secondary fw-normal">${r.scanned_at ? 'scanner, ' + fmtDT(r.scanned_at) : 'not scanned yet'}</span></th><th>Status</th><th></th></tr></thead><tbody>${rowsHtml}</tbody></table></div>
        <div class="rec-sect-n">Discovered values cannot be edited: they come only from the scanner. Managed values change only through a recorded change. Fields left empty in the baseline are not compared. Memory and storage allow a small tolerance for the way systems report size.</div></div>
      <div class="rec-sect mb-3">${head('Licensed software', `<span class="ms-auto">${ed && r.has_baseline ? '<button class="btn btn-sm btn-outline-info py-0" id="licAdd" type="button"><i class="fa-solid fa-plus"></i> Add licensed product</button>' : ''}</span>`)}${licHtml}
        <div class="rec-sect-n">${r.enforced ? '<b>List enforced:</b> installed software that is not listed is flagged.' : 'List not enforced: only expired licences are flagged. Turn on "Flag unlicensed software" under Edit managed values to flag anything installed that is not listed. A product named * with a publisher covers everything from that publisher.'}${unl}</div></div>
      <div class="rec-sect">${head('Baseline change log')}${chg}</div>`;
    const go = h => { location.hash = h; };
    body.querySelector('#blInit')?.addEventListener('click', () => go(`#f/baselinecapture/${id}`));
    body.querySelector('#blEdit')?.addEventListener('click', () => go(`#f/baseline/${id}`));
    body.querySelector('#blEdit0')?.addEventListener('click', () => go(`#f/baseline/${id}`));
    body.querySelector('#licAdd')?.addEventListener('click', () => go(`#f/licence/${id}`));
    body.querySelectorAll('[data-acc]').forEach(b => b.onclick = () => go(`#f/baselinecapture/${id}/${b.dataset.acc}`));
    body.querySelectorAll('[data-rm]').forEach(b => b.onclick = () => go(`#f/licenceremove/${id}/${b.dataset.rm}`));
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}
const blLabel = (r, f) => (r.rows.find(x => x.field === f) || {}).label || ({ licence_expired: 'Licence expired', unlicensed_software: 'Unlicensed software', licensed_software: 'Licensed software', software_enforced: 'Flag unlicensed software' })[f] || f;

/** Loads the asset and the baseline a form needs, or goes back. */
async function blLoad(arg) {
  const [id, extra] = String(arg).split('/'), r = await api('GET', `assets/${id}/baseline`).catch(() => null);
  if (!r) { toast('Asset not found', 'danger'); leaveTo('#assets'); return null; }
  const host = (await api('GET', 'assets')).assets.find(x => +x.id === +id);
  return { id, extra, r, host: host ? host.hostname : 'asset', back: `#asset/${id}/baseline` };
}

/** Edit the managed values: every change needs a reference and a reason. */
FORMS.baseline = async arg => {
  const x = await blLoad(arg); if (!x) return;
  const b = x.r.baseline || {}, v = { ...b, software_enforced: +(b.software_enforced || 0) === 1 };
  const yn = (name, label) => ({ name, label, type: 'select', col: 4, options: [['', 'Not in baseline'], ['1', 'Required'], ['0', 'Not required']] });
  const t = (name, label, col = 4, ml = 150) => ({ name, label, col, maxlength: ml });
  formPage({ title: `Managed values of ${x.host}`, icon: 'fa-clipboard-check', sub: 'Managed vs Discovered', back: x.back, backLabel: 'Back to the asset', values: { ...v, disk_encryption_required: b.disk_encryption_required ?? '', tpm_required: b.tpm_required ?? '', secure_boot_required: b.secure_boot_required ?? '', firewall_required: b.firewall_required ?? '' },
    note: 'This is the authorised configuration. Leave a field empty to leave it out of the comparison. Use <b>Accept discovered</b> on the previous page to copy a value the scanner found.',
    fields: [{ section: 'Hardware' }, t('manufacturer', 'Manufacturer'), t('model', 'Model'), t('serial_number', 'Serial number', 4, 100), t('cpu', 'Processor'), t('cpu_cores', 'CPU cores', 2, 4), t('ram_gb', 'Memory (GB)', 2, 10), t('storage_gb', 'Storage, total (GB)', 4, 12),
      { name: 'mac_addresses', label: 'Authorised network adapters (MAC)', col: 8, maxlength: 300, help: 'Comma separated. The device is flagged when none of these adapters is found.' }, t('bios_version', 'BIOS / firmware', 4, 100),
      { section: 'Operating system' }, t('os_name', 'Operating system', 4, 100), t('os_version', 'OS version', 4, 100), t('domain', 'Domain / workgroup'),
      { section: 'Security posture' }, t('antivirus', 'Antivirus product'), yn('disk_encryption_required', 'Disk encryption'), yn('tpm_required', 'TPM'), yn('secure_boot_required', 'Secure Boot'), yn('firewall_required', 'Firewall'),
      { name: 'software_enforced', label: 'Flag unlicensed software (anything installed that is not in the licensed list)', type: 'checkbox', col: 12 },
      { section: 'Change control' }, ...BL_CHANGE_FIELDS],
    save: f => { const { change_ref, reason, ...values } = f; ['cpu_cores', 'ram_gb', 'storage_gb'].forEach(k => { if (values[k] === '') values[k] = null; }); return api('POST', `assets/${x.id}/baseline`, { values, change_ref, reason }); },
    done: r => { toast(`Managed values updated (${r.changed.length} field${r.changed.length > 1 ? 's' : ''})`, 'success'); return x.back; } });
};

/** Copy discovered values into the baseline: the first baseline (no field) or accepting one authorised change (a field). */
FORMS.baselinecapture = async arg => {
  const x = await blLoad(arg); if (!x) return;
  const f = x.extra, row = f && x.r.rows.find(z => z.field === f), what = row ? `${row.label}: ${blShow({ ...row, key: 'managed' }, row.managed) || 'not set'} becomes ${blShow({ ...row, key: 'found' }, row.discovered)}` : '';
  formPage({ title: row ? `Accept the discovered ${row.label.toLowerCase()}` : `Create the baseline of ${x.host}`, icon: 'fa-camera', sub: 'Managed vs Discovered', back: x.back, backLabel: 'Back to the asset', values: {}, submit: row ? 'Accept' : 'Create baseline', submitIcon: 'fa-check',
    note: row ? `Only do this when the change was authorised. <b>${E(what)}</b>.` : 'Copies what the last scan found into the managed baseline (memory, storage, OS, adapters, and security features that are on). Review and adjust it afterwards under Edit managed values.',
    fields: [...BL_CHANGE_FIELDS],
    save: v => api('POST', `assets/${x.id}/baseline/capture`, { ...v, fields: f ? [f] : [] }),
    done: () => { toast('Baseline updated', 'success'); return x.back; } });
};

/** Add one licensed product to the baseline. */
FORMS.licence = async arg => {
  const x = await blLoad(arg); if (!x) return;
  formPage({ title: `Add a licensed product to ${x.host}`, icon: 'fa-key', sub: 'Managed vs Discovered', back: x.back, backLabel: 'Back to the asset', values: { license_type: 'subscription' },
    note: 'Never enter the licence key. The product name is matched against the installed software name (part of the name is enough). Use * as the name with a publisher to cover everything from that publisher.',
    fields: [{ name: 'name', label: 'Product', required: true, col: 6, maxlength: 190, placeholder: 'Microsoft Office' }, { name: 'publisher', label: 'Publisher', col: 6, maxlength: 150 },
      { name: 'license_type', label: 'Licence type', type: 'select', col: 4, options: [['perpetual', 'Perpetual'], ['subscription', 'Subscription'], ['oem', 'OEM'], ['open_source', 'Open source'], ['freeware', 'Freeware'], ['other', 'Other']] },
      { name: 'license_ref', label: 'Licence or contract reference', col: 4, maxlength: 100 }, { name: 'expires_on', label: 'Expires', type: 'date', col: 4 }, { section: 'Change control' }, ...BL_CHANGE_FIELDS],
    save: v => api('POST', `assets/${x.id}/licensed`, v), done: () => { toast('Licensed product added', 'success'); return x.back; } });
};

FORMS.licenceremove = async arg => {
  const x = await blLoad(arg); if (!x) return;
  const l = x.r.software.find(z => +z.id === +x.extra);
  if (!l) { toast('Licensed product not found', 'danger'); leaveTo(x.back); return; }
  formPage({ title: `Remove ${l.name === '*' ? 'all software from ' + (l.publisher || '') : l.name} from the licensed list`, icon: 'fa-key', sub: 'Managed vs Discovered', back: x.back, backLabel: 'Back to the asset', values: {}, submit: 'Remove', submitIcon: 'fa-trash',
    note: 'The product stays in the change log. If the list is enforced and the software is still installed, it is flagged as unlicensed.', fields: [...BL_CHANGE_FIELDS],
    save: v => api('POST', `assets/${x.id}/licensed/${l.id}/remove`, v), done: () => { toast('Licensed product removed', 'success'); return x.back; } });
};
