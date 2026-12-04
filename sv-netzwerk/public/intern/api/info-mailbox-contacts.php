<?php
declare(strict_types=1);

function infoMailboxMicrosoftJson(string $url, array $headers, ?array $form = null): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_HTTPHEADER=>$headers, CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6,
    ]);
    if ($form !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($form));
    $body = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $data = is_string($body) ? json_decode($body, true) : null;
    return [$status, is_array($data) ? $data : []];
}

function infoMailboxOutlookContacts(string $email, string $query): array
{
    $mailbox = $email === 'ws@sv-schuett.eu' ? 'ws@sv-schuett.eu' : 'cw@sv-schuett.eu';
    $tenant = env('MS_TENANT_ID');
    $client = env('MS_CLIENT_ID');
    $secret = env('MS_CLIENT_SECRET');
    if ($tenant === '' || $client === '' || $secret === '') return ['contacts'=>[], 'status'=>'unavailable'];

    [$status, $auth] = infoMailboxMicrosoftJson(msLoginBase().'/'.rawurlencode($tenant).'/oauth2/v2.0/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        ['client_id'=>$client,'client_secret'=>$secret,'scope'=>'https://graph.microsoft.com/.default','grant_type'=>'client_credentials']);
    if ($status !== 200 || empty($auth['access_token'])) return ['contacts'=>[], 'status'=>'unavailable'];

    $path = '/v1.0/users/'.rawurlencode($mailbox).'/contacts';
    $url = 'https://graph.microsoft.com'.$path.'?'.http_build_query(['$select'=>'displayName,emailAddresses','$top'=>100]);
    $contacts = [];
    $needle = mb_strtolower($query, 'UTF-8');
    $deadline = microtime(true) + 10;
    do {
        [$status, $data] = infoMailboxMicrosoftJson($url, ['Authorization: Bearer '.$auth['access_token']]);
        if ($status === 403) return ['contacts'=>[], 'status'=>'permission'];
        if ($status !== 200) return ['contacts'=>[], 'status'=>'unavailable'];
        foreach ($data['value'] ?? [] as $contact) {
            $name = (string)($contact['displayName'] ?? '');
            foreach ($contact['emailAddresses'] ?? [] as $item) {
                $address = (string)($item['address'] ?? '');
                if (filter_var($address, FILTER_VALIDATE_EMAIL)
                    && str_contains(mb_strtolower($name.' '.$address, 'UTF-8'), $needle)) {
                    $contacts[strtolower($address)] ??= ['address'=>$address,'name'=>$name];
                }
            }
        }
        $url = $data['@odata.nextLink'] ?? '';
        if (!is_string($url) || !str_starts_with($url, 'https://graph.microsoft.com'.$path.'?')) $url = '';
    } while ($url !== '' && count($contacts) < 12 && microtime(true) < $deadline);
    return ['contacts'=>array_slice(array_values($contacts), 0, 12), 'status'=>'connected'];
}
