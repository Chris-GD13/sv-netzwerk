<?php
declare(strict_types=1);
require_once __DIR__.'/kuss-core.php';

const KUSS_WEBHOOK_URL = 'https://www.sv-netzwerk.eu/intern/api/kuss-webhook.php';
const KUSS_WEBHOOK_MAX_BYTES = 2 * 1024 * 1024;

function kussWebhookSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS kuss_webhook_connections (
        user_id INT UNSIGNED PRIMARY KEY,
        endpoint_key CHAR(32) NOT NULL UNIQUE,
        secret_ciphertext TEXT NOT NULL,
        activated_at DATETIME NULL,
        received_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kuss_incoming_jobs (
        user_id INT UNSIGNED NOT NULL,
        job_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        received_at DATETIME NOT NULL,
        seen_at DATETIME NULL,
        PRIMARY KEY (user_id,job_id),
        KEY kuss_unseen (user_id,seen_at,received_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function kussWebhookSignatureValid(string $body, string $signature, string $secret): bool
{
    if ($secret === '' || !preg_match('/^sha1=[a-f0-9]{40}$/D', $signature)) return false;
    return hash_equals('sha1='.hash_hmac('sha1',$body,$secret), $signature);
}

function kussWebhookNewJob(array $message): ?string
{
    if (!in_array($message['action'] ?? '', ['events_job_created','job_assigned'], true)) return null;
    $id = $message['job']['data']['id'] ?? $message['identifier'] ?? null;
    return kussIdentifier(is_int($id) ? (string)$id : $id);
}

function kussWebhookConnection(PDO $pdo, int $owner): ?array
{
    $query = $pdo->prepare('SELECT endpoint_key,secret_ciphertext,activated_at,received_at FROM kuss_webhook_connections WHERE user_id=?');
    $query->execute([$owner]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function kussWebhookInbox(PDO $pdo, int $owner): array
{
    $query = $pdo->prepare('SELECT COUNT(*) FROM kuss_incoming_jobs WHERE user_id=? AND seen_at IS NULL');
    $query->execute([$owner]);
    $unread = (int)$query->fetchColumn();
    $query = $pdo->prepare('SELECT job_id,received_at FROM kuss_incoming_jobs WHERE user_id=? AND seen_at IS NULL ORDER BY received_at DESC,job_id DESC LIMIT 50');
    $query->execute([$owner]);
    return ['unread'=>$unread,'jobs'=>$query->fetchAll(PDO::FETCH_ASSOC)];
}

function kussWebhookActivate(PDO $pdo, int $owner, string $token, string $appSecret): array
{
    $lock = $pdo->query("SELECT GET_LOCK('kuss-webhook-setup',0)");
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Die KUSS-Webhooks werden bereits eingerichtet.');
    try {
        $settings = kussRequest($token,'GET','/notification-settings')['data'] ?? [];
        $attributes = $settings['attributes'] ?? [];
        if (($settings['type'] ?? '') !== 'notification-settings' || !is_array($attributes)) {
            throw new RuntimeException('KUSS hat keine gültigen Firmeneinstellungen geliefert.', 502);
        }
        $providerId = (string)($settings['id'] ?? '');
        if ($providerId === '') throw new RuntimeException('Die KUSS-Firmeneinstellungen haben keine Kennung.', 502);
        $connection = kussWebhookConnection($pdo,$owner);
        $currentUrl = trim((string)($attributes['webhook-url'] ?? ''));
        $ownUrl = $connection ? KUSS_WEBHOOK_URL.'?connection='.$connection['endpoint_key'] : '';
        if (($currentUrl !== '' && $currentUrl !== $ownUrl) || ($currentUrl === '' && !empty($attributes['webhook-active']))) {
            throw new RuntimeException('Für das KUSS-Konto ist bereits ein anderer Webhook hinterlegt. Die bestehenden Einstellungen wurden nicht geändert.', 409);
        }
        if (!$connection) {
            $endpointKey = bin2hex(random_bytes(16));
            $secret = bin2hex(random_bytes(32));
            $write = $pdo->prepare('INSERT INTO kuss_webhook_connections(user_id,endpoint_key,secret_ciphertext) VALUES(?,?,?)');
            $write->execute([$owner,$endpointKey,kussEncrypt($secret,$appSecret,$owner)]);
            $ownUrl = KUSS_WEBHOOK_URL.'?connection='.$endpointKey;
        } else {
            $secret = kussDecrypt($connection['secret_ciphertext'],$appSecret,$owner);
        }
        // Carry over the provider's existing email preferences in case the update validates the full resource.
        $mail = [];
        foreach (['mail-active','users-receive-onboarding-mail'] as $name) {
            if (is_bool($attributes[$name] ?? null)) $mail[$name] = $attributes[$name];
        }
        kussRequest($token,'PATCH','/notification-settings',[],['data'=>[
            'type'=>'notification-settings','id'=>$providerId,'attributes'=>[
                'webhook-url'=>$ownUrl,'webhook-secret'=>$secret,'webhook-active'=>true,
            ] + $mail,
        ]]);
        $verified = kussRequest($token,'GET','/notification-settings')['data']['attributes'] ?? [];
        if (($verified['webhook-url'] ?? '') !== $ownUrl || empty($verified['webhook-active'])) {
            throw new RuntimeException('KUSS hat die automatische Benachrichtigung noch nicht bestätigt.', 502);
        }
        $pdo->prepare('UPDATE kuss_webhook_connections SET activated_at=UTC_TIMESTAMP() WHERE user_id=?')->execute([$owner]);
        return ['active'=>true];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('kuss-webhook-setup')");
    }
}
