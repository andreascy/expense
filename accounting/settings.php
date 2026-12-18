<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Accounting & VAT settings', 'Numbering, financial year, lock date and VAT codes', 'acc-settings');
?>
<div class="row g-3">
  <div class="col-xl-6">
    <div class="card"><div class="card-header"><i class="bi bi-building" style="color:var(--primary)"></i>Company tax details</div><div class="card-body">
      <form id="sForm" class="row g-3">
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="ACC_VAT_REGISTERED" id="sVat"><label class="form-check-label" for="sVat">VAT registered</label></div></div>
        <div class="col-md-6"><label class="form-label">VAT number</label><input class="form-control" name="ACC_VAT_NUMBER" placeholder="CY10000000X"></div>
        <div class="col-md-6"><label class="form-label">Tax ID (TIC)</label><input class="form-control" name="ACC_TIC"></div>
        <div class="col-md-6"><label class="form-label">Company registration no.</label><input class="form-control" name="ACC_REG_NUMBER" placeholder="HE 000000"></div>
        <div class="col-md-6"><label class="form-label">Financial year starts</label><select class="form-select" name="ACC_FY_START_MONTH"></select></div>
        <div class="col-12"><hr class="my-1"></div>
        <div class="col-md-4"><label class="form-label">Invoice prefix</label><input class="form-control" name="ACC_INVOICE_PREFIX" maxlength="10"></div>
        <div class="col-md-4"><label class="form-label">Credit note prefix</label><input class="form-control" name="ACC_CREDIT_PREFIX" maxlength="10"></div>
        <div class="col-md-4"><label class="form-label">Default payment terms (days)</label><input type="number" min="0" max="365" class="form-control" name="ACC_DEFAULT_TERMS"></div>
        <div class="col-12"><label class="form-label">Bank details printed on invoices</label><textarea class="form-control" name="ACC_INVOICE_BANK" rows="2" placeholder="Bank of Cyprus · IBAN CY00 0000 0000 0000 0000 0000 0000 · BIC BCYPCY2N"></textarea></div>
        <div class="col-12"><label class="form-label">Invoice footer</label><textarea class="form-control" name="ACC_INVOICE_FOOTER" rows="2" placeholder="Thank you for your business."></textarea></div>
        <div class="col-12"><hr class="my-1"></div>
        <div class="col-md-6"><label class="form-label">Lock date</label><input type="date" class="form-control" name="ACC_LOCK_DATE">
          <div class="form-text">Nothing can be posted on or before this date. Filing a VAT return can set it for you.</div></div>
        <div class="col-md-6"><label class="form-label">SAP Business One module</label>
          <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" name="MODULE_SAP" id="sSap"><label class="form-check-label" for="sSap">Show SAP screens in the menu</label></div></div>
        <div class="col-12"><button type="submit" class="btn btn-primary" id="sSave"><i class="bi bi-save"></i>Save settings</button></div>
      </form>
    </div></div>
  </div>
  <div class="col-xl-6">
    <div class="card"><div class="card-header"><i class="bi bi-percent" style="color:var(--amber)"></i>VAT codes<button class="btn btn-xs btn-outline-primary ms-auto" id="tNew"><i class="bi bi-plus-lg"></i>New code</button></div>
      <div class="table-wrap"><table class="data-table"><thead><tr><th>Code</th><th>Name</th><th class="num">Rate</th><th>Treatment</th><th></th></tr></thead><tbody id="tRows"></tbody></table></div>
      <div class="card-body small muted pt-2">Cyprus rates: 19% standard, 9% reduced (e.g. restaurants, hotels, taxis), 5% (e.g. food, books, medicines), 0% and exempt.
        Reverse-charge codes record VAT on both sides of the return (boxes 1/2 and 4) without any VAT being paid to the supplier.</div>
    </div>
  </div>
</div>

<div class="modal fade" id="mTax" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">VAT code</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><form id="tForm" class="row g-3">
    <div class="col-4"><label class="form-label">Code</label><input class="form-control" name="code" maxlength="10" style="text-transform:uppercase"></div>
    <div class="col-8"><label class="form-label">Name</label><input class="form-control" name="name"></div>
    <div class="col-4"><label class="form-label">Rate %</label><input type="number" step="0.01" min="0" max="100" class="form-control" name="rate"></div>
    <div class="col-8"><label class="form-label">Used on</label><select class="form-select" name="direction"><option value="sales">Sales</option><option value="purchases">Purchases</option></select></div>
    <div class="col-12"><label class="form-label">Treatment on the VAT return</label><select class="form-select" name="vat_type"></select></div>
    <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="active" id="tActive"><label class="form-check-label" for="tActive">Active</label></div></div>
  </form></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="tSave">Save</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const form = document.getElementById('sForm'), tForm = document.getElementById('tForm');
let data;
const months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
form.ACC_FY_START_MONTH.innerHTML = months.map((m, i) => `<option value="${i + 1}">${m}</option>`).join('');
async function load() {
    data = await apiFetch('/api/acc-settings.php');
    const s = data.settings;
    for (const [k, v] of Object.entries(s)) {
        const f = form.elements[k]; if (!f) continue;
        if (f.type === 'checkbox') f.checked = v === '1'; else f.value = v;
    }
    tForm.vat_type.innerHTML = Object.entries(data.vat_types).map(([k, v]) => `<option value="${k}">${escHtml(v)}</option>`).join('');
    document.getElementById('tRows').innerHTML = ['sales', 'purchases'].map(dir => `<tr><td colspan="5" class="fw-700" style="background:var(--bg-surface);color:var(--text-2);font-size:.75rem;text-transform:uppercase">${dir}</td></tr>` +
        data.tax_codes.filter(t => t.direction === dir).map(t => `<tr class="${+t.active ? '' : 'muted'}"><td class="mono fw-600">${escHtml(t.code)}</td><td>${escHtml(t.name)}</td>
          <td class="num">${fmt(t.rate)}%</td><td class="small">${escHtml(data.vat_types[t.vat_type] || t.vat_type)}</td>
          <td class="actions"><button class="btn btn-xs btn-outline-secondary t-edit" data-code="${escHtml(t.code)}"><i class="bi bi-pencil"></i></button></td></tr>`).join('')).join('');
    document.querySelectorAll('.t-edit').forEach(b => b.addEventListener('click', () => editTax(b.dataset.code)));
}
function editTax(code) {
    const t = data.tax_codes.find(x => x.code === code) || { code: '', name: '', rate: 19, direction: 'sales', vat_type: 'standard', active: 1, used: 0 };
    tForm.code.value = t.code; tForm.code.readOnly = !!code; tForm.name.value = t.name; tForm.rate.value = t.rate;
    tForm.direction.value = t.direction; tForm.vat_type.value = t.vat_type; tForm.active.checked = !!+t.active;
    tForm.direction.disabled = tForm.vat_type.disabled = +t.used > 0;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('mTax')).show();
}
document.getElementById('tNew').addEventListener('click', () => editTax(''));
document.getElementById('tSave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try {
        await apiFetch('/api/acc-settings.php', { method: 'POST', body: { action: 'tax_code', code: tForm.code.value, name: tForm.name.value, rate: tForm.rate.value,
            direction: tForm.direction.value, vat_type: tForm.vat_type.value, active: tForm.active.checked ? 1 : 0 } });
        bootstrap.Modal.getInstance(document.getElementById('mTax')).hide(); showToast('VAT code saved'); load();
    } catch (err) { showToast(err.message, 'error'); }
}));
form.addEventListener('submit', e => {
    e.preventDefault();
    withBusy(document.getElementById('sSave'), async () => {
        const settings = {};
        for (const f of form.elements) if (f.name) settings[f.name] = f.type === 'checkbox' ? (f.checked ? '1' : '0') : f.value;
        try { await apiFetch('/api/acc-settings.php', { method: 'POST', body: { action: 'settings', settings } }); showToast('Settings saved'); load(); }
        catch (err) { showToast(err.message, 'error'); }
    });
});
load().catch(e => showToast(e.message, 'error'));
</script>
HTML);
