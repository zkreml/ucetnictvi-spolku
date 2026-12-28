<?php
require __DIR__ . '/lib.php'; require_once __DIR__ . '/ares_lib.php'; require_login();
$pdo = db(); $id = (int)($_GET['id'] ?? 0); $err = '';
$inv = ['number' => '', 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+' . (int)setting('due_days') . ' days')), 'cust_name' => '', 'cust_addr' => '', 'cust_ico' => '', 'note' => '', 'cancelled' => 0, 'pay_account' => ''];
$items = [['descr' => '', 'qty' => 1, 'unit' => '', 'unit_price' => '']];
if ($id) {
    $s = $pdo->prepare('SELECT * FROM invoices WHERE id = ?'); $s->execute([$id]); $inv = $s->fetch() ?: exit('Faktura neexistuje.');
    $s = $pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? ORDER BY id'); $s->execute([$id]); $items = $s->fetchAll();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['del']) && $id) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE doc = ?'); $q->execute([$inv['number']]);
        if (!$q->fetchColumn()) { $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]); $pdo->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]); }
        header('Location: invoices.php'); exit;
    }
    if (isset($_POST['make_rec']) && $id) {
        $k = $pdo->prepare('SELECT id FROM contacts WHERE name = ? LIMIT 1'); $k->execute([$inv['cust_name']]); $cid = (int)$k->fetchColumn();
        if (!$cid) { $pdo->prepare('INSERT INTO contacts (name, addr, ico) VALUES (?,?,?)')->execute([$inv['cust_name'], $inv['cust_addr'], $inv['cust_ico']]); $cid = (int)$pdo->lastInsertId(); }
        $m = max(1, (int)($_POST['every_months'] ?? 1)); $per = date('n/Y', strtotime($inv['issue_date']));
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO recurring (contact_id, every_months, next_date, active, note, auto_send, `until`) VALUES (?,?,?,1,?,?,NULL)')->execute([$cid, $m, add_months($inv['issue_date'], $m), $inv['note'], empty($_POST['auto_send']) ? 0 : 1]);
        $rid = (int)$pdo->lastInsertId();
        foreach ($items as $it) $pdo->prepare('INSERT INTO recurring_items (recurring_id, descr, qty, unit, unit_price) VALUES (?,?,?,?,?)')->execute([$rid, str_replace($per, '{obdobi}', $it['descr']), $it['qty'], $it['unit'], $it['unit_price']]);
        $pdo->commit();
        header('Location: recurring.php?id=' . $rid); exit;
    }
    if (isset($_POST['send']) && $id) {
        require_once __DIR__ . '/mailer.php'; require_once __DIR__ . '/invoice_pdf.php';
        try {
            $bccAddr = setting('copy_to') !== '' ? setting('copy_to') : setting('email'); $bcc = (!empty($_POST['bcc']) && filter_var($bccAddr, FILTER_VALIDATE_EMAIL)) ? $bccAddr : '';
            if (!send_mail(trim($_POST['to'] ?? ''), trim($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), 'faktura-' . preg_replace('/[^0-9A-Za-z-]/', '', $inv['number']) . '.pdf', invoice_pdf($id), $bcc)) throw new RuntimeException('E-mail se nepodařilo odeslat (zkontroluj adresu).');
            $pdo->prepare('UPDATE invoices SET sent_at = ?, sent_to = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), trim($_POST['to']), $id]);
            header('Location: invoice.php?id=' . $id . '&sent=1'); exit;
        } catch (Throwable $e) { header('Location: invoice.php?id=' . $id . '&err=' . urlencode($e->getMessage())); exit; }
    }
    if (isset($_POST['pay']) && $id) {
        $total = 0; foreach ($items as $it) $total += (int)round($it['qty'] * cents($it['unit_price']));
        $ex = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE doc = ?'); $ex->execute([$inv['number']]);
        if (!$ex->fetchColumn() && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['pay_date'] ?? '')) {
            $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES (?,?,?,?,?,0,'vedlejsi','sluzby',1,1)")
                ->execute([$_POST['pay_date'], $inv['number'], 'Faktura ' . $inv['number'] . ' – ' . $inv['cust_name'] . ' (' . mb_substr($items[0]['descr'], 0, 80) . ')', (int)$_POST['account_id'], $total / 100]);
            $extra = cents($_POST['received'] ?? '') - $total;
            if ($extra > 0) $pdo->prepare("INSERT INTO entries (entry_date, doc, descr, account_id, income, expense, activity, kind, taxable, reviewed) VALUES (?,?,?,?,?,0,'hlavni','dar',0,1)")
                ->execute([$_POST['pay_date'], 'dar k ' . $inv['number'], 'Dar – ' . $inv['cust_name'] . ' (k faktuře ' . $inv['number'] . ')', (int)$_POST['account_id'], $extra / 100]);
        }
        header('Location: invoices.php'); exit;
    }
    $d = $_POST['issue_date'] ?? ''; $du = $_POST['due_date'] ?? '';
    $rows = [];
    foreach (($_POST['descr'] ?? []) as $i => $ds) {
        if (trim($ds) === '') continue;
        $rows[] = ['descr' => trim($ds), 'qty' => (float)str_replace(',', '.', $_POST['qty'][$i] ?? '1') ?: 1, 'unit' => trim($_POST['unit'][$i] ?? ''), 'unit_price' => cents($_POST['unit_price'][$i] ?? '0') / 100];
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $du) || trim($_POST['cust_name'] ?? '') === '' || !$rows) $err = 'Vyplň datumy, odběratele a aspoň jednu položku.';
    else {
        $num = trim($_POST['number'] ?? '') ?: ($id ? $inv['number'] : next_number($pdo, $d));
        $v = [$num, $d, $du, trim($_POST['cust_name']), trim($_POST['cust_addr']), trim($_POST['cust_ico']), trim($_POST['note']), empty($_POST['cancelled']) ? 0 : 1, trim($_POST['pay_account'] ?? '')];
        try {
            if ($id) { $pdo->prepare('UPDATE invoices SET number=?, issue_date=?, due_date=?, cust_name=?, cust_addr=?, cust_ico=?, note=?, cancelled=?, pay_account=? WHERE id=?')->execute([...$v, $id]); $pdo->prepare('DELETE FROM invoice_items WHERE invoice_id = ?')->execute([$id]); }
            else { $pdo->prepare('INSERT INTO invoices (number, issue_date, due_date, cust_name, cust_addr, cust_ico, note, cancelled, pay_account) VALUES (?,?,?,?,?,?,?,?,?)')->execute($v); $id = (int)$pdo->lastInsertId(); }
            foreach ($rows as $r) $pdo->prepare('INSERT INTO invoice_items (invoice_id, descr, qty, unit, unit_price) VALUES (?,?,?,?,?)')->execute([$id, $r['descr'], $r['qty'], $r['unit'], $r['unit_price']]);
            $k = $pdo->prepare('SELECT COUNT(*) FROM contacts WHERE name = ?'); $k->execute([$v[3]]);
            if (!$k->fetchColumn()) $pdo->prepare('INSERT INTO contacts (name, addr, ico) VALUES (?,?,?)')->execute([$v[3], $v[4], $v[5]]);
            header('Location: invoices.php'); exit;
        } catch (PDOException $e) { $err = 'Číslo faktury už existuje.'; }
    }
    $inv = array_merge($inv, $_POST); $items = $rows ?: $items;
}
$total = 0; foreach ($items as $it) $total += (int)round((float)$it['qty'] * cents($it['unit_price']));
$isPaid = false; if ($id) { $q = $pdo->prepare('SELECT COUNT(*) FROM entries WHERE doc = ?'); $q->execute([$inv['number']]); $isPaid = (bool)$q->fetchColumn(); }
head($id ? 'Faktura ' . $inv['number'] : 'Nová faktura');
if ($err) echo '<div class="msg err">' . h($err) . '</div>';
if (isset($_GET['err'])) echo '<div class="msg err">' . h($_GET['err']) . '</div>';
if (isset($_GET['sent'])) echo '<div class="msg">Faktura odeslána.</div>';
?>
<form method="post" style="max-width:820px"><?= csrf_field() ?>
<div class="row"><div><label>Číslo (prázdné = automaticky)</label><input name="number" value="<?= h($inv['number']) ?>" placeholder="<?= h(next_number($pdo, $inv['issue_date'])) ?>"></div>
<div><label>Vystaveno</label><input type="date" name="issue_date" value="<?= h($inv['issue_date']) ?>"></div>
<div><label>Splatnost</label><input type="date" name="due_date" value="<?= h($inv['due_date']) ?>"></div></div>
<label>Kontakt (vyplní odběratele)</label><select id="ct" onchange="var o=this.selectedOptions[0];if(o.value){var f=this.form;f.cust_name.value=o.dataset.n;f.cust_addr.value=o.dataset.a;f.cust_ico.value=o.dataset.i}"><option value="">– vybrat –</option><?php foreach ($pdo->query('SELECT * FROM contacts ORDER BY name') as $c) echo '<option value="' . $c['id'] . '" data-n="' . h($c['name']) . '" data-a="' . h($c['addr']) . '" data-i="' . h($c['ico']) . '">' . h($c['name']) . '</option>'; ?></select>
<?= ares_box(['name' => 'cust_name', 'addr' => 'cust_addr', 'ico' => 'cust_ico'], false, 'Nebo najít firmu v ARES podle IČO nebo názvu') ?>
<label>Odběratel (jméno / firma)</label><input name="cust_name" value="<?= h($inv['cust_name']) ?>" style="width:100%" required>
<div class="row"><div style="flex:1"><label>Adresa</label><input name="cust_addr" value="<?= h($inv['cust_addr']) ?>" style="width:100%"></div><div><label>IČO</label><input name="cust_ico" value="<?= h($inv['cust_ico']) ?>"></div></div>
<h3>Položky</h3>
<table id="items"><tr><th>Popis</th><th>Množství</th><th>Jednotka</th><th>Cena za jednotku (Kč)</th></tr>
<?php foreach ($items as $it) echo '<tr><td><input name="descr[]" value="' . h($it['descr']) . '" style="width:100%"></td><td><input name="qty[]" value="' . h((float)$it['qty']) . '" size="5"></td><td><input name="unit[]" value="' . h($it['unit'] ?? '') . '" size="6"></td><td><input name="unit_price[]" value="' . ($it['unit_price'] !== '' ? h(number_format(cents($it['unit_price']) / 100, 2, ',', '')) : '') . '" size="10"></td></tr>'; ?></table>
<p><select onchange="var o=this.selectedOptions[0];if(o.value){var t=document.getElementById('items'),r=t.rows[t.rows.length-1];if(r.querySelector('input').value){r=r.cloneNode(true);t.appendChild(r)}var i=r.querySelectorAll('input');i[0].value=o.dataset.n;i[1].value='1';i[2].value=o.dataset.u;i[3].value=o.dataset.p;this.value=''}"><option value="">+ z ceníku…</option><?php foreach ($pdo->query('SELECT * FROM pricelist ORDER BY sort, id') as $c) echo '<option value="1" data-n="' . h($c['name']) . '" data-u="' . h($c['unit']) . '" data-p="' . h(number_format((float)$c['price'], 2, ',', '')) . '">' . h($c['name']) . ' – ' . czk(cents($c['price'])) . ' Kč/' . h($c['unit']) . '</option>'; ?></select>
<a href="#" onclick="var t=document.getElementById('items'),r=t.rows[t.rows.length-1].cloneNode(true);r.querySelectorAll('input').forEach(i=>i.value=i.name=='qty[]'?'1':'');t.appendChild(r);return false">+ položka</a></p>
<p><b>Celkem: <?= czk($total) ?> Kč</b> <span class="mu">(bez DPH, nejsme plátci)</span></p>
<label>Poznámka na faktuře</label><input name="note" value="<?= h($inv['note']) ?>" style="width:100%">
<label>Účet pro platbu</label><select name="pay_account"><?php $cur = $inv['pay_account'] ?: setting('bank_account'); foreach (accounts() as $a) { $v = $a['number'] . '/' . setting('bank_code'); echo '<option value="' . h($v) . '"' . ($v === $cur ? ' selected' : '') . '>' . h($a['name']) . ' – ' . h($v) . '</option>'; } ?></select>
<label><input type="checkbox" name="cancelled" value="1" <?= $inv['cancelled'] ? 'checked' : '' ?>> Stornována</label>
<p><button>Uložit</button> <a class="btn" style="background:var(--mu)" href="invoices.php">Zpět</a><?php if ($id) echo ' <a class="btn" href="invoice_print.php?id=' . $id . '" target="_blank">Tisk</a> <a class="btn" href="invoice_pdf.php?id=' . $id . '" target="_blank">PDF</a>';
if ($id && !$isPaid) echo ' <button name="del" value="1" style="background:#b33" onclick="return confirm(\'Smazat fakturu ' . h($inv['number']) . '?\')">Smazat</button>'; ?></p></form>
<?php if ($id && !$inv['cancelled']):
    $ct = $pdo->prepare('SELECT email FROM contacts WHERE name = ? AND email <> "" LIMIT 1'); $ct->execute([$inv['cust_name']]); $to = $ct->fetchColumn() ?: '';
    $tot = czk($total);
    $paidOn = invoice_paid_date($inv['number']);
    $body = $paidOn ? "Dobrý den,\n\nv příloze posílám fakturu č. {$inv['number']} na částku $tot Kč jako doklad. Platba byla přijata " . date('j. n. Y', strtotime($paidOn)) . ", fakturu už neplaťte.\n\nDěkuji\n" . setting('org') : "Dobrý den,\n\nv příloze posílám fakturu č. {$inv['number']} na částku $tot Kč se splatností " . date('j. n. Y', strtotime($inv['due_date'])) . ".\nPlatbu prosím pošlete na účet " . ($inv['pay_account'] ?: setting('bank_account')) . ", variabilní symbol " . preg_replace('/\D/', '', $inv['number']) . " (údaje i QR kód jsou na faktuře).\n\nDěkuji\n" . setting('org'); ?>
<h3>Odeslat e-mailem</h3>
<?php if ($inv['sent_at'] ?? null) echo '<p class="mu">Naposledy odesláno ' . h(date('j. n. Y H:i', strtotime($inv['sent_at']))) . ' na ' . h($inv['sent_to']) . '.</p>'; ?>
<?php if (!pdf_available()): ?><p class="msg err">PDF knihovna není nainstalovaná. V terminálu appky: <code>cd /app/data &amp;&amp; composer update --no-dev</code></p><?php else: ?>
<form method="post" style="max-width:820px"><?= csrf_field() ?>
<div class="row"><div style="flex:1"><label>Komu</label><input type="email" name="to" value="<?= h($to) ?>" style="width:100%" required></div></div>
<label>Předmět</label><input name="subject" value="<?= h('Faktura ' . $inv['number'] . ' – ' . setting('org')) ?>" style="width:100%">
<label>Text</label><textarea name="body" rows="9" style="width:100%"><?= h($body) ?></textarea>
<?php $bccShow = setting('copy_to') !== '' ? setting('copy_to') : setting('email'); if (filter_var($bccShow, FILTER_VALIDATE_EMAIL)) echo '<label><input type="checkbox" name="bcc" value="1" checked> poslat kopii na ' . h($bccShow) . '</label>'; ?>
<p><button name="send" value="1" onclick="return confirm('Odeslat fakturu?')"><?= ($inv['sent_at'] ?? null) ? 'Odeslat znovu' : 'Odeslat e-mailem' ?></button> <span class="mu">PDF faktury se přiloží automaticky.</span></p></form>
<?php endif; endif; ?>
<?php if ($id && !$inv['cancelled']):
    $ex = $pdo->prepare('SELECT COUNT(*) FROM recurring r JOIN contacts c ON c.id = r.contact_id WHERE c.name = ? AND r.active = 1'); $ex->execute([$inv['cust_name']]); ?>
<h3>Pravidelná fakturace</h3>
<?php if ($ex->fetchColumn()): ?><p class="mu">Pro tohoto odběratele už pravidelná faktura existuje (<a href="recurring.php">Pravidelné</a>).</p>
<?php else: ?>
<form method="post" class="row"><?= csrf_field() ?><div><label>Opakovat každých</label><select name="every_months"><?php foreach ([1 => 'měsíc', 3 => '3 měsíce', 6 => '6 měsíců', 12 => 'rok'] as $m => $t) echo '<option value="' . $m . '">' . $t . '</option>'; ?></select></div>
<div><label><input type="checkbox" name="auto_send" value="1"> odeslat zákazníkovi automaticky</label></div>
<div><button name="make_rec" value="1">Vytvořit pravidelnou fakturu</button></div></form>
<p class="mu">Z téhle faktury udělá šablonu. Další faktura se vystaví sama v den vystavení + interval. Odeslat se může sama, pokud má zákazník e-mail v Kontaktech. Dá se kdykoli vypnout v Pravidelné.</p>
<?php endif; endif; ?>
<?php if ($id && !$isPaid && !$inv['cancelled']): ?>
<h3>Zaplaceno → zapsat do deníku</h3>
<form method="post" class="row"><?= csrf_field() ?><div><label>Datum platby</label><input type="date" name="pay_date" value="<?= date('Y-m-d') ?>"></div>
<div><label>Účet</label><select name="account_id"><?php foreach (accounts() as $a) echo '<option value="' . $a['id'] . '"' . ($a['number'] === explode('/', $inv['pay_account'] ?: setting('bank_account'))[0] ? ' selected' : '') . '>' . h($a['name']) . '</option>'; ?></select></div>
<div><label>Přijato celkem (Kč)</label><input name="received" value="<?= h(number_format($total / 100, 2, ',', '')) ?>" size="10"></div>
<div><button name="pay" value="1">Zapsat platbu <?= czk($total) ?> Kč</button></div></form>
<p class="mu">Vloží příjem do deníku jako vedlejší činnost (daňový), doklad = číslo faktury. Když přijdou víc peněz než na faktuře, rozdíl se zapíše zvlášť jako dar (hlavní činnost).</p>
<?php elseif ($isPaid): ?><p class="msg">V deníku už je záznam s dokladem <?= h($inv['number']) ?>.</p><?php endif;
foot();
