<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/oauth/lib.php';
commonHeaders();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') apiError(405, 'GET erforderlich.');
$user = requireAuth();
$defaultInstallUrl = 'https://chatgpt.com/plugins/plugin_asdk_app_6a8c33323de88191aedfd48d839d6e1c';
$configuredUrl = static function (string $key, string $fallback): string {
    $url = trim(env($key, ''));
    if (!str_starts_with($url, 'https://chatgpt.com/') || str_contains($url, 'Plugin_636243ee5d9481919ece3f9a5af9adc3')) return $fallback;
    return $url;
};
$installUrl = $configuredUrl('SV_CHATGPT_PLUGIN_INSTALL_URL', $defaultInstallUrl);
$launchUrl = $configuredUrl('SV_CHATGPT_PLUGIN_LAUNCH_URL', $installUrl);
$email = strtolower(trim((string)($user['email'] ?? '')));
$driveOnly = in_array($email, ['ks@sv-schuett.eu', 'ws@sv-schuett.eu'], true);
$required = !$driveOnly && (($user['role'] ?? '') !== 'pruefer'
    || in_array($email, ['cw@sv-schuett.eu', 'cw@sv-netzwerk.eu', 'ms@sv-schuett.eu'], true));
$connected = false;
if ($required) {
    oauthSchema();
    $stmt = db()->prepare('SELECT COUNT(*) FROM oauth_refresh_tokens WHERE user_id=:user AND client_id=:client AND resource_uri=:resource AND revoked_at IS NULL AND expires_at>UTC_TIMESTAMP()');
    $stmt->execute([
        ':user'=>(int)$user['id'],
        ':client'=>trim(env('SV_CHATGPT_PLUGIN_CLIENT_ID', '')) ?: SV_CHATGPT_WORKSPACE_CLIENT_ID,
        ':resource'=>SV_MCP_RESOURCE,
    ]);
    $connected = (int)$stmt->fetchColumn() > 0;
}
header('Cache-Control: no-store');
apiJson([
    'ok'=>true,
    'required'=>$required,
    'shared_account'=>false,
    'plugin_name'=>'SV-Netzwerk Fallbearbeitung',
    'connected'=>$connected,
    'install_url'=>$installUrl,
    'launch_url'=>$launchUrl,
]);
