<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db();
$k = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['k'] ?? '') ? $_GET['k'] : date('Y-m-d');
$f = ($_GET['f'] ?? 'open') === 'all' ? 'all' : 'open';
$book = claims_book($k);
$show = fn(array $r) => $f === 'all' || (!$r['cancelled'] && $r['remaining'] > 0);
$kindLabel = fn(array $r) => $r['source'] === 'invoice' ? 'Vydaná faktura' : CLAIM_KINDS[$r['kind']][0];
$editUrl = fn(array $r) => $r['source'] === 'invoice' ? 'invoice.php?id=' . $r['id'] : 'claim.php?id=' . $r['id'];

head('Kniha pohledávek a závazků');
rec_banner();
if (($_GET['link_err'] ?? '') === 'gone') echo '<div class="msg err">Úhradu jsem do deníku uložil, ale položka, ke které měla patřit, mezitím <b>zmizela</b> (byla smazaná), takže se nespárovala.</div>';
?>
<p class="mu"><b>Závazek</b> = dlužíme my (komu máme zaplatit). <b>Pohledávka</b> = někdo dluží nám (kdo má zaplatit nám).</p>
<p><a class="btn" href="claim.php">+ Nová položka</a></p>
<form method="get" class="noprint row">
<div><label>Stav k datu</label><input type="date" name="k" value="<?= h($k) ?>"></div>
<div><label>Zobrazit</label><select name="f"><option value="open" <?= $f === 'open' ? 'selected' : '' ?>>jen otevřené</option><option value="all" <?= $f === 'all' ? 'selected' : '' ?>>vše</option></select></div>
<div><button>Zobrazit</button></div>
<div><a class="btn" href="#" onclick="print();return false">Tisk</a></div>
<div><a class="btn" href="claims_export.php?k=<?= h($k) ?>&f=<?= h($f) ?>">CSV</a></div>
</form>
<p class="mu">Stav vždy k zadanému dni: počítají se jen položky vzniklé do tohoto data a úhrady zapsané v deníku s datem do tohoto data včetně. Pozdější platba stav k dřívějšímu datu nezmění.</p>
<?php
function claims_table(string $title, array $rows, callable $show, callable $kindLabel, callable $editUrl, string $toDate): void {
    $rows = array_values(array_filter($rows, $show));
    echo '<h3>' . h($title) . '</h3>';
    if (!$rows) { echo '<p class="mu">Nic k zobrazení.</p>'; return; }
    echo '<table><tr><th>Vznik</th><th>Splatnost</th><th>Číslo</th><th>Protistrana</th><th>Druh</th><th class="n">Částka</th><th class="n">Uhrazeno</th><th class="n">Zbývá</th><th>Stav</th><th></th></tr>';
    $sumAmount = 0; $sumRemaining = 0;
    foreach ($rows as $r) {
        $st = claim_status($r, $toDate); $sumAmount += $r['amount']; $sumRemaining += max(0, $r['remaining']);
        echo '<tr class="' . ($st === 'po splatnosti' ? 'rev' : '') . '"><td>' . h(date('j. n. Y', strtotime($r['issue_date']))) . '</td><td>' . h(date('j. n. Y', strtotime($r['due_date']))) . '</td>'
            . '<td>' . h($r['number']) . '</td><td>' . h($r['counterparty']) . '</td><td>' . h($kindLabel($r)) . '</td>'
            . '<td class="n">' . czk($r['amount']) . '</td><td class="n">' . czk($r['paid']) . '</td><td class="n">' . czk(max(0, $r['remaining'])) . '</td>'
            . '<td>' . h($st) . '</td><td><a href="' . $editUrl($r) . '">upravit</a></td></tr>';
    }
    echo '<tr class="tot"><td colspan="5">Celkem</td><td class="n">' . czk($sumAmount) . '</td><td></td><td class="n">' . czk($sumRemaining) . '</td><td colspan="2"></td></tr></table>';
}
claims_table('Pohledávky', $book['pohledavky'], $show, $kindLabel, $editUrl, $k);
claims_table('Závazky', $book['zavazky'], $show, $kindLabel, $editUrl, $k);
foot();
