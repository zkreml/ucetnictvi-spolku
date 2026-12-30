<?php
// Pomocník pro test CSV sanitizace:  php tests/csv_check.php '<text buňky>'
require __DIR__ . '/../public/lib.php';
echo csv_safe((string)($argv[1] ?? ''));
