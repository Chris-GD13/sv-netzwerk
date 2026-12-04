<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/case-search.php';
require_once __DIR__ . '/case-upload-ignore.php';
require_once __DIR__ . '/kva-contact-merge.php';
require_once __DIR__ . '/kva-contact-persistence.php';
require_once __DIR__ . '/profile-routing.php';
require_once __DIR__ . '/ionos-storage.php';
require_once __DIR__ . '/claimsforce-source-refresh-core.php';
require_once __DIR__ . '/notes-import-core.php';
require_once __DIR__ . '/case-identity.php';
require_once __DIR__ . '/kuss-core.php';
require_once __DIR__ . '/kuss-import-core.php';
require_once __DIR__ . '/kuss-case-delivery.php';
require_once __DIR__ . '/services/RuleDriveRead.php';
commonHeaders();
$user = requireAuth();
if (!in_array($user['role'], ['administrator','projektleiter','pruefer','sachverstaendiger'], true)) {
    apiError(403, 'Keine Berechtigung.');
}

// The portal administrator account is the explicitly designated Drive operator.
// Limit this mapping to this integration so the general role/profile rules stay intact.
if (strtolower(trim((string)($user['email'] ?? ''))) === 'info@sv-netzwerk.eu') {
    $user['svnet_expert_profile'] = 'christian';
}

const DEFAULT_CASES_FOLDER_ID = '1dqdQkccdGLuo8ijKerGgYdmNO2cBtD4P';
const DEFAULT_KNOWLEDGE_FOLDER_ID = '1QeJ4Dz6Upg_W5rahWmKE_7KbC4MMgSGe';
const DEFAULT_BLANCO_FOLDER_ID = '1_3p6moLBt3cD5Gzy9jvPw3BXpqnAvl2k';
const CASE_META_NAME = '00_Falldaten.json';

$action = (string)($_GET['action'] ?? 'status');

function gdSupportedExpertKeys():array{return svnetSupportedProfiles();}
function gdIsSusanne(array $user):bool{return svnetIsBackofficeUser($user);}
function gdExpertIdentity(string $key,array $backoffice):array{return svnetExpertIdentity($key,$backoffice);}
function gdClaimsProfile(array $user):string{return svnetUserProfile($user);}

$portalUser=$user;
$isBackoffice=gdIsSusanne($portalUser);
$claimsProfile=gdClaimsProfile($portalUser);
$requestedExpert=mb_strtolower(trim((string)($_SERVER['HTTP_X_SVNET_EXPERT_PROFILE']??'')),'UTF-8');
if($requestedExpert!==''&&!in_array($requestedExpert,gdSupportedExpertKeys(),true))apiError(400,'Unbekanntes Importprofil.');
if($requestedExpert!==''&&(!in_array($requestedExpert,svnetAccessibleCaseProfiles($portalUser),true)||($requestedExpert==='jens'&&svnetSelectedProfile($portalUser)!=='christian')))apiError(403,'Das angeforderte Importprofil ist für diesen Benutzer nicht freigegeben.');
if($isBackoffice&&$action==='select_expert'){
    if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');
    $body=requestBody();$expert=mb_strtolower(trim((string)($body['expert']??'')),'UTF-8');
    if($expert!=='christian')apiError(403,'Dieses Bearbeiterprofil ist nicht freigegeben.');
    $_SESSION['svnet_selected_expert']=$expert;
    apiJson(['ok'=>true,'expert'=>$expert]);
}
$selectedExpert='';
if($isBackoffice){
    if($requestedExpert!=='')$selectedExpert=$requestedExpert==='jens'?'christian':$requestedExpert;
    else{
        $storedExpert=(string)($_SESSION['svnet_selected_expert']??'');
        try{$storedExpert=svnetSelectedProfile($portalUser,$storedExpert);}
        catch(InvalidArgumentException){
            unset($_SESSION['svnet_selected_expert']);
            apiError(409,'Das gespeicherte Bearbeiterprofil ist ungültig. Bitte ein Profil neu auswählen.');
        }
        $selectedExpert=$storedExpert;
    }
}
if($isBackoffice)$user=gdExpertIdentity($selectedExpert,$portalUser);
if($requestedExpert==='jens'){
    $user=array_merge($portalUser,['email'=>'jens@profile.sv-netzwerk','full_name'=>'Jens Maurer','svnet_expert_profile'=>'jens','svnet_source_import'=>true]);
}

function gdEnsureSettingsTable():void{
    db()->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(190) PRIMARY KEY,
        setting_value MEDIUMTEXT NULL,
        updated_at DATETIME NOT NULL,
        updated_by VARCHAR(190) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
function gdSettingGet(string $key, string $default=''): string {
    try {
        gdEnsureSettingsTable();
        $stmt=db()->prepare('SELECT setting_value FROM app_settings WHERE setting_key=:k LIMIT 1');
        $stmt->execute([':k'=>$key]);
        $value=$stmt->fetchColumn();
        return $value===false ? $default : (string)$value;
    } catch(Throwable $e) {
        error_log('[google-drive-sync] setting read failed: '.$e->getMessage());
        return $default;
    }
}
function gdOauthConfigured(string $key, string $fallback = ''): string {
    // The deployment keeps the shared config.php in place. Support older
    // portal configs that do not yet expose envConfigured().
    if (function_exists('envConfigured')) return envConfigured($key, $fallback);
    $value = function_exists('env') ? env($key, '') : (getenv($key) ?: '');
    $value = trim((string)$value);
    return $value !== '' ? $value : trim($fallback);
}
function gdStatusCacheRead(string$key):?array{try{gdEnsureSettingsTable();$s=db()->prepare("SELECT setting_value FROM app_settings WHERE setting_key=:k AND updated_at>=DATE_SUB(NOW(),INTERVAL 45 SECOND) LIMIT 1");$s->execute([':k'=>$key]);$value=$s->fetchColumn();if($value===false)return null;$data=json_decode((string)$value,true);return is_array($data)?$data:null;}catch(Throwable){return null;}}
function gdStatusCacheWrite(string$key,array$value,array$user):void{try{gdEnsureSettingsTable();$s=db()->prepare('INSERT INTO app_settings(setting_key,setting_value,updated_at,updated_by) VALUES(:k,:v,NOW(),:u) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by)');$s->execute([':k'=>$key,':v'=>json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),':u'=>(string)($user['email']??'')]);}catch(Throwable){}}

function gdB64url(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }

function gdAccessToken(): string {
    static $token = null;
    if ($token !== null) return $token;
    $serviceJson = trim(env('GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON', ''));
    if ($serviceJson !== '') {
        if (!str_starts_with($serviceJson, '{')) {
            $decoded = base64_decode($serviceJson, true);
            if ($decoded !== false) $serviceJson = $decoded;
        }
        $svc = json_decode($serviceJson, true);
        if (is_array($svc) && !empty($svc['client_email']) && !empty($svc['private_key'])) {
            $now = time();
            $header = gdB64url(json_encode(['alg'=>'RS256','typ'=>'JWT'], JSON_UNESCAPED_SLASHES));
            $claims = gdB64url(json_encode(['iss'=>$svc['client_email'],'scope'=>'https://www.googleapis.com/auth/drive','aud'=>'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now + 3500], JSON_UNESCAPED_SLASHES));
            $input = $header . '.' . $claims;$signature='';
            if (!openssl_sign($input, $signature, $svc['private_key'], OPENSSL_ALGO_SHA256)) apiError(503, 'Google-Drive-Servicekonto konnte nicht signieren.');
            $jwt=$input.'.'.gdB64url($signature);
            $resp=gdHttp('POST','https://oauth2.googleapis.com/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt]),false);
            $body=json_decode($resp['body'],true);
            if ($resp['status']===200 && !empty($body['access_token'])) return $token=(string)$body['access_token'];
        }
    }
    $clientId=gdOauthConfigured('GOOGLE_DRIVE_CLIENT_ID',gdSettingGet('google_drive_client_id'));
    $clientSecret=gdOauthConfigured('GOOGLE_DRIVE_CLIENT_SECRET',gdSettingGet('google_drive_client_secret'));
    $refreshToken=svRuleRefreshToken();
    if ($clientId!=='' && $clientSecret!=='' && $refreshToken!=='') {
        $resp=gdHttp('POST','https://oauth2.googleapis.com/token',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['client_id'=>$clientId,'client_secret'=>$clientSecret,'refresh_token'=>$refreshToken,'grant_type'=>'refresh_token']),false);
        $body=json_decode($resp['body'],true);
        if ($resp['status']===200 && !empty($body['access_token'])) return $token=(string)$body['access_token'];
    }
    apiError(503, 'Google Drive ist serverseitig nicht konfiguriert. Bitte die Google-Drive-Zugangsdaten in der Portal-Konfiguration prüfen.');
}

function gdHttp(string $method,string $url,array $headers=[],?string $body=null,bool $auth=true): array {
    $local=ionosDriveRequest($method,$url,$headers,$body);
    if ($local!==null) return ['status'=>(int)$local['status'],'body'=>(string)$local['body']];
    if ($auth) $headers[]='Authorization: Bearer '.gdAccessToken();
    $ch=curl_init($url);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>12,CURLOPT_TIMEOUT=>90,CURLOPT_FOLLOWLOCATION=>true]);
    if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
    $response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$err=curl_error($ch);curl_close($ch);
    if ($response===false || $err!=='') apiError(503,'Google-Drive-Verbindung fehlgeschlagen: '.($err?:'unbekannter Fehler'));
    return ['status'=>$status,'body'=>(string)$response];
}
function gdApi(string $method,string $path,array $query=[],?array $json=null): array {$url='https://www.googleapis.com/drive/v3/'.ltrim($path,'/');$query+=['supportsAllDrives'=>'true'];if($query)$url.='?'.http_build_query($query);$headers=[];$body=null;if($json!==null){$headers[]='Content-Type: application/json; charset=utf-8';$body=json_encode($json,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}$resp=gdHttp($method,$url,$headers,$body,true);$data=json_decode($resp['body'],true);if($resp['status']<200||$resp['status']>=300)apiError(503,'Google-Drive-API-Fehler ('.$resp['status'].').');return is_array($data)?$data:[];}
function gdFolderId(string $kind): string {return match($kind){'cases'=>env('GOOGLE_DRIVE_CASES_FOLDER_ID',DEFAULT_CASES_FOLDER_ID),'knowledge'=>env('GOOGLE_DRIVE_KNOWLEDGE_FOLDER_ID',DEFAULT_KNOWLEDGE_FOLDER_ID),'blanco'=>env('GOOGLE_DRIVE_BLANCO_FOLDER_ID',DEFAULT_BLANCO_FOLDER_ID),default=>''};}
function gdEscape(string $v): string{return str_replace("'","\\'",$v);}function gdListChildren(string $parentId,?string $mime=null,int $limit=1000):array{$q="'".gdEscape($parentId)."' in parents and trashed=false";if($mime!==null)$q.=" and mimeType='".gdEscape($mime)."'";$out=[];$pageToken='';do{$query=['q'=>$q,'fields'=>'nextPageToken,files(id,name,mimeType,modifiedTime,createdTime,size,webViewLink,parents,appProperties)','pageSize'=>min(1000,$limit-count($out)),'orderBy'=>'name_natural'];if($pageToken!=='')$query['pageToken']=$pageToken;$data=gdApi('GET','files',$query);foreach(($data['files']??[])as$f)$out[]=$f;$pageToken=(string)($data['nextPageToken']??'');}while($pageToken!==''&&count($out)<$limit);return$out;}
function gdFileMeta(string $fileId):array{return gdApi('GET','files/'.rawurlencode($fileId),['fields'=>'id,name,mimeType,parents,trashed,modifiedTime,webViewLink']);}
function gdDownload(string $fileId):string{$resp=gdHttp('GET','https://www.googleapis.com/drive/v3/files/'.rawurlencode($fileId).'?alt=media&supportsAllDrives=true',[],null,true);if($resp['status']!==200)apiError(503,'Google-Drive-Datei konnte nicht geladen werden.');return$resp['body'];}
function gdCreateFolder(string $parentId,string $name):array{return gdApi('POST','files',['fields'=>'id,name,webViewLink'],['name'=>$name,'mimeType'=>'application/vnd.google-apps.folder','parents'=>[$parentId]]);}function gdFindChildByName(string $parentId,string $name):?array{$q="'".gdEscape($parentId)."' in parents and trashed=false and name='".gdEscape($name)."'";$data=gdApi('GET','files',['q'=>$q,'fields'=>'files(id,name,mimeType,modifiedTime,webViewLink)','pageSize'=>20]);return!empty($data['files'][0])?$data['files'][0]:null;}
function gdUserKey(array $user):string{return strtolower(trim((string)($user['email']??'')));}
function gdIsMarc(array $user):bool{$email=gdUserKey($user);$name=gdNormalize((string)($user['full_name']??''));return $email==='ms@sv-schuett.eu'||str_contains($name,'marc schuett');}
function gdIsHolger(array $user):bool{$email=gdUserKey($user);$name=gdNormalize((string)($user['full_name']??''));return $email==='hr@sv-schuett.eu'||str_contains($name,'holger roth');}
function gdUserCasesName(array $user):string{$name=trim((string)($user['full_name']??''));if($name===''){$local=explode('@',gdUserKey($user),2)[0]??'Benutzer';$name=preg_replace('/[^a-z0-9._-]+/i',' ',(string)$local)?:'Benutzer';}return'Schadenfälle '.$name;}
function gdUserCasesRoot(array $user,bool $sharedSource=false):array{
    $legacy=gdFolderId('cases');$profile=gdClaimsProfile($user);
    if($profile==='jens'&&!$sharedSource&&empty($user['svnet_source_import']))apiError(403,'Für den Maurer-Zugang sind keine Portal-Fälle freigegeben.');
    if($profile==='christian')return['id'=>$legacy,'name'=>svnetCasesFolderName($profile)];
    if(!in_array($profile,['holger','marc','jens'],true))apiError(409,'Für den angemeldeten Benutzer ist kein unterstütztes Bearbeiterprofil hinterlegt.');
    $meta=gdFileMeta($legacy);$parent=trim((string)(($meta['parents']??[])[0]??''));
    if($parent==='')apiError(503,'Der persönliche Schadenfälle-Ordner kann nicht angelegt werden: Übergeordneter Drive-Ordner fehlt.');
    $name=svnetCasesFolderName($profile);$folder=gdFindChildByName($parent,$name);
    if(!$folder||($folder['mimeType']??'')!=='application/vnd.google-apps.folder')$folder=gdCreateFolder($parent,$name);
    return['id'=>(string)$folder['id'],'name'=>$name];
}
function gdEnsureKnownCasesRoots():void{$legacy=gdFolderId('cases');$meta=gdFileMeta($legacy);$parent=trim((string)(($meta['parents']??[])[0]??''));if($parent==='')return;foreach(['Schadenfälle Holger Roth','Schadenfälle Marc Schütt','Schadenfälle Jens Maurer']as$name){$folder=gdFindChildByName($parent,$name);if(!$folder||($folder['mimeType']??'')!=='application/vnd.google-apps.folder')gdCreateFolder($parent,$name);}}
function gdAccessibleCaseRoots(array $user):array{
    if(svnetSelectedProfile($user)==='jens'&&empty($user['svnet_source_import']))apiError(403,'Für den Maurer-Zugang sind keine Portal-Fälle freigegeben.');
    static$cache=[];
    $key=gdUserKey($user).'|'.svnetSelectedProfile($user);
    if(isset($cache[$key]))return$cache[$key];
    $roots=[];
    foreach(svnetAccessibleCaseProfiles($user)as$profile){
        $identity=array_merge($user,['svnet_expert_profile'=>$profile]);
        $roots[$profile]=gdUserCasesRoot($identity,true);
    }
    return$cache[$key]=$roots;
}
function gdCaseRootProfile(array $folder,array $roots):string{
    foreach($roots as$profile=>$root){
        if(in_array((string)$root['id'],$folder['parents']??[],true))return(string)$profile;
    }
    return'';
}
function gdAccessibleCaseFolders(array $user):array{
    $folders=[];
    foreach(gdAccessibleCaseRoots($user)as$profile=>$root){
        foreach(gdListChildren((string)$root['id'],'application/vnd.google-apps.folder',1000)as$folder){
            $folder['case_profile']=$profile;
            $folders[(string)$folder['id']]=$folder;
        }
    }
    return array_values($folders);
}
function gdRegisterCaseOwner(string $id,array $user,array $meta=[]):void{
    $profile=gdCaseRootProfile(gdFileMeta($id),gdAccessibleCaseRoots($user));
    if($profile==='')apiError(403,'Dieser Schadenfall ist für diesen Zugang nicht freigegeben.');
    // Register the portfolio owner, never move Maurer ownership to the current actor.
    if($profile==='jens')$user=array_merge($user,['email'=>'jens@profile.sv-netzwerk','full_name'=>'Jens Maurer','svnet_expert_profile'=>'jens']);
    registerCaseFolderOwner($id,$user,$meta);
}
function gdCaseResultLabel(array $row,string $profile):array{
    $row['case_profile']=$profile;
    $row['source_label']=$profile==='jens'?'Maurer':'';
    if($profile==='jens')$row['name']=(string)($row['name']??'Versicherungsfall').' · Maurer';
    return$row;
}
function gdAssertCaseAccess(string $caseId,array $user):void{
    if($caseId==='')apiError(400,'Kein aktiver Fallordner.');
    $folder=gdFileMeta($caseId);
    if(($folder['mimeType']??'')!=='application/vnd.google-apps.folder'||gdCaseRootProfile($folder,gdAccessibleCaseRoots($user))==='')apiError(403,'Dieser Schadenfall gehört zu einem anderen Benutzer und darf nicht geöffnet oder verändert werden.');
    gdRegisterCaseOwner($caseId,$user,gdCaseMeta($caseId));
}
/** The dedicated note merge endpoint owns Claimsforce notes, including empty values. */
function gdUploadJson(string $parentId,string $name,array $payload):array {
    if($name!=='00_Falldaten.json')return gdUploadJsonUnlocked($parentId,$name,$payload);
    return ionosWithImportLock('case:'.$parentId,function()use($parentId,$name,$payload){
        $existing=gdFindChildByName($parentId,$name);
        if($existing){
            $current=json_decode(gdDownload((string)$existing['id']),true,512,JSON_THROW_ON_ERROR);
            if(array_key_exists('claimsforce_notizen',$current))$payload['claimsforce_notizen']=$current['claimsforce_notizen'];
            else unset($payload['claimsforce_notizen']);
        }else unset($payload['claimsforce_notizen']);
        return gdUploadJsonUnlocked($parentId,$name,$payload);
    });
}
function gdUploadJsonUnlocked(string $parentId,string $name,array $payload):array{$existing=gdFindChildByName($parentId,$name);$meta=['name'=>$name,'mimeType'=>'application/json'];if(!$existing)$meta['parents']=[$parentId];$boundary='svnet'.bin2hex(random_bytes(8));$body='--'.$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\r\n--".$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\r\n--".$boundary."--";$method=$existing?'PATCH':'POST';$url='https://www.googleapis.com/upload/drive/v3/files'.($existing?'/'.rawurlencode($existing['id']):'').'?uploadType=multipart&supportsAllDrives=true&fields=id,name,modifiedTime,webViewLink';$resp=gdHttp($method,$url,['Content-Type: multipart/related; boundary='.$boundary],$body,true);if($resp['status']<200||$resp['status']>=300)apiError(503,'Falldaten konnten nicht in Google Drive gespeichert werden.');return json_decode($resp['body'],true)?:[];}
function gdUploadBytes(string $parentId,string $name,string $mime,string $bytes):array{$meta=['name'=>$name,'mimeType'=>$mime,'parents'=>[$parentId]];$boundary='svnet'.bin2hex(random_bytes(8));$body='--'.$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\r\n--".$boundary."\r\nContent-Type: ".$mime."\r\n\r\n".$bytes."\r\n--".$boundary."--";$url='https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true&fields=id,name,mimeType,modifiedTime,webViewLink,webContentLink';$resp=gdHttp('POST',$url,['Content-Type: multipart/related; boundary='.$boundary],$body,true);if($resp['status']<200||$resp['status']>=300)apiError(503,'Dokument konnte nicht in Google Drive gespeichert werden.');return json_decode($resp['body'],true)?:[];}
function gdCaseFolders():array{return['01_Auftrag_Grundlagen','02_Fotos','03_Plaene_Technik','04_Rechnungen_KVA','05_Berichte_Nachtraege','06_Freigaben_Zahlungen','07_Korrespondenz','08_Abschluss'];}
function gdCaseCategory(string $name,string $mime=''):string{$n=gdNormalize($name);$extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));if(str_starts_with($mime,'image/')||preg_match('/\b(foto|fotos|bild|bilder|aufnahme|img|image)\b/u',$n))return'02_Fotos';if(preg_match('/\b(plan|plaene|zeichnung|technik|leckort|messprotokoll|trocknung|grundriss|statik)\b/u',$n))return'03_Plaene_Technik';if(preg_match('/\b(rechnung|abschlagsrechnung|teilrechnung|schlussrechnung|honorarrechnung|kva|kostenvoranschlag|kostenanschlag|schaetzung|angebot)\b/u',$n))return'04_Rechnungen_KVA';if(preg_match('/\b(abschluss|schlusserklaerung|schlussbericht|erledigt)\b/u',$n))return'08_Abschluss';if(preg_match('/\b(bericht|gutachten|nachtrag|stellungnahme|protokoll|dokumentenindex|rechnungsregister)\b/u',$n))return'05_Berichte_Nachtraege';if(preg_match('/\b(freigabe|zahlung|zahlungsbefuerwortung|vorauszahlung|abrechnung|entschaedigung)\b/u',$n))return'06_Freigaben_Zahlungen';if(in_array($extension,['msg','eml'],true)||preg_match('/\b(mail|email|e mail|brief|schreiben|korrespondenz|antwort|anfrage|rueckfrage)\b/u',$n)||in_array($mime,['message/rfc822','application/vnd.ms-outlook'],true))return'07_Korrespondenz';return'01_Auftrag_Grundlagen';}
function gdOriginalCaseName(string $name):string{return preg_replace('/^(?:Fallakte|Unterlage|Gutachten|KVA|Rechnung|Schriftverkehr|Mail)_\d{4}-\d{2}-\d{2}_\d{6}_(.+)$/u','$1',$name)??$name;}
function gdEnsureCaseFolder(string $caseId,string $name):array{$found=gdFindChildByName($caseId,$name);return$found&&($found['mimeType']??'')==='application/vnd.google-apps.folder'?$found:gdCreateFolder($caseId,$name);}
function gdExcludedCaseAsset(string $name,string $mime,string $bytes):?string{
    return caseUploadExcludedAsset($name,$mime,$bytes);
}
/** Manual uploads have no Claimsforce source identity. Never infer one from a name. */
function gdUploadCaseFile(string $folderId,string $name,string $mime,string $bytes,int $originalModified,?array $supportingIdentity=null,?array $supportingAccess=null):array {
    return ionosWithImportLock('case:'.$folderId,function()use($folderId,$name,$mime,$bytes,$originalModified,$supportingIdentity,$supportingAccess){
        $contextRecords=[];$category=gdCaseCategory($name,$mime);
        if($supportingIdentity!==null){
            if(!ionosStorageEnabled()||!is_array($supportingAccess['user']??null)||!is_string($supportingAccess['profile']??null))throw new RuntimeException('SUPPORTING_AUTHENTICATED_CONTEXT_REQUIRED');
            // Resolve ACL and case metadata INSIDE the shared case lock. Carry every
            // checked row through folder creation and final file publication CAS.
            $contextRecords=cfrSupportingContext($folderId,$supportingAccess['user'],$supportingAccess['profile'],$supportingIdentity);
            $target=gdFindChildByName($folderId,$category);
            if(!$target){
                $targetId='ionos_support_folder_'.hash('sha256',json_encode([$folderId,$category],JSON_THROW_ON_ERROR));
                $target=ionosWrite(['name'=>$category,'mimeType'=>'application/vnd.google-apps.folder','parents'=>[$folderId]],null,$targetId,['id'=>$targetId,'allowCreate'=>true,'rowFingerprint'=>ionosRowFingerprint(null),'sha256'=>null,'contextRecords'=>$contextRecords]);
            }
            if(($target['mimeType']??null)!=='application/vnd.google-apps.folder')throw new RuntimeException('SOURCE_FOLDER_MISMATCH');
            $contextRecords=array_merge($contextRecords,cfrFolderContext((string)$target['id'],$folderId));
        }else $target=gdEnsureCaseFolder($folderId,$category);
        $targetId=(string)$target['id'];
        $sha=hash('sha256',$bytes);
        foreach(gdListChildren($targetId,null,1000)as$item){
            if((string)($item['name']??'')!==$name||(int)($item['size']??-1)!==strlen($bytes))continue;
            if($supportingIdentity!==null&&(($item['appProperties']['svClaimsSupporting']??null)!=='1'||($item['appProperties']['svClaimsClaimId']??null)!==$supportingIdentity['claimId']||($item['appProperties']['svClaimsProfile']??null)!==$supportingIdentity['profile']))continue;
            // Read actual content: old timestamps and cached checksums do not prove equality.
            if(hash_equals($sha,hash('sha256',gdDownload((string)$item['id']))))return ['duplicate'=>true,'category'=>$category,'file'=>$item];
        }
        $meta=['name'=>$name,'mimeType'=>$mime,'parents'=>[$targetId],'appProperties'=>['svOriginalModified'=>(string)$originalModified,'svContentSha256'=>$sha]];
        if($supportingIdentity!==null)$meta['appProperties']+=['svClaimsSupporting'=>'1','svClaimsClaimId'=>$supportingIdentity['claimId'],'svClaimsProfile'=>$supportingIdentity['profile']];
        if(ionosStorageEnabled()){
            $id='ionos_upload_'.hash('sha256',json_encode([$folderId,$targetId,$name,$sha,$supportingIdentity],JSON_THROW_ON_ERROR));
            $row=ionosRow($id);
            if($row!==null)throw new RuntimeException('UPLOAD_IDENTITY_CONFLICT');
            $file=ionosWrite($meta,$bytes,$id,['id'=>$id,'allowCreate'=>true,'rowFingerprint'=>ionosRowFingerprint(null),'sha256'=>null,'contextRecords'=>$contextRecords]);
        }else{
            $boundary='svnet'.bin2hex(random_bytes(8));
            $body='--'.$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n".json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\r\n--".$boundary."\r\nContent-Type: ".$mime."\r\n\r\n".$bytes."\r\n--".$boundary.'--';
            $resp=gdHttp('POST','https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true&fields=id,name,mimeType,size,modifiedTime,appProperties',['Content-Type: multipart/related; boundary='.$boundary],$body,true);
            if($resp['status']<200||$resp['status']>=300)throw new RuntimeException('UPLOAD_STORAGE_UNAVAILABLE');
            $file=json_decode($resp['body'],true,512,JSON_THROW_ON_ERROR);
        }
        if(empty($file['id'])||!hash_equals($sha,hash('sha256',gdDownload((string)$file['id']))))throw new RuntimeException('UPLOAD_READBACK_MISMATCH');
        return ['duplicate'=>false,'category'=>$category,'file'=>$file];
    });
}
function gdOrganizeCase(string $caseId):array{$folders=[];foreach(gdCaseFolders()as$name){$f=gdEnsureCaseFolder($caseId,$name);$folders[$name]=(string)$f['id'];}$moved=0;$ignored=0;foreach(gdListChildren($caseId,null,1000)as$file){if(($file['mimeType']??'')==='application/vnd.google-apps.folder'||in_array((string)($file['name']??''),[CASE_META_NAME,'00_FALLINDEX.md'],true)){$ignored++;continue;}$oldName=(string)($file['name']??'');$name=gdOriginalCaseName($oldName);$category=gdCaseCategory($name,(string)($file['mimeType']??''));$id=(string)($file['id']??'');if($id==='')continue;$query=['addParents'=>$folders[$category],'removeParents'=>$caseId,'fields'=>'id,name,parents'];$body=$name!==$oldName?['name'=>$name]:null;gdApi('PATCH','files/'.rawurlencode($id),$query,$body);$moved++;}return['moved'=>$moved,'ignored'=>$ignored];}
function gdEnsureCaseExcelForms(string $folderId):array{$templates=gdListChildren(gdFolderId('blanco'),null,1000);$wanted=['Schlusserklärung.xlsm'=>'00_Original_Schlusserklärung.xlsm','Zahlungsbefürwortung.xlsm'=>'00_Original_Zahlungsbefürwortung.xlsm'];$result=[];foreach($wanted as$templateName=>$caseName){$existing=gdFindChildByName($folderId,$caseName);if($existing){$result[]=$existing;continue;}$template=null;foreach($templates as$item)if(strcasecmp((string)($item['name']??''),$templateName)===0){$template=$item;break;}if(!$template)apiError(503,'Excel-Originalformular nicht gefunden: '.$templateName);$result[]=gdUploadBytes($folderId,$caseName,'application/vnd.ms-excel.sheet.macroenabled.12',gdDownload((string)$template['id']));}return$result;}
function gdNormalize(string $s):string{return caseSearchNormalize($s);}function gdCaseMeta(string $folderId):array{$metaFile=gdFindChildByName($folderId,CASE_META_NAME);if(!$metaFile)return[];$data=json_decode(gdDownload((string)$metaFile['id']),true);return is_array($data)?$data:[];}function gdCaseName(array $d):string{$parts=[];foreach(['schaden_nr','vn_objekt','ort']as$key){$v=trim((string)($d[$key]??''));if($v!=='')$parts[]=$v;}$name=implode(' - ',$parts);return$name!==''?mb_substr($name,0,180):'Versicherungsfall '.date('Y-m-d H-i');}function gdH(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}function gdSafeName(string $v):string{$v=preg_replace('/[^A-Za-z0-9ÄÖÜäöüß._-]+/u','-',trim($v))??'';return trim($v,'-_.')?:'Fall';}
function gdSearchMetadataFiles(string $query,int $limit=40):array{$tokens=preg_split('/\s+/u',trim($query))?:[];$tokens=array_slice(array_values(array_filter(array_map(static fn(string $v):string=>trim($v," \t\n\r\0\x0B,.;:!?()[]{}\""),$tokens),static fn(string $v):bool=>mb_strlen($v)>=2)),0,4);if(!$tokens)return[];$q="name='".gdEscape(CASE_META_NAME)."' and trashed=false";foreach($tokens as$token)$q.=" and fullText contains '".gdEscape($token)."'";$data=gdApi('GET','files',['q'=>$q,'fields'=>'files(id,name,parents,modifiedTime)','pageSize'=>min(100,$limit)]);return is_array($data['files']??null)?$data['files']:[];}
function gdSortCaseSearchRows(array$rows,string$query,int$limit):array{usort($rows,static function(array$a,array$b)use($query):int{$score=caseSearchScore((string)($b['_search_text']??caseSearchText($b['meta']??[],(string)($b['name']??''))),$query)<=>caseSearchScore((string)($a['_search_text']??caseSearchText($a['meta']??[],(string)($a['name']??''))),$query);return$score!==0?$score:strcmp((string)($b['modifiedTime']??''),(string)($a['modifiedTime']??''));});$rows=array_slice($rows,0,$limit);foreach($rows as&$row)unset($row['_search_text']);unset($row);return$rows;}
/** Second pass for name/address reconciliation when the all-terms search has no hit. */
function gdReconcileCaseSearch(array$user,string$query,int$limit=30):array{
    $terms=caseSearchTerms($query); if(!$terms)return[];
    $rows=[];
    foreach($terms as$term){
        if(mb_strlen($term,'UTF-8')<2)continue;
        try{foreach(gdFastCaseSearch($user,$term,100)as$row){$id=(string)($row['id']??'');if($id!=='')$rows[$id]=$row;}}
        catch(Throwable){continue;}
    }
    $ranked=[];
    foreach($rows as$row){
        $text=(string)($row['_search_text']??caseSearchText((array)($row['meta']??[]),(string)($row['name']??'')));
        $matched=0; foreach($terms as$term)if(str_contains($text,$term))$matched++;
        if($matched===0)continue;
        $row['_search_text']=$text; $row['_reconcile_score']=$matched*100+caseSearchScore($text,$query);
        $ranked[]=$row;
    }
    usort($ranked,static fn(array$a,array$b):int=>(int)($b['_reconcile_score']??0)<=>(int)($a['_reconcile_score']??0));
    foreach($ranked as&$row){unset($row['_search_text'],$row['_reconcile_score']);} unset($row);
    return array_slice($ranked,0,$limit);
}
function gdFastCaseSearch(array $user,string $query,int $limit=30):array{$normalized=gdNormalize($query);if($normalized==='')return[];$roots=gdAccessibleCaseRoots($user);$indexed=searchCaseFolderIndex($user,$query,$limit);if($indexed){$valid=[];foreach($indexed as$row){$folderId=trim((string)($row['id']??''));if($folderId==='')continue;try{$folder=gdFileMeta($folderId);if(($folder['mimeType']??'')==='application/vnd.google-apps.folder'&&gdCaseRootProfile($folder,$roots)!=='')$valid[]=gdCaseResultLabel($row,gdCaseRootProfile($folder,$roots));}catch(Throwable){continue;}}if($valid)return gdSortCaseSearchRows(caseSearchHydrateExactRows($valid,$query,'gdCaseMeta'),$query,$limit);}$results=[];$folders=gdAccessibleCaseFolders($user);foreach($folders as$folder){$id=(string)($folder['id']??'');if($id===''||!caseSearchMatches(gdNormalize((string)($folder['name']??'')),$query))continue;gdRegisterCaseOwner($id,$user);$results[$id]=['id'=>$id,'name'=>(string)($folder['name']??''),'modifiedTime'=>$folder['modifiedTime']??null,'webViewLink'=>$folder['webViewLink']??null,'meta'=>[],'_search_text'=>gdNormalize((string)($folder['name']??''))];}foreach(gdSearchMetadataFiles($query,$limit)as$metaFile){$folderId=trim((string)(($metaFile['parents']??[])[0]??''));if($folderId===''||isset($results[$folderId]))continue;try{$folder=gdFileMeta($folderId);if(($folder['mimeType']??'')!=='application/vnd.google-apps.folder'||gdCaseRootProfile($folder,$roots)==='')continue;$meta=json_decode(gdDownload((string)$metaFile['id']),true);if(!is_array($meta))continue;$searchText=caseSearchText($meta,(string)($folder['name']??''));if(!caseSearchMatches($searchText,$query))continue;gdRegisterCaseOwner($folderId,$user,$meta);$results[$folderId]=['id'=>$folderId,'name'=>(string)($folder['name']??''),'modifiedTime'=>$folder['modifiedTime']??null,'webViewLink'=>$folder['webViewLink']??null,'meta'=>$meta,'_search_text'=>$searchText];}catch(Throwable){continue;}}foreach($results as$id=>&$row){$row=gdCaseResultLabel($row,gdCaseRootProfile(gdFileMeta((string)$id),$roots));}unset($row);return gdSortCaseSearchRows(array_values($results),$query,$limit);}
function gdIncomingPhoneSearch(array$user,string$number,int$limit=10):array{$key=casePhoneKey($number);if(strlen($key)<6)return[];$indexed=searchCasePhoneIndex($user,$number,$limit);$roots=gdAccessibleCaseRoots($user);if($indexed){$valid=[];foreach($indexed as$row){$folder=gdFileMeta((string)$row['id']);$profile=gdCaseRootProfile($folder,$roots);if($profile!=='')$valid[]=gdCaseResultLabel($row,$profile);}if($valid)return$valid;}$candidates=[];foreach(array_unique([substr($key,-7),substr($key,-4),substr($key,-2)])as$needle){if(strlen($needle)<2)continue;foreach(gdSearchMetadataFiles($needle,100)as$file)$candidates[(string)($file['id']??'')]=$file;}$results=[];foreach($candidates as$metaFile){$folderId=trim((string)(($metaFile['parents']??[])[0]??''));if($folderId==='')continue;try{$folder=gdFileMeta($folderId);if(($folder['mimeType']??'')!=='application/vnd.google-apps.folder'||gdCaseRootProfile($folder,$roots)==='')continue;$meta=json_decode(gdDownload((string)$metaFile['id']),true);if(!is_array($meta)||!casePhoneMatches($meta,$number))continue;gdRegisterCaseOwner($folderId,$user,$meta);$results[]=['id'=>$folderId,'name'=>(string)($folder['name']??''),'modifiedTime'=>$folder['modifiedTime']??null,'webViewLink'=>$folder['webViewLink']??null,'meta'=>$meta];if(count($results)>=$limit)break;}catch(Throwable){continue;}}foreach($results as&$row)$row=gdCaseResultLabel($row,gdCaseRootProfile(gdFileMeta((string)$row['id']),$roots));unset($row);return$results;}
function gfOutputTitle(string $key):string{return match($key){'erstbericht'=>'Erstbericht','schadenprotokoll'=>'Schadenprotokoll','schlusserklaerung'=>'Schlusserklärung','zahlungsbefuerwortung'=>'Zahlungsbefürwortung','nachtrag_stellungnahme'=>'Nachtrag-Stellungnahme','zwischenbericht'=>'Zwischenbericht','schlussbericht'=>'Schlussbericht','vorauszahlung'=>'Vorauszahlung-Freigabe','query_form'=>'Rückfrageformular',default=>'Dokument'};}
function gfSections(string $key):array{return match($key){'erstbericht'=>['Versicherungsverhältnisse','Risikoverhältnisse','Schadenhergang / Schadenursache','Polizeiliche / behördliche Ermittlungen','Ersatzpflicht / Deckung','Schadenumfang','Reserve und Schadenhöhe','Schadenabwicklung','Teilzahlung / Vorauszahlung','Regress'],'schadenprotokoll'=>['Schadenort und Besichtigungsdaten','Anwesende Personen','Schadenhergang','Festgestelltes Schadenbild','Ursache','Betroffene Bereiche / Sachen','Sofortmaßnahmen','Unterlagen / Belege','Erklärungen des Versicherungsnehmers','Unterschriften / Vermerk'],'schlusserklaerung'=>['Schadenermittlung','Einzelmengen und Positionen','Abzüge / Selbstbehalt','Bereits geleistete Zahlungen','Entschädigungsbetrag','Restreserve','Erklärung / Unterschrift'],'zahlungsbefuerwortung'=>['Zahlungsempfänger','Betrag','Zahlungsgrund','Geprüfte Unterlagen','Bereits geleistete Zahlungen','Restreserve','Befürwortung'],'nachtrag_stellungnahme'=>['Bezug / bisheriger Prüfstand','Neu vorliegende Unterlage / Gutachten','Bisherige Zweifel / offene Punkte','Neue fachliche Feststellungen','Bewertung des Kostenvoranschlags','Entscheidung / Empfehlung','Unterrichtung des Versicherungsnehmers durch die SV','Auswirkungen auf Schadenhöhe / Reserve','Weiteres Vorgehen'],'zwischenbericht'=>['Aktueller Sachstand','Neue Erkenntnisse','Deckung / Ersatzpflicht','Schadenentwicklung','Beleg- / Nachtragsprüfung','Reserve','Zahlungen','Regress','Weiteres Vorgehen'],'schlussbericht'=>['Abschließender Sachstand','Schadenursache','Ersatzpflicht / Deckung','Finale Schadenermittlung','Zahlungen','Reserveabschluss','Regressergebnis','Abschlussbewertung'],'vorauszahlung'=>['Zahlungsempfänger','Betrag','Begründung','Deckungs- / Haftungsstand','Bisherige Zahlungen','Restreserve','Freigabe'],'query_form'=>['Offener Punkt','Sachverhalt','Bisherige Feststellungen','Konkrete Rückfrage','Benötigte Entscheidung / Unterlage'],default=>['Sachverhalt','Feststellungen','Bewertung','Empfehlung']};}
function gfDocumentHtml(string $key,array $meta,array $order,string $userName):string{$title=gfOutputTitle($key);$schaden=(string)($meta['schaden_nr']??'');$vsnr=(string)($meta['versicherungsschein_nr']??'');$obj=(string)($meta['vn_objekt']??'');$ort=trim(((string)($meta['strasse']??'')).' '.((string)($meta['ort']??'')));$reserve=(string)($meta['reserve']??'');$instruction=(string)($order['instructions']??'');$work=(string)($order['work_mode']??'');$open=(string)($order['open_points']??'');$sections='';foreach(gfSections($key)as$s)$sections.='<h2>'.gdH($s).'</h2><p><em>Aus der Fallakte fachlich zu befüllen. Fehlende Angaben als offen kennzeichnen; keine Tatsachen erfinden.</em></p>';$generated=date('d.m.Y H:i');return'<!doctype html><html><head><meta charset="utf-8"><title>'.gdH($title).'</title><style>body{font-family:Arial,sans-serif;font-size:11pt;line-height:1.45;margin:2cm;color:#111}h1{font-size:18pt;margin-bottom:18px}h2{font-size:13pt;margin-top:22px;border-bottom:1px solid #bbb;padding-bottom:4px}table{border-collapse:collapse;width:100%;margin:12px 0 20px}td{border:1px solid #ccc;padding:6px;vertical-align:top}.label{font-weight:bold;width:30%}.note{background:#f3f6f8;padding:10px;border:1px solid #d6e0e7}.footer{margin-top:30px}</style></head><body><h1>'.gdH($title).'</h1><table><tr><td class="label">Schaden-Nr.</td><td>'.gdH($schaden).'</td></tr><tr><td class="label">Versicherungsschein-Nr.</td><td>'.gdH($vsnr).'</td></tr><tr><td class="label">VN / Objekt</td><td>'.gdH($obj).'</td></tr><tr><td class="label">Schadenort</td><td>'.gdH($ort).'</td></tr><tr><td class="label">Aktuelle Schadenhöhe / Reserve</td><td>'.gdH($reserve).'</td></tr></table><div class="note"><strong>Arbeitsauftrag</strong><br>'.nl2br(gdH($instruction?:'Kein zusätzlicher Freitext hinterlegt.')).'<br><br><strong>Bearbeitungsart:</strong> '.gdH($work).'<br><strong>Offene Punkte:</strong> '.gdH($open).'</div>'.$sections.'<div class="footer"><p>Erstellt am '.gdH($generated).' durch '.gdH($userName).'.</p><p>Christian Wächter<br>Sachverständiger &amp; Großschadenregulierer<br>DIN EN ISO/IEC 17024 zertifiziert<br>https://www.sv-netzwerk.eu/</p></div></body></html>';}

function gdPrivateRoot(array $user):array{$profile=gdClaimsProfile($user);if(!in_array($profile,['christian','marc'],true))apiError(403,'Für dieses Benutzerprofil sind keine Privataufträge freigegeben.');$legacy=gdFolderId('cases');$meta=gdFileMeta($legacy);$parent=(string)(($meta['parents']??[])[0]??'');if($parent==='')apiError(503,'Google-Drive-Ordner für Privataufträge fehlt.');$name=$profile==='marc'?'Privatgutachten Marc Schütt':'Privatgutachten Christian Wächter';$folder=gdFindChildByName($parent,$name);if(!$folder)$folder=gdCreateFolder($parent,$name);return['id'=>(string)$folder['id'],'name'=>$name];}
function gdPrivateTree(string $id,string $path=''):array{$out=[];foreach(gdListChildren($id,null,1000)as$f){$name=(string)($f['name']??'');$row=['id'=>(string)$f['id'],'name'=>$name,'path'=>ltrim($path.'/'.$name,'/'),'folder'=>($f['mimeType']??'')==='application/vnd.google-apps.folder','size'=>(int)($f['size']??0),'modified'=>(string)($f['modifiedTime']??'')];if($row['folder'])$row['children']=gdPrivateTree($row['id'],$row['path']);$out[]=$row;}usort($out,fn($a,$b)=>[$b['folder'],$a['name']]<=>[$b['folder'],$b['name']]);return$out;}
function gdPrivateFind(array $rows,string $id):?array{foreach($rows as$r){if((string)($r['id']??'')===$id)return$r;if(!empty($r['folder'])){if($x=gdPrivateFind((array)($r['children']??[]),$id))return$x;}}return null;}
function gdPrivateAssert(string $id,array $user):array{$root=gdPrivateRoot($user);if($id===$root['id'])return$root;$meta=gdFileMeta($id);if(!in_array($root['id'],$meta['parents']??[],true)){$tree=gdPrivateTree($root['id']);if(!gdPrivateFind($tree,$id))apiError(403,'Ordner gehört nicht zum eigenen Privatauftragsbereich.');}return$meta;}
if(gdClaimsProfile($user)==='jens'&&empty($user['svnet_source_import'])){
    if($action==='status')apiJson(['ok'=>true,'connected'=>true,'cached'=>false,'user_scope'=>hash('sha256',gdUserKey($user)),'backoffice'=>false,'selected_expert'=>'','claims_profile'=>'jens','claims_agent'=>false,'folders'=>['cases'=>['id'=>'','name'=>'','items'=>0]]]);
    if(in_array($action,['recent_cases','search_cases','incoming_phone'],true))apiJson(['ok'=>true,'results'=>[]]);
}
switch($action){
case'kuss_import':
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')apiError(405,'POST erforderlich.');
    if(isset($_SERVER['HTTP_ORIGIN'])&&$_SERVER['HTTP_ORIGIN']!=='https://www.sv-netzwerk.eu')apiError(403,'Ungültiger Ursprung.');
    $conn=kussConnection(db(),(int)$portalUser['id']); if($conn===null)apiError(409,'Für deine Anmeldung ist noch keine KUSS-API-Verbindung eingerichtet.');
    try{$token=kussDecrypt((string)$conn['token_ciphertext'],env('APP_SECRET'),(int)$portalUser['id']);$body=requestBody();$jobId=isset($body['job_id'])?kussIdentifier($body['job_id']):null;
        if($jobId!==null){
            if(!hash_equals((string)($_SESSION['kuss_csrf']??''),(string)($_SERVER['HTTP_X_KUSS_CSRF']??''))||empty($_SESSION['kuss_csrf']))apiError(403,'Sitzungsprüfung fehlgeschlagen.');
            $summary=ionosWithImportLock('kuss-import:'.$jobId,fn()=>kussImportJobs($user,$token,1,$jobId));
            if (!empty($summary['folder_id'])) {
                kussCaseDeliverySchema(db());
                $link = db()->prepare('INSERT INTO kuss_case_links(user_id,job_id,folder_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE folder_id=VALUES(folder_id)');
                $link->execute([(int)$portalUser['id'],$jobId,$summary['folder_id']]);
            }
        }else $summary=kussImportJobs($user,$token,(int)($body['pages']??2));
        apiJson(['ok'=>true,'summary'=>$summary]);}
    catch(InvalidArgumentException|RuntimeException $e){apiError($e->getCode()===502?502:409,$e->getMessage());}
    catch(Throwable $e){error_log('[kuss-import] '.$e->getMessage());apiError(503,'KUSS-Aufträge konnten nicht importiert werden.');}
case'merge_claimsforce_notes':
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')apiError(405,'POST erforderlich.');
    if(!ionosStorageEnabled())apiError(503,'NOTES_IONOS_STORAGE_REQUIRED');
    try{
        $body=requestBody();$folderId=trim((string)($body['folder_id']??''));$identity=$body['identity']??null;$notes=$body['notes']??null;
        if($folderId===''||!is_array($identity)||!is_array($notes))throw new InvalidArgumentException('NOTES_CONTEXT_REQUIRED');
        $profile=$requestedExpert!==''?$requestedExpert:$claimsProfile;
        $result=ionosWithImportLock('case:'.$folderId,function()use($folderId,$portalUser,$profile,$identity,$notes){
            $context=cfrAssertCaseAccessReadOnly($folderId,$portalUser,$profile);
            $q=ionosStorageDb()->prepare("SELECT id FROM items WHERE parent=? AND name='00_Falldaten.json' AND verified=1");$q->execute([$folderId]);$rows=$q->fetchAll();
            if(count($rows)!==1)throw new RuntimeException('NOTES_UNIQUE_CASE_METADATA_REQUIRED');
            $id=$rows[0]['id'];$pre=null;
            $read=function()use($id,&$pre,$context){
                $row=ionosRow($id);$bytes=ionosBytes($id);
                $pre=['id'=>$id,'rowFingerprint'=>ionosRowFingerprint($row),'sha256'=>hash('sha256',$bytes),'contextRecords'=>$context];
                return json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
            };
            $write=function(array $meta)use($id,&$pre){ionosWrite([],json_encode($meta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT),$id,$pre);};
            return cfnPersist($read,$write,$identity,$folderId,$profile,$notes);
        });
    }catch(InvalidArgumentException|JsonException $e){apiError(400,$e->getMessage());}
    catch(RuntimeException $e){apiError(str_contains($e->getMessage(),'ACCESS_DENIED')?403:409,$e->getMessage());}
    apiJson(['ok'=>true]+$result);

case'claimsforce_source_state':case'claimsforce_source_upload':cfrHandleRequest($action,$portalUser,$requestedExpert!==''?$requestedExpert:$claimsProfile);
case'private_list':$root=gdPrivateRoot($user);apiJson(['ok'=>true,'profile'=>gdClaimsProfile($user),'root'=>['id'=>$root['id'],'name'=>$root['name']],'items'=>gdPrivateTree($root['id'])]);
case'private_file':$root=gdPrivateRoot($user);$id=trim((string)($_GET['id']??''));$item=gdPrivateFind(gdPrivateTree($root['id']),$id);if(!$item||!empty($item['folder']))apiError(403,'Diese Datei gehört nicht zum eigenen Privatauftragsbereich.');$bytes=gdDownload($id);header('Content-Type: application/octet-stream');header('Content-Disposition: inline; filename="'.str_replace('"','',basename($item['name'])).'"');echo$bytes;exit;
case'private_create':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$root=gdPrivateRoot($user);$body=requestBody();$name=trim((string)($body['name']??''));if($name===''||preg_match('/[\\\/\x00-\x1F]/u',$name))apiError(400,'Bitte einen gültigen Auftragsnamen eingeben.');$created=gdCreateFolder($root['id'],mb_substr($name,0,180));foreach(['Auftrag','Angebot','Rechnungen','Gutachten','Dateien','Bilder','E-Mails','Eingang KI']as$sub)gdCreateFolder((string)$created['id'],$sub);apiJson(['ok'=>true,'item'=>$created]);
case'private_upload':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$folder=trim((string)($_POST['folder_id']??''));gdPrivateAssert($folder,$user);$f=$_FILES['file']??null;if(!is_array($f)||($f['error']??1)!==UPLOAD_ERR_OK)apiError(400,'Keine gültige Datei empfangen.');$bytes=file_get_contents((string)$f['tmp_name']);if($bytes===false)apiError(400,'Datei konnte nicht gelesen werden.');$name=basename((string)$f['name']);$mime=mime_content_type((string)$f['tmp_name'])?:'application/octet-stream';$saved=gdUploadBytes($folder,$name,$mime,$bytes);apiJson(['ok'=>true,'item'=>$saved]);
case'status':$statusKey='drive_status_profile_v7_'.hash('sha256',gdUserKey($portalUser).'|'.$claimsProfile.'|'.$selectedExpert);$cached=empty($_GET['refresh'])?gdStatusCacheRead($statusKey):null;if($cached!==null){$cached['cached']=true;apiJson($cached);}gdAccessToken();gdEnsureKnownCasesRoots();$caseRoot=gdUserCasesRoot($user);$counts=['cases'=>count(gdAccessibleCaseFolders($user)),'knowledge'=>count(gdListChildren(gdFolderId('knowledge'),null,1000)),'blanco'=>count(gdListChildren(gdFolderId('blanco'),null,1000))];$claimsAgent=svnetCanRunClaimsStation($portalUser);$status=['ok'=>true,'connected'=>true,'cached'=>false,'user_scope'=>hash('sha256',gdUserKey($user)),'backoffice'=>$isBackoffice,'selected_expert'=>$selectedExpert,'claims_profile'=>$claimsProfile,'claims_agent'=>$claimsAgent,'folders'=>['cases'=>['id'=>$caseRoot['id'],'name'=>$caseRoot['name'],'items'=>$counts['cases']],'knowledge'=>['id'=>gdFolderId('knowledge'),'name'=>'00_KI-Wissensbasis','items'=>$counts['knowledge']],'blanco'=>['id'=>gdFolderId('blanco'),'name'=>'SV-GF Fälle','items'=>$counts['blanco']]]];gdStatusCacheWrite($statusKey,$status,$portalUser);apiJson($status);
case'recent_cases':
  $caseRoot=gdUserCasesRoot($user);
  $folders=gdAccessibleCaseFolders($user);
  usort($folders,static fn(array $a,array $b):int=>strcmp((string)($b['modifiedTime']??''),(string)($a['modifiedTime']??'')));
  $results=[];
  foreach(array_slice($folders,0,10)as$folder){
    try{$meta=gdCaseMeta((string)$folder['id']);}catch(Throwable){$meta=[];}
    gdRegisterCaseOwner((string)$folder['id'],$user,$meta);
    $results[]=gdCaseResultLabel(['id'=>$folder['id'],'name'=>$folder['name'],'modifiedTime'=>$folder['modifiedTime']??null,'webViewLink'=>$folder['webViewLink']??null,'meta'=>$meta],(string)$folder['case_profile']);
  }
  apiJson(['ok'=>true,'results'=>$results]);
case'schedule_cases':
  $term=trim((string)($_GET['q']??''));
  $limit=max(1,min(120,(int)($_GET['limit']??30)));
  if($term!==''){
    $results=gdFastCaseSearch($user,$term,$limit);
    if(!$results)$results=gdReconcileCaseSearch($user,$term,$limit);
  }else{
    $folders=gdAccessibleCaseFolders($user);
    usort($folders,static fn(array $a,array $b):int=>strcmp((string)($b['modifiedTime']??''),(string)($a['modifiedTime']??'')));
    $results=[];
    foreach(array_slice($folders,0,$limit)as$folder){
      try{$meta=gdCaseMeta((string)$folder['id']);}catch(Throwable){$meta=[];}
      $results[]=gdCaseResultLabel(['id'=>$folder['id'],'name'=>$folder['name'],'modifiedTime'=>$folder['modifiedTime']??null,'webViewLink'=>$folder['webViewLink']??null,'meta'=>$meta],(string)$folder['case_profile']);
    }
  }
  $rows=[];
  $includeScheduled=(string)($_GET['include_scheduled']??'')==='1';
  foreach($results as$row){
    $meta=is_array($row['meta']??null)?$row['meta']:[];
    $sources=[];
    if(trim((string)($meta['claimsforce_claim_id']??''))!=='')$sources[]='Claimsforce';
    if(trim((string)($meta['rekon_task_id']??''))!=='')$sources[]='Rekon';
    // Terminplanung zeigt standardmäßig nur offene, eindeutig zugeordnete Fälle.
    // Vollständige Bestände bleiben für Diagnosezwecke mit include_scheduled=1 abrufbar.
    $claimsBucket=strtoupper(trim((string)($meta['claimsforce_bucket']??'')));
    $claimsOpen=$claimsBucket==='WITHOUT_APPOINTMENT';
    if(!$includeScheduled&&(!$sources||($meta['claimsforce_claim_id']??'')!==''&&!$claimsOpen||trim((string)($meta['claimsforce_termin']??''))!==''||trim((string)($meta['rekon_termin']??''))!==''))continue;
    $rows[]=['id'=>(string)($row['id']??''),'name'=>(string)($row['name']??''),'modifiedTime'=>$row['modifiedTime']??null,'meta'=>$meta,'case_profile'=>(string)($row['case_profile']??''),'source_labels'=>$sources,'source_ids'=>['claimsforce'=>(string)($meta['claimsforce_claim_id']??''),'rekon'=>(string)($meta['rekon_task_id']??'')]];
  }
  apiJson(['ok'=>true,'query'=>$term,'results'=>$rows,'profile'=>gdClaimsProfile($user),'backoffice'=>$isBackoffice,'selected_expert'=>$selectedExpert]);
case'search_cases':$term=trim((string)($_GET['q']??''));if(mb_strlen($term)<2)apiJson(['ok'=>true,'query'=>$term,'results'=>[]]);$results=gdFastCaseSearch($user,$term,30);if(!$results)$results=gdReconcileCaseSearch($user,$term,30);apiJson(['ok'=>true,'query'=>$term,'results'=>$results]);
case'incoming_phone':$number=trim((string)($_GET['number']??''));if(strlen(casePhoneKey($number))<6)apiError(400,'Keine gültige Anrufernummer übergeben.');apiJson(['ok'=>true,'number'=>$number,'results'=>gdIncomingPhoneSearch($user,$number,10)]);
case'save_phone_contact':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$body=requestBody();$folderId=caseIdentityResolve(trim((string)($body['folder_id']??'')));$number=mb_substr(trim((string)($body['number']??'')),0,100);$name=mb_substr(trim((string)($body['name']??'')),0,160);if(strlen(casePhoneKey($number))<6)apiError(400,'Keine gültige Rufnummer angegeben.');if($name==='')apiError(400,'Bitte einen Namen oder Ansprechpartner angeben.');gdAssertCaseAccess($folderId,$user);$meta=gdCaseMeta($folderId);$contacts=is_array($meta['telefonkontakte']??null)?$meta['telefonkontakte']:[];$updated=false;foreach($contacts as&$contact){if(!is_array($contact)||casePhoneKey((string)($contact['nummer']??''))!==casePhoneKey($number))continue;$contact=['name'=>$name,'nummer'=>$number];$updated=true;break;}unset($contact);if(!$updated)$contacts[]=['name'=>$name,'nummer'=>$number];$meta['telefonkontakte']=array_slice($contacts,-50);$meta['updated_at']=gmdate('c');$meta['updated_by']=$user['full_name']??($user['email']??'');gdRegisterCaseOwner($folderId,$user,$meta);gdUploadJson($folderId,CASE_META_NAME,$meta);apiJson(['ok'=>true,'folder_id'=>$folderId,'contact'=>['name'=>$name,'nummer'=>$number],'meta'=>$meta]);
case'load_case':$id=caseIdentityResolve(trim((string)($_GET['id']??'')));gdAssertCaseAccess($id,$user);apiJson(['ok'=>true,'case'=>['id'=>$id,'meta'=>gdCaseMeta($id),'files'=>gdListChildren($id,null,1000)]]);
case'case_excel_forms':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$body=requestBody();$folderId=caseIdentityResolve(trim((string)($body['folder_id']??'')));gdAssertCaseAccess($folderId,$user);$forms=gdEnsureCaseExcelForms($folderId);foreach($forms as&$form)$form['webViewLink']='/intern/api/case-file-browser.php?action=file&folder_id='.rawurlencode($folderId).'&file_id='.rawurlencode((string)($form['id']??''));unset($form);apiJson(['ok'=>true,'files'=>$forms]);
case'patch_case_contacts':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$body=requestBody();$folderId=caseIdentityResolve(trim((string)($body['folder_id']??'')));gdAssertCaseAccess($folderId,$user);$contacts=is_array($body['contacts']??null)?$body['contacts']:[];$source=mb_substr(basename((string)($body['source']??'KVA')),0,240);$quote=mb_substr(trim((string)($body['quote_number']??'')),0,120);$merged=kvaPersistCaseContacts(fn()=>gdCaseMeta($folderId),function(array$data)use($folderId,$user):void{$data['updated_at']=gmdate('c');$data['updated_by']=$user['full_name']??($user['email']??'');gdRegisterCaseOwner($folderId,$user,$data);gdUploadJson($folderId,CASE_META_NAME,$data);},$contacts,$source,$quote);apiJson(['ok'=>true,'folder_id'=>$folderId,'applied'=>$merged['applied'],'conflicts'=>$merged['conflicts'],'meta'=>$merged['case']]);
case'save_case':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');try{apiJson(caseIdentitySave($user,requestBody()));}catch(Throwable$e){apiError(409,$e->getMessage());}
case'merge_cases':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');try{apiJson(caseIdentityMerge($user,requestBody()));}catch(Throwable$e){apiError(409,$e->getMessage());}
case'upload_case_document':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$folderId=caseIdentityResolve(trim((string)($_POST['folder_id']??'')));gdAssertCaseAccess($folderId,$user);if(empty($_FILES['file']))apiError(400,'Keine Datei übergeben.');$f=$_FILES['file'];if(($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)apiError(400,'Datei konnte nicht hochgeladen werden.');$name=basename((string)($f['name']??'Unterlage'));$bytes=file_get_contents((string)$f['tmp_name']);if($bytes===false)apiError(400,'Datei konnte nicht gelesen werden.');$mime=mime_content_type((string)$f['tmp_name'])?:((string)($f['type']??'application/octet-stream'));$excludedReason=gdExcludedCaseAsset($name,$mime,$bytes);if($excludedReason!==null)apiJson(['ok'=>true,'excluded'=>true,'name'=>$name,'reason'=>$excludedReason,'file'=>null,'category'=>null,'duplicate'=>false]);$originalModified=max(0,(int)($_POST['last_modified']??0));try{$supportingIdentity=null;$supportingAccess=null;if(isset($_POST['supporting_identity'])){$supportingIdentity=json_decode((string)$_POST['supporting_identity'],true,512,JSON_THROW_ON_ERROR);if(!is_array($supportingIdentity)||($supportingIdentity['profile']??null)!==($requestedExpert!==''?$requestedExpert:$claimsProfile))throw new RuntimeException('SUPPORTING_SOURCE_CONTEXT_MISMATCH');cfrUuid((string)($supportingIdentity['claimId']??''));$supportingAccess=['user'=>$portalUser,'profile'=>$supportingIdentity['profile']];}$result=gdUploadCaseFile($folderId,$name,$mime,$bytes,$originalModified,$supportingIdentity,$supportingAccess);}catch(JsonException|InvalidArgumentException $e){apiError(400,$e->getMessage());}catch(RuntimeException $e){apiError(str_contains($e->getMessage(),'UNAVAILABLE')?503:409,$e->getMessage());}apiJson(['ok'=>true,'excluded'=>false,'file'=>$result['file'],'name'=>$name,'category'=>$result['category'],'duplicate'=>$result['duplicate']]);
case'organize_case_documents':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$body=requestBody();$folderId=caseIdentityResolve(trim((string)($body['folder_id']??'')));gdAssertCaseAccess($folderId,$user);apiJson(['ok'=>true,'folder_id'=>$folderId]+gdOrganizeCase($folderId));
case'organize_all_cases':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');@set_time_limit(90);$body=requestBody();$offset=max(0,(int)($body['offset']??0));$limit=min(10,max(1,(int)($body['limit']??3)));$caseRoot=gdUserCasesRoot($user);$allCases=gdListChildren($caseRoot['id'],'application/vnd.google-apps.folder',1000);$cases=array_slice($allCases,$offset,$limit);$summary=['cases'=>0,'moved'=>0,'ignored'=>0,'errors'=>[]];foreach($cases as$case){$id=(string)($case['id']??'');if($id==='')continue;try{$result=gdOrganizeCase($id);$summary['cases']++;$summary['moved']+=$result['moved'];$summary['ignored']+=$result['ignored'];}catch(Throwable$e){$summary['errors'][]=['case'=>(string)($case['name']??$id),'error'=>$e->getMessage()];}}$next=$offset+count($cases);apiJson(['ok'=>count($summary['errors'])===0,'next_offset'=>$next,'done'=>$next>=count($allCases),'total'=>count($allCases)]+$summary);
case'generate_documents':if($_SERVER['REQUEST_METHOD']!=='POST')apiError(405,'POST erforderlich.');$body=requestBody();$folderId=caseIdentityResolve(trim((string)($body['folder_id']??'')));$order=is_array($body['order']??null)?$body['order']:[];$outputs=array_values(array_filter(array_map('strval',is_array($order['outputs']??null)?$order['outputs']:[])));gdAssertCaseAccess($folderId,$user);if(!$outputs)apiError(400,'Keine Dokumente ausgewählt.');$allowed=['erstbericht','schadenprotokoll','schlusserklaerung','zahlungsbefuerwortung','nachtrag_stellungnahme','zwischenbericht','schlussbericht','vorauszahlung','query_form'];foreach($outputs as$o)if(!in_array($o,$allowed,true))apiError(400,'Unbekannter Dokumenttyp: '.$o);$meta=gdCaseMeta($folderId);if(!$meta)apiError(409,'Falldaten konnten nicht geladen werden.');$userName=(string)($user['full_name']??($user['email']??'Christian Wächter'));$stamp=date('Y-m-d_His');$casePart=gdSafeName((string)($meta['schaden_nr']??'Fall'));$created=[];foreach($outputs as$key){$title=gfOutputTitle($key);$name=$casePart.'_'.gdSafeName($title).'_'.$stamp.'.doc';$file=gdUploadBytes($folderId,$name,'application/msword',gfDocumentHtml($key,$meta,$order,$userName));$fileId=(string)($file['id']??'');$created[]=['id'=>$fileId,'name'=>$file['name']??$name,'webViewLink'=>'/intern/api/case-file-browser.php?action=file&folder_id='.rawurlencode($folderId).'&file_id='.rawurlencode($fileId),'webContentLink'=>null,'type'=>$key];}$order['generated_at']=gmdate('c');$order['generated_by']=$userName;$order['generated_files']=$created;gdUploadJson($folderId,'00_Dokumentauftrag_GF.json',$order);apiJson(['ok'=>true,'created'=>$created,'count'=>count($created)]);
case'sync_sources':$knowledge=gdListChildren(gdFolderId('knowledge'),null,1000);$blanco=gdListChildren(gdFolderId('blanco'),null,1000);$pick=function(array$items,array$needles):array{$out=[];foreach($items as$f){$n=gdNormalize((string)($f['name']??''));foreach($needles as$k=>$needle)if(str_contains($n,gdNormalize($needle))){$out[$k]=$f;break;}}return$out;};apiJson(['ok'=>true,'sources'=>['knowledge'=>$pick($knowledge,['master'=>'MASTER-ARBEITSSTANDARD','engel'=>'QS-Engel','gf_prompt'=>'Prompt GFGrossschaden','gf_richtlinien'=>'Zusammenfassung Richtlinien - SV GF-Schäden','erstbericht_anforderungen'=>'Groß TF SV Erstbericht Anforderungen Inhalt']),'blanco'=>$pick($blanco,['erstbericht'=>'Erstbericht','zwischenbericht'=>'Zwischenbericht','schlussbericht'=>'Schlussbericht','protokoll_gewerbe'=>'Schadenprotokoll_Gewerbe','protokoll_privat'=>'Schadenprotokoll_Privat','protokoll_frost'=>'Schadenprotokoll_Frost','schlusserklaerung_excel'=>'Schlusserklärung.xlsm','zahlungsbefuerwortung_excel'=>'Zahlungsbefürwortung.xlsm'])]]);
default:apiError(400,'Unbekannte Aktion.');}
