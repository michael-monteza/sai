/* Warranty & end-of-life: tiles, the lists behind them, and the reference dates for operating systems and software.
   Bundled dates are a starting point taken from vendor announcements: verify them with the vendor, and add your own where they differ. */
async function eolView() {
  const tab = S.eolTab || 'warranty', w = can('assets.write');
  const d = await api('GET', 'eol'), s = d.summary;
  const tile = (key, label, n, cls) => `<div class="col-6 col-md-3 col-xl"><button type="button" class="card p-3 w-100 text-start ${tab === key ? 'border-info' : ''}" data-et="${key}"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : 'text-secondary'}">${fmtN(n)}</div></button></div>`;
  const dayPill = n => n < 0 ? `<span class="pill p-bad">ENDED ${-n} D AGO</span>` : n <= 30 ? `<span class="pill p-bad">${n} D LEFT</span>` : n <= 90 ? `<span class="pill p-warn">${n} D LEFT</span>` : `<span class="pill p-info">${n} D LEFT</span>`;
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-hourglass-half text-info"></i> Warranty &amp; end-of-life',
    'Managed devices whose warranty, hardware life or operating system / software support has ended or is ending. Send alerts to your SIEM or webhooks with the daily job <code>tools/lifecycle-alerts.php</code> (event type lifecycle.expiring).') +
    `<div class="row g-2 mb-3">${tile('warranty', 'Warranty ended', s.warranty_expired, 'text-danger')}${tile('warranty', 'Warranty ends in 30 days', s.warranty_30, 'text-warning')}${tile('device', 'Hardware past end of life', s.device_eol_passed, 'text-danger')}
      ${tile('os', 'Devices on unsupported OS', s.os_unsupported, 'text-danger')}${tile('software', 'Devices with unsupported software', s.software_unsupported, 'text-danger')}</div>
    <ul class="nav nav-tabs mb-2">${[['warranty', 'Warranty'], ['device', 'Hardware end of life'], ['os', 'Operating systems'], ['software', 'Software'], ['entries', 'Reference dates']].map(([k, l]) => `<li class="nav-item"><button class="nav-link ${tab === k ? 'active' : ''}" data-et="${k}" type="button">${l}</button></li>`).join('')}</ul>
    <div class="card"><div id="eolBody"></div></div>`;
  document.querySelectorAll('[data-et]').forEach(b => b.onclick = () => { S.eolTab = b.dataset.et; eolView(); });
  const host = r => ({ key: 'hostname', label: 'Device', filter: 'text', render: r => `<a href="#asset/${r.asset_id}">${E(r.hostname)}</a>${r.asset_tag ? ` <span class="small text-secondary mono">${E(r.asset_tag)}</span>` : ''}` });
  const common = [{ key: 'department', label: 'Department', filter: 'select', render: r => E(r.department) || '-' }, { key: 'date', label: 'Date', nowrap: true, render: r => E(String(r.date).slice(0, 10)) }, { key: 'days_left', label: 'Status', num: true, render: r => dayPill(+r.days_left) }];
  const grid = cols => new DataGrid({ el: '#eolBody', id: 'eol-' + tab, rows: d[tab], rowKey: 'asset_id', exportName: 'eol-' + tab, sort: { key: 'days_left', dir: 'asc' }, columns: cols, empty: 'Nothing ended or ending in the next 365 days.', onRowClick: r => { location.hash = '#asset/' + r.asset_id; } });
  if (tab === 'warranty') grid([host(), { key: 'vendor', label: 'Vendor', render: r => E(r.vendor) || '-' }, ...common]);
  else if (tab === 'device') grid([host(), { key: 'asset_type', label: 'Type', filter: 'select' }, ...common]);
  else if (tab === 'os' || tab === 'software') grid([host(), { key: 'product', label: 'Product', filter: 'select', render: r => `${E(r.product)}${r.custom ? ' <span class="pill p-mute">OWN DATE</span>' : ''}` }, { key: 'detail', label: 'Found as', render: r => `<span class="small">${E(r.detail)}</span>` }, ...common]);
  else {
    const e = await api('GET', 'eol/entries');
    $('#eolBody').innerHTML = `<div class="p-3"><p class="small text-secondary">Dates used to decide that an operating system or software is out of support. <b>Bundled dates are reference values from vendor announcements; verify them with the vendor.</b> Your own entries win over bundled ones, so correct a date by adding it here. A pattern is part of the name (for example <span class="mono">Windows Server 2016</span>); use | between alternatives.</p>
      <table class="table table-sm align-middle"><thead><tr><th>Kind</th><th>Matches</th><th>Product</th><th>End of support</th><th></th><th></th></tr></thead><tbody>${e.data.map(x => `<tr><td>${x.kind === 'os' ? 'Operating system' : 'Software'}</td><td class="mono small">${E(x.pattern)}</td><td>${E(x.label)}</td><td>${E(x.eol_date)}</td><td><span class="pill ${x.builtin ? 'p-mute' : 'p-ok'}">${x.builtin ? 'BUNDLED' : 'OWN'}</span></td><td class="text-end">${!x.builtin && w ? `<button class="btn btn-sm btn-outline-danger" data-ed="${x.id}"><i class="fa-solid fa-trash"></i></button>` : ''}</td></tr>`).join('')}</tbody></table>
      ${w ? `<div class="row g-2 align-items-end border-top pt-2"><div class="col-md-2"><label class="form-label small">Kind</label><select id="ek" class="form-select form-select-sm"><option value="os">Operating system</option><option value="software">Software</option></select></div>
        <div class="col-md-3"><label class="form-label small">Name contains</label><input id="ep" class="form-control form-control-sm" maxlength="200"></div><div class="col-md-3"><label class="form-label small">Product label</label><input id="el" class="form-control form-control-sm" maxlength="120"></div>
        <div class="col-md-2"><label class="form-label small">End of support</label><input id="ed" type="date" class="form-control form-control-sm"></div><div class="col-md-2"><button class="btn btn-sm btn-info w-100" id="eadd">Add</button></div></div>` : ''}</div>`;
    document.querySelectorAll('[data-ed]').forEach(b => b.onclick = () => act(async () => { await api('POST', 'eol/entries/' + b.dataset.ed + '/delete', {}); eolView(); }));
    if ($('#eadd')) $('#eadd').onclick = () => act(async () => { await api('POST', 'eol/entries', { kind: $('#ek').value, pattern: $('#ep').value, label: $('#el').value, eol_date: $('#ed').value }); toast('Entry added', 'success'); eolView(); });
  }
}
TABS.eol = eolView;
