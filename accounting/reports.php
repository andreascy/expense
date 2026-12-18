<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Reports', 'Financial statements', 'acc-reports',
    '<a class="btn btn-sm btn-outline-secondary" id="btnCsv"><i class="bi bi-filetype-csv"></i><span class="d-none d-md-inline">CSV</span></a>'
  . '<button class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i><span class="d-none d-md-inline">Print</span></button>');
$company = getAppConfig()['app']['company_name'] ?? '';
?>
<ul class="nav nav-tabs mb-3 no-print flex-nowrap overflow-auto" id="tabs" style="white-space:nowrap">
  <li class="nav-item"><button class="nav-link active" data-tab="pl">Profit &amp; loss</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="bs">Balance sheet</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="tb">Trial balance</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="gl">General ledger</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="ar">Aged receivables</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="ap">Aged payables</button></li>
</ul>
<div class="filter-bar no-print">
  <select class="form-select" id="pPreset" aria-label="Period">
    <option value="fy">This financial year</option><option value="lfy">Last financial year</option>
    <option value="m">This month</option><option value="lm">Last month</option><option value="q">This quarter</option><option value="lq">Last quarter</option>
    <option value="custom">Custom dates</option>
  </select>
  <span class="range-ctl"><input type="date" class="form-control d-inline-block" style="width:auto" id="pFrom" aria-label="From"></span>
  <span class="range-ctl"><input type="date" class="form-control d-inline-block" style="width:auto" id="pTo" aria-label="To"></span>
  <span class="asat-ctl d-none"><label class="small muted me-1" for="pAsAt">As at</label><input type="date" class="form-control d-inline-block" style="width:auto" id="pAsAt"></span>
  <span class="gl-ctl d-none" style="min-width:260px;flex:1 1 260px;max-width:420px"><select class="form-select" id="pAccount" aria-label="Account"></select></span>
  <div class="form-check pl-ctl"><input class="form-check-input" type="checkbox" id="pCompare"><label class="form-check-label small" for="pCompare">Compare with previous period</label></div>
</div>
<div class="card"><div class="card-body p-0">
  <div class="p-3 pb-2"><div class="fw-700" style="color:var(--text-1)" id="rTitle"></div><div class="small muted"><?= h($company) ?> · <span id="rSub"></span></div></div>
  <div class="table-wrap" id="rBody"></div>
</div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const params = new URLSearchParams(location.search);
let tab = params.get('tab') || 'pl', fyStartMonth = 1;
const el = id => document.getElementById(id);
const tabsNeedingRange = ['pl', 'gl'];

function periodFor(p) {
    const t = new Date(LBX.today + 'T00:00:00'), y = t.getFullYear(), m = t.getMonth();
    const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const fyStart = new Date(m + 1 >= fyStartMonth ? y : y - 1, fyStartMonth - 1, 1);
    switch (p) {
        case 'm':  return [iso(new Date(y, m, 1)), iso(new Date(y, m + 1, 0))];
        case 'lm': return [iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))];
        case 'q':  { const q = Math.floor(m / 3) * 3; return [iso(new Date(y, q, 1)), iso(new Date(y, q + 3, 0))]; }
        case 'lq': { const q = Math.floor(m / 3) * 3 - 3; return [iso(new Date(y, q, 1)), iso(new Date(y, q + 3, 0))]; }
        case 'lfy': { const s = new Date(fyStart.getFullYear() - 1, fyStart.getMonth(), 1); return [iso(s), iso(new Date(fyStart.getFullYear(), fyStart.getMonth(), 0))]; }
        default:   return [iso(fyStart), iso(new Date(fyStart.getFullYear() + 1, fyStart.getMonth(), 0))];
    }
}
function applyPreset() {
    if (el('pPreset').value === 'custom') return;
    const [a, b] = periodFor(el('pPreset').value); el('pFrom').value = a; el('pTo').value = b;
}
function setTab(t) {
    tab = t;
    document.querySelectorAll('#tabs .nav-link').forEach(b => b.classList.toggle('active', b.dataset.tab === t));
    const range = tabsNeedingRange.includes(t);
    document.querySelectorAll('.range-ctl').forEach(x => x.classList.toggle('d-none', !range));
    el('pPreset').classList.toggle('d-none', !range);
    document.querySelector('.asat-ctl').classList.toggle('d-none', range);
    document.querySelector('.gl-ctl').classList.toggle('d-none', t !== 'gl');
    document.querySelector('.pl-ctl').classList.toggle('d-none', t !== 'pl');
    const u = new URL(location); u.searchParams.set('tab', t); history.replaceState(null, '', u);
    load();
}
const sec = (label, cols) => `<tr class="section"><td colspan="${cols}">${escHtml(label)}</td></tr>`;
const row = (a, cols, cmp) => `<tr class="${a.id ? 'link-row' : ''}" data-acc="${a.id || ''}"><td class="indent">${a.code ? `<span class="mono muted me-2">${escHtml(a.code)}</span>` : ''}${escHtml(a.name)}</td>${numCell(a.amount, { signed: true })}${cmp !== undefined ? numCell(cmp, { signed: true }) : ''}</tr>`;
const tot = (label, v, cls = 'total', cmp) => `<tr class="${cls}"><td>${escHtml(label)}</td>${numCell(v, { signed: true })}${cmp !== undefined ? numCell(cmp, { signed: true }) : ''}</tr>`;

async function load() {
    const body = el('rBody');
    body.innerHTML = '<div class="text-center py-5"><span class="spinner-border"></span></div>';
    const from = el('pFrom').value, to = el('pTo').value, asAt = el('pAsAt').value;
    const map = { pl: 'profit_loss', bs: 'balance_sheet', tb: 'trial_balance', gl: 'general_ledger', ar: 'aged_receivables', ap: 'aged_payables' };
    const p = { report: map[tab], from, to, as_at: asAt, account_id: tab === 'gl' ? el('pAccount').value : '', compare: tab === 'pl' && el('pCompare').checked ? 1 : '' };
    el('btnCsv').href = '/api/acc-reports.php?' + qs({ ...p, format: 'csv' });
    try {
        const d = await apiFetch('/api/acc-reports.php?' + qs(p));
        ({ pl: renderPL, bs: renderBS, tb: renderTB, gl: renderGL, ar: renderAged, ap: renderAged })[tab](d);
        body.querySelectorAll('tr[data-acc]').forEach(tr => { if (tr.dataset.acc) tr.addEventListener('click', () => drill(tr.dataset.acc)); });
    } catch (e) { body.innerHTML = `<div class="p-3"><div class="notice"><i class="bi bi-exclamation-triangle"></i>${escHtml(e.message)}</div></div>`; }
}
function drill(acc) {
    if (tab !== 'pl' && tab !== 'gl') { const [a] = periodFor('fy'); el('pFrom').value = a; el('pTo').value = el('pAsAt').value; el('pPreset').value = 'custom'; }
    el('pAccount').value = acc; setTab('gl');
}
function renderPL(d) {
    el('rTitle').textContent = 'Profit and loss'; el('rSub').textContent = `${fmtD(d.from)} – ${fmtD(d.to)}`;
    const c = d.compare, cols = c ? 3 : 2;
    const cmpOf = (k, id) => c ? (c.sections[k].find(x => x.id === id)?.amount || 0) : undefined;
    const cmpRows = k => c ? c.sections[k].filter(x => !d.sections[k].some(y => y.id === x.id)).map(x => ({ ...x, amount: 0, _c: x.amount })) : [];
    const block = (k, label, totalLabel) => {
        const list = [...d.sections[k], ...cmpRows(k)];
        if (!list.length) return '';
        return sec(label, cols) + list.map(a => row(a, cols, a._c !== undefined ? a._c : cmpOf(k, a.id))).join('') + tot(totalLabel, d.totals[k], 'total', c?.totals[k]);
    };
    const t = d.totals, ct = c?.totals;
    el('rBody').innerHTML = `<table class="data-table report-table">
        <thead><tr><th></th><th class="num">${fmtD(d.from)} – ${fmtD(d.to)}</th>${c ? `<th class="num">${fmtD(c.from)} – ${fmtD(c.to)}</th>` : ''}</tr></thead><tbody>
        ${block('revenue', 'Revenue', 'Total revenue')}
        ${block('cost_of_sales', 'Cost of sales', 'Total cost of sales')}
        ${tot('Gross profit', t.gross_profit, 'grand', ct?.gross_profit)}
        ${block('other_income', 'Other income', 'Total other income')}
        ${block('expenses', 'Operating expenses', 'Total expenses')}
        ${tot('Profit before tax', t.profit_before_tax, 'grand', ct?.profit_before_tax)}
        ${block('tax', 'Tax', 'Total tax')}
        ${tot('Net profit', t.net_profit, 'grand', ct?.net_profit)}
        </tbody></table>`;
}
function renderBS(d) {
    el('rTitle').textContent = 'Balance sheet'; el('rSub').textContent = 'As at ' + fmtD(d.as_at);
    const g = d.groups, t = d.totals;
    const block = (k, label) => g[k].length ? sec(label, 2) + g[k].map(a => row(a, 2)).join('') + tot('Total ' + label.toLowerCase(), t[k]) : '';
    el('rBody').innerHTML = `${d.balanced ? '' : '<div class="p-3"><div class="notice"><i class="bi bi-exclamation-triangle"></i>The balance sheet does not balance. Check for journals posted outside the ledger.</div></div>'}
      <table class="data-table report-table"><tbody>
        ${block('non_current_assets', 'Non-current assets')}${block('current_assets', 'Current assets')}${tot('Total assets', t.assets, 'grand')}
        ${block('current_liabilities', 'Current liabilities')}${block('non_current_liabilities', 'Non-current liabilities')}${tot('Total liabilities', t.liabilities, 'grand')}
        ${tot('Net assets', t.net_assets, 'grand')}
        ${block('equity', 'Equity')}${tot('Total equity', t.equity, 'grand')}
      </tbody></table>`;
}
function renderTB(d) {
    el('rTitle').textContent = 'Trial balance'; el('rSub').textContent = 'As at ' + fmtD(d.as_at);
    el('rBody').innerHTML = `<table class="data-table"><thead><tr><th>Code</th><th>Account</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>
        ${d.rows.map(r => `<tr class="clickable" data-acc="${r.id}"><td class="mono">${escHtml(r.code)}</td><td>${escHtml(r.name)}</td>${numCell(r.debit, { blankZero: true })}${numCell(r.credit, { blankZero: true })}</tr>`).join('') || '<tr class="empty-row"><td colspan="4">No postings yet.</td></tr>'}
        </tbody><tfoot><tr><td colspan="2">Total ${Math.abs(d.total_debit - d.total_credit) < 0.01 ? '<span class="pos ms-2"><i class="bi bi-check-circle"></i> balanced</span>' : '<span class="neg ms-2">out of balance</span>'}</td>${numCell(d.total_debit)}${numCell(d.total_credit)}</tr></tfoot></table>`;
}
function renderGL(d) {
    if (!d.account) { el('rTitle').textContent = 'General ledger'; el('rSub').textContent = 'Choose an account'; el('rBody').innerHTML = '<div class="p-4 muted">Choose an account above.</div>'; return; }
    el('rTitle').textContent = `${d.account.code} · ${d.account.name}`; el('rSub').textContent = `${fmtD(d.from)} – ${fmtD(d.to)}`;
    el('rBody').innerHTML = `<table class="data-table"><thead><tr><th>Date</th><th>Journal</th><th>Details</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr></thead><tbody>
        <tr><td colspan="5" class="muted">Opening balance</td>${numCell(d.opening, { signed: true })}</tr>
        ${d.rows.map(r => `<tr class="clickable" data-j="${r.journal_id}"><td>${fmtD(r.date)}</td><td class="mono">${escHtml(r.number)}</td>
            <td>${escHtml(r.description || r.memo || '')}${r.contact_name ? `<span class="sub">${escHtml(r.contact_name)}</span>` : ''}</td>
            ${numCell(r.debit, { blankZero: true })}${numCell(r.credit, { blankZero: true })}${numCell(r.balance, { signed: true })}</tr>`).join('')}
        </tbody><tfoot><tr><td colspan="3">Closing balance</td>${numCell(d.total_debit)}${numCell(d.total_credit)}${numCell(d.closing, { signed: true })}</tr></tfoot></table>`;
    el('rBody').querySelectorAll('tr[data-j]').forEach(tr => tr.addEventListener('click', () => JournalView.open(tr.dataset.j)));
}
function renderAged(d) {
    const sales = tab === 'ar';
    el('rTitle').textContent = sales ? 'Aged receivables' : 'Aged payables'; el('rSub').textContent = 'As at ' + fmtD(d.as_at) + ' · by days past due date';
    const b = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];
    el('rBody').innerHTML = `<table class="data-table"><thead><tr><th>${sales ? 'Customer' : 'Supplier'}</th><th class="num">Current</th><th class="num">1–30</th><th class="num">31–60</th><th class="num">61–90</th><th class="num">90+</th><th class="num">Total</th></tr></thead><tbody>
        ${d.contacts.map(c => `<tr class="clickable" data-c="${c.contact_id}"><td><i class="bi bi-chevron-right small me-1 chev-c"></i>${escHtml(c.name)}</td>${b.map(k => numCell(c[k], { blankZero: true, cls: k === 'd90_plus' && c[k] > 0 ? 'neg' : '' })).join('')}${numCell(c.total)}</tr>
          ${d.documents.filter(x => x.contact_id === c.contact_id).map(x => `<tr class="d-none doc-of-${c.contact_id} clickable" data-doc="${x.id}"><td class="indent small">${escHtml(x.number)} · due ${fmtD(x.due_date)}${x.days_overdue ? ` · ${x.days_overdue}d overdue` : ''}</td>${b.map(k => numCell(k === x.bucket ? x.outstanding : 0, { blankZero: true })).join('')}${numCell(x.outstanding)}</tr>`).join('')}`).join('')
          || '<tr class="empty-row"><td colspan="7">Nothing outstanding.</td></tr>'}
        </tbody><tfoot><tr><td>Total</td>${b.map(k => numCell(d.totals[k])).join('')}${numCell(d.totals.total)}</tr></tfoot></table>`;
    el('rBody').querySelectorAll('tr[data-c]').forEach(tr => tr.addEventListener('click', () => {
        el('rBody').querySelectorAll('.doc-of-' + tr.dataset.c).forEach(x => x.classList.toggle('d-none'));
        tr.querySelector('.chev-c').classList.toggle('bi-chevron-down');
    }));
    el('rBody').querySelectorAll('tr[data-doc]').forEach(tr => tr.addEventListener('click', () => DocEditor.open({ id: tr.dataset.doc })));
}

(async () => {
    try {
        const s = await Books.settings(); fyStartMonth = Number(s.ACC_FY_START_MONTH || 1);
        const accs = await Books.accounts();
        el('pAccount').innerHTML = Books.accountOptions(accs, params.get('account'), { blank: true });
    } catch (e) { showToast(e.message, 'error'); }
    el('pAsAt').value = LBX.today;
    applyPreset();
    el('pPreset').addEventListener('change', () => { applyPreset(); load(); });
    ['pFrom', 'pTo'].forEach(id => el(id).addEventListener('change', () => { el('pPreset').value = 'custom'; load(); }));
    ['pAsAt', 'pAccount', 'pCompare'].forEach(id => el(id).addEventListener('change', load));
    document.querySelectorAll('#tabs .nav-link').forEach(b => b.addEventListener('click', () => setTab(b.dataset.tab)));
    DocEditor.onChange = load; JournalView.onChange = load;
    setTab(tab);
})();
</script>
HTML);
