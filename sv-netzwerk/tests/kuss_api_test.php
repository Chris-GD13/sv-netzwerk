<?php
declare(strict_types=1);
require_once __DIR__ . '/../public/intern/api/kuss-core.php';
require_once __DIR__ . '/../public/intern/api/kuss-webhook-core.php';
require_once __DIR__ . '/../public/intern/api/kuss-case-delivery.php';
function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function rejects(callable $work, string $message): void { try { $work(); } catch (InvalidArgumentException|RuntimeException) { return; } throw new RuntimeException($message); }
$payload = rtrim(strtr(base64_encode(json_encode(['exp' => time() + 3600])), '+/', '-_'), '=');
$token = 'header.' . $payload . '.signature';
$encrypted = kussEncrypt($token, 'fixture-secret', 2);
check(!str_contains($encrypted, $token), 'Token must not be stored as plaintext');
check(kussDecrypt($encrypted, 'fixture-secret', 2) === $token, 'Owner can decrypt');
rejects(fn() => kussDecrypt($encrypted, 'fixture-secret', 3), 'Another user must not decrypt');
rejects(fn() => kussDecrypt($encrypted, 'other-secret', 2), 'Different key must fail');
rejects(fn() => kussEncrypt($token, '', 2), 'No fallback encryption key');
rejects(fn() => kussTokenClaims($token . "\r\nInjected: test"), 'Reject header injection');
rejects(fn() => kussTokenClaims('header.eyJleHAiOjF9.signature'), 'Reject expired token');
rejects(fn() => kussJobsQuery(['page' => 0]), 'Reject invalid pagination');
rejects(fn() => kussJobsQuery(['search' => str_repeat('x', 241)]), 'Bound search');
check(kussJobsQuery(['page' => 2, 'search' => '  26-123  ', 'url' => 'https://other.invalid']) === ['page[number]' => 2, 'filter[search]' => '26-123'], 'Only supported query fields');
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE kuss_user_connections (user_id INTEGER PRIMARY KEY, token_ciphertext TEXT, expires_at TEXT, verified_at TEXT)');
$pdo->prepare('INSERT INTO kuss_user_connections VALUES (?,?,?,?)')->execute([2, $encrypted, '2027-01-01', '2026-10-21']);
check(kussConnection($pdo, 2) !== null, 'Own connection exists');
check(kussConnection($pdo, 3) === null, 'No connection inheritance across users');
$result = kussPublicJobs(['data' => [['id' => '7', 'type' => 'jobs', 'attributes' => ['case' => '26-123', 'state' => 'accepted', 'secret' => 'excluded'], 'relationships' => ['private' => 'excluded']]], 'meta' => ['page' => ['current-page' => 2, 'last-page' => 3, 'total' => 40]]]);
check(count($result['jobs']) === 1 && $result['jobs'][0]['case'] === '26-123', 'Job mapping');
check(!str_contains(json_encode($result), 'excluded'), 'Do not return unneeded upstream data');
check($result['page'] === ['current' => 2, 'last' => 3, 'total' => 40], 'Pagination metadata');
check(kussJobsQuery(['state'=>'commissioned']) === ['page[number]'=>1, 'filter[state]'=>'commissioned'], 'Documented status filter');
rejects(fn() => kussIdentifier('7/close'), 'Job identifier must be one path segment');
[$path,$payload] = kussJobAction('7',['operation'=>'accept','reference'=>'SV-17']);
check($path === '/jobs/7/accept' && $payload['data']['attributes']->reference === 'SV-17', 'Acceptance retains internal reference');
[$path,$payload] = kussJobAction('7',['operation'=>'appointment','date'=>'2026-12-04','time'=>'09:30']);
check($path === '/appointments' && $payload['data']['relationships']['job']['data']['id'] === '7', 'Appointment is bound to the selected job');
rejects(fn() => kussJobAction('7',['operation'=>'appointment','date'=>'2026-02-30','time'=>'09:30']), 'Invalid appointment date rejected');
check(!kussCanAct('commissioned','close') && kussCanAct('accepted','close') && !kussCanAct('canceled','message'), 'Action availability follows the current KUSS state');
check(kussReportAttributes(['proposal'=>'known','proposal-price'=>'1250,15','claim'=>'2000','costs'=>'99.9']) === [
    'proposal'=>'known','claim'=>200000,'costs'=>9990,'proposal-price'=>125015,
], 'Net totals sent as integer euro cents');
rejects(fn() => kussReportAttributes(['proposal'=>'known']), 'Known proposal requires a net amount');
$event = ['action'=>'events_job_created','identifier'=>42,'job'=>['data'=>['id'=>'556']]];
$raw = json_encode($event, JSON_THROW_ON_ERROR);
$signature = 'sha1='.hash_hmac('sha1',$raw,'fixture-webhook-secret');
check(kussWebhookSignatureValid($raw,$signature,'fixture-webhook-secret'), 'Provider signature accepted');
check(!kussWebhookSignatureValid($raw."\n",$signature,'fixture-webhook-secret'), 'Any raw-body mutation rejects the signature');
check(!kussWebhookSignatureValid($raw,$signature,'different-secret'), 'Another installation cannot sign an event');
check(kussWebhookNewJob($event) === '556', 'Assignment event uses the job identifier, not the event identifier');
check(kussWebhookNewJob(['action'=>'job_assigned','identifier'=>556]) === '556', 'Older assignment event resolves to the same job identifier');
check(kussWebhookNewJob(['action'=>'events_message_created','identifier'=>556]) === null, 'Messages do not create new assignments');
rejects(fn() => kussWebhookNewJob(['action'=>'events_job_created','identifier'=>'556/accept']), 'Webhook job ID is constrained');
check(kussWebhookSettingsAttributes(['attribute'=>['webhookUrl'=>'https://example.invalid/inbox','webhook_active'=>true]]) === [
    'webhook-url'=>'https://example.invalid/inbox','webhook-active'=>true,
], 'Both provider settings representations resolve to the same fields');
check(kussWebhookSameEndpoint('https://example.invalid/hook?connection=%61','https://example.invalid/hook?connection=a'), 'Provider URL escaping preserves the same receiver');
check(!kussWebhookSameEndpoint('https://elsewhere.invalid/hook?connection=a','https://example.invalid/hook?connection=a'), 'Different receiver must never be treated as ours');
$testRoot = sys_get_temp_dir().'/svnet-kuss-send-'.bin2hex(random_bytes(6));
mkdir($testRoot.'/objects',0700,true);
putenv('IONOS_STORAGE_ROOT='.$testRoot);
putenv('PORTAL_STORAGE_BACKEND=ionos');
try {
    $store = new PDO('sqlite:'.$testRoot.'/index.sqlite');
    $store->exec('CREATE TABLE items(id TEXT PRIMARY KEY,parent TEXT,name TEXT,mime TEXT,meta TEXT,path TEXT,verified INTEGER)');
    $entry = $store->prepare('INSERT INTO items VALUES(?,?,?,?,?,?,1)');
    $entry->execute(['case-b','','Andere Fallakte','application/vnd.google-apps.folder','{}','']);
    $entry->execute(['metadata','case-a','00_Falldaten.json','application/json','{}','']);
    $entry->execute(['report','case-a','Schadenbericht.pdf','application/pdf','{}','']);
    $entry->execute(['foreign','case-b','Fremdanlage.pdf','application/pdf','{}','']);
    file_put_contents($testRoot.'/objects/metadata','{"kuss_job_id":"7"}');
    check(kussCaseDeliveryFiles('case-a',['report'],'7')[0]['name']==='Schadenbericht.pdf', 'Linked case report eligible for delivery');
    rejects(fn()=>kussCaseDeliveryFiles('case-a',['foreign'],'7'), 'Foreign attachment blocked before delivery');
    rejects(fn()=>kussCaseDeliveryFiles('case-a',['metadata'],'7'), 'Internal case metadata cannot be sent');
    rejects(fn()=>kussCaseDeliveryFiles('case-a',['report'],'8'), 'Linked case cannot be sent to a different KUSS job');
} finally {
    if (is_file($testRoot.'/objects/metadata')) unlink($testRoot.'/objects/metadata');
    rmdir($testRoot.'/objects');
    if (is_file($testRoot.'/index.sqlite')) unlink($testRoot.'/index.sqlite');
    rmdir($testRoot);
}
echo "KUSS API tests passed\n";
