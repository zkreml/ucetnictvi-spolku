<?php
require __DIR__ . '/lib.php';
$pdo = db();
if (isset($_GET['out'])) { $_SESSION = []; session_destroy(); header('Location: login.php'); exit; }
$n = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$err = ''; $ip = client_ip();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $u = trim($_POST['username'] ?? ''); $pw = (string)($_POST['password'] ?? '');
    if ($n === 0) {
        if ($u === '' || strlen($pw) < 12) $err = 'Uživatel nesmí být prázdný a heslo musí mít aspoň 12 znaků.';
        else {
            $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
            $pdo->prepare('INSERT INTO users (username, pw) VALUES (?, ?)')->execute([$u, password_hash($pw, $algo)]);
            session_regenerate_id(true); $_SESSION['uid'] = (int)$pdo->lastInsertId(); $_SESSION['sess_ver'] = 0; header('Location: pruvodce.php'); exit;
        }
    } elseif (isset($_POST['code'])) {
        $p = $_SESSION['pre2fa'] ?? null;
        if (!$p || time() - $p['t'] > 300) { unset($_SESSION['pre2fa']); $err = 'Platnost vypršela, přihlas se znovu.'; }
        else {
            $wait = max(login_wait('2fa_user', $p['u']), login_wait('2fa_ip', $ip));
            if ($wait > 0) $err = 'Příliš mnoho pokusů, zkus to za ' . max(1, (int)ceil($wait / 60)) . ' min.';
            elseif (totp_verify(totp_secret(), (string)$_POST['code'])) {
                login_clear('2fa_user', $p['u']);
                session_regenerate_id(true); $_SESSION['uid'] = (int)$p['uid']; $_SESSION['sess_ver'] = (int)$p['sv']; unset($_SESSION['pre2fa']); header('Location: index.php'); exit;
            } else {
                login_fail('2fa_user', $p['u']); login_fail('2fa_ip', $ip);
                sleep(1); $err = 'Špatný kód.';
            }
        }
    } else {
        $uKey = mb_strtolower($u);
        // jméno zná kdokoliv, proto má pw_user nízký strop (60 s) – jinak by šlo majitele blokovat až 15 minut jen podle jména
        $wait = max(login_wait('pw_user', $uKey, 60), login_wait('pw_ip', $ip));
        if ($wait > 0) { sleep(1); $err = 'Příliš mnoho pokusů, zkus to za ' . max(1, (int)ceil($wait / 60)) . ' min.'; }
        else {
            $st = $pdo->prepare('SELECT * FROM users WHERE username = ?'); $st->execute([$u]); $r = $st->fetch();
            $okPw = password_verify($pw, $r['pw'] ?? fake_pw_hash());   // i pro neexistujícího uživatele se ověří proti (falešnému) hashi stejně dlouho
            if ($r && $okPw) {
                login_clear('pw_user', $uKey);
                if (totp_secret() !== '') { session_regenerate_id(true); $_SESSION['pre2fa'] = ['uid' => (int)$r['id'], 'u' => $uKey, 'sv' => (int)$r['sess_ver'], 't' => time()]; }
                else { session_regenerate_id(true); $_SESSION['uid'] = (int)$r['id']; $_SESSION['sess_ver'] = (int)$r['sess_ver']; header('Location: index.php'); exit; }
            } else {
                login_fail('pw_user', $uKey); login_fail('pw_ip', $ip);
                sleep(1); $err = 'Špatné jméno nebo heslo.';
            }
        }
    }
}
$step2 = !empty($_SESSION['pre2fa']) && empty($_SESSION['uid']);
head($n === 0 ? 'První spuštění – vytvoř účet' : 'Přihlášení');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if ($step2): ?>
<form method="post" style="max-width:340px"><?= csrf_field() ?>
<label>Kód z ověřovací aplikace (6 číslic)</label><input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required autofocus>
<p><button>Ověřit</button> <a href="login.php?out=1">zrušit</a></p></form>
<?php foot(); exit; endif; ?>
<form method="post" style="max-width:340px"><?= csrf_field() ?>
<label>Uživatel</label><input name="username" required autofocus>
<label>Heslo<?= $n === 0 ? ' (min. 12 znaků)' : '' ?></label><input name="password" type="password" required>
<p><button><?= $n === 0 ? 'Vytvořit účet' : 'Přihlásit' ?></button></p></form>
<?php foot();
