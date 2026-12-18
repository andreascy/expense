<?php
/** Printable invoice / credit note (use the browser's "Save as PDF"). */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/books.php';

$pdo = getDb();
$L = ledger();
try {
    $doc = $L->document((int)($_GET['id'] ?? 0));
} catch (Throwable $e) {
    http_response_code(404);
    exit('Document not found.');
}
$meta = Ledger::DOC_TYPES[$doc['doc_type']];
$contact = null;
if ($doc['contact_id']) {
    $st = $pdo->prepare('SELECT * FROM acc_contacts WHERE id = ?');
    $st->execute([$doc['contact_id']]);
    $contact = $st->fetch(PDO::FETCH_ASSOC);
}
$lines = $L->documentLines((int)$doc['id']);
$s = $pdo->query("SELECT key, value FROM settings WHERE key LIKE 'COMPANY_%' OR key LIKE 'ACC_%' OR key = 'APP_COMPANY'")->fetchAll(PDO::FETCH_KEY_PAIR);
$cfg = getAppConfig();
$cur = $cfg['app']['currency'] ?? 'EUR';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$m = fn($v) => number_format((float)$v, 2, '.', ',');
$d = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '';
$title = match ($doc['doc_type']) {
    'sales_invoice' => ($L->setting('ACC_VAT_REGISTERED', '1') === '1' ? 'Tax invoice' : 'Invoice'),
    'sales_credit'  => 'Credit note',
    default         => $meta['label'],
};
$vatBy = [];
foreach ($lines as $l) {
    $tc = $L->taxCode($l['tax_code']);
    $k = $tc['code'];
    $vatBy[$k] ??= ['name' => $tc['name'], 'rate' => (float)$tc['rate'], 'net' => 0.0, 'vat' => 0.0, 'type' => $tc['vat_type']];
    $vatBy[$k]['net'] += (float)$l['net'];
    $vatBy[$k]['vat'] += (float)$l['vat'];
}
$notes = [];
foreach ($vatBy as $v) {
    if ($v['type'] === 'eu_services') $notes[] = 'Reverse charge: VAT to be accounted for by the recipient (Article 196, Council Directive 2006/112/EC).';
    if ($v['type'] === 'eu_goods') $notes[] = 'Intra-Community supply of goods, exempt under Article 138, Council Directive 2006/112/EC.';
    if ($v['type'] === 'export') $notes[] = 'Export of goods outside the EU — zero-rated.';
    if ($v['type'] === 'exempt') $notes[] = 'VAT exempt supply.';
}
$notes = array_unique($notes);
$logo = !empty($s['COMPANY_LOGO']) && is_file(__DIR__ . '/../' . $s['COMPANY_LOGO']) ? '/' . $s['COMPANY_LOGO'] : '';
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($title . ' ' . ($doc['number'] ?: 'draft')) ?></title>
<style>
  :root { --ink: #0f172a; --muted: #64748b; --line: #e2e8f0; --accent: #4f46e5; }
  * { box-sizing: border-box; }
  body { margin: 0; font: 13px/1.5 Inter, system-ui, -apple-system, "Segoe UI", sans-serif; color: var(--ink); background: #f1f5f9; }
  .sheet { background: #fff; max-width: 210mm; min-height: 297mm; margin: 24px auto; padding: 18mm 16mm; box-shadow: 0 4px 24px rgba(15,23,42,.08); }
  .top { display: flex; justify-content: space-between; gap: 24px; align-items: flex-start; }
  .brand img { max-height: 64px; max-width: 220px; }
  .brand .name { font-size: 18px; font-weight: 700; }
  .muted { color: var(--muted); }
  h1 { font-size: 26px; margin: 0 0 4px; letter-spacing: -.5px; color: var(--accent); text-align: right; }
  .meta { text-align: right; }
  .meta div { white-space: nowrap; }
  .parties { display: flex; justify-content: space-between; gap: 24px; margin: 28px 0 22px; }
  .parties .label { font-size: 10px; text-transform: uppercase; letter-spacing: .8px; color: var(--muted); font-weight: 600; margin-bottom: 4px; }
  table { width: 100%; border-collapse: collapse; }
  th { font-size: 10px; text-transform: uppercase; letter-spacing: .6px; color: var(--muted); text-align: left; border-bottom: 2px solid var(--ink); padding: 6px 6px; }
  td { padding: 8px 6px; border-bottom: 1px solid var(--line); vertical-align: top; }
  .r { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .totals { margin-left: auto; width: 300px; margin-top: 14px; }
  .totals td { border: 0; padding: 4px 6px; }
  .totals .grand td { border-top: 2px solid var(--ink); font-size: 15px; font-weight: 700; padding-top: 8px; }
  .vat-summary { margin-top: 22px; width: 60%; }
  .vat-summary th, .vat-summary td { font-size: 11px; padding: 4px 6px; }
  .box { margin-top: 22px; padding: 10px 12px; background: #f8fafc; border: 1px solid var(--line); border-radius: 6px; font-size: 12px; white-space: pre-wrap; }
  .foot { margin-top: 30px; font-size: 11px; color: var(--muted); border-top: 1px solid var(--line); padding-top: 10px; }
  .void { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 120px; color: rgba(244,63,94,.15); transform: rotate(-20deg); font-weight: 800; pointer-events: none; }
  .toolbar { max-width: 210mm; margin: 16px auto 0; display: flex; gap: 8px; justify-content: flex-end; }
  .toolbar button, .toolbar a { font: inherit; padding: 8px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #fff; color: var(--ink); cursor: pointer; text-decoration: none; }
  .toolbar .primary { background: var(--accent); color: #fff; border-color: var(--accent); }
  @media print { body { background: #fff; } .sheet { margin: 0; box-shadow: none; padding: 0; min-height: 0; } .toolbar { display: none; } @page { size: A4; margin: 14mm; } }
  @media (max-width: 640px) { .sheet { padding: 20px 16px; margin: 0; } .top, .parties { flex-direction: column; } h1, .meta { text-align: left; } .totals, .vat-summary { width: 100%; } }
</style></head>
<body>
<div class="toolbar"><a href="javascript:history.back()">Back</a><button class="primary" onclick="window.print()">Print / Save as PDF</button></div>
<?php if ($doc['status'] === 'void'): ?><div class="void">VOID</div><?php endif; ?>
<div class="sheet">
  <div class="top">
    <div class="brand">
      <?php if ($logo): ?><img src="<?= $h($logo) ?>" alt=""><br><?php endif; ?>
      <div class="name"><?= $h($s['APP_COMPANY'] ?? $cfg['app']['company_name'] ?? '') ?></div>
      <div class="muted" style="white-space:pre-line"><?= $h($s['COMPANY_ADDRESS'] ?? '') ?><?= !empty($s['COMPANY_COUNTRY']) ? "\n" . $h($s['COMPANY_COUNTRY']) : '' ?></div>
      <div class="muted">
        <?php if (!empty($s['ACC_VAT_NUMBER'])): ?>VAT no. <?= $h($s['ACC_VAT_NUMBER']) ?><br><?php endif; ?>
        <?php if (!empty($s['ACC_TIC']) || !empty($s['COMPANY_TAX_NO'])): ?>TIC <?= $h($s['ACC_TIC'] ?: $s['COMPANY_TAX_NO']) ?><br><?php endif; ?>
        <?php if (!empty($s['ACC_REG_NUMBER'])): ?>Reg. no. <?= $h($s['ACC_REG_NUMBER']) ?><br><?php endif; ?>
        <?= $h(implode(' · ', array_filter([$s['COMPANY_PHONE'] ?? '', $s['COMPANY_EMAIL'] ?? '', $s['COMPANY_WEBSITE'] ?? '']))) ?>
      </div>
    </div>
    <div class="meta">
      <h1><?= $h($title) ?></h1>
      <div><strong><?= $h($doc['number'] ?: 'DRAFT') ?></strong></div>
      <div class="muted">Date: <?= $d($doc['issue_date']) ?></div>
      <?php if ($doc['doc_type'] === 'sales_invoice' && $doc['due_date']): ?><div class="muted">Due: <?= $d($doc['due_date']) ?></div><?php endif; ?>
      <?php if ($doc['reference']): ?><div class="muted">Ref: <?= $h($doc['reference']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="parties">
    <div>
      <div class="label">Bill to</div>
      <?php if ($contact): ?>
      <div><strong><?= $h($contact['name']) ?></strong></div>
      <div class="muted" style="white-space:pre-line"><?= $h(trim($contact['address'] . "\n" . trim($contact['postal_code'] . ' ' . $contact['city']) . "\n" . ($contact['country'] !== 'CY' ? $contact['country'] : ''))) ?></div>
      <?php if ($contact['vat_number']): ?><div class="muted">VAT no. <?= $h($contact['vat_number']) ?></div><?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <table>
    <thead><tr><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th><th class="r">Disc.</th><th class="r">VAT</th><th class="r">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): ?>
      <tr><td><?= nl2br($h($l['description'])) ?></td>
        <td class="r"><?= rtrim(rtrim(number_format((float)$l['quantity'], 4, '.', ''), '0'), '.') ?></td>
        <td class="r"><?= $m($l['unit_price']) ?></td>
        <td class="r"><?= (float)$l['discount_pct'] ? $m($l['discount_pct']) . '%' : '' ?></td>
        <td class="r"><?= $h(rtrim(rtrim(number_format($vatBy[$l['tax_code']]['rate'], 2), '0'), '.')) ?>%</td>
        <td class="r"><?= $m($doc['amounts_include_vat'] ? $l['total'] : $l['net']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <table class="totals">
    <tr><td>Subtotal (excl. VAT)</td><td class="r"><?= $m($doc['subtotal']) ?></td></tr>
    <tr><td>VAT</td><td class="r"><?= $m($doc['vat_total']) ?></td></tr>
    <tr class="grand"><td>Total <?= $h($cur) ?></td><td class="r"><?= $m($doc['total']) ?></td></tr>
    <?php if ((float)$doc['amount_paid'] > 0 && $doc['status'] !== 'void'): ?>
    <tr><td>Paid</td><td class="r"><?= $m($doc['amount_paid']) ?></td></tr>
    <tr><td><strong>Balance due</strong></td><td class="r"><strong><?= $m($doc['total'] - $doc['amount_paid']) ?></strong></td></tr>
    <?php endif; ?>
  </table>

  <?php if (count($vatBy) > 0): ?>
  <table class="vat-summary">
    <thead><tr><th>VAT analysis</th><th class="r">Rate</th><th class="r">Net</th><th class="r">VAT</th></tr></thead>
    <tbody><?php foreach ($vatBy as $code => $v): ?>
      <tr><td><?= $h($code . ' · ' . $v['name']) ?></td><td class="r"><?= $h(rtrim(rtrim(number_format($v['rate'], 2), '0'), '.')) ?>%</td><td class="r"><?= $m($v['net']) ?></td><td class="r"><?= $m($v['vat']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php endif; ?>

  <?php foreach ($notes as $n): ?><div class="box"><?= $h($n) ?></div><?php endforeach; ?>
  <?php if ($doc['notes']): ?><div class="box"><?= $h($doc['notes']) ?></div><?php endif; ?>
  <?php if (!empty($s['ACC_INVOICE_BANK']) && $doc['doc_type'] === 'sales_invoice'): ?><div class="box"><strong>Payment details</strong><br><?= $h($s['ACC_INVOICE_BANK']) ?></div><?php endif; ?>
  <?php if (!empty($s['ACC_INVOICE_FOOTER'])): ?><div class="foot"><?= nl2br($h($s['ACC_INVOICE_FOOTER'])) ?></div><?php endif; ?>
</div>
</body></html>
