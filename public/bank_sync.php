<?php
// Stažení plateb z banky přes API (Moneta). Dva způsoby:
//  - cron / terminál:  php /app/data/public/bank_sync.php [dny=14] [--dry] [--mail=adresa@priklad.cz]
//  - ručně v appce (přihlášený): stránka „Banka“ s tlačítky Zkušební běh a Stáhnout
require __DIR__ . '/lib.php'; require_once __DIR__ . '/bank_lib.php';

if (PHP_SAPI === 'cli') {
    $days = 14; $dry = false; $mail = '';
    foreach (array_slice($argv, 1) as $a) { if ($a === '--dry') $dry = true; elseif (str_starts_with($a, '--mail=')) $mail = substr($a, 7); elseif (ctype_digit($a)) $days = (int)$a; }
    try {
        $r = bank_sync(db(), $days, $dry); $txt = bank_report($r);
        if (!$dry) db_set('bank_last_sync', date('Y-m-d H:i') . ' – nově ' . $r['cnt']['new'] . ', spárováno ' . ($r['cnt']['inv'] + $r['cnt']['adopt']));
        echo $txt;
        if ($mail !== '' && !$dry && ($r['cnt']['new'] || $r['cnt']['inv'] || $r['reversal'] || $r['unknown'])) { require_once __DIR__ . '/mailer.php'; send_mail($mail, 'Účetnictví: stažení z banky', $txt . "\nProjít nové záznamy: účetnictví → Deník → K ověření.\n"); }
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'bank_sync: ' . $e->getMessage() . "\n");
        if ($mail !== '') { require_once __DIR__ . '/mailer.php'; send_mail($mail, 'Účetnictví: stažení z banky SELHALO', $e->getMessage() . "\n"); }
        exit(1);
    }
}

require_login();
$out = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $dry = isset($_POST['dry']);
    if (isset($_POST['add_token'])) {
        try {
            $known = array_map(fn($a) => explode('/', (string)$a['number'])[0], accounts());
            foreach (moneta_add((string)($_POST['token'] ?? '')) as $n) $out .= 'Token uložen, vidí účet ' . $n . (in_array($n, $known, true) ? '' : ' – POZOR, tento účet není v aplikaci, přidej ho v Nastavení') . "\n";
        } catch (Throwable $e) { $err = $e->getMessage(); }
    } elseif (isset($_POST['del_token'])) {
        try { $t = moneta_tokens(); $keep = array_filter($t, fn($x) => !hash_equals(hash('sha256', $x), (string)$_POST['del_token'])); if (count($keep) < count($t)) { moneta_save($keep); $out = "Token smazán z aplikace. Zruš ho i v Internet Bance.\n"; } }
        catch (Throwable $e) { $err = $e->getMessage(); }
    } else try { $r = bank_sync(db(), (int)($_POST['days'] ?? 14), $dry); $out = bank_report($r); if (!$dry) db_set('bank_last_sync', date('Y-m-d H:i') . ' – nově ' . $r['cnt']['new'] . ', spárováno ' . ($r['cnt']['inv'] + $r['cnt']['adopt'])); }
    catch (Throwable $e) { $err = $e->getMessage(); }
}
head('Stažení z banky');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
?>
<p class="mu">Platby z Monety přes API (jen čtení). Stejná logika jako import CSV: duplicity se hlídají podle bankovní reference, ruční řádky se spárují, platby s VS se spárují s fakturami. Nezúčtované platby se přeskočí, zapíšou se až po zaúčtování. Poslední stažení: <b><?= h(db_setting('bank_last_sync') ?: 'zatím nikdy') ?></b></p>
<form method="post" class="row"><?= csrf_field() ?>
<div><label>Dní zpět (max 90)</label><input type="number" name="days" value="14" min="1" max="90"></div>
<div><button name="dry" value="1">Zkušební běh</button></div>
<div><button name="go" value="1" onclick="return confirm('Zapsat nové platby do deníku?')">Stáhnout a zapsat</button></div></form>
<?php if ($out) echo '<pre style="white-space:pre-wrap">' . h($out) . '</pre>'; ?>
<?php if ($out && isset($_POST['go'])) echo '<p><a href="index.php?rev=1">Projít nové záznamy</a></p>'; ?>
<h2>Napojení na banku</h2>
<p class="mu">Moneta Internet Banka → Správa API tokenů → nový token typu <b>Pasivní – pouze náhled</b>. Pro každý účet jeden. Token se ověří u banky a uloží na server mimo web, zpátky se už nezobrazí.</p>
<?php foreach (moneta_tokens() as $i => $t): ?>
<form method="post" class="row"><?= csrf_field() ?><div>Token <?= $i + 1 ?>: ••••<?= h(substr($t, -4)) ?></div>
<div><button name="del_token" value="<?= h(hash('sha256', $t)) ?>" onclick="return confirm('Smazat token z aplikace?')">Smazat</button></div></form>
<?php endforeach; ?>
<form method="post" class="row" autocomplete="off"><?= csrf_field() ?>
<div><label>Nový token</label><input type="password" name="token" autocomplete="new-password" required></div>
<div><button name="add_token" value="1">Ověřit a uložit</button></div></form>
<?php foot();
