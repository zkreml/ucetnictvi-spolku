<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $pdo->exec('DELETE FROM pricelist'); $st = $pdo->prepare('INSERT INTO pricelist (name, price, unit, sort) VALUES (?,?,?,?)'); $n = 0;
    foreach (($_POST['name'] ?? []) as $i => $nm) {
        if (trim($nm) === '' || !empty($_POST['del'][$i])) continue;
        $st->execute([trim($nm), cents($_POST['price'][$i] ?? 0) / 100, trim($_POST['unit'][$i] ?? '') ?: 'měsíc', ++$n]);
    }
    header('Location: pricelist.php?ok=1'); exit;
}
head('Ceník'); sub_nav();
if (isset($_GET['ok'])) echo '<div class="msg">Uloženo.</div>';
$rows = $pdo->query('SELECT * FROM pricelist ORDER BY sort, id')->fetchAll(); $rows[] = ['name' => '', 'price' => '', 'unit' => 'měsíc'];
?>
<form method="post"><?= csrf_field() ?>
<table id="pl"><tr><th>Položka</th><th>Cena (Kč)</th><th>Jednotka</th><th>Smazat</th></tr>
<?php foreach ($rows as $i => $r) echo '<tr><td><input name="name[]" value="' . h($r['name']) . '" style="width:100%"></td><td><input name="price[]" size="8" value="' . ($r['price'] !== '' ? h(number_format((float)$r['price'], 2, ',', '')) : '') . '"></td><td><input name="unit[]" size="8" value="' . h($r['unit']) . '"></td><td><input type="checkbox" name="del[' . $i . ']" value="1"></td></tr>'; ?></table>
<p><a href="#" onclick="var t=document.getElementById('pl'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll('input[type=text],input:not([type])').forEach(i=>i.value=i.name=='unit[]'?'měsíc':'');r.querySelector('input[type=checkbox]').name='del['+(t.rows.length-1)+']';t.appendChild(r);return false">+ řádek</a></p>
<p><button>Uložit ceník</button></p></form>
<p class="mu">Ceník se nabízí při vystavování faktury a v pravidelných fakturách. Staré faktury se změnou ceníku nemění.</p>
<?php foot();
