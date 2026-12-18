<?php
/**
 * Accounting settings and VAT codes.
 * GET                         settings + tax codes
 * POST {action: settings}     update settings (admin)
 * POST {action: tax_code}     create / update a VAT code (admin)
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$pdo  = getDb();
$L    = ledger();

const ACC_SETTINGS = [
    'ACC_INVOICE_PREFIX' => 'INV-', 'ACC_CREDIT_PREFIX' => 'CN-', 'ACC_FY_START_MONTH' => '1', 'ACC_LOCK_DATE' => '',
    'ACC_VAT_REGISTERED' => '1', 'ACC_VAT_NUMBER' => '', 'ACC_TIC' => '', 'ACC_REG_NUMBER' => '', 'ACC_INVOICE_FOOTER' => '',
    'ACC_INVOICE_BANK' => '', 'ACC_DEFAULT_TERMS' => '30', 'MODULE_SAP' => '1',
];

function all_settings(Ledger $L): array
{
    $out = [];
    foreach (ACC_SETTINGS as $k => $def) $out[$k] = $L->setting($k, $def);
    return $out;
}

if (req_method() === 'GET') {
    $codes = $pdo->query('SELECT t.*, (SELECT COUNT(*) FROM acc_journal_lines l WHERE l.tax_code = t.code) used FROM acc_tax_codes t ORDER BY t.direction DESC, t.sort_order')->fetchAll(PDO::FETCH_ASSOC);
    json_out(['settings' => all_settings($L), 'tax_codes' => $codes, 'vat_types' => Ledger::VAT_TYPES]);
}
if (req_method() !== 'POST') json_error('Method not allowed', 405);
require_admin();
$b = req_body();

switch ($b['action'] ?? '') {
    case 'settings':
        $in = $b['settings'] ?? [];
        foreach ($in as $k => $v) {
            if (!array_key_exists($k, ACC_SETTINGS)) continue;
            $v = trim((string)$v);
            switch ($k) {
                case 'ACC_FY_START_MONTH':
                    $v = (string)max(1, min(12, (int)$v));
                    break;
                case 'ACC_LOCK_DATE':
                    if ($v !== '' && !valid_date($v)) throw new UserError('Lock date must be a valid date or empty.');
                    break;
                case 'ACC_VAT_REGISTERED':
                case 'MODULE_SAP':
                    $v = in_array($v, ['1', 'true', 'on'], true) ? '1' : '0';
                    break;
                case 'ACC_INVOICE_PREFIX':
                case 'ACC_CREDIT_PREFIX':
                    if (!preg_match('/^[A-Za-z0-9\-\/]{0,10}$/', $v)) throw new UserError('Number prefixes: up to 10 letters, digits, - or /.');
                    break;
                case 'ACC_DEFAULT_TERMS':
                    $v = (string)max(0, min(365, (int)$v));
                    break;
            }
            $L->setSetting($k, mb_substr($v, 0, 2000));
        }
        json_out(['ok' => true, 'settings' => all_settings($L)]);

    case 'tax_code':
        $code = strtoupper(in_str($b, 'code'));
        if (!preg_match('/^[A-Z0-9]{1,10}$/', $code)) throw new UserError('VAT code: up to 10 letters or digits.');
        $name = in_str($b, 'name');
        if ($name === '') throw new UserError('Enter a name for the VAT code.');
        $rate = in_num($b, 'rate');
        if ($rate < 0 || $rate > 100) throw new UserError('Rate must be between 0 and 100.');
        $dir = in_str($b, 'direction');
        if (!in_array($dir, ['sales', 'purchases'], true)) throw new UserError('Choose sales or purchases.');
        $type = in_str($b, 'vat_type');
        if (!isset(Ledger::VAT_TYPES[$type])) throw new UserError('Choose the VAT treatment.');
        $active = !isset($b['active']) || !empty($b['active']) ? 1 : 0;
        $st = $pdo->prepare('SELECT * FROM acc_tax_codes WHERE code = ?');
        $st->execute([$code]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if ($cur) {
            $used = $pdo->prepare('SELECT COUNT(*) FROM acc_journal_lines WHERE tax_code = ?');
            $used->execute([$code]);
            if ((int)$used->fetchColumn() > 0 && ($cur['direction'] !== $dir || $cur['vat_type'] !== $type)) {
                throw new UserError('This VAT code has postings, so its direction and treatment cannot change. Create a new code instead.');
            }
            $pdo->prepare('UPDATE acc_tax_codes SET name=?, rate=?, direction=?, vat_type=?, active=? WHERE code=?')->execute([$name, $rate, $dir, $type, $active, $code]);
        } else {
            $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order),0) + 1 FROM acc_tax_codes')->fetchColumn();
            $pdo->prepare('INSERT INTO acc_tax_codes (code, name, rate, direction, vat_type, active, sort_order) VALUES (?,?,?,?,?,?,?)')
                ->execute([$code, $name, $rate, $dir, $type, $active, $sort]);
        }
        json_out(['ok' => true]);
}
json_error('Unknown action.');
