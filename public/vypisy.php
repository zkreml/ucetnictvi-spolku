<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $err = ''; $ok = '';

// stažení / zobrazení výpisu
if (isset($_GET['get'])) {
    $s = $pdo->prepare('SELECT * FROM statements WHERE id = ?'); $s->execute([(int)$_GET['get']]); $t = $s->fetch();
    $path = $t ? STORAGE . '/' . basename($t['stored_name']) : '';
    if (!$t || !is_file($path)) { http_response_code(404); exit('Nenalezeno.'); }
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename*=UTF-8\'\'' . rawurlencode($t['filename']));
    readfile($path); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!empty($_POST['del'])) {
        $s = $pdo->prepare('SELECT stored_name FROM statements WHERE id = ?'); $s->execute([(int)$_POST['del']]);
        if ($t = $s->fetch()) { @unlink(STORAGE . '/' . basename($t['stored_name'])); $pdo->prepare('DELETE FROM statements WHERE id = ?')->execute([(int)$_POST['del']]); }
        header('Location: vypisy.php?ok=del'); exit;
    }
    $acc = (int)($_POST['account_id'] ?? 0); $per = (string)($_POST['period'] ?? '');
    $up = $_FILES['file'] ?? null;
    $accOk = false; foreach (accounts() as $a) if ((int)$a['id'] === $acc) $accOk = true;
    if (!$accOk || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $per)) $err = 'Vyber účet a měsíc.';
    elseif (!$up || $up['error'] !== UPLOAD_ERR_OK) $err = 'Soubor se nenahrál.';
    elseif (strtolower(pathinfo($up['name'], PATHINFO_EXTENSION)) !== 'pdf' || $up['size'] > 10 * 1024 * 1024 || file_get_contents($up['tmp_name'], false, null, 0, 4) !== '%PDF') $err = 'Nahraj PDF do 10 MB.';
    else {
        $stored = bin2hex(random_bytes(16)) . '.pdf';
        if (!is_dir(STORAGE)) mkdir(STORAGE, 0750, true);
        if (!move_uploaded_file($up['tmp_name'], STORAGE . '/' . $stored)) $err = 'Uložení selhalo (práva na storage).';
        else {
            // jeden výpis na účet a měsíc: nový nahradí starý
            $o = $pdo->prepare('SELECT id, stored_name FROM statements WHERE account_id = ? AND period = ?'); $o->execute([$acc, $per]);
            foreach ($o->fetchAll() as $old) { @unlink(STORAGE . '/' . basename($old['stored_name'])); $pdo->prepare('DELETE FROM statements WHERE id = ?')->execute([$old['id']]); }
            $pdo->prepare('INSERT INTO statements (account_id, period, filename, stored_name, uploaded_at) VALUES (?,?,?,?,?)')->execute([$acc, $per, basename($up['name']), $stored, date('Y-m-d H:i:s')]);
            header('Location: vypisy.php?ok=1'); exit;
        }
    }
}

$accs = accounts();
$have = [];
foreach ($pdo->query('SELECT * FROM statements') as $r) $have[$r['period']][(int)$r['account_id']] = $r;
// měsíce od prvního záznamu v deníku po minulý měsíc
$first = (string)$pdo->query('SELECT MIN(entry_date) FROM entries')->fetchColumn();
$m = new DateTime(substr($first ?: date('Y-m-d'), 0, 7) . '-01'); $end = new DateTime('first day of this month midnight');
$months = []; for ($d = clone $m; $d < $end; $d->modify('+1 month')) $months[] = $d->format('Y-m');
foreach (array_keys($have) as $p) if (!in_array($p, $months, true)) $months[] = $p;
sort($months); $months = array_reverse($months);

head('Bankovní výpisy');
if (isset($_GET['ok'])) echo '<div class="msg">' . ($_GET['ok'] === 'del' ? 'Smazáno.' : 'Výpis uložen.') . '</div>';
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
?>
<p class="mu">Měsíční PDF výpisy z Internet Banky. Přibalí se do „Podklady (ZIP)“ za příslušný rok (složka <code>vypisy/</code>). Nový výpis za stejný účet a měsíc nahradí starý.</p>
<form method="post" enctype="multipart/form-data" class="row"><?= csrf_field() ?>
<div><label>Účet</label><select name="account_id"><?php foreach ($accs as $a) echo '<option value="' . $a['id'] . '">' . h($a['name']) . ' – ' . h($a['number']) . '</option>'; ?></select></div>
<div><label>Měsíc</label><input type="month" name="period" value="<?= h(date('Y-m', strtotime('first day of last month'))) ?>"></div>
<div><label>PDF výpis</label><input type="file" name="file" accept="application/pdf"></div>
<div><button>Nahrát</button></div></form>
<table><tr><th>Měsíc</th><?php foreach ($accs as $a) echo '<th>' . h($a['name']) . '</th>'; ?></tr>
<?php foreach ($months as $p): ?><tr><td><?= h($p) ?></td>
<?php foreach ($accs as $a): $r = $have[$p][(int)$a['id']] ?? null; ?><td><?php if ($r): ?>
<a href="vypisy.php?get=<?= (int)$r['id'] ?>" target="_blank">✓ <?= h($r['filename']) ?></a>
<form method="post" style="display:inline" onsubmit="return confirm('Smazat výpis?')"><?= csrf_field() ?><button class="lnk" name="del" value="<?= (int)$r['id'] ?>">smazat</button></form>
<?php else: ?><span class="mu">chybí</span><?php endif; ?></td><?php endforeach; ?></tr><?php endforeach; ?></table>
<?php
foot();
