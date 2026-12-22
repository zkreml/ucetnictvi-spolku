<?php
// Potvrzení o přijetí daru (dompdf)
require_once __DIR__ . '/lib.php';
function donation_pdf(int $id): string {
    if (!pdf_available()) throw new RuntimeException('PDF knihovna není nainstalovaná.');
    $s = db()->prepare('SELECT * FROM donations WHERE id = ?'); $s->execute([$id]); $d = $s->fetch() ?: throw new RuntimeException('Potvrzení neexistuje.');
    $f = fn($x) => date('j. n. Y', strtotime($x)); $nb = fn($x) => str_replace(' ', "\u{00A0}", $x);
    $kv = fn(array $r) => implode('', array_map(fn($x) => '<tr><td class="k">' . h($x[0]) . '</td><td class="v">' . h($x[1]) . '</td></tr>', $r));
    $don = h($d['donor_name']) . ($d['donor_addr'] !== '' ? '<br>' . h($d['donor_addr']) : '') . ($d['donor_ico'] !== '' ? '<br>IČO: ' . h($d['donor_ico']) : '');
    $its = json_decode((string)($d['items'] ?? ''), true) ?: [];
    $list = ''; if (count($its) > 0) { $list = '<div class="lab">Přijaté dary</div><table>'; foreach ($its as $it) $list .= '<tr><td class="k">' . $f($it['date']) . '</td><td class="v">' . $nb(czk(cents($it['amount']))) . '&nbsp;Kč</td></tr>'; $list .= '</table>'; }
    $img = function (string $n) { $f = STORAGE . '/' . $n; return is_file($f) ? 'data:image/png;base64,' . base64_encode(file_get_contents($f)) : ''; };
    $pr = $img('podpis-razitko.png'); $podpis = $pr ? '' : $img('podpis.png'); $razitko = $pr ? '' : $img('razitko.png'); $logo = logo_uri();
    $yr = substr($d['received_date'], 0, 4); $multi = count($its) > 1;
    $row = fn($k, $v) => '<tr><td class="k">' . $k . '</td><td class="v">' . $v . '</td></tr>';
    $don = $row('Jméno / název', h($d['donor_name'])) . $row('Adresa / sídlo', h($d['donor_addr'])) . ($d['donor_ico'] !== '' ? $row('IČO', h($d['donor_ico'])) : '');
    $when = $multi ? $f($its[0]['date']) . ' – ' . $f($d['received_date']) : $f($d['received_date']);
    $html = '<!doctype html><html><head><meta charset="utf-8"><style>@page{margin:18mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#1a1d24;line-height:1.5}
h1{font-size:15pt;text-align:center;letter-spacing:1px;margin:18px 0 4px}.sub{text-align:center;color:#5c6578;margin-bottom:14px}.hd{text-align:center;border-bottom:2.5px solid #2456c5;padding-bottom:8px}
.lab{font-size:8pt;letter-spacing:1.2px;text-transform:uppercase;color:#5c6578;font-weight:bold;margin:16px 0 2px}
table{border-collapse:collapse;width:100%}td{padding:4px 0;border-bottom:1px solid #ddd}.k{color:#5c6578;width:38%}.v{font-weight:bold}</style></head><body>
<div class="hd">' . ($logo ? '<img src="' . $logo . '" style="height:60px"><br>' : '') . '<b style="font-size:13pt">' . h(setting('org')) . '</b><br>Sídlo: ' . h(setting('address')) . ', IČO: ' . h(setting('ico')) . '<br>' . h(setting('court')) . '</div>
<h1>POTVRZENÍ O DARU V ROCE ' . h($yr) . ($d['cancelled'] ? ' – STORNO' : '') . '</h1><div class="sub">č. ' . h($d['number']) . '</div>
<div class="lab">Dárce</div><table>' . $don . '</table>
<div class="lab">Účel podpory – daru</div><p style="margin:2px 0"><b>' . h($d['purpose']) . '</b></p>
<div class="lab">Údaje o daru</div><table>' . $row($multi ? 'Výše darů celkem' : 'Výše daru', $nb(czk(cents($d['amount']))) . '&nbsp;Kč') . $row($multi ? 'Období přijetí' : 'Datum přijetí daru', $when) . $row('Platební metoda', 'Převodem na účet ' . h(setting('bank_account'))) . '</table>' . $list . '
<p style="margin-top:16px">' . h(setting('org')) . ' potvrzuje výše uvedené darování. Dar byl přijat <b>bezúplatně, bez jakéhokoli protiplnění</b> a bude použit na účely vymezené zákonem č. 586/1992 Sb., o daních z příjmů, § 15 odst. 1, resp. § 20 odst. 8. Toto potvrzení je vystavováno pro možnost uplatnění odpočtu poskytnutého daru od základu daně z příjmů.</p>
<p style="margin-top:18px">' . $f($d['issue_date']) . '</p>' . ($pr ? '<img src="' . $pr . '" style="height:85px;margin-top:6px">' : (($razitko || $podpis) ? '<table style="width:100%;margin-top:6px"><tr><td style="border:0;height:100px;position:relative">' . ($razitko ? '<img src="' . $razitko . '" style="height:70px;position:absolute;left:0;top:20px">' : '') . ($podpis ? '<img src="' . $podpis . '" style="height:66px;position:absolute;left:12px;top:22px">' : '') . '</td></tr></table>' : '')) . '<p style="margin-top:0">Za ' . h(setting('org')) . '' . (setting('signer_name') !== '' ? '<br>' . h(setting('signer_name')) : '') . (setting('signer_role') !== '' ? '<br>' . h(setting('signer_role')) : '') . '</p></body></html>';
    $tmp = STORAGE . '/dompdf'; if (!is_dir($tmp)) @mkdir($tmp, 0750, true);
    $o = new Dompdf\Options(); $o->set('defaultFont', 'DejaVu Sans'); $o->set('isRemoteEnabled', false); $o->set('tempDir', $tmp); $o->set('fontCache', $tmp); $o->set('chroot', __DIR__);
    $pdf = new Dompdf\Dompdf($o); $pdf->loadHtml($html, 'UTF-8'); $pdf->setPaper('A4'); $pdf->render(); return $pdf->output();
}
if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'dar_pdf.php') {
    require_login();
    try { $data = donation_pdf((int)($_GET['id'] ?? 0)); } catch (Throwable $e) { http_response_code(500); exit(h($e->getMessage())); }
    $n = db()->prepare('SELECT number FROM donations WHERE id = ?'); $n->execute([(int)$_GET['id']]);
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="potvrzeni-daru-' . preg_replace('/[^0-9A-Za-z-]/', '-', (string)$n->fetchColumn()) . '.pdf"'); echo $data;
}
