<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Banking', 'Bank and cash accounts', 'acc-banking',
    '<button class="btn btn-sm btn-outline-primary" id="btnTransfer"><i class="bi bi-arrow-left-right"></i><span class="d-none d-md-inline">Transfer</span></button>'
  . '<button class="btn btn-sm btn-outline-primary" data-new="bank_receive"><i class="bi bi-box-arrow-in-down"></i><span class="d-none d-md-inline">Money in</span></button>'
  . '<button class="btn btn-sm btn-primary" data-new="bank_spend"><i class="bi bi-box-arrow-up"></i><span class="d-none d-sm-inline">Money out</span></button>');
?>
<div class="row g-3">
  <div class="col-xl-3 col-lg-4">
    <div class="d-flex flex-column gap-2" id="bankList"></div>
    <?php if (is_admin()): ?>
    <button class="btn btn-sm btn-outline-secondary w-100 mt-2" id="btnAddBank"><i class="bi bi-plus-lg"></i>Add bank or cash account</button>
    <?php endif; ?>
  </div>
  <div class="col-xl-9 col-lg-8">
    <div class="card">
      <div class="card-header flex-wrap">
        <span id="regTitle"><i class="bi bi-list-columns-reverse" style="color:var(--primary)"></i>Transactions</span>
        <div class="ms-auto d-flex gap-2 flex-wrap">
          <input type="date" class="form-control form-control-sm" id="rFrom" style="width:auto" aria-label="From">
          <input type="date" class="form-control form-control-sm" id="rTo" style="width:auto" aria-label="To">
          <a class="btn btn-sm btn-outline-secondary" id="rCsv" title="Download CSV"><i class="bi bi-filetype-csv"></i></a>
        </div>
      </div>
      <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Date</th><th>Description</th><th class="num">Money in</th><th class="num">Money out</th><th class="num">Balance</th></tr></thead>
        <tbody id="regRows"></tbody><tfoot id="regFoot"></tfoot>
      </table></div>
    </div>
  </div>
</div>

<div class="modal fade" id="mTransfer" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Transfer between accounts</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><label class="form-label">From</label><select class="form-select" id="tFrom"></select></div>
    <div class="col-12"><label class="form-label">To</label><select class="form-select" id="tTo"></select></div>
    <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" id="tDate"></div>
    <div class="col-6"><label class="form-label">Amount</label><input type="number" step="0.01" min="0" class="form-control num" id="tAmt"></div>
    <div class="col-12"><label class="form-label">Reference</label><input class="form-control" id="tRef" maxlength="120"></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="tSave"><i class="bi bi-arrow-left-right"></i>Transfer</button></div>
</div></div></div>

<div class="modal fade" id="mBank" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">New bank or cash account</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-4"><label class="form-label">Code</label><input class="form-control" id="bCode" placeholder="1020"></div>
    <div class="col-8"><label class="form-label">Name</label><input class="form-control" id="bName" placeholder="Bank of Cyprus – EUR"></div>
    <div class="col-12"><label class="form-label">IBAN <span class="muted">(optional)</span></label><input class="form-control" id="bIban" placeholder="CY00 0000 0000 0000 0000 0000 0000"></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="bSave">Create account</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const params = new URLSearchParams(location.search);
let banks = [], current = Number(params.get('account')) || 0;
const rFrom = document.getElementById('rFrom'), rTo = document.getElementById('rTo');
rFrom.value = LBX.today.slice(0, 4) + '-01-01'; rTo.value = LBX.today;

async function loadBanks() {
    banks = await Books.banks(true);
    if (!banks.find(b => b.id === current)) current = banks[0]?.id || 0;
    document.getElementById('bankList').innerHTML = banks.filter(b => b.active || b.id === current).map(b => `
        <div class="summary-tile${b.id === current ? ' active' : ''}" data-filter="${b.id}" style="cursor:pointer">
          <div class="t-label">${escHtml(b.code)}</div>
          <div class="fw-600" style="color:var(--text-1)">${escHtml(b.name)}</div>
          <div class="t-value ${b.balance < 0 ? 'neg' : ''}">${money(b.balance)}</div>
          ${b.iban ? `<div class="t-sub mono">${escHtml(b.iban)}</div>` : ''}
        </div>`).join('') || '<div class="notice">No bank accounts. Add one in the chart of accounts.</div>';
    document.querySelectorAll('#bankList .summary-tile').forEach(t => t.addEventListener('click', () => { current = Number(t.dataset.filter); loadBanks(); }));
    loadRegister();
}

async function loadRegister() {
    if (!current) return;
    const b = banks.find(x => x.id === current);
    document.getElementById('regTitle').innerHTML = `<i class="bi bi-list-columns-reverse me-2" style="color:var(--primary)"></i>${escHtml(b?.name || 'Transactions')}`;
    const q = qs({ report: 'general_ledger', account_id: current, from: rFrom.value, to: rTo.value });
    document.getElementById('rCsv').href = '/api/acc-reports.php?' + q + '&format=csv';
    try {
        const d = await apiFetch('/api/acc-reports.php?' + q);
        const rows = d.rows.slice().reverse();
        document.getElementById('regRows').innerHTML = rows.length ? rows.map(r => `<tr class="clickable" data-j="${r.journal_id}" data-src="${escHtml(r.source_type || '')}" data-sid="${r.source_id || ''}">
            <td>${fmtD(r.date)}<span class="sub mono">${escHtml(r.number)}</span></td>
            <td>${escHtml(r.description || r.memo || '')}${r.contact_name ? `<span class="sub">${escHtml(r.contact_name)}</span>` : ''}</td>
            ${numCell(r.debit, { blankZero: true, cls: 'pos' })}${numCell(r.credit, { blankZero: true })}${numCell(r.balance, { signed: true })}</tr>`).join('')
            : '<tr class="empty-row"><td colspan="5">No transactions in this period.</td></tr>';
        document.getElementById('regFoot').innerHTML = `<tr><td colspan="2">Period totals<span class="sub fw-normal">Opening balance ${fmt(d.opening)} on ${fmtD(rFrom.value)}</span></td>${numCell(d.total_debit)}${numCell(d.total_credit)}${numCell(d.closing, { signed: true })}</tr>`;
        document.querySelectorAll('#regRows tr[data-j]').forEach(tr => tr.addEventListener('click', () => {
            if (tr.dataset.src === 'document' && tr.dataset.sid) DocEditor.open({ id: tr.dataset.sid }); else JournalView.open(tr.dataset.j);
        }));
    } catch (e) { showToast(e.message, 'error'); }
}
[rFrom, rTo].forEach(el => el.addEventListener('change', loadRegister));
document.querySelectorAll('[data-new]').forEach(b => b.addEventListener('click', () => DocEditor.open({ kind: 'bank', docType: b.dataset.new, bankId: current })));

const mT = new bootstrap.Modal(document.getElementById('mTransfer'));
document.getElementById('btnTransfer').addEventListener('click', () => {
    const opts = Books.bankOptions(banks, current);
    document.getElementById('tFrom').innerHTML = opts;
    document.getElementById('tTo').innerHTML = Books.bankOptions(banks, banks.find(b => b.id !== current)?.id);
    document.getElementById('tDate').value = LBX.today; document.getElementById('tAmt').value = ''; document.getElementById('tRef').value = '';
    mT.show();
});
document.getElementById('tSave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try {
        await apiFetch('/api/acc-journals.php', { method: 'POST', body: { action: 'transfer', from_id: tFrom.value, to_id: tTo.value, date: tDate.value, amount: tAmt.value, reference: tRef.value } });
        mT.hide(); showToast('Transfer recorded'); loadBanks();
    } catch (err) { showToast(err.message, 'error'); }
}));

const mB = document.getElementById('mBank') && new bootstrap.Modal(document.getElementById('mBank'));
document.getElementById('btnAddBank')?.addEventListener('click', () => mB.show());
document.getElementById('bSave')?.addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try {
        const r = await apiFetch('/api/acc-accounts.php', { method: 'POST', body: { code: bCode.value, name: bName.value, iban: bIban.value, type: 'asset', subtype: 'bank', is_bank: 1 } });
        mB.hide(); showToast('Account created'); current = r.id; Books._c.accounts = null; loadBanks();
    } catch (err) { showToast(err.message, 'error'); }
}));
DocEditor.onChange = loadBanks;
JournalView.onChange = loadBanks;
loadBanks();
</script>
HTML);
