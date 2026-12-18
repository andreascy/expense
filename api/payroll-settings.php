<?php
/**
 * Payroll rates per tax year and payroll options (administrators only).
 * GET [?year=]                                       years, parameters for a year, built-in defaults
 * POST {action: save_year, year, params}             validate and save a year's parameters
 * POST {action: copy_year, from, to}                 start a new year from an existing one
 * POST {action: settings, settings}                  employer details and options
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

require_admin();
$pdo = getDb();
$L = ledger();

const PR_SETTINGS = ['PAYROLL_HOLIDAY_FUND' => '0', 'PAYROLL_EMPLOYER_SI_NO' => '', 'PAYROLL_EMPLOYER_TIC' => '', 'PAYROLL_PAY_DAY' => 'last'];
const PCT_FIELDS = ['si_employee_pct', 'si_employer_pct', 'gesy_employee_pct', 'gesy_employer_pct', 'scf_employer_pct',
                    'redundancy_employer_pct', 'hrda_employer_pct', 'holiday_fund_employer_pct', 'contrib_cap_pct'];
const AMT_FIELDS = ['si_monthly_ceiling', 'gesy_annual_cap', 'exemption_20_cap', 'housing_deduction_cap', 'green_deduction_cap'];

function years(PDO $pdo): array
{
    return array_map('intval', $pdo->query('SELECT year FROM pr_years ORDER BY year DESC')->fetchAll(PDO::FETCH_COLUMN));
}

function validate_params(array $p): array
{
    $out = [];
    foreach (PCT_FIELDS as $f) {
        $v = $p[$f] ?? null;
        if (!is_numeric($v) || $v < 0 || $v > 100) throw new UserError(str_replace('_', ' ', $f) . ' must be a percentage between 0 and 100.');
        $out[$f] = round((float)$v, 4);
    }
    foreach (AMT_FIELDS as $f) {
        $v = $p[$f] ?? null;
        if (!is_numeric($v) || $v < 0) throw new UserError(str_replace('_', ' ', $f) . ' must be zero or a positive amount.');
        $out[$f] = round((float)$v, 2);
    }
    $out['thirteenth_separate_si_ceiling'] = !empty($p['thirteenth_separate_si_ceiling']);
    $child = array_values((array)($p['child_deduction'] ?? []));
    if (count($child) > 5) throw new UserError('Enter up to five child deduction amounts.');
    foreach ($child as $i => $v) {
        if (!is_numeric($v) || $v < 0) throw new UserError('Child deduction amounts must be zero or positive.');
        $child[$i] = round((float)$v, 2);
    }
    $out['child_deduction'] = $child;
    $bands = $p['tax_bands'] ?? [];
    if (!is_array($bands) || count($bands) < 2) throw new UserError('Enter at least two income tax bands.');
    $clean = []; $prev = 0.0;
    foreach (array_values($bands) as $i => $band) {
        [$upper, $rate] = [$band[0] ?? null, $band[1] ?? null];
        $last = $i === count($bands) - 1;
        if (!is_numeric($rate) || $rate < 0 || $rate > 100) throw new UserError('Band ' . ($i + 1) . ': rate must be 0–100%.');
        if ($last) {
            $upper = null;
        } else {
            if (!is_numeric($upper) || (float)$upper <= $prev) throw new UserError('Band ' . ($i + 1) . ': upper limit must be higher than the band before it.');
            $upper = (float)$upper; $prev = $upper;
        }
        $clean[] = [$upper, (float)$rate];
    }
    $out['tax_bands'] = $clean;
    $out['verify'] = array_values(array_filter((array)($p['verify'] ?? []), 'is_string'));
    $out['notes'] = mb_substr(trim((string)($p['notes'] ?? '')), 0, 2000);
    return $out;
}

if (req_method() === 'GET') {
    $ys = years($pdo);
    $year = (int)($_GET['year'] ?? ($ys[0] ?? date('Y')));
    $st = $pdo->prepare('SELECT params_json, updated_at FROM pr_years WHERE year = ?');
    $st->execute([$year]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $settings = [];
    foreach (PR_SETTINGS as $k => $def) $settings[$k] = $L->setting($k, $def);
    $used = $pdo->prepare("SELECT COUNT(*) FROM pr_runs WHERE substr(period,1,4) = ? AND status <> 'draft'");
    $used->execute([(string)$year]);
    json_out(['years' => $ys, 'year' => $year, 'exists' => (bool)$row,
              'params' => $row ? json_decode($row['params_json'], true) + defaultPayrollParams($year) : defaultPayrollParams($year),
              'updated_at' => $row['updated_at'] ?? null, 'approved_runs' => (int)$used->fetchColumn(), 'settings' => $settings]);
}
if (req_method() !== 'POST') json_error('Method not allowed', 405);
$b = req_body();

switch ($b['action'] ?? '') {
    case 'save_year':
        $year = (int)($b['year'] ?? 0);
        if ($year < 2000 || $year > 2100) throw new UserError('Choose a valid tax year.');
        $params = validate_params((array)($b['params'] ?? []));
        $pdo->prepare("INSERT INTO pr_years (year, params_json, updated_at) VALUES (?, ?, datetime('now'))
                       ON CONFLICT(year) DO UPDATE SET params_json = excluded.params_json, updated_at = excluded.updated_at")
            ->execute([$year, json_encode($params)]);
        json_out(['ok' => true, 'years' => years($pdo)]);

    case 'copy_year':
        $from = (int)($b['from'] ?? 0); $to = (int)($b['to'] ?? 0);
        if ($to < 2000 || $to > 2100) throw new UserError('Choose a valid tax year.');
        $st = $pdo->prepare('SELECT params_json FROM pr_years WHERE year = ?');
        $st->execute([$from]);
        $json = $st->fetchColumn();
        if (!$json) throw new UserError("No parameters saved for {$from}.");
        $p = json_decode($json, true);
        $p['verify'] = ['si_monthly_ceiling', 'tax_bands', 'gesy_annual_cap'];
        $p['notes'] = "Copied from {$from}. Confirm every rate against the official {$to} figures before running payroll.";
        $ins = $pdo->prepare('INSERT OR IGNORE INTO pr_years (year, params_json) VALUES (?, ?)');
        $ins->execute([$to, json_encode($p)]);
        if ($ins->rowCount() === 0) throw new UserError("Parameters for {$to} already exist.");
        json_out(['ok' => true, 'years' => years($pdo)]);

    case 'settings':
        foreach ((array)($b['settings'] ?? []) as $k => $v) {
            if (!array_key_exists($k, PR_SETTINGS)) continue;
            $v = trim((string)$v);
            if ($k === 'PAYROLL_HOLIDAY_FUND') $v = in_array($v, ['1', 'true', 'on'], true) ? '1' : '0';
            $L->setSetting($k, mb_substr($v, 0, 200));
        }
        json_out(['ok' => true]);
}
json_error('Unknown action.');
