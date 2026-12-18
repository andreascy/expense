<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Payroll run', '', 'pr-runs', '<a class="btn btn-sm btn-outline-secondary" href="/payroll/runs.php"><i class="bi bi-arrow-left"></i>All runs</a>');
?>
<div id="head" class="mb-3"></div>
<div id="warn"></div>
<div class="summary-row" id="sum"></div>
<div class="card mb-3">
  <div class="card-header"><i class="bi bi-table" style="color:var(--primary)"></i>Employees<span class="ms-auto small muted fw-normal" id="editHint"></span></div>
  <div class="table-wrap"><table class="data-table" id="tbl" style="min-width:1200px">
    <thead><tr><th>Employee</th><th class="num">Basic</th><th class="num">Allowance</th><th class="num">Overtime</th><th class="num">Bonus</th><th class="num">Other taxable</th>
      <th class="num">Expenses repaid</th><th class="num">Other deduct.</th><th class="num">Gross</th><th class="num">SI</th><th class="num">GESY</th><th class="num">Prov. fund</th><th class="num">Income tax</th><th class="num">Net pay</th><th></th></tr></thead>
    <tbody id="rows"></tbody><tfoot id="foot"></tfoot>
  </table></div>
</div>
<div class="row g-3">
  <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-building" style="color:var(--amber)"></i>Employer contributions</div><div class="card-body" id="er"></div></div></div>
  <div class="col-lg-6"><div class="card h-100"><div class="card-header"><i class="bi bi-journal-text" style="color:var(--cyan)"></i>Amounts payable</div><div class="card-body" id="pay"></div></div></div>
</div>

<div class="modal fade" id="mCalc" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="cTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body" id="cBody"></div>
  <div class="modal-footer"><a class="btn btn-outline-primary me-auto" id="cSlip" target="_blank"><i class="bi bi-file-earmark-person"></i>Payslip</a>
    <button class="btn btn-outline-danger d-none" id="cRemove"><i class="bi bi-person-dash"></i>Remove from run</button><button class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<div class="modal fade" id="mPay" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Record salary payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><div class="kv"><span>Net salaries</span><span class="fw-700" id="pAmt"></span></div></div>
    <div class="col-6"><label class="form-label">Payment date</label><input type="date" class="form-control" id="pDate"></div>
    <div class="col-6"><label class="form-label">From account</label><select class="form-select" id="pBank"></select></div>
    <div class="col-12 small muted">Use <em>Bank file</em> to download the list of IBANs and amounts for your bank's bulk payment upload.</div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success" id="pSave"><i class="bi bi-cash-coin"></i>Record payment</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const RUN_ID = Number(new URLSearchParams(location.search).get('id'));
const INPUTS = ['basic', 'allowance', 'overtime', 'bonus', 'other_taxable', 'reimbursement', 'other_deduction'];
let D;
const el = id => document.getElementById(id);
const monthName = p => new Date(p + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });

async function load() {
    try { D = await apiFetch('/api/payroll-runs.php?id=' + RUN_ID); render(); }
    catch (e) { el('head').innerHTML = `<div class="notice"><i class="bi bi-exclamation-triangle"></i>${escHtml(e.message)}</div>`; }
}
async function act(action, extra = {}, btn) {
    const go = async () => {
        try { const r = await apiFetch('/api/payroll-runs.php', { method: 'POST', body: { action, id: RUN_ID, ...extra } }); if (r.run) { D = r; render(); } return r; }
        catch (e) { showToast(e.message, 'error'); throw e; }
    };
    return btn ? withBusy(btn, go) : go();
}
function render() {
    const r = D.run, t = D.totals, draft = r.status === 'draft';
    document.querySelector('.topbar-title h1').textContent = (r.run_type === 'thirteenth' ? '13th salary ' : 'Payroll ') + monthName(r.period);
    el('head').innerHTML = `<div class="card"><div class="card-body d-flex flex-wrap gap-3 align-items-center">
        <div>${statusPill(r.status)}<div class="small muted mt-1">Pay date ${fmtD(r.pay_date)} · accrued ${fmtD(D.period_end)} · rates ${D.params_year}</div></div>
        <div class="small">${D.journals.journal_id ? `Journal <a href="#" class="mono jv" data-id="${r.journal_id}">${escHtml(D.journals.journal_id)}</a>` : ''}
          ${D.journals.payment_journal_id ? ` · Payment <a href="#" class="mono jv" data-id="${r.payment_journal_id}">${escHtml(D.journals.payment_journal_id)}</a>` : ''}</div>
        <div class="ms-auto d-flex flex-wrap gap-2">
          ${draft ? `<button class="btn btn-sm btn-outline-danger" id="aDelete"><i class="bi bi-trash"></i>Delete</button>
                     <button class="btn btn-sm btn-outline-secondary" id="aRecalc"><i class="bi bi-arrow-repeat"></i>Recalculate</button>
                     <button class="btn btn-sm btn-primary" id="aApprove"><i class="bi bi-check2-circle"></i>Approve &amp; post</button>` : ''}
          ${r.status === 'approved' && D.can_reopen ? '<button class="btn btn-sm btn-outline-secondary" id="aReopen"><i class="bi bi-unlock"></i>Reopen</button>' : ''}
          ${!draft ? `<a class="btn btn-sm btn-outline-secondary" href="/api/payroll-reports.php?report=bank_csv&run_id=${r.id}"><i class="bi bi-filetype-csv"></i>Bank file</a>
                      <a class="btn btn-sm btn-outline-primary" target="_blank" href="/payroll/payslip.php?run=${r.id}"><i class="bi bi-printer"></i>Payslips</a>` : ''}
          ${r.status === 'approved' ? '<button class="btn btn-sm btn-success" id="aPay"><i class="bi bi-cash-coin"></i>Record payment</button>' : ''}
        </div></div></div>`;
    el('warn').innerHTML = (D.params_warning ? `<div class="notice mb-3"><i class="bi bi-exclamation-triangle"></i>${escHtml(D.params_warning)} <a href="/payroll/settings.php">Payroll rates</a></div>` : '')
        + (D.no_history.length ? `<div class="notice mb-3"><i class="bi bi-exclamation-triangle"></i>No earlier pay recorded this year for ${D.no_history.map(n => `<a href="/payroll/employees.php" class="fw-600">${escHtml(n.name)}</a> (${n.months} months)`).join(', ')}.
            If they were paid earlier this year outside LumenBooks, enter it under <em>Employees → Previous pay this year</em>, then click Recalculate, so income tax is worked out on the full year.</div>` : '')
        + (D.missing_employees.length ? `<div class="notice info mb-3"><i class="bi bi-person-plus"></i>Not on this run: ${D.missing_employees.map(m => `<a href="#" class="add-emp" data-id="${m.id}">${escHtml(m.name)}</a>`).join(', ')} — click to add.</div>` : '');
    el('editHint').textContent = draft ? 'Edit amounts for this month — tax and contributions recalculate automatically' : '';
    const ded = t.si_employee + t.gesy_employee + t.pf_employee + t.income_tax;
    const erc = t.si_employer + t.redundancy + t.hrda + t.holiday_fund + t.scf + t.gesy_employer + t.pf_employer;
    el('sum').innerHTML = [['Gross pay', t.gross], ['Employee deductions', ded], ['Net pay', t.net_pay], ['Employer contributions', erc], ['Total cost', t.employer_cost]]
        .map(([l, v]) => `<div class="summary-tile"><div class="t-label">${l}</div><div class="t-value">${fmt(v)}</div></div>`).join('');
    el('rows').innerHTML = D.lines.map(l => `<tr data-emp="${l.employee_id}">
        <td><a href="#" class="calc fw-600" data-emp="${l.employee_id}">${escHtml(l.first_name + ' ' + l.last_name)}</a><span class="sub">${escHtml(l.code)}${l.position ? ' · ' + escHtml(l.position) : ''}</span></td>
        ${INPUTS.map(k => draft ? `<td><input type="number" step="0.01" min="0" class="form-control form-control-sm num in" data-k="${k}" value="${Number(l[k]) || ''}" placeholder="0" style="min-width:86px"></td>` : numCell(l[k], { blankZero: true })).join('')}
        <td class="num fw-600 c-gross">${fmt(l.gross)}</td><td class="num c-si">${fmt(l.si_employee)}</td><td class="num c-gesy">${fmt(l.gesy_employee)}</td>
        <td class="num c-pf">${fmt(l.pf_employee)}</td><td class="num c-tax">${fmt(l.income_tax)}</td><td class="num fw-700 c-net">${fmt(l.net_pay)}</td>
        <td class="actions"><a class="icon-btn" title="Payslip" target="_blank" href="/payroll/payslip.php?run=${r.id}&employee=${l.employee_id}"><i class="bi bi-file-earmark-person"></i></a></td></tr>`).join('')
        || '<tr class="empty-row"><td colspan="15">No employees on this run.</td></tr>';
    el('foot').innerHTML = `<tr><td>${t.employees} employees</td>${INPUTS.map(k => numCell(D.lines.reduce((s, l) => s + Number(l[k]), 0))).join('')}
        ${numCell(t.gross)}${numCell(t.si_employee)}${numCell(t.gesy_employee)}${numCell(t.pf_employee)}${numCell(t.income_tax)}${numCell(t.net_pay)}<td></td></tr>`;
    const kv = (a, b, strong) => `<div class="kv"><span>${a}</span><span class="num${strong ? ' fw-700' : ''}">${fmt(b)}</span></div>`;
    el('er').innerHTML = kv('Social Insurance (employer)', t.si_employer) + kv('Redundancy Fund', t.redundancy) + kv('Human Resource Development levy', t.hrda)
        + (t.holiday_fund ? kv('Central Holiday Fund', t.holiday_fund) : '') + kv('Social Cohesion Fund', t.scf) + kv('GESY (employer)', t.gesy_employer)
        + (t.pf_employer ? kv('Provident fund (employer)', t.pf_employer) : '') + kv('Total employer contributions', erc, true);
    const si = t.si_employee + t.si_employer + t.redundancy + t.hrda + t.holiday_fund + t.scf;
    el('pay').innerHTML = kv('Employees — net salaries', t.net_pay) + kv('Social Insurance Services — SI and funds', si) + kv('Social Insurance Services — GESY', t.gesy_employee + t.gesy_employer)
        + kv('Tax Department — PAYE', t.income_tax) + ((t.pf_employee + t.pf_employer) ? kv('Provident fund', t.pf_employee + t.pf_employer) : '')
        + (t.other_deduction ? kv('Other deductions', t.other_deduction) : '')
        + '<div class="small muted mt-2">SI, GESY and PAYE are due by the end of the month after the pay period.</div>';
    bind();
}
function bind() {
    document.querySelectorAll('.jv').forEach(a => a.addEventListener('click', e => { e.preventDefault(); JournalView.open(a.dataset.id); }));
    document.querySelectorAll('.add-emp').forEach(a => a.addEventListener('click', e => { e.preventDefault(); act('add_employee', { employee_id: a.dataset.id }); }));
    document.querySelectorAll('.calc').forEach(a => a.addEventListener('click', e => { e.preventDefault(); showCalc(Number(a.dataset.emp)); }));
    document.querySelectorAll('#rows input.in').forEach(inp => inp.addEventListener('change', async () => {
        const tr = inp.closest('tr'), emp = Number(tr.dataset.emp);
        const inputs = {}; tr.querySelectorAll('input.in').forEach(i => inputs[i.dataset.k] = i.value === '' ? 0 : i.value);
        tr.style.opacity = .6;
        try {
            const r = await apiFetch('/api/payroll-runs.php', { method: 'POST', body: { action: 'update_line', id: RUN_ID, employee_id: emp, inputs } });
            const focused = document.activeElement, fEmp = focused?.closest?.('tr')?.dataset.emp, fKey = focused?.dataset?.k;
            D = r; render();
            if (fEmp && fKey) document.querySelector(`#rows tr[data-emp="${fEmp}"] input[data-k="${fKey}"]`)?.focus();
        } catch (e) { showToast(e.message, 'error'); tr.style.opacity = 1; }
    }));
    el('aRecalc')?.addEventListener('click', e => act('recalculate', {}, e.currentTarget).then(() => showToast('Recalculated')));
    el('aApprove')?.addEventListener('click', async e => {
        if (!await Books.confirm(`Approve payroll for ${monthName(D.run.period)}? The payroll journal will be posted on ${fmtD(D.period_end)}. You can reopen it later only if it is the latest run and not yet paid.`, { ok: 'Approve' })) return;
        act('approve', {}, e.currentTarget).then(() => showToast('Payroll approved and posted'));
    });
    el('aReopen')?.addEventListener('click', async e => {
        if (!await Books.confirm('Reopen this run? The payroll journal will be reversed so you can make changes.', { ok: 'Reopen' })) return;
        act('reopen', {}, e.currentTarget).then(() => showToast('Run reopened'));
    });
    el('aDelete')?.addEventListener('click', async e => {
        if (!await Books.confirm('Delete this draft payroll run?', { ok: 'Delete', danger: true })) return;
        try { await apiFetch('/api/payroll-runs.php', { method: 'POST', body: { action: 'delete', id: RUN_ID } }); location = '/payroll/runs.php'; } catch (err) { showToast(err.message, 'error'); }
    });
    el('aPay')?.addEventListener('click', async () => {
        el('pAmt').textContent = money(D.totals.net_pay); el('pDate').value = D.run.pay_date; el('pBank').innerHTML = Books.bankOptions(await Books.banks());
        bootstrap.Modal.getOrCreateInstance(el('mPay')).show();
    });
}
el('pSave').addEventListener('click', e => act('pay', { bank_account_id: el('pBank').value, date: el('pDate').value }, e.currentTarget)
    .then(() => { bootstrap.Modal.getInstance(el('mPay')).hide(); showToast('Salary payment recorded'); }).catch(() => {}));
function showCalc(emp) {
    const l = D.lines.find(x => Number(x.employee_id) === emp); if (!l) return;
    const c = l.calc || {};
    const kv = (a, b, cls = '') => `<div class="kv"><span>${a}</span><span class="num ${cls}">${b}</span></div>`;
    el('cTitle').textContent = `${l.first_name} ${l.last_name} — ${monthName(D.run.period)}`;
    el('cBody').innerHTML = `<div class="row g-4">
      <div class="col-md-6"><div class="section-title mt-0">This month</div>
        ${kv('Gross pay', fmt(l.gross), 'fw-700')}
        ${kv(`Social Insurance ${c.si_ceiling_applied ? '<span class="status-pill status-overdue ms-1">ceiling</span>' : ''}`, fmt(l.si_employee))}
        ${kv('Insurable earnings', fmt(l.si_insurable))}${kv('GESY', fmt(l.gesy_employee))}${kv('Provident fund', fmt(l.pf_employee))}
        ${kv('Income tax (PAYE)', fmt(l.income_tax))}${kv('Other deductions', fmt(l.other_deduction))}${kv('Expenses repaid', fmt(l.reimbursement))}
        ${kv('Net pay', fmt(l.net_pay), 'fw-700')}
        <div class="section-title">Employer</div>
        ${kv('SI employer', fmt(l.si_employer))}${kv('Redundancy + HRDA', fmt(+l.redundancy + +l.hrda))}${kv('Social Cohesion Fund', fmt(l.scf))}
        ${kv('GESY employer', fmt(l.gesy_employer))}${+l.holiday_fund ? kv('Holiday Fund', fmt(l.holiday_fund)) : ''}${+l.pf_employer ? kv('Provident fund', fmt(l.pf_employer)) : ''}
        ${kv('Total cost', fmt(l.employer_cost), 'fw-700')}</div>
      <div class="col-md-6"><div class="section-title mt-0">How the income tax was worked out</div>
        ${kv('Paid earlier this year', fmt(c.ytd_gross))}${kv('Remaining months at current salary', c.future_months ?? '—')}
        ${c.thirteenth_pending ? kv('13th salary still to come', fmt(c.thirteenth_pending)) : ''}
        ${kv('Projected income for the year', fmt(c.projected_annual_income), 'fw-600')}
        ${c.exemption ? kv('First-employment exemption', '−' + fmt(c.exemption)) : ''}
        ${kv('Contributions deduction (max 1/5)', (c.contribution_deduction > 0 ? '−' : '') + fmt(c.contribution_deduction))}
        ${c.other_deductions ? kv('Other deductions', '−' + fmt(c.other_deductions)) : ''}
        ${c.child_deduction ? kv('Child deduction (T.D.59)', '−' + fmt(c.child_deduction)) : ''}
        ${c.housing_deduction ? kv('Housing loan interest / rent (T.D.59)', '−' + fmt(c.housing_deduction)) : ''}
        ${c.green_deduction ? kv('Green upgrades (T.D.59)', '−' + fmt(c.green_deduction)) : ''}
        ${kv('Projected taxable income', fmt(c.taxable_annual), 'fw-600')}
        ${kv('Projected tax for the year', fmt(c.annual_tax))}${kv('Effective rate', (c.effective_rate ?? 0) + '%')}
        ${kv('Tax due up to this month', fmt(c.tax_due_to_date))}${kv('Withheld earlier this year', (c.ytd_tax > 0 ? '−' : '') + fmt(c.ytd_tax))}
        ${kv('Tax this month', fmt(l.income_tax), 'fw-700')}
        <p class="small muted mt-2 mb-0">Tax is spread across the year using the projected annual income, so raises, bonuses and the 13th salary even out by December.</p></div></div>`;
    el('cSlip').href = `/payroll/payslip.php?run=${RUN_ID}&employee=${emp}`;
    const rm = el('cRemove'); rm.classList.toggle('d-none', D.run.status !== 'draft');
    rm.onclick = async () => { if (!await Books.confirm(`Remove ${l.first_name} ${l.last_name} from this run?`, { ok: 'Remove', danger: true })) return;
        bootstrap.Modal.getInstance(el('mCalc')).hide(); act('remove_employee', { employee_id: emp }); };
    bootstrap.Modal.getOrCreateInstance(el('mCalc')).show();
}
JournalView.onChange = load;
load();
</script>
HTML);
