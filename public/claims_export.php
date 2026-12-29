<?php
require __DIR__ . '/lib.php'; require_login();
$k = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['k'] ?? '') ? $_GET['k'] : date('Y-m-d');
$f = ($_GET['f'] ?? 'open') === 'all' ? 'all' : 'open';
$book = claims_book($k);
$show = fn(array $r) => $f === 'all' || (!$r['cancelled'] && $r['remaining'] > 0);
header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="kniha-pohledavek-zavazku-' . $k . '.csv"');
$o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
fputcsv($o, ['Typ', 'Druh', 'Číslo', 'Protistrana', 'IČO', 'Doklad dodavatele', 'VS', 'Vznik', 'Splatnost', 'Částka', 'Uhrazeno', 'Zbývá', 'Stav', 'Poznámka'], ';');
foreach (['pohledavky' => 'Pohledávka', 'zavazky' => 'Závazek'] as $group => $label) {
    foreach (array_filter($book[$group], $show) as $r) {
        $kind = $r['source'] === 'invoice' ? 'Vydaná faktura' : CLAIM_KINDS[$r['kind']][0];
        fputcsv($o, [$label, $kind, $r['number'], $r['counterparty'], $r['ico'], $r['doc'], $r['vs'], $r['issue_date'], $r['due_date'],
            str_replace('.', ',', number_format($r['amount'] / 100, 2, '.', '')), str_replace('.', ',', number_format($r['paid'] / 100, 2, '.', '')),
            str_replace('.', ',', number_format(max(0, $r['remaining']) / 100, 2, '.', '')), claim_status($r, $k), $r['note']], ';');
    }
}
