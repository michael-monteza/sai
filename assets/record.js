'use strict';
/* Asset record page (#asset/{id}): the device window as a full page with extra tabs
   (Lifecycle, Relationships, Documents, History). The shared tabs are built by assetInventory() in assets.js with opts.page. */

/** Mounts the record page: back link, sticky header (title and actions), then the card with the tabs. Returns {el}. */
function assetPageMount(title, body, actions, tabsHtml = '') {
  const from = S.prevHash && !S.prevHash.startsWith('#asset') ? S.prevHash : '#assets';
  $('#view').innerHTML = `<a href="${E(from)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> ${from === '#assets' ? 'Back to Assets' : 'Back'}</a><div class="rec-head">${pageHead(title, 'Asset record', `<div class="d-flex flex-wrap gap-2">${actions}</div>`)}${tabsHtml}</div><div class="card p-3 rec-body">${body}</div>`;
  return { el: $('#view') };
}

async function assetRecord() {
  const parts = location.hash.split('/'), id = +(parts[1] || 0), tab = parts[2] || '';
  let a = null;
  for (const q of ['assets', 'assets?state=ignored']) { const d = await api('GET', q); a = d.assets.find(x => +x.id === id); if (a) break; }
  if (!a) { $('#view').innerHTML = '<a href="#assets" class="small"><i class="fa-solid fa-arrow-left"></i> Back to Assets</a><div class="card p-4 mt-2"><h6>Asset not found</h6><div class="text-secondary small">It may have been removed, or belongs to another company.</div></div>'; return; }
  if (tab === 'edit') { if (!can('assets.write')) { location.replace('#asset/' + id); return; } await assetEditForm(a); return; }
  await assetInventory(a, { tab });
}
TABS.asset = assetRecord;

/** Form pages of the record: #f/relationship/{asset id} and #f/doclink/{asset id}; both return to their tab of the record. */
FORMS.relationship = async arg => {
  const all = await api('GET', 'assets'), asset = all.assets.find(x => +x.id === +arg);
  if (!asset) { toast('Asset not found', 'danger'); leaveTo('#assets'); return; }
  return formPage({ title: 'Add relationship', icon: 'fa-sitemap', sub: asset.hostname, back: '#asset/' + asset.id + '/relationships', backLabel: 'Back to the asset', submit: 'Add',
    fields: [{ name: 'type', label: `${asset.hostname} is...`, type: 'select', options: [['parent_of', 'the parent of'], ['child_of', 'a child of'], ['depends_on', 'dependent on'], ['required_by', 'required by']] },
      { name: 'other_id', label: 'This asset', type: 'select', options: all.assets.filter(x => +x.id !== +asset.id && x.state !== 'ignored').sort((x, y) => x.hostname.localeCompare(y.hostname)).map(x => [x.id, x.hostname + (x.asset_tag ? ' (' + x.asset_tag + ')' : '')]) },
      { name: 'notes', label: 'Notes', maxlength: 255 }],
    save: v => api('POST', `assets/${asset.id}/relationships`, { ...v, other_id: +v.other_id }), done: () => { toast('Relationship added', 'success'); } });
};
FORMS.doclink = async arg => {
  const d = await api('GET', `assets/${+arg}/attachments`);
  return formPage({ title: 'Add document link', icon: 'fa-link', sub: 'Asset record', back: '#asset/' + (+arg) + '/attachments', backLabel: 'Back to the asset', submit: 'Add',
    fields: [{ name: 'label', label: 'Label', required: true, maxlength: 150 }, { name: 'kind', label: 'Kind', type: 'select', col: 4, options: Object.entries(d.kinds) }, { name: 'url', label: 'Link', required: true, col: 8, maxlength: 500, placeholder: 'https://' }],
    save: v => api('POST', `assets/${+arg}/attachments`, v), done: () => { toast('Link added', 'success'); } });
};

const REL_ICON ={ 'Parent of': 'fa-sitemap', 'Child of': 'fa-level-up-alt', 'Depends on': 'fa-arrow-right', 'Required by': 'fa-arrow-left' };

/** Renders one of the record-only tabs into body; again() redraws it after a change. */
async function assetRecordTab(k, body, asset, again) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  const w = can('assets.write');
  try {
    if (k === 'lifecycle') {
      const d = await api('GET', 'assets/lifecycle?asset_id=' + asset.id);
      body.innerHTML = `<div class="d-flex align-items-center gap-3 mb-2">Status: ${lcPill(asset.lifecycle_status)}${can('assets.lifecycle') && asset.state === 'managed' ? '<button class="btn btn-sm btn-info ms-auto" id="rcLc"><i class="fa-solid fa-plus"></i> New lifecycle document</button>' : ''}</div><div id="rcLcGrid"></div>`;
      if ($('#rcLc', body)) $('#rcLc', body).onclick = () => openForm('lifecycle', asset.id);
      new DataGrid({ el: $('#rcLcGrid', body), id: 'lcAssetHist', rows: d.data, rowKey: 'id', exportName: 'lifecycle-' + asset.hostname, empty: 'No lifecycle documents for this asset yet.', columns: lcCols(false), actions: lcActions, onAction: lcOnAction(() => assetRecord()) });
    } else if (k === 'relationships') {
      const d = await api('GET', `assets/${asset.id}/relationships`);
      body.innerHTML = `<div class="d-flex mb-2"><div class="small text-secondary">Parents and children (for example a host and the VMs on it) and what depends on what. Manual links are made here; observed links come with the dependency scan.</div>${w ? '<button class="btn btn-sm btn-info ms-auto flex-shrink-0" id="rcAdd"><i class="fa-solid fa-plus"></i> Add</button>' : ''}</div>
        ${d.data.length ? `<table class="table table-sm"><thead><tr><th>Relationship</th><th>Asset</th><th>Source</th><th>Notes</th><th></th></tr></thead><tbody>${d.data.map(r => `<tr><td><i class="fa-solid ${REL_ICON[r.label] || 'fa-link'} text-info me-1"></i>${E(r.label)}</td><td><a href="#asset/${r.asset_id}">${E(r.hostname)}</a> <span class="mono small text-secondary">${E(r.asset_tag || '')}</span></td><td><span class="pill ${r.source === 'manual' ? 'p-mute' : 'p-ok'}">${E(r.source).toUpperCase()}</span></td><td class="small">${E(r.notes || '')}</td><td class="text-end">${w ? `<button class="btn btn-sm btn-outline-danger" data-del="${r.id}" title="Remove"><i class="fa-solid fa-trash"></i></button>` : ''}</td></tr>`).join('')}</tbody></table>` : '<div class="text-secondary p-3">No relationships recorded.</div>'}`;
      body.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => { if (await act(() => api('DELETE', `assets/${asset.id}/relationships/${b.dataset.del}`))) { toast('Relationship removed', 'success'); again(); } });
      if ($('#rcAdd', body)) $('#rcAdd', body).onclick = () => openForm('relationship', asset.id);
    } else if (k === 'attachments') {
      const d = await api('GET', `assets/${asset.id}/attachments`);
      body.innerHTML = `<div class="d-flex mb-2"><div class="small text-secondary">Links to invoices, purchase orders, warranty certificates and manuals kept elsewhere. Files are not stored here.</div>${w ? '<button class="btn btn-sm btn-info ms-auto flex-shrink-0" id="rcAtt"><i class="fa-solid fa-plus"></i> Add link</button>' : ''}</div>
        ${d.data.length ? `<table class="table table-sm"><thead><tr><th>Document</th><th>Kind</th><th>Added</th><th></th></tr></thead><tbody>${d.data.map(r => `<tr><td><a href="${E(r.url)}" target="_blank" rel="noopener noreferrer">${E(r.label)}</a></td><td>${E(d.kinds[r.kind] || r.kind)}</td><td class="small">${fmtDT(r.created_at)}<div class="text-secondary">${E(r.created_by || '')}</div></td><td class="text-end">${w ? `<button class="btn btn-sm btn-outline-danger" data-del="${r.id}" title="Remove link"><i class="fa-solid fa-trash"></i></button>` : ''}</td></tr>`).join('')}</tbody></table>` : '<div class="text-secondary p-3">No document links yet.</div>'}`;
      body.querySelectorAll('[data-del]').forEach(b => b.onclick = async () => { if (await act(() => api('DELETE', `assets/${asset.id}/attachments/${b.dataset.del}`))) { toast('Link removed', 'success'); again(); } });
      if ($('#rcAtt', body)) $('#rcAtt', body).onclick = () => openForm('doclink', asset.id);
    } else if (k === 'history') {
      const d = await api('GET', `assets/${asset.id}/history`);
      body.innerHTML = `<div class="small text-secondary mb-2">Changes recorded in the audit trail, newest first. Field names only: personal details and amounts are never written to the trail.</div>
        ${d.data.length ? `<table class="table table-sm"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Detail</th></tr></thead><tbody>${d.data.map(r => `<tr><td class="small text-nowrap">${fmtDT(r.at)}</td><td class="small">${E(r.who || '')}</td><td>${E(r.what)}</td><td class="small text-secondary">${E(r.detail || '')}</td></tr>`).join('')}</tbody></table>` : '<div class="text-secondary p-3">No recorded changes yet.</div>'}`;
    }
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}

/* ---- Dependencies and Connections tabs (Phase 11) ---- */
function depGraph(asset, d) {
  const L = d.depended_by, Rr = d.depends_on, W = 760, show = 8, rowH = 34, rows = Math.max(Math.min(L.length, show), Math.min(Rr.length, show), 1), H = rows * rowH + 40, cx = W / 2, cy = H / 2;
  const nodes = (list, side) => list.slice(0, show).map((n, i, a) => {
    const y = 20 + (i + 0.5) * ((H - 40) / Math.max(a.length, 1)), bx = side < 0 ? 20 : W - 200;
    const label = n.hostname.length > 22 ? n.hostname.slice(0, 21) + '…' : n.hostname, ex = side < 0 ? 200 : W - 200, cxe = side < 0 ? cx - 70 : cx + 70;
    const col = n.stale ? '#888' : n.source === 'manual' ? '#a78bfa' : '#38bdf8';
    const from = side < 0 ? [ex, y] : [cxe, cy], to = side < 0 ? [cxe, cy] : [ex, y];
    return `<g><line x1="${from[0]}" y1="${from[1]}" x2="${to[0]}" y2="${to[1]}" stroke="${col}" stroke-width="1.5" ${n.stale ? 'stroke-dasharray="4 3"' : ''} marker-end="url(#depArrow)"/>
      <text x="${(ex + cxe) / 2}" y="${(y + cy) / 2 - 4}" text-anchor="middle" font-size="10" fill="${col}">${n.port ? E(n.protocol + '/' + n.port) : 'manual'}</text>
      <a href="#asset/${n.asset_id}/dependencies"><rect x="${bx}" y="${y - 13}" width="180" height="26" rx="6" fill="rgba(56,189,248,.10)" stroke="${col}"/><text x="${bx + 90}" y="${y + 4}" text-anchor="middle" font-size="12" fill="currentColor">${E(label)}</text></a></g>`;
  }).join('');
  const more = (list, side) => list.length > show ? `<text x="${side < 0 ? 20 : W - 20}" y="${H - 4}" text-anchor="${side < 0 ? 'start' : 'end'}" font-size="11" fill="currentColor" opacity=".6">+${list.length - show} more (see the table)</text>` : '';
  return `<svg viewBox="0 0 ${W} ${H}" class="w-100" style="max-height:420px" role="img" aria-label="Dependency graph of ${E(asset.hostname)}"><defs><marker id="depArrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M0 0L10 5L0 10z" fill="currentColor" opacity=".6"/></marker></defs>
    <text x="20" y="12" font-size="11" fill="currentColor" opacity=".6">Depends on this device</text><text x="${W - 20}" y="12" text-anchor="end" font-size="11" fill="currentColor" opacity=".6">This device depends on</text>
    ${nodes(L, -1)}${nodes(Rr, 1)}${more(L, -1)}${more(Rr, 1)}
    <rect x="${cx - 70}" y="${cy - 16}" width="140" height="32" rx="8" fill="rgba(56,189,248,.25)" stroke="#38bdf8"/><text x="${cx}" y="${cy + 5}" text-anchor="middle" font-size="13" font-weight="600" fill="currentColor">${E(asset.hostname.length > 16 ? asset.hostname.slice(0, 15) + '…' : asset.hostname)}</text></svg>`;
}

async function assetDepsTab(body, asset) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  try {
    const r = await api('GET', `assets/${asset.id}/dependencies`), d = r.data;
    const src = s => `<span class="pill ${s === 'manual' ? 'p-mute' : 'p-ok'}">${E(String(s).toUpperCase())}</span>`;
    const table = (rows, empty) => rows.length ? `<div class="table-responsive"><table class="table table-sm mb-3"><thead><tr><th>Device</th><th>Port</th><th>Program</th><th>Source</th><th>Last seen</th></tr></thead><tbody>${rows.map(n => `<tr class="${n.stale ? 'text-secondary' : ''}"><td><a href="#asset/${n.asset_id}/dependencies" data-bs-dismiss="modal">${E(n.hostname)}</a> <span class="mono small text-secondary">${E(n.asset_tag || '')}</span></td><td class="mono small">${n.port ? E(n.protocol + '/' + n.port) : '-'}</td><td class="small">${E(n.process || '')}</td><td>${src(n.source)}</td><td class="small">${n.last_seen ? fmtDT(n.last_seen) : ''}${n.stale ? ' <span class="pill p-warn">STALE</span>' : ''}</td></tr>`).join('')}</tbody></table></div>` : `<div class="text-secondary small mb-3">${empty}</div>`;
    body.innerHTML = `<div class="small text-secondary mb-2">Built from observed connections between devices of this company (addresses owned by exactly one device) and manual links from the Relationships tab. An edge not seen for ${r.stale_days} days is shown as stale, never deleted. Unmatched addresses are not guessed.</div>
      ${d.depends_on.length || d.depended_by.length ? depGraph(asset, d) : '<div class="text-secondary p-3">No dependencies recorded yet. They appear once the collector (or <span class="mono">Scan-Inventory.ps1 -Scan connections -SampleMinutes 10</span>) has reported connections to other known devices.</div>'}
      <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1 mt-2">This device depends on</div>${table(d.depends_on, 'Nothing recorded.')}
      <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Depends on this device</div>${table(d.depended_by, 'Nothing recorded.')}
      <div class="small text-uppercase text-info fw-semibold border-bottom pb-1 mb-1">Impact check</div>
      <button class="btn btn-sm btn-outline-info" id="depImpact" type="button"><i class="fa-solid fa-bolt"></i> What is affected if ${E(asset.hostname)} is down?</button><div id="depImpactOut" class="mt-2"></div>`;
    body.querySelector('#depImpact').onclick = async () => {
      const out = body.querySelector('#depImpactOut'); out.innerHTML = '<span class="text-secondary small">Working&hellip;</span>';
      try {
        const x = await api('GET', `assets/${asset.id}/impact`);
        out.innerHTML = x.data.length ? `<div class="small mb-1"><b>${x.data.length}</b> device(s) affected (up to ${x.levels} steps away):</div><table class="table table-sm"><thead><tr><th>Step</th><th>Device</th><th>Why</th></tr></thead><tbody>${x.data.map(n => `<tr><td>${n.level}</td><td><a href="#asset/${n.asset_id}/dependencies" data-bs-dismiss="modal">${E(n.hostname)}</a></td><td class="small text-secondary">${E(n.via || '')}</td></tr>`).join('')}</tbody></table>` : '<div class="text-secondary small">Nothing else is recorded as depending on this device.</div>';
      } catch (e) { toast(e.message, 'danger'); out.innerHTML = ''; }
    };
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}

async function assetConnectionsTab(body, asset) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  try {
    const r = await api('GET', `assets/${asset.id}/connections`);
    body.innerHTML = `<div class="small text-secondary mb-2">Outgoing connections, summarised per program and remote address. Kept ${r.retention_days} days. Only the address, port and program name are collected: no content, no URLs, no user names.</div>` + (r.data.length
      ? `<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Program</th><th>Remote address</th><th>Port</th><th>Known device</th><th>Seen</th><th>Last seen</th></tr></thead><tbody>${r.data.map(c => `<tr><td>${E(c.process_name || '')}</td><td class="mono small">${E(c.remote_address)}</td><td class="mono small">${E(c.protocol + '/' + c.remote_port)}</td><td>${c.known_asset ? E(c.known_asset) : '<span class="text-secondary">unmatched</span>'}</td><td>${fmtN(c.seen_count)}</td><td class="small">${fmtDT(c.last_seen)}</td></tr>`).join('')}</tbody></table></div>`
      : '<div class="text-secondary p-3">No connections reported yet. Collector 2.3.0 sends them every 15 minutes, or run <span class="mono">Scan-Inventory.ps1 -Scan connections -SampleMinutes 10</span>.</div>');
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}

/* ---- Accounts tab (Phase 12): opt-in, administrators only ---- */
async function assetAccountsTab(body, asset) {
  body.innerHTML = '<div class="text-secondary p-3">Loading&hellip;</div>';
  try {
    const r = await api('GET', `assets/${asset.id}/accounts`);
    const yn = v => v === null || v === undefined ? '' : +v ? 'Yes' : 'No';
    body.innerHTML = `<div class="alert alert-warning small py-2">Account names are personal data. Collection is <b>off by default</b>, only administrators can see this tab, every view is written to the audit trail, and passwords or hashes are never collected. Switching collection off deletes the accounts already stored for this company. A data-protection review is advisable before switching it on for staff PCs.</div>
      <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="accOn" ${r.enabled ? 'checked' : ''}><label class="form-check-label" for="accOn">Store local accounts reported by collectors and scan files (this company)</label></div>
      ${r.data.length ? `<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Account</th><th>Type</th><th>Administrator</th><th>Enabled</th><th>Password required</th><th>Last logon</th><th>Last seen</th></tr></thead><tbody>${r.data.map(a => `<tr class="${+a.is_active ? '' : 'text-secondary'}"><td>${E(a.name)}${+a.is_active ? '' : ' <span class="pill p-mute">REMOVED</span>'}</td><td class="small">${E(a.account_type)}</td><td>${+a.is_admin ? '<span class="pill p-warn">ADMIN</span>' : ''}</td><td>${yn(a.is_enabled)}</td><td>${yn(a.password_required)}</td><td class="small">${E(a.last_logon || '')}</td><td class="small">${fmtDT(a.last_seen)}</td></tr>`).join('')}</tbody></table></div>`
        : `<div class="text-secondary p-3">${r.enabled ? 'No accounts reported yet. Set <span class="mono">collectAccounts: true</span> in the collector configuration, or run <span class="mono">Scan-Inventory.ps1 -IncludeAccounts</span>.' : 'Collection is off, so nothing is stored.'}</div>`}`;
    body.querySelector('#accOn').onchange = async e => {
      const on = e.target.checked;
      if (!on && !(await confirmModal({ title: 'Switch account collection off?', body: 'All stored accounts of this company will be deleted. This cannot be undone.', button: 'Switch off', danger: true }))) { e.target.checked = true; return; }
      try { const x = await api('POST', 'assets/accounts/setting', { enabled: on }); toast(on ? 'Account collection is on' : `Account collection is off, ${x.data.removed} account(s) deleted`, 'success'); assetAccountsTab(body, asset); } catch (er) { toast(er.message, 'danger'); e.target.checked = !on; }
    };
  } catch (e) { toast(e.message, 'danger'); body.innerHTML = ''; }
}
