<?php
declare(strict_types=1);

require_once __DIR__.'/review-correspondence.php';
require_once __DIR__.'/svnet-branding.php';

const PORTAL2_MAIL_FROM = 'info@sv-netzwerk.eu';
const STANDALONE_MAIL_MAX_ATTACHMENTS = 70_000_000;

function infoMailboxSignature(string $email): string
{
    $profile = $email === 'ws@sv-schuett.eu'
        ? "Susanne Wächter\nAssistentin der Geschäftsleitung\nSV-Netzwerk"
        : "Christian Wächter\nRegulierer und Bausachverständiger\nDIN EN ISO/IEC 17024 zertifiziert\nSV-Netzwerk";

    return "Mit freundlichen Grüßen\n".$profile."\nTelefon 07367 / 393 97 83\n".PORTAL2_MAIL_FROM."\nhttps://www.sv-netzwerk.eu/";
}

function standaloneMailPassword(): ?string
{
    $value = base64_decode(env('STANDALONE_SMTP_PASSWORD_B64'), true);
    return is_string($value) && $value !== '' ? $value : null;
}

function standaloneMailText(string $text): string
{
    $text = rtrim(str_replace(["\r\n", "\r"], "\n", $text));
    $closing = "Mit freundlichen Grüßen\n".reviewSignature('Christian Wächter');
    $legacy = str_replace("Grüßen\n", "Grüßen\n\n", $closing);
    // Replace trailing copies of the previous portal template, including old browser tabs.
    while (str_ends_with($text, $legacy) || str_ends_with($text, $closing)) {
        $length = str_ends_with($text, $legacy) ? strlen($legacy) : strlen($closing);
        $text = rtrim(substr($text, 0, -$length));
    }
    if (preg_match('/(?:^|\n)(?:Mit freundlichen Grüßen|Freundliche Grüße|Beste Grüße|Viele Grüße|Mit besten Grüßen)[ \t,!]*\n(?:[ \t]*\n)*[^\n]+(?:\n[^\n]+){0,8}$/iu', $text)) {
        return $text;
    }
    return $text."\n\n".$closing;
}

function standaloneMailCommand(): array
{
    return ['/usr/bin/msmtp', '--from='.PORTAL2_MAIL_FROM, '--set-from-header=off',
        '--set-to-header=off', '--tls=on', '--tls-certcheck=on', '--timeout=60'];
}

function standaloneMailConfigured(): bool
{
    if (standaloneMailPassword() !== null) return true;
    if (!is_executable('/usr/bin/msmtp') || !function_exists('proc_open')) return false;
    $command = [...standaloneMailCommand(), '--pretend', '--', PORTAL2_MAIL_FROM];
    $process = @proc_open($command, [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['file','/dev/null','w']], $pipes);
    if (!is_resource($process)) return false;
    $configuration = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    // Never log or return the configuration, which may contain a password evaluation command.
    return $exitCode === 0 && is_string($configuration)
        && preg_match('/^host = smtp\.ionos\.de\r?$/mi', $configuration) === 1
        && preg_match('/^user = info@sv-netzwerk\.eu\r?$/mi', $configuration) === 1
        && preg_match('/^from = info@sv-netzwerk\.eu\r?$/mi', $configuration) === 1
        && preg_match('/^auth = (?!none\b)\S+\r?$/mi', $configuration) === 1
        && preg_match('/^(?:password = \*|passwordeval = (?!\(not set\))[^\r\n]+)\r?$/m', $configuration) === 1;
}

function standaloneMailUploads(array $files): array
{
    $attachments = [];
    $total = 0;
    foreach ($files as $file) {
        if (($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) continue;
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw new RuntimeException('Ein Anhang konnte nicht vollständig hochgeladen werden.');
        }
        $size = filesize($file['tmp_name']);
        if ($size === false) throw new RuntimeException('Die Größe eines Anhangs konnte nicht gelesen werden.');
        $total += $size;
        if ($total > STANDALONE_MAIL_MAX_ATTACHMENTS) throw new RuntimeException('Die Anhänge dürfen für den IONOS-Versand zusammen höchstens 70 MB groß sein.');
        $attachments[] = ['name'=>basename(str_replace('\\', '/', (string)$file['name'])), 'path'=>$file['tmp_name']];
    }
    return $attachments;
}

function standaloneMailWrite($stream, string $value): void
{
    if (fwrite($stream, $value) !== strlen($value)) throw new RuntimeException('Die Versanddatei konnte nicht vollständig erstellt werden.');
}

function portal2MailMime($stream, string $subject, string $text, array $to, array $cc, array $attachments, ?string $dispatchKey = null, string $replyToMessageId = '', array $draftBcc = []): void
{
    if (strpbrk($subject, "\r\n") !== false) throw new RuntimeException('Bitte den Betreff ohne Zeilenumbruch eingeben.');
    $boundary = $dispatchKey === null ? bin2hex(random_bytes(16)) : hash('sha256', $dispatchKey);
    $mixed = 'sv-mixed-'.$boundary;
    $related = 'sv-related-'.$boundary;
    $messageId = $dispatchKey === null ? '' : 'Message-ID: <'.$boundary."@sv-netzwerk.eu>\r\n";
    if ($replyToMessageId !== '') {
        if (!preg_match('/^<[^<>[:cntrl:][:space:]]{1,250}>$/D', $replyToMessageId)) throw new RuntimeException('Ungültige Nachrichtenkennung.');
        $messageId .= 'In-Reply-To: '.$replyToMessageId."\r\nReferences: ".$replyToMessageId."\r\n";
    }
    $logo = svnetBrandLogo();
    $html = portal2MailHtml($text, 'cid:'.$logo['content_id']);
    $encoded = static fn(string $name): string => chunk_split(base64_encode($name), 76, "\r\n");
    $toHeader = $to ? implode(",\r\n ", $to) : 'undisclosed-recipients:;';
    $ccHeader = $cc ? "Cc: ".implode(",\r\n ", $cc)."\r\n" : '';
    $draftBccHeader = $draftBcc ? 'Bcc: '.implode(",\r\n ", $draftBcc)."\r\n" : '';
    $subject = iconv_mime_encode('Subject', $subject, ['input-charset'=>'UTF-8', 'output-charset'=>'UTF-8', 'scheme'=>'B', 'line-break-chars'=>"\r\n"]);
    if ($subject === false) throw new RuntimeException('Der Betreff konnte nicht kodiert werden.');
    standaloneMailWrite($stream, "From: SV-Netzwerk <".PORTAL2_MAIL_FROM.">\r\nTo: $toHeader\r\n".$ccHeader.$draftBccHeader.$subject."\r\n".$messageId
        ."Date: ".gmdate(DATE_RFC2822)."\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$mixed\"\r\n\r\n"
        ."--$mixed\r\nContent-Type: multipart/related; boundary=\"$related\"\r\n\r\n"
        ."--$related\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        .$encoded($html)
        ."--$related\r\nContent-Type: image/jpeg\r\nContent-Transfer-Encoding: base64\r\n"
        ."Content-Disposition: inline; filename=\"".$logo['name']."\"\r\nContent-ID: <".$logo['content_id'].">\r\n\r\n"
        .$encoded($logo['bytes'])."--$related--\r\n");
    $total = 0;
    foreach ($attachments as $attachment) {
        $name = $attachment['name'] ?: 'Anhang';
        $fallback = preg_replace('/[^A-Za-z0-9._ -]/', '_', $name);
        $type = isset($attachment['bytes']) ? 'application/pdf' : 'application/octet-stream';
        standaloneMailWrite($stream, "--$mixed\r\nContent-Type: $type\r\nContent-Transfer-Encoding: base64\r\n"
            ."Content-Disposition: attachment; filename=\"$fallback\";\r\n filename*=UTF-8''".rawurlencode($name)."\r\n\r\n");
        if (isset($attachment['bytes'])) {
            $total += strlen($attachment['bytes']);
            if ($total > STANDALONE_MAIL_MAX_ATTACHMENTS) throw new RuntimeException('Die Anhänge dürfen für den IONOS-Versand zusammen höchstens 70 MB groß sein.');
            standaloneMailWrite($stream, $encoded($attachment['bytes']));
            continue;
        }
        $file = fopen($attachment['path'], 'rb');
        if ($file === false) throw new RuntimeException('Ein Anhang konnte nicht gelesen werden.');
        try {
            while (!feof($file)) {
                // Fill each chunk to a multiple of 57 bytes for complete base64 lines.
                $chunk = stream_get_contents($file, 57 * 1024);
                if ($chunk === false || ($chunk === '' && !feof($file))) throw new RuntimeException('Ein Anhang konnte nicht vollständig gelesen werden.');
                if ($chunk !== '') standaloneMailWrite($stream, $encoded($chunk));
            }
        } finally {
            fclose($file);
        }
    }
    standaloneMailWrite($stream, "--$mixed--\r\n");
}

function portal2MailHtml(string $text, string $logoSource): string
{
    $text = trim(str_replace(["\r\n","\r"],"\n",$text));
    $paragraphs = preg_split('/\n(?:[ \t]*\n)+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = '';
    foreach ($paragraphs as $paragraph) {
        $body .= '<p style="margin:0 0 16px;line-height:1.55">'.nl2br($escape($paragraph), false).'</p>';
    }
    return '<div style="font-family:Arial,sans-serif;font-size:15px;color:#17324a">'
        .'<p style="margin:0 0 24px"><img src="'.$escape($logoSource).'" width="300" alt="SV-Netzwerk" style="display:block;max-width:100%;height:auto;border:0"></p>'
        .$body.'</div>';
}

function standaloneMailSend(string $subject, string $text, array $to, array $cc, array $bcc): void
{
    $attachments = standaloneMailUploads($_FILES);
    $stream = tmpfile();
    if ($stream === false) throw new RuntimeException('Versanddatei konnte nicht vorbereitet werden.');
    try {
        portal2MailMime($stream, $subject, $text, $to, $cc, $attachments);
        // Bcc addresses exist only in the SMTP envelope.
        portal2MailTransmit($stream, array_values(array_unique([...$to, ...$cc, ...$bcc])));
    } finally {
        fclose($stream);
    }
}

function portal2MailTransmit($stream, array $recipients): void
{
    $password = standaloneMailPassword();
    if ($password === null && !standaloneMailConfigured()) throw new RuntimeException('Der IONOS-Versand für '.PORTAL2_MAIL_FROM.' ist am Portalserver noch nicht eingerichtet.');
    if (!rewind($stream)) throw new RuntimeException('Versanddatei konnte nicht gelesen werden.');
    if ($password !== null) {
        $smtp = curl_init('smtps://smtp.ionos.de:465');
        curl_setopt_array($smtp, [
            CURLOPT_USERNAME=>PORTAL2_MAIL_FROM,
            CURLOPT_PASSWORD=>$password,
            CURLOPT_USE_SSL=>CURLUSESSL_ALL,
            CURLOPT_MAIL_FROM=>'<'.PORTAL2_MAIL_FROM.'>',
            CURLOPT_MAIL_RCPT=>array_map(static fn(string $address): string => '<'.$address.'>', $recipients),
            CURLOPT_UPLOAD=>true,
            CURLOPT_INFILE=>$stream,
            CURLOPT_INFILESIZE=>fstat($stream)['size'],
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>15,
            CURLOPT_TIMEOUT=>120,
        ]);
        $accepted = curl_exec($smtp) !== false;
    } else {
        $command = [...standaloneMailCommand(), '--', ...$recipients];
        $process = @proc_open($command, [0=>$stream, 1=>['file','/dev/null','w'], 2=>['file','/dev/null','w']], $pipes);
        $accepted = is_resource($process) && proc_close($process) === 0;
    }
    if (!$accepted) {
        throw new RuntimeException('IONOS hat den Versand nicht bestätigt. Bitte prüfen Sie den Versandstatus, bevor Sie erneut senden.');
    }
}
