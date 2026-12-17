'use strict';
/* Administration: User Management (RBAC), Companies, Audit Log, own-password change. Uses ui.js + grid.js. */

/** Change password: a form page (#f/password), opened from the sidebar. */
FORMS.password = async () => formPage({ title: 'Change password', icon: 'fa-key', sub: 'Your account', back: formBack('#overview'), backLabel: 'Back', submit: 'Change password', note: 'Minimum 12 characters with at least three of: lowercase, uppercase, digits, symbols. Your other sessions are signed out.',
  fields: [{ name: 'current_password', label: 'Current password', type: 'password', required: true }, { name: 'new_password', label: 'New password', type: 'password', required: true, maxlength: 200 }, { name: 'confirm', label: 'Repeat new password', type: 'password', required: true }],
  save: async v => { if (v.new_password !== v.confirm) { const e = new Error('The two new passwords do not match.'); e.details = { confirm: 'Does not match' }; throw e; } return api('POST', 'me/password', { current_password: v.current_password, new_password: v.new_password }); },
  done: () => { toast('Password changed', 'success'); } });

/** Two-step sign-in (authenticator app + recovery codes) and the list of your signed-in sessions: #f/security. */
FORMS.security = async () => {
  const s = await api('GET', 'me/security');
  const sess = s.sessions.map(x => `<tr><td>${E(x.ip || '')}</td><td class="small text-secondary">${E((x.user_agent || '').slice(0, 70))}</td><td>${E(String(x.created_at).slice(0, 16))}</td><td>${E(String(x.last_seen).slice(0, 16))}</td><td>${x.current ? '<span class="pill p-ok">THIS SESSION</span>' : `<button class="btn btn-sm btn-outline-danger" data-rv="${x.id}">Sign out</button>`}</td></tr>`).join('');
  $('#view').innerHTML = `<a href="#overview" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back</a>${pageHead('<i class="fa-solid fa-shield-halved me-2 text-info"></i>Two-step sign-in and sessions', 'Your account')}
    <div class="card p-3 mb-3"><h6>Two-step sign-in <span class="pill ${s.mfa_enabled ? 'p-ok' : 'p-mute'} ms-1">${s.mfa_enabled ? 'ON' : 'OFF'}</span></h6>
      <p class="small text-secondary">Adds a 6-digit code from an authenticator app (Microsoft Authenticator, Google Authenticator and others) after your password. ${s.mfa_required ? '<b>Your company requires it.</b>' : ''}</p>
      <div id="mfaBody">${s.mfa_enabled ? `<p class="small">Recovery codes left: <b>${s.recovery_codes_left}</b></p><div class="row g-2" style="max-width:32rem"><div class="col-6"><input id="mDpw" type="password" class="form-control form-control-sm" placeholder="Password" autocomplete="current-password"></div><div class="col-6"><input id="mDcode" class="form-control form-control-sm" placeholder="Code or recovery code" autocomplete="off"></div></div>${s.mfa_required ? '' : '<button class="btn btn-sm btn-outline-danger mt-2" id="mOff">Turn off</button>'}` : '<button class="btn btn-sm btn-info" id="mOn"><i class="fa-solid fa-qrcode"></i> Set up</button>'}</div></div>
    <div class="card p-3"><div class="d-flex justify-content-between align-items-center"><h6 class="mb-0">Signed-in sessions</h6>${s.sessions.length > 1 ? '<button class="btn btn-sm btn-outline-secondary" id="rvAll">Sign out all others</button>' : ''}</div>
      <table class="table table-sm align-middle mt-2"><thead><tr><th>Address</th><th>Browser</th><th>Signed in</th><th>Last seen</th><th></th></tr></thead><tbody>${sess}</tbody></table>${s.max_sessions ? `<p class="small text-secondary mb-0">Your company allows ${s.max_sessions} at a time; the oldest is signed out when you exceed it.</p>` : ''}</div>`;
  document.querySelectorAll('[data-rv]').forEach(b => b.onclick = () => act(async () => { await api('POST', 'me/sessions/' + b.dataset.rv + '/revoke', {}); toast('Session signed out', 'success'); FORMS.security(); }));
  $('#rvAll') && ($('#rvAll').onclick = () => act(async () => { await api('POST', 'me/sessions/revoke-others', {}); toast('Other sessions signed out', 'success'); FORMS.security(); }));
  $('#mOff') && ($('#mOff').onclick = () => act(async () => { await api('POST', 'me/mfa/disable', { password: $('#mDpw').value, code: $('#mDcode').value }); toast('Two-step sign-in is off', 'success'); FORMS.security(); }));
  $('#mOn') && ($('#mOn').onclick = () => act(async () => {
    const r = await api('POST', 'me/mfa/setup', {});
    $('#mfaBody').innerHTML = `<p class="small">1. In your authenticator app add an account by entering this key:</p><p class="mono fs-6">${E(r.secret.replace(/(.{4})/g, '$1 ').trim())}</p><p class="small text-secondary">Address for apps that accept it: <span class="mono">${E(r.otpauth)}</span></p>
      <p class="small">2. Enter the 6-digit code it shows:</p><div class="d-flex gap-2" style="max-width:20rem"><input id="mCode" class="form-control form-control-sm" inputmode="numeric" maxlength="6" autocomplete="off"><button class="btn btn-sm btn-info" id="mConfirm">Turn on</button></div>`;
    $('#mConfirm').onclick = () => act(async () => { const c = await api('POST', 'me/mfa/enable', { code: $('#mCode').value }); $('#mfaBody').innerHTML = `<div class="alert alert-warning small"><b>Save these recovery codes now.</b> Each works once if you lose your phone. They are not shown again.</div><pre class="mono">${c.recovery_codes.map(E).join('\n')}</pre><button class="btn btn-sm btn-info" id="mDone">I saved them</button>`; $('#mDone').onclick = () => FORMS.security(); });
  }));
};

/** Add or edit a console user: #f/user or #f/user/{id}. */
FORMS.user = async arg => {
  const [{ users: rows }, { roles }] = await Promise.all([api('GET', 'users'), api('GET', 'roles')]);
  const u = arg ? rows.find(x => +x.id === +arg) : null;
  if (arg && !u) { toast('User not found', 'danger'); leaveTo('#users'); return; }
  const sup = can('tenants.read'), me = S.me.user, roleLabel = Object.fromEntries(roles.map(r => [r.role, r.label])), assignable = roles.filter(r => r.assignable);
  const fields = [];
  if (!u) fields.push({ name: 'username', label: 'Username', required: true, maxlength: 60, col: 6, help: 'Letters, digits . _ @ - (3-60)' });
  else fields.push({ name: 'username', label: 'Username', readonly: true, col: 6 });
  fields.push({ name: 'display_name', label: 'Display name', maxlength: 100, col: 6 }, { name: 'email', label: 'Email', type: 'email', maxlength: 190, col: 6 },
    { name: 'role', label: 'Role', type: 'select', col: 6, options: (u && !assignable.some(r => r.role === u.role) ? [[u.role, roleLabel[u.role]]] : []).concat(assignable.map(r => [r.role, r.label])), readonly: u && u.id == me.id });
  if (sup) fields.push({ name: 'tenant_id', label: 'Company', type: 'select', col: 6, options: [['', '- none (platform admin) -']].concat(S.me.tenants.map(t => [t.id, t.name])), help: 'Not used by platform administrators.' });
  fields.push({ name: 'password', label: u ? 'Reset password (optional)' : 'Initial password', type: 'password', required: !u, maxlength: 200, col: 6, help: 'Min 12 characters, three of four character classes.' });
  if (u) fields.push({ name: 'active', label: 'Account active', type: 'checkbox', col: 6 }, { name: 'unlock', label: 'Clear lockout', type: 'checkbox', col: 6 }, { name: 'local_login', label: 'Allow password sign-in (turn off for Google-only)', type: 'checkbox', col: 12 }, ...(+u.google_linked ? [{ name: 'unlink_google', label: 'Unlink Google account (re-enables password sign-in)', type: 'checkbox', col: 12 }] : []));
  return formPage({ title: u ? `Edit ${u.username}` : 'Add user', icon: 'fa-user-pen', sub: 'User Management', back: formBack('#users'), backLabel: 'Back to User Management', values: u ? { ...u, password: '', active: !!+u.active, local_login: !!+u.local_login } : { role: assignable[assignable.length - 1]?.role || 'viewer', tenant_id: S.me.tenant?.id }, fields,
    save: v => { const b = { ...v }; if (u) { delete b.username; if (!b.password) delete b.password; if (u.id == me.id) { delete b.role; delete b.active; delete b.local_login; } if (!b.unlink_google) delete b.unlink_google; } if (!sup || b.role === 'super_admin') b.tenant_id = b.role === 'super_admin' ? null : undefined; return api('POST', u ? 'users/' + u.id : 'users', b); },
    done: () => { toast(u ? 'User updated' : 'User created', 'success'); } });
};

/** Add or edit a company: #f/company or #f/company/{id}. A new company ends on the show-once enrollment key. */
FORMS.company = async arg => {
  const { tenants } = await api('GET', 'tenants'), t = arg ? tenants.find(x => +x.id === +arg) : null;
  if (arg && !t) { toast('Company not found', 'danger'); leaveTo('#companies'); return; }
  return formPage({ title: t ? `Edit ${t.name}` : 'Add company', icon: 'fa-building', sub: 'Companies', back: formBack('#companies'), backLabel: 'Back to Companies', values: t ? { ...t, licence_required: !!+t.licence_required, separation_of_duties: !!+t.separation_of_duties, mfa_required: !!+t.mfa_required } : {},
    fields: [{ name: 'name', label: 'Company name', required: true, maxlength: 150 }, { name: 'privacy_role', label: 'Role under the Data Privacy Act', type: 'select', options: [['controller', 'Personal information controller (decides why and how data is processed)'], ['processor', "Personal information processor (processes on a customer's instructions)"]], help: "Used by the NPC compliance view. Confirm with the customer's data protection officer." }, { name: 'licence_required', label: 'Licence required (Foundation only until a licence file is installed)', type: 'checkbox', help: 'Turn on for new customers and trials. Leave off for a company that already uses everything.' }, { name: 'mfa_required', label: 'Require two-step sign-in for every user of this company', type: 'checkbox', help: 'Users without it can only open their account page until they set it up.' }, { name: 'ip_allowlist', label: 'Allowed network addresses (optional)', mono: true, maxlength: 1000, help: 'Addresses or ranges such as 203.0.113.0/24, separated by commas. Empty = anywhere. Platform administrators are not affected.' }, { name: 'max_sessions', label: 'Concurrent sessions per user (optional, 1-20)', maxlength: 2 }, { name: 'separation_of_duties', label: 'Separation of duties (risk acceptance and snapshot sign-off by a different person)', type: 'checkbox', help: 'Off by default. When on, the person who recorded a risk or took a snapshot cannot be the one who accepts or signs it.' }].concat(t ? [{ name: 'status', label: 'Status', type: 'select', options: [['active', 'Active'], ['suspended', 'Suspended (collectors and users blocked)']] }] : [{ name: 'slug', label: 'Short name (optional)', maxlength: 60, mono: true, help: 'Used in URLs and tools; letters, digits, hyphen.' }]),
    note: t ? '' : 'A new company gets its own AI register, ISO 42001 controls, policies and enrollment key.',
    save: v => api('POST', t ? 'tenants/' + t.id : 'tenants', t ? { name: v.name, status: v.status, privacy_role: v.privacy_role, licence_required: !!v.licence_required, separation_of_duties: !!v.separation_of_duties, mfa_required: !!v.mfa_required, ip_allowlist: v.ip_allowlist || '', max_sessions: v.max_sessions || null } : v),
    done: r => { if (t) { toast('Company updated', 'success'); return; } toast('Company created', 'success'); S.secret = { title: 'Enrollment key', sub: r.name || 'Companies', note: "Shown once. Give it to the installer of this company's collectors.", text: r.enrollment_key, back: '#companies' }; return '#f/secret'; } });
};

/** Module licence for one company (#f/modules/{id}): switch each module on or off, with an optional last day; a read-only role-by-module matrix below. */
FORMS.modules = async arg => {
  const [{ tenants }, { modules }] = await Promise.all([api('GET', 'tenants'), api('GET', 'tenants/' + (+arg || 0) + '/modules').catch(() => ({ modules: null }))]), t = tenants.find(x => +x.id === +arg);
  if (!t || !modules) { toast('Company not found', 'danger'); leaveTo('#companies'); return; }
  const lic = (await api('GET', 'tenants/' + t.id + '/licence').catch(() => ({ licence: { installed: false, state: 'none' } }))).licence, wl = can('tenants.write');
  const cur = S.me.tenant && +S.me.tenant.id === +t.id, m = cur ? await api('GET', 'modules/matrix').catch(() => null) : null;
  $('#view').innerHTML = `<a href="#companies" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Companies</a>${pageHead(`<i class="fa-solid fa-puzzle-piece me-2 text-info"></i>Modules for ${E(t.name)}`, 'Companies')}
    <div class="card p-3 mb-3"><p class="small text-secondary">A module that is off disappears from the menu and its API refuses requests for this company. Data is kept. The optional date is the last day the module works.</p>
    <table class="table table-sm align-middle"><thead><tr><th>Module</th><th>On</th><th>Last day (optional)</th><th>Status</th></tr></thead><tbody>${modules.map(x => `<tr><td><b>${E(x.label)}</b> <span class="pill p-mute ms-1">${E(x.pack)}</span><div class="small text-secondary">${E(x.about)}</div></td>
      <td><div class="form-check form-switch"><input class="form-check-input" type="checkbox" data-m="${E(x.module)}" ${x.enabled ? 'checked' : ''}></div></td>
      <td><input type="date" class="form-control form-control-sm" style="max-width:11rem" data-x="${E(x.module)}" value="${E((x.expires_at || '').slice(0, 10))}"></td>
      <td><span class="pill ${x.active ? 'p-ok' : 'p-warn'}">${x.active ? 'LICENSED' : x.by_licence ? 'NOT IN LICENCE FILE' : 'OFF'}</span></td></tr>`).join('')}</tbody></table>
    <div><button class="btn btn-info btn-sm" id="mSave"><i class="fa-solid fa-floppy-disk"></i> Save</button></div></div>
    ${licenceCard(lic, wl)}
    ${m ? `<div class="card p-3"><h6>Who can use what (this company)</h6><table class="table table-sm"><thead><tr><th>Module</th>${m.roles.map(r => `<th>${E(r.label)}</th>`).join('')}</tr></thead><tbody>${m.matrix.map(x => `<tr><td>${E(x.label)} ${x.licensed ? '' : '<span class="pill p-warn">OFF</span>'}</td>${m.roles.map(r => `<td>${x.roles[r.role] ? x.roles[r.role] + ' permissions' : '-'}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : ''}`;
  $('#lInstall') && ($('#lInstall').onclick = () => act(async () => { await api('POST', 'tenants/' + t.id + '/licence', { licence: $('#lText').value }); toast('Licence installed', 'success'); if (cur) location.reload(); else FORMS.modules(arg); }));
  $('#lRemove') && ($('#lRemove').onclick = async () => { if (await confirmModal({ title: 'Remove licence file', icon: 'fa-trash', danger: true, button: 'Remove', body: '<p class="small mb-0">Remove the licence file? The company goes back to the module switches above and has no asset limit.</p>' }) && await act(() => api('POST', 'tenants/' + t.id + '/licence/remove', {}))) { toast('Licence removed', 'success'); if (cur) location.reload(); else FORMS.modules(arg); } });
  $('#mSave').onclick = () => act(async () => { await api('POST', 'tenants/' + t.id + '/modules', { modules: modules.map(x => ({ module: x.module, enabled: $(`[data-m="${x.module}"]`).checked, expires_at: $(`[data-x="${x.module}"]`).value || null })) }); toast('Modules saved', 'success'); if (cur) location.reload(); else FORMS.modules(arg); });
};

/** Licence file card for the Modules page: current state, what it allows, asset use against the limit, and install / remove for platform administrators. */
function licenceCard(l, writable) {
  const pill = { none: ['p-mute', 'NO LICENCE FILE'], active: ['p-ok', 'ACTIVE'], grace: ['p-warn', 'IN GRACE PERIOD'], expired: ['p-bad', 'EXPIRED'], unverified: ['p-warn', 'CANNOT BE VERIFIED'] }[l.state] || ['p-mute', l.state];
  const pct = l.asset_limit ? Math.min(100, Math.round(l.assets_used * 100 / l.asset_limit)) : null;
  const body = !l.installed ? `<p class="small text-secondary mb-2">${l.licence_required ? 'This company needs a licence: only Foundation (dashboard, users, audit, settings and this page) works until a file is installed.' : 'No licence file is installed: this company uses only the module switches above, with no asset limit.'}${l.key_installed ? '' : ' This server has no verification key (config/licence-public.key), so a file cannot be installed yet.'}</p>`
    : `<table class="table table-sm mb-2"><tbody><tr><th class="fw-normal text-secondary" style="width:30%">Licence</th><td class="mono">${E(l.licence_id)}</td></tr>
      ${l.company ? `<tr><th class="fw-normal text-secondary">Issued for</th><td>${E(l.company)} on ${E(l.issued_at)}</td></tr><tr><th class="fw-normal text-secondary">Modules</th><td>${l.modules.length ? l.modules.map(x => `<span class="pill p-info me-1">${E(x)}</span>`).join('') : 'none'}</td></tr>
      ${l.edition || l.trial ? `<tr><th class="fw-normal text-secondary">Edition</th><td>${E(l.edition || '')} ${l.trial ? '<span class="pill p-warn ms-1">TRIAL</span>' : ''}</td></tr>` : ''}
      <tr><th class="fw-normal text-secondary">Expires</th><td>${l.expires_at ? E(l.expires_at) + (l.days_left < 0 ? ` (${-l.days_left} days ago` + (l.grace_days ? `, grace ${l.grace_days} days` : '') + ')' : ` (${l.days_left} days left)`) : 'never'}</td></tr>
      <tr><th class="fw-normal text-secondary">Managed assets</th><td>${l.asset_limit === null ? `${l.assets_used} (no limit)` : `${l.assets_used} of ${l.asset_limit} <div class="progress mt-1" style="height:6px"><div class="progress-bar ${pct >= 100 ? 'bg-danger' : pct >= 90 ? 'bg-warning' : ''}" style="width:${pct}%"></div></div>`}</td></tr>` : '<tr><td colspan="2" class="text-secondary">The file cannot be checked on this server, so it has no effect.</td></tr>'}
      ${Object.keys(l.features || {}).length ? `<tr><th class="fw-normal text-secondary">Restricted features</th><td>${Object.entries(l.features).map(([m, f]) => `<span class="pill p-mute me-1">${E(m)}: ${E(f.join(', ') || 'none')}</span>`).join('')}</td></tr>` : ''}
      ${Object.entries(l.limits || {}).filter(([k, v]) => v !== null && k !== 'managed_assets').length ? `<tr><th class="fw-normal text-secondary">Limits</th><td>${Object.entries(l.limits).filter(([k, v]) => v !== null && k !== 'managed_assets').map(([k, v]) => `<span class="pill p-mute me-1">${E(k.replace('_', ' '))}: ${v}</span>`).join('')}</td></tr>` : ''}
      <tr><th class="fw-normal text-secondary">Installed</th><td>${E(String(l.uploaded_at || '').slice(0, 16))} by ${E(l.uploaded_by || '')}</td></tr></tbody></table>`;
  return `<div class="card p-3 mb-3"><h6>Licence file <span class="pill ${pill[0]} ms-1">${pill[1]}</span></h6>${body}
    <p class="small text-secondary mb-2">While a licence is active, only the modules it lists work (the switches above can restrict further). After the expiry and grace period every licensed module is off; users, companies, audit and settings stay available so a new file can be installed. The asset limit stops new managed assets (adopting, importing, receiving) and never removes existing ones.</p>
    ${writable ? `<label class="form-label small">Paste a licence file to install or replace it</label><textarea id="lText" class="form-control form-control-sm mono mb-2" rows="4" spellcheck="false"></textarea>
      <div class="d-flex gap-2"><button class="btn btn-sm btn-info" id="lInstall"><i class="fa-solid fa-file-circle-check"></i> Install licence</button>${l.installed ? '<button class="btn btn-sm btn-outline-danger" id="lRemove"><i class="fa-solid fa-trash"></i> Remove</button>' : ''}</div>` : ''}</div>`;
}

/** One audit entry as a page (#f/auditentry/{id}), read from the same filtered list the log shows. */
const auditDiff = l => { try { const b = JSON.parse(l.before_json || 'null') || {}, a = JSON.parse(l.after_json || 'null') || {}; const keys = Object.keys({ ...b, ...a });
  return keys.length ? `<table class="table table-sm"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>${keys.map(k => `<tr><td class="mono">${E(k)}</td><td>${E(JSON.stringify(b[k] ?? null))}</td><td><b>${E(JSON.stringify(a[k] ?? null))}</b></td></tr>`).join('')}</tbody></table>` : '<div class="text-secondary small">No field changes recorded.</div>'; } catch { return ''; } };
FORMS.auditentry = async arg => {
  const f = S.auditFilter || {}, qs = Object.entries(f).filter(([, v]) => v).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
  const { logs } = await api('GET', 'audit?limit=2000&' + qs), l = logs.find(x => +x.id === +arg);
  if (!l) { toast('That entry is not in the current list (the log shows the latest 2,000 matching entries)', 'danger'); leaveTo('#audit'); return; }
  $('#view').innerHTML = `<a href="${E(formBack('#audit'))}" class="small d-inline-block mb-2"><i class="fa-solid fa-arrow-left"></i> Back to Audit Log</a>${pageHead(`<i class="fa-solid fa-clipboard-list me-2 text-info"></i>${E(l.action)}`, 'Audit entry')}
    <div class="card p-3"><div class="row g-2 small mb-3"><div class="col-6 col-md-3"><span class="text-secondary">Time (local time)</span><br>${fmtDT(l.timestamp)}</div><div class="col-6 col-md-3"><span class="text-secondary">Actor</span><br>${E(l.administrator)}</div>
    <div class="col-6 col-md-3"><span class="text-secondary">Record</span><br>${E(l.affected_record || '-')}</div><div class="col-3 col-md-1"><span class="text-secondary">IP</span><br><span class="mono">${E(l.ip_address || '-')}</span></div><div class="col-9 col-md-2"><span class="text-secondary">Request</span><br><span class="mono">${E(l.request_id || '-')}</span></div></div>
    ${auditDiff(l)}${l.details ? `<div class="small text-secondary">Details</div><pre class="feed small" style="color:#1f2340;white-space:pre-wrap">${E(l.details)}</pre>` : ''}</div>`;
};

/* ---------------- User management ---------------- */
async function users() {
  const [{ users: rows }, { roles }] = await Promise.all([api('GET', 'users'), api('GET', 'roles')]);
  const w = can('users.write'), dlt = can('users.delete'), sup = can('tenants.read');
  const me = S.me.user;
  const roleLabel = Object.fromEntries(roles.map(r => [r.role, r.label]));
  const assignable = roles.filter(r => r.assignable);
  const state = u => +u.locked ? 'Locked' : +u.active ? 'Active' : 'Inactive';
  const rolePill = r => `<span class="pill ${{ super_admin: 'p-vio', it_admin: 'p-info', auditor: 'p-warn', viewer: 'p-mute' }[r] || 'p-mute'}">${E(roleLabel[r] || r)}</span>`;
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-users-gear text-info"></i> User Management', sup ? 'Console users across all companies. Roles decide what each person can see and change.' : 'Console users of your company. You can assign roles up to your own.', w ? addBtn('Add user', 'uAdd') : '') + `
  <div class="card mb-3 p-3 small"><b class="text-white mb-1"><i class="fa-solid fa-shield-halved me-1 text-info"></i> Roles (RBAC)</b><div class="row g-2 mt-0">${roles.map(r => `<div class="col-md-3"><div class="p-2 rounded h-100" style="background:var(--surface)"><div>${rolePill(r.role)}</div><div class="text-secondary mt-1">${r.role === 'super_admin' ? 'Everything, across all companies' : r.permissions.length + ' permissions'}</div></div></div>`).join('')}</div></div>
  <div class="card"><div id="usGrid"></div></div>`;
  const form = u => openForm('user', u ? u.id : '');
  const remove = rs => deleteFlow({ path: 'users/delete', ids: rs.map(r => +r.id), title: rs.length > 1 ? `Delete ${rs.length} users` : 'Delete user', describe: () => '<p class="small mb-0">The accounts are removed and can no longer sign in. Their past actions stay in the audit log.</p>', done: 'User deleted' });
  const setActive = (rs, on) => act(async () => { for (const u of rs.filter(x => x.id != me.id)) await api('POST', 'users/' + u.id, { active: on }); toast(on ? 'Activated' : 'Deactivated', 'success'); users(); });
  new DataGrid({ el: '#usGrid', id: 'users', rows, exportName: 'users', sort: { key: 'username', dir: 'asc' }, onRowClick: u => form(u),
    columns: [
      { key: 'username', label: 'User', filter: 'text', text: u => `${u.username} ${u.display_name} ${u.email || ''}`, sort: u => u.username, render: u => `<b>${E(u.username)}</b>${u.id == me.id ? ' <span class="pill p-info">YOU</span>' : ''}<div class="small text-secondary">${E(u.display_name)}${u.email ? ' &middot; ' + E(u.email) : ''}</div>` },
      { key: 'role', label: 'Role', filter: 'select', text: u => roleLabel[u.role] || u.role, render: u => rolePill(u.role) },
      ...(sup ? [{ key: 'tenant', label: 'Company', filter: 'select', text: u => u.tenant || 'Platform', render: u => E(u.tenant || 'Platform') }] : []),
      { key: 'state', label: 'Status', filter: 'select', text: state, render: u => `<span class="pill ${+u.locked ? 'p-bad' : +u.active ? 'p-ok' : 'p-mute'}">${state(u).toUpperCase()}</span>` },
      { key: 'signin', label: 'Sign-in', filter: 'select', text: u => +u.google_linked ? (+u.local_login ? 'Google + password' : 'Google only') : 'Password', render: u => `<span class="pill ${+u.google_linked ? 'p-info' : 'p-mute'}">${+u.google_linked ? (+u.local_login ? 'GOOGLE + PASSWORD' : 'GOOGLE ONLY') : 'PASSWORD'}</span>` },
      { key: 'last_login', label: 'Last sign-in (local time)', nowrap: true, render: u => `<span class="small">${fmtDT(u.last_login)}</span><div class="small text-secondary mono">${E(u.last_login_ip || '')}</div>`, text: u => u.last_login || '' }],
    actions: u => [{ inline: true, key: 'edit', label: w ? 'Edit user' : 'View user', icon: w ? 'fa-pen' : 'fa-eye' }].concat(w ? [{ key: 'reset', label: 'Reset password', icon: 'fa-key' }] : [], dlt && u.id != me.id ? [{ inline: true, key: 'delete', label: 'Delete user', icon: 'fa-trash', danger: true }] : []),
    onAction: async (k, u) => { if (k === 'delete') { if (await remove([u])) users(); } else if (k === 'reset') form(u); else form(u); },
    bulk: w ? [{ label: 'Activate', icon: 'fa-user-check', fn: rs => setActive(rs, true) }, { label: 'Deactivate', icon: 'fa-user-slash', fn: rs => setActive(rs, false) }].concat(dlt ? [{ label: 'Delete', icon: 'fa-trash', danger: true, fn: async rs => { if (await remove(rs.filter(x => x.id != me.id))) users(); } }] : []) : null });
  if ($('#uAdd')) $('#uAdd').onclick = () => form(null);
}

/* ---------------- Companies (platform administrators) ---------------- */
async function companies() {
  const { tenants } = await api('GET', 'tenants');
  const w = can('tenants.write'), dlt = can('tenants.delete');
  const form = t => openForm('company', t ? t.id : '');
  const remove = async t => {
    const pv = await act(() => api('POST', 'tenants/delete', { ids: [t.id], preview: true })); if (!pv) return;
    const i = pv.preview;
    if (!await confirmModal({ title: `Delete ${t.name}`, icon: 'fa-triangle-exclamation', danger: true, button: 'Delete company permanently', typed: t.slug,
      body: `<p class="small">This removes <b>${fmtN(i.services)}</b> AI services, <b>${fmtN(i.events)}</b> events, <b>${fmtN(i.collectors)}</b> collectors and <b>${fmtN(i.users)}</b> users. It cannot be undone; the audit history is kept. Type <code>${E(t.slug)}</code> to confirm.</p>` })) return;
    if (await act(() => api('POST', 'tenants/delete', { ids: [t.id], confirm: t.slug }))) { toast('Company deleted', 'success'); location.reload(); }
  };
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-building text-info"></i> Companies', 'One company (tenant) per customer, each with its own register, collectors, governance data and users.', w ? addBtn('Add company', 'tAdd') : '') + '<div class="card"><div id="coGrid"></div></div>';
  new DataGrid({ el: '#coGrid', id: 'companies', rows: tenants, exportName: 'companies', sort: { key: 'name', dir: 'asc' }, onRowClick: t => { if (w) form(t); },
    columns: [{ key: 'name', label: 'Company', filter: 'text', render: t => `<b class="text-white">${E(t.name)}</b>${S.me.tenant && t.id == S.me.tenant.id ? ' <span class="pill p-info">CURRENT</span>' : ''}` }, { key: 'slug', label: 'Short name', render: t => `<span class="mono">${E(t.slug)}</span>` },
      { key: 'status', label: 'Status', filter: 'select', render: t => `<span class="pill ${t.status === 'active' ? 'p-ok' : 'p-warn'}">${E(t.status).toUpperCase()}</span>` }, { key: 'collectors', label: 'Collectors', num: true }, { key: 'events', label: 'Events', num: true, render: t => fmtN(t.events) }, { key: 'users', label: 'Users', num: true },
      { key: 'created_at', label: 'Created', nowrap: true, render: t => `<span class="small">${fmtDT(t.created_at)}</span>` }],
    actions: t => [{ inline: true, key: 'open', label: 'Open this company', icon: 'fa-right-to-bracket' }].concat(w ? [{ inline: true, key: 'edit', label: 'Edit', icon: 'fa-pen' }, { inline: true, key: 'modules', label: 'Modules', icon: 'fa-puzzle-piece' }] : [], dlt ? [{ inline: true, key: 'delete', label: 'Delete company', icon: 'fa-trash', danger: true }] : []),
    onAction: (k, t) => { if (k === 'open') act(async () => { await api('POST', 'tenant/switch', { tenant_id: +t.id }); location.hash = '#overview'; location.reload(); }); else if (k === 'edit') form(t); else if (k === 'modules') openForm('modules', t.id); else remove(t); } });
  if ($('#tAdd')) $('#tAdd').onclick = () => form(null);
}

/* ---------------- Audit log ---------------- */
async function audit() {
  const f = (S.auditFilter ||= { q: '', action: '', actor: '', from: '', to: '' });
  const qs = () => Object.entries(f).filter(([, v]) => v).map(([k, v]) => `${k}=${encodeURIComponent(v)}`).join('&');
  const { logs } = await api('GET', 'audit?limit=2000&' + qs());
  const actions = [...new Set(logs.map(l => l.action))].sort(), actors = [...new Set(logs.map(l => l.administrator))].sort();
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-clipboard-list text-info"></i> Audit Log', 'Append-only record of sign-ins, access denials and every change, with before/after values, client IP and request id.',
    `<a class="btn btn-sm btn-outline-secondary" href="${dl('export/audit?' + qs())}"><i class="fa-solid fa-file-csv"></i> Export CSV</a>`) + `
  <div class="card p-3 mb-3"><div class="row g-2 align-items-end small">
    <div class="col-md-3"><label class="form-label mb-1">Search record / details</label><input id="afQ" class="form-control form-control-sm" value="${E(f.q)}"></div>
    <div class="col-md-2"><label class="form-label mb-1">Action</label><select id="afA" class="form-select form-select-sm"><option value="">All</option>${actions.map(a => `<option ${a === f.action ? 'selected' : ''}>${E(a)}</option>`).join('')}</select></div>
    <div class="col-md-2"><label class="form-label mb-1">Actor</label><select id="afU" class="form-select form-select-sm"><option value="">All</option>${actors.map(a => `<option ${a === f.actor ? 'selected' : ''}>${E(a)}</option>`).join('')}</select></div>
    <div class="col-md-2"><label class="form-label mb-1">From</label><input id="afF" type="date" class="form-control form-control-sm" value="${E(f.from)}"></div>
    <div class="col-md-2"><label class="form-label mb-1">To</label><input id="afT" type="date" class="form-control form-control-sm" value="${E(f.to)}"></div>
    <div class="col-md-1"><button class="btn btn-sm btn-info w-100" id="afGo" title="Apply filters" aria-label="Apply filters"><i class="fa-solid fa-filter"></i></button></div></div></div>
  <div class="card"><div id="auGrid"></div></div>`;
  $('#afGo').onclick = () => { Object.assign(f, { q: $('#afQ').value, action: $('#afA').value, actor: $('#afU').value, from: $('#afF').value, to: $('#afT').value }); audit(); };
  const detail = l => openForm('auditentry', l.id);
  new DataGrid({ el: '#auGrid', id: 'audit', rows: logs, exportName: 'audit-log', sort: { key: 'id', dir: 'desc' }, onRowClick: detail,
    columns: [{ key: 'id', label: 'ID', num: true, class: 'text-secondary small' }, { key: 'timestamp', label: 'Time (local time)', nowrap: true, render: l => `<span class="small">${fmtDT(l.timestamp)}</span>` }, { key: 'administrator', label: 'Actor', filter: 'select' },
      { key: 'action', label: 'Action', filter: 'select', render: l => `<span class="pill ${/denied|failed|blocked|delete/.test(l.action) ? 'p-bad' : 'p-info'}">${E(l.action)}</span>` }, { key: 'affected_record', label: 'Record', filter: 'text' },
      { key: 'ip_address', label: 'IP', render: l => `<span class="small mono">${E(l.ip_address || '')}</span>` }, { key: 'details', label: 'Details', render: l => `<span class="small mono text-secondary" style="display:inline-block;max-width:300px;overflow-wrap:anywhere">${E((l.details || '').slice(0, 160))}</span>` }],
    actions: () => [{ inline: true, key: 'view', label: 'View details', icon: 'fa-eye' }], onAction: (k, l) => detail(l) });
}
