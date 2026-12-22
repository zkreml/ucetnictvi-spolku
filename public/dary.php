<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel'])) { csrf_check(); $pdo->prepare('UPDATE donations SET cancelled = 1 - cancelled WHERE id = ?')->execute([(int)$_POST['cancel']]); header('Location: dary.php'); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['del'])) { csrf_check(); $pdo->prepare('DELETE FROM donations WHERE id = ?')->execute([(int)$_POST['del']]); header('Location: dary.php'); exit; }
// už potvrzené dary (platná potvrzení)
$used = [];
foreach ($pdo->query('SELECT items, entry_id FROM donations WHERE cancelled = 0') as $r) {
    if ($r['entry_id']) $used[(int)$r['entry_id']] = true;
    foreach (json_decode((string)$r['items'], true) ?: [] as $it) $used[(int)$it['id']] = true;
}
$q = trim($_GET['q'] ?? $_POST['q'] ?? ''); $year = (int)($_GET['year'] ?? $_POST['year'] ?? date('Y'));
$found = [];
if ($q !== '') {
    $st = $pdo->prepare("SELECT id, entry_date, income, descr FROM entries WHERE kind = 'dar' AND income > 0 AND entry_date >= ? AND entry_date <= ? AND descr LIKE ? ORDER BY entry_date");
    $st->execute(["$year-01-01", "$year-12-31", '%' . $q . '%']);
    foreach ($st->fetchAll() as $r) if (!isset($used[(int)$r['id']])) $found[] = $r;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['issue'])) {
    csrf_check();
    $ids = array_map('intval', $_POST['ids'] ?? []); $items = []; $tot = 0; $last = '';
    foreach ($found as $r) if (in_array((int)$r['id'], $ids, true)) { $items[] = ['id' => (int)$r['id'], 'date' => $r['entry_date'], 'amount' => (float)$r['income']]; $tot += cents($r['income']); $last = max($last, $r['entry_date']); }
    if (!$items || trim($_POST['donor_name'] ?? '') === '') $err = 'Vyber aspoň jeden dar a vyplň jméno dárce.';
    else {
        $y = (string)$year; $mx = 0;
        $n = $pdo->prepare('SELECT number FROM donations WHERE number LIKE ?'); $n->execute([date('Y') . '/%']);
        foreach ($n->fetchAll(PDO::FETCH_COLUMN) as $x) $mx = max($mx, (int)substr($x, 5));
        $num = date('Y') . '/' . str_pad((string)($mx + 1), 3, '0', STR_PAD_LEFT);
        $pdo->prepare('INSERT INTO donations (number, issue_date, received_date, amount, donor_name, donor_addr, donor_ico, purpose, items) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$num, date('Y-m-d'), $last, $tot / 100, trim($_POST['donor_name']), trim($_POST['donor_addr'] ?? ''), trim($_POST['donor_ico'] ?? ''), trim($_POST['purpose'] ?? '') ?: 'provoz komunitních služeb spolku', json_encode($items)]);
        header('Location: dar_pdf.php?id=' . (int)$pdo->lastInsertId()); exit;
    }
}
$rows = $pdo->query('SELECT * FROM donations ORDER BY number DESC')->fetchAll();
head('Potvrzení o přijetí daru'); sub_nav();
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
echo '<p class="mu">Potvrzení vystavuj jen na žádost dárce. Jedno potvrzení = všechny dary jednoho dárce za rok (součet). Potvrzení není daňový doklad, dar je bez protiplnění. Jména dárců jsou jen v databázi, nikdy je nedávej do gitu.</p>';
?>
<form method="get"><div class="row"><div><label>Dárce (hledá se v popisu v deníku)</label><input name="q" value="<?= h($q) ?>" placeholder="např. Novák"></div>
<div><label>Rok</label><input name="year" value="<?= (int)$year ?>" size="5"></div><div><button class="btn">Najít dary</button></div></div></form>
<?php if ($q !== ''): ?>
<?php if (!$found): echo '<p class="mu">Nic nenalezeno (nebo už je vše potvrzené).</p>'; else: ?>
<form method="post"><?= csrf_field() ?><input type="hidden" name="q" value="<?= h($q) ?>"><input type="hidden" name="year" value="<?= (int)$year ?>"><input type="hidden" name="issue" value="1">
<table><tr><th></th><th>Datum</th><th>Popis</th><th class="n">Částka</th></tr>
<?php foreach ($found as $r): ?><tr><td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" data-a="<?= h(cents($r['income'])) ?>" checked></td><td><?= h(date('j. n. Y', strtotime($r['entry_date']))) ?></td><td><?= h($r['descr']) ?></td><td class="n"><?= czk(cents($r['income'])) ?></td></tr><?php endforeach; ?></table>
<p><b>Celkem: <span id="sum"></span> Kč</b></p>
<div class="row"><div><label>Dárce (jméno / název)</label><input name="donor_name" value="<?= h($_POST['donor_name'] ?? $q) ?>" required></div>
<div><label>Adresa / sídlo</label><input name="donor_addr" value="<?= h($_POST['donor_addr'] ?? '') ?>"></div>
<div><label>IČO (právnická osoba)</label><input name="donor_ico" value="<?= h($_POST['donor_ico'] ?? '') ?>"></div></div>
<div><label>Účel daru</label><input name="purpose" value="<?= h($_POST['purpose'] ?? 'provoz komunitních služeb spolku') ?>"></div>
<p><button class="btn">Vystavit potvrzení (PDF)</button></p></form>
<script>const bx=[...document.querySelectorAll('input[name="ids[]"]')];function u(){let t=0;bx.forEach(b=>{if(b.checked)t+=+b.dataset.a});document.getElementById('sum').textContent=(t/100).toLocaleString('cs-CZ',{minimumFractionDigits:2})}bx.forEach(b=>b.onchange=u);u();</script>
<?php endif; endif; ?>
<h3>Vystavená potvrzení</h3>
<table><tr><th>Číslo</th><th>Vystaveno</th><th>Dárce</th><th class="n">Částka</th><th>Stav</th><th></th></tr>
<?php foreach ($rows as $r): ?>
<tr><td><?= h($r['number']) ?></td><td><?= h(date('j. n. Y', strtotime($r['issue_date']))) ?></td><td><?= h($r['donor_name']) ?></td><td class="n"><?= czk(cents($r['amount'])) ?></td><td><?= $r['cancelled'] ? 'stornováno' : 'platné' ?></td>
<td><a href="dar_pdf.php?id=<?= (int)$r['id'] ?>">PDF</a> <form method="post" style="display:inline"><?= csrf_field() ?><button name="cancel" value="<?= (int)$r['id'] ?>" class="lnk"><?= $r['cancelled'] ? 'obnovit' : 'stornovat' ?></button></form> <form method="post" style="display:inline" onsubmit="return confirm('Smazat potvrzení <?= h($r['number']) ?> nadobro? Číslo se uvolní a dary půjde potvrdit znovu.')"><?= csrf_field() ?><button name="del" value="<?= (int)$r['id'] ?>" class="lnk">smazat</button></form></td></tr>
<?php endforeach; ?></table>
<?php foot();
