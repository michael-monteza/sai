'use strict';
/* Health & Alerts: rules that watch scan and discovery data, and the alerts they open. A rule never changes an asset.
   Uses helpers from ui.js / grid.js (api, act, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN). */

const monBack = () => formBack('#health');
const MON_SEV = { critical: ['p-bad', 'CRITICAL'], warning: ['p-warn', 'WARNING'], info: ['p-info', 'INFO'] };
const MON_ST = { open: ['p-bad', 'OPEN'], acknowledged: ['p-warn', 'ACKNOWLEDGED'], resolved: ['p-ok', 'RESOLVED'] };

/** #f/monrule/{id} edits a rule; #f/monrule/new starts one. */
FORMS.monrule = async arg => {
  const d = await api('GET', 'monitor'), add = String(arg) === 'new', r = add ? null : d.rules.find(x => +x.id === +arg);
  if (!add && !r) { toast('Rule not found', 'danger'); leaveTo('#health'); return; }
  formPage({ title: r ? 'Edit rule' : 'New rule', icon: 'fa-bell', sub: 'Health & Alerts', back: monBack(), backLabel: 'Back to Health & Alerts',
    values: r ? { ...r, enabled: !!+r.enabled } : { metric: 'disk_free_percent', threshold: 10, severity: 'warning', enabled: true },
    fields: [{ name: 'name', label: 'Name', required: true, col: 6, maxlength: 100 },
      { name: 'metric', label: 'Watches', type: 'select', required: true, col: 6, options: d.metrics.map(m => [m.key, `${m.label} (${m.unit})`]), help: d.metrics.map(m => m.label + ': ' + m.help).join(' ') },
      { name: 'threshold', label: 'Threshold', type: 'number', required: true, col: 3, help: 'Hours silent, minimum % free, % of a subnet used, or number of failed scan categories.' },
      { name: 'severity', label: 'Severity', type: 'select', col: 3, options: [['info', 'Info'], ['warning', 'Warning'], ['critical', 'Critical']] },
      { name: 'type_key', label: 'Only this asset type', type: 'select', col: 4, options: [['', '(all devices)']].concat(d.types.map(x => [x.type_key, x.label])), help: 'Not used for subnets.' },
      { name: 'enabled', label: 'Enabled', type: 'checkbox', col: 2 }],
    note: 'Alerts open when the daily job or "Run now" finds a device or subnet over the threshold, and resolve on their own when it clears. New alerts also go to SIEM & Webhooks as monitor.alert.',
    save: v => api('POST', r ? 'monitor/rules/' + r.id : 'monitor/rules', { ...v, type_key: v.type_key || null, enabled: !!v.enabled }), done: () => { toast('Rule saved', 'success'); } });
};

async function monitorView() {
  const d = await api('GET', 'monitor'), w = can('assets.write'), open = d.alerts.filter(a => a.status !== 'resolved');
  const tile = (label, n, cls) => `<div class="col-6 col-md-3"><div class="card p-3"><div class="small text-secondary">${label}</div><div class="fs-3 ${n ? cls : ''}">${fmtN(n)}</div></div></div>`;
  const sev = s => `<span class="pill ${MON_SEV[s][0]}">${MON_SEV[s][1]}</span>`;
  $('#view').innerHTML = pageHead('Health & Alerts', 'Rules watch silent devices, low disk space, full subnets and failed scans. They read what scans and discovery already collected; nothing here probes a device. The job <code>php tools/monitor-run.php</code> evaluates them on a schedule.',
      w ? '<button class="btn btn-sm btn-outline-info me-2" id="mRun"><i class="fa-solid fa-rotate"></i> Run now</button><button class="btn btn-sm btn-info" id="mNew"><i class="fa-solid fa-plus"></i> New rule</button>' : '') +
    `<div class="row g-2 mb-3">${tile('Open alerts', open.filter(a => a.status === 'open').length, 'text-danger')}${tile('Acknowledged', open.filter(a => a.status === 'acknowledged').length, 'text-warning')}${tile('Critical', open.filter(a => a.severity === 'critical').length, 'text-danger')}${tile('Rules', d.rules.length, '')}</div>
    ${d.rules.length ? '' : `<div class="card p-3 mb-3"><div class="small mb-2">No rules yet.</div>${w ? '<div><button class="btn btn-sm btn-info" id="mDef">Create suggested rules</button></div>' : ''}</div>`}
    <div class="card mb-3"><div class="p-2 small text-uppercase text-info fw-semibold">Alerts</div><div id="aGrid"></div></div>
    <div class="card"><div class="p-2 small text-uppercase text-info fw-semibold">Rules</div><div id="rGrid"></div></div>`;
  if ($('#mNew')) $('#mNew').onclick = () => openForm('monrule', 'new');
  if ($('#mDef')) $('#mDef').onclick = async () => { if (await act(() => api('POST', 'monitor/defaults', {}))) { toast('Suggested rules created', 'success'); monitorView(); } };
  if ($('#mRun')) $('#mRun').onclick = async () => { const r = await act(() => api('POST', 'monitor/run', {})); if (r) { toast(`Opened ${r.opened}, resolved ${r.resolved}`, 'success'); monitorView(); } };
  new DataGrid({ el: '#aGrid', id: 'mon-alerts', rows: d.alerts, rowKey: 'id', exportName: 'alerts', empty: 'No alerts. Run the rules to check now.',
    bulk: w ? [{ label: 'Acknowledge', icon: 'fa-check', fn: async rows => { for (const a of rows.filter(x => x.status === 'open')) await api('POST', `monitor/alerts/${a.id}/acknowledge`, {}); monitorView(); } }] : [],
    columns: [{ key: 'severity', label: 'Severity', filter: 'select', render: a => sev(a.severity) }, { key: 'status', label: 'Status', filter: 'select', render: a => `<span class="pill ${MON_ST[a.status][0]}">${MON_ST[a.status][1]}</span>` },
      { key: 'subject_label', label: 'What', filter: 'text', render: a => a.subject_key.startsWith('asset:') ? `<a href="#asset/${+a.subject_key.slice(6)}">${E(a.subject_label)}</a>` : a.subject_key.startsWith('subnet:') ? `<a href="#f/subnetview/${+a.subject_key.slice(7)}">${E(a.subject_label)}</a>` : E(a.subject_label) },
      { key: 'rule_name', label: 'Rule', filter: 'select' }, { key: 'message', label: 'Detail', render: a => `<span class="small">${E(a.message)}</span>` },
      { key: 'first_seen', label: 'Since', render: a => E(a.first_seen) }],
    actions: a => w && a.status !== 'resolved' ? [...(a.status === 'open' ? [{ inline: true, key: 'ack', label: 'Acknowledge', icon: 'fa-check' }] : []), { key: 'res', label: 'Resolve', icon: 'fa-circle-check' }] : [],
    onAction: async (k, a) => { if (await act(() => api('POST', `monitor/alerts/${a.id}/${k === 'ack' ? 'acknowledge' : 'resolve'}`, {}))) monitorView(); } });
  new DataGrid({ el: '#rGrid', id: 'mon-rules', rows: d.rules, rowKey: 'id', exportName: 'rules', empty: 'No rules.', onRowClick: w ? r => openForm('monrule', r.id) : null,
    columns: [{ key: 'name', label: 'Rule', filter: 'text' }, { key: 'metric', label: 'Watches', render: r => E((d.metrics.find(m => m.key === r.metric) || {}).label || r.metric) },
      { key: 'threshold', label: 'Threshold', num: true, render: r => `${fmtN(r.threshold)} ${E((d.metrics.find(m => m.key === r.metric) || {}).unit || '')}` }, { key: 'severity', label: 'Severity', render: r => sev(r.severity) },
      { key: 'type_key', label: 'Type', render: r => E(r.type_key ? (d.types.find(t => t.type_key === r.type_key) || {}).label || r.type_key : 'all') },
      { key: 'enabled', label: 'On', render: r => +r.enabled ? 'Yes' : '<span class="text-secondary">No</span>' }, { key: 'open_alerts', label: 'Open alerts', num: true }],
    actions: r => w ? [{ key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [],
    onAction: async (k, r) => {
      if (k === 'edit') return openForm('monrule', r.id);
      if (await confirmModal({ title: 'Delete rule', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(r.name)}</b>? Its open alerts are resolved.</p>` }) && await act(() => api('POST', `monitor/rules/${r.id}/delete`, {}))) { toast('Rule deleted', 'success'); monitorView(); }
    } });
}
TABS.health = monitorView;
