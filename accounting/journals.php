<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Journals', 'Every posting in the ledger', 'acc-journals',
    '<button class="btn btn-sm btn-outline-primary" id="btnOpening"><i class="bi bi-flag"></i><span class="d-none d-md-inline">Opening balances</span></button>'
  . '<button class="btn btn-sm btn-primary" id="btnNew"><i class="bi bi-plus-lg"></i>Manual journal</button>');
?>
<div class="filter-bar">
  <input type="search" class="form-control search" id="fQ" placeholder="Search number, memo, reference…">
  <select class="form-select" id="fType" aria-label="Type">
    <option value="">All types</option><option value="sales">Sales</option><option value="purchase">Purchases</option><option value="bank">Bank</option>
    <option value="payment">Payments</option><option value="transfer">Transfers</option><option value="payroll">Payroll</option><option value="vat">VAT</option>
    <option value="manual">Manual</option><option value="opening">Opening</option><option value="reversal">Reversals</option>
  </select>
  <input type="date" class="form-control" id="fFrom" aria-label="From"><input type="date" class="form-control" id="fTo" aria-label="To">
</div>
<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Journal</th><th>Date</th><th>Type</th><th>Memo</th><th class="num">Amount</th><th>Status</th></tr></thead>
  <tbody id="rows"></tbody>
</table></div></div>

<div class="modal fade" id="mJ" tabindex="-1" data-bs-backdrop="static"><div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="jTitle">Manual journal</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <div id="openingHelp" class="notice info mb-3 d-none"><i class="bi bi-info-circle"></i>Enter each balance from your previous books as at the day before you start using LumenBooks.
      Put the difference in <strong>3900 Opening balance equity</strong>. Enter unpaid customer invoices and supplier bills as invoices/bills dated before your start date, so the aged reports are right.</div>
    <div class="row g-3 mb-3">
      <div class="col-6 col-md-3"><label class="form-label">Date</label><input type="date" class="form-control" id="jDate"></div>
      <div class="col-6 col-md-3"><label class="form-label">Reference</label><input class="form-control" id="jRef" maxlength="120"></div>
      <div class="col-md-6"><label class="form-label">Memo</label><input class="form-control" id="jMemo" maxlength="500" placeholder="What is this journal for?"></div>
    </div>
    <div class="table-wrap"><table class="doc-lines"><thead><tr><th class="w-acc">Account</th><th>Description</th><th class="w-price num">Debit</th><th class="w-price num">Credit</th><th class="w-del"></th></tr></thead>
      <tbody id="jLines"></tbody>
      <tfoot><tr><td colspan="2" class="text-end fw-600 pt-2">Totals</td><td class="num fw-700 pt-2" id="jDr">0.00</td><td class="num fw-700 pt-2" id="jCr">0.00</td><td></td></tr></tfoot></table></div>
    <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
      <button class="btn btn-sm btn-outline-primary" id="jAdd"><i class="bi bi-plus-lg"></i>Add line</button>
      <span id="jDiff" class="ms-auto small"></span>
    </div>
  </div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="jPost"><i class="bi bi-check2-circle"></i>Post journal</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const params = new URLSearchParams(location.search);
const f = { q: fQ, type: fType, from: fFrom, to: fTo };
let timer, jType = 'manual', accounts = [];
const mJ = new bootstrap.Modal(document.getElementById('mJ'));
async function load() {
    try {
        const d = await apiFetch('/api/acc-journals.php?' + qs({ q: f.q.value.trim(), type: f.type.value, from: f.from.value, to: f.to.value }));
        const tb = document.getElementById('rows');
        tb.innerHTML = d.journals.length ? d.journals.map(j => `<tr class="clickable" data-id="${j.id}">
            <td class="mono">${escHtml(j.number)}</td><td>${fmtD(j.date)}</td><td class="text-capitalize">${escHtml(j.type)}</td>
            <td>${escHtml(j.memo || '')}${j.reference ? `<span class="sub">${escHtml(j.reference)}</span>` : ''}</td>${numCell(j.amount)}<td>${statusPill(j.status)}</td></tr>`).join('')
            : '<tr class="empty-row"><td colspan="6">No journals found.</td></tr>';
        tb.querySelectorAll('tr[data-id]').forEach(tr => tr.addEventListener('click', () => JournalView.open(tr.dataset.id)));
    } catch (e) { showToast(e.message, 'error'); }
}
function lineRow(l = {}) {
    return `<tr><td class="c-acc w-acc"><select class="form-select j-acc">${Books.accountOptions(accounts.filter(a => a.system_key !== 'AR' && a.system_key !== 'AP'), l.account_id, { blank: true })}</select></td>
        <td class="c-desc"><input class="form-control j-desc" maxlength="500" value="${escHtml(l.description || '')}"></td>
        <td class="w-price" data-label="Debit"><input type="number" step="0.01" min="0" class="form-control num j-dr" value="${l.debit || ''}"></td>
        <td class="w-price" data-label="Credit"><input type="number" step="0.01" min="0" class="form-control num j-cr" value="${l.credit || ''}"></td>
        <td class="w-del"><button type="button" class="icon-btn j-del" title="Remove"><i class="bi bi-x-lg"></i></button></td></tr>`;
}
function totals() {
    let dr = 0, cr = 0;
    document.querySelectorAll('#jLines tr').forEach(tr => { dr += Number(tr.querySelector('.j-dr').value || 0); cr += Number(tr.querySelector('.j-cr').value || 0); });
    dr = r2(dr); cr = r2(cr);
    jDr.textContent = fmt(dr); jCr.textContent = fmt(cr);
    const diff = r2(dr - cr);
    jDiff.innerHTML = Math.abs(diff) < 0.005 ? (dr > 0 ? '<span class="pos"><i class="bi bi-check-circle"></i> Balanced</span>' : '')
        : `<span class="neg"><i class="bi bi-exclamation-triangle"></i> Out of balance by ${fmt(Math.abs(diff))}</span>`;
}
function bindLines() {
    document.querySelectorAll('#jLines input').forEach(i => i.oninput = e => {
        const tr = e.target.closest('tr');
        if (e.target.classList.contains('j-dr') && e.target.value) tr.querySelector('.j-cr').value = '';
        if (e.target.classList.contains('j-cr') && e.target.value) tr.querySelector('.j-dr').value = '';
        totals();
    });
    document.querySelectorAll('#jLines .j-del').forEach(b => b.onclick = e => { if (document.querySelectorAll('#jLines tr').length > 2) e.target.closest('tr').remove(); totals(); });
}
async function openNew(type) {
    jType = type;
    accounts = await Books.accounts();
    jTitle.textContent = type === 'opening' ? 'Opening balances' : 'Manual journal';
    document.getElementById('openingHelp').classList.toggle('d-none', type !== 'opening');
    jDate.value = type === 'opening' ? LBX.today.slice(0, 4) + '-01-01' : LBX.today; jRef.value = ''; jMemo.value = type === 'opening' ? 'Opening balances' : '';
    const opening = accounts.find(a => a.system_key === 'OPENING');
    jLines.innerHTML = type === 'opening'
        ? [...accounts.filter(a => a.is_bank && a.active).map(a => ({ account_id: a.id })), { account_id: opening?.id }].map(lineRow).join('')
        : lineRow() + lineRow();
    bindLines(); totals(); mJ.show();
}
jAdd.addEventListener('click', () => { jLines.insertAdjacentHTML('beforeend', lineRow()); bindLines(); });
jPost.addEventListener('click', e => withBusy(e.currentTarget, async () => {
    const lines = [...document.querySelectorAll('#jLines tr')].map(tr => ({
        account_id: tr.querySelector('.j-acc').value, description: tr.querySelector('.j-desc').value,
        debit: tr.querySelector('.j-dr').value || 0, credit: tr.querySelector('.j-cr').value || 0,
    })).filter(l => Number(l.debit) || Number(l.credit));
    try {
        const r = await apiFetch('/api/acc-journals.php', { method: 'POST', body: { action: 'manual', type: jType, date: jDate.value, reference: jRef.value, memo: jMemo.value, lines } });
        mJ.hide(); showToast(`Journal ${r.journal.number} posted`); load();
    } catch (err) { showToast(err.message, 'error'); }
}));
btnNew.addEventListener('click', () => openNew('manual'));
btnOpening.addEventListener('click', () => openNew('opening'));
f.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
[f.type, f.from, f.to].forEach(el => el.addEventListener('change', load));
JournalView.onChange = load;
load();
if (params.get('new')) openNew(params.get('new') === 'opening' ? 'opening' : 'manual');
if (params.get('open')) JournalView.open(params.get('open'));
</script>
HTML);
