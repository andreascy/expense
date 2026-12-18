<?php
/**
 * Financial reports and VAT.
 * GET ?report=dashboard|trial_balance|profit_loss|balance_sheet|general_ledger|aged_receivables|aged_payables
 *            |vat_return|vat_transactions|vies|vat_returns   (+ from, to, as_at, account_id, contact_id, code)
 * GET ?report=...&format=csv     CSV download of the same data
 * POST {action: file_vat, from, to, lock}     file a VAT return: settlement journal + optional lock
 * POST {action: pay_vat, return_id, bank_account_id, date}
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$uid  = (int)$user['id'];
$pdo  = getDb();
$L    = ledger();
$R    = reports();

$today = date('Y-m-d');
$from  = valid_date($_GET['from'] ?? '') ? $_GET['from'] : $R->fyStart($today);
$to    = valid_date($_GET['to'] ?? '') ? $_GET['to'] : $today;
$asAt  = valid_date($_GET['as_at'] ?? '') ? $_GET['as_at'] : $today;

function vat_returns(PDO $pdo): array
{
    $rows = $pdo->query('SELECT v.*, j.number journal_number, u.name filed_by,
                                (SELECT p.id FROM acc_journals p WHERE p.source_type = \'vat_payment\' AND p.source_id = v.id AND p.status = \'posted\' LIMIT 1) payment_journal_id
                         FROM acc_vat_returns v LEFT JOIN acc_journals j ON j.id = v.journal_id LEFT JOIN users u ON u.id = v.created_by
                         ORDER BY v.period_to DESC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['boxes'] = json_decode($r['boxes_json'], true); unset($r['boxes_json']); }
    return $rows;
}

function csv_out(string $name, array $head, array $rows): never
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
    $report = $_GET['report'] ?? 'dashboard';
    $csv = ($_GET['format'] ?? '') === 'csv';
    switch ($report) {
        case 'dashboard':
            $d = $R->dashboard($today);
            $d['vat_registered'] = $L->setting('ACC_VAT_REGISTERED', '1') === '1';
            $d['lock_date'] = $L->lockDate();
            $d['counts'] = $pdo->query("SELECT (SELECT COUNT(*) FROM acc_contacts) contacts, (SELECT COUNT(*) FROM acc_documents) documents,
                                               (SELECT COUNT(*) FROM acc_documents WHERE status = 'draft') drafts")->fetch(PDO::FETCH_ASSOC);
            $last = vat_returns($pdo)[0] ?? null;
            $d['last_vat_return'] = $last;
            json_out($d);

        case 'trial_balance':
            $tb = $R->trialBalance($asAt);
            if ($csv) csv_out("trial-balance-$asAt", ['Code', 'Account', 'Type', 'Debit', 'Credit'],
                array_map(fn($r) => [$r['code'], $r['name'], $r['type'], $r['debit'], $r['credit']], $tb['rows']));
            json_out($tb);

        case 'profit_loss':
            $pl = $R->profitLoss($from, $to);
            // Comparison column: same length period immediately before
            if (!empty($_GET['compare'])) {
                $days = (int)(new DateTime($from))->diff(new DateTime($to))->days;
                $pTo = AccountingReports::dayBefore($from);
                $pFrom = (new DateTime($pTo))->modify("-{$days} days")->format('Y-m-d');
                $pl['compare'] = $R->profitLoss($pFrom, $pTo);
            }
            if ($csv) {
                $rows = [];
                foreach ($pl['sections'] as $k => $sec) foreach ($sec as $r) $rows[] = [$k, $r['code'], $r['name'], $r['amount']];
                foreach ($pl['totals'] as $k => $v) $rows[] = ['total', '', $k, $v];
                csv_out("profit-loss-$from-$to", ['Section', 'Code', 'Account', 'Amount'], $rows);
            }
            json_out($pl);

        case 'balance_sheet':
            $bs = $R->balanceSheet($asAt);
            if ($csv) {
                $rows = [];
                foreach ($bs['groups'] as $k => $g) foreach ($g as $r) $rows[] = [$k, $r['code'], $r['name'], $r['amount']];
                csv_out("balance-sheet-$asAt", ['Group', 'Code', 'Account', 'Amount'], $rows);
            }
            json_out($bs);

        case 'general_ledger':
            $acc = (int)($_GET['account_id'] ?? 0);
            if (!$acc) json_out(['account' => null, 'rows' => []]);
            $gl = $R->generalLedger($acc, $from, $to, !empty($_GET['contact_id']) ? (int)$_GET['contact_id'] : null);
            if ($csv) csv_out("ledger-{$gl['account']['code']}-$from-$to", ['Date', 'Journal', 'Memo', 'Contact', 'Debit', 'Credit', 'Balance'],
                array_map(fn($r) => [$r['date'], $r['number'], $r['description'] ?: $r['memo'], $r['contact_name'], $r['debit'], $r['credit'], $r['balance']], $gl['rows']));
            json_out($gl);

        case 'aged_receivables':
        case 'aged_payables':
            $ag = $R->aged($report === 'aged_receivables' ? 'sales' : 'purchases', $asAt);
            if ($csv) csv_out("$report-$asAt", ['Contact', 'Current', '1-30', '31-60', '61-90', '90+', 'Total'],
                array_map(fn($c) => [$c['name'], $c['current'], $c['d1_30'], $c['d31_60'], $c['d61_90'], $c['d90_plus'], $c['total']], $ag['contacts']));
            json_out($ag);

        case 'vat_return':
            $v = $R->vatReturn($from, $to);
            $st = $pdo->prepare('SELECT id, period_from, period_to FROM acc_vat_returns WHERE period_from <= ? AND period_to >= ?');
            $st->execute([$to, $from]);
            $v['overlaps'] = $st->fetchAll(PDO::FETCH_ASSOC);
            $v['vat_number'] = $L->setting('ACC_VAT_NUMBER', '');
            if ($csv) csv_out("vat-return-$from-$to", ['Box', 'Description', 'Amount'],
                array_map(fn($k) => [$k, AccountingReports::VAT_BOXES[$k], $v['boxes'][$k]], array_keys(AccountingReports::VAT_BOXES)));
            json_out($v);

        case 'vat_transactions':
            $rows = $R->vatTransactions($from, $to, ($_GET['code'] ?? '') !== '' ? $_GET['code'] : null);
            if ($csv) csv_out("vat-transactions-$from-$to", ['Date', 'Journal', 'Code', 'Contact', 'Description', 'Net', 'VAT'],
                array_map(fn($r) => [$r['date'], $r['number'], $r['tax_code'], $r['contact_name'], $r['description'] ?: $r['memo'], $r['tax_base'], $r['tax_amount']], $rows));
            json_out(['rows' => $rows]);

        case 'vies':
            $rows = $R->vies($from, $to);
            if ($csv) csv_out("vies-$from-$to", ['Country', 'VAT number', 'Customer', 'Goods', 'Services'],
                array_map(fn($r) => [$r['country'], $r['vat_number'], $r['name'], $r['goods'], $r['services']], $rows));
            json_out(['rows' => $rows]);

        case 'vat_returns':
            json_out(['returns' => vat_returns($pdo)]);
    }
    json_error('Unknown report.');
}

if (req_method() !== 'POST') json_error('Method not allowed', 405);
$b = req_body();

switch ($b['action'] ?? '') {
    case 'file_vat':
        require_admin();
        $from = require_date(in_str($b, 'from'), 'Period start');
        $to   = require_date(in_str($b, 'to'), 'Period end');
        if ($to < $from) throw new UserError('The period end is before its start.');
        $st = $pdo->prepare('SELECT COUNT(*) FROM acc_vat_returns WHERE period_from <= ? AND period_to >= ?');
        $st->execute([$to, $from]);
        if ((int)$st->fetchColumn() > 0) throw new UserError('A VAT return has already been filed for part of this period.');
        $v = $R->vatReturn($from, $to);
        $out = $v['boxes']['3']; $in = $v['boxes']['4']; $net = $v['boxes']['5'];
        $id = $L->tx(function () use ($L, $pdo, $from, $to, $out, $in, $net, $v, $uid, $b) {
            $jid = null;
            if (abs($out) >= 0.005 || abs($in) >= 0.005) {
                // Clear the period's output and input VAT into the VAT control account (the amount due to / from the Tax Department).
                $lines = [];
                $side = fn(string $key, float $amt, bool $debitWhenPositive, string $desc) =>
                    ['account_id' => $L->accountId($key), 'debit' => ($amt > 0) === $debitWhenPositive ? abs($amt) : 0, 'credit' => ($amt > 0) !== $debitWhenPositive ? abs($amt) : 0, 'description' => $desc];
                $lines[] = $side('VAT_OUT', $out, true, "Output VAT $from – $to");
                $lines[] = $side('VAT_IN', $in, false, "Input VAT $from – $to");
                $lines[] = $side('VAT_CONTROL', $net, false, $net >= 0 ? 'VAT payable' : 'VAT refundable');
                $jid = $L->postJournal(['date' => $to, 'type' => 'vat', 'memo' => "VAT return $from – $to", 'reference' => "VAT $from – $to",
                                        'source_type' => 'vat_return', 'created_by' => $uid], $lines);
            }
            $pdo->prepare('INSERT INTO acc_vat_returns (period_from, period_to, boxes_json, journal_id, created_by) VALUES (?,?,?,?,?)')
                ->execute([$from, $to, json_encode($v['boxes']), $jid, $uid]);
            $rid = (int)$pdo->lastInsertId();
            if ($jid) $pdo->prepare('UPDATE acc_journals SET source_id = ? WHERE id = ?')->execute([$rid, $jid]);
            if (!empty($b['lock']) && $to > $L->lockDate()) $L->setSetting('ACC_LOCK_DATE', $to);
            return $rid;
        });
        json_out(['ok' => true, 'id' => $id, 'returns' => vat_returns($pdo)]);

    case 'pay_vat':
        $rid = (int)($b['return_id'] ?? 0);
        $ret = null;
        foreach (vat_returns($pdo) as $r) if ((int)$r['id'] === $rid) $ret = $r;
        if (!$ret) throw new UserError('VAT return not found.');
        if ($ret['payment_journal_id']) throw new UserError('The payment for this return has already been recorded.');
        $net = (float)$ret['boxes']['5'];
        if (abs($net) < 0.005) throw new UserError('Nothing to pay or reclaim for this return.');
        $bankId = (int)($b['bank_account_id'] ?? 0);
        if (!$L->account($bankId)['is_bank']) throw new UserError('Choose a bank account.');
        $date = require_date(in_str($b, 'date'));
        $ctl = $L->accountId('VAT_CONTROL');
        $memo = ($net > 0 ? 'VAT payment ' : 'VAT refund ') . $ret['period_from'] . ' – ' . $ret['period_to'];
        $amt = abs($net);
        $lines = $net > 0
            ? [['account_id' => $ctl, 'debit' => $amt, 'description' => $memo], ['account_id' => $bankId, 'credit' => $amt, 'description' => $memo]]
            : [['account_id' => $bankId, 'debit' => $amt, 'description' => $memo], ['account_id' => $ctl, 'credit' => $amt, 'description' => $memo]];
        $jid = $L->postJournal(['date' => $date, 'type' => 'payment', 'memo' => $memo, 'reference' => $memo, 'source_type' => 'vat_payment', 'source_id' => $rid, 'created_by' => $uid], $lines);
        json_out(['ok' => true, 'id' => $jid, 'returns' => vat_returns($pdo)]);
}
json_error('Unknown action.');
