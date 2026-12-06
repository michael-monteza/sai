/* Downloads: the collector, scanner, network discovery agent and Active Directory export. "Ready to connect" bundles already hold this server's address and a new key. */

/** POSTs (or GETs) and saves the zip the server returns. Errors come back as JSON and are shown as a toast. */
async function saveDownload(method, path, body) {
  const opt = { method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
  if (method !== 'GET') { opt.headers['Content-Type'] = 'application/json'; opt.headers['X-CSRF-Token'] = S.csrf; opt.body = JSON.stringify(body || {}); }
  const r = await fetch(`${BASE}/api/v1/console/${path}`, opt);
  if (r.status === 401) { location.href = BASE + '/login'; throw new Error('signed out'); }
  if (!r.ok) { const j = await r.json().catch(() => ({})); throw new Error(j.error?.message || 'Download failed'); }
  const name = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '')?.[1] || 'saip-download.zip';
  const url = URL.createObjectURL(await r.blob());
  const a = Object.assign(document.createElement('a'), { href: url, download: name }); document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 10000);
  return name;
}

const DL_KEY_TEXT = { enrollment: 'the company enrollment key', inventory: 'a new inventory-upload token', network: 'a new network-discovery token' };

async function downloadsView() {
  const r = await act(() => api('GET', 'downloads')); if (!r) return;
  const tools = r.data, anyReady = tools.some(t => t.ready);
  const readyBtn = (id, label) => `<button class="btn btn-sm btn-info" data-ready="${id}"><i class="fa-solid fa-key"></i> ${label}</button>`;
  const card = t => `<div class="card p-3 mb-3"><div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
      <div style="min-width:260px;flex:1"><h6 class="text-white mb-1">${E(t.title)}</h6><div class="small text-secondary">${E(t.what)}</div>
        <div class="small mt-1"><span class="text-secondary">Files:</span> <span class="mono">${E(t.files.join(', '))}</span></div></div>
      <div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-secondary" href="${dl('downloads/' + t.id)}"><i class="fa-solid fa-download"></i> Download</a>
        ${t.key ? (t.ready ? readyBtn(t.id, 'Download, ready to connect') : '<span class="small text-secondary align-self-center" title="Needs permission to create keys">ready-to-connect not available for your role</span>') : '<span class="small text-secondary align-self-center">no key needed</span>'}</div></div></div>`;
  $('#view').innerHTML = pageHead('Downloads', 'Scripts for devices and Active Directory. A <b>ready to connect</b> download already holds this server&rsquo;s address and a new key, so nothing has to be typed on the device.') +
    `<div class="alert alert-warning small py-2"><i class="fa-solid fa-triangle-exclamation me-1"></i> A ready-to-connect file contains a <b>key</b>. Keep it on the device or admin PC that needs it, do not email it or store it in a shared folder, and delete it when done. Each download creates its own key (named &ldquo;Download &hellip;&rdquo;); revoke one under <a href="#integrations">SIEM &amp; Webhooks</a> if a file is lost. Downloads are recorded in the Audit Log.</div>
     <div class="card p-3 mb-3"><div class="d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h6 class="text-white mb-1">Everything</h6><div class="small text-secondary">All the scripts in one folder${anyReady ? ', with a key for every tool your role may use' : ''}.</div></div>
      <div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-secondary" href="${dl('downloads/all')}"><i class="fa-solid fa-download"></i> Download all</a>${anyReady ? readyBtn('all', 'Download all, ready to connect') : ''}</div></div></div>` +
    tools.map(card).join('');
  document.querySelectorAll('[data-ready]').forEach(b => b.onclick = async () => {
    const id = b.dataset.ready, list = id === 'all' ? tools.filter(t => t.ready) : tools.filter(t => t.id === id);
    const items = list.map(t => `<li><b>${E(t.title)}</b>: ${DL_KEY_TEXT[t.key]}</li>`).join('');
    const rot = list.some(t => t.key === 'enrollment');
    if (!await confirmModal({ title: 'Create a key and download', icon: 'fa-key', button: 'Create and download',
      body: `<p class="small">This creates a new key for each of these and puts it in the downloaded file:</p><ul class="small">${items}</ul>${rot ? '<p class="small text-secondary mb-0">The enrollment key is reused if one is stored. If this company has none stored yet, a new one is created and an enrollment key copied earlier stops working (collectors that are already installed are not affected).</p>' : ''}` })) return;
    b.disabled = true;
    try { const n = await saveDownload('POST', 'downloads/ready', { tools: id === 'all' ? 'all' : [id] }); toast(`Downloaded ${n}. It contains a key: keep it safe.`, 'success'); }
    catch (e) { if (e.message !== 'signed out') toast(e.message, 'danger'); }
    b.disabled = false;
  });
}
TABS.downloads = downloadsView;
