<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $msg = ''; $err = '';

function guess(array $r): array {
    $up = mb_strtoupper($r['name'] . ' ' . $r['msg'] . ' ' . $r['p1']);
    $in = $r['amount'] > 0;
    $descr = trim(($r['name'] !== '' ? $r['name'] : '') . ($r['name'] !== '' && $r['msg'] !== '' ? ' – ' : '') . $r['msg']);
    if ($descr === '') $descr = $r['p1'] !== '' ? $r['p1'] : '(bez popisu)';
    if ($descr === mb_strtoupper($descr)) $descr = mb_convert_case($descr, MB_CASE_TITLE);
    $own = mb_strtoupper(trim(preg_replace('/[,.\s]*z\.?\s*s\.?$/iu', '', setting('org'))));
    if ($own !== '' && str_contains(mb_strtoupper($r['name']), $own)) {   // převod mezi vlastními účty spolku
        return [$descr, 'pruchozi', 'hlavni', 0];
    }
    if ($in) {
        if (str_contains($up, 'STRIPE')) return [$descr, 'sluzby', 'vedlejsi', 1];   // Stripe = výplata předplatného, upraví se importem Stripe CSV
        return [$descr, 'dar', 'hlavni', 0];
    }
    return [$descr, 'sluzby_v', 'hlavni', 0];
}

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
        $map = []; foreach (accounts() as $a) $map[$a['number']] = (int)$a['id'];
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
            // záznam zadaný ručně / ze seedu bez reference → spáruj (nejdřív stejné datum, pak do 7 dnů, nejbližší)
            foreach ([0, 7 * 86400] as $tol) foreach ($items as &$it) {
                if ($it['done']) continue;
                $inc = max($it['amount'], 0) / 100; $exp = max(-$it['amount'], 0) / 100;
                $m = $pdo->prepare('SELECT id, entry_date FROM entries WHERE account_id = ? AND bank_ref IS NULL AND income = ? AND expense = ?'); $m->execute([$it['acc'], $inc, $exp]);
                $best = null; $bd = PHP_INT_MAX;
                foreach ($m->fetchAll() as $row) { $d = abs(strtotime($row['entry_date']) - strtotime($it['date'])); if ($d <= $tol && $d < $bd) { $best = $row['id']; $bd = $d; } }
                if ($best) {
                    $pdo->prepare('UPDATE entries SET bank_ref = ? WHERE id = ?')->execute([$it['ref'], $best]);
                    // převod z/na vlastní účet spolku (jméno spolku) nemá být příjem ani výdaj
                    if (guess($it)[1] === 'pruchozi') { $pdo->prepare("UPDATE entries SET kind = 'pruchozi', activity = 'hlavni', taxable = 0, vedl_pct = 0 WHERE id = ?")->execute([$best]); $cnt['transfer']++; }
                    $it['done'] = true; $cnt['adopt']++;
                }
            }
            unset($it);
            // jedna platba z banky = dva ruční řádky (příjem: faktura + dar z přeplatku; výdaj: dvě faktury zaplacené jedním dobitím), stejný účet, do 7 dnů
            foreach ($items as &$it) {
                if ($it['done'] || $it['amount'] === 0) continue;
                $col = $it['amount'] > 0 ? 'income' : 'expense'; $oth = $it['amount'] > 0 ? 'expense' : 'income'; $want = abs($it['amount']);
                $m = $pdo->prepare("SELECT id, entry_date, $col AS v FROM entries WHERE account_id = ? AND bank_ref IS NULL AND $col > 0 AND $oth = 0 AND kind <> 'pruchozi'"); $m->execute([$it['acc']]);
                $c = array_values(array_filter($m->fetchAll(), fn($r) => abs(strtotime($r['entry_date']) - strtotime($it['date'])) <= 7 * 86400));
                for ($i = 0; $i < count($c) && !$it['done']; $i++) for ($j = $i + 1; $j < count($c); $j++) {
                    if (cents($c[$i]['v']) + cents($c[$j]['v']) === $want) {
                        $pdo->prepare('UPDATE entries SET bank_ref = ? WHERE id = ?')->execute([$it['ref'], $c[$i]['id']]);
                        $it['done'] = true; $cnt['split']++; break;
                    }
                }
            }
            unset($it);
            // platba s VS = číslo vystavené faktury → příjem k faktuře, přeplatek jako dar
            foreach ($items as &$it) {
                if ($it['done'] || $it['amount'] <= 0 || $it['vs'] === '') continue;
                $fs = $pdo->query('SELECT id, number, cust_name FROM invoices WHERE cancelled = 0')->fetchAll();
                foreach ($fs as $inv) {
                    if (preg_replace('/\D/', '', $inv['number']) !== $it['vs']) continue;
                    $ex = $pdo->prepare('SELECT id, income, bank_ref FROM entries WHERE doc = ? ORDER BY id'); $ex->execute([$inv['number']]); $e = $ex->fetch();
                    if ($e) {   // faktura už je v deníku (ručně označená): pokud nemá bankovní referenci a sedí částka, převezmi ji i při jiném účtu
                        if ($e['bank_ref'] === null && cents($e['income']) === $it['amount']) {
                            $pdo->prepare('UPDATE entries SET bank_ref = ?, account_id = ?, entry_date = ? WHERE id = ?')->execute([$it['ref'], $it['acc'], $it['date'], $e['id']]);
                            $it['done'] = true; $cnt['adopt']++;
                        }
                        break;
                    }
                    $its = $pdo->prepare('SELECT descr, qty, unit_price FROM invoice_items WHERE invoice_id = ?'); $its->execute([$inv['id']]); $its = $its->fetchAll();
                    $total = 0; foreach ($its as $x) $total += (int)round((float)$x['qty'] * cents($x['unit_price']));
                    $paid = min($total, $it['amount']); $extra = $it['amount'] - $paid;
                    $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed, bank_ref) VALUES (?,?,?,?,?,0,'vedlejsi','sluzby',1,0,?)")
                        ->execute([$it['date'], $inv['number'], 'Faktura ' . $inv['number'] . ' – ' . $inv['cust_name'] . ' (' . mb_substr($its[0]['descr'] ?? '', 0, 80) . ')', $it['acc'], $paid / 100, $it['ref']]);
                    if ($extra > 0) $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES (?,?,?,?,?,0,'hlavni','dar',0,0)")
                        ->execute([$it['date'], 'dar k ' . $inv['number'], 'Dar – ' . $inv['cust_name'] . ' (k faktuře ' . $inv['number'] . ')', $it['acc'], $extra / 100]);
                    $it['done'] = true; $cnt['inv']++; break;
                }
            }
            unset($it);
            foreach ($items as $it) {
                if ($it['done']) continue;
                [$descr, $kind, $act, $tax] = guess($it);
                $doc = 'VÝPIS ' . date('m/Y', strtotime($it['date']));
                $pdo->prepare('INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed, bank_ref) VALUES (?,?,?,?,?,?,?,?,?,0,?)')
                    ->execute([$it['date'], $doc, mb_substr($descr, 0, 255), $it['acc'], max($it['amount'], 0) / 100, max(-$it['amount'], 0) / 100, $act, $kind, $tax, $it['ref']]);
                $cnt['new']++;
            }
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
