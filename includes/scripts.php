<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
<script>
// ── Sidebar ───────────────────────────────────────────────────────────────
const sidebar = document.getElementById('sidebar');
const overlay = document.getElementById('sidebarOverlay');
document.getElementById('sidebarToggle')?.addEventListener('click', () => {
    sidebar.classList.add('open'); overlay.classList.add('show');
});
['sidebarClose','sidebarOverlay'].forEach(id =>
    document.getElementById(id)?.addEventListener('click', () => {
        sidebar.classList.remove('open'); overlay.classList.remove('show');
    })
);

// ── Theme toggle (data-theme drives our CSS, data-bs-theme drives Bootstrap) ──
function applyTheme(t) {
    document.documentElement.setAttribute('data-theme', t);
    document.documentElement.setAttribute('data-bs-theme', t);
    const icon = document.getElementById('themeIcon');
    if (icon) icon.className = t === 'dark' ? 'bi bi-sun' : 'bi bi-moon';
}
(function() {
    let saved = 'dark';
    try { saved = localStorage.getItem('lumenTheme') || 'dark'; } catch (e) {}
    applyTheme(saved);
})();

document.getElementById('themeToggle')?.addEventListener('click', () => {
    const next = (document.documentElement.getAttribute('data-theme') || 'dark') === 'dark' ? 'light' : 'dark';
    applyTheme(next);
    try { localStorage.setItem('lumenTheme', next); } catch (e) {}
});

// ── Collapsible sidebar groups ────────────────────────────────────────────
document.querySelectorAll('.nav-group-toggle').forEach(btn => {
    btn.addEventListener('click', () => {
        const grp = btn.closest('.nav-group');
        grp.classList.toggle('collapsed');
        btn.setAttribute('aria-expanded', grp.classList.contains('collapsed') ? 'false' : 'true');
        try {
            const state = JSON.parse(localStorage.getItem('lumenNav') || '{}');
            state[grp.dataset.group] = grp.classList.contains('collapsed') ? 0 : 1;
            localStorage.setItem('lumenNav', JSON.stringify(state));
        } catch (e) {}
    });
});
(function() {
    try {
        const state = JSON.parse(localStorage.getItem('lumenNav') || '{}');
        document.querySelectorAll('.nav-group').forEach(g => {
            if (g.classList.contains('has-active')) return; // the current section always stays open
            if (state[g.dataset.group] === 0) g.classList.add('collapsed');
            if (state[g.dataset.group] === 1) g.classList.remove('collapsed');
        });
    } catch (e) {}
})();

// ── Global toast ──────────────────────────────────────────────────────────
function showToast(msg, type = 'success') {
    let wrap = document.getElementById('toastWrap');
    if (!wrap) {
        wrap = document.createElement('div');
        wrap.id = 'toastWrap';
        wrap.className = 'toast-container position-fixed bottom-0 end-0 p-3';
        wrap.style.zIndex = 9999;
        document.body.appendChild(wrap);
    }
    const id   = 'toast_' + Date.now();
    const icon = type === 'success' ? 'bi-check-circle-fill'
               : type === 'warning' ? 'bi-exclamation-triangle-fill'
               : 'bi-x-circle-fill';
    wrap.insertAdjacentHTML('beforeend', `
        <div id="${id}" class="toast app-toast toast-${type}" role="alert">
            <div class="toast-body d-flex align-items-center gap-2">
                <i class="bi ${icon}"></i><span>${escHtml(msg)}</span>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="toast"></button>
            </div>
        </div>`);
    bootstrap.Toast.getOrCreateInstance(document.getElementById(id), {delay:4000}).show();
}

function escHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}
const fmt = n => Number(n || 0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});

// JSON API helper: throws Error(message) on HTTP error or {error} payloads.
async function apiFetch(url, opts = {}) {
    const o = Object.assign({ headers: {} }, opts);
    o.headers['X-Requested-With'] = 'LumenBooks';
    if (o.body && typeof o.body !== 'string' && !(o.body instanceof FormData)) {
        o.body = JSON.stringify(o.body);
        o.headers['Content-Type'] = 'application/json';
    }
    const res = await fetch(url, o);
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('Server returned an invalid response (' + res.status + ')'); }
    if (!res.ok || data.error) throw new Error(data.error || ('Request failed (' + res.status + ')'));
    return data;
}

// Busy state for buttons during async work
async function withBusy(btn, fn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>' + btn.textContent.trim();
    try { return await fn(); }
    finally { btn.disabled = false; btn.innerHTML = orig; }
}

const todayISO = () => { const d = new Date(); d.setMinutes(d.getMinutes() - d.getTimezoneOffset()); return d.toISOString().slice(0, 10); };
</script>
