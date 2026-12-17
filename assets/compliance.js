/* Compliance frameworks: NIST AI RMF, NIST CSF 2.0 and the NPC / Data Privacy Act checklist, beside ISO/IEC 42001 (its own page).
   A readiness aid: a status is what the company records, and the live platform facts only support it. Legal wording must be checked by the company's DPO or counsel. */
const COMP_STATUS = { not_started: ['NOT STARTED', 'p-mute'], partial: ['PARTIAL', 'p-warn'], implemented: ['IMPLEMENTED', 'p-info'], evidenced: ['EVIDENCED', 'p-ok'] };
const compPill = s => `<span class="pill ${COMP_STATUS[s][1]}">${COMP_STATUS[s][0]}</span>`;
const compBar = (pct, cls = 'bg-info') => `<div class="progress" style="height:6px"><div class="progress-bar ${cls}" style="width:${pct}%"></div></div>`;

async function complianceView() {
  const o = await api('GET', 'compliance'), w = can('compliance.write');
  const fws = o.frameworks, want = (location.hash.split('/')[1] || S.compFw || fws[0].id); S.compFw = want;
  const cur = fws.find(f => f.id === want) || fws[0];
  const roleTxt = o.privacy_role === 'processor' ? 'personal information processor' : 'personal information controller';
  const card = f => `<div class="col-6 col-lg-3"><a class="card p-3 h-100 text-decoration-none ${f.id === cur.id ? 'border-info' : ''}" href="#compliance/${f.id}"><div class="small text-secondary">${E(f.kind)}</div><div class="fw-bold text-white">${E(f.short)}</div>
    <div class="v">${f.score}%</div>${compBar(f.score)}<div class="small text-secondary mt-1">${f.counts.evidenced} of ${f.total} evidenced${f.overdue ? ` &middot; <span class="text-warning">${f.overdue} review${f.overdue === 1 ? '' : 's'} overdue</span>` : ''}</div></a></div>`;
  const iso = o.iso;
  const isoCard = `<div class="col-6 col-lg-3"><a class="card kpi h-100 text-decoration-none" href="#iso"><div class="small text-secondary">${E(iso.kind)}</div><div class="fw-bold text-white">${E(iso.short)}</div><div class="v">${iso.score}%</div>${compBar(iso.score, 'bg-success')}<div class="small text-secondary mt-1">${iso.passed} of ${iso.total} controls &middot; open register</div></a></div>`;
  const groups = cur.groups.map(g => `<div class="col-6 col-md-4 col-xl"><div class="card p-2 h-100"><div class="small text-secondary">${E(g.label)}</div><div class="fw-bold text-white">${g.score}%</div>${compBar(g.score)}<div class="small text-secondary">${g.evidenced}/${g.total} evidenced</div></div></div>`).join('');
  const byGroup = {}; cur.controls.forEach(c => (byGroup[c.group] ||= []).push(c));
  const glabel = Object.fromEntries(cur.groups.map(g => [g.group, g.label]));
  const rows = Object.entries(byGroup).map(([g, cs]) => `<div class="card p-3 mb-2"><div class="mono small text-info fw-bold mb-2">${E(glabel[g] || g)}</div>${cs.map(c => `<div class="d-flex align-items-start gap-3 py-2 border-top border-secondary-subtle">
      <div class="flex-grow-1"><div class="fw-semibold text-white"><span class="mono text-info">${E(c.ref)}</span> ${E(c.title)} ${compPill(c.status)}${c.review_overdue ? ' <span class="pill p-warn">REVIEW OVERDUE</span>' : ''}${c.evidence_stale ? ' <span class="pill p-warn">EVIDENCE OVER A YEAR OLD</span>' : ''}</div>
        <div class="small text-secondary">${E(c.description)}</div>
        ${c.fact ? `<div class="small mt-1"><i class="fa-solid ${c.fact.na ? 'fa-circle-minus text-secondary' : c.fact.ok ? 'fa-circle-check text-success' : 'fa-circle-exclamation text-warning'} me-1"></i>Platform: ${E(c.fact.text)}</div>` : ''}
        <div class="small mono mt-1">Evidence: ${c.evidence ? E(c.evidence) : '<span class="text-warning">none recorded</span>'}${c.owner ? ' &middot; Owner: ' + E(c.owner) : ''}${c.last_reviewed ? ' &middot; Reviewed ' + E(c.last_reviewed) : ''}${c.next_review ? ' &middot; Next ' + E(c.next_review) : ''}${c.iso.length ? ' &middot; ISO 42001: ' + c.iso.map(E).join(', ') : ''}</div></div>
      ${w ? `<button class="btn btn-sm btn-outline-secondary" data-ce="${E(c.ref)}">Update</button>` : ''}</div>`).join('')}</div>`).join('');
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-scale-balanced text-info"></i> Compliance readiness', `NIST, ISO/IEC 42001 and Data Privacy Act readiness for ${E(S.me.tenant?.name || 'this company')}. This company is recorded as a ${roleTxt}.`,
      `<a class="btn btn-outline-secondary btn-sm" href="#packs">Evidence packs</a> <a class="btn btn-outline-secondary btn-sm" href="${dl('export/compliance?framework=' + cur.id)}">Export ${E(cur.short)} (CSV)</a>`) +
    `<div class="alert alert-info py-2 small">A readiness aid, not a certification or legal advice. Statuses are what your team records; the platform facts only support them. Have your data protection officer or counsel confirm the wording before relying on it.</div>
    <div class="row g-3 mb-3">${isoCard}${fws.map(card).join('')}</div>
    <div class="card p-3 mb-3"><div class="d-flex flex-wrap justify-content-between gap-2"><div><h6 class="text-white mb-0">${E(cur.name)}</h6><div class="small text-secondary">${E(cur.about)}</div></div>
      <div class="small text-secondary text-md-end">${Object.entries(COMP_STATUS).map(([k, v]) => `${v[0].toLowerCase()} <b class="text-white">${cur.counts[k]}</b>`).join(' &middot; ')}</div></div>
      <div class="row g-2 mt-1">${groups}</div></div>${rows}`;
  const edit = c => {
    const m = openPanel(`${E(c.ref)} ${E(c.title)}`, `<p class="small text-secondary">${E(c.description)}</p>
      <div class="row g-2"><div class="col-md-4"><label class="form-label small">Status</label><select id="c_st" class="form-select form-select-sm">${Object.entries(COMP_STATUS).map(([k, v]) => `<option value="${k}" ${c.status === k ? 'selected' : ''}>${v[0]}</option>`).join('')}</select></div>
      <div class="col-md-8"><label class="form-label small">Owner</label><input id="c_ow" class="form-control form-control-sm" maxlength="100" value="${E(c.owner)}"></div>
      <div class="col-12"><label class="form-label small">Evidence (required for Evidenced): what proves this?</label><input id="c_ev" class="form-control form-control-sm" maxlength="300" value="${E(c.evidence)}"></div>
      <div class="col-md-6"><label class="form-label small">Last reviewed</label><input id="c_lr" type="date" class="form-control form-control-sm" value="${E(c.last_reviewed)}"></div>
      <div class="col-md-6"><label class="form-label small">Next review</label><input id="c_nr" type="date" class="form-control form-control-sm" value="${E(c.next_review)}"></div>
      <div class="col-12"><label class="form-label small">Notes</label><textarea id="c_no" class="form-control form-control-sm" rows="2" maxlength="500">${E(c.notes)}</textarea></div></div>`,
      '<button class="btn btn-info btn-sm" id="c_save">Save</button>');
    $('#c_save', m.el).onclick = () => act(async () => {
      await api('POST', `compliance/${cur.id}/${encodeURIComponent(c.ref)}`, { status: $('#c_st', m.el).value, owner: $('#c_ow', m.el).value, evidence: $('#c_ev', m.el).value, last_reviewed: $('#c_lr', m.el).value, next_review: $('#c_nr', m.el).value, notes: $('#c_no', m.el).value });
      toast('Control updated', 'success'); m.close();
    });
  };
  document.querySelectorAll('[data-ce]').forEach(b => b.onclick = () => edit(cur.controls.find(c => c.ref === b.dataset.ce)));
}
TABS.compliance = complianceView;

/* Small summary row on the Dashboard (called from overview). */
async function complianceTile() {
  const host = document.getElementById('compTile'); if (!host || !can('compliance.read')) return;
  try {
    const s = await api('GET', 'compliance/summary'), pv = s.privacy, inc = s.incidents, rk = s.risks;
    host.innerHTML = `<div class="card p-3 mb-3"><div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2"><h6 class="mb-0 text-white"><i class="fa-solid fa-scale-balanced me-2 text-info"></i>Compliance readiness</h6>
      <a class="small" href="#compliance">Open${s.reviews_overdue ? ` &middot; ${s.reviews_overdue} review${s.reviews_overdue === 1 ? '' : 's'} overdue` : ''}</a></div>
      <div class="row g-3">${s.frameworks.map(f => `<div class="col-6 col-md-3"><a class="text-decoration-none" href="${f.id === 'iso-42001' ? '#iso' : '#compliance/' + f.id}"><div class="d-flex justify-content-between small"><span class="text-secondary">${E(f.short)}</span><b class="text-white">${f.score}%</b></div>${compBar(f.score)}</a></div>`).join('')}</div>${pv ? `<div class="small mt-2"><a href="#privacy" class="text-decoration-none"><i class="fa-solid fa-user-shield me-1 text-info"></i>Privacy: ${pv.personal_services} personal-data service${pv.personal_services === 1 ? '' : 's'}, <span class="${pv.pia_missing ? 'text-warning' : ''}">${pv.pia_missing} without an assessment</span>, <span class="${pv.processor_gaps ? 'text-warning' : ''}">${pv.processor_gaps} without a signed vendor agreement</span>${pv.registration_overdue ? ', <span class="text-warning">NPC registration renewal overdue</span>' : ''}</a></div>` : ''}${rk ? `<div class="small mt-1"><a href="#risks" class="text-decoration-none"><i class="fa-solid fa-chart-simple me-1 text-info"></i>Risks: ${rk.open} open, <span class="${rk.high_open ? 'text-warning' : ''}">${rk.high_open} high or critical</span>, <span class="${rk.treatments_overdue ? 'text-danger' : ''}">${rk.treatments_overdue} treatment${rk.treatments_overdue === 1 ? '' : 's'} overdue</span></a></div>` : ''}${inc ? `<div class="small mt-1"><a href="#incidents" class="text-decoration-none"><i class="fa-solid fa-triangle-exclamation me-1 text-info"></i>Incidents: ${inc.open} open, <span class="${inc.overdue ? 'text-danger' : ''}">${inc.overdue} past the NPC deadline</span>${inc.awaiting_decision ? ', ' + inc.awaiting_decision + ' awaiting a notice decision' : ''}</a></div>` : ''}</div>`;
  } catch (e) { host.innerHTML = ''; }
}

/* ---------------- Privacy registers (NPC / Data Privacy Act) ---------------- */
const PIA_LABEL = { not_started: ['NOT STARTED', 'p-mute'], in_progress: ['IN PROGRESS', 'p-warn'], completed: ['COMPLETED', 'p-ok'], not_required: ['NOT REQUIRED', 'p-info'] };
const DPA_LABEL = { none: ['NONE', 'p-bad'], requested: ['REQUESTED', 'p-warn'], signed: ['SIGNED', 'p-ok'], expired: ['EXPIRED', 'p-bad'] };
const ppill = (map, k) => `<span class="pill ${map[k][1]}">${map[k][0]}</span>`;
const pfld = (id, label, val, o = {}) => `<div class="col-md-${o.col || 6}"><label class="form-label small">${label}</label><input id="${id}" type="${o.type || 'text'}" class="form-control form-control-sm" maxlength="${o.max || 300}" value="${E(val)}"${o.ph ? ` placeholder="${E(o.ph)}"` : ''}></div>`;
const psel = (id, label, opts, cur, col = 6) => `<div class="col-md-${col}"><label class="form-label small">${label}</label><select id="${id}" class="form-select form-select-sm">${opts.map(([k, l]) => `<option value="${E(k)}" ${String(cur ?? '') === String(k) ? 'selected' : ''}>${E(l)}</option>`).join('')}</select></div>`;
const pchk = (id, label, on) => `<div class="col-md-6"><div class="form-check form-switch pt-3"><input class="form-check-input" type="checkbox" id="${id}" ${+on ? 'checked' : ''}><label class="form-check-label small" for="${id}">${label}</label></div></div>`;

async function privacyView() {
  const d = await api('GET', 'privacy'), w = can('compliance.write'), k = d.kpis, tab = S.privTab || 'services';
  const tile = (n, label, bad) => `<div class="col-6 col-md-3 col-xl"><div class="card kpi h-100"><div class="small text-secondary">${label}</div><div class="v ${bad && n ? 'text-warning' : 'text-white'}">${fmtN(n)}</div></div></div>`;
  const tabs = [['services', 'AI services'], ['vendors', 'Vendors'], ['company', 'Company']].map(([id, l]) => `<li class="nav-item"><button class="nav-link ${tab === id ? 'active' : ''}" data-pt="${id}">${l}</button></li>`).join('');
  let body = '';
  if (tab === 'services') {
    const show = S.privShow || 'scope', list = d.services.filter(s => show === 'all' || s.in_scope);
    body = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3"><div class="small text-secondary">Services that receive personal data need a purpose, a lawful basis, a vendor under a signed agreement and a privacy impact assessment. A service is shown when you mark it as handling personal data, or its data class is Restricted / PII.</div>
      <div class="d-flex gap-2"><select id="pShow" class="form-select form-select-sm"><option value="scope" ${show === 'scope' ? 'selected' : ''}>Personal-data services</option><option value="all" ${show === 'all' ? 'selected' : ''}>All AI services</option></select><a class="btn btn-outline-secondary btn-sm" href="${dl('export/privacy?kind=services')}">Export CSV</a></div></div>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Service</th><th>Data class</th><th>Personal data</th><th>Purpose / basis</th><th>Vendor</th><th>Assessment</th><th></th></tr></thead><tbody>${list.map(s => `<tr>
        <td><b class="text-white">${E(s.service_name)}</b><div class="small text-secondary">${E(s.provider)}</div></td><td class="small">${E(s.data_class)}</td>
        <td class="small">${s.in_scope ? `${E(s.data_types) || '<span class="text-warning">types not recorded</span>'}${+s.sensitive_data ? ' <span class="pill p-bad">SENSITIVE</span>' : ''}${+s.cross_border ? ' <span class="pill p-warn">ABROAD</span>' : ''}` : '<span class="text-secondary">none recorded</span>'}</td>
        <td class="small">${E(s.purpose) || '-'}${s.lawful_basis ? `<div class="text-secondary">${E(d.bases[s.lawful_basis])}</div>` : ''}</td>
        <td class="small">${s.processor_name ? `${E(s.processor_name)} ${ppill(DPA_LABEL, s.dpa_status)}` : (s.in_scope ? '<span class="text-warning">none</span>' : '-')}</td>
        <td>${ppill(PIA_LABEL, s.pia_status)}${s.pia_overdue ? ' <span class="pill p-warn">REVIEW OVERDUE</span>' : ''}${s.pia_outcome ? `<div class="small text-secondary">risk ${E(s.pia_outcome)}${s.pia_date ? ' &middot; ' + E(s.pia_date) : ''}</div>` : ''}</td>
        <td class="text-end">${w ? `<button class="btn btn-sm btn-outline-secondary" data-ps="${s.service_id}">Edit</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="text-secondary p-3">No services match.</td></tr>'}</tbody></table></div>`;
  } else if (tab === 'vendors') {
    body = `<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 p-3"><div class="small text-secondary">Vendors that process personal data for you, and the status of the written agreement with each.</div>
      <div class="d-flex gap-2"><a class="btn btn-outline-secondary btn-sm" href="${dl('export/privacy?kind=processors')}">Export CSV</a>${w ? '<button class="btn btn-info btn-sm" id="pvAdd">Add vendor</button>' : ''}</div></div>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Vendor</th><th>Country</th><th>Agreement</th><th>Signed / ends</th><th>Reference</th><th>Services</th><th></th></tr></thead><tbody>${d.processors.map(p => `<tr><td><b class="text-white">${E(p.name)}</b></td><td class="small">${E(p.country) || '-'}</td>
        <td>${ppill(DPA_LABEL, p.dpa_effective)}</td><td class="small">${E(p.dpa_signed_on) || '-'} / ${E(p.dpa_expires_on) || '-'}</td><td class="small">${E(p.reference) || '-'}</td><td class="small">${p.services}</td>
        <td class="text-end">${w ? `<button class="btn btn-sm btn-outline-secondary" data-pv="${p.id}">Edit</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="7" class="text-secondary p-3">No vendors recorded yet.</td></tr>'}</tbody></table></div>`;
  } else {
    const c = d.company;
    body = `<div class="p-3"><p class="small text-secondary">Details for the Data Privacy Act. The company is recorded as a <b>${c.privacy_role === 'processor' ? 'personal information processor' : 'personal information controller'}</b> (change it under Companies). The officer's name and email are personal data: they are shown only to people who can edit, and the audit log records that they changed, not their values.</p>
      <div class="row g-2" style="max-width:760px">${w ? pfld('c_dn', 'Data protection officer (name)', c.dpo_name, { max: 150 }) + pfld('c_de', 'Data protection officer (email)', c.dpo_email, { max: 200, type: 'email' }) : `<div class="col-12 small">Data protection officer: ${c.dpo_designated ? 'designated (details visible to editors)' : '<span class="text-warning">not recorded</span>'}</div>`}
        ${w ? pfld('c_rn', 'NPC registration number', c.npc_registration_no, { max: 100 }) + pfld('c_rr', 'Registration renewal date', c.npc_registration_renewal, { type: 'date' }) : `<div class="col-12 small">NPC registration: ${E(c.npc_registration_no) || 'not recorded'}${c.npc_registration_renewal ? ', renewal ' + E(c.npc_registration_renewal) : ''}</div>`}</div>
      ${w ? '<button class="btn btn-info btn-sm mt-3" id="cSave">Save</button>' : ''}</div>`;
  }
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-user-shield text-info"></i> Privacy registers', 'Personal data in AI services, privacy impact assessments, vendors and DPO details for the Data Privacy Act. A working record: the company\'s data protection officer or counsel decides what is required.',
      '<a class="btn btn-outline-secondary btn-sm" href="#compliance/npc">NPC checklist</a>') +
    `<div class="row g-2 mb-3">${tile(k.personal_services, 'Services with personal data')}${tile(k.pia_missing, 'Without a completed assessment', 1)}${tile(k.pia_overdue, 'Assessment reviews overdue', 1)}${tile(k.processor_gaps, 'Without a signed vendor agreement', 1)}${tile(k.dpa_expired + k.dpa_expiring, 'Agreements expired or ending in 90 days', 1)}</div>
    <ul class="nav nav-tabs mb-2">${tabs}</ul><div class="card">${body}</div>`;
  document.querySelectorAll('[data-pt]').forEach(b => b.onclick = () => { S.privTab = b.dataset.pt; privacyView(); });
  if ($('#pShow')) $('#pShow').onchange = e => { S.privShow = e.target.value; privacyView(); };
  const done = m => { m.close(); };
  document.querySelectorAll('[data-ps]').forEach(b => b.onclick = () => {
    const s = d.services.find(x => x.service_id == b.dataset.ps);
    const m = openPanel(`Personal data: ${E(s.service_name)}`, `<div class="row g-2">${pchk('p_hp', 'This service receives personal data', s.handles_personal)}${pchk('p_sd', 'Includes sensitive personal information', s.sensitive_data)}
      ${pfld('p_dt', 'Types of personal data', s.data_types, { col: 12, ph: 'e.g. names, email addresses, customer records' })}${pfld('p_ds', 'Whose data (data subjects)', s.data_subjects, { max: 200 })}${pfld('p_pu', 'Purpose', s.purpose)}
      ${psel('p_lb', 'Lawful basis', [['', '- not recorded -'], ...Object.entries(d.bases)], s.lawful_basis)}${pfld('p_rt', 'Retention', s.retention, { max: 100, ph: 'e.g. 12 months' })}
      ${pchk('p_cb', 'Data goes outside the Philippines', s.cross_border)}${pfld('p_tc', 'Countries', s.transfer_countries, { max: 200 })}
      ${psel('p_pr', 'Vendor (processor)', [['', '- none -'], ...d.processors.map(p => [p.id, p.name])], s.processor_id, 12)}
      <div class="col-12 mt-2"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1">Privacy impact assessment</div></div>
      ${psel('p_as', 'Status', Object.entries(PIA_LABEL).map(([a, v]) => [a, v[0]]), s.pia_status)}${psel('p_ao', 'Outcome', [['', '-'], ['low', 'Low risk'], ['medium', 'Medium risk'], ['high', 'High risk']], s.pia_outcome)}
      ${pfld('p_ad', 'Assessed on', s.pia_date, { type: 'date' })}${pfld('p_an', 'Next review', s.pia_next_review, { type: 'date' })}${pfld('p_ar', 'Reviewer', s.pia_reviewer, { max: 100 })}${pfld('p_af', 'Reference to the document (required when completed)', s.pia_reference)}</div>`,
      '<button class="btn btn-info btn-sm" id="pSave">Save</button>');
    $('#pSave', m.el).onclick = () => act(async () => {
      const v = id => $('#' + id, m.el).value;
      await api('POST', 'privacy/services/' + s.service_id, { handles_personal: $('#p_hp', m.el).checked, sensitive_data: $('#p_sd', m.el).checked, data_types: v('p_dt'), data_subjects: v('p_ds'), purpose: v('p_pu'), lawful_basis: v('p_lb') || null, retention: v('p_rt'),
        cross_border: $('#p_cb', m.el).checked, transfer_countries: v('p_tc'), processor_id: v('p_pr') || null, pia_status: v('p_as'), pia_outcome: v('p_ao') || null, pia_date: v('p_ad'), pia_next_review: v('p_an'), pia_reviewer: v('p_ar'), pia_reference: v('p_af') });
      toast('Saved', 'success'); done(m);
    });
  });
  const vendor = p => {
    p = p || { dpa_status: 'none' };
    const m = openPanel(p.id ? `Vendor: ${E(p.name)}` : 'Add vendor', `<div class="row g-2">${pfld('v_n', 'Name', p.name, { max: 150 })}${pfld('v_c', 'Country', p.country, { max: 80 })}${psel('v_s', 'Agreement', Object.entries(DPA_LABEL).map(([a, v]) => [a, v[0]]), p.dpa_status)}
      ${pfld('v_r', 'Reference (document or contract)', p.reference)}${pfld('v_a', 'Signed on', p.dpa_signed_on, { type: 'date' })}${pfld('v_e', 'Ends on', p.dpa_expires_on, { type: 'date' })}${pfld('v_no', 'Notes', p.notes, { col: 12, max: 500 })}</div>`,
      `<button class="btn btn-info btn-sm" id="vSave">Save</button>${p.id ? ' <button class="btn btn-outline-danger btn-sm" id="vDel">Delete</button>' : ''}`);
    $('#vSave', m.el).onclick = () => act(async () => { const v = id => $('#' + id, m.el).value; await api('POST', 'privacy/processors' + (p.id ? '/' + p.id : ''), { name: v('v_n'), country: v('v_c'), dpa_status: v('v_s'), reference: v('v_r'), dpa_signed_on: v('v_a'), dpa_expires_on: v('v_e'), notes: v('v_no') }); toast('Saved', 'success'); done(m); });
    if (p.id) $('#vDel', m.el).onclick = async () => { if (await confirmModal({ title: 'Delete vendor', icon: 'fa-trash', danger: true, button: 'Delete', body: '<p class="small mb-0">AI services linked to this vendor keep their record but lose the link.</p>' })) act(async () => { await api('POST', `privacy/processors/${p.id}/delete`, {}); toast('Deleted', 'success'); done(m); }); };
  };
  if ($('#pvAdd')) $('#pvAdd').onclick = () => vendor();
  document.querySelectorAll('[data-pv]').forEach(b => b.onclick = () => vendor(d.processors.find(x => x.id == b.dataset.pv)));
  if ($('#cSave')) $('#cSave').onclick = () => act(async () => { await api('POST', 'privacy/company', { dpo_name: $('#c_dn').value, dpo_email: $('#c_de').value, npc_registration_no: $('#c_rn').value, npc_registration_renewal: $('#c_rr').value }); toast('Saved', 'success'); privacyView(); });
}
TABS.privacy = privacyView;

/* ---------------- Breach and incident register ---------------- */
const CLOCK = { not_applicable: ['NO NPC CLOCK', 'p-mute'], running: ['CLOCK RUNNING', 'p-info'], due_soon: ['DUE WITHIN 24 H', 'p-warn'], overdue: ['DEADLINE PASSED', 'p-bad'], notified_on_time: ['NOTIFIED ON TIME', 'p-ok'], notified_late: ['NOTIFIED LATE', 'p-warn'] };
const SEV = { low: 'p-info', medium: 'p-warn', high: 'p-bad', critical: 'p-bad' };
const dtv = s => s ? String(s).replace(' ', 'T').slice(0, 16) : '';
const dtOut = v => v ? v.replace('T', ' ') : null;
const left = r => r.clock === 'overdue' ? `${-r.hours_left} h late` : r.hours_left !== null ? `${r.hours_left} h left` : '';

async function incidentsView() {
  const d = await api('GET', 'incidents'), w = can('compliance.write'), k = d.kpis;
  const tile = (n, label, bad) => `<div class="col-6 col-md-3 col-xl"><div class="card kpi h-100"><div class="small text-secondary">${label}</div><div class="v ${bad && n ? 'text-warning' : 'text-white'}">${fmtN(n)}</div></div></div>`;
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-triangle-exclamation text-info"></i> Breach and incident register', `Security incidents and personal data breaches, with the ${d.notify_hours}-hour clock for notifying the NPC. This is the record and the reminders: nothing is sent to the NPC from here, and your data protection officer decides whether notice is needed. Record counts only, never details of the people affected.`,
      `<button class="btn btn-outline-secondary btn-sm" id="iRep">Annual report</button> <a class="btn btn-outline-secondary btn-sm" href="${dl('export/incidents')}">Export CSV</a> ${w ? '<button class="btn btn-info btn-sm" id="iAdd">Record incident</button>' : ''}`) +
    `<div class="row g-2 mb-3">${tile(k.open, 'Open incidents')}${tile(k.overdue, 'Past the NPC deadline', 1)}${tile(k.due_soon, 'Deadline within 24 hours', 1)}${tile(k.awaiting_decision, 'Breaches awaiting a notice decision', 1)}${tile(k.this_year, 'Recorded this year')}</div>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Reference</th><th>Incident</th><th>Severity</th><th>Aware (UTC)</th><th>Status</th><th>NPC notice</th><th></th></tr></thead><tbody>${d.incidents.map(r => `<tr>
      <td class="mono">${E(r.reference)}</td><td><b class="text-white">${E(r.title)}</b><div class="small text-secondary">${E(d.kinds[r.kind])}${r.service_name ? ' &middot; ' + E(r.service_name) : ''}</div></td>
      <td><span class="pill ${SEV[r.severity]}">${r.severity.toUpperCase()}</span></td><td class="small">${E(String(r.aware_at).slice(0, 16))}</td><td class="small">${E(r.status)}</td>
      <td><span class="pill ${CLOCK[r.clock][1]}">${CLOCK[r.clock][0]}</span><div class="small text-secondary">${E(left(r))}${r.awaiting_decision ? ' decision needed' : ''}</div></td>
      <td class="text-end"><button class="btn btn-sm btn-outline-secondary" data-ii="${r.id}">Open</button></td></tr>`).join('') || '<tr><td colspan="7" class="text-secondary p-3">No incidents recorded.</td></tr>'}</tbody></table></div></div>`;
  if ($('#iAdd')) $('#iAdd').onclick = () => incidentPanel(d, null);
  $('#iRep').onclick = () => incidentReportPanel();
  document.querySelectorAll('[data-ii]').forEach(b => b.onclick = () => act(async () => incidentPanel(d, (await api('GET', 'incidents/' + b.dataset.ii)).incident)));
}
TABS.incidents = incidentsView;

function incidentPanel(d, r) {
  const w = can('compliance.write'), n = !r; r = r || { kind: 'security_incident', severity: 'medium', status: 'open', npc_required: 'unknown', timeline: [] };
  const banner = !n && r.clock_applies ? `<div class="alert ${r.clock === 'overdue' || r.clock === 'notified_late' ? 'alert-danger' : r.clock === 'due_soon' ? 'alert-warning' : 'alert-info'} py-2 small"><b>${CLOCK[r.clock][0]}</b>: notice to the NPC is due by <b>${E(r.npc_deadline)} UTC</b> (${d.notify_hours} hours after the company became aware)${r.hours_left !== null ? ', ' + E(left(r)) : ''}.</div>` : '';
  const m = openPanel(n ? 'Record incident' : `${E(r.reference)}: ${E(r.title)}`, `${banner}<div class="alert alert-secondary py-2 small mb-3">Do not enter names or details of affected people: counts and categories only.</div><div class="row g-2">
    ${pfld('i_t', 'Title', r.title, { col: 8, max: 150 })}${psel('i_k', 'Kind', Object.entries(d.kinds), r.kind, 4)}
    ${psel('i_sv', 'Severity', ['low', 'medium', 'high', 'critical'].map(x => [x, x]), r.severity, 4)}${psel('i_st', 'Status', ['open', 'contained', 'closed'].map(x => [x, x]), r.status, 4)}${psel('i_sr', 'AI service involved', [['', '- none -'], ...d.services.map(s => [s.id, s.service_name])], r.ai_service_id, 4)}
    ${pfld('i_oc', 'Occurred (UTC)', dtv(r.occurred_at), { col: 4, type: 'datetime-local' })}${pfld('i_dt', 'Detected (UTC)', dtv(r.detected_at), { col: 4, type: 'datetime-local' })}${pfld('i_aw', 'Company became aware (UTC) &mdash; starts the clock', dtv(r.aware_at), { col: 4, type: 'datetime-local' })}
    ${pfld('i_ac', 'People affected (count)', r.affected_count, { col: 4, type: 'number' })}${pfld('i_dc', 'Data categories', r.data_categories, { col: 8 })}${pchk('i_sd', 'Sensitive personal information involved', r.sensitive_data)}${pfld('i_ow', 'Owner', r.owner, { max: 100 })}
    <div class="col-12"><label class="form-label small">What happened (no personal details)</label><textarea id="i_ds" class="form-control form-control-sm" rows="2" maxlength="1000">${E(r.description)}</textarea></div>
    <div class="col-12 mt-2"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1">Notification to the NPC (decided by your data protection officer)</div></div>
    ${psel('i_nr', 'Notice needed', [['unknown', 'Not decided yet'], ['yes', 'Yes'], ['no', 'No']], r.npc_required, 4)}${pfld('i_nd', 'Why no notice is needed (required if No)', r.npc_decision_note, { col: 8, max: 300 })}
    ${pfld('i_nn', 'NPC notified (UTC)', dtv(r.npc_notified_at), { col: 4, type: 'datetime-local' })}${pfld('i_nf', 'NPC reference', r.npc_reference, { col: 4, max: 100 })}${pfld('i_sn', 'Affected individuals notified (UTC)', dtv(r.subjects_notified_at), { col: 4, type: 'datetime-local' })}
    <div class="col-12 mt-2"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1">Closing</div></div>
    ${pfld('i_rc', 'Root cause (required to close)', r.root_cause, { col: 12, max: 500 })}${pfld('i_ax', 'Corrective actions', r.actions, { col: 12, max: 500 })}</div>
    ${n ? '' : `<h6 class="text-white mt-4">Timeline</h6><ul class="small list-unstyled">${r.timeline.map(e => `<li class="mb-1"><span class="mono text-secondary">${E(String(e.at).slice(0, 16))}</span> ${E(e.actor)}: ${E(e.note)}</li>`).join('')}</ul>
      ${w ? '<div class="input-group input-group-sm"><input id="i_note" class="form-control" maxlength="500" placeholder="Add a note to the timeline"><button class="btn btn-outline-secondary" id="i_addnote">Add note</button></div>' : ''}`}`,
    w ? '<button class="btn btn-info btn-sm" id="i_save">Save</button>' : '');
  const v = id => $('#' + id, m.el).value;
  if ($('#i_save', m.el)) $('#i_save', m.el).onclick = () => act(async () => {
    await api('POST', 'incidents' + (n ? '' : '/' + r.id), { title: v('i_t'), kind: v('i_k'), severity: v('i_sv'), status: v('i_st'), ai_service_id: v('i_sr') || null, occurred_at: dtOut(v('i_oc')), detected_at: dtOut(v('i_dt')), aware_at: dtOut(v('i_aw')) || dtOut(v('i_dt')),
      affected_count: v('i_ac') === '' ? null : +v('i_ac'), data_categories: v('i_dc'), sensitive_data: $('#i_sd', m.el).checked, owner: v('i_ow'), description: v('i_ds'), npc_required: v('i_nr'), npc_decision_note: v('i_nd'),
      npc_notified_at: dtOut(v('i_nn')), npc_reference: v('i_nf'), subjects_notified_at: dtOut(v('i_sn')), root_cause: v('i_rc'), actions: v('i_ax') });
    toast('Saved', 'success'); m.close();
  });
  if ($('#i_addnote', m.el)) $('#i_addnote', m.el).onclick = () => act(async () => { await api('POST', `incidents/${r.id}/notes`, { note: v('i_note') }); toast('Note added', 'success'); m.close(); });
}

function incidentReportPanel() {
  const m = openPanel('Annual incident report', `<div class="d-flex gap-2 align-items-end mb-3"><div><label class="form-label small">Year</label><input id="y_y" type="number" class="form-control form-control-sm" value="${new Date().getUTCFullYear()}" style="width:110px"></div><button class="btn btn-info btn-sm" id="y_go">Show</button></div><div id="y_out"></div>`, '');
  const show = () => act(async () => {
    const d = await api('GET', 'incidents/report?year=' + (+$('#y_y', m.el).value)), r = d.report;
    $('#y_out', m.el).innerHTML = `<div class="bg-white text-dark p-4 rounded doc-pack" id="y_body"><h4>Incident report ${r.year}</h4><p>${E(d.company)} &middot; generated ${E(d.generated_utc.slice(0, 16).replace('T', ' '))} UTC</p>
      <table class="table table-sm"><tbody><tr><td>Incidents recorded</td><td><b>${r.total}</b></td></tr><tr><td>Personal data breaches / security incidents</td><td>${r.by_kind.personal_data_breach} / ${r.by_kind.security_incident}</td></tr>
      <tr><td>Severity (low / medium / high / critical)</td><td>${r.by_severity.low} / ${r.by_severity.medium} / ${r.by_severity.high} / ${r.by_severity.critical}</td></tr><tr><td>Status (open / contained / closed)</td><td>${r.by_status.open} / ${r.by_status.contained} / ${r.by_status.closed}</td></tr>
      <tr><td>People affected (total of counts recorded)</td><td>${fmtN(r.affected_total)}</td></tr><tr><td>Involving sensitive personal information</td><td>${r.sensitive}</td></tr>
      <tr><td>NPC notified (on time / late)</td><td>${r.npc_notified} (${r.notified_on_time} / ${r.notified_late})</td></tr><tr><td>Decided that no notice was needed</td><td>${r.not_required}</td></tr><tr><td>Deadline passed, not yet notified</td><td>${r.overdue}</td></tr><tr><td>Affected individuals notified</td><td>${r.subjects_notified}</td></tr></tbody></table>
      <table class="table table-sm"><thead><tr><th>Reference</th><th>Title</th><th>Kind</th><th>Severity</th><th>Aware (UTC)</th><th>NPC</th><th>Status</th></tr></thead><tbody>${r.incidents.map(i => `<tr><td>${E(i.reference)}</td><td>${E(i.title)}</td><td>${E(i.kind === 'personal_data_breach' ? 'Breach' : 'Incident')}</td><td>${E(i.severity)}</td><td>${E(String(i.aware_at).slice(0, 16))}</td><td>${E(CLOCK[i.clock][0].toLowerCase())}</td><td>${E(i.status)}</td></tr>`).join('') || '<tr><td colspan="7">No incidents recorded for this year.</td></tr>'}</tbody></table>
      <p>A working summary from the register, not an official NPC filing. The ${d.notify_hours}-hour period and the content of any filing must be confirmed by your data protection officer or counsel against the current NPC rules.</p><p style="margin-top:20px">Sign-off: Data protection officer &nbsp; ______________________</p></div>
      <button class="btn btn-success btn-sm mt-2" id="y_print"><i class="fa-solid fa-print"></i> Print / Save as PDF</button>`;
    $('#y_print', m.el).onclick = () => { const wn = window.open('', '_blank'); if (!wn) return toast('Allow pop-ups to print', 'danger'); wn.document.write(`<html><head><title>Incident report ${r.year}</title><style>body{font:13px Arial;margin:30px;color:#111}table{border-collapse:collapse;width:100%;margin:10px 0}td,th{border:1px solid #bbb;padding:5px;text-align:left}</style></head><body>${$('#y_body', m.el).innerHTML}</body></html>`); wn.document.close(); wn.print(); };
  });
  $('#y_go', m.el).onclick = show; show();
}

/* ---------------- Risk register and scoring method ---------------- */
const RLVL = { low: ['LOW', 'p-ok'], medium: ['MEDIUM', 'p-info'], high: ['HIGH', 'p-warn'], critical: ['CRITICAL', 'p-bad'] };
const RLEVEL_BG = { low: '#16a34a', medium: '#2d307a', high: '#ea7a1a', critical: '#e11d48' };
const rlvl = (score, bands) => score === null || score === undefined ? '' : score >= bands.critical ? 'critical' : score >= bands.high ? 'high' : score >= bands.medium ? 'medium' : 'low';
const rpill = (lvl, score) => lvl ? `<span class="pill ${RLVL[lvl][1]}">${RLVL[lvl][0]} ${score}</span>` : '-';
const LIK = ['Rare', 'Unlikely', 'Possible', 'Likely', 'Almost certain'], IMP = ['Minor', 'Moderate', 'Serious', 'Major', 'Severe'];
const SCALE = (name, labels) => [['', '-'], ...labels.map((l, i) => [i + 1, `${i + 1} ${l}`])];

async function risksView() {
  const d = await api('GET', 'risks'), w = can('compliance.write'), k = d.kpis, tab = S.riskTab || 'register', B = d.bands, M = d.method;
  const tile = (n, label, bad) => `<div class="col-6 col-md-3 col-xl"><div class="card kpi h-100"><div class="small text-secondary">${label}</div><div class="v ${bad && n ? 'text-warning' : 'text-white'}">${fmtN(n)}</div></div></div>`;
  const tabs = [['register', 'Register'], ['heat', 'Heat map'], ['method', 'Scoring method']].map(([id, l]) => `<li class="nav-item"><button class="nav-link ${tab === id ? 'active' : ''}" data-rt="${id}">${l}</button></li>`).join('');
  let body = '';
  if (tab === 'register') {
    body = `${d.suggestions.length && w ? `<div class="p-3 border-bottom border-secondary-subtle"><div class="small text-secondary mb-2">AI services scoring High or above that no open risk refers to yet:</div><div class="d-flex flex-wrap gap-2">${d.suggestions.map(s => `<button class="btn btn-sm btn-outline-warning" data-rs="${s.id}">${E(s.service_name)} (${s.risk_score}) <i class="fa-solid fa-plus ms-1"></i></button>`).join('')}</div></div>` : ''}
      <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Reference</th><th>Risk</th><th>Inherent</th><th>Treatment</th><th>Residual</th><th>Owner / due</th><th>Status</th><th></th></tr></thead><tbody>${d.risks.map(r => `<tr>
        <td class="mono">${E(r.reference)}</td><td><b class="text-white">${E(r.title)}</b><div class="small text-secondary">${E(r.category)}${r.service_name ? ' &middot; ' + E(r.service_name) : ''}</div></td>
        <td>${rpill(r.inherent_level, r.inherent)}<div class="small text-secondary">L${r.likelihood} &times; I${r.impact}</div></td><td class="small">${E(r.treatment)}</td>
        <td>${rpill(r.residual_level, r.residual)}${r.accepted_high ? '<div class="small text-warning">accepted at a high level</div>' : ''}</td>
        <td class="small">${E(r.owner) || '<span class="text-warning">no owner</span>'}${r.due_date ? `<div class="${r.treatment_overdue ? 'text-danger' : 'text-secondary'}">${E(r.due_date)}${r.treatment_overdue ? ' overdue' : ''}</div>` : ''}</td>
        <td class="small">${E(r.status)}${r.review_overdue ? '<div class="text-danger">acceptance review overdue</div>' : ''}</td><td class="text-end"><button class="btn btn-sm btn-outline-secondary" data-ri="${r.id}">${w ? 'Edit' : 'View'}</button></td></tr>`).join('') || '<tr><td colspan="8" class="text-secondary p-3">No risks recorded yet.</td></tr>'}</tbody></table></div>`;
  } else if (tab === 'heat') {
    const mode = S.riskHeat || 'current', live = d.risks.filter(r => r.status !== 'closed');
    const cell = (l, i) => { const sc = l * i, n = live.filter(r => mode === 'inherent' ? r.likelihood == l && r.impact == i : (r.residual_likelihood ?? r.likelihood) == l && (r.residual_impact ?? r.impact) == i); const lv = rlvl(sc, B);
      return `<td class="text-center" style="background:${RLEVEL_BG[lv]}33;min-width:70px;height:54px" title="${n.map(r => r.reference).join(', ')}">${n.length ? `<b class="text-white fw-bold">${n.length}</b>` : '<span class="text-secondary">&middot;</span>'}</td>`; };
    body = `<div class="p-3"><div class="d-flex justify-content-between align-items-center mb-2"><div class="small text-secondary">Open risks by likelihood (rows) and impact (columns). Level bands: low 1 to ${B.medium - 1}, medium ${B.medium} to ${B.high - 1}, high ${B.high} to ${B.critical - 1}, critical ${B.critical} to 25.</div>
      <select id="rHeat" class="form-select form-select-sm" style="width:200px"><option value="current" ${mode === 'current' ? 'selected' : ''}>Current (residual if set)</option><option value="inherent" ${mode === 'inherent' ? 'selected' : ''}>Before treatment</option></select></div>
      <table class="table table-bordered table-sm mb-0" style="max-width:640px"><thead><tr><th></th>${IMP.map((x, i) => `<th class="small text-center">${i + 1} ${x}</th>`).join('')}</tr></thead><tbody>${[5, 4, 3, 2, 1].map(l => `<tr><th class="small">${l} ${LIK[l - 1]}</th>${[1, 2, 3, 4, 5].map(i => cell(l, i)).join('')}</tr>`).join('')}</tbody></table></div>`;
  } else {
    const c = M.config, f = (id, label, v) => `<div class="col-6 col-md-3"><label class="form-label small">${label}</label><input id="${id}" type="number" min="0" max="100" class="form-control form-control-sm" value="${v}" ${w ? '' : 'disabled'}></div>`;
    body = `<div class="p-3"><p class="small text-secondary">How the 0 to 100 score of each AI service is built: data sensitivity (${Object.entries(M.sensitivity).map(([a, b]) => `${E(a)} ${b}`).join(', ')}), training exposure, vendor risk, identity risk and usage volume, weighted as below. The built-in method is 30, 20, 20, 15, 15 with levels from 25, 50 and 75. Saving rescores every AI service and records the review date.</p>
      <div class="row g-2" style="max-width:900px">${f('m_wd', 'Data sensitivity %', c.w_data)}${f('m_wt', 'Training exposure %', c.w_training)}${f('m_wv', 'Vendor %', c.w_vendor)}${f('m_wi', 'Identity %', c.w_identity)}${f('m_wu', 'Usage %', c.w_usage)}</div>
      <div class="row g-2 mt-1" style="max-width:900px">${f('m_bm', 'Medium from', c.band_medium)}${f('m_bh', 'High from', c.band_high)}${f('m_bc', 'Critical from', c.band_critical)}</div>
      <div class="mt-2" style="max-width:900px"><label class="form-label small">Why this method (recorded for audits)</label><input id="m_note" class="form-control form-control-sm" maxlength="500" value="${E(M.note)}" ${w ? '' : 'disabled'}></div>
      <div class="small mt-2 ${M.review_overdue ? 'text-warning' : 'text-secondary'}">${M.custom ? 'Custom method in use.' : 'Built-in method in use.'} ${M.reviewed_on ? 'Last reviewed ' + E(M.reviewed_on) + (M.review_overdue ? ' (over a year ago)' : '') : 'Not yet reviewed.'}</div>
      ${w ? '<button class="btn btn-info btn-sm mt-3" id="mSave2">Save and rescore</button> <button class="btn btn-outline-secondary btn-sm mt-3" id="mReset">Restore built-in method</button>' : ''}</div>`;
  }
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-chart-simple text-info"></i> Risk register', 'Risks scored likelihood &times; impact (1 to 5 each), with treatment, owner, due date and formal acceptance. Your team and data protection officer decide the scores: the platform only keeps the record.',
      `<a class="btn btn-outline-secondary btn-sm" href="${dl('export/risks')}">Export CSV</a> ${w ? '<button class="btn btn-info btn-sm" id="rAdd">Add risk</button>' : ''}`) +
    `<div class="row g-2 mb-3">${tile(k.open, 'Open risks')}${tile(k.high_open, 'High or critical', 1)}${tile(k.treatments_overdue, 'Treatments overdue', 1)}${tile(k.undecided, 'Treatment not decided', 1)}${tile(k.reviews_overdue + k.accepted_high, 'Accepted: review overdue or high', 1)}</div>
    <ul class="nav nav-tabs mb-2">${tabs}</ul><div class="card">${body}</div>`;
  document.querySelectorAll('[data-rt]').forEach(b => b.onclick = () => { S.riskTab = b.dataset.rt; risksView(); });
  if ($('#rHeat')) $('#rHeat').onchange = e => { S.riskHeat = e.target.value; risksView(); };
  if ($('#rAdd')) $('#rAdd').onclick = () => riskPanel(d, null);
  document.querySelectorAll('[data-ri]').forEach(b => b.onclick = () => riskPanel(d, d.risks.find(r => r.id == b.dataset.ri)));
  document.querySelectorAll('[data-rs]').forEach(b => b.onclick = () => { const s = d.suggestions.find(x => x.id == b.dataset.rs); const imp = { 'Restricted / PII': 5, Confidential: 4, Internal: 3, Public: 2 }[s.data_class] || 3;
    riskPanel(d, null, { title: `${s.service_name} risk`, ai_service_id: s.id, category: 'AI', likelihood: s.sanction_status === 'sanctioned' ? 3 : 4, impact: imp, description: `Score ${s.risk_score}; data class ${s.data_class}.` }); });
  const val = id => +$('#' + id).value;
  if ($('#mSave2')) $('#mSave2').onclick = () => act(async () => { const r = await api('POST', 'risks/method', { w_data: val('m_wd'), w_training: val('m_wt'), w_vendor: val('m_wv'), w_identity: val('m_wi'), w_usage: val('m_wu'), band_medium: val('m_bm'), band_high: val('m_bh'), band_critical: val('m_bc'), note: $('#m_note').value }); toast(`Saved; ${r.services_rescored} AI services rescored`, 'success'); risksView(); });
  if ($('#mReset')) $('#mReset').onclick = () => act(async () => { const df = M.defaults; const r = await api('POST', 'risks/method', { ...df, note: $('#m_note').value }); toast(`Built-in method restored; ${r.services_rescored} AI services rescored`, 'success'); risksView(); });
}
TABS.risks = risksView;

function riskPanel(d, r, pre) {
  const w = can('compliance.write'), n = !r; r = r || { category: 'AI', treatment: 'undecided', status: 'open', ...(pre || {}) };
  const dis = w ? '' : ' disabled';
  const m = openPanel(n ? 'Add risk' : `${E(r.reference)}: ${E(r.title)}`, `<div class="row g-2">${pfld('k_t', 'Risk', r.title, { col: 8, max: 150 })}${psel('k_c', 'Category', d.categories.map(x => [x, x]), r.category, 4)}
    <div class="col-12"><label class="form-label small">Description</label><textarea id="k_d" class="form-control form-control-sm" rows="2" maxlength="1000">${E(r.description)}</textarea></div>
    ${psel('k_s', 'AI service', [['', '- none -'], ...d.services.map(s => [s.id, s.service_name])], r.ai_service_id, 4)}${psel('k_l', 'Likelihood', SCALE('l', LIK), r.likelihood, 4)}${psel('k_i', 'Impact', SCALE('i', IMP), r.impact, 4)}
    <div class="col-12 mt-2"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1">Treatment</div></div>
    ${psel('k_tr', 'Decision', d.treatments.map(x => [x, x]), r.treatment, 4)}${psel('k_st', 'Status', ['open', 'treating', 'accepted', 'closed'].map(x => [x, x]), r.status, 4)}${pfld('k_ow', 'Owner', r.owner, { col: 4, max: 100 })}
    ${pfld('k_pl', 'Plan', r.treatment_plan, { col: 12, max: 500 })}${pfld('k_du', 'Due date', r.due_date, { col: 4, type: 'date' })}${psel('k_rl', 'Residual likelihood', SCALE('l', LIK), r.residual_likelihood, 4)}${psel('k_ri', 'Residual impact', SCALE('i', IMP), r.residual_impact, 4)}
    <div class="col-12 mt-2"><div class="small text-uppercase text-info fw-semibold border-bottom pb-1">Formal acceptance (only when the decision is accept)</div></div>
    ${pfld('k_ab', 'Accepted by', r.accepted_by, { col: 4, max: 100 })}${pfld('k_ao', 'Accepted on', r.accepted_on, { col: 4, type: 'date' })}${pfld('k_rv', 'Review date', r.review_date, { col: 4, type: 'date' })}</div>`, w ? '<button class="btn btn-info btn-sm" id="k_save">Save</button>' : '');
  if (!w) m.el.querySelectorAll('input,select,textarea').forEach(x => x.disabled = true);
  const v = id => $('#' + id, m.el).value;
  if ($('#k_save', m.el)) $('#k_save', m.el).onclick = () => act(async () => {
    await api('POST', 'risks' + (n ? '' : '/' + r.id), { title: v('k_t'), category: v('k_c'), description: v('k_d'), ai_service_id: v('k_s') || null, likelihood: v('k_l') || null, impact: v('k_i') || null, treatment: v('k_tr'), status: v('k_st'), owner: v('k_ow'), treatment_plan: v('k_pl'),
      due_date: v('k_du'), residual_likelihood: v('k_rl') || null, residual_impact: v('k_ri') || null, accepted_by: v('k_ab'), accepted_on: v('k_ao'), review_date: v('k_rv') });
    toast('Saved', 'success'); m.close();
  });
}

/* ---------------- Evidence packs and snapshots ---------------- */
async function packsView() {
  const d = await api('GET', 'snapshots'), w = can('compliance.write'), list = d.snapshots;
  const score = (s, id) => (s.summary.scores || []).find(x => x.id === id)?.score;
  const ids = [['iso-42001', 'ISO 42001'], ['nist-ai-rmf', 'AI RMF'], ['nist-csf', 'CSF 2.0'], ['npc', 'NPC']];
  $('#view').innerHTML = pageHead('<i class="fa-solid fa-file-shield text-info"></i> Evidence packs', 'A snapshot freezes the compliance position at a moment (scores, every control answer, ISO 42001 register, privacy, incident and risk summaries) with a SHA-256 fingerprint, so an auditor can see what was true on that date. A named reviewer can sign it off once. Take one before an audit, a board report or a major change; a monthly one can be taken by a scheduled job.',
      w ? '<button class="btn btn-info btn-sm" id="pkTake">Take snapshot now</button>' : '') +
    `<div class="card p-3 mb-3"><div style="height:220px"><canvas id="cPk"></canvas></div>${list.length < 2 ? '<div class="small text-secondary mt-2">The trend appears once there are two snapshots.</div>' : ''}</div>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Snapshot</th><th>Taken (UTC)</th>${ids.map(i => `<th>${i[1]}</th>`).join('')}<th>Sign-off</th><th></th></tr></thead><tbody>${list.map(s => `<tr>
      <td><b class="text-white">${E(s.label)}</b><div class="small text-secondary">${E(s.kind)} &middot; v${E(s.app_version)} &middot; ${E(s.taken_by)}</div></td><td class="small">${E(String(s.taken_at).slice(0, 16))}</td>
      ${ids.map(i => `<td>${score(s, i[0]) ?? '-'}%</td>`).join('')}<td class="small">${s.signed ? `<span class="pill p-ok">SIGNED</span><div class="text-secondary">${E(s.signed_by)}, ${E(String(s.signed_at).slice(0, 10))}</div>` : '<span class="pill p-mute">NOT SIGNED</span>'}</td>
      <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-pk="${s.id}">Open pack</button> <button class="btn btn-sm btn-outline-secondary" data-pc="${s.id}">Compare to now</button> <a class="btn btn-sm btn-outline-secondary" href="${dl('export/snapshot/' + s.id)}">JSON</a></td></tr>`).join('') || '<tr><td colspan="8" class="text-secondary p-3">No snapshots yet.</td></tr>'}</tbody></table></div></div>`;
  const rev = list.slice().reverse();
  if (rev.length) chart('cPk', { type: 'line', data: { labels: rev.map(s => String(s.taken_at).slice(0, 10)), datasets: ids.map((i, n) => ({ label: i[1], data: rev.map(s => score(s, i[0]) ?? null), borderColor: ['#2d307a', '#f16a21', '#4a4d9e', '#9b3d2f'][n], tension: .3, pointRadius: 3 })) },
    options: { maintainAspectRatio: false, scales: { y: { min: 0, max: 100 } }, plugins: { legend: { position: 'bottom', labels: { boxWidth: 10 } } } } });
  if ($('#pkTake')) $('#pkTake').onclick = () => {
    const m = openPanel('Take snapshot', `<label class="form-label small">Label</label><input id="pk_l" class="form-control form-control-sm" maxlength="150" value="Snapshot ${new Date().toISOString().slice(0, 10)}"><div class="small text-secondary mt-2">The snapshot cannot be edited afterwards. It records the current answers for every framework.</div>`, '<button class="btn btn-info btn-sm" id="pk_go">Take snapshot</button>');
    $('#pk_go', m.el).onclick = () => act(async () => { await api('POST', 'snapshots', { label: $('#pk_l', m.el).value }); toast('Snapshot taken', 'success'); m.close(); });
  };
  document.querySelectorAll('[data-pk]').forEach(b => b.onclick = () => act(async () => packPanel((await api('GET', 'snapshots/' + b.dataset.pk)).snapshot)));
  document.querySelectorAll('[data-pc]').forEach(b => b.onclick = () => act(async () => {
    const c = await api('GET', `snapshots/${b.dataset.pc}/compare`);
    openPanel(`Changes since "${E(c.snapshot.label)}"`, `<table class="table table-sm"><thead><tr><th>Framework</th><th>Then</th><th>Now</th></tr></thead><tbody>${c.scores.map(x => `<tr><td>${E(x.short)}</td><td>${x.then ?? '-'}%</td><td>${x.now}% ${x.then !== null && x.now !== x.then ? `<span class="${x.now > x.then ? 'text-success' : 'text-danger'}">(${x.now > x.then ? '+' : ''}${x.now - x.then})</span>` : ''}</td></tr>`).join('')}</tbody></table>
      <h6 class="text-white mt-3">Controls whose status changed</h6>${c.changes.length ? `<table class="table table-sm"><thead><tr><th>Framework</th><th>Control</th><th>Then</th><th>Now</th></tr></thead><tbody>${c.changes.map(x => `<tr><td>${E(x.framework)}</td><td><span class="mono">${E(x.ref)}</span> ${E(x.title)}</td><td>${E(x.then)}</td><td>${E(x.now)}</td></tr>`).join('')}</tbody></table>` : '<p class="small text-secondary">No control has changed status.</p>'}`, '');
  }));
}
TABS.packs = packsView;

function packPanel(s) {
  const p = s.payload, w = can('compliance.write'), st = { not_started: 'Not started', partial: 'Partial', implemented: 'Implemented', evidenced: 'Evidenced' };
  const html = `<h2>Compliance evidence pack</h2><p><b>${E(p.company)}</b> &middot; ${E(s.label)}</p>
    <table><tr><td>As of (UTC)</td><td>${E(p.as_of_utc.slice(0, 16).replace('T', ' '))}</td></tr><tr><td>Taken by</td><td>${E(s.taken_by)} (${E(s.kind)})</td></tr><tr><td>Argus version</td><td>${E(p.app_version)}</td></tr>
      <tr><td>Role under the Data Privacy Act</td><td>${p.privacy_role === 'processor' ? 'Personal information processor' : 'Personal information controller'}</td></tr>
      <tr><td>Fingerprint (SHA-256)</td><td style="word-break:break-all" class="mono small">${E(s.payload_hash)} ${s.intact ? '(verified: matches the stored content)' : '<b>(DOES NOT MATCH: do not rely on this pack)</b>'}</td></tr></table>
    <h3>1. Summary</h3><table><tr><th>Framework</th><th>Readiness</th><th>Detail</th></tr><tr><td>ISO/IEC 42001</td><td>${p.iso.score}%</td><td>${E(p.iso.tier)}; ${p.iso.passed} of ${p.iso.total} controls compliant</td></tr>
      ${p.frameworks.map(f => `<tr><td>${E(f.name)}</td><td>${f.score}%</td><td>${f.counts.evidenced} evidenced, ${f.counts.implemented} implemented, ${f.counts.partial} partial, ${f.counts.not_started} not started${f.overdue ? `; ${f.overdue} review(s) overdue` : ''}</td></tr>`).join('')}</table>
    <h3>2. Privacy, incidents and risks</h3><table><tr><td>AI services handling personal data</td><td>${p.privacy.personal_services}</td><td>Without a completed assessment</td><td>${p.privacy.pia_missing}</td></tr>
      <tr><td>Without a signed vendor agreement</td><td>${p.privacy.processor_gaps}</td><td>Agreements expired / ending in 90 days</td><td>${p.privacy.dpa_expired} / ${p.privacy.dpa_expiring}</td></tr>
      <tr><td>Open incidents</td><td>${p.incidents.open}</td><td>Past the NPC deadline / notified late</td><td>${p.incidents.overdue} / ${p.incidents.late}</td></tr>
      <tr><td>Open risks</td><td>${p.risks.open}</td><td>High or critical / treatments overdue</td><td>${p.risks.high_open} / ${p.risks.treatments_overdue}</td></tr></table>
    <p>AI service risk scoring: ${p.scoring_method.custom ? 'custom' : 'built-in'} method${p.scoring_method.reviewed_on ? ', reviewed ' + E(p.scoring_method.reviewed_on) : ', not yet reviewed'}${p.scoring_method.note ? '. ' + E(p.scoring_method.note) : ''}.</p>
    ${p.frameworks.map((f, n) => `<h3>${3 + n}. ${E(f.name)}</h3><table><tr><th>Control</th><th>Status</th><th>Owner</th><th>Evidence</th><th>Reviewed</th><th>Next</th></tr>${f.controls.map(c => `<tr><td><b>${E(c.ref)}</b> ${E(c.title)}</td><td>${st[c.status]}${c.review_overdue ? ' (overdue)' : ''}</td><td>${E(c.owner) || ''}</td><td>${E(c.evidence) || ''}</td><td>${E(c.last_reviewed) || ''}</td><td>${E(c.next_review) || ''}</td></tr>`).join('')}</table>`).join('')}
    <h3>${3 + p.frameworks.length}. ISO/IEC 42001 control register</h3><table><tr><th>Control</th><th>Status</th><th>Evidence</th></tr>${p.iso.controls.map(c => `<tr><td>${E(c.code)} ${E(c.name)}</td><td>${c.compliant ? 'Compliant' : 'Not compliant'}</td><td>${E(c.evidence) || ''}</td></tr>`).join('')}</table>
    <h3>Limitations</h3><ul>${p.limitations.map(l => `<li>${E(l)}</li>`).join('')}</ul>
    <h3>Sign-off</h3>${s.signed ? `<p>Signed off by <b>${E(s.signed_by)}</b> on ${E(String(s.signed_at).slice(0, 16))} UTC${s.sign_note ? '. ' + E(s.sign_note) : ''}.</p>` : '<p>Not yet signed off.</p><p style="margin-top:24px">Reviewer (data protection officer / compliance owner) &nbsp; ______________________ &nbsp; Date ____________</p>'}`;
  const m = openPanel(`Evidence pack: ${E(s.label)}`, `<div class="bg-white text-dark p-4 rounded doc-pack" id="pkBody">${html}</div>`,
    `<button class="btn btn-success btn-sm" id="pkPrint"><i class="fa-solid fa-print"></i> Print / Save as PDF</button>${w && !s.signed && s.intact ? ' <button class="btn btn-info btn-sm" id="pkSign">Sign off</button>' : ''}`);
  $('#pkPrint', m.el).onclick = () => { const wn = window.open('', '_blank'); if (!wn) return toast('Allow pop-ups to print', 'danger'); wn.document.write(`<html><head><title>Evidence pack ${E(s.label)}</title><style>body{font:12px Arial;margin:28px;color:#111}table{border-collapse:collapse;width:100%;margin:8px 0}td,th{border:1px solid #bbb;padding:4px;text-align:left;vertical-align:top}h2,h3{margin:14px 0 4px}</style></head><body>${$('#pkBody', m.el).innerHTML}</body></html>`); wn.document.close(); wn.print(); };
  if ($('#pkSign', m.el)) $('#pkSign', m.el).onclick = () => {
    const g = openPanel('Sign off snapshot', `<p class="small text-secondary">Signing records the reviewer's name and the time against this snapshot. It can be done once and cannot be undone.</p><label class="form-label small">Reviewer name</label><input id="so_n" class="form-control form-control-sm mb-2" maxlength="100"><label class="form-label small">Note (optional)</label><input id="so_t" class="form-control form-control-sm" maxlength="300">`, '<button class="btn btn-info btn-sm" id="so_go">Sign off</button>');
    $('#so_go', g.el).onclick = () => act(async () => { await api('POST', `snapshots/${s.id}/signoff`, { name: $('#so_n', g.el).value, note: $('#so_t', g.el).value }); toast('Signed off', 'success'); g.close(); });
  };
}
