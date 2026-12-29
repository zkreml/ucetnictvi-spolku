<?php
require __DIR__ . '/lib.php'; require_login();
if (!class_exists('ZipArchive')) { http_response_code(500); exit('Na serveru chybí PHP rozšíření zip.'); }
$pdo = db();
$year = (int)($_GET['year'] ?? date('Y'));
$safe = fn($s) => trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', iconv('UTF-8', 'ASCII//TRANSLIT', (string)$s) ?: (string)$s), '_') ?: 'x';
$tmp = tempnam(sys_get_temp_dir(), 'pod'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);

// deník CSV
$fh = fopen('php://temp', 'w+'); fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, ['Datum', 'Doklad', 'Popis', 'Účet', 'Příjem', 'Výdaj', 'Činnost', 'Druh', 'Daňový', 'Podíl vedlejší %', 'Ověřeno', 'Poznámka'], ';');
$st = $pdo->prepare('SELECT e.*, a.name AS acc FROM entries e JOIN accounts a ON a.id = e.account_id WHERE e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.id');
$st->execute(["$year-01-01", "$year-12-31"]);
$ids = [];
foreach ($st as $r) { $ids[] = $r['id'];
    fputcsv($fh, [$r['entry_date'], $r['doc'], $r['descr'], $r['acc'], str_replace('.', ',', $r['income']), str_replace('.', ',', $r['expense']), ACTIVITY[$r['activity']] ?? '', KINDS[$r['kind']][0] ?? $r['kind'], $r['taxable'] ? 'ano' : 'ne', $r['vedl_pct'], $r['reviewed'] ? 'ano' : 'ne', $r['note']], ';'); }
rewind($fh); $z->addFromString('denik.csv', stream_get_contents($fh));

// kniha pohledávek a závazků, vše (i uhrazené a stornované) k poslednímu dni období
$kDate = "$year-12-31"; $book = claims_book($kDate);
$fh2 = fopen('php://temp', 'w+'); fwrite($fh2, "\xEF\xBB\xBF");
fputcsv($fh2, ['Typ', 'Druh', 'Číslo', 'Protistrana', 'IČO', 'Doklad dodavatele', 'VS', 'Vznik', 'Splatnost', 'Částka', 'Uhrazeno', 'Zbývá', 'Stav', 'Poznámka'], ';');
foreach (['pohledavky' => 'Pohledávka', 'zavazky' => 'Závazek'] as $group => $label) {
    foreach ($book[$group] as $r) {
        $kind = $r['source'] === 'invoice' ? 'Vydaná faktura' : CLAIM_KINDS[$r['kind']][0];
        fputcsv($fh2, [$label, $kind, $r['number'], $r['counterparty'], $r['ico'], $r['doc'], $r['vs'], $r['issue_date'], $r['due_date'],
            str_replace('.', ',', number_format($r['amount'] / 100, 2, '.', '')), str_replace('.', ',', number_format($r['paid'] / 100, 2, '.', '')),
            str_replace('.', ',', number_format(max(0, $r['remaining']) / 100, 2, '.', '')), claim_status($r, $kDate), $r['note']], ';');
    }
}
rewind($fh2); $z->addFromString('kniha-pohledavek-zavazku.csv', stream_get_contents($fh2));

// roční přehled o majetku a závazcích k 31. 12. (běžné i minulé období), přesné hodnoty v Kč
$ovC = property_overview("$year-12-31"); $ovP = property_overview(($year - 1) . '-12-31');
$fh3 = fopen('php://temp', 'w+'); fwrite($fh3, "\xEF\xBB\xBF");
$kc = fn($c) => str_replace('.', ',', number_format($c / 100, 2, '.', ''));
fputcsv($fh3, ['Oddíl', 'Řádek', 'Položka', "Běžné období ($year)", 'Minulé období (' . ($year - 1) . ')'], ';');
foreach (['A' => ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10'], 'B' => ['01', '02', '03', '99']] as $sec => $codes)
    foreach ($codes as $code) fputcsv($fh3, [$sec, $code, $ovC[$sec][$code]['label'], $kc($ovC[$sec][$code]['amount']), $kc($ovP[$sec][$code]['amount'])], ';');
rewind($fh3); $z->addFromString('prehled-majetek-zavazky.csv', stream_get_contents($fh3));

// přílohy seřazené podle data, očíslované
$list = []; $n = 0;
$q = $pdo->prepare('SELECT t.*, e.entry_date, e.doc, e.descr FROM attachments t JOIN entries e ON e.id = t.entry_id WHERE e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.id, t.id');
$q->execute(["$year-01-01", "$year-12-31"]);
foreach ($q as $t) {
    $p = STORAGE . '/' . basename($t['stored_name']); if (!is_file($p)) continue;
    $name = sprintf('prilohy/%03d_%s_%s_%s', ++$n, $t['entry_date'], $safe($t['doc'] ?: 'bez-dokladu'), $safe($t['filename']));
    $z->addFile($p, $name); $list[] = basename($name) . "  <-  {$t['entry_date']}  {$t['doc']}  {$t['descr']}";
}
$z->addFromString('prilohy/SEZNAM.txt', implode("\n", $list) . "\n");

// bankovní výpisy (stránka Výpisy)
$vs = $pdo->prepare('SELECT s.*, a.number AS accnum FROM statements s JOIN accounts a ON a.id = s.account_id WHERE s.period LIKE ? ORDER BY s.period, a.id');
$vs->execute(["$year-%"]);
foreach ($vs->fetchAll() as $s) { $p = STORAGE . '/' . basename($s['stored_name']); if (is_file($p)) $z->addFile($p, sprintf('vypisy/%s_%s_%s', $s['period'], $safe($s['accnum']), $safe($s['filename']))); }

// vydané faktury (PDF; když chybí knihovna, tisknutelné HTML)
$inv = $pdo->prepare('SELECT id, number FROM invoices WHERE issue_date BETWEEN ? AND ? AND cancelled = 0 ORDER BY number');
$inv->execute(["$year-01-01", "$year-12-31"]);
$usePdf = pdf_available(); if ($usePdf) require_once __DIR__ . '/invoice_pdf.php';
foreach ($inv->fetchAll() as $i) {
    if ($usePdf) { try { $z->addFromString('faktury/faktura_' . $safe($i['number']) . '.pdf', invoice_pdf((int)$i['id'])); continue; } catch (Throwable $e) {} }
    $_GET['id'] = $i['id']; ob_start(); include __DIR__ . '/invoice_print.php'; $z->addFromString('faktury/faktura_' . $safe($i['number']) . '.html', ob_get_clean());
}
$z->close();
header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="podklady-' . $year . '.zip"'); header('Content-Length: ' . filesize($tmp));
readfile($tmp); unlink($tmp);
