<?php
/**
 * Annual employee remuneration certificate (the information on form TD63),
 * one per employee per page. The official form is issued through the Tax
 * Department; this sheet gives each employee the figures for their return.
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/books.php';
if (($_SESSION['user']['role'] ?? '') !== 'admin') { http_response_code(403); exit('Administrators only.'); }

$pdo = getDb();
$year = (int)($_GET['year'] ?? date('Y'));
$yearParams = payroll()->params($year)['params'];
$rows = payroll()->annual($year, !empty($_GET['employee']) ? (int)$_GET['employee'] : null);
$s = $pdo->query("SELECT key, value FROM settings WHERE key IN ('APP_COMPANY','COMPANY_ADDRESS','PAYROLL_EMPLOYER_SI_NO','PAYROLL_EMPLOYER_TIC','ACC_TIC','ACC_REG_NUMBER')")->fetchAll(PDO::FETCH_KEY_PAIR);
$employerTic = ($s['PAYROLL_EMPLOYER_TIC'] ?? '') ?: ($s['ACC_TIC'] ?? '');
$company = ($s['APP_COMPANY'] ?? '') ?: (getAppConfig()['app']['company_name'] ?? '');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2, '.', ',');
$d = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '';
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>TD63 <?= $year ?></title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font: 12.5px/1.55 Inter, system-ui, -apple-system, "Segoe UI", sans-serif; color: #0f172a; background: #f1f5f9; }
  .page { background: #fff; max-width: 210mm; margin: 20px auto; padding: 16mm; box-shadow: 0 4px 24px rgba(15,23,42,.08); page-break-after: always; }
  .page:last-child { page-break-after: auto; }
  h1 { font-size: 18px; margin: 0; } .sub { color: #64748b; margin-bottom: 18px; }
  h2 { font-size: 11px; text-transform: uppercase; letter-spacing: .8px; color: #64748b; margin: 18px 0 6px; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; }
  .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 24px; }
  .grid div span { color: #64748b; display: inline-block; min-width: 160px; }
  table { width: 100%; border-collapse: collapse; margin-top: 4px; }
  td { padding: 6px 4px; border-bottom: 1px solid #e2e8f0; }
  td.r { text-align: right; font-variant-numeric: tabular-nums; width: 160px; }
  tr.t td { font-weight: 700; border-top: 2px solid #0f172a; }
  .note { margin-top: 20px; font-size: 11px; color: #64748b; }
  .sign { margin-top: 40px; display: flex; justify-content: space-between; gap: 40px; }
  .sign div { flex: 1; border-top: 1px solid #0f172a; padding-top: 4px; font-size: 11px; color: #64748b; }
  .toolbar { max-width: 210mm; margin: 16px auto 0; display: flex; justify-content: flex-end; gap: 8px; }
  .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; cursor: pointer; text-decoration: none; }
  .toolbar .primary { background: #4f46e5; color: #fff; border-color: #4f46e5; }
  @media print { body { background: #fff; } .page { margin: 0; box-shadow: none; padding: 0; } .toolbar { display: none; } @page { size: A4; margin: 16mm; } }
  @media (max-width: 640px) { .page { margin: 0; padding: 16px; } .grid { grid-template-columns: 1fr; } }
</style></head><body>
<div class="toolbar"><a href="/payroll/reports.php">Back</a><button class="primary" onclick="window.print()">Print / Save as PDF</button></div>
<?php if (!$rows): ?><div class="page">No approved payroll for <?= $year ?>.</div><?php endif; ?>
<?php foreach ($rows as $r):
    $from = max($r['start_date'], "$year-01-01");
    $to = $r['end_date'] && $r['end_date'] < "$year-12-31" ? $r['end_date'] : "$year-12-31";
    $o = $r['opening'] ?? null;
?>
<div class="page">
  <h1>Employee remuneration certificate — tax year <?= $year ?></h1>
  <div class="sub">Information corresponding to form TD63 (Certificate of emoluments and tax deducted)</div>
  <h2>Employer</h2>
  <div class="grid">
    <div><span>Name</span><?= $h($company) ?></div>
    <div><span>Tax ID (TIC)</span><?= $h($employerTic ?: '—') ?></div>
    <div><span>Employer SI number</span><?= $h(($s['PAYROLL_EMPLOYER_SI_NO'] ?? '') ?: '—') ?></div>
    <div><span>Registration no.</span><?= $h(($s['ACC_REG_NUMBER'] ?? '') ?: '—') ?></div>
    <div style="grid-column:1/-1"><span>Address</span><?= $h(($s['COMPANY_ADDRESS'] ?? '') ?: '—') ?></div>
  </div>
  <h2>Employee</h2>
  <div class="grid">
    <div><span>Name</span><strong><?= $h($r['first_name'] . ' ' . $r['last_name']) ?></strong></div>
    <div><span>Tax ID (TIC)</span><?= $h($r['tic'] ?: '—') ?></div>
    <div><span>ID card / ARC</span><?= $h($r['id_number'] ?: '—') ?></div>
    <div><span>Social Insurance no.</span><?= $h($r['si_number'] ?: '—') ?></div>
    <div><span>Position</span><?= $h($r['position'] ?: '—') ?></div>
    <div><span>Period of employment</span><?= $d($from) ?> – <?= $d($to) ?></div>
  </div>
  <h2>Remuneration and deductions (EUR)</h2>
  <table>
    <tr><td>Gross emoluments (salary, 13th salary, allowances, bonuses)</td><td class="r"><?= $m($r['gross']) ?></td></tr>
    <tr><td>Social Insurance contributions (employee)</td><td class="r"><?= $m($r['si_employee']) ?></td></tr>
    <tr><td>GESY contributions (employee)</td><td class="r"><?= $m($r['gesy_employee']) ?></td></tr>
    <tr><td>Provident fund contributions (employee)</td><td class="r"><?= $m($r['pf_employee']) ?></td></tr>
    <tr><td>Life insurance premiums declared</td><td class="r"><?= $m($r['life_insurance_annual']) ?></td></tr>
    <?php $td59 = CyprusPayroll::reformDeductions($r, $yearParams)['total']; if ($td59 > 0): ?>
    <tr><td>Deductions declared on T.D.59 (children, housing, green)</td><td class="r"><?= $m($td59) ?></td></tr>
    <?php endif; ?>
    <tr><td>First-employment exemption applied</td><td class="r"><?= $r['tax_exemption'] === 'none' ? 'None' : $h($r['tax_exemption']) . '%' ?></td></tr>
    <tr class="t"><td>Income tax deducted (PAYE)</td><td class="r"><?= $m($r['income_tax']) ?></td></tr>
  </table>
  <?php if ($o): ?>
  <p class="note">Pay earlier in <?= $year ?> recorded outside LumenBooks (not included above): gross <?= $m($o['gross']) ?>, income tax <?= $m($o['tax']) ?>, contributions <?= $m($o['contribs']) ?>. If that pay was from this employer, add it when completing the official form.</p>
  <?php endif; ?>
  <p class="note">Benefits in kind and exempt amounts (e.g. expense reimbursements of <?= $m($r['reimbursement']) ?>) are not included in gross emoluments. The employer's annual return (TD7) is submitted through the Tax Department's online portal.</p>
  <div class="sign"><div>Signature and stamp of employer</div><div>Date</div></div>
</div>
<?php endforeach; ?>
</body></html>
