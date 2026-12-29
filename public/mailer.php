<?php
// Odeslání e-mailu s přílohou. Pořadí: vlastní schránka (smtp.php) → pošta Cloudronu → PHP mail().
function mail_from(): string { return getenv('CLOUDRON_MAIL_FROM') ?: 'faktury@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'); }
function mime_header(string $s): string { return preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }
function smtp_own(): ?array { $f = __DIR__ . '/../smtp.php'; return is_file($f) ? (require $f) : null; }
function smtp_cfg(): ?array {
    if ($c = smtp_own()) return $c;
    if (!getenv('CLOUDRON_MAIL_SMTP_SERVER')) return null;
    return ['host' => (string)getenv('CLOUDRON_MAIL_SMTP_SERVER'), 'port' => (int)(getenv('CLOUDRON_MAIL_SMTP_PORT') ?: 2525), 'secure' => 'none',   // vnitřní síť Cloudronu, bez TLS
        'user' => (string)getenv('CLOUDRON_MAIL_SMTP_USERNAME'), 'pass' => (string)getenv('CLOUDRON_MAIL_SMTP_PASSWORD'), 'from' => (string)getenv('CLOUDRON_MAIL_FROM')];
}
function mailer_available(): bool { $a = __DIR__ . '/../vendor/autoload.php'; if (!is_file($a)) return false; require_once $a; return class_exists('PHPMailer\\PHPMailer\\PHPMailer'); }
/** Srozumitelný důvod místo hlášky PHPMaileru. */
function mail_error(string $m): string {
    if (stripos($m, 'authenticate') !== false) return 'Server odmítl jméno nebo heslo. Gmail a Seznam chtějí zvláštní heslo pro aplikace.';
    if (stripos($m, 'connect') !== false) return 'K serveru se nejde připojit. Zkontroluj adresu, port a zabezpečení. Některé hostingy odchozí poštu blokují.';
    if (stripos($m, 'From address') !== false || stripos($m, 'MAIL FROM') !== false) return 'Server nedovolí odesílat z této adresy. Adresa odesílatele musí patřit k přihlášené schránce.';
    return 'Odeslání selhalo: ' . $m;
}
function send_mail(string $to, string $subject, string $body, string $fname = '', string $data = '', string $bcc = ''): bool {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || ($bcc !== '' && !filter_var($bcc, FILTER_VALIDATE_EMAIL))) return false;
    if (($c = smtp_cfg()) && mailer_available()) {
        $x = new PHPMailer\PHPMailer\PHPMailer(true);
        try {
            $x->isSMTP(); $x->Host = $c['host']; $x->Port = (int)($c['port'] ?? 587); $x->Timeout = 10; $x->getSMTPInstance()->Timelimit = 30; $x->SMTPAuth = $c['user'] !== ''; $x->Username = $c['user']; $x->Password = $c['pass'];
            $sec = $c['secure'] ?? 'tls'; if ($sec === 'none') { $x->SMTPSecure = ''; $x->SMTPAutoTLS = false; } else $x->SMTPSecure = $sec === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS; $x->Timeout = 20; $x->CharSet = 'UTF-8';
            $x->setFrom($c['from'] ?? $c['user'], function_exists('setting') ? setting('org') : 'Spolek');
            if (function_exists('setting') && filter_var(setting('email'), FILTER_VALIDATE_EMAIL)) $x->addReplyTo(setting('email'));
            $x->addAddress($to); if ($bcc !== '') $x->addBCC($bcc);
            $x->Subject = $subject; $x->Body = $body; $x->isHTML(false);
            if ($data !== '') $x->addStringAttachment($data, $fname, 'base64', 'application/pdf');
            return $x->send();
        } catch (Throwable $e) { throw new RuntimeException('SMTP: ' . $e->getMessage()); }
    }
    $b = '=_' . bin2hex(random_bytes(12));
    $org = function_exists('setting') ? setting('org') : 'Spolek';
    $h = ['From: ' . mime_header($org) . ' <' . mail_from() . '>', 'MIME-Version: 1.0', 'Content-Type: multipart/mixed; boundary="' . $b . '"'];
    if (function_exists('setting') && filter_var(setting('email'), FILTER_VALIDATE_EMAIL)) $h[] = 'Reply-To: ' . setting('email');
    if ($bcc !== '') $h[] = 'Bcc: ' . $bcc;
    $m = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $body))) . "\r\n";
    if ($data !== '') $m .= "--$b\r\nContent-Type: application/pdf; name=\"" . $fname . "\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"" . $fname . "\"\r\n\r\n" . chunk_split(base64_encode($data)) . "\r\n";
    $m .= "--$b--\r\n";
    return mail($to, mime_header($subject), $m, implode("\r\n", $h), '-f' . mail_from());
}
