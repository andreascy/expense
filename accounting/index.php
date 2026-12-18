<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Overview', 'Your business at a glance', 'acc-overview',
    '<button class="btn btn-sm btn-primary" id="newInvoiceTop"><i class="bi bi-plus-lg"></i><span class="d-none d-sm-inline">New invoice</span></button>');
?>
<div id="setupHint" class="notice info mb-3 d-none"></div>

<div class="row g-3 mb-3">
  <div class="col-6 col-xl-3"><div class="stat-card kpi"><div class="d-flex justify-content-between"><div>
      <div class="stat-value" id="kCash">—</div><div class="stat-label">Cash & bank</div></div>
      <div class="stat-icon stat-icon-primary"><i class="bi bi-bank"></i></div></div></div></div>
  <div class="col-6 col-xl-3"><a class="text-decoration-none" href="/accounting/documents.php?kind=sales&status=unpaid"><div class="stat-card kpi"><div class="d-flex justify-content-between"><div>
      <div class="stat-value" id="kAR">—</div><div class="stat-label">Owed to you</div><div class="stat-delta" id="kARo"></div></div>
      <div class="stat-icon stat-icon-green"><i class="bi bi-arrow-down-left-circle"></i></div></div></div></a></div>
  <div class="col-6 col-xl-3"><a class="text-decoration-none" href="/accounting/documents.php?kind=purchases&status=unpaid"><div class="stat-card kpi"><div class="d-flex justify-content-between"><div>
      <div class="stat-value" id="kAP">—</div><div class="stat-label">You owe</div><div class="stat-delta" id="kAPo"></div></div>
      <div class="stat-icon stat-icon-red"><i class="bi bi-arrow-up-right-circle"></i></div></div></div></a></div>
  <div class="col-6 col-xl-3"><a class="text-decoration-none" href="/accounting/vat.php"><div class="stat-card kpi"><div class="d-flex justify-content-between"><div>
      <div class="stat-value" id="kVat">—</div><div class="stat-label" id="kVatL">VAT position</div><div class="stat-delta" id="kVatS"></div></div>
      <div class="stat-icon stat-icon-amber"><i class="bi bi-percent"></i></div></div></div></a></div>
</div>

<div class="card mb-3"><div class="card-body">
  <div class="quick-actions">
    <a href="#" class="quick-action" data-new="sales:sales_invoice"><i class="bi bi-receipt"></i>New invoice</a>
    <a href="#" class="quick-action" data-new="purchases:purchase_bill"><i class="bi bi-file-earmark-arrow-down"></i>New bill</a>
    <a href="#" class="quick-action" data-new="bank:bank_spend"><i class="bi bi-cash-stack"></i>Money out</a>
    <a href="#" class="quick-action" data-new="bank:bank_receive"><i class="bi bi-piggy-bank"></i>Money in</a>
    <a href="/payroll/runs.php" class="quick-action"><i class="bi bi-people"></i>Run payroll</a>
    <a href="/accounting/vat.php" class="quick-action"><i class="bi bi-percent"></i>VAT return</a>
    <a href="/accounting/reports.php" class="quick-action"><i class="bi bi-bar-chart-line"></i>Reports</a>
  </div>
</div></div>

<div class="row g-3 mb-3">
  <div class="col-xl-8"><div class="card h-100">
    <div class="card-header"><i class="bi bi-graph-up" style="color:var(--primary)"></i>Income and expenses — last 12 months</div>
    <div class="card-body"><div style="position:relative;height:280px"><canvas id="chartMonths" aria-label="Income and expenses by month" role="img"></canvas></div>
      <div id="chartFallback" class="muted small d-none">Chart unavailable.</div></div>
  </div></div>
  <div class="col-xl-4"><div class="card h-100">
    <div class="card-header"><i class="bi bi-trophy" style="color:var(--green)"></i>Profit this financial year<span class="ms-auto muted small fw-normal" id="fyLabel"></span></div>
    <div class="card-body" id="plBox"></div>
  </div></div>
</div>

<div class="row g-3">
  <div class="col-lg-4"><div class="card h-100">
    <div class="card-header"><i class="bi bi-bank" style="color:var(--primary)"></i>Bank accounts<a class="ms-auto small" href="/accounting/banking.php">Banking</a></div>
    <div class="card-body p-0"><table class="data-table"><tbody id="bankRows"></tbody></table></div>
  </div></div>
  <div class="col-lg-4"><div class="card h-100">
    <div class="card-header"><i class="bi bi-exclamation-circle" style="color:var(--amber)"></i>Overdue invoices<a class="ms-auto small" href="/accounting/documents.php?kind=sales&status=overdue">All</a></div>
    <div class="card-body p-0"><table class="data-table"><tbody id="overdueRows"></tbody></table></div>
  </div></div>
  <div class="col-lg-4"><div class="card h-100">
    <div class="card-header"><i class="bi bi-calendar-event" style="color:var(--red)"></i>Bills to pay<a class="ms-auto small" href="/accounting/documents.php?kind=purchases&status=unpaid">All</a></div>
    <div class="card-body p-0"><table class="data-table"><tbody id="billRows"></tbody></table></div>
  </div></div>
</div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.2/dist/chart.umd.min.js"></script>
<script>
let chart;
async function load() {
    try {
        const d = await apiFetch('/api/acc-reports.php?report=dashboard');
        document.getElementById('kCash').textContent = money(d.cash);
        document.getElementById('kAR').textContent = money(d.receivables);
        document.getElementById('kARo').innerHTML = d.receivables_overdue > 0 ? `<span style="color:var(--amber)">${money(d.receivables_overdue)} overdue</span>` : '';
        document.getElementById('kAP').textContent = money(d.payables);
        document.getElementById('kAPo').innerHTML = d.payables_overdue > 0 ? `<span style="color:var(--red)">${money(d.payables_overdue)} overdue</span>` : '';
        if (!d.vat_registered) { document.getElementById('kVat').textContent = '—'; document.getElementById('kVatL').textContent = 'Not VAT registered'; }
        else {
            document.getElementById('kVat').textContent = money(Math.abs(d.vat_position));
            document.getElementById('kVatL').textContent = d.vat_position >= 0 ? 'VAT to pay' : 'VAT to reclaim';
            document.getElementById('kVatS').innerHTML = d.last_vat_return ? `<span class="muted">Last filed to ${fmtD(d.last_vat_return.period_to)}</span>` : '<span class="muted">No return filed yet</span>';
        }
        if (+d.counts.documents === 0) {
            const h = document.getElementById('setupHint');
            h.innerHTML = '<i class="bi bi-lightbulb"></i><strong>Getting started:</strong> check your <a href="/accounting/settings.php">VAT number and invoice settings</a>, enter <a href="/accounting/journals.php?new=opening">opening balances</a>, then raise your first invoice or record a bank payment.';
            h.classList.remove('d-none');
        }
        document.getElementById('fyLabel').textContent = 'from ' + fmtD(d.fy_start);
        const p = d.pl;
        document.getElementById('plBox').innerHTML = `
            <div class="kv"><span>Revenue</span><span class="num">${fmt(p.revenue)}</span></div>
            <div class="kv"><span>Cost of sales</span><span class="num">${fmt(-p.cost_of_sales)}</span></div>
            <div class="kv"><span><strong>Gross profit</strong></span><span class="num fw-600">${fmt(p.gross_profit)}</span></div>
            <div class="kv"><span>Other income</span><span class="num">${fmt(p.other_income)}</span></div>
            <div class="kv"><span>Expenses</span><span class="num">${fmt(-p.expenses)}</span></div>
            <div class="kv"><span>Tax</span><span class="num">${fmt(-p.tax)}</span></div>
            <div class="kv" style="border-top:2px solid var(--border-light);margin-top:.3rem;padding-top:.6rem"><span class="fw-700" style="color:var(--text-1)">Net profit</span>
              <span class="num fw-700 ${p.net_profit < 0 ? 'neg' : 'pos'}" style="font-size:1.15rem">${money(p.net_profit)}</span></div>`;
        document.getElementById('bankRows').innerHTML = d.banks.length ? d.banks.map(b => `<tr class="clickable" onclick="location='/accounting/banking.php?account=${b.id}'">
            <td>${escHtml(b.name)}<span class="sub mono">${escHtml(b.code)}</span></td>${numCell(b.balance, { signed: true })}</tr>`).join('')
            : '<tr class="empty-row"><td>No bank accounts</td></tr>';
        document.getElementById('overdueRows').innerHTML = d.overdue_invoices.length ? d.overdue_invoices.map(x => `<tr class="clickable" data-doc="${x.id}">
            <td>${escHtml(x.contact_name || '')}<span class="sub">${escHtml(x.number)} · ${x.days_overdue} days overdue</span></td>${numCell(x.outstanding)}</tr>`).join('')
            : '<tr class="empty-row"><td><i class="bi bi-check2-circle me-1"></i>Nothing overdue</td></tr>';
        document.getElementById('billRows').innerHTML = d.upcoming_bills.length ? d.upcoming_bills.map(x => `<tr class="clickable" data-doc="${x.id}">
            <td>${escHtml(x.contact_name || '')}<span class="sub">${escHtml(x.number)} · ${x.days_overdue > 0 ? x.days_overdue + ' days overdue' : 'due ' + fmtD(x.due_date)}</span></td>${numCell(x.outstanding, { cls: x.days_overdue > 0 ? 'neg' : '' })}</tr>`).join('')
            : '<tr class="empty-row"><td><i class="bi bi-check2-circle me-1"></i>No unpaid bills</td></tr>';
        document.querySelectorAll('[data-doc]').forEach(tr => tr.addEventListener('click', () => DocEditor.open({ id: tr.dataset.doc })));
        drawChart(d.months);
    } catch (e) { showToast(e.message, 'error'); }
}
function drawChart(months) {
    if (!window.Chart) { document.getElementById('chartFallback').classList.remove('d-none'); return; }
    const css = getComputedStyle(document.documentElement);
    const grid = css.getPropertyValue('--border').trim(), text = css.getPropertyValue('--text-3').trim();
    const labels = months.map(m => new Date(m.month + '-01T00:00:00').toLocaleDateString('en-GB', { month: 'short', year: '2-digit' }));
    chart?.destroy();
    chart = new Chart(document.getElementById('chartMonths'), {
        type: 'bar',
        data: { labels, datasets: [
            { label: 'Income', data: months.map(m => m.income), backgroundColor: '#10b981', borderRadius: 4, maxBarThickness: 28 },
            { label: 'Expenses', data: months.map(m => m.expenses), backgroundColor: '#f43f5e', borderRadius: 4, maxBarThickness: 28 },
        ] },
        options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
            plugins: { legend: { labels: { color: text, boxWidth: 12 } }, tooltip: { callbacks: { label: c => `${c.dataset.label}: ${money(c.parsed.y)}` } } },
            scales: { x: { grid: { display: false }, ticks: { color: text } }, y: { grid: { color: grid }, ticks: { color: text, callback: v => fmt(v).replace(/\.00$/, '') } } } },
    });
}
document.querySelectorAll('[data-new]').forEach(a => a.addEventListener('click', e => {
    e.preventDefault(); const [kind, docType] = a.dataset.new.split(':'); DocEditor.open({ kind, docType });
}));
document.getElementById('newInvoiceTop').addEventListener('click', () => DocEditor.open({ kind: 'sales', docType: 'sales_invoice' }));
document.getElementById('themeToggle')?.addEventListener('click', () => setTimeout(load, 50));
DocEditor.onChange = load;
load();
</script>
HTML);
