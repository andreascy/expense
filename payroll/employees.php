<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Employees', 'Staff, salaries and tax details', 'pr-employees',
    '<button class="btn btn-sm btn-primary" id="btnNew"><i class="bi bi-person-plus"></i>New employee</button>');
?>
<div class="filter-bar">
  <input type="search" class="form-control search" id="fQ" placeholder="Search name, code, position…">
  <div class="form-check ms-1"><input class="form-check-input" type="checkbox" id="fInactive"><label class="form-check-label small" for="fInactive">Show former employees</label></div>
</div>
<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Employee</th><th>Position</th><th>Started</th><th class="num">Monthly gross</th><th class="num">Gross this year</th><th class="num">Tax this year</th><th></th></tr></thead>
  <tbody id="rows"></tbody>
</table></div></div>

<div class="modal fade" id="mEmp" tabindex="-1" data-bs-backdrop="static"><div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="eTitle">Employee</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <ul class="nav nav-tabs mb-3">
      <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tP" type="button">Personal</button></li>
      <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tPay" type="button">Pay &amp; tax</button></li>
      <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tOpen" type="button">Previous pay this year</button></li>
      <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tHist" type="button" id="tHistBtn">Payslips</button></li>
    </ul>
    <form id="eForm" autocomplete="off"><input type="hidden" name="id">
    <div class="tab-content">
      <div class="tab-pane fade show active" id="tP"><div class="row g-3">
        <div class="col-md-2"><label class="form-label">Code *</label><input class="form-control" name="code" required maxlength="20"></div>
        <div class="col-md-5"><label class="form-label">First name *</label><input class="form-control" name="first_name" required></div>
        <div class="col-md-5"><label class="form-label">Last name *</label><input class="form-control" name="last_name" required></div>
        <div class="col-md-4"><label class="form-label">ID card / ARC no.</label><input class="form-control" name="id_number"></div>
        <div class="col-md-4"><label class="form-label">Tax ID (TIC)</label><input class="form-control" name="tic"></div>
        <div class="col-md-4"><label class="form-label">Social Insurance no.</label><input class="form-control" name="si_number"></div>
        <div class="col-md-4"><label class="form-label">Date of birth</label><input type="date" class="form-control" name="birth_date"></div>
        <div class="col-md-4"><label class="form-label">Email</label><input type="email" class="form-control" name="email"></div>
        <div class="col-md-4"><label class="form-label">Phone</label><input class="form-control" name="phone"></div>
        <div class="col-12"><label class="form-label">Address</label><input class="form-control" name="address"></div>
        <div class="col-md-8"><label class="form-label">IBAN (salary payments)</label><input class="form-control mono" name="iban" placeholder="CY00 0000 0000 0000 0000 0000 0000"></div>
        <div class="col-md-4"><label class="form-label">Bank</label><input class="form-control" name="bank_name"></div>
        <div class="col-md-6"><label class="form-label">Position</label><input class="form-control" name="position"></div>
        <div class="col-md-6"><label class="form-label">Department</label><input class="form-control" name="department"></div>
        <div class="col-md-4"><label class="form-label">Start date *</label><input type="date" class="form-control" name="start_date" required></div>
        <div class="col-md-4"><label class="form-label">Leaving date</label><input type="date" class="form-control" name="end_date"><div class="form-text">Pay is pro-rated in the joining and leaving months.</div></div>
        <div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="active" id="eActive"><label class="form-check-label" for="eActive">Active (included in payroll runs)</label></div></div>
        <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div>
      </div></div>
      <div class="tab-pane fade" id="tPay"><div class="row g-3">
        <div class="col-md-4"><label class="form-label">Basic salary per month (gross)</label><input type="number" step="0.01" min="0" class="form-control num" name="basic_salary"></div>
        <div class="col-md-4"><label class="form-label">Fixed monthly allowance</label><input type="number" step="0.01" min="0" class="form-control num" name="fixed_allowance"><div class="form-text">Taxable, e.g. car or phone allowance.</div></div>
        <div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="thirteenth_salary" id="e13"><label class="form-check-label" for="e13">Entitled to 13th salary</label></div></div>
        <div class="col-md-4"><label class="form-label">Provident fund – employee %</label><input type="number" step="0.01" min="0" max="100" class="form-control num" name="pf_employee_pct"></div>
        <div class="col-md-4"><label class="form-label">Provident fund – employer %</label><input type="number" step="0.01" min="0" max="100" class="form-control num" name="pf_employer_pct"></div>
        <div class="col-md-4"><label class="form-label">First-employment tax exemption</label><select class="form-select" name="tax_exemption">
            <option value="none">None</option><option value="20">20% (capped)</option><option value="50">50% (high earners)</option></select>
            <div class="form-text">For people taking up employment in Cyprus who were resident abroad before. Check eligibility.</div></div>
        <div class="col-md-6"><label class="form-label">Life insurance premiums per year</label><input type="number" step="0.01" min="0" class="form-control num" name="life_insurance_annual"><div class="form-text">Counts towards the contributions deduction (capped at 1/5 of income).</div></div>
        <div class="col-md-6"><label class="form-label">Other annual deductions claimed</label><input type="number" step="0.01" min="0" class="form-control num" name="other_annual_deductions"><div class="form-text">Any other allowable deduction the employee has declared to you.</div></div>
        <div class="col-12 section-title">Form T.D.59 — 2026 reform deductions (annual amounts)</div>
        <div class="col-12"><div class="d-flex flex-wrap gap-2 align-items-end">
          <div><label class="form-label">Children</label><input type="number" min="0" max="15" step="1" class="form-control num" id="eKids" style="width:90px"></div>
          <div><label class="form-label">Share claimed</label><select class="form-select" id="eKidsShare" style="width:auto"><option value="100">All of it</option><option value="50">Half (shared with the other parent)</option></select></div>
          <button type="button" class="btn btn-outline-primary btn-sm mb-1" id="eKidsCalc"><i class="bi bi-calculator"></i>Work out child deduction</button>
        </div></div>
        <div class="col-md-4"><label class="form-label">Child deduction</label><input type="number" step="0.01" min="0" class="form-control num" name="td59_children"></div>
        <div class="col-md-4"><label class="form-label">Housing loan interest or rent</label><input type="number" step="0.01" min="0" class="form-control num" name="td59_housing"><div class="form-text">Main residence in Cyprus; one of the two. Capped per year (Payroll rates).</div></div>
        <div class="col-md-4"><label class="form-label">Green upgrades</label><input type="number" step="0.01" min="0" class="form-control num" name="td59_green"><div class="form-text">Energy upgrades, renewables, EV. Capped per year.</div></div>
        <div class="col-12 form-text mt-0">Only enter what the employee has declared on T.D.59; they confirm the family-income limit there. These reduce PAYE from the next run, from 2026 onwards.</div>
      </div></div>
      <div class="tab-pane fade" id="tOpen"><div class="row g-3">
        <div class="col-12"><div class="notice info"><i class="bi bi-info-circle"></i>If the employee was paid earlier this tax year outside LumenBooks (by you before switching systems, or by a previous employer), enter those totals so PAYE is calculated correctly for the year.</div></div>
        <div class="col-md-3"><label class="form-label">Tax year</label><input type="number" min="2000" max="2100" class="form-control" name="opening_year"></div>
        <div class="col-md-3"><label class="form-label">Gross pay to date</label><input type="number" step="0.01" min="0" class="form-control num" name="opening_gross"></div>
        <div class="col-md-3"><label class="form-label">Income tax withheld</label><input type="number" step="0.01" min="0" class="form-control num" name="opening_tax"></div>
        <div class="col-md-3"><label class="form-label">SI + GESY + PF paid</label><input type="number" step="0.01" min="0" class="form-control num" name="opening_contribs"></div>
      </div></div>
      <div class="tab-pane fade" id="tHist"><div class="table-wrap"><table class="data-table"><thead><tr><th>Period</th><th class="num">Gross</th><th class="num">SI</th><th class="num">GESY</th><th class="num">Tax</th><th class="num">Net</th><th>Status</th><th></th></tr></thead><tbody id="hist"></tbody></table></div></div>
    </div>
    </form>
  </div>
  <div class="modal-footer"><button class="btn btn-outline-danger me-auto d-none" id="eDelete"><i class="bi bi-person-x"></i>Delete</button>
    <button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="eSave"><i class="bi bi-save"></i>Save</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const form = document.getElementById('eForm'), mE = new bootstrap.Modal(document.getElementById('mEmp'));
let yearRates = null;
document.getElementById('eKidsCalc').addEventListener('click', async () => {
    try {
        yearRates = yearRates || (await apiFetch('/api/payroll-settings.php?year=' + LBX.today.slice(0, 4))).params;
        const amounts = yearRates.child_deduction || [];
        if (!amounts.length) { showToast('No child deduction amounts are set for this year in Payroll rates.', 'error'); return; }
        const n = Math.max(0, parseInt(document.getElementById('eKids').value || '0', 10));
        let sum = 0; for (let i = 0; i < n; i++) sum += Number(amounts[Math.min(i, amounts.length - 1)]);
        form.td59_children.value = r2(sum * Number(document.getElementById('eKidsShare').value) / 100).toFixed(2);
    } catch (err) { showToast(err.message, 'error'); }
});
let list = [], nextCode = 'E001', timer;
async function load() {
    try {
        const d = await apiFetch('/api/payroll-employees.php?' + qs({ inactive: fInactive.checked ? 1 : '' }));
        list = d.employees; nextCode = d.next_code; render();
    } catch (e) { showToast(e.message, 'error'); }
}
function render() {
    const q = fQ.value.trim().toLowerCase();
    const rows = list.filter(e => !q || [e.code, e.first_name, e.last_name, e.position, e.department].join(' ').toLowerCase().includes(q));
    document.getElementById('rows').innerHTML = rows.length ? rows.map(e => `<tr class="clickable${+e.active ? '' : ' muted'}" data-id="${e.id}">
        <td><span class="fw-600">${escHtml(e.first_name + ' ' + e.last_name)}</span><span class="sub mono">${escHtml(e.code)}${e.tax_exemption !== 'none' ? ' · ' + e.tax_exemption + '% exemption' : ''}</span></td>
        <td>${escHtml(e.position || '')}${e.department ? `<span class="sub">${escHtml(e.department)}</span>` : ''}</td>
        <td>${fmtD(e.start_date)}${e.end_date ? `<span class="sub">left ${fmtD(e.end_date)}</span>` : ''}</td>
        ${numCell(+e.basic_salary + +e.fixed_allowance)}${numCell(e.ytd_gross, { blankZero: true })}${numCell(e.ytd_tax, { blankZero: true })}
        <td>${+e.active ? '' : statusPill('void').replace('Void', 'Inactive')}</td></tr>`).join('')
        : `<tr class="empty-row"><td colspan="7">${list.length ? 'No employees match.' : 'No employees yet. Add your first employee to run payroll.'}</td></tr>`;
    document.querySelectorAll('#rows tr[data-id]').forEach(tr => tr.addEventListener('click', () => edit(tr.dataset.id)));
}
async function edit(id) {
    form.reset();
    bootstrap.Tab.getOrCreateInstance(document.querySelector('#mEmp .nav-link')).show();
    document.getElementById('tHistBtn').classList.toggle('d-none', !id);
    document.getElementById('eDelete').classList.toggle('d-none', !id);
    document.getElementById('hist').innerHTML = '';
    let e = { code: nextCode, start_date: LBX.today, thirteenth_salary: 1, active: 1, tax_exemption: 'none', opening_year: '' };
    if (id) {
        const d = await apiFetch('/api/payroll-employees.php?id=' + id);
        e = d.employee;
        document.getElementById('hist').innerHTML = d.history.length ? d.history.map(h => `<tr><td>${escHtml(h.period)}${h.run_type === 'thirteenth' ? ' · 13th' : ''}</td>
            ${numCell(h.gross)}${numCell(h.si_employee)}${numCell(h.gesy_employee)}${numCell(h.income_tax)}${numCell(h.net_pay)}<td>${statusPill(h.status)}</td>
            <td class="actions"><a class="btn btn-xs btn-outline-secondary" target="_blank" href="/payroll/payslip.php?run=${h.run_id}&employee=${e.id}"><i class="bi bi-file-earmark-person"></i>Payslip</a></td></tr>`).join('')
            : '<tr class="empty-row"><td colspan="8">Not paid yet.</td></tr>';
    }
    document.getElementById('eTitle').textContent = id ? `${e.first_name} ${e.last_name}` : 'New employee';
    for (const el of form.elements) {
        if (!el.name || !(el.name in e)) continue;
        if (el.type === 'checkbox') el.checked = !!+e[el.name]; else el.value = e[el.name] ?? '';
    }
    form.id.value = id || '';
    mE.show();
}
document.getElementById('eSave').addEventListener('click', ev => withBusy(ev.currentTarget, async () => {
    const body = {};
    for (const el of form.elements) if (el.name) body[el.name] = el.type === 'checkbox' ? (el.checked ? 1 : 0) : el.value;
    try { await apiFetch('/api/payroll-employees.php', { method: 'POST', body }); showToast('Employee saved'); mE.hide(); load(); }
    catch (err) { showToast(err.message, 'error'); }
}));
document.getElementById('eDelete').addEventListener('click', async () => {
    if (!await Books.confirm('Delete this employee? Employees who have been paid are made inactive instead, so their records are kept.', { ok: 'Delete', danger: true })) return;
    try { const r = await apiFetch('/api/payroll-employees.php?id=' + form.id.value, { method: 'DELETE' }); showToast(r.deactivated ? 'Employee made inactive' : 'Employee deleted'); mE.hide(); load(); }
    catch (err) { showToast(err.message, 'error'); }
});
btnNew.addEventListener('click', () => edit(0));
fQ.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(render, 150); });
fInactive.addEventListener('change', load);
load();
</script>
HTML);
