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

function kussWebhookSettingsAttributes(array $settings): array
{
    $attributes = $settings['attributes'] ?? $settings['attribute'] ?? [];
    if (!is_array($attributes)) return [];
    $normalized = [];
    foreach ($attributes as $key => $value) {
        $key = strtolower((string)preg_replace('/([a-z])([A-Z])/','$1-$2',(string)$key));
        $normalized[str_replace('_','-',$key)] = $value;
    }
    return $normalized;
}

function kussWebhookSameEndpoint(string $actual, string $expected): bool
{
    $actualParts = parse_url($actual);
    $expectedParts = parse_url($expected);
    if (!$actualParts || !$expectedParts) return false;
    parse_str($actualParts['query'] ?? '',$actualQuery);
    parse_str($expectedParts['query'] ?? '',$expectedQuery);
    unset($actualParts['query'],$expectedParts['query']);
    return $actualParts === $expectedParts && $actualQuery === $expectedQuery;
}

function kussWebhookActivate(PDO $pdo, int $owner, string $token, string $appSecret): array
{
    $lock = $pdo->query("SELECT GET_LOCK('kuss-webhook-setup',0)");
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Die KUSS-Webhooks werden bereits eingerichtet.');
    try {
        $settings = kussRequest($token,'GET','/notification-settings')['data'] ?? [];
        $attributes = kussWebhookSettingsAttributes($settings);
        if (($settings['type'] ?? '') !== 'notification-settings') {
            throw new RuntimeException('KUSS hat keine gültigen Firmeneinstellungen geliefert.', 502);
        }
        $providerId = (string)($settings['id'] ?? '');
        if ($providerId === '') throw new RuntimeException('Die KUSS-Firmeneinstellungen haben keine Kennung.', 502);
        $connection = kussWebhookConnection($pdo,$owner);
        $currentUrl = trim((string)($attributes['webhook-url'] ?? ''));
        $currentActive = filter_var($attributes['webhook-active'] ?? null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        $ownUrl = $connection ? KUSS_WEBHOOK_URL.'?connection='.$connection['endpoint_key'] : '';
        if (($currentUrl !== '' && !kussWebhookSameEndpoint($currentUrl,$ownUrl)) || ($currentUrl === '' && $currentActive === true && !$connection)) {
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
        $readback = kussRequest($token,'GET','/notification-settings')['data'] ?? [];
        $verified = kussWebhookSettingsAttributes($readback);
        $verifiedUrl = trim((string)($verified['webhook-url'] ?? ''));
        $active = filter_var($verified['webhook-active'] ?? null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
        // Some contractor API responses acknowledge PATCH but omit the webhook configuration in GET.
        // Accept an omitted value, but never a contradictory value from a complete readback.
        if (($verifiedUrl !== '' && !kussWebhookSameEndpoint($verifiedUrl,$ownUrl))
            || ($verifiedUrl !== '' && array_key_exists('webhook-active',$verified) && $active !== true)) {
            throw new RuntimeException('KUSS hat die automatische Benachrichtigung noch nicht bestätigt.', 502);
        }
        $pdo->prepare('UPDATE kuss_webhook_connections SET activated_at=UTC_TIMESTAMP() WHERE user_id=?')->execute([$owner]);
        return ['active'=>true];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('kuss-webhook-setup')");
    }
}
