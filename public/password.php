<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $err = ''; $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $old = (string)($_POST['old'] ?? ''); $new = (string)($_POST['new'] ?? ''); $code = (string)($_POST['code'] ?? '');
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$_SESSION['uid']]); $u = $st->fetch();
    if (!$u || !password_verify($old, $u['pw'])) { sleep(1); $err = 'Staré heslo nesedí.'; }
    elseif (strlen($new) < 12) $err = 'Nové heslo musí mít aspoň 12 znaků.';
    elseif (totp_secret() !== '' && !totp_verify(totp_secret(), $code)) { sleep(1); $err = 'Kód z 2FA nesedí.'; }
    else {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $newVer = (int)$u['sess_ver'] + 1;
        $pdo->prepare('UPDATE users SET pw = ?, sess_ver = ? WHERE id = ?')->execute([password_hash($new, $algo), $newVer, $u['id']]);
        session_regenerate_id(true); $_SESSION['sess_ver'] = $newVer;   // tahle relace zůstává přihlášená, všechny ostatní se tím odhlásí
        $msg = 'Heslo bylo změněno. Ostatní přihlášení (jiné prohlížeče/zařízení) byla odhlášena.';
    }
}
head('Změna hesla');
if ($msg) echo '<div class="msg">' . h($msg) . '</div>';
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
?>
<form method="post" style="max-width:340px"><?= csrf_field() ?>
<label>Staré heslo</label><input name="old" type="password" autocomplete="current-password" required autofocus>
<label>Nové heslo (aspoň 12 znaků)</label><input name="new" type="password" autocomplete="new-password" minlength="12" required>
<?php if (totp_secret() !== ''): ?><label>Kód z 2FA</label><input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="7" required><?php endif; ?>
<p><button>Změnit heslo</button></p></form>
<?php foot();
