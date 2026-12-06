/* Asset types: the catalog of categories and types with this company's counts. Click a category or type to see those assets. */
async function assetTypesView() {
  const tc = await api('GET', 'assets/types');
  const go = (cat, key) => { S.assetCat = cat; S.assetTab = 'all'; location.hash = '#assets'; };
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-shapes text-info"></i> Asset types',
    'Every asset has one type, grouped in categories. Counts are the assets in this company that are not ignored. Types are detected from imports and scans and can be changed on the asset or in bulk.') +
    (tc.unclassified ? `<div class="alert alert-warning small py-2"><b>${fmtN(tc.unclassified)}</b> asset${tc.unclassified === 1 ? ' has' : 's have'} no recognised type. <a href="#assets" data-cat="_none">Show them</a>, select them and use <b>Set type</b>.</div>` : '') +
    `<div class="row g-3">${tc.categories.map(c => `<div class="col-md-6 col-xl-4"><div class="card p-3 h-100">
      <div class="d-flex justify-content-between align-items-center"><h6 class="mb-2"><i class="fa-solid ${E(c.icon)} me-2 text-info"></i>${E(c.label)}</h6>
        ${c.count ? `<a href="#assets" class="pill p-info text-decoration-none" data-cat="${E(c.key)}">${fmtN(c.count)} asset${c.count === 1 ? '' : 's'}</a>` : '<span class="pill p-mute">0</span>'}</div>
      <ul class="list-unstyled mb-0 small">${c.types.map(t => `<li class="d-flex justify-content-between py-1 border-top"><span><i class="fa-solid ${E(t.icon)} me-2 text-secondary"></i>${E(t.label)}</span><b class="${t.count ? '' : 'text-secondary'}">${fmtN(t.count)}</b></li>`).join('')}</ul></div></div>`).join('')}</div>`;
  const rj = await api('GET', 'assets/type-rules'), w = can('assets.write'), opts = tc.categories.map(c => `<optgroup label="${E(c.label)}">${c.types.map(t => `<option value="${E(t.key)}">${E(t.label)}</option>`).join('')}</optgroup>`).join('');
  const lbl = k => { for (const c of tc.categories) { const t = c.types.find(x => x.key === k); if (t) return t.label; } return k; };
  const row = r => `<tr class="${r.enabled ? '' : 'text-secondary'}"><td>${E(rj.fields[r.field])}</td><td class="mono small">${E(r.pattern)}</td><td>${E(lbl(r.type_key))}</td><td>${r.priority}</td><td>${r.builtin ? '<span class="pill p-mute">BUILT-IN</span>' : `<span class="pill ${r.enabled ? 'p-ok' : 'p-warn'}">${r.enabled ? 'ON' : 'OFF'}</span>`}</td>
    <td class="text-end">${!r.builtin && w ? `<button class="btn btn-sm btn-outline-secondary" data-rt="${r.id}" data-on="${r.enabled ? 0 : 1}">${r.enabled ? 'Turn off' : 'Turn on'}</button> <button class="btn btn-sm btn-outline-danger" data-rd="${r.id}"><i class="fa-solid fa-trash"></i></button>` : ''}</td></tr>`;
  $('#view').insertAdjacentHTML('beforeend', `<div class="card p-3 mt-3"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-1"><i class="fa-solid fa-wand-magic-sparkles me-2 text-info"></i>Detection rules</h6>${w ? '<button class="btn btn-sm btn-info" id="rrun"><i class="fa-solid fa-play"></i> Run detection now</button>' : ''}</div>
    <p class="small text-secondary">After every scan and network discovery, assets whose type was not chosen by a person get the type of the highest-priority rule that matches. These show as <b>(guess)</b>. Choosing a type yourself locks it. Your own rules (priority 100 and up) win over the built-in ones. Host name rules match a whole word of the name (SW matches SW01 and core-sw-2, not LAPTOP).</p>
    <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>When</th><th>Matches</th><th>Type</th><th>Priority</th><th></th><th></th></tr></thead><tbody>${rj.rules.map(row).join('')}</tbody></table></div>
    ${w ? `<div class="row g-2 align-items-end border-top pt-2"><div class="col-md-3"><label class="form-label small">When</label><select id="rf" class="form-select form-select-sm">${Object.entries(rj.fields).map(([k, v]) => `<option value="${k}">${E(v)}</option>`).join('')}</select></div>
      <div class="col-md-3"><label class="form-label small">Matches (| between alternatives)</label><input id="rp" class="form-control form-control-sm" maxlength="200" placeholder="LaserJet|9100"></div>
      <div class="col-md-3"><label class="form-label small">Type</label><select id="rt" class="form-select form-select-sm">${opts}</select></div>
      <div class="col-md-1"><label class="form-label small">Priority</label><input id="rpr" type="number" min="1" max="1000" value="100" class="form-control form-control-sm"></div>
      <div class="col-md-2"><button class="btn btn-sm btn-outline-info w-100" id="radd">Add rule</button></div></div>` : ''}</div>`);
  const again = () => assetTypesView();
  if ($('#rrun')) $('#rrun').onclick = () => act(async () => { const r = await api('POST', 'assets/types/detect', {}); toast(`Detection done: ${r.set} set or changed, ${r.unchanged} unchanged, ${r.no_match} with no matching rule`, 'success'); again(); });
  if ($('#radd')) $('#radd').onclick = () => act(async () => { await api('POST', 'assets/type-rules', { field: $('#rf').value, pattern: $('#rp').value, type_key: $('#rt').value, priority: +$('#rpr').value || 100 }); toast('Rule added', 'success'); again(); });
  document.querySelectorAll('[data-rd]').forEach(b => b.onclick = () => act(async () => { await api('POST', 'assets/type-rules/' + b.dataset.rd + '/delete', {}); again(); }));
  document.querySelectorAll('[data-rt]').forEach(b => b.onclick = () => act(async () => { await api('POST', 'assets/type-rules/' + b.dataset.rt + '/toggle', { enabled: b.dataset.on === '1' }); again(); }));
  document.querySelectorAll('[data-cat]').forEach(a => a.onclick = () => { S.assetCat = a.dataset.cat; S.assetTab = 'all'; });
}
TABS.assettypes = assetTypesView;
