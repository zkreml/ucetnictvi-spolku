<?php
// Pomocník pro testy: spustí jednu stránku jako přihlášený uživatel.
//   php tests/page.php init
//   php tests/page.php <stránka.php> [post=json] [csv=cesta]
chdir(__DIR__ . '/../public');
$what = $argv[1] ?? '';
$_SERVER['SCRIPT_NAME'] = '/' . ($what === 'init' ? 'x.php' : $what); $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = 'test.local';
ini_set('session.save_path', sys_get_temp_dir());   // systémová složka nemusí být zapisovatelná
session_start(); $_SESSION['uid'] = 1; $_SESSION['csrf'] = 'tok';
if ($what === 'init') {
    require __DIR__ . '/../public/lib.php';
    $p = db(); $p->exec("INSERT INTO users (id, username, pw) VALUES (1, 'test', 'x')");
    db_set('org', 'Testovací spolek, z. s.'); db_set('bank_code', '0600');
    foreach ([['Hlavní účet', '111111111'], ['Fakturační účet', '222222222']] as $a) $p->prepare('INSERT INTO accounts (name, number) VALUES (?, ?)')->execute($a);
    exit;
}
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, 'post=')) { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = json_decode(substr($a, 5), true) + ['csrf' => 'tok']; }
    if (str_starts_with($a, 'get=')) $_GET = json_decode(substr($a, 4), true);
    if (str_starts_with($a, 'csv=')) $_FILES['csv'] = ['name' => 'x.csv', 'tmp_name' => substr($a, 4), 'error' => UPLOAD_ERR_OK, 'size' => 1];
}
require __DIR__ . '/../public/' . $what;
