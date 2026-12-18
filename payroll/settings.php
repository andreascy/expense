<?php
require_once __DIR__ . '/../includes/page.php';
require_admin_page();
page_open('Payroll rates', 'Cyprus contribution rates and income tax bands per tax year', 'pr-settings');
?>
<div class="row g-3">
  <div class="col-xl-8">
    <div class="card">
      <div class="card-header flex-wrap"><i class="bi bi-calculator" style="color:var(--primary)"></i>Tax year
        <select class="form-select form-select-sm ms-2" id="ySel" style="width:auto"></select>
        <button class="btn btn-xs btn-outline-primary ms-auto" id="yCopy"><i class="bi bi-copy"></i>Start next year</button></div>
      <div class="card-body">
        <div id="yWarn" class="pb-3"></div>
        <form id="pForm" class="row g-3">
          <div class="col-12 section-title mt-0">Social Insurance (on earnings up to the ceiling)</div>
          <div class="col-6 col-md-3"><label class="form-label">Employee %</label><input class="form-control num" type="number" step="0.01" name="si_employee_pct"></div>
          <div class="col-6 col-md-3"><label class="form-label">Employer %</label><input class="form-control num" type="number" step="0.01" name="si_employer_pct"></div>
          <div class="col-12 col-md-6"><label class="form-label">Monthly insurable earnings ceiling (€)</label><input class="form-control num" type="number" step="0.01" name="si_monthly_ceiling"></div>
          <div class="col-6 col-md-3"><label class="form-label">Redundancy Fund %</label><input class="form-control num" type="number" step="0.01" name="redundancy_employer_pct"></div>
          <div class="col-6 col-md-3"><label class="form-label">HRDA levy %</label><input class="form-control num" type="number" step="0.01" name="hrda_employer_pct"></div>
          <div class="col-6 col-md-3"><label class="form-label">Holiday Fund %</label><input class="form-control num" type="number" step="0.01" name="holiday_fund_employer_pct"></div>
          <div class="col-6 col-md-3"><label class="form-label">Social Cohesion Fund % <span class="muted">(no ceiling)</span></label><input class="form-control num" type="number" step="0.01" name="scf_employer_pct"></div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="thirteenth_separate_si_ceiling" id="p13"><label class="form-check-label" for="p13">The 13th salary has its own SI ceiling (not shared with December's pay)</label></div></div>
          <div class="col-12 section-title">GESY — General Healthcare System</div>
          <div class="col-6 col-md-3"><label class="form-label">Employee %</label><input class="form-control num" type="number" step="0.01" name="gesy_employee_pct"></div>
          <div class="col-6 col-md-3"><label class="form-label">Employer %</label><input class="form-control num" type="number" step="0.01" name="gesy_employer_pct"></div>
          <div class="col-12 col-md-6"><label class="form-label">Annual earnings cap (€)</label><input class="form-control num" type="number" step="0.01" name="gesy_annual_cap"></div>
          <div class="col-12 section-title">Income tax</div>
          <div class="col-6 col-md-4"><label class="form-label">Contributions deduction cap (% of income)</label><input class="form-control num" type="number" step="0.01" name="contrib_cap_pct"></div>
          <div class="col-6 col-md-4"><label class="form-label">20% exemption cap (€ per year)</label><input class="form-control num" type="number" step="0.01" name="exemption_20_cap"></div>
          <div class="col-12">
            <table class="data-table" style="max-width:520px"><thead><tr><th>Taxable income from</th><th>up to</th><th class="num">Rate %</th><th></th></tr></thead><tbody id="bands"></tbody></table>
            <button type="button" class="btn btn-xs btn-outline-primary mt-2" id="bAdd"><i class="bi bi-plus-lg"></i>Add band</button>
          </div>
          <div class="col-12 section-title">Family, housing and green deductions (2026 reform, claimed on form T.D.59)</div>
          <div class="col-4 col-md-2"><label class="form-label">1st child €</label><input class="form-control num" type="number" step="0.01" min="0" data-child="0"></div>
          <div class="col-4 col-md-2"><label class="form-label">2nd child €</label><input class="form-control num" type="number" step="0.01" min="0" data-child="1"></div>
          <div class="col-4 col-md-2"><label class="form-label">3rd+ child €</label><input class="form-control num" type="number" step="0.01" min="0" data-child="2"></div>
          <div class="col-6 col-md-3"><label class="form-label">Housing cap €</label><input class="form-control num" type="number" step="0.01" min="0" name="housing_deduction_cap"></div>
          <div class="col-6 col-md-3"><label class="form-label">Green cap €</label><input class="form-control num" type="number" step="0.01" min="0" name="green_deduction_cap"></div>
          <div class="col-12 form-text mt-1">Leave at zero for years before 2026. Child amounts only pre-fill the employee form; payroll uses the amount each employee declares on T.D.59, and caps housing and green at these limits. Eligibility depends on family income, which the employee confirms on the form.</div>
          <div class="col-12"><label class="form-label">Notes</label><textarea class="form-control" name="notes" rows="2" placeholder="Source of these figures, e.g. Tax Department announcement"></textarea></div>
          <div class="col-12 d-flex flex-wrap gap-2 align-items-center">
            <div class="form-check me-auto d-none" id="confirmWrap"><input class="form-check-input" type="checkbox" id="pConfirm"><label class="form-check-label" for="pConfirm">I have checked the highlighted figures against the official figures for this year</label></div>
            <button type="submit" class="btn btn-primary" id="pSave"><i class="bi bi-save"></i>Save <span id="ySaveLbl"></span></button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <div class="col-xl-4">
    <div class="card mb-3"><div class="card-header"><i class="bi bi-building" style="color:var(--amber)"></i>Employer details</div><div class="card-body">
      <form id="sForm" class="row g-3">
        <div class="col-12"><label class="form-label">Employer Social Insurance no.</label><input class="form-control" name="PAYROLL_EMPLOYER_SI_NO"></div>
        <div class="col-12"><label class="form-label">Employer tax ID (TIC)</label><input class="form-control" name="PAYROLL_EMPLOYER_TIC" placeholder="Defaults to the company TIC"></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="PAYROLL_HOLIDAY_FUND" id="sHol"><label class="form-check-label" for="sHol">Contribute to the Central Holiday Fund</label></div>
          <div class="form-text">Leave off if the company is exempt and grants annual leave directly (most employers).</div></div>
        <div class="col-12"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-save"></i>Save</button></div>
      </form>
    </div></div>
    <div class="card"><div class="card-body small muted">
      <p class="mb-2"><strong style="color:var(--text-1)">Keep these figures current.</strong> Contribution rates, the SI ceiling and tax bands are set by law and change from time to time. Each tax year has its own set, so past payslips never change when you update a new year.</p>
      <p class="mb-0">If a year has no figures saved, payroll uses the latest earlier year and shows a warning.</p>
    </div></div>
  </div>
</div>
<?php
page_close(['/assets/js/books.js'], <<<'HTML'
<script>
const el = id => document.getElementById(id), pForm = el('pForm'), sForm = el('sForm');
let cur;
const LABELS = { si_monthly_ceiling: 'SI monthly ceiling', tax_bands: 'income tax bands', gesy_annual_cap: 'GESY annual cap' };
function bandRow(lower, upper, rate, last) {
    return `<tr><td class="num muted b-from">${fmt(lower)}</td>
      <td>${last ? '<span class="muted">and above</span><input type="hidden" class="b-up" value="">' : `<input type="number" step="1" class="form-control form-control-sm num b-up" value="${upper ?? ''}">`}</td>
      <td><input type="number" step="0.01" class="form-control form-control-sm num b-rate" value="${rate}"></td>
      <td class="actions">${last ? '' : '<button type="button" class="icon-btn b-del" title="Remove band"><i class="bi bi-x-lg"></i></button>'}</td></tr>`;
}
function renderBands(bands) {
    let lower = 0;
    el('bands').innerHTML = bands.map(([u, r], i) => { const h = bandRow(lower, u, r, i === bands.length - 1); lower = u ?? lower; return h; }).join('');
    el('bands').querySelectorAll('.b-up').forEach(i => i.addEventListener('change', () => renderBands(readBands())));
    el('bands').querySelectorAll('.b-del').forEach((b, i) => b.addEventListener('click', () => { const bs = readBands(); bs.splice(i, 1); if (bs.length) bs[bs.length - 1][0] = null; renderBands(bs); }));
}
function readBands() {
    const rows = [...el('bands').querySelectorAll('tr')];
    return rows.map((tr, i) => [i === rows.length - 1 ? null : Number(tr.querySelector('.b-up').value), Number(tr.querySelector('.b-rate').value)]);
}
el('bAdd').addEventListener('click', () => {
    const bs = readBands(); const last = bs.pop() || [null, 35];
    const prevUpper = bs.length ? bs[bs.length - 1][0] : 0;
    bs.push([prevUpper + 10000, last[1]]); bs.push([null, last[1]]); renderBands(bs);
});
async function load(year) {
    cur = await apiFetch('/api/payroll-settings.php' + (year ? '?year=' + year : ''));
    el('ySel').innerHTML = cur.years.map(y => `<option${y === cur.year ? ' selected' : ''}>${y}</option>`).join('');
    el('ySaveLbl').textContent = cur.year;
    const p = cur.params;
    for (const f of pForm.elements) {
        if (!f.name || !(f.name in p)) continue;
        if (f.type === 'checkbox') f.checked = !!p[f.name]; else f.value = p[f.name];
    }
    pForm.notes.value = p.notes || '';
    pForm.querySelectorAll('[data-child]').forEach(f => { const v = (p.child_deduction || [])[+f.dataset.child]; f.value = v ?? ''; });
    renderBands(p.tax_bands);
    document.querySelectorAll('#pForm .is-invalid').forEach(x => x.classList.remove('is-invalid'));
    const v = p.verify || [];
    v.forEach(k => pForm.elements[k]?.classList.add('is-invalid'));
    el('confirmWrap').classList.toggle('d-none', !v.length); el('pConfirm').checked = false;
    el('yWarn').innerHTML = (v.length ? `<div class="notice mb-3"><i class="bi bi-exclamation-triangle"></i>To confirm for ${cur.year}: <strong>${v.map(k => LABELS[k] || k).join(', ')}</strong>. These are carried over or estimated — check them against the official announcement before running payroll.</div>` : '')
        + (cur.approved_runs ? `<div class="notice info mb-3"><i class="bi bi-info-circle"></i>${cur.approved_runs} approved run(s) in ${cur.year} used these figures. Changes affect new and reopened runs only.</div>` : '');
    for (const [k, val] of Object.entries(cur.settings)) { const f = sForm.elements[k]; if (!f) continue; if (f.type === 'checkbox') f.checked = val === '1'; else f.value = val; }
}
pForm.addEventListener('submit', e => {
    e.preventDefault();
    withBusy(el('pSave'), async () => {
        const params = {};
        for (const f of pForm.elements) if (f.name) params[f.name] = f.type === 'checkbox' ? f.checked : f.value;
        params.tax_bands = readBands();
        const child = [...pForm.querySelectorAll('[data-child]')].map(f => f.value.trim());
        while (child.length && child[child.length - 1] === '') child.pop();
        params.child_deduction = child.map(v => v === '' ? 0 : Number(v));
        params.verify = el('pConfirm').checked ? [] : (cur.params.verify || []);
        try { await apiFetch('/api/payroll-settings.php', { method: 'POST', body: { action: 'save_year', year: cur.year, params } }); showToast(`${cur.year} rates saved`); load(cur.year); }
        catch (err) { showToast(err.message, 'error'); }
    });
});
sForm.addEventListener('submit', e => {
    e.preventDefault();
    const settings = {}; for (const f of sForm.elements) if (f.name) settings[f.name] = f.type === 'checkbox' ? (f.checked ? '1' : '0') : f.value;
    apiFetch('/api/payroll-settings.php', { method: 'POST', body: { action: 'settings', settings } }).then(() => showToast('Employer details saved')).catch(err => showToast(err.message, 'error'));
});
el('ySel').addEventListener('change', () => load(el('ySel').value));
el('yCopy').addEventListener('click', async () => {
    const from = Math.max(...cur.years), to = from + 1;
    if (!await Books.confirm(`Create ${to} payroll rates by copying ${from}? The SI ceiling, tax bands and GESY cap will be flagged for you to confirm.`, { ok: `Create ${to}` })) return;
    try { await apiFetch('/api/payroll-settings.php', { method: 'POST', body: { action: 'copy_year', from, to } }); showToast(`${to} created`); load(to); }
    catch (err) { showToast(err.message, 'error'); }
});
load().catch(e => showToast(e.message, 'error'));
</script>
HTML);
