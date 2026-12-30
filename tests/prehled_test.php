<?php
// Testy majetku a ročního přehledu o majetku a závazcích (ČÁST 2):  php tests/prehled_test.php
$db = sys_get_temp_dir() . '/ucto-prehled-' . getmypid() . '.db'; @unlink($db);
putenv('UCTO_DSN=sqlite:' . $db);
$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
function page(string ...$a): string { $cmd = 'php ' . escapeshellarg(__DIR__ . '/page.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'; return (string)shell_exec($cmd); }
$pdo = null; $q = function (string $sql, array $p = []) use (&$pdo, $db) { $pdo ??= new PDO('sqlite:' . $db); $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };

echo "init…\n"; page('init');
$y = (int)date('Y'); $next = $y + 1;
// účet 2 (Fakturační) označíme jako pokladnu přes nastavení cash_<id>, tabulka accounts se nemění
$q("INSERT INTO settings (k, v) VALUES ('cash_2', '1')");

echo "data: účty, majetek, pohledávky a závazky…\n";
// zůstatky účtů: banka (účet 1) 50 000, pokladna (účet 2) 3 000; splátka úvěru 5 000 až v lednu dalšího roku
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-02-01', '', 'dar na účet', 1, 50000, 0, 'hlavni', 'dar', 0)");
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-02-01', '', 'dar do pokladny', 2, 3000, 0, 'hlavni', 'dar', 0)");
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$next-01-15', '', 'splátka úvěru', 1, 0, 5000, 'hlavni', 'ostatni_v', 0)");
$eRepay = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];

// majetek jednotlivých druhů (hodnoty volím tak, ať jdou poznat v přehledu)
foreach ([['Software ABC', 'nehmotny', "$y-03-01", 15000, null], ['Notebook XY', 'hmotny', "$y-03-01", 25000, null],
          ['Podíl v družstvu', 'financni', "$y-03-01", 10000, null], ['Poštovní známky', 'ceniny', "$y-03-01", 500, null],
          ['Materiál na akci', 'zasoby', "$y-03-01", 2000, null], ['Jiný majetek', 'ostatni', "$y-03-01", 1000, null],
          ['Vyřazený stroj', 'hmotny', "$y-01-01", 9000, "$y-06-30"]] as $r)
    $q('INSERT INTO assets (name, kind, acquired, value, disposed) VALUES (?,?,?,?,?)', $r);

// vydaná faktura 1 500 (pohledávka) + ruční jiná pohledávka 700
$q("INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled) VALUES ('$y-01', '$y-01-05', '$y-01-20', 'Zákazník Alfa', '', '', '', 0)");
$q("INSERT INTO invoice_items (invoice_id, descr, qty, unit_price) VALUES (1, 'Služba', 1, 1500)");
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-10', 'pohledavka', 'Dlužník Beta', '$y-02-01', '$y-03-01', 700)");
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-11', 'pujcka_poskytnuta', 'Novák půjčka', '$y-02-01', '$y-12-31', 5000)");
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-12', 'zavazek', 'Dodavatel Gama', '$y-02-01', '$y-03-01', 1200)");
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-13', 'pujcka_prijata', 'Banka úvěr', '$y-02-01', '$next-12-31', 20000)");
$cidLoan = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-13'")[0]['id'];
$q("INSERT INTO claim_payments (claim_id, entry_id) VALUES ($cidLoan, $eRepay)");   // splátka až v lednu dalšího roku

echo "přehled k 31. 12. běžného roku…\n";
$o = page('prehled.php', 'get=' . json_encode(['year' => $y]));
ok(!preg_match('/Fatal error|Parse error|Warning:|Notice:|Deprecated:/', $o), 'přehled se vykreslí bez chyby');
ok(str_contains($o, '15 000,00'), 'A.01 nehmotný majetek = 15 000 Kč');
ok(str_contains($o, '25 000,00') && !str_contains($o, 'Vyřazený stroj'), 'A.02 hmotný majetek = 25 000 Kč, vyřazený stroj se nezapočítá');
ok(str_contains($o, '10 000,00'), 'A.03 finanční majetek = 10 000 Kč');
echo "pokladna a banka v samostatných řádcích…\n";
ok(str_contains($o, '3 500,00') && str_contains($o, 'Poštovní známky'), 'A.04 hotovost (pokladna 3 000) + ceniny 500 = 3 500 Kč');
ok(str_contains($o, '50 000,00'), 'A.05 bankovní účty = 50 000 Kč (pokladna není mezi nimi)');
ok(str_contains($o, '2 200,00'), 'A.07 pohledávky = faktura 1 500 + jiná 700 = 2 200 Kč');
echo "zápůjčky ve správných řádcích…\n";
ok(str_contains($o, '5 000,00') && str_contains($o, 'Novák'), 'A.08 zápůjčky poskytnuté = 5 000 Kč');
ok(str_contains($o, '1 200,00'), 'B.01 závazky = 1 200 Kč');
ok(str_contains($o, '20 000,00'), 'B.02 zápůjčky přijaté = 20 000 Kč');
echo "součty a rozdíl…\n";
ok(str_contains($o, '113 700,00'), 'A.10 majetek celkem = 113 700 Kč (součet z přesných částek)');
ok(str_contains($o, '21 200,00'), 'B.03 závazky celkem = 21 200 Kč');
ok(str_contains($o, '92 500,00'), 'B.99 rozdíl majetku a závazků = 92 500 Kč');
echo "sloupec v tisících Kč…\n";
ok(str_contains($o, '>114</td>'), 'A.10 v tisících Kč je zaokrouhleno na 114');
ok(str_contains($o, '>93</td>'), 'B.99 v tisících Kč je zaokrouhleno na 93');
ok(str_contains($o, 'potvrdit účetní'), 'na stránce je poznámka, že ocenění a odpisy potvrdí účetní');

echo "stav k datu a platba po 31. 12. (minulé období)…\n";
$o2 = page('prehled.php', 'get=' . json_encode(['year' => $next]));
ok(str_contains($o2, '15 000,00') && str_contains($o2, '20 000,00'), 'k 31. 12. dalšího roku je úvěr 15 000 Kč (splátka 5 000), v minulém období 20 000 Kč');
ok(str_contains($o2, '45 000,00') && str_contains($o2, '50 000,00'), 'banka dalšího roku 45 000 Kč (po splátce), minulé období 50 000 Kč');

echo "export do podkladů (ZIP) obsahuje přehled…\n";
$zipOut = page('export_zip.php', 'get=' . json_encode(['year' => $y]));
$zipFile = sys_get_temp_dir() . '/ucto-prehled-zip-' . getmypid() . '.zip'; file_put_contents($zipFile, $zipOut);
$za = new ZipArchive(); ok($za->open($zipFile) === true, 'ZIP podkladů se otevře');
$csv = $za->getFromName('prehled-majetek-zavazky.csv');
ok($csv !== false, 'ZIP obsahuje prehled-majetek-zavazky.csv');
ok(str_contains((string)$csv, '113700,00') && str_contains((string)$csv, 'Majetek celkem'), 'CSV přehledu má přesné částky a popisy řádků');
$za->close(); @unlink($zipFile);

echo "uložení majetku bez data vyřazení…\n";
page('majetek.php', 'post=' . json_encode(['name' => 'Bez vyřazení', 'kind' => 'zasoby', 'acquired' => "$y-07-01", 'value' => '777']));
$bz = $q("SELECT disposed FROM assets WHERE name = 'Bez vyřazení'");
ok(count($bz) === 1 && $bz[0]['disposed'] === null, 'majetek bez data vyřazení se uloží a disposed je NULL');

echo "nabídka výdajů z deníku s druhem majetek…\n";
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-04-01', '', 'Kopírka', 1, 0, 12000, 'hlavni', 'majetek', 0)");
$eMaj = (int)$q('SELECT id FROM entries ORDER BY id DESC LIMIT 1')[0]['id'];
$o = page('majetek.php');
ok(str_contains($o, 'Kopírka') && str_contains($o, 'from_entry=' . $eMaj), 'výdaj s druhem majetek se nabízí k zapsání, nepřevádí se sám');
ok(count($q('SELECT * FROM assets WHERE entry_id = ' . $eMaj)) === 0, 'dokud nekliknu, žádný majetek z výdaje nevznikne');

echo "zapsání majetku z výdaje přes vazbu entry_id…\n";
page('majetek.php', 'post=' . json_encode(['name' => 'Kopírka', 'kind' => 'hmotny', 'acquired' => "$y-04-01", 'value' => '12000', 'entry_id' => $eMaj]));
ok(count($q('SELECT * FROM assets WHERE entry_id = ' . $eMaj)) === 1, 'majetek se zapíše a naváže na řádek deníku');
ok(!str_contains(page('majetek.php'), 'from_entry=' . $eMaj), 'už zapsaný výdaj se podruhé nenabízí (poznává se podle entry_id, ne podle názvu a částky)');

echo "smazání řádku deníku vazbu vynuluje, majetek nemaže…\n";
page('entry.php', 'post=' . json_encode(['delete' => 1]), 'get=' . json_encode(['id' => $eMaj]));
ok(count($q('SELECT * FROM entries WHERE id = ' . $eMaj)) === 0, 'řádek deníku se smazal');
$kop = $q("SELECT entry_id FROM assets WHERE name = 'Kopírka'");
ok(count($kop) === 1 && $kop[0]['entry_id'] === null, 'majetek zůstal, jen se odpojil od smazaného řádku (entry_id = NULL)');

echo "Zapsat úhradu do deníku: tlačítko, předvyplnění, kontroly při spárování…\n";
$q("INSERT INTO claims (number, kind, counterparty_name, vs, issue_date, due_date, amount) VALUES ('Z-$y-20', 'zavazek', 'Úhradový dodavatel', '1234', '$y-06-01', '$y-06-15', 1000)");
$cidPay = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-20'")[0]['id'];
ok(str_contains(page('claim.php', 'get=' . json_encode(['id' => $cidPay])), 'Zapsat úhradu do deníku'), 'u otevřené položky je tlačítko Zapsat úhradu do deníku');
$o = page('entry.php', 'get=' . json_encode(['claim' => $cidPay]));
ok(str_contains($o, 'Úhrada Z-' . $y . '-20') && str_contains($o, 'Úhradový dodavatel') && str_contains($o, '1000,00'), 'nový záznam je předvyplněný částkou, protistranou a popisem');
ok(str_contains($o, 'selected>Výdaj') || preg_match('/value="out"[^>]*selected/', $o), 'směr je předvyplněný jako výdaj (závazek dlužíme my)');

page('entry.php', 'post=' . json_encode(['claim' => $cidPay, 'dir' => 'out', 'amount' => '1000', 'kind' => 'sluzby_v', 'account_id' => 1, 'entry_date' => "$y-06-10", 'descr' => 'Úhrada Z-' . $y . '-20', 'reviewed' => 1]));
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cidPay)) === 1, 'po uložení se úhrada spáruje s položkou');

echo "úhrada ve špatném směru: záznam zůstane uložený, ale nespáruje se…\n";
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-21', 'zavazek', 'Směrový dodavatel', '$y-06-01', '$y-06-15', 500)");
$cidDir = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-21'")[0]['id'];
$before = count($q('SELECT * FROM entries'));
page('entry.php', 'post=' . json_encode(['claim' => $cidDir, 'dir' => 'in', 'amount' => '500', 'kind' => 'dar', 'account_id' => 1, 'entry_date' => "$y-06-10", 'descr' => 'omylem příjem', 'reviewed' => 1]));
ok(count($q('SELECT * FROM entries')) === $before + 1, 'záznam v opačném směru se přesto uloží do deníku');
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cidDir)) === 0, 've špatném směru se nespáruje');
ok(str_contains(page('claim.php', 'get=' . json_encode(['id' => $cidDir, 'link_err' => 'dir'])), 'opačném směru'), 'uživatel se dozví, proč se úhrada nespárovala');

echo "úhrada se nespáruje, když je položka stornovaná nebo smazaná – ne protože je ve špatném směru…\n";
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount, cancelled) VALUES ('Z-$y-23', 'zavazek', 'Stornovaný dodavatel', '$y-06-01', '$y-06-15', 400, 1)");
$cidCanc = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-23'")[0]['id'];
$before = count($q('SELECT * FROM entries'));
page('entry.php', 'post=' . json_encode(['claim' => $cidCanc, 'dir' => 'out', 'amount' => '400', 'kind' => 'sluzby_v', 'account_id' => 1, 'entry_date' => "$y-06-10", 'descr' => 'úhrada ke stornu', 'doc' => '', 'note' => '', 'reviewed' => 1]));
ok(count($q('SELECT * FROM entries')) === $before + 1, 'záznam se do deníku uloží i u stornované položky');
ok(count($q('SELECT * FROM claim_payments WHERE claim_id = ' . $cidCanc)) === 0, 'u stornované položky se nespáruje, i když je směr i částka v pořádku');
$o = page('claim.php', 'get=' . json_encode(['id' => $cidCanc, 'link_err' => 'cancelled']));
ok(str_contains($o, 'stornovaná') && !str_contains($o, 'opačném směru'), 'hláška říká, že je položka stornovaná, ne že je ve špatném směru');

$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-24', 'zavazek', 'Mizející dodavatel', '$y-06-01', '$y-06-15', 150)");
$cidGone = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-24'")[0]['id'];
$q('DELETE FROM claims WHERE id = ' . $cidGone);   // smazaná mezi otevřením formuláře a uložením záznamu
$before = count($q('SELECT * FROM entries'));
$o = page('entry.php', 'post=' . json_encode(['claim' => $cidGone, 'dir' => 'out', 'amount' => '150', 'kind' => 'sluzby_v', 'account_id' => 1, 'entry_date' => "$y-06-10", 'descr' => 'úhrada ke smazané', 'doc' => '', 'note' => '', 'reviewed' => 1]));
ok(count($q('SELECT * FROM entries')) === $before + 1, 'záznam se do deníku uloží, i když položka mezitím zmizela');
ok(!preg_match('/Warning|Notice|Fatal|Deprecated/', $o), 'smazaná položka při ukládání úhrady nezpůsobí chybu');
ok(str_contains(page('claims.php', 'get=' . json_encode(['link_err' => 'gone'])), 'zmizela'), 'hláška o zmizelé položce je na claims.php (claim.php by na neexistující id skončil dřív)');

echo "zamčené období platí i pro zápis úhrady z knihy…\n";
page('uzaverka.php', 'post=' . json_encode(['lock_until' => "$y-06-30"]));
$q("INSERT INTO claims (number, kind, counterparty_name, issue_date, due_date, amount) VALUES ('Z-$y-22', 'zavazek', 'Zamčený dodavatel', '$y-06-01', '$y-06-15', 300)");
$cidLock = (int)$q("SELECT id FROM claims WHERE number = 'Z-$y-22'")[0]['id'];
$before = count($q('SELECT * FROM entries'));
$o = page('entry.php', 'post=' . json_encode(['claim' => $cidLock, 'dir' => 'out', 'amount' => '300', 'kind' => 'sluzby_v', 'account_id' => 1, 'entry_date' => "$y-06-20", 'descr' => 'úhrada v zámku', 'reviewed' => 1]));
ok(str_contains($o, 'uzavřeno') && count($q('SELECT * FROM entries')) === $before, 'úhrada v uzavřeném období se neuloží ani nespáruje');

@unlink($db);
echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
