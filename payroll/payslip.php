<?php
/** Printable payslips: one employee (?employee=) or every employee on the run, one per page. */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/books.php';
if (($_SESSION['user']['role'] ?? '') !== 'admin') { http_response_code(403); exit('Administrators only.'); }

$pdo = getDb();
$P = payroll();
try { $run = $P->run((int)($_GET['run'] ?? 0)); } catch (Throwable $e) { http_response_code(404); exit('Payroll run not found.'); }
$sql = 'SELECT l.*, e.* , l.id line_id FROM pr_run_lines l JOIN pr_employees e ON e.id = l.employee_id WHERE l.run_id = ?';
$args = [$run['id']];
if (!empty($_GET['employee'])) { $sql .= ' AND e.id = ?'; $args[] = (int)$_GET['employee']; }
$st = $pdo->prepare($sql . ' ORDER BY e.last_name, e.first_name');
$st->execute($args);
$lines = $st->fetchAll(PDO::FETCH_ASSOC);
$s = $pdo->query("SELECT key, value FROM settings WHERE key IN ('APP_COMPANY','COMPANY_ADDRESS','COMPANY_LOGO','PAYROLL_EMPLOYER_SI_NO','PAYROLL_EMPLOYER_TIC','ACC_TIC')")->fetchAll(PDO::FETCH_KEY_PAIR);
$year = (int)substr($run['period'], 0, 4);
$employerTic = ($s['PAYROLL_EMPLOYER_TIC'] ?? '') ?: ($s['ACC_TIC'] ?? '');
$company = ($s['APP_COMPANY'] ?? '') ?: (getAppConfig()['app']['company_name'] ?? '');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2, '.', ',');
$period = date('F Y', strtotime($run['period'] . '-01'));
$label = $run['run_type'] === 'thirteenth' ? "13th salary {$year}" : $period;

/** Year-to-date up to and including this run (approved runs, plus this one). */
function slip_ytd(PDO $pdo, array $run, array $emp): array
{
    $st = $pdo->prepare("SELECT COALESCE(SUM(l.gross),0) gross, COALESCE(SUM(l.income_tax),0) tax, COALESCE(SUM(l.si_employee),0) si,
                                COALESCE(SUM(l.gesy_employee),0) gesy, COALESCE(SUM(l.net_pay),0) net
                         FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id
                         WHERE l.employee_id = ? AND substr(r.period,1,4) = ? AND (r.id = ? OR (r.status IN ('approved','paid') AND (r.period < ? OR (r.period = ? AND r.id < ?))))");
    $st->execute([$emp['employee_id'], substr($run['period'], 0, 4), $run['id'], $run['period'], $run['period'], $run['id']]);
    return $st->fetch(PDO::FETCH_ASSOC);
}
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Payslips <?= $h($label) ?></title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font: 12.5px/1.5 Inter, system-ui, -apple-system, "Segoe UI", sans-serif; color: #0f172a; background: #f1f5f9; }
  .slip { background: #fff; max-width: 210mm; margin: 20px auto; padding: 14mm; box-shadow: 0 4px 24px rgba(15,23,42,.08); page-break-after: always; }
  .slip:last-child { page-break-after: auto; }
  .top { display: flex; justify-content: space-between; gap: 20px; border-bottom: 2px solid #0f172a; padding-bottom: 10px; margin-bottom: 14px; }
  .co { font-weight: 700; font-size: 15px; }
  .muted { color: #64748b; }
  h1 { margin: 0; font-size: 20px; color: #4f46e5; text-align: right; }
  .grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 4px 20px; margin-bottom: 14px; }
  .grid div span { display: block; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; color: #64748b; }
  .cols { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 10px; text-transform: uppercase; letter-spacing: .6px; color: #64748b; border-bottom: 1px solid #0f172a; padding: 5px 4px; }
  td { padding: 5px 4px; border-bottom: 1px solid #e2e8f0; }
  .r { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
  tr.t td { font-weight: 700; border-top: 1px solid #0f172a; border-bottom: 0; }
  .net { margin-top: 16px; display: flex; justify-content: space-between; align-items: center; background: #eef2ff; border-radius: 8px; padding: 12px 16px; font-size: 16px; font-weight: 700; }
  .small { font-size: 11px; }
  .toolbar { max-width: 210mm; margin: 16px auto 0; display: flex; justify-content: flex-end; gap: 8px; }
  .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; cursor: pointer; text-decoration: none; }
  .toolbar .primary { background: #4f46e5; color: #fff; border-color: #4f46e5; }
  .draft { color: #b45309; font-weight: 700; }
  @media print { body { background: #fff; } .slip { margin: 0; box-shadow: none; padding: 0; } .toolbar { display: none; } @page { size: A4; margin: 14mm; } }
  @media (max-width: 640px) { .slip { margin: 0; padding: 16px; } .cols, .grid { grid-template-columns: 1fr; } .top { flex-direction: column; } h1 { text-align: left; } }
</style></head><body>
<div class="toolbar"><a href="/payroll/run.php?id=<?= (int)$run['id'] ?>">Back to run</a><button class="primary" onclick="window.print()">Print / Save as PDF</button></div>
<?php if (!$lines): ?><div class="slip">No employees on this run.</div><?php endif; ?>
<?php foreach ($lines as $l):
    $ytd = slip_ytd($pdo, $run, $l);
    $earn = array_filter(['Basic salary' => $l['basic'], 'Allowances' => $l['allowance'], 'Overtime' => $l['overtime'], 'Bonus' => $l['bonus'], 'Other taxable pay' => $l['other_taxable']], fn($v) => (float)$v != 0);
    if ($run['run_type'] === 'thirteenth') $earn = ['13th salary' => $l['basic']] + array_diff_key($earn, ['Basic salary' => 1]);
    $ded = array_filter(['Social Insurance' => $l['si_employee'], 'GESY (General Healthcare System)' => $l['gesy_employee'], 'Provident fund' => $l['pf_employee'],
                         'Income tax (PAYE)' => $l['income_tax'], 'Other deductions' => $l['other_deduction']], fn($v) => (float)$v != 0);
    $er = array_filter(['Social Insurance' => $l['si_employer'], 'Redundancy Fund' => $l['redundancy'], 'HRDA levy' => $l['hrda'], 'Holiday Fund' => $l['holiday_fund'],
                        'Social Cohesion Fund' => $l['scf'], 'GESY' => $l['gesy_employer'], 'Provident fund' => $l['pf_employer']], fn($v) => (float)$v != 0);
?>
<div class="slip">
  <div class="top">
    <div><div class="co"><?= $h($company) ?></div><div class="muted" style="white-space:pre-line"><?= $h($s['COMPANY_ADDRESS'] ?? '') ?></div>
      <div class="muted small"><?= !empty($s['PAYROLL_EMPLOYER_SI_NO']) ? 'Employer SI no. ' . $h($s['PAYROLL_EMPLOYER_SI_NO']) : '' ?><?= $employerTic !== '' ? ' · TIC ' . $h($employerTic) : '' ?></div></div>
    <div><h1>Payslip</h1><div style="text-align:right"><strong><?= $h($label) ?></strong><br><span class="muted">Paid <?= $h(date('d/m/Y', strtotime($run['pay_date']))) ?></span>
      <?php if ($run['status'] === 'draft'): ?><br><span class="draft">DRAFT — not approved</span><?php endif; ?></div></div>
  </div>
  <div class="grid">
    <div><span>Employee</span><strong><?= $h($l['first_name'] . ' ' . $l['last_name']) ?></strong></div>
    <div><span>Employee code</span><?= $h($l['code']) ?></div>
    <div><span>Position</span><?= $h($l['position'] ?: '—') ?></div>
    <div><span>Social Insurance no.</span><?= $h($l['si_number'] ?: '—') ?></div>
    <div><span>Tax ID (TIC)</span><?= $h($l['tic'] ?: '—') ?></div>
    <div><span>ID / ARC</span><?= $h($l['id_number'] ?: '—') ?></div>
  </div>
  <div class="cols">
    <table><thead><tr><th>Earnings</th><th class="r">Amount</th></tr></thead><tbody>
      <?php foreach ($earn as $k => $v): ?><tr><td><?= $h($k) ?></td><td class="r"><?= $m($v) ?></td></tr><?php endforeach; ?>
      <tr class="t"><td>Gross pay</td><td class="r"><?= $m($l['gross']) ?></td></tr>
      <?php if ((float)$l['reimbursement']): ?><tr><td>Expenses repaid (not taxable)</td><td class="r"><?= $m($l['reimbursement']) ?></td></tr><?php endif; ?>
    </tbody></table>
    <table><thead><tr><th>Deductions</th><th class="r">Amount</th></tr></thead><tbody>
      <?php foreach ($ded as $k => $v): ?><tr><td><?= $h($k) ?></td><td class="r"><?= $m($v) ?></td></tr><?php endforeach; ?>
      <tr class="t"><td>Total deductions</td><td class="r"><?= $m(array_sum($ded)) ?></td></tr>
    </tbody></table>
  </div>
  <div class="net"><span>Net pay</span><span>€ <?= $m($l['net_pay']) ?></span></div>
  <div class="small muted" style="margin-top:6px"><?= $l['iban'] ? 'Paid to IBAN ' . $h(substr($l['iban'], 0, 4) . ' •••• ' . substr($l['iban'], -4)) : '' ?></div>
  <div class="cols" style="margin-top:16px">
    <table><thead><tr><th>Year to date <?= $year ?></th><th class="r">Amount</th></tr></thead><tbody>
      <tr><td>Gross pay</td><td class="r"><?= $m($ytd['gross']) ?></td></tr>
      <tr><td>Social Insurance</td><td class="r"><?= $m($ytd['si']) ?></td></tr>
      <tr><td>GESY</td><td class="r"><?= $m($ytd['gesy']) ?></td></tr>
      <tr><td>Income tax</td><td class="r"><?= $m($ytd['tax']) ?></td></tr>
      <tr><td>Net pay</td><td class="r"><?= $m($ytd['net']) ?></td></tr>
    </tbody></table>
    <table><thead><tr><th>Employer contributions (for information)</th><th class="r">Amount</th></tr></thead><tbody>
      <?php foreach ($er as $k => $v): ?><tr><td><?= $h($k) ?></td><td class="r"><?= $m($v) ?></td></tr><?php endforeach; ?>
      <tr class="t"><td>Total</td><td class="r"><?= $m(array_sum($er)) ?></td></tr>
    </tbody></table>
  </div>
</div>
<?php endforeach; ?>
</body></html>
