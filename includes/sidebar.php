<?php
$currentUser = $_SESSION['user'] ?? ['name' => 'User', 'email' => '', 'role' => 'user'];
$activePage  = $activePage ?? '';
$initials    = strtoupper(substr(implode('', array_map(fn($w) => $w[0], explode(' ', trim($currentUser['name'])))), 0, 2));

$companyName = 'LumenBooks';
$companyLogo = '';
try {
    require_once __DIR__ . '/../config/database.php';
    $s = getDb()->query("SELECT key, value FROM settings WHERE key IN ('APP_COMPANY','COMPANY_LOGO')")->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!empty($s['APP_COMPANY'])) $companyName = $s['APP_COMPANY'];
    if (!empty($s['COMPANY_LOGO'])) $companyLogo = $s['COMPANY_LOGO'];
} catch (Throwable $e) {}

$isAdmin = ($currentUser['role'] ?? '') === 'admin';

$sapEnabled = true;
try {
    $v = getDb()->query("SELECT value FROM settings WHERE key = 'MODULE_SAP'")->fetchColumn();
    if ($v !== false && $v !== null) $sapEnabled = $v === '1';
} catch (Throwable $e) {}

$navGroups = [
    [
        'key' => 'accounting', 'label' => 'Accounting', 'icon' => 'bi-journal-bookmark',
        'items' => [
            ['id'=>'acc-overview',  'label'=>'Overview',          'icon'=>'bi-speedometer2',            'href'=>'/accounting/index.php'],
            ['id'=>'acc-sales',     'label'=>'Sales',             'icon'=>'bi-receipt',                 'href'=>'/accounting/documents.php?kind=sales'],
            ['id'=>'acc-purchases', 'label'=>'Purchases',         'icon'=>'bi-file-earmark-arrow-down', 'href'=>'/accounting/documents.php?kind=purchases'],
            ['id'=>'acc-banking',   'label'=>'Banking',           'icon'=>'bi-bank',                    'href'=>'/accounting/banking.php'],
            ['id'=>'acc-contacts',  'label'=>'Contacts',          'icon'=>'bi-person-lines-fill',       'href'=>'/accounting/contacts.php'],
            ['id'=>'acc-vat',       'label'=>'VAT',               'icon'=>'bi-percent',                 'href'=>'/accounting/vat.php'],
            ['id'=>'acc-reports',   'label'=>'Reports',           'icon'=>'bi-bar-chart-line',          'href'=>'/accounting/reports.php'],
            ['id'=>'acc-journals',  'label'=>'Journals',          'icon'=>'bi-journal-text',            'href'=>'/accounting/journals.php'],
            ['id'=>'acc-accounts',  'label'=>'Chart of accounts', 'icon'=>'bi-diagram-3',               'href'=>'/accounting/accounts.php'],
        ],
    ],
    [
        'key' => 'payroll', 'label' => 'Payroll', 'icon' => 'bi-people', 'adminOnly' => true,
        'items' => [
            ['id'=>'pr-runs',       'label'=>'Payroll runs',      'icon'=>'bi-calendar2-check',         'href'=>'/payroll/runs.php'],
            ['id'=>'pr-employees',  'label'=>'Employees',         'icon'=>'bi-person-badge',            'href'=>'/payroll/employees.php'],
            ['id'=>'pr-reports',    'label'=>'Payroll reports',   'icon'=>'bi-file-earmark-spreadsheet','href'=>'/payroll/reports.php'],
        ],
    ],
    [
        'key' => 'sap', 'label' => 'SAP Business One', 'icon' => 'bi-hdd-network', 'hidden' => !$sapEnabled,
        'items' => [
            ['id'=>'dashboard',         'label'=>'SAP dashboard',     'icon'=>'bi-grid-1x2',          'href'=>'/pages/dashboard.php'],
            ['id'=>'expense',           'label'=>'Expense entry',     'icon'=>'bi-receipt-cutoff',    'href'=>'/index.php'],
            ['id'=>'je',                'label'=>'Journal entry',     'icon'=>'bi-journal-plus',      'href'=>'/pages/journal-entry.php'],
            ['id'=>'quotation',         'label'=>'Quotations',        'icon'=>'bi-file-earmark-text', 'href'=>'/pages/sales.php?type=quotation'],
            ['id'=>'order',             'label'=>'Sales orders',      'icon'=>'bi-bag-check',         'href'=>'/pages/sales.php?type=order'],
            ['id'=>'invoice',           'label'=>'AR invoices',       'icon'=>'bi-receipt',           'href'=>'/pages/sales.php?type=invoice'],
            ['id'=>'payments',          'label'=>'Incoming payments', 'icon'=>'bi-cash-stack',        'href'=>'/pages/payments.php'],
            ['id'=>'items',             'label'=>'Items',             'icon'=>'bi-box-seam',          'href'=>'/pages/items.php'],
            ['id'=>'inventory',         'label'=>'Inventory',         'icon'=>'bi-boxes',             'href'=>'/pages/inventory.php'],
            ['id'=>'business-partners', 'label'=>'Business partners', 'icon'=>'bi-people-fill',       'href'=>'/pages/business-partners.php'],
        ],
    ],
    [
        'key' => 'settings', 'label' => 'Settings', 'icon' => 'bi-gear', 'adminOnly' => true,
        'items' => [
            ['id'=>'company-setup', 'label'=>'Company',             'icon'=>'bi-building',      'href'=>'/pages/company-setup.php'],
            ['id'=>'acc-settings',  'label'=>'Accounting & VAT',    'icon'=>'bi-sliders',       'href'=>'/accounting/settings.php'],
            ['id'=>'pr-settings',   'label'=>'Payroll rates',       'icon'=>'bi-calculator',    'href'=>'/payroll/settings.php'],
            ['id'=>'users',         'label'=>'Users',               'icon'=>'bi-person-gear',   'href'=>'/pages/users.php'],
            ['id'=>'accounts',      'label'=>'SAP account setup',   'icon'=>'bi-diagram-2',     'href'=>'/pages/accounts-setup.php', 'sap' => true],
            ['id'=>'sap',           'label'=>'SAP connection',      'icon'=>'bi-gear-wide',     'href'=>'/pages/sap-setup.php',      'sap' => true],
        ],
    ],
];
?>
<div class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <div class="sidebar-logo">
            <?php if ($companyLogo): ?>
            <img src="/<?= htmlspecialchars($companyLogo) ?>" id="sidebarLogo" class="company-logo-img" alt="Logo">
            <?php else: ?>
            <img src="/assets/img/logo.svg" class="sidebar-logo-icon" id="sidebarLogo" alt="LumenBooks" style="width:36px;height:36px;background:none;padding:0">
            <?php endif; ?>
            <div class="sidebar-logo-text">
                <span class="logo-name">LumenBooks</span>
                <span class="logo-sub"><?= htmlspecialchars($companyName) ?></span>
            </div>
        </div>
        <button class="sidebar-close d-xl-none" id="sidebarClose"><i class="bi bi-x-lg"></i></button>
    </div>

    <nav class="sidebar-nav">
        <?php foreach ($navGroups as $group):
            if (!empty($group['adminOnly']) && !$isAdmin) continue;
            if (!empty($group['hidden'])) continue;
            $items = array_filter($group['items'], fn($i) => empty($i['sap']) || $sapEnabled);
            $hasActive = (bool)array_filter($items, fn($i) => $i['id'] === $activePage);
        ?>
        <div class="nav-group<?= $hasActive ? ' has-active' : '' ?>" data-group="<?= htmlspecialchars($group['key']) ?>">
            <button type="button" class="nav-group-toggle" aria-expanded="true">
                <span><?= htmlspecialchars($group['label']) ?></span><i class="bi bi-chevron-down chev"></i>
            </button>
            <div class="nav-group-items">
            <?php foreach ($items as $item): ?>
            <a href="<?= htmlspecialchars($item['href']) ?>" class="nav-item <?= $activePage === $item['id'] ? 'active' : '' ?>">
                <i class="bi <?= $item['icon'] ?> nav-icon"></i>
                <span><?= htmlspecialchars($item['label']) ?></span>
                <?php if ($activePage === $item['id']): ?><span class="nav-active-dot"></span><?php endif; ?>
            </a>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
        <div class="user-card">
            <div class="user-avatar"><?= htmlspecialchars($initials) ?></div>
            <div class="user-info">
                <div class="user-name"><?= htmlspecialchars($currentUser['name']) ?></div>
                <div class="user-role"><?= ucfirst($currentUser['role'] ?? 'user') ?></div>
            </div>
            <a href="/logout.php" class="logout-btn" title="Logout"><i class="bi bi-box-arrow-right"></i></a>
        </div>
    </div>
</div>
<div class="sidebar-overlay d-xl-none" id="sidebarOverlay"></div>
