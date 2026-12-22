<?php
// Denní úloha (cron):  php /app/data/cron_daily.php adresa@priklad.cz
//  1) vystaví pravidelné faktury, kterým nastalo datum (a odešle je, pokud je zapnuto „odeslat automaticky“)
//  2) pošle tobě jeden souhrnný mail, jen když je co hlásit (nově vystaveno / po splatnosti)
if (PHP_SAPI !== 'cli') exit('Jen z příkazové řádky.');
$to = $argv[1] ?? '';
if ($to === '') exit("Použití: php cron_daily.php adresa@priklad.cz\n");
require __DIR__ . '/public/lib.php';
require __DIR__ . '/public/mailer.php';
require __DIR__ . '/public/invoice_pdf.php';
$pdo = db(); $today = date('Y-m-d'); $done = [];

$st = $pdo->prepare('SELECT r.id, r.auto_send, c.name, c.email FROM recurring r JOIN contacts c ON c.id = r.contact_id WHERE r.active = 1 AND r.next_date <= ? AND (r.`until` IS NULL OR r.next_date <= r.`until`) ORDER BY r.next_date');
$st->execute([$today]);
foreach ($st->fetchAll() as $r) {
    try { $nid = issue_recurring($pdo, (int)$r['id']); } catch (Throwable $e) { $done[] = '! ' . $r['name'] . ': vystavení selhalo (' . $e->getMessage() . ')'; continue; }
    $inv = $pdo->query('SELECT * FROM invoices WHERE id = ' . $nid)->fetch();
    $tot = 0; foreach ($pdo->query('SELECT qty, unit_price FROM invoice_items WHERE invoice_id = ' . $nid) as $x) $tot += (int)round((float)$x['qty'] * cents($x['unit_price']));
    $line = '- ' . $inv['number'] . ' – ' . $r['name'] . ', ' . czk($tot) . ' Kč';
    if ($r['auto_send'] && filter_var($r['email'], FILTER_VALIDATE_EMAIL) && pdf_available()) {
        $body = "Dobrý den,\n\nv příloze posílám fakturu č. {$inv['number']} na částku " . czk($tot) . " Kč se splatností " . date('j. n. Y', strtotime($inv['due_date'])) . ".\nPlatbu prosím pošlete na účet " . ($inv['pay_account'] ?: setting('bank_account')) . ", variabilní symbol " . preg_replace('/\D/', '', $inv['number']) . " (údaje i QR kód jsou na faktuře).\n\nDěkuji\n" . setting('org');
        $bcc = setting('copy_to') !== '' ? setting('copy_to') : setting('email');
        try {
            if (send_mail($r['email'], 'Faktura ' . $inv['number'] . ' – ' . setting('org'), $body, 'faktura-' . preg_replace('/[^0-9A-Za-z-]/', '', $inv['number']) . '.pdf', invoice_pdf($nid), filter_var($bcc, FILTER_VALIDATE_EMAIL) ? $bcc : '')) {
                $pdo->prepare('UPDATE invoices SET sent_at = ?, sent_to = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $r['email'], $nid]);
                $done[] = $line . ' → odesláno na ' . $r['email']; continue;
            }
        } catch (Throwable $e) {}
        $done[] = $line . ' → vystavena, ODESLÁNÍ SELHALO, pošli ručně';
    } else {
        $done[] = $line . ' → vystavena, čeká na odeslání (ručně ve Fakturách)';
    }
}

// po splatnosti = není stornovaná a v deníku není doklad s jejím číslem
$paid = []; foreach ($pdo->query("SELECT doc FROM entries WHERE doc <> ''") as $x) $paid[$x['doc']] = 1;
$late = [];
foreach ($pdo->query("SELECT i.id, i.number, i.due_date, i.cust_name FROM invoices i WHERE i.cancelled = 0 AND i.due_date < '$today' ORDER BY i.due_date")->fetchAll() as $i) {
    if (isset($paid[$i['number']])) continue;
    $tot = 0; foreach ($pdo->query('SELECT qty, unit_price FROM invoice_items WHERE invoice_id = ' . (int)$i['id']) as $x) $tot += (int)round((float)$x['qty'] * cents($x['unit_price']));
    $days = (int)((strtotime($today) - strtotime($i['due_date'])) / 86400);
    $late[] = '- ' . $i['number'] . ' – ' . $i['cust_name'] . ', ' . czk($tot) . ' Kč, ' . $days . ' dní po splatnosti';
}
if (!$done && !$late) exit(0);
$msg = '';
if ($done) $msg .= "Vystaveno dnes:\n" . implode("\n", $done) . "\n\n";
if ($late) $msg .= "Nezaplaceno po splatnosti:\n" . implode("\n", $late) . "\n\n";
$msg .= "Faktury: účetnictví → Faktury.\n";
$subject = (setting('org') ?: 'Spolek') . ' – faktury' . ($done ? ': vystaveno ' . count($done) : '') . ($late ? ($done ? ', ' : ': ') . count($late) . ' po splatnosti' : '');
echo $msg; echo send_mail($to, $subject, $msg) ? "Odesláno.\n" : "Odeslání souhrnu selhalo.\n";
