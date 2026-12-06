'use strict';
/* Sites & Racks: sites > rooms > racks, rack contents, and placing assets. Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, pageHead, E, can, fmtN). */

const locBack = () => formBack('#locations');

FORMS.locsite = async arg => {
  const d = await api('GET', 'locations'), s = arg ? d.data.find(x => +x.id === +arg) : null;
  if (arg && !s) { toast('Site not found', 'danger'); leaveTo('#locations'); return; }
  formPage({ title: s ? 'Edit site' : 'New site', icon: 'fa-building', sub: 'Sites & Racks', back: locBack(), backLabel: 'Back to Sites & Racks', values: s || {},
    fields: [{ name: 'name', label: 'Name', required: true, maxlength: 100 }, { name: 'address', label: 'Address', maxlength: 250 }, { name: 'latitude', label: 'Latitude', type: 'number', nullable: true, col: 3, help: 'Optional. Or place the site on the Asset Map.' }, { name: 'longitude', label: 'Longitude', type: 'number', nullable: true, col: 3 }, { name: 'notes', label: 'Notes', maxlength: 300 }],
    save: v => api('POST', s ? 'locations/sites/' + s.id : 'locations/sites', v), done: () => { toast('Site saved', 'success'); } });
};

/** #f/locroom/{id} edits a room; #f/locroom/new-{siteId} adds one to a site. */
FORMS.locroom = async arg => {
  const d = await api('GET', 'locations'), add = String(arg).startsWith('new-'), all = d.data.flatMap(s => s.rooms.map(r => ({ ...r, site: s.name })));
  const r = add ? null : all.find(x => +x.id === +arg), siteId = add ? +String(arg).slice(4) : r && r.site_id;
  if (!add && !r) { toast('Room not found', 'danger'); leaveTo('#locations'); return; }
  formPage({ title: r ? 'Edit room' : 'New room', icon: 'fa-door-open', sub: 'Sites & Racks', back: locBack(), backLabel: 'Back to Sites & Racks', values: r ? { ...r } : { site_id: siteId },
    fields: [{ name: 'site_id', label: 'Site', type: 'select', col: 4, options: d.data.map(s => [s.id, s.name]) }, { name: 'name', label: 'Name', required: true, col: 5, maxlength: 100 }, { name: 'floor', label: 'Floor', col: 3, maxlength: 40 }],
    save: v => api('POST', r ? 'locations/rooms/' + r.id : 'locations/rooms', { ...v, site_id: +v.site_id }), done: () => { toast('Room saved', 'success'); } });
};

FORMS.locrack = async arg => {
  const d = await api('GET', 'locations'), add = String(arg).startsWith('new-'), all = d.data.flatMap(s => s.rooms.flatMap(r => r.racks.map(k => ({ ...k }))));
  const k = add ? null : all.find(x => +x.id === +arg), roomId = add ? +String(arg).slice(4) : k && k.room_id;
  if (!add && !k) { toast('Rack not found', 'danger'); leaveTo('#locations'); return; }
  formPage({ title: k ? 'Edit rack' : 'New rack', icon: 'fa-server', sub: 'Sites & Racks', back: locBack(), backLabel: 'Back to Sites & Racks', values: k ? { ...k } : { room_id: roomId, units: 42 },
    fields: [{ name: 'room_id', label: 'Room', type: 'select', col: 5, options: d.data.flatMap(s => s.rooms.map(r => [r.id, `${s.name} / ${r.name}`])) }, { name: 'name', label: 'Name', required: true, col: 4, maxlength: 100 }, { name: 'units', label: 'Units (U)', type: 'number', col: 3 }],
    save: v => api('POST', k ? 'locations/racks/' + k.id : 'locations/racks', { ...v, room_id: +v.room_id, units: +v.units }), done: () => { toast('Rack saved', 'success'); } });
};

/** The rack drawn from the top unit down, with the device in each unit. */
FORMS.rackview = async arg => {
  const d = await api('GET', 'locations/racks/' + arg), k = d.rack, w = can('assets.write'), back = formBack('#locations');
  const at = {}; d.slots.forEach(s => { for (let u = s.u; u < s.u + s.h; u++) at[u] = s; });
  let rows = '';
  for (let u = +k.units; u >= 1; u--) {
    const s = at[u];
    if (!s) rows += `<tr><td class="text-secondary text-end" style="width:3rem">${u}</td><td class="text-secondary small">empty</td><td></td></tr>`;
    else if (u === s.u + s.h - 1) rows += `<tr class="table-active"><td class="text-end" style="width:3rem">${s.h > 1 ? `${s.u}-${u}` : u}</td><td rowspan="${s.h}" class="align-middle"><a href="#asset/${s.asset_id}">${E(s.hostname)}</a> <span class="small text-secondary mono">${E(s.asset_tag || '')}</span> <span class="small text-secondary">${E(s.type_label || '')}, ${s.h} U</span></td><td rowspan="${s.h}" class="align-middle">${w ? `<button class="btn btn-sm btn-outline-danger" data-rm="${s.asset_id}">Remove</button>` : ''}</td></tr>`;
    else rows += `<tr class="table-active"><td class="text-end" style="width:3rem"></td></tr>`;
  }
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Sites &amp; Racks</a>
    ${pageHead(`<i class="fa-solid fa-server me-2 text-info"></i>${E(k.name)}`, `${E(k.room ? k.room.site + ' / ' + k.room.room : '')} - ${fmtN(d.used)} of ${fmtN(k.units)} units used`, w ? '<button class="btn btn-sm btn-info" id="rkPlace"><i class="fa-solid fa-plus"></i> Place a device</button>' : '')}
    <div class="card"><table class="table table-sm mb-0"><tbody>${rows}</tbody></table></div>`;
  if ($('#rkPlace')) $('#rkPlace').onclick = () => openForm('rackplace', k.id);
  document.querySelectorAll('[data-rm]').forEach(b => b.onclick = async () => { if (await act(() => api('POST', `locations/racks/${k.id}/remove`, { asset_id: +b.dataset.rm }))) { toast('Removed from the rack', 'success'); FORMS.rackview(arg); } });
};

FORMS.rackplace = async arg => {
  const [d, a] = await Promise.all([api('GET', 'locations/racks/' + arg), api('GET', 'assets')]), k = d.rack;
  const list = a.assets.filter(x => x.state !== 'ignored').sort((x, y) => x.hostname.localeCompare(y.hostname));
  formPage({ title: `Place a device in ${k.name}`, icon: 'fa-server', sub: 'Sites & Racks', back: '#f/rackview/' + arg, backLabel: 'Back to the rack', values: { h: 1, u: 1 },
    fields: [{ name: 'asset_id', label: 'Device', type: 'select', options: list.map(x => [x.id, `${x.hostname}${x.asset_tag ? ' (' + x.asset_tag + ')' : ''}`]) }, { name: 'u', label: `Lowest unit (1-${k.units})`, type: 'number', col: 6 }, { name: 'h', label: 'Height (U)', type: 'number', col: 6 }],
    note: 'The device takes the units from the lowest unit upward. A device already in a rack is moved. Units already taken are refused.',
    save: v => api('POST', `locations/racks/${arg}/place`, { asset_id: +v.asset_id, u: +v.u, h: +v.h }), done: () => { toast('Device placed', 'success'); } });
};

/** Put assets in a room: a checklist page, like the covered-assets page of a contract. */
FORMS.roomassign = async arg => {
  const [d, a] = await Promise.all([api('GET', 'locations'), api('GET', 'assets')]), room = d.data.flatMap(s => s.rooms.map(r => ({ ...r, site: s.name }))).find(x => +x.id === +arg);
  if (!room) { toast('Room not found', 'danger'); leaveTo('#locations'); return; }
  const back = locBack(), have = new Set(), list = a.assets.filter(x => x.state !== 'ignored' && +x.room_id !== +arg).sort((x, y) => x.hostname.localeCompare(y.hostname));
  $('#view').innerHTML = `<a href="${E(back)}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Sites &amp; Racks</a>${pageHead(`<i class="fa-solid fa-door-open me-2 text-info"></i>Put assets in ${E(room.site)} / ${E(room.name)}`, 'Sites & Racks')}
    <div class="card p-3 mb-3"><input class="form-control form-control-sm mb-2" id="raQ" placeholder="Filter ${list.length} asset(s)"><div id="raList"></div><div class="small text-secondary mt-2" id="raN"></div></div>
    <div class="form-bar d-flex gap-2 justify-content-end"><button class="btn btn-sm btn-outline-secondary" id="raCancel" type="button">Cancel</button><button class="btn btn-sm btn-info" id="raOk" type="button"><i class="fa-solid fa-floppy-disk"></i> Save</button></div>`;
  S.formHash = location.hash; S.dirty = null;
  const draw = () => {
    const q = $('#raQ').value.toLowerCase();
    $('#raList').innerHTML = list.filter(x => !q || (x.hostname + ' ' + (x.asset_tag || '') + ' ' + (x.site || '') + ' ' + (x.room || '')).toLowerCase().includes(q)).slice(0, 300)
      .map(x => `<div class="form-check"><input class="form-check-input" type="checkbox" id="ra${x.id}" data-id="${x.id}" ${have.has(+x.id) ? 'checked' : ''}><label class="form-check-label small" for="ra${x.id}">${E(x.hostname)} <span class="text-secondary">${E(x.asset_tag || '')} ${E([x.site, x.room].filter(Boolean).join(' / '))}</span></label></div>`).join('') || '<div class="text-secondary small">No assets match.</div>';
    $('#raList').querySelectorAll('input').forEach(i => i.onchange = () => { i.checked ? have.add(+i.dataset.id) : have.delete(+i.dataset.id); S.dirty = have.size ? { page: true } : null; $('#raN').textContent = have.size + ' selected'; });
    $('#raN').textContent = have.size + ' selected';
  };
  $('#raQ').oninput = draw; draw();
  $('#raCancel').onclick = () => leaveTo(back);
  $('#raOk').onclick = async () => { if (!have.size) return leaveTo(back); if (await act(() => api('POST', `locations/rooms/${arg}/assign`, { asset_ids: [...have] }))) { S.dirty = null; toast('Assets placed in the room', 'success'); leaveTo(back); } };
};

async function locationsView() {
  const d = await api('GET', 'locations'), w = can('assets.write');
  const bar = k => { const p = k.units ? Math.round(k.used * 100 / k.units) : 0; return `<div class="progress" style="height:5px;width:70px"><div class="progress-bar ${p >= 90 ? 'bg-danger' : p >= 70 ? 'bg-warning' : ''}" style="width:${p}%"></div></div>`; };
  $('#view').innerHTML = pageHead('Sites &amp; Racks', 'Where your equipment is: sites, the rooms in them, racks in the rooms and the devices mounted in each rack. Free-text site and room names on assets can be turned into records.',
    w ? '<button class="btn btn-sm btn-outline-info me-1" id="lText"><i class="fa-solid fa-wand-magic-sparkles"></i> Create from asset text</button><button class="btn btn-sm btn-info" id="lNew"><i class="fa-solid fa-plus"></i> New site</button>' : '') +
    `<div class="small text-secondary mb-2">${fmtN(d.unplaced)} managed asset(s) have no room yet.</div>` +
    (d.data.length ? d.data.map(s => `<div class="card mb-3"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2"><div><b>${E(s.name)}</b> <span class="small text-secondary">${E(s.address || '')}</span></div>
      <div>${w ? `<button class="btn btn-sm btn-outline-info" data-ar="${s.id}">Add room</button> <button class="btn btn-sm btn-outline-secondary" data-es="${s.id}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-ds="${s.id}" data-n="${E(s.name)}">Delete</button>` : ''}</div></div>
      <div class="list-group list-group-flush">${s.rooms.length ? s.rooms.map(r => `<div class="list-group-item"><div class="d-flex justify-content-between align-items-center flex-wrap gap-2"><div><i class="fa-solid fa-door-open text-secondary me-1"></i><b>${E(r.name)}</b> <span class="small text-secondary">${E(r.floor ? 'floor ' + r.floor + ', ' : '')}${fmtN(r.assets)} asset(s)</span></div>
        <div>${w ? `<button class="btn btn-sm btn-outline-info" data-ak="${r.id}">Add rack</button> <button class="btn btn-sm btn-outline-secondary" data-as="${r.id}">Put assets here</button> <button class="btn btn-sm btn-outline-secondary" data-er="${r.id}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-dr="${r.id}" data-n="${E(r.name)}">Delete</button>` : ''}</div></div>
        <div class="d-flex flex-wrap gap-2 mt-2">${r.racks.map(k => `<div class="border rounded p-2 small" style="min-width:160px"><a href="#f/rackview/${k.id}" class="fw-semibold">${E(k.name)}</a><div class="text-secondary">${fmtN(k.used)} / ${fmtN(k.units)} U, ${fmtN(k.assets)} device(s)</div>${bar(k)}
          ${w ? `<div class="mt-1"><a href="#f/locrack/${k.id}">Edit</a> <a href="#" data-dk="${k.id}" data-n="${E(k.name)}" class="text-danger ms-2">Delete</a></div>` : ''}</div>`).join('') || '<span class="small text-secondary">No racks.</span>'}</div></div>`).join('') : '<div class="list-group-item small text-secondary">No rooms yet.</div>'}</div></div>`).join('')
      : '<div class="card p-3 text-secondary">No sites yet. Add one, or create them from the site and room text already on your assets.</div>');
  if ($('#lNew')) $('#lNew').onclick = () => openForm('locsite');
  if ($('#lText')) $('#lText').onclick = async () => { if (await confirmModal({ title: 'Create from asset text', icon: 'fa-wand-magic-sparkles', button: 'Create', body: '<p class="small mb-0">Create a site and a room for every site / room name written on assets that have no room yet, and link those assets. Existing sites and rooms with the same names are reused. Nothing is deleted or renamed.</p>' })) { const r = await act(() => api('POST', 'locations/import-text', {})); if (r) { toast('Done', 'success'); locationsView(); } } };
  const on = (sel, fn) => document.querySelectorAll(sel).forEach(b => b.onclick = e => { e.preventDefault(); fn(b); });
  on('[data-ar]', b => openForm('locroom', 'new-' + b.dataset.ar)); on('[data-es]', b => openForm('locsite', b.dataset.es)); on('[data-ak]', b => openForm('locrack', 'new-' + b.dataset.ak));
  on('[data-er]', b => openForm('locroom', b.dataset.er)); on('[data-as]', b => openForm('roomassign', b.dataset.as));
  const del = (kind, path, what) => b => confirmModal({ title: `Delete ${kind}`, icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete ${kind} <b>${E(b.dataset.n)}</b>? ${what}</p>` }).then(async ok => { if (ok && await act(() => api('POST', path + b.dataset[kind === 'site' ? 'ds' : kind === 'room' ? 'dr' : 'dk'] + '/delete', {}))) { toast('Deleted', 'success'); locationsView(); } });
  on('[data-ds]', del('site', 'locations/sites/', 'It must have no rooms.')); on('[data-dr]', del('room', 'locations/rooms/', 'It must have no racks; its assets stay in the register without a room.')); on('[data-dk]', del('rack', 'locations/racks/', 'Its devices stay in the room.'));
}
TABS.locations = locationsView;
