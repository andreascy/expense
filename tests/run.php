<?php
/**
 * Engine tests for the ledger, reports and Cyprus payroll.
 * Run:  php tests/run.php
 */
require_once __DIR__ . '/../includes/errors.php';
require_once __DIR__ . '/../includes/books_schema.php';
require_once __DIR__ . '/../includes/Ledger.php';
require_once __DIR__ . '/../includes/AccountingReports.php';
require_once __DIR__ . '/../includes/CyprusPayroll.php';

$fails = 0; $passes = 0;
function eq(string $name, $actual, $expected, float $tol = 0.005): void
{
    global $fails, $passes;
    $ok = is_numeric($actual) && is_numeric($expected) ? abs((float)$actual - (float)$expected) < $tol : $actual === $expected;
    if ($ok) { $passes++; return; }
    $fails++;
    echo "FAIL  $name\n      expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
}
function throws(string $name, callable $fn, string $contains = ''): void
{
    global $fails, $passes;
    try { $fn(); } catch (UserError $e) {
        if ($contains === '' || str_contains($e->getMessage(), $contains)) { $passes++; return; }
        $fails++; echo "FAIL  $name\n      wrong message: {$e->getMessage()}\n"; return;
    }
    $fails++; echo "FAIL  $name\n      expected a UserError\n";
}

function freshDb(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT, updated_at TEXT NOT NULL DEFAULT (datetime('now')))");
    initBooksSchema($pdo);
    return $pdo;
}
function acc(PDO $pdo, string $code): int
{
    $st = $pdo->prepare('SELECT id FROM acc_accounts WHERE code = ?'); $st->execute([$code]); return (int)$st->fetchColumn();
}
function contact(PDO $pdo, string $name, string $kind, string $country = 'CY', string $vat = ''): int
{
    $pdo->prepare('INSERT INTO acc_contacts (name, kind, country, vat_number) VALUES (?,?,?,?)')->execute([$name, $kind, $country, $vat]);
    return (int)$pdo->lastInsertId();
}

// ═════════════════════════════ Ledger & reports ═════════════════════════════
$pdo = freshDb();
$L = new Ledger($pdo);
$R = new AccountingReports($pdo, $L);
$cust = contact($pdo, 'Limassol Traders Ltd', 'customer');
$eu   = contact($pdo, 'Athens GmbH', 'customer', 'DE', 'DE123456789');
$supp = contact($pdo, 'Nicosia Supplies', 'supplier');
$abroad = contact($pdo, 'Cloud Services IE', 'supplier', 'IE', 'IE9999999X');
$bank = acc($pdo, '1000');

// 1. Sales invoice: 1,000 + 19% VAT
$inv = $L->saveDraft(['doc_type' => 'sales_invoice', 'contact_id' => $cust, 'issue_date' => '2026-03-05', 'due_date' => '2026-04-04',
    'lines' => [['description' => 'Consulting', 'account_id' => acc($pdo, '4010'), 'quantity' => 10, 'unit_price' => 100, 'tax_code' => 'S19']]], 1);
$L->postDocument($inv, 1);
$d = $L->document($inv);
eq('invoice number assigned', $d['number'], 'INV-0001');
eq('invoice total', $d['total'], 1190);
eq('invoice status', $d['status'], 'posted');

// 2. Inclusive pricing: 119 including 19% VAT -> 100 net
$inc = $L->saveDraft(['doc_type' => 'sales_invoice', 'contact_id' => $cust, 'issue_date' => '2026-03-06', 'amounts_include_vat' => 1,
    'lines' => [['description' => 'Retail', 'account_id' => acc($pdo, '4000'), 'quantity' => 1, 'unit_price' => 119, 'tax_code' => 'S19']]], 1);
$L->postDocument($inc, 1);
$d = $L->document($inc);
eq('inclusive net', $d['subtotal'], 100); eq('inclusive vat', $d['vat_total'], 19); eq('inclusive total', $d['total'], 119);

// 3. Payment in full of invoice 1
$L->recordPayment($inv, '2026-03-20', $bank, 1190, 'TRF-1', 1);
eq('invoice paid', $L->document($inv)['status'], 'paid');
throws('overpayment rejected', fn() => $L->recordPayment($inc, '2026-03-20', $bank, 500, '', 1), 'more than the outstanding');

// 4. Purchase bill 500 + 19%
$bill = $L->saveDraft(['doc_type' => 'purchase_bill', 'contact_id' => $supp, 'issue_date' => '2026-03-10', 'due_date' => '2026-04-09', 'reference' => 'S-778',
    'lines' => [['description' => 'Stationery', 'account_id' => acc($pdo, '6030'), 'quantity' => 1, 'unit_price' => 500, 'tax_code' => 'P19']]], 1);
$L->postDocument($bill, 1);

// 5. Reverse-charge services from abroad: 200, VAT self-assessed 38
$rc = $L->saveDraft(['doc_type' => 'purchase_bill', 'contact_id' => $abroad, 'issue_date' => '2026-03-12',
    'lines' => [['description' => 'Hosting', 'account_id' => acc($pdo, '6130'), 'quantity' => 1, 'unit_price' => 200, 'tax_code' => 'RCS']]], 1);
$L->postDocument($rc, 1);
eq('reverse charge bill total excludes VAT', $L->document($rc)['total'], 200);

// 6. Credit note 100 + 19%
$cn = $L->saveDraft(['doc_type' => 'sales_credit', 'contact_id' => $cust, 'issue_date' => '2026-03-15', 'related_id' => $inc,
    'lines' => [['description' => 'Return', 'account_id' => acc($pdo, '4000'), 'quantity' => 1, 'unit_price' => 100, 'tax_code' => 'S19']]], 1);
$L->postDocument($cn, 1);
eq('credit note number', $L->document($cn)['number'], 'CN-0001');

// 7. EU supply of goods 300 (0%), then a second one that we void
$eug = $L->saveDraft(['doc_type' => 'sales_invoice', 'contact_id' => $eu, 'issue_date' => '2026-03-18',
    'lines' => [['description' => 'Goods to DE', 'account_id' => acc($pdo, '4000'), 'quantity' => 3, 'unit_price' => 100, 'tax_code' => 'EUG']]], 1);
$L->postDocument($eug, 1);
$eug2 = $L->saveDraft(['doc_type' => 'sales_invoice', 'contact_id' => $eu, 'issue_date' => '2026-03-19',
    'lines' => [['description' => 'Goods to DE', 'account_id' => acc($pdo, '4000'), 'quantity' => 1, 'unit_price' => 999, 'tax_code' => 'EUG']]], 1);
$L->postDocument($eug2, 1);
$L->voidDocument($eug2, 1);
eq('voided status', $L->document($eug2)['status'], 'void');

// 8. Bank spend with VAT, and a transfer
$sp = $L->saveDraft(['doc_type' => 'bank_spend', 'bank_account_id' => $bank, 'issue_date' => '2026-03-25',
    'lines' => [['description' => 'Fuel', 'account_id' => acc($pdo, '6060'), 'quantity' => 1, 'unit_price' => 59.50, 'tax_code' => 'P19']], 'amounts_include_vat' => 1], 1);
$L->postDocument($sp, 1);
eq('bank spend auto-paid', $L->document($sp)['status'], 'paid');
$L->transfer($bank, acc($pdo, '1050'), '2026-03-26', 200, 'Float', 1);

// VAT return Q1 2026
$v = $R->vatReturn('2026-01-01', '2026-03-31')['boxes'];
// Box 1: 190 + 19 - 19 (credit note) + 38 (reverse charge services) = 228
eq('VAT box 1', $v['1'], 228);
eq('VAT box 2', $v['2'], 0);
eq('VAT box 3', $v['3'], 228);
// Box 4: 95 (bill) + 38 (RC) + 9.50 (fuel) = 142.50
eq('VAT box 4', $v['4'], 142.50);
eq('VAT box 5', $v['5'], 85.50);
// Box 6: 1000 + 100 - 100 + 300 = 1300 (voided EU sale excluded)
eq('VAT box 6', $v['6'], 1300);
eq('VAT box 7', $v['7'], 750);
eq('VAT box 8A', $v['8A'], 300);
eq('VAT box 11B', $v['11B'], 200);
$vies = $R->vies('2026-01-01', '2026-03-31');
eq('VIES rows', count($vies), 1);
eq('VIES goods value', $vies[0]['goods'], 300);

// Trial balance, P&L, balance sheet
$tb = $R->trialBalance('2026-03-31');
eq('trial balance balances', $tb['total_debit'], $tb['total_credit']);
$pl = $R->profitLoss('2026-01-01', '2026-03-31');
// Revenue 1000 + 100 - 100 + 300 = 1300; expenses 500 + 200 + 50 = 750
eq('P&L revenue', $pl['totals']['revenue'], 1300);
eq('P&L expenses', $pl['totals']['expenses'], 750);
eq('P&L net profit', $pl['totals']['net_profit'], 550);
$bs = $R->balanceSheet('2026-03-31');
eq('balance sheet balances', $bs['balanced'], true);
eq('current year earnings in equity', $bs['totals']['equity'], 550);

// Ledger: bank balance = 1190 - 59.50 - 200
$gl = $R->generalLedger($bank, '2026-01-01', '2026-12-31');
eq('bank closing balance', $gl['closing'], 930.50);

// Aged receivables as at 2026-05-20: inc (119, 75 days), credit note (-119, 66 days), EU sale (300, 63 days)
$aged = $R->aged('sales', '2026-05-20');
eq('aged total receivables', $aged['totals']['total'], 300);
eq('aged 61-90 bucket', $aged['totals']['d61_90'], 119 - 119 + 300);
eq('aged current bucket empty', $aged['totals']['current'], 0);
$aged = $R->aged('sales', '2026-03-10');
eq('aged before due date is current', $aged['totals']['d1_30'], 119);   // inc due 03-06, 4 days overdue

// Guards
$L->setSetting('ACC_LOCK_DATE', '2026-03-31');
throws('lock date enforced', fn() => $L->postJournal(['date' => '2026-03-31', 'type' => 'manual'], [
    ['account_id' => $bank, 'debit' => 10], ['account_id' => acc($pdo, '3000'), 'credit' => 10]]), 'locked');
throws('unbalanced journal rejected', fn() => $L->postJournal(['date' => '2026-04-02', 'type' => 'manual'], [
    ['account_id' => $bank, 'debit' => 10], ['account_id' => acc($pdo, '3000'), 'credit' => 9]]), 'does not balance');
throws('void in locked period rejected', fn() => $L->voidDocument($eug, 1), 'locked');
throws('wrong VAT direction rejected', fn() => $L->saveDraft(['doc_type' => 'sales_invoice', 'contact_id' => $cust, 'issue_date' => '2026-04-05',
    'lines' => [['account_id' => acc($pdo, '4000'), 'quantity' => 1, 'unit_price' => 5, 'tax_code' => 'P19']]], 1), 'is for purchases');

// Reversal nets to zero and is recorded
$j = $L->postJournal(['date' => '2026-04-03', 'type' => 'manual', 'memo' => 'Owner capital'], [
    ['account_id' => $bank, 'debit' => 5000], ['account_id' => acc($pdo, '3000'), 'credit' => 5000]]);
$L->reverseJournal($j, 1);
eq('reversal nets bank to zero', $R->generalLedger($bank, '2026-04-01', '2026-04-30')['closing'], 930.50);
throws('double reversal rejected', fn() => $L->reverseJournal($j, 1), 'already been reversed');

// ═════════════════════════════════ Payroll ══════════════════════════════════
$p2025 = defaultPayrollParams(2025);
$p2026 = defaultPayrollParams(2026);
eq('2025 band tax on 30,000', CyprusPayroll::bandTax(30000, $p2025['tax_bands']), 2200);
eq('2026 band tax on 22,000 (tax-free)', CyprusPayroll::bandTax(22000, $p2026['tax_bands']), 0);
eq('2026 band tax on 80,000', CyprusPayroll::bandTax(80000, $p2026['tax_bands']), 16300);

$emp = ['basic_salary' => 3000, 'fixed_allowance' => 0, 'thirteenth_salary' => 1, 'start_date' => '2020-01-01', 'end_date' => '',
        'pf_employee_pct' => 0, 'pf_employer_pct' => 0, 'life_insurance_annual' => 0, 'other_annual_deductions' => 0, 'tax_exemption' => 'none'];
$calc = new CyprusPayroll($p2026);
$jan = $calc->calculate($emp, ['basic' => 3000], ['year' => 2026, 'month' => 1, 'run_type' => 'regular']);
eq('SI employee 8.8%', $jan['si_employee'], 264.00);
eq('SI employer 8.8%', $jan['si_employer'], 264.00);
eq('GESY employee 2.65%', $jan['gesy_employee'], 79.50);
eq('GESY employer 2.90%', $jan['gesy_employer'], 87.00);
eq('Social Cohesion 2%', $jan['scf'], 60.00);
eq('Redundancy 1.2%', $jan['redundancy'], 36.00);
eq('HRDA 0.5%', $jan['hrda'], 15.00);
eq('projected annual incl. 13th', $jan['calc']['projected_annual_income'], 39000);
// taxable 39,000 - 4,465.50 = 34,534.50 -> 2,000 + 2,534.50 x 25% = 2,633.63; Jan share 3/39
eq('annual tax', $jan['calc']['annual_tax'], 2633.63);
eq('January PAYE', $jan['income_tax'], 202.59);
eq('January net', $jan['net_pay'], 2453.91);

/** Run a full year of payslips and return totals. */
function simulateYear(CyprusPayroll $calc, array $emp, int $year, callable $basicFor): array
{
    $ytd = ['gross' => 0, 'tax' => 0, 'contribs' => 0, 'gesy_base' => 0, 'thirteenth_paid' => false];
    $periods = [];
    for ($m = 1; $m <= 12; $m++) $periods[] = [$m, 'regular'];
    if (!empty($emp['thirteenth_salary'])) $periods[] = [12, 'thirteenth'];
    foreach ($periods as [$m, $type]) {
        $e = $emp; $e['basic_salary'] = $basicFor($m);
        $in = $type === 'thirteenth' ? ['basic' => CyprusPayroll::thirteenthAmount($e, $year)] : CyprusPayroll::defaultInputs($e, $year, $m, 'regular');
        $r = $calc->calculate($e, $in, ['year' => $year, 'month' => $m, 'run_type' => $type, 'ytd' => $ytd]);
        $ytd['gross'] += $r['gross']; $ytd['tax'] += $r['income_tax'];
        $ytd['contribs'] += $r['si_employee'] + $r['gesy_employee'] + $r['pf_employee'];
        $ytd['gesy_base'] += $r['gesy_base'];
        if ($type === 'thirteenth') $ytd['thirteenth_paid'] = true;
    }
    return $ytd;
}
function actualAnnualTax(array $p, array $ytd, array $emp): float
{
    $ex = match ($emp['tax_exemption']) { '20' => min($ytd['gross'] * .2, $p['exemption_20_cap']), '50' => $ytd['gross'] * .5, default => 0 };
    $ded = min($ytd['contribs'] + $emp['life_insurance_annual'], ($ytd['gross'] - $ex) * $p['contrib_cap_pct'] / 100);
    $reform = CyprusPayroll::reformDeductions($emp, $p)['total'];
    return CyprusPayroll::bandTax(max(0, $ytd['gross'] - $ex - $ded - $emp['other_annual_deductions'] - $reform), $p['tax_bands']);
}

// Full year at a flat salary: withholding equals the actual annual liability
$y = simulateYear($calc, $emp, 2026, fn($m) => 3000);
eq('flat year gross (13 salaries)', $y['gross'], 39000);
eq('flat year PAYE trues up', $y['tax'], actualAnnualTax($p2026, $y, $emp), 0.02);

// Mid-year raise from July
$y = simulateYear($calc, $emp, 2026, fn($m) => $m >= 7 ? 4200 : 3000);
eq('raise year PAYE trues up', $y['tax'], actualAnnualTax($p2026, $y, $emp), 0.02);

// High earner with 50% exemption, SI ceiling applies
$hi = ['basic_salary' => 10000, 'thirteenth_salary' => 0, 'tax_exemption' => '50'] + $emp;
$r = $calc->calculate($hi, ['basic' => 10000], ['year' => 2026, 'month' => 1, 'run_type' => 'regular']);
eq('SI capped at monthly ceiling', $r['si_insurable'], 5742);
eq('SI employee on ceiling', $r['si_employee'], 505.30);
eq('SCF not capped', $r['scf'], 200);
$y = simulateYear($calc, $hi, 2026, fn($m) => 10000);
eq('50% exemption year trues up', $y['tax'], actualAnnualTax($p2026, $y, $hi), 0.02);
eq('50% exemption annual tax', actualAnnualTax($p2026, $y, $hi), 7126.92);

// Statutory figures per year
$p2025 = defaultPayrollParams(2025); $p2027 = defaultPayrollParams(2027);
eq('2025 SI ceiling', $p2025['si_monthly_ceiling'], 5551);
eq('2026 SI ceiling', $p2026['si_monthly_ceiling'], 5742);
eq('2027 SI ceiling', $p2027['si_monthly_ceiling'], 6084);
eq('2026 nothing left to confirm', $p2026['verify'], []);
eq('2027 keeps the reform bands', $p2027['tax_bands'], $p2026['tax_bands']);
eq('2026 tax-free band', $p2026['tax_bands'][0][0], 22000);

// 2026 reform deductions declared on T.D.59
eq('child deduction 1 child', CyprusPayroll::childDeduction(1, $p2026), 1000);
eq('child deduction 3 children', CyprusPayroll::childDeduction(3, $p2026), 3750);
eq('child deduction 4 children', CyprusPayroll::childDeduction(4, $p2026), 5250);
eq('no child deduction before 2026', CyprusPayroll::childDeduction(2, $p2025), 0);
$td = ['td59_children' => 2250, 'td59_housing' => 2500, 'td59_green' => 1200] + $emp;
$rd = CyprusPayroll::reformDeductions($td, $p2026);
eq('housing capped', $rd['housing'], 2000);
eq('green capped', $rd['green'], 1000);
eq('reform total', $rd['total'], 5250);
eq('no reform deductions in 2025', CyprusPayroll::reformDeductions($td, $p2025)['total'], 0);
$tdEmp = ['td59_children' => 2250, 'td59_housing' => 2500] + $emp;
$y = simulateYear($calc, $tdEmp, 2026, fn($m) => 3000);
eq('T.D.59 year PAYE trues up', $y['tax'], actualAnnualTax($p2026, $y, $tdEmp), 0.02);
eq('T.D.59 annual tax', actualAnnualTax($p2026, $y, $tdEmp), 1656.90);
$yNo = simulateYear($calc, $emp, 2026, fn($m) => 3000);
eq('without T.D.59 annual tax', $yNo['tax'], 2633.63, 0.02);
$r = $calc->calculate($tdEmp, ['basic' => 3000], ['year' => 2026, 'month' => 1, 'run_type' => 'regular']);
eq('breakdown shows housing deduction', $r['calc']['housing_deduction'], 2000);

// Joiner on 16 June: June pro-rated 15/30, 13th salary pro-rated
$joiner = ['start_date' => '2026-06-16'] + $emp;
eq('June factor', CyprusPayroll::monthFactor($joiner, 2026, 6), 0.5);
eq('pro-rated 13th', CyprusPayroll::thirteenthAmount($joiner, 2026), 1625);   // 3000 x 6.5/12
$y = simulateYear($calc, $joiner, 2026, fn($m) => 3000);
eq('joiner year PAYE trues up', $y['tax'], actualAnnualTax($p2026, $y, $joiner), 0.02);

// 20% exemption capped
$ex20 = ['basic_salary' => 5000, 'tax_exemption' => '20'] + $emp;
$y = simulateYear($calc, $ex20, 2026, fn($m) => 5000);
eq('20% exemption year trues up', $y['tax'], actualAnnualTax($p2026, $y, $ex20), 0.02);

// GESY annual cap of 180,000
$r = $calc->calculate(['basic_salary' => 20000, 'thirteenth_salary' => 0] + $emp, ['basic' => 20000],
    ['year' => 2026, 'month' => 12, 'run_type' => 'regular', 'ytd' => ['gross' => 220000, 'gesy_base' => 175000, 'tax' => 0, 'contribs' => 0]]);
eq('GESY base limited by annual cap', $r['gesy_base'], 5000);

// ═════════════════════════════ Payroll runs (service) ═══════════════════════
require_once __DIR__ . '/../includes/PayrollService.php';
$pdo = freshDb();
$L = new Ledger($pdo);
$R = new AccountingReports($pdo, $L);
$S = new PayrollService($pdo, $L);
$addEmp = function (array $e) use ($pdo): int {
    $e += ['code' => 'E' . random_int(100, 999), 'first_name' => 'A', 'last_name' => 'B', 'start_date' => '2025-01-01',
           'basic_salary' => 3000, 'fixed_allowance' => 0, 'thirteenth_salary' => 1, 'tax_exemption' => 'none'];
    $cols = array_keys($e);
    $pdo->prepare('INSERT INTO pr_employees (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($e));
    return (int)$pdo->lastInsertId();
};
$e1 = $addEmp(['code' => 'E001', 'first_name' => 'Maria', 'last_name' => 'Georgiou', 'basic_salary' => 3000]);
$e2 = $addEmp(['code' => 'E002', 'first_name' => 'Andreas', 'last_name' => 'Ioannou', 'basic_salary' => 2000, 'start_date' => '2026-01-16', 'pf_employee_pct' => 5, 'pf_employer_pct' => 5]);
$e3 = $addEmp(['code' => 'E003', 'first_name' => 'Left', 'last_name' => 'Already', 'start_date' => '2024-01-01', 'end_date' => '2025-11-30']);

$run1 = $S->createRun('2026-01', 'regular', '2026-01-31', 1);
$t = $S->totals($run1);
eq('run excludes leavers', $t['employees'], 2);
eq('joiner pro-rated basic (16/31)', (float)$pdo->query("SELECT basic FROM pr_run_lines WHERE run_id = $run1 AND employee_id = $e2")->fetchColumn(), 1032.26);
throws('only one draft at a time', fn() => $S->createRun('2026-02', 'regular', '2026-02-28', 1), 'draft run');
$S->updateLine($run1, $e1, ['bonus' => 500]);
eq('bonus recalculates gross', (float)$pdo->query("SELECT gross FROM pr_run_lines WHERE run_id = $run1 AND employee_id = $e1")->fetchColumn(), 3500);
throws('negative input rejected', fn() => $S->updateLine($run1, $e1, ['bonus' => -1]), 'positive');

$jid = $S->approveRun($run1, 1);
$t = $S->totals($run1);
$tb = $R->trialBalance('2026-01-31');
$bal = []; foreach ($tb['rows'] as $row) $bal[$row['code']] = $row;
eq('payroll journal balances', $tb['total_debit'], $tb['total_credit']);
eq('gross salaries expense', $bal['7000']['debit'], $t['gross']);
eq('net salaries payable', $bal['2200']['credit'], $t['net_pay']);
eq('PAYE payable', ($bal['2230']['credit'] ?? 0), $t['income_tax']);
eq('employer cost = total expense', $bal['7000']['debit'] + $bal['7010']['debit'] + $bal['7020']['debit'] + $bal['7030']['debit'] + ($bal['7040']['debit'] ?? 0), $t['employer_cost']);
eq('journal dated at period end', $pdo->query("SELECT date FROM acc_journals WHERE id = $jid")->fetchColumn(), '2026-01-31');
throws('regular runs in order', fn() => $S->createRun('2025-12', 'regular', '2025-12-31', 1), 'follow');
throws('duplicate period rejected', fn() => $S->createRun('2026-01', 'regular', '2026-01-31', 1), 'already exists');

// February uses January as year-to-date
$run2 = $S->createRun('2026-02', 'regular', '2026-02-28', 1);
$ytd = $S->ytd($S->employee($e1), 2026, $run2, '2026-02');
eq('ytd gross from approved runs', $ytd['gross'], 3500);
throws('cannot reopen an earlier run while a draft exists', fn() => $S->reopenRun($run1, 1));
$S->approveRun($run2, 1);
throws('only latest run can be reopened', fn() => $S->reopenRun($run1, 1), 'most recently');
$S->reopenRun($run2, 1);
eq('reopened run is draft', $S->run($run2)['status'], 'draft');
eq('reopen reverses journal', $pdo->query("SELECT COUNT(*) FROM acc_journals WHERE type = 'reversal'")->fetchColumn(), 1);
$S->approveRun($run2, 1);

// Pay net salaries and statutory amounts
$bank = acc($pdo, '1000');
$S->payRun($run1, $bank, '2026-02-01', 1);
eq('run marked paid', $S->run($run1)['status'], 'paid');
throws('cannot pay twice', fn() => $S->payRun($run1, $bank, '2026-02-01', 1), 'already paid');
throws('paid runs stay closed', fn() => $S->reopenRun($run1, 1));
$c = $S->periodContributions('2026-01');
eq('SIS payment = SI + funds + GESY', $c['totals']['sis_payment'], Ledger::r2($c['totals']['si_total'] + $c['totals']['gesy_total']));
eq('contribution due date', $c['due_date'], '2026-02-28');
$S->payStatutory('2026-01', 'si', $bank, '2026-02-10', 1);
throws('statutory payment once', fn() => $S->payStatutory('2026-01', 'si', $bank, '2026-02-10', 1), 'already');
$tb = $R->trialBalance('2026-02-28');
$bal = []; foreach ($tb['rows'] as $row) $bal[$row['code']] = $row;
$siJan = $c['totals']['si_total'];
$c2 = $S->periodContributions('2026-02');
eq('SI payable left = February only', Ledger::r2(($bal['2210']['credit'] ?? 0) - ($bal['2210']['debit'] ?? 0)), $c2['totals']['si_total']);

// 13th salary run and parameter fallback
$p = $S->params(2031);
eq('fallback to latest saved year', $p['source_year'], 2027);
eq('fallback warns', str_contains($p['warning'], '2027'), true);
$an = $S->annual(2026, $e1);
eq('annual gross two months', $an[0]['gross'], 6500);

// Upgrading a version 1 database
$old = freshDb();
foreach (['td59_children', 'td59_housing', 'td59_green'] as $c) $old->exec("ALTER TABLE pr_employees DROP COLUMN $c");
$old->exec("DELETE FROM acc_tax_codes WHERE code IN ('S3','P3')");
$v1 = defaultPayrollParams(2026);
unset($v1['child_deduction'], $v1['housing_deduction_cap'], $v1['green_deduction_cap']);
$v1['si_monthly_ceiling'] = 5551.0; $v1['verify'] = ['si_monthly_ceiling'];
$old->prepare('UPDATE pr_years SET params_json = ? WHERE year = 2026')->execute([json_encode($v1)]);
$old->exec('DELETE FROM pr_years WHERE year = 2027');
$old->exec('PRAGMA user_version = 1');
initBooksSchema($old);
$cols = $old->query('PRAGMA table_info(pr_employees)')->fetchAll(PDO::FETCH_COLUMN, 1);
eq('upgrade adds T.D.59 columns', in_array('td59_housing', $cols, true), true);
$up = json_decode($old->query('SELECT params_json FROM pr_years WHERE year = 2026')->fetchColumn(), true);
eq('upgrade corrects 2026 ceiling', $up['si_monthly_ceiling'], 5742);
eq('upgrade clears the flag', $up['verify'], []);
eq('upgrade adds 3% VAT codes', (int)$old->query("SELECT COUNT(*) FROM acc_tax_codes WHERE code IN ('S3','P3')")->fetchColumn(), 2);
eq('upgrade adds housing cap', $up['housing_deduction_cap'], 2000);
eq('upgrade adds 2027', (int)$old->query('SELECT COUNT(*) FROM pr_years WHERE year = 2027')->fetchColumn(), 1);
eq('fresh database has 3% VAT', (int)freshDb()->query("SELECT COUNT(*) FROM acc_tax_codes WHERE code IN ('S3','P3')")->fetchColumn(), 2);
$old2 = freshDb();
$v1['si_monthly_ceiling'] = 5600.0;
$old2->prepare('UPDATE pr_years SET params_json = ? WHERE year = 2026')->execute([json_encode($v1)]);
$old2->exec('PRAGMA user_version = 1');
initBooksSchema($old2);
$up2 = json_decode($old2->query('SELECT params_json FROM pr_years WHERE year = 2026')->fetchColumn(), true);
eq('upgrade keeps a figure the user changed', $up2['si_monthly_ceiling'], 5600);

echo "\n$passes passed, $fails failed\n";
exit($fails ? 1 : 0);
