import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const repo = resolve(root, '..');
const read = (path) => readFile(resolve(repo, path), 'utf8');

const manifest = JSON.parse(await read('plugins/sv-netzwerk-schadenberichte/.codex-plugin/plugin.json'));
const mcp = JSON.parse(await read('plugins/sv-netzwerk-schadenberichte/.mcp.json'));
assert.equal(manifest.interface.displayName, 'SV-Netzwerk Schadenberichte');
assert.equal(mcp.mcpServers['sv-netzwerk'].url, 'https://www.sv-netzwerk.eu/intern/mcp/');

const normal = await read('plugins/sv-netzwerk-schadenberichte/skills/schadenbericht/references/normaler-schadenbericht.md');
const ordered = [
  '**Risiko**',
  '**Schaden**',
  '**Ersatzpflicht**',
  '**Regress**',
  '**Obliegenheitsverletzungen**',
  '**Doppelversicherung**',
  '**Polizei**',
  '**Handlungsempfehlungen**',
];
let last = -1;
for (const heading of ordered) {
  const index = normal.indexOf(heading);
  assert.ok(index > last, `Berichtsreihenfolge verletzt bei ${heading}`);
  last = index;
}
assert.match(normal, /zuerst Versicherungsverhältnisse, danach Risikoverhältnisse/);
assert.match(normal, /zuerst Schadenhergang und Schadenursache/);
assert.match(normal, /keine freistehenden Kapitel `Schadenhöhe`, `Kalkulation`, `Abgeltung` oder `Reserve`/);

const svGf = await read('plugins/sv-netzwerk-schadenberichte/skills/schadenbericht/references/sv-gf-schaden.md');
assert.match(svGf, /normale Schadenbericht-Reihenfolge nicht verwenden/);
assert.match(svGf, /Engel-\/Originalvorlage/);

const onboardingApi = await read('sv-netzwerk/public/intern/api/chatgpt-onboarding.php');
assert.match(onboardingApi, /\$driveOnly = in_array\(\$email, \['ks@sv-schuett\.eu', 'ws@sv-schuett\.eu'\], true\)/);
assert.match(onboardingApi, /\$required = !\$driveOnly/);
assert.match(onboardingApi, /ms@sv-schuett\.eu/);
assert.match(onboardingApi, /'shared_account'=>false/);
assert.match(onboardingApi, /SV_CHATGPT_PLUGIN_INSTALL_URL/);
assert.match(onboardingApi, /SV_CHATGPT_PLUGIN_LAUNCH_URL/);
assert.match(onboardingApi, /plugins\/plugin_asdk_app_6a8c33323de88191aedfd48d839d6e1c/);
assert.match(onboardingApi, /user_id=:user AND client_id=:client AND resource_uri=:resource/);

const onboardingJs = await read('sv-netzwerk/public/intern/chatgpt-onboarding.js');
assert.doesNotMatch(onboardingJs, /\.zip|\.exe/i);
assert.match(onboardingJs, /Verbindung prüfen/);
assert.match(onboardingJs, /launchUrl = data\.launch_url/);
assert.match(onboardingJs, /!data\.required \|\| data\.connected/);
assert.doesNotMatch(onboardingJs, /Plugin_636243ee/);

const oauth = await read('sv-netzwerk/public/intern/oauth/token.php');
assert.match(oauth, /grant === 'refresh_token'/);
assert.match(oauth, /oauth_refresh_tokens/);

const apache = await read('sv-netzwerk/public/.htaccess');
assert.match(apache, /RewriteRule \^\\\.well-known\/oauth-protected-resource\$ \/\.well-known\/oauth-protected-resource\/index\.php \[END\]/);
assert.match(apache, /RewriteRule \^\\\.well-known\/oauth-authorization-server\$ \/\.well-known\/oauth-authorization-server\/index\.php \[END\]/);

const deployScope = await read('sv-netzwerk/scripts/prepare-deploy-scope.mjs');
assert.match(deployScope, /copyTree\('\.well-known'\)/);
assert.match(deployScope, /file\.startsWith\('\.well-known\/'\)/);

const portalWorkflow = await read('.github/workflows/deploy-portal.yml');
assert.match(portalWorkflow, /put dist\/\.htaccess -o \.htaccess/);
assert.match(portalWorkflow, /put dist\/\.well-known\/\.htaccess -o \.well-known\/\.htaccess/);
assert.match(portalWorkflow, /deploy-portal\/\.well-known\/oauth-protected-resource\/intern\/mcp\/index\.php/);

const wellKnownApache = await read('sv-netzwerk/public/.well-known/.htaccess');
assert.match(wellKnownApache, /DirectorySlash Off/);
assert.match(wellKnownApache, /RewriteRule \^oauth-protected-resource\/intern\/mcp\$/);

const mcpServer = await read('sv-netzwerk/public/intern/mcp/index.php');
const mcpDriveRead = await read('sv-netzwerk/public/intern/mcp/drive-read.php');
assert.match(mcpServer, /REQUEST_METHOD'\]\s*!==\s*'POST'\)\s*oauthChallenge\('cases:read cases:drafts\.write'\)/, 'MCP GET probe must return an OAuth challenge');
assert.match(mcpServer, /'name'=>'read_case_file'/);
assert.match(mcpServer, /requireCaseFolderAccess\(\$folder,\$user\)/);
assert.match(mcpServer, /mcpDriveFindCaseFile/);
assert.match(mcpDriveRead, /ionosStorageEnabled\(\)/, 'MCP case files must use the verified IONOS store');
assert.match(mcpDriveRead, /ionosBytes\(\$fileId\)/, 'MCP case downloads must read IONOS bytes');

const oauthRegistration = await read('sv-netzwerk/public/intern/oauth/register.php');
assert.match(oauthRegistration, /\['127\.0\.0\.1','localhost'\]/, 'Codex loopback callbacks must be explicitly allowlisted');
assert.match(oauthRegistration, /app\.langdock\.com.*api\/integrations\/9cb5dacd-d747-4cde-9cbb-686197f732fc\/callback/s, 'Langdock Claimsforce callback must be explicitly allowlisted');
assert.match(oauthRegistration, /\^\/callback\(\?:\/\[A-Za-z0-9_-\]\{12\}\)\?\$/, 'Codex callback path must remain narrowly constrained');
assert.match(mcpServer, /if \(!oauthBearerUserOrNull\('cases:read'\)\) oauthChallenge\('cases:read cases:drafts\.write'\)/);
assert.match(mcpServer, /resource_metadata="https:\/\/www\.sv-netzwerk\.eu\/\.well-known\/oauth-protected-resource\/intern\/mcp\/"/);

const oauthLib = await read('sv-netzwerk/public/intern/oauth/lib.php');
assert.match(oauthLib, /SV_CHATGPT_WORKSPACE_CLIENT_ID => \['SV-Netzwerk Fallbearbeitung', 'https:\/\/chatgpt\.com\/connector\/oauth\/Et01rNC46B9w'\]/);
assert.match(oauthLib, /REDIRECT_HTTP_AUTHORIZATION/, 'OAuth bearer fallback must support Apache CGI header forwarding');
assert.match(oauthLib, /getallheaders/, 'OAuth bearer parsing must support standard PHP request headers');
assert.match(oauthLib, /resource_metadata="https:\/\/www\.sv-netzwerk\.eu\/\.well-known\/oauth-protected-resource\/intern\/mcp\/"/);

const protectedResource = await read('sv-netzwerk/public/.well-known/oauth-protected-resource/intern/mcp/index.php');
assert.match(protectedResource, /'resource'=>'https:\/\/www\.sv-netzwerk\.eu\/intern\/mcp\/'/);

const portal = await read('sv-netzwerk/src/pages/intern/versicherungsfaelle/index.astro');
const caseReextract = await read('sv-netzwerk/public/intern/case-document-reextract.js');
assert.match(portal, /case-document-reextract\.js/);
assert.match(caseReextract, /Gespeicherte Unterlagen erneut einlesen/);
assert.match(caseReextract, /if\(!value\|\|String\(meta\[key\]\|\|''\)\.trim\(\)\)continue/, 'manual and previously stored fields must not be overwritten');
assert.match(caseReextract, /addEventListener\('change'.*extractFiles/s, 'uploads to existing cases must be extracted');
assert.match(portal, /Berichte, Formulare und Kalkulationen werden nacheinander im Portal erstellt/);
assert.match(portal, /Jetzt in Work bearbeiten/);
assert.match(portal, /id="vf-work-prompt"[^>]+readonly/);
assert.match(portal, /Work-Auftrag kopieren/);
assert.match(portal, /href="https:\/\/chatgpt\.com\/"/);
assert.match(portal, /const selectedOutputs=\(\)=>/);
assert.match(portal, /navigator\.clipboard\?\.writeText/);
assert.match(portal, /document\.execCommand\('copy'\)/);
assert.match(portal, /Schadennummer: \$\{caseNo\}/);
assert.match(portal, /Lies vor Beginn der eigentlichen Bearbeitung alle für die konkrete Aufgabe relevanten und aktuellsten Unterlagen/);
assert.match(portal, /QS- und Engel-Vorgaben/);
assert.match(portal, /Regeln zu Reserve, Schadenhöhe und Kalkulation/);
assert.match(portal, /Flächen-, Aufmaß- und Polycam-Regeln/);
assert.match(portal, /genau acht aussagekräftige, unterschiedliche Schadenbilder/);
assert.match(portal, /Kopfdaten in die dafür vorgesehenen Eingabezeilen/);
assert.match(
  portal,
  /closest\('#vf-close'\)[\s\S]{0,240}sessionStorage\.removeItem\('svnet-case'\)[\s\S]{0,160}localStorage\.removeItem\('svnet-case'\)[\s\S]{0,160}window\.location\.reload\(\)/,
  'closing a case must discard the case state and reload every case-bound UI module',
);
assert.doesNotMatch(portal, /personalReportKeys=new Set/);
assert.doesNotMatch(portal, /chatgpt-onboarding\.php/);

console.log('ChatGPT-Plugin, persönliche Einrichtung, Susanne-Ausnahme und serverseitige Berichtsreihenfolge: OK');
