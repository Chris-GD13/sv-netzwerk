<?php
declare(strict_types=1);
require_once __DIR__.'/kuss-core.php';
require_once __DIR__.'/ionos-storage.php';

const KUSS_CASE_DELIVERY_MAX_BYTES = 70_000_000;

function kussCaseDeliverySchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS kuss_case_links (
        user_id INT UNSIGNED NOT NULL,
        job_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        folder_id VARCHAR(190) NOT NULL,
        PRIMARY KEY (user_id,job_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS kuss_case_deliveries (
        user_id INT UNSIGNED NOT NULL,
        submission_id CHAR(36) NOT NULL,
        job_id VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        request_hash CHAR(64) NOT NULL,
        file_names TEXT NOT NULL,
        state VARCHAR(20) NOT NULL,
        receipt_id VARCHAR(190) NULL,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (user_id,submission_id),
        KEY kuss_delivery_history (user_id,job_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function kussCaseLink(PDO $pdo, int $owner, string $jobId): string
{
    $query = $pdo->prepare('SELECT folder_id FROM kuss_case_links WHERE user_id=? AND job_id=?');
    $query->execute([$owner,$jobId]);
    return (string)$query->fetchColumn();
}

function kussCaseDeliveries(PDO $pdo, int $owner, string $jobId): array
{
    $query = $pdo->prepare('SELECT file_names,state,receipt_id,created_at FROM kuss_case_deliveries WHERE user_id=? AND job_id=? ORDER BY created_at DESC LIMIT 25');
    $query->execute([$owner,$jobId]);
    return array_map(static function (array $row): array {
        $row['file_names'] = json_decode($row['file_names'],true) ?: [];
        return $row;
    }, $query->fetchAll(PDO::FETCH_ASSOC));
}

function kussCaseDeliveryFiles(string $folder, array $ids, string $jobId): array
{
    if (!ionosStorageEnabled()) throw new RuntimeException('Die IONOS-Fallakte ist nicht erreichbar.',503);
    $q = ionosStorageDb()->prepare("SELECT id FROM items WHERE parent=? AND name='00_Falldaten.json' AND verified=1");
    $q->execute([$folder]);
    $metaIds = $q->fetchAll(PDO::FETCH_COLUMN);
    $meta = count($metaIds) === 1 ? json_decode(ionosBytes((string)$metaIds[0]),true) : [];
    if (($meta['kuss_job_id'] ?? '') !== $jobId) throw new InvalidArgumentException('Die Fallakte gehört nicht zum gewählten KUSS-Auftrag.');
    $files = [];
    $total = 0;
    foreach ($ids as $id) {
        $item = ionosItem($id);
        $mime = (string)$item['mimeType'];
        $name = trim((string)$item['name']);
        if (!empty($item['trashed']) || str_starts_with($mime,'application/vnd.google-apps.')
            || in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),['json','html','htm','eml'],true)) {
            throw new InvalidArgumentException('Eine ausgewählte Datei ist keine versandfähige Unterlage.');
        }
        $parent = (string)($item['parents'][0] ?? '');
        for ($depth=0; $parent !== '' && $parent !== $folder && $depth < 32; $depth++) {
            $ancestor = ionosItem($parent);
            if (!empty($ancestor['trashed'])) throw new InvalidArgumentException('Die ausgewählte Datei liegt im Papierkorb.');
            $parent = (string)($ancestor['parents'][0] ?? '');
        }
        if ($parent !== $folder) throw new InvalidArgumentException('Eine ausgewählte Datei gehört nicht zu diesem Schadenfall.');
        $total += (int)($item['size'] ?? 0);
        if ($total > KUSS_CASE_DELIVERY_MAX_BYTES) throw new InvalidArgumentException('Bitte pro Versand Dateien von insgesamt höchstens 70 MB auswählen.');
        $files[] = ['id'=>$id,'name'=>basename(str_replace('\\','/',$name)),'mime'=>$mime];
    }
    return $files;
}

function kussDeliverCaseFiles(PDO $pdo, array $user, string $token, string $jobId, string $state, array $input): string
{
    $owner = (int)$user['id'];
    $submissionId = (string)($input['submission_id'] ?? '');
    $ids = $input['file_ids'] ?? [];
    $message = trim((string)($input['content'] ?? ''));
    if (!preg_match('/^[a-f0-9-]{36}$/D',$submissionId) || !is_array($ids) || count($ids) < 1 || count($ids) > 10
        || ($input['approved'] ?? null) !== true || mb_strlen($message) > 16000) {
        throw new InvalidArgumentException('Bitte bis zu zehn freigegebene Dateien und gegebenenfalls einen Nachrichtentext auswählen.');
    }
    $ids = array_values(array_unique(array_map('kussIdentifier',$ids)));
    $folder = kussCaseLink($pdo,$owner,$jobId);
    if ($folder === '') throw new InvalidArgumentException('Bitte den KUSS-Auftrag zuerst mit der Fallakte verbinden.');
    requireCaseFolderAccess($folder,$user);
    $hash = hash('sha256',json_encode([$jobId,$ids,$message],JSON_THROW_ON_ERROR));
    $query = $pdo->prepare('SELECT * FROM kuss_case_deliveries WHERE user_id=? AND submission_id=?');
    $query->execute([$owner,$submissionId]);
    if ($old = $query->fetch(PDO::FETCH_ASSOC)) {
        if (!hash_equals($old['request_hash'],$hash)) throw new InvalidArgumentException('Die Versandkennung gehört zu einer anderen Dateiauswahl.');
        if ($old['state'] === 'sent') return (string)$old['receipt_id'];
        throw new RuntimeException('Für diese Übermittlung fehlt eine eindeutige Bestätigung. Bitte zuerst im Auftrag prüfen, bevor erneut gesendet wird.',409);
    }
    $operation = $message === '' ? 'document' : 'message';
    if ($state !== ($input['expected_state'] ?? null) || !kussCanAct($state,$operation)) {
        throw new InvalidArgumentException('Der KUSS-Auftragsstatus hat sich geändert. Bitte den Auftrag neu laden.');
    }
    $files = kussCaseDeliveryFiles($folder,$ids,$jobId);
    $save = $pdo->prepare("INSERT INTO kuss_case_deliveries (user_id,submission_id,job_id,request_hash,file_names,state,created_at) VALUES (?,?,?,?,?,'sending',UTC_TIMESTAMP())");
    $save->execute([$owner,$submissionId,$jobId,$hash,json_encode(array_column($files,'name'),JSON_THROW_ON_ERROR)]);
    try {
        $attachments = [];
        $total = 0;
        foreach ($files as $file) {
            $tmp = tmpfile();
            if ($tmp === false) throw new RuntimeException('Die Versanddatei konnte nicht vorbereitet werden.');
            try {
                $bytes = ionosBytes($file['id']);
                $total += strlen($bytes);
                if ($total > KUSS_CASE_DELIVERY_MAX_BYTES) throw new RuntimeException('Die Auswahl überschreitet die maximale Versandgröße.');
                if ($bytes === '' || fwrite($tmp,$bytes) !== strlen($bytes)) throw new RuntimeException('Die Versanddatei konnte nicht gelesen werden.');
                unset($bytes);
                $attachment = kussUploadPath($token,stream_get_meta_data($tmp)['uri'],$file['name'],$file['mime']);
                $attachments[] = ['type'=>'attachments','id'=>$attachment];
            } finally {
                fclose($tmp);
            }
        }
        if ($operation === 'message') {
            [$path,$payload] = kussJobAction($jobId,['operation'=>'message','content'=>$message]);
            $payload['data']['relationships']['attachments']['data'] = $attachments;
        } else {
            $path = '/documents';
            $payload = ['data'=>['type'=>'documents','relationships'=>[
                'job'=>['data'=>['type'=>'jobs','id'=>$jobId]],'attachments'=>['data'=>$attachments],
            ]]];
        }
        $receipt = (string)(kussRequest($token,'POST',$path,[],$payload,[200,201])['data']['id'] ?? '');
        if ($receipt === '') throw new RuntimeException('KUSS hat den Versand nicht eindeutig bestätigt.');
        $pdo->prepare("UPDATE kuss_case_deliveries SET state='sent',receipt_id=? WHERE user_id=? AND submission_id=?")
            ->execute([$receipt,$owner,$submissionId]);
        return $receipt;
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE kuss_case_deliveries SET state='uncertain' WHERE user_id=? AND submission_id=?")
            ->execute([$owner,$submissionId]);
        throw new RuntimeException('KUSS hat die Übermittlung nicht eindeutig bestätigt. Bitte vor einem neuen Versuch den Auftragsverlauf prüfen.',502,$e);
    }
}
