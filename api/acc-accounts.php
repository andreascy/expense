<?php
/**
 * Chart of accounts.
 * GET                 list with balances (as at today, or ?as_at=)
 * GET ?banks=1        bank and cash accounts with balances
 * POST                create / update (admin)
 * DELETE ?id=         delete an unused, non-system account (admin)
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$pdo  = getDb();
$L    = ledger();

switch (req_method()) {
    case 'GET':
        $asAt = valid_date($_GET['as_at'] ?? '') ? $_GET['as_at'] : date('Y-m-d');
        if (!empty($_GET['banks'])) json_out(['accounts' => bank_accounts($asAt)]);
        $R = reports();
        $fy = $R->fyStart($asAt);
        $all = $R->movements(null, $asAt);
        $ytd = $R->movements($fy, $asAt);
        $used = $pdo->query('SELECT DISTINCT account_id FROM acc_journal_lines')->fetchAll(PDO::FETCH_COLUMN);
        $used = array_flip(array_map('intval', $used));
        $rows = [];
        foreach ($R->accounts() as $id => $a) {
            $isPl = in_array($a['type'], ['income', 'expense'], true);
            [$dr, $cr] = ($isPl ? $ytd : $all)[$id] ?? [0.0, 0.0];
            $rows[] = [
                'id' => $id, 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'], 'subtype' => $a['subtype'],
                'system_key' => $a['system_key'], 'is_bank' => (int)$a['is_bank'], 'iban' => $a['iban'],
                'default_tax_code' => $a['default_tax_code'], 'description' => $a['description'], 'active' => (int)$a['active'],
                'balance' => Ledger::r2(AccountingReports::natural($a, $dr, $cr)), 'used' => isset($used[$id]),
            ];
        }
        json_out(['accounts' => $rows, 'types' => Ledger::TYPES, 'subtypes' => Ledger::SUBTYPES, 'as_at' => $asAt, 'fy_start' => $fy]);

    case 'POST':
        require_admin();
        $b = req_body();
        $id = (int)($b['id'] ?? 0);
        $code = in_str($b, 'code');
        $name = in_str($b, 'name');
        $type = in_str($b, 'type');
        $subtype = in_str($b, 'subtype');
        if (!preg_match('/^[0-9A-Za-z.\-]{1,20}$/', $code)) throw new UserError('Account code: letters, digits, dots or dashes (max 20).');
        if ($name === '') throw new UserError('Enter the account name.');
        if (!isset(Ledger::TYPES[$type])) throw new UserError('Choose the account type.');
        if (!isset(Ledger::SUBTYPES[$type][$subtype])) $subtype = array_key_first(Ledger::SUBTYPES[$type]);
        $isBank = !empty($b['is_bank']) && $type === 'asset' ? 1 : 0;
        if ($isBank) $subtype = 'bank';
        $tax = in_str($b, 'default_tax_code');
        if ($tax !== '') $L->taxCode($tax);
        $active = !isset($b['active']) || !empty($b['active']) ? 1 : 0;

        $dup = $pdo->prepare('SELECT id FROM acc_accounts WHERE code = ? AND id <> ?');
        $dup->execute([$code, $id]);
        if ($dup->fetchColumn()) throw new UserError("Account code {$code} is already in use.");

        $fields = [$code, $name, $type, $subtype, $isBank, in_str($b, 'iban'), $tax ?: null, in_str($b, 'description'), $active];
        if ($id) {
            $cur = $L->account($id);
            if ($cur['system_key']) {
                if ($cur['type'] !== $type) throw new UserError('The type of a system account cannot be changed.');
                if (!$active) throw new UserError('System accounts cannot be deactivated.');
                if ((int)$cur['is_bank'] !== $isBank) throw new UserError('System accounts cannot be switched to or from a bank account.');
            }
            $usedSt = $pdo->prepare('SELECT COUNT(*) FROM acc_journal_lines WHERE account_id = ?');
            $usedSt->execute([$id]);
            if ($cur['type'] !== $type && (int)$usedSt->fetchColumn() > 0) {
                throw new UserError('This account has postings, so its type cannot change. Create a new account instead.');
            }
            $pdo->prepare('UPDATE acc_accounts SET code=?, name=?, type=?, subtype=?, is_bank=?, iban=?, default_tax_code=?, description=?, active=? WHERE id=?')
                ->execute([...$fields, $id]);
        } else {
            $pdo->prepare('INSERT INTO acc_accounts (code, name, type, subtype, is_bank, iban, default_tax_code, description, active) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute($fields);
            $id = (int)$pdo->lastInsertId();
        }
        json_out(['ok' => true, 'id' => $id]);

    case 'DELETE':
        require_admin();
        $id = (int)($_GET['id'] ?? 0);
        $a = $L->account($id);
        if ($a['system_key']) throw new UserError('System accounts cannot be deleted.');
        foreach (['acc_journal_lines' => 'account_id', 'acc_document_lines' => 'account_id', 'acc_documents' => 'bank_account_id'] as $t => $c) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM $t WHERE $c = ?");
            $st->execute([$id]);
            if ((int)$st->fetchColumn() > 0) throw new UserError('This account is in use. Deactivate it instead.');
        }
        $pdo->prepare('DELETE FROM acc_accounts WHERE id = ?')->execute([$id]);
        json_out(['ok' => true]);
}
json_error('Method not allowed', 405);
