<?php
// Přehled o majetku a závazcích k 31. 12. zvoleného roku (příloha č. 2 vyhlášky 325/2015 Sb.).
require __DIR__ . '/lib.php'; require_login();
$year = (int)($_GET['year'] ?? date('Y')); if ($year < 2000 || $year > 2100) $year = (int)date('Y');
$py = $year - 1;
$cur = "$year-12-31"; $prev = "$py-12-31";
$ovC = property_overview($cur); $ovP = property_overview($prev);
$tis = fn(int $c) => number_format((float)round($c / 100000), 0, ',', ' ');   // haléře → tisíce Kč, zaokrouhleno

head('Roční přehled o majetku a závazcích');
?>
<form method="get" class="noprint row">
<div><label>Rok (stav k 31. 12.)</label><input type="number" name="year" min="2000" max="2100" value="<?= $year ?>"></div>
<div><button>Zobrazit</button></div>
<div><a class="btn" href="#" onclick="print();return false">Tisk</a></div>
<div><a class="btn" href="export_zip.php?year=<?= $year ?>">Stáhnout podklady (ZIP)</a></div>
<div><a class="btn" style="background:var(--mu)" href="majetek.php">Evidence majetku</a></div>
</form>
<p class="mu">A = co spolek má (majetek), B = co dluží (závazky), B.99 = co by zbylo, kdyby se dnes zaplatily všechny dluhy. Stav k 31. 12. <?= $year ?> (běžné období) a k 31. 12. <?= $py ?> (minulé období). Částky v tabulce jsou v <b>tisících Kč</b>, součty se počítají z přesných částek. Rozklikni řádek, ať vidíš, z čeho se skládá. Přesné hodnoty v Kč jsou pod tabulkou.</p>
<div class="msg">Ocenění majetku a případné odpisy má potvrdit účetní. Aplikace sčítá, co jsi zapsal, nic sama nepřeceňuje ani neodepisuje.</div>
<style>
tr.det{display:none}tr.det.open{display:table-row}tr.exp{cursor:pointer}tr.exp td:nth-child(2)::after{content:" ▸";color:var(--mu)}tr.exp.open td:nth-child(2)::after{content:" ▾"}
td.sub{padding-left:28px}.secth td{font-weight:700;background:var(--hd)}
@media print{tr.det{display:table-row!important}tr.exp td:nth-child(2)::after{content:""}}
</style>
<table><tr><th>Řádek</th><th>Položka</th><th class="n">Běžné (tis. Kč)</th><th class="n">Minulé (tis. Kč)</th></tr>
<?php
// vykreslí řádek s rozpisem položek (rozpis = běžné období)
$render = function (string $sec, string $code, array $rc, array $rp, bool $total) use ($tis) {
    $cls = $total ? 'tot' : 'exp';
    echo '<tr class="' . $cls . '"' . ($total ? '' : ' onclick="t(this)"') . '><td>' . h($sec . '. ' . $code) . '</td><td>' . h($rc['label'])
        . '</td><td class="n">' . $tis($rc['amount']) . '</td><td class="n">' . $tis($rp['amount']) . '</td></tr>';
    if ($total) return;
    echo '<tr class="det"><td></td><td class="sub" colspan="3">';
    if ($rc['items']) { echo '<ul style="margin:4px 0;padding-left:16px">'; foreach ($rc['items'] as $it) echo '<li>' . h($it['name']) . ' — ' . czk($it['amount']) . ' Kč</li>'; echo '</ul>'; }
    else echo '<span class="mu">žádné položky</span>';
    echo '</td></tr>';
};
echo '<tr class="secth"><td colspan="4">A. Majetek</td></tr>';
foreach (['01', '02', '03', '04', '05', '06', '07', '08', '09'] as $k) $render('A', $k, $ovC['A'][$k], $ovP['A'][$k], false);
$render('A', '10', $ovC['A']['10'], $ovP['A']['10'], true);
echo '<tr class="secth"><td colspan="4">B. Závazky</td></tr>';
foreach (['01', '02'] as $k) $render('B', $k, $ovC['B'][$k], $ovP['B'][$k], false);
$render('B', '03', $ovC['B']['03'], $ovP['B']['03'], true);
$render('B', '99', $ovC['B']['99'], $ovP['B']['99'], true);
?>
</table>

<h3>Přesné hodnoty (Kč)</h3>
<table><tr><th>Řádek</th><th>Položka</th><th class="n">Běžné období</th><th class="n">Minulé období</th></tr>
<?php
$exact = function (string $sec, string $code, array $rc, array $rp, bool $total) {
    echo '<tr' . ($total ? ' class="tot"' : '') . '><td>' . h($sec . '. ' . $code) . '</td><td>' . h($rc['label'])
        . '</td><td class="n">' . czk($rc['amount']) . '</td><td class="n">' . czk($rp['amount']) . '</td></tr>';
};
echo '<tr class="secth"><td colspan="4">A. Majetek</td></tr>';
foreach (['01', '02', '03', '04', '05', '06', '07', '08', '09', '10'] as $k) $exact('A', $k, $ovC['A'][$k], $ovP['A'][$k], $k === '10');
echo '<tr class="secth"><td colspan="4">B. Závazky</td></tr>';
foreach (['01', '02', '03', '99'] as $k) $exact('B', $k, $ovC['B'][$k], $ovP['B'][$k], $k === '03' || $k === '99');
?>
</table>
<script>function t(r){r.classList.toggle('open');var d=r.nextElementSibling;if(d&&d.classList.contains('det'))d.classList.toggle('open');}</script>
<?php foot();
