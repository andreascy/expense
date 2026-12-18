<?php
/**
 * Cyprus payroll calculator (monthly pay periods).
 *
 * Contributions per pay period
 *   Social Insurance  employee + employer % of earnings up to the monthly ceiling
 *   Redundancy Fund, HRDA levy, Holiday Fund (optional)   employer %, same ceiling
 *   Social Cohesion Fund   employer % of total earnings, no ceiling
 *   GESY (GHS)        employee + employer % of earnings, up to the annual cap
 *   Provident fund    employee / employer % of basic salary (per employee)
 *
 * PAYE income tax — cumulative method
 *   1. Project annual income = year-to-date + this period + remaining regular
 *      months at the current salary + the 13th salary not yet paid.
 *   2. Deduct allowable contributions (SI, GESY, provident fund, life
 *      insurance; capped at contrib_cap_pct of income), the first-employment
 *      exemption (20% capped, or 50%), other declared deductions and the 2026
 *      reform deductions declared on form T.D.59 (children, housing, green).
 *   3. Annual tax from the bands. Tax due to date = annual tax × income to
 *      date / projected income. This period = tax due to date − tax withheld.
 *   Raises, bonuses, leavers and the 13th salary therefore true up by year end.
 *
 * All rates live in the year's parameters (Payroll Settings), never here.
 */
class CyprusPayroll
{
    public function __construct(private array $p) {}

    public static function r2(float $v): float
    {
        $r = round($v, 2);
        return $r == 0.0 ? 0.0 : $r;
    }

    /** Progressive tax on annual taxable income. Bands: [[upper|null, rate%], ...] ascending. */
    public static function bandTax(float $taxable, array $bands): float
    {
        $tax = 0.0; $lower = 0.0;
        foreach ($bands as [$upper, $rate]) {
            $top = $upper === null ? $taxable : min($taxable, (float)$upper);
            if ($top > $lower) $tax += ($top - $lower) * (float)$rate / 100;
            if ($upper === null || $taxable <= (float)$upper) break;
            $lower = (float)$upper;
        }
        return self::r2($tax);
    }

    /** Fraction of the month the employee is employed (calendar days). */
    /**
     * 2026 reform deductions the employee has declared on form T.D.59. Only years whose
     * parameters define them allow them (none before 2026); housing and green are capped.
     */
    public static function reformDeductions(array $emp, array $p): array
    {
        $allowed = !empty($p['child_deduction']) || !empty($p['housing_deduction_cap']) || !empty($p['green_deduction_cap']);
        $children = $allowed ? max(0.0, (float)($emp['td59_children'] ?? 0)) : 0.0;
        $housing  = min(max(0.0, (float)($emp['td59_housing'] ?? 0)), (float)($p['housing_deduction_cap'] ?? 0));
        $green    = min(max(0.0, (float)($emp['td59_green'] ?? 0)), (float)($p['green_deduction_cap'] ?? 0));
        return ['children' => self::r2($children), 'housing' => self::r2($housing), 'green' => self::r2($green),
                'total' => self::r2($children + $housing + $green)];
    }

    /** Suggested child deduction for $n children, from the year's per-child amounts. */
    public static function childDeduction(int $n, array $p): float
    {
        $amounts = array_values($p['child_deduction'] ?? []);
        if (!$amounts || $n <= 0) return 0.0;
        $sum = 0.0;
        for ($i = 0; $i < $n; $i++) $sum += (float)($amounts[min($i, count($amounts) - 1)]);
        return self::r2($sum);
    }

    public static function monthFactor(array $emp, int $year, int $month): float
    {
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $last  = $first->modify('last day of this month');
        $days  = (int)$last->format('j');
        $start = !empty($emp['start_date']) ? new DateTimeImmutable($emp['start_date']) : $first;
        $end   = !empty($emp['end_date']) ? new DateTimeImmutable($emp['end_date']) : $last;
        $from  = max($start, $first);
        $to    = min($end, $last);
        if ($to < $from) return 0.0;
        $worked = (int)$from->diff($to)->days + 1;
        return $worked >= $days ? 1.0 : round($worked / $days, 6);
    }

    /** Months employed in the year (fractional), used to pro-rate the 13th salary. */
    public static function monthsEmployed(array $emp, int $year): float
    {
        $m = 0.0;
        for ($i = 1; $i <= 12; $i++) $m += self::monthFactor($emp, $year, $i);
        return round($m, 6);
    }

    public static function thirteenthAmount(array $emp, int $year): float
    {
        if (empty($emp['thirteenth_salary'])) return 0.0;
        return self::r2((float)$emp['basic_salary'] * self::monthsEmployed($emp, $year) / 12);
    }

    /** Default inputs for a new run line (pro-rated basic for joiners and leavers). */
    public static function defaultInputs(array $emp, int $year, int $month, string $runType): array
    {
        if ($runType === 'thirteenth') {
            return ['basic' => self::thirteenthAmount($emp, $year), 'allowance' => 0.0, 'overtime' => 0.0, 'bonus' => 0.0,
                    'other_taxable' => 0.0, 'reimbursement' => 0.0, 'other_deduction' => 0.0];
        }
        $f = self::monthFactor($emp, $year, $month);
        return ['basic' => self::r2((float)$emp['basic_salary'] * $f), 'allowance' => self::r2((float)$emp['fixed_allowance'] * $f),
                'overtime' => 0.0, 'bonus' => 0.0, 'other_taxable' => 0.0, 'reimbursement' => 0.0, 'other_deduction' => 0.0];
    }

    /**
     * @param array $emp  employee row
     * @param array $in   basic, allowance, overtime, bonus, other_taxable, reimbursement, other_deduction
     * @param array $ctx  year, month, run_type, holiday_fund (bool),
     *                    ytd: gross, tax, contribs, gesy_base, thirteenth_paid, period_si_base
     */
    public function calculate(array $emp, array $in, array $ctx): array
    {
        $p = $this->p;
        $year = (int)$ctx['year']; $month = (int)$ctx['month'];
        $is13 = ($ctx['run_type'] ?? 'regular') === 'thirteenth';
        $ytd = ($ctx['ytd'] ?? []) + ['gross' => 0.0, 'tax' => 0.0, 'contribs' => 0.0, 'gesy_base' => 0.0, 'thirteenth_paid' => false, 'period_si_base' => 0.0];

        $v = fn($k) => max(0.0, (float)($in[$k] ?? 0));
        $basic = $v('basic');
        $gross = self::r2($basic + $v('allowance') + $v('overtime') + $v('bonus') + $v('other_taxable'));
        $reimb = $v('reimbursement');
        $otherDed = $v('other_deduction');

        // ── Social Insurance and funds tied to the SI ceiling
        $ceiling = (float)$p['si_monthly_ceiling'];
        if ($is13 && empty($p['thirteenth_separate_si_ceiling'])) {
            $ceiling = max(0.0, $ceiling - (float)$ytd['period_si_base']);   // share December's ceiling
        }
        $siBase = min($gross, $ceiling);
        $siEe = self::r2($siBase * $p['si_employee_pct'] / 100);
        $siEr = self::r2($siBase * $p['si_employer_pct'] / 100);
        $red  = self::r2($siBase * $p['redundancy_employer_pct'] / 100);
        $hrda = self::r2($siBase * $p['hrda_employer_pct'] / 100);
        $hol  = !empty($ctx['holiday_fund']) ? self::r2($siBase * $p['holiday_fund_employer_pct'] / 100) : 0.0;
        $scf  = self::r2($gross * $p['scf_employer_pct'] / 100);

        // ── GESY, capped on annual earnings
        $gesyRoom = max(0.0, (float)$p['gesy_annual_cap'] - (float)$ytd['gesy_base']);
        $gesyBase = min($gross, $gesyRoom);
        $gesyEe = self::r2($gesyBase * $p['gesy_employee_pct'] / 100);
        $gesyEr = self::r2($gesyBase * $p['gesy_employer_pct'] / 100);

        // ── Provident fund on basic salary
        $pfEe = self::r2($basic * (float)($emp['pf_employee_pct'] ?? 0) / 100);
        $pfEr = self::r2($basic * (float)($emp['pf_employer_pct'] ?? 0) / 100);

        $contribs = $siEe + $gesyEe + $pfEe;

        // ── PAYE: project the year
        $monthlyRegular = (float)$emp['basic_salary'] + (float)$emp['fixed_allowance'];
        $futureFactor = 0.0;
        $futureSi = 0.0;
        if (!$is13) {
            for ($m = $month + 1; $m <= 12; $m++) {
                $f = self::monthFactor($emp, $year, $m);
                $futureFactor += $f;
                $futureSi += min($monthlyRegular * $f, (float)$p['si_monthly_ceiling']) * $p['si_employee_pct'] / 100;
            }
        }
        $thirteenthPending = (!$is13 && !$ytd['thirteenth_paid']) ? self::thirteenthAmount($emp, $year) : 0.0;
        if ($thirteenthPending > 0) $futureSi += min($thirteenthPending, (float)$p['si_monthly_ceiling']) * $p['si_employee_pct'] / 100;
        $futureGross = $monthlyRegular * $futureFactor + $thirteenthPending;
        $futureGesy = $futureGross * $p['gesy_employee_pct'] / 100;
        $futurePf = (float)$emp['basic_salary'] * $futureFactor * (float)($emp['pf_employee_pct'] ?? 0) / 100;

        $toDate = (float)$ytd['gross'] + $gross;
        $projected = self::r2($toDate + $futureGross);

        $exemption = match ((string)($emp['tax_exemption'] ?? 'none')) {
            '20'    => min($projected * 0.20, (float)$p['exemption_20_cap']),
            '50'    => $projected * 0.50,
            default => 0.0,
        };
        $exemption = self::r2($exemption);
        $projContribs = self::r2((float)$ytd['contribs'] + $contribs + $futureSi + $futureGesy + $futurePf + (float)($emp['life_insurance_annual'] ?? 0));
        $contribDeduction = self::r2(min($projContribs, max(0.0, $projected - $exemption) * $p['contrib_cap_pct'] / 100));
        $otherAnnual = (float)($emp['other_annual_deductions'] ?? 0);
        $reform = self::reformDeductions($emp, $p);
        $taxable = self::r2(max(0.0, $projected - $exemption - $contribDeduction - $otherAnnual - $reform['total']));
        $annualTax = self::bandTax($taxable, $p['tax_bands']);
        $taxToDate = $projected > 0 ? self::r2($annualTax * $toDate / $projected) : 0.0;
        $tax = self::r2(max(0.0, $taxToDate - (float)$ytd['tax']));

        $net = self::r2($gross - $siEe - $gesyEe - $pfEe - $tax - $otherDed + $reimb);
        $cost = self::r2($gross + $siEr + $red + $hrda + $hol + $scf + $gesyEr + $pfEr + $reimb);

        return [
            'gross' => $gross, 'si_insurable' => self::r2($siBase), 'si_employee' => $siEe, 'si_employer' => $siEr,
            'gesy_base' => self::r2($gesyBase), 'gesy_employee' => $gesyEe, 'gesy_employer' => $gesyEr,
            'scf' => $scf, 'redundancy' => $red, 'hrda' => $hrda, 'holiday_fund' => $hol,
            'pf_employee' => $pfEe, 'pf_employer' => $pfEr, 'income_tax' => $tax,
            'net_pay' => $net, 'employer_cost' => $cost,
            'calc' => [
                'ytd_gross' => self::r2((float)$ytd['gross']), 'ytd_tax' => self::r2((float)$ytd['tax']),
                'future_months' => round($futureFactor, 4), 'thirteenth_pending' => $thirteenthPending,
                'projected_annual_income' => $projected, 'exemption' => $exemption,
                'projected_contributions' => $projContribs, 'contribution_deduction' => $contribDeduction,
                'other_deductions' => self::r2($otherAnnual),
                'child_deduction' => $reform['children'], 'housing_deduction' => $reform['housing'], 'green_deduction' => $reform['green'],
                'taxable_annual' => $taxable,
                'annual_tax' => $annualTax, 'tax_due_to_date' => $taxToDate,
                'effective_rate' => $projected > 0 ? round($annualTax / $projected * 100, 2) : 0.0,
                'si_ceiling_applied' => $gross > $ceiling,
            ],
        ];
    }
}
