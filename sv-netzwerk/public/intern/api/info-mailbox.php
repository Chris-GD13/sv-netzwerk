<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
require_once __DIR__.'/standalone-mail-core.php';
require_once __DIR__.'/info-mailbox-worker.php';

commonHeaders();
$user = requireAuth();
$email = strtolower(trim((string)$user['email']));
if (!in_array($email, ['cw@sv-schuett.eu', 'cw@sv-netzwerk.eu', 'ws@sv-schuett.eu'], true)) {
    apiError(403, 'Das Info-Postfach ist für dieses Portalkonto nicht freigegeben.');
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

function infoMailboxCall(array $payload): array
{
    $password = standaloneMailPassword();
    if ($password === null) throw new RuntimeException('Der bestehende IONOS-Postfachzugang fehlt in der geschützten Serverkonfiguration.');
    if (!function_exists('proc_open') || !is_executable('/usr/bin/python3')) {
        throw new RuntimeException('Die Postfachanbindung ist auf diesem Portalserver noch nicht verfügbar.');
    }

    $output = tmpfile();
    if ($output === false) throw new RuntimeException('Die Postfachanfrage konnte nicht vorbereitet werden.');
    try {
        $message = json_encode($payload + ['password'=>$password], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $process = @proc_open(['/usr/bin/python3', '-I', '-c', infoMailboxWorker()],
            [0=>['pipe','r'], 1=>$output, 2=>['file','/dev/null','w']], $pipes);
        if (!is_resource($process)) throw new RuntimeException('Die Postfachanbindung ist gerade nicht erreichbar.');
        try {
            standaloneMailWrite($pipes[0], $message);
        } finally {
            fclose($pipes[0]);
            $code = proc_close($process);
        }
        if ($code !== 0) throw new RuntimeException('Die Postfachanbindung ist gerade nicht erreichbar.');
        rewind($output);
        $result = json_decode(stream_get_contents($output), true);
        if (!is_array($result)) throw new RuntimeException('Die Antwort des Postfachs konnte nicht gelesen werden.');
        if (isset($result['error'])) throw new RuntimeException($result['error']);
        return $result;
    } finally {
        fclose($output);
    }
}

function infoMailboxFolder(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^(?:inbox|sent|drafts|trash|archive|f-[a-f0-9]{64})$/D', $value)) apiError(400, 'Unbekannter Postfachordner.');
    return $value;
}

function infoMailboxId(mixed $value): string
{
    if (!is_scalar($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string)$value)) apiError(400, 'Ungültige Nachrichtenkennung.');
    return (string)$value;
}

function infoMailboxRecipients(mixed $value): array
{
    if (!is_string($value) || strlen($value) > 4000) apiError(400, 'Empfängerliste ist ungültig.');
    $addresses = preg_split('/[;,]/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($addresses) > 30) apiError(400, 'Bitte höchstens 30 Empfänger pro Feld eingeben.');
    foreach ($addresses as &$address) {
        $address = trim($address);
        if (!filter_var($address, FILTER_VALIDATE_EMAIL) || strpbrk($address, "\r\n") !== false) {
            apiError(400, 'Bitte gültige E-Mail-Adressen eingeben, getrennt durch Kommas.');
        }
    }
    unset($address);
    return array_values(array_unique($addresses));
}

function infoMailboxSignature(string $sender): string
{
    return "Mit freundlichen Grüßen\n".$sender."\nSV-Netzwerk\n".PORTAL2_MAIL_FROM."\nhttps://www.sv-netzwerk.eu/";
}

function infoMailboxMessage(string $action, string $sender): array
{
    $to = infoMailboxRecipients($_POST['to'] ?? '');
    $cc = infoMailboxRecipients($_POST['cc'] ?? '');
    $bcc = infoMailboxRecipients($_POST['bcc'] ?? '');
    $subject = trim((string)($_POST['subject'] ?? ''));
    $body = trim((string)($_POST['body'] ?? ''));
    if (($action === 'send' && (!$to || $subject === '' || $body === ''))
        || strlen($subject) > 500 || strpbrk($subject, "\r\n") !== false || strlen($body) > 160000) {
        apiError(400, 'Bitte Empfänger, Betreff und Nachricht prüfen.');
    }
    if (!empty($_FILES) && (array_sum(array_column($_FILES, 'size')) > 10_000_000 || count($_FILES) > 20)) {
        apiError(413, 'Bitte höchstens 20 Anhänge mit zusammen 10 MB hochladen.');
    }
    $files = standaloneMailUploads($_FILES);
    $thread = (string)($_POST['thread'] ?? '');
    if ($thread !== '' && !preg_match('/^<[^<>[:cntrl:][:space:]]{1,250}>$/D', $thread)) apiError(400, 'Ungültige Kennung der ursprünglichen Nachricht.');
    $folders = infoMailboxCall(['action'=>'folders'])['folders'];
    $folder = $action === 'send' ? 'sent' : 'drafts';
    if (!in_array($folder, $folders, true)) throw new RuntimeException('Der benötigte IONOS-Ordner ist nicht verfügbar.');

    if ($action === 'send') $body .= "\n\n".infoMailboxSignature($sender);
    $stream = tmpfile();
    if ($stream === false) throw new RuntimeException('Die Nachricht konnte nicht vorbereitet werden.');
    try {
        portal2MailMime($stream, $subject, $body, $to, $cc, $files, bin2hex(random_bytes(24)), $thread);
        rewind($stream);
        $mime = stream_get_contents($stream);
        if ($mime === false) throw new RuntimeException('Die Nachricht konnte nicht vorbereitet werden.');
        if ($action === 'send') portal2MailTransmit($stream, array_values(array_unique([...$to, ...$cc, ...$bcc])));
        try {
            infoMailboxCall(['action'=>'append', 'folder'=>$folder, 'mime'=>base64_encode($mime)]);
        } catch (RuntimeException $error) {
            if ($action !== 'send') throw $error;
            return ['sent'=>true, 'warning'=>'Die Mail wurde versendet. Die Kopie im Ordner „Gesendet“ konnte nicht bestätigt werden. Bitte nicht erneut versenden.'];
        }
        return $action === 'send' ? ['sent'=>true] : ['saved'=>true];
    } finally {
        fclose($stream);
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$action = (string)($_GET['action'] ?? 'list');
if ($method === 'POST' && (($_SERVER['HTTP_X_PORTAL_MAILBOX'] ?? '') !== '1' || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin')) {
    apiError(403, 'Die Anfrage muss aus dem Portal kommen.');
}

try {
    if ($method === 'POST' && in_array($action, ['send','draft'], true)) {
        $sender = $email === 'ws@sv-schuett.eu' ? 'Susanne Wächter' : 'Christian Wächter';
        apiJson(['ok'=>true] + infoMailboxMessage($action, $sender));
    }
    if (!in_array($method, ['GET','POST'], true) || !in_array($action, $method === 'GET' ? ['list','read','attachment'] : ['seen','move','search','trash_preview','trash_empty'], true)) {
        apiError(405, 'Unbekannter Postfachvorgang.');
    }
    $request = ['action'=>$action, 'folder'=>infoMailboxFolder($_GET['folder'] ?? 'inbox')];
    if ($action === 'search') {
        $filter = requestBody();
        $query = is_string($filter['query'] ?? null) ? trim($filter['query']) : '';
        if (!mb_check_encoding($query, 'UTF-8') || mb_strlen($query) < 2 || mb_strlen($query) > 160 || preg_match('/[\\x00-\\x1f\\x7f]/', $query)) {
            apiError(400, 'Bitte einen Suchbegriff mit 2 bis 160 Zeichen eingeben.');
        }
        $request['query'] = $query;
        $request['page'] = max(0, (int)($filter['page'] ?? 0));
    } elseif ($action === 'trash_empty') {
        $body = requestBody();
        if (!is_string($body['snapshot'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $body['snapshot'])) apiError(400, 'Bitte das Leeren des Papierkorbs bestätigen.');
        $request['snapshot'] = $body['snapshot'];
    } elseif ($action === 'list') {
        $request['page'] = max(0, min(500, (int)($_GET['page'] ?? 0)));
    } elseif ($action !== 'trash_preview') {
        $request['uid'] = infoMailboxId($_GET['uid'] ?? null);
        $request['validity'] = infoMailboxId($_GET['validity'] ?? null);
    }
    if ($action === 'attachment') $request['index'] = max(0, (int)($_GET['index'] ?? 0));
    if ($action === 'seen') $request['seen'] = (($_GET['seen'] ?? '') === '1');
    if ($action === 'move') $request['target'] = infoMailboxFolder($_GET['target'] ?? null);
    $result = infoMailboxCall($request);
    if ($action === 'attachment') {
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', $result['name']) ?: 'Anhang';
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename=\"Anhang\"; filename*=UTF-8''".rawurlencode(mb_substr($name, 0, 180)));
        echo base64_decode($result['bytes'], true);
        exit;
    }
    apiJson(['ok'=>true, 'signature'=>infoMailboxSignature($email === 'ws@sv-schuett.eu' ? 'Susanne Wächter' : 'Christian Wächter')] + $result);
} catch (RuntimeException $error) {
    apiError(502, $error->getMessage());
} catch (Throwable) {
    apiError(502, 'Der Postfachvorgang konnte nicht abgeschlossen werden.');
}
