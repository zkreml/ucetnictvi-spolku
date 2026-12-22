<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db();
$paid = []; foreach ($pdo->query("SELECT doc, entry_date FROM entries WHERE doc <> ''") as $r) $paid[$r['doc']] = $r['entry_date'];
$rows = $pdo->query('SELECT i.*, (SELECT COALESCE(SUM(qty*unit_price),0) FROM invoice_items t WHERE t.invoice_id = i.id) AS total FROM invoices i ORDER BY i.number DESC')->fetchAll();
head('Vydané faktury');
rec_banner(); sub_nav();
$open = 0; foreach ($rows as $r) if (!$r['cancelled'] && !isset($paid[$r['number']])) $open += cents($r['total']);
echo '<p class="mu">Nezaplaceno: <b>' . czk($open) . ' Kč</b>. Faktura je zaplacená, pokud je v deníku záznam s dokladem = číslo faktury.</p>';
?>
<table><tr><th>Číslo</th><th>Vystaveno</th><th>Splatnost</th><th>Odběratel</th><th class="n">Částka</th><th>Stav</th><th></th></tr>
<?php foreach ($rows as $r):
    $st = $r['cancelled'] ? 'stornována' : (isset($paid[$r['number']]) ? 'zaplacena ' . date('j. n. Y', strtotime($paid[$r['number']])) : ($r['due_date'] < date('Y-m-d') ? 'po splatnosti' : 'čeká')); ?>
<tr class="<?= $st === 'po splatnosti' ? 'rev' : '' ?>"><td><?= h($r['number']) ?></td><td><?= h(date('j. n. Y', strtotime($r['issue_date']))) ?></td><td><?= h(date('j. n. Y', strtotime($r['due_date']))) ?></td><td><?= h($r['cust_name']) ?></td>
<td class="n"><?= czk(cents($r['total'])) ?></td><td><?= h($st) ?><?= !empty($r['sent_at']) ? ' · odesláno ' . h(date('j. n.', strtotime($r['sent_at']))) : '' ?></td><td><a href="invoice.php?id=<?= $r['id'] ?>">upravit</a> · <a href="invoice_print.php?id=<?= $r['id'] ?>" target="_blank">tisk / PDF</a></td></tr>
<?php endforeach; ?></table>
<?php foot();
