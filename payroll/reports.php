<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Payroll reports', 'Contributions, PAYE and annual certificates', 'pr-reports');
?>
<ul class="nav nav-tabs mb-3" id="tabs">
  <li class="nav-item"><button class="nav-link active" data-tab="months">Monthly payments due</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="annual">Annual summary &amp; TD63</button></li>
</ul>
<div class="filter-bar"><label class="small muted" for="fYear">Tax year</label><select class="form-select" id="fYear" style="max-width:120px"></select>
  <a class="btn btn-sm btn-outline-secondary ms-auto d-none" id="annCsv"><i class="bi bi-filetype-csv"></i>CSV</a>
  <a class="btn btn-sm btn-outline-primary d-none" id="annTd63" target="_blank"><i class="bi bi-printer"></i>All TD63 certificates</a></div>

<div id="paneMonths"><div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Month</th><th class="num">Gross</th><th class="num">SI + funds</th><th class="num">GESY</th><th class="num">To Social Insurance</th><th class="num">PAYE to Tax Dept</th><th>Due</th><th>Payments</th></tr></thead>
  <tbody id="mRows"></tbody></table></div></div>
  <p class="small muted mt-2">“SI + funds” includes employee and employer Social Insurance, Redundancy Fund, HRDA levy, Social Cohesion Fund and (if used) the Central Holiday Fund — all paid to the Social Insurance Services together with GESY.</p>
</div>
<div id="paneAnnual" class="d-none"><div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Employee</th><th class="num">Gross</th><th class="num">SI</th><th class="num">GESY</th><th class="num">Prov. fund</th><th class="num">Income tax</th><th class="num">Net</th><th class="num">Employer cost</th><th></th></tr></thead>
  <tbody id="aRows"></tbody><tfoot id="aFoot"></tfoot></table></div></div></div>

<div class="modal fade" id="mDetail" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="dTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body p-0"><div class="table-wrap"><table class="data-table"><thead><tr><th>Employee</th><th>SI no.</th><th class="num">Insurable</th><th class="num">SI ee</th><th class="num">SI er</th><th class="num">Red.</th><th class="num">HRDA</th><th class="num">SCF</th><th class="num">GESY ee</th><th class="num">GESY er</th><th class="num">PAYE</th></tr></thead><tbody id="dRows"></tbody><tfoot id="dFoot"></tfoot></table></div></div>
  <div class="modal-footer"><a class="btn btn-outline-secondary me-auto" id="dCsv"><i class="bi bi-filetype-csv"></i>CSV</a><button class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<div class="modal fade" id="mPay" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="pTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><div class="kv"><span>Amount</span><span class="fw-700" id="pAmt"></span></div></div>
    <div class="col-6"><label class="form-label">Payment date</label><input type="date" class="form-control" id="pDate"></div>
    <div class="col-6"><label class="form-label">From account</label><select class="form-select" id="pBank"></select></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="pSave">Record payment</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const el = id => document.getElementById(id);
let tab = 'months', pay = null;
const y = Number(LBX.today.slice(0, 4));
el('fYear').innerHTML = [y, y - 1, y - 2, y - 3].map(v => `<option>${v}</option>`).join('');
const monthName = p => new Date(p + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
async function loadMonths() {
    const d = await apiFetch('/api/payroll-reports.php?report=months&year=' + el('fYear').value);
    el('mRows').innerHTML = d.months.length ? d.months.map(m => {
        const t = m.totals, overdue = m.due_date < LBX.today;
        const btn = (kind, label, amount) => m.payments[kind]
            ? `<a href="#" class="jv status-pill status-paid me-1" data-id="${m.payments[kind].id}"><i class="bi bi-check2"></i>${label} paid</a>`
            : (amount > 0 ? `<button class="btn btn-xs ${overdue ? 'btn-outline-danger' : 'btn-outline-primary'} me-1 pay" data-kind="${kind}" data-period="${m.period}" data-amt="${amount}">Pay ${label}</button>` : '');
        return `<tr><td><a href="#" class="det fw-600" data-period="${m.period}">${monthName(m.period)}</a><span class="sub">${m.employees} employees</span></td>
          ${numCell(t.gross)}${numCell(t.si_total)}${numCell(t.gesy_total)}${numCell(t.sis_payment, { cls: 'fw-600' })}${numCell(t.income_tax, { cls: 'fw-600' })}
          <td class="${overdue && (!m.payments.si || (!m.payments.paye && t.income_tax > 0)) ? 'neg' : ''}">${fmtD(m.due_date)}</td>
          <td class="actions" style="text-align:left">${btn('si', 'SI', t.sis_payment)}${btn('paye', 'PAYE', t.income_tax)}</td></tr>`;
    }).join('') : '<tr class="empty-row"><td colspan="8">No approved payroll in this year.</td></tr>';
    el('mRows').querySelectorAll('.det').forEach(a => a.addEventListener('click', e => { e.preventDefault(); detail(a.dataset.period); }));
    el('mRows').querySelectorAll('.jv').forEach(a => a.addEventListener('click', e => { e.preventDefault(); JournalView.open(a.dataset.id); }));
    el('mRows').querySelectorAll('.pay').forEach(b => b.addEventListener('click', async () => {
        pay = { period: b.dataset.period, kind: b.dataset.kind };
        el('pTitle').textContent = (pay.kind === 'si' ? 'Pay Social Insurance Services — ' : 'Pay PAYE to the Tax Department — ') + monthName(pay.period);
        el('pAmt').textContent = money(b.dataset.amt); el('pDate').value = LBX.today; el('pBank').innerHTML = Books.bankOptions(await Books.banks());
        bootstrap.Modal.getOrCreateInstance(el('mPay')).show();
    }));
}
async function detail(period) {
    const d = await apiFetch('/api/payroll-reports.php?report=contributions&period=' + period);
    el('dTitle').textContent = 'Contributions — ' + monthName(period);
    el('dCsv').href = '/api/payroll-reports.php?report=contributions&format=csv&period=' + period;
    const cols = ['si_insurable', 'si_employee', 'si_employer', 'redundancy', 'hrda', 'scf', 'gesy_employee', 'gesy_employer', 'income_tax'];
    el('dRows').innerHTML = d.rows.map(r => `<tr><td>${escHtml(r.first_name + ' ' + r.last_name)}<span class="sub mono">${escHtml(r.code)}</span></td><td class="mono">${escHtml(r.si_number || '—')}</td>${cols.map(k => numCell(r[k])).join('')}</tr>`).join('');
    el('dFoot').innerHTML = `<tr><td colspan="2">Total</td>${cols.map(k => numCell(d.totals[k])).join('')}</tr>`;
    bootstrap.Modal.getOrCreateInstance(el('mDetail')).show();
}
async function loadAnnual() {
    const yr = el('fYear').value;
    el('annCsv').href = '/api/payroll-reports.php?report=annual&format=csv&year=' + yr;
    el('annTd63').href = '/payroll/td63.php?year=' + yr;
    const d = await apiFetch('/api/payroll-reports.php?report=annual&year=' + yr);
    const keys = ['gross', 'si_employee', 'gesy_employee', 'pf_employee', 'income_tax', 'net_pay', 'employer_cost'];
    el('aRows').innerHTML = d.rows.length ? d.rows.map(r => `<tr><td><span class="fw-600">${escHtml(r.first_name + ' ' + r.last_name)}</span><span class="sub mono">${escHtml(r.code)} · TIC ${escHtml(r.tic || '—')}</span></td>
        ${keys.map(k => numCell(r[k])).join('')}<td class="actions"><a class="btn btn-xs btn-outline-secondary" target="_blank" href="/payroll/td63.php?year=${yr}&employee=${r.id}"><i class="bi bi-file-earmark-text"></i>TD63</a></td></tr>`).join('')
        : '<tr class="empty-row"><td colspan="9">No approved payroll in this year.</td></tr>';
    el('aFoot').innerHTML = d.rows.length ? `<tr><td>Total</td>${keys.map(k => numCell(d.rows.reduce((s, r) => s + Number(r[k]), 0))).join('')}<td></td></tr>` : '';
}
el('pSave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try { await apiFetch('/api/payroll-reports.php', { method: 'POST', body: { action: 'pay_statutory', period: pay.period, kind: pay.kind, bank_account_id: el('pBank').value, date: el('pDate').value } });
          bootstrap.Modal.getInstance(el('mPay')).hide(); showToast('Payment recorded'); load(); }
    catch (err) { showToast(err.message, 'error'); }
}));
function load() { (tab === 'months' ? loadMonths() : loadAnnual()).catch(e => showToast(e.message, 'error')); }
document.querySelectorAll('#tabs .nav-link').forEach(b => b.addEventListener('click', () => {
    tab = b.dataset.tab; document.querySelectorAll('#tabs .nav-link').forEach(x => x.classList.toggle('active', x === b));
    el('paneMonths').classList.toggle('d-none', tab !== 'months'); el('paneAnnual').classList.toggle('d-none', tab !== 'annual');
    el('annCsv').classList.toggle('d-none', tab !== 'annual'); el('annTd63').classList.toggle('d-none', tab !== 'annual');
    load();
}));
el('fYear').addEventListener('change', load);
JournalView.onChange = load;
load();
</script>
HTML);
