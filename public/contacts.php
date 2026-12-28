<?php
require __DIR__ . '/lib.php'; require_once __DIR__ . '/ares_lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $eid = (int)($_POST['id'] ?? 0);
    if (!empty($_POST['del']) && $eid) { $pdo->prepare('DELETE FROM contacts WHERE id = ?')->execute([$eid]); }
    elseif (trim($_POST['name'] ?? '') !== '') {
        $v = [trim($_POST['name']), trim($_POST['addr'] ?? ''), trim($_POST['ico'] ?? ''), trim($_POST['email'] ?? ''), trim($_POST['note'] ?? '')];
        if ($eid) $pdo->prepare('UPDATE contacts SET name=?, addr=?, ico=?, email=?, note=? WHERE id=?')->execute([...$v, $eid]);
        else $pdo->prepare('INSERT INTO contacts (name, addr, ico, email, note) VALUES (?,?,?,?,?)')->execute($v);
    }
    header('Location: contacts.php'); exit;
}
$c = ['id' => 0, 'name' => '', 'addr' => '', 'ico' => '', 'email' => '', 'note' => ''];
if ($id) { $s = $pdo->prepare('SELECT * FROM contacts WHERE id = ?'); $s->execute([$id]); $c = $s->fetch() ?: $c; }
head('Kontakty'); sub_nav();
?>
<form method="post" style="max-width:820px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>">
<?= ares_box(['name' => 'name', 'addr' => 'addr', 'ico' => 'ico']) ?>
<label>Název / jméno</label><input name="name" value="<?= h($c['name']) ?>" style="width:100%" required>
<div class="row"><div style="flex:1"><label>Adresa</label><input name="addr" value="<?= h($c['addr']) ?>" style="width:100%"></div><div><label>IČO</label><input name="ico" value="<?= h($c['ico']) ?>"></div><div><label>E-mail</label><input name="email" value="<?= h($c['email']) ?>"></div></div>
<label>Poznámka</label><input name="note" value="<?= h($c['note']) ?>" style="width:100%">
<p><button><?= $id ? 'Uložit' : 'Přidat kontakt' ?></button><?php if ($id) echo ' <a href="contacts.php">zrušit</a> <button name="del" value="1" style="background:#b33" onclick="return confirm(\'Smazat kontakt?\')">Smazat</button>'; ?></p></form>
<table><tr><th>Název</th><th>IČO</th><th>Adresa</th><th>E-mail</th><th>Poznámka</th><th></th></tr>
<?php foreach ($pdo->query('SELECT * FROM contacts ORDER BY name') as $r) echo '<tr><td>' . h($r['name']) . '</td><td>' . h($r['ico']) . '</td><td>' . h($r['addr']) . '</td><td>' . h($r['email']) . '</td><td>' . h($r['note']) . '</td><td><a href="contacts.php?id=' . $r['id'] . '">upravit</a></td></tr>'; ?></table>
<?php foot();
