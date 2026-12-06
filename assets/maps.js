'use strict';
/* Asset Map (sites on a map) and Network Map (subnets, devices and the links between them).
   No map or graph library: tiles are plain images placed by Web Mercator maths, the network map is an SVG drawn here.
   Uses helpers from ui.js / grid.js (api, act, toast, pageHead, E, can, fmtN). */

/* ---------------------------------------------------------------- Asset Map */
const MAP_TILE = 256;
const mapX = (lng, z) => (lng + 180) / 360 * MAP_TILE * 2 ** z;
const mapY = (lat, z) => { const s = Math.sin(lat * Math.PI / 180); return (0.5 - Math.log((1 + s) / (1 - s)) / (4 * Math.PI)) * MAP_TILE * 2 ** z; };
const mapLng = (x, z) => x / (MAP_TILE * 2 ** z) * 360 - 180;
const mapLat = (y, z) => { const n = Math.PI - 2 * Math.PI * y / (MAP_TILE * 2 ** z); return 180 / Math.PI * Math.atan(Math.sinh(n)); };

class SlippyMap {
  constructor(el, tileUrl, onClick) {
    this.el = el; this.tileUrl = tileUrl; this.onClick = onClick; this.lat = 20; this.lng = 0; this.z = 2; this.markers = []; this.tiles = new Map();
    el.classList.add('slippy'); el.style.cssText += ';position:relative;overflow:hidden;background:#1b2330;touch-action:none;user-select:none;cursor:grab';
    el.innerHTML = '<div class="sl-tiles" style="position:absolute;inset:0"></div><div class="sl-marks" style="position:absolute;inset:0"></div>' +
      '<div style="position:absolute;right:8px;top:8px" class="btn-group-vertical"><button class="btn btn-sm btn-dark" data-z="1" title="Zoom in">+</button><button class="btn btn-sm btn-dark" data-z="-1" title="Zoom out">&minus;</button></div>' +
      `<div class="small" style="position:absolute;left:6px;bottom:4px;background:#000a;padding:1px 6px;border-radius:3px">${/openstreetmap/.test(tileUrl) ? '&copy; OpenStreetMap contributors' : 'Map tiles: ' + E(new URL(tileUrl.replace(/\{[xyz]\}/g, '0')).host)}</div>`;
    this.tl = el.querySelector('.sl-tiles'); this.mk = el.querySelector('.sl-marks');
    let drag = null, moved = false;
    el.addEventListener('pointerdown', e => { if (e.target.closest('button,.sl-marker')) return; drag = { x: e.clientX, y: e.clientY }; moved = false; el.setPointerCapture(e.pointerId); el.style.cursor = 'grabbing'; });
    el.addEventListener('pointermove', e => { if (!drag) return; const dx = e.clientX - drag.x, dy = e.clientY - drag.y; if (Math.abs(dx) + Math.abs(dy) > 3) moved = true; drag = { x: e.clientX, y: e.clientY }; this.pan(-dx, -dy); });
    el.addEventListener('pointerup', e => { const was = drag; drag = null; el.style.cursor = this.onClick ? 'crosshair' : 'grab'; if (was && !moved && this.onClick) { const r = el.getBoundingClientRect(); this.onClick(this.at(e.clientX - r.left, e.clientY - r.top)); } });
    el.addEventListener('wheel', e => { e.preventDefault(); this.zoom(e.deltaY < 0 ? 1 : -1, e); }, { passive: false });
    el.querySelectorAll('[data-z]').forEach(b => b.onclick = () => this.zoom(+b.dataset.z));
    new ResizeObserver(() => this.draw()).observe(el);
  }
  size() { return [this.el.clientWidth || 600, this.el.clientHeight || 400]; }
  at(px, py) { const [w, h] = this.size(), cx = mapX(this.lng, this.z), cy = mapY(this.lat, this.z); return { lat: mapLat(cy + py - h / 2, this.z), lng: mapLng(cx + px - w / 2, this.z) }; }
  pan(dx, dy) { const cx = mapX(this.lng, this.z) + dx, cy = mapY(this.lat, this.z) + dy; this.lng = Math.max(-180, Math.min(180, mapLng(cx, this.z))); this.lat = Math.max(-80, Math.min(80, mapLat(cy, this.z))); this.draw(); }
  zoom(d, e) {
    const z = Math.max(1, Math.min(18, this.z + d)); if (z === this.z) return;
    if (e) { const r = this.el.getBoundingClientRect(), p = this.at(e.clientX - r.left, e.clientY - r.top); this.z = z; const [w, h] = this.size(), q = { x: mapX(p.lng, z) - (e.clientX - r.left - w / 2), y: mapY(p.lat, z) - (e.clientY - r.top - h / 2) }; this.lng = mapLng(q.x, z); this.lat = mapLat(q.y, z); }
    else this.z = z;
    this.draw();
  }
  fit(points) {
    if (!points.length) { this.lat = 20; this.lng = 0; this.z = 2; return this.draw(); }
    const [w, h] = this.size(); let z = 16;
    const lo = a => Math.min(...a), hi = a => Math.max(...a), la = points.map(p => p.latitude), lg = points.map(p => p.longitude);
    for (; z > 1; z--) { if (mapX(hi(lg), z) - mapX(lo(lg), z) < w - 120 && mapY(lo(la), z) - mapY(hi(la), z) < h - 120) break; }
    this.z = points.length === 1 ? Math.min(z, 12) : z; this.lat = (lo(la) + hi(la)) / 2; this.lng = (lo(lg) + hi(lg)) / 2; this.draw();
  }
  setMarkers(list) { this.markers = list; this.draw(); }
  draw() {
    const [w, h] = this.size(), z = this.z, cx = mapX(this.lng, z), cy = mapY(this.lat, z), n = 2 ** z, ox = cx - w / 2, oy = cy - h / 2, want = new Set();
    for (let tx = Math.floor(ox / MAP_TILE); tx <= Math.floor((ox + w) / MAP_TILE); tx++) for (let ty = Math.floor(oy / MAP_TILE); ty <= Math.floor((oy + h) / MAP_TILE); ty++) {
      if (ty < 0 || ty >= n) continue; const wx = ((tx % n) + n) % n, key = `${z}/${wx}/${ty}@${tx}`; want.add(key);
      let img = this.tiles.get(key);
      if (!img) { img = new Image(); img.alt = ''; img.draggable = false; img.referrerPolicy = 'origin'; /* tile servers require a referrer: only this console's address is sent */ img.style.cssText = `position:absolute;width:${MAP_TILE}px;height:${MAP_TILE}px`; img.onerror = () => { img.style.visibility = 'hidden'; }; img.src = this.tileUrl.replace('{z}', z).replace('{x}', wx).replace('{y}', ty); this.tl.appendChild(img); this.tiles.set(key, img); }
      img.style.left = Math.round(tx * MAP_TILE - ox) + 'px'; img.style.top = Math.round(ty * MAP_TILE - oy) + 'px';
    }
    for (const [k, img] of this.tiles) if (!want.has(k)) { img.remove(); this.tiles.delete(k); }
    this.mk.innerHTML = '';
    for (const m of this.markers) {
      const el = document.createElement('div'); el.className = 'sl-marker'; el.title = m.title || '';
      el.style.cssText = `position:absolute;left:${Math.round(mapX(m.lng, z) - ox)}px;top:${Math.round(mapY(m.lat, z) - oy)}px;transform:translate(-50%,-50%);min-width:30px;height:30px;padding:0 6px;border-radius:15px;background:${m.color};color:#fff;font-weight:600;font-size:12px;display:flex;align-items:center;justify-content:center;border:2px solid #fff;box-shadow:0 1px 4px #000a;cursor:pointer`;
      el.textContent = m.label; el.onclick = e => { e.stopPropagation(); m.onClick && m.onClick(); }; this.mk.appendChild(el);
    }
  }
}

async function assetMapView() {
  const d = await api('GET', 'map'), w = can('assets.write');
  let place = null, sel = null;
  const host = (() => { try { return new URL(d.tile_url.replace(/\{[xyz]\}/g, '0')).host; } catch { return ''; } })();
  $('#view').innerHTML = pageHead('Asset Map', 'Your sites on a map, with how many assets sit in them and how many open alerts those assets have. Positions are set on the site (Sites &amp; Racks) or by placing a site here.', '<a class="btn btn-sm btn-outline-info" href="#locations">Sites &amp; Racks</a>') +
    `<div class="row g-3"><div class="col-lg-8"><div class="card"><div id="amap" style="height:520px"></div></div>
       <div class="small text-secondary mt-1">The map pictures are loaded by your browser from <b>${E(host)}</b>; it receives the tile positions and this console's address, not site names, addresses or assets.</div></div>
     <div class="col-lg-4"><div class="card p-3 mb-3" id="aSel"><div class="small text-secondary">Select a site on the map.</div></div>
       <div class="card p-3"><div class="small text-uppercase text-info fw-semibold mb-2">Sites not placed (${d.unplaced.length})</div><div id="aUn">${d.unplaced.length ? '' : '<div class="small text-secondary">Every site has a position.</div>'}</div></div></div></div>`;
  const map = new SlippyMap($('#amap'), d.tile_url, p => { if (!place) return; act(() => api('POST', `map/sites/${place.id}/place`, p)).then(ok => { if (ok) { toast(`${place.name} placed`, 'success'); assetMapView(); } }); });
  const show = s => {
    sel = s; $('#aSel').innerHTML = `<div class="fw-semibold text-white">${E(s.name)}</div><div class="small text-secondary mb-2">${E(s.address || '')}</div>
      <div class="d-flex flex-wrap gap-3 small mb-2"><span><b>${fmtN(s.assets)}</b> assets</span><span><b>${fmtN(s.rooms)}</b> rooms</span><span><b>${fmtN(s.racks)}</b> racks</span><span><b>${fmtN(s.subnets)}</b> subnets</span></div>
      <div class="small mb-2">${s.alerts ? `<span class="pill ${s.critical ? 'p-bad' : 'p-warn'}">${fmtN(s.alerts)} open alert${s.alerts === 1 ? '' : 's'}</span> <a href="#health">Health &amp; Alerts</a>` : '<span class="pill p-ok">No open alerts</span>'}</div>
      <div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-info" href="#locations">Rooms and racks</a><a class="btn btn-sm btn-outline-info" href="#netmap?site=${s.id}">Network map</a>${w ? '<button class="btn btn-sm btn-outline-secondary" id="aClr">Remove position</button>' : ''}</div>`;
    if ($('#aClr')) $('#aClr').onclick = async () => { if (await act(() => api('POST', `map/sites/${s.id}/place`, { latitude: null, longitude: null }))) { toast('Position removed', 'success'); assetMapView(); } };
  };
  map.setMarkers(d.placed.map(s => ({ lat: s.latitude, lng: s.longitude, label: s.assets, title: `${s.name}: ${s.assets} assets${s.alerts ? ', ' + s.alerts + ' open alerts' : ''}`, color: s.critical ? '#dc3545' : s.alerts ? '#e0a100' : '#198754', onClick: () => { show(s); map.lat = s.latitude; map.lng = s.longitude; map.draw(); } })));
  map.fit(d.placed);
  d.unplaced.forEach(s => { const r = document.createElement('div'); r.className = 'd-flex justify-content-between align-items-center small mb-1'; r.innerHTML = `<span>${E(s.name)} <span class="text-secondary">${fmtN(s.assets)} assets</span></span>${w ? '<button class="btn btn-sm btn-outline-info">Place</button>' : ''}`;
    const b = r.querySelector('button'); if (b) b.onclick = () => { place = s; map.onClick = map.onClick; $('#amap').style.cursor = 'crosshair'; toast(`Click the map where ${s.name} is`, 'info'); }; $('#aUn').appendChild(r); });
}
TABS.map = assetMapView;

/* -------------------------------------------------------------- Network Map */
const NM = { R: 20, GAP: 46 };

function netLayout(d) {
  const hubs = d.subnets.map(s => ({ ...s, members: [] })), byId = new Map(hubs.map(h => [h.id, h])), nodes = new Map(d.nodes.map(n => [n.id, { ...n }]));
  for (const n of nodes.values()) { const h = byId.get(n.subnets[0]); if (h) h.members.push(n); }
  const sizes = hubs.map(h => { let k = 1, cap = 6; while (h.members.length > cap) { k++; cap += 6 * k; } return NM.GAP * (k + 1.4); });
  const pos = hubs.length === 1 ? [[0, 0]] : (() => { const ring = Math.max(...sizes) * Math.max(1.2, hubs.length / 3.2); return hubs.map((_, i) => { const a = 2 * Math.PI * i / hubs.length - Math.PI / 2; return [Math.cos(a) * ring, Math.sin(a) * ring]; }); })();
  hubs.forEach((h, i) => {
    [h.x, h.y] = pos[i]; let k = 1, i0 = 0;
    while (i0 < h.members.length) { const cap = 6 * k, ring = h.members.slice(i0, i0 + cap); ring.forEach((n, j) => { const a = 2 * Math.PI * j / ring.length + k; n.x = h.x + Math.cos(a) * NM.GAP * (k + 1.1); n.y = h.y + Math.sin(a) * NM.GAP * (k + 1.1); }); i0 += cap; k++; }
  });
  return { hubs, nodes };
}

async function networkMapView() {
  const q = new URLSearchParams((location.hash.split('?')[1] || '')), site0 = q.get('site') || '', sub0 = q.get('subnet') || '';
  const d = await api('GET', 'map/network' + (site0 || sub0 ? `?${site0 ? 'site=' + site0 : ''}${sub0 ? '&subnet=' + sub0 : ''}` : ''));
  const all = await api('GET', 'ipam').catch(() => ({ subnets: [] }));
  let links = true, focus = null, term = '';
  $('#view').innerHTML = pageHead('Network Map', 'Subnets with the devices seen in them, and the observed or manual links between devices. Built from IP Addresses, scans, discovery and device dependencies; nothing here scans the network.', '<a class="btn btn-sm btn-outline-info" href="#ipam">IP Addresses</a>') +
    `<div class="d-flex flex-wrap gap-2 align-items-center mb-2"><select id="nSub" class="form-select form-select-sm" style="width:auto"><option value="">All subnets</option>${all.subnets.map(s => `<option value="${s.id}" ${String(s.id) === sub0 ? 'selected' : ''}>${E(s.name)} ${E(s.cidr)}</option>`).join('')}</select>
      <input id="nFind" class="form-control form-control-sm" style="width:200px" placeholder="Find a device"><div class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="nLinks" checked><label class="form-check-label small" for="nLinks">Links between devices</label></div>
      <span class="small text-secondary ms-auto">${fmtN(d.nodes.length)} devices, ${fmtN(d.edges.length)} links${d.truncated ? ', first 300 shown' : ''}</span></div>
    <div class="row g-3"><div class="col-lg-9"><div class="card"><div id="nmap" style="height:560px;overflow:hidden;background:#141b26;cursor:grab"></div></div>
      <div class="small text-secondary mt-1"><span class="pill p-info">Subnet</span> <span class="pill p-mute">Device</span> green dotted line: a host and its virtual machine. Dashed outline: Discovered, not adopted. Red outline: open alert. Click a device to see what it depends on and what depends on it.</div></div>
    <div class="col-lg-3"><div class="card p-3" id="nSel"><div class="small text-secondary">Select a device or subnet.</div></div></div></div>`;
  if (!d.subnets.length) { $('#nmap').innerHTML = '<div class="p-4 small text-secondary">No subnets with devices yet. Add subnets on IP Addresses, then run scans or network discovery.</div>'; }
  const L = netLayout(d), svgNS = 'http://www.w3.org/2000/svg';
  const xs = [...L.hubs.map(h => h.x), ...[...L.nodes.values()].map(n => n.x)].filter(Number.isFinite), ys = [...L.hubs.map(h => h.y), ...[...L.nodes.values()].map(n => n.y)].filter(Number.isFinite);
  const pad = 140, vb = { x: Math.min(0, ...xs) - pad, y: Math.min(0, ...ys) - pad, w: Math.max(400, Math.max(0, ...xs) - Math.min(0, ...xs) + 2 * pad), h: Math.max(300, Math.max(0, ...ys) - Math.min(0, ...ys) + 2 * pad) };
  const svg = document.createElementNS(svgNS, 'svg'); svg.setAttribute('width', '100%'); svg.setAttribute('height', '100%'); $('#nmap').appendChild(svg);
  const setVB = () => svg.setAttribute('viewBox', `${vb.x} ${vb.y} ${vb.w} ${vb.h}`); setVB();
  const nb = new Map(); d.edges.forEach(e => { (nb.get(e.from) || nb.set(e.from, new Set()).get(e.from)).add(e.to); (nb.get(e.to) || nb.set(e.to, new Set()).get(e.to)).add(e.from); });
  const draw = () => {
    const on = id => !focus || id === focus || (nb.get(focus) || new Set()).has(id), hit = n => term && (n.hostname + ' ' + n.ips.join(' ')).toLowerCase().includes(term);
    let h = '';
    for (const n of L.nodes.values()) for (const sid of n.subnets.slice(1)) { const hub = L.hubs.find(x => x.id === sid); if (hub) h += `<line x1="${n.x}" y1="${n.y}" x2="${hub.x}" y2="${hub.y}" stroke="#4b5a70" stroke-width="1" stroke-dasharray="2 4"/>`; }
    for (const hub of L.hubs) for (const n of hub.members) h += `<line x1="${hub.x}" y1="${hub.y}" x2="${n.x}" y2="${n.y}" stroke="#334155" stroke-width="1" opacity="${on(n.id) ? 1 : .15}"/>`;
    if (links) for (const e of d.edges) { const a = L.nodes.get(e.from), b = L.nodes.get(e.to); if (!a || !b) continue; const lit = !focus || e.from === focus || e.to === focus; h += `<line x1="${a.x}" y1="${a.y}" x2="${b.x}" y2="${b.y}" stroke="${e.kind === 'manual' ? '#a78bfa' : e.kind === 'hosts' ? '#4ade80' : '#38bdf8'}" stroke-width="${lit && focus ? 2.2 : 1.2}" opacity="${lit ? .9 : .1}" ${e.kind === 'manual' ? 'stroke-dasharray="6 3"' : e.kind === 'hosts' ? 'stroke-dasharray="2 3"' : ''}><title>${e.kind === 'hosts' ? E(a.hostname) + ' hosts virtual machine ' + E(b.hostname) : E(a.hostname) + ' depends on ' + E(b.hostname) + (e.port ? ' (port ' + e.port + ')' : '')}</title></line>`; }
    for (const hub of L.hubs) h += `<g data-hub="${hub.id}" style="cursor:pointer"><circle cx="${hub.x}" cy="${hub.y}" r="${NM.R * 1.5}" fill="#0c4a6e" stroke="${hub.conflicts ? '#ef4444' : hub.percent >= 90 ? '#eab308' : '#38bdf8'}" stroke-width="3"/><text x="${hub.x}" y="${hub.y + 4}" text-anchor="middle" fill="#fff" font-size="11" font-weight="600">${hub.percent}%</text><text x="${hub.x}" y="${hub.y - NM.R * 1.5 - 6}" text-anchor="middle" fill="#e2e8f0" font-size="12">${E(hub.name)}</text><text x="${hub.x}" y="${hub.y + NM.R * 1.5 + 14}" text-anchor="middle" fill="#94a3b8" font-size="10">${E(hub.cidr)}</text></g>`;
    for (const n of L.nodes.values()) h += `<g data-node="${n.id}" style="cursor:pointer" opacity="${on(n.id) ? 1 : .2}"><circle cx="${n.x}" cy="${n.y}" r="${NM.R}" fill="#1e293b" stroke="${n.alerts ? '#ef4444' : hit(n) ? '#facc15' : '#64748b'}" stroke-width="${n.alerts || hit(n) ? 3 : 1.5}" ${n.state === 'discovered' ? 'stroke-dasharray="4 3"' : ''}/><foreignObject x="${n.x - 9}" y="${n.y - 10}" width="18" height="18"><div xmlns="http://www.w3.org/1999/xhtml" style="color:#cbd5e1;font-size:13px;text-align:center;line-height:18px"><i class="fa-solid ${E(n.icon)}"></i></div></foreignObject><text x="${n.x}" y="${n.y + NM.R + 11}" text-anchor="middle" fill="#cbd5e1" font-size="9">${E(n.hostname.slice(0, 16))}</text><title>${E(n.hostname)} (${E(n.type)}) ${E(n.ips.join(', '))}</title></g>`;
    svg.innerHTML = h;
    svg.querySelectorAll('[data-node]').forEach(g => g.onclick = e => { e.stopPropagation(); selNode(L.nodes.get(+g.dataset.node)); });
    svg.querySelectorAll('[data-hub]').forEach(g => g.onclick = e => { e.stopPropagation(); selHub(L.hubs.find(x => x.id === +g.dataset.hub)); });
  };
  const selNode = n => {
    focus = n.id; const out = d.edges.filter(e => e.from === n.id), inn = d.edges.filter(e => e.to === n.id), nm = id => (L.nodes.get(id) || {}).hostname || '#' + id;
    $('#nSel').innerHTML = `<div class="fw-semibold text-white"><i class="fa-solid ${E(n.icon)} me-1"></i><a href="#asset/${n.id}">${E(n.hostname)}</a></div><div class="small text-secondary mb-2">${E(n.type)}${n.state === 'discovered' ? ', Discovered' : ''}<br><span class="mono">${E(n.ips.join(', '))}</span></div>
      ${n.alerts ? `<div class="mb-2"><span class="pill p-bad">${n.alerts} open alert${n.alerts === 1 ? '' : 's'}</span> <a href="#health" class="small">Health &amp; Alerts</a></div>` : ''}
      <div class="small text-uppercase text-info fw-semibold">Depends on (${out.length})</div>${out.slice(0, 12).map(e => `<div class="small">${E(nm(e.to))}${e.port ? ' <span class="text-secondary">:' + e.port + '</span>' : ''}</div>`).join('') || '<div class="small text-secondary">Nothing observed</div>'}
      <div class="small text-uppercase text-info fw-semibold mt-2">Depended on by (${inn.length})</div>${inn.slice(0, 12).map(e => `<div class="small">${E(nm(e.from))}${e.port ? ' <span class="text-secondary">:' + e.port + '</span>' : ''}</div>`).join('') || '<div class="small text-secondary">Nothing observed</div>'}
      <div class="mt-2 d-flex gap-2"><a class="btn btn-sm btn-outline-info" href="#asset/${n.id}/dependencies">Impact</a><button class="btn btn-sm btn-outline-secondary" id="nClr">Clear focus</button></div>`;
    $('#nClr').onclick = () => { focus = null; $('#nSel').innerHTML = '<div class="small text-secondary">Select a device or subnet.</div>'; draw(); }; draw();
  };
  const selHub = h => { focus = null; $('#nSel').innerHTML = `<div class="fw-semibold text-white">${E(h.name)}</div><div class="small text-secondary mono mb-2">${E(h.cidr)}${h.vlan ? ' VLAN ' + h.vlan : ''}</div><div class="small">${E(h.site_name || 'No site')}<br>${h.percent}% used, ${fmtN(h.used)} seen${h.conflicts ? ', <span class="text-danger">' + h.conflicts + ' conflict(s)</span>' : ''}<br>${fmtN(h.members.length)} devices drawn here</div><a class="btn btn-sm btn-outline-info mt-2" href="#f/subnetview/${h.id}">Open subnet</a>`; draw(); };
  $('#nSub').onchange = e => { location.hash = '#netmap' + (e.target.value ? '?subnet=' + e.target.value : ''); };
  $('#nFind').oninput = e => { term = e.target.value.trim().toLowerCase(); const m = term ? [...L.nodes.values()].find(n => (n.hostname + ' ' + n.ips.join(' ')).toLowerCase().includes(term)) : null; if (m) { vb.x = m.x - vb.w / 2; vb.y = m.y - vb.h / 2; setVB(); } draw(); };
  $('#nLinks').onchange = e => { links = e.target.checked; draw(); };
  let drag = null;
  svg.addEventListener('pointerdown', e => { drag = { x: e.clientX, y: e.clientY }; svg.setPointerCapture(e.pointerId); });
  svg.addEventListener('pointermove', e => { if (!drag) return; const k = vb.w / svg.clientWidth; vb.x -= (e.clientX - drag.x) * k; vb.y -= (e.clientY - drag.y) * k; drag = { x: e.clientX, y: e.clientY }; setVB(); });
  svg.addEventListener('pointerup', () => { drag = null; });
  svg.addEventListener('wheel', e => { e.preventDefault(); const f = e.deltaY < 0 ? .85 : 1.18, r = svg.getBoundingClientRect(), px = vb.x + (e.clientX - r.left) / r.width * vb.w, py = vb.y + (e.clientY - r.top) / r.height * vb.h; vb.w *= f; vb.h *= f; vb.x = px - (e.clientX - r.left) / r.width * vb.w; vb.y = py - (e.clientY - r.top) / r.height * vb.h; setVB(); }, { passive: false });
  draw();
}
TABS.netmap = networkMapView;
