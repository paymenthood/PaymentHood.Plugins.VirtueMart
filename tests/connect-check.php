<?php
// Plain-PHP checks of the plugin's connect to a Paymenthood project on the merchant API version 2, and of the settings
// that show the connection. No Joomla:
//   php tests/connect-check.php
// Exits 1 when an expectation fails.
//
// ConnectService, ConnectionStore and the settings' field run against the stand-ins in tests/support/fake-virtuemart.php
// (the administrator's user, request, session and document, and the plugin's row of #__extensions, which takes the
// connect's writes here), and PaymentHood's side is a stand-in too (console() below): so these check the plugin's own
// requests and what it stores, and not Joomla's forms around them.

use PaymentHood\Plugin\Payment\Paymenthood\Field\SetupbuttonField;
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
const CONSOLE_API  = 'https://console-api.paymenthood.com/api';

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
    console();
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
        'authorizationCode'    => $isSandbox ? World::SANDBOX_KEY : World::LIVE_KEY,
        'apiKey'               => $isSandbox ? World::SANDBOX_KEY : World::LIVE_KEY,
        'webhookSigningSecret' => $isSandbox ? World::SANDBOX_SIGNING_SECRET : World::LIVE_SIGNING_SECRET,
    ];
}

/** The connect's answer with these apps. */
function answer(array $apps): array
{
    return [200, json_encode(['projectId' => World::PROJECT_ID, 'projectName' => PROJECT_NAME, 'apps' => $apps], JSON_UNESCAPED_SLASHES)];
}

/** The console's list of an app's checkout methods, for an app with a gateway: the card, and a provider's page. */
const CHECKOUT_METHODS = [
    ['checkoutMethod' => 'CreditCard', 'paymentCheckoutMethodItems' => []],
    ['checkoutMethod' => 'ProviderHostedPage', 'paymentCheckoutMethodItems' => [['paymentProfile' => ['paymentProfileId' => 12,
        'paymentProvider' => ['provider' => 'PayPal', 'iconUri1' => 'https://cdn.paymenthood.com/icons/paypal.svg']]]]],
];

/**
 * Paymenthood's side: the exchange answers $exchange (by default the project and both apps), an event subscription
 * $subscription (by default 200), an app's read $app (by default active, its setup completed), the console's anonymous
 * list of an app's checkout methods $methods (by default the list of an app with a gateway).
 */
function console(?array $exchange = null, ?array $subscription = null, ?array $app = null, ?array $methods = null,
    ?array $profiles = null): void
{
    World::$http = static function (string $method, string $url, ?string $body = null) use ($exchange, $subscription, $app, $methods,
        $profiles): array {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'POST' && $path === '/api/projects/' . World::PROJECT_ID . '/connections') {
            return $exchange ?? answer([app(false), app(true)]);
        }

        if ($method === 'PUT' && preg_match('#^/api/apps/[^/]+/shops/[^/]+/event-subscription$#', $path) === 1) {
            return $subscription ?? [200, json_encode(['url' => json_decode((string) $body, true)['url'] ?? null], JSON_UNESCAPED_SLASHES)];
        }

        if ($method === 'GET' && preg_match('#^/v2/apps/([^/]+)$#', $path, $match) === 1) {
            return $app ?? [200, json_encode(['appId' => $match[1], 'isSandbox' => $match[1] === World::SANDBOX_APP, 'isActive' => true,
                'isSetupCompleted' => true])];
        }

        if ($method === 'GET' && preg_match('#^/api/apps/[^/]+/payment-profiles/payment-checkout-methods$#', $path) === 1) {
            return $methods ?? [200, json_encode(CHECKOUT_METHODS, JSON_UNESCAPED_SLASHES)];
        }

        // version 2's list of the app's gateways that take a currency: the Test provider, as a new sandbox app has it
        if ($method === 'GET' && preg_match('#^/v2/apps/[^/]+/payment-profiles$#', $path) === 1) {
            return $profiles ?? [200, json_encode([['profileId' => 'profile-1', 'providerType' => 'Test', 'paymentMethodType' => null]])];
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

/** Whether every call waited 10 s at most to connect and 30 s at most in all. */
function timedOut(): bool
{
    foreach (World::$httpCalls as $call) {
        $curl = $call['options']['transport.curl'] ?? [];

        if ($call['timeout'] !== 30 || ($curl[CURLOPT_CONNECTTIMEOUT] ?? null) !== 10 || ($curl[CURLOPT_TIMEOUT] ?? null) !== 30) {
            return false;
        }
    }

    return World::$httpCalls !== [];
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
section('Connect: the console is asked for keys of version 2');

admin();
$redirect = pressConnect();
$pending  = pending();
parse_str((string) parse_url($redirect, PHP_URL_QUERY), $query);

check('the browser goes to the console\'s connect page', strpos($redirect, 'https://console.paymenthood.com/connect?') === 0);
check('with apiVersion=2', ($query['apiVersion'] ?? null) === '2' && substr($redirect, -strlen('&apiVersion=2')) === '&apiVersion=2');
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
$exchanges = calls('POST', '/api/projects/' . World::PROJECT_ID . '/connections');
$sent      = json_decode((string) ($exchanges[0]['body'] ?? ''), true);
$saved     = stored();

check('the code and the verifier are traded once, at the console API, the code as the Bearer token', count($exchanges) === 1
    && $exchanges[0]['url'] === CONSOLE_API . '/projects/' . World::PROJECT_ID . '/connections'
    && ($exchanges[0]['headers']['Authorization'] ?? '') === 'Bearer ' . CODE);
check('the exchange\'s body asks for version 2', $sent === ['codeVerifier' => $pending['codeVerifier'] ?? null, 'apiVersion' => 2]);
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

    check("the $mode app's: at its shop, with its own key", $put['url'] === CONSOLE_API . '/apps/' . $appId . '/shops/' . $shopId . '/event-subscription'
        && ($put['headers']['Authorization'] ?? '') === 'Bearer ' . $key && ($put['headers']['Content-Type'] ?? '') === 'application/json');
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
    && (stored()['live_events'] ?? null) === '' && ConnectionStore::isV2(stored()) && (stored()['site_url'] ?? '') === 'http://localhost/');

admin();
pressConnect();
console(null, [400, json_encode(['typeName' => 'ArgumentException', 'message' => 'An events address is https.'])]);
$messages = shownMessages(comeBack());
check('a subscription PaymentHood refuses: an error for each app, in the language file\'s words, and no success', count($messages) === 2
    && ($messages[0]['text'] ?? '') === htmlspecialchars(sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED'), 'Sandbox'), ENT_QUOTES)
    && ($messages[1]['type'] ?? '') === 'error' && strpos(implode(' ', array_column($messages, 'text')), 'Connected to project') === false);
check('and the log has the console\'s reason', logged('An events address is https.'));

admin();
pressConnect();
World::$writesBeforeFailure = 1;
$messages = shownMessages(comeBack());
check('subscriptions set, but not saved with the connection: the admin is told so, in the language file\'s words, and no success',
    count($messages) === 1 && ($messages[0]['type'] ?? '') === 'error'
    && ($messages[0]['text'] ?? '') === htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_NOT_SAVED_WHOLE'), ENT_QUOTES)
    && (stored()['sandbox_events'] ?? null) === '' && (stored()['live_events'] ?? null) === '');

World::$siteRoot = World::SITE_ROOT;
console(null, [400, json_encode(['typeName' => 'ArgumentException', 'message' => 'An events address is https.'])]);
$html = shown(settings());
check('and the settings go on saying so, for each app, until a connect redoes it', substr_count($html, 'ph-events-not-set') === 2
    && substr_count($html, htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_EVENTS_STEP_FAILED'), ENT_QUOTES)) === 2
    && strpos($html, 'Connected to project') !== false);

admin();
pressConnect();
console(null, null);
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
    'version 1\'s tokens (no key of version 2)' => answer([app(false, ['apiKey' => null, 'authorizationCode' => World::LIVE_V1_TOKEN]),
        app(true, ['apiKey' => null, 'authorizationCode' => World::SANDBOX_V1_TOKEN])]),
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
    console($exchange);
    $messages = shownMessages(comeBack());

    check("$what: the connection stays as it was, the admin is told, and no subscription is set", World::$row->custom_data === $before
        && ($messages[0]['type'] ?? '') === 'error' && strpos($messages[0]['text'] ?? '', 'not understood') !== false
        && calls('PUT', '/event-subscription') === []);
}

foreach ([
    401 => 'lives one minute',
    403 => 'refused the connection',
    409 => htmlspecialchars(World::text('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_CODE_USED'), ENT_QUOTES),
    500 => 'could not be reached',
] as $status => $text) {
    admin();
    pressConnect();
    console([$status, '']);
    $messages = shownMessages(comeBack());
    check("an exchange answered $status: nothing stored, the admin is told why", stored() === [] && strpos($messages[0]['text'] ?? '', $text) !== false
        && calls('PUT', '/event-subscription') === []);
}

admin();
pressConnect();
$messages = shownMessages(comeBack(str_repeat('0', 64)));
check('a return whose state is not the pending connect\'s: refused, and nothing asked', stored() === [] && World::$httpCalls === []
    && strpos($messages[0]['text'] ?? '', 'not the answer') !== false);

admin();
World::$row->custom_data = json_encode(World::connection(false));
pressConnect();
$messages = shownMessages(comeBack());
check('a connection made before 2.2.0 is replaced by the connect, keys of version 2 in place of its tokens',
    (stored()['live_token'] ?? '') === World::LIVE_KEY && (stored()['sandbox_shop_id'] ?? '') === World::SANDBOX_SHOP
    && strpos($messages[0]['text'] ?? '', 'its keys were replaced with new ones') !== false);

/** The settings form's params with an old connection of a version up to 2.0.13: tokens of version 1. */
function legacyParams(): string
{
    return json_encode(['sandbox' => '1', 'project_id' => World::PROJECT_ID, 'live_app_id' => 'oldliveapp', 'live_token' => World::LIVE_V1_TOKEN,
        'live_webhook_secret' => str_repeat('a', 64), 'sandbox_app_id' => 'oldsandboxapp', 'sandbox_token' => World::SANDBOX_V1_TOKEN,
        'sandbox_webhook_secret' => str_repeat('b', 64)]);
}

admin();
World::$row->params = legacyParams();
pressConnect();
comeBack();
check('a connect removes the old connection a version up to 2.0.13 left among the params, and keeps the other params',
    json_decode((string) World::$row->params, true) === ['sandbox' => '1'] && ConnectionStore::isV2(stored()));

// ---------------------------------------------------------------------------------------------------------------------
section('The settings');

admin();
$html = shown(settings());
check('no connection: the card to connect, and nothing asked', strpos($html, 'Action required: connect your PaymentHood account') !== false
    && strpos($html, 'data-ph-task="connect"') !== false && World::$httpCalls === []);

admin();
World::$row->custom_data = json_encode(World::connection());
$html    = shown(settings());
$reads   = calls('GET', '/v2/apps/' . World::SANDBOX_APP);
$live    = calls('GET', '/v2/apps/' . World::LIVE_APP);
$lists   = calls('GET', '/payment-profiles');
check('a connection: the project, and each app read from version 2 with its own key', strpos($html, 'Connected to project <strong>Check shop</strong>') !== false
    && count($reads) === 1 && count($live) === 1
    && $reads[0]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/' . World::SANDBOX_APP
    && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && ($live[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY);
check('its gateways that take the shop\'s currency, from version 2\'s list, each with its app\'s own key', count($lists) === 2
    && count(World::$httpCalls) === 4 && $lists[0]['url'] === 'https://merchant-api.paymenthood.com/v2/apps/' . World::SANDBOX_APP
    . '/payment-profiles?currency=EUR' && ($lists[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && ($lists[1]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY
    && calls('GET', '/payment-profiles/payment-checkout-methods') === [] && timedOut());
check('an app with a gateway is ready, and its button opens the app\'s gateways on the console', substr_count($html, 'Gateway connected &amp; ready') === 2
    && strpos($html, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/gateways"') !== false
    && strpos($html, 'href="https://console.paymenthood.com/apps/' . World::LIVE_APP . '/gateways"') !== false
    && strpos($html, 'Reconnect') === false && strpos($html, 'ph-events-not-set') === false);

$notReadyYet = static function (string $html): bool {
    return strpos($html, 'Gateway connected &amp; ready') === false;
};

admin();
World::$row->custom_data = json_encode(World::connection());
console(null, null, [200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => true, 'isSetupCompleted' => false])]);
$html = shown(settings());
check('an app with a gateway and no payment captured yet is ready all the same: isSetupCompleted is no sign of a gateway',
    substr_count($html, 'Gateway connected &amp; ready') === 2);

admin();
World::$row->custom_data = json_encode(World::connection());
console(null, null, null, null, [200, '[]']);
$html = shown(settings());
check('an app with no gateway in the shop\'s currency (an empty list) says so, naming the currency', substr_count($html, 'No gateway takes EUR — add one') === 2
    && $notReadyYet($html));

// a shop whose currency can't be read: the rule of before, the console's anonymous list of the app's checkout methods
shopFunctions::$code = '';
admin();
World::$row->custom_data = json_encode(World::connection());
console(null, null, null, [200, '[]']);
$html    = shown(settings());
$methods = calls('GET', '/payment-profiles/payment-checkout-methods');
check('a shop whose currency can\'t be read: its apps\' gateways from the console\'s anonymous list, no key sent there', count($methods) === 2
    && !isset($methods[0]['headers']['Authorization']) && calls('GET', '/payment-profiles') === []
    && substr_count($html, 'Setup incomplete — add a gateway') === 2);
shopFunctions::$code = 'EUR';

$notReady = $notReadyYet;

foreach ([
    'an inactive app (isActive false)'  => [[200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => false, 'isSetupCompleted' => true,
        'projectEndTime' => '2026-11-30T00:00:00Z'])], null, 'Inactive — its project is unpaid or closed'],
    'an app refused as inactive'        => [[400, json_encode(['status' => 400, 'code' => 'appInactive', 'detail' => 'App is not active.'])], null,
        'Inactive — its project is unpaid or closed'],
    'a key refused (401)'               => [[401, json_encode(['status' => 401, 'code' => 'unauthenticated'])], null, 'Key refused — reconnect to PaymentHood'],
    'an app answered as an empty object' => [[200, '{}'], null, 'State unavailable — PaymentHood could not be reached'],
    'an app answered without isActive'  => [[200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isSetupCompleted' => true])], null,
        'State unavailable — PaymentHood could not be reached'],
    'a fault of PaymentHood\'s (500)'   => [[500, json_encode(['status' => 500, 'code' => 'internalError'])], null,
        'State unavailable — PaymentHood could not be reached'],
    'no answer'                         => [[0, ''], null, 'State unavailable — PaymentHood could not be reached'],
    'an app whose gateways cannot be read' => [null, [503, ''], 'State unavailable — PaymentHood could not be reached'],
] as $what => [$app, $list, $label]) {
    admin();
    World::$row->custom_data = json_encode(World::connection());
    console(null, null, $app, null, $list);
    $html = shown(settings());
    check("$what: shown as such, never as connected & ready", substr_count($html, $label) === 2 && $notReady($html));
}

admin();
World::$row->custom_data = json_encode(World::connection());
console(null, null, [200, json_encode(['appId' => 'x', 'isSandbox' => true, 'isActive' => false, 'isSetupCompleted' => true])]);
$html = shown(settings());
check('an inactive app opens its billing, and its gateways are not asked for', strpos($html, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/billing"') !== false
    && calls('GET', '/payment-profiles/payment-checkout-methods') === [] && calls('GET', '/payment-profiles') === []);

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
check('a stored connection that is damaged, but still holds a token of version 1: "Reconnect to PaymentHood", with what it still names',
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
check('and beside a connection of version 2 as well: no gateway state shown, nothing asked', strpos($html, 'Reconnect to PaymentHood') !== false
    && strpos($html, 'ph-gateway-card') === false && World::$httpCalls === []);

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
    $ended[] = ['url' => $url, 'body' => $body, 'key' => $headers['Authorization'] ?? '', 'stored' => World::$row->custom_data];

    return [200, '{"url":null}'];
};
$messages = pressDisconnect();
check('both shops\' event subscriptions are ended first, each with its own key, an address of none', count($ended) === 2
    && $ended[0]['url'] === CONSOLE_API . '/apps/' . World::SANDBOX_APP . '/shops/' . World::SANDBOX_SHOP . '/event-subscription'
    && $ended[1]['url'] === CONSOLE_API . '/apps/' . World::LIVE_APP . '/shops/' . World::LIVE_SHOP . '/event-subscription'
    && $ended[0]['body'] === '{"url":null}' && $ended[1]['body'] === '{"url":null}'
    && $ended[0]['key'] === 'Bearer ' . World::SANDBOX_KEY && $ended[1]['key'] === 'Bearer ' . World::LIVE_KEY
    && $ended[0]['stored'] === $before && $ended[1]['stored'] === $before && timedOut());
check('then the connection is removed, and the admin told', World::$row->custom_data === '' && ($messages[0]['type'] ?? '') === 'message');

admin();
World::$row->custom_data = json_encode(World::connection());
World::$http = static function (): array {
    throw new RuntimeException('Could not resolve host: console-api.paymenthood.com');
};
pressDisconnect();
check('subscriptions that cannot be ended do not stop a disconnect', World::$row->custom_data === '' && logged('Events ended | env=live ok=0'));

admin();
World::$row->custom_data = json_encode(World::connection(false));
pressDisconnect();
check('a connection of version 1\'s tokens is removed with no call made with them', World::$row->custom_data === '' && World::$httpCalls === []);

admin();
World::$row->params = legacyParams();
pressDisconnect();
check('a disconnect removes an old connection of the params too', json_decode((string) World::$row->params, true) === ['sandbox' => '1']);

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down or shown');

foreach ([World::LIVE_KEY, World::SANDBOX_KEY, World::LIVE_SIGNING_SECRET, World::SANDBOX_SIGNING_SECRET, World::LIVE_WEBHOOK_TOKEN,
    World::SANDBOX_WEBHOOK_TOKEN, World::LIVE_V1_TOKEN, World::SANDBOX_V1_TOKEN] as $value) {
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
