<?php
/**
 * Payroll runs: creation, calculation with year-to-date figures, approval
 * (posts the payroll journal), salary payment and statutory payments.
 *
 * Ordering rules keep year-to-date figures trustworthy:
 *   - only one draft run at a time;
 *   - a new regular run must be later than the last approved regular run;
 *   - only the most recent approved run can be reopened.
 */
require_once __DIR__ . '/Ledger.php';
require_once __DIR__ . '/CyprusPayroll.php';
require_once __DIR__ . '/books_schema.php';

class PayrollService
{
    public const INPUTS = ['basic', 'allowance', 'overtime', 'bonus', 'other_taxable', 'reimbursement', 'other_deduction'];
    public const AMOUNTS = ['gross', 'si_insurable', 'si_employee', 'si_employer', 'gesy_base', 'gesy_employee', 'gesy_employer',
                            'scf', 'redundancy', 'hrda', 'holiday_fund', 'pf_employee', 'pf_employer', 'income_tax', 'net_pay', 'employer_cost'];

    public function __construct(private PDO $pdo, private Ledger $ledger) {}

    /** Parameters for a tax year; falls back to the latest earlier year with a warning. */
    public function params(int $year): array
    {
        $st = $this->pdo->prepare('SELECT year, params_json FROM pr_years WHERE year <= ? ORDER BY year DESC LIMIT 1');
        $st->execute([$year]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['params' => defaultPayrollParams($year), 'source_year' => $year, 'warning' => "No payroll parameters saved for {$year}; using built-in defaults."];
        $params = json_decode($row['params_json'], true) + defaultPayrollParams($year);
        $warning = (int)$row['year'] !== $year
            ? "No payroll parameters saved for {$year}; using the {$row['year']} values. Review them in Payroll Settings."
            : '';
        if ($warning === '' && !empty($params['verify'])) {
            $names = ['si_monthly_ceiling' => 'SI monthly ceiling', 'tax_bands' => 'income tax bands', 'gesy_annual_cap' => 'GESY annual cap'];
            $list = implode(', ', array_map(fn($k) => $names[$k] ?? str_replace('_', ' ', $k), $params['verify']));
            $warning = "Some {$year} statutory figures are marked \"to confirm\" in Payroll rates: {$list}.";
        }
        return ['params' => $params, 'source_year' => (int)$row['year'], 'warning' => $warning];
    }

    public function employee(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM pr_employees WHERE id = ?');
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if (!$e) throw new UserError("Employee #{$id} not found.");
        return $e;
    }

    public function run(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM pr_runs WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new UserError("Payroll run #{$id} not found.");
        return $r;
    }

    /** Year-to-date figures from approved runs (excluding $runId) plus opening balances. */
    public function ytd(array $emp, int $year, int $runId, string $period): array
    {
        $st = $this->pdo->prepare("SELECT COALESCE(SUM(l.gross),0) gross, COALESCE(SUM(l.income_tax),0) tax,
                                          COALESCE(SUM(l.si_employee + l.gesy_employee + l.pf_employee),0) contribs,
                                          COALESCE(SUM(l.gesy_base),0) gesy_base,
                                          COALESCE(SUM(CASE WHEN r.run_type = 'thirteenth' THEN 1 ELSE 0 END),0) n13,
                                          COALESCE(SUM(CASE WHEN r.run_type = 'regular' AND r.period = ? THEN l.si_insurable ELSE 0 END),0) period_si
                                   FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id
                                   WHERE l.employee_id = ? AND r.status IN ('approved','paid') AND substr(r.period,1,4) = ? AND r.id <> ?");
        $st->execute([$period, $emp['id'], (string)$year, $runId]);
        $y = $st->fetch(PDO::FETCH_ASSOC);
        $out = ['gross' => (float)$y['gross'], 'tax' => (float)$y['tax'], 'contribs' => (float)$y['contribs'],
                'gesy_base' => (float)$y['gesy_base'], 'thirteenth_paid' => (int)$y['n13'] > 0, 'period_si_base' => (float)$y['period_si']];
        if ((int)($emp['opening_year'] ?? 0) === $year) {
            $out['gross'] += (float)$emp['opening_gross'];
            $out['tax'] += (float)$emp['opening_tax'];
            $out['contribs'] += (float)$emp['opening_contribs'];
            $out['gesy_base'] += (float)$emp['opening_gross'];
        }
        return $out;
    }

    public function createRun(string $period, string $type, string $payDate, int $userId): int
    {
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) throw new UserError('Choose a valid pay period.');
        if (!in_array($type, ['regular', 'thirteenth'], true)) throw new UserError('Unknown run type.');
        if (!DateTime::createFromFormat('Y-m-d', $payDate)) throw new UserError('Choose a valid pay date.');
        $year = (int)$m[1]; $month = (int)$m[2];

        $draft = $this->pdo->query("SELECT period, run_type FROM pr_runs WHERE status = 'draft' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($draft) throw new UserError("Finish or delete the draft run for {$draft['period']} first.");
        $dup = $this->pdo->prepare('SELECT 1 FROM pr_runs WHERE period = ? AND run_type = ?');
        $dup->execute([$period, $type]);
        if ($dup->fetchColumn()) throw new UserError('A ' . ($type === 'thirteenth' ? '13th salary' : 'regular') . " run for {$period} already exists.");
        if ($type === 'regular') {
            $last = $this->pdo->query("SELECT MAX(period) FROM pr_runs WHERE run_type = 'regular' AND status <> 'draft'")->fetchColumn();
            if ($last && $period <= $last) throw new UserError("Regular runs must follow the last approved period ({$last}).");
        }

        $emps = $this->pdo->query('SELECT * FROM pr_employees WHERE active = 1 ORDER BY last_name, first_name')->fetchAll(PDO::FETCH_ASSOC);
        $eligible = array_filter($emps, fn($e) => $type === 'thirteenth'
            ? CyprusPayroll::thirteenthAmount($e, $year) > 0
            : CyprusPayroll::monthFactor($e, $year, $month) > 0);
        if (!$eligible) throw new UserError($type === 'thirteenth'
            ? "No active employees are entitled to a 13th salary in {$year}."
            : "No active employees are employed in {$period}.");

        return $this->ledger->tx(function () use ($period, $type, $payDate, $userId, $eligible, $year, $month) {
            $this->pdo->prepare('INSERT INTO pr_runs (period, run_type, pay_date, created_by) VALUES (?,?,?,?)')->execute([$period, $type, $payDate, $userId]);
            $runId = (int)$this->pdo->lastInsertId();
            $ins = $this->pdo->prepare('INSERT INTO pr_run_lines (run_id, employee_id, ' . implode(',', self::INPUTS) . ') VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($eligible as $e) {
                $in = CyprusPayroll::defaultInputs($e, $year, $month, $type);
                $ins->execute([$runId, $e['id'], ...array_map(fn($k) => $in[$k], self::INPUTS)]);
            }
            $this->calculateRun($runId);
            return $runId;
        });
    }

    /** Recalculate every line of a draft run from its stored inputs. */
    public function calculateRun(int $runId): void
    {
        $run = $this->run($runId);
        if ($run['status'] !== 'draft') throw new UserError('Only draft runs can be recalculated.');
        [$year, $month] = array_map('intval', explode('-', $run['period']));
        $p = $this->params($year);
        $calc = new CyprusPayroll($p['params']);
        $holiday = $this->ledger->setting('PAYROLL_HOLIDAY_FUND', '0') === '1';

        $lines = $this->pdo->prepare('SELECT * FROM pr_run_lines WHERE run_id = ?');
        $lines->execute([$runId]);
        $upd = $this->pdo->prepare('UPDATE pr_run_lines SET ' . implode(',', array_map(fn($k) => "$k = ?", self::AMOUNTS)) . ', calc_json = ? WHERE id = ?');
        $this->ledger->tx(function () use ($lines, $upd, $calc, $year, $month, $run, $runId, $holiday, $p) {
            foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $l) {
                $emp = $this->employee((int)$l['employee_id']);
                $res = $calc->calculate($emp, $l, [
                    'year' => $year, 'month' => $month, 'run_type' => $run['run_type'], 'holiday_fund' => $holiday,
                    'ytd' => $this->ytd($emp, $year, $runId, $run['period']),
                ]);
                $upd->execute([...array_map(fn($k) => $res[$k], self::AMOUNTS), json_encode($res['calc']), $l['id']]);
            }
            $this->pdo->prepare('UPDATE pr_runs SET warnings = ? WHERE id = ?')->execute([$p['warning'], $runId]);
        });
    }

    public function updateLine(int $runId, int $employeeId, array $inputs): void
    {
        $run = $this->run($runId);
        if ($run['status'] !== 'draft') throw new UserError('Only draft runs can be edited. Reopen the run first.');
        $sets = []; $vals = [];
        foreach (self::INPUTS as $k) {
            if (!array_key_exists($k, $inputs)) continue;
            $v = $inputs[$k];
            if (!is_numeric($v) || (float)$v < 0) throw new UserError('Amounts must be zero or positive numbers.');
            $sets[] = "$k = ?"; $vals[] = round((float)$v, 2);
        }
        if (!$sets) return;
        $st = $this->pdo->prepare('UPDATE pr_run_lines SET ' . implode(',', $sets) . ' WHERE run_id = ? AND employee_id = ?');
        $st->execute([...$vals, $runId, $employeeId]);
        if ($st->rowCount() === 0) throw new UserError('That employee is not on this run.');
        $this->calculateRun($runId);
    }

    public function addEmployee(int $runId, int $employeeId): void
    {
        $run = $this->run($runId);
        if ($run['status'] !== 'draft') throw new UserError('Only draft runs can be edited.');
        $emp = $this->employee($employeeId);
        [$year, $month] = array_map('intval', explode('-', $run['period']));
        $in = CyprusPayroll::defaultInputs($emp, $year, $month, $run['run_type']);
        $this->pdo->prepare('INSERT OR IGNORE INTO pr_run_lines (run_id, employee_id, ' . implode(',', self::INPUTS) . ') VALUES (?,?,?,?,?,?,?,?,?)')
                  ->execute([$runId, $employeeId, ...array_map(fn($k) => $in[$k], self::INPUTS)]);
        $this->calculateRun($runId);
    }

    public function removeEmployee(int $runId, int $employeeId): void
    {
        $run = $this->run($runId);
        if ($run['status'] !== 'draft') throw new UserError('Only draft runs can be edited.');
        $this->pdo->prepare('DELETE FROM pr_run_lines WHERE run_id = ? AND employee_id = ?')->execute([$runId, $employeeId]);
    }

    public function totals(int $runId): array
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) employees, ' . implode(',', array_map(fn($k) => "COALESCE(SUM($k),0) $k", [...self::AMOUNTS, 'reimbursement', 'other_deduction'])) .
                                  ' FROM pr_run_lines WHERE run_id = ?');
        $st->execute([$runId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        foreach ($t as $k => $v) $t[$k] = $k === 'employees' ? (int)$v : Ledger::r2((float)$v);
        return $t;
    }

    public static function periodEnd(string $period): string
    {
        return (new DateTime($period . '-01'))->modify('last day of this month')->format('Y-m-d');
    }

    /** Approve: lock the figures and post the payroll journal (accrued at period end). */
    public function approveRun(int $runId, int $userId): int
    {
        return $this->ledger->tx(function () use ($runId, $userId) {
            $run = $this->run($runId);
            if ($run['status'] !== 'draft') throw new UserError('This run has already been approved.');
            $this->calculateRun($runId);
            $t = $this->totals($runId);
            if ($t['employees'] === 0) throw new UserError('The run has no employees.');
            $L = $this->ledger;
            $label = ($run['run_type'] === 'thirteenth' ? '13th salary ' : 'Payroll ') . $run['period'];
            $dr = fn(string $k, float $v, string $d) => ['account_id' => $L->accountId($k), 'debit' => $v, 'description' => $d];
            $cr = fn(string $k, float $v, string $d) => ['account_id' => $L->accountId($k), 'credit' => $v, 'description' => $d];
            $lines = [
                $dr('PAY_GROSS', $t['gross'], 'Gross salaries'),
                $dr('PAY_ER_SI', $t['si_employer'] + $t['redundancy'] + $t['hrda'] + $t['holiday_fund'], 'Employer SI, Redundancy, HRDA, Holiday Fund'),
                $dr('PAY_ER_GESY', $t['gesy_employer'], 'Employer GESY'),
                $dr('PAY_ER_SCF', $t['scf'], 'Social Cohesion Fund'),
                $dr('PAY_ER_PF', $t['pf_employer'], 'Employer provident fund'),
                $dr('PAY_REIMB', $t['reimbursement'], 'Expense reimbursements'),
                $cr('PAY_NET', $t['net_pay'], 'Net salaries payable'),
                $cr('PAY_SI', $t['si_employee'] + $t['si_employer'] + $t['redundancy'] + $t['hrda'] + $t['holiday_fund'] + $t['scf'], 'Social Insurance Services'),
                $cr('PAY_GESY', $t['gesy_employee'] + $t['gesy_employer'], 'GESY contributions'),
                $cr('PAY_TAX', $t['income_tax'], 'PAYE income tax'),
                $cr('PAY_PF', $t['pf_employee'] + $t['pf_employer'], 'Provident fund'),
                $cr('PAY_OTHER', $t['other_deduction'], 'Other deductions'),
            ];
            $jid = $L->postJournal(['date' => self::periodEnd($run['period']), 'type' => 'payroll', 'memo' => $label,
                                    'reference' => $label, 'source_type' => 'payroll_run', 'source_id' => $runId, 'created_by' => $userId], $lines);
            $this->pdo->prepare("UPDATE pr_runs SET status = 'approved', journal_id = ?, approved_at = datetime('now') WHERE id = ?")->execute([$jid, $runId]);
            return $jid;
        });
    }

    public function reopenRun(int $runId, int $userId): void
    {
        $this->ledger->tx(function () use ($runId, $userId) {
            $run = $this->run($runId);
            if ($run['status'] !== 'approved') throw new UserError($run['status'] === 'paid' ? 'Paid runs cannot be reopened.' : 'Only approved runs can be reopened.');
            $later = $this->pdo->prepare("SELECT COUNT(*) FROM pr_runs WHERE status <> 'draft' AND id <> ? AND (period > ? OR (period = ? AND approved_at > ?))");
            $later->execute([$runId, $run['period'], $run['period'], $run['approved_at']]);
            if ((int)$later->fetchColumn() > 0) throw new UserError('Only the most recently approved run can be reopened.');
            if ($this->pdo->query("SELECT COUNT(*) FROM pr_runs WHERE status = 'draft'")->fetchColumn() > 0) throw new UserError('Delete the current draft run first.');
            if ($run['journal_id']) $this->ledger->reverseJournal((int)$run['journal_id'], $userId, null, 'Reopened payroll ' . $run['period']);
            $this->pdo->prepare("UPDATE pr_runs SET status = 'draft', journal_id = NULL, approved_at = NULL WHERE id = ?")->execute([$runId]);
        });
    }

    public function deleteRun(int $runId): void
    {
        $run = $this->run($runId);
        if ($run['status'] !== 'draft') throw new UserError('Only draft runs can be deleted.');
        $this->pdo->prepare('DELETE FROM pr_runs WHERE id = ?')->execute([$runId]);
    }

    /** Record payment of net salaries from a bank account. */
    public function payRun(int $runId, int $bankId, string $date, int $userId): int
    {
        return $this->ledger->tx(function () use ($runId, $bankId, $date, $userId) {
            $run = $this->run($runId);
            if ($run['status'] !== 'approved') throw new UserError($run['status'] === 'paid' ? 'This run is already paid.' : 'Approve the run before paying it.');
            $bank = $this->ledger->account($bankId);
            if (!$bank['is_bank']) throw new UserError('Choose a bank account.');
            $t = $this->totals($runId);
            $memo = 'Net salaries ' . $run['period'] . ($run['run_type'] === 'thirteenth' ? ' (13th salary)' : '');
            $jid = $this->ledger->postJournal(['date' => $date, 'type' => 'payment', 'memo' => $memo, 'reference' => $memo,
                                               'source_type' => 'payroll_run', 'source_id' => $runId, 'created_by' => $userId], [
                ['account_id' => $this->ledger->accountId('PAY_NET'), 'debit' => $t['net_pay'], 'description' => $memo],
                ['account_id' => $bankId, 'credit' => $t['net_pay'], 'description' => $memo],
            ]);
            $this->pdo->prepare("UPDATE pr_runs SET status = 'paid', payment_journal_id = ? WHERE id = ?")->execute([$jid, $runId]);
            return $jid;
        });
    }

    /** Statutory amounts for a period across all approved runs (regular + 13th). */
    public function periodContributions(string $period): array
    {
        $st = $this->pdo->prepare("SELECT e.id employee_id, e.code, e.first_name, e.last_name, e.si_number, e.tic, e.id_number,
                                          SUM(l.gross) gross, SUM(l.si_insurable) si_insurable, SUM(l.si_employee) si_employee, SUM(l.si_employer) si_employer,
                                          SUM(l.gesy_base) gesy_base, SUM(l.gesy_employee) gesy_employee, SUM(l.gesy_employer) gesy_employer,
                                          SUM(l.scf) scf, SUM(l.redundancy) redundancy, SUM(l.hrda) hrda, SUM(l.holiday_fund) holiday_fund,
                                          SUM(l.income_tax) income_tax
                                   FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id JOIN pr_employees e ON e.id = l.employee_id
                                   WHERE r.period = ? AND r.status IN ('approved','paid')
                                   GROUP BY e.id ORDER BY e.last_name, e.first_name");
        $st->execute([$period]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $num = ['gross', 'si_insurable', 'si_employee', 'si_employer', 'gesy_base', 'gesy_employee', 'gesy_employer', 'scf', 'redundancy', 'hrda', 'holiday_fund', 'income_tax'];
        $tot = array_fill_keys($num, 0.0);
        foreach ($rows as &$r) {
            foreach ($num as $k) { $r[$k] = Ledger::r2((float)$r[$k]); $tot[$k] = Ledger::r2($tot[$k] + $r[$k]); }
            $r['si_total'] = Ledger::r2($r['si_employee'] + $r['si_employer'] + $r['redundancy'] + $r['hrda'] + $r['holiday_fund'] + $r['scf']);
            $r['gesy_total'] = Ledger::r2($r['gesy_employee'] + $r['gesy_employer']);
        }
        unset($r);
        $tot['si_total'] = Ledger::r2($tot['si_employee'] + $tot['si_employer'] + $tot['redundancy'] + $tot['hrda'] + $tot['holiday_fund'] + $tot['scf']);
        $tot['gesy_total'] = Ledger::r2($tot['gesy_employee'] + $tot['gesy_employer']);
        $tot['sis_payment'] = Ledger::r2($tot['si_total'] + $tot['gesy_total']);
        $due = (new DateTime($period . '-01'))->modify('last day of next month')->format('Y-m-d');
        return ['period' => $period, 'rows' => $rows, 'totals' => $tot, 'due_date' => $due, 'payments' => $this->statutoryPayments($period)];
    }

    public function statutoryPayments(string $period): array
    {
        $st = $this->pdo->prepare("SELECT id, number, date, memo, source_id, reference FROM acc_journals WHERE source_type = 'payroll_statutory' AND reference LIKE ? AND status = 'posted'");
        $st->execute(['% ' . $period]);
        $out = ['si' => null, 'paye' => null];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
            if (str_starts_with($j['reference'], 'SIS ')) $out['si'] = $j;
            if (str_starts_with($j['reference'], 'PAYE ')) $out['paye'] = $j;
        }
        return $out;
    }

    /** Pay the Social Insurance Services (SI + funds + GESY) or the Tax Department (PAYE) for a period. */
    public function payStatutory(string $period, string $kind, int $bankId, string $date, int $userId): int
    {
        $c = $this->periodContributions($period);
        if (!$c['rows']) throw new UserError("No approved payroll for {$period}.");
        if ($c['payments'][$kind === 'si' ? 'si' : 'paye']) throw new UserError('This payment has already been recorded.');
        $bank = $this->ledger->account($bankId);
        if (!$bank['is_bank']) throw new UserError('Choose a bank account.');
        $L = $this->ledger; $t = $c['totals'];
        if ($kind === 'si') {
            $ref = "SIS {$period}";
            $lines = [
                ['account_id' => $L->accountId('PAY_SI'), 'debit' => $t['si_total'], 'description' => 'Social Insurance & funds ' . $period],
                ['account_id' => $L->accountId('PAY_GESY'), 'debit' => $t['gesy_total'], 'description' => 'GESY ' . $period],
                ['account_id' => $bankId, 'credit' => $t['sis_payment'], 'description' => 'Payment to Social Insurance Services ' . $period],
            ];
        } elseif ($kind === 'paye') {
            if ($t['income_tax'] <= 0) throw new UserError('No PAYE was withheld for this period.');
            $ref = "PAYE {$period}";
            $lines = [
                ['account_id' => $L->accountId('PAY_TAX'), 'debit' => $t['income_tax'], 'description' => 'PAYE ' . $period],
                ['account_id' => $bankId, 'credit' => $t['income_tax'], 'description' => 'Payment to Tax Department ' . $period],
            ];
        } else {
            throw new UserError('Unknown payment type.');
        }
        return $L->postJournal(['date' => $date, 'type' => 'payment', 'memo' => $lines[count($lines) - 1]['description'], 'reference' => $ref,
                                'source_type' => 'payroll_statutory', 'created_by' => $userId], $lines);
    }

    /** Per-employee totals for a tax year (annual summary and TD63 certificates). */
    public function annual(int $year, ?int $employeeId = null): array
    {
        $sql = "SELECT e.*, SUM(l.gross) gross, SUM(l.si_employee) si_employee, SUM(l.gesy_employee) gesy_employee,
                       SUM(l.pf_employee) pf_employee, SUM(l.income_tax) income_tax, SUM(l.net_pay) net_pay,
                       SUM(l.si_employer) si_employer, SUM(l.gesy_employer) gesy_employer, SUM(l.employer_cost) employer_cost,
                       SUM(l.reimbursement) reimbursement, SUM(l.other_deduction) other_deduction, COUNT(DISTINCT r.id) runs
                FROM pr_run_lines l JOIN pr_runs r ON r.id = l.run_id JOIN pr_employees e ON e.id = l.employee_id
                WHERE substr(r.period,1,4) = ? AND r.status IN ('approved','paid')" . ($employeeId ? ' AND e.id = ?' : '') . '
                GROUP BY e.id ORDER BY e.last_name, e.first_name';
        $st = $this->pdo->prepare($sql);
        $st->execute($employeeId ? [(string)$year, $employeeId] : [(string)$year]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            foreach (['gross', 'si_employee', 'gesy_employee', 'pf_employee', 'income_tax', 'net_pay', 'si_employer', 'gesy_employer', 'employer_cost', 'reimbursement', 'other_deduction'] as $k) {
                $r[$k] = Ledger::r2((float)$r[$k]);
            }
            if ((int)($r['opening_year'] ?? 0) === $year) {
                $r['opening'] = ['gross' => (float)$r['opening_gross'], 'tax' => (float)$r['opening_tax'], 'contribs' => (float)$r['opening_contribs']];
            }
        }
        unset($r);
        return $rows;
    }
}
