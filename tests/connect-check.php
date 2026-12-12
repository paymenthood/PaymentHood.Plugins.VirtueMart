<?php
// Plain-PHP checks of the plugin's connect to a Paymenthood project, protocol 3, traded on the merchant API version 1, and of
// the settings that show the connection. No Joomla:
//   php tests/connect-check.php
// Exits 1 when an expectation fails.
//
// ConnectService, ConnectionStore and the settings' field run against the stand-ins in tests/support/fake-virtuemart.php
// (the administrator's user, request, session and document, and the plugin's row of #__extensions, which takes the
// connect's writes here), and PaymentHood's side is a stand-in too (merchantApi() below): so these check the plugin's own
// requests and what it stores, and not Joomla's forms around them.

use PaymentHood\Plugin\Payment\Paymenthood\Field\ProvidersoverviewField;
use PaymentHood\Plugin\Payment\Paymenthood\Field\SetupbuttonField;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ApiClient;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectionStore;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectService;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
// Joomla 5.0, so drawing the settings also puts AdminTheme's script on the page
define('JVERSION', '5.0.3');

require __DIR__ . '/support/fake-virtuemart.php';

// The plugin's classes, where Joomla's autoloader finds them (the manifest's namespace, under src/).
spl_autoload_register(static function (string $class): void {
    $prefix = 'PaymentHood\\Plugin\\Payment\\Paymenthood\\';

    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

// Nothing is printed before the end: the stand-ins set a response code at each request, which PHP refuses once output has
// started.
ob_start();

$failures = 0;
$secrets  = [];

function check(string $name, bool $condition): void
{
    global $failures;

    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";

        return;
    }

    echo "ok    $name\n";
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** A value that must never be in a log, a message or the settings page. */
function secret(string $value): string
{
    global $secrets;
    $secrets[$value] = true;

    return $value;
}

function logged(string $text): bool
{
    return strpos(implode("\n", World::$logs), $text) !== false;
}

const CODE         = 'c0nnect.C0de-Of_One-Minute';
const PROJECT_NAME = 'Check shop';
const EVENTS_URL   = 'https://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1';
const MERCHANT     = 'https://merchant-api.paymenthood.com';

/** The address of an app's path on the merchant API version 1. */
function appUrl(string $appId, string $path = ''): string
{
    return MERCHANT . '/v1/apps/' . $appId . $path;
}

secret(CODE);

/** The admin of a shop with no connection yet, on the plugin's settings, in the administrator. */
function admin(): void
{
    World::reset();
    World::$row->custom_data   = '';
    World::$client             = 'administrator';
    World::$user               = (object) ['id' => 7, 'guest' => false];
    World::$userMayEditPlugins = true;
    World::$databaseWritable   = true;
    merchantApi();
}

/** The admin presses Connect: a POST with the form token. Returns where the browser is sent. */
function pressConnect(): string
{
    World::request();
    World::$requestMethod  = 'POST';
    World::$formTokenValid = true;

    return (new ConnectService())->start()['redirect'];
}

/** The pending connect the admin's session keeps. */
function pending(): array
{
    $pending = json_decode((string) (World::$session[ConnectService::SESSION_KEY] ?? ''), true);

    if (is_array($pending)) {
        secret((string) ($pending['state'] ?? ''));
        secret((string) ($pending['codeVerifier'] ?? ''));
    }

    return is_array($pending) ? $pending : [];
}

/** One app of the connect's answer, with $fields in place of its own. */
function app(bool $isSandbox, array $fields = []): array
{
    return $fields + [
        'isSandbox'            => $isSandbox,
        'appId'                => $isSandbox ? World::SANDBOX_APP : World::LIVE_APP,
        'shopId'               => $isSandbox ? World::SANDBOX_SHOP : World::LIVE_SHOP,
        'apiKey'               => $isSandbox ? World::SANDBOX_KEY : World::LIVE_KEY,
        'webhookSigningSecret' => $isSandbox ? World::SANDBOX_SIGNING_SECRET : World::LIVE_SIGNING_SECRET,
    ];
}

/** The connect's answer with these apps. */
function answer(array $apps): array
{
    return [200, json_encode(['projectId' => World::PROJECT_ID, 'projectName' => PROJECT_NAME, 'apps' => $apps], JSON_UNESCAPED_SLASHES)];
}

/** A refusal of the merchant API: a problem (RFC 9457). */
function problem(int $status, string $code, string $detail = ''): string
{
    return (string) json_encode(['type' => 'https://paymenthood.com/developer/#errors', 'title' => 'Refused', 'status' => $status,
        'detail' => $detail, 'code' => $code, 'traceId' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'], JSON_UNESCAPED_SLASHES);
}

/** The app's gateways, for an app with one: the Test provider, as a new sandbox app has it, taking the shop's currency. */
const GATEWAYS = [['gatewayId' => '3d2c1b0a-9f8e-4d7c-8b6a-5f4e3d2c1b0a', 'name' => 'Test (EUR)', 'provider' => ['type' => 'test',
    'name' => 'Test', 'logo' => null, 'darkLogo' => null], 'currency' => 'EUR', 'paymentMethodType' => 'card', 'canSaveMethods' => false,
    'waysToPay' => ['providerPage']]];

/**
 * A shop's event subscription as PaymentHood answers its read: to $url, by default this installation's events address, or
 * none; never its header, which is masked.
 */
function subscription(?string $url = EVENTS_URL): array
{
    return [200, (string) json_encode(['url' => $url, 'authorizationHeaderScheme' => $url === null ? null : 'Bearer',
        'authorizationHeaderParameter' => $url === null ? null : '••••', 'isSigningEnabled' => true], JSON_UNESCAPED_SLASHES)];
}

/**
 * Paymenthood's side, its merchant API: the trade of a connect's code answers $exchange (by default the project and both
 * apps), an event subscription $subscription (by default 200), an app's read $app (by default active, its setup completed),
 * the list of an app's gateways $gateways (by default an app with one), the read of a shop's subscription $subscriptionRead
 * (by default one to this installation's events address).
 */
function merchantApi(?array $exchange = null, ?array $subscription = null, ?array $app = null, ?array $gateways = null,
    ?array $subscriptionRead = null): void
{
    World::$http = static function (string $method, string $url, ?string $body = null) use ($exchange, $subscription, $app, $gateways,
        $subscriptionRead): array {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'POST' && $path === '/v1/projects/' . World::PROJECT_ID . '/connections') {
            return $exchange ?? answer([app(false), app(true)]);
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/[^/]+/event-subscription$#', $path) === 1) {
            return $subscriptionRead ?? subscription();
        }

        if ($method === 'PUT' && preg_match('#^/v1/apps/[^/]+/event-subscription$#', $path) === 1) {
            return $subscription ?? [200, json_encode(['url' => json_decode((string) $body, true)['url'] ?? null], JSON_UNESCAPED_SLASHES)];
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/([^/]+)$#', $path, $match) === 1) {
            return $app ?? [200, json_encode(['appId' => $match[1], 'isSandbox' => $match[1] === World::SANDBOX_APP, 'isActive' => true,
                'isSetupCompleted' => true])];
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/[^/]+/gateways$#', $path) === 1) {
            return $gateways ?? [200, json_encode(GATEWAYS, JSON_UNESCAPED_SLASHES)];
        }

        return [404, ''];
    };
}

/** The console sends the browser back with the project and the code: the connect completes. Returns its messages. */
function comeBack(?string $state = null): array
{
    $state = $state ?? (string) (pending()['state'] ?? '');
    World::request();

    return (new ConnectService())->complete($state, World::PROJECT_ID, CODE, false)['messages'];
}

/** The connection as stored. */
function stored(): array
{
    $connection = json_decode((string) World::$row->custom_data, true);

    return is_array($connection) ? $connection : [];
}

/** The calls made with $method to an address whose path ends in $path. */
function calls(string $method, string $path): array
{
    return array_values(array_filter(World::$httpCalls, static function (array $call) use ($method, $path): bool {
        $at = (string) parse_url($call['url'], PHP_URL_PATH);

        return $call['method'] === $method && substr($at, -strlen($path)) === $path;
    }));
}

/** Whether a call is the retire routine's: the read of a shop's subscription, its end, or a key's DELETE. */
function isRetireCall(array $call): bool
{
    return $call['method'] === 'DELETE' || ($call['method'] === 'PUT' && $call['body'] === '{"url":null}')
        || ($call['method'] === 'GET' && substr((string) parse_url($call['url'], PHP_URL_PATH), -strlen('/event-subscription')) === '/event-subscription');
}

/**
 * Whether every call waited 10 s at most to connect and 30 s at most in all, and each of the retire routine's 5 s at most to
 * connect and 10 s in all.
 */
function timedOut(): bool
{
    foreach (World::$httpCalls as $call) {
        $curl  = $call['options']['transport.curl'] ?? [];
        $limit = isRetireCall($call) ? [10, 5] : [30, 10];

        if ($call['timeout'] !== $limit[0] || ($curl[CURLOPT_CONNECTTIMEOUT] ?? null) !== $limit[1] || ($curl[CURLOPT_TIMEOUT] ?? null) !== $limit[0]) {
            return false;
        }
    }

    return World::$httpCalls !== [];
}

/** Whether a call goes through Joomla's curl or stream transport alone, told to follow no redirect. */
function followsNoRedirect(?array $call): bool
{
    return $call !== null && ($call['options']['follow_location'] ?? null) === false && $call['adapters'] === ['curl', 'stream'];
}

/** The settings page as the admin sees it. */
function settings(): string
{
    World::request();

    return (new SetupbuttonField())->getInput();
}

$seen = [];

/** Keeps what the admin was shown, for the last check. */
function shown(string $text): string
{
    global $seen;
    $seen[] = $text;

    return $text;
}

function shownMessages(array $messages): array
{
    foreach ($messages as $message) {
        shown($message['text']);
    }

    return $messages;
}

// ---------------------------------------------------------------------------------------------------------------------
section('Connect: the console is asked for a connect of protocol 3');

admin();
$redirect = pressConnect();
$pending  = pending();
parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

check('the browser goes to the console\'s connect page', strpos($redirect, 'https://console.paymenthood.com/connect?') === 0);
check('with apiVersion=3', ($query['apiVersion'] ?? null) === '3' && substr($redirect, -strlen('&apiVersion=3')) === '&apiVersion=3');
check('and the vendor\'s currency, in which the console adds the Test provider to the sandbox app', ($query['currency'] ?? null) === 'EUR');
check('with the challenge of the verifier the session keeps', ($query['codeChallenge'] ?? null)
    === rtrim(strtr(base64_encode(hash('sha256', (string) ($pending['codeVerifier'] ?? ''), true)), '+/', '-_'), '='));
check('and the settings to come back to, with the pending connect\'s state', ($query['returnUrl'] ?? null)
    === 'https://shop.example/administrator/index.php?option=com_plugins&view=plugin&layout=edit&extension_id=42&paymenthood_state='
    . ($pending['state'] ?? ''));
check('the pending connect keeps the site\'s address as the admin\'s request has it', ($pending['siteUrl'] ?? null) === World::SITE_ROOT);
check('nothing is asked of PaymentHood yet', World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Connect: the exchange');

$messages  = shownMessages(comeBack());
$exchanges = calls('POST', '/v1/projects/' . World::PROJECT_ID . '/connections');
$sent      = json_decode((string) ($exchanges[0]['body'] ?? ''), true);
$saved     = stored();

check('the code and the verifier are traded once, at the merchant API, with no Authorization header: the code is its own proof',
    count($exchanges) === 1 && $exchanges[0]['url'] === MERCHANT . '/v1/projects/' . World::PROJECT_ID . '/connections'
    && !isset($exchanges[0]['headers']['Authorization']) && ($exchanges[0]['headers']['Content-Type'] ?? '') === 'application/json');
check('the exchange\'s body holds the code, the verifier and protocol 3, nothing else',
    $sent === ['authorizationCode' => CODE, 'codeVerifier' => $pending['codeVerifier'] ?? null, 'apiVersion' => 3]);
check('it carries the code, so it follows no redirect: curl or stream alone, told not to', followsNoRedirect($exchanges[0] ?? null)
    && in_array($exchanges[0]['transport'] ?? '', ['curl', 'stream'], true));
check('each app\'s key, shop and signing secret are stored', ($saved['live_app_id'] ?? '') === World::LIVE_APP
    && ($saved['live_token'] ?? '') === World::LIVE_KEY && ($saved['live_shop_id'] ?? '') === World::LIVE_SHOP
    && ($saved['live_webhook_signing_secret'] ?? '') === World::LIVE_SIGNING_SECRET
    && ($saved['sandbox_app_id'] ?? '') === World::SANDBOX_APP && ($saved['sandbox_token'] ?? '') === World::SANDBOX_KEY
    && ($saved['sandbox_shop_id'] ?? '') === World::SANDBOX_SHOP
    && ($saved['sandbox_webhook_signing_secret'] ?? '') === World::SANDBOX_SIGNING_SECRET
    && ($saved['project_id'] ?? '') === World::PROJECT_ID && ($saved['project_name'] ?? '') === PROJECT_NAME);
check('with a new events token for each app', preg_match('/\A[0-9a-f]{64}\z/', $saved['live_webhook_secret'] ?? '') === 1
    && preg_match('/\A[0-9a-f]{64}\z/', $saved['sandbox_webhook_secret'] ?? '') === 1
    && $saved['live_webhook_secret'] !== $saved['sandbox_webhook_secret']
    && $saved['live_webhook_secret'] !== World::LIVE_WEBHOOK_TOKEN);
check('the site\'s public address is fixed with it, as the administrator has it, and both events steps as done',
    ($saved['site_url'] ?? '') === World::SITE_ROOT && ($saved['live_events'] ?? '') === '1' && ($saved['sandbox_events'] ?? '') === '1');
check('the pending connect is used up', !isset(World::$session[ConnectService::SESSION_KEY]));
check('the admin is told the project', ($messages[0]['type'] ?? '') === 'message'
    && ($messages[0]['text'] ?? '') === 'Connected to project "' . PROJECT_NAME . '".' && count($messages) === 1);

secret($saved['live_webhook_secret'] ?? '');
secret($saved['sandbox_webhook_secret'] ?? '');

// ---------------------------------------------------------------------------------------------------------------------
section('Connect: each shop is subscribed to its events');

$puts = calls('PUT', '/event-subscription');
check('two subscriptions are set, and no app is patched', count($puts) === 2 && count(World::$httpCalls) === 3
    && array_filter(World::$httpCalls, static function (array $call): bool { return $call['method'] === 'PATCH'; }) === []);

foreach ([['sandbox', World::SANDBOX_APP, World::SANDBOX_SHOP, World::SANDBOX_KEY], ['live', World::LIVE_APP, World::LIVE_SHOP, World::LIVE_KEY]]
    as [$mode, $appId, $shopId, $key]) {
    $put = array_values(array_filter($puts, static function (array $call) use ($appId): bool {
        return strpos($call['url'], '/apps/' . $appId . '/') !== false;
    }))[0] ?? ['url' => '', 'headers' => [], 'body' => ''];

    check("the $mode app's: at its app, with its own key, which names its shop (no shop in the path)",
        $put['url'] === appUrl($appId, '/event-subscription') && strpos($put['url'], $shopId) === false
        && ($put['headers']['Authorization'] ?? '') === 'Bearer ' . $key && ($put['headers']['Content-Type'] ?? '') === 'application/json'
        && followsNoRedirect($put));
    check("the $mode app's: the events address, with the Bearer token the plugin keeps for that app", json_decode((string) $put['body'], true)
        === ['url' => EVENTS_URL, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $saved[$mode . '_webhook_secret']]);
}

check('every call waits 10 s at most to connect and 30 s in all', timedOut());
check('the log says both were set, with the address', logged('Events subscribed | env=sandbox url=' . EVENTS_URL . ' ok=1')
    && logged('Events subscribed | env=live url=' . EVENTS_URL . ' ok=1'));

/** The address the connect's event subscriptions were set to. */
function subscribedUrl(): string
{
    return (string) (json_decode((string) (calls('PUT', '/event-subscription')[0]['body'] ?? ''), true)['url'] ?? '');
}

admin();
pressConnect();
World::$siteRoot = 'https://attacker.example/';
comeBack();
check('the address fixed is the one the connect started with, never the host the callback\'s request names',
    (stored()['site_url'] ?? '') === World::SITE_ROOT && subscribedUrl() === EVENTS_URL);

admin();
World::$liveSite = 'https://www.shop.example';
pressConnect();
comeBack();
check('Joomla\'s Live Site, where it is an https:// address, is what the events address is made of',
    subscribedUrl() === 'https://www.shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1'
    && (stored()['site_url'] ?? '') === World::SITE_ROOT);

admin();
World::$liveSite = 'http://www.shop.example';
pressConnect();
comeBack();
check('a Live Site that is no https:// address is not used: the address the connect started with is',
    subscribedUrl() === EVENTS_URL && (stored()['site_url'] ?? '') === World::SITE_ROOT);

admin();
World::$siteRoot = 'http://localhost/';
pressConnect();
$messages = shownMessages(comeBack());
$https    = World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_HTTPS');
check('an address that is no https:// one: no subscription is asked for, the connection is stored, and the admin told of each app as an error, no success beside it',
    stored() !== [] && calls('PUT', '/event-subscription') === [] && count($messages) === 2
    && ($messages[0]['type'] ?? '') === 'error' && ($messages[1]['type'] ?? '') === 'error'
    && ($messages[0]['text'] ?? '') === htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'Sandbox') . ' ' . $https, ENT_QUOTES)
    && ($messages[1]['text'] ?? '') === htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'Live') . ' ' . $https, ENT_QUOTES)
    && strpos(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'does not offer PaymentHood') !== false);
check('a site that knows no https:// address of its own is told to, and the log says why', strpos($https, 'Force HTTPS') !== false
    && logged('the site\'s address the connect fixed, http://localhost/, is no https:// address'));
check('the failed step is kept with the connection, for each app', (stored()['sandbox_events'] ?? null) === ''
    && (stored()['live_events'] ?? null) === '' && ConnectionStore::isUsable(stored()) && (stored()['site_url'] ?? '') === 'http://localhost/');

admin();
pressConnect();
merchantApi(null, [400, problem(400, 'invalidRequest', 'An events address is https.')]);
$messages = shownMessages(comeBack());
check('a subscription PaymentHood refuses: an error for each app, in the language file\'s words, and no success', count($messages) === 2
    && ($messages[0]['text'] ?? '') === htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'Sandbox'), ENT_QUOTES)
    && ($messages[1]['type'] ?? '') === 'error' && strpos(implode(' ', array_column($messages, 'text')), 'Connected to project') === false);
check('and the log has its problem: the status, the code, the detail and the trace id',
    logged('setEventSubscription: refused - HTTP 400 invalidRequest: An events address is https. (trace id 00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01)'));

admin();
pressConnect();
World::$writesBeforeFailure = 1;
$messages = shownMessages(comeBack());
check('subscriptions set, but not saved with the connection: the admin is told so, in the language file\'s words, and no success',
    count($messages) === 1 && ($messages[0]['type'] ?? '') === 'error'
    && ($messages[0]['text'] ?? '') === htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_NOT_SAVED_WHOLE'), ENT_QUOTES)
    && (stored()['sandbox_events'] ?? null) === '' && (stored()['live_events'] ?? null) === '');

World::$siteRoot = World::SITE_ROOT;
merchantApi(null, [400, problem(400, 'invalidRequest', 'An events address is https.')]);
$html = shown(settings());
check('and the settings go on saying so, for each app, until a connect redoes it', substr_count($html, 'ph-events-not-set') === 2
    && substr_count($html, htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_EVENTS_STEP_FAILED'), ENT_QUOTES)) === 2
    && strpos($html, 'Connected to project') !== false);

admin();
pressConnect();
merchantApi(null, null);
World::$http = (static function (callable $console): callable {
    return static function (string $method, string $url, ?string $body = null) use ($console): array {
        return $method === 'PUT' && strpos($url, '/apps/' . World::LIVE_APP . '/') !== false ? [0, ''] : $console($method, $url, $body);
    };
})(World::$http);
$messages = shownMessages(comeBack());
check('one of them refused: the other is kept as done', (stored()['sandbox_events'] ?? null) === '1' && (stored()['live_events'] ?? null) === '');
check('and that one alone is told, as an error, with no success beside it', count($messages) === 1 && ($messages[0]['type'] ?? '') === 'error'
    && ($messages[0]['text'] ?? '') === htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'Live'), ENT_QUOTES));

// ---------------------------------------------------------------------------------------------------------------------
section('Connect: an answer that is not whole stores nothing');

foreach ([
    'old tokens (no shop\'s key)'               => answer([app(false, ['apiKey' => World::LIVE_OLD_TOKEN]),
        app(true, ['apiKey' => World::SANDBOX_OLD_TOKEN])]),
    'the keys under 2.2\'s other name alone (authorizationCode, no apiKey)' => answer([
        app(false, ['apiKey' => null, 'authorizationCode' => World::LIVE_KEY]), app(true, ['apiKey' => null, 'authorizationCode' => World::SANDBOX_KEY])]),
    'a key of the other kind'                   => answer([app(false), app(true, ['apiKey' => World::LIVE_KEY])]),
    'a key that is no key'                      => answer([app(false, ['apiKey' => 'ph_live_ has a space']), app(true)]),
    'no shop'                                   => answer([app(false, ['shopId' => null]), app(true)]),
    'a shop id that is no GUID'                 => answer([app(false), app(true, ['shopId' => 'shop-1'])]),
    'no signing secret'                         => answer([app(false), app(true, ['webhookSigningSecret' => ''])]),
    'one app alone'                             => answer([app(false)]),
    'two live apps'                             => answer([app(false), app(false)]),
    'the live and the sandbox app of one id'    => answer([app(false), app(true, ['appId' => World::LIVE_APP])]),
] as $what => $exchange) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    $before = World::$row->custom_data;
    pressConnect();
    merchantApi($exchange);
    $messages = shownMessages(comeBack());

    check("$what: the connection stays as it was, the admin is told, and no subscription is set", World::$row->custom_data === $before
        && ($messages[0]['type'] ?? '') === 'error' && strpos($messages[0]['text'] ?? '', 'not understood') !== false
        && calls('PUT', '/event-subscription') === []);
}

$refused = 'PaymentHood refused the connect. Nothing was changed. Press Connect to try again.';
$unknown = htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_OUTCOME_UNKNOWN'), ENT_QUOTES);

foreach ([
    '401'                        => [[401, problem(401, 'unauthenticated')], 'PaymentHood\'s authorization ran out before it was used: it lives one minute.'],
    '403'                        => [[403, problem(403, 'forbidden')], 'refused the connection'],
    '409 connectionCodeUsed'     => [[409, problem(409, 'connectionCodeUsed', 'This connection code was used already.')],
        htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_CODE_USED'), ENT_QUOTES)],
    '400 projectClosed'          => [[400, problem(400, 'projectClosed', 'Project ' . World::PROJECT_ID . ' is closed.')], 'This project is closed.'],
    '400 invalidRequest'         => [[400, problem(400, 'invalidRequest', 'The store\'s plugin connects by an older protocol.')], $refused],
    '429'                        => [[429, problem(429, 'tooManyRequests')], $refused],
    'a redirect (307), not followed' => [[307, '', ['Location' => 'https://elsewhere.example/v1/projects']], $refused],
] as $what => [$exchangeAnswer, $text]) {
    admin();
    pressConnect();
    merchantApi($exchangeAnswer);
    $messages = shownMessages(comeBack());
    check("an exchange answered $what: nothing stored, the admin is told why", stored() === [] && ($messages[0]['text'] ?? '') !== ''
        && strpos($messages[0]['text'], $text) !== false && calls('PUT', '/event-subscription') === [] && count(World::$httpCalls) === 1
        && strpos(World::$httpCalls[0]['url'], MERCHANT . '/') === 0);
}

// A trade whose answer is lost may have happened, and made keys and retired an older one: its outcome is not known.
foreach ([
    'lost (a timeout once the code was sent)'   => null,
    'lost (the connection broken, no answer)' => [0, ''],
    'a fault of PaymentHood\'s (500)'           => [500, problem(500, 'internalError')],
    'a gateway\'s timeout (504)'                => [504, ''],
] as $what => $exchangeAnswer) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    $before = World::$row->custom_data;
    pressConnect();
    merchantApi($exchangeAnswer ?? [200, '']);
    if ($exchangeAnswer === null) {
        World::$http = (static function (callable $merchantApi): callable {
            return static function (string $method, string $url, ?string $body = null) use ($merchantApi): array {
                if ($method === 'POST') {
                    throw new RuntimeException('Operation timed out after 30001 milliseconds with 0 bytes received');
                }

                return $merchantApi($method, $url, $body);
            };
        })(World::$http);
    }
    $messages = shownMessages(comeBack());
    check("an exchange whose answer is $what: the outcome told not known, never that nothing was changed, the admin asked to connect again, and the store's connection as it was",
        World::$row->custom_data === $before && count($messages) === 1 && ($messages[0]['type'] ?? '') === 'error'
        && ($messages[0]['text'] ?? '') === $unknown && strpos($unknown, 'Nothing was changed') === false
        && strpos($unknown, 'not known') !== false && strpos($unknown, 'Press Connect to connect again') !== false
        && calls('PUT', '/event-subscription') === [] && calls('DELETE', '/key') === []
        && logged('Connect outcome not known'));
}

admin();
World::$row->custom_data = json_encode(World::connection());
pressConnect();
merchantApi([200, '{"projectId":']);
$messages = shownMessages(comeBack());
check('an exchange answered 200 with an answer not understood: the trade happened, so the admin is never told nothing was changed',
    count($messages) === 1 && strpos($messages[0]['text'] ?? '', 'not understood') !== false
    && strpos($messages[0]['text'] ?? '', 'Nothing was changed') === false && strpos($messages[0]['text'] ?? '', 'Press Connect to connect again') !== false);

admin();
pressConnect();
$messages = shownMessages(comeBack(str_repeat('0', 64)));
check('a return whose state is not the pending connect\'s: refused, and nothing asked', stored() === [] && World::$httpCalls === []
    && strpos($messages[0]['text'] ?? '', 'not the answer') !== false);

admin();
World::$row->custom_data = json_encode(World::connection(false));
pressConnect();
$messages = shownMessages(comeBack());
check('a connection made before 2.2.0 is replaced by the connect, shops\' keys in place of its tokens',
    (stored()['live_token'] ?? '') === World::LIVE_KEY && (stored()['sandbox_shop_id'] ?? '') === World::SANDBOX_SHOP
    && strpos($messages[0]['text'] ?? '', 'its keys were replaced with new ones') !== false);

/** The settings form's params with an old connection of a version up to 2.0.13: tokens of the API before 2.2.0. */
function legacyParams(): string
{
    return json_encode(['sandbox' => '1', 'project_id' => World::PROJECT_ID, 'live_app_id' => 'oldliveapp', 'live_token' => World::LIVE_OLD_TOKEN,
        'live_webhook_secret' => str_repeat('a', 64), 'sandbox_app_id' => 'oldsandboxapp', 'sandbox_token' => World::SANDBOX_OLD_TOKEN,
        'sandbox_webhook_secret' => str_repeat('b', 64)]);
}

admin();
World::$row->params = legacyParams();
pressConnect();
comeBack();
check('a connect removes the old connection a version up to 2.0.13 left among the params, and keeps the other params',
    json_decode((string) World::$row->params, true) === ['sandbox' => '1'] && ConnectionStore::isUsable(stored()));

// ---------------------------------------------------------------------------------------------------------------------
section('The settings');

admin();
$html = shown(settings());
check('no connection: the card to connect, and nothing asked', strpos($html, 'Action required: connect your PaymentHood account') !== false
    && strpos($html, 'data-ph-task="connect"') !== false && World::$httpCalls === []);

admin();
World::$row->custom_data = json_encode(World::connection());
$html    = shown(settings());
$reads   = calls('GET', '/v1/apps/' . World::SANDBOX_APP);
$live    = calls('GET', '/v1/apps/' . World::LIVE_APP);
$lists   = calls('GET', '/gateways');
check('a connection: the project, and each app read from version 1 with its own key', strpos($html, 'Connected to project <strong>Check shop</strong>') !== false
    && count($reads) === 1 && count($live) === 1
    && $reads[0]['url'] === appUrl(World::SANDBOX_APP)
    && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && ($live[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY);
check('its gateways that take the shop\'s currency, each app\'s with its own key, and nothing else asked', count($lists) === 2
    && count(World::$httpCalls) === 4 && $lists[0]['url'] === appUrl(World::SANDBOX_APP, '/gateways?currency=EUR')
    && $lists[1]['url'] === appUrl(World::LIVE_APP, '/gateways?currency=EUR')
    && ($lists[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && ($lists[1]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY && timedOut());
check('an app with a gateway is ready, and its button opens the app\'s gateways on the console', substr_count($html, 'Gateway connected &amp; ready') === 2
    && strpos($html, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/gateways"') !== false
    && strpos($html, 'href="https://console.paymenthood.com/apps/' . World::LIVE_APP . '/gateways"') !== false
    && strpos($html, 'Reconnect') === false && strpos($html, 'ph-events-not-set') === false);

$notReadyYet = static function (string $html): bool {
    return strpos($html, 'Gateway connected &amp; ready') === false;
};

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, [200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => true, 'isSetupCompleted' => false])]);
$html = shown(settings());
check('an app with a gateway and no payment captured yet is ready all the same: isSetupCompleted is no sign of a gateway',
    substr_count($html, 'Gateway connected &amp; ready') === 2);

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, null, [200, '[]']);
$html = shown(settings());
check('an app with no gateway in the shop\'s currency (an empty list) says so, naming the currency', substr_count($html, 'No gateway takes EUR — add one') === 2
    && $notReadyYet($html));

/** The app's gateways, as GATEWAYS has them, with these ways to pay. */
function gatewaysWith(array $waysToPay): array
{
    return [200, (string) json_encode([array_merge(GATEWAYS[0], ['waysToPay' => $waysToPay])], JSON_UNESCAPED_SLASHES)];
}

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, null, gatewaysWith([]));
$html = shown(settings());
check('an app whose gateways in the shop\'s currency the checkout page offers not at all (no way to pay): never ready, its card says so, naming the currency',
    substr_count($html, 'No way to pay in EUR at checkout — turn one on in the console') === 2 && $notReadyYet($html)
    && substr_count($html, 'ph-gateway-card--not_offered') === 2 && substr_count($html, 'btn btn-sm btn-warning ph-gateway-card__action') === 2
    && strpos($html, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/gateways"') !== false);

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, null, gatewaysWith(['card']));
$html = shown(settings());
check('one with a way to pay through it there is ready', substr_count($html, 'Gateway connected &amp; ready') === 2);

// a shop whose currency can't be read: every gateway of the app counts
shopFunctions::$code = '';
admin();
World::$row->custom_data = json_encode(World::connection());
$html  = shown(settings());
$lists = calls('GET', '/gateways');
check('a shop whose currency can\'t be read: each app\'s gateways of any currency, with its key, and an app with one is ready',
    count($lists) === 2 && $lists[0]['url'] === appUrl(World::SANDBOX_APP, '/gateways')
    && ($lists[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY && substr_count($html, 'Gateway connected &amp; ready') === 2);

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, null, [200, '[]']);
$html = shown(settings());
check('and an app with none at all: "Setup incomplete", naming no currency', substr_count($html, 'Setup incomplete — add a gateway') === 2
    && strpos($html, 'No gateway takes') === false);

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, null, gatewaysWith([]));
$html = shown(settings());
check('and one whose gateways the checkout page offers not at all: its card says so, naming no currency',
    substr_count($html, 'No way to pay at checkout — turn one on in the console') === 2 && $notReadyYet($html));
shopFunctions::$code = 'EUR';

$notReady = $notReadyYet;

foreach ([
    'an inactive app (isActive false)'  => [[200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => false, 'isSetupCompleted' => true,
        'projectEndTime' => '2026-11-30T00:00:00Z'])], null, 'Inactive — its project is unpaid or closed'],
    'an app refused as inactive'        => [[400, problem(400, 'appInactive', 'App is not active.')], null,
        'Inactive — its project is unpaid or closed'],
    'a key refused (401)'               => [[401, problem(401, 'unauthenticated')], null, 'Key refused — reconnect to PaymentHood'],
    'an app answered as an empty object' => [[200, '{}'], null, 'State unavailable — PaymentHood could not be reached'],
    'an app answered without isActive'  => [[200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isSetupCompleted' => true])], null,
        'State unavailable — PaymentHood could not be reached'],
    'a fault of PaymentHood\'s (500)'   => [[500, problem(500, 'internalError')], null,
        'State unavailable — PaymentHood could not be reached'],
    'no answer'                         => [[0, ''], null, 'State unavailable — PaymentHood could not be reached'],
    'an app whose gateways cannot be read' => [null, [503, ''], 'State unavailable — PaymentHood could not be reached'],
    'an app read as active, its gateways refused as inactive (appInactive) since' => [null,
        [400, problem(400, 'appInactive', 'The app takes no payments: its project is unpaid or closed.')], 'Inactive — its project is unpaid or closed'],
    'an app whose gateways are no list' => [null, [200, '"none"'], 'State unavailable — PaymentHood could not be reached'],
    'an app whose gateways are one object, no list' => [null, [200, json_encode(GATEWAYS[0], JSON_UNESCAPED_SLASHES)],
        'State unavailable — PaymentHood could not be reached'],
] as $what => [$app, $list, $label]) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    merchantApi(null, null, $app, $list);
    $html = shown(settings());
    check("$what: shown as such, never as connected & ready", substr_count($html, $label) === 2 && $notReady($html));
}

admin();
World::$row->custom_data = json_encode(World::connection());
merchantApi(null, null, [200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => false, 'isSetupCompleted' => true])]);
$html = shown(settings());
check('an inactive app opens its billing, and its gateways are not asked for', strpos($html, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/billing"') !== false
    && calls('GET', '/gateways') === []);

admin();
World::$row->custom_data = json_encode(World::connection());
World::$tableColumns     = array_diff_key(World::TABLE_COLUMNS, ['paymenthood_notes' => 1]);
$html = shown(settings());
check('a plugin table without a column this version needs: the settings say so, and how to add it', substr_count($html, 'ph-table-not-ready') === 1
    && strpos($html, htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_TABLE_NOT_READY'), 'paymenthood_notes'), ENT_QUOTES)) !== false);

admin();
World::$row->custom_data = json_encode(World::connection());
$html = shown(settings());
check('and say nothing of it where the table has them all', strpos($html, 'ph-table-not-ready') === false);

admin();
$damaged = World::connection(false);
unset($damaged['project_name'], $damaged['live_app_id']);
$damaged['sandbox_events'] = 1;
World::$row->custom_data = json_encode($damaged);
$html = shown(settings());
check('a stored connection that is damaged, but still holds a token of before 2.2.0: "Reconnect to PaymentHood", with what it still names',
    strpos($html, '<span class="ph-card-connected-title">Reconnect to PaymentHood</span>') !== false
    && strpos($html, 'project <strong>' . World::PROJECT_ID . '</strong>') !== false && World::$httpCalls === []);

admin();
World::$row->custom_data = '{"live_token":';
$html = shown(settings());
check('one that is no JSON at all names nothing: the card to connect', strpos($html, 'Action required: connect your PaymentHood account') !== false);

admin();
World::$row->custom_data = json_encode(World::connection(false));
$html = shown(settings());
check('a connection made before 2.2.0: "Reconnect to PaymentHood" where the connection is shown, with its project',
    strpos($html, '<span class="ph-card-connected-title">Reconnect to PaymentHood</span>') !== false
    && strpos($html, 'ph-reconnect') !== false && strpos($html, 'project <strong>Check shop</strong>') !== false);
check('it asks nothing with its tokens, and shows no gateway state', World::$httpCalls === [] && strpos($html, 'ph-gateway-card') === false);
check('its button connects again', strpos($html, '>Reconnect to PaymentHood</button>') !== false
    && strpos($html, 'data-ph-task="connect"') !== false);

admin();
World::$row->params = legacyParams();
$html = shown(settings());
check('an old connection among the params of a version up to 2.0.13: "Reconnect to PaymentHood" too, with its project id, and nothing asked',
    strpos($html, '<span class="ph-card-connected-title">Reconnect to PaymentHood</span>') !== false
    && strpos($html, 'project <strong>' . World::PROJECT_ID . '</strong>') !== false && strpos($html, 'oldliveapp') !== false
    && World::$httpCalls === []);

admin();
World::$row->custom_data = json_encode(World::connection());
World::$row->params      = legacyParams();
$html = shown(settings());
check('and beside a connection of shops\' keys as well: no gateway state shown, nothing asked', strpos($html, 'Reconnect to PaymentHood') !== false
    && strpos($html, 'ph-gateway-card') === false && World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The settings: the providers\' wall');

const LOGOS     = 'https://checkout.paymenthood.com/api/provider-logos/';
const PROVIDERS = [
    ['type' => 'authorizeNet', 'name' => 'Authorize.Net', 'logo' => LOGOS . 'authorizenet.webp', 'darkLogo' => LOGOS . 'authorizenet-dark.webp'],
    ['type' => 'payPal', 'name' => 'PayPal', 'logo' => LOGOS . 'paypal.webp', 'darkLogo' => null],
    ['type' => 'test', 'name' => 'Test', 'logo' => null, 'darkLogo' => null],
    ['type' => 'gatePay', 'name' => 'Gate Pay', 'logo' => 'javascript:alert(1)', 'darkLogo' => 'http://cdn.example/gatepay.png'],
];

/** The providers' wall as the settings draw it, PaymentHood answering its list of providers with $answer. */
function providersWall(array $answer): string
{
    World::request();
    World::$http = static function (string $method, string $url) use ($answer): array {
        return $method === 'GET' && (string) parse_url($url, PHP_URL_PATH) === '/v1/providers' ? $answer : [404, ''];
    };

    return (new ProvidersoverviewField())->getInput();
}

admin();
$html  = shown(providersWall([200, json_encode(PROVIDERS, JSON_UNESCAPED_SLASHES)]));
$reads = World::$httpCalls;
check('the wall reads the merchant API\'s list of providers, with no key, as anyone may', count($reads) === 1 && $reads[0]['method'] === 'GET'
    && $reads[0]['url'] === MERCHANT . '/v1/providers' && !isset($reads[0]['headers']['Authorization']) && $reads[0]['adapters'] === null);
check('each provider by its name, with its logo for a light ground and its logo for a dark one', strpos($html, 'title="Authorize.Net"') !== false
    && strpos($html, 'src="' . LOGOS . 'authorizenet.webp"') !== false && strpos($html, 'data-light-src="' . LOGOS . 'authorizenet.webp"') !== false
    && strpos($html, 'data-dark-src="' . LOGOS . 'authorizenet-dark.webp"') !== false
    && strpos($html, 'alt="PayPal"') !== false && strpos($html, 'data-dark-src=""') !== false);
check('one with no logo, or with logos of no https:// or data:image/ address, is left out', strpos($html, 'title="Test"') === false
    && strpos($html, 'javascript:') === false && strpos($html, 'http://cdn.example') === false && substr_count($html, 'ph-provider-item') === 2);
check('the list is kept an hour, as PaymentHood says a store may keep it, under a key of its own',
    (World::$cacheLifetimes['plg_vmpayment_paymenthood'] ?? null) === 60
    && json_decode((string) (World::$cache['plg_vmpayment_paymenthood']['providers'] ?? ''), true) === PROVIDERS);

$html = shown(providersWall([500, '']));
check('and read from there meanwhile: nothing asked', World::$httpCalls === [] && strpos($html, 'title="Authorize.Net"') !== false);

admin();
World::$cache['plg_vmpayment_paymenthood']['providers_v2'] = (string) json_encode([['provider' => 'Stripe',
    'iconUri1' => 'https://cdn.paymenthood.com/icons/stripe.svg']], JSON_UNESCAPED_SLASHES);
$html = shown(providersWall([200, json_encode(PROVIDERS, JSON_UNESCAPED_SLASHES)]));
check('a list 2.2 kept, of the console API\'s fields, is not read: the merchant API\'s is', count(World::$httpCalls) === 1
    && strpos($html, 'stripe.svg') === false && strpos($html, 'title="Authorize.Net"') !== false);

admin();
$html = shown(providersWall([200, json_encode([PROVIDERS[2]])]));
check('a list with no logo to show is not kept, and the wall says the gateways can\'t be shown',
    !isset(World::$cache['plg_vmpayment_paymenthood']['providers']) && strpos($html, 'The supported gateways can\'t be shown right now.') !== false);

admin();
$html = shown(providersWall([0, '']));
check('nor one PaymentHood did not answer, kept a minute as failed', !isset(World::$cache['plg_vmpayment_paymenthood']['providers'])
    && isset(World::$cache['plg_vmpayment_paymenthood']['providers_failed'])
    && strpos($html, 'The supported gateways can\'t be shown right now.') !== false);

$html = shown(providersWall([200, json_encode(PROVIDERS, JSON_UNESCAPED_SLASHES)]));
check('within that minute, the next page asks nothing again', World::$httpCalls === []
    && strpos($html, 'The supported gateways can\'t be shown right now.') !== false);

$failed       = json_decode((string) World::$cache['plg_vmpayment_paymenthood']['providers_failed'], true);
$failed['at'] = time() - 61;
World::$cache['plg_vmpayment_paymenthood']['providers_failed'] = (string) json_encode($failed);
$html = shown(providersWall([200, json_encode(PROVIDERS, JSON_UNESCAPED_SLASHES)]));
check('a minute later, it is read again, and the list kept the hour', count(World::$httpCalls) === 1 && strpos($html, 'title="Authorize.Net"') !== false
    && isset(World::$cache['plg_vmpayment_paymenthood']['providers']));

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnect');

/** The admin presses Disconnect: a POST with the form token. Returns its messages. */
function pressDisconnect(): array
{
    World::request();
    World::$requestMethod  = 'POST';
    World::$formTokenValid = true;

    return shownMessages((new ConnectService())->disconnect()['messages']);
}

admin();
World::$row->custom_data = json_encode(World::connection());
$before   = World::$row->custom_data;
$ended    = [];
World::$http = static function (string $method, string $url, ?string $body = null, array $headers = []) use (&$ended): array {
    // a key's retirement, checked in the next section
    if ($method === 'DELETE') {
        return [204, ''];
    }

    $ended[] = ['method' => $method, 'url' => $url, 'body' => $body, 'key' => $headers['Authorization'] ?? '', 'stored' => World::$row->custom_data];

    return $method === 'GET' ? subscription() : [200, '{"url":null}'];
};
$messages = pressDisconnect();
check('both shops\' event subscriptions are read, then ended, each at its app with its own key, an address of none', count($ended) === 4
    && array_column($ended, 'method') === ['GET', 'PUT', 'GET', 'PUT']
    && $ended[0]['url'] === appUrl(World::SANDBOX_APP, '/event-subscription') && $ended[1]['url'] === $ended[0]['url']
    && $ended[2]['url'] === appUrl(World::LIVE_APP, '/event-subscription') && $ended[3]['url'] === $ended[2]['url']
    && $ended[0]['body'] === null && $ended[1]['body'] === '{"url":null}' && $ended[3]['body'] === '{"url":null}'
    && $ended[0]['key'] === 'Bearer ' . World::SANDBOX_KEY && $ended[1]['key'] === 'Bearer ' . World::SANDBOX_KEY
    && $ended[3]['key'] === 'Bearer ' . World::LIVE_KEY
    && array_unique(array_column($ended, 'stored')) === [$before]);
check('then the connection is removed, and the admin told', World::$row->custom_data === '' && ($messages[0]['type'] ?? '') === 'message');

admin();
World::$row->custom_data = json_encode(World::connection());
World::$http = static function (): array {
    throw new RuntimeException('Could not resolve host: merchant-api.paymenthood.com');
};
pressDisconnect();
check('subscriptions that cannot be read do not stop a disconnect: neither ended nor their keys retired, the connection cleared here',
    World::$row->custom_data === '' && logged('Key and events left | env=live appId=' . World::LIVE_APP . ' status=0 reason=subscription_unreachable')
    && calls('PUT', '/event-subscription') === [] && calls('DELETE', '/key') === []);

admin();
World::$row->custom_data = json_encode(World::connection(false));
pressDisconnect();
check('a connection of old tokens is removed with no call made with them', World::$row->custom_data === '' && World::$httpCalls === []);

admin();
World::$row->params = legacyParams();
pressDisconnect();
check('a disconnect removes an old connection of the params too', json_decode((string) World::$row->params, true) === ['sandbox' => '1']);

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnect: each key is retired at PaymentHood');

const DISCONNECTED = 'Disconnected from PaymentHood. The shop takes no PaymentHood payments until it is connected again.';

/** Where a key of an app is retired: DELETE at its app's key. */
function retireUrl(string $appId): string
{
    return appUrl($appId, '/key');
}

/** What an answer's body holds beyond its error's type and message: nothing of it may reach a log line or a message. */
const BODY_MARKER = 'b0dy-0f-the-answer';

$logStart  = count(World::$allLogs);
$seenStart = count($seen);

/** The words the five plugins warn in, of an app whose key PaymentHood did not confirm retired. */
function notRetired(string $app): string
{
    return "PaymentHood could not confirm that the store's key of the $app app was retired; if it is still active, revoke it in "
        . "the PaymentHood console, on its shop's page.";
}

/** The words the five plugins warn in, of an app whose shop's events PaymentHood did not confirm stopped. */
function notStopped(string $app): string
{
    return "PaymentHood could not confirm that the store's events of the $app app were stopped, so it may still send them; stop "
        . "them in the PaymentHood console, on its shop's page.";
}

/**
 * The one sentence of an app whose key and events were left as they were, as its shop's events go to another site ($site),
 * where this site's connection was $done ('cleared' by a disconnect, 'replaced' by a connect).
 */
function leftOtherSite(string $app, string $site, string $done): string
{
    return "PaymentHood sends this shop's $app events to $site, so its key and events were left as they were; only this site's connection was $done.";
}

/** The one sentence of an app whose key and events were left as they were, as its shop's subscription could not be read. */
function leftUnread(string $app, string $done): string
{
    return "PaymentHood could not tell where this shop's $app events go, so its key and events were left as they were; only this site's connection was $done.";
}

/** What an answer or a transport says of itself: none of it may reach a log line or a message. */
const ANSWER_WORDS = ['AuthenticationException', 'internalError', 'unauthenticated', 'forbidden', 'The key is not valid', 'An error occurred',
    'Operation timed out'];

/** A message's words as the admin reads them: the text of its HTML. */
function words(string $html): string
{
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * PaymentHood's side of a disconnect: an event subscription's end is answered 200, and the DELETE of a key $retire[its app]
 * ('live' or 'sandbox': [status, body], or null for no answer at all, a transport error; by default 204). The connection
 * stored at each DELETE is kept in $GLOBALS['storedAtRetire'].
 */
function retireAnswering(array $retire = []): void
{
    $GLOBALS['storedAtRetire'] = [];

    World::$http = static function (string $method, string $url, ?string $body = null, array $headers = []) use ($retire): array {
        if ($method !== 'DELETE') {
            return $method === 'GET' ? subscription() : [200, '{"url":null}'];
        }

        $GLOBALS['storedAtRetire'][] = World::$row->custom_data;

        $app    = ($headers['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY ? 'live' : 'sandbox';
        $answer = array_key_exists($app, $retire) ? $retire[$app] : [204, ''];

        if ($answer === null) {
            throw new RuntimeException('Operation timed out after 30001 milliseconds with 0 bytes received');
        }

        return $answer;
    };
}

/** The index in World::$httpCalls of the first $method call made with $key as its Bearer token, -1 for none. */
function callIndex(string $method, string $key): int
{
    foreach (World::$httpCalls as $index => $call) {
        if ($call['method'] === $method && ($call['headers']['Authorization'] ?? '') === 'Bearer ' . $key) {
            return $index;
        }
    }

    return -1;
}

admin();
World::$row->custom_data = json_encode(World::connection());
$before = World::$row->custom_data;
retireAnswering();
$messages = pressDisconnect();
$retires  = calls('DELETE', '/key');
$bySandbox = World::$httpCalls[callIndex('DELETE', World::SANDBOX_KEY)] ?? null;
$byLive    = World::$httpCalls[callIndex('DELETE', World::LIVE_KEY)] ?? null;

check('each app\'s key is sent to DELETE /v1/apps/{its app}/key, as its own Bearer token, once, with no body, accepting JSON',
    count($retires) === 2 && $bySandbox !== null && $byLive !== null
    && $bySandbox['url'] === retireUrl(World::SANDBOX_APP) && $byLive['url'] === retireUrl(World::LIVE_APP)
    && $bySandbox['body'] === null && $byLive['body'] === null
    && !isset($bySandbox['headers']['Content-Type']) && ($bySandbox['headers']['Accept'] ?? '') === 'application/json'
    && ($byLive['headers']['Accept'] ?? '') === 'application/json');
check('each after its own event subscription\'s end, while the connection is still stored',
    callIndex('PUT', World::SANDBOX_KEY) >= 0 && callIndex('PUT', World::SANDBOX_KEY) < callIndex('DELETE', World::SANDBOX_KEY)
    && callIndex('PUT', World::LIVE_KEY) >= 0 && callIndex('PUT', World::LIVE_KEY) < callIndex('DELETE', World::LIVE_KEY)
    && $GLOBALS['storedAtRetire'] === [$before, $before]);
check('following no redirect: Joomla\'s curl and stream transports told not to, and its socket transport, which follows any, never chosen',
    $bySandbox !== null && $byLive !== null
    && ($bySandbox['options']['follow_location'] ?? null) === false && ($byLive['options']['follow_location'] ?? null) === false
    && $bySandbox['adapters'] === ['curl', 'stream'] && $byLive['adapters'] === ['curl', 'stream']);
check('the retire routine\'s calls (each subscription\'s read and end, and each DELETE) wait 10 seconds at most, every other call as before',
    timedOut() && count(array_filter(World::$httpCalls, 'isRetireCall')) === 6);
check('both retired (204): the connection is removed, and the admin told today\'s message alone, no warning',
    World::$row->custom_data === '' && count($messages) === 1 && ($messages[0]['type'] ?? '') === 'message'
    && ($messages[0]['text'] ?? '') === DISCONNECTED);
check('the log has a line for each app, with its app id, the status and the plugin\'s own reason',
    logged('Key retired | env=sandbox appId=' . World::SANDBOX_APP . ' status=204 reason=retired')
    && logged('Key retired | env=live appId=' . World::LIVE_APP . ' status=204 reason=retired')
    && logged('Events ended | env=live appId=' . World::LIVE_APP . ' status=200 reason=ended'));

$apps = [
    'live'    => ['name' => 'Live', 'app' => World::LIVE_APP, 'shop' => World::LIVE_SHOP, 'other' => 'sandbox'],
    'sandbox' => ['name' => 'Sandbox', 'app' => World::SANDBOX_APP, 'shop' => World::SANDBOX_SHOP, 'other' => 'live'],
];

foreach ([
    'unreachable'                                 => ['live', null, 'status=0 reason=unreachable'],
    'answered 500'                                => ['sandbox', [500, json_encode(['status' => 500, 'code' => 'internalError',
        'detail' => 'An error occurred.', 'data' => BODY_MARKER])], 'status=500 reason=unexpected_status'],
    'answered 401 (no key of PaymentHood\'s)'     => ['live', [401, json_encode(['type' => 'https://paymenthood.com/developer/#errors',
        'status' => 401, 'code' => 'unauthenticated', 'detail' => 'The key is not valid.', 'marker' => BODY_MARKER])], 'status=401 reason=refused'],
    'answered 403 (under another app\'s id, kept)' => ['sandbox', [403, json_encode(['status' => 403, 'code' => 'forbidden',
        'detail' => 'An error occurred.', 'marker' => BODY_MARKER])], 'status=403 reason=refused'],
    'answered 302 (a redirect, not followed)'     => ['sandbox', [302, ''], 'status=302 reason=unexpected_status'],
    'answered 200 (only 204 is retired)'          => ['live', [200, '{}'], 'status=200 reason=unexpected_status'],
] as $what => [$mode, $answer, $status]) {
    $app   = $apps[$mode];
    $other = $apps[$app['other']];

    admin();
    World::$row->custom_data = json_encode(World::connection());
    retireAnswering([$mode => $answer]);
    $messages = pressDisconnect();
    $said     = implode(' ', array_column($messages, 'text'));

    check("the {$app['name']} app's DELETE $what: the connection is removed all the same", World::$row->custom_data === ''
        && count(calls('DELETE', '/key')) === 2);
    check("and the admin is told today's message and a warning naming that app alone, its shop's page as a link", count($messages) === 2
        && ($messages[0]['type'] ?? '') === 'message' && ($messages[0]['text'] ?? '') === DISCONNECTED
        && ($messages[1]['type'] ?? '') === 'warning' && words($messages[1]['text'] ?? '') === notRetired($app['name'])
        && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps/' . $app['app'] . '/shops/' . $app['shop'] . '"') !== false
        && strpos($said, 'of the ' . $other['name'] . ' app') === false && strpos($said, '/apps/' . $other['app'] . '/') === false);
    check("and the log names that app's key not retired, with the status and the plugin's own reason alone, and the other's retired",
        logged('Key not retired | env=' . $mode . ' appId=' . $app['app'] . ' ' . $status)
        && logged('Key retired | env=' . $app['other'] . ' appId=' . $other['app'])
        && !array_filter(World::$logs, static function (string $line): bool {
            return str_replace(ANSWER_WORDS, '', $line) !== $line || strpos($line, BODY_MARKER) !== false;
        }));
}

admin();
World::$row->custom_data = json_encode(World::connection());
retireAnswering(['sandbox' => null, 'live' => [503, '']]);
$messages = pressDisconnect();
check('neither retired: a warning for each app, after today\'s message', World::$row->custom_data === '' && count($messages) === 3
    && ($messages[0]['text'] ?? '') === DISCONNECTED && words($messages[1]['text'] ?? '') === notRetired('Sandbox')
    && words($messages[2]['text'] ?? '') === notRetired('Live') && ($messages[2]['type'] ?? '') === 'warning');

admin();
$connection                 = World::connection();
$connection['live_shop_id'] = '';
World::$row->custom_data    = json_encode($connection);
retireAnswering(['live' => [503, '']]);
$messages = pressDisconnect();
check('a live app whose shop id the connection lost: its events ended all the same, with its key, which names its shop, then its key\'s DELETE; the key\'s warning alone, linking the console\'s apps',
    callIndex('PUT', World::LIVE_KEY) >= 0 && callIndex('PUT', World::LIVE_KEY) < callIndex('DELETE', World::LIVE_KEY)
    && (World::$httpCalls[callIndex('PUT', World::LIVE_KEY)]['url'] ?? '') === appUrl(World::LIVE_APP, '/event-subscription')
    && World::$row->custom_data === '' && count($messages) === 2 && words($messages[1]['text'] ?? '') === notRetired('Live')
    && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps"') !== false
    && logged('Events ended | env=live appId=' . World::LIVE_APP . ' status=200 reason=ended'));

admin();
$connection               = World::connection();
$connection['live_token'] = World::LIVE_OLD_TOKEN;
World::$row->custom_data  = json_encode($connection);
retireAnswering();
$messages = pressDisconnect();
$retires  = calls('DELETE', '/key');
check('an old token beside a key: the key alone is retired, the token sent nowhere, and no warning for it', count($retires) === 1
    && ($retires[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && array_filter(World::$httpCalls, static function (array $call): bool {
        return strpos((string) json_encode($call), World::LIVE_OLD_TOKEN) !== false;
    }) === []
    && World::$row->custom_data === '' && count($messages) === 1 && ($messages[0]['text'] ?? '') === DISCONNECTED);

admin();
World::$row->custom_data = json_encode(World::connection());
retireAnswering(['live' => [500, '']]);
World::request();
World::$requestMethod  = 'POST';
World::$formTokenValid = true;
World::$post           = [SetupbuttonField::TASK_PARAM => 'disconnect'];
shown((new SetupbuttonField())->getInput());
$enqueued = World::$messages;
foreach ($enqueued as $message) {
    shown($message['message']);
}
check('pressed on the settings: the warning is Joomla\'s enqueued warning beside today\'s message, through the redirect to the settings',
    count($enqueued) === 2 && ($enqueued[0]['type'] ?? '') === 'message' && ($enqueued[1]['type'] ?? '') === 'warning'
    && words($enqueued[1]['message'] ?? '') === notRetired('Live')
    && World::$redirect === '/administrator/index.php?option=com_plugins&view=plugin&layout=edit&extension_id=42'
    && World::$row->custom_data === '');

// The plugin's rule: no key in a log line; and a warning says nothing of PaymentHood's answer.
$lines = array_slice(World::$allLogs, $logStart);
$shownHere = array_slice($seen, $seenStart);
$holds = static function (array $texts, array $values): bool {
    foreach ($texts as $text) {
        foreach ($values as $value) {
            if (strpos($text, $value) !== false) {
                return true;
            }
        }
    }

    return false;
};
check(sprintf('no log line nor message of these disconnects holds a key, a token, nor anything an answer or a transport said '
    . '(%d lines, %d messages)', count($lines), count($shownHere)), count($lines) > 20 && count($shownHere) > 10
    && !$holds(array_merge($lines, $shownHere), array_merge([World::LIVE_KEY, World::SANDBOX_KEY, World::LIVE_OLD_TOKEN, BODY_MARKER], ANSWER_WORDS)));

// ---------------------------------------------------------------------------------------------------------------------
section('Connect: a connect that replaces a connection retires its old keys');

const OLD_PROJECT      = '6a1d0b2f-3c4d-4e5f-9a0b-b2c3d4e5f6a7';
const OLD_LIVE_APP     = 'formerliveapp';
const OLD_LIVE_KEY     = 'ph_live_F0rmerL1veK3yQw8Er4Ty2';
const OLD_LIVE_SHOP    = '1c2d3e4f-5a6b-4c7d-8e9f-0a1b2c3d4e5f';
const OLD_SANDBOX_APP  = 'formersandboxapp';
const OLD_SANDBOX_KEY  = 'ph_sandbox_F0rmerSandb0xK3yZx7Cv';
const OLD_SANDBOX_SHOP = '2d3e4f5a-6b7c-4d8e-9f0a-1b2c3d4e5f6a';
const REPLACED         = 'Connected to project "' . PROJECT_NAME . '". This replaced the connection to project "Old shop".';
const RECONNECTED      = 'Connected to project "' . PROJECT_NAME . '". It was connected to this project before; its keys were replaced with new ones.';

secret(OLD_LIVE_KEY);
secret(OLD_SANDBOX_KEY);

$logStart  = count(World::$allLogs);
$seenStart = count($seen);

/** The connection to another project that a connect replaces: its own apps, shops and keys. */
function oldConnection(): array
{
    return array_merge(World::connection(), [
        'project_id'      => OLD_PROJECT,
        'project_name'    => 'Old shop',
        'live_app_id'     => OLD_LIVE_APP,
        'live_token'      => OLD_LIVE_KEY,
        'live_shop_id'    => OLD_LIVE_SHOP,
        'sandbox_app_id'  => OLD_SANDBOX_APP,
        'sandbox_token'   => OLD_SANDBOX_KEY,
        'sandbox_shop_id' => OLD_SANDBOX_SHOP,
    ]);
}

/**
 * PaymentHood's side of a connect (merchantApi() with $exchange and $subscription), where the DELETE of a key is answered
 * $retire[its app's mode] ([status, body], null for no answer at all; by default 204), and a call 'METHOD key' of $byCall
 * as it says there. The connection stored at each call is kept in $GLOBALS['storedAtCall'], by the call's index.
 */
function connectRetiring(array $retire = [], ?array $exchange = null, ?array $subscription = null, array $byCall = []): void
{
    $GLOBALS['storedAtCall'] = [];
    merchantApi($exchange, $subscription);

    World::$http = (static function (callable $console) use ($retire, $byCall): callable {
        return static function (string $method, string $url, ?string $body = null, array $headers = []) use ($console, $retire, $byCall): array {
            $GLOBALS['storedAtCall'][] = World::$row->custom_data;

            $bearer = substr($headers['Authorization'] ?? '', strlen('Bearer '));
            $answer = array_key_exists($method . ' ' . $bearer, $byCall) ? $byCall[$method . ' ' . $bearer] : false;

            if ($answer === false && $method !== 'DELETE') {
                return $console($method, $url, $body);
            }

            if ($answer === false) {
                $mode   = in_array($bearer, [OLD_LIVE_KEY, World::LIVE_KEY], true) ? 'live' : 'sandbox';
                $answer = array_key_exists($mode, $retire) ? $retire[$mode] : [204, ''];
            }

            if ($answer === null) {
                throw new RuntimeException('Operation timed out after 30001 milliseconds with 0 bytes received');
            }

            return $answer;
        };
    })(World::$http);
}

/** Whether any call carried $value, in its address, its headers or its body. */
function sent(string $value): bool
{
    foreach (World::$httpCalls as $call) {
        if (strpos((string) json_encode($call, JSON_UNESCAPED_SLASHES), $value) !== false) {
            return true;
        }
    }

    return false;
}

admin();
World::$row->custom_data = json_encode(oldConnection());
$before = World::$row->custom_data;
pressConnect();
connectRetiring();
$messages = shownMessages(comeBack());
$exchange = array_search(true, array_map(static function (array $call): bool { return $call['method'] === 'POST'; }, World::$httpCalls), true);
$old      = [callIndex('PUT', OLD_SANDBOX_KEY), callIndex('DELETE', OLD_SANDBOX_KEY), callIndex('PUT', OLD_LIVE_KEY), callIndex('DELETE', OLD_LIVE_KEY)];
$new      = [callIndex('PUT', World::SANDBOX_KEY), callIndex('PUT', World::LIVE_KEY)];
$endedOld = [World::$httpCalls[$old[0]] ?? null, World::$httpCalls[$old[2]] ?? null];
$retired  = [World::$httpCalls[$old[1]] ?? null, World::$httpCalls[$old[3]] ?? null];

check('a connect to another project: each old shop\'s events ended with its old key, at the old app, an address of none',
    $endedOld[0] !== null && $endedOld[1] !== null
    && $endedOld[0]['url'] === appUrl(OLD_SANDBOX_APP, '/event-subscription')
    && $endedOld[1]['url'] === appUrl(OLD_LIVE_APP, '/event-subscription')
    && $endedOld[0]['body'] === '{"url":null}' && $endedOld[1]['body'] === '{"url":null}');
check('then each old key sent to DELETE /v1/apps/{its old app}/key as its own Bearer token, following no redirect',
    count(calls('DELETE', '/key')) === 2 && $retired[0] !== null && $retired[1] !== null
    && $retired[0]['url'] === retireUrl(OLD_SANDBOX_APP) && $retired[1]['url'] === retireUrl(OLD_LIVE_APP) && $old[0] < $old[1] && $old[2] < $old[3]
    && ($retired[0]['options']['follow_location'] ?? null) === false && $retired[1]['adapters'] === ['curl', 'stream']);
$storedAt = static function (int $index): string {
    return (string) (json_decode((string) ($GLOBALS['storedAtCall'][$index] ?? ''), true)['live_token'] ?? '');
};
check('the new connection stored first, then the old one retired (all of it after the exchange), then the new shops subscribed',
    $exchange === 0 && min($old) > 0 && min($new) > max($old)
    && $storedAt($old[0]) === World::LIVE_KEY && $storedAt($old[1]) === World::LIVE_KEY && $storedAt($old[3]) === World::LIVE_KEY);
check('the new connection stored and subscribed as before, the admin told the project it replaced, and no warning',
    (stored()['live_token'] ?? '') === World::LIVE_KEY && (stored()['sandbox_shop_id'] ?? '') === World::SANDBOX_SHOP
    && (stored()['live_events'] ?? '') === '1' && (stored()['sandbox_events'] ?? '') === '1' && count(calls('PUT', '/event-subscription')) === 4
    && count($messages) === 1 && ($messages[0]['type'] ?? '') === 'message' && ($messages[0]['text'] ?? '') === REPLACED);
check('the log has a line for each old app, with its app id', logged('Key retired | env=sandbox appId=' . OLD_SANDBOX_APP)
    && logged('Key retired | env=live appId=' . OLD_LIVE_APP));

admin();
World::$row->custom_data = json_encode(array_merge(World::connection(), ['live_token' => OLD_LIVE_KEY, 'sandbox_token' => OLD_SANDBOX_KEY]));
pressConnect();
connectRetiring();
$messages = shownMessages(comeBack());
check('a reconnect to the same shops: their events not ended (the new subscription replaces them), the old keys retired all the same',
    callIndex('PUT', OLD_LIVE_KEY) === -1 && callIndex('PUT', OLD_SANDBOX_KEY) === -1
    && callIndex('DELETE', OLD_LIVE_KEY) > 0 && callIndex('DELETE', OLD_SANDBOX_KEY) > 0
    && callIndex('PUT', World::LIVE_KEY) > callIndex('DELETE', OLD_LIVE_KEY) && count(calls('PUT', '/event-subscription')) === 2
    && (stored()['live_token'] ?? '') === World::LIVE_KEY && (stored()['live_events'] ?? '') === '1'
    && count($messages) === 1 && ($messages[0]['text'] ?? '') === RECONNECTED);

admin();
World::$row->custom_data = json_encode(World::connection());
pressConnect();
connectRetiring();
shownMessages(comeBack());
check('guard: a key the new connection holds too is never retired', calls('DELETE', '/key') === []
    && (stored()['live_token'] ?? '') === World::LIVE_KEY);

// An old shop whose id the stored connection lost: its key names its shop, but whether the new connection subscribes that
// shop again is told by the shop's id alone.
admin();
World::$row->custom_data = json_encode(array_merge(World::connection(), ['live_token' => OLD_LIVE_KEY, 'live_shop_id' => '',
    'sandbox_token' => OLD_SANDBOX_KEY]));
pressConnect();
connectRetiring();
$messages = shownMessages(comeBack());
check('guard: a reconnect where the old live shop\'s id is lost, the new connection having its app: its events not ended (it may be the shop subscribed again), its key retired, the events\' warning told',
    callIndex('PUT', OLD_LIVE_KEY) === -1 && callIndex('DELETE', OLD_LIVE_KEY) > 0 && callIndex('PUT', World::LIVE_KEY) > callIndex('DELETE', OLD_LIVE_KEY)
    && (stored()['live_events'] ?? '') === '1' && count($messages) === 2 && ($messages[0]['text'] ?? '') === RECONNECTED
    && words($messages[1]['text'] ?? '') === notStopped('Live') && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps"') !== false
    && logged('Events not ended | env=live appId=' . World::LIVE_APP . ' status=none reason=no_shop_id'));

admin();
World::$row->custom_data = json_encode(array_merge(oldConnection(), ['live_shop_id' => '']));
pressConnect();
connectRetiring();
$messages = shownMessages(comeBack());
check('a connect to another project where the old live shop\'s id is lost: its events ended all the same (a shop of another app is never subscribed again), with its key, then its key retired; no warning',
    callIndex('PUT', OLD_LIVE_KEY) > 0 && callIndex('PUT', OLD_LIVE_KEY) < callIndex('DELETE', OLD_LIVE_KEY)
    && (World::$httpCalls[callIndex('PUT', OLD_LIVE_KEY)]['url'] ?? '') === appUrl(OLD_LIVE_APP, '/event-subscription')
    && count($messages) === 1 && ($messages[0]['text'] ?? '') === REPLACED);

$oldApps = [
    'live'    => ['name' => 'Live', 'app' => OLD_LIVE_APP, 'shop' => OLD_LIVE_SHOP, 'other' => 'Sandbox'],
    'sandbox' => ['name' => 'Sandbox', 'app' => OLD_SANDBOX_APP, 'shop' => OLD_SANDBOX_SHOP, 'other' => 'Live'],
];

foreach ([
    'unreachable'  => ['live', null, 'status=0 reason=unreachable'],
    'answered 500' => ['sandbox', [500, json_encode(['status' => 500, 'code' => 'internalError', 'detail' => 'An error occurred.',
        'data' => BODY_MARKER])], 'status=500 reason=unexpected_status'],
    'answered 401' => ['live', [401, json_encode(['status' => 401, 'code' => 'unauthenticated', 'detail' => 'The key is not valid.',
        'marker' => BODY_MARKER])], 'status=401 reason=refused'],
] as $what => [$mode, $answer, $status]) {
    $app = $oldApps[$mode];

    admin();
    World::$row->custom_data = json_encode(oldConnection());
    pressConnect();
    connectRetiring([$mode => $answer]);
    $messages = shownMessages(comeBack());
    $said     = implode(' ', array_column($messages, 'text'));

    check("guard: the old {$app['name']} key's DELETE $what: the new connection stored and subscribed all the same",
        (stored()['live_token'] ?? '') === World::LIVE_KEY && (stored()['live_events'] ?? '') === '1' && (stored()['sandbox_events'] ?? '') === '1');
    check('and beside the connect\'s result, the disconnect\'s warning naming the old app alone, linking its shop\'s page', count($messages) === 2
        && ($messages[0]['text'] ?? '') === REPLACED && ($messages[1]['type'] ?? '') === 'warning'
        && words($messages[1]['text'] ?? '') === notRetired($app['name'])
        && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps/' . $app['app'] . '/shops/' . $app['shop'] . '"') !== false
        && strpos($said, 'of the ' . $app['other'] . ' app') === false);
    check('and the log names that old key not retired, with its app id, the status and the plugin\'s own reason alone',
        logged('Key not retired | env=' . $mode . ' appId=' . $app['app'] . ' ' . $status)
        && !array_filter(World::$logs, static function (string $line): bool {
            return str_replace(ANSWER_WORDS, '', $line) !== $line || strpos($line, BODY_MARKER) !== false;
        }));
}

admin();
World::$row->custom_data = json_encode(oldConnection());
pressConnect();
connectRetiring([], null, null, ['PUT ' . OLD_LIVE_KEY => [500, '']]);
$messages = shownMessages(comeBack());
check('the old live shop\'s events not confirmed ended, its key retired: beside the connect\'s result, the events\' warning alone, linking the old shop',
    count($messages) === 2 && ($messages[0]['text'] ?? '') === REPLACED && ($messages[1]['type'] ?? '') === 'warning'
    && words($messages[1]['text'] ?? '') === notStopped('Live')
    && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps/' . OLD_LIVE_APP . '/shops/' . OLD_LIVE_SHOP . '"') !== false
    && (stored()['live_token'] ?? '') === World::LIVE_KEY);

admin();
World::$row->custom_data = json_encode(oldConnection());
$before = World::$row->custom_data;
pressConnect();
connectRetiring();
World::$writesBeforeFailure = 0;
$messages = shownMessages(comeBack());
check('a connect whose store is refused retires nothing: no old key\'s DELETE, no old shop\'s end, the old connection kept',
    calls('DELETE', '/key') === [] && callIndex('PUT', OLD_LIVE_KEY) === -1 && callIndex('PUT', OLD_SANDBOX_KEY) === -1
    && World::$row->custom_data === $before && ($messages[0]['type'] ?? '') === 'error' && count($messages) === 1);

admin();
World::$row->custom_data = json_encode(oldConnection());
pressConnect();
connectRetiring(['live' => [503, '']], null, [400, problem(400, 'invalidRequest', 'An events address is https.')],
    ['PUT ' . OLD_LIVE_KEY => [200, '{"url":null}'], 'PUT ' . OLD_SANDBOX_KEY => [200, '{"url":null}']]);
$messages = shownMessages(comeBack());
check('a connect whose own subscriptions fail: its errors as before, then the warning', count($messages) === 3
    && ($messages[0]['type'] ?? '') === 'error' && ($messages[1]['type'] ?? '') === 'error'
    && ($messages[2]['type'] ?? '') === 'warning' && words($messages[2]['text'] ?? '') === notRetired('Live'));

foreach ([
    'refused (403)'           => [403, problem(403, 'forbidden')],
    'answered, but not whole' => answer([app(false), app(true, ['shopId' => 'shop-1'])]),
] as $what => $exchangeAnswer) {
    admin();
    World::$row->custom_data = json_encode(oldConnection());
    $before = World::$row->custom_data;
    pressConnect();
    connectRetiring([], $exchangeAnswer);
    shownMessages(comeBack());
    check("guard: a connect whose exchange is $what: no old key retired, no old shop's events ended, the old connection kept",
        calls('DELETE', '/key') === [] && calls('PUT', '/event-subscription') === [] && World::$row->custom_data === $before);
}

admin();
World::$row->custom_data = json_encode(World::connection(false));
World::$row->params      = legacyParams();
pressConnect();
connectRetiring();
shownMessages(comeBack());
check('guard: a store connected by old tokens, connected again: no token sent to be retired, nor anywhere',
    calls('DELETE', '/key') === [] && !sent(World::LIVE_OLD_TOKEN) && !sent(World::SANDBOX_OLD_TOKEN)
    && (stored()['live_token'] ?? '') === World::LIVE_KEY);

admin();
World::$row->custom_data = json_encode(oldConnection());
pressConnect();
$state = (string) (pending()['state'] ?? '');
connectRetiring(['sandbox' => [500, '']]);
World::request([ConnectService::STATE_PARAM => $state, 'projectId' => World::PROJECT_ID, 'authorizationCode' => CODE]);
shown((new SetupbuttonField())->getInput());
$enqueued = World::$messages;
foreach ($enqueued as $message) {
    shown($message['message']);
}
check('back on the settings from the console: the warning is Joomla\'s enqueued warning beside the connect\'s result, through the redirect',
    count($enqueued) === 2 && ($enqueued[0]['message'] ?? '') === REPLACED && ($enqueued[1]['type'] ?? '') === 'warning'
    && words($enqueued[1]['message'] ?? '') === notRetired('Sandbox')
    && World::$redirect === '/administrator/index.php?option=com_plugins&view=plugin&layout=edit&extension_id=42');

$lines     = array_slice(World::$allLogs, $logStart);
$shownHere = array_slice($seen, $seenStart);
check(sprintf('no log line nor message of these connects holds a key, old or new, a token, nor anything an answer or a transport said '
    . 'to the retire routine (%d lines, %d messages)', count($lines), count($shownHere)), count($lines) > 20 && count($shownHere) > 10
    && !$holds(array_merge($lines, $shownHere), array_merge([OLD_LIVE_KEY, OLD_SANDBOX_KEY, World::LIVE_KEY, World::SANDBOX_KEY,
        World::LIVE_OLD_TOKEN, World::SANDBOX_OLD_TOKEN, BODY_MARKER], ANSWER_WORDS)));

// ---------------------------------------------------------------------------------------------------------------------
section('Disconnect and connect: no redirect, the events\' warning, partial connections, one snapshot');

const OTHER_LIVE_KEY     = 'ph_live_0therL1veK3yInTheSandb0xSl0t';
const NEWER_LIVE_KEY     = 'ph_live_N3werL1veK3yAfterARec0nnect';
const NEWER_SANDBOX_KEY  = 'ph_sandbox_N3werSandb0xK3yAfterARec0nnect';
const CONNECTED_AGAIN    = 'The store was connected again while it was being disconnected, so that newer connection was kept.';

secret(OTHER_LIVE_KEY);
secret(NEWER_LIVE_KEY);
secret(NEWER_SANDBOX_KEY);

$logStart  = count(World::$allLogs);
$seenStart = count($seen);

/**
 * PaymentHood's side of a disconnect, by call: 'METHOD key' => [status, body], or null for no answer at all; by default an
 * events' end is answered 200 and a DELETE 204. $during($method, $key) runs as each call arrives, before its answer.
 */
function retireByCall(array $byCall = [], ?callable $during = null): void
{
    World::$http = static function (string $method, string $url, ?string $body = null, array $headers = []) use ($byCall, $during): array {
        $key = substr($headers['Authorization'] ?? '', strlen('Bearer '));

        if ($during !== null) {
            $during($method, $key);
        }

        $answer = array_key_exists($method . ' ' . $key, $byCall) ? $byCall[$method . ' ' . $key]
            : ($method === 'DELETE' ? [204, ''] : ($method === 'GET' ? subscription() : [200, '{"url":null}']));

        if ($answer === null) {
            throw new RuntimeException('Operation timed out after 10001 milliseconds with 0 bytes received');
        }

        return $answer;
    };
}

// E1: every call of the routine that carries a key goes through curl or stream alone, told to follow no redirect.
admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall();
pressDisconnect();
check('a disconnect\'s events\' end follows no redirect either: curl or stream alone, told not to',
    followsNoRedirect(World::$httpCalls[callIndex('PUT', World::SANDBOX_KEY)] ?? null)
    && followsNoRedirect(World::$httpCalls[callIndex('PUT', World::LIVE_KEY)] ?? null));

admin();
World::$row->custom_data = json_encode(oldConnection());
pressConnect();
connectRetiring();
shownMessages(comeBack());
check('nor a connect\'s: the old shops\' events\' end, and its own shops\' subscriptions, which carry the new keys',
    followsNoRedirect(World::$httpCalls[callIndex('PUT', OLD_LIVE_KEY)] ?? null) && followsNoRedirect(World::$httpCalls[callIndex('DELETE', OLD_LIVE_KEY)] ?? null)
    && followsNoRedirect(World::$httpCalls[callIndex('PUT', World::LIVE_KEY)] ?? null)
    && followsNoRedirect(World::$httpCalls[callIndex('PUT', World::SANDBOX_KEY)] ?? null));

// E5: an events' end not confirmed is told apart from the key's retirement.
foreach ([
    'answered 500' => [[500, json_encode(['code' => 'internalError', 'detail' => 'An error occurred.'])], 'status=500 reason=unexpected_status'],
    'unreachable'  => [null, 'status=0 reason=unreachable'],
    'answered 401' => [[401, json_encode(['status' => 401, 'code' => 'unauthenticated', 'detail' => 'The key is not valid.'])], 'status=401 reason=refused'],
] as $what => [$answer, $status]) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    retireByCall(['PUT ' . World::LIVE_KEY => $answer]);
    $messages = pressDisconnect();
    check("the live shop's events' end $what, its key retired (204): the disconnect's message, then the events' warning alone, linking the shop",
        World::$row->custom_data === '' && count($messages) === 2 && ($messages[0]['text'] ?? '') === DISCONNECTED
        && ($messages[1]['type'] ?? '') === 'warning' && words($messages[1]['text'] ?? '') === notStopped('Live')
        && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps/' . World::LIVE_APP . '/shops/' . World::LIVE_SHOP . '"') !== false
        && logged('Events not ended | env=live appId=' . World::LIVE_APP . ' ' . $status)
        && logged('Key retired | env=live appId=' . World::LIVE_APP . ' status=204 reason=retired'));
}

// E8: a key's mode is its own prefix's; any shop's key is retired, whatever its slot or what else the connection lacks.
admin();
$connection                  = World::connection();
$connection['sandbox_token'] = OTHER_LIVE_KEY;
World::$row->custom_data     = json_encode($connection);
retireByCall(['DELETE ' . OTHER_LIVE_KEY => [500, '']]);
$messages = pressDisconnect();
check('a live key in the sandbox slot: retired all the same, and its warning names the Live app, linking the slot\'s shop',
    callIndex('DELETE', OTHER_LIVE_KEY) >= 0 && callIndex('DELETE', World::LIVE_KEY) >= 0 && count($messages) === 2
    && words($messages[1]['text'] ?? '') === notRetired('Live')
    && strpos($messages[1]['text'] ?? '', 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/shops/' . World::SANDBOX_SHOP . '"') !== false);

admin();
$connection = World::connection();
unset($connection['live_app_id']);
World::$row->custom_data = json_encode($connection);
retireByCall();
$messages = pressDisconnect();
check('a stored connection with no live app id: its subscription can\'t be read, so neither it nor the live key is touched, and the admin told so in one sentence',
    callIndex('GET', World::LIVE_KEY) === -1 && callIndex('DELETE', World::LIVE_KEY) === -1 && callIndex('PUT', World::LIVE_KEY) === -1
    && callIndex('DELETE', World::SANDBOX_KEY) >= 0 && World::$row->custom_data === '' && count($messages) === 2
    && words($messages[1]['text'] ?? '') === leftUnread('Live', 'cleared')
    && logged('Key and events left | env=live appId= status=none reason=no_app_id'));

admin();
$connection                  = World::connection();
$connection['live_token']    = 'ph_test_N0tALiveN0rASandb0xK3y';
$connection['sandbox_token'] = 'ph_sandbox_ has a space';
World::$row->custom_data     = json_encode($connection);
retireByCall();
pressDisconnect();
check('a key of no known mode, or not of a key\'s form, is sent nowhere', World::$httpCalls === [] && World::$row->custom_data === '');

// E2: one snapshot, and a connection stored meanwhile is kept.
$newer = array_merge(World::connection(), ['live_token' => NEWER_LIVE_KEY, 'sandbox_token' => NEWER_SANDBOX_KEY]);

admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall([], static function (string $method, string $key) use ($newer): void {
    if ($method === 'PUT' && $key === World::SANDBOX_KEY) {
        World::$row->custom_data = json_encode($newer);
    }
});
$messages = pressDisconnect();
check('guard: every call of a disconnect is made with the keys read at its start, a connection stored meanwhile never read',
    count(World::$httpCalls) === 6 && callIndex('DELETE', World::LIVE_KEY) >= 0 && callIndex('PUT', World::LIVE_KEY) >= 0
    && !sent(NEWER_LIVE_KEY) && !sent(NEWER_SANDBOX_KEY));
check('and that newer connection is kept, the admin told so', World::$row->custom_data === json_encode($newer)
    && count($messages) === 1 && ($messages[0]['type'] ?? '') === 'warning' && ($messages[0]['text'] ?? '') === CONNECTED_AGAIN);

admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall(['DELETE ' . World::LIVE_KEY => [500, '']], static function (string $method, string $key) use ($newer): void {
    if ($method === 'DELETE' && $key === World::LIVE_KEY) {
        World::$row->custom_data = json_encode($newer);
    }
});
$messages = pressDisconnect();
check('a reconnect stored while the last DELETE is on its way survives, the admin told so, the old key\'s warning still shown',
    World::$row->custom_data === json_encode($newer) && count($messages) === 2 && ($messages[0]['text'] ?? '') === CONNECTED_AGAIN
    && words($messages[1]['text'] ?? '') === notRetired('Live'));

$lines     = array_slice(World::$allLogs, $logStart);
$shownHere = array_slice($seen, $seenStart);
check(sprintf('no log line nor message of these holds a key, a token, nor anything an answer or a transport said (%d lines, %d messages)',
    count($lines), count($shownHere)), count($lines) > 20 && count($shownHere) > 10
    && !$holds(array_merge($lines, $shownHere), array_merge([OLD_LIVE_KEY, OLD_SANDBOX_KEY, OTHER_LIVE_KEY, NEWER_LIVE_KEY, NEWER_SANDBOX_KEY,
        World::LIVE_KEY, World::SANDBOX_KEY], ANSWER_WORDS)));

// ---------------------------------------------------------------------------------------------------------------------
section('A copy of the store, or a shop another site took: each old key retired, and its events ended, only where they come to this site');

/** Another site of the store's: its staging copy, at its own address. */
const STAGING_ROOT       = 'https://staging.shop.example/';
const STAGING_EVENTS_URL = 'https://staging.shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1';

$logStart = count(World::$allLogs);

// A staging site made from the store: its cloned database holds the store's own connection, its keys and its address.
admin();
World::$siteRoot         = STAGING_ROOT;
World::$row->custom_data = json_encode(World::connection());
retireByCall();
$messages = pressDisconnect();
check('a disconnect on a copy of the store: each app\'s subscription read with the old key, whose address is the store\'s, so neither ended nor the key retired',
    count(calls('GET', '/event-subscription')) === 2 && calls('PUT', '/event-subscription') === [] && calls('DELETE', '/key') === []);
check('the copy\'s connection cleared all the same, and for each app the admin told in one sentence what was left and why, naming the store\'s site',
    World::$row->custom_data === '' && count($messages) === 3 && ($messages[0]['text'] ?? '') === DISCONNECTED
    && ($messages[1]['type'] ?? '') === 'warning' && words($messages[1]['text'] ?? '') === leftOtherSite('Sandbox', 'shop.example', 'cleared')
    && words($messages[2]['text'] ?? '') === leftOtherSite('Live', 'shop.example', 'cleared'));

// The same copy reconnecting: its old subscriptions read before its new ones are set.
admin();
World::$siteRoot         = STAGING_ROOT;
World::$row->custom_data = json_encode(oldConnection());
pressConnect();
connectRetiring();
$messages = shownMessages(comeBack());
check('a reconnect on a copy of the store: each old subscription read with its old key before the new one is set, the store\'s: neither ended nor the old key retired',
    callIndex('GET', OLD_LIVE_KEY) > 0 && callIndex('GET', OLD_LIVE_KEY) < callIndex('PUT', World::LIVE_KEY)
    && callIndex('GET', OLD_SANDBOX_KEY) > 0 && callIndex('GET', OLD_SANDBOX_KEY) < callIndex('PUT', World::SANDBOX_KEY)
    && callIndex('PUT', OLD_LIVE_KEY) === -1 && callIndex('PUT', OLD_SANDBOX_KEY) === -1 && calls('DELETE', '/key') === []);
check('the copy\'s new connection stored, its shops subscribed to its own address, and beside the result, a sentence for each app of what was left',
    (stored()['live_token'] ?? '') === World::LIVE_KEY && subscribedUrl() === STAGING_EVENTS_URL && count($messages) === 3
    && ($messages[0]['text'] ?? '') === REPLACED && words($messages[1]['text'] ?? '') === leftOtherSite('Sandbox', 'shop.example', 'replaced')
    && words($messages[2]['text'] ?? '') === leftOtherSite('Live', 'shop.example', 'replaced'));

// The store's own disconnect, where another site took its live shop's events since (its copy connected later, or another store).
admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall(['GET ' . World::LIVE_KEY => subscription(STAGING_EVENTS_URL)]);
$messages = pressDisconnect();
check('a disconnect where the live shop\'s events go to another site: neither its subscription ended nor its key retired; the sandbox app\'s, this site\'s, both',
    callIndex('GET', World::LIVE_KEY) >= 0 && callIndex('PUT', World::LIVE_KEY) === -1 && callIndex('DELETE', World::LIVE_KEY) === -1
    && callIndex('PUT', World::SANDBOX_KEY) > callIndex('GET', World::SANDBOX_KEY) && callIndex('DELETE', World::SANDBOX_KEY) > callIndex('PUT', World::SANDBOX_KEY));
check('the connection cleared here, the admin told the live app\'s key and events were left, naming the other site',
    World::$row->custom_data === '' && count($messages) === 2 && words($messages[1]['text'] ?? '') === leftOtherSite('Live', 'staging.shop.example', 'cleared'));
check('and the log says why each was left or retired', logged('Key and events left | env=live appId=' . World::LIVE_APP . ' status=200 reason=another_site')
    && logged('Events ended | env=sandbox appId=' . World::SANDBOX_APP . ' status=200 reason=ended')
    && logged('Key retired | env=sandbox appId=' . World::SANDBOX_APP . ' status=204 reason=retired'));

admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall(['GET ' . World::LIVE_KEY => subscription(null)]);
$messages = pressDisconnect();
check('a shop with no subscription: nothing to end, its key retired, no warning, and the log says so', callIndex('PUT', World::LIVE_KEY) === -1
    && callIndex('DELETE', World::LIVE_KEY) > callIndex('GET', World::LIVE_KEY) && count($messages) === 1
    && logged('Events ended | env=live appId=' . World::LIVE_APP . ' status=200 reason=no_subscription'));

admin();
World::$row->custom_data = json_encode(World::connection());
retireByCall(['GET ' . World::LIVE_KEY => [401, problem(401, 'unauthenticated')]]);
$messages = pressDisconnect();
check('a subscription read refused (401): the key works no more, so nothing is retired nor ended, nothing more said, the connection cleared',
    callIndex('PUT', World::LIVE_KEY) === -1 && callIndex('DELETE', World::LIVE_KEY) === -1 && World::$row->custom_data === ''
    && count($messages) === 1 && ($messages[0]['text'] ?? '') === DISCONNECTED
    && logged('Key not sent | env=live appId=' . World::LIVE_APP . ' status=401 reason=key_no_longer_works'));

foreach ([
    'unreachable'                     => [null, 'status=0 reason=subscription_unreachable'],
    'a fault of PaymentHood\'s (500)' => [[500, problem(500, 'internalError')], 'status=500 reason=subscription_unexpected_status'],
    'a gateway\'s timeout (504)'      => [[504, ''], 'status=504 reason=subscription_unexpected_status'],
    'refused otherwise (403)'         => [[403, problem(403, 'forbidden')], 'status=403 reason=subscription_refused'],
    'answered with no address'        => [[200, '{"isSigningEnabled":true}'], 'status=200 reason=subscription_not_understood'],
    'answered with no object'         => [[200, '"https://shop.example/"'], 'status=200 reason=subscription_not_understood'],
    'answered an address no text'     => [[200, '{"url":7}'], 'status=200 reason=subscription_not_understood'],
] as $what => [$read, $status]) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    retireByCall(['GET ' . World::LIVE_KEY => $read]);
    $messages = pressDisconnect();
    check("a subscription whose read is $what: neither ended nor its key retired, the connection cleared, and the admin told in one sentence",
        callIndex('PUT', World::LIVE_KEY) === -1 && callIndex('DELETE', World::LIVE_KEY) === -1 && World::$row->custom_data === ''
        && count($messages) === 2 && words($messages[1]['text'] ?? '') === leftUnread('Live', 'cleared')
        && logged('Key and events left | env=live appId=' . World::LIVE_APP . ' ' . $status));
}

foreach ([
    'in capitals, with the https port written'      => 'HTTPS://Shop.Example:443/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1',
] as $what => $address) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    retireByCall(['GET ' . World::LIVE_KEY => subscription($address)]);
    pressDisconnect();
    check("this site's address $what is its own: ended, then its key retired", callIndex('PUT', World::LIVE_KEY) > callIndex('GET', World::LIVE_KEY)
        && callIndex('DELETE', World::LIVE_KEY) > callIndex('PUT', World::LIVE_KEY));
}

foreach ([
    'to an address below another folder of the host' => ['https://shop.example/staging/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', 'shop.example/staging'],
    'to an address of another query'                 => [EVENTS_URL . '&copy=2', 'shop.example'],
    'to an address over http'                        => ['http://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', 'http://shop.example'],
    'to an address on another port'                  => ['https://shop.example:8443/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', 'shop.example:8443'],
    'to what is no address'                          => ['not an address', 'not an address'],
] as $what => [$address, $site]) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    retireByCall(['GET ' . World::LIVE_KEY => subscription($address)]);
    $messages = pressDisconnect();
    check("a subscription $what is another site's: neither touched, the admin told, naming it as $site", callIndex('PUT', World::LIVE_KEY) === -1
        && callIndex('DELETE', World::LIVE_KEY) === -1 && count($messages) === 2 && words($messages[1]['text'] ?? '') === leftOtherSite('Live', $site, 'cleared'));
}

// A damaged stored connection, its live shop's id lost, follows the same read for its old key.
foreach ([
    'this site\'s own: ended, and the key retired' => [subscription(), true, true, 1],
    'none: the key retired'                         => [subscription(null), false, true, 1],
    'another site\'s: neither touched'              => [subscription(STAGING_EVENTS_URL), false, false, 2],
] as $what => [$read, $ended, $retired, $told]) {
    admin();
    $connection                 = World::connection();
    $connection['live_shop_id'] = '';
    World::$row->custom_data    = json_encode($connection);
    retireByCall(['GET ' . World::LIVE_KEY => $read]);
    $messages = pressDisconnect();
    check("a disconnect of a connection that lost its live shop's id, its subscription $what",
        (callIndex('PUT', World::LIVE_KEY) >= 0) === $ended && (callIndex('DELETE', World::LIVE_KEY) >= 0) === $retired && count($messages) === $told
        && World::$row->custom_data === '');
}

// The rule the five plugins share, of whether a subscription's address is one of this installation's.
$isOwnAddress = new ReflectionMethod(ConnectService::class, 'isOwnAddress');
$isOwnAddress->setAccessible(true);
$own = 'https://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1';

foreach ([
    'the same address'                                         => [$own, $own, true],
    'its scheme in capitals'                                   => ['HTTPS://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, true],
    'its host in capitals'                                     => ['https://SHOP.Example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, true],
    'https\'s default port written (443)'                       => ['https://shop.example:443/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, true],
    'http\'s default port written (80), of an http address'    => ['http://shop.example:80/index.php?a=1', 'http://shop.example/index.php?a=1', true],
    'http\'s port (80) on an https address'                    => ['https://shop.example:80/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'https\'s port (443) on an http address'                   => ['http://shop.example:443/index.php?a=1', 'http://shop.example/index.php?a=1', false],
    'http for https'                                           => ['http://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'another port'                                             => ['https://shop.example:8443/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'its path in another case'                                 => ['https://shop.example/Index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'its query in another case'                                => ['https://shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&PAYMENTHOOD_EVENTS=1', $own, false],
    'its path percent-encoded (no decoding)'                   => ['https://shop.example/index%2Ephp?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'its query percent-encoded (no decoding)'                  => ['https://shop.example/index.php?option=com%5Fvirtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'its query\'s parts in another order'                      => ['https://shop.example/index.php?view=vmplg&option=com_virtuemart&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'an empty query written'                                   => ['https://shop.example/index.php?', 'https://shop.example/index.php', false],
    'no path for the root\'s'                                  => ['https://shop.example', 'https://shop.example/', false],
    'a fragment written'                                       => [$own . '#events', $own, false],
    'a user written'                                           => ['https://someone@shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1', $own, false],
    'port 80 of a scheme with no default of the rule\'s'       => ['ftp://shop.example:80/events', 'ftp://shop.example/events', false],
    'what is no address'                                       => ['shop.example/index.php', 'shop.example/index.php', false],
] as $what => [$address, $ours, $same]) {
    check("the address rule: $what is " . ($same ? 'this installation\'s' : 'another\'s'), $isOwnAddress->invoke(null, $address, [$ours]) === $same);
}

// Joomla's Live Site and this site's address as the admin's request has it are both this site's.
foreach ([
    'that of this site\'s address as the admin\'s request has it' => EVENTS_URL,
    'that of Joomla\'s Live Site'                                 => 'https://www.shop.example/index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&paymenthood_events=1',
] as $what => $address) {
    admin();
    World::$liveSite = 'https://www.shop.example';
    World::$row->custom_data = json_encode(World::connection());
    retireByCall(['GET ' . World::LIVE_KEY => subscription($address)]);
    pressDisconnect();
    check("a store whose Live Site is another of its addresses: a subscription to $what is its own, ended and its key retired",
        callIndex('PUT', World::LIVE_KEY) > callIndex('GET', World::LIVE_KEY) && callIndex('DELETE', World::LIVE_KEY) > callIndex('PUT', World::LIVE_KEY));
}

// A connect that replaces a connection reads each old subscription before it sets the new ones, by the same rule.
foreach ([
    'another site\'s: neither touched'             => [subscription(STAGING_EVENTS_URL), false, false, leftOtherSite('Live', 'staging.shop.example', 'replaced')],
    'none: its old key retired'                    => [subscription(null), false, true, ''],
    'not read (503): neither touched'              => [[503, ''], false, false, leftUnread('Live', 'replaced')],
    'refused (401): its old key works no more'     => [[401, problem(401, 'unauthenticated')], false, false, ''],
    'this site\'s own: ended, its old key retired' => [subscription(), true, true, ''],
] as $what => [$read, $ended, $retired, $said]) {
    admin();
    World::$row->custom_data = json_encode(oldConnection());
    pressConnect();
    connectRetiring([], null, null, ['GET ' . OLD_LIVE_KEY => $read]);
    $messages = shownMessages(comeBack());
    check("a connect to another project, its old live subscription $what; the new connection stored and subscribed all the same",
        callIndex('GET', OLD_LIVE_KEY) > 0 && callIndex('GET', OLD_LIVE_KEY) < callIndex('PUT', World::LIVE_KEY)
        && (callIndex('PUT', OLD_LIVE_KEY) >= 0) === $ended && (callIndex('DELETE', OLD_LIVE_KEY) >= 0) === $retired
        && callIndex('DELETE', OLD_SANDBOX_KEY) > 0 && (stored()['live_events'] ?? '') === '1' && ($messages[0]['text'] ?? '') === REPLACED
        && count($messages) === ($said === '' ? 1 : 2) && ($said === '' || words($messages[1]['text'] ?? '') === $said));
}

admin();
World::$row->custom_data = json_encode(array_merge(World::connection(), ['live_token' => OLD_LIVE_KEY, 'live_shop_id' => '',
    'sandbox_token' => OLD_SANDBOX_KEY]));
pressConnect();
connectRetiring([], null, null, ['GET ' . OLD_LIVE_KEY => subscription(STAGING_EVENTS_URL)]);
$messages = shownMessages(comeBack());
check('a reconnect of a damaged connection (its live shop\'s id lost), its old live subscription another site\'s: neither touched, the admin told',
    callIndex('PUT', OLD_LIVE_KEY) === -1 && callIndex('DELETE', OLD_LIVE_KEY) === -1 && callIndex('DELETE', OLD_SANDBOX_KEY) > 0
    && count($messages) === 2 && words($messages[1]['text'] ?? '') === leftOtherSite('Live', 'staging.shop.example', 'replaced'));

admin();
pressConnect();
merchantApi(null, null, null, null, subscription(STAGING_EVENTS_URL));
$messages = shownMessages(comeBack());
check('the latest connect takes the events: each shop subscribed to this site\'s address, with no old connection to read for',
    count(calls('PUT', '/event-subscription')) === 2 && calls('GET', '/event-subscription') === [] && subscribedUrl() === EVENTS_URL
    && (stored()['live_events'] ?? '') === '1' && ($messages[0]['type'] ?? '') === 'message');

check(sprintf('no log line of these holds a key, nor a line of what was left an address (%d lines)', count(World::$allLogs) - $logStart),
    !$holds(array_slice(World::$allLogs, $logStart), [World::LIVE_KEY, World::SANDBOX_KEY, OLD_LIVE_KEY, OLD_SANDBOX_KEY])
    && array_filter(array_slice(World::$allLogs, $logStart), static function (string $line): bool {
        return strpos($line, 'Key and events left') !== false && (strpos($line, '://') !== false || strpos($line, '.example') !== false);
    }) === []);

// ---------------------------------------------------------------------------------------------------------------------
section('Every call that carries a key: curl or stream alone, following no redirect');

/**
 * Whether a call went through Joomla's curl or stream transport alone, told to follow no redirect: never the socket
 * transport, the stand-in's first where a call names none, which follows any redirect with the request's headers.
 */
function keptFromRedirects(array $call): bool
{
    return followsNoRedirect($call) && in_array($call['transport'], ['curl', 'stream'], true);
}

admin();
World::$http = static function (): array {
    return [200, json_encode(['payments' => []])];
};
$client = new ApiClient(World::LIVE_APP, World::LIVE_KEY);

foreach ([
    'the app\'s read'                        => static function () use ($client): void { $client->getApp(); },
    'the read of its gateways for a currency' => static function () use ($client): void { $client->listGateways('EUR'); },
    'the read of all its gateways'           => static function () use ($client): void { $client->listGateways(); },
    'its shop\'s events, set'                => static function () use ($client): void { $client->setEventSubscription(EVENTS_URL, 'events-token'); },
    'its shop\'s events, ended'              => static function () use ($client): void { $client->endEventSubscription(); },
    'its key\'s retirement'                  => static function () use ($client): void { $client->retireKey(); },
    'a payment\'s create'                    => static function () use ($client): void { $client->createPayment(['referenceId' => '42']); },
    'a payment\'s read'                      => static function () use ($client): void { $client->getPayment('pay_1'); },
    'a payment\'s read by its reference'     => static function () use ($client): void { $client->findPayment('42'); },
    'a checkout session'                     => static function () use ($client): void { $client->createCheckoutSession('pay_1'); },
] as $what => $call) {
    World::request();
    $call();
    check("merchant API, $what, with the key: curl or stream alone, following no redirect, never the socket transport",
        count(World::$httpCalls) === 1 && keptFromRedirects(World::$httpCalls[0])
        && (World::$httpCalls[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY);
}

// Every public call of the client, with what its parameters take: a call added later is enumerated here too.
World::request();
$enumerated = [];

foreach ((new ReflectionClass(ApiClient::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
    if ($method->isStatic() || $method->isConstructor()) {
        continue;
    }

    // its required parameters alone: an optional one (a timeout, a currency) keeps its default
    $arguments = [];
    foreach ($method->getParameters() as $parameter) {
        if ($parameter->isOptional()) {
            break;
        }

        $arguments[] = (string) $parameter->getType() === 'array' ? ['referenceId' => '42'] : 'x-' . $parameter->getName();
    }

    $method->invokeArgs($client, $arguments);
    $enumerated[] = $method->getName();
}

/** Whether a call carries a credential: the shop's key in its Authorization header, or the connect's code in its body. */
function carriesCredential(array $call): bool
{
    return isset($call['headers']['Authorization']) || strpos((string) $call['body'], 'x-authorizationCode') !== false;
}

$withCredential = array_filter(World::$httpCalls, 'carriesCredential');
$anonymous      = array_filter(World::$httpCalls, static function (array $call): bool { return !carriesCredential($call); });

check(sprintf('every public call of the client (%d, enumerated): each request with a credential, the shop\'s key or the connect\'s code, '
    . 'through curl or stream alone, following no redirect (%d requests)', count($enumerated), count($withCredential)),
    count($withCredential) >= 10 && array_filter($withCredential, static function (array $call): bool { return !keptFromRedirects($call); }) === []
    && count(array_filter($withCredential, static function (array $call): bool { return !isset($call['headers']['Authorization']); })) === 1);
check('every call to the merchant API, none to the console API', count(World::$httpCalls) === count($enumerated)
    && array_filter(World::$httpCalls, static function (array $call): bool {
        return strpos($call['url'], MERCHANT . '/v1/') !== 0;
    }) === []);
check('guard: a call that carries none (the providers) keeps Joomla\'s own choice of transport',
    count($anonymous) === 1 && array_filter($anonymous, static function (array $call): bool { return $call['adapters'] !== null; }) === []
    && strpos((string) (array_values($anonymous)[0]['url'] ?? ''), MERCHANT . '/v1/providers') === 0);

World::request();
World::$http = static function (string $method, string $url): array {
    return strpos($url, 'https://elsewhere.example/') === 0 ? [200, json_encode(['paymentId' => 'pay_1', 'status' => 'captured'])]
        : [302, '', ['Location' => 'https://elsewhere.example/took-the-key']];
};
$reply = $client->getPayment('pay_1');
check('a keyed call answered 302: not followed, the key sent to no other address, the 302 its answer (a failure, as any but 2xx)',
    $reply['status'] === 302 && count(World::$httpCalls) === 1 && strpos(World::$httpCalls[0]['url'], 'https://merchant-api.paymenthood.com/') === 0);

World::request();
World::$transports = ['socket'];
World::$http       = static function (): array {
    return [200, '[]'];
};
$reply     = $client->createPayment(['referenceId' => '42']);
$providers = $client->fetchProviders();
check('a server whose Joomla has neither curl nor stream: no call with the key is made, the client answering as PaymentHood unreachable (0); one without is',
    $reply['status'] === 0 && count(World::$httpCalls) === 1 && World::$httpCalls[0]['transport'] === 'socket'
    && !isset(World::$httpCalls[0]['headers']['Authorization']));
World::$transports = ['socket', 'curl', 'stream'];

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down or shown');

foreach ([World::LIVE_KEY, World::SANDBOX_KEY, World::LIVE_SIGNING_SECRET, World::SANDBOX_SIGNING_SECRET, World::LIVE_WEBHOOK_TOKEN,
    World::SANDBOX_WEBHOOK_TOKEN, World::LIVE_OLD_TOKEN, World::SANDBOX_OLD_TOKEN] as $value) {
    secret($value);
    secret(substr($value, 0, 6) === 'whsec_' ? substr($value, 6) : $value);
}

$found = [];
foreach (array_merge(World::$allLogs, $seen) as $text) {
    foreach (array_keys($secrets) as $value) {
        if ($value !== '' && strpos($text, (string) $value) !== false) {
            $found[] = $value;
        }
    }
}

check(sprintf('no log line, message or settings page holds a key, a token, a signing secret, the code, the verifier or the state '
    . '(%d lines, %d pages and messages, %d values)', count(World::$allLogs), count($seen), count($secrets))
    . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
    $found === [] && count(World::$allLogs) > 20 && count($seen) > 20 && count($secrets) > 15);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();

exit($failures === 0 ? 0 : 1);
