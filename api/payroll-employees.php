<?php
/**
 * Employees (administrators only — salary data is confidential).
 * GET [?inactive=1]     list with year-to-date figures
 * GET ?id=              employee with payslip history
 * POST                  create / update
 * DELETE ?id=           delete if never paid, otherwise mark as left/inactive
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

require_admin();
$pdo = getDb();

const EMP_TEXT = ['code', 'first_name', 'last_name', 'id_number', 'tic', 'si_number', 'birth_date', 'email', 'phone', 'address',
                  'iban', 'bank_name', 'position', 'department', 'start_date', 'end_date', 'tax_exemption', 'notes'];
const EMP_NUM  = ['basic_salary', 'fixed_allowance', 'pf_employee_pct', 'pf_employer_pct', 'life_insurance_annual',
                  'other_annual_deductions', 'td59_children', 'td59_housing', 'td59_green',
                  'opening_gross', 'opening_tax', 'opening_contribs'];

if (req_method() === 'GET') {
    $year = (int)($_GET['year'] ?? date('Y'));
    if (!empty($_GET['id'])) {
        $id = (int)$_GET['id'];
        $e = payroll()->employee($id);
        $st = $pdo->prepare("SELECT r.id run_id, r.period, r.run_type, r.status, r.pay_date, l.gross, l.income_tax, l.si_employee, l.gesy_employee, l.pf_employee, l.net_pay
                             FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id WHERE l.employee_id = ? ORDER BY r.period DESC, r.id DESC LIMIT 60");
        $st->execute([$id]);
        json_out(['employee' => $e, 'history' => $st->fetchAll(PDO::FETCH_ASSOC), 'ytd' => payroll()->ytd($e, $year, 0, sprintf('%04d-13', $year))]);
    }
    $where = empty($_GET['inactive']) ? 'WHERE e.active = 1' : '';
    $st = $pdo->prepare("SELECT e.*,
            (SELECT COALESCE(SUM(l.gross),0) FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id WHERE l.employee_id = e.id AND r.status IN ('approved','paid') AND substr(r.period,1,4) = ?) ytd_gross,
            (SELECT COALESCE(SUM(l.income_tax),0) FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id WHERE l.employee_id = e.id AND r.status IN ('approved','paid') AND substr(r.period,1,4) = ?) ytd_tax
        FROM pr_employees e $where ORDER BY e.active DESC, e.last_name, e.first_name");
    $st->execute([(string)$year, (string)$year]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $next = 'E' . str_pad((string)((int)$pdo->query("SELECT COALESCE(MAX(CAST(substr(code,2) AS INTEGER)),0) FROM pr_employees WHERE code GLOB 'E[0-9]*'")->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
    json_out(['employees' => $rows, 'next_code' => $next, 'year' => $year]);
}

if (req_method() === 'POST') {
    $b = req_body();
    $id = (int)($b['id'] ?? 0);
    $d = [];
    foreach (EMP_TEXT as $f) $d[$f] = mb_substr(in_str($b, $f), 0, 500);
    foreach (EMP_NUM as $f) {
        $v = $b[$f] ?? 0;
        if ($v === '' || $v === null) $v = 0;
        if (!is_numeric($v) || (float)$v < 0) throw new UserError(ucfirst(str_replace('_', ' ', $f)) . ' must be zero or a positive number.');
        $d[$f] = round((float)$v, 2);
    }
    if ($d['first_name'] === '' || $d['last_name'] === '') throw new UserError('Enter the first and last name.');
    if ($d['code'] === '') throw new UserError('Enter an employee code.');
    if (!valid_date($d['start_date'])) throw new UserError('Enter a valid start date.');
    if ($d['end_date'] !== '' && (!valid_date($d['end_date']) || $d['end_date'] < $d['start_date'])) throw new UserError('The leaving date must be a valid date after the start date.');
    if ($d['birth_date'] !== '' && !valid_date($d['birth_date'])) throw new UserError('Birth date is not a valid date.');
    if (!in_array($d['tax_exemption'], ['none', '20', '50'], true)) $d['tax_exemption'] = 'none';
    foreach (['td59_children', 'td59_housing', 'td59_green'] as $f) if ($d[$f] > 100000) throw new UserError('T.D.59 deductions look too large; enter annual amounts in euro.');
    foreach (['pf_employee_pct', 'pf_employer_pct'] as $f) if ($d[$f] > 100) throw new UserError('Provident fund percentages must be 0–100.');
    $d['iban'] = strtoupper(preg_replace('/\s+/', '', $d['iban']));
    if ($d['iban'] !== '' && !preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $d['iban'])) throw new UserError('The IBAN does not look valid.');
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) throw new UserError('The email address is not valid.');
    $d['thirteenth_salary'] = !empty($b['thirteenth_salary']) ? 1 : 0;
    $d['active'] = !isset($b['active']) || !empty($b['active']) ? 1 : 0;
    $oy = (int)($b['opening_year'] ?? 0);
    $d['opening_year'] = $oy >= 2000 && $oy <= 2100 ? $oy : null;

    $dup = $pdo->prepare('SELECT id FROM pr_employees WHERE code = ? AND id <> ?');
    $dup->execute([$d['code'], $id]);
    if ($dup->fetchColumn()) throw new UserError("Employee code {$d['code']} is already used.");

    $cols = array_keys($d);
    if ($id) {
        payroll()->employee($id);
        $pdo->prepare('UPDATE pr_employees SET ' . implode(',', array_map(fn($c) => "$c = ?", $cols)) . ", updated_at = datetime('now') WHERE id = ?")
            ->execute([...array_values($d), $id]);
    } else {
        $pdo->prepare('INSERT INTO pr_employees (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($d));
        $id = (int)$pdo->lastInsertId();
    }
    json_out(['ok' => true, 'id' => $id]);
}

if (req_method() === 'DELETE') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT COUNT(*) FROM pr_run_lines WHERE employee_id = ?');
    $st->execute([$id]);
    if ((int)$st->fetchColumn() > 0) {
        $pdo->prepare('UPDATE pr_employees SET active = 0 WHERE id = ?')->execute([$id]);
        json_out(['ok' => true, 'deactivated' => true]);
    }
    $pdo->prepare('DELETE FROM pr_employees WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
}
json_error('Method not allowed', 405);
