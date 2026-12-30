<?php
require __DIR__ . '/lib.php'; require_once __DIR__ . '/ares_lib.php'; require_login();
$pdo = db(); $ok = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acc_action'])) {   // správa bankovních účtů
    csrf_check();
    $nm = trim((string)($_POST['acc_name'] ?? '')); $no = trim((string)($_POST['acc_number'] ?? '')); $aid = (int)($_POST['acc_id'] ?? 0);
    $no = explode('/', $no)[0];   // v aplikaci se číslo účtu drží bez kódu banky
    $cash = !empty($_POST['acc_cash']);
    // pokladna nemusí mít číslo účtu (hotovost žádné nemá), banka ho mít musí – jinak by šlo spárovat cokoliv bez čísla
    $valid = $nm !== '' && ($cash || $no !== '');
    if ($_POST['acc_action'] === 'add' && $valid) { $pdo->prepare('INSERT INTO accounts (name, number) VALUES (?, ?)')->execute([$nm, $no]); db_set('cash_' . (int)$pdo->lastInsertId(), $cash ? '1' : ''); }
    elseif ($_POST['acc_action'] === 'save' && $aid && $valid) { $pdo->prepare('UPDATE accounts SET name = ?, number = ? WHERE id = ?')->execute([$nm, $no, $aid]); db_set('cash_' . $aid, $cash ? '1' : ''); }
    elseif ($_POST['acc_action'] === 'del' && $aid) {
        $c = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE account_id = ?'); $c->execute([$aid]);
        if (!(int)$c->fetchColumn()) { $pdo->prepare('DELETE FROM accounts WHERE id = ?')->execute([$aid]); db_set('cash_' . $aid, ''); }
    } elseif (in_array($_POST['acc_action'], ['add', 'save'], true) && !$valid) { header('Location: settings.php?err=acc'); exit; }
    header('Location: settings.php?ok=1'); exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    foreach (array_keys(SETTING_DEFAULTS) as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        $pdo->prepare('DELETE FROM settings WHERE k = ?')->execute([$k]);
        $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
    }
    $dir = STORAGE; if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $set = fn($k, $v) => [$pdo->prepare('DELETE FROM settings WHERE k = ?')->execute([$k]), $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v])];
    if (!empty($_POST['logo_del'])) { foreach (glob($dir . '/logo.*') ?: [] as $f) @unlink($f); $set('logo', ''); }
    $up = $_FILES['logo'] ?? null;
    if ($up && $up['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($up['name'], PATHINFO_EXTENSION)); $raw = file_get_contents($up['tmp_name']);
        $okFile = $up['size'] <= 1048576 && (in_array($ext, ['png', 'jpg', 'jpeg']) ? @getimagesize($up['tmp_name']) !== false : ($ext === 'svg' && stripos($raw, '<svg') !== false && !preg_match('/<script|onload\s*=/i', $raw)));
        if ($okFile) { foreach (glob($dir . '/logo.*') ?: [] as $f) @unlink($f); move_uploaded_file($up['tmp_name'], $dir . '/logo.' . $ext); $set('logo', 'logo.' . $ext); }
        else { header('Location: settings.php?err=1'); exit; }
    }
    header('Location: settings.php?ok=1'); exit;
}
head('Nastavení (údaje na fakturách)');
if (isset($_GET['ok'])) echo '<div class="msg">Uloženo.</div>';
if (isset($_GET['err'])) echo '<div class="msg err">' . ($_GET['err'] === 'acc' ? 'Vyplň název účtu. Číslo účtu je povinné, pokud to není pokladna.' : 'Logo musí být PNG, JPG nebo SVG do 1 MB.') . '</div>';
$labels = ['org' => 'Název spolku', 'ico' => 'IČO', 'dic' => 'DIČ (nepovinné, jen pokud ho spolek má)', 'address' => 'Sídlo', 'court' => 'Spisová značka (např. L 12345 vedená u Krajského soudu v Plzni)', 'bank_account' => 'Číslo účtu pro faktury (včetně kódu banky, např. 123456789/0600)', 'bank_code' => 'Kód banky (doplní se k číslům účtů při tvorbě faktur)', 'iban' => 'IBAN (nechat prázdné – počítá se z čísla účtu)', 'invoice_note' => 'Poznámka v patičce faktury', 'due_days' => 'Splatnost (dny)', 'email' => 'E-mail na fakturách (zobrazí se na faktuře, kam má zákazník odpovědět)', 'copy_to' => 'Kopie odeslaných faktur na (nepovinné, jinak na e-mail výše)', 'signer_name' => 'Jméno podepisující osoby (na potvrzení o daru)', 'signer_role' => 'Funkce podepisující osoby', 'phone' => 'Telefon', 'web' => 'Web'];
?>
<form method="post" enctype="multipart/form-data" style="max-width:640px"><?= csrf_field() ?>
<p><a href="pruvodce.php">Průvodce nastavením</a></p>
<?= ares_box(['name' => 'org', 'ico' => 'ico', 'dic' => 'dic', 'addr' => 'address', 'court' => 'court', 'signer' => 'signer_name', 'signer_role' => 'signer_role'], true) ?>
<?php foreach ($labels as $k => $t) echo '<label>' . h($t) . '</label><input name="' . $k . '" value="' . h(setting($k)) . '" style="width:100%">'; ?>
<label>Logo na fakturách (PNG / JPG / SVG, do 1 MB)</label>
<?php if (logo_uri()) echo '<p><img src="' . logo_uri() . '" style="max-height:64px;background:#fff;padding:4px;border:1px solid var(--ln)"> <label style="display:inline"><input type="checkbox" name="logo_del" value="1"> smazat logo</label></p>'; ?>
<input type="file" name="logo" accept=".png,.jpg,.jpeg,.svg">
<p class="mu">IBAN se pro QR platbu počítá sám z čísla účtu, vyplňuj ho jen když chceš jiný.</p>
<p><button>Uložit</button></p></form>
<p><a href="posta.php">Odesílání e-mailů</a> – schránka, zkušební e-mail, pravidelné faktury</p>
<p><a href="2fa.php">Dvoufázové ověření (2FA)</a> – <?= totp_secret() !== '' ? 'zapnuto' : 'vypnuto' ?></p>
<p><a href="password.php">Změna hesla</a></p>
<h3>Účty</h3>
<p class="mu">Číslo účtu zadej bez kódu banky (ten je v nastavení výše). Import z banky páruje platby podle tohoto čísla. Účet, na kterém už jsou záznamy, nejde smazat. „Pokladna" zaškrtni u hotovosti – v Ročním přehledu se počítá do hotovosti, ne do bankovních účtů, a číslo účtu u ní vyplňovat nemusíš (hotovost žádné nemá). U bankovního účtu je číslo povinné.</p>
<?php foreach (accounts() as $a) echo '<form id="acc' . (int)$a['id'] . '" method="post">' . csrf_field() . '<input type="hidden" name="acc_id" value="' . (int)$a['id'] . '"></form>'; ?>
<form id="accnew" method="post"><?= csrf_field() ?></form>
<table><tr><th>Název</th><th>Číslo</th><th>Pokladna</th><th></th></tr>
<?php foreach (accounts() as $a): $f = 'acc' . (int)$a['id']; ?><tr>
<td><input form="<?= $f ?>" name="acc_name" value="<?= h($a['name']) ?>"></td><td><input form="<?= $f ?>" name="acc_number" value="<?= h($a['number']) ?>"></td>
<td><input form="<?= $f ?>" type="checkbox" name="acc_cash" value="1"<?= acc_is_cash((int)$a['id']) ? ' checked' : '' ?>></td>
<td><button form="<?= $f ?>" name="acc_action" value="save">Uložit</button> <button form="<?= $f ?>" name="acc_action" value="del" onclick="return confirm('Smazat účet?')">Smazat</button></td></tr><?php endforeach; ?>
<tr><td><input form="accnew" name="acc_name" placeholder="např. Pokladna"></td><td><input form="accnew" name="acc_number" placeholder="123456789"></td><td><input form="accnew" type="checkbox" name="acc_cash" value="1"></td><td><button form="accnew" name="acc_action" value="add">Přidat účet</button></td></tr></table>
<?php foot();
