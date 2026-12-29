<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!empty($_POST['unlock'])) { db_set('lock_until', ''); $msg = 'Odemčeno.'; }
    else {
        $d = (string)($_POST['lock_until'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d)) { db_set('lock_until', $d); $msg = 'Uzavřeno do ' . date('j. n. Y', strtotime($d)) . '.'; }
        else $msg = 'Neplatné datum.';
    }
}
$cur = db_setting('lock_until');
head('Uzávěrka období');
if ($msg) echo '<div class="msg">' . h($msg) . '</div>';
?>
<p>Stav: <?= $cur !== '' ? '<b>uzavřeno do ' . h(date('j. n. Y', strtotime($cur))) . '</b>' : '<b>nic není uzavřeno</b>' ?></p>
<p class="mu">V uzavřeném období nejde přidat, upravit ani smazat záznam deníku a bankovní import ho přeskočí. Použij po předání podkladů účetní, ať se čísla ve výkazu nezmění.</p>
<p>Před uzavřením ověř, že deník sedí s bankou: <a href="zustatky.php">Kontrola zůstatku</a></p>
<form method="post" class="row"><?= csrf_field() ?>
<div><label>Uzavřít do (včetně)</label><input type="date" name="lock_until" value="<?= h($cur ?: date('Y') . '-12-31') ?>"></div>
<div><button>Uzavřít</button></div>
<?php if ($cur !== ''): ?><div><button name="unlock" value="1" style="background:#b33" onclick="return confirm('Odemknout uzavřené období?')">Odemknout</button></div><?php endif; ?>
</form>
<?php
foot();
