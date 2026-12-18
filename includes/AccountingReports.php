<?php
/**
 * Financial reports computed directly from posted journals.
 * Reversed journals stay in the data alongside their reversals, so they net
 * to zero without special-casing.
 */
require_once __DIR__ . '/Ledger.php';

class AccountingReports
{
    /** VAT 4 boxes in form order, with their official meaning. */
    public const VAT_BOXES = [
        '1'   => 'VAT due on sales and other outputs',
        '2'   => 'VAT due on acquisitions of goods from other EU member states',
        '3'   => 'Total VAT due (boxes 1 + 2)',
        '4'   => 'VAT reclaimed on purchases and other inputs (including EU acquisitions)',
        '5'   => 'Net VAT to pay (+) or to reclaim (–) (box 3 – box 4)',
        '6'   => 'Total value of sales and other outputs excluding VAT (includes boxes 8A, 8B, 9, 10)',
        '7'   => 'Total value of purchases and other inputs excluding VAT (includes boxes 11A, 11B)',
        '8A'  => 'Supplies of goods to other EU member states',
        '8B'  => 'Services supplied to taxable persons in other EU member states (reverse charge)',
        '9'   => 'Zero-rated supplies and exports outside the EU',
        '10'  => 'Exempt supplies and other out-of-scope sales',
        '11A' => 'Acquisitions of goods from other EU member states',
        '11B' => 'Services received from other EU member states',
    ];

    public function __construct(private PDO $pdo, private Ledger $ledger) {}

    private static function r2(float $v): float { return Ledger::r2($v); }

    /** Start of the financial year containing $date. */
    public function fyStart(string $date): string
    {
        $m = max(1, min(12, (int)$this->ledger->setting('ACC_FY_START_MONTH', '1')));
        $y = (int)substr($date, 0, 4);
        if ((int)substr($date, 5, 2) < $m) $y--;
        return sprintf('%04d-%02d-01', $y, $m);
    }

    public static function dayBefore(string $date): string
    {
        return (new DateTime($date))->modify('-1 day')->format('Y-m-d');
    }

    /** account_id => [dr, cr] for journals dated within [from, to] (from = null: since the beginning). */
    public function movements(?string $from, string $to): array
    {
        $sql = 'SELECT l.account_id, SUM(l.debit) dr, SUM(l.credit) cr
                FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                WHERE j.date <= ?' . ($from ? ' AND j.date >= ?' : '') . ' GROUP BY l.account_id';
        $st = $this->pdo->prepare($sql);
        $st->execute($from ? [$to, $from] : [$to]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['account_id']] = [(float)$r['dr'], (float)$r['cr']];
        return $out;
    }

    public function accounts(bool $includeInactive = true): array
    {
        $rows = $this->pdo->query('SELECT * FROM acc_accounts' . ($includeInactive ? '' : ' WHERE active = 1') . ' ORDER BY code')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(int)$r['id']] = $r;
        return $out;
    }

    /** Signed balance in the account's natural direction (debit-normal for assets and expenses). */
    public static function natural(array $acc, float $dr, float $cr): float
    {
        return in_array($acc['type'], ['asset', 'expense'], true) ? $dr - $cr : $cr - $dr;
    }

    /** Net profit (income – expenses) over a range. */
    public function netProfit(?string $from, string $to): float
    {
        $accs = $this->accounts();
        $np = 0.0;
        foreach ($this->movements($from, $to) as $id => [$dr, $cr]) {
            $t = $accs[$id]['type'] ?? '';
            if ($t === 'income' || $t === 'expense') $np += $cr - $dr;
        }
        return self::r2($np);
    }

    // ── Trial balance ──────────────────────────────────────────────────────────

    public function trialBalance(string $asAt): array
    {
        $fy   = $this->fyStart($asAt);
        $accs = $this->accounts();
        $bs   = $this->movements(null, $asAt);
        $pl   = $this->movements($fy, $asAt);
        $priorProfit = $this->netProfit(null, self::dayBefore($fy));
        $reId = $this->ledger->accountId('RETAINED');

        $rows = []; $tdr = 0.0; $tcr = 0.0;
        foreach ($accs as $id => $a) {
            $isPl = in_array($a['type'], ['income', 'expense'], true);
            [$dr, $cr] = ($isPl ? $pl : $bs)[$id] ?? [0.0, 0.0];
            if ($id === $reId) $cr += $priorProfit;           // prior years' results roll into retained earnings
            $bal = self::r2($dr - $cr);
            if ($bal == 0.0) continue;
            $rows[] = ['id' => $id, 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'],
                       'debit' => $bal > 0 ? $bal : 0.0, 'credit' => $bal < 0 ? -$bal : 0.0];
            if ($bal > 0) $tdr += $bal; else $tcr -= $bal;
        }
        return ['as_at' => $asAt, 'fy_start' => $fy, 'rows' => $rows, 'total_debit' => self::r2($tdr), 'total_credit' => self::r2($tcr)];
    }

    // ── Profit & loss ──────────────────────────────────────────────────────────

    public function profitLoss(string $from, string $to): array
    {
        $accs = $this->accounts();
        $mv = $this->movements($from, $to);
        $sections = ['revenue' => [], 'cost_of_sales' => [], 'other_income' => [], 'expenses' => [], 'tax' => []];
        foreach ($accs as $id => $a) {
            if (!in_array($a['type'], ['income', 'expense'], true)) continue;
            [$dr, $cr] = $mv[$id] ?? [0.0, 0.0];
            $amt = self::r2(self::natural($a, $dr, $cr));
            if ($amt == 0.0) continue;
            $key = match (true) {
                $a['type'] === 'income' && $a['subtype'] === 'revenue' => 'revenue',
                $a['type'] === 'income'                                => 'other_income',
                $a['subtype'] === 'cost_of_sales'                      => 'cost_of_sales',
                $a['subtype'] === 'tax'                                => 'tax',
                default                                                => 'expenses',
            };
            $sections[$key][] = ['id' => $id, 'code' => $a['code'], 'name' => $a['name'], 'amount' => $amt];
        }
        $sum = fn($k) => self::r2(array_sum(array_column($sections[$k], 'amount')));
        $revenue = $sum('revenue'); $cos = $sum('cost_of_sales'); $other = $sum('other_income');
        $exp = $sum('expenses'); $tax = $sum('tax');
        $gross = self::r2($revenue - $cos);
        $before = self::r2($gross + $other - $exp);
        return [
            'from' => $from, 'to' => $to, 'sections' => $sections,
            'totals' => ['revenue' => $revenue, 'cost_of_sales' => $cos, 'gross_profit' => $gross, 'other_income' => $other,
                         'expenses' => $exp, 'profit_before_tax' => $before, 'tax' => $tax, 'net_profit' => self::r2($before - $tax)],
        ];
    }

    // ── Balance sheet ──────────────────────────────────────────────────────────

    public function balanceSheet(string $asAt): array
    {
        $fy   = $this->fyStart($asAt);
        $accs = $this->accounts();
        $mv   = $this->movements(null, $asAt);
        $groups = ['non_current_assets' => [], 'current_assets' => [], 'current_liabilities' => [], 'non_current_liabilities' => [], 'equity' => []];
        foreach ($accs as $id => $a) {
            if (in_array($a['type'], ['income', 'expense'], true)) continue;
            [$dr, $cr] = $mv[$id] ?? [0.0, 0.0];
            $amt = self::r2(self::natural($a, $dr, $cr));
            if ($amt == 0.0) continue;
            $key = match (true) {
                $a['type'] === 'asset' && $a['subtype'] === 'fixed_asset'                => 'non_current_assets',
                $a['type'] === 'asset'                                                   => 'current_assets',
                $a['type'] === 'liability' && $a['subtype'] === 'long_term_liability'    => 'non_current_liabilities',
                $a['type'] === 'liability'                                               => 'current_liabilities',
                default                                                                  => 'equity',
            };
            $groups[$key][] = ['id' => $id, 'code' => $a['code'], 'name' => $a['name'], 'amount' => $amt];
        }
        $prior = $this->netProfit(null, self::dayBefore($fy));
        $current = $this->netProfit($fy, $asAt);
        if ($prior != 0.0) $groups['equity'][] = ['id' => null, 'code' => '', 'name' => 'Retained earnings – prior years', 'amount' => $prior];
        if ($current != 0.0) $groups['equity'][] = ['id' => null, 'code' => '', 'name' => 'Current year earnings', 'amount' => $current];

        $t = [];
        foreach ($groups as $k => $rows) $t[$k] = self::r2(array_sum(array_column($rows, 'amount')));
        $assets = self::r2($t['non_current_assets'] + $t['current_assets']);
        $liab   = self::r2($t['current_liabilities'] + $t['non_current_liabilities']);
        return [
            'as_at' => $asAt, 'fy_start' => $fy, 'groups' => $groups,
            'totals' => $t + ['assets' => $assets, 'liabilities' => $liab, 'net_assets' => self::r2($assets - $liab),
                              'liabilities_and_equity' => self::r2($liab + $t['equity'])],
            'balanced' => abs($assets - ($liab + $t['equity'])) < 0.01,
        ];
    }

    // ── General ledger ─────────────────────────────────────────────────────────

    public function generalLedger(int $accountId, string $from, string $to, ?int $contactId = null): array
    {
        $acc = $this->ledger->account($accountId);
        $isPl = in_array($acc['type'], ['income', 'expense'], true);
        $openFrom = $isPl ? $this->fyStart($from) : null;   // P&L accounts restart each financial year

        $cWhere = $contactId ? ' AND l.contact_id = ?' : '';
        $params = [$accountId, self::dayBefore($from)];
        $sql = 'SELECT COALESCE(SUM(l.debit),0), COALESCE(SUM(l.credit),0) FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                WHERE l.account_id = ? AND j.date <= ?' . ($openFrom ? ' AND j.date >= ?' : '') . $cWhere;
        if ($openFrom) $params[] = $openFrom;
        if ($contactId) $params[] = $contactId;
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        [$odr, $ocr] = $st->fetch(PDO::FETCH_NUM);
        $opening = self::r2(self::natural($acc, (float)$odr, (float)$ocr));

        $params = [$accountId, $from, $to];
        if ($contactId) $params[] = $contactId;
        $st = $this->pdo->prepare('SELECT j.id journal_id, j.number, j.date, j.type, j.memo, j.reference, j.source_type, j.source_id,
                                          l.description, l.debit, l.credit, l.tax_code, c.name contact_name
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                                   LEFT JOIN acc_contacts c ON c.id = l.contact_id
                                   WHERE l.account_id = ? AND j.date BETWEEN ? AND ?' . $cWhere . '
                                   ORDER BY j.date, j.id, l.id');
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $bal = $opening; $tdr = 0.0; $tcr = 0.0;
        foreach ($rows as &$r) {
            $r['debit'] = (float)$r['debit']; $r['credit'] = (float)$r['credit'];
            $tdr += $r['debit']; $tcr += $r['credit'];
            $bal = self::r2($bal + self::natural($acc, $r['debit'], $r['credit']));
            $r['balance'] = $bal;
        }
        unset($r);
        return ['account' => $acc, 'from' => $from, 'to' => $to, 'opening' => $opening, 'rows' => $rows,
                'total_debit' => self::r2($tdr), 'total_credit' => self::r2($tcr), 'closing' => $bal];
    }

    // ── Aged receivables / payables ────────────────────────────────────────────

    public function aged(string $dir, string $asAt): array
    {
        $types = $dir === 'sales' ? ['sales_invoice', 'sales_credit'] : ['purchase_bill', 'purchase_credit'];
        $st = $this->pdo->prepare("SELECT d.*, c.name contact_name,
                    (SELECT COALESCE(SUM(p.amount),0) FROM acc_payments p WHERE p.document_id = d.id AND p.status = 'posted' AND p.date <= ?) paid_asat
                FROM acc_documents d LEFT JOIN acc_contacts c ON c.id = d.contact_id
                WHERE d.doc_type IN (?, ?) AND d.status IN ('posted','paid') AND d.issue_date <= ?
                ORDER BY c.name, d.due_date");
        $st->execute([$asAt, $types[0], $types[1], $asAt]);
        $buckets = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];
        $contacts = []; $totals = array_fill_keys([...$buckets, 'total'], 0.0); $docs = [];
        $asAtTs = strtotime($asAt);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $out = self::r2((float)$d['total'] - (float)$d['paid_asat']);
            if (abs($out) < 0.005) continue;
            if (Ledger::DOC_TYPES[$d['doc_type']]['sign'] < 0) $out = -$out;
            $days = (int)floor(($asAtTs - strtotime($d['due_date'] ?: $d['issue_date'])) / 86400);
            $b = $days <= 0 ? 'current' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90_plus')));
            $cid = (int)$d['contact_id'];
            $contacts[$cid] ??= ['contact_id' => $cid, 'name' => $d['contact_name'] ?? '—'] + array_fill_keys([...$buckets, 'total'], 0.0);
            $contacts[$cid][$b] = self::r2($contacts[$cid][$b] + $out);
            $contacts[$cid]['total'] = self::r2($contacts[$cid]['total'] + $out);
            $totals[$b] = self::r2($totals[$b] + $out);
            $totals['total'] = self::r2($totals['total'] + $out);
            $docs[] = ['id' => (int)$d['id'], 'number' => $d['number'], 'doc_type' => $d['doc_type'], 'contact_id' => $cid,
                       'contact_name' => $d['contact_name'], 'issue_date' => $d['issue_date'], 'due_date' => $d['due_date'],
                       'outstanding' => $out, 'days_overdue' => max(0, $days), 'bucket' => $b];
        }
        return ['as_at' => $asAt, 'contacts' => array_values($contacts), 'totals' => $totals, 'documents' => $docs];
    }

    // ── VAT return (VAT 4) ─────────────────────────────────────────────────────

    public function vatReturn(string $from, string $to): array
    {
        $st = $this->pdo->prepare('SELECT l.tax_code, t.name, t.rate, t.direction, t.vat_type,
                                          SUM(l.tax_base) base, SUM(l.tax_amount) vat, COUNT(*) n
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                                   JOIN acc_tax_codes t ON t.code = l.tax_code
                                   WHERE l.tax_code IS NOT NULL AND j.date BETWEEN ? AND ?
                                   GROUP BY l.tax_code ORDER BY t.sort_order');
        $st->execute([$from, $to]);
        $box = array_fill_keys(array_keys(self::VAT_BOXES), 0.0);
        $codes = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $base = (float)$r['base']; $vat = (float)$r['vat'];
            $boxes = [];
            if ($r['direction'] === 'sales') {
                switch ($r['vat_type']) {
                    case 'standard':    $boxes = ['1' => $vat, '6' => $base]; break;
                    case 'zero':
                    case 'export':      $boxes = ['6' => $base, '9' => $base]; break;
                    case 'exempt':      $boxes = ['6' => $base, '10' => $base]; break;
                    case 'eu_goods':    $boxes = ['6' => $base, '8A' => $base]; break;
                    case 'eu_services': $boxes = ['6' => $base, '8B' => $base]; break;
                }
            } else {
                switch ($r['vat_type']) {
                    case 'standard':       $boxes = ['4' => $vat, '7' => $base]; break;
                    case 'zero':           $boxes = ['7' => $base]; break;
                    case 'rc_eu_goods':    $boxes = ['2' => $vat, '4' => $vat, '7' => $base, '11A' => $base]; break;
                    case 'rc_eu_services': $boxes = ['1' => $vat, '4' => $vat, '7' => $base, '11B' => $base]; break;
                    case 'rc_domestic':    $boxes = ['1' => $vat, '4' => $vat, '7' => $base]; break;
                }
            }
            foreach ($boxes as $k => $v) $box[$k] += $v;
            $codes[] = ['code' => $r['tax_code'], 'name' => $r['name'], 'rate' => (float)$r['rate'], 'direction' => $r['direction'],
                        'vat_type' => $r['vat_type'], 'base' => self::r2($base), 'vat' => self::r2($vat), 'lines' => (int)$r['n'],
                        'boxes' => array_keys($boxes)];
        }
        $box['3'] = $box['1'] + $box['2'];
        $box['5'] = $box['3'] - $box['4'];
        foreach ($box as $k => $v) $box[$k] = self::r2($v);
        return ['from' => $from, 'to' => $to, 'boxes' => $box, 'labels' => self::VAT_BOXES, 'codes' => $codes];
    }

    public function vatTransactions(string $from, string $to, ?string $code = null): array
    {
        $st = $this->pdo->prepare('SELECT j.id journal_id, j.number, j.date, j.memo, j.reference, j.source_type, j.source_id,
                                          l.tax_code, l.tax_base, l.tax_amount, l.description, c.name contact_name, a.code account_code
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                                   JOIN acc_accounts a ON a.id = l.account_id
                                   LEFT JOIN acc_contacts c ON c.id = l.contact_id
                                   WHERE l.tax_code IS NOT NULL AND j.date BETWEEN ? AND ?' . ($code ? ' AND l.tax_code = ?' : '') . '
                                   ORDER BY j.date, j.id');
        $st->execute($code ? [$from, $to, $code] : [$from, $to]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Recapitulative statement (VIES): EU supplies per customer VAT number. */
    public function vies(string $from, string $to): array
    {
        $st = $this->pdo->prepare("SELECT c.id contact_id, c.name, c.vat_number, c.country,
                                          SUM(CASE WHEN t.vat_type = 'eu_goods' THEN l.tax_base ELSE 0 END) goods,
                                          SUM(CASE WHEN t.vat_type = 'eu_services' THEN l.tax_base ELSE 0 END) services
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                                   JOIN acc_tax_codes t ON t.code = l.tax_code
                                   LEFT JOIN acc_contacts c ON c.id = l.contact_id
                                   WHERE t.vat_type IN ('eu_goods','eu_services') AND j.date BETWEEN ? AND ?
                                   GROUP BY c.id ORDER BY c.name");
        $st->execute([$from, $to]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['goods'] = self::r2((float)$r['goods']); $r['services'] = self::r2((float)$r['services']);
            $r['missing_vat_number'] = trim((string)$r['vat_number']) === '';
            $rows[] = $r;
        }
        return $rows;
    }

    // ── Overview dashboard ─────────────────────────────────────────────────────

    public function dashboard(string $today): array
    {
        $accs = $this->accounts();
        $all  = $this->movements(null, $today);
        $bankRows = []; $cash = 0.0;
        foreach ($accs as $id => $a) {
            if (!$a['is_bank'] || !$a['active']) continue;
            [$dr, $cr] = $all[$id] ?? [0.0, 0.0];
            $bal = self::r2($dr - $cr);
            $cash += $bal;
            $bankRows[] = ['id' => $id, 'code' => $a['code'], 'name' => $a['name'], 'balance' => $bal];
        }
        $vatPos = 0.0;
        foreach (['VAT_OUT', 'VAT_CONTROL'] as $k) { [$dr, $cr] = $all[$this->ledger->accountId($k)] ?? [0, 0]; $vatPos += $cr - $dr; }
        [$dr, $cr] = $all[$this->ledger->accountId('VAT_IN')] ?? [0, 0]; $vatPos -= $dr - $cr;

        $ar = $this->aged('sales', $today);
        $ap = $this->aged('purchases', $today);
        $fy = $this->fyStart($today);
        $pl = $this->profitLoss($fy, $today);

        // Income and expenses per month, last 12 months
        $start = (new DateTime(substr($today, 0, 7) . '-01'))->modify('-11 months')->format('Y-m-d');
        $st = $this->pdo->prepare("SELECT substr(j.date,1,7) ym, a.type, SUM(l.credit - l.debit) amt
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id JOIN acc_accounts a ON a.id = l.account_id
                                   WHERE a.type IN ('income','expense') AND j.date BETWEEN ? AND ? GROUP BY ym, a.type");
        $st->execute([$start, $today]);
        $months = [];
        for ($d = new DateTime($start), $i = 0; $i < 12; $i++, $d->modify('+1 month')) $months[$d->format('Y-m')] = ['month' => $d->format('Y-m'), 'income' => 0.0, 'expenses' => 0.0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!isset($months[$r['ym']])) continue;
            if ($r['type'] === 'income') $months[$r['ym']]['income'] = self::r2((float)$r['amt']);
            else $months[$r['ym']]['expenses'] = self::r2(-(float)$r['amt']);
        }

        $overdue = array_values(array_filter($ar['documents'], fn($d) => $d['days_overdue'] > 0 && $d['outstanding'] > 0));
        usort($overdue, fn($a, $b) => $b['days_overdue'] <=> $a['days_overdue']);
        $dueBills = array_values(array_filter($ap['documents'], fn($d) => $d['outstanding'] > 0));
        usort($dueBills, fn($a, $b) => strcmp($a['due_date'], $b['due_date']));

        return [
            'today' => $today, 'fy_start' => $fy,
            'cash' => self::r2($cash), 'banks' => $bankRows,
            'receivables' => $ar['totals']['total'], 'receivables_overdue' => self::r2($ar['totals']['total'] - $ar['totals']['current']),
            'payables' => $ap['totals']['total'], 'payables_overdue' => self::r2($ap['totals']['total'] - $ap['totals']['current']),
            'vat_position' => self::r2($vatPos),
            'pl' => $pl['totals'],
            'months' => array_values($months),
            'overdue_invoices' => array_slice($overdue, 0, 6),
            'upcoming_bills' => array_slice($dueBills, 0, 6),
        ];
    }
}
