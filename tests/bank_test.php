<?php
// Test synchronizace s bankou proti zmocknutému API (tvary odpovědí podle skutečné odpovědi Monety).
//   php tests/bank_test.php        – pracuje na dočasné kopii a SQLite, nic nemění v repu
$tmp = sys_get_temp_dir() . '/ucto-bank-' . getmypid(); mkdir($tmp);
exec('cp -r ' . escapeshellarg(__DIR__ . '/../public') . ' ' . escapeshellarg($tmp . '/public'));
file_put_contents($tmp . '/public/config.local.php', "<?php return ['dsn' => 'sqlite:$tmp/t.db', 'user' => '', 'pass' => '', 'org' => 'Spolek, z. s.'];");
file_put_contents($tmp . '/moneta.php', "<?php return ['tokens' => ['00000000-0000-0000-0000-000000000000']];");
ini_set('session.save_path', $tmp); chdir($tmp . '/public'); $_SERVER['SCRIPT_NAME'] = '/x.php';
require $tmp . '/public/lib.php'; require_once $tmp . '/public/bank_lib.php';
$fail = 0; $n = 0; function ok(bool $c, string $m) { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
$pdo = db();
foreach ([['Starý účet', '333333333'], ['Hlavní účet', '111111111'], ['Fakturační účet', '222222222']] as $a) $pdo->prepare('INSERT INTO accounts (name, number) VALUES (?, ?)')->execute($a);
$q = fn(string $s, array $p = []) => (function () use ($pdo, $s, $p) { $x = $pdo->prepare($s); $x->execute($p); return $x->fetchAll(PDO::FETCH_ASSOC); })();
$ref = '0111111111:20261223:00001:2612230000000001';
$pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed, bank_ref) VALUES ('2026-12-23','VÝPIS 12/2026','Dárce Nula',2,139,0,'hlavni','dar',0,0,?)")->execute([$ref]);   // už v deníku (dup)
$pdo->exec("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES ('2026-12-24','ruční','ručně zadaný dar',2,100,0,'hlavni','dar',0,0)");                  // ruční řádek → převzít
$pdo->exec("INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled) VALUES ('2026-30','2026-12-01','2026-12-15','Zákazník','','','',0)");
$pdo->exec("INSERT INTO invoice_items (invoice_id, descr, qty, unit_price) VALUES (1,'Služba',1,300)");

function tx($ref, $ci, $amt, $book, $extra = []) {
    return array_replace_recursive(['amount' => ['currency' => 'CZK', 'value' => $amt], 'bookingDate' => ['date' => $book], 'valueDate' => ['date' => $book],
        'creditDebitIndicator' => $ci, 'entryReference' => $ref, 'reversalIndicator' => false, 'status' => 'BOOK',
        'entryDetails' => ['transactionDetails' => ['references' => ['transactionDescription' => 'OKAMŽITÁ ÚHRADA '], 'relatedParties' => [], 'remittanceInformation' => ['structured' => ['creditorReferenceInformation' => ['reference' => '']]]]]], $extra);
}
$p0 = [
    tx($ref, 'CRDT', 139, '2026-12-23'),                                                                                                    // duplicita
    tx('0111111111:20261228:00001:AAA', 'CRDT', 100, '2026-12-28'),                                                                         // převezme ruční řádek
    tx('0111111111:20261228:00002:BBB', 'CRDT', 350, '2026-12-28', ['entryDetails' => ['transactionDetails' => ['remittanceInformation' => ['structured' => ['creditorReferenceInformation' => ['reference' => 'VS:202630']]]]]]),   // faktura 300 + dar 50
    tx('1000000000000000001', 'DBIT', 500.50, '', ['status' => 'PDNG', 'bookingDate' => ['date' => null], 'valueDate' => ['date' => null]]),   // nezúčtováno
    tx('0111111111:20261228:00003:CCC', 'DBIT', 600.25, '2026-12-28', ['entryDetails' => ['transactionDetails' => ['references' => ['transactionDescription' => 'HOSTING* PLATBA']]]]),
    tx('0111111111:20261228:00004:DDD', 'CRDT', 10, '2026-12-28', ['reversalIndicator' => true]),                                           // storno
];
$p1 = [tx('0111111111:20261201:00001:EEE', 'CRDT', 77, '2026-12-01', ['entryDetails' => ['transactionDetails' => ['relatedParties' => ['debtor' => ['name' => 'Dárce Jedna']]]]])];   // druhá stránka
$GLOBALS['bank_http_mock'] = function ($path, $qq) use ($p0, $p1) {
    if ($path === '/my/accounts') return ['accounts' => [
        ['id' => '0111111111', 'identification' => ['other' => '111111111/0600']],
        ['id' => '0999999999', 'identification' => ['other' => '999999999/0600']]], 'pageCount' => 1, 'pageNumber' => 0, 'pageSize' => 10];
    if ($path === '/my/accounts/0111111111/transactions') return ($qq['page'] ?? 0) == 0 ? ['transactions' => $p0, 'nextPage' => 1, 'pageCount' => 2] : ['transactions' => $p1, 'nextPage' => null, 'pageCount' => 2];
    throw new RuntimeException('neočekávaný dotaz ' . $path);
};
$count = fn() => (int)$q('SELECT COUNT(*) c FROM entries')[0]['c'];

echo "zkušební běh…\n";
$before = $count(); $r = bank_sync($pdo, 14, true);
ok($count() === $before, 'dry-run nic nezapsal');
ok($r['fetched'] === 7, 'staženo 7 pohybů ze dvou stránek, je ' . $r['fetched']);
ok($r['cnt']['dup'] === 1 && $r['cnt']['hold'] === 1 && count($r['reversal']) === 1, 'dup / blokace / storno');
ok($r['unknown'] === ['999999999'], 'neznámý účet z banky nahlášen');
ok(count($r['preview']) === 5 || count($r['preview']) === 4, 'náhled ukazuje zapsané řádky: ' . count($r['preview']));
echo bank_report($r);

echo "ostrý běh…\n";
$r = bank_sync($pdo, 14, false);
$e = $q('SELECT * FROM entries ORDER BY id');
ok($count() === $before + 4, 'přibyly 4 řádky (faktura, dar k faktuře, hosting, druhá stránka), je ' . ($count() - $before));
ok($q("SELECT bank_ref FROM entries WHERE descr = 'ručně zadaný dar'")[0]['bank_ref'] === '0111111111:20261228:00001:AAA', 'ruční řádek převzal referenci z banky');
$f = $q("SELECT * FROM entries WHERE doc = '2026-30'"); $d = $q("SELECT * FROM entries WHERE doc = 'dar k 2026-30'");
ok(count($f) === 1 && (float)$f[0]['income'] === 300.0 && count($d) === 1 && (float)$d[0]['income'] === 50.0, 'platba s VS: faktura 300 + dar 50');
$c = $q("SELECT * FROM entries WHERE bank_ref LIKE '%CCC'")[0];
ok((float)$c['expense'] === 600.25 && $c['kind'] === 'sluzby_v' && stripos($c['descr'], 'hosting') !== false, 'odchozí platba kartou: popis z transactionDescription');
ok(count($q("SELECT * FROM entries WHERE bank_ref LIKE '%EEE'")) === 1, 'druhá stránka se stáhla');
ok(count($q("SELECT * FROM entries WHERE bank_ref = '1000000000000000001'")) === 0, 'nezúčtovaná platba se nezapsala');

echo "opakovaný běh…\n";
$before = $count(); $r = bank_sync($pdo, 14, false);
ok($count() === $before && $r['items'] === 0, 'druhý běh nic nepřidá (' . $r['cnt']['dup'] . ' duplicit)');

echo "uzávěrka…\n";
db_set('lock_until', '2026-12-31');
$pdo->exec("DELETE FROM entries WHERE bank_ref LIKE '%EEE'"); $before = $count(); $r = bank_sync($pdo, 14, false);
ok($count() === $before && $r['cnt']['old'] >= 1, 'v uzavřeném období se nezapisuje');

echo "chyby…\n";
$GLOBALS['bank_http_mock'] = fn($p, $qq) => throw new RuntimeException('Banka odmítla token (HTTP 401)');
try { bank_sync($pdo, 14, true); ok(false, 'měla vyletět výjimka'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), '401'), 'chyba tokenu se propíše'); }
echo "tokeny…\n";
$GLOBALS['bank_http_mock'] = fn($p, $qq) => ['accounts' => [['id' => '0222222222', 'identification' => ['other' => '222222222/0600']]]];
ok(moneta_add('11111111-1111-1111-1111-111111111111') === ['222222222'] && count(moneta_tokens()) === 2, 'token se ověří a přidá k prvnímu');
ok((fileperms($tmp . '/moneta.php') & 0777) === 0600, 'moneta.php má práva 600');
foreach (["x'];phpinfo();//aaaaaaaaaaaaaaaa", '11111111-1111-1111-1111-111111111111'] as $bad) { try { moneta_add($bad); ok(false, 'neplatný nebo duplicitní token měl spadnout'); } catch (RuntimeException $e) { ok(count(moneta_tokens()) === 2, 'neplatný token se neuloží'); } }
$GLOBALS['bank_http_mock'] = fn($p, $qq) => throw new RuntimeException('HTTP 401');
try { moneta_add('22222222-2222-2222-2222-222222222222'); ok(false, 'odmítnutý token měl spadnout'); } catch (RuntimeException $e) { ok(count(moneta_tokens()) === 2, 'bankou odmítnutý token se neuloží'); }
echo $fail ? "\nSELHALO $fail z $n\n" : "\nOK – $n kontrol prošlo\n";
exec('rm -rf ' . escapeshellarg($tmp)); exit($fail ? 1 : 0);
