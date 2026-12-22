<?php
require __DIR__ . '/lib.php'; require_login();
$s = db()->prepare('SELECT * FROM attachments WHERE id = ?'); $s->execute([(int)($_GET['id'] ?? 0)]); $t = $s->fetch();
$path = $t ? STORAGE . '/' . basename($t['stored_name']) : '';
if (!$t || !is_file($path)) { http_response_code(404); exit('Nenalezeno.'); }
$types = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain; charset=utf-8'];
$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . (isset($types[$ext]) ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($t['filename']));
readfile($path);
