<?php
// Plain-PHP checks of the plugin's payments on PaymentHood's merchant API version 1: the Standard Webhooks signature of
// every event, the proof that the return page is opened by the order's buyer, the pay step's payment and checkout session,
// the return page, the events and the states they set, and a connection made before 2.2.0, which counts as none. No Joomla,
// no VirtueMart:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// The verifier and the proof are checked as they are (src/Helper/WebhookSignature.php, src/Helper/BuyerLinkProof.php).
// The plugin's handlers run against the stand-ins in tests/support/fake-virtuemart.php, and Paymenthood's side is a
// stand-in too (paymenthood() below): so these check the plugin's own decisions and requests, and not what VirtueMart and
// Joomla do around them (the vmplg controller, the response, the session).

use PaymentHood\Plugin\Payment\Paymenthood\Helper\BuyerLinkProof;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\CurrencyDecimals;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\WebhookSignature;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectService;
use PaymenthoodChecks\FakeVendorModel;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);
// Joomla 5.0, so drawing the order's card also puts AdminTheme's script on the page
define('JVERSION', '5.0.3');

require __DIR__ . '/support/fake-virtuemart.php';

// The plugin's classes, where Joomla's autoloader finds them (the manifest's namespace, under src/).
spl_autoload_register(static function (string $class): void {
    $prefix = 'PaymentHood\\Plugin\\Payment\\Paymenthood\\';

    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

require __DIR__ . '/../paymenthood.php';

// Nothing is printed before the end: an event sets its response code, which PHP refuses once output has started.
ob_start();

$failures = 0;
$finished = false;
$secrets  = [];

// Code under test that ends the process (an exit where none is expected) must not pass for a clean run.
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        echo "\nFAIL  the checks ended early: something ended the process before the last check.\n";

        exit(1);
    }
});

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

/** A value that must never be in a log. */
function secret(string $value): string
{
    global $secrets;
    $secrets[$value] = true;

    return $value;
}

function plugin(): plgVmPaymentPaymenthood
{
    $subject = null;

    return new plgVmPaymentPaymenthood($subject, []);
}

function logged(string $text): bool
{
    return strpos(implode("\n", World::$logs), $text) !== false;
}

/** The priority of the last line logged that holds a text, in any check so far; null where none does. */
function levelOf(string $text): ?int
{
    for ($i = count(World::$allLogs) - 1; $i >= 0; $i--) {
        if (strpos(World::$allLogs[$i], $text) !== false) {
            return World::$allLevels[$i] ?? null;
        }
    }

    return null;
}

function messages(): string
{
    return implode(' | ', array_map(static function (array $message): string {
        return $message['type'] . ':' . $message['message'];
    }, World::$messages));
}

// ---------------------------------------------------------------------------------------------------------------------
// The webhook signature verifier

const SPEC_SECRET    = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
const SPEC_ID        = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
const SPEC_TIMESTAMP = '1614265330';
const SPEC_BODY      = '{"test": 2432232314}';
const SPEC_SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

function verify(
    ?string $signature,
    string $secret = SPEC_SECRET,
    ?string $id = SPEC_ID,
    ?string $timestamp = SPEC_TIMESTAMP,
    string $body = SPEC_BODY,
    ?int $now = null,
    ?int &$clockDifference = null
): string {
    return WebhookSignature::verify($secret, $id, $timestamp, $signature, $body, $now ?? (int) SPEC_TIMESTAMP, $clockDifference);
}

/** "v1," and the HMAC of the specification's message keyed with these bytes: what the sender puts in the header. */
function signedWithKey(string $key, string $id = SPEC_ID, string $timestamp = SPEC_TIMESTAMP, string $body = SPEC_BODY): string
{
    return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
}

section('The webhook signature: the Standard Webhooks example');

check('the specification\'s example is valid', verify(SPEC_SIGNATURE) === WebhookSignature::VALID);
check('the same secret without whsec_ gives the same signature', verify(SPEC_SIGNATURE, 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw') === WebhookSignature::VALID);
check('its key is the bytes its base64 stands for', WebhookSignature::key(SPEC_SECRET) === base64_decode('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', true)
    && signedWithKey(WebhookSignature::key(SPEC_SECRET)) === SPEC_SIGNATURE);

section('The webhook signature: what was signed');

check('a body changed by one byte is a mismatch', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP, '{"test": 2432232315}')
    === WebhookSignature::MISMATCH);
check('the body decoded and encoded again as JSON is a mismatch', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP,
    json_encode(json_decode(SPEC_BODY, true))) === WebhookSignature::MISMATCH);
check('another id is a mismatch', verify(SPEC_SIGNATURE, SPEC_SECRET, 'msg_p5jXN8AQM9LWM0D4loKWxJel') === WebhookSignature::MISMATCH);
check('another time, inside the window, is a mismatch', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, '1614265331') === WebhookSignature::MISMATCH);
check('another secret is a mismatch', verify(SPEC_SIGNATURE, 'whsec_' . base64_encode(str_repeat('k', 24))) === WebhookSignature::MISMATCH);
check('an empty secret verifies nothing, not even a signature made with an empty key', verify(signedWithKey(''), '') === WebhookSignature::MISMATCH);

section('The webhook signature: the time');

$t = (int) SPEC_TIMESTAMP;
check('300 s after the signed time is still in the window', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY, $t + 300)
    === WebhookSignature::VALID);
check('300 s before it, too', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY, $t - 300) === WebhookSignature::VALID);
check('301 s after it is outside, and the difference is +301', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY, $t + 301, $difference)
    === WebhookSignature::OUTSIDE_WINDOW && $difference === 301);
check('301 s before it is outside, and the difference is -301', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP, SPEC_BODY, $t - 301, $difference)
    === WebhookSignature::OUTSIDE_WINDOW && $difference === -301);
check('outside the window even with the right signature: the time is checked before it', verify(SPEC_SIGNATURE, SPEC_SECRET, SPEC_ID, SPEC_TIMESTAMP,
    SPEC_BODY, $t + 86400) === WebhookSignature::OUTSIDE_WINDOW);

section('The webhook signature: headers that are missing or malformed');

foreach ([
    'no id'                 => [SPEC_SIGNATURE, null, SPEC_TIMESTAMP],
    'an empty id'           => [SPEC_SIGNATURE, '', SPEC_TIMESTAMP],
    'no time'               => [SPEC_SIGNATURE, SPEC_ID, null],
    'an empty time'         => [SPEC_SIGNATURE, SPEC_ID, ''],
    'no signature'          => [null, SPEC_ID, SPEC_TIMESTAMP],
    'an empty signature'    => ['', SPEC_ID, SPEC_TIMESTAMP],
    'a signature of spaces' => ['   ', SPEC_ID, SPEC_TIMESTAMP],
] as $what => [$signature, $id, $timestamp]) {
    check("$what is missing", verify($signature, SPEC_SECRET, $id, $timestamp, SPEC_BODY, null, $difference) === WebhookSignature::MISSING
        && $difference === null);
}

foreach ([
    'a time that is not digits'      => [SPEC_SIGNATURE, 'yesterday'],
    'a negative time'                => [SPEC_SIGNATURE, '-1614265330'],
    'a time with a fraction'         => [SPEC_SIGNATURE, '1614265330.5'],
    'a time with a space before it'  => [SPEC_SIGNATURE, ' 1614265330'],
    'a time of 13 digits'            => [SPEC_SIGNATURE, '1614265330000'],
    'a signature without a version'  => ['g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=', SPEC_TIMESTAMP],
    'a v1 without a value'           => ['v1,', SPEC_TIMESTAMP],
    'a v1 without its comma'         => ['v1', SPEC_TIMESTAMP],
    'the old header\'s form'         => ['t=1614265330,v1=' . str_repeat('a', 64), SPEC_TIMESTAMP],
] as $what => [$signature, $timestamp]) {
    check("$what is malformed", verify($signature, SPEC_SECRET, SPEC_ID, $timestamp) === WebhookSignature::MALFORMED);
}

section('The webhook signature: several entries, and other versions');

$wrong = signedWithKey('another key');
check('two entries, the second the right one: valid', verify($wrong . ' ' . SPEC_SIGNATURE) === WebhookSignature::VALID);
check('two entries, the first the right one: valid', verify(SPEC_SIGNATURE . ' ' . $wrong) === WebhookSignature::VALID);
check('entries apart by several spaces: valid', verify($wrong . '   ' . SPEC_SIGNATURE) === WebhookSignature::VALID);
check('two entries, neither the right one: a mismatch', verify($wrong . ' ' . signedWithKey('a third key')) === WebhookSignature::MISMATCH);
check('a v2 entry with the right value is ignored: no v1, so malformed', verify('v2,' . substr(SPEC_SIGNATURE, 3)) === WebhookSignature::MALFORMED);
check('a v2 entry with the right value beside a wrong v1: a mismatch', verify('v2,' . substr(SPEC_SIGNATURE, 3) . ' ' . $wrong)
    === WebhookSignature::MISMATCH);
check('a v2 entry beside the right v1: valid', verify('v2,whatever ' . SPEC_SIGNATURE) === WebhookSignature::VALID);

section('The webhook signature: the forms of a secret');

$keyBytes  = "\xfb\xff\xfe\x3e\x3f" . str_repeat("\xfa", 27); // its base64 has + and /, so its base64url has - and _
$base64url = rtrim(strtr(base64_encode($keyBytes), '+/', '-_'), '=');
check('a base64url secret (- and _, no padding) is its bytes', strpbrk($base64url, '-_') !== false
    && verify(signedWithKey($keyBytes), 'whsec_' . $base64url) === WebhookSignature::VALID
    && verify(signedWithKey($keyBytes), $base64url) === WebhookSignature::VALID);
check('the same bytes in plain base64 are the same key', WebhookSignature::key('whsec_' . base64_encode($keyBytes)) === $keyBytes);
check('a secret that is not base64 is its own text, whsec_ and all', WebhookSignature::key('whsec_n0t*base64') === 'whsec_n0t*base64'
    && verify(signedWithKey('whsec_n0t*base64'), 'whsec_n0t*base64') === WebhookSignature::VALID
    && verify(signedWithKey('n0t*base64'), 'whsec_n0t*base64') === WebhookSignature::MISMATCH);
check('a secret whose base64 is cut short is its own text', WebhookSignature::key('whsec_abcde') === 'whsec_abcde');
check('whsec_ alone stands for no bytes, so is its own text', WebhookSignature::key('whsec_') === 'whsec_');

section('The webhook signature: the headers of a request');

$server = ['HTTP_WEBHOOK_ID' => 'id-s', 'HTTP_WEBHOOK_TIMESTAMP' => '1', 'HTTP_WEBHOOK_SIGNATURE' => 'v1,s'];
check('read from $_SERVER', WebhookSignature::readHeaders($server, []) === ['id' => 'id-s', 'timestamp' => '1', 'signature' => 'v1,s']);
check('where $_SERVER lacks them, from getallheaders(), names in any case', WebhookSignature::readHeaders([],
    ['Webhook-Id' => 'id-a', 'WEBHOOK-TIMESTAMP' => '2', 'webhook-signature' => 'v1,a'])
    === ['id' => 'id-a', 'timestamp' => '2', 'signature' => 'v1,a']);
check('$_SERVER first, getallheaders() for the one it lacks', WebhookSignature::readHeaders(['HTTP_WEBHOOK_ID' => 'id-s'],
    ['webhook-id' => 'id-a', 'webhook-timestamp' => '2', 'webhook-signature' => 'v1,a'])
    === ['id' => 'id-s', 'timestamp' => '2', 'signature' => 'v1,a']);
check('a request without them has none', WebhookSignature::readHeaders(['HTTP_X_PAYMENTHOOD_SIGNATURE' => 't=1,v1=a'], ['Content-Type' => 'application/json'])
    === ['id' => null, 'timestamp' => null, 'signature' => null]);

// ---------------------------------------------------------------------------------------------------------------------
section('The buyer\'s proof');

$proofA = secret(BuyerLinkProof::make('ORD-A', 'p_PassOfA', World::SITE_SECRET));
$proofB = secret(BuyerLinkProof::make('ORD-B', 'p_PassOfB', World::SITE_SECRET));

check('a proof is the HMAC-SHA256 in hex of "paymenthood-order|number|pass", keyed with the site\'s secret',
    $proofA === hash_hmac('sha256', 'paymenthood-order|ORD-A|p_PassOfA', World::SITE_SECRET) && preg_match('/^[0-9a-f]{64}$/D', $proofA) === 1);
check('the right proof matches', BuyerLinkProof::matches($proofA, 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('a wrong proof does not', !BuyerLinkProof::matches(substr($proofA, 0, 63) . ($proofA[63] === '0' ? '1' : '0'), 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('a missing proof does not', !BuyerLinkProof::matches('', 'ORD-A', 'p_PassOfA', World::SITE_SECRET)
    && !BuyerLinkProof::matches(null, 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('another order\'s proof does not', !BuyerLinkProof::matches($proofB, 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('the order\'s number with another pass does not', !BuyerLinkProof::matches($proofA, 'ORD-A', 'p_Other', World::SITE_SECRET));
check('another site\'s proof does not', !BuyerLinkProof::matches($proofA, 'ORD-A', 'p_PassOfA', 'another site secret'));
check('the proof in capitals does not', !BuyerLinkProof::matches(strtoupper($proofA), 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('a proof in parts does not', !BuyerLinkProof::matches([$proofA], 'ORD-A', 'p_PassOfA', World::SITE_SECRET));
check('a site with no secret makes none and takes none', BuyerLinkProof::make('ORD-A', 'p_PassOfA', '') === null
    && !BuyerLinkProof::matches(hash_hmac('sha256', 'paymenthood-order|ORD-A|p_PassOfA', ''), 'ORD-A', 'p_PassOfA', ''));
check('an order without a pass or a number has none', BuyerLinkProof::make('ORD-A', '', World::SITE_SECRET) === null
    && BuyerLinkProof::make('', 'p_PassOfA', World::SITE_SECRET) === null);

// ---------------------------------------------------------------------------------------------------------------------
// The plugin's handlers

const ORDER_ID     = 101;
const ORDER_NUMBER = 'ORD101';
const ORDER_PASS   = 'p_Ab3dE5fG';
const OTHER_ID     = 102;
const OTHER_NUMBER = 'ORD102';
const OTHER_PASS   = 'p_Hj6kL7mN';
const PAYMENT_ID   = '06ABQ3Z1M8K2XRWD';
const CHECKOUT_URL = 'https://checkout-api.paymenthood.com/api/sessions/s_9fK2mQ7xL4pW8vZ1';
const MERCHANT     = 'https://merchant-api.paymenthood.com';

/** A payment of order ORDER_ID as Paymenthood's merchant API version 1 answers it, in $status, with $fields in place of its own. */
function payment(string $status = 'created', array $fields = []): array
{
    return $fields + [
        'paymentId'           => PAYMENT_ID,
        'referenceId'         => (string) ORDER_ID,
        'status'              => $status,
        'amount'              => ['value' => '12.50', 'currency' => 'EUR'],
        'capturedAmount'      => $status === 'captured' ? ['value' => '12.50', 'currency' => 'EUR'] : null,
        'captureMode'         => 'automatic',
        'customer'            => ['customerId' => 'guest-' . ORDER_ID],
        'order'               => ['id' => (string) ORDER_ID, 'description' => 'Order #' . ORDER_ID],
        'review'              => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => $status === 'captured',
        'revision'            => '639010134724410000',
        'gatewayId'           => '7f3c9e2a-41d8-4b6e-9a05-3c8d2e1f4b7a',
        'provider'            => ['type' => 'stripe', 'transactionId' => 'pi_3Q8xTx2eZvKYlo2C'],
        'createTime'          => '2026-12-02T09:30:00Z',
        'updateTime'          => '2026-12-02T09:31:00Z',
    ];
}

/** JSON as Paymenthood's server writes it: its slashes not escaped. */
function json($value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_SLASHES);
}

/** A refusal of the merchant API: a problem (RFC 9457), its type a link of no version. */
function problem(int $status, string $code, string $detail = ''): string
{
    return json(['type' => 'https://paymenthood.com/developer/#errors', 'title' => 'Refused', 'status' => $status,
        'detail' => $detail, 'code' => $code, 'traceId' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']);
}

/**
 * A gateway of the app as the merchant API version 1 lists it: its provider (its word, its name and its logos), the kind of
 * method it takes and how a payer pays through it on the checkout page, with $fields in place of its own.
 */
function gateway(string $type = 'stripe', string $name = 'Stripe', array $waysToPay = ['card', 'providerPage'], array $fields = []): array
{
    return $fields + [
        'gatewayId'         => '0b1c2d3e-4f5a-4b6c-8d7e-' . substr(md5($type), 0, 12),
        'name'              => $name . ' (EUR)',
        'provider'          => ['type' => $type, 'name' => $name,
            'logo' => 'https://checkout.paymenthood.com/api/provider-logos/' . strtolower($type) . '.webp', 'darkLogo' => null],
        'currency'          => 'EUR',
        'paymentMethodType' => 'card',
        'canSaveMethods'    => true,
        'waysToPay'         => $waysToPay,
    ];
}

/** PaymentHood's list of providers, as GET /v1/providers answers it: each one's word, its name as it writes it, and its logos. */
const PROVIDERS = [
    ['type' => 'payPal', 'name' => 'PayPal', 'logo' => 'https://checkout.paymenthood.com/api/provider-logos/paypal.webp', 'darkLogo' => null],
    ['type' => 'stripe', 'name' => 'Stripe', 'logo' => 'https://checkout.paymenthood.com/api/provider-logos/stripe.webp', 'darkLogo' => null],
    ['type' => 'tapAed', 'name' => 'Tap (AED)', 'logo' => 'https://checkout.paymenthood.com/api/provider-logos/tapaed.webp', 'darkLogo' => null],
];

/**
 * Paymenthood's side. The order's payment is $payment (none: null), which a lookup by its reference and a read by its id
 * answer. A create answers $create (by default 201 and a new payment, 'created'), a checkout session $session (by default
 * 201 and CHECKOUT_URL), a read by id $read where given, the app's gateways for a currency $gateways (by default one), the
 * list of providers $providers (by default PROVIDERS).
 */
function paymenthood(?array $payment, ?array $create = null, ?array $session = null, ?array $read = null, ?array $gateways = null,
    ?array $providers = null): void
{
    World::$http = static function (string $method, string $url) use ($payment, $create, $session, $read, $gateways, $providers): array {
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($method === 'POST' && preg_match('#^/v1/apps/[^/]+/payments$#', $path) === 1) {
            return $create ?? [201, json(payment('created'))];
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/[^/]+/payments$#', $path) === 1) {
            return [200, json(['payments' => $payment === null ? [] : [$payment]])];
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/[^/]+/payments/([^/]+)$#', $path, $match) === 1) {
            return $read ?? ($payment !== null && $match[1] === $payment['paymentId']
                ? [200, json($payment)]
                : [404, problem(404, 'notFound', "Payment '{$match[1]}' was not found.")]);
        }

        if ($method === 'POST' && preg_match('#^/v1/apps/[^/]+/payments/[^/]+/checkout-sessions$#', $path) === 1) {
            return $session ?? [201, json(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => CHECKOUT_URL,
                'status' => 'open', 'createTime' => '2026-12-02T09:30:00Z', 'expireTime' => '2026-12-03T09:30:00Z'])];
        }

        if ($method === 'GET' && preg_match('#^/v1/apps/[^/]+/gateways$#', $path) === 1) {
            return $gateways ?? [200, json([gateway()])];
        }

        if ($method === 'GET' && $path === '/v1/providers') {
            return $providers ?? [200, json(PROVIDERS)];
        }

        return [404, ''];
    };
}

/** Whether a call is the read of PaymentHood's list of providers, which the comment of an order's status change names its provider by. */
function isProvidersRead(array $call): bool
{
    return $call['method'] === 'GET' && $call['url'] === MERCHANT . '/v1/providers';
}

/** The calls of a request but the read of the list of providers. */
function callsButProviders(): array
{
    return array_values(array_filter(World::$httpCalls, static function (array $call): bool { return !isProvidersRead($call); }));
}

/** The calls the plugin made with $method to an address of Paymenthood that ends in $path (its query aside). */
function calls(string $method, string $path): array
{
    return array_values(array_filter(World::$httpCalls, static function (array $call) use ($method, $path): bool {
        $at = (string) parse_url($call['url'], PHP_URL_PATH);

        return $call['method'] === $method && substr($at, -strlen($path)) === $path;
    }));
}

/**
 * Whether every call the plugin made waited 10 s at most to connect and 30 s at most in all; a read of a payment by its id,
 * which an order waits on, 5 s and 10 s, and so the read of the list of providers that its order's comment names.
 */
function timedOut(): bool
{
    foreach (World::$httpCalls as $call) {
        $curl  = $call['options']['transport.curl'] ?? [];
        $read  = isProvidersRead($call)
            || ($call['method'] === 'GET' && preg_match('#/payments/[^/]+$#', (string) parse_url($call['url'], PHP_URL_PATH)) === 1);
        $total = $read ? 10 : 30;

        if ($call['timeout'] !== $total || ($curl[CURLOPT_CONNECTTIMEOUT] ?? null) !== ($read ? 5 : 10) || ($curl[CURLOPT_TIMEOUT] ?? null) !== $total) {
            return false;
        }
    }

    return World::$httpCalls !== [];
}

/**
 * A shop with two orders waiting for their payment; Paymenthood holds $payment for the first, which the order recorded,
 * at the sandbox app, unless $recorded is false.
 */
function shop(?array $payment = null, bool $recorded = true): void
{
    World::reset();
    World::addOrder(ORDER_ID, ORDER_NUMBER, ORDER_PASS);
    World::addOrder(OTHER_ID, OTHER_NUMBER, OTHER_PASS, 'P', 99.0);

    if ($payment !== null && $recorded) {
        World::recordPayment(ORDER_ID, $payment['paymentId'], World::SANDBOX_APP);
    }

    paymenthood($payment);
}

function proofOf(string $number, string $pass): string
{
    return secret((string) BuyerLinkProof::make($number, $pass, World::SITE_SECRET));
}

/** The return address, as the pay step makes it, with $extra in place of or beside its parts. */
function buyerQuery(array $extra = []): array
{
    return $extra + [
        'option'               => 'com_virtuemart',
        'view'                 => 'vmplg',
        'task'                 => 'pluginresponsereceived',
        'on'                   => ORDER_NUMBER,
        'pm'                   => (string) World::METHOD_ID,
        'Itemid'               => '0',
        BuyerLinkProof::PARAM  => proofOf(ORDER_NUMBER, ORDER_PASS),
    ];
}

/** The buyer back from the checkout: what the page shows. */
function returnPage(array $query, bool $titlePassed = true): array
{
    World::request($query);
    $html  = '';
    $title = 'Thank you for your order';
    $taken = $titlePassed ? plugin()->plgVmOnPaymentResponseReceived($html, $title) : plugin()->plgVmOnPaymentResponseReceived($html);

    return ['taken' => $taken, 'title' => $title, 'html' => $html];
}

/** The buyer confirms the cart: the pay step for the order, in a request of its own. */
function confirm(bool $manager = false)
{
    World::request(['option' => 'com_virtuemart', 'view' => 'cart', 'task' => 'confirm']);
    World::$manager = $manager;

    return plugin()->plgVmConfirmedOrder(VirtueMartCart::getCart(), World::orderArray(ORDER_ID));
}

/** Nothing of an order was synced, changed, stored or emptied, and Paymenthood was not asked. */
function nothingDone(): bool
{
    return World::$httpCalls === [] && World::$statusUpdates === [] && World::$pluginWrites === []
        && !World::$cartEmptied && !World::$cartSaved && World::$redirect === null;
}

/** The order's payment row as the plugin table holds it now. */
function row(): array
{
    $found = [];
    foreach (World::$pluginRows as $row) {
        if ((int) $row['virtuemart_order_id'] === ORDER_ID) {
            $found = $row;
        }
    }

    return $found;
}

const NOT_VALID = 'This payment link is not valid. Please return to the shop.';

$notStarted    = 'error:' . World::text('VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
$pageNotOpened = 'error:' . World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED');

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: the payment, recorded, and its checkout session');

shop();
$started  = confirm();
$creates  = calls('POST', '/v1/apps/' . World::SANDBOX_APP . '/payments');
$sessions = calls('POST', '/v1/apps/' . World::SANDBOX_APP . '/payments/' . PAYMENT_ID . '/checkout-sessions');
$request  = json_decode((string) ($creates[0]['body'] ?? ''), true);
parse_str((string) parse_url((string) ($request['returnUrl'] ?? ''), PHP_URL_QUERY), $returnQuery);
$proof = proofOf(ORDER_NUMBER, ORDER_PASS);

check('one payment is made at the active app, with its shop\'s key, and one checkout session of it', count($creates) === 1
    && count($sessions) === 1 && count(World::$httpCalls) === 2
    && strpos($creates[0]['url'], MERCHANT . '/v1/apps/' . World::SANDBOX_APP . '/payments') === 0
    && ($creates[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && ($sessions[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY);
check('the buyer is sent to the session\'s link', $started === true && World::$redirect === CHECKOUT_URL);
check('the payment\'s body is version 1\'s, and nothing beside it', is_array($request)
    && array_keys($request) === ['referenceId', 'amount', 'captureMode', 'customer', 'order', 'returnUrl']
    && ($creates[0]['headers']['Content-Type'] ?? '') === 'application/json');
check('its reference and its order are the order\'s id, its amount a decimal string in the payment currency, captured at once',
    ($request['referenceId'] ?? null) === (string) ORDER_ID && ($request['amount'] ?? null) === ['value' => '12.50', 'currency' => 'EUR']
    && ($request['captureMode'] ?? null) === 'automatic'
    && ($request['order'] ?? null) === ['id' => (string) ORDER_ID, 'description' => 'Order #' . ORDER_ID]);
check('a guest is the customer guest-<order id>, the same at each try, with the bill-to names and e-mail, and no telephone that is not E.164',
    ($request['customer'] ?? null) === ['customerId' => 'guest-' . ORDER_ID, 'givenName' => 'Ada', 'familyName' => 'Buyer', 'email' => 'ada@example.com']);
check('the session is asked for with an empty object', ($sessions[0]['body'] ?? null) === '{}');
check('the return address names the order and carries its proof, at the site\'s public address', ($returnQuery['task'] ?? '') === 'pluginresponsereceived'
    && ($returnQuery['on'] ?? '') === ORDER_NUMBER && ($returnQuery['pm'] ?? '') === (string) World::METHOD_ID
    && ($returnQuery[BuyerLinkProof::PARAM] ?? '') === $proof && strpos((string) $request['returnUrl'], World::SITE_ROOT) === 0);
check('the payment is bound to the order: a row with its id, its app and what the order is owed, nothing applied yet',
    count(World::$pluginRows) === 1 && (row()['paymenthood_payment_id'] ?? '') === PAYMENT_ID
    && (row()['paymenthood_app_id'] ?? '') === World::SANDBOX_APP && (row()['paymenthood_payment_state'] ?? null) === ''
    && (row()['paymenthood_revision'] ?? null) === '' && (row()['payment_order_total'] ?? null) === '12.50'
    && (row()['payment_currency'] ?? '') === 'EUR');
check('every call waits 10 s at most to connect and 30 s in all', timedOut());
check('the order is bound and marked pending under one short lock of its row, before the session, the buyer not told, and the cart kept',
    World::$statusUpdates === [[ORDER_ID, 'P', 'Awaiting PaymentHood payment.', 0]] && World::$locks === [ORDER_ID]
    && World::$transactions === ['start', 'commit'] && World::$cartSaved && !World::$cartEmptied
    && $sessions !== [] && $sessions[0]['locked'] === false);
check('the log names the return address, never its proof or the checkout link', logged('returnUrl=https://shop.example/')
    && !logged($proof) && !logged(CHECKOUT_URL));

$madeReturn = $returnQuery;
paymenthood(payment('captured'));
$page = returnPage($madeReturn);
check('the return page takes the return address the pay step made', $page['taken'] === true && World::$orders[ORDER_ID]->order_status === 'C'
    && !isset(World::$headers['status']));

shop();
World::$orders[ORDER_ID]->virtuemart_user_id = 7;
World::$orders[ORDER_ID]->phone_1            = '+31 (6) 1234-5678';
confirm();
$request = json_decode((string) (calls('POST', '/payments')[0]['body'] ?? ''), true);
check('a registered buyer is USER-<id>, and a telephone written with spaces, brackets and dashes goes in E.164',
    ($request['customer']['customerId'] ?? '') === 'USER-7' && ($request['customer']['telephone'] ?? '') === '+31612345678');

shop();
World::$orders[ORDER_ID]->phone_1 = '06 1234 5678';
confirm();
$request = json_decode((string) (calls('POST', '/payments')[0]['body'] ?? ''), true);
check('a telephone that is no E.164 is left out', is_array($request) && !array_key_exists('telephone', $request['customer']));

shop();
World::$siteRoot = 'https://attacker.example/';
confirm();
$request = json_decode((string) (calls('POST', '/payments')[0]['body'] ?? ''), true);
check('the return address is the site\'s public address, never the host a buyer\'s request names', strpos((string) ($request['returnUrl'] ?? ''), World::SITE_ROOT) === 0);

shop();
World::$liveSite = 'https://www.shop.example';
confirm();
$request = json_decode((string) (calls('POST', '/payments')[0]['body'] ?? ''), true);
check('Joomla\'s Live Site, where it is an https:// address, is that address', strpos((string) ($request['returnUrl'] ?? ''), 'https://www.shop.example/index.php?') === 0);

foreach (['http://www.shop.example', 'www.shop.example', 'https://'] as $liveSite) {
    shop();
    World::$liveSite = $liveSite;
    confirm();
    $request = json_decode((string) (calls('POST', '/payments')[0]['body'] ?? ''), true);
    check("a Live Site that is no https:// address ($liveSite) is not: the address the connect fixed is",
        strpos((string) ($request['returnUrl'] ?? ''), World::SITE_ROOT . 'index.php?') === 0);
}

shop();
$connection             = World::connection();
$connection['site_url'] = '';
World::$row->custom_data = json_encode($connection);
$started = confirm();
check('no public address known (no Live Site, none fixed by a connect): no payment, and nothing asked', $started === false && nothingDone()
    && logged('the site\'s public address is not known'));

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: an order that has its payment already');

shop();
paymenthood(null, [200, json(payment('created'))]);
confirm();
check('the same input again (200): the order\'s payment gets a new session, and the buyer goes there', World::$redirect === CHECKOUT_URL
    && count(calls('POST', '/checkout-sessions')) === 1);

shop();
confirm();
paymenthood(payment('created'), [200, json(payment('created'))]);
confirm();
check('confirmed twice, the order keeps one row for its one payment', count(World::$pluginRows) === 1 && World::$redirect === CHECKOUT_URL);

$conflict = [409, problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.')];

shop();
paymenthood(payment('pending'), $conflict);
confirm();
$lookups = calls('GET', '/v1/apps/' . World::SANDBOX_APP . '/payments');
check('other input under the reference (409): the payment is read by the reference, and goes on', count($lookups) === 1
    && strpos($lookups[0]['url'], '?referenceId=' . ORDER_ID . '&pageSize=1') !== false
    && World::$redirect === CHECKOUT_URL && (row()['paymenthood_payment_id'] ?? '') === PAYMENT_ID);

shop();
paymenthood(payment('captured'), $conflict);
confirm();
parse_str((string) parse_url((string) World::$redirect, PHP_URL_QUERY), $alreadyPaidQuery);
check('a payment paid already: the buyer goes to the return address, with its proof, and no session is made',
    ($alreadyPaidQuery['task'] ?? '') === 'pluginresponsereceived' && ($alreadyPaidQuery[BuyerLinkProof::PARAM] ?? '') === $proof
    && calls('POST', '/checkout-sessions') === []);
check('and no pending status is written over it: the order\'s row is locked for its binding alone', World::$statusUpdates === []
    && World::$locks === [ORDER_ID] && (row()['paymenthood_payment_id'] ?? '') === PAYMENT_ID);

shop();
paymenthood(null, [200, json(payment('captured'))]);
confirm();
check('the same where the create itself answers the payment captured', World::$statusUpdates === [] && calls('POST', '/checkout-sessions') === []
    && strpos((string) World::$redirect, 'task=pluginresponsereceived') !== false);

shop();
paymenthood(null, [200, json(payment('authorized'))]);
confirm();
check('an authorized payment is pending, not paid already: the order is marked pending, and the buyer goes to the return page',
    World::$statusUpdates === [[ORDER_ID, 'P', 'Awaiting PaymentHood payment.', 0]] && calls('POST', '/checkout-sessions') === []
    && strpos((string) World::$redirect, 'task=pluginresponsereceived') !== false);

shop();
World::$orders[ORDER_ID]->order_status = 'C';
confirm();
check('an order confirmed meanwhile (its locked status past waiting): no binding, no pending status, no session, not started',
    World::$statusUpdates === [] && World::$orders[ORDER_ID]->order_status === 'C' && World::$pluginRows === []
    && calls('POST', '/checkout-sessions') === [] && World::$redirect === null && messages() === $notStarted
    && logged('it no longer waits for its payment'));

shop();
World::$failStatusUpdates = true;
$started = confirm();
check('a pending status VirtueMart does not write: the binding is rolled back with it, no session is made, the buyer asked to try again',
    $started === false && World::$transactions === ['start', 'rollback'] && calls('POST', '/checkout-sessions') === []
    && World::$redirect === null && messages() === $pageNotOpened);

shop();
paymenthood(null, null, [201, json(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => 'http://checkout.example/s/1', 'status' => 'open'])]);
$started = confirm();
check('a checkout link that is no https:// address is never followed: the buyer is asked to try again', $started === false
    && World::$redirect === null && messages() === $pageNotOpened);

shop();
paymenthood(null, null, [201, json(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => '/sessions/s_1', 'status' => 'open'])]);
check('nor one that is not absolute', confirm() === false && World::$redirect === null);

shop();
World::addOrder(1000000101, 'ORD1000000101', 'p_Big1');
World::request(['option' => 'com_virtuemart', 'view' => 'cart', 'task' => 'confirm']);
$started = plugin()->plgVmConfirmedOrder(VirtueMartCart::getCart(), World::orderArray(1000000101));
check('an order whose id has more than nine digits gets no payment made: no event could name it', $started === false
    && World::$httpCalls === [] && messages() === $notStarted && logged('more than nine digits'));

shop();
$connection             = World::connection();
$connection['site_url'] = 'http://shop.example/';
World::$row->custom_data = json_encode($connection);
$started = confirm();
check('an address the connect fixed that is no https:// one starts no payment, and the log says why', $started === false && nothingDone()
    && logged('is no https:// address'));

shop();
World::$tableColumns = array_diff_key(World::TABLE_COLUMNS, ['paymenthood_notes' => 1, 'paymenthood_cart_emptied' => 1]);
$started = confirm();
check('a plugin table that lacks a column a payment is bound with starts no payment, and the log names the columns', $started === false
    && World::$httpCalls === [] && messages() === 'info:' . World::text('VMPAYMENT_PAYMENTHOOD_NOT_CONFIGURED')
    && logged('lacks the columns paymenthood_notes, paymenthood_cart_emptied'));

shop();
paymenthood(payment('created', ['amount' => ['value' => '10.00', 'currency' => 'EUR']]), $conflict);
$started = confirm();
check('a payment of another amount (the order\'s total changed): never gone on with, the buyer is told', $started === false
    && messages() === $notStarted && World::$redirect === null && calls('POST', '/checkout-sessions') === []
    && World::$statusUpdates === [] && World::$pluginRows === []);

shop();
paymenthood(payment('created', ['amount' => ['value' => '12.50', 'currency' => 'USD']]), $conflict);
check('nor one in another currency', confirm() === false && World::$redirect === null);

shop();
paymenthood(payment('created', ['referenceId' => '1010']), $conflict);
check('nor one the lookup answers for another reference', confirm() === false && World::$redirect === null && World::$pluginRows === []);

shop();
paymenthood(null, $conflict);
check('a reference whose payment cannot be read: an outcome not known, so the buyer is asked to try again', confirm() === false
    && World::$redirect === null && messages() === $pageNotOpened);

foreach (['failed', 'canceled', 'expired'] as $status) {
    shop();
    paymenthood(null, [200, json(payment($status))]);
    $started = confirm();
    check("a payment that has ended ($status): no session, not started", $started === false && World::$redirect === null
        && calls('POST', '/checkout-sessions') === [] && messages() === $notStarted);
}

shop();
World::$failRowWrites = true;
$started = confirm();
check('a payment the plugin table does not keep: the buyer is not sent to pay it, and is asked to try again', $started === false
    && World::$redirect === null && calls('POST', '/checkout-sessions') === [] && messages() === $pageNotOpened
    && World::$transactions === ['start', 'rollback'] && World::$statusUpdates === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: a payment is bound only once it passed its rules, to an order bound to none');

foreach ([
    'an empty body'                 => [201, ''],
    'a body of null'                => [201, 'null'],
    'a body that is no JSON'        => [201, '{"paymentId":'],
    'a payment without a status'    => [201, json(array_diff_key(payment('created'), ['status' => 1]))],
    'a status this version does not know' => [201, json(payment('held'))],
    'a payment of another amount'   => [201, json(payment('created', ['amount' => ['value' => '10.00', 'currency' => 'EUR']]))],
    'a payment of another reference' => [200, json(payment('created', ['referenceId' => '102']))],
] as $what => $create) {
    shop();
    paymenthood(null, $create);
    $started = confirm();
    check("a create answered {$create[0]} with $what: an outcome not known, so the buyer is asked to try again, never refused; nothing bound",
        $started === false && messages() === $pageNotOpened && World::$pluginRows === [] && World::$redirect === null
        && World::$statusUpdates === [] && calls('POST', '/checkout-sessions') === []);
}

shop();
paymenthood(payment('held'), $conflict);
$started = confirm();
check('a payment its reference names in a status this version does not know: not known, so "try again", and nothing bound',
    $started === false && messages() === $pageNotOpened && World::$pluginRows === [] && World::$redirect === null);

shop();
World::recordPayment(ORDER_ID, 'YYYYYYYYYYYYYYYY', World::SANDBOX_APP);
$rowsBefore = World::$pluginRows;
$started    = confirm();
check('an order bound to another payment of the app keeps it: the payment its reference names now is not bound, nor gone on with',
    $started === false && messages() === $notStarted && World::$pluginRows === $rowsBefore && World::$redirect === null
    && World::$statusUpdates === [] && calls('POST', '/checkout-sessions') === [] && logged('it is bound to another payment than ' . PAYMENT_ID));

shop();
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$rowsBefore = World::$pluginRows;
$started    = confirm();
check('an order bound to a payment of the other app (the mode switched since) gets no payment made at all', $started === false
    && messages() === $notStarted && World::$httpCalls === [] && World::$pluginRows === $rowsBefore && logged('of another app, and takes no other'));

shop();
World::recordPayment(ORDER_ID, '7d0b2b1e-55aa-4c3e-9a0e-3b1f2d4c5e6f', '');
$started = confirm();
check('nor does one bound to a payment an earlier version made', $started === false && messages() === $notStarted && World::$httpCalls === []
    && logged('which an earlier version made'));

shop();
paymenthood(null);
World::$http = (static function (callable $paymenthood): callable {
    return static function (string $method, string $url, ?string $body = null, array $headers = []) use ($paymenthood): array {
        if ($method === 'POST' && substr((string) parse_url($url, PHP_URL_PATH), -strlen('/payments')) === '/payments') {
            // meanwhile, the order is paid with another payment method
            World::$orders[ORDER_ID]->virtuemart_paymentmethod_id = World::OTHER_METHOD;
        }

        return $paymenthood($method, $url, $body, $headers);
    };
})(World::$http);
$started = confirm();
check('an order whose row, read under its lock, is no longer of a PaymentHood method: nothing bound, the buyer not sent to pay',
    $started === false && messages() === $notStarted && World::$pluginRows === [] && World::$redirect === null
    && World::$transactions === ['start', 'commit'] && logged('it is no longer paid with a PaymentHood payment method'));

shop();
$connection                   = World::connection();
$connection['sandbox_events'] = '';
World::$row->custom_data      = json_encode($connection);
$started = confirm();
check('an app whose shop the connect could not subscribe to its events starts no payment, and asks nothing', $started === false
    && World::$httpCalls === [] && messages() === 'info:' . World::text('VMPAYMENT_PAYMENTHOOD_NOT_CONFIGURED')
    && logged('is not subscribed to its events'));

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: a payment that cannot be started');

check('the buyer\'s messages are in the language file', $notStarted
    === 'error:Your payment could not be started. Please try again, or choose another payment method.'
    && $pageNotOpened === 'error:The payment page couldn\'t be opened. Please try again.');

shop();
World::$siteSecret = '';
$started = confirm();
check('a site with no secret starts no payment: no address could carry a proof', $started === false && nothingDone()
    && logged('[pay.proof]') && logged('the site has no secret') && World::$orders[ORDER_ID]->order_status === 'P');
check('and the buyer is told so in plain words', messages() === $notStarted);

shop();
World::$orders[ORDER_ID]->order_pass = '';
$started = confirm();
check('nor does an order without an order pass, and the buyer is told so', $started === false && nothingDone()
    && logged('the order has no order pass') && messages() === $notStarted);

shop();
paymenthood(null, [500, problem(500, 'internalError', 'Its trace id names it in PaymentHood\'s log.')]);
$started = confirm();
check('a fault of PaymentHood\'s: no outcome known, so the buyer is asked to try again, and stays at the shop', $started === false
    && messages() === $pageNotOpened && World::$redirect === null && World::$statusUpdates === []);
check('and the log has the refusal\'s trace id', logged('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'));

shop();
World::$http = static function (): array {
    throw new RuntimeException('Could not resolve host: merchant-api.paymenthood.com');
};
$started = confirm();
check('PaymentHood does not answer: the same', $started === false && messages() === $pageNotOpened && logged('PaymentHood did not answer'));

shop();
paymenthood(null, null, [500, problem(500, 'internalError')]);
$started = confirm();
check('no checkout session: the same; the order waits for its payment, marked pending before the session was asked for',
    $started === false && messages() === $pageNotOpened && World::$redirect === null
    && World::$statusUpdates === [[ORDER_ID, 'P', 'Awaiting PaymentHood payment.', 0]] && World::$orders[ORDER_ID]->order_status === 'P');

shop();
paymenthood(null, [400, problem(400, 'invalidRequest', 'A reference has 1 to 40 characters.')]);
$started = confirm();
check('a refusal of the request: not started, said as such', $started === false && messages() === $notStarted);

shop();
paymenthood(null, [400, problem(400, 'invalidPaymentProfile', 'Can not find any profile for the app for specific currency.')]);
$started = confirm();
check('no gateway takes the currency: the buyer is told the store takes no payment in it, the log names the app and the currency',
    $started === false && messages() === 'error:' . World::text('VMPAYMENT_PAYMENTHOOD_CURRENCY_NOT_TAKEN')
    && World::text('VMPAYMENT_PAYMENTHOOD_CURRENCY_NOT_TAKEN') === 'This store can\'t take payments in this currency right now.'
    && logged('no gateway of the sandbox app takes EUR'));

shop();
paymenthood(null, [400, problem(400, 'invalidPaymentProfile', 'Can not find any profile for the app for specific currency.')]);
confirm(true);
check('and a shop manager what to do about it', messages() === 'error:vmError: ' . World::text('VMPAYMENT_PAYMENTHOOD_CURRENCY_NOT_TAKEN_MANAGER'));

$inactive = [400, problem(400, 'appInactive', 'App is not active.')];

shop();
paymenthood(null, $inactive);
$started = confirm();
check('an inactive app (400, appInactive): the buyer gets the plain message', $started === false && messages() === $notStarted
    && World::$redirect === null && logged('the app is inactive'));

shop();
paymenthood(null, $inactive);
confirm(true);
check('and a shop manager the managers\' own text for it', messages() === 'error:vmError: '
    . World::text('VMPAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_MSG'));

shop();
paymenthood(null, null, $inactive);
confirm(true);
check('the same where the checkout session is refused so', messages() === 'error:vmError: '
    . World::text('VMPAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_MSG') && World::$redirect === null);

shop();
World::$orders[ORDER_ID]->order_total = 0.0;
$started = confirm();
check('an order of nothing to pay: not started, and nothing asked', $started === false && messages() === $notStarted && World::$httpCalls === []);

shop();
paymenthood(null, [400, problem(400, 'invalidRequest', "returnUrl must be an absolute https URL. Got: 'https://shop.example/index.php?task=x&paymenthood_proof=$proof'.")]);
confirm();
check('a refusal\'s detail that quotes the return address does not bring its proof into the log', logged('paymenthood_proof=[removed]')
    && !logged($proof));

shop();
World::$http = static function (): array {
    throw new RuntimeException('Request failed with Authorization: Bearer ' . World::SANDBOX_KEY);
};
confirm();
check('nor a transport error that quotes the key', logged('PaymentHood did not answer') && !logged(World::SANDBOX_KEY));

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step and the return page: every call with the shop\'s key through curl or stream alone, following no redirect');

/**
 * Whether every call that carried a key went through Joomla's curl or stream transport alone, told to follow no redirect,
 * never the socket transport (the stand-in's first, which follows any redirect with the request's headers), and none
 * reached another address than PaymentHood's.
 */
function keptFromRedirects(): bool
{
    foreach (World::$httpCalls as $call) {
        if (strpos((string) parse_url($call['url'], PHP_URL_HOST), 'paymenthood.com') === false) {
            return false;
        }

        if (isset($call['headers']['Authorization']) && (!in_array($call['transport'], ['curl', 'stream'], true)
            || ($call['options']['follow_location'] ?? null) !== false || $call['adapters'] !== ['curl', 'stream'])) {
            return false;
        }
    }

    return World::$httpCalls !== [];
}

shop();
confirm();
check('the pay step\'s calls (the payment, its checkout session), with the shop\'s key: curl or stream alone, following no redirect',
    count(World::$httpCalls) === 2 && keptFromRedirects() && World::$redirect === CHECKOUT_URL);

shop();
paymenthood(null, [302, '', ['Location' => 'https://elsewhere.example/v1/payments']]);
$started = confirm();
check('a payment\'s create answered 302: not followed, the key sent to no other address, the buyer told so as for any refusal',
    $started === false && messages() === $notStarted && World::$redirect === null && keptFromRedirects());

shop(payment('captured'));
$page = returnPage(buyerQuery());
check('the return page\'s read of the payment: curl or stream alone, following no redirect', count(callsButProviders()) === 1
    && keptFromRedirects() && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [302, '', ['Location' => 'https://elsewhere.example/v1/payments/' . PAYMENT_ID]]);
$page = returnPage(buyerQuery());
check('a read answered 302: not followed, and taken as a read that tells nothing, the order left as it is', keptFromRedirects()
    && World::$orders[ORDER_ID]->order_status === 'P' && World::$statusUpdates === []);

shop();
World::$transports = ['socket'];
$started = confirm();
check('a server whose Joomla has neither curl nor stream: no call with the key is made, the buyer asked to try again as when PaymentHood can\'t be reached',
    $started === false && World::$httpCalls === [] && messages() === $pageNotOpened && World::$redirect === null);

// ---------------------------------------------------------------------------------------------------------------------
section('The return page');

shop(payment('captured'));
$page  = returnPage(buyerQuery());
$reads = calls('GET', '/v1/apps/' . World::SANDBOX_APP . '/payments/' . PAYMENT_ID);
check('with its proof: the order\'s bound payment is read by its id, at its app, with its key, with no lock held, then applied under a short lock',
    $page['taken'] === true && World::$orders[ORDER_ID]->order_status === 'C' && count(callsButProviders()) === 1 && count($reads) === 1
    && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY && $reads[0]['locked'] === false
    && World::$locks === [ORDER_ID] && World::$transactions === ['start', 'commit'] && timedOut());
check('and what it applied is on the order\'s payment row: the state decided and the read\'s revision', (row()['paymenthood_payment_state'] ?? '') === 'paid'
    && (row()['paymenthood_revision'] ?? '') === '639010134724410000');
check('the result card shows the order and its amount, under VirtueMart\'s own title', strpos($page['html'], '12.50') !== false
    && strpos($page['html'], '#' . ORDER_ID) !== false && $page['title'] === 'Thank you for your order'
    && strpos($page['html'], 'Payment Successful') !== false);
check('the cart is emptied once the order is confirmed, the payment\'s row records it, and the page is no 403', World::$cartEmptied
    && (row()['paymenthood_cart_emptied'] ?? '') !== '' && !isset(World::$headers['status']));
check('a paid payment gets no checkout session', calls('POST', '/checkout-sessions') === [] && strpos($page['html'], 'Continue Payment') === false);
check('the card of a sandbox payment has the Sandbox badge', strpos($page['html'], '<span class="phrc-sandbox">') !== false);

$page = returnPage(buyerQuery());
check('a later visit of the paid order leaves the buyer\'s cart alone: it is emptied once', !World::$cartEmptied
    && strpos($page['html'], 'Payment Successful') !== false);

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$page = returnPage(buyerQuery());
check('the badge is the payment\'s app\'s: none for a live payment, though the store is in sandbox mode', World::$orders[ORDER_ID]->order_status === 'C'
    && strpos($page['html'], '<span class="phrc-sandbox">') === false);

shop(payment('captured'));
World::$methods[5]                                 = World::method(['virtuemart_paymentmethod_id' => 5, 'status_success' => 'S']);
World::$orders[ORDER_ID]->virtuemart_paymentmethod_id = 5;
returnPage(buyerQuery());
check('the order\'s own payment method sets its statuses, not the method its address names', World::$orders[ORDER_ID]->order_status === 'S');

shop(payment('created'));
$page = returnPage(buyerQuery());
check('a payment not paid yet, of an order still waiting for it: a new checkout session is its "Continue Payment"',
    count(calls('POST', '/checkout-sessions')) === 1 && strpos($page['html'], 'Continue Payment') !== false
    && strpos($page['html'], htmlspecialchars(CHECKOUT_URL, ENT_QUOTES)) !== false
    && strpos($page['html'], 'Payment Pending') !== false && World::$orders[ORDER_ID]->order_status === 'P');
check('and the cart is kept, to pay', !World::$cartEmptied);

shop(payment('created'));
World::$orders[ORDER_ID]->order_status = 'C';
$page = returnPage(buyerQuery());
check('an order confirmed here already gets no new session', calls('POST', '/checkout-sessions') === []
    && strpos($page['html'], 'Continue Payment') === false && World::$cartEmptied);

shop(payment('captured'));
World::$orders[ORDER_ID]->order_status = 'S';
$page = returnPage(buyerQuery());
check('a shipped order is never set back to confirmed by a return, and its buyer sees the payment done', World::$orders[ORDER_ID]->order_status === 'S'
    && World::$statusUpdates === [] && strpos($page['html'], 'Payment Successful') !== false);

shop(payment('created'));
paymenthood(payment('created'), null, [500, problem(500, 'internalError')]);
$page = returnPage(buyerQuery());
check('no session made: the buyer is asked to try again, not told it failed', strpos($page['html'], htmlspecialchars(World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES)) !== false
    && strpos($page['html'], 'Payment Failed') === false && !World::$cartEmptied);

shop(payment('created'));
paymenthood(payment('created'), null, [201, json(['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => PAYMENT_ID, 'url' => 'javascript:alert(1)', 'status' => 'open'])]);
$page = returnPage(buyerQuery());
check('a session link that is no https:// address is never shown: "try again" in its place', strpos($page['html'], 'Continue Payment') === false
    && strpos($page['html'], 'javascript:') === false
    && strpos($page['html'], htmlspecialchars(World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES)) !== false);

shop(payment('created'));
$connection                   = World::connection();
$connection['sandbox_events'] = '';
World::$row->custom_data      = json_encode($connection);
$page = returnPage(buyerQuery());
check('no new session at an app whose shop is not subscribed to its events: "try again", and the log says why',
    calls('POST', '/checkout-sessions') === [] && strpos($page['html'], 'Continue Payment') === false
    && strpos($page['html'], htmlspecialchars(World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES)) !== false
    && logged('is not subscribed to its events'));

shop(payment('captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]));
World::$orders[ORDER_ID]->order_status = 'S';
$page = returnPage(buyerQuery());
check('a capture that does not cover the order is decided pending, never paid: a shipped order\'s card does not say paid',
    (row()['paymenthood_payment_state'] ?? '') === 'pending' && strpos($page['html'], 'Payment Successful') === false && !World::$cartEmptied);

shop(payment('captured', ['referenceId' => (string) OTHER_ID]));
$page = returnPage(buyerQuery());
check('a read of the order\'s payment with another reference than the order\'s is not applied: "try again", nothing changed',
    World::$orders[ORDER_ID]->order_status === 'P' && World::$pluginWrites === [] && World::$statusUpdates === []
    && World::$orders[OTHER_ID]->order_status === 'P' && logged('was read with another reference than order ' . ORDER_ID));

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [500, problem(500, 'internalError')]);
$page = returnPage(buyerQuery());
check('a payment that cannot be read: pending, "try again", the order and the cart left as they are', strpos($page['html'], 'Payment Pending') !== false
    && strpos($page['html'], htmlspecialchars(World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES)) !== false && strpos($page['html'], 'Payment Failed') === false
    && World::$orders[ORDER_ID]->order_status === 'P' && !World::$cartEmptied);

shop(payment('captured'));
paymenthood(payment('captured', ['paymentId' => 'ZZZZZZZZZZZZZZZZ']), null, null, [200, json(payment('captured', ['paymentId' => 'ZZZZZZZZZZZZZZZZ']))]);
returnPage(buyerQuery());
check('an answer for another payment changes nothing', World::$orders[ORDER_ID]->order_status === 'P' && World::$statusUpdates === []);

$tryAgain = htmlspecialchars(World::text('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES);

foreach ([
    'an empty answer'                     => [200, ''],
    'a status this version does not know' => [200, json(payment('held'))],
    'no answer'                           => [0, ''],
] as $what => $read) {
    shop(payment('captured'));
    paymenthood(payment('captured'), null, null, $read);
    $page = returnPage(buyerQuery());
    check("an uncertain lookup ($what) is never acted on: the order, its row and the cart as they are, \"try again\"",
        World::$orders[ORDER_ID]->order_status === 'P' && World::$statusUpdates === [] && World::$pluginWrites === []
        && strpos($page['html'], 'Payment Pending') !== false && strpos($page['html'], $tryAgain) !== false && !World::$cartEmptied
        && calls('POST', '/checkout-sessions') === []);
}

foreach (['X' => 'cancelled', 'R' => 'refunded'] as $status => $what) {
    shop(payment('captured'));
    World::$orders[ORDER_ID]->order_status = $status;
    paymenthood(payment('captured'), null, null, [503, '']);
    $page = returnPage(buyerQuery());
    check("an uncertain lookup of an order $what here shows it as it is here, never pending or paid",
        strpos($page['html'], 'Payment Failed') !== false && World::$orders[ORDER_ID]->order_status === $status && !World::$cartEmptied);
}

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, 'paid');
World::$orders[ORDER_ID]->order_status = 'S';
paymenthood(payment('captured'), null, null, [503, '']);
$page = returnPage(buyerQuery());
check('nor a shipped order whose payment row applied it paid: shown paid, as it is here', strpos($page['html'], 'Payment Successful') !== false
    && World::$orders[ORDER_ID]->order_status === 'S');

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, 'refunded', 12.5, '639010134724420000');
$page = returnPage(buyerQuery());
check('a read older than the one the order applied is never applied: a stale capture confirms no order whose refund came later',
    World::$orders[ORDER_ID]->order_status === 'P' && World::$statusUpdates === [] && World::$pluginWrites === []
    && strpos($page['html'], 'Payment Successful') === false && !World::$cartEmptied && logged('older than the one order ' . ORDER_ID . ' applied'));

shop(payment('captured'), false);
$page = returnPage(buyerQuery());
check('an order with no payment recorded: nothing asked, nothing changed', World::$httpCalls === [] && World::$statusUpdates === []
    && strpos($page['html'], 'Payment Pending') !== false && !World::$cartEmptied);

shop(payment('captured'));
World::$row->params = '{"sandbox":"0"}';
returnPage(buyerQuery());
check('a sandbox payment changes no order while the store is live, and is not even read', World::$httpCalls === []
    && World::$orders[ORDER_ID]->order_status === 'P' && logged('a sandbox payment'));

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
returnPage(buyerQuery());
check('a live payment does, in sandbox mode too, read with the live app\'s key', World::$orders[ORDER_ID]->order_status === 'C'
    && (calls('GET', '/v1/apps/' . World::LIVE_APP . '/payments/' . PAYMENT_ID)[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY);

shop(payment('captured'));
World::$orders[ORDER_ID]->virtuemart_paymentmethod_id = World::OTHER_METHOD;
$page = returnPage(buyerQuery());
check('an order not paid with a PaymentHood method: the neutral refusal, nothing done', $page['title'] === NOT_VALID && nothingDone());

$refusals = [
    'without a proof (a link made before the proof was)' => [buyerQuery([BuyerLinkProof::PARAM => null]), 'the address has no proof'],
    'with an empty proof'                                => [buyerQuery([BuyerLinkProof::PARAM => '']), 'the address has no proof'],
    'with a wrong proof'                                 => [buyerQuery([BuyerLinkProof::PARAM => str_repeat('0', 64)]), 'the proof is wrong'],
    'with another order\'s proof'                        => [buyerQuery([BuyerLinkProof::PARAM => proofOf(OTHER_NUMBER, OTHER_PASS)]), 'the proof is wrong'],
    'with a proof in parts'                              => [buyerQuery([BuyerLinkProof::PARAM => [proofOf(ORDER_NUMBER, ORDER_PASS)]]), 'the proof is wrong'],
];

foreach ($refusals as $what => [$query, $reason]) {
    shop(payment('captured'));
    $query = array_filter($query, static function ($value): bool { return $value !== null; });
    $page  = returnPage($query);

    check("$what: nothing synced, shown or emptied", $page['taken'] === true && nothingDone() && World::$orders[ORDER_ID]->order_status === 'P');
    check("$what: the neutral message in place of the title, HTTP 403", $page['title'] === NOT_VALID && $page['html'] === ''
        && (World::$headers['status'] ?? '') === '403');
    check("$what: the log names the order and the reason, not the proof", logged('Return: refused for order ' . ORDER_ID . ' - ' . $reason)
        && !logged(proofOf(ORDER_NUMBER, ORDER_PASS)) && !logged(proofOf(OTHER_NUMBER, OTHER_PASS)));
}

shop(payment('captured'));
$page = returnPage(buyerQuery(['on' => OTHER_NUMBER]));
check('the proof of one order with the number of another: refused, and the other order is left alone', $page['title'] === NOT_VALID && nothingDone()
    && World::$orders[OTHER_ID]->order_status === 'P' && logged('refused for order ' . OTHER_ID . ' - the proof is wrong'));

shop(payment('captured'));
$page = returnPage(buyerQuery(['on' => 'ORD999']));
check('an order number that is no order: the same message, and no order read', $page['title'] === NOT_VALID && nothingDone()
    && World::$orderReads === ['getOrderIdByOrderNumber'] && (World::$headers['status'] ?? '') === '403');

shop(payment('captured'));
$query = buyerQuery();
unset($query['on']);
$page = returnPage($query);
check('no order number at all: the same message', $page['title'] === NOT_VALID && nothingDone() && World::$orderReads === []);

shop(payment('captured'));
$page = returnPage(buyerQuery(['on' => [ORDER_NUMBER]]));
check('an order number in parts: the same message', $page['title'] === NOT_VALID && nothingDone());

shop(payment('captured'));
$page = returnPage(buyerQuery([BuyerLinkProof::PARAM => null]), false);
check('where VirtueMart passes no title, the message is the page', $page['html'] === '<p>' . NOT_VALID . '</p>' && nothingDone());

shop(payment('captured'));
World::$siteSecret = '';
$page = returnPage(buyerQuery([BuyerLinkProof::PARAM => hash_hmac('sha256', 'paymenthood-order|' . ORDER_NUMBER . '|' . ORDER_PASS, '')]));
check('a site with no secret refuses every proof, and logs it as an error', $page['title'] === NOT_VALID && nothingDone()
    && logged('the site has no secret'));

shop(payment('captured'));
$page = returnPage(buyerQuery(['pm' => (string) World::OTHER_METHOD, BuyerLinkProof::PARAM => null]));
check('the return of another payment method is not this plugin\'s: it sets nothing', $page['taken'] === null && $page['title'] === 'Thank you for your order'
    && $page['html'] === '' && World::$headers === [] && nothingDone());

// ---------------------------------------------------------------------------------------------------------------------
section('The events');

const WEBHOOK_ID = 'msg_2Lh8cP1aZ7qR4vT9wX0yB3dF';

/**
 * An event of $app about $paymentId, as Paymenthood posts it: a CloudEvent in JSON, its source /apps/{appId} as the merchant
 * API version 1 writes it, with $fields in place of its own.
 */
function event(string $type = 'payment.updated', string $app = World::SANDBOX_APP, ?string $paymentId = PAYMENT_ID, array $fields = []): string
{
    $data = $type === 'test' ? ['shopId' => World::SANDBOX_SHOP] : ['paymentId' => $paymentId, 'revision' => '639010134724410000'];

    return json(array_filter($fields + ['specversion' => '1.0', 'id' => '5f0c7f6e-2a8e-4c86-9a8c-0f1d4a0c2f11', 'source' => '/apps/' . $app,
        'type' => $type, 'subject' => 'payments/' . $paymentId, 'time' => '2026-12-02T09:31:12.4410000Z',
        'datacontenttype' => 'application/json', 'data' => array_filter($data, static function ($value): bool { return $value !== null; })],
        static function ($value): bool { return $value !== null; }));
}

/** The headers Paymenthood signs $body with: the key is the bytes of the secret's base64, as the sender reads it. */
function signed(string $body, string $secret, ?int $time = null, string $id = WEBHOOK_ID): array
{
    $time = (string) ($time ?? time());
    $key  = base64_decode(substr($secret, strlen('whsec_')), true);

    return [
        'webhook-id'        => secret($id),
        'webhook-timestamp' => $time,
        'webhook-signature' => secret('v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $time . '.' . $body, $key, true))),
    ];
}

/** A status code no handler sets: still there after a request, the handler set none. */
const UNTOUCHED_STATUS = 299;

/**
 * One request to VirtueMart's notify address (task=notify, which goes to every payment plugin), with $query beside it,
 * its body $body, and $headers as PHP puts them into $_SERVER, or the webhook-* ones as getallheaders() alone has them.
 * Returns [HTTP status, what was printed, what the handler returned].
 */
function notify(array $query, string $body, array $headers = [], bool $getallheadersOnly = false): array
{
    World::request(['option' => 'com_virtuemart', 'view' => 'vmplg', 'task' => 'notify', 'tmpl' => 'component'] + $query);
    $_SERVER['REQUEST_METHOD'] = 'POST';

    foreach ($headers as $name => $value) {
        if ($getallheadersOnly && $name !== 'Authorization') {
            World::$allHeaders[$name] = $value;
        } else {
            $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
    }

    http_response_code(UNTOUCHED_STATUS);
    ob_start();
    $returned = World::withBody($body, static function () {
        return plugin()->plgVmOnPaymentNotification();
    });
    $printed = (string) ob_get_clean();

    return [http_response_code(), $printed, $returned];
}

/** One event to the events address the connect subscribes: with the sandbox app's token by default. */
function eventTo(string $body, array $headers, string $token = World::SANDBOX_WEBHOOK_TOKEN, bool $getallheadersOnly = false): array
{
    return notify([ConnectService::EVENTS_PARAM => '1'], $body, ['Authorization' => 'Bearer ' . $token] + $headers, $getallheadersOnly);
}

/** A sandbox event (its body $body, else one about the order's payment), signed with the sandbox app's secret, with its token. */
function sandboxEvent(string $type = 'payment.updated', ?string $body = null): array
{
    $body = $body ?? event($type);

    return eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
}

/** The lines the event's checks wrote, of a stage. */
function lines(string $stage): array
{
    return array_values(array_filter(World::$logs, static function (string $line) use ($stage): bool {
        return strpos($line, '[' . $stage . ']') === 0;
    }));
}

/** A refused event: 401, no order read or changed, Paymenthood not asked, and one line in the log of $stage. */
function refusedUntouched(array $answer, string $stage = 'event.signature'): bool
{
    return $answer[0] === 401 && $answer[1] === '{"received":false,"error":"unauthorized"}' && World::$orderReads === [] && nothingDone()
        && World::$orders[ORDER_ID]->order_status === 'P' && count(lines($stage)) === 1;
}

/**
 * An event answered 200 and skipped, as one the store will never act on (any other answer is only sent again): nothing
 * of the order changed, and the log says why.
 */
function skipped(array $answer): bool
{
    return $answer[0] === 200 && $answer[1] === '{"received":true}' && World::$statusUpdates === []
        && World::$orders[ORDER_ID]->order_status === 'P' && logged('Event skipped');
}

/** An event answered $status with $error, and nothing of the order changed. */
function answered(array $answer, int $status, string $error): bool
{
    return $answer[0] === $status && $answer[1] === json_encode(['received' => false, 'error' => $error])
        && World::$statusUpdates === [] && World::$orders[ORDER_ID]->order_status === 'P';
}

shop(payment('captured'));
$answer = sandboxEvent();
$reads  = calls('GET', '/v1/apps/' . World::SANDBOX_APP . '/payments/' . PAYMENT_ID);
check('signed with its app\'s secret, with its app\'s token: taken, and the order is confirmed', $answer[0] === 200
    && $answer[1] === '{"received":true}' && World::$orders[ORDER_ID]->order_status === 'C' && lines('event.signature') === []);
$providerReads = array_values(array_filter(World::$httpCalls, 'isProvidersRead'));
check('the payment is read back once, by its id, with its app\'s key and the short timeout, with no lock held, and nothing else is asked but the providers\' names',
    count($reads) === 1 && count(callsButProviders()) === 1 && $reads[0]['locked'] === false
    && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY && timedOut());
check('the providers\' names read once, after the payment and before the lock, with no key and the short timeout, and kept an hour',
    count($providerReads) === 1 && $providerReads[0]['locked'] === false && !isset($providerReads[0]['headers']['Authorization'])
    && array_search($providerReads[0], World::$httpCalls, true) > array_search($reads[0], World::$httpCalls, true)
    && (World::$cacheLifetimes['plg_vmpayment_paymenthood'] ?? null) === 60
    && json_decode((string) (World::$cache['plg_vmpayment_paymenthood']['providers'] ?? ''), true) === PROVIDERS);
check('the connection is read once, the one the event was authenticated with', World::$connectionReads === 1);
check('the order is changed under its row\'s lock, and the buyer told once', World::$locks === [ORDER_ID]
    && World::$transactions === ['start', 'commit'] && count(World::$statusUpdates) === 1 && World::$statusUpdates[0][3] === 1);
check('the order\'s comment names the provider by its name, its transaction id and the payment', strpos(World::$statusUpdates[0][2] ?? '', 'State: paid.') !== false
    && strpos(World::$statusUpdates[0][2], 'Provider: Stripe.') !== false && strpos(World::$statusUpdates[0][2], 'TxID: pi_3Q8xTx2eZvKYlo2C.') !== false
    && strpos(World::$statusUpdates[0][2], 'PaymentID: ' . PAYMENT_ID . '.') !== false && strpos(World::$statusUpdates[0][2], 'Gateway') === false);
check('the order\'s payment row keeps the state and the revision applied, the provider\'s transaction id and the payment',
    (row()['paymenthood_payment_state'] ?? '') === 'paid' && (row()['paymenthood_revision'] ?? '') === '639010134724410000'
    && (row()['paymenthood_transaction_id'] ?? '') === 'pi_3Q8xTx2eZvKYlo2C'
    && json_decode((string) (row()['paymenthood_fullresponse'] ?? ''), true) === payment('captured'));

World::$orders[OTHER_ID]->order_status = 'P';
World::recordPayment(OTHER_ID, 'OTHERPAYMENT0001', World::SANDBOX_APP, '', 99.0);
paymenthood(payment('captured', ['paymentId' => 'OTHERPAYMENT0001', 'referenceId' => (string) OTHER_ID,
    'amount' => ['value' => '99.00', 'currency' => 'EUR'], 'capturedAmount' => ['value' => '99.00', 'currency' => 'EUR']]), null, null, null,
    null, [503, '']);
$body   = event('payment.updated', World::SANDBOX_APP, 'OTHERPAYMENT0001');
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
check('the next order\'s event within the hour: the providers\' names as kept, nothing asked of the list', $answer[0] === 200
    && World::$orders[OTHER_ID]->order_status === 'C' && array_filter(World::$httpCalls, 'isProvidersRead') === []
    && strpos(World::$statusUpdates[0][2] ?? '', 'Provider: Stripe.') !== false);

foreach ([
    'can\'t be read (503)'            => [[503, ''], false],
    'is no list PaymentHood answered' => [[200, '"none"'], false],
    'names other providers alone'     => [[200, json([PROVIDERS[0]])], true],
] as $what => [$list, $kept]) {
    shop(payment('captured'));
    paymenthood(payment('captured'), null, null, null, null, $list);
    $answer = sandboxEvent();
    check("the list of providers $what: the order confirmed all the same, its comment naming the provider by its word",
        $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C' && strpos(World::$statusUpdates[0][2] ?? '', 'Provider: stripe.') !== false
        && isset(World::$cache['plg_vmpayment_paymenthood']['providers']) === $kept);
}

// A read that failed is kept a minute: the next event, a request of its own, does not ask again meanwhile.
shop(payment('captured'));
paymenthood(payment('captured'), null, null, null, null, [503, '']);
sandboxEvent();
$failedReads = count(array_filter(World::$httpCalls, 'isProvidersRead'));
World::recordPayment(OTHER_ID, 'OTHERPAYMENT0001', World::SANDBOX_APP, '', 99.0);
$other = payment('captured', ['paymentId' => 'OTHERPAYMENT0001', 'referenceId' => (string) OTHER_ID,
    'amount' => ['value' => '99.00', 'currency' => 'EUR'], 'capturedAmount' => ['value' => '99.00', 'currency' => 'EUR']]);
paymenthood($other, null, null, null, null, [200, json(PROVIDERS)]);
$body   = event('payment.updated', World::SANDBOX_APP, 'OTHERPAYMENT0001');
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
check('a read of the providers that failed is kept a minute: the next order\'s event asks nothing of the list, its comment naming the provider by its word',
    $failedReads === 1 && $answer[0] === 200 && World::$orders[OTHER_ID]->order_status === 'C'
    && array_filter(World::$httpCalls, 'isProvidersRead') === [] && strpos(World::$statusUpdates[0][2] ?? '', 'Provider: stripe.') !== false);

$failed       = json_decode((string) (World::$cache['plg_vmpayment_paymenthood']['providers_failed'] ?? ''), true);
$failed['at'] = time() - 61;
World::$cache['plg_vmpayment_paymenthood']['providers_failed'] = (string) json_encode($failed);
World::$orders[OTHER_ID]->order_status = 'P';
World::$pluginRows = array_filter(World::$pluginRows, static function (array $row): bool { return (int) $row['virtuemart_order_id'] !== OTHER_ID; });
World::recordPayment(OTHER_ID, 'OTHERPAYMENT0001', World::SANDBOX_APP, '', 99.0);
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
check('a minute later, read again: the comment names the provider by its name', $answer[0] === 200
    && count(array_filter(World::$httpCalls, 'isProvidersRead')) === 1 && strpos(World::$statusUpdates[0][2] ?? '', 'Provider: Stripe.') !== false);

shop(payment('captured', ['provider' => ['type' => 'tapAed', 'transactionId' => 'chg_TS01']]));
sandboxEvent();
check('a name with brackets as the provider writes it ("Tap (AED)")', strpos(World::$statusUpdates[0][2] ?? '', 'Provider: Tap (AED).') !== false);

shop(payment('captured', ['provider' => ['type' => 'stripe', 'transactionId' => 'pi_1']]));
paymenthood(payment('captured', ['provider' => ['type' => 'stripe', 'transactionId' => 'pi_1']]), null, null, null, null,
    [200, json([['type' => 'stripe', 'name' => 'St<b>ripe</b>"', 'logo' => 'https://checkout.paymenthood.com/api/provider-logos/stripe.webp']])]);
sandboxEvent();
check('a name of any other character keeps none of them: no markup reaches the order\'s history',
    strpos(World::$statusUpdates[0][2] ?? '', 'Provider: Stbripeb.') !== false && strpos(World::$statusUpdates[0][2] ?? '', '<') === false);

shop(payment('pending'));
sandboxEvent();
check('a payment whose read changes no status (pending) asks nothing of the list', array_filter(World::$httpCalls, 'isProvidersRead') === []);

shop(payment('captured', ['provider' => null]));
sandboxEvent();
check('nor one that names no provider: its comment names none', World::$orders[ORDER_ID]->order_status === 'C'
    && array_filter(World::$httpCalls, 'isProvidersRead') === [] && strpos(World::$statusUpdates[0][2] ?? '', 'Provider:') === false);

shop(payment('captured'));
sandboxEvent();
$answer = sandboxEvent();
check('the same event again: taken, and the order is not changed or the buyer told twice', $answer[0] === 200 && World::$statusUpdates === []
    && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$body   = event('payment.updated', World::LIVE_APP);
$answer = eventTo($body, signed($body, World::LIVE_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
$reads  = calls('GET', '/v1/apps/' . World::LIVE_APP . '/payments/' . PAYMENT_ID);
check('in sandbox mode, the live app\'s event is taken with the live app\'s key: its app is the one it names, not the mode',
    $answer[0] === 200 && count($reads) === 1 && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::LIVE_KEY
    && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'), false);
$connection                   = World::connection();
$connection['live_app_id']    = 'sameapp';
$connection['sandbox_app_id'] = 'sameapp';
World::$row->custom_data      = json_encode($connection);
World::recordPayment(ORDER_ID, PAYMENT_ID, 'sameapp');
$body   = event('payment.updated', 'sameapp');
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
$reads  = calls('GET', '/v1/apps/sameapp/payments/' . PAYMENT_ID);
check('the credentials are those of the app whose token matched, by its kind, even where both apps carry one id', $answer[0] === 200
    && count($reads) === 1 && ($reads[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY
    && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'));
World::$row->params = '{"sandbox":"0"}';
$answer = sandboxEvent();
check('in live mode the sandbox app\'s event changes no order: skipped (200), its payment not even read', skipped($answer)
    && World::$httpCalls === []);

shop(payment('captured'));
World::$row->params = '{"sandbox":"0"}';
$answer = sandboxEvent('test');
check('its test event is answered all the same', $answer[0] === 200);

shop(payment('captured'));
$body   = event('payment.updated', World::SANDBOX_APP);
$answer = eventTo($body, signed($body, World::LIVE_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
check('the live app\'s token and signature on an event whose source is the sandbox app: refused, nothing asked', answered($answer, 400, 'another_app')
    && World::$httpCalls === []);

shop(payment('captured'));
$body   = event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['source' => '/v2/apps/' . World::SANDBOX_APP]);
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
check('an event whose source is /v2/apps/{appId}, as one made before version 1 is sent again: taken, the order confirmed',
    $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$body   = event('payment.updated', World::LIVE_APP, PAYMENT_ID, ['source' => '/v2/apps/' . World::LIVE_APP]);
$answer = eventTo($body, signed($body, World::LIVE_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
check('and the live app\'s of /v2/apps/{its id}', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');

foreach ([
    'of the other app (/v2/apps/{the live app})'   => '/v2/apps/' . World::LIVE_APP,
    'of a version it never had (/v1/apps/{appId})' => '/v1/apps/' . World::SANDBOX_APP,
    'below the app (/apps/{appId}/payments)'       => '/apps/' . World::SANDBOX_APP . '/payments',
    'of the app\'s id alone'                       => World::SANDBOX_APP,
    'in capitals (/APPS/{appId})'                  => '/APPS/' . World::SANDBOX_APP,
] as $what => $source) {
    shop(payment('captured'));
    $body   = event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['source' => $source]);
    $answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET));
    check("a source $what: refused (400), nothing asked", answered($answer, 400, 'another_app') && World::$httpCalls === []);
}

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET), str_repeat('3', 64));
check('a token of neither app is refused before the signature is looked at', refusedUntouched($answer, 'event.auth')
    && logged('token mismatch') && lines('event.signature') === []);

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET), '');
check('no token at all: the same', refusedUntouched($answer, 'event.auth'));

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, signed($body, World::LIVE_SIGNING_SECRET));
check('signed with the other app\'s secret: refused, nothing about any order read or changed', refusedUntouched($answer));
check('the one log line gives the reason and says a rotated secret needs a new connect', strpos(lines('event.signature')[0] ?? '', 'signature mismatch') !== false
    && strpos(lines('event.signature')[0] ?? '', 'rotated') !== false && strpos(lines('event.signature')[0] ?? '', 'Connect to another project') !== false);

shop(payment('captured'));
$body    = event();
$headers = signed($body, World::SANDBOX_SIGNING_SECRET);
$answer  = eventTo(str_replace('"payment.updated"', '"payment.updated" ', $body), $headers);
check('a body changed after it was signed: refused', refusedUntouched($answer) && strpos(lines('event.signature')[0] ?? '', 'mismatch') !== false);

shop(payment('captured'));
$answer = eventTo(event(), []);
check('no signature headers: refused as missing, as no event is taken unsigned', refusedUntouched($answer)
    && strpos(lines('event.signature')[0] ?? '', 'signature missing') !== false);

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET, time() - 400));
check('signed 400 s ago: refused, and the log gives the clock difference', refusedUntouched($answer)
    && preg_match('/signature outside_window \| app=sandbox \| clockDifference=\+40[0-2]s/', lines('event.signature')[0] ?? '') === 1);

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, ['webhook-timestamp' => 'yesterday'] + signed($body, World::SANDBOX_SIGNING_SECRET));
check('a time that is no time: refused as malformed', refusedUntouched($answer) && strpos(lines('event.signature')[0] ?? '', 'signature malformed') !== false);

shop(payment('captured'));
$body   = event();
$answer = eventTo($body, signed($body, World::SANDBOX_SIGNING_SECRET), World::SANDBOX_WEBHOOK_TOKEN, true);
check('headers that only getallheaders() has are read there', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');

shop(payment('captured'));
$answer = sandboxEvent('test');
check('a test event: 200, and nothing asked or changed', $answer[0] === 200 && $answer[1] === '{"received":true}' && nothingDone()
    && World::$orders[ORDER_ID]->order_status === 'P' && logged('type=test'));

shop(payment('captured'));
$answer = sandboxEvent('payment.archived');
check('a well-formed type the plugin does not act on: 200, skipped, as more will come', $answer[0] === 200 && nothingDone());

foreach ([
    'a body that is no JSON'      => '{"specversion":',
    'an event without a type'     => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['type' => null]),
    'an event whose type is no string' => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['type' => 7]),
    'an event without an id'      => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['id' => null]),
    'an event without a specversion' => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['specversion' => null]),
    'an event of specversion 0.3'    => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['specversion' => '0.3']),
    'an event of specversion 1'      => event('payment.updated', World::SANDBOX_APP, PAYMENT_ID, ['specversion' => 1]),
] as $what => $body) {
    shop(payment('captured'));
    $answer = sandboxEvent('payment.updated', $body);
    check("$what, signed: 400, nothing asked or changed", answered($answer, 400, 'not_an_event') && nothingDone());
}

foreach ([
    'a payment event naming none' => event('payment.updated', World::SANDBOX_APP, null),
    'a payment id that is no id'  => event('payment.updated', World::SANDBOX_APP, '../../apps'),
] as $what => $body) {
    shop(payment('captured'));
    $answer = sandboxEvent('payment.updated', $body);
    check("$what, signed: 400, nothing asked or changed", answered($answer, 400, 'no_payment') && nothingDone());
}

shop(payment('captured'));
World::$row->params = '{"sandbox":"0"}';
$answer = sandboxEvent('payment.updated', event('payment.updated', World::SANDBOX_APP, null));
check('a payment event naming no payment is refused before anything is skipped: 400, though a live store skips the sandbox app\'s',
    answered($answer, 400, 'no_payment') && nothingDone());

shop(payment('captured'));
$answer = sandboxEvent('payment.archived', event('payment.archived', World::SANDBOX_APP, null));
check('and before a payment type the plugin does not act on is', answered($answer, 400, 'no_payment'));

shop(null);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP);
$answer = sandboxEvent();
check('a payment that is none of the shop\'s (404 at PaymentHood): skipped (200), never to be acted on', skipped($answer));

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [500, problem(500, 'internalError')]);
$answer = sandboxEvent();
check('a payment that cannot be read now: 503, so PaymentHood sends it again', answered($answer, 503, 'payment_not_read'));

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [200, json(array_diff_key(payment('captured'), ['status' => 1]))]);
$answer = sandboxEvent();
check('an answer without a status: 502, nothing changed', answered($answer, 502, 'payment_not_understood'));

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [200, json(payment('captured', ['paymentId' => 'ZZZZZZZZZZZZZZZZ']))]);
$answer = sandboxEvent();
check('an answer for another payment than the event\'s: 502, nothing changed', answered($answer, 502, 'payment_not_understood'));

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [200, json(array_diff_key(payment('captured'), ['referenceId' => 1]))]);
$answer = sandboxEvent();
check('a payment answered without its reference: 502, nothing changed', answered($answer, 502, 'payment_not_understood'));

foreach ([
    'a reference that is no order id'      => 'order-101',
    'a reference with a leading zero'      => '0101',
    'a reference naming no order'          => '999',
] as $what => $reference) {
    shop(payment('captured', ['referenceId' => $reference]));
    $answer = sandboxEvent();
    check("$what: skipped (200), no order changed", skipped($answer) && World::$orders[OTHER_ID]->order_status === 'P');
}

shop(payment('captured', ['referenceId' => '1000000101']), false);
World::addOrder(1000000101, 'ORD1000000101', 'p_Big1');
World::recordPayment(1000000101, PAYMENT_ID, World::SANDBOX_APP);
$answer = sandboxEvent();
check('a reference of ten digits names no order, even where one has that id: more than a 32-bit PHP\'s integer holds',
    skipped($answer) && World::$orders[1000000101]->order_status === 'P');

shop(payment('captured'));
World::$orders[ORDER_ID]->virtuemart_paymentmethod_id = World::OTHER_METHOD;
$answer = sandboxEvent();
check('an order paid with another payment method: skipped (200), left alone', skipped($answer));

shop(payment('captured'));
World::$methods[World::METHOD_ID] = World::method(['status_success' => 'S']);
sandboxEvent();
check('the order\'s own payment method sets its statuses', World::$orders[ORDER_ID]->order_status === 'S');

shop(payment('captured'), false);
$answer = sandboxEvent();
check('an event that comes before the pay step recorded the payment: 503, so it is taken when sent again', answered($answer, 503, 'not_recorded_yet'));

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, 'YYYYYYYYYYYYYYYY', World::SANDBOX_APP);
$answer = sandboxEvent();
check('an event of another payment than the order recorded: skipped (200), nothing changed, and said in the log', skipped($answer)
    && logged('is not the payment order ' . ORDER_ID . ' recorded'));
check('... logged as a warning', levelOf('is not the payment order ' . ORDER_ID . ' recorded') === \Joomla\CMS\Log\Log::WARNING);

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$answer = sandboxEvent();
check('nor of the same id at another app', skipped($answer));

shop(payment('captured'));
World::$failStatusUpdates = true;
$answer = sandboxEvent();
check('a status VirtueMart does not write: 500, rolled back, so PaymentHood sends it again', answered($answer, 500, 'not_processed')
    && World::$transactions === ['start', 'rollback']);

shop(payment('captured'));
World::$failRowWrites = true;
$answer = sandboxEvent();
check('a payment row the table does not take: 500, rolled back', $answer[0] === 500 && World::$transactions === ['start', 'rollback']);

shop(payment('captured'));
World::$failConnectionRead = true;
$answer = sandboxEvent();
check('a connection that cannot be read: 500, never 401', $answer[0] === 500 && $answer[1] === '{"received":false,"error":"not_processed"}'
    && World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The events: the payment as read is applied under a short lock of the order\'s row');

shop(payment('captured'));
sandboxEvent();
check('nothing is asked of PaymentHood while the order\'s row is locked', World::$locks === [ORDER_ID]
    && array_filter(World::$httpCalls, static function (array $call): bool { return $call['locked']; }) === []);

shop(payment('captured'));
paymenthood(payment('captured'), null, null, [503, '']);
$answer = sandboxEvent();
check('a payment that cannot be read: 503, and the order\'s row not even locked', answered($answer, 503, 'payment_not_read') && World::$locks === []);

shop(payment('held'));
$answer = sandboxEvent();
check('a payment in a status this version does not know: skipped (200), nothing applied, its row as it was', skipped($answer)
    && World::$pluginWrites === [] && (row()['paymenthood_payment_state'] ?? null) === '' && logged('a status this version does not know'));

shop(payment('captured'));
World::$lockedMethod = World::OTHER_METHOD;
$answer = sandboxEvent();
check('an order whose row, read under its lock, is no longer of a PaymentHood method: skipped (200), nothing written',
    skipped($answer) && World::$pluginWrites === [] && logged('is not paid with a PaymentHood payment method'));

shop(payment('captured'));
World::$lockedMethod = World::OTHER_METHOD;
returnPage(buyerQuery());
check('nor is it applied on the buyer\'s return', World::$statusUpdates === [] && World::$pluginWrites === []
    && World::$orders[ORDER_ID]->order_status === 'P');

shop(payment('captured'));
World::$orders[ORDER_ID]->order_total = 20.0;
$answer = sandboxEvent();
check('the capture is weighed against the order\'s total as its locked row has it now (20.00), not what the pay step recorded (12.50)',
    $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'P' && (row()['paymenthood_payment_state'] ?? '') === 'pending'
    && logged('does not cover what the order is owed now, 20.00 EUR'));

shop(payment('captured', ['amount' => ['value' => '20.00', 'currency' => 'EUR'], 'capturedAmount' => ['value' => '20.00', 'currency' => 'EUR']]), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, '', 30.0);
World::$orders[ORDER_ID]->order_total = 20.0;
$answer = sandboxEvent();
check('and one that covers the order\'s total now confirms it, whatever the pay step recorded', $answer[0] === 200
    && World::$orders[ORDER_ID]->order_status === 'C');

/** An event about the order's payment, which Paymenthood holds as $payment, of an order in $status that applied $state at $applied. */
function appliedAt(string $applied, array $payment, string $state, string $status): array
{
    shop($payment, false);
    World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, $state, 12.5, $applied);
    World::$orders[ORDER_ID]->order_status = $status;

    return sandboxEvent();
}

$answer = appliedAt('639010134724420000', payment('captured'), 'refunded', 'P');
check('a read older than the revision the order applied is skipped (200): a stale capture confirms no order whose refund came later',
    skipped($answer) && World::$pluginWrites === [] && (row()['paymenthood_payment_state'] ?? '') === 'refunded'
    && (row()['paymenthood_revision'] ?? '') === '639010134724420000' && logged('older than the one order ' . ORDER_ID . ' applied'));
// a payment's events come close together and the first one's read takes the newest: the rest are expected
check('... logged as information, not as a warning', levelOf('older than the one order ' . ORDER_ID . ' applied') === \Joomla\CMS\Log\Log::INFO);

$answer = appliedAt('639010134724410000', payment('captured', ['refundedAmount' => ['value' => '12.50', 'currency' => 'EUR'],
    'readyForFulfillment' => false, 'revision' => '639010134724420000']), 'paid', 'C');
check('a newer one is applied, and its revision kept', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'R'
    && (row()['paymenthood_revision'] ?? '') === '639010134724420000');

$answer = appliedAt('639010134724410000', payment('captured'), 'paid', 'C');
check('the same one again is applied: it changes nothing more, and its revision is kept again', $answer[0] === 200
    && World::$statusUpdates === [] && count(World::$pluginWrites) === 1 && (World::$pluginWrites[0]['paymenthood_revision'] ?? '') === '639010134724410000'
    && World::$orders[ORDER_ID]->order_status === 'C');

$answer = appliedAt('999', payment('failed', ['revision' => '1000']), 'pending', 'P');
check('revisions are compared as numbers: 1000 is newer than 999', World::$orders[ORDER_ID]->order_status === 'X'
    && (row()['paymenthood_revision'] ?? '') === '1000');

$answer = appliedAt('1000', payment('failed', ['revision' => '0999']), 'pending', 'P');
check('and 0999 is older than 1000', skipped($answer));

foreach (['W/"7"' => 'that is no decimal number', null => 'of no revision at all'] as $revision => $what) {
    $answer = appliedAt('639010134724420000', payment('failed', ['revision' => $revision === '' ? null : $revision]), 'pending', 'P');
    check("once the order applied a revision, a read $what changes nothing: 502, so it is sent again", answered($answer, 502, 'payment_not_understood')
        && World::$pluginWrites === [] && (row()['paymenthood_revision'] ?? '') === '639010134724420000');
}

$answer = appliedAt('', payment('failed', ['revision' => null]), '', 'P');
check('before any was applied, a read of none is applied, and no revision kept', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'X'
    && (row()['paymenthood_revision'] ?? '') === '');

shop(payment('captured', ['revision' => '639010134724420000']), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, '', 12.5, '639010134724410000');
returnPage(buyerQuery());
check('the buyer\'s return keeps the revision of the read it applied too', World::$orders[ORDER_ID]->order_status === 'C'
    && (row()['paymenthood_revision'] ?? '') === '639010134724420000');

// ---------------------------------------------------------------------------------------------------------------------
section('Notes in the order\'s history: once for each dispute and each amount refunded, marked only once the history holds them');

/** An event about the order's payment ($payment) of a confirmed order whose payment row keeps the notes $notes. */
function noteEvent(array $payment, string $notes = ''): array
{
    shop($payment, false);
    World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, 'paid', 12.5, '639010134724400000', $notes);
    World::$orders[ORDER_ID]->order_status = 'C';

    return sandboxEvent();
}

/** The notes the order's payment row keeps, by kind. */
function notesKept(): array
{
    $notes = (array) json_decode((string) (row()['paymenthood_notes'] ?? ''), true);
    ksort($notes);

    return $notes;
}

// The notes' texts, written out here as the language file should have them: never read from it, so a wrong text there fails.

function noteOfDispute(string $reason = '', string $captured = '12.50 EUR'): string
{
    return 'PaymentHood: a dispute was opened on payment ' . PAYMENT_ID . ' (captured: ' . $captured . '). The order\'s status stays as it'
        . ' is until the dispute is decided.' . ($reason !== '' ? ' The dispute\'s reason: ' . $reason . '.' : '');
}

function noteOfLostDispute(string $reason = '', string $captured = '12.50 EUR'): string
{
    return 'PaymentHood: the dispute on payment ' . PAYMENT_ID . ' (captured: ' . $captured . ') was lost. The order\'s status stays as it'
        . ' is.' . ($reason !== '' ? ' The dispute\'s reason: ' . $reason . '.' : '');
}

function noteOfRefund(string $amount, string $captured = '12.50 EUR'): string
{
    return 'PaymentHood: ' . $amount . ' of payment ' . PAYMENT_ID . ' was refunded (captured: ' . $captured . ').';
}

function noteOfHold(string $why, string $amount = '12.50 EUR'): string
{
    $payment = PAYMENT_ID;

    return [
        'review'     => "PaymentHood: payment $payment (captured: $amount) is held for review. The order's status stays as it is until PaymentHood releases it.",
        'authorized' => "PaymentHood: payment $payment (authorized: $amount) is held for review. The order's status stays as it is until PaymentHood releases it.",
        'refund'     => "PaymentHood: a refund of payment $payment (captured: $amount) is on its way. The order's status stays as it is.",
        'unknown'    => "PaymentHood: the outcome of the last operation on payment $payment (captured: $amount) is not known yet. The order's status stays as it is until it is known.",
        'other'      => "PaymentHood: payment $payment (captured: $amount) is not ready to fulfil yet. The order's status stays as it is.",
    ][$why];
}

$disputed = payment('captured', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]);
$partly   = static function (string $value): array {
    return payment('captured', ['refundedAmount' => ['value' => $value, 'currency' => 'EUR'], 'readyForFulfillment' => false]);
};

noteEvent($disputed);
check('an open dispute is noted with what the payment captured, and the payment row keeps it as noted', (World::$statusUpdates[0][2] ?? '')
    === noteOfDispute() && notesKept() === ['dispute' => 'open -', 'paid' => '1'] && (row()['paymenthood_payment_state'] ?? '') === 'dispute_open');

noteEvent($disputed, '{"dispute":"open"}');
check('the same dispute open is not noted twice', World::$statusUpdates === []);

noteEvent(payment('captured', ['dispute' => ['status' => 'open', 'reason' => 'fraudulent'], 'readyForFulfillment' => false]), '{"dispute":"open"}');
check('a dispute 2.2.0 noted open is the same open dispute with its reason: no second note after the update, its reason kept for later',
    World::$statusUpdates === [] && notesKept() === ['dispute' => 'open f4d089ec', 'paid' => '1']);

noteEvent(payment('captured'), '{"dispute":"open"}');
check('once it is no longer open (won, ready again), the mark goes', notesKept() === ['paid' => '1'] && World::$statusUpdates === []);

noteEvent($disputed, '');
check('so a dispute that opens after it is noted again', count(World::$statusUpdates) === 1);

noteEvent($partly('3.75'));
check('a part refunded is noted with its amount, beside what was captured', (World::$statusUpdates[0][2] ?? '') === noteOfRefund('3.75 EUR')
    && notesKept() === ['paid' => '1', 'refund' => '3.75 EUR']);

noteEvent($partly('3.75'), '{"refund":"3.75 EUR"}');
check('the same amount is not noted twice', World::$statusUpdates === []);

noteEvent($partly('6.25'), '{"refund":"3.75 EUR"}');
check('a larger amount refunded is noted again', (World::$statusUpdates[0][2] ?? '') === noteOfRefund('6.25 EUR')
    && notesKept() === ['paid' => '1', 'refund' => '6.25 EUR']);

foreach (['failHistoryWrites' => 'writes no history entry', 'loseHistoryComments' => 'writes an entry without the note\'s comment'] as $knob => $what) {
    shop($disputed, false);
    World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, 'paid', 12.5, '639010134724400000');
    World::$orders[ORDER_ID]->order_status = 'C';
    World::${$knob} = true;
    $answer = sandboxEvent();
    check("a note VirtueMart says it wrote, but $what: 500, rolled back, and not marked as written", $answer[0] === 500
        && World::$transactions === ['start', 'rollback'] && notesKept() === [] && (row()['paymenthood_payment_state'] ?? '') === 'paid'
        && (row()['paymenthood_revision'] ?? '') === '639010134724400000');

    World::${$knob} = false;
    $answer = sandboxEvent();
    check("so the event sent again writes it, read back by its comment, and marks it written only then", $answer[0] === 200
        && (World::$statusUpdates[0][2] ?? '') === noteOfDispute() && notesKept() === ['dispute' => 'open -', 'paid' => '1']
        && World::$transactions === ['start', 'commit']);
}

// ---------------------------------------------------------------------------------------------------------------------
section('A payment\'s state, set on its order');

/**
 * The order, in $status, after a signed event about its payment in $payment, which the order recorded in state
 * $recorded; failed and cancelled have codes of their own.
 */
function stateAfter(array $payment, string $status = 'P', string $recorded = 'pending'): string
{
    shop($payment, false);
    World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, $recorded);
    World::$methods[World::METHOD_ID] = World::method(['status_failed' => 'D', 'status_cancelled' => 'X']);
    World::$orders[ORDER_ID]->order_status = $status;
    $answer = sandboxEvent();

    return $answer[0] === 200 ? World::$orders[ORDER_ID]->order_status : 'answered ' . $answer[0];
}

/** The note the last event left in the order's history, its status unchanged and the buyer not told; '' for none. */
function note(): string
{
    $update = World::$statusUpdates[0] ?? null;

    return $update !== null && $update[3] === 0 ? $update[2] : '';
}

$full    = ['refundedAmount' => ['value' => '12.50', 'currency' => 'EUR'], 'readyForFulfillment' => false];
$partial = ['refundedAmount' => ['value' => '3.75', 'currency' => 'EUR'], 'readyForFulfillment' => false];
$review  = ['review' => ['status' => 'held', 'reasons' => ['risk']], 'readyForFulfillment' => false];

// [the payment, the order's status before and after it, the note it leaves ('' for none)]
foreach ([
    'captured and ready to fulfil: confirmed'                      => [payment('captured'), 'P', 'C', ''],
    'a capture short of what the order is owed: left, and logged'  => [payment('captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]), 'P', 'P', ''],
    'a capture in another currency: left'                          => [payment('captured', ['capturedAmount' => ['value' => '12.50', 'currency' => 'USD']]), 'P', 'P', ''],
    'ready, with no captured amount: left (its amount is never the capture)' => [payment('captured', ['capturedAmount' => null]), 'P', 'P', ''],
    'ready, with a captured amount that is no money object: left'  => [payment('captured', ['capturedAmount' => '12.50']), 'P', 'P', ''],
    'ready, with a captured amount of no currency: left'           => [payment('captured', ['capturedAmount' => ['value' => '12.50']]), 'P', 'P', ''],
    'refunded in full: refunded'                                   => [payment('captured', $full), 'C', 'R', ''],
    'a status this version does not know: nothing changes'         => [payment('disputed'), 'P', 'P', ''],
    'refunded in full after shipping: refunded'                    => [payment('captured', $full), 'S', 'R', ''],
    'a part refunded: a note, the status as it is'                 => [payment('captured', $partial), 'C', 'C', noteOfRefund('3.75 EUR')],
    'an open dispute: a note, the status as it is'                 => [payment('captured', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]), 'C', 'C', noteOfDispute()],
    'a lost dispute: the failed status'                            => [payment('captured', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]), 'C', 'D', ''],
    'a won dispute, ready again, of an order confirmed: as it is'  => [payment('captured', ['dispute' => ['status' => 'won', 'reason' => 'fraudulent']]), 'C', 'C', ''],
    'captured, held for review: a note, the status as it is'       => [payment('captured', $review), 'P', 'P', noteOfHold('review')],
    'captured, a refund on its way: a note, the status as it is'   => [payment('captured', ['pendingOperation' => 'refund', 'readyForFulfillment' => false]), 'C', 'C', noteOfHold('refund')],
    'captured, an outcome a person checks: a note, the status as it is' => [payment('captured', ['lastOperationResult' => 'unknown', 'readyForFulfillment' => false]), 'C', 'C', noteOfHold('unknown')],
    'failed: the failed status'                                    => [payment('failed', ['failureReason' => 'Declined']), 'P', 'D', ''],
    'expired: the failed status, as an unpaid payment that ended'  => [payment('expired'), 'P', 'D', ''],
    'canceled: the cancelled status'                               => [payment('canceled'), 'P', 'X', ''],
    'created: nothing changes'                                     => [payment('created'), 'P', 'P', ''],
    'pending: nothing changes'                                     => [payment('pending', ['pendingOperation' => 'authorize']), 'P', 'P', ''],
    'authorized: nothing changes'                                  => [payment('authorized'), 'P', 'P', ''],
    'authorized, held for review: a note, the status as it is'     => [payment('authorized', ['review' => ['status' => 'held', 'reasons' => ['risk']]]), 'P', 'P', noteOfHold('authorized')],
] as $what => [$payment, $before, $after, $noted]) {
    check($what, stateAfter($payment, $before) === $after && note() === $noted);
}

stateAfter(payment('captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]));
check('and the short capture is in the log', logged('the captured amount does not cover what the order is owed'));

stateAfter(payment('captured', ['capturedAmount' => null]));
check('and a capture of no amount', logged('the payment has no captured amount'));

check('a refund in another currency than the capture tells nothing of the whole: no status; the refund and the hold noted',
    stateAfter(payment('captured', ['refundedAmount' => ['value' => '12.50', 'currency' => 'USD'], 'readyForFulfillment' => false]), 'C') === 'C'
    && note() === noteOfRefund('12.50 USD') . ' ' . noteOfHold('other') && count(World::$statusUpdates) === 1);
check('nor a refund beside no captured amount', stateAfter(payment('captured', $full + ['capturedAmount' => null]), 'C') === 'C'
    && note() === noteOfRefund('12.50 EUR', 'not told') . ' ' . noteOfHold('other', 'not told') && count(World::$statusUpdates) === 1);

check('nor a refund and a capture both in another currency than the order\'s', stateAfter(payment('captured', [
    'capturedAmount' => ['value' => '12.50', 'currency' => 'USD'], 'refundedAmount' => ['value' => '12.50', 'currency' => 'USD'],
    'readyForFulfillment' => false]), 'C') === 'C' && note() === noteOfRefund('12.50 USD', '12.50 USD') . ' ' . noteOfHold('other', '12.50 USD')
    && count(World::$statusUpdates) === 1);

foreach ([
    'an exponent'                   => '1.25e1',
    'a JSON number'                 => 12.5,
    'three decimals'                => '12.500',
    'a space'                       => ' 12.50',
    'a sign'                        => '+12.50',
    'a comma'                       => '12,50',
] as $what => $value) {
    check("a captured amount with $what is no money: nothing confirmed", stateAfter(payment('captured', ['capturedAmount' => ['value' => $value,
        'currency' => 'EUR']])) === 'P' && (row()['paymenthood_payment_state'] ?? '') === 'pending');
}

check('nor is a refund of a value that is no decimal string weighed, or named', stateAfter(payment('captured', ['refundedAmount' => ['value' => 12.5,
    'currency' => 'EUR'], 'readyForFulfillment' => false]), 'C') === 'C' && note() === noteOfHold('other') && count(World::$statusUpdates) === 1);

stateAfter(payment('captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]));
check('a capture decide() turns down is kept as pending on the payment row, never as paid', (row()['paymenthood_payment_state'] ?? '') === 'pending');

stateAfter(payment('captured'), 'S');
check('one that covers the order is kept as paid, though the shipped order\'s status stays', (row()['paymenthood_payment_state'] ?? '') === 'paid');

stateAfter(payment('captured', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]), 'C');
check('the note of an open dispute names the payment and what it captured, and the buyer is not told', note() === noteOfDispute()
    && World::$statusUpdates[0][1] === 'C');

stateAfter(payment('captured', $partial), 'C');
check('the note of a part refunded names the amount, the payment and what it captured', note() === noteOfRefund('3.75 EUR'));

foreach (['S' => 'shipped', 'F' => 'completed', 'C' => 'confirmed', 'R' => 'refunded'] as $status => $what) {
    check("a capture never sets an order $what back to confirmed", stateAfter(payment('captured'), $status) === $status
        && World::$statusUpdates === []);
}

foreach (['C' => 'confirmed (paid)', 'R' => 'refunded', 'X' => 'cancelled already', 'S' => 'shipped'] as $status => $what) {
    foreach (['failed', 'canceled', 'expired'] as $ended) {
        check("$ended never ends an order $what", stateAfter(payment($ended), $status) === $status);
    }
}
check('and says why in the log', logged('is not waiting for payment'));

foreach (['R' => 'refunded', 'X' => 'cancelled', 'D' => 'failed'] as $status => $what) {
    check("a lost dispute leaves an order $what as it is, and is noted once", stateAfter(payment('captured', ['dispute' => ['status' => 'lost'],
        'readyForFulfillment' => false]), $status) === $status && note() === noteOfLostDispute());
}

// ---------------------------------------------------------------------------------------------------------------------
section('A store\'s first read of a payment that shows several steps at once');

const NEWER_REVISION = '639010134724430000';

/**
 * The first event of the order's payment, which the pay step bound to the order and left pending (nothing applied yet), read
 * as $payment; failed and cancelled have codes of their own.
 */
function firstRead(array $payment): array
{
    shop($payment);
    World::$methods[World::METHOD_ID] = World::method(['status_failed' => 'D', 'status_cancelled' => 'X']);

    return sandboxEvent();
}

/** The same payment read again, at a newer revision, with $fields in place of its own. */
function readAgain(array $payment, array $fields = []): array
{
    paymenthood(['revision' => NEWER_REVISION] + $fields + $payment);

    return sandboxEvent();
}

/** The comment of a status change by an event: the state decided, then what the payment tells ($told). */
function changeComment(string $state, string $told): string
{
    return "Status changed by PaymentHood Event. State: {$state}.{$told} Provider: Stripe. TxID: pi_3Q8xTx2eZvKYlo2C. PaymentID: " . PAYMENT_ID . '.';
}

$opened = ['dispute' => ['status' => 'open', 'reason' => 'fraudulent'], 'readyForFulfillment' => false];

// [the payment's fields, the order's status after it, the buyer told (1) or not (0), the comment or note, the state the payment
// row keeps, the notes it keeps]
foreach ([
    'captured and refunded in full: cancelled, never confirmed nor refunded, the amounts in its comment'
        => [$full, 'X', 1, changeComment('refunded', ' Captured: 12.50 EUR. Refunded: 12.50 EUR.'), 'refunded',
            ['paid' => '0', 'refund' => '12.50 EUR']],
    'captured, its dispute lost: cancelled, never confirmed nor failed, the capture and the reason in its comment'
        => [['dispute' => ['status' => 'lost', 'reason' => 'fraudulent'], 'readyForFulfillment' => false], 'X', 1,
            changeComment('dispute_lost', ' Captured: 12.50 EUR. Dispute: lost, reason: fraudulent.'), 'dispute_lost',
            ['dispute' => 'lost f4d089ec', 'paid' => '0']],
    'captured, a part refunded: pending, a note of the refund and the capture'
        => [$partial, 'P', 0, noteOfRefund('3.75 EUR'), 'partially_refunded', ['paid' => '0', 'refund' => '3.75 EUR']],
    'captured, a dispute open: pending, a note of the capture and the dispute\'s reason'
        => [$opened, 'P', 0, noteOfDispute('fraudulent'), 'dispute_open', ['dispute' => 'open f4d089ec', 'paid' => '0']],
    'captured, a part refunded and a dispute open: pending, a note of both'
        => [$partial + $opened, 'P', 0, noteOfDispute('fraudulent') . ' ' . noteOfRefund('3.75 EUR'), 'dispute_open',
            ['dispute' => 'open f4d089ec', 'paid' => '0', 'refund' => '3.75 EUR']],
    'captured, a dispute open and held for review: pending, a note of both'
        => [$opened + $review, 'P', 0, noteOfDispute('fraudulent') . ' ' . noteOfHold('review'), 'dispute_open',
            ['dispute' => 'open f4d089ec', 'hold' => 'review 12.50 EUR', 'paid' => '0']],
    'captured, held for review: pending, a note of the capture and the hold'
        => [$review, 'P', 0, noteOfHold('review'), 'held', ['hold' => 'review 12.50 EUR', 'paid' => '0']],
    'captured, a refund on its way: pending, a note of the capture and the refund to come'
        => [['pendingOperation' => 'refund', 'readyForFulfillment' => false], 'P', 0, noteOfHold('refund'), 'held',
            ['hold' => 'refund 12.50 EUR', 'paid' => '0']],
    'captured, an outcome a person checks: pending, a note of the capture and the outcome not known'
        => [['lastOperationResult' => 'unknown', 'readyForFulfillment' => false], 'P', 0, noteOfHold('unknown'), 'held',
            ['hold' => 'unknown 12.50 EUR', 'paid' => '0']],
] as $what => [$fields, $status, $told, $comment, $decided, $notes]) {
    $answer = firstRead(payment('captured', $fields));
    check("a first read, $what", $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === $status
        && World::$statusUpdates === [[ORDER_ID, $status, $comment, $told]] && (row()['paymenthood_payment_state'] ?? '') === $decided
        && notesKept() === $notes && World::$transactions === ['start', 'commit']);

    $answer = readAgain(payment('captured', $fields));
    check('... and read again, newer: nothing more changed or noted, its revision kept', $answer[0] === 200
        && World::$orders[ORDER_ID]->order_status === $status && World::$statusUpdates === [] && notesKept() === $notes
        && (row()['paymenthood_revision'] ?? '') === NEWER_REVISION);
}

firstRead(payment('authorized', ['review' => ['status' => 'held', 'reasons' => ['risk']]]));
check('a first read, authorized and held for review: pending, a note of what was authorized and the hold', note() === noteOfHold('authorized')
    && World::$orders[ORDER_ID]->order_status === 'P' && notesKept() === ['hold' => 'review -', 'paid' => '0']);
readAgain(payment('authorized', ['review' => ['status' => 'held', 'reasons' => ['risk']]]));
check('... and read again, newer: no second note', World::$statusUpdates === [] && World::$orders[ORDER_ID]->order_status === 'P');

// A hold is noted while it holds: a dispute beside it keeps its mark, so the dispute's end does not note it again.
firstRead(payment('captured', $review));
readAgain(payment('captured', $review), $opened + ['readyForFulfillment' => false]);
check('a dispute opened while the payment is held for review: the dispute noted alone, the hold\'s mark kept', note() === noteOfDispute('fraudulent')
    && notesKept() === ['dispute' => 'open f4d089ec', 'hold' => 'review 12.50 EUR', 'paid' => '0']);
paymenthood(payment('captured', $review + ['revision' => '639010134724440000', 'dispute' => ['status' => 'won', 'reason' => 'fraudulent']]));
sandboxEvent();
check('... and won, still held for review: no second note of the hold', World::$statusUpdates === [] && notesKept() === ['hold' => 'review 12.50 EUR', 'paid' => '0']);

firstRead(payment('captured', $review));
readAgain(payment('captured'));
check('a hold released: the order confirmed, the hold\'s mark gone and the paid mark set', World::$orders[ORDER_ID]->order_status === 'C'
    && notesKept() === ['paid' => '1'] && (row()['paymenthood_payment_state'] ?? '') === 'paid');
paymenthood(payment('captured', $review + ['revision' => '639010134724440000']));
sandboxEvent();
check('... so a later hold is noted again, the paid order as it is', note() === noteOfHold('review') && World::$orders[ORDER_ID]->order_status === 'C'
    && notesKept() === ['hold' => 'review 12.50 EUR', 'paid' => '1']);

// Whether the order took its payment as paid is the plugin's own mark, never the order's status alone, which the merchant
// may change by hand, nor the state the row decided last.
firstRead(payment('captured'));
readAgain(payment('captured', $partial));
World::$orders[ORDER_ID]->order_status = 'P';
paymenthood(payment('captured', $full + ['revision' => '639010134724440000']));
sandboxEvent();
check('a paid order, a part of it refunded since (the state last decided), which the merchant set back to pending, then refunded'
    . ' in full: refunded, by the paid mark, never cancelled as unpaid', World::$orders[ORDER_ID]->order_status === 'R'
    && (World::$statusUpdates[0][3] ?? 0) === 1);

firstRead(payment('captured'));
World::$orders[ORDER_ID]->order_status = 'P';
readAgain(payment('captured'));
check('a paid order the merchant set back to pending: the same capture read again, newer, never confirms it again (its success,'
    . ' its mail and stock, runs once), and its revision is kept', World::$orders[ORDER_ID]->order_status === 'P'
    && World::$statusUpdates === [] && (row()['paymenthood_revision'] ?? '') === NEWER_REVISION && logged('is never confirmed again'));

firstRead(payment('captured', $review));
readAgain(payment('captured'));
check('a hold released: the first confirmation, as ever', World::$orders[ORDER_ID]->order_status === 'C' && notesKept() === ['paid' => '1']);

firstRead(payment('captured'));
World::$orders[ORDER_ID]->order_status = 'X';
readAgain(payment('captured', $full));
check('a paid order the merchant cancelled, then refunded in full: refunded, the buyer told, the comment naming the refund',
    World::$statusUpdates === [[ORDER_ID, 'R', changeComment('refunded', ' Captured: 12.50 EUR. Refunded: 12.50 EUR.'), 1]]
    && notesKept() === ['paid' => '1', 'refund' => '12.50 EUR']);

firstRead(payment('captured'));
World::$orders[ORDER_ID]->order_status = 'X';
readAgain(payment('captured', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
check('a paid order the merchant cancelled, then its dispute lost: cancelled as it is, the lost dispute noted',
    World::$orders[ORDER_ID]->order_status === 'X' && note() === noteOfLostDispute());

firstRead(payment('created'));
World::$orders[ORDER_ID]->order_status = 'X';
readAgain(payment('captured', $full));
check('an order never paid, which the merchant cancelled, then refunded in full: cancelled as it is, the refund noted',
    World::$orders[ORDER_ID]->order_status === 'X' && note() === noteOfRefund('12.50 EUR') && notesKept() === ['paid' => '0', 'refund' => '12.50 EUR']);
paymenthood(payment('captured', $full + ['revision' => '639010134724440000']));
sandboxEvent();
check('... and read again: no second line', World::$statusUpdates === []);

firstRead(payment('created'));
World::$orders[ORDER_ID]->order_status = 'X';
readAgain(payment('captured'));
check('a covering capture of an order the merchant cancelled: cancelled as it is, and never marked paid, as the plugin confirmed'
    . ' nothing', World::$orders[ORDER_ID]->order_status === 'X' && World::$statusUpdates === [] && notesKept() === ['paid' => '0']);
paymenthood(payment('captured', $full + ['revision' => '639010134724440000']));
sandboxEvent();
check('... so a refund in full then leaves it cancelled, the refund noted, never refunded as a paid order',
    World::$orders[ORDER_ID]->order_status === 'X' && note() === noteOfRefund('12.50 EUR'));

// The pay step binds the payment marked not paid, so a row of 2.2.1 is never read as one from before it.
shop();
confirm();
check('the pay step binds the payment marked not paid', notesKept() === ['paid' => '0'] && World::$orders[ORDER_ID]->order_status === 'P');
World::$orders[ORDER_ID]->order_status = 'S';
paymenthood(payment('captured', $full));
sandboxEvent();
check('... so an order the merchant moved on by hand (shipped) before any event, then refunded in full, is never refunded as a'
    . ' paid order: its status as it is, the refund noted, the buyer not told', World::$orders[ORDER_ID]->order_status === 'S'
    && note() === noteOfRefund('12.50 EUR'));

shop(payment('captured', $full), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP, 'paid', 12.5, '639010134724400000');
World::$methods[World::METHOD_ID] = World::method(['status_failed' => 'D', 'status_cancelled' => 'X']);
sandboxEvent();
check('a row from before 2.2.1, decided paid, with no mark, its order set back to pending: refunded as paid, and marked',
    World::$orders[ORDER_ID]->order_status === 'R' && notesKept() === ['paid' => '1', 'refund' => '12.50 EUR']);

// What a note tells is its key: what was captured beside a hold, the reason beside a dispute.
firstRead(payment('authorized', ['review' => ['status' => 'held', 'reasons' => ['risk']]]));
readAgain(payment('captured', $review));
check('an authorized payment held for review, captured while the review holds: noted again, with what was captured',
    note() === noteOfHold('review') && notesKept() === ['hold' => 'review 12.50 EUR', 'paid' => '0']);

firstRead(payment('captured', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]));
readAgain(payment('captured', $opened));
check('an open dispute that gains its reason: noted again, with the reason', note() === noteOfDispute('fraudulent')
    && notesKept() === ['dispute' => 'open f4d089ec', 'paid' => '0']);

section('Amounts in their currency\'s own decimals (ISO 4217): JPY none, EUR and USD two, KWD three');

check('the decimals are ISO 4217\'s, as PaymentHood keeps them: JPY and its like none, KWD three, CLF four, any other two',
    CurrencyDecimals::of('JPY') === 0 && CurrencyDecimals::of(' jpy ') === 0 && CurrencyDecimals::of('KRW') === 0
    && CurrencyDecimals::of('XOF') === 0 && CurrencyDecimals::of('KWD') === 3 && CurrencyDecimals::of('TND') === 3
    && CurrencyDecimals::of('CLF') === 4 && CurrencyDecimals::of('UYW') === 4 && CurrencyDecimals::of('EUR') === 2
    && CurrencyDecimals::of('USD') === 2 && CurrencyDecimals::of('XYZ') === 2);
check('an amount is written in them: "1234" of JPY, "12.50" of USD, "1.500" of KWD, a float\'s noise away',
    CurrencyDecimals::format(1234.0, 'JPY') === '1234' && CurrencyDecimals::format('1234.00000', 'JPY') === '1234'
    && CurrencyDecimals::format(1233.9999999999998, 'JPY') === '1234' && CurrencyDecimals::format(12.5, 'USD') === '12.50'
    && CurrencyDecimals::format(12, 'USD') === '12.00' && CurrencyDecimals::format(0.1 + 0.2, 'EUR') === '0.30'
    && CurrencyDecimals::format(1.5, 'KWD') === '1.500');
check('a fraction the currency cannot hold is rounded once, half up, as VirtueMart shows it: 1358.5 yen "1359", 12.345 dollars "12.35"',
    CurrencyDecimals::format(1358.5, 'JPY') === '1359' && CurrencyDecimals::format(1358.49999, 'JPY') === '1358'
    && CurrencyDecimals::format(12.345, 'USD') === '12.35' && CurrencyDecimals::format(999.995, 'USD') === '1000.00');
check('once, never first to other decimals (1.4999999994 yen is "1"), and a large amount with no float\'s noise',
    CurrencyDecimals::format(1.4999999994, 'JPY') === '1' && CurrencyDecimals::format(100000000.01, 'USD') === '100000000.01');
check('a value PaymentHood wrote is read in its currency\'s minor units, with no more decimals than it has',
    CurrencyDecimals::minorUnits('1234', 'JPY') === '1234' && CurrencyDecimals::minorUnits('12.50', 'USD') === '1250'
    && CurrencyDecimals::minorUnits('12.5', 'USD') === '1250' && CurrencyDecimals::minorUnits('1.500', 'KWD') === '1500'
    && CurrencyDecimals::minorUnits('0', 'JPY') === '0' && CurrencyDecimals::minorUnits('1234.00', 'JPY') === null
    && CurrencyDecimals::minorUnits('12.500', 'USD') === null && CurrencyDecimals::minorUnits('1e3', 'JPY') === null);
check('and written back from them', CurrencyDecimals::fromMinorUnits('500', 'JPY') === '500'
    && CurrencyDecimals::fromMinorUnits('250', 'EUR') === '2.50' && CurrencyDecimals::fromMinorUnits('5', 'EUR') === '0.05'
    && CurrencyDecimals::fromMinorUnits('1500', 'KWD') === '1.500');

/** The amount the pay step sent for the order, of a shop in $currency whose order's total is $total; PaymentHood answers $create. */
function sentFor(string $currency, float $total, ?array $create = null): ?array
{
    shopFunctions::$code = $currency;
    shop();
    World::$orders[ORDER_ID]->order_total = $total;
    paymenthood(null, $create);
    confirm();
    $creates = calls('POST', '/v1/apps/' . World::SANDBOX_APP . '/payments');

    return json_decode((string) ($creates[0]['body'] ?? ''), true)['amount'] ?? null;
}

$yen = static function (string $status = 'captured', array $fields = []): array {
    return payment($status, $fields + ['amount' => ['value' => '1234', 'currency' => 'JPY'],
        'capturedAmount' => $status === 'captured' ? ['value' => '1234', 'currency' => 'JPY'] : null]);
};

check('a yen shop\'s order of 1234.00 is paid as "1234" JPY, and its row keeps that', sentFor('JPY', 1234.0, [201, json($yen('created'))])
    === ['value' => '1234', 'currency' => 'JPY'] && World::$redirect === CHECKOUT_URL
    && (row()['payment_order_total'] ?? null) === '1234' && (row()['payment_currency'] ?? '') === 'JPY');
check('a dollar shop\'s order of 12.5 as "12.50" USD', sentFor('USD', 12.5, [201, json(payment('created',
    ['amount' => ['value' => '12.50', 'currency' => 'USD']]))]) === ['value' => '12.50', 'currency' => 'USD']
    && World::$redirect === CHECKOUT_URL);
check('a dinar shop\'s order of 1.234 as "1.234" KWD, its third decimal kept', sentFor('KWD', 1.234, [201, json(payment('created',
    ['amount' => ['value' => '1.234', 'currency' => 'KWD']]))]) === ['value' => '1.234', 'currency' => 'KWD']
    && World::$redirect === CHECKOUT_URL);

check('a yen total with a fraction (of a tax, 1358.5) is paid as VirtueMart shows it, rounded half up to "1359", and the buyer'
    . ' goes to pay it', sentFor('JPY', 1358.5, [201, json($yen('created', ['amount' => ['value' => '1359', 'currency' => 'JPY']]))])
    === ['value' => '1359', 'currency' => 'JPY'] && World::$redirect === CHECKOUT_URL);
check('a yen total that rounds to no yen (0.4) is no payment: nothing is sent', sentFor('JPY', 0.4) === null);

shopFunctions::$code = 'EUR';
shop();
shopFunctions::$codes             = [72 => 'JPY'];
vmPSPlugin::$rates                = [72 => 160.37];
FakeVendorModel::$accepted        = '47,72';
World::$methods[World::METHOD_ID] = World::method(['payment_currency' => 72]);
World::$orders[ORDER_ID]->payment_currency_id = 72;
paymenthood(null, [201, json(payment('created', ['amount' => ['value' => '2005', 'currency' => 'JPY']]))]);
confirm();
$creates = calls('POST', '/v1/apps/' . World::SANDBOX_APP . '/payments');
check('a euro shop\'s order paid in yen: VirtueMart\'s conversion (2004.63) rounded to whole yen, "2005" JPY, as the buyer is shown it',
    (json_decode((string) ($creates[0]['body'] ?? ''), true)['amount'] ?? null) === ['value' => '2005', 'currency' => 'JPY']
    && World::$redirect === CHECKOUT_URL);

shopFunctions::$code = 'JPY';
shop($yen(), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP);
World::$orders[ORDER_ID]->order_total = 1234.0;
$answer = sandboxEvent();
check('a yen payment captured as "1234" confirms the order of 1234.00, and is kept as paid', $answer[0] === 200
    && World::$orders[ORDER_ID]->order_status === 'C' && (row()['paymenthood_payment_state'] ?? '') === 'paid');

shop($yen(), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP);
World::$orders[ORDER_ID]->order_total = 1234.0;
$page = returnPage(buyerQuery());
check('so does the buyer\'s return, whose card shows the total in whole yen', World::$orders[ORDER_ID]->order_status === 'C'
    && strpos($page['html'], '<p class="phrc-amt">1,234</p><p class="phrc-cur">JPY</p>') !== false);

shop($yen('captured', ['capturedAmount' => ['value' => '1233', 'currency' => 'JPY']]), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP);
World::$orders[ORDER_ID]->order_total = 1234.0;
sandboxEvent();
check('one yen short confirms nothing, and the log says what the order is owed in yen', World::$orders[ORDER_ID]->order_status === 'P'
    && logged('does not cover what the order is owed now, 1234 JPY'));

shop($yen('captured', ['capturedAmount' => ['value' => '1234.00', 'currency' => 'JPY']]), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::SANDBOX_APP);
World::$orders[ORDER_ID]->order_total = 1234.0;
sandboxEvent();
check('a yen amount written with decimals ("1234.00") is not the merchant API\'s money of JPY: nothing confirmed',
    World::$orders[ORDER_ID]->order_status === 'P' && logged('the payment has no captured amount'));

check('a yen refund of a part is noted in whole yen, beside the capture in whole yen', stateAfter($yen('captured', ['refundedAmount' => ['value' => '500', 'currency' => 'JPY'],
    'readyForFulfillment' => false]), 'C') === 'C' && note() === noteOfRefund('500 JPY', '1234 JPY'));
check('and one of the whole capture, "1234", refunds the order', stateAfter($yen('captured', ['refundedAmount' => ['value' => '1234',
    'currency' => 'JPY'], 'readyForFulfillment' => false]), 'C') === 'R');

shopFunctions::$code = 'EUR';

// ---------------------------------------------------------------------------------------------------------------------
section('The order in the administrator');

/** The plugin's card on the order's page in the administrator. */
function orderCard(): string
{
    World::request(['option' => 'com_virtuemart', 'view' => 'orders', 'task' => 'edit']);

    return (string) plugin()->plgVmOnShowOrderBEPayment(ORDER_ID, World::METHOD_ID);
}

shop(payment('captured'));
$card = orderCard();
check('the card names the payment the pay step recorded, and its button opens it on the console, at its app', strpos($card, PAYMENT_ID) !== false
    && strpos($card, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/payments/' . PAYMENT_ID . '"') !== false
    && World::$httpCalls === []);

shop(payment('captured'), false);
World::recordPayment(ORDER_ID, PAYMENT_ID, World::LIVE_APP);
$card = orderCard();
check('a payment of the live app opens at the live app, in sandbox mode too', strpos($card,
    'href="https://console.paymenthood.com/apps/' . World::LIVE_APP . '/payments/' . PAYMENT_ID . '"') !== false);

shop(payment('captured'), false);
$card    = orderCard();
$lookups = calls('GET', '/v1/apps/' . World::SANDBOX_APP . '/payments');
check('an order with no payment recorded: its payment is read by its reference, at the active app', count($lookups) === 1
    && strpos($lookups[0]['url'], '?referenceId=' . ORDER_ID . '&pageSize=1') !== false
    && strpos($card, 'href="https://console.paymenthood.com/apps/' . World::SANDBOX_APP . '/payments/' . PAYMENT_ID . '"') !== false);

shop(payment('captured'));
World::$row->custom_data = json_encode(World::connection(false));
check('a shop connected before 2.2.0, with no shop\'s key, shows no card, and asks nothing', orderCard() === '' && World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('The checkout list');

/** The cart's list of payment methods: whether this plugin's is in it. */
function offered(): bool
{
    World::request(['option' => 'com_virtuemart', 'view' => 'cart']);
    $html  = [];
    $shown = plugin()->plgVmDisplayListFEPayment(VirtueMartCart::getCart(), 0, $html);

    return $shown === true && count($html) === 1 && strpos($html[0], 'ph-pay-method') !== false;
}

shop();
$offered  = offered();
$gateways = calls('GET', '/v1/apps/' . World::SANDBOX_APP . '/gateways');
check('a connected shop with a gateway for the payment currency offers the method: its app\'s gateways read once, with its key',
    $offered && count($gateways) === 1 && count(World::$httpCalls) === 1
    && $gateways[0]['url'] === MERCHANT . '/v1/apps/' . World::SANDBOX_APP . '/gateways?currency=EUR'
    && ($gateways[0]['headers']['Authorization'] ?? '') === 'Bearer ' . World::SANDBOX_KEY);
check('its icons come from the same list: nothing is asked of the console API', array_filter(World::$httpCalls, static function (array $call): bool {
    return strpos($call['url'], MERCHANT . '/') !== 0;
}) === []);

shop();
paymenthood(null, null, null, null, [200, '[]']);
check('with no gateway for the currency it does not', !offered() && logged('no gateway of the app takes EUR'));

shop();
paymenthood(null, null, null, null, [503, '']);
check('nor where the gateways cannot be read', !offered() && logged('the gateways of the app could not be read'));

shop();
paymenthood(null, null, null, null, [200, json(gateway())]);
check('nor where they are answered as one object, no list', !offered() && logged('the gateways of the app could not be read'));

shop();
paymenthood(null, null, null, null, [400, problem(400, 'appInactive', 'The app takes no payments: its project is unpaid or closed.')]);
check('nor where the app takes no payments (its project unpaid or closed), its gateways refused as appInactive: the log says it is inactive, as a payment\'s start does',
    !offered() && logged('Checkout: the method is not offered - the sandbox app is inactive (its project is unpaid or closed)')
    && !logged('could not be read') && levelOf('the sandbox app is inactive') === \Joomla\CMS\Log\Log::WARNING);

shop();
shopFunctions::$codes             = [72 => 'JPY'];
FakeVendorModel::$accepted        = '47,72';
World::$methods[World::OTHER_METHOD] = World::method(['virtuemart_paymentmethod_id' => World::OTHER_METHOD, 'payment_currency' => 72]);
paymenthood(null, null, null, null, [400, problem(400, 'appInactive')]);
World::request(['option' => 'com_virtuemart', 'view' => 'cart']);
$html = [];
plugin()->plgVmDisplayListFEPayment(VirtueMartCart::getCart(), 0, $html);
check('an app found inactive is so for the rest of the request: a method of another currency asks nothing more, nor is offered',
    $html === [] && count(calls('GET', '/gateways')) === 1);

shop();
World::$row->custom_data = '';
check('a shop with no connection does not offer it, and asks nothing', !offered() && World::$httpCalls === []);

shop();
$connection                   = World::connection();
$connection['sandbox_events'] = '';
World::$row->custom_data      = json_encode($connection);
check('nor one whose active app\'s shop the connect could not subscribe to its events, until a connect does',
    !offered() && World::$httpCalls === [] && logged('the sandbox app\'s shop is not subscribed to its events: connect again'));

World::$row->params = '{"sandbox":"0"}';
check('while the other app, whose shop it subscribed, is offered in its own mode', offered());

shop();
World::$tableColumns = array_diff_key(World::TABLE_COLUMNS, ['paymenthood_revision' => 1]);
check('nor while the plugin\'s table lacks a column a payment is bound with, and the log names it', !offered() && World::$httpCalls === []
    && logged('lacks the columns paymenthood_revision'));

/** The method's line in the cart's list where the app's gateways that take the order's currency are $gateways. */
function listedWith(array $gateways): string
{
    shop();
    paymenthood(null, null, null, null, [200, json($gateways)]);

    World::request(['option' => 'com_virtuemart', 'view' => 'cart']);
    $html = [];
    plugin()->plgVmDisplayListFEPayment(VirtueMartCart::getCart(), 0, $html);

    return $html[0] ?? '';
}

const CARD_TILE = '<span class="ph-pm-cc" title="Credit/Debit Card">';

$html = listedWith([gateway('stripe', 'Stripe', ['card'])]);
check('a gateway that takes the checkout page\'s card form: the card, and no provider\'s logo', strpos($html, CARD_TILE) !== false
    && strpos($html, 'class="ph-pm-ico"') === false && strpos($html, 'ph-pm-name') === false);

$html = listedWith([gateway('payPal', 'PayPal', ['providerPage'])]);
check('one that takes its provider\'s own page: that provider\'s logo for a light ground, by its name, and no card',
    strpos($html, '<img src="https://checkout.paymenthood.com/api/provider-logos/paypal.webp" alt="PayPal" title="PayPal" class="ph-pm-ico"') !== false
    && strpos($html, CARD_TILE) === false);

$html = listedWith([gateway('stripe', 'Stripe', ['card', 'providerPage']), gateway('payPal', 'PayPal', ['providerPage'])]);
check('the card once, then each provider\'s page, in the gateways\' order', strpos($html, CARD_TILE) !== false
    && substr_count($html, CARD_TILE) === 1 && strpos($html, 'alt="Stripe"') !== false
    && strpos($html, 'alt="Stripe"') < strpos($html, 'alt="PayPal"') && strpos($html, CARD_TILE) < strpos($html, 'alt="Stripe"'));

$html = listedWith([gateway('test', 'Test', ['providerPage'], ['provider' => ['type' => 'test', 'name' => 'Test', 'logo' => null, 'darkLogo' => null]]),
    gateway('stripe', 'Stripe', ['providerPage']), gateway('stripe', 'Stripe', ['providerPage'], ['currency' => 'EUR', 'name' => 'Stripe 2'])]);
check('a provider with no logo is named (the sandbox\'s Test provider), and a provider of two gateways is drawn once',
    strpos($html, '<span class="ph-pm-cc ph-pm-name" title="Test">Test</span>') !== false && substr_count($html, 'alt="Stripe"') === 1);

$html = listedWith([gateway('adyen', 'Adyen', ['providerPage'], ['provider' => ['type' => 'adyen', 'name' => 'Adyen', 'logo' => null,
    'darkLogo' => 'https://checkout.paymenthood.com/api/provider-logos/adyen-dark.webp']])]);
check('a provider with a logo for a dark ground alone: that one', strpos($html, 'src="https://checkout.paymenthood.com/api/provider-logos/adyen-dark.webp"') !== false);

$html = listedWith([gateway('adyen', 'Adyen', ['providerPage'], ['provider' => ['type' => 'adyen', 'name' => 'Ad"yen<', 'logo' => 'javascript:alert(1)',
    'darkLogo' => 'http://cdn.example/adyen.png']])]);
check('a logo of no https:// or data:image/ address is never drawn: the provider is named, its name escaped', strpos($html, 'javascript:') === false
    && strpos($html, 'http://cdn.example') === false && strpos($html, '<span class="ph-pm-cc ph-pm-name" title="Ad&quot;yen&lt;">Ad&quot;yen&lt;</span>') !== false);

const BANK_TILE = '<span class="ph-pm-cc ph-pm-bank" title="Bank account" aria-label="Bank account">';

$html = listedWith([gateway('jpMorganElectronicCheck', 'J.P. Morgan ACH', ['bankAccount']), gateway('stripe', 'Stripe', [])]);
check('a gateway that takes a bank account typed on the page, beside one the page offers not at all: one "Bank account" row, as the card\'s, no provider\'s tile',
    strpos($html, 'ph-pay-method') !== false && substr_count($html, BANK_TILE) === 1 && strpos($html, CARD_TILE) === false
    && strpos($html, 'class="ph-pm-ico"') === false && strpos($html, 'ph-pm-name') === false);

$html = listedWith([gateway('stripe', 'Stripe', ['card', 'providerPage']), gateway('jpMorganElectronicCheck', 'J.P. Morgan ACH', ['bankAccount']),
    gateway('jpMorganElectronicCheck', 'J.P. Morgan ACH', ['bankAccount'], ['currency' => 'EUR', 'name' => 'ACH 2'])]);
check('the card, then the bank account once, then each provider\'s page', substr_count($html, CARD_TILE) === 1 && substr_count($html, BANK_TILE) === 1
    && strpos($html, CARD_TILE) < strpos($html, BANK_TILE) && strpos($html, BANK_TILE) < strpos($html, 'alt="Stripe"')
    && strpos($html, 'J.P. Morgan') === false);

// Only a gateway the checkout page offers, one with a way to pay through it there, takes the order: with none, the buyer
// would land on a page with no way to pay.
$noWay = 'no gateway of the app that takes EUR is offered on PaymentHood\'s checkout page (none has a way to pay there)';

foreach ([
    'one gateway, which the checkout page offers not at all (no way to pay)' => [[gateway('stripe', 'Stripe', [])], $noWay],
    'two such gateways'                            => [[gateway('stripe', 'Stripe', []), gateway('payPal', 'PayPal', [])], $noWay],
    'ways to pay that are no list'                 => [[gateway('stripe', 'Stripe', [], ['waysToPay' => 'card'])], $noWay],
    'ways to pay that are no words'                => [[gateway('stripe', 'Stripe', [], ['waysToPay' => [null, '', 7, ['card']]])], $noWay],
    'no gateway at all, but an entry that is none' => [['not a gateway'], 'no gateway of the app takes EUR'],
] as $what => [$gateways, $why]) {
    $html = listedWith($gateways);
    check("$what: the method is not offered, and the log says why", $html === '' && count(calls('GET', '/gateways')) === 1
        && logged('Checkout: the method is not offered - ' . $why));
}

$html = listedWith([gateway('stripe', 'Stripe', []), gateway('payPal', 'PayPal', ['providerPage'])]);
check('one gateway the checkout page offers beside one it does not: offered, with that one\'s logo alone', strpos($html, 'ph-pay-method') !== false
    && strpos($html, 'alt="PayPal"') !== false && strpos($html, 'alt="Stripe"') === false && !logged('none has a way to pay there'));

$html = listedWith([gateway('newProvider', 'New Provider', ['aWayOfLater'])]);
check('a way to pay of a kind this version does not draw (one PaymentHood adds later) is one all the same: offered, no tile',
    strpos($html, 'ph-pay-method') !== false && strpos($html, 'ph-pm-icons') === false);

shop();
paymenthood(null, null, null, null, [200, json([gateway('stripe', 'Stripe', [])])]);
World::request(['option' => 'com_virtuemart', 'view' => 'cart']);
$plugin = plugin();
$html   = [];
$plugin->plgVmDisplayListFEPayment(VirtueMartCart::getCart(), 0, $html);
$plugin->plgVmDisplayListFEPayment(VirtueMartCart::getCart(), 0, $html);
check('the cart listed twice in a request: the gateways read once, why the method is not offered logged once, and not offered',
    $html === [] && count(calls('GET', '/gateways')) === 1 && substr_count(implode("\n", World::$logs), 'none has a way to pay there') === 1);

// ---------------------------------------------------------------------------------------------------------------------
section('Tokens of before 2.2.0 anywhere count as no connection');

/** A shop connected by 2.1.0: its tokens are of the API the plugin used then, which no call is made with. */
function oldShop(?array $payment = null): void
{
    shop($payment);
    World::$row->custom_data = json_encode(World::connection(false));
}

oldShop();
check('the checkout does not offer the method, and nothing is asked', !offered() && World::$httpCalls === []);

oldShop();
$started = confirm();
check('the pay step starts nothing, makes no call, and says the plugin is not configured', $started === false && nothingDone()
    && messages() === 'info:' . World::text('VMPAYMENT_PAYMENTHOOD_NOT_CONFIGURED'));

oldShop(payment('captured'));
$page = returnPage(buyerQuery());
check('the return page makes no call: the card is pending, the order as it was', $page['taken'] === true && World::$httpCalls === []
    && strpos($page['html'], 'Payment Pending') !== false && World::$orders[ORDER_ID]->order_status === 'P');

oldShop(payment('captured'));
$answer = sandboxEvent();
check('an event is refused, and no call is made with a token', refusedUntouched($answer, 'event.auth') && World::$httpCalls === []
    && logged('connected by an earlier version'));

shop(payment('captured'));
World::$row->params = json_encode(['sandbox' => '1', 'project_id' => World::PROJECT_ID, 'live_token' => 'old.params.token']);
check('an old token left among the params of a version up to 2.0.13, beside a connection: no method offered', !offered()
    && World::$httpCalls === []);
$answer = sandboxEvent();
check('and no event taken', refusedUntouched($answer, 'event.auth'));

shop(payment('captured'));
$connection                           = World::connection();
$connection['sandbox_webhook_secret'] = '';
World::$row->custom_data              = json_encode($connection);
check('a connection without both events\' tokens is none to take payments with', !offered() && World::$httpCalls === []);

// ---------------------------------------------------------------------------------------------------------------------
section('An install or an update adds the plugin table\'s new columns');

require __DIR__ . '/../script.php';

/** The plugin table's columns before 2.2.0. */
const OLD_COLUMNS = ['id' => 'int unsigned', 'virtuemart_order_id' => 'int unsigned', 'paymenthood_payment_id' => 'varchar(64)',
    'paymenthood_transaction_id' => 'varchar(128)', 'paymenthood_payment_state' => 'varchar(32)', 'paymenthood_fullresponse' => 'text'];

$fields = plugin()->getTableSQLFields();
$added  = ['paymenthood_app_id', 'paymenthood_revision', 'paymenthood_notes', 'paymenthood_cart_emptied'];

check('the update adds the columns the checkout waits for, each as the plugin defines it',
    PlgVmpaymentPaymenthoodInstallerScript::COLUMNS === \PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentTable::ADDED_COLUMNS
    && array_keys(PlgVmpaymentPaymenthoodInstallerScript::COLUMNS) === $added
    && array_intersect_key($fields, PlgVmpaymentPaymenthoodInstallerScript::COLUMNS) == PlgVmpaymentPaymenthoodInstallerScript::COLUMNS
    && array_diff(array_keys($fields), array_keys(OLD_COLUMNS), $added, ['order_number', 'virtuemart_paymentmethod_id', 'payment_name',
        'payment_order_total', 'payment_currency', 'email_currency', 'cost_per_transaction', 'cost_min_transaction', 'cost_percent_total',
        'tax_id']) === []);

shop();
World::$tableColumns = OLD_COLUMNS;
$done = (new PlgVmpaymentPaymenthoodInstallerScript())->postflight('update', null);
check('a table from before 2.2.0 gets them, and nothing else', $done === true && World::$alters === array_map(static function (string $column) use ($fields): string {
    return 'ALTER TABLE `#__virtuemart_payment_plg_paymenthood` ADD `' . $column . '` ' . $fields[$column];
}, $added) && World::$messages === []);

$altered = World::$alters;
(new PlgVmpaymentPaymenthoodInstallerScript())->postflight('update', null);
check('a table that has them is left as it is', World::$alters === $altered);

shop();
World::$tableColumns = null;
(new PlgVmpaymentPaymenthoodInstallerScript())->postflight('install', null);
check('no table yet: nothing to do (VirtueMart makes it whole with the first payment method)', World::$alters === [] && World::$messages === []);

shop();
World::$tableColumns = OLD_COLUMNS;
(new PlgVmpaymentPaymenthoodInstallerScript())->postflight('install', null);
check('an install over the table an earlier version left adds them too', count(World::$alters) === 4);

shop();
World::$tableColumns = OLD_COLUMNS;
(new PlgVmpaymentPaymenthoodInstallerScript())->postflight('uninstall', null);
check('an uninstall changes nothing', World::$alters === []);

shop();
World::$tableColumns  = OLD_COLUMNS;
World::$failRowWrites = true;
$done = (new PlgVmpaymentPaymenthoodInstallerScript())->postflight('update', null);
check('a table that refuses them: the update goes on, and the admin is told, in the language file\'s words, that the checkout waits for them',
    $done === true && World::$alters === [] && messages() === 'warning:' . sprintf(World::text('PLG_VMPAYMENT_PAYMENTHOOD_TABLE_NOT_UPDATED'), 'RuntimeException')
    && strpos(messages(), 'save it, which adds them') !== false && strpos(messages(), 'denied') === false);
World::$failRowWrites = false;
check('and the checkout does not offer the method until they are there', !offered() && logged('lacks the columns paymenthood_app_id'));

// ---------------------------------------------------------------------------------------------------------------------
section('A notify that is not this plugin\'s is left alone');

// VirtueMart's PayPal posts its IPN to task=notify with no pm at all.
$ipn = 'mc_gross=12.50&invoice=' . ORDER_NUMBER . '&payment_status=Completed&txn_id=8AB12345CD678901E';

foreach ([
    'without the events mark (an IPN of VirtueMart\'s PayPal)'                    => [[], $ipn, []],
    'without the mark, even with this shop\'s token and an event PaymentHood signed' => [['on' => ORDER_NUMBER], event(),
        ['Authorization' => 'Bearer ' . World::SANDBOX_WEBHOOK_TOKEN] + signed(event(), World::SANDBOX_SIGNING_SECRET)],
    'with this plugin\'s pm alone (the address of a version before 2.2.0)'        => [['pm' => (string) World::METHOD_ID, 'on' => ORDER_NUMBER], event(),
        ['Authorization' => 'Bearer ' . World::SANDBOX_WEBHOOK_TOKEN] + signed(event(), World::SANDBOX_SIGNING_SECRET)],
    'with another plugin\'s pm'                                                   => [['pm' => (string) World::OTHER_METHOD, 'on' => ORDER_NUMBER], $ipn, []],
    'with the mark set to something else'                                        => [[ConnectService::EVENTS_PARAM => '2'], $ipn, []],
    'with the mark in parts'                                                     => [[ConnectService::EVENTS_PARAM => ['1']], $ipn, []],
] as $what => [$query, $body, $headers]) {
    shop(payment('captured'));
    [$status, $printed, $returned] = notify($query, $body, $headers);

    check("a notify $what: no output, no status code, no log line", $returned === null && $printed === ''
        && $status === UNTOUCHED_STATUS && World::$logs === []);
    check("a notify $what: no order read or changed", World::$orderReads === [] && nothingDone()
        && World::$orders[ORDER_ID]->order_status === 'P');
}

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down');

shop(payment('captured', ['returnUrl' => 'https://shop.example/index.php?task=x&' . BuyerLinkProof::PARAM . '=' . $proof]));
sandboxEvent();
check('a payment that carried the buyer\'s proof is kept without it', (row()['paymenthood_payment_state'] ?? '') === 'paid'
    && strpos((string) (row()['paymenthood_fullresponse'] ?? ''), $proof) === false
    && strpos((string) (row()['paymenthood_fullresponse'] ?? ''), BuyerLinkProof::PARAM . '=[removed]') !== false);

foreach ([World::LIVE_SIGNING_SECRET, World::SANDBOX_SIGNING_SECRET, World::LIVE_WEBHOOK_TOKEN, World::SANDBOX_WEBHOOK_TOKEN, World::LIVE_KEY,
    World::SANDBOX_KEY, World::LIVE_OLD_TOKEN, World::SANDBOX_OLD_TOKEN, World::SITE_SECRET, ORDER_PASS, OTHER_PASS, CHECKOUT_URL, event(),
    $ipn] as $value) {
    secret($value);
    secret(substr($value, 0, 6) === 'whsec_' ? substr($value, 6) : $value);
}

$found = [];
foreach (World::$allLogs as $line) {
    foreach (array_keys($secrets) as $value) {
        if ($value !== '' && strpos($line, (string) $value) !== false) {
            $found[] = $value;
        }
    }
}

check(sprintf('no log line holds a proof, a secret, a token, a key, an order pass, a checkout link, a signature header or a body (%d lines, %d values)',
    count(World::$allLogs), count($secrets)) . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
    $found === [] && count(World::$allLogs) > 100 && count($secrets) > 15);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
