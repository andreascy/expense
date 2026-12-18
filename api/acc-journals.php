<?php
/**
 * Journals.
 * GET [?type=&from=&to=&q=&account_id=]   list
 * GET ?id=                                journal with lines
 * POST {action: manual|reverse|transfer}
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$uid  = (int)$user['id'];
$pdo  = getDb();
$L    = ledger();

function load_journal(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT j.*, u.name created_by_name, r.number reversal_of_number, rb.number reversed_by_number
                         FROM acc_journals j LEFT JOIN users u ON u.id = j.created_by
                         LEFT JOIN acc_journals r ON r.id = j.reversal_of LEFT JOIN acc_journals rb ON rb.id = j.reversed_by WHERE j.id = ?');
    $st->execute([$id]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j) json_error('Journal not found.', 404);
    $l = $pdo->prepare('SELECT l.*, a.code account_code, a.name account_name, c.name contact_name FROM acc_journal_lines l
                        JOIN acc_accounts a ON a.id = l.account_id LEFT JOIN acc_contacts c ON c.id = l.contact_id
                        WHERE l.journal_id = ? ORDER BY l.id');
    $l->execute([$id]);
    $source = null;
    if ($j['source_type'] === 'document' && $j['source_id']) {
        $s = $pdo->prepare('SELECT id, number, doc_type FROM acc_documents WHERE id = ?');
        $s->execute([$j['source_id']]);
        $source = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($j['source_type'] === 'payroll_run' && $j['source_id']) {
        $source = ['id' => (int)$j['source_id'], 'payroll_run' => true];
    }
    return ['journal' => $j, 'lines' => $l->fetchAll(PDO::FETCH_ASSOC), 'source' => $source];
}

if (req_method() === 'GET') {
    if (!empty($_GET['id'])) json_out(load_journal($pdo, (int)$_GET['id']));
    $where = ['1=1']; $params = [];
    if (($t = $_GET['type'] ?? '') !== '') { $where[] = 'j.type = ?'; $params[] = $t; }
    if (valid_date($_GET['from'] ?? '')) { $where[] = 'j.date >= ?'; $params[] = $_GET['from']; }
    if (valid_date($_GET['to'] ?? ''))   { $where[] = 'j.date <= ?'; $params[] = $_GET['to']; }
    if (!empty($_GET['account_id'])) { $where[] = 'EXISTS (SELECT 1 FROM acc_journal_lines x WHERE x.journal_id = j.id AND x.account_id = ?)'; $params[] = (int)$_GET['account_id']; }
    if (($q = trim((string)($_GET['q'] ?? ''))) !== '') {
        $where[] = '(j.number LIKE ? OR j.memo LIKE ? OR j.reference LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%");
    }
    $st = $pdo->prepare('SELECT j.id, j.number, j.date, j.type, j.memo, j.reference, j.status, j.source_type, j.source_id,
                                (SELECT SUM(debit) FROM acc_journal_lines WHERE journal_id = j.id) amount
                         FROM acc_journals j WHERE ' . implode(' AND ', $where) . ' ORDER BY j.date DESC, j.id DESC LIMIT 500');
    $st->execute($params);
    json_out(['journals' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if (req_method() !== 'POST') json_error('Method not allowed', 405);
$b = req_body();

switch ($b['action'] ?? '') {
    case 'manual':
        $type = in_array($b['type'] ?? '', ['manual', 'opening'], true) ? $b['type'] : 'manual';
        $lines = [];
        foreach (($b['lines'] ?? []) as $i => $l) {
            $accId = (int)($l['account_id'] ?? 0);
            if (!$accId) {
                if ((float)($l['debit'] ?? 0) == 0.0 && (float)($l['credit'] ?? 0) == 0.0) continue;
                throw new UserError('Line ' . ($i + 1) . ': choose an account.');
            }
            $acc = $L->account($accId);
            if (in_array($acc['system_key'], ['AR', 'AP'], true)) {
                throw new UserError("Line " . ($i + 1) . ": {$acc['code']} {$acc['name']} is controlled by invoices and bills. "
                    . 'Enter customer or supplier balances as invoices/bills (or credit notes) so the aged reports agree with the ledger.');
            }
            $lines[] = ['account_id' => $accId, 'debit' => (float)($l['debit'] ?? 0), 'credit' => (float)($l['credit'] ?? 0),
                        'description' => (string)($l['description'] ?? ''), 'contact_id' => !empty($l['contact_id']) ? (int)$l['contact_id'] : null];
        }
        $jid = $L->postJournal(['date' => in_str($b, 'date'), 'type' => $type, 'memo' => in_str($b, 'memo'),
                                'reference' => in_str($b, 'reference'), 'source_type' => 'manual', 'created_by' => $uid], $lines);
        json_out(['ok' => true, 'id' => $jid] + load_journal($pdo, $jid));

    case 'reverse':
        $id = (int)($b['id'] ?? 0);
        $j = load_journal($pdo, $id)['journal'];
        // Documents, payments against them, payroll runs and VAT returns are undone from their own screens.
        if (!in_array($j['source_type'], ['manual', null, '', 'payroll_statutory', 'vat_payment'], true) && $j['type'] !== 'transfer') {
            throw new UserError('This journal was created by a document, payment or payroll run. Void or reopen it from there.');
        }
        $date = in_str($b, 'date');
        $rid = $L->reverseJournal($id, $uid, $date !== '' ? require_date($date) : null);
        json_out(['ok' => true, 'id' => $rid] + load_journal($pdo, $rid));

    case 'transfer':
        $jid = $L->transfer((int)($b['from_id'] ?? 0), (int)($b['to_id'] ?? 0), require_date(in_str($b, 'date')), in_num($b, 'amount'), in_str($b, 'reference'), $uid);
        json_out(['ok' => true, 'id' => $jid]);
}
json_error('Unknown action.');
