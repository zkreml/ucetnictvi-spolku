<?php
// Pomocník pro přesné testy login_wait():  php tests/login_wait_check.php <kind> <ident> [cap]
ini_set('session.save_path', sys_get_temp_dir());   // systémová složka na runneru nemusí být zapisovatelná
require __DIR__ . '/../public/lib.php';
echo login_wait((string)($argv[1] ?? ''), (string)($argv[2] ?? ''), isset($argv[3]) ? (int)$argv[3] : 900);
