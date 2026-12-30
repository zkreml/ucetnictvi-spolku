<?php
declare(strict_types=1);
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
}
/** Bezpečnostní hlavičky poslané na každé stránce (samostatná funkce, ať jde ověřit testem bez skutečného HTTP). */
function security_headers(): array {
    return ['X-Frame-Options: DENY', "Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'", 'X-Content-Type-Options: nosniff'];
}
if (!headers_sent()) foreach (security_headers() as $h) header($h);
const STORAGE = __DIR__ . '/../storage';

// druh => [popis, typ(P/V/X), výchozí činnost, výchozí daňový]
const KINDS = [
    'dar'       => ['Přijatý dar',                'P', 'hlavni', 0],
    'clenske'   => ['Členský příspěvek',          'P', 'hlavni', 0],
    'sluzby'    => ['Prodej služeb / výrobků',    'P', 'vedlejsi', 1],
    'ostatni_p' => ['Ostatní příjem',             'P', 'hlavni', 0],
    'sluzby_v'  => ['Služby (výdaj)',             'V', 'hlavni', 0],
    'material'  => ['Materiál',                   'V', 'hlavni', 0],
    'zbozi_v'   => ['Zboží',                      'V', 'hlavni', 0],
    'majetek'   => ['Dlouhodobý majetek',         'V', 'hlavni', 0],
    'mzdy'      => ['Mzdy',                       'V', 'hlavni', 0],
    'ostatni_v' => ['Ostatní výdaj',              'V', 'hlavni', 0],
    'pruchozi'  => ['Průběžná položka (přesun mezi účty)', 'X', 'hlavni', 0],
];
const ACTIVITY = ['hlavni' => 'Hlavní', 'vedlejsi' => 'Vedlejší (hospodářská)'];
// druh ručně vedené položky knihy pohledávek a závazků => [popis, směr úhrady P=příjem/V=výdaj]
const CLAIM_KINDS = [
    'zavazek'          => ['Závazek',               'V'],
    'pohledavka'       => ['Jiná pohledávka',       'P'],
    'pujcka_prijata'   => ['Zápůjčka přijatá',      'V'],
    'pujcka_poskytnuta'=> ['Zápůjčka poskytnutá',   'P'],
];
// návrh druhu řádku deníku při „Zapsat úhradu do deníku" podle druhu položky knihy (uživatel ho může přepsat)
const CLAIM_ENTRY_KIND = ['zavazek' => 'sluzby_v', 'pohledavka' => 'ostatni_p', 'pujcka_prijata' => 'ostatni_v', 'pujcka_poskytnuta' => 'ostatni_p'];
// druh majetku pro roční přehled => [popis, řádek přehledu A]
const ASSET_KINDS = [
    'nehmotny' => ['Dlouhodobý nehmotný majetek', '01'],
    'hmotny'   => ['Dlouhodobý hmotný majetek',   '02'],
    'financni' => ['Finanční majetek',            '03'],
    'ceniny'   => ['Ceniny',                      '04'],
    'zasoby'   => ['Zásoby',                       '06'],
    'ostatni'  => ['Ostatní majetek',             '09'],
];

function cfg(): array {
    static $c = null;
    if ($c) return $c;
    $c = ['dsn' => '', 'user' => '', 'pass' => '', 'org' => ''];
    if (getenv('UCTO_DSN')) { $c['dsn'] = (string)getenv('UCTO_DSN'); $c['user'] = (string)getenv('UCTO_USER'); $c['pass'] = (string)getenv('UCTO_PASS'); }   // Docker / testy
    elseif (is_file(__DIR__ . '/../config.local.php')) $c = array_merge($c, require __DIR__ . '/../config.local.php');   // zapisuje instalace.php
    elseif (is_file(__DIR__ . '/config.local.php')) $c = array_merge($c, require __DIR__ . '/config.local.php');
    elseif (getenv('CLOUDRON_MYSQL_HOST')) {
        $c['dsn'] = 'mysql:host=' . getenv('CLOUDRON_MYSQL_HOST') . ';port=' . (getenv('CLOUDRON_MYSQL_PORT') ?: '3306')
            . ';dbname=' . getenv('CLOUDRON_MYSQL_DATABASE') . ';charset=utf8mb4';
        $c['user'] = (string)getenv('CLOUDRON_MYSQL_USERNAME');
        $c['pass'] = (string)getenv('CLOUDRON_MYSQL_PASSWORD');
    }
    return $c;
}

/** Obsah konfiguračního souboru bez hesla (k ručnímu vytvoření). */
function config_php(array $c): string { if (isset($c['pass'])) $c['pass'] = 'HESLO'; return "<?php return " . var_export($c, true) . ";\n"; }
/** Uloží konfiguraci (hesla, tokeny) vedle složky public/, tedy mimo web, s právy 600. */
function save_config(string $name, array $c): bool {
    $f = dirname(__DIR__) . '/' . $name; $tmp = $f . '.' . bin2hex(random_bytes(6)) . '.php';
    $old = umask(0077);
    $ok = @file_put_contents($tmp, "<?php return " . var_export($c, true) . ";\n") !== false && @chmod($tmp, 0600) && @rename($tmp, $f);
    umask($old);
    if (!$ok) { @unlink($tmp); return false; }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($f, true);
    return true;
}

function db(): PDO {
    static $p = null;
    if ($p) return $p;
    $c = cfg();
    if ($c['dsn'] === '') { if (PHP_SAPI !== 'cli') header('Location: instalace.php'); exit("Není nastavená databáze, otevři aplikaci v prohlížeči.\n"); }
    try { $p = new PDO($c['dsn'], $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); }
    catch (PDOException $e) { error_log('ucetnictvi: databáze: ' . $e->getMessage()); if (PHP_SAPI !== 'cli') { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); } exit("Databáze teď neodpovídá. Zkus to za chvíli, podrobnosti jsou v logu serveru.\n"); }
    install($p);
    return $p;
}

function install(PDO $p): void {
    $my = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $p->exec("CREATE TABLE IF NOT EXISTS users (id $pk, username VARCHAR(64) NOT NULL UNIQUE, pw VARCHAR(255) NOT NULL)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS accounts (id $pk, name VARCHAR(80) NOT NULL, number VARCHAR(40) NOT NULL DEFAULT '')$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS entries (id $pk, entry_date DATE NOT NULL, doc VARCHAR(80) NOT NULL DEFAULT '',
        descr VARCHAR(255) NOT NULL, account_id INT NOT NULL, income DECIMAL(12,2) NOT NULL DEFAULT 0, expense DECIMAL(12,2) NOT NULL DEFAULT 0,
        activity VARCHAR(10) NOT NULL DEFAULT 'hlavni', kind VARCHAR(20) NOT NULL, taxable TINYINT NOT NULL DEFAULT 0,
        vedl_pct DECIMAL(5,2) NOT NULL DEFAULT 0, bank_ref VARCHAR(80) NULL, reviewed TINYINT NOT NULL DEFAULT 1,
        note VARCHAR(255) NOT NULL DEFAULT '', UNIQUE (account_id, bank_ref))$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(40) NOT NULL PRIMARY KEY, v TEXT NOT NULL)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS invoices (id $pk, number VARCHAR(20) NOT NULL UNIQUE, issue_date DATE NOT NULL, due_date DATE NOT NULL,
        cust_name VARCHAR(160) NOT NULL, cust_addr VARCHAR(255) NOT NULL DEFAULT '', cust_ico VARCHAR(20) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT '', cancelled TINYINT NOT NULL DEFAULT 0)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS invoice_items (id $pk, invoice_id INT NOT NULL, descr VARCHAR(255) NOT NULL, qty DECIMAL(10,2) NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL DEFAULT 0)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS contacts (id $pk, name VARCHAR(160) NOT NULL, addr VARCHAR(255) NOT NULL DEFAULT '', ico VARCHAR(20) NOT NULL DEFAULT '', email VARCHAR(120) NOT NULL DEFAULT '', note VARCHAR(255) NOT NULL DEFAULT '')$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS pricelist (id $pk, name VARCHAR(160) NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, unit VARCHAR(20) NOT NULL DEFAULT 'měsíc', sort INT NOT NULL DEFAULT 0)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS recurring (id $pk, contact_id INT NOT NULL, every_months INT NOT NULL DEFAULT 1, next_date DATE NOT NULL, active TINYINT NOT NULL DEFAULT 1, note VARCHAR(255) NOT NULL DEFAULT '')$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS recurring_items (id $pk, recurring_id INT NOT NULL, descr VARCHAR(255) NOT NULL, qty DECIMAL(10,2) NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL DEFAULT 0)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS donations (id $pk, number VARCHAR(20) NOT NULL UNIQUE, issue_date DATE NOT NULL, received_date DATE NOT NULL, amount DECIMAL(12,2) NOT NULL,
        donor_name VARCHAR(160) NOT NULL, donor_addr VARCHAR(255) NOT NULL DEFAULT '', donor_ico VARCHAR(20) NOT NULL DEFAULT '', purpose VARCHAR(255) NOT NULL DEFAULT '', entry_id INT NULL, cancelled TINYINT NOT NULL DEFAULT 0)$tail");
    try { $p->query('SELECT items FROM donations LIMIT 0'); } catch (PDOException $e) { $p->exec("ALTER TABLE donations ADD COLUMN items TEXT NULL"); }
    try { $p->query('SELECT pay_account FROM invoices LIMIT 0'); } catch (PDOException $e) { $p->exec("ALTER TABLE invoices ADD COLUMN pay_account VARCHAR(40) NOT NULL DEFAULT ''"); }
    foreach (['sent_at' => 'DATETIME NULL', 'sent_to' => "VARCHAR(160) NOT NULL DEFAULT ''"] as $col => $def) { try { $p->query("SELECT $col FROM invoices LIMIT 0"); } catch (PDOException $e) { $p->exec("ALTER TABLE invoices ADD COLUMN $col $def"); } }
    foreach (['auto_send' => 'TINYINT NOT NULL DEFAULT 0', 'until' => 'DATE NULL'] as $col => $def) { try { $p->query("SELECT `$col` FROM recurring LIMIT 0"); } catch (PDOException $e) { $p->exec("ALTER TABLE recurring ADD COLUMN `$col` $def"); } }
    foreach (['invoice_items', 'recurring_items'] as $t) { try { $p->query("SELECT unit FROM $t LIMIT 0"); } catch (PDOException $e) { $p->exec("ALTER TABLE $t ADD COLUMN unit VARCHAR(20) NOT NULL DEFAULT ''"); } }
    $p->exec("CREATE TABLE IF NOT EXISTS attachments (id $pk, entry_id INT NOT NULL, filename VARCHAR(200) NOT NULL, stored_name VARCHAR(64) NOT NULL)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS balances (id $pk, account_id INT NOT NULL, bal_date DATE NOT NULL, amount DECIMAL(14,2) NOT NULL, UNIQUE (account_id, bal_date))$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS statements (id $pk, account_id INT NOT NULL, period CHAR(7) NOT NULL, filename VARCHAR(200) NOT NULL, stored_name VARCHAR(64) NOT NULL, uploaded_at DATETIME NOT NULL)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS claims (id $pk, number VARCHAR(20) NOT NULL UNIQUE, kind VARCHAR(20) NOT NULL, counterparty_name VARCHAR(160) NOT NULL DEFAULT '',
        counterparty_ico VARCHAR(20) NOT NULL DEFAULT '', supplier_doc VARCHAR(40) NOT NULL DEFAULT '', vs VARCHAR(20) NOT NULL DEFAULT '', issue_date DATE NOT NULL, due_date DATE NOT NULL,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0, note VARCHAR(255) NOT NULL DEFAULT '', cancelled TINYINT NOT NULL DEFAULT 0)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS claim_payments (id $pk, claim_id INT NOT NULL, entry_id INT NOT NULL UNIQUE)$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS assets (id $pk, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, acquired DATE NOT NULL,
        value DECIMAL(14,2) NOT NULL DEFAULT 0, disposed DATE NULL, entry_id INT NULL UNIQUE, note VARCHAR(255) NOT NULL DEFAULT '')$tail");
    $p->exec("CREATE TABLE IF NOT EXISTS login_fails (id $pk, kind VARCHAR(10) NOT NULL, ident VARCHAR(190) NOT NULL, created_at INT NOT NULL)$tail");
    try { $p->query('SELECT sess_ver FROM users LIMIT 0'); } catch (PDOException $e) { $p->exec('ALTER TABLE users ADD COLUMN sess_ver INT NOT NULL DEFAULT 0'); }
}

const SETTING_DEFAULTS = [
    'org' => '', 'ico' => '', 'address' => '', 'court' => '',
    'bank_account' => '', 'bank_code' => '0600', 'iban' => '', 'invoice_note' => '', 'due_days' => '14',
    'dic' => '', 'signer_name' => '', 'signer_role' => 'předseda', 'copy_to' => '', 'email' => '', 'phone' => '', 'web' => '',
];
function setting(string $k): string {
    static $c = null;
    if ($c === null) { $c = SETTING_DEFAULTS; foreach (db()->query('SELECT k, v FROM settings') as $r) $c[$r['k']] = $r['v']; }
    return $c[$k] ?? '';
}
/** Pevný údaj o DPH (vždy na faktuře) + volitelná poznámka z nastavení (bez duplicity). */
function vat_note_html(): string {
    $n = trim(setting('invoice_note')); $o = '<div style="margin-top:4px">Nejsme plátci DPH.</div>';
    if ($n !== '' && stripos($n, 'plátc') === false) $o .= '<div style="margin-top:2px">' . h($n) . '</div>';
    return $o;
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
/** Ochrana buňky CSV proti tzv. CSV/formula injection – text začínající =, +, -, @, tabulátorem nebo CR dostane na
 *  začátek apostrof (Excel/Calc ho pak nebere jako vzorec). Čísla (i záporná, s čárkou nebo tečkou) a data se nemění. */
function csv_safe(string $v): string {
    if ($v === '') return $v;
    if (preg_match('/^-?\d+([.,]\d+)?$/', $v) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', $v)) return $v;
    return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
}
/** Zapíše řádek CSV se všemi buňkami ošetřenými přes csv_safe() – jediné místo, kudy jde do exportů text. */
function csv_row($fh, array $row, string $delim = ';'): void {
    fputcsv($fh, array_map(fn($v) => csv_safe((string)$v), $row), $delim, '"', '');   // prázdný escape: PHP 8.4+ jinak hlásí varování, které by se zapsalo do souboru
}
function cents($v): int { return (int)round(((float)str_replace([' ', ','], ['', '.'], (string)$v)) * 100); }
function czk(int $c): string { return number_format($c / 100, 2, ',', ' '); }

function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . csrf() . '">'; }
function csrf_check(): void {
    $t = (string)($_POST['csrf'] ?? '');
    if ($t === '' || !hash_equals($_SESSION['csrf'] ?? '', $t)) { http_response_code(400); exit('Neplatný CSRF token.'); }
}

// ---- TOTP (RFC 6238), 2FA při přihlášení ----
function b32enc(string $b): string { $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; foreach (str_split($b) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT); $o = ''; foreach (str_split($bits, 5) as $c) $o .= $a[bindec(str_pad($c, 5, '0'))]; return $o; }
function b32dec(string $s): string { $a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = ''; foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s))) as $c) $bits .= str_pad(decbin(strpos($a, $c)), 5, '0', STR_PAD_LEFT); $o = ''; foreach (str_split($bits, 8) as $c) if (strlen($c) === 8) $o .= chr(bindec($c)); return $o; }
function totp_code(string $secret, int $step): string {
    $h = hash_hmac('sha1', pack('N2', 0, $step), b32dec($secret), true); $o = ord($h[19]) & 15;
    $v = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($v % 1000000), 6, '0', STR_PAD_LEFT);
}
function db_setting(string $k): string { $st = db()->prepare('SELECT v FROM settings WHERE k = ?'); $st->execute([$k]); return (string)($st->fetchColumn() ?: ''); }
function db_set(string $k, string $v): void { db()->prepare('DELETE FROM settings WHERE k = ?')->execute([$k]); if ($v !== '') db()->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]); }
function totp_secret(): string { return db_setting('totp_secret'); }
/** Ověří kód (±1 krok), každý krok jde použít jen jednou (proti opakování). */
function totp_verify(string $secret, string $code, bool $consume = true): bool {
    $code = preg_replace('/\D/', '', $code); if (strlen($code) !== 6 || $secret === '') return false;
    $now = intdiv(time(), 30); $last = (int)db_setting('totp_last');
    for ($d = -1; $d <= 1; $d++) {
        $st = $now + $d;
        if ($st > $last && hash_equals(totp_code($secret, $st), $code)) { if ($consume) db_set('totp_last', (string)$st); return true; }
    }
    return false;
}

// ---- přihlášení: omezení počtu pokusů v databázi (přežije i restart, sdílí se napříč procesy/workery) ----
/** Falešný hash hesla (stejně pomalý jako skutečné ověření), aby šlo z časování poznat, že účet neexistuje. */
function fake_pw_hash(): string {
    static $h = null;
    if ($h === null) $h = password_hash('nahodne-heslo-pro-neexistujici-ucet', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT);
    return $h;
}
/** Sloupec login_fails.ident má VARCHAR(190) – delší jméno by na MySQL ve strict mode shodilo INSERT chybou. */
function login_ident(string $ident): string { return mb_substr($ident, 0, 190); }
/** Kolik vteřin ještě čekat, než půjde zkusit další pokus (0 = teď). Od 5. chyby roste až po $capSeconds,
 *  a protože se počítá jen z posledních 24 hodin, nejde se takhle zamknout natrvalo.
 *  Jméno uživatele (na rozdíl od IP) může znát kdokoliv, proto má pw_user mnohem nižší strop než IP a 2FA kód. */
function login_wait(string $kind, string $ident, int $capSeconds = 900): int {
    $ident = login_ident($ident);
    $st = db()->prepare('SELECT COUNT(*) c, MAX(created_at) t FROM login_fails WHERE kind = ? AND ident = ? AND created_at > ?');
    $st->execute([$kind, $ident, time() - 86400]);
    $r = $st->fetch(); $n = (int)($r['c'] ?? 0);
    if ($n < 5) return 0;
    $wait = (int)min($capSeconds, 15 * 2 ** min($n - 5, 10));
    return max(0, ((int)$r['t'] + $wait) - time());
}
function login_fail(string $kind, string $ident): void {
    $ident = login_ident($ident);
    db()->prepare('INSERT INTO login_fails (kind, ident, created_at) VALUES (?, ?, ?)')->execute([$kind, $ident, time()]);
    db()->prepare('DELETE FROM login_fails WHERE created_at < ?')->execute([time() - 86400]);
}
function login_clear(string $kind, string $ident): void { db()->prepare('DELETE FROM login_fails WHERE kind = ? AND ident = ?')->execute([$kind, login_ident($ident)]); }
/** Skutečná IP návštěvníka. Za Cloudronovým proxy (nastaveno CLOUDRON_PROXY_IP a spojení přesně odtamtud přišlo)
 *  se bere poslední adresa z X-Forwarded-For – tu tam dopsal proxy, ne návštěvník. Jinak (přímý přístup, cizí proxy)
 *  se hlavičce nevěří vůbec, protože tu si návštěvník může vymyslet celou. */
function client_ip(): string {
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $proxy = (string)(getenv('CLOUDRON_PROXY_IP') ?: '');
    if ($proxy !== '' && $remote === $proxy) {
        $parts = array_map('trim', explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        $last = end($parts);
        if ($last !== false && $last !== '' && filter_var($last, FILTER_VALIDATE_IP) !== false) return $last;
    }
    return $remote;
}

function require_login(): void {
    $n = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($n === 0) { header('Location: login.php?setup=1'); exit; }
    if (empty($_SESSION['uid'])) { header('Location: login.php'); exit; }
    // po změně hesla se tahle relace (se starým sess_ver) pozná a odhlásí – ostatní přihlášení tím zanikají
    $st = db()->prepare('SELECT sess_ver FROM users WHERE id = ?'); $st->execute([$_SESSION['uid']]); $v = $st->fetchColumn();
    if ($v === false || (int)$v !== (int)($_SESSION['sess_ver'] ?? 0)) { $_SESSION = []; session_destroy(); header('Location: login.php'); exit; }
}

function head(string $title): void {
    $self = basename($_SERVER['SCRIPT_NAME']);
    $nav = ['index.php' => 'Deník', 'entry.php' => '+ Záznam', 'import.php' => 'Import z banky', 'invoices.php' => 'Faktury', 'claims.php' => 'Pohledávky a závazky', 'prehled.php' => 'Roční přehled', 'report.php' => 'Výkaz', 'export.php' => 'Export CSV', 'export_zip.php' => 'Podklady (ZIP)', 'vypisy.php' => 'Výpisy', 'uzaverka.php' => 'Uzávěrka', 'settings.php' => 'Nastavení'];
    echo '<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . ' – Účetnictví</title><style>
:root{--bg:#fff;--fg:#1d2433;--mu:#667;--ln:#d8dce6;--ac:#2456c5;--hd:#eef2fb;--wa:#fff4d6;--ok:#e3f5e8;--bt:#fff}
@media(prefers-color-scheme:dark){:root{--bg:#14171f;--fg:#e6e9f2;--mu:#99a;--ln:#2d3344;--ac:#7aa2ff;--hd:#1d2330;--wa:#3a3216;--ok:#17301f;--bt:#0b1020}}
body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.5 system-ui,sans-serif}
a,a:visited{color:var(--ac);text-decoration:underline}a:hover{filter:brightness(1.2)}
header{border-bottom:1px solid var(--ln);padding:8px 16px;display:flex;gap:16px;flex-wrap:wrap;align-items:center}
header a{color:var(--ac);text-decoration:none}header a.on{font-weight:700}main{padding:16px;max-width:1300px;margin:auto}
table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid var(--ln);padding:6px 10px;text-align:left;vertical-align:top}
th{background:var(--hd)}td.n,th.n{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
td:first-child{white-space:nowrap}tr.rev td{background:var(--wa)}tr.tot td{font-weight:700;background:var(--hd)}
input,select,button,textarea{font:inherit;padding:5px 8px;background:var(--bg);color:var(--fg);border:1px solid var(--ln);border-radius:4px}
button,.btn,a.btn,a.btn:visited{background:var(--ac);color:var(--bt);font-weight:600;border:0;cursor:pointer;text-decoration:none;padding:6px 12px;border-radius:4px;display:inline-block}
label{display:block;margin:8px 0 2px;color:var(--mu)}.lnk{background:none;border:0;color:var(--ac);text-decoration:underline;cursor:pointer;font:inherit;padding:0}.row{display:flex;gap:12px;flex-wrap:wrap;align-items:end}.msg{background:var(--ok);padding:8px 12px;border-radius:4px;margin:8px 0}
.err{background:var(--wa)}.mu{color:var(--mu)}@media print{header,.noprint{display:none}main{padding:0}}
@media(max-width:700px){table{font-size:12px}}
</style></head><body><header><b>' . h((cfg()['dsn'] !== '' ? setting('org') : '') ?: 'Účetnictví spolku') . '</b>';
    if (!empty($_SESSION['uid'])) {
        foreach ($nav as $u => $t) echo '<a href="' . $u . '"' . ($u === $self ? ' class="on"' : '') . '>' . h($t) . '</a>';
        echo '<span style="flex:1"></span><a href="login.php?out=1">Odhlásit</a>';
    }
    echo '</header><main><h2>' . h($title) . '</h2>';
}
function add_months(string $d, int $m): string {
    $t = new DateTime($d); $day = (int)$t->format('j'); $t->modify('first day of this month')->modify("+$m month");
    return $t->setDate((int)$t->format('Y'), (int)$t->format('n'), min($day, (int)$t->format('t')))->format('Y-m-d');
}
function rec_due(): int { $s = db()->prepare('SELECT COUNT(*) FROM recurring WHERE active = 1 AND next_date <= ? AND (`until` IS NULL OR next_date <= `until`)'); $s->execute([date('Y-m-d')]); return (int)$s->fetchColumn(); }
function rec_banner(): void { if ($n = rec_due()) echo '<div class="msg err">K vystavení: <b>' . $n . '</b> pravidelných faktur – <a href="recurring.php">otevřít</a></div>'; }
function sub_nav(): void { echo '<p><a class="btn" href="invoice.php">+ Nová faktura</a> <a href="invoices.php">Faktury</a> · <a href="recurring.php">Pravidelné</a> · <a href="contacts.php">Kontakty</a> · <a href="pricelist.php">Ceník</a> · <a href="dary.php">Potvrzení o daru</a> · <a href="stripe.php">Stripe</a> · <a href="vypisy.php">Výpisy</a> · <a href="zustatky.php">Kontrola zůstatku</a> · <a href="uzaverka.php">Uzávěrka</a> · <a href="bank_sync.php">Banka (API)</a></p>'; }
function next_number(PDO $pdo, string $date): string {
    // formát RRRR-NN; bere v úvahu i vydané faktury zapsané jen v deníku jako doklad
    $y = substr($date, 0, 4); $max = 0;
    foreach ([['SELECT number FROM invoices WHERE number LIKE ?'], ['SELECT doc FROM entries WHERE doc LIKE ?']] as [$q]) {
        $st = $pdo->prepare($q); $st->execute([$y . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) if (preg_match('/^' . $y . '-?(\d{2,3})$/', trim($n), $x)) $max = max($max, (int)$x[1]);
    }
    return $y . '-' . str_pad((string)($max + 1), 2, '0', STR_PAD_LEFT);
}
// QR knihovna (chillerlan/php-qrcode, MIT/Apache) – bez composeru
spl_autoload_register(function (string $c): void {
    foreach (['chillerlan\\QRCode\\' => 'php-qrcode', 'chillerlan\\Settings\\' => 'php-settings-container'] as $ns => $dir)
        if (str_starts_with($c, $ns)) { $f = __DIR__ . "/vendor/chillerlan/$dir/src/" . str_replace('\\', '/', substr($c, strlen($ns))) . '.php'; if (is_file($f)) require $f; }
});
function cz_iban(string $acc): string {
    if (!preg_match('~^(?:(\d{1,6})-)?(\d{2,10})/(\d{4})$~', trim($acc), $m)) return '';
    $bban = $m[3] . str_pad($m[1], 6, '0', STR_PAD_LEFT) . str_pad($m[2], 10, '0', STR_PAD_LEFT);
    $r = 0; foreach (str_split($bban . '123500') as $d) $r = ($r * 10 + (int)$d) % 97;
    return 'CZ' . str_pad((string)(98 - $r), 2, '0', STR_PAD_LEFT) . $bban;
}
function invoice_iban(string $acc = ''): string { $acc = $acc ?: setting('bank_account'); return cz_iban($acc) ?: preg_replace('/\s+/', '', setting('iban')); }
function qr_svg_uri(string $text): string {
    $o = new chillerlan\QRCode\QROptions(['outputType' => chillerlan\QRCode\Output\QRMarkupSVG::class, 'outputBase64' => true, 'eccLevel' => chillerlan\QRCode\Common\EccLevel::M, 'addQuietzone' => true, 'quietzoneSize' => 1, 'drawLightModules' => false, 'svgAddXmlHeader' => false]);
    return (new chillerlan\QRCode\QRCode($o))->render($text);
}
function logo_uri(): string {
    $f = setting('logo'); $p = $f ? STORAGE . '/' . basename($f) : '';
    if (!$f || !is_file($p)) return '';
    $t = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml'][strtolower(pathinfo($p, PATHINFO_EXTENSION))] ?? '';
    return $t ? 'data:' . $t . ';base64,' . base64_encode(file_get_contents($p)) : '';
}
function qr_png_uri(string $text): string {
    $o = new chillerlan\QRCode\QROptions(['outputType' => chillerlan\QRCode\Output\QRGdImagePNG::class, 'outputBase64' => true, 'eccLevel' => chillerlan\QRCode\Common\EccLevel::M, 'addQuietzone' => true, 'quietzoneSize' => 1, 'scale' => 6]);
    return (new chillerlan\QRCode\QRCode($o))->render($text);
}
function pdf_available(): bool { $a = __DIR__ . '/../vendor/autoload.php'; if (!is_file($a)) return false; require_once $a; return class_exists('Dompdf\\Dompdf'); }
function foot(): void { echo '</main></body></html>'; }

/** Uzávěrka: do tohoto data (včetně) se nesmí zapisovat. */
function lock_until(): string { return db_setting('lock_until'); }
function is_locked(string $d): bool { $l = lock_until(); return $l !== '' && $d !== '' && $d <= $l; }
/** Částka zadaná člověkem („12 345,67“, „-50“) v haléřích, nebo null. */
function parse_amount(string $s): ?int {
    $s = str_replace(['−', ','], ['-', '.'], preg_replace('/[\s\x{00A0}\x{202F}]|Kč/u', '', $s) ?? '');
    return preg_match('/^-?\d{1,11}(\.\d{1,2})?$/', $s) ? (int)round((float)$s * 100) : null;
}
/** Počáteční stav účtu v haléřích (peníze na účtu před prvním záznamem v deníku). */
function opening(int $acc): int { return (int)db_setting('opening_' . $acc); }
/** Kontroly zůstatku účtu od nejstarší: bank/book/diff v haléřích, new = o kolik se rozdíl změnil od minulé kontroly. */
function balance_checks(int $acc): array {
    $st = db()->prepare('SELECT id, bal_date, amount FROM balances WHERE account_id = ? ORDER BY bal_date'); $st->execute([$acc]); $o = []; $prev = 0;
    $sum = db()->prepare('SELECT COALESCE(SUM(income), 0) i, COALESCE(SUM(expense), 0) x FROM entries WHERE account_id = ? AND entry_date <= ?');
    foreach ($st->fetchAll() as $b) {
        $sum->execute([$acc, $b['bal_date']]); $s = $sum->fetch(); $sum->closeCursor();
        $bank = cents($b['amount']); $book = opening($acc) + cents($s['i']) - cents($s['x']); $diff = $bank - $book;
        $o[] = ['id' => (int)$b['id'], 'date' => (string)$b['bal_date'], 'bank' => $bank, 'book' => $book, 'diff' => $diff, 'new' => $diff - $prev]; $prev = $diff;
    }
    return $o;
}
function accounts(): array { return db()->query('SELECT * FROM accounts ORDER BY id')->fetchAll(); }

// Vystaví fakturu z pravidelné šablony a posune další datum. Vrací id nové faktury.
function issue_recurring(PDO $pdo, int $eid): int {
    $r = $pdo->prepare('SELECT r.*, c.name, c.addr, c.ico FROM recurring r JOIN contacts c ON c.id = r.contact_id WHERE r.id = ?'); $r->execute([$eid]); $r = $r->fetch() ?: throw new RuntimeException('Šablona neexistuje.');
    $it = $pdo->prepare('SELECT * FROM recurring_items WHERE recurring_id = ? ORDER BY id'); $it->execute([$eid]); $items = $it->fetchAll();
    $a = new DateTime($r['next_date']); $b = new DateTime(add_months($r['next_date'], (int)$r['every_months'])); $b->modify('-1 day');
    $per = (int)$r['every_months'] === 1 ? $a->format('n/Y') : $a->format('n/Y') . '–' . $b->format('n/Y');
    $today = date('Y-m-d'); $due = date('Y-m-d', strtotime('+' . (int)setting('due_days') . ' days'));
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled) VALUES (?,?,?,?,?,?,?,0)')->execute([next_number($pdo, $today), $today, $due, $r['name'], $r['addr'], $r['ico'], $r['note']]);
    $nid = (int)$pdo->lastInsertId();
    foreach ($items as $x) $pdo->prepare('INSERT INTO invoice_items (invoice_id, descr, qty, unit, unit_price) VALUES (?,?,?,?,?)')->execute([$nid, str_replace('{obdobi}', $per, $x['descr']), $x['qty'], $x['unit'], $x['unit_price']]);
    $pdo->prepare('UPDATE recurring SET next_date = ? WHERE id = ?')->execute([add_months($r['next_date'], (int)$r['every_months']), $eid]);
    $pdo->commit();
    return $nid;
}

// Datum úhrady faktury = první příjem v deníku s dokladem = číslo faktury (jinak null)
function invoice_paid_date(string $number): ?string {
    $q = db()->prepare("SELECT MIN(entry_date) FROM entries WHERE doc = ? AND income > 0"); $q->execute([$number]);
    return $q->fetchColumn() ?: null;
}

// vlastní číslo pro knihu pohledávek a závazků, tvar Z-RRRR-NN (ať se nepletou s čísly faktur)
function next_claim_number(PDO $pdo, string $date): string {
    $y = substr($date, 0, 4); $max = 0;
    $st = $pdo->prepare('SELECT number FROM claims WHERE number LIKE ?'); $st->execute(['Z-' . $y . '-%']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) if (preg_match('/^Z-' . $y . '-(\d{2,3})$/', trim($n), $x)) $max = max($max, (int)$x[1]);
    return 'Z-' . $y . '-' . str_pad((string)($max + 1), 2, '0', STR_PAD_LEFT);
}
// Kolik je k datu $toDate uhrazeno na ručně vedenou položku (v haléřích), podle spárovaných řádků deníku.
function claim_paid(int $id, string $toDate): int {
    $st = db()->prepare("SELECT COALESCE(SUM(e.income + e.expense), 0) FROM claim_payments cp JOIN entries e ON e.id = cp.entry_id WHERE cp.claim_id = ? AND e.entry_date <= ?");
    $st->execute([$id, $toDate]);
    return cents((string)$st->fetchColumn());
}
/** Skutečná platnost kalendářního data (ne jen tvar RRRR-MM-DD). */
function valid_date(string $d): bool {
    return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}
/** [sloupec částky, opačný sloupec] v deníku podle směru úhrady daného druhu položky knihy. */
function claim_cols(string $kind): array {
    $dir = CLAIM_KINDS[$kind][1] ?? 'V';
    return $dir === 'V' ? ['expense', 'income'] : ['income', 'expense'];
}
/** Řádky deníku k nabídnutí k párování: nespárované, ve správném směru. Přesná shoda (částka/VS/doklad) první,
 *  dál podle ručního hledání (text v popisu/poznámce, částka nebo datum) – aby šla najít i částečná úhrada bez VS. */
function claim_candidates(PDO $pdo, string $col, string $oth, int $remaining, string $vs, string $doc, string $search): array {
    $rows = $pdo->query("SELECT e.* FROM entries e WHERE e.$col > 0 AND e.$oth = 0 AND e.id NOT IN (SELECT entry_id FROM claim_payments) ORDER BY e.entry_date DESC")->fetchAll();
    $search = trim($search);
    $searchAmt = $search !== '' ? cents($search) : null;
    $searchDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $search) ? $search : null;
    $out = [];
    foreach ($rows as $e) {
        $exact = cents($e[$col]) === $remaining
            || ($vs !== '' && (str_contains((string)$e['note'], $vs) || str_contains((string)$e['descr'], $vs)))
            || ($doc !== '' && (str_contains((string)$e['note'], $doc) || str_contains((string)$e['descr'], $doc)));
        $found = $exact || ($search !== '' && (
            ($searchAmt && cents($e[$col]) === $searchAmt)
            || ($searchDate !== null && $e['entry_date'] === $searchDate)
            || str_contains(mb_strtolower((string)$e['descr']), mb_strtolower($search))
            || str_contains(mb_strtolower((string)$e['note']), mb_strtolower($search))
        ));
        if ($found) $out[] = ['e' => $e, 'exact' => $exact];
    }
    usort($out, fn($a, $b) => $b['exact'] <=> $a['exact']);
    return array_slice(array_map(fn($x) => $x['e'], $out), 0, 30);
}
/** Stav knihy pohledávek a závazků k datu $toDate: co vzniklo do toho dne a kolik z toho zbývá (po odečtení úhrad do téhož dne). */
function claims_book(string $toDate): array {
    $pdo = db(); $out = ['pohledavky' => [], 'zavazky' => []];
    $inv = $pdo->prepare("SELECT i.*, (SELECT COALESCE(SUM(qty*unit_price),0) FROM invoice_items t WHERE t.invoice_id = i.id) AS total,
        (SELECT COALESCE(SUM(income),0) FROM entries WHERE doc = i.number AND entry_date <= ?) AS paid FROM invoices i WHERE i.issue_date <= ? ORDER BY i.issue_date, i.number");
    $inv->execute([$toDate, $toDate]);
    foreach ($inv->fetchAll() as $r) {
        $amount = cents($r['total']); $paid = $r['cancelled'] ? $amount : cents((string)$r['paid']);
        $out['pohledavky'][] = ['source' => 'invoice', 'id' => (int)$r['id'], 'number' => $r['number'], 'counterparty' => $r['cust_name'],
            'ico' => $r['cust_ico'], 'doc' => '', 'vs' => preg_replace('/\D/', '', $r['number']), 'issue_date' => $r['issue_date'], 'due_date' => $r['due_date'],
            'amount' => $amount, 'paid' => $paid, 'remaining' => $amount - $paid, 'note' => $r['note'], 'cancelled' => (int)$r['cancelled']];
    }
    $cl = $pdo->prepare('SELECT * FROM claims WHERE issue_date <= ? ORDER BY issue_date, number'); $cl->execute([$toDate]);
    foreach ($cl->fetchAll() as $r) {
        $amount = cents($r['amount']); $paid = $r['cancelled'] ? $amount : claim_paid((int)$r['id'], $toDate);
        $row = ['source' => 'claim', 'id' => (int)$r['id'], 'kind' => $r['kind'], 'number' => $r['number'], 'counterparty' => $r['counterparty_name'],
            'ico' => $r['counterparty_ico'], 'doc' => $r['supplier_doc'], 'vs' => $r['vs'], 'issue_date' => $r['issue_date'], 'due_date' => $r['due_date'],
            'amount' => $amount, 'paid' => $paid, 'remaining' => $amount - $paid, 'note' => $r['note'], 'cancelled' => (int)$r['cancelled']];
        $out[CLAIM_KINDS[$r['kind']][1] === 'P' ? 'pohledavky' : 'zavazky'][] = $row;
    }
    usort($out['pohledavky'], fn($a, $b) => $a['issue_date'] <=> $b['issue_date']);
    usort($out['zavazky'], fn($a, $b) => $a['issue_date'] <=> $b['issue_date']);
    return $out;
}
function claim_status(array $r, string $toDate): string {
    if ($r['cancelled']) return 'stornováno';
    if ($r['remaining'] <= 0) return 'uhrazeno';
    return $r['due_date'] < $toDate ? 'po splatnosti' : 'otevřeno';
}
/** Je účet vedený jako pokladna (hotovost)? Uloženo v nastavení cash_<id>, ať se nemění tabulka accounts. */
function acc_is_cash(int $acc): bool { return db_setting('cash_' . $acc) === '1'; }
/** Zůstatek účtu podle deníku k datu (včetně) v haléřích: počáteční stav + příjmy − výdaje. */
function account_book_balance(int $acc, string $date): int {
    $st = db()->prepare('SELECT COALESCE(SUM(income), 0) i, COALESCE(SUM(expense), 0) x FROM entries WHERE account_id = ? AND entry_date <= ?');
    $st->execute([$acc, $date]); $s = $st->fetch();
    return opening($acc) + cents($s['i']) - cents($s['x']);
}
/** Přehled o majetku a závazcích k datu (příloha č. 2 vyhlášky 325/2015 Sb.). Částky v haléřích, u řádků i rozpis položek.
 *  Vrací ['A' => [řádek => ['label', 'amount', 'items' => [['name','amount'], …]]], 'B' => […]]. */
function property_overview(string $date): array {
    $pdo = db();
    $A = ['01' => 'Dlouhodobý nehmotný majetek', '02' => 'Dlouhodobý hmotný majetek', '03' => 'Finanční majetek',
          '04' => 'Hotovost a ceniny', '05' => 'Bankovní účty', '06' => 'Zásoby', '07' => 'Pohledávky',
          '08' => 'Úvěry a zápůjčky poskytnuté', '09' => 'Ostatní majetek', '10' => 'Majetek celkem'];
    $B = ['01' => 'Závazky', '02' => 'Úvěry a zápůjčky přijaté', '03' => 'Závazky celkem', '99' => 'Rozdíl majetku a závazků'];
    $A = array_map(fn($l) => ['label' => $l, 'amount' => 0, 'items' => []], $A);
    $B = array_map(fn($l) => ['label' => $l, 'amount' => 0, 'items' => []], $B);

    // majetek z evidence: k datu pořízený a ještě nevyřazený
    $as = $pdo->prepare('SELECT * FROM assets WHERE acquired <= ? AND (disposed IS NULL OR disposed > ?) ORDER BY acquired, id');
    $as->execute([$date, $date]);
    foreach ($as->fetchAll() as $r) {
        $row = ASSET_KINDS[$r['kind']][1] ?? '09';
        $A[$row]['items'][] = ['name' => $r['name'], 'amount' => cents($r['value'])];
    }
    // účty: pokladna → 04 (hotovost), ostatní → 05 (banka)
    foreach (accounts() as $a) {
        $bal = account_book_balance((int)$a['id'], $date);
        $A[acc_is_cash((int)$a['id']) ? '04' : '05']['items'][] = ['name' => $a['name'], 'amount' => $bal];
    }
    // pohledávky a závazky z knihy (faktury i ruční položky), zbývající částka k datu
    $book = claims_book($date);
    foreach ($book['pohledavky'] as $r) {
        $rem = max(0, $r['remaining']); if ($rem <= 0) continue;
        $row = ($r['source'] === 'claim' && $r['kind'] === 'pujcka_poskytnuta') ? '08' : '07';
        $A[$row]['items'][] = ['name' => trim($r['number'] . ' ' . $r['counterparty']), 'amount' => $rem];
    }
    foreach ($book['zavazky'] as $r) {
        $rem = max(0, $r['remaining']); if ($rem <= 0) continue;
        $row = ($r['kind'] === 'pujcka_prijata') ? '02' : '01';
        $B[$row]['items'][] = ['name' => trim($r['number'] . ' ' . $r['counterparty']), 'amount' => $rem];
    }
    // součty z přesných částek
    foreach (['01', '02', '03', '04', '05', '06', '07', '08', '09'] as $k) $A[$k]['amount'] = array_sum(array_column($A[$k]['items'], 'amount'));
    $A['10']['amount'] = array_sum(array_map(fn($k) => $A[$k]['amount'], ['01', '02', '03', '04', '05', '06', '07', '08', '09']));
    $B['01']['amount'] = array_sum(array_column($B['01']['items'], 'amount'));
    $B['02']['amount'] = array_sum(array_column($B['02']['items'], 'amount'));
    $B['03']['amount'] = $B['01']['amount'] + $B['02']['amount'];
    $B['99']['amount'] = $A['10']['amount'] - $B['03']['amount'];
    return ['A' => $A, 'B' => $B];
}
