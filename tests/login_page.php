<?php
// Pomocník pro testy přihlášení: na rozdíl od page.php NENASTAVUJE přihlášeného uživatele předem a umí
// zachovat relaci mezi voláními (jako prohlížeč) a nastavit IP adresu.
//   php tests/login_page.php <stránka.php> [sess=xyz] [ip=1.2.3.4] [post=json] [get=json] [nocsrf=1]
chdir(__DIR__ . '/../public');
$what = $argv[1] ?? 'login.php';
$_SERVER['SCRIPT_NAME'] = '/' . $what; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['HTTP_HOST'] = 'test.local';
ini_set('session.save_path', sys_get_temp_dir());
$ip = '9.9.9.9'; $autoCsrf = true;
foreach (array_slice($argv, 2) as $a) {
    if (str_starts_with($a, 'sess=')) session_id(substr($a, 5));
    if (str_starts_with($a, 'ip=')) $ip = substr($a, 3);
    if (str_starts_with($a, 'post=')) { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = json_decode(substr($a, 5), true) ?: []; }
    if (str_starts_with($a, 'get=')) $_GET = json_decode(substr($a, 4), true) ?: [];
    if ($a === 'nocsrf=1') $autoCsrf = false;
}
$_SERVER['REMOTE_ADDR'] = $ip;
session_start();
if ($autoCsrf && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    $_POST['csrf'] = $_POST['csrf'] ?? $_SESSION['csrf'];
}
// vypíše se i po exit() (např. po přesměrování nebo odmítnutí CSRF) – session_regenerate_id() v login.php/password.php
// mění ID relace, tenhle marker dá volajícímu vědět nové ID, přesně jako by si prohlížeč přepsal cookie.
register_shutdown_function(function (): void { echo "\n---SESSID:" . session_id() . "---"; });
require __DIR__ . '/../public/' . $what;
