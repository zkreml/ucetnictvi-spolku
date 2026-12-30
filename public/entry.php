<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0); $err = '';
// návrat na filtrovaný seznam (jen query string, ne celé URL)
$bq = (string)($_POST['back'] ?? $_GET['back'] ?? '');
$back = 'index.php' . ($bq !== '' ? '?' . $bq : '');
$claim_id = (int)($_POST['claim'] ?? $_GET['claim'] ?? 0);   // „Zapsat úhradu do deníku" z knihy pohledávek a závazků
const ALLOWED = ['pdf', 'png', 'jpg', 'jpeg', 'txt', 'csv', 'xlsx', 'docx', 'odt', 'ods'];
$e = ['entry_date' => date('Y-m-d'), 'doc' => '', 'descr' => '', 'account_id' => (accounts()[0]['id'] ?? 0), 'income' => 0, 'expense' => 0, 'activity' => 'hlavni', 'kind' => 'dar', 'taxable' => 0, 'vedl_pct' => 0, 'reviewed' => 1, 'note' => ''];
if ($id) { $s = $pdo->prepare('SELECT * FROM entries WHERE id = ?'); $s->execute([$id]); $e = $s->fetch() ?: exit('Záznam neexistuje.'); }
// předvyplnění úhrady z položky knihy (jen nový záznam, při prvním otevření); datum/účet/druh potvrdí uživatel
if (!$id && $claim_id && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $cs = $pdo->prepare('SELECT * FROM claims WHERE id = ?'); $cs->execute([$claim_id]); $cl = $cs->fetch();
    if ($cl && !$cl['cancelled']) {
        $dir = (CLAIM_KINDS[$cl['kind']][1] ?? 'V') === 'V' ? 'out' : 'in';
        $rem = cents($cl['amount']) - claim_paid($claim_id, '9999-12-31');
        if ($rem > 0) {
            $e['descr'] = 'Úhrada ' . $cl['number'] . ' – ' . $cl['counterparty_name'];
            $e[$dir === 'out' ? 'expense' : 'income'] = $rem / 100;
            $e['kind'] = CLAIM_ENTRY_KIND[$cl['kind']] ?? $e['kind'];
            if (trim((string)$cl['vs']) !== '') $e['note'] = 'VS ' . $cl['vs'];
        }
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($id && is_locked((string)$e['entry_date'])) || is_locked((string)($_POST['entry_date'] ?? ''))) $err = 'Období je uzavřeno do ' . date('j. n. Y', strtotime(lock_until())) . '. Odemkni ho v Uzávěrce.';
    if (!$err && isset($_POST['delete']) && $id) {
        foreach ($pdo->query("SELECT stored_name FROM attachments WHERE entry_id = $id") as $t) @unlink(STORAGE . '/' . basename($t['stored_name']));
        $pdo->prepare('DELETE FROM attachments WHERE entry_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM claim_payments WHERE entry_id = ?')->execute([$id]);
        $pdo->prepare('UPDATE assets SET entry_id = NULL WHERE entry_id = ?')->execute([$id]);   // majetek zůstane, jen se odpojí od smazaného řádku
        $pdo->prepare('DELETE FROM entries WHERE id = ?')->execute([$id]);
        header('Location: ' . $back); exit;
    }
    if (!$err && isset($_POST['rmatt'])) {
        $s = $pdo->prepare('SELECT stored_name FROM attachments WHERE id = ? AND entry_id = ?'); $s->execute([(int)$_POST['rmatt'], $id]);
        if ($t = $s->fetch()) { @unlink(STORAGE . '/' . basename($t['stored_name'])); $pdo->prepare('DELETE FROM attachments WHERE id = ?')->execute([(int)$_POST['rmatt']]); }
        header("Location: entry.php?id=$id&back=" . urlencode($bq)); exit;
    }
    $kind = $_POST['kind'] ?? ''; $type = KINDS[$kind][1] ?? null;
    $amt = cents($_POST['amount'] ?? '0');
    $date = $_POST['entry_date'] ?? '';
    $dir = $_POST['dir'] ?? 'in'; $inc = $dir === 'in' ? $amt : 0; $exp = $dir === 'out' ? $amt : 0;
    if (!$type || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || trim($_POST['descr'] ?? '') === '' || $amt <= 0) $err = 'Vyplň datum, popis, druh a kladnou částku.';
    elseif ($type === 'P' && $dir !== 'in') $err = 'Druh příjmu nejde zapsat jako výdaj.';
    elseif ($type === 'V' && $dir !== 'out') $err = 'Druh výdaje nejde zapsat jako příjem.';
    if (!$err) {
        $isNew = !$id;
        $v = [$date, trim($_POST['doc']), trim($_POST['descr']), (int)$_POST['account_id'], $inc / 100, $exp / 100, ($_POST['activity'] ?? '') === 'vedlejsi' ? 'vedlejsi' : 'hlavni',
              $kind, empty($_POST['taxable']) ? 0 : 1, max(0, min(100, (float)str_replace(',', '.', $_POST['vedl_pct'] ?? '0'))), empty($_POST['reviewed']) ? 0 : 1, trim($_POST['note'])];
        if ($id) $pdo->prepare('UPDATE entries SET entry_date=?, doc=?, descr=?, account_id=?, income=?, expense=?, activity=?, kind=?, taxable=?, vedl_pct=?, reviewed=?, note=? WHERE id=?')->execute([...$v, $id]);
        else { $pdo->prepare('INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, vedl_pct, reviewed, note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute($v); $id = (int)$pdo->lastInsertId(); }
        if (!empty($_FILES['file']['name'][0])) foreach ($_FILES['file']['name'] as $i => $nm) {
            if ($_FILES['file']['error'][$i] !== UPLOAD_ERR_OK) continue;
            $ext = strtolower(pathinfo($nm, PATHINFO_EXTENSION));
            if (!in_array($ext, ALLOWED, true) || $_FILES['file']['size'][$i] > 10 * 1024 * 1024) continue;
            $stored = bin2hex(random_bytes(16)) . '.' . $ext;
            if (!is_dir(STORAGE)) mkdir(STORAGE, 0750, true);
            if (move_uploaded_file($_FILES['file']['tmp_name'][$i], STORAGE . '/' . $stored))
                $pdo->prepare('INSERT INTO attachments (entry_id, filename, stored_name) VALUES (?,?,?)')->execute([$id, basename($nm), $stored]);
        }
        // spárování úhrady s položkou knihy: stejné kontroly jako ruční párování (existuje, správný směr, není obsazený)
        if ($isNew && $claim_id) {
            $cs = $pdo->prepare('SELECT kind, cancelled FROM claims WHERE id = ?'); $cs->execute([$claim_id]); $cl = $cs->fetch();
            $le = 'ok';
            if (!$cl) $le = 'gone';
            elseif ($cl['cancelled']) $le = 'cancelled';
            else {
                [$col, $oth] = claim_cols($cl['kind']);
                $val = $col === 'income' ? $inc : $exp; $valOth = $oth === 'income' ? $inc : $exp;
                if ($val <= 0 || $valOth !== 0) $le = 'dir';
                else { try { $pdo->prepare('INSERT INTO claim_payments (claim_id, entry_id) VALUES (?, ?)')->execute([$claim_id, $id]); } catch (PDOException $ex) { $le = 'dup'; } }
            }
            // smazaná položka už v claim.php neexistuje (ten by skončil na "Položka neexistuje"), hlášku proto ukáže claims.php
            header('Location: ' . ($le === 'gone' ? 'claims.php?link_err=gone' : 'claim.php?id=' . $claim_id . '&link_err=' . $le)); exit;
        }
        header('Location: ' . $back); exit;
    }
    $e = array_merge($e, $_POST);
}
$amount = cents($e['income']) ?: cents($e['expense']);
$dir = cents($e['expense']) ? 'out' : 'in';
if (isset($_POST['amount'])) { $amount = cents($_POST['amount']); $dir = $_POST['dir'] ?? 'in'; }
head($id ? 'Upravit záznam' : 'Nový záznam');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if (!$id && $claim_id) echo '<div class="msg">Úhrada položky knihy pohledávek a závazků. Zkontroluj datum, účet a druh – po uložení se záznam spáruje s položkou.</div>';
?>
<form method="post" enctype="multipart/form-data" style="max-width:720px"><?= csrf_field() ?><input type="hidden" name="back" value="<?= h($bq) ?>"><input type="hidden" name="claim" value="<?= (int)$claim_id ?>">
<div class="row"><div><label>Datum</label><input type="date" name="entry_date" value="<?= h($e['entry_date']) ?>" required></div>
<div><label>Účet</label><select name="account_id"><?php foreach (accounts() as $x) echo '<option value="' . $x['id'] . '"' . ($e['account_id'] == $x['id'] ? ' selected' : '') . '>' . h($x['name']) . '</option>'; ?></select></div>
<div><label>Směr</label><select name="dir"><option value="in" <?= $dir === 'in' ? 'selected' : '' ?>>Příjem</option><option value="out" <?= $dir === 'out' ? 'selected' : '' ?>>Výdaj</option></select></div>
<div><label>Částka (Kč)</label><input name="amount" value="<?= $amount ? number_format($amount / 100, 2, ',', '') : '' ?>" required></div></div>
<label>Doklad (číslo faktury, výpis…)</label><input name="doc" value="<?= h($e['doc']) ?>" style="width:100%">
<label>Popis (kdo a za co)</label><input name="descr" value="<?= h($e['descr']) ?>" style="width:100%" required>
<div class="row"><div><label>Druh</label><select name="kind" id="kind"><?php foreach (KINDS as $k => $t) echo '<option value="' . $k . '" data-act="' . $t[2] . '" data-tax="' . $t[3] . '"' . ($e['kind'] === $k ? ' selected' : '') . '>' . h($t[1] . ' – ' . $t[0]) . '</option>'; ?></select></div>
<div><label>Činnost</label><select name="activity" id="act"><?php foreach (ACTIVITY as $k => $t) echo '<option value="' . $k . '"' . ($e['activity'] === $k ? ' selected' : '') . '>' . h($t) . '</option>'; ?></select></div>
<div><label>Podíl na vedlejší činnost (%) – u společných výdajů</label><input name="vedl_pct" value="<?= h((float)$e['vedl_pct']) ?>" size="5"></div></div>
<label><input type="checkbox" name="taxable" id="tax" value="1" <?= $e['taxable'] ? 'checked' : '' ?>> Daňový (příjem podléhá dani / výdaj ji snižuje – vedlejší činnost)</label>
<label><input type="checkbox" name="reviewed" value="1" <?= $e['reviewed'] ? 'checked' : '' ?>> Ověřeno</label>
<label>Poznámka</label><input name="note" value="<?= h($e['note']) ?>" style="width:100%">
<label>Přílohy (PDF faktura, výpis… max 10 MB)</label><input type="file" name="file[]" multiple>
<?php if ($id) { $s = $pdo->prepare('SELECT * FROM attachments WHERE entry_id = ?'); $s->execute([$id]); foreach ($s as $t) echo '<p>📎 <a href="file.php?id=' . $t['id'] . '">' . h($t['filename']) . '</a> <button name="rmatt" value="' . $t['id'] . '" formnovalidate onclick="return confirm(\'Smazat přílohu?\')">smazat</button></p>'; } ?>
<p><button>Uložit</button> <a class="btn" style="background:var(--mu)" href="<?= h($back) ?>">Zpět</a>
<?php if ($id): ?> <button name="delete" value="1" formnovalidate style="background:#b3261e" onclick="return confirm('Smazat záznam?')">Smazat</button><?php endif; ?></p></form>
<script>
const k=document.getElementById('kind');k.addEventListener('change',()=>{const o=k.selectedOptions[0];document.getElementById('act').value=o.dataset.act;document.getElementById('tax').checked=o.dataset.tax==='1'});
</script>
<?php foot();
