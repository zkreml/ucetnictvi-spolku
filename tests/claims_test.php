<?php
// Testy knihy pohledávek a závazků (ČÁST 1):  php tests/claims_test.php
$db = sys_get_temp_dir() . '/ucto-claims-' . getmypid() . '.db'; @unlink($db);
putenv('UCTO_DSN=sqlite:' . $db);
$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
function page(string ...$a): string { $cmd = 'php ' . escapeshellarg(__DIR__ . '/page.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'; return (string)shell_exec($cmd); }
$pdo = null; $q = function (string $sql, array $p = []) use (&$pdo, $db) { $pdo ??= new PDO('sqlite:' . $db); $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };

echo "init…\n"; page('init');
$y = (int)date('Y'); $next = $y + 1;

echo "vydaná faktura se v knize objeví sama, bez ručního zadání…\n";
$q("INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled) VALUES ('$y-01', '$y-01-05', '$y-01-20', 'Zákazník', '', '', '', 0)");
$q("INSERT INTO invoice_items (invoice_id, descr, qty, unit_price) VALUES (1, 'Služba', 1, 1500)");
$o = page('claims.php');
ok(str_contains($o, 'Zákazník') && str_contains($o, '1 500,00'), 'nezaplacená faktura je v pohledávkách');

echo "nová ruční položka (závazek)…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Dodavatel s.r.o.', 'counterparty_ico' => '12345678',
    'supplier_doc' => 'FP-99', 'vs' => '99887766', 'issue_date' => "$y-01-10", 'due_date' => "$y-01-25", 'amount' => '1000']));
$cid = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
ok($cid > 0, 'závazek se uložil');
ok(str_contains(page('claims.php'), 'Dodavatel s.r.o.'), 'je vidět v knize jako otevřený');

echo "nic se nespáruje samo…\n";
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-01-20', '', 'platba dodavateli', 1, 0, 1000, 'hlavni', 'sluzby_v', 0)");
$eid1 = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'get=' . json_encode(['id' => $cid]));
ok(str_contains($o, 'platba dodavateli') && str_contains($o, 'Nabízené řádky'), 'odpovídající výdaj se nabízí k párování');
ok(str_contains($o, 'Uhrazeno celkem: <b>0,00 Kč</b>'), 'bez kliknutí na "spárovat" zůstává neuhrazeno');
ok(count($q('SELECT * FROM claim_payments')) === 0, 'v tabulce úhrad zatím nic není');

echo "párování…\n";
page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $eid1]), 'get=' . json_encode(['id' => $cid]));
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid)) === 1, 'úhrada se spárovala po potvrzení');
ok(!str_contains(page('claims.php'), 'Dodavatel s.r.o.'), 'po úplné úhradě zmizí z otevřených (výchozí filtr)');
$o = page('claims.php', 'get=' . json_encode(['f' => 'all']));
ok(str_contains($o, 'Dodavatel s.r.o.') && str_contains($o, 'uhrazeno'), 've "vše" zůstane vidět jako uhrazená');

echo "zrušení párování jde vrátit…\n";
$pid = (int)$q('SELECT id FROM claim_payments WHERE claim_id = ' . $cid)[0]['id'];
page('claim.php', 'post=' . json_encode(['unlink' => 1, 'payment_id' => $pid]), 'get=' . json_encode(['id' => $cid]));
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid)) === 0, 'zrušení párování smaže vazbu');
page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $eid1]), 'get=' . json_encode(['id' => $cid]));

echo "stejný řádek deníku nejde spárovat podruhé s jinou položkou…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Jiný dodavatel', 'issue_date' => "$y-01-11", 'due_date' => "$y-01-26", 'amount' => '1000']));
$cid2 = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $eid1]), 'get=' . json_encode(['id' => $cid2]));
ok(str_contains($o, 'spárovaný s jinou položkou'), 'chybová hláška, řádek je obsazený');
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid2)) === 0, 'druhá položka zůstala bez úhrady');

echo "částečná úhrada, platba po 31. 12. nemění stav k 31. 12…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'pujcka_prijata', 'counterparty_name' => 'Věřitel', 'issue_date' => "$y-02-01", 'due_date' => "$y-12-31", 'amount' => '2000']));
$cid3 = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-03-01', '', 'splátka 1', 1, 0, 800, 'hlavni', 'sluzby_v', 0)");
$e2 = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$next-01-10', '', 'splátka 2', 1, 0, 800, 'hlavni', 'sluzby_v', 0)");
$e3 = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $e2]), 'get=' . json_encode(['id' => $cid3]));
page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $e3]), 'get=' . json_encode(['id' => $cid3]));
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid3)) === 2, 'obě splátky se spárovaly');
$o = page('claims.php', 'get=' . json_encode(['k' => "$y-12-31", 'f' => 'all']));
ok(str_contains($o, 'Věřitel') && str_contains($o, '1 200,00'), 'k 31. 12. zbývá 1 200 Kč, splátka z ledna dalšího roku se nepočítá');
$o2 = page('claims.php', 'get=' . json_encode(['k' => "$next-12-31", 'f' => 'all']));
ok(str_contains($o2, '400,00'), 'k 31. 12. dalšího roku se už počítá i druhá splátka, zbývá 400 Kč');

echo "storno…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'pohledavka', 'counterparty_name' => 'Kauce', 'issue_date' => "$y-01-01", 'due_date' => "$y-06-01", 'amount' => '500', 'cancelled' => 1]));
ok(!str_contains(page('claims.php'), 'Kauce'), 'stornovaná položka není v otevřených (výchozí filtr)');
$o = page('claims.php', 'get=' . json_encode(['f' => 'all']));
ok(str_contains($o, 'Kauce') && str_contains($o, 'stornováno'), 've "vše" je vidět jako stornovaná');

echo "smazání jde jen bez spárovaných úhrad…\n";
$o = page('claim.php', 'post=' . json_encode(['del' => 1]), 'get=' . json_encode(['id' => $cid3]));
ok(count($q('SELECT * FROM claims WHERE id = ' . $cid3)) === 1, 'položku se spárovanou úhradou nejde smazat');
ok(str_contains($o, 'zruš spárování'), 'vysvětlení, proč nejde smazat');
page('claim.php', 'post=' . json_encode(['del' => 1]), 'get=' . json_encode(['id' => $cid2]));
ok(count($q('SELECT * FROM claims WHERE id = ' . $cid2)) === 0, 'položku bez úhrad jde smazat');

@unlink($db);
echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
