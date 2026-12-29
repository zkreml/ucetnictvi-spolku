<?php
// Připojení k databázi z prohlížeče. Funguje jen dokud aplikace žádnou databázi nastavenou nemá.
require __DIR__ . '/lib.php';
if (cfg()['dsn'] !== '') { header('Location: index.php'); exit; }
$err = ''; $manual = ''; $v = fn(string $k, string $d = '') => trim((string)($_POST[$k] ?? $d));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    [$host, $port] = array_pad(explode(':', $v('host'), 2), 2, '3306');
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $host) || !preg_match('/^\d{1,5}$/', $port)) $err = 'Server nemá správný tvar, zadej např. localhost nebo db.hosting.cz:3306.';
    elseif (!preg_match('/^[A-Za-z0-9_$-]+$/', $v('name'))) $err = 'Název databáze smí obsahovat jen písmena bez diakritiky, číslice, _ a -.';
    elseif ($v('user') === '') $err = 'Vyplň uživatele databáze.';
    else {
        $c = ['dsn' => "mysql:host=$host;port=$port;dbname=" . $v('name') . ';charset=utf8mb4', 'user' => $v('user'), 'pass' => (string)($_POST['pass'] ?? '')];
        try {
            $p = new PDO($c['dsn'], $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8]);
            $t = $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            if ($t && (!in_array('entries', $t, true) || !in_array('statements', $t, true))) $err = 'V téhle databázi už jsou tabulky jiné aplikace. Založ pro účetnictví samostatnou prázdnou databázi.';
            else {
                install($p);
                if (save_config('config.local.php', $c)) { header('Location: login.php'); exit; }
                $manual = config_php($c);
            }
        } catch (PDOException $e) {
            $n = (int)($e->errorInfo[1] ?? $e->getCode());
            $err = match (true) {
                $n === 1045 => 'Databáze odmítla jméno nebo heslo.',
                $n === 1044, $n === 1142 => 'Uživatel nemá k téhle databázi práva. Potřebuje i právo vytvářet tabulky.',
                $n === 1049 => 'Databáze s tímto názvem neexistuje. Nejdřív ji založ v administraci hostingu.',
                in_array($n, [2002, 2003, 2005, 2006], true) => 'Na databázový server se nejde připojit, zkontroluj jeho adresu.',
                default => 'Databáze vrátila chybu č. ' . $n . '.',
            };
        }
    }
}
head('Připojení k databázi');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if (!extension_loaded('pdo_mysql')) echo '<div class="msg err">V PHP chybí rozšíření pdo_mysql. Zapni ho v administraci hostingu.</div>';
if ($manual): ?>
<div class="msg err">Připojení funguje, ale web nemá právo zapsat nastavení. Vytvoř ručně soubor <code>config.local.php</code> vedle složky <code>public</code> s tímto obsahem (heslo doplň) a stránku obnov:</div>
<pre style="white-space:pre-wrap"><?= h($manual) ?></pre>
<?php foot(); exit; endif; ?>
<p class="mu" style="max-width:640px">Údaje najdeš v administraci hostingu u databáze MySQL / MariaDB. Použij samostatnou prázdnou databázi. Tabulky se vytvoří samy.</p>
<form method="post" style="max-width:420px" autocomplete="off"><?= csrf_field() ?>
<label for="host">Server</label><input id="host" name="host" value="<?= h($v('host', 'localhost')) ?>" required style="width:100%;box-sizing:border-box">
<label for="name">Název databáze</label><input id="name" name="name" value="<?= h($v('name')) ?>" required style="width:100%;box-sizing:border-box">
<label for="user">Uživatel</label><input id="user" name="user" value="<?= h($v('user')) ?>" required style="width:100%;box-sizing:border-box">
<label for="pass">Heslo</label><input id="pass" name="pass" type="password" autocomplete="new-password" style="width:100%;box-sizing:border-box">
<p><button>Připojit a pokračovat</button></p></form>
<?php foot();
