<?php
// Kontrola zůstatku: počáteční stav + deník proti zůstatku z banky k danému dni.
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $err = ''; $acc = accounts(); $ids = array_map(fn($a) => (int)$a['id'], $acc);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $aid = (int)($_POST['acc'] ?? 0); $amt = parse_amount((string)($_POST['amount'] ?? '')); $d = (string)($_POST['date'] ?? '');
    if (isset($_POST['del'])) { $pdo->prepare('DELETE FROM balances WHERE id = ?')->execute([(int)$_POST['del']]); header('Location: zustatky.php'); exit; }
    if (isset($_POST['move']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= date('Y-m-d')) {
        $b = $pdo->prepare('SELECT account_id FROM balances WHERE id = ?'); $b->execute([(int)$_POST['move']]); $x = $b->fetchColumn();
        if ($x !== false) { $pdo->prepare('DELETE FROM balances WHERE account_id = ? AND bal_date = ? AND id <> ?')->execute([$x, $d, (int)$_POST['move']]); $pdo->prepare('UPDATE balances SET bal_date = ? WHERE id = ?')->execute([$d, (int)$_POST['move']]); }
        header('Location: zustatky.php'); exit;
    }
    if (!in_array($aid, $ids, true)) $err = 'Vyber účet.';
    elseif ($amt === null) $err = 'Částka nemá správný tvar, zadej např. 12 345,67.';
    elseif (isset($_POST['opening'])) { db_set('opening_' . $aid, $amt ? (string)$amt : ''); header('Location: zustatky.php'); exit; }
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || date('Y-m-d', (int)strtotime($d)) !== $d) $err = 'Neplatné datum.';
    elseif ($d > date('Y-m-d')) $err = 'Datum je v budoucnosti.';
    else {
        $pdo->prepare('DELETE FROM balances WHERE account_id = ? AND bal_date = ?')->execute([$aid, $d]);
        $pdo->prepare('INSERT INTO balances (account_id, bal_date, amount) VALUES (?, ?, ?)')->execute([$aid, $d, number_format($amt / 100, 2, '.', '')]);
        header('Location: zustatky.php'); exit;
    }
}

/** Den, ke kterému by zadaný zůstatek seděl, když k tomu dni od $to přibyly v deníku záznamy se součtem $diff. */
function date_match(int $aid, string $to, int $diff): string {
    $st = db()->prepare('SELECT entry_date, SUM(income) i, SUM(expense) x FROM entries WHERE account_id = ? AND entry_date > ? GROUP BY entry_date ORDER BY entry_date'); $st->execute([$aid, $to]); $s = 0; $m = '';
    foreach ($st->fetchAll() as $r) { $s += cents($r['i']) - cents($r['x']); if ($s === $diff && (strtotime($r['entry_date']) - strtotime($to)) > 7 * 86400) $m = (string)$r['entry_date']; }
    return $m;
}

/** Možné příčiny rozdílu ($diff = banka − deník, v haléřích) mezi poslední kontrolou, která seděla, a tímto dnem. */
function diff_hints(int $id, int $aid, string $from, string $to, int $diff, int $all): array {
    if ($m = date_match($aid, $to, $diff)) return ['Přesně tolik má deník až k <b>' . date('j. n. Y', strtotime($m)) . '</b>. Nespletl sis datum? <form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="move" value="' . $id . '"><input type="hidden" name="date" value="' . $m . '"><button class="lnk">Opravit datum</button></form>'];
    $st = db()->prepare('SELECT id, entry_date, descr, income, expense FROM entries WHERE account_id = ? AND entry_date > ? AND entry_date <= ? ORDER BY entry_date, id');
    $st->execute([$aid, $from, date('Y-m-d', strtotime($to . ' +7 days'))]); $o = []; $seen = [];
    foreach ($st->fetchAll() as $e) {
        $s = cents($e['income']) - cents($e['expense']); $in = $e['entry_date'] <= $to;
        $t = '<a href="entry.php?id=' . (int)$e['id'] . '">' . h(date('j. n. Y', strtotime($e['entry_date'])) . ' ' . $e['descr']) . '</a> (' . czk($s) . ' Kč)';
        if (!$in && $s === $diff) $o[] = 'Banka možná zaúčtovala dřív: ' . $t . '.';
        elseif ($in && $s === -$diff) $o[] = isset($seen[$s]) ? 'Možná je v deníku dvakrát: ' . $t . '.' : 'Možná je v deníku navíc, nebo ho banka zaúčtovala později: ' . $t . '.';
        elseif ($in && $s !== 0 && -2 * $s === $diff) $o[] = 'Možná je zapsaný jako příjem místo výdaje (nebo naopak): ' . $t . '.';
        if ($in) $seen[$s] = 1;
    }
    $o = array_slice($o, 0, 5);
    if (!$o && $all !== $diff) return diff_hints($id, $aid, '1000-01-01', $to, $all, $all);   // změna od minula nic neukázala, zkusit celý rozdíl
    $o[] = $diff > 0 ? 'Nebo v deníku chybí příjem ' . czk($diff) . ' Kč, případně víc plateb s tímto součtem.' : 'Nebo v deníku chybí výdaj ' . czk(-$diff) . ' Kč, případně víc plateb s tímto součtem.';
    return $o;
}

head('Kontrola zůstatku');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if (!$acc) { echo '<div class="msg err">Nejdřív přidej bankovní účet v <a href="pruvodce.php?krok=2">průvodci</a>.</div>'; foot(); exit; }
$sel = (int)($_POST['acc'] ?? 0); $opt = fn() => implode('', array_map(fn($a) => '<option value="' . (int)$a['id'] . '"' . ($sel === (int)$a['id'] ? ' selected' : '') . '>' . h($a['name']) . '</option>', $acc));
$last = date('Y-m-d');
?>
<p class="mu" style="max-width:760px">Opiš z bankovního výpisu konečný zůstatek a aplikace ho porovná s deníkem. Porovnává se zadaný zůstatek z banky k danému dni s deníkem k témuž dni – pozdější záznamy se do součtu nepočítají. Ideálně jednou měsíčně a vždycky před uzávěrkou roku. Zadávej účetní zůstatek, ne disponibilní, ten je snížený o blokace na kartě.</p>
<form method="post" class="row"><?= csrf_field() ?>
<div><label for="acc">Účet</label><select id="acc" name="acc"><?= $opt() ?></select></div>
<div><label for="date">Ke konci dne</label><input id="date" type="date" name="date" max="<?= date('Y-m-d') ?>" value="<?= h($err ? ($_POST['date'] ?? $last) : $last) ?>" required></div>
<div><label for="amount">Zůstatek podle banky (Kč)</label><input id="amount" name="amount" inputmode="decimal" placeholder="12 345,67" value="<?= h($err && !isset($_POST['opening']) ? ($_POST['amount'] ?? '') : '') ?>" required></div>
<div><button name="check" value="1">Zkontrolovat</button></div></form>
<?php
foreach ($acc as $a) {
    $chk = balance_checks((int)$a['id']); $op = opening((int)$a['id']);
    echo '<h3>' . h($a['name']) . '</h3>';
    if ($chk) {
        echo '<div style="overflow-x:auto"><table><tr><th>Ke dni</th><th class="n">Banka</th><th class="n">Deník</th><th class="n">Rozdíl</th><th>Výsledek</th><th></th></tr>'; $okTo = '1000-01-01'; $rows = '';
        foreach ($chk as $c) {
            $res = $c['diff'] === 0 ? '<b>sedí</b>' : '<b>nesedí</b>';
            if ($c['diff'] !== 0 && $c['new'] !== 0) $res .= '<ul style="margin:4px 0;padding-left:18px"><li>' . implode('</li><li>', diff_hints($c['id'], (int)$a['id'], $okTo, $c['date'], $c['new'], $c['diff'])) . '</li></ul>';
            elseif ($c['diff'] !== 0) $res .= ' – stejný rozdíl jako minule, nová chyba nepřibyla';
            $okTo = $c['date'];
            $rows = '<tr class="' . ($c['diff'] ? 'rev' : '') . '"><td>' . date('j. n. Y', strtotime($c['date'])) . '</td><td class="n">' . czk($c['bank']) . '</td><td class="n">' . czk($c['book']) . '</td><td class="n">' . ($c['diff'] ? czk($c['diff']) : '0,00') . '</td><td>' . $res . '</td><td><form method="post">' . csrf_field() . '<button class="lnk" name="del" value="' . $c['id'] . '" onclick="return confirm(\'Smazat kontrolu?\')">smazat</button></form></td></tr>' . $rows;
        }
        echo $rows . '</table></div>';
        if ($op === 0 && $chk[0]['diff'] !== 0 && date_match((int)$a['id'], $chk[0]['date'], $chk[0]['diff']) === '') echo '<div class="msg err">Nesedí už první kontrola. Pokud na účtu byly peníze dřív, než jsi začal vést deník, vyplň níže počáteční stav.</div>';
    } else echo '<p class="mu">Zatím bez kontroly.</p>';
    echo '<form method="post" class="row">' . csrf_field() . '<input type="hidden" name="acc" value="' . (int)$a['id'] . '"><div><label for="op' . (int)$a['id'] . '">Počáteční stav (před prvním záznamem v deníku)</label><input id="op' . (int)$a['id'] . '" name="amount" inputmode="decimal" value="' . h(czk($op)) . '"></div><div><button name="opening" value="1">Uložit</button></div></form>';
}
foot();
