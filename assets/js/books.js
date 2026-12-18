/* LumenBooks — shared helpers for the accounting and payroll screens.
 * Needs: scripts.php (apiFetch, escHtml, fmt, showToast, withBusy, todayISO), Bootstrap, jQuery + Select2.
 */
'use strict';

const LBX = window.LB || { currency: 'EUR', isAdmin: false, today: todayISO(), vatRegistered: true };
const r2 = v => { const r = Math.round((Number(v) + Number.EPSILON) * 100) / 100; return r === 0 ? 0 : r; };
let _moneyFmt;
function money(n) {
    try { _moneyFmt ??= new Intl.NumberFormat(undefined, { style: 'currency', currency: LBX.currency || 'EUR' }); return _moneyFmt.format(Number(n || 0)); }
    catch (e) { return fmt(n); }
}
function fmtD(iso) {
    if (!iso) return '';
    const d = new Date(iso.length === 10 ? iso + 'T00:00:00' : iso.replace(' ', 'T'));
    if (isNaN(d)) return escHtml(iso);
    return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
}
function numCell(n, opts = {}) {
    const v = Number(n || 0);
    if (opts.blankZero && Math.abs(v) < 0.005) return '<td class="num muted">—</td>';
    return `<td class="num${opts.cls ? ' ' + opts.cls : ''}${opts.signed && v < 0 ? ' neg' : ''}">${fmt(v)}</td>`;
}
function addDays(iso, days) {
    const d = new Date(iso + 'T00:00:00'); d.setDate(d.getDate() + Number(days || 0));
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function monthStart(iso = LBX.today) { return iso.slice(0, 8) + '01'; }
function monthEnd(iso = LBX.today) {
    const [y, m] = iso.split('-').map(Number);
    const last = new Date(y, m, 0).getDate();
    return `${y}-${String(m).padStart(2, '0')}-${String(last).padStart(2, '0')}`;
}
function qs(params) { return Object.entries(params).filter(([, v]) => v !== '' && v != null).map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(v)).join('&'); }

const DOC_LABELS = {
    sales_invoice: 'Invoice', sales_credit: 'Credit note', purchase_bill: 'Bill', purchase_credit: 'Supplier credit',
    bank_receive: 'Money in', bank_spend: 'Money out',
};
const KIND_TYPES = {
    sales: ['sales_invoice', 'sales_credit'], purchases: ['purchase_bill', 'purchase_credit'], bank: ['bank_spend', 'bank_receive'],
};
const TYPE_DIR = { sales_invoice: 'sales', sales_credit: 'sales', bank_receive: 'sales', purchase_bill: 'purchases', purchase_credit: 'purchases', bank_spend: 'purchases' };
const TYPE_SIGN = { sales_credit: -1, purchase_credit: -1 };

function statusPill(status, overdue) {
    if (overdue) return '<span class="status-pill status-overdue"><i class="bi bi-clock-history"></i>Overdue</span>';
    const label = { draft: 'Draft', posted: 'Awaiting payment', paid: 'Paid', void: 'Void', approved: 'Approved', reversed: 'Reversed' }[status] || status;
    return `<span class="status-pill status-${escHtml(status)}">${escHtml(label)}</span>`;
}

/* ── Cached reference data ───────────────────────────────────────────────── */
const Books = {
    _c: {},
    async accounts(force) {
        if (force || !this._c.accounts) this._c.accounts = (await apiFetch('/api/acc-accounts.php')).accounts;
        return this._c.accounts;
    },
    async banks(force) {
        if (force || !this._c.banks) this._c.banks = (await apiFetch('/api/acc-accounts.php?banks=1')).accounts;
        return this._c.banks;
    },
    async taxCodes() {
        if (!this._c.tax) { const d = await apiFetch('/api/acc-settings.php'); this._c.tax = d.tax_codes; this._c.settings = d.settings; }
        return this._c.tax;
    },
    async settings() { await this.taxCodes(); return this._c.settings; },
    bankOptions(banks, selected) {
        return banks.filter(b => b.active || b.id == selected)
            .map(b => `<option value="${b.id}"${b.id == selected ? ' selected' : ''}>${escHtml(b.code + ' · ' + b.name)}</option>`).join('');
    },
    accountOptions(accounts, selected, opts = {}) {
        const order = opts.dir === 'sales' ? ['income', 'liability', 'asset', 'equity', 'expense']
                    : opts.dir === 'purchases' ? ['expense', 'asset', 'liability', 'equity', 'income']
                    : ['asset', 'liability', 'equity', 'income', 'expense'];
        const names = { asset: 'Assets', liability: 'Liabilities', equity: 'Equity', income: 'Income', expense: 'Expenses' };
        let html = opts.blank ? '<option value="">— choose account —</option>' : '';
        for (const t of order) {
            const list = accounts.filter(a => a.type === t && (a.active || a.id == selected)
                && !(opts.documentLine && (a.is_bank || a.system_key === 'AR' || a.system_key === 'AP')));
            if (!list.length) continue;
            html += `<optgroup label="${names[t]}">` + list.map(a =>
                `<option value="${a.id}"${a.id == selected ? ' selected' : ''}>${escHtml(a.code + ' · ' + a.name)}</option>`).join('') + '</optgroup>';
        }
        return html;
    },
    taxOptions(codes, dir, selected) {
        return codes.filter(c => c.direction === dir && (Number(c.active) || c.code === selected))
            .map(c => `<option value="${escHtml(c.code)}"${c.code === selected ? ' selected' : ''}>${escHtml(c.code + ' · ' + c.name)}</option>`).join('');
    },
    confirm(message, { title = 'Please confirm', ok = 'Confirm', danger = false } = {}) {
        return new Promise(resolve => {
            let el = document.getElementById('lbConfirm');
            if (!el) {
                document.body.insertAdjacentHTML('beforeend', `
                <div class="modal fade" id="lbConfirm" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                  <div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                  <div class="modal-body"></div>
                  <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                  <button type="button" class="btn lb-ok"></button></div></div></div></div>`);
                el = document.getElementById('lbConfirm');
            }
            el.querySelector('.modal-title').textContent = title;
            el.querySelector('.modal-body').textContent = message;
            const btn = el.querySelector('.lb-ok');
            btn.textContent = ok; btn.className = 'btn lb-ok ' + (danger ? 'btn-danger' : 'btn-primary');
            const m = bootstrap.Modal.getOrCreateInstance(el);
            let answered = false;
            btn.onclick = () => { answered = true; m.hide(); resolve(true); };
            el.addEventListener('hidden.bs.modal', () => { if (!answered) resolve(false); }, { once: true });
            m.show();
        });
    },
};

/* ── Journal viewer ──────────────────────────────────────────────────────── */
const JournalView = {
    onChange: null,
    async open(id) {
        let el = document.getElementById('lbJournal');
        if (!el) {
            document.body.insertAdjacentHTML('beforeend', `
            <div class="modal fade" id="lbJournal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
              <div class="modal-header"><h5 class="modal-title">Journal</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
              <div class="modal-body"></div><div class="modal-footer"></div></div></div></div>`);
            el = document.getElementById('lbJournal');
        }
        const body = el.querySelector('.modal-body'), foot = el.querySelector('.modal-footer');
        body.innerHTML = '<div class="text-center py-4"><span class="spinner-border"></span></div>'; foot.innerHTML = '';
        bootstrap.Modal.getOrCreateInstance(el).show();
        try {
            const d = await apiFetch('/api/acc-journals.php?id=' + id);
            const j = d.journal;
            el.querySelector('.modal-title').innerHTML = `${escHtml(j.number)} ${statusPill(j.status)}`;
            let dr = 0, cr = 0;
            const rows = d.lines.map(l => { dr += +l.debit; cr += +l.credit; return `<tr>
                <td><span class="mono">${escHtml(l.account_code)}</span> ${escHtml(l.account_name)}${l.contact_name ? `<span class="sub">${escHtml(l.contact_name)}</span>` : ''}</td>
                <td>${escHtml(l.description || '')}${l.tax_code ? `<span class="sub">VAT ${escHtml(l.tax_code)} · base ${fmt(l.tax_base)} · VAT ${fmt(l.tax_amount)}</span>` : ''}</td>
                ${numCell(l.debit, { blankZero: true })}${numCell(l.credit, { blankZero: true })}</tr>`; }).join('');
            body.innerHTML = `
              <div class="row g-2 mb-3 doc-meta">
                <div class="col-6 col-md-3"><dt>Date</dt><dd>${fmtD(j.date)}</dd></div>
                <div class="col-6 col-md-3"><dt>Type</dt><dd class="text-capitalize">${escHtml(j.type)}</dd></div>
                <div class="col-6 col-md-3"><dt>Reference</dt><dd>${escHtml(j.reference || '—')}</dd></div>
                <div class="col-6 col-md-3"><dt>Created by</dt><dd>${escHtml(j.created_by_name || '—')}</dd></div>
                <div class="col-12"><dt>Memo</dt><dd>${escHtml(j.memo || '—')}</dd></div>
                ${j.reversal_of_number ? `<div class="col-12"><div class="notice info"><i class="bi bi-arrow-counterclockwise"></i>Reverses ${escHtml(j.reversal_of_number)}</div></div>` : ''}
                ${j.reversed_by_number ? `<div class="col-12"><div class="notice"><i class="bi bi-arrow-counterclockwise"></i>Reversed by ${escHtml(j.reversed_by_number)}</div></div>` : ''}
              </div>
              <div class="table-wrap"><table class="data-table"><thead><tr><th>Account</th><th>Description</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
              <tbody>${rows}</tbody><tfoot><tr><td colspan="2">Total</td>${numCell(dr)}${numCell(cr)}</tr></tfoot></table></div>`;
            if (d.source && d.source.doc_type) foot.insertAdjacentHTML('beforeend', `<button class="btn btn-outline-primary me-auto" id="jvSource"><i class="bi bi-file-earmark-text"></i>Open ${escHtml(DOC_LABELS[d.source.doc_type] || 'document')} ${escHtml(d.source.number || '')}</button>`);
            if (d.source && d.source.payroll_run) foot.insertAdjacentHTML('beforeend', `<a class="btn btn-outline-primary me-auto" href="/payroll/run.php?id=${d.source.id}"><i class="bi bi-people"></i>Open payroll run</a>`);
            const reversible = j.status === 'posted' && j.type !== 'reversal' && (!j.source_type || ['manual', 'payroll_statutory', 'vat_payment'].includes(j.source_type));
            if (reversible) foot.insertAdjacentHTML('beforeend', '<button class="btn btn-outline-danger" id="jvReverse"><i class="bi bi-arrow-counterclockwise"></i>Reverse</button>');
            foot.insertAdjacentHTML('beforeend', '<button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>');
            el.querySelector('#jvSource')?.addEventListener('click', () => { bootstrap.Modal.getInstance(el).hide(); DocEditor.open({ id: d.source.id }); });
            el.querySelector('#jvReverse')?.addEventListener('click', async e => {
                if (!await Books.confirm(`Post a reversing journal for ${j.number}? The original stays in the audit trail.`, { ok: 'Reverse', danger: true })) return;
                await withBusy(e.currentTarget, async () => {
                    try { await apiFetch('/api/acc-journals.php', { method: 'POST', body: { action: 'reverse', id: j.id } }); showToast('Journal reversed'); this.onChange?.(); this.open(j.id); }
                    catch (err) { showToast(err.message, 'error'); }
                });
            });
        } catch (e) { body.innerHTML = `<div class="notice"><i class="bi bi-exclamation-triangle"></i>${escHtml(e.message)}</div>`; }
    },
};

/* ── Document editor (invoices, bills, credit notes, bank transactions) ─── */
const DocEditor = {
    onChange: null,
    el: null, state: null,

    ensure() {
        if (this.el) return;
        document.body.insertAdjacentHTML('beforeend', `
        <div class="modal fade" id="lbDoc" tabindex="-1" data-bs-backdrop="static"><div class="modal-dialog modal-xxl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">
          <div class="modal-header"><h5 class="modal-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
          <div class="modal-body"></div><div class="modal-footer"></div></div></div></div>`);
        this.el = document.getElementById('lbDoc');
        this.el.addEventListener('hidden.bs.modal', () => { const s = $(this.el).find('.lb-contact.select2-hidden-accessible'); if (s.length) s.select2('destroy'); });
    },

    /** open({id}) to view/edit, or open({kind, docType, contactId, bankId}) for a new document */
    async open(opts = {}) {
        this.ensure();
        const body = this.el.querySelector('.modal-body');
        body.innerHTML = '<div class="text-center py-5"><span class="spinner-border"></span></div>';
        this.el.querySelector('.modal-footer').innerHTML = '';
        this.el.querySelector('.modal-title').textContent = opts.id ? 'Loading…' : 'New';
        bootstrap.Modal.getOrCreateInstance(this.el).show();
        try {
            const [accounts, codes, banks, settings] = await Promise.all([Books.accounts(), Books.taxCodes(), Books.banks(), Books.settings()]);
            let data = null;
            if (opts.id) data = await apiFetch('/api/acc-documents.php?id=' + opts.id);
            this.state = { accounts, codes, banks, settings, data, opts };
            if (data && data.document.status !== 'draft') this.renderView(); else this.renderEdit();
        } catch (e) {
            body.innerHTML = `<div class="notice"><i class="bi bi-exclamation-triangle"></i>${escHtml(e.message)}</div>`;
        }
    },

    close() { bootstrap.Modal.getInstance(this.el)?.hide(); },
    changed() { Books._c.banks = null; this.onChange?.(); },

    defaults(type, contact) {
        const dir = TYPE_DIR[type];
        const { accounts, codes } = this.state;
        let acc = contact?.default_account_id || null;
        if (!acc) {
            const pick = dir === 'sales' ? accounts.find(a => a.active && a.type === 'income' && a.subtype === 'revenue')
                                         : accounts.find(a => a.active && a.type === 'expense' && a.subtype === 'expense');
            acc = pick?.id || '';
        }
        return { account_id: acc, tax_code: this.taxFor(acc, dir, contact?.default_tax_code) };
    },

    taxFor(accId, dir, preferred) {
        const { accounts, codes } = this.state;
        const ok = c => c && codes.some(t => t.code === c && t.direction === dir && Number(t.active));
        if (ok(preferred)) return preferred;
        const a = accounts.find(x => x.id == accId);
        if (a && ok(a.default_tax_code)) return a.default_tax_code;
        if (!LBX.vatRegistered) return dir === 'sales' ? 'NVS' : 'NVP';
        return dir === 'sales' ? 'S19' : 'P19';
    },

    /* ---------- edit mode ---------- */
    renderEdit() {
        const { data, opts, banks } = this.state;
        const doc = data?.document || {};
        const kind = opts.kind || (doc.doc_type ? Object.keys(KIND_TYPES).find(k => KIND_TYPES[k].includes(doc.doc_type)) : 'sales');
        const type = doc.doc_type || opts.docType || KIND_TYPES[kind][0];
        const isBank = kind === 'bank';
        const terms = Number(this.state.settings.ACC_DEFAULT_TERMS || 30);
        const issue = doc.issue_date || LBX.today;
        this.state.kind = kind; this.state.type = type; this.state.terms = terms;
        const c0 = data?.contact || opts.contact || null;
        this.state.contact = c0 ? { ...c0, default_account_id: c0.default_account_id ? +c0.default_account_id : null } : null;

        const lines = data?.lines?.length ? data.lines.map(l => ({ description: l.description, account_id: l.account_id, quantity: +l.quantity, unit_price: +l.unit_price, discount_pct: +l.discount_pct, tax_code: l.tax_code }))
                                          : [{ description: '', quantity: 1, unit_price: '', discount_pct: 0, ...this.defaults(type, this.state.contact) }];
        this.state.lines = lines;

        this.el.querySelector('.modal-title').innerHTML = doc.id ? `Edit draft ${statusPill('draft')}` : 'New ' + escHtml(DOC_LABELS[type].toLowerCase());
        const typeSeg = KIND_TYPES[kind].map(t => `<button type="button" data-type="${t}" class="${t === type ? 'active' : ''}">${DOC_LABELS[t]}</button>`).join('');
        const who = TYPE_DIR[type] === 'sales' ? 'Customer' : 'Supplier';
        this.el.querySelector('.modal-body').innerHTML = `
          <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
            <div class="seg" id="deType">${typeSeg}</div>
            <div class="form-check form-switch ms-md-auto mb-0">
              <input class="form-check-input" type="checkbox" id="deIncl" ${Number(doc.amounts_include_vat) ? 'checked' : ''}>
              <label class="form-check-label small" for="deIncl">Prices include VAT</label>
            </div>
          </div>
          <div class="row g-3 mb-3">
            ${isBank ? `<div class="col-md-4"><label class="form-label">Bank / cash account</label>
                <select class="form-select" id="deBank">${Books.bankOptions(banks, doc.bank_account_id || opts.bankId || banks[0]?.id)}</select></div>` : ''}
            <div class="col-md-${isBank ? 4 : 5}"><label class="form-label" id="deWhoLabel">${who}${isBank ? ' <span class="muted">(optional)</span>' : ''}</label>
                <select class="form-select lb-contact" id="deContact"></select>
                <div class="form-text">Type a new name to add it.</div></div>
            <div class="col-6 col-md-${isBank ? 2 : 2}"><label class="form-label">Date</label><input type="date" class="form-control" id="deIssue" value="${escHtml(issue)}"></div>
            ${isBank ? '' : `<div class="col-6 col-md-2"><label class="form-label">Due date</label><input type="date" class="form-control" id="deDue" value="${escHtml(doc.due_date || addDays(issue, this.state.contact?.payment_terms ?? terms))}"></div>`}
            <div class="col-md-${isBank ? 2 : 3}"><label class="form-label">Reference</label><input class="form-control" id="deRef" maxlength="120" value="${escHtml(doc.reference || '')}" placeholder="${TYPE_DIR[type] === 'sales' ? 'PO number' : 'Supplier invoice no.'}"></div>
          </div>
          <div class="table-wrap"><table class="doc-lines"><thead><tr>
            <th>Description</th><th class="w-acc">Account</th><th class="w-qty">Qty</th><th class="w-price">Price</th><th class="w-disc">Disc %</th><th class="w-vat">VAT</th><th class="w-amt num">Amount</th><th class="w-del"></th>
          </tr></thead><tbody id="deLines"></tbody></table></div>
          <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="deAdd"><i class="bi bi-plus-lg"></i>Add line</button>
          <div class="row g-3 mt-1">
            <div class="col-md-6"><label class="form-label">Notes</label><textarea class="form-control" id="deNotes" rows="3" maxlength="2000">${escHtml(doc.notes || '')}</textarea></div>
            <div class="col-md-6"><div class="doc-totals" id="deTotals"></div></div>
          </div>`;
        const foot = this.el.querySelector('.modal-footer');
        foot.innerHTML = `${doc.id ? '<button class="btn btn-outline-danger me-auto" id="deDelete"><i class="bi bi-trash"></i>Delete draft</button>' : '<span class="me-auto"></span>'}
            <button class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            <button class="btn btn-outline-primary" id="deSave"><i class="bi bi-save"></i>Save draft</button>
            <button class="btn btn-primary" id="dePost"><i class="bi bi-check2-circle"></i>Approve</button>`;

        this.renderLines();
        this.initContact(doc, c0);

        const $ = s => this.el.querySelector(s);
        $('#deType').addEventListener('click', e => {
            const b = e.target.closest('button[data-type]'); if (!b) return;
            const prevDir = TYPE_DIR[this.state.type];
            this.state.type = b.dataset.type;
            $('#deType').querySelectorAll('button').forEach(x => x.classList.toggle('active', x === b));
            this.el.querySelector('.modal-title').textContent = doc.id ? 'Edit draft' : 'New ' + DOC_LABELS[this.state.type].toLowerCase();
            const dir = TYPE_DIR[this.state.type];
            $('#deWhoLabel').innerHTML = (dir === 'sales' ? 'Customer' : 'Supplier') + (isBank ? ' <span class="muted">(optional)</span>' : '');
            if (dir !== prevDir) { this.readLines(); this.state.lines.forEach(l => { const d = this.defaults(this.state.type, null); l.account_id = d.account_id; l.tax_code = d.tax_code; }); this.renderLines(); this.initContact({}, null); }
        });
        $('#deIncl').addEventListener('change', () => this.updateTotals());
        $('#deAdd').addEventListener('click', () => { this.readLines(); const last = this.state.lines[this.state.lines.length - 1]; this.state.lines.push({ description: '', quantity: 1, unit_price: '', discount_pct: 0, account_id: last?.account_id || this.defaults(this.state.type, this.state.contact).account_id, tax_code: last?.tax_code || this.defaults(this.state.type, this.state.contact).tax_code }); this.renderLines(); this.el.querySelector('#deLines tr:last-child .l-desc')?.focus(); });
        $('#deIssue').addEventListener('change', () => { const due = $('#deDue'); if (due && $('#deIssue').value) due.value = addDays($('#deIssue').value, this.state.contact?.payment_terms ?? terms); });
        $('#deSave').addEventListener('click', e => this.submit('save', e.currentTarget));
        $('#dePost').addEventListener('click', e => this.submit('post', e.currentTarget));
        $('#deDelete')?.addEventListener('click', async e => {
            if (!await Books.confirm('Delete this draft? This cannot be undone.', { ok: 'Delete', danger: true })) return;
            await withBusy(e.currentTarget, async () => {
                try { await apiFetch('/api/acc-documents.php', { method: 'POST', body: { action: 'delete', id: doc.id } }); showToast('Draft deleted'); this.close(); this.changed(); }
                catch (err) { showToast(err.message, 'error'); }
            });
        });
    },

    initContact(doc, contact) {
        const sel = $(this.el).find('#deContact');
        if (sel.hasClass('select2-hidden-accessible')) sel.select2('destroy');
        sel.off('select2:select select2:clear').empty();
        const dir = TYPE_DIR[this.state.type];
        if (contact) sel.append(new Option(contact.name, contact.id, true, true));
        sel.select2({
            dropdownParent: $(this.el), tags: true, allowClear: true, width: '100%',
            placeholder: dir === 'sales' ? 'Choose or type a customer' : 'Choose or type a supplier',
            ajax: { url: '/api/acc-contacts.php', delay: 200, data: p => ({ select2: 1, q: p.term || '', kind: dir === 'sales' ? 'customer' : 'supplier' }), processResults: d => ({ results: d.results }) },
            createTag: p => { const t = (p.term || '').trim(); return t ? { id: t, text: t + ' (new)', newTag: true } : null; },
        });
        sel.on('select2:select', e => {
            const c = e.params.data;
            if (c.newTag) { this.state.contact = null; return; }
            this.state.contact = c;
            const due = this.el.querySelector('#deDue');
            if (due && c.payment_terms != null) due.value = addDays(this.el.querySelector('#deIssue').value || LBX.today, c.payment_terms);
            // Apply the contact's default account / VAT code to lines that are still empty
            this.readLines();
            const d = this.defaults(this.state.type, c);
            let touched = false;
            this.state.lines.forEach(l => { if (!l.description && !Number(l.unit_price)) { l.account_id = d.account_id; l.tax_code = d.tax_code; touched = true; } });
            if (touched) this.renderLines();
        });
        sel.on('select2:clear', () => { this.state.contact = null; });
    },

    renderLines() {
        const { accounts, codes } = this.state;
        const dir = TYPE_DIR[this.state.type];
        const tb = this.el.querySelector('#deLines');
        tb.innerHTML = this.state.lines.map((l, i) => `<tr data-i="${i}">
            <td class="c-desc"><input class="form-control l-desc" value="${escHtml(l.description || '')}" placeholder="Description" maxlength="500"></td>
            <td class="c-acc w-acc"><select class="form-select l-acc">${Books.accountOptions(accounts, l.account_id, { dir, documentLine: true, blank: !l.account_id })}</select></td>
            <td class="w-qty" data-label="Qty"><input class="form-control l-qty num" type="number" step="any" inputmode="decimal" value="${escHtml(String(l.quantity ?? 1))}" aria-label="Quantity"></td>
            <td class="w-price" data-label="Price"><input class="form-control l-price num" type="number" step="0.01" inputmode="decimal" value="${escHtml(String(l.unit_price ?? ''))}" placeholder="0.00" aria-label="Price"></td>
            <td class="w-disc" data-label="Disc %"><input class="form-control l-disc num" type="number" step="any" min="0" max="100" value="${escHtml(String(l.discount_pct || 0))}" aria-label="Discount %"></td>
            <td class="w-vat" data-label="VAT"><select class="form-select l-tax">${Books.taxOptions(codes, dir, l.tax_code)}</select></td>
            <td class="w-amt num l-amt pt-2" data-label="Amount"></td>
            <td class="w-del"><button type="button" class="icon-btn l-del" title="Remove line"><i class="bi bi-x-lg"></i></button></td>
          </tr>`).join('');
        tb.querySelectorAll('input, select').forEach(inp => inp.addEventListener('input', () => this.updateTotals()));
        tb.querySelectorAll('.l-acc').forEach(s => s.addEventListener('change', e => {
            const tr = e.target.closest('tr');
            tr.querySelector('.l-tax').value = this.taxFor(e.target.value, TYPE_DIR[this.state.type], null);
            this.updateTotals();
        }));
        tb.querySelectorAll('.l-del').forEach(b => b.addEventListener('click', e => {
            this.readLines();
            const i = +e.target.closest('tr').dataset.i;
            if (this.state.lines.length > 1) this.state.lines.splice(i, 1);
            else this.state.lines[0] = { description: '', quantity: 1, unit_price: '', discount_pct: 0, ...this.defaults(this.state.type, this.state.contact) };
            this.renderLines();
        }));
        this.updateTotals();
    },

    readLines() {
        this.state.lines = [...this.el.querySelectorAll('#deLines tr')].map(tr => ({
            description: tr.querySelector('.l-desc').value.trim(),
            account_id: tr.querySelector('.l-acc').value,
            quantity: tr.querySelector('.l-qty').value === '' ? 1 : Number(tr.querySelector('.l-qty').value),
            unit_price: tr.querySelector('.l-price').value,
            discount_pct: Number(tr.querySelector('.l-disc').value || 0),
            tax_code: tr.querySelector('.l-tax').value,
        }));
        return this.state.lines;
    },

    /** Mirrors Ledger::priceLines so the preview matches what will be posted. */
    price(l, inclusive) {
        const tc = this.state.codes.find(c => c.code === l.tax_code) || { rate: 0, vat_type: 'no_vat' };
        const rate = Number(tc.rate);
        const amount = r2(Number(l.quantity || 0) * Number(l.unit_price || 0) * (1 - Number(l.discount_pct || 0) / 100));
        if (tc.vat_type.startsWith('rc_')) return { net: amount, vat: 0, rc: r2(amount * rate / 100), rate, tc };
        if (inclusive && rate > 0) { const net = r2(amount / (1 + rate / 100)); return { net, vat: r2(amount - net), rc: 0, rate, tc }; }
        return { net: amount, vat: r2(amount * rate / 100), rc: 0, rate, tc };
    },

    updateTotals() {
        const lines = this.readLines();
        const incl = this.el.querySelector('#deIncl').checked;
        let sub = 0, vat = 0, rc = 0; const byRate = {};
        this.el.querySelectorAll('#deLines tr').forEach((tr, i) => {
            const p = this.price(lines[i], incl);
            sub += p.net; vat += p.vat; rc += p.rc;
            if (p.vat) byRate[p.rate] = (byRate[p.rate] || 0) + p.vat;
            tr.querySelector('.l-amt').textContent = fmt(incl ? p.net + p.vat : p.net);
        });
        sub = r2(sub); vat = r2(vat);
        const rates = Object.keys(byRate).sort((a, b) => b - a).map(r => `<div class="row-t"><span>VAT ${r}%</span><span>${fmt(r2(byRate[r]))}</span></div>`).join('');
        this.el.querySelector('#deTotals').innerHTML = `
            <div class="row-t"><span>Subtotal (net)</span><span>${fmt(sub)}</span></div>
            ${rates || '<div class="row-t"><span>VAT</span><span>0.00</span></div>'}
            <div class="row-t grand"><span>Total</span><span>${money(r2(sub + vat))}</span></div>
            ${rc ? `<div class="row-t small"><span>Reverse-charge VAT (self-assessed, not paid to supplier)</span><span>${fmt(r2(rc))}</span></div>` : ''}`;
    },

    payload(action) {
        const $ = s => this.el.querySelector(s);
        const c = window.jQuery ? jQuery(this.el).find('#deContact').val() : $('#deContact').value;
        const lines = this.readLines().filter(l => l.description || Number(l.unit_price));
        return {
            action, id: this.state.data?.document?.id || 0, doc_type: this.state.type,
            contact_id: c || '', bank_account_id: $('#deBank')?.value || '',
            issue_date: $('#deIssue').value, due_date: $('#deDue')?.value || '', reference: $('#deRef').value,
            notes: $('#deNotes').value, amounts_include_vat: $('#deIncl').checked ? 1 : 0, lines,
            related_id: this.state.data?.document?.related_id || '',
        };
    },

    async submit(action, btn) {
        const p = this.payload(action);
        if (!p.lines.length) { showToast('Add at least one line with an amount.', 'warning'); return; }
        await withBusy(btn, async () => {
            try {
                const d = await apiFetch('/api/acc-documents.php', { method: 'POST', body: p });
                showToast(action === 'post' ? `${DOC_LABELS[d.document.doc_type]} ${d.document.number} approved` : 'Draft saved');
                this.state.data = d;
                this.changed();
                if (action === 'post') this.renderView(); else this.renderEdit();
            } catch (e) { showToast(e.message, 'error'); }
        });
    },

    /* ---------- view mode ---------- */
    renderView() {
        const { data, banks } = this.state;
        const d = data.document;
        const dir = d.dir;
        const isBank = d.doc_type.startsWith('bank_');
        const overdue = d.status === 'posted' && d.due_date && d.due_date < LBX.today;
        this.el.querySelector('.modal-title').innerHTML = `${escHtml(d.label)} ${escHtml(d.number || '')} ${statusPill(d.status, overdue)}`;
        const lines = data.lines.map(l => `<tr>
            <td>${escHtml(l.description || '—')}<span class="sub">${escHtml(l.account_code + ' · ' + l.account_name)}</span></td>
            <td class="num">${fmt(l.quantity)}</td><td class="num">${fmt(l.unit_price)}</td><td class="num">${Number(l.discount_pct) ? fmt(l.discount_pct) + '%' : ''}</td>
            <td>${escHtml(l.tax_code)}</td>${numCell(l.net)}${numCell(l.vat)}</tr>`).join('');
        const pays = data.payments.map(p => `<tr class="${p.status === 'reversed' ? 'muted' : ''}">
            <td>${fmtD(p.date)}</td><td>${escHtml(p.bank_name)}</td><td>${escHtml(p.reference || '')}</td><td class="mono">${escHtml(p.journal_number || '')}</td>
            ${numCell(p.amount)}<td>${p.status === 'reversed' ? statusPill('reversed') : `<button class="btn btn-xs btn-outline-danger pay-rev" data-id="${p.id}">Reverse</button>`}</td></tr>`).join('');
        const canPay = !isBank && d.status === 'posted';
        this.el.querySelector('.modal-body').innerHTML = `
          <div class="row g-3">
            <div class="col-lg-8">
              <div class="row g-2 doc-meta">
                <div class="col-sm-6"><dt>${dir === 'sales' ? 'Customer' : 'Supplier'}</dt><dd>${escHtml(data.contact?.name || '—')}${data.contact?.vat_number ? `<span class="sub muted">${escHtml(data.contact.vat_number)}</span>` : ''}</dd></div>
                ${isBank ? `<div class="col-sm-6"><dt>Account</dt><dd>${escHtml(data.bank ? data.bank.code + ' · ' + data.bank.name : '')}</dd></div>` : ''}
                <div class="col-6 col-sm-3"><dt>Date</dt><dd>${fmtD(d.issue_date)}</dd></div>
                ${isBank ? '' : `<div class="col-6 col-sm-3"><dt>Due</dt><dd class="${overdue ? 'text-warning' : ''}">${fmtD(d.due_date)}</dd></div>`}
                <div class="col-6 col-sm-3"><dt>Reference</dt><dd>${escHtml(d.reference || '—')}</dd></div>
                <div class="col-6 col-sm-3"><dt>Journal</dt><dd>${data.journal_number ? `<a href="#" class="jv-link mono" data-id="${d.journal_id}">${escHtml(data.journal_number)}</a>` : '—'}</dd></div>
                ${data.related ? `<div class="col-6 col-sm-3"><dt>Relates to</dt><dd><a href="#" class="doc-link" data-id="${data.related.id}">${escHtml(data.related.number)}</a></dd></div>` : ''}
                ${data.credit_notes.length ? `<div class="col-12"><dt>Credit notes</dt><dd>${data.credit_notes.map(c => `<a href="#" class="doc-link me-2" data-id="${c.id}">${escHtml(c.number || 'Draft')}</a>`).join('')}</dd></div>` : ''}
              </div>
              <div class="table-wrap mt-2"><table class="data-table"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Disc</th><th>VAT</th><th class="num">Net</th><th class="num">VAT</th></tr></thead><tbody>${lines}</tbody></table></div>
              ${d.notes ? `<div class="section-title">Notes</div><div style="white-space:pre-wrap">${escHtml(d.notes)}</div>` : ''}
            </div>
            <div class="col-lg-4">
              <div class="card"><div class="card-body">
                <div class="doc-totals" style="max-width:none">
                  <div class="row-t"><span>Subtotal</span><span>${fmt(d.subtotal)}</span></div>
                  <div class="row-t"><span>VAT</span><span>${fmt(d.vat_total)}</span></div>
                  <div class="row-t grand"><span>Total</span><span>${money(d.total)}</span></div>
                  ${isBank ? '' : `<div class="row-t"><span>Paid</span><span>${fmt(d.amount_paid)}</span></div>
                  <div class="row-t grand"><span>Outstanding</span><span>${money(d.status === 'void' ? 0 : d.outstanding)}</span></div>`}
                </div>
                ${canPay ? `<div class="section-title">Record ${d.doc_type === 'sales_invoice' || d.doc_type === 'purchase_credit' ? 'money received' : 'money paid'}</div>
                  <div class="row g-2">
                    <div class="col-6"><input type="date" class="form-control" id="pDate" value="${LBX.today}"></div>
                    <div class="col-6"><input type="number" step="0.01" class="form-control num" id="pAmt" value="${d.outstanding}"></div>
                    <div class="col-12"><select class="form-select" id="pBank">${Books.bankOptions(banks, banks[0]?.id)}</select></div>
                    <div class="col-12"><input class="form-control" id="pRef" placeholder="Reference (optional)" maxlength="120"></div>
                    <div class="col-12"><button class="btn btn-success w-100" id="pSave"><i class="bi bi-cash-coin"></i>Record payment</button></div>
                  </div>` : ''}
              </div></div>
            </div>
          </div>
          ${data.payments.length ? `<div class="section-title">Payments</div><div class="table-wrap"><table class="data-table"><thead><tr><th>Date</th><th>Account</th><th>Reference</th><th>Journal</th><th class="num">Amount</th><th></th></tr></thead><tbody>${pays}</tbody></table></div>` : ''}`;

        const foot = this.el.querySelector('.modal-footer');
        foot.innerHTML = `
          ${d.status !== 'void' ? '<button class="btn btn-outline-danger me-auto" id="dvVoid"><i class="bi bi-x-octagon"></i>Void</button>' : '<span class="me-auto"></span>'}
          ${(d.doc_type === 'sales_invoice' || d.doc_type === 'purchase_bill') && d.status !== 'void' ? '<button class="btn btn-outline-secondary" id="dvCredit"><i class="bi bi-arrow-return-left"></i>Credit note</button>' : ''}
          ${dir === 'sales' && !isBank ? `<a class="btn btn-outline-primary" href="/accounting/print.php?id=${d.id}" target="_blank" rel="noopener"><i class="bi bi-printer"></i>Print / PDF</a>` : ''}
          <button class="btn btn-secondary" data-bs-dismiss="modal">Close</button>`;

        const q = s => this.el.querySelector(s);
        this.el.querySelectorAll('.jv-link').forEach(a => a.addEventListener('click', e => { e.preventDefault(); this.close(); JournalView.open(a.dataset.id); }));
        this.el.querySelectorAll('.doc-link').forEach(a => a.addEventListener('click', e => { e.preventDefault(); this.open({ id: a.dataset.id }); }));
        q('#pSave')?.addEventListener('click', e => withBusy(e.currentTarget, async () => {
            try {
                this.state.data = await apiFetch('/api/acc-documents.php', { method: 'POST', body: { action: 'payment', id: d.id, date: q('#pDate').value, amount: q('#pAmt').value, bank_account_id: q('#pBank').value, reference: q('#pRef').value } });
                showToast('Payment recorded'); this.changed(); this.renderView();
            } catch (err) { showToast(err.message, 'error'); }
        }));
        this.el.querySelectorAll('.pay-rev').forEach(b => b.addEventListener('click', async e => {
            if (!await Books.confirm('Reverse this payment? A reversing journal is posted and the document becomes unpaid again.', { ok: 'Reverse payment', danger: true })) return;
            await withBusy(e.currentTarget, async () => {
                try { this.state.data = await apiFetch('/api/acc-documents.php', { method: 'POST', body: { action: 'reverse_payment', payment_id: b.dataset.id } }); showToast('Payment reversed'); this.changed(); this.renderView(); }
                catch (err) { showToast(err.message, 'error'); }
            });
        }));
        q('#dvVoid')?.addEventListener('click', async e => {
            const msg = `Void ${d.label.toLowerCase()} ${d.number}? Its journal${data.payments.some(p => p.status === 'posted') ? ' and payments' : ''} will be reversed. The number stays used so your sequence has no gaps.`;
            if (!await Books.confirm(msg, { ok: 'Void', danger: true })) return;
            await withBusy(e.currentTarget, async () => {
                try { this.state.data = await apiFetch('/api/acc-documents.php', { method: 'POST', body: { action: 'void', id: d.id } }); showToast('Document voided'); this.changed(); this.renderView(); }
                catch (err) { showToast(err.message, 'error'); }
            });
        });
        q('#dvCredit')?.addEventListener('click', e => withBusy(e.currentTarget, async () => {
            try {
                const res = await apiFetch('/api/acc-documents.php', { method: 'POST', body: { action: 'credit_note', id: d.id } });
                showToast('Draft credit note created — review and approve it');
                this.state.data = res; this.state.opts = { id: res.id }; this.changed(); this.renderEdit();
            } catch (err) { showToast(err.message, 'error'); }
        }));
    },
};
