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

echo "záporná částka neprojde…\n";
$before = count($q('SELECT * FROM claims'));
$o = page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Sedmý dodavatel', 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '-100']));
ok(str_contains($o, 'kladná') && count($q('SELECT * FROM claims')) === $before, 'záporná částka se neuloží');

echo "neplatné kalendářní datum (checkdate) neprojde…\n";
$before = count($q('SELECT * FROM claims'));
$o = page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Osmý dodavatel', 'issue_date' => "$y-02-30", 'due_date' => "$y-03-15", 'amount' => '100']));
ok(str_contains($o, 'Neplatné datum') && count($q('SELECT * FROM claims')) === $before, '30. únor má správný tvar RRRR-MM-DD, ale neexistuje');

echo "moc dlouhé pole (podle délky sloupce v databázi) neprojde…\n";
$before = count($q('SELECT * FROM claims'));
$o = page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => str_repeat('A', 200), 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '100']));
ok(str_contains($o, 'moc dlouhé') && count($q('SELECT * FROM claims')) === $before, 'protistrana delší než sloupec v databázi (160 znaků) se odmítne');

echo "hláška „číslo už existuje“ se ukáže jen při opravdové duplicitě…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Devátý dodavatel', 'number' => 'VLASTNI-1', 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '100']));
$cidA = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Desátý dodavatel', 'number' => 'VLASTNI-2', 'issue_date' => "$y-05-11", 'due_date' => "$y-05-21", 'amount' => '100']));
$cidB = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Devátý dodavatel upraveno', 'number' => 'VLASTNI-1', 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '150']), 'get=' . json_encode(['id' => $cidA]));
ok(!str_contains($o, 'existuje') && (float)$q('SELECT amount FROM claims WHERE id = ' . $cidA)[0]['amount'] === 150.0, 'uložení položky s vlastním číslem, které si ponechává sama ze sebe, se nebere jako duplicita');
$o = page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Devátý dodavatel', 'number' => 'VLASTNI-2', 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '150']), 'get=' . json_encode(['id' => $cidA]));
ok(str_contains($o, 'existuje') && $q('SELECT number FROM claims WHERE id = ' . $cidA)[0]['number'] === 'VLASTNI-1', 'opravdová duplicita cizího čísla se odmítne a položka se nezmění');

echo "párování ověří na serveru, že řádek deníku existuje a má správný směr…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Šestý dodavatel', 'issue_date' => "$y-05-01", 'due_date' => "$y-05-15", 'amount' => '600']));
$cid6 = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => 999999]), 'get=' . json_encode(['id' => $cid6]));
ok(str_contains($o, 'neexistuje') && count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid6)) === 0, 'neexistující řádek deníku se nespáruje, i kdyby se poslal přímo přes formulář');
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-05-02', '', 'příjem, špatný směr', 1, 600, 0, 'hlavni', 'dar', 0)");
$eWrong = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $eWrong]), 'get=' . json_encode(['id' => $cid6]));
ok(str_contains($o, 'opačném směru') && count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid6)) === 0, 'řádek deníku v opačném směru se nespáruje, i kdyby se poslal přímo přes formulář');

echo "částečná úhrada bez VS se najde podle textu nebo částky, i když se sama nenabídne…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Třetí dodavatel', 'issue_date' => "$y-04-01", 'due_date' => "$y-04-15", 'amount' => '2000']));
$cid4 = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-04-05', '', 'splátka bez VS', 1, 0, 700, 'hlavni', 'sluzby_v', 0)");
$e4 = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('claim.php', 'get=' . json_encode(['id' => $cid4]));
ok(!str_contains($o, 'splátka bez VS'), 'bez hledání se částečná úhrada jiné částky a bez VS sama nenabídne');
$o = page('claim.php', 'get=' . json_encode(['id' => $cid4, 'sq' => 'bez VS']));
ok(str_contains($o, 'splátka bez VS'), 'podle textu v popisu se řádek najde i bez VS');
$o = page('claim.php', 'get=' . json_encode(['id' => $cid4, 'sq' => '700']));
ok(str_contains($o, 'splátka bez VS'), 'podle částky se řádek najde taky');
page('claim.php', 'post=' . json_encode(['link' => 1, 'entry_id' => $e4]), 'get=' . json_encode(['id' => $cid4]));
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid4)) === 1, 'částečná úhrada bez VS se po nalezení hledáním spáruje');

echo "přesná shoda (stejná částka, VS nebo doklad) se v nabídce řadí před obyčejnou textovou shodou…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Pátý dodavatel', 'issue_date' => "$y-04-10", 'due_date' => "$y-04-20", 'amount' => '500']));
$cid5 = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-04-11', '', 'TEXTMATCH-jina-castka', 1, 0, 111, 'hlavni', 'sluzby_v', 0)");
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-04-12', '', 'TEXTMATCH-presna-castka', 1, 0, 500, 'hlavni', 'sluzby_v', 0)");
$o = page('claim.php', 'get=' . json_encode(['id' => $cid5, 'sq' => 'TEXTMATCH']));
ok(strpos($o, 'TEXTMATCH-presna-castka') !== false && strpos($o, 'TEXTMATCH-jina-castka') !== false
    && strpos($o, 'TEXTMATCH-presna-castka') < strpos($o, 'TEXTMATCH-jina-castka'), 'přesná shoda částky je v nabídce před pouhou textovou shodou');

echo "smazání řádku deníku smaže i jeho vazbu v knize pohledávek a závazků…\n";
ok(count($q('SELECT * FROM claim_payments WHERE entry_id = ' . $e2)) === 1, 'před smazáním je vazba na splátku 1 v tabulce úhrad');
page('entry.php', 'post=' . json_encode(['delete' => 1]), 'get=' . json_encode(['id' => $e2]));
ok(count($q('SELECT * FROM entries WHERE id = ' . $e2)) === 0, 'řádek deníku se smazal');
ok(count($q('SELECT * FROM claim_payments WHERE entry_id = ' . $e2)) === 0, 'vazba v claim_payments zmizela spolu s řádkem deníku');
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cid3)) === 1, 'druhá splátka zůstala spárovaná beze změny');

echo "osiřelá vazba na už neexistující řádek deníku nebrání smazání položky…\n";
page('claim.php', 'post=' . json_encode(['kind' => 'zavazek', 'counterparty_name' => 'Jedenáctý dodavatel', 'issue_date' => "$y-05-10", 'due_date' => "$y-05-20", 'amount' => '100']));
$cidOrphan = (int)$q('SELECT id FROM claims ORDER BY id DESC LIMIT 1')[0]['id'];
$q('INSERT INTO claim_payments (claim_id, entry_id) VALUES (' . $cidOrphan . ', 999999)');
page('claim.php', 'post=' . json_encode(['del' => 1]), 'get=' . json_encode(['id' => $cidOrphan]));
ok(count($q('SELECT * FROM claims WHERE id = ' . $cidOrphan)) === 0, 'položka s osiřelou vazbou na neexistující řádek jde smazat');

echo "export_zip.php obsahuje knihu pohledávek a závazků…\n";
$zipOut = page('export_zip.php', 'get=' . json_encode(['year' => $y]));
$zipFile = sys_get_temp_dir() . '/ucto-claims-zip-' . getmypid() . '.zip';
file_put_contents($zipFile, $zipOut);
$za = new ZipArchive();
ok($za->open($zipFile) === true, 'ZIP podkladů se otevře');
$csv = $za->getFromName('kniha-pohledavek-zavazku.csv');
ok($csv !== false, 'ZIP obsahuje kniha-pohledavek-zavazku.csv');
ok(str_contains((string)$csv, 'Pátý dodavatel') && str_contains((string)$csv, 'Závazek'), 'CSV v ZIPu obsahuje položky z knihy pohledávek a závazků');
$za->close(); @unlink($zipFile);

@unlink($db);
echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
