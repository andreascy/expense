<?php
/**
 * Payroll runs (administrators only).
 * GET                 list of runs with totals
 * GET ?id=            run with lines, totals and warnings
 * POST {action: create|update_line|add_employee|remove_employee|recalculate|approve|reopen|pay|delete|notes}
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_admin();
$uid = (int)$user['id'];
$pdo = getDb();
$P = payroll();

function run_payload(PDO $pdo, PayrollService $P, int $id): array
{
    $run = $P->run($id);
    $st = $pdo->prepare('SELECT l.*, e.code, e.first_name, e.last_name, e.position, e.iban, e.start_date, e.end_date, e.tax_exemption, e.active
                         FROM pr_run_lines l JOIN pr_employees e ON e.id = l.employee_id WHERE l.run_id = ? ORDER BY e.last_name, e.first_name');
    $st->execute([$id]);
    $lines = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lines as &$l) { $l['calc'] = json_decode($l['calc_json'] ?: '{}', true); unset($l['calc_json']); }
    unset($l);
    $journals = [];
    foreach (['journal_id', 'payment_journal_id'] as $k) {
        if ($run[$k]) { $j = $pdo->prepare('SELECT number FROM acc_journals WHERE id = ?'); $j->execute([$run[$k]]); $journals[$k] = $j->fetchColumn(); }
    }
    $missing = [];
    if ($run['status'] === 'draft') {
        [$y, $m] = array_map('intval', explode('-', $run['period']));
        $on = array_flip(array_column($lines, 'employee_id'));
        foreach ($pdo->query('SELECT * FROM pr_employees WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC) as $e) {
            if (isset($on[$e['id']])) continue;
            $eligible = $run['run_type'] === 'thirteenth' ? CyprusPayroll::thirteenthAmount($e, $y) > 0 : CyprusPayroll::monthFactor($e, $y, $m) > 0;
            if ($eligible) $missing[] = ['id' => (int)$e['id'], 'name' => $e['first_name'] . ' ' . $e['last_name'], 'code' => $e['code']];
        }
    }
    // Employees who worked earlier this year but have no earlier pay recorded: PAYE would be under-projected.
    $noHistory = [];
    if ($run['status'] === 'draft' && $run['run_type'] === 'regular') {
        [$y, $m] = array_map('intval', explode('-', $run['period']));
        foreach ($lines as $l) {
            if ((float)($l['calc']['ytd_gross'] ?? 0) > 0 || $m === 1) continue;
            $e = $P->employee((int)$l['employee_id']);
            $earlier = 0.0;
            for ($i = 1; $i < $m; $i++) $earlier += CyprusPayroll::monthFactor($e, $y, $i);
            if ($earlier > 0) $noHistory[] = ['id' => (int)$e['id'], 'name' => $e['first_name'] . ' ' . $e['last_name'], 'months' => round($earlier, 1)];
        }
    }
    $later = $pdo->prepare("SELECT COUNT(*) FROM pr_runs WHERE status <> 'draft' AND id <> ? AND (period > ? OR (period = ? AND approved_at > ?))");
    $later->execute([$id, $run['period'], $run['period'], $run['approved_at'] ?? '']);
    $params = $P->params((int)substr($run['period'], 0, 4));
    return ['run' => $run, 'lines' => $lines, 'totals' => $P->totals($id), 'journals' => $journals, 'missing_employees' => $missing, 'no_history' => $noHistory,
            'can_reopen' => $run['status'] === 'approved' && (int)$later->fetchColumn() === 0,
            'params_year' => $params['source_year'], 'params_warning' => $params['warning'], 'period_end' => PayrollService::periodEnd($run['period'])];
}

if (req_method() === 'GET') {
    if (!empty($_GET['id'])) json_out(run_payload($pdo, $P, (int)$_GET['id']));
    $rows = $pdo->query("SELECT r.*, COUNT(l.id) employees, COALESCE(SUM(l.gross),0) gross, COALESCE(SUM(l.net_pay),0) net_pay,
                                COALESCE(SUM(l.employer_cost),0) employer_cost, COALESCE(SUM(l.income_tax),0) income_tax
                         FROM pr_runs r LEFT JOIN pr_run_lines l ON l.run_id = r.id GROUP BY r.id ORDER BY r.period DESC, r.run_type DESC")->fetchAll(PDO::FETCH_ASSOC);
    $last = $pdo->query("SELECT MAX(period) FROM pr_runs WHERE run_type = 'regular' AND status <> 'draft'")->fetchColumn();
    $next = $last ? (new DateTime($last . '-01'))->modify('+1 month')->format('Y-m') : date('Y-m');
    $empCount = (int)$pdo->query('SELECT COUNT(*) FROM pr_employees WHERE active = 1')->fetchColumn();
    $p = $P->params((int)substr($next, 0, 4));
    json_out(['runs' => $rows, 'next_period' => $next, 'active_employees' => $empCount, 'params_warning' => $p['warning'],
              'has_draft' => (bool)$pdo->query("SELECT 1 FROM pr_runs WHERE status = 'draft'")->fetchColumn()]);
}

if (req_method() !== 'POST') json_error('Method not allowed', 405);
$b = req_body();
$id = (int)($b['id'] ?? 0);

switch ($b['action'] ?? '') {
    case 'create':
        $period = in_str($b, 'period');
        $type = in_str($b, 'run_type', 'regular');
        $payDate = in_str($b, 'pay_date');
        if ($payDate === '' && preg_match('/^\d{4}-\d{2}$/', $period)) $payDate = PayrollService::periodEnd($period);
        $id = $P->createRun($period, $type, $payDate, $uid);
        json_out(['ok' => true, 'id' => $id]);
    case 'update_line':
        $P->updateLine($id, (int)($b['employee_id'] ?? 0), (array)($b['inputs'] ?? []));
        break;
    case 'add_employee':
        $P->addEmployee($id, (int)($b['employee_id'] ?? 0));
        break;
    case 'remove_employee':
        $P->removeEmployee($id, (int)($b['employee_id'] ?? 0));
        break;
    case 'recalculate':
        $P->calculateRun($id);
        break;
    case 'approve':
        $P->approveRun($id, $uid);
        break;
    case 'reopen':
        $P->reopenRun($id, $uid);
        break;
    case 'pay':
        $P->payRun($id, (int)($b['bank_account_id'] ?? 0), require_date(in_str($b, 'date'), 'Payment date'), $uid);
        break;
    case 'notes':
        $pdo->prepare('UPDATE pr_runs SET notes = ? WHERE id = ?')->execute([mb_substr(in_str($b, 'notes'), 0, 2000), $id]);
        break;
    case 'delete':
        $P->deleteRun($id);
        json_out(['ok' => true]);
    default:
        json_error('Unknown action.');
}
json_out(['ok' => true] + run_payload($pdo, $P, $id));
