'use strict';
/* Report Builder and My Board: saved report definitions over the report catalogue, and tiles pinned to a company board.
   Uses helpers from ui.js / grid.js (api, act, dl, toast, formPage, formBack, openForm, leaveTo, confirmModal, DataGrid, pageHead, E, can, fmtN). */

const bldBack = () => formBack('#builder');

/** #f/savedreport/{id} edits a saved report; #f/savedreport/new starts one (optionally #f/savedreport/new-{base}). */
FORMS.savedreport = async arg => {
  const d = await api('GET', 'builder'), add = String(arg).startsWith('new'), r = add ? null : d.reports.find(x => +x.id === +arg);
  if (!add && !r) { toast('Report not found', 'danger'); leaveTo('#builder'); return; }
  const base0 = r ? r.base : (String(arg).length > 4 ? String(arg).slice(4) : d.bases[0].name), bases = d.bases, cur = () => bases.find(b => b.name === (document.querySelector('[name=base]') || {}).value) || bases.find(b => b.name === base0) || bases[0];
  const fl = r ? r.filters : [];
  const colsOf = b => Object.entries(b.columns);
  formPage({ title: r ? 'Edit saved report' : 'New saved report', icon: 'fa-table-list', sub: 'Report Builder', back: bldBack(), backLabel: 'Back to Report Builder',
    values: { ...(r || { base: base0, days: 30, row_limit: 500, sort_dir: 'asc' }), columnsText: (r ? r.columns : colsOf(bases.find(b => b.name === base0) || bases[0]).map(([k]) => k)).join(', '), filtersText: fl.map(f => `${f.col} | ${f.op} | ${f.value}`).join('\n') },
    fields: [{ name: 'name', label: 'Name', required: true, col: 6, maxlength: 100 },
      { name: 'base', label: 'Built on', type: 'select', required: true, col: 6, options: bases.map(b => [b.name, b.title]), help: 'After changing this, save and edit again to pick its columns.' },
      { name: 'columnsText', label: 'Columns to keep (keys, comma separated)', col: 12, help: 'Available: ' + colsOf(bases.find(b => b.name === base0) || bases[0]).map(([k, l]) => `${k} (${l})`).join(', ') },
      { name: 'filtersText', label: 'Filters', type: 'textarea', col: 12, help: 'One per line, as: column | condition | value. Conditions: ' + Object.keys(d.ops).join(', ') + '. Up to 5.' },
      { name: 'sort_col', label: 'Sort by (key)', col: 3, maxlength: 60 }, { name: 'sort_dir', label: 'Direction', type: 'select', col: 2, options: [['asc', 'Ascending'], ['desc', 'Descending']] },
      { name: 'days', label: 'Days covered', type: 'number', col: 3 }, { name: 'row_limit', label: 'Most rows', type: 'number', col: 4 }],
    note: 'A saved report reads the same rows as the report it is built on, so it never shows more than that report. It is shared with everyone in the company who may run that report.',
    save: v => {
      const cols = String(v.columnsText || '').split(',').map(s => s.trim()).filter(Boolean);
      const filters = String(v.filtersText || '').split('\n').map(s => s.split('|').map(p => p.trim())).filter(p => p[0]).map(([col, op, value]) => ({ col, op: op || 'contains', value: value || '' }));
      return api('POST', r ? 'builder/reports/' + r.id : 'builder/reports', { name: v.name, base: v.base, columns: cols, filters, sort_col: v.sort_col || null, sort_dir: v.sort_dir, days: +v.days, row_limit: +v.row_limit });
    }, done: () => { toast('Saved report stored', 'success'); }  });
};

FORMS.pintile = async arg => {
  const d = await api('GET', 'builder'), r = d.reports.find(x => +x.id === +arg);
  if (!r) { toast('Report not found', 'danger'); leaveTo('#builder'); return; }
  const b = d.bases.find(x => x.name === r.base);
  formPage({ title: `Pin "${r.name}" to My Board`, icon: 'fa-thumbtack', sub: 'Report Builder', back: bldBack(), backLabel: 'Back to Report Builder', values: { title: r.name, kind: 'count' },
    fields: [{ name: 'title', label: 'Tile title', required: true, col: 6, maxlength: 100 }, { name: 'kind', label: 'Shows', type: 'select', col: 3, options: [['count', 'Number of rows'], ['sum', 'Total of a column'], ['table', 'First 5 rows']] },
      { name: 'col', label: 'Column to add up (key)', col: 3, maxlength: 60, help: b ? 'Numeric columns: ' + Object.keys(b.columns).join(', ') : '' }],
    save: v => api('POST', 'builder/tiles', { ...v, report_id: r.id }), done: () => { toast('Pinned to My Board', 'success'); } });
};

async function builderView() {
  const d = await api('GET', 'builder'), w = can('reports.write');
  $('#view').innerHTML = pageHead('Report Builder', 'Save a version of any report with your own columns, filters and sort, export it, or pin a figure from it to <a href="#board">My Board</a>.', w ? '<button class="btn btn-sm btn-info" id="bNew"><i class="fa-solid fa-plus"></i> New saved report</button>' : '') + '<div class="card"><div id="bGrid"></div></div><div id="bRun" class="mt-3"></div>';
  if ($('#bNew')) $('#bNew').onclick = () => openForm('savedreport', 'new');
  new DataGrid({ el: '#bGrid', id: 'builder', rows: d.reports, rowKey: 'id', exportName: 'saved-reports', empty: 'No saved reports yet.', onRowClick: r => runSaved(r),
    columns: [{ key: 'name', label: 'Report', filter: 'text' }, { key: 'base_title', label: 'Built on', filter: 'select' }, { key: 'columns', label: 'Columns', num: true, render: r => r.columns.length }, { key: 'filters', label: 'Filters', num: true, render: r => r.filters.length },
      { key: 'pinned', label: 'Pinned', num: true }, { key: 'created_by', label: 'By' }],
    actions: r => [{ inline: true, key: 'run', label: 'Run', icon: 'fa-play' }, ...(w ? [{ key: 'pin', label: 'Pin to My Board', icon: 'fa-thumbtack' }, { key: 'edit', label: 'Edit', icon: 'fa-pen' }, { key: 'del', label: 'Delete', icon: 'fa-trash', danger: true }] : [])],
    onAction: async (k, r) => {
      if (k === 'run') return runSaved(r); if (k === 'edit') return openForm('savedreport', r.id); if (k === 'pin') return openForm('pintile', r.id);
      if (await confirmModal({ title: 'Delete saved report', icon: 'fa-trash', danger: true, button: 'Delete', body: `<p class="small mb-0">Delete <b>${E(r.name)}</b>? Tiles pinned from it are removed too.</p>` }) && await act(() => api('POST', `builder/reports/${r.id}/delete`, {}))) { toast('Deleted', 'success'); builderView(); }
    } });
}

async function runSaved(r) {
  const x = await api('GET', `builder/reports/${r.id}/run`);
  $('#bRun').innerHTML = `<div class="card"><div class="p-3 pb-0 d-flex justify-content-between align-items-center"><div><h6 class="text-white mb-0">${E(r.name)}</h6><div class="small text-secondary">${fmtN(x.total)} row${x.total === 1 ? '' : 's'}${x.total > x.rows.length ? `, first ${fmtN(x.rows.length)} shown` : ''}</div></div>
    <div class="d-flex gap-2"><a class="btn btn-sm btn-outline-secondary" href="${dl(`builder/reports/${r.id}/run?format=csv`)}"><i class="fa-solid fa-file-csv"></i> CSV</a><a class="btn btn-sm btn-outline-secondary" href="${dl(`builder/reports/${r.id}/run?format=xlsx`)}"><i class="fa-solid fa-file-excel"></i> Excel</a></div></div><div id="bRows" class="mt-2"></div></div>`;
  new DataGrid({ el: '#bRows', id: 'builder-run-' + r.id, rows: x.rows.map((v, i) => ({ _i: i, ...v })), rowKey: '_i', exportName: 'report', pageSize: 10, empty: 'No rows match.',
    columns: Object.entries(x.columns).map(([k, l]) => ({ key: k, label: String(l).replace('(UTC)', '(local time)'), render: v => k === 'hostname' && v.asset_id ? `<a href="#asset/${v.asset_id}">${E(v[k])}</a>` : E(v[k] ?? '') })) });
  $('#bRun').scrollIntoView({ behavior: 'smooth' });
}
TABS.builder = builderView;

async function boardView() {
  const d = await api('GET', 'builder/board'), w = can('reports.write');
  const tile = (t, i) => {
    const tools = w ? `<span class="ms-auto"><button class="btn btn-sm btn-link p-0 text-secondary" data-mv="up" data-id="${t.id}" ${i === 0 ? 'disabled' : ''} title="Move earlier"><i class="fa-solid fa-arrow-left"></i></button> <button class="btn btn-sm btn-link p-0 text-secondary" data-mv="down" data-id="${t.id}" ${i === d.tiles.length - 1 ? 'disabled' : ''} title="Move later"><i class="fa-solid fa-arrow-right"></i></button> <button class="btn btn-sm btn-link p-0 text-secondary" data-rm="${t.id}" title="Remove from board"><i class="fa-solid fa-xmark"></i></button></span>` : '';
    let body;
    if (t.restricted) body = '<div class="small text-secondary">Your role may not see this report.</div>';
    else if (t.kind === 'table') body = t.rows.length ? `<table class="table table-sm small mb-0"><thead><tr>${Object.values(t.columns).map(l => `<th>${E(l)}</th>`).join('')}</tr></thead><tbody>${t.rows.map(r => `<tr>${Object.keys(t.columns).map(k => `<td>${E(r[k] ?? '')}</td>`).join('')}</tr>`).join('')}</tbody></table>${t.total > 5 ? `<div class="small text-secondary mt-1">${fmtN(t.total)} rows in all</div>` : ''}` : '<div class="small text-secondary">No rows match.</div>';
    else body = `<div class="fs-2">${fmtN(Math.round(t.value * 100) / 100)}</div><div class="small text-secondary">${t.kind === 'sum' ? E(t.unit || '') + ' (total)' : 'rows'}</div>`;
    return `<div class="col-12 col-md-6 col-xl-${t.kind === 'table' ? 6 : 3}"><div class="card p-3 h-100"><div class="d-flex align-items-center small text-uppercase text-info fw-semibold mb-2"><span>${E(t.title)}</span>${tools}</div>${body}<div class="small mt-2"><a href="#builder">${E(t.report_name)}</a></div></div></div>`;
  };
  $('#view').innerHTML = pageHead('My Board', 'Figures pinned from saved reports. They are worked out each time the page opens; everyone in the company sees the same tiles.', '<a class="btn btn-sm btn-outline-info" href="#builder">Report Builder</a>') +
    (d.tiles.length ? `<div class="row g-3">${d.tiles.map(tile).join('')}</div>` : '<div class="card p-3 small text-secondary">Nothing pinned yet. Save a report in the Report Builder, then use <b>Pin to My Board</b> on it.</div>');
  document.querySelectorAll('[data-mv]').forEach(b => b.onclick = async () => { if (await act(() => api('POST', `builder/tiles/${b.dataset.id}/move`, { dir: b.dataset.mv }))) boardView(); });
  document.querySelectorAll('[data-rm]').forEach(b => b.onclick = async () => { if (await act(() => api('POST', `builder/tiles/${b.dataset.rm}/delete`, {}))) { toast('Removed from My Board', 'success'); boardView(); } });
}
TABS.board = boardView;
