<?php
// Pomocník pro test client_ip():  php tests/client_ip_check.php <remote_addr> <x-forwarded-for> [cloudron_proxy_ip]
ini_set('session.save_path', sys_get_temp_dir());   // systémová složka na runneru nemusí být zapisovatelná
$_SERVER['REMOTE_ADDR'] = (string)($argv[1] ?? '');
$_SERVER['HTTP_X_FORWARDED_FOR'] = (string)($argv[2] ?? '');
if (!empty($argv[3])) putenv('CLOUDRON_PROXY_IP=' . $argv[3]);
require __DIR__ . '/../public/lib.php';
echo client_ip();
