<?php
// Společná logika importu plateb z banky (CSV import i API): odhad druhu, párování s ručními řádky a fakturami.
require_once __DIR__ . '/lib.php';

function guess(array $r): array {
    $up = mb_strtoupper($r['name'] . ' ' . $r['msg'] . ' ' . $r['p1']);
    $in = $r['amount'] > 0;
    $descr = trim(($r['name'] !== '' ? $r['name'] : '') . ($r['name'] !== '' && $r['msg'] !== '' ? ' – ' : '') . $r['msg']);
    if ($descr === '') $descr = $r['p1'] !== '' ? $r['p1'] : '(bez popisu)';
    if ($descr === mb_strtoupper($descr)) $descr = mb_convert_case($descr, MB_CASE_TITLE);
    $own = mb_strtoupper(trim(preg_replace('/[,.\s]*z\.?\s*s\.?$/iu', '', setting('org'))));
    if ($own !== '' && str_contains(mb_strtoupper($r['name']), $own)) {   // převod mezi vlastními účty spolku
        return [$descr, 'pruchozi', 'hlavni', 0];
    }
    if ($in) {
        if (str_contains($up, 'STRIPE')) return [$descr, 'sluzby', 'vedlejsi', 1];   // Stripe = výplata předplatného, upraví se importem Stripe CSV
        return [$descr, 'dar', 'hlavni', 0];
    }
    return [$descr, 'sluzby_v', 'hlavni', 0];
}

/**
 * Zpracuje položky z banky (už zbavené duplicit a období mimo rozsah) v rámci otevřené transakce.
 * Položka: acc, date, ref, amount (haléře, + příjem / − výdaj), name, msg, p1, vs, done.
 * Vrací počty ($cnt).
 */
function bank_apply(PDO $pdo, array $items, array $cnt): array {
            // záznam zadaný ručně / ze seedu bez reference → spáruj (nejdřív stejné datum, pak do 7 dnů, nejbližší)
            foreach ([0, 7 * 86400] as $tol) foreach ($items as &$it) {
                if ($it['done']) continue;
                $inc = max($it['amount'], 0) / 100; $exp = max(-$it['amount'], 0) / 100;
                $m = $pdo->prepare('SELECT id, entry_date FROM entries WHERE account_id = ? AND bank_ref IS NULL AND income = ? AND expense = ?'); $m->execute([$it['acc'], $inc, $exp]);
                $best = null; $bd = PHP_INT_MAX;
                foreach ($m->fetchAll() as $row) { $d = abs(strtotime($row['entry_date']) - strtotime($it['date'])); if ($d <= $tol && $d < $bd) { $best = $row['id']; $bd = $d; } }
                if ($best) {
                    $pdo->prepare('UPDATE entries SET bank_ref = ? WHERE id = ?')->execute([$it['ref'], $best]);
                    // převod z/na vlastní účet spolku (jméno spolku) nemá být příjem ani výdaj
                    if (guess($it)[1] === 'pruchozi') { $pdo->prepare("UPDATE entries SET kind = 'pruchozi', activity = 'hlavni', taxable = 0, vedl_pct = 0 WHERE id = ?")->execute([$best]); $cnt['transfer']++; }
                    $it['done'] = true; $cnt['adopt']++;
                }
            }
            unset($it);
            // jedna platba z banky = dva ruční řádky (příjem: faktura + dar z přeplatku; výdaj: dvě faktury zaplacené jedním dobitím), stejný účet, do 7 dnů
            foreach ($items as &$it) {
                if ($it['done'] || $it['amount'] === 0) continue;
                $col = $it['amount'] > 0 ? 'income' : 'expense'; $oth = $it['amount'] > 0 ? 'expense' : 'income'; $want = abs($it['amount']);
                $m = $pdo->prepare("SELECT id, entry_date, $col AS v FROM entries WHERE account_id = ? AND bank_ref IS NULL AND $col > 0 AND $oth = 0 AND kind <> 'pruchozi'"); $m->execute([$it['acc']]);
                $c = array_values(array_filter($m->fetchAll(), fn($r) => abs(strtotime($r['entry_date']) - strtotime($it['date'])) <= 7 * 86400));
                for ($i = 0; $i < count($c) && !$it['done']; $i++) for ($j = $i + 1; $j < count($c); $j++) {
                    if (cents($c[$i]['v']) + cents($c[$j]['v']) === $want) {
                        $pdo->prepare('UPDATE entries SET bank_ref = ? WHERE id = ?')->execute([$it['ref'], $c[$i]['id']]);
                        $it['done'] = true; $cnt['split']++; break;
                    }
                }
            }
            unset($it);
            // platba s VS = číslo vystavené faktury → příjem k faktuře, přeplatek jako dar
            foreach ($items as &$it) {
                if ($it['done'] || $it['amount'] <= 0 || $it['vs'] === '') continue;
                $fs = $pdo->query('SELECT id, number, cust_name FROM invoices WHERE cancelled = 0')->fetchAll();
                foreach ($fs as $inv) {
                    if (preg_replace('/\D/', '', $inv['number']) !== $it['vs']) continue;
                    $ex = $pdo->prepare('SELECT id, income, bank_ref FROM entries WHERE doc = ? ORDER BY id'); $ex->execute([$inv['number']]); $e = $ex->fetch();
                    if ($e) {   // faktura už je v deníku (ručně označená): pokud nemá bankovní referenci a sedí částka, převezmi ji i při jiném účtu
                        if ($e['bank_ref'] === null && cents($e['income']) === $it['amount']) {
                            $pdo->prepare('UPDATE entries SET bank_ref = ?, account_id = ?, entry_date = ? WHERE id = ?')->execute([$it['ref'], $it['acc'], $it['date'], $e['id']]);
                            $it['done'] = true; $cnt['adopt']++;
                        }
                        break;
                    }
                    $its = $pdo->prepare('SELECT descr, qty, unit_price FROM invoice_items WHERE invoice_id = ?'); $its->execute([$inv['id']]); $its = $its->fetchAll();
                    $total = 0; foreach ($its as $x) $total += (int)round((float)$x['qty'] * cents($x['unit_price']));
                    $paid = min($total, $it['amount']); $extra = $it['amount'] - $paid;
                    $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed, bank_ref) VALUES (?,?,?,?,?,0,'vedlejsi','sluzby',1,0,?)")
                        ->execute([$it['date'], $inv['number'], 'Faktura ' . $inv['number'] . ' – ' . $inv['cust_name'] . ' (' . mb_substr($its[0]['descr'] ?? '', 0, 80) . ')', $it['acc'], $paid / 100, $it['ref']]);
                    if ($extra > 0) $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES (?,?,?,?,?,0,'hlavni','dar',0,0)")
                        ->execute([$it['date'], 'dar k ' . $inv['number'], 'Dar – ' . $inv['cust_name'] . ' (k faktuře ' . $inv['number'] . ')', $it['acc'], $extra / 100]);
                    $it['done'] = true; $cnt['inv']++; break;
                }
            }
            unset($it);
            foreach ($items as $it) {
                if ($it['done']) continue;
                [$descr, $kind, $act, $tax] = guess($it);
                $doc = 'VÝPIS ' . date('m/Y', strtotime($it['date']));
                $pdo->prepare('INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed, bank_ref) VALUES (?,?,?,?,?,?,?,?,?,0,?)')
                    ->execute([$it['date'], $doc, mb_substr($descr, 0, 255), $it['acc'], max($it['amount'], 0) / 100, max(-$it['amount'], 0) / 100, $act, $kind, $tax, $it['ref']]);
                $cnt['new']++;
            }
    return $cnt;
}

// ======================= Moneta API (klientský token „Pasivní – pouze náhled“) =======================
// Dokumentace: apiportal.moneta.cz → Wiki → MONETA API (služba VipAISPPayments_v4), standard ČOBS.
const MONETA_BASE = 'https://api.moneta.cz/api/v4/vip/aisp';

/** Tokeny jsou v /app/data/moneta.php (mimo web, chmod 600, nikdy v gitu):  <?php return ['tokens' => ['uuid-1', 'uuid-2']]; */
function moneta_tokens(): array {
    $f = __DIR__ . '/../moneta.php';
    $c = is_file($f) ? (require $f) : [];
    return array_values(array_filter(array_map(fn($t) => trim((string)$t), (array)($c['tokens'] ?? []))));
}

/** Uloží tokeny do moneta.php vedle složky public/ (mimo web, práva 600). */
function moneta_save(array $tokens): void {
    $f = __DIR__ . '/../moneta.php'; $tmp = $f . '.tmp';
    $old = umask(0077);
    $ok = @file_put_contents($tmp, "<?php return ['tokens' => " . var_export(array_values($tokens), true) . "];\n") !== false && @chmod($tmp, 0600) && @rename($tmp, $f);
    umask($old);
    if (!$ok) { @unlink($tmp); throw new RuntimeException('Token nejde uložit: web nemá právo zápisu do složky ' . dirname(__DIR__) . '. Vytvoř moneta.php ručně.'); }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($f, true);
}

/** Ověří token u banky a přidá ho. Vrací čísla účtů, které token vidí. */
function moneta_add(string $token): array {
    $token = trim($token);
    if (!preg_match('/^[A-Za-z0-9-]{20,100}$/', $token)) throw new RuntimeException('Tohle nevypadá jako token z banky.');
    $all = moneta_tokens();
    if (in_array($token, $all, true)) throw new RuntimeException('Tento token už je uložený.');
    $nums = array_map(fn($a) => explode('/', (string)($a['identification']['other'] ?? ''))[0], moneta_get('/my/accounts', $token)['accounts'] ?? []);
    if (!$nums) throw new RuntimeException('Token je platný, ale nevidí žádný účet.');
    moneta_save([...$all, $token]);
    return $nums;
}

/** GET na API. Token se nikdy nevypisuje ani nelogují se těla odpovědí. */
function moneta_get(string $path, string $token, array $q = []): array {
    if (!empty($GLOBALS['bank_http_mock'])) return ($GLOBALS['bank_http_mock'])($path, $q);
    $ch = curl_init(MONETA_BASE . $path . ($q ? '?' . http_build_query($q) : ''));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json', 'Cache-Control: no-cache']]);
    $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $cerr = curl_error($ch); curl_close($ch);
    if ($body === false) throw new RuntimeException('Banka není dostupná: ' . $cerr);
    $j = json_decode((string)$body, true);
    if ($code === 401 || $code === 403) throw new RuntimeException("Banka odmítla token (HTTP $code): vypršel, nebo nemá práva. Vytvoř nový v Internet Bance a vlož ho na stránce Banka.");
    if ($code !== 200 || !is_array($j)) throw new RuntimeException("Banka vrátila HTTP $code" . (isset($j['errors'][0]['message']) ? ': ' . $j['errors'][0]['message'] : ''));
    return $j;
}

/** Jeden pohyb z API → položka ve stejném tvaru jako z CSV. */
function moneta_item(array $t, int $acc): array {
    $d = $t['entryDetails']['transactionDetails'] ?? [];
    $in = ($t['creditDebitIndicator'] ?? '') === 'CRDT';
    $cents = (int)round(((float)($t['amount']['value'] ?? 0)) * 100);
    $book = (string)($t['bookingDate']['date'] ?? ''); $val = (string)($t['valueDate']['date'] ?? '');
    $date = $book ?: $val; $eff = min(array_filter([$book, $val]) ?: [$date]);
    $rp = $d['relatedParties'] ?? [];
    $name = trim((string)($in ? ($rp['debtor']['name'] ?? '') : ($rp['creditor']['name'] ?? '')));
    $un = $d['remittanceInformation']['unstructured'] ?? '';
    if (is_array($un)) $un = implode(' ', $un);
    $vsRaw = (string)($d['remittanceInformation']['structured']['creditorReferenceInformation']['reference'] ?? '');   // „VS:123 KS:0308 SS:…“
    return ['acc' => $acc, 'date' => $date, 'eff' => $eff, 'ref' => (string)($t['entryReference'] ?? ''), 'amount' => $in ? $cents : -$cents,
        'name' => $name, 'msg' => preg_replace('/\s+/', ' ', trim((string)$un)), 'p1' => trim((string)($d['references']['transactionDescription'] ?? '')),
        'vs' => preg_match('/VS:\s*(\d+)/i', $vsRaw, $m) ? $m[1] : '', 'done' => false];
}

/**
 * Stáhne pohyby z banky za posledních $days dní a zapíše je stejnou logikou jako CSV import.
 * $dry = vše se provede v transakci a vrátí zpět (jen ukáže, co by se stalo).
 * Nezúčtované (PDNG) pohyby a storna se nezapisují, jen se vypíšou.
 */
function bank_sync(PDO $pdo, int $days = 14, bool $dry = true): array {
    $days = max(1, min(90, $days));   // banka drží historii nejvýš 90 dní
    $tokens = moneta_tokens();
    if (!$tokens) throw new RuntimeException('Není uložený žádný token. Přidej ho na stránce Banka.');
    $byNum = []; foreach (accounts() as $a) $byNum[explode('/', (string)$a['number'])[0]] = (int)$a['id'];
    $from = date('c', strtotime("-$days days midnight")); $to = date('c');
    $r = ['dry' => $dry, 'days' => $days, 'accounts' => [], 'unknown' => [], 'pending' => [], 'reversal' => [], 'preview' => [], 'fetched' => 0,
        'cnt' => ['transfer' => 0, 'hold' => 0, 'split' => 0, 'inv' => 0, 'new' => 0, 'adopt' => 0, 'dup' => 0, 'old' => 0]];
    $items = []; $seen = [];
    foreach ($tokens as $tok) {
        foreach (moneta_get('/my/accounts', $tok)['accounts'] ?? [] as $a) {
            $num = explode('/', (string)($a['identification']['other'] ?? ''))[0];
            if (!isset($byNum[$num])) { $r['unknown'][] = $num; continue; }
            $acc = $byNum[$num]; $r['accounts'][] = $num; $page = 0;
            do {
                $j = moneta_get('/my/accounts/' . rawurlencode((string)$a['id']) . '/transactions', $tok, ['fromDate' => $from, 'toDate' => $to, 'size' => 100, 'page' => $page]);
                $fresh = 0;
                foreach ($j['transactions'] ?? [] as $t) {
                    $ref = (string)($t['entryReference'] ?? ''); if ($ref === '' || isset($seen[$acc . '|' . $ref])) continue;
                    $seen[$acc . '|' . $ref] = 1; $fresh++; $r['fetched']++;
                    if (($t['status'] ?? '') !== 'BOOK') {   // blokace na kartě apod.: zapíše se až po zaúčtování
                        $r['cnt']['hold']++; $r['pending'][] = $num . ' ' . (($t['creditDebitIndicator'] ?? '') === 'CRDT' ? '+' : '−') . number_format((float)($t['amount']['value'] ?? 0), 2, ',', ' '); continue;
                    }
                    if (!empty($t['reversalIndicator'])) { $r['reversal'][] = $ref; continue; }   // storno: nechat na ruční kontrolu
                    $it = moneta_item($t, $acc);
                    if ($it['eff'] === '' || is_locked($it['eff'])) { $r['cnt']['old']++; continue; }
                    $ex = $pdo->prepare('SELECT id FROM entries WHERE account_id = ? AND bank_ref = ?'); $ex->execute([$acc, $it['ref']]);
                    if ($ex->fetch()) { $r['cnt']['dup']++; continue; }
                    $items[] = $it;
                }
                $next = $j['nextPage'] ?? null;
                if ($next === null || $fresh === 0 || (int)$next <= $page) break;   // poslední stránka (nebo banka stránkování ignoruje)
                $page = (int)$next;
            } while ($page < 50);
        }
    }
    usort($items, fn($x, $y) => [$x['date'], $x['ref']] <=> [$y['date'], $y['ref']]);
    $pdo->beginTransaction();
    try {
        $r['cnt'] = bank_apply($pdo, $items, $r['cnt']);
        if ($dry && $items) {
            $in = implode(',', array_fill(0, count($items), '?'));
            $q = $pdo->prepare("SELECT entry_date, doc, descr, income, expense, kind, bank_ref FROM entries WHERE bank_ref IN ($in) ORDER BY entry_date, id");
            $q->execute(array_column($items, 'ref')); $r['preview'] = $q->fetchAll();
        }
        $dry ? $pdo->rollBack() : $pdo->commit();
    } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    $r['items'] = count($items);
    return $r;
}

function bank_report(array $r): string {
    $c = $r['cnt'];
    $s = ($r['dry'] ? "ZKUŠEBNÍ BĚH (nic se nezapsalo)\n" : "Staženo z banky\n")
       . 'Účty: ' . ($r['accounts'] ? implode(', ', $r['accounts']) : '—') . ", dní zpět: {$r['days']}, pohybů z banky: {$r['fetched']}\n"
       . "Nové položky: {$r['items']} → nově zapsáno {$c['new']}, spárováno s fakturou podle VS {$c['inv']}, převzato z ručních řádků {$c['adopt']} (z toho rozděleno {$c['split']}), průběžných {$c['transfer']}\n"
       . "Už v deníku: {$c['dup']}, uzavřené období: {$c['old']}, nezúčtované (čeká se): {$c['hold']}\n";
    if ($r['pending']) $s .= 'Nezúčtované: ' . implode('; ', $r['pending']) . "\n";
    if ($r['reversal']) $s .= 'POZOR storna (nezapsána, zkontroluj ručně): ' . implode(', ', $r['reversal']) . "\n";
    if ($r['unknown']) $s .= 'POZOR účty z banky, které nejsou v aplikaci: ' . implode(', ', $r['unknown']) . "\n";
    foreach ($r['preview'] as $p) $s .= sprintf("  %s  %-18s %10s  %s\n", $p['entry_date'], mb_substr((string)$p['doc'], 0, 18), $p['income'] > 0 ? '+' . number_format((float)$p['income'], 2, ',', ' ') : '−' . number_format((float)$p['expense'], 2, ',', ' '), mb_substr((string)$p['descr'], 0, 60));
    return $s;
}
