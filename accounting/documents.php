<?php
require_once __DIR__ . '/../includes/page.php';
$kind = ($_GET['kind'] ?? 'sales') === 'purchases' ? 'purchases' : 'sales';
$isSales = $kind === 'sales';
$first = $isSales ? 'sales_invoice' : 'purchase_bill';
$second = $isSales ? 'sales_credit' : 'purchase_credit';
page_open($isSales ? 'Sales' : 'Purchases', $isSales ? 'Invoices and credit notes' : 'Supplier bills and credits', $isSales ? 'acc-sales' : 'acc-purchases',
    '<button class="btn btn-sm btn-outline-primary d-none d-md-inline-flex" data-new="' . $second . '"><i class="bi bi-arrow-return-left"></i>' . ($isSales ? 'Credit note' : 'Supplier credit') . '</button>'
  . '<button class="btn btn-sm btn-primary" data-new="' . $first . '"><i class="bi bi-plus-lg"></i>' . ($isSales ? 'New invoice' : 'New bill') . '</button>');
?>
<div class="summary-row">
  <div class="summary-tile" data-filter="draft"><div class="t-label">Drafts</div><div class="t-value" id="sDraft">—</div><div class="t-sub">Not yet approved</div></div>
  <div class="summary-tile" data-filter="unpaid"><div class="t-label">Awaiting payment</div><div class="t-value" id="sUnpaid">—</div><div class="t-sub"><?= $isSales ? 'Owed by customers' : 'Owed to suppliers' ?></div></div>
  <div class="summary-tile" data-filter="overdue"><div class="t-label">Overdue</div><div class="t-value" id="sOverdue" style="color:var(--amber)">—</div><div class="t-sub">Past the due date</div></div>
  <div class="summary-tile" data-filter="paid"><div class="t-label"><?= $isSales ? 'Received' : 'Paid' ?></div><div class="t-value" id="sPaid">—</div><div class="t-sub">In the selected period</div></div>
</div>

<div class="filter-bar">
  <input type="search" class="form-control search" id="fQ" placeholder="Search number, <?= $isSales ? 'customer' : 'supplier' ?>, reference…">
  <select class="form-select" id="fStatus" aria-label="Status">
    <option value="">All statuses</option><option value="draft">Draft</option><option value="unpaid">Awaiting payment</option>
    <option value="overdue">Overdue</option><option value="paid">Paid</option><option value="void">Void</option>
  </select>
  <input type="date" class="form-control" id="fFrom" aria-label="From date">
  <input type="date" class="form-control" id="fTo" aria-label="To date">
  <button class="btn btn-sm btn-outline-secondary" id="fClear"><i class="bi bi-x-lg"></i>Clear</button>
</div>

<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Number</th><th><?= $isSales ? 'Customer' : 'Supplier' ?></th><th>Date</th><th>Due</th><th class="num">Total</th><th class="num">Outstanding</th><th>Status</th></tr></thead>
  <tbody id="rows"><tr class="empty-row"><td colspan="7"><span class="spinner-border spinner-border-sm me-2"></span>Loading…</td></tr></tbody>
</table></div></div>
<?php
$js = json_encode(['kind' => $kind, 'isSales' => $isSales]);
page_close(['/assets/js/books.js'], <<<HTML
<script>
const PAGE = $js;
HTML . <<<'HTML'
const params = new URLSearchParams(location.search);
const f = { q: document.getElementById('fQ'), status: document.getElementById('fStatus'), from: document.getElementById('fFrom'), to: document.getElementById('fTo') };
f.status.value = params.get('status') || '';
let timer;
async function load() {
    const q = qs({ kind: PAGE.kind, q: f.q.value.trim(), status: f.status.value, from: f.from.value, to: f.to.value, contact_id: params.get('contact_id') || '' });
    document.querySelectorAll('.summary-tile').forEach(t => t.classList.toggle('active', t.dataset.filter === f.status.value));
    try {
        const d = await apiFetch('/api/acc-documents.php?' + q);
        const s = d.summary;
        document.getElementById('sDraft').textContent = fmt(s.draft);
        document.getElementById('sUnpaid').textContent = fmt(s.unpaid);
        document.getElementById('sOverdue').textContent = fmt(s.overdue);
        document.getElementById('sPaid').textContent = fmt(s.paid);
        const tb = document.getElementById('rows');
        if (!d.documents.length) {
            tb.innerHTML = `<tr class="empty-row"><td colspan="7"><i class="bi bi-inbox" style="font-size:1.6rem;display:block;opacity:.4"></i>
              ${f.q.value || f.status.value || f.from.value || f.to.value ? 'No documents match these filters.' : (PAGE.isSales ? 'No invoices yet. Create your first invoice.' : 'No bills yet. Record a supplier bill.')}</td></tr>`;
            return;
        }
        tb.innerHTML = d.documents.map(x => {
            const sign = (x.doc_type.endsWith('credit')) ? -1 : 1;
            return `<tr class="clickable" data-id="${x.id}">
              <td><span class="fw-600">${escHtml(x.number || 'Draft')}</span><span class="sub">${escHtml(x.label)}${x.reference ? ' · ' + escHtml(x.reference) : ''}</span></td>
              <td>${escHtml(x.contact_name || '—')}</td>
              <td>${fmtD(x.issue_date)}</td><td>${x.status === 'draft' ? '' : fmtD(x.due_date)}</td>
              ${numCell(sign * x.total, { signed: true })}
              ${x.status === 'posted' ? numCell(sign * x.outstanding, { signed: true }) : '<td class="num muted">—</td>'}
              <td>${statusPill(x.status, x.overdue)}</td></tr>`;
        }).join('');
        tb.querySelectorAll('tr[data-id]').forEach(tr => tr.addEventListener('click', () => DocEditor.open({ id: tr.dataset.id })));
    } catch (e) { showToast(e.message, 'error'); }
}
f.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
[f.status, f.from, f.to].forEach(el => el.addEventListener('change', load));
document.getElementById('fClear').addEventListener('click', () => { f.q.value = f.status.value = f.from.value = f.to.value = ''; load(); });
document.querySelectorAll('.summary-tile[data-filter]').forEach(t => t.addEventListener('click', () => { f.status.value = f.status.value === t.dataset.filter ? '' : t.dataset.filter; load(); }));
document.querySelectorAll('[data-new]').forEach(b => b.addEventListener('click', () => DocEditor.open({ kind: PAGE.kind, docType: b.dataset.new })));
DocEditor.onChange = load;
JournalView.onChange = load;
load();
if (params.get('open')) DocEditor.open({ id: params.get('open') });
if (params.get('new')) DocEditor.open({ kind: PAGE.kind, docType: params.get('new') });
</script>
HTML);
