<?php
/** Shared service instances for the accounting and payroll endpoints. */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Ledger.php';
require_once __DIR__ . '/AccountingReports.php';
require_once __DIR__ . '/PayrollService.php';

function ledger(): Ledger
{
    static $l = null;
    return $l ??= new Ledger(getDb());
}

function reports(): AccountingReports
{
    static $r = null;
    return $r ??= new AccountingReports(getDb(), ledger());
}

function payroll(): PayrollService
{
    static $p = null;
    return $p ??= new PayrollService(getDb(), ledger());
}

/** Bank and cash accounts with current balances. */
function bank_accounts(?string $asAt = null): array
{
    $asAt ??= date('Y-m-d');
    $st = getDb()->prepare("SELECT a.id, a.code, a.name, a.iban, a.active,
                                   COALESCE((SELECT SUM(l.debit - l.credit) FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id
                                             WHERE l.account_id = a.id AND j.date <= ?), 0) balance
                            FROM acc_accounts a WHERE a.is_bank = 1 ORDER BY a.code");
    $st->execute([$asAt]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['balance'] = Ledger::r2((float)$r['balance']); $r['active'] = (int)$r['active']; }
    return $rows;
}
