<?php
// Smoke testy bez závislostí:  php tests/run.php   (SQLite v dočasném souboru)
$db = sys_get_temp_dir() . '/ucto-test-' . getmypid() . '.db'; @unlink($db);
putenv('UCTO_DSN=sqlite:' . $db);
$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
function page(string ...$a): string { $cmd = 'php ' . escapeshellarg(__DIR__ . '/page.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'; return (string)shell_exec($cmd); }
$pdo = null; $q = function (string $sql, array $p = []) use (&$pdo, $db) { $pdo ??= new PDO('sqlite:' . $db); $s = $pdo->prepare($sql); $s->execute($p); return $s->fetchAll(PDO::FETCH_ASSOC); };

echo "init…\n"; page('init');
ok(count($q('SELECT * FROM accounts')) === 2, 'účty se založily');
ok($q('SELECT COUNT(*) c FROM pricelist')[0]['c'] == 0, 'ceník je prázdný (žádná data autora)');
ok($q("SELECT v FROM settings WHERE k = 'ico'") === [], 'IČO není předvyplněné');

echo "stránky se vykreslí…\n";
foreach (['index.php', 'entry.php', 'import.php', 'invoices.php', 'claims.php', 'claim.php', 'prehled.php', 'majetek.php', 'report.php', 'settings.php', 'vypisy.php', 'uzaverka.php', 'zustatky.php', 'dary.php', 'stripe.php', 'contacts.php', 'pricelist.php', 'recurring.php', 'password.php'] as $p) {
    $o = page($p);
    ok(!preg_match('/Fatal error|Parse error|Warning:|Notice:|Deprecated:/', $o) && str_contains($o, '<html'), "$p se vykreslí bez chyby");
}

echo "import z banky…\n";
$csv = tempnam(sys_get_temp_dir(), 'csv'); $y = date('Y'); $d = "15.03.$y";
file_put_contents($csv, "\xEF\xBB\xBF" . implode("\n", [
    'Číslo účtu;Odesláno;Splatnost;Částka;Bankovní reference;Název účtu příjemce;Zpráva pro příjemce;Popis platby;Variabilní symbol',
    "111111111/0600;$d;$d;500,00;REF1;Jan Novák;dar na provoz;;",
    "111111111/0600;$d;$d;-120,50;REF2;Hosting s.r.o.;faktura;;",
    "111111111/0600;;;-99,00;REF3;Blokace;;;",                       // blokace na kartě, přeskočit
    "111111111/0600;$d;$d;-10,00;REF4;Testovací spolek;převod;;",     // vlastní účet = průběžná položka
    '',
]));
page('import.php', 'post=' . json_encode(['from' => "$y-01-01"]), "csv=$csv");
$e = $q('SELECT * FROM entries ORDER BY id');
ok(count($e) === 3, 'naimportovaly se 3 řádky (blokace přeskočena), je: ' . count($e));
$kinds = array_column($e, 'kind', 'bank_ref');
ok(($kinds['REF1'] ?? '') === 'dar', 'příchozí platba = dar');
ok(($kinds['REF2'] ?? '') === 'sluzby_v', 'odchozí platba = služby (výdaj)');
ok(($kinds['REF4'] ?? '') === 'pruchozi', 'převod na vlastní účet = průběžná položka');
page('import.php', 'post=' . json_encode(['from' => "$y-01-01"]), "csv=$csv");
ok(count($q('SELECT * FROM entries')) === 3, 'opakovaný import nevytvoří duplicity');

echo "pokladna bez čísla účtu…\n";
page('settings.php', 'post=' . json_encode(['acc_action' => 'add', 'acc_name' => 'Pokladna', 'acc_number' => '', 'acc_cash' => '1']));
$pokladna = $q("SELECT * FROM accounts WHERE name = 'Pokladna'");
ok(count($pokladna) === 1 && $pokladna[0]['number'] === '', 'pokladnu jde přidat i uložit bez čísla účtu');
$pid = (int)$pokladna[0]['id'];
$accBefore = count($q('SELECT * FROM accounts'));
$o = page('settings.php', 'post=' . json_encode(['acc_action' => 'add', 'acc_name' => 'Banka bez čísla', 'acc_number' => '', 'acc_cash' => '']));
ok(count($q('SELECT * FROM accounts')) === $accBefore, 'bankovní účet (ne pokladna) bez čísla se nezaloží');
ok(str_contains(page('settings.php', 'get=' . json_encode(['err' => 'acc'])), 'Číslo účtu je povinné'), 'chybějící číslo u banky hlásí srozumitelnou chybu');
file_put_contents($csv, "\xEF\xBB\xBF" . implode("\n", [
    'Číslo účtu;Odesláno;Splatnost;Částka;Bankovní reference;Název účtu příjemce;Zpráva pro příjemce;Popis platby;Variabilní symbol',
    ";$d;$d;250,00;REFBLANK;Někdo;zkouška spárování bez čísla;;", '',
]));
$before = count($q('SELECT * FROM entries'));
$o = page('import.php', 'post=' . json_encode(['from' => "$y-01-01"]), "csv=$csv");
ok(count($q('SELECT * FROM entries')) === $before, 'řádek s prázdným číslem účtu se nespáruje s pokladnou ani s ničím jiným');
ok(count($q('SELECT * FROM entries WHERE account_id = ?', [$pid])) === 0, 'na pokladně bez čísla nevznikl žádný záznam z banky');
ok(str_contains($o, 'neznámý účet: 1.'), 'řádek bez čísla účtu se započítá jako neznámý účet');

echo "faktura + VS…\n";
$q("INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled) VALUES ('$y-01', '$y-03-01', '$y-03-15', 'Zákazník', '', '', '', 0)");
$q("INSERT INTO invoice_items (invoice_id, descr, qty, unit_price) VALUES (1, 'Služba', 1, 300)");
file_put_contents($csv, "\xEF\xBB\xBF" . implode("\n", [
    'Číslo účtu;Odesláno;Splatnost;Částka;Bankovní reference;Název účtu příjemce;Zpráva pro příjemce;Popis platby;Variabilní symbol',
    "222222222/0600;16.03.$y;16.03.$y;350,00;REF5;Zákazník;;;" . $y . '01', '',
]));
page('import.php', 'post=' . json_encode(['from' => "$y-01-01"]), "csv=$csv");
$f = $q("SELECT * FROM entries WHERE doc = '$y-01'"); $dar = $q("SELECT * FROM entries WHERE doc = 'dar k $y-01'");
ok(count($f) === 1 && (float)$f[0]['income'] === 300.0 && $f[0]['kind'] === 'sluzby', 'platba s VS se spáruje s fakturou na částku faktury');
ok(count($dar) === 1 && (float)$dar[0]['income'] === 50.0, 'přeplatek je zapsaný jako dar');

echo "kontrola zůstatku…\n";
$bal = fn(array $d) => page('zustatky.php', 'post=' . json_encode($d + ['acc' => 1])); $z = fn() => page('zustatky.php');
$bal(['check' => 1, 'date' => "$y-03-31", 'amount' => '369,50']);
if ("$y-03-31" > date('Y-m-d')) echo "  (datum v budoucnosti, část testu přeskočena)\n"; else {
ok(str_contains($z(), '<b>sedí</b>') && !str_contains(page('index.php'), 'nesedí s bankou'), 'deník 500 − 120,50 − 10 = 369,50 sedí');
$bal(['check' => 1, 'date' => "$y-03-31", 'amount' => '490']); $o = $z();
ok(str_contains($o, '<b>nesedí</b>') && str_contains($o, 'v deníku navíc') && str_contains($o, 'Hosting'), 'rozdíl 120,50 ukáže na výdaj, který banka nemá');
ok(str_contains(page('index.php'), 'nesedí s bankou o 120,50'), 'upozornění v deníku');
$bal(['check' => 1, 'date' => "$y-03-31", 'amount' => "-630,5"]); ok(str_contains($z(), 'příjem místo výdaje'), 'záměna příjmu a výdaje');
$bal(['check' => 1, 'date' => "$y-03-31", 'amount' => "10\u{a0}369,50 Kč"]); ok(str_contains($z(), 'vyplň níže počáteční stav'), 'nabídne počáteční stav, bere i tvrdou mezeru a Kč');
$bal(['opening' => 1, 'amount' => '10 000']); ok(str_contains($z(), '<b>sedí</b>') && str_contains(page('index.php'), '10 369,50'), 'počáteční stav se započítá i do zůstatku v deníku');
ok(count($q('SELECT * FROM balances')) === 1, 'stejný den se přepíše, ne zdvojí');
ok(str_contains($bal(['check' => 1, 'date' => "$y-02-31", 'amount' => '1']), 'Neplatné datum') && str_contains($bal(['check' => 1, 'date' => "$y-01-31", 'amount' => '1.2.3']), 'správný tvar'), 'nesmyslné datum a částka neprojdou');
$q("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('$y-02-01', '', 'dříve', 1, 5, 0, 'hlavni', 'dar', 0)");
$bal(['check' => 1, 'date' => "$y-02-28", 'amount' => '10000']); ok(str_contains($z(), 'stejný rozdíl jako minule'), 'starý rozdíl se podruhé nehlásí jako nová chyba');
$q("DELETE FROM entries WHERE descr = 'dříve'"); $q('DELETE FROM balances'); $q("DELETE FROM settings WHERE k = 'opening_1'"); }

echo "uzávěrka…\n";
page('uzaverka.php', 'post=' . json_encode(['lock_until' => "$y-03-31"]));
ok(($q("SELECT v FROM settings WHERE k = 'lock_until'")[0]['v'] ?? '') === "$y-03-31", 'uzávěrka se uložila');
$before = count($q('SELECT * FROM entries'));
file_put_contents($csv, "\xEF\xBB\xBF" . implode("\n", [
    'Číslo účtu;Odesláno;Splatnost;Částka;Bankovní reference;Název účtu příjemce;Zpráva pro příjemce;Popis platby;Variabilní symbol',
    "111111111/0600;20.03.$y;20.03.$y;77,00;REF6;Dárce;;;", '',
]));
page('import.php', 'post=' . json_encode(['from' => "$y-01-01"]), "csv=$csv");
ok(count($q('SELECT * FROM entries')) === $before, 'import přeskočí uzavřené období');

echo "výkaz…\n";
$o = page('report.php');
ok(str_contains($o, 'Testovací spolek') && !str_contains($o, 'OSCloud'), 'výkaz je bez dat autora');

@unlink($db); @unlink($csv);
echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
