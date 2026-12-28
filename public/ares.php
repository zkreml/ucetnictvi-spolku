<?php
// Našeptávání z ARES pro formuláře (jen pro přihlášené):  ares.php?q=<IČO nebo název>[&full=1]
require_once __DIR__ . '/ares_lib.php'; require_login();
session_write_close();
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
try { $o = ['items' => ares_search((string)($_GET['q'] ?? ''), !empty($_GET['full']))]; }
catch (RuntimeException $e) { $o = ['error' => $e->getMessage()]; }
echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
