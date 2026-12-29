<?php
// Průvodce prvním nastavením. Spustí se po založení účtu, znovu se dá otevřít z Nastavení. Každý krok jde přeskočit.
require __DIR__ . '/lib.php'; require_once __DIR__ . '/ares_lib.php'; require_login();
$pdo = db(); $err = ''; $steps = [1 => 'Spolek', 2 => 'Bankovní účty', 3 => 'Faktury a potvrzení', 4 => 'Hotovo'];
$k = min(4, max(1, (int)($_GET['krok'] ?? 1)));

/** Kontrola čísla účtu: tvar a kontrolní součet předčíslí i čísla (modulo 11). */
function acc_valid(string $n): bool {
    if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})$~', $n, $m)) return false;
    foreach ([$m[1], $m[2]] as $p) { $s = 0; foreach (str_split(str_pad($p, 10, '0', STR_PAD_LEFT)) as $i => $d) $s += (int)$d * [6, 3, 7, 9, 10, 5, 8, 4, 2, 1][$i]; if ($s % 11) return false; }
    return (int)$m[2] > 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check(); $v = fn(string $f) => trim((string)($_POST[$f] ?? '')); $go = $k + 1;
    if ($k === 1) {
        $ico = preg_replace('/\s+/', '', $v('ico'));
        if ($v('org') === '') $err = 'Vyplň název spolku, nebo krok přeskoč.';
        elseif ($ico !== '' && !ico_valid($ico)) $err = 'IČO není platné, zkontroluj číslice.';
        elseif ($v('email') !== '' && !filter_var($v('email'), FILTER_VALIDATE_EMAIL)) $err = 'E-mail nemá správný tvar.';
        else {
            foreach (['org', 'dic', 'address', 'court', 'email'] as $f) db_set($f, $v($f));
            db_set('ico', $ico);
            foreach (['signer_name', 'signer_role'] as $f) if ($v($f) !== '') db_set($f, $v($f));   // z ARES, potvrdí se v kroku 3
        }
    } elseif ($k === 2) {
        if (isset($_POST['del'])) {
            $c = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE account_id = ?'); $c->execute([(int)$_POST['del']]);
            if ((int)$c->fetchColumn()) $err = 'Na účtu už jsou záznamy, nejde smazat.';
            else { $pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([(int)$_POST['del']]); $go = 2; }
        } elseif (isset($_POST['add'])) {
            [$no, $bank] = array_pad(explode('/', preg_replace('/\s+/', '', $v('number')), 2), 2, '');
            $have = accounts();
            if (!acc_valid($no) || !preg_match('/^\d{4}$/', $bank)) $err = 'Číslo účtu nesedí. Zadej ho i s kódem banky, např. 19-2000145399/0800.';
            elseif (in_array($no, array_column($have, 'number'), true)) $err = 'Tenhle účet už tam je.';
            elseif ($have && $bank !== setting('bank_code')) $err = 'Aplikace zatím umí účty jen u jedné banky (teď ' . setting('bank_code') . ').';
            else {
                $pdo->prepare('INSERT INTO accounts (name, number) VALUES (?, ?)')->execute([$v('name') ?: 'Účet ' . (count($have) + 1), $no]);
                if (!$have) db_set('bank_code', $bank);
                if (!$have || setting('bank_account') === '') db_set('bank_account', "$no/$bank");
                $go = 2;
            }
        } elseif (preg_match('~^[\d-]+/\d{4}$~', $v('bank_account'))) db_set('bank_account', $v('bank_account'));
    } elseif ($k === 3) {
        if ((int)$v('due_days') < 1 || (int)$v('due_days') > 365) $err = 'Splatnost musí být 1 až 365 dní.';
        else foreach (['signer_name', 'signer_role', 'due_days', 'invoice_note'] as $f) db_set($f, $v($f));
    }
    if (!$err) { header('Location: pruvodce.php?krok=' . $go); exit; }
}

$val = fn(string $f) => h($err ? (string)($_POST[$f] ?? '') : setting($f));
$inp = fn(string $f, string $l, string $x = '') => '<label for="' . $f . '">' . h($l) . '</label><input id="' . $f . '" name="' . $f . '" value="' . $val($f) . '" style="width:100%;box-sizing:border-box" ' . $x . '>';
$next = fn(string $t = 'Uložit a pokračovat') => '<p><button name="next" value="1">' . $t . '</button> &nbsp;<a href="pruvodce.php?krok=' . ($k + 1) . '">přeskočit</a></p>';
head('Průvodce nastavením');
echo '<div style="max-width:640px"><p>'; foreach ($steps as $i => $t) echo ($i > 1 ? ' <span class="mu">›</span> ' : '') . ($i === $k ? '<b>' . $i . '. ' . h($t) . '</b>' : '<a href="pruvodce.php?krok=' . $i . '">' . $i . '. ' . h($t) . '</a>'); echo '</p>';
if ($err) echo '<div class="msg err">' . h($err) . '</div>';

if ($k === 1): ?>
<p class="mu">Zadej IČO nebo název, zbytek se doplní z veřejného registru ARES. Všechno jde přepsat i vyplnit ručně.</p>
<form method="post"><?= csrf_field() ?>
<?= ares_box(['name' => 'org', 'ico' => 'ico', 'dic' => 'dic', 'addr' => 'address', 'court' => 'court', 'signer' => 'signer_name', 'signer_role' => 'signer_role'], true) ?>
<?= $inp('org', 'Název spolku', 'required') . $inp('ico', 'IČO', 'inputmode="numeric"') . $inp('dic', 'DIČ (nech prázdné, pokud ho spolek nemá)') . $inp('address', 'Sídlo') . $inp('court', 'Spisová značka') . $inp('email', 'E-mail spolku (na faktury)', 'type="email"') ?>
<input type="hidden" name="signer_name"><input type="hidden" name="signer_role">
<p class="mu">Aplikace je pro spolky, které nejsou plátci DPH. Na fakturách je vždy uvedeno „Nejsme plátci DPH“.</p>
<?= $next() ?></form>
<?php elseif ($k === 2): $acc = accounts(); ?>
<p class="mu">Účty, ze kterých se vede deník. Peníze přesunuté mezi nimi se nepočítají jako příjem ani výdaj.</p>
<?php if ($acc): ?><form method="post"><?= csrf_field() ?><table><tr><th>Název</th><th>Číslo</th><th></th></tr>
<?php foreach ($acc as $a) echo '<tr><td>' . h($a['name']) . '</td><td>' . h($a['number'] . '/' . setting('bank_code')) . '</td><td><button class="lnk" name="del" value="' . (int)$a['id'] . '" onclick="return confirm(\'Odebrat účet?\')">odebrat</button></td></tr>'; ?></table></form><?php endif; ?>
<form method="post"><?= csrf_field() ?><div class="row"><div><label for="name">Název</label><input id="name" name="name" placeholder="např. Hlavní účet" value="<?= h($err ? ($_POST['name'] ?? '') : '') ?>"></div>
<div><label for="number">Číslo účtu i s kódem banky</label><input id="number" name="number" placeholder="19-2000145399/0800" required value="<?= h($err ? ($_POST['number'] ?? '') : '') ?>"></div><div><button name="add" value="1">Přidat účet</button></div></div></form>
<form method="post" style="margin-top:16px"><?= csrf_field() ?>
<?php if ($acc): ?><label for="bank_account">Na který účet mají chodit platby faktur</label><select id="bank_account" name="bank_account"><?php foreach ($acc as $a) { $n = $a['number'] . '/' . setting('bank_code'); echo '<option' . ($n === setting('bank_account') ? ' selected' : '') . ' value="' . h($n) . '">' . h($a['name'] . ' – ' . $n) . '</option>'; } ?></select><?php endif; ?>
<?= $acc ? $next('Pokračovat') : '<p><a href="pruvodce.php?krok=3">přeskočit</a></p>' ?></form>
<?php elseif ($k === 3): ?>
<form method="post"><?= csrf_field() ?>
<?= $inp('signer_name', 'Kdo podepisuje potvrzení o daru') . $inp('signer_role', 'Funkce') . $inp('due_days', 'Splatnost faktur (dny)', 'type="number" min="1" max="365"') . $inp('invoice_note', 'Poznámka v patičce faktury (nepovinné)') ?>
<p class="mu">Logo a další údaje najdeš v Nastavení.</p>
<?= $next() ?></form>
<?php else: $miss = array_filter(['název spolku' => setting('org') === '', 'IČO' => setting('ico') === '', 'bankovní účet' => !accounts()]); ?>
<?php if ($miss) echo '<div class="msg err">Ještě chybí: ' . h(implode(', ', array_keys($miss))) . '. Můžeš to doplnit teď, nebo později v Nastavení.</div>'; else echo '<div class="msg">Základ je nastavený, můžeš začít.</div>'; ?>
<h3>Doporučujeme</h3><ul>
<li><a href="2fa.php">Zapnout dvoufázové ověření</a> <?= totp_secret() !== '' ? '(zapnuto)' : '– v aplikaci jsou jména dárců a pohyby na účtu' ?></li>
<?php if (setting('bank_code') === '0600') echo '<li><a href="bank_sync.php">Napojit Monetu</a>, platby se pak stahují samy</li>'; ?>
<li><a href="posta.php">Vyzkoušet odesílání e-mailů</a>, ať jdou posílat faktury</li>
<li>Pravidelně zálohovat databázi a složku <code>storage</code></li></ul>
<p><a class="btn" href="index.php">Otevřít deník</a></p>
<?php endif; echo '</div>'; foot();
