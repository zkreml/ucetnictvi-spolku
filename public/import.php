<?php
require __DIR__ . '/lib.php'; require_once __DIR__ . '/bank_lib.php'; require_login();
$pdo = db(); $msg = ''; $err = '';


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $from = $_POST['from'] ?? date('Y-01-01');
    if (empty($_FILES['csv']['tmp_name']) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK) $err = 'Nahraj CSV soubor.';
    else {
        $fh = fopen($_FILES['csv']['tmp_name'], 'r');
        if (fread($fh, 3) !== "\xEF\xBB\xBF") rewind($fh);
        $hdr = fgetcsv($fh, 0, ';', '"', '');
        $ix = array_flip($hdr ?: []);
        foreach (['Číslo účtu', 'Odesláno', 'Splatnost', 'Částka', 'Bankovní reference'] as $need) if (!isset($ix[$need])) $err = "V CSV chybí sloupec „{$need}“ (export z Moneta).";
        $map = []; foreach (accounts() as $a) if ($a['number'] !== '') $map[$a['number']] = (int)$a['id'];   // pokladna bez čísla se nikdy nesmí spárovat
        $cnt = ['transfer' => 0, 'hold' => 0, 'split' => 0, 'inv' => 0, 'new' => 0, 'adopt' => 0, 'dup' => 0, 'old' => 0, 'noacc' => 0];
        if (!$err) {
            $pdo->beginTransaction();
            $items = [];
            while (($c = fgetcsv($fh, 0, ';', '"', '')) !== false) {
                if (count($c) < count($hdr)) continue;
                $g = fn($k) => isset($ix[$k]) ? trim((string)($c[$ix[$k]] ?? '')) : '';
                $num = explode('/', $g('Číslo účtu'))[0];
                if (!isset($map[$num])) { $cnt['noacc']++; continue; }
                $fmt = fn($d) => ($d !== '' && ($t = DateTime::createFromFormat('d.m.Y', $d))) ? $t->format('Y-m-d') : '';
                $sent = $fmt($g('Odesláno')); $due = $fmt($g('Splatnost'));
                if ($sent === '' && $due === '') { $cnt['hold']++; continue; } // blokace na kartě, ještě není zaúčtováno
                $date = $sent ?: $due;
                $eff = min(array_filter([$sent, $due]) ?: [$date]);
                if ($eff < $from || is_locked($eff)) { $cnt['old']++; continue; }
                $amount = cents($g('Částka'));
                $ref = $g('Bankovní reference') ?: sha1($g('Číslo účtu') . $date . $amount . $g('Název účtu příjemce'));
                $ex = $pdo->prepare('SELECT id FROM entries WHERE account_id = ? AND bank_ref = ?'); $ex->execute([$map[$num], $ref]);
                if ($ex->fetch()) { $cnt['dup']++; continue; }
                $items[] = ['acc' => $map[$num], 'date' => $date, 'ref' => $ref, 'amount' => $amount, 'name' => $g('Název účtu příjemce'),
                    'msg' => preg_replace('/\s+/', ' ', $g('Zpráva pro příjemce')), 'p1' => $g('Popis platby'), 'vs' => preg_replace('/\D/', '', ($g('Variabilní symbol') ?: $g('Variabilní Symbol'))), 'done' => false];
            }
            $cnt = bank_apply($pdo, $items, $cnt);
            $pdo->commit();
            $msg = "Spárováno s fakturami podle VS: {$cnt['inv']}, nově: {$cnt['new']}, spárováno s existujícími: {$cnt['adopt']}, z toho rozdělených na 2 řádky: {$cnt['split']}, z toho přepnuto na průběžnou položku: {$cnt['transfer']}, blokace karty přeskočeno: {$cnt['hold']}, už v deníku: {$cnt['dup']}, před datem „od“: {$cnt['old']}, neznámý účet: {$cnt['noacc']}.";
        }
    }
}
head('Import výpisu z banky');
if ($msg) echo '<div class="msg">' . h($msg) . ' <a href="index.php?rev=1">Projít nové záznamy</a></div>';
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
?>
<p class="mu">CSV export z Moneta (středník, sloupce Číslo účtu, Odesláno, Splatnost, Částka, Bankovní reference…). Číslo účtu v CSV musí odpovídat číslu účtu v appce. Nové platby se vloží jako <b>k ověření</b> (žlutě) s odhadnutým druhem, který pak upravíš.</p>
<form method="post" enctype="multipart/form-data"><?= csrf_field() ?>
<label>CSV soubor</label><input type="file" name="csv" accept=".csv,text/csv" required>
<label>Importovat platby od data</label><input type="date" name="from" value="<?= date('Y-01-01') ?>">
<p><button>Importovat</button></p></form>
<?php foot();
