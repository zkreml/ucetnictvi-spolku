<?php
// Import výplat ze Stripe (CSV "Itemized payout reconciliation"): výplata v deníku (z importu z banky) se přepíše na hrubou částku + řádek s poplatky.
require_once __DIR__ . '/lib.php';

function stripe_parse(string $csv): array {
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
    $lines = preg_split('/\r\n|\n|\r/', trim($csv)); $hdr = str_getcsv(array_shift($lines), ',', '"', ''); $out = [];
    foreach ($lines as $l) {
        if (trim($l) === '') continue;
        $r = @array_combine($hdr, str_getcsv($l, ',', '"', '')); if (!$r) continue;
        $id = $r['automatic_payout_id'] ?? ''; if ($id === '') continue;   // nevyplacené (ending balance) se přeskočí
        $p = &$out[$id]; $p['id'] = $id; $p['date'] = substr($r['automatic_payout_effective_at'] ?? '', 0, 10);
        $cat = $r['reporting_category'] ?? ''; $g = cents($r['gross'] ?? 0); $f = cents($r['fee'] ?? 0); $n = cents($r['net'] ?? 0);
        $p['net'] = ($p['net'] ?? 0) + $n; $p['gross'] = $p['gross'] ?? 0; $p['fees'] = $p['fees'] ?? 0;
        if ($cat === 'fee') $p['fees'] += -$g; else { $p["gross"] += $g; $p["fees"] += $f; }
        unset($p);
    }
    foreach ($out as $id => $p) if ($p['gross'] - $p['fees'] !== $p['net']) $out[$id]['bad'] = true;   // kontrolní součet
    uasort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

function stripe_plan(PDO $pdo, array $payouts): array {
    $plan = [];
    foreach ($payouts as $p) {
        $row = ['p' => $p, 'entry' => null, 'status' => ''];
        if (!empty($p['bad'])) { $row['status'] = 'chyba: hrubě − poplatky ≠ výplata (CSV je neúplné)'; $plan[] = $row; continue; }
        $q = $pdo->prepare('SELECT * FROM entries WHERE doc = ? AND income > 0'); $q->execute([$p['id']]);
        if ($q->fetch()) { $row['status'] = 'už zapsáno'; $plan[] = $row; continue; }
        $all = $pdo->query("SELECT * FROM entries WHERE income > 0 AND expense = 0 AND kind <> 'pruchozi' ORDER BY entry_date")->fetchAll();
        $best = null; $mode = '';
        foreach ($all as $e) {   // 1) výplata zapsaná čistě (z importu z banky)
            if (cents($e['income']) !== $p['net'] || abs(strtotime($e['entry_date']) - strtotime($p['date'])) > 5 * 86400) continue;
            if ($best === null || stripos($e['descr'], 'stripe') !== false) { $best = $e; $mode = 'net'; }
        }
        if (!$best) foreach ($all as $e) {   // 2) už zapsaná hrubě (ručně), jen se přeřadí druh a činnost
            if (abs(cents($e['income']) - $p['gross']) > 2 || abs(strtotime($e['entry_date']) - strtotime($p['date'])) > 5 * 86400) continue;
            if (stripos($e['descr'], 'stripe') !== false) { $best = $e; $mode = 'gross'; }
        }
        if ($best) { $row['entry'] = $best; $row['mode'] = $mode; $row['status'] = $mode === 'net' ? 'k opravě' : 'k opravě (už hrubě, jen přeřadit)'; }
        else $row['status'] = 'výplata nenalezena v deníku (nejdřív nahraj CSV z Moneta)';
        $plan[] = $row;
    }
    return $plan;
}

function stripe_apply(PDO $pdo, array $plan): int {
    $n = 0;
    foreach ($plan as $r) {
        if (strpos($r['status'], 'k opravě') !== 0) continue;
        $p = $r['p']; $e = $r['entry']; $d = date('j. n. Y', strtotime($e['entry_date']));
        $gross = ($r['mode'] ?? 'net') === 'net' ? $p['gross'] : cents($e['income']);   // hrubě už zapsané se nepřepisuje
        $pdo->prepare("UPDATE entries SET income = ?, doc = ?, descr = ?, kind = 'sluzby', activity = 'vedlejsi', taxable = 1, reviewed = 1 WHERE id = ?")
            ->execute([$gross / 100, $p['id'], "Stripe – předplatné, platby zákazníků (výplata $d)", $e['id']]);
        $fe = $pdo->prepare("SELECT id FROM entries WHERE expense > 0 AND income = 0 AND entry_date >= ? AND entry_date <= ? AND ABS(expense - ?) <= 0.02 ORDER BY id");
        $fe->execute([$e['entry_date'], date('Y-m-d', strtotime($e['entry_date']) + 10 * 86400), $p['fees'] / 100]); $fid = $fe->fetchColumn();
        if ($fid) $pdo->prepare("UPDATE entries SET kind = 'ostatni_v', activity = 'vedlejsi', taxable = 1 WHERE id = ?")->execute([$fid]);   // poplatky už zapsané ručně
        elseif ($p['fees'] > 0) $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES (?,?,?,?,0,?,'vedlejsi','ostatni_v',1,1)")
            ->execute([$e['entry_date'], $p['id'], "Poplatky Stripe (výplata $d)", $e['account_id'], $p['fees'] / 100]);
        $n++;
    }
    return $n;
}

if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'stripe.php') {
    require_login(); $pdo = db(); $msg = ''; $err = ''; $plan = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        if (isset($_POST['apply'])) {
            $plan = $_SESSION['stripe_plan'] ?? []; unset($_SESSION['stripe_plan']);
            $pdo->beginTransaction(); try { $c = stripe_apply($pdo, stripe_plan($pdo, array_column($plan, 'p'))); $pdo->commit(); $msg = "Opraveno výplat: $c."; } catch (Throwable $e) { $pdo->rollBack(); $err = 'Chyba: ' . $e->getMessage(); }
            $plan = null;
        } elseif (!empty($_FILES['csv']['tmp_name'])) {
            $pay = stripe_parse((string)file_get_contents($_FILES['csv']['tmp_name']));
            if (!$pay) $err = 'V CSV nejsou žádné výplaty (potřebuju „Itemized payout reconciliation“ s sloupcem automatic_payout_id).';
            else { $plan = stripe_plan($pdo, $pay); $_SESSION['stripe_plan'] = $plan; }
        }
    }
    head('Import výplat ze Stripe'); sub_nav();
    if ($msg) echo '<div class="msg">' . h($msg) . '</div>'; if ($err) echo '<div class="msg err">' . h($err) . '</div>';
    echo '<p class="mu">Stripe → Reports → Payout reconciliation → Export → <b>Itemized</b> (CSV). Nejdřív nahraj CSV z Moneta (výplata musí být v deníku). Appka najde výplatu podle čisté částky a data (±5 dní), přepíše ji na hrubou částku (Prodej služeb, vedlejší, daňový) a přidá řádek Poplatky Stripe. Zůstatek účtu se nezmění.</p>';
    echo '<form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="file" name="csv" accept=".csv" required> <button class="btn">Zkontrolovat</button></form>';
    if ($plan) {
        echo '<table><tr><th>Výplata</th><th>Datum</th><th class="n">Hrubě</th><th class="n">Poplatky</th><th class="n">Čistě</th><th>Stav</th></tr>';
        $ok = 0; foreach ($plan as $r) { $p = $r['p']; if (strpos($r['status'], 'k opravě') === 0) $ok++;
            echo '<tr><td>' . h($p['id']) . '</td><td>' . h(date('j. n. Y', strtotime($p['date']))) . '</td><td class="n">' . czk($p['gross']) . '</td><td class="n">' . czk($p['fees']) . '</td><td class="n">' . czk($p['net']) . '</td><td>' . h($r['status']) . '</td></tr>'; }
        echo '</table>';
        if ($ok) echo '<form method="post">' . csrf_field() . '<p><button class="btn" name="apply" value="1">Provést opravu (' . $ok . ')</button></p></form>';
    }
    foot();
}
