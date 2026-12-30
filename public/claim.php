<?php
require __DIR__ . '/lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0); $err = '';
$c = ['number' => '', 'kind' => 'zavazek', 'counterparty_name' => '', 'counterparty_ico' => '', 'supplier_doc' => '', 'vs' => '',
      'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+' . (int)setting('due_days') . ' days')), 'amount' => '', 'note' => '', 'cancelled' => 0];
if ($id) { $s = $pdo->prepare('SELECT * FROM claims WHERE id = ?'); $s->execute([$id]); $c = $s->fetch() ?: exit('Položka neexistuje.'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['del']) && $id) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM claim_payments cp JOIN entries e ON e.id = cp.entry_id WHERE cp.claim_id = ?'); $q->execute([$id]);
        if (!$q->fetchColumn()) { $pdo->prepare('DELETE FROM claims WHERE id = ?')->execute([$id]); header('Location: claims.php'); exit; }
        $err = 'Nejdřív zruš spárování úhrad.';
    }
    elseif (isset($_POST['link']) && $id && !empty($_POST['entry_id'])) {
        [$col, $oth] = claim_cols($c['kind']);
        $es = $pdo->prepare('SELECT * FROM entries WHERE id = ?'); $es->execute([(int)$_POST['entry_id']]); $en = $es->fetch();
        if (!$en) $err = 'Řádek deníku neexistuje.';
        elseif (cents($en[$col]) <= 0 || cents($en[$oth]) !== 0) $err = 'Řádek deníku je v opačném směru, nejde spárovat.';
        else {
            try { $pdo->prepare('INSERT INTO claim_payments (claim_id, entry_id) VALUES (?, ?)')->execute([$id, (int)$_POST['entry_id']]); header('Location: claim.php?id=' . $id); exit; }
            catch (PDOException $e) { $err = 'Tenhle řádek deníku je už spárovaný s jinou položkou.'; }
        }
    }
    elseif (isset($_POST['unlink']) && $id && !empty($_POST['payment_id'])) {
        $pdo->prepare('DELETE FROM claim_payments WHERE id = ? AND claim_id = ?')->execute([(int)$_POST['payment_id'], $id]);
        header('Location: claim.php?id=' . $id); exit;
    }
    else {
        $d = $_POST['issue_date'] ?? ''; $du = $_POST['due_date'] ?? ''; $amt = cents($_POST['amount'] ?? '');
        $num = trim($_POST['number'] ?? ''); $name = trim($_POST['counterparty_name'] ?? '');
        $ico = trim($_POST['counterparty_ico'] ?? ''); $doc = trim($_POST['supplier_doc'] ?? ''); $vs = trim($_POST['vs'] ?? ''); $note = trim($_POST['note'] ?? '');
        if (!isset(CLAIM_KINDS[$_POST['kind'] ?? '']) || $name === '')
            $err = 'Vyplň druh a protistranu.';
        elseif (!valid_date($d) || !valid_date($du))
            $err = 'Neplatné datum vzniku nebo splatnosti.';
        elseif ($amt <= 0)
            $err = 'Částka musí být kladná.';
        elseif (mb_strlen($num) > 20 || mb_strlen($name) > 160 || mb_strlen($ico) > 20 || mb_strlen($doc) > 40 || mb_strlen($vs) > 20 || mb_strlen($note) > 255)
            $err = 'Některé pole je moc dlouhé.';
        else {
            $num = $num ?: ($id ? $c['number'] : next_claim_number($pdo, $d));
            $dupe = $pdo->prepare('SELECT COUNT(*) FROM claims WHERE number = ? AND id <> ?'); $dupe->execute([$num, $id ?: 0]);
            if ($dupe->fetchColumn() > 0) $err = 'Tohle vlastní číslo už existuje.';
            else {
                $v = [$num, $_POST['kind'], $name, $ico, $doc, $vs, $d, $du, $amt / 100, $note, empty($_POST['cancelled']) ? 0 : 1];
                try {
                    if ($id) $pdo->prepare('UPDATE claims SET number=?, kind=?, counterparty_name=?, counterparty_ico=?, supplier_doc=?, vs=?, issue_date=?, due_date=?, amount=?, note=?, cancelled=? WHERE id=?')->execute([...$v, $id]);
                    else { $pdo->prepare('INSERT INTO claims (number, kind, counterparty_name, counterparty_ico, supplier_doc, vs, issue_date, due_date, amount, note, cancelled) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute($v); $id = (int)$pdo->lastInsertId(); }
                    header('Location: claim.php?id=' . $id); exit;
                } catch (PDOException $e) { if ($e->getCode() === '23000') $err = 'Tohle vlastní číslo už existuje.'; else throw $e; }
            }
        }
        $c = array_merge($c, $_POST);
    }
}

head($id ? 'Položka ' . $c['number'] : 'Nová položka knihy');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
$le = $_GET['link_err'] ?? '';
if ($le === 'dir') echo '<div class="msg err">Úhradu jsem do deníku uložil, ale <b>nešla spárovat</b>: řádek je v opačném směru. Sparuj ho ručně níže, nebo oprav směr v záznamu.</div>';
elseif ($le === 'cancelled') echo '<div class="msg err">Úhradu jsem do deníku uložil, ale tahle položka je mezitím <b>stornovaná</b>, takže se nespárovala. Zruš storno, nebo spáruj záznam ručně jinam.</div>';
elseif ($le === 'gone') echo '<div class="msg err">Úhradu jsem do deníku uložil, ale tahle položka mezitím <b>zmizela</b> (byla smazaná), takže se nespárovala.</div>';
elseif ($le === 'dup') echo '<div class="msg err">Úhradu jsem do deníku uložil, ale ten řádek už je <b>spárovaný s jinou položkou</b>.</div>';
elseif ($le === 'ok') echo '<div class="msg">Úhrada je zapsaná v deníku a spárovaná s touto položkou.</div>';
?>
<p class="mu"><b>Závazek</b> = dlužíme my. <b>Pohledávka</b> = někdo dluží nám.</p>
<form method="post" style="max-width:820px"><?= csrf_field() ?>
<div class="row"><div><label>Vlastní číslo (prázdné = automaticky)</label><input name="number" value="<?= h($c['number']) ?>" placeholder="<?= h(next_claim_number($pdo, $c['issue_date'])) ?>"></div>
<div><label>Druh</label><select name="kind"><?php foreach (CLAIM_KINDS as $kk => $t) echo '<option value="' . $kk . '"' . ($c['kind'] === $kk ? ' selected' : '') . '>' . h($t[0]) . '</option>'; ?></select></div></div>
<div class="row"><div><label>Datum vzniku</label><input type="date" name="issue_date" value="<?= h($c['issue_date']) ?>"></div>
<div><label>Splatnost</label><input type="date" name="due_date" value="<?= h($c['due_date']) ?>"></div>
<div><label>Částka (Kč)</label><input name="amount" value="<?= $c['amount'] !== '' ? h(number_format(cents($c['amount']) / 100, 2, ',', '')) : '' ?>" size="12"></div></div>
<label>Protistrana (jméno / firma)</label><input name="counterparty_name" value="<?= h($c['counterparty_name']) ?>" style="width:100%" required>
<div class="row"><div><label>IČO</label><input name="counterparty_ico" value="<?= h($c['counterparty_ico']) ?>"></div>
<div><label>Číslo dokladu dodavatele</label><input name="supplier_doc" value="<?= h($c['supplier_doc']) ?>"></div>
<div><label>Variabilní symbol</label><input name="vs" value="<?= h($c['vs']) ?>"></div></div>
<label>Poznámka</label><input name="note" value="<?= h($c['note']) ?>" style="width:100%">
<label><input type="checkbox" name="cancelled" value="1" <?= $c['cancelled'] ? 'checked' : '' ?>> Stornováno</label>
<p><button>Uložit</button> <a class="btn" style="background:var(--mu)" href="claims.php">Zpět</a>
<?php if ($id) echo ' <button name="del" value="1" style="background:#b33" onclick="return confirm(\'Smazat položku ' . h($c['number']) . '?\')">Smazat</button>'; ?></p></form>

<?php if ($id):
    [$col, $oth] = claim_cols($c['kind']);
    $paid = claim_paid($id, '9999-12-31'); $remaining = cents($c['amount']) - ($c['cancelled'] ? 0 : $paid);
    $pays = $pdo->prepare('SELECT cp.id AS pay_id, e.id AS entry_id, e.entry_date, e.descr, e.income, e.expense FROM claim_payments cp JOIN entries e ON e.id = cp.entry_id WHERE cp.claim_id = ? ORDER BY e.entry_date');
    $pays->execute([$id]); $pays = $pays->fetchAll(); ?>
<h3>Úhrady</h3>
<p>Uhrazeno celkem: <b><?= czk($paid) ?> Kč</b>, zbývá: <b><?= czk(max(0, $remaining)) ?> Kč</b></p>
<?php if ($remaining > 0 && !$c['cancelled']): ?>
<p class="noprint"><a class="btn" href="entry.php?claim=<?= $id ?>">Zapsat úhradu do deníku</a></p>
<p class="mu noprint">Otevře nový záznam deníku předvyplněný zbývající částkou, protistranou a směrem. Datum, účet a druh potvrdíš ty. Po uložení se záznam spáruje s touto položkou.</p>
<?php endif; ?>
<?php if ($pays): ?>
<table><tr><th>Datum</th><th>Řádek deníku</th><th class="n">Částka</th><th></th></tr>
<?php foreach ($pays as $p): $a = cents($p['income']) ?: cents($p['expense']); ?>
<tr><td><?= h(date('j. n. Y', strtotime($p['entry_date']))) ?></td><td><a href="entry.php?id=<?= (int)$p['entry_id'] ?>"><?= h($p['descr']) ?></a></td><td class="n"><?= czk($a) ?></td>
<td><form method="post"><?= csrf_field() ?><input type="hidden" name="payment_id" value="<?= (int)$p['pay_id'] ?>"><button class="lnk" name="unlink" value="1" onclick="return confirm('Zrušit spárování?')">zrušit</button></form></td></tr>
<?php endforeach; ?></table>
<?php else: ?><p class="mu">Zatím nic spárováno.</p><?php endif; ?>

<?php if ($remaining > 0 && !$c['cancelled']):
    $vs = trim($c['vs']); $doc = trim($c['supplier_doc']);
    $sq = trim((string)($_GET['sq'] ?? ''));
    $cand = claim_candidates($pdo, $col, $oth, $remaining, $vs, $doc, $sq); ?>
<h3>Nabízené řádky deníku</h3>
<form method="get" class="row noprint"><input type="hidden" name="id" value="<?= $id ?>">
<div><label>Hledat (text, částka nebo datum RRRR-MM-DD) – pro párování částečné úhrady bez VS</label><input name="sq" value="<?= h($sq) ?>"></div>
<div><button>Hledat</button></div>
<?php if ($sq !== ''): ?><div><a class="btn" style="background:var(--mu)" href="claim.php?id=<?= $id ?>">Zrušit hledání</a></div><?php endif; ?>
</form>
<?php if ($cand): ?>
<table><tr><th>Datum</th><th>Popis</th><th class="n">Částka</th><th></th></tr>
<?php foreach ($cand as $e): ?>
<tr><td><?= h(date('j. n. Y', strtotime($e['entry_date']))) ?></td><td><?= h($e['descr']) ?></td><td class="n"><?= czk(cents($e[$col])) ?></td>
<td><form method="post"><?= csrf_field() ?><input type="hidden" name="entry_id" value="<?= (int)$e['id'] ?>"><button name="link" value="1">spárovat</button></form></td></tr>
<?php endforeach; ?></table>
<?php else: ?><p class="mu">Nic vhodného se v deníku nenašlo – zkus hledání podle textu, částky nebo data.</p><?php endif; ?>
<?php endif; endif;
foot();
