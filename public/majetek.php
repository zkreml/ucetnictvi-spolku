<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0); $err = '';
$a = ['name' => '', 'kind' => 'hmotny', 'acquired' => date('Y-m-d'), 'value' => '', 'disposed' => '', 'entry_id' => null, 'note' => ''];
if ($id) { $s = $pdo->prepare('SELECT * FROM assets WHERE id = ?'); $s->execute([$id]); $a = $s->fetch() ?: exit('Majetek neexistuje.'); }
// předvyplnění z výdaje v deníku s druhem „majetek" (jen nabídka, nic se nepřevádí samo)
if (!$id && ($fe = (int)($_GET['from_entry'] ?? 0))) {
    $s = $pdo->prepare("SELECT * FROM entries WHERE id = ? AND kind = 'majetek'"); $s->execute([$fe]); $en = $s->fetch();
    if ($en) $a = array_merge($a, ['name' => $en['descr'], 'value' => $en['expense'], 'acquired' => $en['entry_date'], 'entry_id' => (int)$en['id']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['del']) && $id) { $pdo->prepare('DELETE FROM assets WHERE id = ?')->execute([$id]); header('Location: majetek.php'); exit; }
    $name = trim($_POST['name'] ?? ''); $kind = $_POST['kind'] ?? ''; $acq = $_POST['acquired'] ?? '';
    $dis = trim($_POST['disposed'] ?? ''); $amt = cents($_POST['value'] ?? ''); $note = trim($_POST['note'] ?? '');
    $eid = (int)($_POST['entry_id'] ?? 0) ?: null;
    if ($name === '' || !isset(ASSET_KINDS[$kind])) $err = 'Vyplň název a druh.';
    elseif (!valid_date($acq)) $err = 'Neplatné datum pořízení.';
    elseif ($dis !== '' && !valid_date($dis)) $err = 'Neplatné datum vyřazení.';
    elseif ($dis !== '' && $dis < $acq) $err = 'Vyřazení nemůže být dřív než pořízení.';
    elseif ($amt <= 0) $err = 'Hodnota musí být kladná.';
    elseif (mb_strlen($name) > 160 || mb_strlen($note) > 255) $err = 'Název nebo poznámka je moc dlouhá.';
    else {
        // vazba na řádek deníku jen když takový výdaj s druhem majetek opravdu existuje
        if ($eid) { $c = $pdo->prepare("SELECT COUNT(*) FROM entries WHERE id = ? AND kind = 'majetek'"); $c->execute([$eid]); if (!$c->fetchColumn()) $eid = null; }
        $disVal = $dis !== '' ? $dis : null;
        try {
            if ($id) $pdo->prepare('UPDATE assets SET name=?, kind=?, acquired=?, value=?, disposed=?, entry_id=?, note=? WHERE id=?')->execute([$name, $kind, $acq, $amt / 100, $disVal, $eid, $note, $id]);
            else { $pdo->prepare('INSERT INTO assets (name, kind, acquired, value, disposed, entry_id, note) VALUES (?,?,?,?,?,?,?)')->execute([$name, $kind, $acq, $amt / 100, $disVal, $eid, $note]); $id = (int)$pdo->lastInsertId(); }
            header('Location: majetek.php'); exit;
        } catch (PDOException $e) { $err = $e->getCode() === '23000' ? 'Tenhle řádek deníku je už zapsaný u jiného majetku.' : 'Majetek se nepodařilo uložit.'; }
    }
    $a = array_merge($a, $_POST);
}

head('Majetek');
?>
<p class="mu">Evidence majetku spolku. Z ní se počítá část A Ročního přehledu. <a href="prehled.php">Zpět na roční přehled</a></p>
<p class="mu">Koupený majetek se nejdřív zapíše jako běžný výdaj do deníku s druhem „Dlouhodobý majetek" – a teprve odtud se (tlačítkem „zapsat jako majetek" dole) převezme sem, aby seděla návaznost na deník. Ručně se tu zakládá jen přijatý dar nebo majetek pořízený ještě před tím, než se v této aplikaci vedl deník.</p>
<?php if ($err) echo '<div class="msg err">' . h($err) . '</div>'; ?>

<h3><?= $id ? 'Upravit majetek' : 'Nový majetek' ?></h3>
<?php
$avail = $pdo->prepare("SELECT e.*, acc.name AS accname FROM entries e JOIN accounts acc ON acc.id = e.account_id
    WHERE e.kind = 'majetek' AND e.id NOT IN (SELECT entry_id FROM assets WHERE entry_id IS NOT NULL AND id != ?) ORDER BY e.entry_date DESC, e.id DESC");
$avail->execute([$id]);
$availRows = $avail->fetchAll();
?>
<form method="post" style="max-width:820px"><?= csrf_field() ?>
<label>Název</label><input name="name" value="<?= h($a['name']) ?>" style="width:100%" required>
<div class="row"><div><label>Druh</label><select name="kind"><?php foreach (ASSET_KINDS as $kk => $t) echo '<option value="' . $kk . '"' . ($a['kind'] === $kk ? ' selected' : '') . '>' . h($t[0]) . '</option>'; ?></select></div>
<div><label>Datum pořízení</label><input type="date" name="acquired" value="<?= h($a['acquired']) ?>"></div>
<div><label>Hodnota (Kč)</label><input name="value" value="<?= $a['value'] !== '' ? h(number_format(cents($a['value']) / 100, 2, ',', '')) : '' ?>" size="12"></div>
<div><label>Datum vyřazení (nepovinné)</label><input type="date" name="disposed" value="<?= h($a['disposed'] ?? '') ?>"></div></div>
<label>Poznámka</label><input name="note" value="<?= h($a['note']) ?>" style="width:100%">
<label>Vazba na výdaj v deníku</label>
<select name="entry_id" style="width:100%">
<option value="0">— bez vazby (dar nebo majetek pořízený před vedením deníku) —</option>
<?php foreach ($availRows as $r) echo '<option value="' . (int)$r['id'] . '"' . ((int)($a['entry_id'] ?? 0) === (int)$r['id'] ? ' selected' : '') . '>'
    . h(date('j. n. Y', strtotime($r['entry_date']))) . ' – ' . h($r['descr']) . ' – ' . czk(cents($r['expense'])) . ' (' . h($r['accname']) . ')</option>'; ?>
</select>
<p><button>Uložit</button> <a class="btn" style="background:var(--mu)" href="majetek.php">Nový</a>
<?php if ($id) echo ' <button name="del" value="1" style="background:#b33" onclick="return confirm(\'Smazat majetek?\')">Smazat</button>'; ?></p></form>

<?php
$rows = $pdo->query('SELECT * FROM assets ORDER BY acquired DESC, id DESC')->fetchAll();
echo '<h3>Evidovaný majetek</h3>';
if (!$rows) echo '<p class="mu">Zatím nic.</p>';
else {
    echo '<table><tr><th>Název</th><th>Druh</th><th>Pořízení</th><th class="n">Hodnota</th><th>Vyřazení</th><th>Poznámka</th><th></th></tr>';
    foreach ($rows as $r) {
        echo '<tr' . ($r['disposed'] ? ' class="mu"' : '') . '><td>' . h($r['name']) . '</td><td>' . h(ASSET_KINDS[$r['kind']][0] ?? $r['kind']) . '</td>'
            . '<td>' . h(date('j. n. Y', strtotime($r['acquired']))) . '</td><td class="n">' . czk(cents($r['value'])) . '</td>'
            . '<td>' . ($r['disposed'] ? h(date('j. n. Y', strtotime($r['disposed']))) : '') . '</td><td>' . h($r['note']) . '</td>'
            . '<td><a href="majetek.php?id=' . (int)$r['id'] . '">upravit</a>' . (!$r['entry_id'] ? ' <span class="mu" title="Není provázaný s výdajem v deníku">(není v deníku)</span>' : '') . '</td></tr>';
    }
    echo '</table>';
}

// nabídka: výdaje z deníku s druhem majetek, které ještě nejsou zapsané (podle vazby entry_id)
$off = $pdo->query("SELECT e.*, acc.name AS accname FROM entries e JOIN accounts acc ON acc.id = e.account_id
    WHERE e.kind = 'majetek' AND e.id NOT IN (SELECT entry_id FROM assets WHERE entry_id IS NOT NULL) ORDER BY e.entry_date DESC, e.id DESC")->fetchAll();
if ($off) {
    echo '<h3>Výdaje z deníku k zapsání do majetku</h3>';
    echo '<p class="mu">Výdaje s druhem „Dlouhodobý majetek", které zatím nejsou v evidenci. Nic se nepřevádí samo – klikni na „zapsat" a formulář se předvyplní.</p>';
    echo '<table><tr><th>Datum</th><th>Popis</th><th>Účet</th><th class="n">Částka</th><th></th></tr>';
    foreach ($off as $e) echo '<tr><td>' . h(date('j. n. Y', strtotime($e['entry_date']))) . '</td><td>' . h($e['descr']) . '</td><td>' . h($e['accname']) . '</td>'
        . '<td class="n">' . czk(cents($e['expense'])) . '</td><td><a class="btn" href="majetek.php?from_entry=' . (int)$e['id'] . '">zapsat jako majetek</a></td></tr>';
    echo '</table>';
}
foot();
