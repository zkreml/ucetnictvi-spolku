<?php
require __DIR__ . '/lib.php'; require_login();
header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="denik-' . date('Y-m-d') . '.csv"');
$o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
fputcsv($o, ['Datum', 'Doklad', 'Popis', 'Účet', 'Příjem', 'Výdaj', 'Činnost', 'Druh', 'Daňový', 'Podíl vedlejší %', 'Ověřeno', 'Poznámka'], ';');
foreach (db()->query('SELECT e.*, a.name AS acc FROM entries e JOIN accounts a ON a.id = e.account_id ORDER BY e.entry_date, e.id') as $r)
    fputcsv($o, [$r['entry_date'], $r['doc'], $r['descr'], $r['acc'], str_replace('.', ',', $r['income']), str_replace('.', ',', $r['expense']), ACTIVITY[$r['activity']] ?? '', KINDS[$r['kind']][0] ?? $r['kind'], $r['taxable'] ? 'ano' : 'ne', $r['vedl_pct'], $r['reviewed'] ? 'ano' : 'ne', $r['note']], ';');
