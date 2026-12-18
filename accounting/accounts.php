<?php
require_once __DIR__ . '/../includes/page.php';
page_open('Chart of accounts', 'Cyprus chart of accounts with balances', 'acc-accounts',
    is_admin() ? '<button class="btn btn-sm btn-primary" id="btnNew"><i class="bi bi-plus-lg"></i>New account</button>' : '');
?>
<div class="filter-bar">
  <input type="search" class="form-control search" id="fQ" placeholder="Search code or name…">
  <div class="seg" id="fType"><button data-t="" class="active">All</button><button data-t="asset">Assets</button><button data-t="liability">Liabilities</button><button data-t="equity">Equity</button><button data-t="income">Income</button><button data-t="expense">Expenses</button></div>
  <div class="form-check ms-1"><input class="form-check-input" type="checkbox" id="fInactive"><label class="form-check-label small" for="fInactive">Show inactive</label></div>
</div>
<div class="card"><div class="table-wrap"><table class="data-table">
  <thead><tr><th style="width:90px">Code</th><th>Name</th><th>Group</th><th>Default VAT</th><th class="num">Balance</th><th></th></tr></thead>
  <tbody id="rows"></tbody>
</table></div></div>
<p class="small muted mt-2">Balance sheet accounts show the balance to date; income and expense accounts show this financial year. Click an account to open its ledger.</p>

<div class="modal fade" id="mAcc" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="aTitle">Account</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><form id="aForm" class="row g-3">
    <input type="hidden" name="id">
    <div class="col-4"><label class="form-label">Code</label><input class="form-control" name="code" required maxlength="20"></div>
    <div class="col-8"><label class="form-label">Name</label><input class="form-control" name="name" required maxlength="120"></div>
    <div class="col-6"><label class="form-label">Type</label><select class="form-select" name="type"></select></div>
    <div class="col-6"><label class="form-label">Group</label><select class="form-select" name="subtype"></select></div>
    <div class="col-12" id="bankRow"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_bank" id="aBank"><label class="form-check-label" for="aBank">Bank or cash account (appears in Banking and payment screens)</label></div></div>
    <div class="col-12" id="ibanRow"><label class="form-label">IBAN</label><input class="form-control" name="iban"></div>
    <div class="col-12"><label class="form-label">Default VAT code</label><select class="form-select" name="default_tax_code"></select></div>
    <div class="col-12"><label class="form-label">Description</label><input class="form-control" name="description"></div>
    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="active" id="aActive"><label class="form-check-label" for="aActive">Active</label></div></div>
    <div class="col-12 d-none" id="sysNote"><div class="notice info"><i class="bi bi-lock"></i>System account used by invoices, VAT or payroll. You can rename it, but not change its type or archive it.</div></div>
  </form></div>
  <div class="modal-footer"><button class="btn btn-outline-danger me-auto d-none" id="aDelete"><i class="bi bi-trash"></i>Delete</button>
    <button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="aSave">Save</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
let data, type = '';
const form = document.getElementById('aForm'), mA = new bootstrap.Modal(document.getElementById('mAcc'));
const subName = (t, s) => data?.subtypes?.[t]?.[s] || s;
async function load() {
    data = await apiFetch('/api/acc-accounts.php');
    Books._c.accounts = data.accounts;
    render();
}
function render() {
    const q = document.getElementById('fQ').value.trim().toLowerCase(), showInactive = document.getElementById('fInactive').checked;
    const names = { asset: 'Assets', liability: 'Liabilities', equity: 'Equity', income: 'Income', expense: 'Expenses' };
    let html = '';
    for (const t of Object.keys(names)) {
        if (type && t !== type) continue;
        const list = data.accounts.filter(a => a.type === t && (showInactive || a.active) && (!q || a.code.toLowerCase().includes(q) || a.name.toLowerCase().includes(q)));
        if (!list.length) continue;
        html += `<tr><td colspan="6" class="fw-700" style="background:var(--bg-surface);color:var(--text-2);font-size:.75rem;text-transform:uppercase;letter-spacing:.5px">${names[t]}</td></tr>`;
        html += list.map(a => `<tr class="clickable${a.active ? '' : ' muted'}" data-id="${a.id}">
            <td class="mono">${escHtml(a.code)}</td>
            <td>${escHtml(a.name)}${a.system_key ? ' <i class="bi bi-lock-fill muted small" title="System account"></i>' : ''}${a.is_bank ? ' <span class="status-pill status-posted">Bank</span>' : ''}${a.active ? '' : ' <span class="status-pill status-draft">Inactive</span>'}</td>
            <td class="muted">${escHtml(subName(a.type, a.subtype))}</td><td class="mono">${escHtml(a.default_tax_code || '')}</td>
            ${numCell(a.balance, { blankZero: true, signed: true })}
            <td class="actions">${LBX.isAdmin ? `<button class="btn btn-xs btn-outline-secondary a-edit" data-id="${a.id}"><i class="bi bi-pencil"></i></button>` : ''}</td></tr>`).join('');
    }
    const tb = document.getElementById('rows');
    tb.innerHTML = html || '<tr class="empty-row"><td colspan="6">No accounts match.</td></tr>';
    tb.querySelectorAll('tr[data-id]').forEach(tr => tr.addEventListener('click', e => {
        if (e.target.closest('.a-edit')) return edit(e.target.closest('.a-edit').dataset.id);
        location = '/accounting/reports.php?tab=gl&account=' + tr.dataset.id;
    }));
}
async function edit(id) {
    const a = data.accounts.find(x => x.id == id) || { type: 'expense', subtype: 'expense', active: 1 };
    const codes = await Books.taxCodes();
    form.reset();
    document.getElementById('aTitle').textContent = id ? `${a.code} · ${a.name}` : 'New account';
    form.type.innerHTML = Object.entries(data.types).map(([k, v]) => `<option value="${k}">${v}</option>`).join('');
    form.default_tax_code.innerHTML = '<option value="">— none —</option>' + codes.map(t => `<option value="${escHtml(t.code)}">${escHtml(t.code + ' · ' + t.name)}</option>`).join('');
    form.id.value = id || ''; form.code.value = a.code || ''; form.name.value = a.name || ''; form.type.value = a.type;
    setSubtypes(a.subtype);
    form.is_bank.checked = !!a.is_bank; form.iban.value = a.iban || ''; form.default_tax_code.value = a.default_tax_code || '';
    form.description.value = a.description || ''; form.active.checked = !!a.active;
    form.type.disabled = !!a.system_key;
    document.getElementById('sysNote').classList.toggle('d-none', !a.system_key);
    document.getElementById('aDelete').classList.toggle('d-none', !id || !!a.system_key || a.used);
    toggleBank();
    mA.show();
}
function setSubtypes(sel) {
    const subs = data.subtypes[form.type.value] || {};
    form.subtype.innerHTML = Object.entries(subs).map(([k, v]) => `<option value="${k}"${k === sel ? ' selected' : ''}>${v}</option>`).join('');
}
function toggleBank() {
    const asset = form.type.value === 'asset';
    document.getElementById('bankRow').classList.toggle('d-none', !asset);
    document.getElementById('ibanRow').classList.toggle('d-none', !(asset && form.is_bank.checked));
    if (asset && form.is_bank.checked) form.subtype.value = 'bank';
}
form.type.addEventListener('change', () => { setSubtypes(); toggleBank(); });
form.is_bank.addEventListener('change', toggleBank);
document.getElementById('aSave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    const body = Object.fromEntries(new FormData(form).entries());
    body.type = form.type.value; body.is_bank = form.is_bank.checked ? 1 : 0; body.active = form.active.checked ? 1 : 0;
    try { await apiFetch('/api/acc-accounts.php', { method: 'POST', body }); showToast('Account saved'); mA.hide(); Books._c.banks = null; load(); }
    catch (err) { showToast(err.message, 'error'); }
}));
document.getElementById('aDelete').addEventListener('click', async () => {
    if (!await Books.confirm('Delete this account?', { ok: 'Delete', danger: true })) return;
    try { await apiFetch('/api/acc-accounts.php?id=' + form.id.value, { method: 'DELETE' }); showToast('Account deleted'); mA.hide(); load(); }
    catch (err) { showToast(err.message, 'error'); }
});
document.getElementById('btnNew')?.addEventListener('click', () => edit(0));
document.getElementById('fQ').addEventListener('input', render);
document.getElementById('fInactive').addEventListener('change', render);
document.querySelectorAll('#fType button').forEach(b => b.addEventListener('click', () => {
    type = b.dataset.t; document.querySelectorAll('#fType button').forEach(x => x.classList.toggle('active', x === b)); render();
}));
load().catch(e => showToast(e.message, 'error'));
</script>
HTML);
