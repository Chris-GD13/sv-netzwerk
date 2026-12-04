<?php
declare(strict_types=1);
require_once __DIR__.'/svnet-branding.php';
require_once __DIR__.'/review-correspondence.php';
require_once __DIR__.'/standalone-mail-core.php';

require_once __DIR__ . '/config.php';
commonHeaders();
$user = requireAuth();
if (!in_array((string)($user['role'] ?? ''), ['administrator','projektleiter','pruefer','sachverstaendiger'], true)) apiError(403, 'Keine Berechtigung.');

function omEnv(string $key, string $default=''): string {
    // Always use the current .env value loaded by config.php. PHP-FPM workers
    // can retain an older getenv() value after a secret was rotated.
    return env($key, $default);
}

function omProfile(array $user): array {
    $email = mb_strtolower(trim((string)($user['email'] ?? '')), 'UTF-8');
    $name = mb_strtolower(trim((string)($user['full_name'] ?? '')), 'UTF-8');

    $mailboxes = ['cw@sv-schuett.eu'=>'Christian Wächter', 'ms@sv-schuett.eu'=>'Marc Schütt', 'hr@sv-schuett.eu'=>'Holger Roth', 'ws@sv-schuett.eu'=>'Susanne Wächter'];
    if (isset($mailboxes[$email])) return ['sender'=>$email, 'sender_name'=>$mailboxes[$email]];

    if ($email === 'ms@sv-schuett.eu' || str_contains($name, 'marc')) {
        return ['sender' => 'ms@sv-schuett.eu', 'sender_name' => 'Marc Schütt'];
    }
    if ($email === 'hr@sv-schuett.eu' || str_contains($name, 'holger')) {
        return ['sender' => 'hr@sv-schuett.eu', 'sender_name' => 'Holger Roth'];
    }
    if ($email === 'ws@sv-schuett.eu' || str_contains($name, 'susanne')) {
        return ['sender' => 'ws@sv-schuett.eu', 'sender_name' => 'Susanne Wächter'];
    }
    return ['sender' => 'cw@sv-schuett.eu', 'sender_name' => 'Christian Wächter'];
}

function omHttp(string $method, string $url, array $headers=[], ?string $body=null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 180,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false || $error !== '') throw new RuntimeException('Microsoft-Verbindung fehlgeschlagen.');
    return ['status' => $status, 'body' => (string)$response];
}

function omToken(): string {
    static $token = null;
    if ($token !== null) return $token;
    $tenant = omEnv('MS_TENANT_ID');
    $client = omEnv('MS_CLIENT_ID');
    $secret = omEnv('MS_CLIENT_SECRET');
    if ($tenant === '' || $client === '' || $secret === '') throw new RuntimeException('Microsoft-Verbindung ist nicht vollständig eingerichtet.');
    $response = omHttp(
        'POST',
        msLoginBase() . '/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'client_id' => $client,
            'client_secret' => $secret,
            'scope' => 'https://graph.microsoft.com/.default',
            'grant_type' => 'client_credentials',
        ])
    );
    $json = json_decode($response['body'], true);
    if ($response['status'] !== 200 || empty($json['access_token'])) throw new RuntimeException('Microsoft-Anmeldung ist fehlgeschlagen.');
    return $token = (string)$json['access_token'];
}

function omGraph(string $method, string $path, ?array $json=null): array {
    $headers = ['Authorization: Bearer ' . omToken()];
    $body = null;
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = json_encode($json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $response = omHttp($method, 'https://graph.microsoft.com/v1.0/' . $path, $headers, $body);
    $data = $response['body'] !== '' ? json_decode($response['body'], true) : [];
    if ($response['status'] < 200 || $response['status'] >= 300) {
        if (in_array($response['status'], [401, 403], true)) throw new RuntimeException('Mail.Send für Microsoft Graph ist noch nicht freigegeben.');
        throw new RuntimeException('Outlook-Mailversand fehlgeschlagen.');
    }
    return is_array($data) ? $data : [];
}

function omValidRecipients(string $value): array {
    $parts = preg_split('/[;,\s]+/', trim($value)) ?: [];
    $out = [];
    foreach ($parts as $part) {
        if ($part === '') continue;
        if (!filter_var($part, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Ungültige E-Mail-Adresse: ' . $part);
        $key = mb_strtolower($part, 'UTF-8');
        $out[$key] = ['emailAddress' => ['address' => $part]];
    }
    return array_values($out);
}

function omRecipientAddress(array $recipient): string {
    return mb_strtolower(trim((string)($recipient['emailAddress']['address'] ?? '')), 'UTF-8');
}

function omEnforceBlindCopies(array &$to, array &$cc, array &$bcc): void {
    $protected = [
        'service.schaden@sparkassenversicherung.de',
        'archiv@sparkassenversicherung.de',
    ];
    $selected = [];
    foreach (array_merge($to, $cc, $bcc) as $recipient) {
        $address = omRecipientAddress($recipient);
        if (in_array($address, $protected, true)) $selected[$address] = $recipient;
    }
    $keepVisible = static fn(array $recipient): bool => !in_array(omRecipientAddress($recipient), $protected, true);
    $to = array_values(array_filter($to, $keepVisible));
    $cc = array_values(array_filter($cc, $keepVisible));
    $bcc = array_values(array_filter($bcc, $keepVisible));
    foreach ($protected as $address) {
        if (isset($selected[$address])) $bcc[] = $selected[$address];
    }
}

function omHtml(string $value): string {
    return nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

function omAttachments(): array {
    $out = ['inline' => [], 'large' => []];
    foreach ($_FILES as $file) {
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) continue;
        $name = basename((string)($file['name'] ?? 'Anhang'));
        $size = (int)($file['size'] ?? 0);
        if ($size > 100 * 1024 * 1024) throw new RuntimeException('Der Anhang „' . $name . '“ ist größer als 100 MB.');
        if ($size > 3 * 1024 * 1024) {
            $out['large'][] = ['name' => $name, 'size' => $size, 'mime' => (string)($file['type'] ?? 'application/octet-stream'), 'path' => (string)$file['tmp_name']];
            continue;
        }
        $bytes = file_get_contents((string)$file['tmp_name']);
        if (!is_string($bytes)) continue;
        $out['inline'][] = ['@odata.type' => '#microsoft.graph.fileAttachment', 'name' => $name, 'contentBytes' => base64_encode($bytes)];
    }
    return $out;
}

function omUploadLargeAttachment(string $uploadUrl, string $path, int $size): void {
    $handle = fopen($path, 'rb');
    if ($handle === false) throw new RuntimeException('Großer Anhang konnte nicht gelesen werden.');
    $offset = 0;
    $chunkSize = 5 * 1024 * 1024;
    try {
        while ($offset < $size) {
            $chunk = fread($handle, min($chunkSize, $size - $offset));
            if ($chunk === false || $chunk === '') throw new RuntimeException('Großer Anhang konnte nicht übertragen werden.');
            $end = $offset + strlen($chunk) - 1;
            $response = omHttp('PUT', $uploadUrl, ['Content-Length: '.strlen($chunk), 'Content-Range: bytes '.$offset.'-'.$end.'/'.$size, 'Content-Type: application/octet-stream'], $chunk);
            if ($response['status'] < 200 || $response['status'] >= 300) throw new RuntimeException('Großer Anhang konnte nicht an Outlook übertragen werden.');
            $offset = $end + 1;
        }
    } finally {
        fclose($handle);
    }
}

$profile = omProfile($user);
$action = (string)($_GET['action'] ?? 'status');

try {
    if ($action === 'status') {
        if (filter_var($_GET['standalone'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            header('Cache-Control: no-store');
            apiJson(['ok'=>true, 'sender'=>PORTAL2_MAIL_FROM, 'sender_name'=>'SV-Netzwerk', 'configured'=>standaloneMailConfigured()]);
        }
        apiJson(['ok' => true, 'sender' => $profile['sender'], 'sender_name' => $profile['sender_name']]);
    }

    if ($action === 'standalone_preview') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'POST erforderlich.');
        $text = trim((string)(requestBody()['body'] ?? ''));
        if ($text === '') apiError(422, 'Bitte zuerst einen Nachrichtentext eingeben.');
        $logo = svnetBrandLogo();
        header('Cache-Control: no-store');
        apiJson(['ok'=>true,'html'=>portal2MailHtml(standaloneMailText($text), 'data:image/jpeg;base64,'.base64_encode($logo['bytes']))]);
    }

    if ($action === 'send') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'POST erforderlich.');
        $to = omValidRecipients((string)($_POST['to'] ?? ''));
        $cc = omValidRecipients((string)($_POST['cc'] ?? ''));
        $bcc = omValidRecipients((string)($_POST['bcc'] ?? ''));
        omEnforceBlindCopies($to, $cc, $bcc);
        if (!$to && !$cc && !$bcc) throw new RuntimeException('Empfänger fehlt.');
        $caseNo = trim((string)($_POST['case_no'] ?? ''));
        $damageType = trim((string)($_POST['damage_type'] ?? ''));
        $standalone = filter_var($_POST['standalone'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($caseNo === '' && !$standalone) throw new RuntimeException('Schaden-Nr. fehlt im aktiven Fall.');
        $subjectOverride = trim((string)($_POST['subject'] ?? ''));
        if (mb_strlen($subjectOverride, 'UTF-8') > 500) throw new RuntimeException('Der Betreff ist zu lang.');
        if ($standalone && $subjectOverride === '') throw new RuntimeException('Betreff fehlt.');
        $subject = $subjectOverride !== '' ? $subjectOverride : $caseNo . ($damageType !== '' ? ' – ' . $damageType : '');
        if ($standalone) {
            reviewAssertCorrespondence($subject);
        } else {
            $subject = reviewMailSubject($subject,$caseNo);
        }
        $text = trim((string)($_POST['body'] ?? ''));
        if ($text === '') throw new RuntimeException('E-Mail-Text fehlt.');
        reviewAssertCorrespondence($subject."\n".$text);

        if ($standalone) {
            if (preg_match('/[\r\n]/', $subject)) throw new RuntimeException('Bitte den Betreff ohne Zeilenumbruch eingeben.');
            $addresses = static fn(array $recipients): array => array_column(array_column($recipients, 'emailAddress'), 'address');
            standaloneMailSend($subject, standaloneMailText($text), $addresses($to), $addresses($cc), $addresses($bcc));
            apiJson(['ok'=>true, 'subject'=>$subject, 'sender'=>PORTAL2_MAIL_FROM]);
        }

        $signature = preg_match('/Mit freundlichen Grüßen\s*'.preg_quote((string)$profile['sender_name'],'/').'/iu', $text)
            ? '' : '<p>'.omHtml("Mit freundlichen Grüßen\n".reviewSignature((string)$profile['sender_name'])).'</p>';

        $message = [
            'subject' => $subject,
            'body' => ['contentType' => 'HTML', 'content' => '<p>' . omHtml($text) . '</p>' . $signature],
        ];
        if ($to) $message['toRecipients'] = $to;
        if ($cc) $message['ccRecipients'] = $cc;
        if ($bcc) $message['bccRecipients'] = $bcc;
        $message=svnetBrandMailMessage($message);
        $attachments = omAttachments();
        if ($attachments['large'] === []) {
            if ($attachments['inline'] !== []) $message['attachments'] = $attachments['inline'];
            omGraph('POST', 'users/' . rawurlencode((string)$profile['sender']) . '/sendMail', ['message' => $message, 'saveToSentItems' => true]);
        } else {
            if ($attachments['inline'] !== []) $message['attachments'] = $attachments['inline'];
            $draft = omGraph('POST', 'users/' . rawurlencode((string)$profile['sender']) . '/messages', $message);
            $draftId = trim((string)($draft['id'] ?? ''));
            if ($draftId === '') throw new RuntimeException('Outlook-Entwurf für große Anhänge konnte nicht angelegt werden.');
            foreach ($attachments['large'] as $attachment) {
                $session = omGraph('POST', 'users/' . rawurlencode((string)$profile['sender']) . '/messages/' . rawurlencode($draftId) . '/attachments/createUploadSession', ['AttachmentItem' => ['attachmentType' => 'file', 'name' => $attachment['name'], 'size' => $attachment['size'], 'contentType' => $attachment['mime']]]);
                $uploadUrl = trim((string)($session['uploadUrl'] ?? ''));
                if ($uploadUrl === '') throw new RuntimeException('Upload-Sitzung für großen Anhang konnte nicht erstellt werden.');
                omUploadLargeAttachment($uploadUrl, $attachment['path'], (int)$attachment['size']);
            }
            omGraph('POST', 'users/' . rawurlencode((string)$profile['sender']) . '/messages/' . rawurlencode($draftId) . '/send', null);
        }

        apiJson(['ok' => true, 'subject' => $subject, 'sender' => $profile['sender']]);
    }

    apiError(404, 'Unbekannte Aktion.');
} catch (Throwable $e) {
    apiError(500, $e->getMessage());
}
