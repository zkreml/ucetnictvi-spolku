<?php
// Nastavení odchozí pošty a zkušební e-mail.
require __DIR__ . '/lib.php'; require_once __DIR__ . '/mailer.php'; require_login();
$err = ''; $ok = ''; $v = fn(string $k) => trim((string)($_POST[$k] ?? '')); $own = smtp_own();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['save'])) {
        $pass = (string)($_POST['pass'] ?? '');
        // uložené heslo se použije znovu jen pro stejný server a schránku, jinam se nikdy nepošle
        if ($pass === '' && $own && $own['host'] === $v('host') && $own['user'] === $v('user')) $pass = (string)$own['pass'];
        $c = ['host' => $v('host'), 'port' => (int)$v('port'), 'secure' => $v('secure'), 'user' => $v('user'), 'pass' => $pass, 'from' => $v('from') ?: $v('user')];
        if (!preg_match('/^[A-Za-z0-9.-]+$/', $c['host'])) $err = 'Vyplň adresu serveru, např. smtp.seznam.cz.';
        elseif ($c['port'] < 1 || $c['port'] > 65535) $err = 'Port musí být číslo, obvykle 587 nebo 465.';
        elseif (!in_array($c['secure'], ['tls', 'ssl', 'none'], true)) $err = 'Vyber zabezpečení.';
        elseif (!filter_var($c['from'], FILTER_VALIDATE_EMAIL)) $err = 'Adresa odesílatele není platný e-mail.';
        elseif ($c['user'] !== '' && $pass === '') $err = 'Vyplň heslo schránky.';
        elseif (!save_config('smtp.php', $c)) $err = 'Nastavení nejde uložit: web nemá právo zápisu do složky ' . dirname(__DIR__) . '. Vytvoř smtp.php ručně podle smtp.sample.php.';
        else { $own = $c; $ok = 'Uloženo. Teď pošli zkušební e-mail.'; }
    } elseif (isset($_POST['del'])) {
        if (@unlink(__DIR__ . '/../smtp.php')) { $own = null; $ok = 'Nastavení schránky smazáno.'; } else $err = 'Soubor smtp.php nejde smazat.';
    } elseif (isset($_POST['test'])) {
        if (!filter_var($v('to'), FILTER_VALIDATE_EMAIL)) $err = 'Zadej platnou adresu, kam zkoušku poslat.';
        else try {
            if (send_mail($v('to'), 'Zkušební e-mail z účetnictví', "Dobrý den,\n\ntohle je zkouška odesílání z účetnictví spolku " . setting('org') . ".\nPokud zpráva dorazila, faktury půjdou odesílat.\n"))
                $ok = 'Server zprávu přijal. Zkontroluj, že na ' . $v('to') . ' opravdu dorazila, případně se podívej do spamu.';
            else $err = 'Server poštu neodeslal. Vyplň vlastní schránku.';
        } catch (RuntimeException $e) { $err = mail_error($e->getMessage()); }
    }
}
$mode = $own ? 'own' : (smtp_cfg() ? 'cloudron' : 'php');
$f = fn(string $k, string $d = '') => h($err && isset($_POST['save']) ? $v($k) : (string)($own[$k] ?? $d));
head('Odesílání e-mailů');
if ($err) echo '<div class="msg err">' . h($err) . '</div>'; if ($ok) echo '<div class="msg">' . h($ok) . '</div>';
if (!mailer_available()) echo '<div class="msg err">Chybí knihovna PHPMailer (složka vendor). Použij hotový ZIP z vydání, nebo spusť <code>composer install --no-dev</code>.</div>';
?>
<div style="max-width:640px"><p><?= ['own' => 'Pošta odchází z vlastní schránky <b>' . h($own['from'] ?? '') . '</b>.',
    'cloudron' => 'Pošta odchází přes <b>Cloudron</b> z adresy <b>' . h(smtp_cfg()['from'] ?? '') . '</b>, nic nastavovat nemusíš. Adresu změníš v Cloudronu v nastavení téhle aplikace (Email).',
    'php' => 'Pošta zatím odchází přes server hostingu. To často končí ve spamu nebo nefunguje, lepší je vyplnit vlastní schránku.'][$mode] ?></p>
<form method="post" class="row"><?= csrf_field() ?><div><label for="to">Poslat zkoušku na</label><input id="to" name="to" type="email" required value="<?= h($v('to') ?: setting('email')) ?>"></div><div><button name="test" value="1">Poslat zkušební e-mail</button></div></form>
<?php if ($mode === 'cloudron' && !$err) echo '<details style="margin-top:16px"><summary>Použít místo toho vlastní schránku</summary>'; ?>
<h3>Vlastní schránka</h3>
<p class="mu">Údaje jsou stejné jako pro odchozí poštu v Thunderbirdu nebo Outlooku. Heslo se uloží na server mimo web a zpátky se nezobrazí. Některé služby (Gmail, Seznam) chtějí zvláštní heslo pro aplikace.</p>
<form method="post" autocomplete="off"><?= csrf_field() ?>
<label for="host">Server odchozí pošty (SMTP)</label><input id="host" name="host" value="<?= $f('host') ?>" placeholder="smtp.priklad.cz" required style="width:100%;box-sizing:border-box">
<div class="row"><div><label for="secure">Zabezpečení</label><select id="secure" name="secure"><?php $s = $err && isset($_POST['save']) ? $v('secure') : ($own['secure'] ?? 'tls'); foreach (['tls' => 'STARTTLS (port 587)', 'ssl' => 'SSL/TLS (port 465)', 'none' => 'žádné (jen vnitřní síť)'] as $k => $t) echo '<option value="' . $k . '"' . ($k === $s ? ' selected' : '') . '>' . $t . '</option>'; ?></select></div>
<div><label for="port">Port</label><input id="port" name="port" type="number" min="1" max="65535" value="<?= $f('port', '587') ?>" required></div></div>
<label for="user">Přihlašovací jméno (obvykle celý e-mail)</label><input id="user" name="user" value="<?= $f('user') ?>" autocomplete="off" style="width:100%;box-sizing:border-box">
<label for="pass">Heslo<?= $own ? ' (nech prázdné, pokud se nemění)' : '' ?></label><input id="pass" name="pass" type="password" autocomplete="new-password" style="width:100%;box-sizing:border-box">
<label for="from">Adresa odesílatele (prázdné = přihlašovací jméno)</label><input id="from" name="from" type="email" value="<?= $f('from') ?>" style="width:100%;box-sizing:border-box">
<p><button name="save" value="1">Uložit</button></p></form>
<?php if ($own): ?><form method="post"><?= csrf_field() ?><button class="lnk" name="del" value="1" onclick="return confirm('Smazat nastavení schránky?')">Smazat nastavení schránky</button></form><?php endif; ?>
<?php if ($mode === 'cloudron' && !$err) echo '</details>'; ?>
<script>document.getElementById('secure').onchange = function () { var p = document.getElementById('port'); if (this.value === 'ssl') p.value = 465; if (this.value === 'tls') p.value = 587; };</script>
<h3>Pravidelné faktury a upozornění</h3>
<p class="mu">Aby pravidelné faktury odcházely samy, přidej na serveru tuhle úlohu do cronu. Upozornění chodí na uvedenou adresu.</p>
<pre style="white-space:pre-wrap">0 7 * * * php <?= h(dirname(__DIR__)) ?>/cron_daily.php <?= h(setting('email') ?: 'tvuj@email.cz') ?></pre>
<p><a href="settings.php">Nastavení</a> · <a href="pruvodce.php?krok=4">Průvodce</a></p></div>
<?php foot();
