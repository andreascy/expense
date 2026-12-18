<?php
/**
 * Invoices, credit notes, bills, supplier credits and bank transactions.
 * GET ?kind=sales|purchases|bank [&status=&q=&from=&to=&contact_id=]   list
 * GET ?id=                                                             document with lines and payments
 * POST {action: save|post|void|delete|credit_note|payment|reverse_payment, ...}
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$uid  = (int)$user['id'];
$pdo  = getDb();
$L    = ledger();

const KIND_TYPES = [
    'sales'     => ['sales_invoice', 'sales_credit'],
    'purchases' => ['purchase_bill', 'purchase_credit'],
    'bank'      => ['bank_receive', 'bank_spend'],
];

function load_document(PDO $pdo, Ledger $L, int $id): array
{
    $doc = $L->document($id);
    $c = null;
    if ($doc['contact_id']) {
        $st = $pdo->prepare('SELECT * FROM acc_contacts WHERE id = ?');
        $st->execute([$doc['contact_id']]);
        $c = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $lines = $pdo->prepare('SELECT l.*, a.code account_code, a.name account_name FROM acc_document_lines l
                            JOIN acc_accounts a ON a.id = l.account_id WHERE l.document_id = ? ORDER BY l.sort, l.id');
    $lines->execute([$id]);
    $pays = $pdo->prepare('SELECT p.*, a.name bank_name, j.number journal_number FROM acc_payments p
                           JOIN acc_accounts a ON a.id = p.bank_account_id LEFT JOIN acc_journals j ON j.id = p.journal_id
                           WHERE p.document_id = ? ORDER BY p.date, p.id');
    $pays->execute([$id]);
    $jn = null;
    if ($doc['journal_id']) {
        $st = $pdo->prepare('SELECT number FROM acc_journals WHERE id = ?');
        $st->execute([$doc['journal_id']]);
        $jn = $st->fetchColumn() ?: null;
    }
    $related = null;
    if ($doc['related_id']) {
        $st = $pdo->prepare('SELECT id, number, doc_type FROM acc_documents WHERE id = ?');
        $st->execute([$doc['related_id']]);
        $related = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    $credits = $pdo->prepare("SELECT id, number, doc_type, total, status FROM acc_documents WHERE related_id = ? AND status <> 'void'");
    $credits->execute([$id]);
    $bank = null;
    if ($doc['bank_account_id']) { $b = $L->account((int)$doc['bank_account_id']); $bank = ['id' => (int)$b['id'], 'code' => $b['code'], 'name' => $b['name']]; }
    $meta = Ledger::DOC_TYPES[$doc['doc_type']];
    return ['document' => $doc + ['label' => $meta['label'], 'dir' => $meta['dir'], 'outstanding' => Ledger::r2($doc['total'] - $doc['amount_paid'])],
            'contact' => $c, 'bank' => $bank, 'lines' => $lines->fetchAll(PDO::FETCH_ASSOC), 'payments' => $pays->fetchAll(PDO::FETCH_ASSOC),
            'journal_number' => $jn, 'related' => $related, 'credit_notes' => $credits->fetchAll(PDO::FETCH_ASSOC)];
}

/** Accept either an existing contact id or a new name (creates the contact). */
function resolve_contact(PDO $pdo, $value, string $dir): ?int
{
    if ($value === null || $value === '') return null;
    if (is_numeric($value)) return (int)$value;
    $name = trim((string)$value);
    if ($name === '') return null;
    $st = $pdo->prepare('SELECT id FROM acc_contacts WHERE name = ? COLLATE NOCASE LIMIT 1');
    $st->execute([$name]);
    if ($id = $st->fetchColumn()) return (int)$id;
    $pdo->prepare('INSERT INTO acc_contacts (kind, name) VALUES (?, ?)')->execute([$dir === 'sales' ? 'customer' : 'supplier', mb_substr($name, 0, 200)]);
    return (int)$pdo->lastInsertId();
}

if (req_method() === 'GET') {
    if (!empty($_GET['id'])) json_out(load_document($pdo, $L, (int)$_GET['id']));

    $kind = $_GET['kind'] ?? 'sales';
    $types = KIND_TYPES[$kind] ?? json_error('Unknown kind.');
    $where = ['d.doc_type IN (?, ?)']; $params = $types;
    $status = $_GET['status'] ?? '';
    if ($status === 'overdue') { $where[] = "d.status = 'posted' AND d.due_date < ?"; $params[] = date('Y-m-d'); }
    elseif ($status === 'unpaid') { $where[] = "d.status = 'posted'"; }
    elseif (in_array($status, ['draft', 'posted', 'paid', 'void'], true)) { $where[] = 'd.status = ?'; $params[] = $status; }
    if (valid_date($_GET['from'] ?? '')) { $where[] = 'd.issue_date >= ?'; $params[] = $_GET['from']; }
    if (valid_date($_GET['to'] ?? ''))   { $where[] = 'd.issue_date <= ?'; $params[] = $_GET['to']; }
    if (!empty($_GET['contact_id']))     { $where[] = 'd.contact_id = ?'; $params[] = (int)$_GET['contact_id']; }
    if (!empty($_GET['bank_account_id'])) { $where[] = 'd.bank_account_id = ?'; $params[] = (int)$_GET['bank_account_id']; }
    if (($q = trim((string)($_GET['q'] ?? ''))) !== '') {
        $where[] = '(d.number LIKE ? OR d.reference LIKE ? OR c.name LIKE ? OR d.notes LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    $sql = 'SELECT d.id, d.doc_type, d.number, d.issue_date, d.due_date, d.reference, d.subtotal, d.vat_total, d.total, d.amount_paid, d.status,
                   d.contact_id, c.name contact_name, d.bank_account_id, a.name bank_name
            FROM acc_documents d LEFT JOIN acc_contacts c ON c.id = d.contact_id LEFT JOIN acc_accounts a ON a.id = d.bank_account_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY d.issue_date DESC, d.id DESC LIMIT 500';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $today = date('Y-m-d');
    $sum = ['draft' => 0.0, 'unpaid' => 0.0, 'overdue' => 0.0, 'paid' => 0.0];
    foreach ($rows as &$r) {
        $sign = Ledger::DOC_TYPES[$r['doc_type']]['sign'];
        $r['label'] = Ledger::DOC_TYPES[$r['doc_type']]['label'];
        $r['outstanding'] = Ledger::r2($r['total'] - $r['amount_paid']);
        $r['overdue'] = $r['status'] === 'posted' && $r['due_date'] !== '' && $r['due_date'] < $today;
        if ($r['status'] === 'draft') $sum['draft'] += $sign * $r['total'];
        if ($r['status'] === 'posted') $sum['unpaid'] += $sign * $r['outstanding'];
        if ($r['overdue']) $sum['overdue'] += $sign * $r['outstanding'];
        if (in_array($r['status'], ['posted', 'paid'], true)) $sum['paid'] += $sign * $r['amount_paid'];
    }
    unset($r);
    json_out(['documents' => $rows, 'summary' => array_map([Ledger::class, 'r2'], $sum)]);
}

if (req_method() !== 'POST') json_error('Method not allowed', 405);

$b = req_body();
$action = $b['action'] ?? 'save';
$id = (int)($b['id'] ?? 0);

switch ($action) {
    case 'save':
    case 'post':
        $type = (string)($b['doc_type'] ?? '');
        $meta = Ledger::DOC_TYPES[$type] ?? throw new UserError('Unknown document type.');
        $newId = $L->tx(function () use ($L, $pdo, $b, $meta, $id, $uid, $action) {
            $b['contact_id'] = resolve_contact($pdo, $b['contact_id'] ?? null, $meta['dir']);
            $docId = $L->saveDraft($b, $uid, $id ?: null);
            if ($action === 'post') $L->postDocument($docId, $uid);
            return $docId;
        });
        json_out(['ok' => true, 'id' => $newId] + load_document($pdo, $L, $newId));

    case 'void':
        $L->voidDocument($id, $uid);
        json_out(['ok' => true] + load_document($pdo, $L, $id));

    case 'delete':
        $doc = $L->document($id);
        if ($doc['status'] !== 'draft') throw new UserError('Only drafts can be deleted. Void a posted document instead.');
        $pdo->prepare('DELETE FROM acc_documents WHERE id = ?')->execute([$id]);
        json_out(['ok' => true]);

    case 'credit_note':
        // Copy a posted invoice/bill into a draft credit note linked to it.
        $doc = $L->document($id);
        $map = ['sales_invoice' => 'sales_credit', 'purchase_bill' => 'purchase_credit'];
        if (!isset($map[$doc['doc_type']]) || !in_array($doc['status'], ['posted', 'paid'], true)) {
            throw new UserError('Credit notes are raised against posted invoices or bills.');
        }
        $lines = array_map(fn($l) => array_intersect_key($l, array_flip(['description', 'account_id', 'quantity', 'unit_price', 'discount_pct', 'tax_code'])), $L->documentLines($id));
        $newId = $L->saveDraft([
            'doc_type' => $map[$doc['doc_type']], 'contact_id' => $doc['contact_id'], 'issue_date' => date('Y-m-d'), 'due_date' => '',
            'reference' => $doc['number'], 'notes' => 'Credit for ' . $doc['number'], 'amounts_include_vat' => $doc['amounts_include_vat'],
            'related_id' => $id, 'lines' => $lines,
        ], $uid);
        json_out(['ok' => true, 'id' => $newId] + load_document($pdo, $L, $newId));

    case 'payment':
        $date = require_date(in_str($b, 'date'), 'Payment date');
        $L->recordPayment($id, $date, (int)($b['bank_account_id'] ?? 0), in_num($b, 'amount'), in_str($b, 'reference'), $uid);
        json_out(['ok' => true] + load_document($pdo, $L, $id));

    case 'reverse_payment':
        $pid = (int)($b['payment_id'] ?? 0);
        $st = $pdo->prepare('SELECT document_id FROM acc_payments WHERE id = ?');
        $st->execute([$pid]);
        $docId = (int)$st->fetchColumn();
        $L->reversePayment($pid, $uid);
        json_out(['ok' => true] + load_document($pdo, $L, $docId));
}
json_error('Unknown action.');
