<?php
/**
 * Customers and suppliers.
 * GET                       list (?kind=customer|supplier, ?q=, ?inactive=1) with balances
 * GET ?id=                  contact, open documents and statement
 * GET ?select2=1&q=&kind=   Select2 results
 * POST                      create / update
 * DELETE ?id=               delete when unused, otherwise deactivate
 */
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/books.php';

$user = require_user();
$pdo  = getDb();

const CONTACT_FIELDS = ['kind', 'name', 'vat_number', 'tic', 'email', 'phone', 'address', 'city', 'postal_code', 'country',
                        'payment_terms', 'default_account_id', 'default_tax_code', 'notes', 'active'];

/** Outstanding balance per contact: receivable (sales) and payable (purchases), credit notes subtract. */
function contact_balances(PDO $pdo, ?int $id = null): array
{
    $sql = "SELECT contact_id,
                   SUM(CASE WHEN doc_type = 'sales_invoice' THEN total - amount_paid WHEN doc_type = 'sales_credit' THEN -(total - amount_paid) ELSE 0 END) receivable,
                   SUM(CASE WHEN doc_type = 'purchase_bill' THEN total - amount_paid WHEN doc_type = 'purchase_credit' THEN -(total - amount_paid) ELSE 0 END) payable,
                   SUM(CASE WHEN doc_type IN ('sales_invoice','purchase_bill') AND due_date < date('now') THEN total - amount_paid ELSE 0 END) overdue
            FROM acc_documents WHERE status = 'posted' AND contact_id IS NOT NULL" . ($id ? ' AND contact_id = ?' : '') . ' GROUP BY contact_id';
    $st = $pdo->prepare($sql);
    $st->execute($id ? [$id] : []);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int)$r['contact_id']] = ['receivable' => Ledger::r2((float)$r['receivable']), 'payable' => Ledger::r2((float)$r['payable']), 'overdue' => Ledger::r2((float)$r['overdue'])];
    }
    return $out;
}

switch (req_method()) {
    case 'GET':
        if (!empty($_GET['select2'])) {
            $q = '%' . trim((string)($_GET['q'] ?? '')) . '%';
            $kind = $_GET['kind'] ?? '';
            $kindSql = in_array($kind, ['customer', 'supplier'], true) ? " AND kind IN ('$kind','both')" : '';
            $st = $pdo->prepare("SELECT id, name, vat_number, country, payment_terms, default_account_id, default_tax_code FROM acc_contacts
                                 WHERE active = 1 AND (name LIKE ? OR vat_number LIKE ? OR email LIKE ?)$kindSql ORDER BY name LIMIT 30");
            $st->execute([$q, $q, $q]);
            $res = array_map(fn($r) => ['id' => (int)$r['id'], 'text' => $r['name'] . ($r['vat_number'] ? " · {$r['vat_number']}" : ''),
                                         'name' => $r['name'], 'payment_terms' => (int)$r['payment_terms'],
                                         'default_account_id' => $r['default_account_id'] ? (int)$r['default_account_id'] : null,
                                         'default_tax_code' => $r['default_tax_code']], $st->fetchAll(PDO::FETCH_ASSOC));
            json_out(['results' => $res]);
        }
        if (!empty($_GET['id'])) {
            $id = (int)$_GET['id'];
            $st = $pdo->prepare('SELECT * FROM acc_contacts WHERE id = ?');
            $st->execute([$id]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) json_error('Contact not found.', 404);
            $docs = $pdo->prepare("SELECT id, doc_type, number, issue_date, due_date, reference, total, amount_paid, status
                                   FROM acc_documents WHERE contact_id = ? AND status <> 'draft' ORDER BY issue_date DESC, id DESC LIMIT 200");
            $docs->execute([$id]);
            // Statement: every posted movement on the receivable/payable control accounts for this contact
            $stmt = $pdo->prepare("SELECT j.id journal_id, j.number, j.date, j.memo, j.reference, j.source_type, j.source_id, a.system_key, l.debit, l.credit
                                   FROM acc_journal_lines l JOIN acc_journals j ON j.id = l.journal_id JOIN acc_accounts a ON a.id = l.account_id
                                   WHERE l.contact_id = ? AND a.system_key IN ('AR','AP') ORDER BY j.date, j.id");
            $stmt->execute([$id]);
            $lines = []; $bal = 0.0;
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $amt = $r['system_key'] === 'AR' ? (float)$r['debit'] - (float)$r['credit'] : (float)$r['credit'] - (float)$r['debit'];
                $bal = Ledger::r2($bal + $amt);
                $r['amount'] = Ledger::r2($amt); $r['balance'] = $bal;
                $lines[] = $r;
            }
            json_out(['contact' => $c, 'documents' => $docs->fetchAll(PDO::FETCH_ASSOC), 'statement' => $lines,
                      'balances' => contact_balances($pdo, $id)[$id] ?? ['receivable' => 0.0, 'payable' => 0.0, 'overdue' => 0.0]]);
        }
        $where = ['1=1']; $params = [];
        $kind = $_GET['kind'] ?? '';
        if (in_array($kind, ['customer', 'supplier'], true)) { $where[] = "kind IN (?, 'both')"; $params[] = $kind; }
        if (empty($_GET['inactive'])) $where[] = 'active = 1';
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') {
            $where[] = '(name LIKE ? OR vat_number LIKE ? OR email LIKE ? OR phone LIKE ?)';
            array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
        }
        $st = $pdo->prepare('SELECT * FROM acc_contacts WHERE ' . implode(' AND ', $where) . ' ORDER BY name');
        $st->execute($params);
        $bal = contact_balances($pdo);
        $rows = array_map(fn($c) => $c + ($bal[(int)$c['id']] ?? ['receivable' => 0.0, 'payable' => 0.0, 'overdue' => 0.0]), $st->fetchAll(PDO::FETCH_ASSOC));
        json_out(['contacts' => $rows]);

    case 'POST':
        $b = req_body();
        $id = (int)($b['id'] ?? 0);
        $d = [];
        foreach (CONTACT_FIELDS as $f) $d[$f] = in_str($b, $f);
        if ($d['name'] === '') throw new UserError('Enter the contact name.');
        if (!in_array($d['kind'], ['customer', 'supplier', 'both'], true)) $d['kind'] = 'customer';
        $d['country'] = strtoupper($d['country'] ?: 'CY');
        if (!preg_match('/^[A-Z]{2}$/', $d['country'])) throw new UserError('Country must be a 2-letter ISO code (e.g. CY, GR, DE).');
        $d['payment_terms'] = max(0, min(365, (int)$d['payment_terms']));
        $d['default_account_id'] = (int)$d['default_account_id'] ?: null;
        if ($d['default_account_id']) ledger()->account($d['default_account_id']);
        $d['default_tax_code'] = $d['default_tax_code'] ?: null;
        if ($d['default_tax_code']) ledger()->taxCode($d['default_tax_code']);
        $d['vat_number'] = strtoupper(preg_replace('/\s+/', '', $d['vat_number']));
        $d['active'] = !isset($b['active']) || !empty($b['active']) ? 1 : 0;
        if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) throw new UserError('The email address is not valid.');
        if ($id) {
            $sets = implode(',', array_map(fn($f) => "$f = ?", CONTACT_FIELDS));
            $st = $pdo->prepare("UPDATE acc_contacts SET $sets WHERE id = ?");
            $st->execute([...array_values($d), $id]);
        } else {
            $pdo->prepare('INSERT INTO acc_contacts (' . implode(',', CONTACT_FIELDS) . ') VALUES (' . implode(',', array_fill(0, count(CONTACT_FIELDS), '?')) . ')')
                ->execute(array_values($d));
            $id = (int)$pdo->lastInsertId();
        }
        json_out(['ok' => true, 'id' => $id]);

    case 'DELETE':
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT (SELECT COUNT(*) FROM acc_documents WHERE contact_id = ?) + (SELECT COUNT(*) FROM acc_journal_lines WHERE contact_id = ?)');
        $st->execute([$id, $id]);
        if ((int)$st->fetchColumn() > 0) {
            $pdo->prepare('UPDATE acc_contacts SET active = 0 WHERE id = ?')->execute([$id]);
            json_out(['ok' => true, 'deactivated' => true]);
        }
        $pdo->prepare('DELETE FROM acc_contacts WHERE id = ?')->execute([$id]);
        json_out(['ok' => true]);
}
json_error('Method not allowed', 405);
