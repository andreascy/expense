<?php
/**
 * Page shell for the accounting and payroll screens.
 *   page_open('Sales', 'Invoices and credit notes', 'acc-sales', $actionsHtml);
 *   ... page body ...
 *   page_close(['/assets/js/books.js']);
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/books.php';

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function is_admin(): bool
{
    return ($_SESSION['user']['role'] ?? '') === 'admin';
}

function require_admin_page(): void
{
    if (!is_admin()) {
        http_response_code(403);
        page_open('Access denied', '', '');
        echo '<div class="card"><div class="card-body text-center py-5"><i class="bi bi-shield-lock" style="font-size:2rem;color:var(--text-3)"></i>'
           . '<p class="mt-2 mb-0">This page is for administrators.</p></div></div>';
        page_close();
        exit;
    }
}

function page_open(string $title, string $subtitle, string $active, string $actions = ''): void
{
    $pageTitle = $title;
    $pageSubtitle = $subtitle;
    $activePage = $active;
    $topbarActions = $actions;
    include __DIR__ . '/head.php';
    echo '<div class="app-layout">';
    include __DIR__ . '/sidebar.php';
    echo '<div class="main-content">';
    include __DIR__ . '/topbar.php';
    echo '<div class="page-body">';
}

function page_close(array $scripts = [], string $inline = ''): void
{
    echo '</div></div></div>';
    include __DIR__ . '/scripts.php';
    $cfg = getAppConfig();
    $boot = [
        'currency' => $cfg['app']['currency'] ?? 'EUR',
        'isAdmin'  => is_admin(),
        'today'    => date('Y-m-d'),
        'vatRegistered' => ledger()->setting('ACC_VAT_REGISTERED', '1') === '1',
    ];
    echo '<script>window.LB = ' . json_encode($boot, JSON_UNESCAPED_UNICODE) . ';</script>';
    foreach ($scripts as $s) {
        $v = is_file(__DIR__ . '/..' . $s) ? filemtime(__DIR__ . '/..' . $s) : 1;
        echo '<script src="' . h($s) . '?v=' . $v . '"></script>';
    }
    if ($inline !== '') echo $inline;
    echo '</body></html>';
}
