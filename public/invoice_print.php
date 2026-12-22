<?php
require_once __DIR__ . '/lib.php'; require_login();
$pdo = db(); $s = $pdo->prepare('SELECT * FROM invoices WHERE id = ?'); $s->execute([(int)($_GET['id'] ?? 0)]); $i = $s->fetch() ?: exit('Faktura neexistuje.');
$s = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id'); $s->execute([$i['id']]); $items = $s->fetchAll();
$line = fn(float $q, int $c) => (int)round($q * $c);
$total = 0; foreach ($items as $it) $total += $line((float)$it['qty'], cents($it['unit_price']));
$d = fn($x) => date('d. m. Y', strtotime($x));
$vs = preg_replace('/\D/', '', $i['number']); $acct = $i['pay_account'] ?: setting('bank_account'); $iban = invoice_iban($acct); $logo = logo_uri();
$paidOn = invoice_paid_date($i['number']);
$qr = ($iban && !$i['cancelled'] && !$paidOn) ? qr_svg_uri('SPD*1.0*ACC:' . $iban . '*AM:' . number_format($total / 100, 2, '.', '') . '*CC:CZK*X-VS:' . $vs . '*MSG:' . preg_replace('/[^A-Za-z0-9 .-]/', '', 'Faktura ' . $i['number'])) : '';
$lines = fn(string $a) => nl2br(h(implode("\n", array_map('trim', preg_split('/\s*[,\n]\s*/', $a, -1, PREG_SPLIT_NO_EMPTY)))));
$ph = setting('phone'); $p2 = preg_replace('/\s+/', '', $ph); if (preg_match('/^(\+\d{3})(\d{3})(\d{3})(\d{3})$/', $p2, $m)) $ph = "$m[1] $m[2] $m[3] $m[4]";
$web = preg_replace('~^https?://|/$~', '', setting('web'));
$foot = array_filter([setting('email'), $ph, $web]);
?><!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Faktura <?= h($i['number']) ?></title><style>
@page{size:A4;margin:14mm}
*{box-sizing:border-box}
body{font:13.5px/1.5 "Helvetica Neue",Arial,sans-serif;color:#1a1d24;margin:0;background:#eef0f4;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.page{width:210mm;min-height:297mm;margin:56px auto 16px;background:#fff;padding:16mm 16mm 12mm;box-shadow:0 2px 12px rgba(0,0,0,.12);display:flex;flex-direction:column}
.bar{position:fixed;top:0;left:0;right:0;background:#1c2230;padding:8px 16px;text-align:center;z-index:5}
.bar a{color:#fff;text-decoration:none;font-weight:600;padding:5px 14px;border:1px solid #fff;border-radius:4px}
.top{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #2456c5;padding-bottom:14px}
.logo img{height:60px;max-width:300px;object-fit:contain;object-position:left top;display:block}.logo .nm{font-size:22px;font-weight:800;color:#2456c5;letter-spacing:-.3px}
.ttl{text-align:right}.ttl small{display:block;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#6b7385}.ttl b{font-size:26px;letter-spacing:-.5px}
.storno{color:#b3261e;font-weight:700;margin-top:4px}
.cols{display:grid;grid-template-columns:1fr 1fr;gap:28px;margin-top:26px}
.lab{color:#5c6578;text-transform:uppercase;font-size:11px;letter-spacing:1.4px;font-weight:600;position:relative;padding-top:11px;margin-bottom:8px}.lab:before{content:"";position:absolute;top:0;left:0;width:20px;border-top:2px solid #2456c5}
.name{font-size:16.5px;font-weight:700;margin-bottom:3px;letter-spacing:-.2px}.mu{color:#666}
.kv{display:grid;grid-template-columns:auto 1fr;gap:1px 18px;margin-top:20px}.kv dt{color:#5c6578}.kv dd{margin:0;text-align:right;font-weight:600}
table{width:100%;border-collapse:collapse;margin-top:30px}
th{font-weight:600;color:#5c6578;text-transform:uppercase;letter-spacing:1.2px;font-size:11px;text-align:right;padding:0 4px 6px}th:first-child{text-align:left}
td{padding:9px 4px;border-top:1px solid #d3d3d3;border-bottom:1px solid #d3d3d3;vertical-align:top}td.n{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
td.q{width:34px;text-align:right;white-space:nowrap}td.u{width:62px;white-space:nowrap}
.pay{display:grid;grid-template-columns:1fr 1fr;gap:28px;margin-top:22px;align-items:start}
.qr{border:1px solid #ddd;display:inline-block;padding:7px 9px 4px;position:relative}.qr img{width:96px;height:96px;display:block}.qr small{position:absolute;left:8px;bottom:-9px;background:#fff;color:#999;padding:0 4px;font-size:12px}
.sum{border-top:2px solid #2456c5;padding-top:6px;text-align:right;font-size:21px;font-weight:700;color:#2456c5;white-space:nowrap}
.note{margin-top:20px}.spacer{flex:1}
.foot{font-size:11.5px;color:#5c6578;line-height:1.55}.foot a{color:#555}
@media print{body{background:#fff}.page{margin:0;box-shadow:none;width:auto;min-height:0;height:269mm;padding:0}.bar{display:none}}
@media screen and (max-width:800px){.page{width:auto;padding:16px;margin:48px 0 0}.cols,.pay{grid-template-columns:1fr}}
</style></head><body>
<div class="bar"><a href="#" onclick="print();return false">Tisk / uložit jako PDF</a></div>
<div class="page">
<div class="top"><div class="logo"><?= $logo ? '<img src="' . $logo . '" alt="' . h(setting('org')) . '">' : '<div class="nm">' . h(setting('org')) . '</div>' ?></div>
<div class="ttl"><small>Faktura</small><b><?= h($i['number']) ?></b><?= $i['cancelled'] ? '<div class="storno">STORNO</div>' : '' ?></div></div>
<div class="cols">
<div><div class="lab">Dodavatel</div><div class="name"><?= h(setting('org')) ?></div><div class="mu"><?= $lines(setting('address')) ?></div>
<dl class="kv"><dt>IČO</dt><dd><?= h(setting('ico')) ?></dd><?php if (setting('dic')) echo '<dt>DIČ</dt><dd>' . h(setting('dic')) . '</dd>'; ?></dl>
<?= vat_note_html() ?>
<dl class="kv"><?php if ($paidOn): ?><dt>Způsob platby</dt><dd>Převodem</dd><dt>Variabilní symbol</dt><dd><?= h($vs) ?></dd><?php else: ?><dt>Bankovní účet</dt><dd><?= h($acct) ?></dd><dt>Variabilní symbol</dt><dd><?= h($vs) ?></dd><dt>Způsob platby</dt><dd>Převodem</dd><?php endif; if ($iban && !$paidOn) echo '<dt>IBAN</dt><dd style="white-space:nowrap;font-size:12px">' . h(trim(chunk_split($iban, 4, ' '))) . '</dd>'; ?></dl></div>
<div><div class="lab">Odběratel</div><div class="name"><?= h($i['cust_name']) ?></div><div class="mu"><?= $lines($i['cust_addr']) ?></div>
<?php if ($i['cust_ico']) echo '<dl class="kv"><dt>IČO</dt><dd>' . h($i['cust_ico']) . '</dd></dl>'; ?>
<dl class="kv" style="margin-top:<?= $i['cust_ico'] ? '12' : '20' ?>px"><dt>Datum vystavení</dt><dd><?= $d($i['issue_date']) ?></dd><?= $paidOn ? '<dt>Uhrazeno</dt><dd>' . $d($paidOn) . '</dd>' : '<dt>Datum splatnosti</dt><dd>' . $d($i['due_date']) . '</dd>' ?></dl></div></div>
<table><tr><th></th><th></th><th></th><th>Cena za MJ</th><th>Celkem</th></tr>
<?php foreach ($items as $it) echo '<tr><td class="q">' . h((float)$it['qty']) . '</td><td class="u">' . h($it['unit']) . '</td><td>' . h($it['descr']) . '</td><td class="n">' . czk(cents($it['unit_price'])) . ' Kč</td><td class="n">' . czk($line((float)$it['qty'], cents($it['unit_price']))) . ' Kč</td></tr>'; ?></table>
<div class="pay"><div><?php if ($qr) echo '<div class="qr"><img src="' . $qr . '" alt="QR platba"><small>QR platba</small></div>'; elseif ($paidOn) echo '<div style="font-weight:bold;color:#1c7c3a;font-size:15px;letter-spacing:1px">UHRAZENO ' . $d($paidOn) . '</div><div style="color:#5c6578;font-size:12px">Fakturu již neplaťte.</div>'; ?></div><div class="sum"><?= str_replace(" ", "&nbsp;", czk($total)) ?>&nbsp;Kč</div></div>
<?php if ($i['note']) echo '<p class="note">' . nl2br(h($i['note'])) . '</p>'; ?>
<div class="spacer"></div>
<div class="foot">Spolek zapsaný ve spolkovém rejstříku: <?= h(setting('court')) ?>.<br>Sídlo: <?= h(setting('org')) ?> – <?= h(implode(', ', array_map('trim', explode(',', setting('address'))))) ?>, Česká republika<?= $foot ? '<br>' . h(implode(' · ', $foot)) : '' ?><br>IČO: <?= h(setting('ico')) ?><?= setting('dic') ? ' · DIČ: ' . h(setting('dic')) : '' ?></div>
</div></body></html>
