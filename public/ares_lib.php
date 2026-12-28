<?php
// Načítání údajů z ARES (veřejný registr Ministerstva financí, bez klíče). Posílá se jen hledané IČO nebo název.
require_once __DIR__ . '/lib.php';

const ARES_BASE = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest';
const ARES_COURTS = [   // číselník SoudVr
    'MSPH' => 'Městského soudu v Praze', 'KSBR' => 'Krajského soudu v Brně', 'KSCB' => 'Krajského soudu v Českých Budějovicích', 'KSHK' => 'Krajského soudu v Hradci Králové',
    'KSOS' => 'Krajského soudu v Ostravě', 'KSPL' => 'Krajského soudu v Plzni', 'KSUL' => 'Krajského soudu v Ústí nad Labem',
];

/** Kontrolní číslice IČO (modulo 11). */
function ico_valid(string $ico): bool {
    if (!preg_match('/^\d{8}$/', $ico)) return false;
    $s = 0; for ($i = 0; $i < 7; $i++) $s += (int)$ico[$i] * (8 - $i);
    return (11 - $s % 11) % 10 === (int)$ico[7];
}

/** Volání ARES. Vrací pole, nebo null, když subjekt neexistuje. */
function ares_call(string $path, ?array $post = null): ?array {
    if (!empty($GLOBALS['ares_http_mock'])) [$code, $body] = ($GLOBALS['ares_http_mock'])($path, $post);
    else {
        $ch = curl_init(ARES_BASE . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json']]);
        if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post, JSON_UNESCAPED_UNICODE));
        $body = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    }
    $j = json_decode((string)$body, true);
    if ($code === 404) return null;
    if (($j['subKod'] ?? '') === 'VYSTUP_PRILIS_MNOHO_VYSLEDKU') throw new RuntimeException('Tomu odpovídá příliš mnoho subjektů, napiš přesnější název nebo IČO.');
    if ($code !== 200 || !is_array($j)) throw new RuntimeException('ARES teď neodpovídá, vyplň údaje ručně nebo to zkus později.');
    return $j;
}

/** Základní údaje subjektu ve tvaru pro formuláře. */
function ares_map(array $s): array {
    $addr = (string)($s['sidlo']['textovaAdresa'] ?? '');
    return ['ico' => (string)($s['ico'] ?? ''), 'name' => (string)($s['obchodniJmeno'] ?? ''), 'dic' => (string)($s['dic'] ?? ''),
        'addr' => preg_replace('/(^|, )(\d{3})(\d{2}) (?=\D)/u', '$1$2 $3 ', $addr), 'ended' => !empty($s['datumZaniku'])];
}

/** Spisová značka a podepisující osoba z veřejného rejstříku (jen platné záznamy). */
function ares_vr(string $ico): array {
    $o = ['court' => '', 'signer' => '', 'signer_role' => ''];
    $z = ares_call('/ekonomicke-subjekty-vr/' . $ico)['zaznamy'] ?? [];
    $z = array_values(array_filter($z, fn($x) => !empty($x['primarniZaznam'])))[0] ?? $z[0] ?? null;
    if (!$z) return $o;
    $now = fn($l) => array_values(array_filter($l ?? [], fn($x) => empty($x['datumVymazu'])));
    $sp = $now($z['spisovaZnacka'] ?? [])[0] ?? null;
    if ($sp && isset(ARES_COURTS[$sp['soud'] ?? ''])) $o['court'] = $sp['oddil'] . ' ' . $sp['vlozka'] . ' vedená u ' . ARES_COURTS[$sp['soud']];
    $m = []; foreach ($now($z['statutarniOrgany'] ?? []) as $org) $m = [...$m, ...$now($org['clenoveOrganu'] ?? [])];
    if (count($m) === 1 && !empty($m[0]['fyzickaOsoba']['prijmeni'])) {   // víc členů = nevíme, kdo podepisuje, nechat na uživateli
        $p = $m[0]['fyzickaOsoba']; $o['signer'] = mb_convert_case(trim(($p['jmeno'] ?? '') . ' ' . $p['prijmeni']), MB_CASE_TITLE);
        $o['signer_role'] = mb_strtolower((string)($m[0]['clenstvi']['funkce']['nazev'] ?? ''));
    }
    return $o;
}

/** Hledání podle IČO nebo názvu. $full přidá údaje z veřejného rejstříku (pro vlastní spolek). */
function ares_search(string $q, bool $full = false): array {
    $q = trim($q); $num = preg_replace('/\s+/', '', $q);
    if (preg_match('/^\d{1,8}$/', $num)) {
        $ico = str_pad($num, 8, '0', STR_PAD_LEFT);
        if (!ico_valid($ico)) throw new RuntimeException('Tohle IČO není platné, zkontroluj číslice.');
        $s = ares_call('/ekonomicke-subjekty/' . $ico);
        if (!$s) return [];
        $r = ares_map($s);
        if ($full) try { $r += ares_vr($ico); } catch (RuntimeException $e) { }   // bez rejstříku se doplní aspoň základ
        return [$r];
    }
    if (mb_strlen($q) < 3) throw new RuntimeException('Napiš IČO nebo aspoň 3 písmena z názvu.');
    $l = ares_call('/ekonomicke-subjekty/vyhledat', ['obchodniJmeno' => $q, 'start' => 0, 'pocet' => 10])['ekonomickeSubjekty'] ?? [];
    return array_map('ares_map', $l);
}

/** Políčko „Najít v ARES“ do formuláře. $map: údaj z ARES => název pole ve formuláři. */
function ares_box(array $map, bool $full = false, string $label = 'Najít v ARES podle IČO nebo názvu'): string {
    return '<div class="ares" data-map="' . h(json_encode($map)) . '" data-full="' . ($full ? 1 : 0) . '"><label>' . h($label) . '</label>'
        . '<div class="row"><input type="search" style="flex:1;min-width:200px" placeholder="např. 12345678 nebo název" autocomplete="off"><button type="button">Najít</button></div><div class="ares-out mu" role="status"></div></div>'
        . '<script src="ares.js" defer></script>';
}
