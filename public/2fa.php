<?php
require __DIR__ . '/lib.php'; require_login();
$cur = totp_secret(); $msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if ($cur === '') {
        $new = (string)($_SESSION['totp_new'] ?? '');
        if ($new !== '' && totp_verify($new, (string)($_POST['code'] ?? ''), false)) { db_set('totp_secret', $new); db_set('totp_last', (string)intdiv(time(), 30)); unset($_SESSION['totp_new']); $cur = $new; $msg = '2FA je zapnuté. Příště se zadává kód při přihlášení.'; }
        else $err = 'Kód nesedí, zkus to znovu.';
    } elseif (!empty($_POST['disable'])) {
        if (totp_verify($cur, (string)($_POST['code'] ?? ''))) { db_set('totp_secret', ''); db_set('totp_last', ''); $cur = ''; $msg = '2FA vypnuto.'; }
        else $err = 'Kód nesedí.';
    }
}
head('Dvoufázové ověření (2FA)');
if ($msg) echo '<div class="msg">' . h($msg) . '</div>';
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if ($cur === '') {
    $_SESSION['totp_new'] = $_SESSION['totp_new'] ?? b32enc(random_bytes(20)); $sec = $_SESSION['totp_new'];
    $uri = 'otpauth://totp/' . rawurlencode(setting('org') ?: 'Účetnictví spolku') . '?secret=' . $sec . '&issuer=' . rawurlencode(setting('org') ?: 'Účetnictví spolku');
    $qr = function_exists('qr_svg_uri') ? qr_svg_uri($uri) : '';
    ?>
<p>2FA je <b>vypnuté</b>. Naskenuj QR kód v ověřovací aplikaci (Aegis, FreeOTP, Google Authenticator, …) nebo zadej klíč ručně, pak opiš 6místný kód.</p>
<?php if ($qr) echo '<p><img src="' . $qr . '" alt="QR" style="width:220px;background:#fff;padding:6px"></p>'; ?>
<p>Klíč: <code><?= h(trim(chunk_split($sec, 4, ' '))) ?></code></p>
<form method="post" style="max-width:340px"><?= csrf_field() ?>
<label>Kód z aplikace</label><input name="code" inputmode="numeric" autocomplete="off" maxlength="7" required>
<p><button>Zapnout 2FA</button></p></form>
<?php } else { ?>
<p>2FA je <b>zapnuté</b>.</p>
<form method="post" style="max-width:340px"><?= csrf_field() ?><input type="hidden" name="disable" value="1">
<label>Pro vypnutí zadej aktuální kód</label><input name="code" inputmode="numeric" autocomplete="off" maxlength="7" required>
<p><button>Vypnout 2FA</button></p></form>
<p class="mu">Ztracený telefon: v terminálu Cloudronu spusť<br><code>mysql -h$CLOUDRON_MYSQL_HOST -u$CLOUDRON_MYSQL_USERNAME -p$CLOUDRON_MYSQL_PASSWORD $CLOUDRON_MYSQL_DATABASE -e "DELETE FROM settings WHERE k IN ('totp_secret','totp_last')"</code></p>
<?php }
foot();
