<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_all'])) {
    csrf_check();
    $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))));
    if ($ids) $pdo->exec('UPDATE entries SET reviewed = 1 WHERE id IN (' . implode(',', $ids) . ')');
    header('Location: index.php' . (($_POST['back'] ?? '') !== '' ? '?' . $_POST['back'] : '')); exit;
}
$f = ['from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'acc' => (int)($_GET['acc'] ?? 0), 'act' => $_GET['act'] ?? '', 'rev' => !empty($_GET['rev']), 'noatt' => !empty($_GET['noatt']), 'q' => trim($_GET['q'] ?? '')];
$w = ['1=1']; $a = [];
if ($f['from']) { $w[] = 'e.entry_date >= ?'; $a[] = $f['from']; }
if ($f['to'])   { $w[] = 'e.entry_date <= ?'; $a[] = $f['to']; }
if ($f['acc'])  { $w[] = 'e.account_id = ?'; $a[] = $f['acc']; }
if ($f['act'])  { $w[] = 'e.activity = ?'; $a[] = $f['act']; }
if ($f['rev'])  { $w[] = 'e.reviewed = 0'; }
if ($f['noatt']) { $w[] = "e.expense > 0 AND e.kind <> 'pruchozi' AND NOT EXISTS (SELECT 1 FROM attachments t2 WHERE t2.entry_id = e.id)"; }
if ($f['q'] !== '') { $w[] = '(e.descr LIKE ? OR e.doc LIKE ?)'; $a[] = "%{$f['q']}%"; $a[] = "%{$f['q']}%"; }
$st = $pdo->prepare('SELECT e.*, a.name AS acc, (SELECT COUNT(*) FROM attachments t WHERE t.entry_id = e.id) AS att, (SELECT MIN(i.id) FROM invoices i WHERE i.number = e.doc AND i.cancelled = 0) AS inv_id FROM entries e JOIN accounts a ON a.id = e.account_id WHERE ' . implode(' AND ', $w) . ' ORDER BY e.entry_date, e.id');
$st->execute($a); $rows = $st->fetchAll();
$inc = $exp = 0; foreach ($rows as $r) { $inc += cents($r['income']); $exp += cents($r['expense']); }
$unrev = (int)$pdo->query('SELECT COUNT(*) FROM entries WHERE reviewed = 0')->fetchColumn();
head('Peněžní deník'); rec_banner();
if (!accounts()) echo '<div class="msg err">Nejdřív vyplň údaje spolku a přidej bankovní účet v <a href="pruvodce.php">průvodci nastavením</a>.</div>';
// zůstatky účtů
echo '<p>';
foreach ($pdo->query('SELECT a.id, a.name, a.number, COALESCE(SUM(e.income),0) i, COALESCE(SUM(e.expense),0) x FROM accounts a LEFT JOIN entries e ON e.account_id = a.id GROUP BY a.id, a.name, a.number ORDER BY a.id') as $r)
    echo '<b>' . h($r['name']) . '</b> ' . h($r['number']) . ': ' . czk(opening((int)$r['id']) + cents($r['i']) - cents($r['x'])) . ' Kč &nbsp; ';
echo '<a class="noprint" href="zustatky.php">zkontrolovat s bankou</a></p>';
foreach (accounts() as $x) if (($c = balance_checks((int)$x['id'])) && ($c = end($c))['diff'] !== 0)
    echo '<div class="msg err">' . h($x['name']) . ': deník k ' . date('j. n. Y', strtotime($c['date'])) . ' nesedí s bankou o ' . czk($c['diff']) . ' Kč. <a href="zustatky.php">Zobrazit</a></div>';
$noatt = (int)$pdo->query("SELECT COUNT(*) FROM entries e WHERE e.expense > 0 AND e.kind <> 'pruchozi' AND NOT EXISTS (SELECT 1 FROM attachments t WHERE t.entry_id = e.id)")->fetchColumn();
if ($noatt) echo '<div class="msg err">Výdaje bez přiloženého dokladu: ' . $noatt . '. <a href="?noatt=1">Zobrazit</a></div>';
if ($unrev) echo '<div class="msg err">K ověření: ' . $unrev . ' záznamů (žlutě). <a href="?rev=1">Zobrazit</a></div>';
?>
<?php $y0 = (int)substr((string)$pdo->query('SELECT MIN(entry_date) FROM entries')->fetchColumn() ?: date('Y'), 0, 4); echo '<p class="noprint">Rok: '; for ($y = date('Y'); $y >= $y0; $y--) echo '<a href="?from=' . $y . '-01-01&to=' . $y . '-12-31">' . $y . '</a> · '; echo '<a href="index.php">vše</a></p>'; ?>
<form class="row noprint" method="get">
<div><label>Od</label><input type="date" name="from" value="<?= h($f['from']) ?>"></div>
<div><label>Do</label><input type="date" name="to" value="<?= h($f['to']) ?>"></div>
<div><label>Účet</label><select name="acc"><option value="0">všechny</option><?php foreach (accounts() as $x) echo '<option value="' . $x['id'] . '"' . ($f['acc'] == $x['id'] ? ' selected' : '') . '>' . h($x['name']) . '</option>'; ?></select></div>
<div><label>Činnost</label><select name="act"><option value="">obě</option><?php foreach (ACTIVITY as $k => $t) echo '<option value="' . $k . '"' . ($f['act'] === $k ? ' selected' : '') . '>' . h($t) . '</option>'; ?></select></div>
<div><label>Hledat</label><input name="q" value="<?= h($f['q']) ?>"></div>
<div><label><input type="checkbox" name="rev" value="1" <?= $f['rev'] ? 'checked' : '' ?>> jen k ověření</label></div>
<div><label><input type="checkbox" name="noatt" value="1" <?= $f['noatt'] ? 'checked' : '' ?>> výdaje bez dokladu</label></div>
<div><button>Filtrovat</button></div></form>
<table><tr><th>Datum</th><th>Doklad</th><th>Popis</th><th>Účet</th><th class="n">Příjem</th><th class="n">Výdaj</th><th>Činnost</th><th>Druh</th><th></th></tr>
<?php foreach ($rows as $r): ?>
<tr class="<?= $r['reviewed'] ? '' : 'rev' ?>"><td><?= h(date('j. n. Y', strtotime($r['entry_date']))) ?></td><td><?= h($r['doc']) ?><?= $r['att'] ? ' 📎' : '' ?><?= $r['inv_id'] ? ' <a href="invoice.php?id=' . (int)$r['inv_id'] . '" title="Faktura z appky (v ZIPu podkladů je automaticky)">🧾</a>' : '' ?></td><td><?= h($r['descr']) ?></td><td><?= h($r['acc']) ?></td>
<td class="n"><?= cents($r['income']) ? czk(cents($r['income'])) : '' ?></td><td class="n"><?= cents($r['expense']) ? czk(cents($r['expense'])) : '' ?></td>
<td><?= h(ACTIVITY[$r['activity']] ?? $r['activity']) ?><?= $r['taxable'] ? ' · daňový' : '' ?><?= (float)$r['vedl_pct'] ? ' · ' . (float)$r['vedl_pct'] . '% vedl.' : '' ?></td>
<td><?= h(KINDS[$r['kind']][0] ?? $r['kind']) ?></td><td><a href="entry.php?id=<?= $r['id'] ?>&back=<?= urlencode($_SERVER['QUERY_STRING'] ?? '') ?>">upravit</a></td></tr>
<?php endforeach; ?>
<tr class="tot"><td colspan="4">CELKEM (<?= count($rows) ?> záznamů)</td><td class="n"><?= czk($inc) ?></td><td class="n"><?= czk($exp) ?></td><td colspan="3">rozdíl: <?= czk($inc - $exp) ?> Kč</td></tr></table>
<?php
$un = array_column(array_filter($rows, fn($r) => !$r['reviewed']), 'id');
if ($un): ?>
<form method="post" class="noprint" style="margin-top:12px" onsubmit="return confirm('Označit <?= count($un) ?> zobrazených záznamů jako ověřené?')"><?= csrf_field() ?>
<input type="hidden" name="ids" value="<?= h(implode(',', $un)) ?>"><input type="hidden" name="back" value="<?= h($_SERVER['QUERY_STRING'] ?? '') ?>">
<button name="verify_all" value="1">Označit zobrazené jako ověřené (<?= count($un) ?>)</button></form>
<?php endif; foot();
