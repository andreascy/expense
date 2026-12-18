<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Contacts', 'Customers and suppliers', 'acc-contacts',
    '<button class="btn btn-sm btn-primary" id="btnNew"><i class="bi bi-plus-lg"></i>New contact</button>');
?>
<div class="filter-bar">
  <input type="search" class="form-control search" id="fQ" placeholder="Search name, VAT number, email, phone…">
  <div class="seg" id="fKind"><button data-k="" class="active">All</button><button data-k="customer">Customers</button><button data-k="supplier">Suppliers</button></div>
  <div class="form-check ms-1"><input class="form-check-input" type="checkbox" id="fInactive"><label class="form-check-label small" for="fInactive">Show archived</label></div>
</div>
<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th>Name</th><th>VAT / TIC</th><th>Contact</th><th class="num">Owes you</th><th class="num">You owe</th></tr></thead>
  <tbody id="rows"></tbody>
</table></div></div>

<div class="modal fade" id="mContact" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="cTitle">Contact</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body">
    <ul class="nav nav-tabs mb-3" id="cTabs">
      <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabDetails" type="button">Details</button></li>
      <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabStatement" type="button" id="tabStmtBtn">Statement</button></li>
      <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabDocs" type="button" id="tabDocsBtn">Documents</button></li>
    </ul>
    <div class="tab-content">
      <div class="tab-pane fade show active" id="tabDetails">
        <form id="cForm" class="row g-3" autocomplete="off">
          <input type="hidden" name="id">
          <div class="col-md-6"><label class="form-label">Name *</label><input class="form-control" name="name" required maxlength="200"></div>
          <div class="col-md-3"><label class="form-label">Type</label><select class="form-select" name="kind"><option value="customer">Customer</option><option value="supplier">Supplier</option><option value="both">Customer & supplier</option></select></div>
          <div class="col-md-3"><label class="form-label">Country</label><input class="form-control" name="country" maxlength="2" value="CY" style="text-transform:uppercase"></div>
          <div class="col-md-4"><label class="form-label">VAT number</label><input class="form-control" name="vat_number" placeholder="CY10000000X"><div class="form-text">Needed for EU (VIES) sales.</div></div>
          <div class="col-md-4"><label class="form-label">Tax ID (TIC)</label><input class="form-control" name="tic"></div>
          <div class="col-md-4"><label class="form-label">Payment terms (days)</label><input type="number" min="0" max="365" class="form-control" name="payment_terms" value="30"></div>
          <div class="col-md-6"><label class="form-label">Email</label><input type="email" class="form-control" name="email"></div>
          <div class="col-md-6"><label class="form-label">Phone</label><input class="form-control" name="phone"></div>
          <div class="col-md-6"><label class="form-label">Address</label><input class="form-control" name="address"></div>
          <div class="col-md-3"><label class="form-label">City</label><input class="form-control" name="city"></div>
          <div class="col-md-3"><label class="form-label">Postal code</label><input class="form-control" name="postal_code"></div>
          <div class="col-md-6"><label class="form-label">Default account</label><select class="form-select" name="default_account_id"></select><div class="form-text">Pre-filled on new invoice / bill lines.</div></div>
          <div class="col-md-6"><label class="form-label">Default VAT code</label><select class="form-select" name="default_tax_code"></select></div>
          <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2"></textarea></div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="active" id="cActive" checked><label class="form-check-label" for="cActive">Active</label></div></div>
        </form>
      </div>
      <div class="tab-pane fade" id="tabStatement"><div id="cBal" class="summary-row"></div>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Date</th><th>Details</th><th class="num">Amount</th><th class="num">Balance</th></tr></thead><tbody id="cStmt"></tbody></table></div></div>
      <div class="tab-pane fade" id="tabDocs"><div class="table-wrap"><table class="data-table"><thead><tr><th>Number</th><th>Date</th><th>Due</th><th class="num">Total</th><th class="num">Outstanding</th><th>Status</th></tr></thead><tbody id="cDocs"></tbody></table></div></div>
    </div>
  </div>
  <div class="modal-footer">
    <button class="btn btn-outline-danger me-auto d-none" id="cDelete"><i class="bi bi-archive"></i>Delete / archive</button>
    <button class="btn btn-outline-primary d-none" id="cInvoice"><i class="bi bi-receipt"></i>New invoice</button>
    <button class="btn btn-outline-primary d-none" id="cBill"><i class="bi bi-file-earmark-arrow-down"></i>New bill</button>
    <button class="btn btn-primary" id="cSave"><i class="bi bi-save"></i>Save</button>
  </div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
let kind = '', timer, currentId = 0;
const fQ = document.getElementById('fQ'), form = document.getElementById('cForm');
const mC = new bootstrap.Modal(document.getElementById('mContact'));
async function load() {
    try {
        const d = await apiFetch('/api/acc-contacts.php?' + qs({ kind, q: fQ.value.trim(), inactive: document.getElementById('fInactive').checked ? 1 : '' }));
        const tb = document.getElementById('rows');
        tb.innerHTML = d.contacts.length ? d.contacts.map(c => `<tr class="clickable${+c.active ? '' : ' muted'}" data-id="${c.id}">
            <td><span class="fw-600">${escHtml(c.name)}</span><span class="sub">${{ customer: 'Customer', supplier: 'Supplier', both: 'Customer & supplier' }[c.kind]}${c.country !== 'CY' ? ' · ' + escHtml(c.country) : ''}${+c.active ? '' : ' · archived'}</span></td>
            <td class="mono">${escHtml(c.vat_number || '')}${c.tic ? `<span class="sub">${escHtml(c.tic)}</span>` : ''}</td>
            <td>${escHtml(c.email || '')}${c.phone ? `<span class="sub">${escHtml(c.phone)}</span>` : ''}</td>
            ${numCell(c.receivable, { blankZero: true })}${numCell(c.payable, { blankZero: true })}</tr>`).join('')
            : '<tr class="empty-row"><td colspan="5">No contacts found. Contacts are also created automatically when you type a new name on an invoice or bill.</td></tr>';
        tb.querySelectorAll('tr[data-id]').forEach(tr => tr.addEventListener('click', () => openContact(tr.dataset.id)));
    } catch (e) { showToast(e.message, 'error'); }
}
async function fillSelects(c = {}) {
    const [accounts, codes] = await Promise.all([Books.accounts(), Books.taxCodes()]);
    form.default_account_id.innerHTML = '<option value="">— none —</option>' + Books.accountOptions(accounts, c.default_account_id, { documentLine: true, dir: c.kind === 'supplier' ? 'purchases' : 'sales' });
    form.default_tax_code.innerHTML = '<option value="">— none —</option>' + codes.filter(t => +t.active || t.code === c.default_tax_code)
        .map(t => `<option value="${escHtml(t.code)}"${t.code === c.default_tax_code ? ' selected' : ''}>${escHtml(t.code + ' · ' + t.name)}</option>`).join('');
}
async function openContact(id) {
    currentId = Number(id) || 0;
    form.reset(); form.id.value = currentId || '';
    document.getElementById('cTitle').textContent = currentId ? 'Loading…' : 'New contact';
    ['tabStmtBtn', 'tabDocsBtn'].forEach(x => document.getElementById(x).classList.toggle('d-none', !currentId));
    ['cDelete', 'cInvoice', 'cBill'].forEach(x => document.getElementById(x).classList.toggle('d-none', !currentId));
    bootstrap.Tab.getOrCreateInstance(document.querySelector('#cTabs .nav-link')).show();
    mC.show();
    if (!currentId) { await fillSelects({ kind: 'customer' }); form.payment_terms.value = 30; form.country.value = 'CY'; return; }
    try {
        const d = await apiFetch('/api/acc-contacts.php?id=' + currentId);
        const c = d.contact;
        document.getElementById('cTitle').textContent = c.name;
        await fillSelects(c);
        for (const k of ['name', 'kind', 'country', 'vat_number', 'tic', 'payment_terms', 'email', 'phone', 'address', 'city', 'postal_code', 'notes']) form[k].value = c[k] ?? '';
        form.default_account_id.value = c.default_account_id || ''; form.default_tax_code.value = c.default_tax_code || '';
        form.active.checked = !!+c.active;
        document.getElementById('cInvoice').classList.toggle('d-none', c.kind === 'supplier');
        document.getElementById('cBill').classList.toggle('d-none', c.kind === 'customer');
        const b = d.balances;
        document.getElementById('cBal').innerHTML = `
            <div class="summary-tile"><div class="t-label">Owes you</div><div class="t-value">${money(b.receivable)}</div></div>
            <div class="summary-tile"><div class="t-label">You owe</div><div class="t-value">${money(b.payable)}</div></div>
            <div class="summary-tile"><div class="t-label">Overdue</div><div class="t-value" style="color:var(--amber)">${money(b.overdue)}</div></div>`;
        document.getElementById('cStmt').innerHTML = d.statement.length ? d.statement.map(s => `<tr class="clickable" data-j="${s.journal_id}">
            <td>${fmtD(s.date)}</td><td>${escHtml(s.memo)}<span class="sub mono">${escHtml(s.number)}</span></td>${numCell(s.amount, { signed: true })}${numCell(s.balance, { signed: true })}</tr>`).join('')
            : '<tr class="empty-row"><td colspan="4">No transactions yet.</td></tr>';
        document.getElementById('cDocs').innerHTML = d.documents.length ? d.documents.map(x => `<tr class="clickable" data-doc="${x.id}">
            <td>${escHtml(x.number || 'Draft')}<span class="sub">${escHtml(DOC_LABELS[x.doc_type])}</span></td><td>${fmtD(x.issue_date)}</td><td>${fmtD(x.due_date)}</td>
            ${numCell(x.total)}${numCell(x.status === 'posted' ? x.total - x.amount_paid : 0, { blankZero: true })}<td>${statusPill(x.status, x.status === 'posted' && x.due_date < LBX.today)}</td></tr>`).join('')
            : '<tr class="empty-row"><td colspan="6">No documents yet.</td></tr>';
        document.querySelectorAll('#cStmt tr[data-j]').forEach(tr => tr.addEventListener('click', () => { mC.hide(); JournalView.open(tr.dataset.j); }));
        document.querySelectorAll('#cDocs tr[data-doc]').forEach(tr => tr.addEventListener('click', () => { mC.hide(); DocEditor.open({ id: tr.dataset.doc }); }));
    } catch (e) { showToast(e.message, 'error'); }
}
document.getElementById('cSave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    const body = Object.fromEntries(new FormData(form).entries());
    body.active = form.active.checked ? 1 : 0;
    try { const r = await apiFetch('/api/acc-contacts.php', { method: 'POST', body }); showToast('Contact saved'); currentId = r.id; mC.hide(); load(); }
    catch (err) { showToast(err.message, 'error'); }
}));
document.getElementById('cDelete').addEventListener('click', async e => {
    if (!await Books.confirm('Delete this contact? Contacts with transactions are archived instead, so history is kept.', { ok: 'Delete', danger: true })) return;
    try { const r = await apiFetch('/api/acc-contacts.php?id=' + currentId, { method: 'DELETE' }); showToast(r.deactivated ? 'Contact archived (it has transactions)' : 'Contact deleted'); mC.hide(); load(); }
    catch (err) { showToast(err.message, 'error'); }
});
const newDoc = (k, t) => { mC.hide(); DocEditor.open({ kind: k, docType: t, contact: { id: currentId, name: form.name.value,
    payment_terms: Number(form.payment_terms.value), default_account_id: Number(form.default_account_id.value) || null, default_tax_code: form.default_tax_code.value } }); };
document.getElementById('cInvoice').addEventListener('click', () => newDoc('sales', 'sales_invoice'));
document.getElementById('cBill').addEventListener('click', () => newDoc('purchases', 'purchase_bill'));
form.kind.addEventListener('change', () => fillSelects({ kind: form.kind.value, default_account_id: form.default_account_id.value, default_tax_code: form.default_tax_code.value }));
document.getElementById('btnNew').addEventListener('click', () => openContact(0));
fQ.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(load, 250); });
document.getElementById('fInactive').addEventListener('change', load);
document.querySelectorAll('#fKind button').forEach(b => b.addEventListener('click', () => {
    kind = b.dataset.k; document.querySelectorAll('#fKind button').forEach(x => x.classList.toggle('active', x === b)); load();
}));
DocEditor.onChange = load;
load();
</script>
HTML);
