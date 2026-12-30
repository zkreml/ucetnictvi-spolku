<?php
// Bezpečnostní testy:  php tests/security_test.php
// Pokrývá: omezení pokusů o přihlášení (heslo i 2FA kód) v databázi, CSRF, CSV injection, bezpečnostní hlavičky,
// změnu hesla a odhlášení ostatních relací.
$db = sys_get_temp_dir() . '/ucto-security-' . getmypid() . '.db'; @unlink($db);
putenv('UCTO_DSN=sqlite:' . $db);
$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
// sess=LABEL je logická relace (jako jeden prohlížeč); login.php/password.php při přihlášení nebo změně hesla
// volají session_regenerate_id(), takže skutečné ID relace se v průběhu mění – tahle mapa to sleduje stejně,
// jako by si to přepsala cookie v prohlížeči.
$sessIds = [];
function page(string ...$a): string {
    global $sessIds;
    $label = null;
    foreach ($a as $i => $arg) if (str_starts_with($arg, 'sess=')) { $label = substr($arg, 5); $a[$i] = 'sess=' . ($sessIds[$label] ?? ($sessIds[$label] = bin2hex(random_bytes(8)))); break; }
    $cmd = 'php ' . escapeshellarg(__DIR__ . '/login_page.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1';
    $o = (string)shell_exec($cmd);
    if ($label !== null && preg_match('/\n---SESSID:([A-Za-z0-9,-]+)---/', $o, $m)) { $sessIds[$label] = $m[1]; $o = str_replace($m[0], '', $o); }
    return $o;
}
function csvsafe(string $v): string { return (string)shell_exec('php ' . escapeshellarg(__DIR__ . '/csv_check.php') . ' ' . escapeshellarg($v) . ' 2>&1'); }
$pdo = null; $q = function (string $sql, array $p = []) use (&$pdo, $db) { $pdo ??= new PDO('sqlite:' . $db); $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };
function totp_now_b32dec(string $s): string { $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s))) as $c) $bits .= str_pad(decbin(strpos($a, $c)), 5, '0', STR_PAD_LEFT); $o = ''; foreach (str_split($bits, 8) as $c) if (strlen($c) === 8) $o .= chr(bindec($c)); return $o; }
function totp_now(string $secret): string {
    $step = intdiv(time(), 30);
    $h = hash_hmac('sha1', pack('N2', 0, $step), totp_now_b32dec($secret), true); $o = ord($h[19]) & 15;
    $v = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($v % 1000000), 6, '0', STR_PAD_LEFT);
}

echo "init (založí tabulky)…\n";
page('login.php');   // GET bez uživatelů – jen založí tabulky přes lib.php
ok(count($q('SELECT * FROM users')) === 0, 'zatím žádný uživatel');

echo "první spuštění: založení účtu…\n";
$o = page('login.php', 'sess=S0', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
ok(count($q('SELECT * FROM users')) === 1, 'účet se založil');

echo "CSRF: chybějící nebo prázdný token se odmítne…\n";
$o = page('login.php', 'sess=X1', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']), 'nocsrf=1');
ok(trim($o) === 'Neplatný CSRF token.', 'chybějící token se odmítne');
$o = page('login.php', 'sess=X2', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1', 'csrf' => '']), 'nocsrf=1');
ok(trim($o) === 'Neplatný CSRF token.', 'prázdný token se odmítne (i když session token náhodou taky neexistuje)');

echo "neexistující uživatel: stejná chyba jako špatné heslo, žádný pád…\n";
$o = page('login.php', 'sess=D1', 'post=' . json_encode(['username' => 'ghost', 'password' => 'whatever-1234']));
ok(str_contains($o, 'Špatné jméno nebo heslo.') && !preg_match('/Warning|Notice|Fatal|Deprecated/', $o), 'neexistující účet hlásí stejnou chybu bez varování (ověří se proti falešnému hashi)');
ok((int)($q("SELECT COUNT(*) c FROM login_fails WHERE kind='pw_user' AND ident='ghost'")[0]['c'] ?? 0) === 1, 'i pokus na neexistující účet se počítá do omezení');

echo "5 chyb hesla → i správné heslo musí počkat…\n";
$q('DELETE FROM login_fails');
for ($i = 1; $i <= 5; $i++) {
    $o = page('login.php', 'sess=B' . $i, 'post=' . json_encode(['username' => 'alice', 'password' => 'wrong-password-xx']));
    ok(str_contains($o, 'Špatné jméno nebo heslo.'), "pokus $i se špatným heslem hlásí chybu");
}
ok((int)($q("SELECT COUNT(*) c FROM login_fails WHERE kind='pw_user' AND ident='alice'")[0]['c'] ?? 0) === 5, '5 chyb u uživatele se zapsalo do databáze (ne do session)');
$o = page('login.php', 'sess=B6', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
ok(str_contains($o, 'Příliš mnoho pokusů'), 'po 5 chybách musí počkat i se správným heslem');
ok(!str_contains($o, 'Staré heslo'), 'nedošlo k přihlášení ani k žádné jiné stránce');

echo "narůstající čekání: u jména (pw_user) strop 60 s, u IP a 2FA kódu 15 minut…\n";
function waitcheck(string $kind, string $ident, int $cap = 900): int {
    return (int)shell_exec('php ' . escapeshellarg(__DIR__ . '/login_wait_check.php') . ' ' . escapeshellarg($kind) . ' ' . escapeshellarg($ident) . ' ' . escapeshellarg((string)$cap) . ' 2>&1');
}
// porovnání s toleranci 1 s – mezi vložením poslední chyby a dotazem na čekání může uplynout vteřina
$close = fn(int $a, int $b) => abs($a - $b) <= 1;
$q('DELETE FROM login_fails');
foreach ([5 => 15, 9 => 60, 20 => 60] as $cnt => $expSec) {
    $uname = 'growu' . $cnt;
    $t = time(); for ($i = 0; $i < $cnt; $i++) $q("INSERT INTO login_fails (kind, ident, created_at) VALUES ('pw_user', ?, ?)", [$uname, $t]);
    ok($close(waitcheck('pw_user', $uname, 60), $expSec), "pw_user (strop 60 s) po $cnt chybách čeká $expSec s");
}
foreach ([5 => 15, 9 => 240, 20 => 900] as $cnt => $expSec) {
    $ipx = '203.0.113.' . $cnt;
    $t = time(); for ($i = 0; $i < $cnt; $i++) $q("INSERT INTO login_fails (kind, ident, created_at) VALUES ('pw_ip', ?, ?)", [$ipx, $t]);
    ok($close(waitcheck('pw_ip', $ipx), $expSec), "pw_ip (strop 15 min) po $cnt chybách čeká $expSec s");
}
$q('DELETE FROM login_fails');
$capName = 'kdokolivzname' . bin2hex(random_bytes(4));
for ($i = 0; $i < 30; $i++) $q("INSERT INTO login_fails (kind, ident, created_at) VALUES ('pw_user', ?, ?)", [$capName, time()]);
$o = page('login.php', 'sess=CAP1', 'post=' . json_encode(['username' => $capName, 'password' => 'cokoliv-1234567']));
ok(str_contains($o, 'zkus to za 1 min'), 'login.php opravdu používá pro jméno nízký strop (60 s), ne 15 minut jako pro IP');

echo "staré chyby (> 24 h) se nepočítají – účet nejde zamknout natrvalo…\n";
$q('DELETE FROM login_fails');
for ($i = 0; $i < 20; $i++) $q("INSERT INTO login_fails (kind, ident, created_at) VALUES ('pw_user', 'alice', ?)", [time() - 90000]);
$o = page('login.php', 'sess=C1', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
ok(!str_contains($o, 'Příliš mnoho pokusů'), 'chyby starší než 24 h se ignorují, přihlášení projde');

echo "2FA kód: taky se omezuje v databázi, podle jména i IP…\n";
$q('DELETE FROM login_fails');
$secret = 'JBSWY3DPEHPK3PXP';
$q("INSERT INTO settings (k, v) VALUES ('totp_secret', ?)", [$secret]);
$o = page('login.php', 'sess=E1', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
ok(str_contains($o, 'Kód z ověřovací aplikace'), 'po zapnutém 2FA se žádá kód');
for ($i = 1; $i <= 5; $i++) {
    $o = page('login.php', 'sess=E1', 'post=' . json_encode(['code' => '000000']));
    ok(str_contains($o, 'Špatný kód.'), "pokus $i se špatným kódem hlásí chybu");
}
ok((int)($q("SELECT COUNT(*) c FROM login_fails WHERE kind='2fa_user' AND ident='alice'")[0]['c'] ?? 0) === 5, '5 chyb kódu se zapsalo do databáze');
$code = totp_now($secret);
$o = page('login.php', 'sess=E1', 'post=' . json_encode(['code' => $code]));
ok(str_contains($o, 'Příliš mnoho pokusů'), 'po 5 chybách musí počkat i se správným kódem');
$q("DELETE FROM login_fails WHERE kind LIKE '2fa%'");
$code = totp_now($secret);
$o = page('login.php', 'sess=E1', 'post=' . json_encode(['code' => $code]));
ok(!str_contains($o, 'Špatný') && !str_contains($o, 'Příliš'), 'po smazání starých chyb jde zadat správný kód a přihlásit se');
$q("DELETE FROM settings WHERE k IN ('totp_secret', 'totp_last')");   // 2FA zase vypnout, ať nepřekáží dalším testům

echo "změna hesla odhlásí ostatní relace…\n";
$q('DELETE FROM login_fails');
$o = page('login.php', 'sess=F1', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
$o = page('login.php', 'sess=F2', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1']));
ok(str_contains(page('password.php', 'sess=F1'), 'Staré heslo'), 'relace F1 je přihlášená');
ok(str_contains(page('password.php', 'sess=F2'), 'Staré heslo'), 'relace F2 je přihlášená (jiné zařízení)');
$o = page('password.php', 'sess=F1', 'post=' . json_encode(['old' => 'correct-horse-1', 'new' => 'novy-tajny-heslo-1']));
ok(str_contains($o, 'Heslo bylo změněno'), 'heslo se změnilo');
ok(str_contains(page('password.php', 'sess=F1'), 'Staré heslo'), 'relace F1 (ve které se heslo měnilo) zůstává přihlášená');
ok(!str_contains(page('password.php', 'sess=F2'), 'Staré heslo'), 'relace F2 byla po změně hesla odhlášena');
$q('DELETE FROM login_fails');
ok(str_contains(page('login.php', 'sess=F3', 'post=' . json_encode(['username' => 'alice', 'password' => 'correct-horse-1'])), 'Špatné jméno nebo heslo.'), 'staré heslo už neplatí');
ok(!str_contains(page('login.php', 'sess=F4', 'post=' . json_encode(['username' => 'alice', 'password' => 'novy-tajny-heslo-1'])), 'Špatné'), 'nové heslo funguje');

echo "moc dlouhé jméno (>190 znaků) se zkrátí, nespadne a pořád jde spárovat se stejnými chybami…\n";
$q('DELETE FROM login_fails');
$longName = str_repeat('x', 300);
for ($i = 1; $i <= 5; $i++) {
    $o = page('login.php', 'sess=LN' . $i, 'post=' . json_encode(['username' => $longName, 'password' => 'wrong-password-xx']));
    ok(str_contains($o, 'Špatné jméno nebo heslo.') && !preg_match('/Warning|Notice|Fatal|Deprecated/', $o), "pokus $i s dlouhým jménem neshodí appku");
}
$rows = $q("SELECT ident FROM login_fails WHERE kind = 'pw_user' AND ident LIKE 'xxx%'");
ok(count($rows) === 5, 'všech 5 chyb s dlouhým jménem se zapsalo');
$tooLong = false; foreach ($rows as $r) if (mb_strlen($r['ident']) > 190) $tooLong = true;
ok(!$tooLong, 'uložený ident není delší než sloupec (190 znaků)');
$o = page('login.php', 'sess=LN6', 'post=' . json_encode(['username' => $longName, 'password' => 'cokoliv-1234567']));
ok(str_contains($o, 'Příliš mnoho pokusů'), 'dlouhé jméno se i po zkrácení správně spáruje se svými staršími chybami a omezení platí');

echo "bezpečnostní hlavičky…\n";
// CLI nemá skutečné HTTP hlavičky (headers_list() je v CLI SAPI vždy prázdné), proto se ověřuje přímo
// seznam, který lib.php posílá přes header() na úplně každé stránce (viz security_headers()).
$hdrs = (array)json_decode((string)shell_exec('php -r ' . escapeshellarg('ini_set("session.save_path", sys_get_temp_dir()); require "' . __DIR__ . '/../public/lib.php"; echo json_encode(security_headers());')), true);
ok(in_array('X-Frame-Options: DENY', $hdrs, true), 'X-Frame-Options: DENY');
$csp = implode(' ', $hdrs);
ok(str_contains($csp, 'Content-Security-Policy:') && str_contains($csp, "frame-ancestors 'none'") && str_contains($csp, "base-uri 'self'") && str_contains($csp, "object-src 'none'"), 'CSP: frame-ancestors, base-uri, object-src');
ok(in_array('X-Content-Type-Options: nosniff', $hdrs, true), 'X-Content-Type-Options: nosniff');

echo "CSV export: ochrana proti formula injection, čísla a data beze změny…\n";
ok(csvsafe('=1+1') === "'=1+1", 'text začínající = se ošetří');
ok(csvsafe('+cmd|calc') === "'+cmd|calc", 'text začínající + se ošetří');
ok(csvsafe('@SUM(A1)') === "'@SUM(A1)", 'text začínající @ se ošetří');
ok(csvsafe("\tzlo") === "'\tzlo", 'text začínající tabulátorem se ošetří');
ok(csvsafe("\rzlo") === "'\rzlo", 'text začínající CR se ošetří');
ok(csvsafe('-nejakytext') === "'-nejakytext", 'text začínající pomlčkou (není to číslo) se ošetří');
ok(csvsafe('-50,00') === '-50,00', 'záporné číslo s čárkou zůstává beze změny');
ok(csvsafe('-50.00') === '-50.00', 'záporné číslo s tečkou zůstává beze změny');
ok(csvsafe('1234,56') === '1234,56', 'kladné číslo zůstává beze změny');
ok(csvsafe('2026-12-30') === '2026-12-30', 'datum RRRR-MM-DD zůstává beze změny');
ok(csvsafe('30.12.2026') === '30.12.2026', 'datum D.M.RRRR zůstává beze změny');
ok(csvsafe('Normální popis') === 'Normální popis', 'běžný text se nemění');
ok(csvsafe('') === '', 'prázdná buňka zůstává prázdná');

echo "client_ip(): hlavičce X-Forwarded-For se věří jen od vlastního proxy, bere se poslední adresa…\n";
function ipcheck(string $remote, string $xff, string $proxyEnv = ''): string {
    return (string)shell_exec('php ' . escapeshellarg(__DIR__ . '/client_ip_check.php') . ' ' . escapeshellarg($remote) . ' ' . escapeshellarg($xff) . ' ' . escapeshellarg($proxyEnv) . ' 2>&1');
}
ok(ipcheck('10.0.0.5', '203.0.113.9', '10.0.0.5') === '203.0.113.9', 'přes vlastní proxy se vezme adresa z X-Forwarded-For');
ok(ipcheck('203.0.113.50', '10.0.0.1', '10.0.0.5') === '203.0.113.50', 'přímý přístup s podvrženou hlavičkou se ignoruje (REMOTE_ADDR není proxy)');
ok(ipcheck('10.0.0.5', '198.51.100.1, 198.51.100.2, 203.0.113.77', '10.0.0.5') === '203.0.113.77', 'z víc adres v hlavičce se bere ta poslední, ne první (tu si návštěvník vymyslí)');
ok(ipcheck('10.0.0.5', 'neplatna-adresa, taky-neplatna', '10.0.0.5') === '10.0.0.5', 'nesmyslná hlavička se zahodí, vrátí se REMOTE_ADDR');
ok(ipcheck('203.0.113.50', '203.0.113.77', '') === '203.0.113.50', 'bez nastaveného CLOUDRON_PROXY_IP se hlavička nikdy nepoužije');

@unlink($db);
echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
