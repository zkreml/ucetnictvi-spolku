<?php
// Test připojení k databázi z prohlížeče a nastavení pošty. Potřebuje MySQL/MariaDB s prázdnou databází:
//   UCTO_TEST_DB=ucto_test UCTO_TEST_USER=test UCTO_TEST_PASS=test php tests/instalace_test.php
$db = getenv('UCTO_TEST_DB'); if (!$db) { echo "Přeskočeno, není nastavená UCTO_TEST_DB.\n"; exit(0); }
$user = getenv('UCTO_TEST_USER'); $pass = getenv('UCTO_TEST_PASS'); $host = getenv('UCTO_TEST_HOST') ?: '127.0.0.1';
$t = sys_get_temp_dir() . '/ucto-inst-' . getmypid(); mkdir($t);
foreach (['public', 'tests', 'vendor'] as $d) if (is_dir(__DIR__ . "/../$d")) exec('cp -r ' . escapeshellarg(__DIR__ . "/../$d") . ' ' . escapeshellarg("$t/$d"));
@unlink("$t/public/config.local.php"); putenv('UCTO_DSN');
$fail = 0; $n = 0; function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
$page = fn(string $env, string ...$a) => (string)shell_exec($env . ' php ' . escapeshellarg("$t/tests/page.php") . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1');
$inst = fn(array $d) => $page('', 'instalace.php', 'post=' . json_encode($d + ['host' => $host, 'name' => $db, 'user' => $user, 'pass' => $pass]));
$pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($pdo->query('SHOW TABLES')->fetch()) { echo "Databáze $db není prázdná, končím.\n"; exit(1); }
$cfg = "$t/config.local.php";

echo "databáze…\n";
ok(str_contains($page('', 'instalace.php'), 'Připojit a pokračovat'), 'formulář se vykreslí bez databáze');
ok(str_contains($inst(['pass' => 'spatne']), 'jméno nebo heslo') && !is_file($cfg), 'špatné heslo');
ok(preg_match('/neexistuje|nemá k téhle/', $inst(['name' => 'neni_tu'])) === 1, 'neexistující databáze');
ok(str_contains($inst(['host' => 'x;dbname=mysql']), 'správný tvar'), 'podstrčené parametry v adrese');
ok(str_contains($inst(['host' => '127.0.0.1:1']), 'nejde připojit'), 'špatný port');
$pdo->exec('CREATE TABLE wp_posts (id INT)'); ok(str_contains($inst([]), 'jiné aplikace') && !is_file($cfg), 'databáze jiné aplikace'); $pdo->exec('DROP TABLE wp_posts');
$inst([]);
clearstatcache(); ok(is_file($cfg) && (fileperms($cfg) & 0777) === 0600, 'nastavení se uložilo mimo web s právy 600');
ok((bool)$pdo->query("SHOW TABLES LIKE 'entries'")->fetch(), 'tabulky se vytvořily');
$before = file_get_contents($cfg); $inst(['name' => 'jina']); ok(file_get_contents($cfg) === $before, 'hotovou instalaci už nejde přepsat');

echo "kontrola zůstatku na MySQL…\n";
$pdo->exec("INSERT INTO users (id, username, pw) VALUES (1, 'test', 'x')");
$pdo->exec("INSERT INTO accounts (id, name, number) VALUES (1, 'Účet', '2000145399')");
$pdo->exec("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('2025-12-29', '', 'a', 1, 150, 0, 'hlavni', 'dar', 0), ('2025-12-29', '', 'b', 1, 600, 0, 'hlavni', 'dar', 0)");
$zc = function (string $d, string $a) use ($page) { $page('', 'zustatky.php', 'post=' . json_encode(['check' => 1, 'acc' => 1, 'date' => $d, 'amount' => $a])); return $page('', 'zustatky.php'); };
$o = $zc('2025-11-30', '750'); ok(str_contains($o, 'Nespletl sis datum') && str_contains($o, '29. 12. 2025') && str_contains($o, '</html>') && !str_contains($o, 'počáteční stav.</div>'), 'zůstatek ke špatnému dni pozná datum');
$page('', 'zustatky.php', 'post=' . json_encode(['move' => (int)$pdo->query('SELECT id FROM balances')->fetchColumn(), 'date' => '2025-12-29']));
$o = $page('', 'zustatky.php'); ok(str_contains($o, '<b>sedí</b>') && !str_contains($o, 'nesedí'), 'oprava data jedním klikem');
$pdo->exec('DELETE FROM balances'); $o = $zc('2025-12-31', '150'); ok(str_contains($o, 'v deníku navíc') && str_contains($o, '</html>'), 'nesedící zůstatek ukáže příčinu');
$pdo->exec('DELETE FROM balances'); $o = $zc('2025-12-31', '750'); ok(str_contains($o, '<b>sedí</b>'), 'správný zůstatek sedí');
foreach (['index.php', 'entry.php', 'report.php', 'invoices.php', 'vypisy.php', 'uzaverka.php', 'dary.php', 'recurring.php', 'contacts.php', 'settings.php', 'stripe.php'] as $x) ok(str_contains($page('', $x), '</html>'), "$x se na MySQL vykreslí celá");

echo "pošta…\n";
$post = fn(array $d, string $env = '') => $page($env, 'posta.php', 'post=' . json_encode($d));
$smtp = function () use ($t) { clearstatcache(); return is_file("$t/smtp.php") ? require "$t/smtp.php" : null; };
$m = ['save' => 1, 'host' => 'smtp.priklad.cz', 'port' => 587, 'secure' => 'tls', 'user' => 'a@priklad.cz', 'pass' => "taj'né\\", 'from' => ''];
$o = $post($m); ok(($smtp()['pass'] ?? '') === "taj'né\\" && $smtp()['from'] === 'a@priklad.cz' && !str_contains($o, "taj&#039;né"), 'schránka se uložila a heslo se nevypisuje');
$post(['pass' => '', 'port' => 465, 'secure' => 'ssl'] + $m); ok($smtp()['pass'] === "taj'né\\" && $smtp()['port'] === 465, 'prázdné heslo nechá původní');
$o = $post(['pass' => '', 'host' => 'cizi.priklad.cz'] + $m); ok(str_contains($o, 'Vyplň heslo') && $smtp()['host'] === 'smtp.priklad.cz', 'uložené heslo se nepoužije pro jiný server');
$post(['del' => 1]); ok($smtp() === null, 'nastavení jde smazat');
$o = $page('CLOUDRON_MAIL_SMTP_SERVER=mail CLOUDRON_MAIL_FROM=ucto@priklad.cz', 'posta.php'); ok(str_contains($o, 'Cloudron') && str_contains($o, 'ucto@priklad.cz'), 'Cloudron se pozná sám');
if (is_dir("$t/vendor/phpmailer")) { $post(['host' => '127.0.0.1', 'port' => 1, 'secure' => 'none'] + $m); ok(str_contains($post(['test' => 1, 'to' => 'b@priklad.cz']), 'nejde připojit'), 'nedostupný server má srozumitelnou hlášku'); }

foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $x) $pdo->exec("DROP TABLE `$x`");
exec('rm -rf ' . escapeshellarg($t)); echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
