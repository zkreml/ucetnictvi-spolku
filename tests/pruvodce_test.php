<?php
// Test průvodce a ARES proti napodobeným odpovědím (vymyšlené subjekty, tvar podle skutečného API):  php tests/pruvodce_test.php
$dbf = sys_get_temp_dir() . '/ucto-pruvodce-' . getmypid() . '.db'; @unlink($dbf); putenv('UCTO_DSN=sqlite:' . $dbf);
ini_set('session.save_path', sys_get_temp_dir());
$_SERVER['SCRIPT_NAME'] = '/x.php';
require __DIR__ . '/../public/ares_lib.php';
$fail = 0; $n = 0; function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  SELHALO: $m\n"; } }
function err(callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } }
function page(string ...$a): string { return (string)shell_exec('php ' . escapeshellarg(__DIR__ . '/page.php') . ' ' . implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'); }
function s(string $k): string { return db_setting($k); }

echo "ARES…\n";
ok(ico_valid('27074358') && ico_valid('00409430') && !ico_valid('12345678') && !ico_valid('1234'), 'kontrolní číslice IČO');
$subj = ['ico' => '27074358', 'obchodniJmeno' => 'Zkušební spolek, z. s.', 'sidlo' => ['textovaAdresa' => 'Dlouhá 12345/6, 35601 Sokolov'], 'dic' => 'CZ27074358'];
$member = fn($j, $p, $del = null) => array_filter(['clenstvi' => ['funkce' => ['nazev' => 'Předseda']], 'fyzickaOsoba' => ['jmeno' => $j, 'prijmeni' => $p], 'datumVymazu' => $del]);
$vr = ['zaznamy' => [['primarniZaznam' => true, 'spisovaZnacka' => [['soud' => 'KSUL', 'oddil' => 'L', 'vlozka' => 1, 'datumVymazu' => '2020-01-01'], ['soud' => 'KSPL', 'oddil' => 'L', 'vlozka' => 99]],
    'statutarniOrgany' => [['clenoveOrganu' => [$member('STARÝ', 'PŘEDSEDA', '2020-01-01'), $member('ŽOFIE', 'NOVÁ')]]]]]];
$mock = fn($subj, $vr) => function ($path, $post) use ($subj, $vr) {
    if ($path === '/ekonomicke-subjekty/27074358') return [200, json_encode($subj)];
    if ($path === '/ekonomicke-subjekty-vr/27074358') return $vr ? [200, json_encode($vr)] : [500, 'chyba'];
    if ($path === '/ekonomicke-subjekty/vyhledat') return $post['obchodniJmeno'] === 'spolek' ? [400, '{"subKod":"VYSTUP_PRILIS_MNOHO_VYSLEDKU"}'] : [200, json_encode(['ekonomickeSubjekty' => [$subj, $subj]])];
    return [404, '{"kod":"NENALEZENO"}'];
};
$GLOBALS['ares_http_mock'] = $mock($subj, $vr);
$r = ares_search('270 74 358', true)[0];
ok($r['name'] === 'Zkušební spolek, z. s.' && $r['addr'] === 'Dlouhá 12345/6, 356 01 Sokolov' && $r['dic'] === 'CZ27074358', 'název, adresa s PSČ a DIČ: ' . $r['addr']);
ok($r['court'] === 'L 99 vedená u Krajského soudu v Plzni', 'platná spisová značka: ' . $r['court']);
ok($r['signer'] === 'Žofie Nová' && $r['signer_role'] === 'předseda', 'současná předsedkyně, ne vymazaná: ' . $r['signer']);
$vr2 = $vr; $vr2['zaznamy'][0]['statutarniOrgany'][0]['clenoveOrganu'][] = $member('DRUHÝ', 'ČLEN');
$GLOBALS['ares_http_mock'] = $mock($subj, $vr2); ok(ares_search('27074358', true)[0]['signer'] === '', 'u víc členů se podepisující nehádá');
$GLOBALS['ares_http_mock'] = $mock($subj, null); ok(ares_search('27074358', true)[0]['name'] !== '', 'výpadek rejstříku nevadí základním údajům');
ok(ares_search('00409430') === [], 'neexistující IČO = prázdný výsledek');
ok(count(ares_search('Zkušební')) === 2, 'hledání podle názvu');
ok(str_contains(err(fn() => ares_search('spolek')), 'příliš mnoho'), 'příliš obecný název');
ok(err(fn() => ares_search('12345678')) !== '' && err(fn() => ares_search('ab')) !== '', 'špatné IČO a krátký název');
$GLOBALS['ares_http_mock'] = fn() => [0, false]; ok(str_contains(err(fn() => ares_search('27074358')), 'neodpovídá'), 'výpadek ARES má srozumitelnou hlášku');

echo "průvodce…\n";
db()->exec("INSERT INTO users (id, username, pw) VALUES (1, 'test', 'x')");
foreach ([1, 2, 3, 4] as $i) { $o = page('pruvodce.php', 'get={"krok":' . $i . '}'); ok(!preg_match('/Fatal|Warning:|Notice:|Deprecated:/', $o) && str_contains($o, 'Průvodce'), "krok $i se vykreslí: " . substr($o, 0, 80)); }
$post = fn(int $k, array $d) => page('pruvodce.php', 'get={"krok":' . $k . '}', 'post=' . json_encode($d));
$o = $post(1, ['org' => 'Spolek <b>X</b>', 'ico' => '123']); ok(s('org') === '' && str_contains($o, 'IČO není platné') && !str_contains($o, '<b>X</b>'), 'špatné IČO se neuloží, vstup je escapovaný');
$post(1, ['org' => 'Zkušební spolek, z. s.', 'ico' => '270 74 358', 'address' => 'Dlouhá 1', 'court' => 'L 99', 'signer_name' => 'Žofie Nová', 'signer_role' => 'předsedkyně']);
ok(s('org') === 'Zkušební spolek, z. s.' && s('ico') === '27074358' && s('signer_name') === 'Žofie Nová', 'krok 1 se uložil');
$acc = fn() => db()->query('SELECT number FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$post(2, ['add' => 1, 'name' => 'A', 'number' => '19-2000145398/0800']); ok($acc() === [], 'překlep v čísle účtu neprojde');
$post(2, ['add' => 1, 'name' => 'A', 'number' => '19-2000145399/0800']);
ok($acc() === ['19-2000145399'] && s('bank_code') === '0800' && s('bank_account') === '19-2000145399/0800', 'první účet nastaví i kód banky a účet pro faktury');
$post(2, ['add' => 1, 'name' => 'B', 'number' => '19-2000145399/0800']); $post(2, ['add' => 1, 'name' => 'B', 'number' => '2000145399/0600']); ok(count($acc()) === 1, 'dvojitý účet a jiná banka neprojdou');
$post(3, ['signer_name' => 'Žofie Nová', 'signer_role' => 'předsedkyně', 'due_days' => '0']); ok(s('due_days') === '', 'nulová splatnost neprojde');
$post(3, ['signer_name' => 'Žofie Nová', 'signer_role' => 'předsedkyně', 'due_days' => '21']); ok(s('due_days') === '21' && s('signer_role') === 'předsedkyně', 'krok 3 se uložil');
db()->exec("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable) VALUES ('2026-01-01','','x',1,1,0,'hlavni','dar',0)");
$post(2, ['del' => 1]); ok(count($acc()) === 1, 'účet se záznamy nejde odebrat');

@unlink($dbf); echo $fail ? "\nSELHALO $fail z $n kontrol\n" : "\nOK – $n kontrol prošlo\n"; exit($fail ? 1 : 0);
