<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $year = (int)($_GET['year'] ?? date('Y'));
$st = $pdo->prepare("SELECT * FROM entries WHERE entry_date BETWEEN ? AND ? AND kind <> 'pruchozi'"); $st->execute(["$year-01-01", "$year-12-31"]);
$B = []; // [kind][col]
foreach (KINDS as $k => $t) if ($t[1] !== 'X') $B[$k] = ['hd' => 0, 'hn' => 0, 'vd' => 0, 'vn' => 0];
$unrev = 0;
foreach ($st as $r) {
    if (!$r['reviewed']) $unrev++;
    $inc = cents($r['income']); $exp = cents($r['expense']); $a = $inc ?: $exp; $tax = (int)$r['taxable']; $k = $r['kind'];
    if (!isset($B[$k])) continue;
    $col = fn($act, $tx) => ($act === 'vedlejsi' ? 'v' : 'h') . ($tx ? 'd' : 'n');
    if ($exp && $r['activity'] === 'hlavni' && (float)$r['vedl_pct'] > 0) {
        $v = (int)round($a * (float)$r['vedl_pct'] / 100);
        $B[$k]['vd'] += $v; $B[$k][$col('hlavni', $tax)] += $a - $v;
    } else $B[$k][$col($r['activity'], $tax)] += $a;
}
$sum = function (string $type) use ($B) { $s = ['hd' => 0, 'hn' => 0, 'vd' => 0, 'vn' => 0]; foreach ($B as $k => $c) if (KINDS[$k][1] === $type) foreach ($c as $x => $v) $s[$x] += $v; return $s; };
$P = $sum('P'); $V = $sum('V');
$tot = fn($c) => array_sum($c);
$cell = fn($v) => '<td class="n">' . ($v ? czk($v) : '–') . '</td>';
function table(string $type, array $B, array $S, callable $cell, callable $tot, string $title): void {
    echo '<h3>' . h($title) . '</h3><table><tr><th rowspan="2">Druh</th><th colspan="2">Hlavní činnost</th><th colspan="2">Hospodářská činnost</th><th rowspan="2" class="n">Celkem</th></tr><tr><th class="n">daňová</th><th class="n">nedaňová</th><th class="n">daňová</th><th class="n">nedaňová</th></tr>';
    foreach (KINDS as $k => $t) { if ($t[1] !== $type) continue; $c = $B[$k];
        echo '<tr><td>' . h($t[0]) . '</td>' . $cell($c['hd']) . $cell($c['hn']) . $cell($c['vd']) . $cell($c['vn']) . '<td class="n">' . ($tot($c) ? czk($tot($c)) : '–') . '</td></tr>'; }
    echo '<tr class="tot"><td>Celkem</td>' . $cell($S['hd']) . $cell($S['hn']) . $cell($S['vd']) . $cell($S['vn']) . '<td class="n">' . czk($tot($S)) . '</td></tr></table>';
}
head('Přehled o příjmech a výdajích ' . $year);
?>
<form method="get" class="noprint row"><div><label>Rok</label><input name="year" value="<?= $year ?>" size="5"></div><div><button>Zobrazit</button></div> <div><a class="btn" href="#" onclick="print();return false">Tisk</a></div></form>
<p><?= h(setting('org')) ?> · období <?= $year ?>-01-01 až <?= $year ?>-12-31. Průběžné položky (přesuny mezi účty) nejsou zahrnuty.</p>
<?php if ($unrev) echo '<div class="msg err noprint">Pozor: ' . $unrev . ' záznamů v tomto období není ověřeno.</div>';
table('P', $B, $P, $cell, $tot, 'Příjmy'); table('V', $B, $V, $cell, $tot, 'Výdaje'); ?>
<h3>Rozdíl</h3><table><tr><th></th><th class="n">Hlavní</th><th class="n">Hospodářská</th><th class="n">Celkem</th></tr>
<tr class="tot"><td>Příjmy − výdaje</td><td class="n"><?= czk($P['hd'] + $P['hn'] - $V['hd'] - $V['hn']) ?></td><td class="n"><?= czk($P['vd'] + $P['vn'] - $V['vd'] - $V['vn']) ?></td><td class="n"><?= czk($tot($P) - $tot($V)) ?></td></tr>
<tr><td>Základ daně z hospodářské činnosti (daňové příjmy − daňové výdaje)</td><td></td><td class="n"><?= czk($P['vd'] - $V['vd']) ?></td><td></td></tr></table>
<p class="mu">Pomocný přehled. Před podáním ho ověř s účetní.</p>
<?php foot();
