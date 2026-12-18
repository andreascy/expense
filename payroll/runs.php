<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Payroll runs', 'Monthly payroll and 13th salary', 'pr-runs',
    '<button class="btn btn-sm btn-outline-primary" id="btn13"><i class="bi bi-gift"></i><span class="d-none d-md-inline">13th salary</span></button>'
  . '<button class="btn btn-sm btn-primary" id="btnNew"><i class="bi bi-play-circle"></i>New payroll run</button>');
?>
<div id="warn"></div>
<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Period</th><th>Type</th><th>Pay date</th><th class="num">Employees</th><th class="num">Gross</th><th class="num">Net pay</th><th class="num">Employer cost</th><th>Status</th></tr></thead>
  <tbody id="rows"></tbody>
</table></div></div>
<div class="card mt-3"><div class="card-body small muted">
  <strong style="color:var(--text-1)">How payroll works:</strong> create a run for the month, adjust overtime, bonuses or deductions, then <em>Approve</em>.
  Approving posts the payroll journal (salaries expense, employer contributions and the amounts owed to employees, Social Insurance Services and the Tax Department).
  Record the salary payment from the run, and the monthly SI/GESY and PAYE payments from <a href="/payroll/reports.php">Payroll reports</a> — both are due by the end of the following month.
</div></div>

<div class="modal fade" id="mNew" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="nTitle">New payroll run</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-6"><label class="form-label">Pay period</label><input type="month" class="form-control" id="nPeriod"></div>
    <div class="col-6"><label class="form-label">Pay date</label><input type="date" class="form-control" id="nPay"></div>
    <div class="col-12 small muted" id="nHelp"></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="nCreate"><i class="bi bi-play-circle"></i>Create run</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
let info, runType = 'regular';
const mN = new bootstrap.Modal(document.getElementById('mNew'));
async function load() {
    try {
        info = await apiFetch('/api/payroll-runs.php');
        document.getElementById('warn').innerHTML =
            (info.active_employees === 0 ? '<div class="notice mb-3"><i class="bi bi-person-plus"></i>Add your employees first: <a href="/payroll/employees.php">Employees</a>.</div>' : '')
          + (info.params_warning ? `<div class="notice mb-3"><i class="bi bi-exclamation-triangle"></i>${escHtml(info.params_warning)} <a href="/payroll/settings.php">Review payroll rates</a>.</div>` : '');
        document.getElementById('rows').innerHTML = info.runs.length ? info.runs.map(r => `<tr class="clickable" onclick="location='/payroll/run.php?id=${r.id}'">
            <td class="fw-600">${escHtml(new Date(r.period + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }))}</td>
            <td>${r.run_type === 'thirteenth' ? '<span class="status-pill status-overdue"><i class="bi bi-gift"></i>13th salary</span>' : 'Monthly'}</td>
            <td>${fmtD(r.pay_date)}</td><td class="num">${r.employees}</td>${numCell(r.gross)}${numCell(r.net_pay)}${numCell(r.employer_cost)}<td>${statusPill(r.status)}</td></tr>`).join('')
            : '<tr class="empty-row"><td colspan="8">No payroll runs yet.</td></tr>';
    } catch (e) { showToast(e.message, 'error'); }
}
function openNew(type) {
    runType = type;
    const period = type === 'thirteenth' ? LBX.today.slice(0, 4) + '-12' : info.next_period;
    document.getElementById('nTitle').textContent = type === 'thirteenth' ? '13th salary run' : 'New payroll run';
    nPeriod.value = period; nPay.value = monthEnd(period + '-01');
    if (type === 'thirteenth') nPay.value = LBX.today.slice(0, 4) + '-12-20';
    document.getElementById('nHelp').textContent = type === 'thirteenth'
        ? 'The 13th salary equals one month\'s basic salary, pro-rated for the months worked in the year. It is usually paid in December.'
        : 'All active employees employed in this month are included, with pay pro-rated for joiners and leavers.';
    mN.show();
}
nPeriod.addEventListener('change', () => { if (runType === 'regular' && nPeriod.value) nPay.value = monthEnd(nPeriod.value + '-01'); });
document.getElementById('nCreate').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try { const r = await apiFetch('/api/payroll-runs.php', { method: 'POST', body: { action: 'create', period: nPeriod.value, run_type: runType, pay_date: nPay.value } }); location = '/payroll/run.php?id=' + r.id; }
    catch (err) { showToast(err.message, 'error'); }
}));
btnNew.addEventListener('click', () => openNew('regular'));
btn13.addEventListener('click', () => openNew('thirteenth'));
load();
</script>
HTML);
