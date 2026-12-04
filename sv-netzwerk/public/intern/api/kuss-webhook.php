<?php
declare(strict_types=1);
require_once __DIR__.'/config.php';
require_once __DIR__.'/kuss-webhook-core.php';
commonHeaders();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') apiError(405,'POST erforderlich.');
$endpointKey = (string)($_GET['connection'] ?? '');
$signature = (string)($_SERVER['HTTP_X_KUSS_PORTAL_SIGNATURE'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/D',$endpointKey) || !preg_match('/^sha1=[a-f0-9]{40}$/D',$signature)) {
    apiError(401,'Webhook nicht autorisiert.');
}
$body = file_get_contents('php://input',false,null,0,KUSS_WEBHOOK_MAX_BYTES+1);
if ($body === false || strlen($body) > KUSS_WEBHOOK_MAX_BYTES) apiError(413,'Webhook-Nachricht ist zu groß.');
try {
    $pdo = db();
    $query = $pdo->prepare('SELECT user_id,secret_ciphertext FROM kuss_webhook_connections WHERE endpoint_key=?');
    $query->execute([$endpointKey]);
    $connection = $query->fetch(PDO::FETCH_ASSOC);
    if (!$connection) apiError(401,'Webhook nicht autorisiert.');
    $owner = (int)$connection['user_id'];
    $secret = kussDecrypt($connection['secret_ciphertext'],env('APP_SECRET'),$owner);
    if (!kussWebhookSignatureValid($body,$signature,$secret)) apiError(401,'Webhook nicht autorisiert.');
    $message = json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($message)) apiError(422,'Webhook-Nachricht ist ungültig.');
    $job = kussWebhookNewJob($message);
    $pdo->beginTransaction();
    if ($job !== null) {
        $write = $pdo->prepare('INSERT INTO kuss_incoming_jobs(user_id,job_id,received_at) VALUES(?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE job_id=VALUES(job_id)');
        $write->execute([$owner,$job]);
    }
    $pdo->prepare('UPDATE kuss_webhook_connections SET received_at=UTC_TIMESTAMP(), activated_at=COALESCE(activated_at,UTC_TIMESTAMP()) WHERE user_id=?')->execute([$owner]);
    $pdo->commit();
    http_response_code(204);
} catch (InvalidArgumentException|JsonException) {
    apiError(422,'Webhook-Nachricht ist ungültig.');
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[kuss-webhook] receive failed '.get_class($e));
    apiError(503,'Webhook konnte nicht gespeichert werden.');
}
