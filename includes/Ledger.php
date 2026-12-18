<?php
/**
 * Double-entry ledger: the only code that writes journals.
 *
 * Every financial event (invoice, bill, bank transaction, payment, payroll,
 * VAT settlement, manual journal) becomes a balanced journal through
 * postJournal(). Posted journals are never edited or deleted — they are
 * reversed, so the audit trail always shows what happened.
 *
 * VAT reporting metadata lives on the journal line that carries the net
 * amount (tax_code, tax_base, tax_amount, signed so credit notes and
 * reversals subtract). The VAT return is built from those lines alone.
 */

require_once __DIR__ . '/errors.php';

class Ledger
{
    public const TYPES = ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense'];

    public const SUBTYPES = [
        'asset'     => ['bank' => 'Bank & cash', 'receivable' => 'Accounts receivable', 'current_asset' => 'Current asset', 'inventory' => 'Inventory', 'fixed_asset' => 'Non-current asset'],
        'liability' => ['payable' => 'Accounts payable', 'current_liability' => 'Current liability', 'long_term_liability' => 'Non-current liability'],
        'equity'    => ['equity' => 'Equity', 'retained_earnings' => 'Retained earnings'],
        'income'    => ['revenue' => 'Revenue', 'other_income' => 'Other income'],
        'expense'   => ['cost_of_sales' => 'Cost of sales', 'expense' => 'Operating expense', 'payroll' => 'Payroll cost', 'finance' => 'Finance cost', 'tax' => 'Income tax'],
    ];

    public const VAT_TYPES = [
        'standard' => 'Standard / reduced rate', 'zero' => 'Zero-rated', 'exempt' => 'Exempt',
        'export' => 'Export outside EU', 'eu_goods' => 'EU supply of goods', 'eu_services' => 'EU supply of services',
        'rc_eu_goods' => 'Reverse charge – EU goods', 'rc_eu_services' => 'Reverse charge – services from abroad',
        'rc_domestic' => 'Domestic reverse charge', 'no_vat' => 'No VAT / outside scope',
    ];

    /** dir: which VAT codes apply; sign: -1 for credit notes; control: the balancing account. */
    public const DOC_TYPES = [
        'sales_invoice'   => ['label' => 'Invoice',          'dir' => 'sales',     'sign' => 1,  'control' => 'AR',   'seq' => 'INV',  'prefix_setting' => 'ACC_INVOICE_PREFIX', 'prefix' => 'INV-'],
        'sales_credit'    => ['label' => 'Credit note',      'dir' => 'sales',     'sign' => -1, 'control' => 'AR',   'seq' => 'CN',   'prefix_setting' => 'ACC_CREDIT_PREFIX',  'prefix' => 'CN-'],
        'purchase_bill'   => ['label' => 'Bill',             'dir' => 'purchases', 'sign' => 1,  'control' => 'AP',   'seq' => 'BILL', 'prefix' => 'BILL-'],
        'purchase_credit' => ['label' => 'Supplier credit',  'dir' => 'purchases', 'sign' => -1, 'control' => 'AP',   'seq' => 'SCN',  'prefix' => 'SCN-'],
        'bank_receive'    => ['label' => 'Money received',   'dir' => 'sales',     'sign' => 1,  'control' => 'BANK', 'seq' => 'RCV',  'prefix' => 'RCV-'],
        'bank_spend'      => ['label' => 'Money spent',      'dir' => 'purchases', 'sign' => 1,  'control' => 'BANK', 'seq' => 'SPD',  'prefix' => 'SPD-'],
    ];

    private array $taxCache = [];

    public function __construct(private PDO $pdo) {}

    public function pdo(): PDO { return $this->pdo; }

    // ── Helpers ────────────────────────────────────────────────────────────────

    public function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) return $fn();
        $this->pdo->beginTransaction();
        try {
            $r = $fn();
            $this->pdo->commit();
            return $r;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public static function r2(float $v): float
    {
        $r = round($v, 2);
        return $r == 0.0 ? 0.0 : $r;
    }

    public function setting(string $key, string $default = ''): string
    {
        $st = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return ($v === false || $v === null) ? $default : (string)$v;
    }

    public function setSetting(string $key, string $value): void
    {
        $this->pdo->prepare("INSERT INTO settings (key, value, updated_at) VALUES (?, ?, datetime('now'))
                             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at")
                  ->execute([$key, $value]);
    }

    public function lockDate(): string
    {
        return $this->setting('ACC_LOCK_DATE', '');
    }

    public function assertOpen(string $date): void
    {
        $lock = $this->lockDate();
        if ($lock !== '' && $date <= $lock) {
            throw new UserError("The books are locked up to {$lock}. Choose a later date, or change the lock date in Accounting Settings.");
        }
    }

    public function accountId(string $systemKey): int
    {
        $st = $this->pdo->prepare('SELECT id FROM acc_accounts WHERE system_key = ?');
        $st->execute([$systemKey]);
        $id = $st->fetchColumn();
        if (!$id) throw new UserError("System account '{$systemKey}' is missing from the chart of accounts.");
        return (int)$id;
    }

    public function account(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM acc_accounts WHERE id = ?');
        $st->execute([$id]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) throw new UserError("Account #{$id} does not exist.");
        return $a;
    }

    public function taxCode(string $code): array
    {
        if (!isset($this->taxCache[$code])) {
            $st = $this->pdo->prepare('SELECT * FROM acc_tax_codes WHERE code = ?');
            $st->execute([$code]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t) throw new UserError("Unknown VAT code '{$code}'.");
            $this->taxCache[$code] = $t;
        }
        return $this->taxCache[$code];
    }

    public static function isReverseCharge(string $vatType): bool
    {
        return str_starts_with($vatType, 'rc_');
    }

    /** Next number in a gap-free sequence; call inside the posting transaction. */
    public function nextNumber(string $seq, string $prefix, int $pad = 4): string
    {
        $key = 'SEQ_' . $seq;
        $n = (int)$this->setting($key, '0') + 1;
        $this->setSetting($key, (string)$n);
        return $prefix . str_pad((string)$n, $pad, '0', STR_PAD_LEFT);
    }

    // ── Journals ───────────────────────────────────────────────────────────────

    /**
     * Post a balanced journal.
     * $h:     date, type, memo, reference, source_type, source_id, created_by
     * $lines: account_id, debit, credit, description, contact_id, tax_code, tax_base, tax_amount
     */
    public function postJournal(array $h, array $lines): int
    {
        $date = (string)($h['date'] ?? '');
        $dt = DateTime::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) throw new UserError('Journal date must be a valid date (YYYY-MM-DD).');
        $this->assertOpen($date);

        $clean = [];
        $dr = 0.0; $cr = 0.0;
        foreach ($lines as $i => $l) {
            $d = self::r2((float)($l['debit'] ?? 0));
            $c = self::r2((float)($l['credit'] ?? 0));
            if ($d < 0 || $c < 0) throw new UserError('Line ' . ($i + 1) . ': debit and credit cannot be negative.');
            if ($d > 0 && $c > 0) throw new UserError('Line ' . ($i + 1) . ': a line is either a debit or a credit, not both.');
            if ($d == 0.0 && $c == 0.0) continue;
            $acc = $this->account((int)($l['account_id'] ?? 0));
            if (!$acc['active']) throw new UserError("Account {$acc['code']} {$acc['name']} is inactive.");
            $dr += $d; $cr += $c;
            $clean[] = [
                'account_id'  => (int)$acc['id'],
                'contact_id'  => !empty($l['contact_id']) ? (int)$l['contact_id'] : null,
                'description' => mb_substr(trim((string)($l['description'] ?? '')), 0, 500),
                'debit'       => $d,
                'credit'      => $c,
                'tax_code'    => !empty($l['tax_code']) ? (string)$l['tax_code'] : null,
                'tax_base'    => self::r2((float)($l['tax_base'] ?? 0)),
                'tax_amount'  => self::r2((float)($l['tax_amount'] ?? 0)),
            ];
        }
        if (count($clean) < 2) throw new UserError('A journal needs at least two lines with amounts.');
        if (abs($dr - $cr) >= 0.005) {
            throw new UserError(sprintf('Journal does not balance: debits %.2f, credits %.2f (difference %.2f).', $dr, $cr, $dr - $cr));
        }

        return $this->tx(function () use ($h, $date, $clean) {
            $number = $this->nextNumber('JNL', 'JNL-', 6);
            $this->pdo->prepare('INSERT INTO acc_journals (number, date, type, memo, reference, source_type, source_id, status, reversal_of, created_by)
                                 VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $number, $date, $h['type'] ?? 'manual',
                    mb_substr(trim((string)($h['memo'] ?? '')), 0, 500),
                    mb_substr(trim((string)($h['reference'] ?? '')), 0, 120),
                    $h['source_type'] ?? null, $h['source_id'] ?? null,
                    'posted', $h['reversal_of'] ?? null, $h['created_by'] ?? null,
                ]);
            $jid = (int)$this->pdo->lastInsertId();
            $st = $this->pdo->prepare('INSERT INTO acc_journal_lines (journal_id, account_id, contact_id, description, debit, credit, tax_code, tax_base, tax_amount)
                                       VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($clean as $l) {
                $st->execute([$jid, $l['account_id'], $l['contact_id'], $l['description'], $l['debit'], $l['credit'], $l['tax_code'], $l['tax_base'], $l['tax_amount']]);
            }
            return $jid;
        });
    }

    /** Reverse a journal with a mirror-image journal (same date unless given). */
    public function reverseJournal(int $id, int $userId, ?string $date = null, string $memo = ''): int
    {
        $st = $this->pdo->prepare('SELECT * FROM acc_journals WHERE id = ?');
        $st->execute([$id]);
        $j = $st->fetch(PDO::FETCH_ASSOC);
        if (!$j) throw new UserError("Journal #{$id} not found.");
        if ($j['status'] === 'reversed') throw new UserError("Journal {$j['number']} has already been reversed.");
        if ($j['type'] === 'reversal') throw new UserError('A reversal cannot itself be reversed.');

        $lines = $this->pdo->prepare('SELECT * FROM acc_journal_lines WHERE journal_id = ?');
        $lines->execute([$id]);
        $rev = [];
        foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $rev[] = [
                'account_id' => $l['account_id'], 'contact_id' => $l['contact_id'], 'description' => $l['description'],
                'debit' => $l['credit'], 'credit' => $l['debit'],
                'tax_code' => $l['tax_code'], 'tax_base' => -$l['tax_base'], 'tax_amount' => -$l['tax_amount'],
            ];
        }
        return $this->tx(function () use ($j, $rev, $userId, $date, $memo) {
            $rid = $this->postJournal([
                'date' => $date ?? $j['date'], 'type' => 'reversal',
                'memo' => $memo !== '' ? $memo : "Reversal of {$j['number']}" . ($j['memo'] !== '' ? " – {$j['memo']}" : ''),
                'reference' => $j['reference'], 'source_type' => $j['source_type'], 'source_id' => $j['source_id'],
                'reversal_of' => $j['id'], 'created_by' => $userId,
            ], $rev);
            $this->pdo->prepare("UPDATE acc_journals SET status = 'reversed', reversed_by = ? WHERE id = ?")->execute([$rid, $j['id']]);
            return $rid;
        });
    }

    // ── Documents (invoices, bills, credit notes, bank transactions) ───────────

    /**
     * Price the lines of a document. Returns [lines, subtotal, vat_total, total].
     * Each line gains net, vat (charged on the document) and tax_amount (for
     * the VAT return; equals vat except under reverse charge, where the buyer
     * self-assesses VAT the supplier did not charge).
     */
    public function priceLines(array $lines, bool $inclusive, string $dir): array
    {
        $out = []; $sub = 0.0; $vat = 0.0;
        foreach (array_values($lines) as $i => $l) {
            $n = $i + 1;
            $desc  = trim((string)($l['description'] ?? ''));
            $qty   = (float)($l['quantity'] ?? 1);
            $price = (float)($l['unit_price'] ?? 0);
            $disc  = (float)($l['discount_pct'] ?? 0);
            $code  = trim((string)($l['tax_code'] ?? ''));
            $accId = (int)($l['account_id'] ?? 0);
            if ($accId <= 0) throw new UserError("Line {$n}: choose an account.");
            if ($code === '') throw new UserError("Line {$n}: choose a VAT code.");
            if ($disc < 0 || $disc > 100) throw new UserError("Line {$n}: discount must be between 0 and 100%.");
            $tc = $this->taxCode($code);
            if ($tc['direction'] !== $dir) throw new UserError("Line {$n}: VAT code {$code} is for " . $tc['direction'] . ', not ' . $dir . '.');
            $acc = $this->account($accId);
            if ($acc['is_bank'] || in_array($acc['system_key'], ['AR', 'AP'], true)) {
                throw new UserError("Line {$n}: {$acc['code']} {$acc['name']} cannot be used on a document line.");
            }

            $amount = self::r2($qty * $price * (1 - $disc / 100));
            $rate   = (float)$tc['rate'];
            $rc     = self::isReverseCharge($tc['vat_type']);
            if ($rc) {
                $net = $amount; $lineVat = 0.0; $taxAmt = self::r2($net * $rate / 100);
            } elseif ($inclusive && $rate > 0) {
                $net = self::r2($amount / (1 + $rate / 100)); $lineVat = self::r2($amount - $net); $taxAmt = $lineVat;
            } else {
                $net = $amount; $lineVat = self::r2($net * $rate / 100); $taxAmt = $lineVat;
            }
            $sub += $net; $vat += $lineVat;
            $out[] = [
                'sort' => $i, 'description' => mb_substr($desc, 0, 500), 'account_id' => $accId,
                'quantity' => $qty, 'unit_price' => $price, 'discount_pct' => $disc, 'tax_code' => $code,
                'net' => $net, 'vat' => $lineVat, 'total' => self::r2($net + $lineVat), 'tax_amount' => $taxAmt,
                'vat_type' => $tc['vat_type'],
            ];
        }
        if (!$out) throw new UserError('Add at least one line.');
        $sub = self::r2($sub); $vat = self::r2($vat);
        return [$out, $sub, $vat, self::r2($sub + $vat)];
    }

    /** Create or update a draft document. Returns its id. */
    public function saveDraft(array $d, int $userId, ?int $id = null): int
    {
        $type = (string)($d['doc_type'] ?? '');
        $meta = self::DOC_TYPES[$type] ?? throw new UserError('Unknown document type.');
        $issue = (string)($d['issue_date'] ?? '');
        if (!DateTime::createFromFormat('Y-m-d', $issue)) throw new UserError('Choose a valid date.');
        $due = (string)($d['due_date'] ?? '');
        if ($due !== '' && !DateTime::createFromFormat('Y-m-d', $due)) throw new UserError('Due date is not a valid date.');
        if ($due !== '' && $due < $issue) throw new UserError('The due date cannot be before the issue date.');

        $contactId = !empty($d['contact_id']) ? (int)$d['contact_id'] : null;
        if ($meta['control'] !== 'BANK' && !$contactId) {
            throw new UserError($meta['dir'] === 'sales' ? 'Choose a customer.' : 'Choose a supplier.');
        }
        $bankId = null;
        if ($meta['control'] === 'BANK') {
            $bankId = (int)($d['bank_account_id'] ?? 0);
            $bank = $bankId ? $this->account($bankId) : null;
            if (!$bank || !$bank['is_bank']) throw new UserError('Choose the bank or cash account.');
        }

        [$lines, $sub, $vat, $total] = $this->priceLines($d['lines'] ?? [], !empty($d['amounts_include_vat']), $meta['dir']);
        if ($total <= 0) {
            throw new UserError('The document total must be greater than zero. Use a credit note to reduce what a customer owes.');
        }

        return $this->tx(function () use ($d, $id, $type, $issue, $due, $contactId, $bankId, $lines, $sub, $vat, $total, $userId) {
            $fields = [
                $type, $contactId, $bankId, $issue, $due,
                mb_substr(trim((string)($d['reference'] ?? '')), 0, 120),
                mb_substr(trim((string)($d['notes'] ?? '')), 0, 2000),
                !empty($d['amounts_include_vat']) ? 1 : 0, $sub, $vat, $total,
                !empty($d['related_id']) ? (int)$d['related_id'] : null,
            ];
            if ($id) {
                $doc = $this->document($id);
                if ($doc['status'] !== 'draft') throw new UserError('Only drafts can be edited. Void it or issue a credit note instead.');
                $this->pdo->prepare("UPDATE acc_documents SET doc_type=?, contact_id=?, bank_account_id=?, issue_date=?, due_date=?, reference=?, notes=?,
                                     amounts_include_vat=?, subtotal=?, vat_total=?, total=?, related_id=?, updated_at=datetime('now') WHERE id=?")
                          ->execute([...$fields, $id]);
                $this->pdo->prepare('DELETE FROM acc_document_lines WHERE document_id = ?')->execute([$id]);
            } else {
                $this->pdo->prepare('INSERT INTO acc_documents (doc_type, contact_id, bank_account_id, issue_date, due_date, reference, notes,
                                     amounts_include_vat, subtotal, vat_total, total, related_id, status, created_by)
                                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                          ->execute([...$fields, 'draft', $userId]);
                $id = (int)$this->pdo->lastInsertId();
            }
            $st = $this->pdo->prepare('INSERT INTO acc_document_lines (document_id, sort, description, account_id, quantity, unit_price, discount_pct, tax_code, net, vat, total)
                                       VALUES (?,?,?,?,?,?,?,?,?,?,?)');
            foreach ($lines as $l) {
                $st->execute([$id, $l['sort'], $l['description'], $l['account_id'], $l['quantity'], $l['unit_price'], $l['discount_pct'], $l['tax_code'], $l['net'], $l['vat'], $l['total']]);
            }
            return $id;
        });
    }

    public function document(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM acc_documents WHERE id = ?');
        $st->execute([$id]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) throw new UserError("Document #{$id} not found.");
        return $doc;
    }

    public function documentLines(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM acc_document_lines WHERE document_id = ? ORDER BY sort, id');
        $st->execute([$id]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Approve a draft: assign its number and post the journal. */
    public function postDocument(int $id, int $userId): int
    {
        return $this->tx(function () use ($id, $userId) {
            $doc  = $this->document($id);
            if ($doc['status'] !== 'draft') throw new UserError('This document has already been posted.');
            $meta = self::DOC_TYPES[$doc['doc_type']];
            // Re-price from stored lines so the journal always matches current VAT codes
            [$lines, $sub, $vat, $total] = $this->priceLines($this->documentLines($id), (bool)$doc['amounts_include_vat'], $meta['dir']);

            $prefix = isset($meta['prefix_setting']) ? $this->setting($meta['prefix_setting'], $meta['prefix']) : $meta['prefix'];
            $number = $this->nextNumber($meta['seq'], $prefix);
            $contactId = $doc['contact_id'] ? (int)$doc['contact_id'] : null;
            $contactName = '';
            if ($contactId) {
                $c = $this->pdo->prepare('SELECT name FROM acc_contacts WHERE id = ?');
                $c->execute([$contactId]);
                $contactName = (string)$c->fetchColumn();
            }

            $sales = $meta['dir'] === 'sales';
            $sign  = $meta['sign'];
            $jl = [];
            // Normal side of the revenue/expense lines: credit for sales, debit for purchases.
            $put = function (int $acc, float $amount, string $normal, array $extra = []) use (&$jl, $sign, $contactId) {
                $amount *= $sign;
                if (abs($amount) < 0.005) return;
                $side = $amount > 0 ? $normal : ($normal === 'D' ? 'C' : 'D');
                $jl[] = $extra + [
                    'account_id' => $acc, 'contact_id' => $contactId,
                    'debit' => $side === 'D' ? abs($amount) : 0, 'credit' => $side === 'C' ? abs($amount) : 0,
                ];
            };
            $lineSide = $sales ? 'C' : 'D';
            $ctrlSide = $sales ? 'D' : 'C';
            $label = $meta['label'] . ' ' . $number . ($contactName !== '' ? ' – ' . $contactName : '');

            $rcVat = 0.0;
            foreach ($lines as $l) {
                $put($l['account_id'], $l['net'], $lineSide, [
                    'description' => $l['description'] !== '' ? $l['description'] : $label,
                    'tax_code' => $l['tax_code'], 'tax_base' => $sign * $l['net'], 'tax_amount' => $sign * $l['tax_amount'],
                ]);
                if (self::isReverseCharge($l['vat_type'])) $rcVat += $l['tax_amount'];
            }
            if ($vat != 0.0) {
                $put($this->accountId($sales ? 'VAT_OUT' : 'VAT_IN'), $vat, $lineSide, ['description' => 'VAT – ' . $label]);
            }
            if ($rcVat != 0.0) {
                // Reverse charge: self-assessed output VAT, recovered as input VAT in the same period.
                $put($this->accountId('VAT_IN'), $rcVat, 'D', ['description' => 'Reverse-charge VAT – ' . $label]);
                $put($this->accountId('VAT_OUT'), $rcVat, 'C', ['description' => 'Reverse-charge VAT – ' . $label]);
            }
            $ctrl = $meta['control'] === 'BANK' ? (int)$doc['bank_account_id'] : $this->accountId($meta['control']);
            $put($ctrl, $total, $ctrlSide, ['description' => $label]);

            $jid = $this->postJournal([
                'date' => $doc['issue_date'], 'type' => $meta['control'] === 'BANK' ? 'bank' : ($sales ? 'sales' : 'purchase'),
                'memo' => $label, 'reference' => $doc['reference'] !== '' ? $doc['reference'] : $number,
                'source_type' => 'document', 'source_id' => $id, 'created_by' => $userId,
            ], $jl);

            $bankDoc = $meta['control'] === 'BANK';
            $this->pdo->prepare("UPDATE acc_documents SET number=?, status=?, journal_id=?, subtotal=?, vat_total=?, total=?, amount_paid=?,
                                 due_date = CASE WHEN due_date = '' THEN issue_date ELSE due_date END, updated_at=datetime('now') WHERE id=?")
                      ->execute([$number, $bankDoc ? 'paid' : 'posted', $jid, $sub, $vat, $total, $bankDoc ? $total : 0, $id]);
            return $jid;
        });
    }

    /** Void a posted document: reverse its payments, then its journal. */
    public function voidDocument(int $id, int $userId): void
    {
        $this->tx(function () use ($id, $userId) {
            $doc = $this->document($id);
            if ($doc['status'] === 'void') throw new UserError('This document is already void.');
            if ($doc['status'] === 'draft') throw new UserError('Drafts are deleted, not voided.');
            $pays = $this->pdo->prepare("SELECT id FROM acc_payments WHERE document_id = ? AND status = 'posted'");
            $pays->execute([$id]);
            foreach ($pays->fetchAll(PDO::FETCH_COLUMN) as $pid) $this->reversePayment((int)$pid, $userId);
            if ($doc['journal_id']) $this->reverseJournal((int)$doc['journal_id'], $userId, null, 'Void ' . $doc['number']);
            $this->pdo->prepare("UPDATE acc_documents SET status='void', amount_paid=0, updated_at=datetime('now') WHERE id=?")->execute([$id]);
        });
    }

    // ── Payments against invoices and bills ────────────────────────────────────

    public function recordPayment(int $docId, string $date, int $bankId, float $amount, string $reference, int $userId): int
    {
        return $this->tx(function () use ($docId, $date, $bankId, $amount, $reference, $userId) {
            $doc  = $this->document($docId);
            $meta = self::DOC_TYPES[$doc['doc_type']];
            if ($meta['control'] === 'BANK') throw new UserError('Bank transactions are already paid.');
            if (!in_array($doc['status'], ['posted'], true)) throw new UserError('Only approved, unpaid documents can receive payments.');
            $amount = self::r2($amount);
            $outstanding = self::r2($doc['total'] - $doc['amount_paid']);
            if ($amount <= 0) throw new UserError('Payment amount must be greater than zero.');
            if ($amount - $outstanding > 0.005) throw new UserError(sprintf('Payment %.2f is more than the outstanding %.2f.', $amount, $outstanding));
            if ($date < $doc['issue_date']) throw new UserError('Payment date cannot be before the document date.');
            $bank = $this->account($bankId);
            if (!$bank['is_bank']) throw new UserError('Choose a bank or cash account.');

            $ctrl = $this->accountId($meta['control']);
            $cid  = (int)$doc['contact_id'];
            $label = ($meta['dir'] === 'sales' ? 'Payment received' : 'Payment made') . ' – ' . $doc['number'];
            // Money flows in for invoices and supplier credits, out for bills and customer refunds.
            $moneyIn = ($meta['dir'] === 'sales') === ($meta['sign'] > 0);
            $lines = $moneyIn
                ? [['account_id' => $bankId, 'debit' => $amount, 'contact_id' => $cid, 'description' => $label],
                   ['account_id' => $ctrl, 'credit' => $amount, 'contact_id' => $cid, 'description' => $label]]
                : [['account_id' => $ctrl, 'debit' => $amount, 'contact_id' => $cid, 'description' => $label],
                   ['account_id' => $bankId, 'credit' => $amount, 'contact_id' => $cid, 'description' => $label]];
            $jid = $this->postJournal([
                'date' => $date, 'type' => 'payment', 'memo' => $label, 'reference' => $reference !== '' ? $reference : $doc['number'],
                'source_type' => 'document', 'source_id' => $docId, 'created_by' => $userId,
            ], $lines);

            $this->pdo->prepare('INSERT INTO acc_payments (document_id, date, bank_account_id, amount, reference, journal_id, created_by) VALUES (?,?,?,?,?,?,?)')
                      ->execute([$docId, $date, $bankId, $amount, mb_substr($reference, 0, 120), $jid, $userId]);
            $pid = (int)$this->pdo->lastInsertId();
            $this->refreshPaid($docId);
            return $pid;
        });
    }

    public function reversePayment(int $paymentId, int $userId): void
    {
        $this->tx(function () use ($paymentId, $userId) {
            $st = $this->pdo->prepare('SELECT * FROM acc_payments WHERE id = ?');
            $st->execute([$paymentId]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) throw new UserError('Payment not found.');
            if ($p['status'] !== 'posted') throw new UserError('This payment has already been reversed.');
            if ($p['journal_id']) $this->reverseJournal((int)$p['journal_id'], $userId);
            $this->pdo->prepare("UPDATE acc_payments SET status='reversed' WHERE id=?")->execute([$paymentId]);
            $this->refreshPaid((int)$p['document_id']);
        });
    }

    private function refreshPaid(int $docId): void
    {
        $st = $this->pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM acc_payments WHERE document_id = ? AND status = 'posted'");
        $st->execute([$docId]);
        $paid = self::r2((float)$st->fetchColumn());
        $doc = $this->document($docId);
        if ($doc['status'] === 'void') return;
        $status = ($doc['total'] - $paid) <= 0.005 ? 'paid' : 'posted';
        $this->pdo->prepare("UPDATE acc_documents SET amount_paid=?, status=?, updated_at=datetime('now') WHERE id=?")->execute([$paid, $status, $docId]);
    }

    /** Move money between two bank/cash accounts. */
    public function transfer(int $fromId, int $toId, string $date, float $amount, string $reference, int $userId): int
    {
        if ($fromId === $toId) throw new UserError('Choose two different accounts.');
        $from = $this->account($fromId); $to = $this->account($toId);
        if (!$from['is_bank'] || !$to['is_bank']) throw new UserError('Transfers are between bank or cash accounts.');
        $amount = self::r2($amount);
        if ($amount <= 0) throw new UserError('Amount must be greater than zero.');
        $memo = "Transfer {$from['name']} → {$to['name']}";
        return $this->postJournal(['date' => $date, 'type' => 'transfer', 'memo' => $memo, 'reference' => $reference, 'created_by' => $userId], [
            ['account_id' => $toId, 'debit' => $amount, 'description' => $memo],
            ['account_id' => $fromId, 'credit' => $amount, 'description' => $memo],
        ]);
    }
}
