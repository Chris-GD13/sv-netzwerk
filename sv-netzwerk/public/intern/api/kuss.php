<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/kuss-core.php';
require_once __DIR__ . '/kuss-import-core.php';
require_once __DIR__ . '/kuss-webhook-core.php';
require_once __DIR__ . '/kuss-case-delivery.php';
commonHeaders();
header('Cache-Control: no-store');
$user = requireAuth(); $owner = (int)$user['id'];
$action = (string)($_GET['action'] ?? 'status');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$_SESSION['kuss_csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['kuss_csrf'];
// Release the session before any remote API call.
session_write_close();
try {
    if (!in_array($action, ['status','connect','jobs','job','operation','document','inbox','webhook_enable','seen','case_delivery'], true)) apiError(404, 'Unbekannte KUSS-Aktion.');
    $write = in_array($action, ['connect','operation','document','webhook_enable','seen','case_delivery'], true);
    if ($method !== ($write ? 'POST' : 'GET')) apiError(405, 'HTTP-Methode nicht zulässig.');
    $pdo = db(); kussSchema($pdo); $connection = kussConnection($pdo, $owner);
    if ($action === 'status') apiJson(['ok' => true, 'connected' => $connection !== null,
        'expires_at' => $connection['expires_at'] ?? null, 'verified_at' => $connection['verified_at'] ?? null,
        'csrf' => $csrf]);
    if ($action === 'inbox') {
        if ($connection === null) apiJson(['ok'=>true,'active'=>false,'unread'=>0,'jobs'=>[],'received_at'=>null]);
        kussWebhookSchema($pdo);
        $webhook = kussWebhookConnection($pdo,$owner);
        apiJson(['ok'=>true,'active'=>!empty($webhook['activated_at']),'received_at'=>$webhook['received_at'] ?? null]
            + kussWebhookInbox($pdo,$owner));
    }
    if ($write) {
        if (!hash_equals($csrf, (string)($_SERVER['HTTP_X_KUSS_CSRF'] ?? ''))) apiError(403, 'Sitzungsprüfung fehlgeschlagen.');
        if (isset($_SERVER['HTTP_ORIGIN']) && $_SERVER['HTTP_ORIGIN'] !== 'https://www.sv-netzwerk.eu') apiError(403, 'Ungültiger Ursprung.');
        $type = $action === 'document' ? 'multipart/form-data' : 'application/json';
        if (!str_starts_with(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), $type)) apiError(415, 'Unzulässiges Anfrageformat.');
    }
    if ($action === 'connect') {
        $token = trim((string)(requestBody()['token'] ?? '')); $claims = kussTokenClaims($token);
        $cipher = kussEncrypt($token, env('APP_SECRET'), $owner);
        // Failed verification leaves the existing working connection untouched.
        $jobs = kussPublicJobs(kussRequestJobs($token, kussJobsQuery([])));
        $expires = gmdate('Y-m-d H:i:s', (int)$claims['exp']); $verified = gmdate('Y-m-d H:i:s');
        $q = $pdo->prepare('INSERT INTO kuss_user_connections (user_id,token_ciphertext,expires_at,verified_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE token_ciphertext=VALUES(token_ciphertext),expires_at=VALUES(expires_at),verified_at=VALUES(verified_at)');
        $q->execute([$owner, $cipher, $expires, $verified]);
        $saved = kussConnection($pdo, $owner);
        if (!$saved || !hash_equals($token, kussDecrypt($saved['token_ciphertext'], env('APP_SECRET'), $owner))) throw new RuntimeException('Die KUSS-Verbindung konnte nicht bestätigt werden.');
        apiJson(['ok' => true, 'connected' => true, 'expires_at' => $expires, 'verified_at' => $verified, 'page' => $jobs['page']]);
    }
    if ($connection === null) apiError(409, 'Für deine Anmeldung ist noch keine KUSS-API-Verbindung eingerichtet.');
    $token = kussDecrypt($connection['token_ciphertext'], env('APP_SECRET'), $owner);
    if ($action === 'webhook_enable') {
        kussWebhookSchema($pdo);
        apiJson(['ok'=>true]+kussWebhookActivate($pdo,$owner,$token,env('APP_SECRET')));
    }
    if ($action === 'seen') {
        kussWebhookSchema($pdo);
        $id = kussIdentifier(requestBody()['id'] ?? null);
        $pdo->prepare('UPDATE kuss_incoming_jobs SET seen_at=UTC_TIMESTAMP() WHERE user_id=? AND job_id=? AND seen_at IS NULL')
            ->execute([$owner,$id]);
        apiJson(['ok'=>true]);
    }
    if ($action === 'jobs') apiJson(['ok' => true] + kussPublicJobs(kussRequestJobs($token, kussJobsQuery($_GET))));
    if ($action === 'job') {
        $id = kussIdentifier($_GET['id'] ?? null);
        $raw = kussRequestJob($token, $id)['data'] ?? [];
        $job = kussPublicJobs(['data'=>[$raw]])['jobs'][0] ?? null;
        if ($job === null) apiError(502, 'KUSS hat keine Auftragsdaten geliefert.');
        $a = kussResourceAttributes($raw);
        $job['assignment'] = (string)($a['extent-content'] ?? '');
        $job['report_type'] = (string)($a['extent-report-type-translated'] ?? $a['extent-report-type'] ?? '');
        $messages = kussRequestJobMessages($token, $id)['data'] ?? [];
        $timeline = [];
        foreach ($messages as $message) {
            if (!is_array($message)) continue;
            $a = kussResourceAttributes($message);
            $timeline[] = [
                'created_at'=>(string)($a['created-at'] ?? ''),
                'author'=>(string)($a['author-name'] ?? $a['author'] ?? ''),
                'content'=>trim(strip_tags((string)($a['content'] ?? ''))),
                'attachment_count'=>count(kussRelationIds($message, 'attachments')),
            ];
        }
        kussCaseDeliverySchema($pdo);
        $folder = kussCaseLink($pdo,$owner,$id);
        apiJson(['ok'=>true,'job'=>$job,'messages'=>$timeline,'folder_id'=>$folder,'deliveries'=>kussCaseDeliveries($pdo,$owner,$id)]);
    }
    $input = $action === 'document' ? $_POST : requestBody();
    $id = kussIdentifier($input['id'] ?? null);
    $operation = $action === 'document' ? 'document' : (string)($input['operation'] ?? '');
    $lockName = 'kuss-write-'.substr(hash('sha256',$id),0,40);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) apiError(409,'Für diesen Auftrag läuft bereits eine KUSS-Übertragung.');
    try {
        $current = kussRequestJob($token, $id)['data'] ?? [];
        $state = (string)(kussResourceAttributes($current)['state'] ?? '');
        if ($action === 'case_delivery') {
            kussCaseDeliverySchema($pdo);
            $receiptId = kussDeliverCaseFiles($pdo,$user,$token,$id,$state,$input);
        } elseif ($state !== ($input['expected_state'] ?? null) || !kussCanAct($state, $operation)) {
            throw new InvalidArgumentException('Der KUSS-Auftragsstatus hat sich geändert oder erlaubt diese Aktion nicht. Bitte den Auftrag neu laden.');
        }
        if ($action !== 'case_delivery') {
            $transport = 'POST';
            if ($operation === 'document') {
                $attachment = kussUploadAttachment($token, $_FILES['attachment'] ?? []);
                $path = '/documents';
                $payload = ['data'=>['type'=>'documents','relationships'=>[
                    'job'=>['data'=>['type'=>'jobs','id'=>$id]],
                    'attachments'=>['data'=>[['type'=>'attachments','id'=>$attachment]]],
                ]]];
            } elseif ($operation === 'report') {
                $attributes = kussReportAttributes($input);
                $report = kussRequest($token,'GET','/jobs/'.rawurlencode($id).'/report')['data'] ?? [];
                $reportId = kussIdentifier($report['id'] ?? null);
                $path = '/report/'.rawurlencode($reportId);
                $payload = ['data'=>['type'=>'reports','id'=>$reportId,'attributes'=>$attributes]];
                $transport = 'PATCH';
            } else {
                [$path, $payload] = kussJobAction($id, $input);
            }
            $receipt = kussRequest($token, $transport, $path, [], $payload, [200,201]);
            $receiptId = (string)($receipt['data']['id'] ?? '');
            if ($receiptId === '') throw new RuntimeException('KUSS hat keine eindeutige Bestätigung geliefert. Bitte den Auftrag vor einem erneuten Versuch in KUSS prüfen.', 502);
        }
    } finally {
        $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $unlock->execute([$lockName]);
    }
    apiJson(['ok'=>true,'receipt_id'=>$receiptId]);
} catch (InvalidArgumentException $e) { apiError(422, $e->getMessage());
} catch (RuntimeException $e) { apiError(in_array($e->getCode(), [409,502], true) ? $e->getCode() : 503, $e->getMessage());
} catch (Throwable $e) { apiError(503, 'Die KUSS-Verbindung ist derzeit nicht verfügbar.'); }
