<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $eid = (int)($_POST['id'] ?? 0);
    if (!empty($_POST['issue']) && $eid) {
        $nid = issue_recurring($pdo, $eid);
        header('Location: invoice.php?id=' . $nid); exit;
    }
    if (!empty($_POST['del']) && $eid) { $pdo->prepare('DELETE FROM recurring_items WHERE recurring_id = ?')->execute([$eid]); $pdo->prepare('DELETE FROM recurring WHERE id = ?')->execute([$eid]); header('Location: recurring.php'); exit; }
    $rows = [];
    foreach (($_POST['descr'] ?? []) as $i => $ds) if (trim($ds) !== '') $rows[] = [trim($ds), (float)str_replace(',', '.', $_POST['qty'][$i] ?? '1') ?: 1, trim($_POST['unit'][$i] ?? ''), cents($_POST['unit_price'][$i] ?? 0) / 100];
    if ((int)($_POST['contact_id'] ?? 0) && $rows && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['next_date'] ?? '')) {
        $v = [(int)$_POST['contact_id'], max(1, (int)$_POST['every_months']), $_POST['next_date'], empty($_POST['active']) ? 0 : 1, trim($_POST['note'] ?? ''), empty($_POST['auto_send']) ? 0 : 1, preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['until'] ?? '') ? $_POST['until'] : null];
        if ($eid) { $pdo->prepare('UPDATE recurring SET contact_id=?, every_months=?, next_date=?, active=?, note=?, auto_send=?, `until`=? WHERE id=?')->execute([...$v, $eid]); $pdo->prepare('DELETE FROM recurring_items WHERE recurring_id = ?')->execute([$eid]); }
        else { $pdo->prepare('INSERT INTO recurring (contact_id, every_months, next_date, active, note, auto_send, `until`) VALUES (?,?,?,?,?,?,?)')->execute($v); $eid = (int)$pdo->lastInsertId(); }
        foreach ($rows as $x) $pdo->prepare('INSERT INTO recurring_items (recurring_id, descr, qty, unit, unit_price) VALUES (?,?,?,?,?)')->execute([$eid, ...$x]);
    }
    header('Location: recurring.php'); exit;
}
$r = ['id' => 0, 'contact_id' => 0, 'every_months' => 1, 'next_date' => date('Y-m-01', strtotime('+1 month')), 'active' => 1, 'note' => '', 'auto_send' => 0, 'until' => ''];
$items = [['descr' => '', 'qty' => 1, 'unit' => '', 'unit_price' => '']];
if ($id) { $s = $pdo->prepare('SELECT * FROM recurring WHERE id = ?'); $s->execute([$id]); $r = $s->fetch() ?: $r;
    $s = $pdo->prepare('SELECT * FROM recurring_items WHERE recurring_id = ? ORDER BY id'); $s->execute([$id]); $items = $s->fetchAll() ?: $items; }
head('Pravidelné faktury'); rec_banner(); sub_nav();
$list = $pdo->query('SELECT r.*, c.name, (SELECT COALESCE(SUM(qty*unit_price),0) FROM recurring_items t WHERE t.recurring_id = r.id) AS total FROM recurring r JOIN contacts c ON c.id = r.contact_id ORDER BY r.next_date')->fetchAll();
?>
<table><tr><th>Odběratel</th><th>Interval</th><th>Další vystavení</th><th class="n">Částka</th><th>Stav</th><th></th></tr>
<?php foreach ($list as $x): $due = $x['active'] && $x['next_date'] <= date('Y-m-d'); ?>
<tr class="<?= $due ? 'rev' : '' ?>"><td><?= h($x['name']) ?></td><td>po <?= (int)$x['every_months'] ?> měs.</td><td><?= h(date('j. n. Y', strtotime($x['next_date']))) ?></td><td class="n"><?= czk(cents($x['total'])) ?></td><td><?= $x['active'] ? ($due ? 'k vystavení' : 'aktivní') : 'vypnuto' ?><?= !empty($x['auto_send']) ? ' · auto e-mail' : '' ?><?= !empty($x['until']) ? ' · do ' . h(date('j. n. Y', strtotime($x['until']))) : '' ?></td>
<td><?php if ($due) echo '<form method="post" style="display:inline">' . csrf_field() . '<input type="hidden" name="id" value="' . $x['id'] . '"><button name="issue" value="1">Vystavit fakturu</button></form> '; ?><a href="recurring.php?id=<?= $x['id'] ?>">upravit</a></td></tr>
<?php endforeach; if (!$list) echo '<tr><td colspan="6" class="mu">Zatím žádné pravidelné faktury.</td></tr>'; ?></table>
<h3><?= $id ? 'Upravit pravidelnou fakturu' : 'Nová pravidelná faktura' ?></h3>
<form method="post" style="max-width:820px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>">
<div class="row"><div><label>Odběratel (z kontaktů)</label><select name="contact_id" required><option value="">– vybrat –</option><?php foreach ($pdo->query('SELECT id, name FROM contacts ORDER BY name') as $c) echo '<option value="' . $c['id'] . '"' . ($c['id'] == $r['contact_id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>'; ?></select></div>
<div><label>Každých (měsíců)</label><select name="every_months"><?php foreach ([1 => 'měsíc', 3 => '3 měsíce', 6 => '6 měsíců', 12 => 'rok'] as $m => $t) echo '<option value="' . $m . '"' . ($m == $r['every_months'] ? ' selected' : '') . '>' . $t . '</option>'; ?></select></div>
<div><label>Další vystavení</label><input type="date" name="next_date" value="<?= h($r['next_date']) ?>"></div>
<div><label>Do kdy (prázdné = neomezeně)</label><input type="date" name="until" value="<?= h($r['until'] ?? '') ?>"></div>
<div><label><input type="checkbox" name="active" value="1" <?= $r['active'] ? 'checked' : '' ?>> aktivní</label><br><label><input type="checkbox" name="auto_send" value="1" <?= !empty($r['auto_send']) ? 'checked' : '' ?>> odeslat zákazníkovi automaticky</label></div></div>
<p class="mu">Faktury se vystavují samy každý den ráno (cron) v den „Další vystavení“. Když je zaškrtnuto „odeslat automaticky“ a zákazník má e-mail v kontaktech, odejdou rovnou i mailem (s kopií tobě). Jinak je jen vystaví a ozve se ti.</p>
<h3>Položky</h3><p class="mu">V popisu nahradí <code>{obdobi}</code> období (např. 11/2026).</p>
<table id="items"><tr><th>Popis</th><th>Množství</th><th>Jednotka</th><th>Cena (Kč)</th></tr>
<?php foreach ($items as $it) echo '<tr><td><input name="descr[]" value="' . h($it['descr']) . '" style="width:100%"></td><td><input name="qty[]" value="' . h((float)$it['qty']) . '" size="5"></td><td><input name="unit[]" value="' . h($it['unit'] ?? '') . '" size="6"></td><td><input name="unit_price[]" value="' . ($it['unit_price'] !== '' ? h(number_format(cents($it['unit_price']) / 100, 2, ',', '')) : '') . '" size="10"></td></tr>'; ?></table>
<p><select onchange="var o=this.selectedOptions[0];if(o.value){var t=document.getElementById('items'),r=t.rows[t.rows.length-1];if(r.querySelector('input').value){r=r.cloneNode(true);t.appendChild(r)}var i=r.querySelectorAll('input');i[0].value=o.dataset.n+', předplatné {obdobi}';i[1].value='1';i[2].value=o.dataset.u;i[3].value=o.dataset.p;this.value=''}"><option value="">+ z ceníku…</option><?php foreach ($pdo->query('SELECT * FROM pricelist ORDER BY sort, id') as $c) echo '<option value="1" data-n="' . h($c['name']) . '" data-u="' . h($c['unit']) . '" data-p="' . h(number_format((float)$c['price'], 2, ',', '')) . '">' . h($c['name']) . ' – ' . czk(cents($c['price'])) . ' Kč/' . h($c['unit']) . '</option>'; ?></select>
<a href="#" onclick="var t=document.getElementById('items'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll('input').forEach(i=>i.value=i.name=='qty[]'?'1':'');t.appendChild(r);return false">+ prázdná položka</a></p>
<p class="mu">Množství = počet měsíců v intervalu (u čtvrtletí dej 3, u roku 12), cena je za měsíc z ceníku.</p>
<label>Poznámka na faktuře</label><input name="note" value="<?= h($r['note']) ?>" style="width:100%">
<p><button>Uložit</button><?php if ($id) echo ' <a href="recurring.php">zrušit</a> <button name="del" value="1" style="background:#b33" onclick="return confirm(\'Smazat?\')">Smazat</button>'; ?></p></form>
<?php foot();
