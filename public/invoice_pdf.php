<?php
// PDF faktury (dompdf). Samostatná tabulková šablona, protože dompdf neumí flex/grid.
require_once __DIR__ . '/lib.php';

function invoice_pdf(int $id): string {
    if (!pdf_available()) throw new RuntimeException('PDF knihovna není nainstalovaná (cd /app/data && composer update --no-dev).');
    $pdo = db(); $s = $pdo->prepare('SELECT * FROM invoices WHERE id = ?'); $s->execute([$id]); $i = $s->fetch() ?: throw new RuntimeException('Faktura neexistuje.');
    $s = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id'); $s->execute([$id]); $items = $s->fetchAll();
    $total = 0; foreach ($items as $it) $total += (int)round((float)$it['qty'] * cents($it['unit_price']));
    $d = fn($x) => date('d. m. Y', strtotime($x)); $nb = fn($x) => str_replace(' ', "\u{00A0}", $x);
    $vs = preg_replace('/\D/', '', $i['number']); $acct = $i['pay_account'] ?: setting('bank_account'); $iban = invoice_iban($acct); $logo = logo_uri();
    if (str_contains($logo, 'image/svg')) $logo = $logo; // php-svg-lib zvládne jednoduchá SVG loga
    $paidOn = invoice_paid_date($i['number']);
    $qr = ($iban && !$i['cancelled'] && !$paidOn) ? qr_png_uri('SPD*1.0*ACC:' . $iban . '*AM:' . number_format($total / 100, 2, '.', '') . '*CC:CZK*X-VS:' . $vs . '*MSG:' . preg_replace('/[^A-Za-z0-9 .-]/', '', 'Faktura ' . $i['number'])) : '';
    $lines = fn(string $a) => nl2br(h(implode("\n", array_map('trim', preg_split('/\s*[,\n]\s*/', $a, -1, PREG_SPLIT_NO_EMPTY)))));
    $ph = setting('phone'); $p2 = preg_replace('/\s+/', '', $ph); if (preg_match('/^(\+\d{3})(\d{3})(\d{3})(\d{3})$/', $p2, $m)) $ph = "$m[1] $m[2] $m[3] $m[4]";
    $foot = array_filter([setting('email'), $ph, preg_replace('~^https?://|/$~', '', setting('web'))]);
    $kv = fn(array $rows) => '<table class="kv">' . implode('', array_map(fn($r) => '<tr><td class="k">' . h($r[0]) . '</td><td class="v">' . h($r[1]) . '</td></tr>', $rows)) . '</table>';
    $sup = [['IČO', setting('ico')]]; if (setting('dic')) $sup[] = ['DIČ', setting('dic')];
    $pay = $paidOn ? [['Způsob platby', 'Převodem'], ['Variabilní symbol', $vs]] : [['Bankovní účet', $acct], ['Variabilní symbol', $vs], ['Způsob platby', 'Převodem']]; if ($iban && !$paidOn) $pay[] = ['IBAN', trim(chunk_split($iban, 4, ' '))];
    $cus = $i['cust_ico'] ? [['IČO', $i['cust_ico']]] : [];
    $rows = ''; foreach ($items as $it) $rows .= '<tr><td class="q">' . h((float)$it['qty']) . ' ' . h($it['unit']) . '</td><td>' . h($it['descr']) . '</td><td class="n">' . $nb(czk(cents($it['unit_price']))) . '&nbsp;Kč</td><td class="n">' . $nb(czk((int)round((float)$it['qty'] * cents($it['unit_price'])))) . '&nbsp;Kč</td></tr>';
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:16mm 16mm 14mm}body{font-family:"DejaVu Sans",sans-serif;font-size:8.6pt;color:#1a1d24;line-height:1.45}
table{border-collapse:collapse;width:100%}td{vertical-align:top;padding:0}
.hd td{padding-bottom:10px;border-bottom:2.5px solid #2456c5}.small{font-size:7pt;letter-spacing:2px;text-transform:uppercase;color:#6b7385}.num{font-size:19pt;font-weight:bold}
.lab{font-size:7.4pt;letter-spacing:1.2px;text-transform:uppercase;color:#5c6578;font-weight:bold;border-top:2px solid #2456c5;padding-top:6px;margin-top:0}
.name{font-size:12pt;font-weight:bold;margin:3px 0 2px}.mu{color:#5c6578}
.kv{margin-top:10px}.kv td{padding:1px 0}.kv .k{color:#5c6578}.kv .v{text-align:right;font-weight:bold}
.it{margin-top:26px}.it th{font-size:7.2pt;letter-spacing:1px;text-transform:uppercase;color:#5c6578;text-align:right;padding:0 4px 5px}.it th.l{text-align:left}
.it td{padding:7px 4px;border-top:1px solid #d3d3d3;border-bottom:1px solid #d3d3d3}.it td.n{text-align:right;white-space:nowrap}.it td.q{white-space:nowrap;width:70px}
.sum{border-top:2px solid #2456c5;padding-top:5px;text-align:right;font-size:15pt;font-weight:bold;color:#2456c5}
.foot{position:fixed;bottom:0;left:0;right:0;font-size:7.6pt;color:#5c6578;line-height:1.5}
</style></head><body>
<table class="hd"><tr><td style="width:60%">' . ($logo ? '<img src="' . $logo . '" style="height:42px">' : '<b style="font-size:16pt;color:#2456c5">' . h(setting('org')) . '</b>') . '</td>
<td style="text-align:right"><div class="small">Faktura</div><div class="num">' . h($i['number']) . '</div>' . ($i['cancelled'] ? '<div style="color:#b3261e;font-weight:bold">STORNO</div>' : '') . '</td></tr></table>
<table style="margin-top:20px"><tr><td style="width:50%;padding-right:16px"><div class="lab">Dodavatel</div><div class="name">' . h(setting('org')) . '</div><div class="mu">' . $lines(setting('address')) . '</div>' . $kv($sup) . vat_note_html() . $kv($pay) . '</td>
<td style="width:50%;padding-left:16px"><div class="lab">Odběratel</div><div class="name">' . h($i['cust_name']) . '</div><div class="mu">' . $lines($i['cust_addr']) . '</div>' . ($cus ? $kv($cus) : '') . $kv([['Datum vystavení', $d($i['issue_date'])], $paidOn ? ['Uhrazeno', $d($paidOn)] : ['Datum splatnosti', $d($i['due_date'])]]) . '</td></tr></table>
<table class="it"><tr><th class="l" colspan="2"></th><th>Cena za MJ</th><th>Celkem</th></tr>' . $rows . '</table>
<table style="margin-top:18px"><tr><td style="width:50%">' . ($qr ? '<img src="' . $qr . '" style="width:92px;height:92px"><div style="font-size:7pt;color:#999">QR platba</div>' : ($paidOn ? '<div style="font-weight:bold;color:#1c7c3a;font-size:11pt;letter-spacing:1px">UHRAZENO ' . $d($paidOn) . '</div><div style="font-size:7.6pt;color:#5c6578">Fakturu již neplaťte.</div>' : '')) . '</td><td style="width:50%"><div class="sum">' . $nb(czk($total)) . '&nbsp;Kč</div></td></tr></table>'
. ($i['note'] ? '<p>' . nl2br(h($i['note'])) . '</p>' : '') . '
<div class="foot">Spolek zapsaný ve spolkovém rejstříku: ' . h(setting('court')) . '.<br>Sídlo: ' . h(setting('org')) . ' – ' . h(implode(', ', array_map('trim', explode(',', setting('address'))))) . ', Česká republika' . ($foot ? '<br>' . h(implode(' · ', $foot)) : '') . '<br>IČO: ' . h(setting('ico')) . (setting('dic') ? ' · DIČ: ' . h(setting('dic')) : '') . '</div>
</body></html>';
    $tmp = STORAGE . '/dompdf'; if (!is_dir($tmp)) @mkdir($tmp, 0750, true);
    $o = new Dompdf\Options(); $o->set('defaultFont', 'DejaVu Sans'); $o->set('isRemoteEnabled', false); $o->set('tempDir', $tmp); $o->set('fontCache', $tmp); $o->set('chroot', __DIR__);
    $pdf = new Dompdf\Dompdf($o); $pdf->loadHtml($html, 'UTF-8'); $pdf->setPaper('A4'); $pdf->render();
    return $pdf->output();
}

if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'invoice_pdf.php') {
    require_login();
    try { $pdfData = invoice_pdf((int)($_GET['id'] ?? 0)); } catch (Throwable $e) { http_response_code(500); exit(h($e->getMessage())); }
    $n = db()->prepare('SELECT number FROM invoices WHERE id = ?'); $n->execute([(int)($_GET['id'] ?? 0)]);
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="faktura-' . preg_replace('/[^0-9A-Za-z-]/', '', (string)$n->fetchColumn()) . '.pdf"'); echo $pdfData;
}
