<?php
require_once __DIR__ . '/../includes/page.php';
page_open('VAT', 'Cyprus VAT 4 return and VIES', 'acc-vat',
    '<a class="btn btn-sm btn-outline-secondary" id="btnCsv"><i class="bi bi-filetype-csv"></i><span class="d-none d-md-inline">CSV</span></a>'
  . '<button class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i><span class="d-none d-md-inline">Print</span></button>');
?>
<?php if (!ledger()->setting('ACC_VAT_REGISTERED', '1')): ?>
<div class="notice mb-3"><i class="bi bi-info-circle"></i>The company is set as not VAT registered.</div>
<?php endif; ?>
<ul class="nav nav-tabs mb-3 no-print" id="tabs">
  <li class="nav-item"><button class="nav-link active" data-tab="return">VAT return</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="vies">VIES (EU sales)</button></li>
  <li class="nav-item"><button class="nav-link" data-tab="filed">Filed returns</button></li>
</ul>
<div class="filter-bar no-print" id="periodBar">
  <select class="form-select" id="vPreset" aria-label="Period"></select>
  <input type="date" class="form-control" id="vFrom" aria-label="From"><input type="date" class="form-control" id="vTo" aria-label="To">
</div>

<div id="paneReturn">
  <div id="vWarn"></div>
  <div class="row g-3">
    <div class="col-xl-7"><div class="card">
      <div class="card-header"><i class="bi bi-file-earmark-ruled" style="color:var(--primary)"></i>VAT 4 <span class="muted fw-normal small ms-1" id="vPeriod"></span><span class="ms-auto small muted" id="vNum"></span></div>
      <div class="vat-grid" id="vBoxes"></div>
    </div></div>
    <div class="col-xl-5">
      <div class="card mb-3"><div class="card-body">
        <div class="t-label muted small text-uppercase">Result for the period</div>
        <div class="stat-value" id="vResult">—</div>
        <div class="small muted mb-3" id="vResultLabel"></div>
        <?php if (is_admin()): ?>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="vLock" checked><label class="form-check-label small" for="vLock">Lock the books up to the end of this period</label></div>
        <button class="btn btn-primary w-100" id="vFile"><i class="bi bi-send-check"></i>Mark as filed &amp; post VAT journal</button>
        <div class="form-text">Submit the figures on the Tax Department portal (TFA), then mark the return as filed here. This moves the period's output and input VAT into the VAT control account.</div>
        <?php endif; ?>
      </div></div>
      <div class="card"><div class="card-header"><i class="bi bi-list-ul" style="color:var(--cyan)"></i>By VAT code</div>
        <div class="table-wrap"><table class="data-table"><thead><tr><th>Code</th><th class="num">Net</th><th class="num">VAT</th><th>Boxes</th></tr></thead><tbody id="vCodes"></tbody></table></div></div>
    </div>
  </div>
</div>

<div id="paneVies" class="d-none"><div class="card">
  <div class="card-header"><i class="bi bi-globe-europe-africa" style="color:var(--primary)"></i>Recapitulative statement (VIES)<span class="ms-auto small muted">Supplies to VAT-registered customers in other EU states</span></div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Country</th><th>VAT number</th><th>Customer</th><th class="num">Goods</th><th class="num">Services</th></tr></thead><tbody id="vies"></tbody></table></div>
</div></div>

<div id="paneFiled" class="d-none"><div class="card">
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Period</th><th>Filed</th><th>Journal</th><th class="num">Output VAT (3)</th><th class="num">Input VAT (4)</th><th class="num">Net (5)</th><th></th></tr></thead><tbody id="filed"></tbody></table></div>
</div></div>

<div class="modal fade" id="mTx" tabindex="-1"><div class="modal-dialog modal-xl modal-dialog-scrollable"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title" id="txTitle">Transactions</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body p-0"><div class="table-wrap"><table class="data-table"><thead><tr><th>Date</th><th>Journal</th><th>Details</th><th>Code</th><th class="num">Net</th><th class="num">VAT</th></tr></thead><tbody id="txRows"></tbody><tfoot id="txFoot"></tfoot></table></div></div>
</div></div></div>

<div class="modal fade" id="mPay" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header"><h5 class="modal-title">Record VAT payment</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
  <div class="modal-body"><div class="row g-3">
    <div class="col-12"><div class="kv"><span>Amount</span><span class="fw-700" id="payAmt"></span></div></div>
    <div class="col-6"><label class="form-label">Date</label><input type="date" class="form-control" id="payDate"></div>
    <div class="col-6"><label class="form-label">Bank account</label><select class="form-select" id="payBank"></select></div>
  </div></div>
  <div class="modal-footer"><button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="paySave">Record</button></div>
</div></div></div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const el = id => document.getElementById(id);
let tab = 'return', last = null, payReturn = null;
const KEY = ['3', '4', '5'];
const BOX_ORDER = ['1', '2', '3', '4', '5', '6', '7', '8A', '8B', '9', '10', '11A', '11B'];  // JS sorts numeric keys first, so keep form order explicitly
function quarters() {
    const y = Number(LBX.today.slice(0, 4)), out = [];
    for (let yy = y; yy >= y - 2; yy--) for (let q = 4; q >= 1; q--) {
        const s = `${yy}-${String((q - 1) * 3 + 1).padStart(2, '0')}-01`;
        if (s > LBX.today) continue;
        out.push({ label: `Q${q} ${yy}`, from: s, to: monthEnd(`${yy}-${String(q * 3).padStart(2, '0')}-01`) });
    }
    return out;
}
const Q = quarters();
el('vPreset').innerHTML = Q.map((q, i) => `<option value="${i}">${q.label} · ${fmtD(q.from)} – ${fmtD(q.to)}</option>`).join('') + '<option value="custom">Custom period</option>';
function preset() { const q = Q[el('vPreset').value]; if (q) { el('vFrom').value = q.from; el('vTo').value = q.to; } }
// Default: the last complete quarter (VAT is filed after the period ends)
el('vPreset').value = Q.findIndex(q => q.to < LBX.today) >= 0 ? Q.findIndex(q => q.to < LBX.today) : 0;
preset();

async function loadReturn() {
    const from = el('vFrom').value, to = el('vTo').value;
    el('btnCsv').href = '/api/acc-reports.php?' + qs({ report: 'vat_return', from, to, format: 'csv' });
    try {
        const d = last = await apiFetch('/api/acc-reports.php?' + qs({ report: 'vat_return', from, to }));
        el('vPeriod').textContent = `${fmtD(from)} – ${fmtD(to)}`;
        el('vNum').textContent = d.vat_number ? 'VAT no. ' + d.vat_number : '';
        el('vWarn').innerHTML = (d.overlaps.length ? `<div class="notice ok mb-3"><i class="bi bi-check2-circle"></i>A return has been filed for ${d.overlaps.map(o => fmtD(o.period_from) + ' – ' + fmtD(o.period_to)).join(', ')}.</div>` : '')
            + (!d.vat_number ? '<div class="notice mb-3"><i class="bi bi-exclamation-triangle"></i>Add your VAT number in <a href="/accounting/settings.php">Accounting settings</a>.</div>' : '');
        el('vBoxes').innerHTML = BOX_ORDER.map(k => [k, d.labels[k]]).map(([k, label]) => `
            <div class="vat-row${KEY.includes(k) ? ' key' : ''}${d.codes.some(c => c.boxes.includes(k)) ? ' drill' : ''}" data-box="${k}">
              <div class="box-no">${k}</div><div class="box-label">${escHtml(label)}</div><div class="box-val ${k === '5' && d.boxes[k] < 0 ? 'pos' : ''}">${fmt(d.boxes[k])}</div></div>`).join('');
        const net = d.boxes['5'];
        el('vResult').textContent = money(Math.abs(net));
        el('vResult').className = 'stat-value ' + (net > 0 ? 'neg' : net < 0 ? 'pos' : '');
        el('vResultLabel').textContent = net > 0 ? 'VAT payable to the Tax Department' : net < 0 ? 'VAT refundable / carried forward' : 'Nothing to pay';
        if (el('vFile')) el('vFile').disabled = d.overlaps.length > 0;
        el('vCodes').innerHTML = d.codes.length ? d.codes.map(c => `<tr class="clickable" data-code="${escHtml(c.code)}"><td><span class="fw-600">${escHtml(c.code)}</span><span class="sub">${escHtml(c.name)}</span></td>
            ${numCell(c.base, { signed: true })}${numCell(c.vat, { signed: true })}<td class="small muted">${c.boxes.join(', ')}</td></tr>`).join('')
            : '<tr class="empty-row"><td colspan="4">No VAT transactions in this period.</td></tr>';
        document.querySelectorAll('#vCodes tr[data-code]').forEach(tr => tr.addEventListener('click', () => showTx(c => c === tr.dataset.code, 'VAT code ' + tr.dataset.code)));
        document.querySelectorAll('#vBoxes .vat-row.drill').forEach(r => r.addEventListener('click', () => {
            const codes = d.codes.filter(c => c.boxes.includes(r.dataset.box)).map(c => c.code);
            showTx(c => codes.includes(c), 'Box ' + r.dataset.box);
        }));
    } catch (e) { showToast(e.message, 'error'); }
}
async function showTx(match, title) {
    el('txTitle').textContent = `${title} · ${fmtD(el('vFrom').value)} – ${fmtD(el('vTo').value)}`;
    el('txRows').innerHTML = '<tr class="empty-row"><td colspan="6"><span class="spinner-border spinner-border-sm"></span></td></tr>';
    bootstrap.Modal.getOrCreateInstance(el('mTx')).show();
    const d = await apiFetch('/api/acc-reports.php?' + qs({ report: 'vat_transactions', from: el('vFrom').value, to: el('vTo').value }));
    const rows = d.rows.filter(r => match(r.tax_code));
    let nb = 0, nv = 0;
    el('txRows').innerHTML = rows.map(r => { nb += +r.tax_base; nv += +r.tax_amount; return `<tr class="clickable" data-j="${r.journal_id}">
        <td>${fmtD(r.date)}</td><td class="mono">${escHtml(r.number)}</td><td>${escHtml(r.contact_name || '')}<span class="sub">${escHtml(r.description || r.memo || '')}</span></td>
        <td>${escHtml(r.tax_code)}</td>${numCell(r.tax_base, { signed: true })}${numCell(r.tax_amount, { signed: true })}</tr>`; }).join('') || '<tr class="empty-row"><td colspan="6">None.</td></tr>';
    el('txFoot').innerHTML = `<tr><td colspan="4">Total</td>${numCell(nb)}${numCell(nv)}</tr>`;
    el('txRows').querySelectorAll('tr[data-j]').forEach(tr => tr.addEventListener('click', () => { bootstrap.Modal.getInstance(el('mTx')).hide(); JournalView.open(tr.dataset.j); }));
}
async function loadVies() {
    const from = el('vFrom').value, to = el('vTo').value;
    el('btnCsv').href = '/api/acc-reports.php?' + qs({ report: 'vies', from, to, format: 'csv' });
    const d = await apiFetch('/api/acc-reports.php?' + qs({ report: 'vies', from, to }));
    el('vies').innerHTML = d.rows.length ? d.rows.map(r => `<tr><td>${escHtml(r.country || '')}</td>
        <td class="mono">${r.missing_vat_number ? '<span class="status-pill status-overdue">Missing VAT no.</span>' : escHtml(r.vat_number)}</td>
        <td>${escHtml(r.name || '')}</td>${numCell(r.goods, { blankZero: true })}${numCell(r.services, { blankZero: true })}</tr>`).join('')
        : '<tr class="empty-row"><td colspan="5">No EU supplies in this period.</td></tr>';
}
async function loadFiled() {
    const d = await apiFetch('/api/acc-reports.php?report=vat_returns');
    el('filed').innerHTML = d.returns.length ? d.returns.map(r => `<tr>
        <td>${fmtD(r.period_from)} – ${fmtD(r.period_to)}</td><td>${fmtD(r.filed_at)}<span class="sub">${escHtml(r.filed_by || '')}</span></td>
        <td>${r.journal_id ? `<a href="#" class="mono jv" data-id="${r.journal_id}">${escHtml(r.journal_number)}</a>` : '—'}</td>
        ${numCell(r.boxes['3'])}${numCell(r.boxes['4'])}${numCell(r.boxes['5'], { signed: true })}
        <td class="actions">${r.payment_journal_id ? `<a href="#" class="jv status-pill status-paid" data-id="${r.payment_journal_id}">${r.boxes['5'] > 0 ? 'Paid' : 'Refunded'}</a>`
            : (Math.abs(r.boxes['5']) >= 0.005 ? `<button class="btn btn-xs btn-outline-primary pay" data-id="${r.id}" data-amt="${r.boxes['5']}">${r.boxes['5'] > 0 ? 'Record payment' : 'Record refund'}</button>` : '')}</td></tr>`).join('')
        : '<tr class="empty-row"><td colspan="7">No returns filed yet.</td></tr>';
    el('filed').querySelectorAll('.jv').forEach(a => a.addEventListener('click', e => { e.preventDefault(); JournalView.open(a.dataset.id); }));
    el('filed').querySelectorAll('.pay').forEach(b => b.addEventListener('click', async () => {
        payReturn = b.dataset.id;
        el('payAmt').textContent = money(Math.abs(b.dataset.amt)) + (b.dataset.amt > 0 ? ' to pay' : ' to receive');
        el('payDate').value = LBX.today; el('payBank').innerHTML = Books.bankOptions(await Books.banks());
        bootstrap.Modal.getOrCreateInstance(el('mPay')).show();
    }));
}
el('paySave').addEventListener('click', e => withBusy(e.currentTarget, async () => {
    try { await apiFetch('/api/acc-reports.php', { method: 'POST', body: { action: 'pay_vat', return_id: payReturn, bank_account_id: el('payBank').value, date: el('payDate').value } });
          bootstrap.Modal.getInstance(el('mPay')).hide(); showToast('VAT payment recorded'); loadFiled(); }
    catch (err) { showToast(err.message, 'error'); }
}));
el('vFile')?.addEventListener('click', async e => {
    const net = last?.boxes['5'] || 0;
    const msg = `File the VAT return for ${fmtD(el('vFrom').value)} – ${fmtD(el('vTo').value)}? Net VAT ${net >= 0 ? 'payable' : 'refundable'}: ${money(Math.abs(net))}.`
        + (el('vLock').checked ? ' The books will be locked up to ' + fmtD(el('vTo').value) + '.' : '');
    if (!await Books.confirm(msg, { title: 'File VAT return', ok: 'File return' })) return;
    await withBusy(e.currentTarget, async () => {
        try { await apiFetch('/api/acc-reports.php', { method: 'POST', body: { action: 'file_vat', from: el('vFrom').value, to: el('vTo').value, lock: el('vLock').checked ? 1 : 0 } });
              showToast('VAT return filed'); loadReturn(); }
        catch (err) { showToast(err.message, 'error'); }
    });
});
function load() { ({ return: loadReturn, vies: loadVies, filed: loadFiled })[tab]().catch(e => showToast(e.message, 'error')); }
document.querySelectorAll('#tabs .nav-link').forEach(b => b.addEventListener('click', () => {
    tab = b.dataset.tab;
    document.querySelectorAll('#tabs .nav-link').forEach(x => x.classList.toggle('active', x === b));
    el('paneReturn').classList.toggle('d-none', tab !== 'return'); el('paneVies').classList.toggle('d-none', tab !== 'vies'); el('paneFiled').classList.toggle('d-none', tab !== 'filed');
    el('periodBar').classList.toggle('d-none', tab === 'filed');
    load();
}));
el('vPreset').addEventListener('change', () => { preset(); load(); });
['vFrom', 'vTo'].forEach(id => el(id).addEventListener('change', () => { el('vPreset').value = 'custom'; load(); }));
JournalView.onChange = load;
load();
</script>
HTML);
