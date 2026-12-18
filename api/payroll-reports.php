<?php
/**
 * Payroll reports (administrators only).
 * GET ?report=contributions&period=YYYY-MM [&format=csv]   SI / GESY / funds / PAYE for a month
 * GET ?report=annual&year=YYYY [&format=csv]               per-employee totals for the tax year
 * GET ?report=bank_csv&run_id=                             salary payment file (name, IBAN, amount)
 * GET ?report=months&year=YYYY                             month-by-month totals and payment status
 * POST {action: pay_statutory, period, kind: si|paye, bank_account_id, date}
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_admin();
$pdo = getDb();
$P = payroll();

function csv_download(string $name, array $head, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '.csv"');
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, $head);
    foreach ($rows as $r) fputcsv($f, $r);
    exit;
}

if (req_method() === 'GET') {
    $csv = ($_GET['format'] ?? '') === 'csv';
    switch ($_GET['report'] ?? '') {
        case 'contributions':
            $period = (string)($_GET['period'] ?? date('Y-m'));
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) json_error('Choose a valid month.');
            $c = $P->periodContributions($period);
            if ($csv) csv_download("contributions-$period", ['Code', 'Employee', 'SI number', 'Gross', 'Insurable', 'SI employee', 'SI employer', 'Redundancy', 'HRDA', 'Holiday fund', 'Social cohesion', 'GESY base', 'GESY employee', 'GESY employer', 'PAYE'],
                array_map(fn($r) => [$r['code'], $r['first_name'] . ' ' . $r['last_name'], $r['si_number'], $r['gross'], $r['si_insurable'], $r['si_employee'], $r['si_employer'], $r['redundancy'], $r['hrda'], $r['holiday_fund'], $r['scf'], $r['gesy_base'], $r['gesy_employee'], $r['gesy_employer'], $r['income_tax']], $c['rows']));
            json_out($c);

        case 'annual':
            $year = (int)($_GET['year'] ?? date('Y'));
            $rows = $P->annual($year);
            if ($csv) csv_download("payroll-annual-$year", ['Code', 'Employee', 'TIC', 'ID', 'Gross', 'SI employee', 'GESY employee', 'Provident fund', 'Income tax', 'Net pay', 'Employer cost'],
                array_map(fn($r) => [$r['code'], $r['first_name'] . ' ' . $r['last_name'], $r['tic'], $r['id_number'], $r['gross'], $r['si_employee'], $r['gesy_employee'], $r['pf_employee'], $r['income_tax'], $r['net_pay'], $r['employer_cost']], $rows));
            json_out(['year' => $year, 'rows' => $rows]);

        case 'months':
            $year = (int)($_GET['year'] ?? date('Y'));
            $out = [];
            for ($m = 1; $m <= 12; $m++) {
                $period = sprintf('%04d-%02d', $year, $m);
                $c = $P->periodContributions($period);
                if (!$c['rows']) continue;
                $out[] = ['period' => $period, 'employees' => count($c['rows']), 'totals' => $c['totals'], 'due_date' => $c['due_date'], 'payments' => $c['payments']];
            }
            json_out(['year' => $year, 'months' => $out]);

        case 'bank_csv':
            $run = $P->run((int)($_GET['run_id'] ?? 0));
            $st = $pdo->prepare('SELECT e.code, e.first_name, e.last_name, e.iban, e.bank_name, l.net_pay FROM pr_run_lines l
                                 JOIN pr_employees e ON e.id = l.employee_id WHERE l.run_id = ? AND l.net_pay > 0 ORDER BY e.last_name');
            $st->execute([$run['id']]);
            $ref = 'Salary ' . $run['period'] . ($run['run_type'] === 'thirteenth' ? ' 13th' : '');
            csv_download("salaries-{$run['period']}" . ($run['run_type'] === 'thirteenth' ? '-13th' : ''), ['Beneficiary', 'IBAN', 'Bank', 'Amount', 'Currency', 'Reference', 'Employee code'],
                array_map(fn($r) => [$r['first_name'] . ' ' . $r['last_name'], $r['iban'], $r['bank_name'], number_format((float)$r['net_pay'], 2, '.', ''), 'EUR', $ref, $r['code']], $st->fetchAll(PDO::FETCH_ASSOC)));
    }
    json_error('Unknown report.');
}

if (req_method() !== 'POST') json_error('Method not allowed', 405);
$b = req_body();
if (($b['action'] ?? '') === 'pay_statutory') {
    $period = in_str($b, 'period');
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) throw new UserError('Choose a valid month.');
    $jid = $P->payStatutory($period, in_str($b, 'kind'), (int)($b['bank_account_id'] ?? 0), require_date(in_str($b, 'date')), (int)$user['id']);
    json_out(['ok' => true, 'journal_id' => $jid]);
}
json_error('Unknown action.');
