<?php
// Pomocník pro test CSV sanitizace:  php tests/csv_check.php '<text buňky>'
ini_set('session.save_path', sys_get_temp_dir());   // systémová složka na runneru nemusí být zapisovatelná
require __DIR__ . '/../public/lib.php';
echo csv_safe((string)($argv[1] ?? ''));
