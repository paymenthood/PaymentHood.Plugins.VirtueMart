<?php
// Plain-PHP checks for the two guards of the plugin: the Standard Webhooks signature of every webhook, and the proof
// that a buyer's page (the return page, the cancel) is opened by the order's buyer. No Joomla, no VirtueMart:
//   php tests/webhook-order-check.php
// Exits 1 when an expectation fails.
//
// The verifier and the proof are checked as they are (src/Helper/WebhookSignature.php, src/Helper/BuyerLinkProof.php).
// The plugin's handlers run against the stand-ins in tests/support/fake-virtuemart.php: so these check the plugin's own
// decisions, and not what VirtueMart and Joomla do around them (the vmplg controller, the response, the session).

use PaymentHood\Plugin\Payment\Paymenthood\Helper\BuyerLinkProof;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\WebhookSignature;
use PaymenthoodChecks\World;

// A check for the command line, and nothing a web server should answer with. (The manifest does not install tests/.)
if (PHP_SAPI !== 'cli') {
    http_response_code(404);

    exit;
}

define('_JEXEC', 1);

require __DIR__ . '/support/fake-virtuemart.php';

// The plugin's classes, where Joomla's autoloader finds them (the manifest's namespace, under src/).
spl_autoload_register(static function (string $class): void {
    $prefix = 'PaymentHood\\Plugin\\Payment\\Paymenthood\\';

    if (strncmp($class, $prefix, strlen($prefix)) === 0) {
        require __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

require __DIR__ . '/../paymenthood.php';

// Nothing is printed before the end: the webhook sets its response code, which PHP refuses once output has started.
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
const HOSTED_PAGE  = 'https://checkout.paymenthood.com/pay/hosted-1';

/** Paymenthood's side: the hosted page answers $hostedCode (and $hostedError, but for a 200), a payment of any order is in $state. */
function paymenthoodAnswers(string $state, int $hostedCode = 200, string $hostedError = '{"TypeName":"PaymentAlreadyExistsException"}'): void
{
    World::$http = static function (string $method, string $url) use ($state, $hostedCode, $hostedError): array {
        if ($method === 'POST' && substr($url, -12) === '/hosted-page') {
            return [$hostedCode, $hostedCode === 200 ? json_encode(['redirectUrl' => HOSTED_PAGE]) : $hostedError];
        }

        if ($method === 'GET' && strpos($url, '/payments/referenceId:') !== false) {
            return [200, json_encode(['paymentId' => 'pay_0123456789', 'paymentState' => $state, 'redirectUrl' => HOSTED_PAGE, 'transactionId' => 'tx_1'])];
        }

        return [404, ''];
    };
}

/** A shop with two orders waiting for their payment, which Paymenthood shows in $state. */
function shop(string $state = 'captured'): void
{
    World::reset();
    World::addOrder(ORDER_ID, ORDER_NUMBER, ORDER_PASS);
    World::addOrder(OTHER_ID, OTHER_NUMBER, OTHER_PASS, 'P', 99.0);
    paymenthoodAnswers($state);
}

function proofOf(string $number, string $pass): string
{
    return secret((string) BuyerLinkProof::make($number, $pass, World::SITE_SECRET));
}

/** The address of a buyer's page, as the pay step makes it, with $extra in place of or beside its parts. */
function buyerQuery(string $task, array $extra = []): array
{
    return $extra + [
        'option'               => 'com_virtuemart',
        'view'                 => 'vmplg',
        'task'                 => $task,
        'on'                   => ORDER_NUMBER,
        'pm'                   => (string) World::METHOD_ID,
        'Itemid'               => '0',
        BuyerLinkProof::PARAM  => proofOf(ORDER_NUMBER, ORDER_PASS),
    ];
}

/** The buyer back from the hosted page: what the page shows. */
function returnPage(array $query, bool $titlePassed = true): array
{
    World::request($query);
    $html  = '';
    $title = 'Thank you for your order';
    $taken = $titlePassed ? plugin()->plgVmOnPaymentResponseReceived($html, $title) : plugin()->plgVmOnPaymentResponseReceived($html);

    return ['taken' => $taken, 'title' => $title, 'html' => $html];
}

function cancelPage(array $query)
{
    World::request($query);

    return plugin()->plgVmOnUserPaymentCancel();
}

/** Nothing of an order was synced, changed, stored or emptied, and Paymenthood was not asked. */
function nothingDone(): bool
{
    return World::$httpCalls === [] && World::$statusUpdates === [] && World::$pluginWrites === [] && World::$userCancels === []
        && !World::$cartEmptied && !World::$cartSaved && World::$redirect === null;
}

const NOT_VALID = 'This payment link is not valid. Please return to the shop.';

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: the addresses it gives Paymenthood');

shop('created');
World::request(['option' => 'com_virtuemart', 'view' => 'cart', 'task' => 'confirm']);
plugin()->plgVmConfirmedOrder(VirtueMartCart::getCart(), World::orderArray(ORDER_ID));
$posts   = array_values(array_filter(World::$httpCalls, static function (array $call): bool { return $call['method'] === 'POST'; }));
$request = json_decode((string) ($posts[0]['body'] ?? ''), true);
parse_str((string) parse_url((string) ($request['returnUrl'] ?? ''), PHP_URL_QUERY), $returnQuery);
parse_str((string) parse_url((string) ($request['cancelUrl'] ?? ''), PHP_URL_QUERY), $cancelQuery);
parse_str((string) parse_url((string) ($request['webhookUrl'] ?? ''), PHP_URL_QUERY), $webhookQuery);
$proof = proofOf(ORDER_NUMBER, ORDER_PASS);

check('one hosted payment is asked for, and the buyer is sent to it', count($posts) === 1 && World::$redirect === HOSTED_PAGE);
check('the return address names the order and carries its proof', ($returnQuery['task'] ?? '') === 'pluginresponsereceived'
    && ($returnQuery['on'] ?? '') === ORDER_NUMBER && ($returnQuery[BuyerLinkProof::PARAM] ?? '') === $proof);
check('the cancel address too', ($cancelQuery['task'] ?? '') === 'pluginUserPaymentCancel' && ($cancelQuery['on'] ?? '') === ORDER_NUMBER
    && ($cancelQuery[BuyerLinkProof::PARAM] ?? '') === $proof);
check('the webhook address carries none: a webhook is signed', ($webhookQuery['task'] ?? '') === 'notify'
    && !array_key_exists(BuyerLinkProof::PARAM, $webhookQuery));
check('the order is marked pending and the cart kept for the buyer', World::$statusUpdates === [[ORDER_ID, 'P', 'Awaiting Paymenthood payment.']]
    && World::$cartSaved && !World::$cartEmptied);
check('the log names the addresses without the proof', logged('webhookUrl=https://shop.example/') && !logged($proof));

$madeReturn = $returnQuery;
$madeCancel = $cancelQuery;
paymenthoodAnswers('captured');
$page = returnPage($madeReturn);
check('the return page takes the return address the pay step made', $page['taken'] === true && World::$orders[ORDER_ID]->order_status === 'C'
    && !isset(World::$headers['status']));
World::$orders[ORDER_ID]->order_status = 'P';
cancelPage($madeCancel);
check('the cancel page takes the cancel address it made', World::$userCancels === [ORDER_ID]);

shop('captured');
paymenthoodAnswers('captured', 400);
World::request(['option' => 'com_virtuemart', 'view' => 'cart', 'task' => 'confirm']);
plugin()->plgVmConfirmedOrder(VirtueMartCart::getCart(), World::orderArray(ORDER_ID));
parse_str((string) parse_url((string) World::$redirect, PHP_URL_QUERY), $alreadyPaidQuery);
check('an order Paymenthood has already been paid for goes to its return address, with the proof',
    ($alreadyPaidQuery['task'] ?? '') === 'pluginresponsereceived' && ($alreadyPaidQuery[BuyerLinkProof::PARAM] ?? '') === $proof);

/** The buyer confirms the cart: the pay step for the order, in a request of its own. */
function confirm(bool $manager = false)
{
    World::request(['option' => 'com_virtuemart', 'view' => 'cart', 'task' => 'confirm']);
    World::$manager = $manager;

    return plugin()->plgVmConfirmedOrder(VirtueMartCart::getCart(), World::orderArray(ORDER_ID));
}

// ---------------------------------------------------------------------------------------------------------------------
section('The pay step: a payment that cannot be started');

$notStarted = 'error:' . World::text('VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
check('the buyer\'s message is in the language file', $notStarted
    === 'error:Your payment could not be started. Please try again, or choose another payment method.');

shop('created');
World::$siteSecret = '';
$started = confirm();
check('a site with no secret starts no payment: no address could carry a proof', $started === false && nothingDone()
    && logged('[pay.proof]') && logged('the site has no secret') && World::$orders[ORDER_ID]->order_status === 'P');
check('and the buyer is told so in plain words', messages() === $notStarted);

shop('created');
World::$orders[ORDER_ID]->order_pass = '';
$started = confirm();
check('nor does an order without an order pass, and the buyer is told so', $started === false && nothingDone()
    && logged('the order has no order pass') && messages() === $notStarted);

shop('created');
paymenthoodAnswers('created', 500, 'oops');
$started = confirm();
check('Paymenthood cannot start the hosted payment: the buyer is told so, and stays at the shop', $started === false
    && messages() === $notStarted && World::$redirect === null && World::$statusUpdates === []);

shop('created');
paymenthoodAnswers('created', 400, '{"TypeName":"AppInactiveException"}');
$started = confirm();
check('the app is inactive: the buyer gets the same plain message', $started === false && messages() === $notStarted
    && World::$redirect === null);

shop('created');
World::$orders[ORDER_ID]->order_total = 0.0;
$started = confirm();
check('an order of nothing to pay: the buyer gets it too', $started === false && messages() === $notStarted && World::$httpCalls === []);

shop('created');
paymenthoodAnswers('created', 500, 'oops');
confirm(true);
check('a shop manager is shown the managers\' text, as before', messages() === 'error:vmError: '
    . World::text('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'));
shop('created');
paymenthoodAnswers('created', 400, '{"TypeName":"AppInactiveException"}');
confirm(true);
check('and for an inactive app, the managers\' own text for it', messages() === 'error:vmError: '
    . World::text('VMPAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_MSG'));

// ---------------------------------------------------------------------------------------------------------------------
section('The return page');

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived'));
check('with its proof: the status is synced from Paymenthood', $page['taken'] === true && World::$orders[ORDER_ID]->order_status === 'C'
    && count(World::$httpCalls) === 1);
check('the result card shows the order and its amount, under VirtueMart\'s own title', strpos($page['html'], '12.50') !== false
    && strpos($page['html'], '#' . ORDER_ID) !== false && $page['title'] === 'Thank you for your order');
check('the cart is emptied, and the page is no 403', World::$cartEmptied && !isset(World::$headers['status']));

$refusals = [
    'without a proof (a link made before this change)' => [buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => null]), 'the address has no proof'],
    'with an empty proof'                               => [buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => '']), 'the address has no proof'],
    'with a wrong proof'                                => [buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => str_repeat('0', 64)]), 'the proof is wrong'],
    'with another order\'s proof'                       => [buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => proofOf(OTHER_NUMBER, OTHER_PASS)]), 'the proof is wrong'],
    'with a proof in parts'                             => [buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => [proofOf(ORDER_NUMBER, ORDER_PASS)]]), 'the proof is wrong'],
];

foreach ($refusals as $what => [$query, $reason]) {
    shop('captured');
    $query = array_filter($query, static function ($value): bool { return $value !== null; });
    $page  = returnPage($query);

    check("$what: nothing synced, shown or emptied", $page['taken'] === true && nothingDone() && World::$orders[ORDER_ID]->order_status === 'P');
    check("$what: the neutral message in place of the title, HTTP 403", $page['title'] === NOT_VALID && $page['html'] === ''
        && (World::$headers['status'] ?? '') === '403');
    check("$what: the log names the order and the reason, not the proof", logged('Return: refused for order ' . ORDER_ID . ' - ' . $reason)
        && !logged(proofOf(ORDER_NUMBER, ORDER_PASS)) && !logged(proofOf(OTHER_NUMBER, OTHER_PASS)));
}

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived', ['on' => OTHER_NUMBER]));
check('the proof of one order with the number of another: refused, and the other order is left alone', $page['title'] === NOT_VALID && nothingDone()
    && World::$orders[OTHER_ID]->order_status === 'P' && logged('refused for order ' . OTHER_ID . ' - the proof is wrong'));

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived', ['on' => 'ORD999']));
check('an order number that is no order: the same message, and no order read', $page['title'] === NOT_VALID && nothingDone()
    && World::$orderReads === ['getOrderIdByOrderNumber'] && (World::$headers['status'] ?? '') === '403');

shop('captured');
$query = buyerQuery('pluginresponsereceived');
unset($query['on']);
$page = returnPage($query);
check('no order number at all: the same message', $page['title'] === NOT_VALID && nothingDone() && World::$orderReads === []);

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived', ['on' => [ORDER_NUMBER]]));
check('an order number in parts: the same message', $page['title'] === NOT_VALID && nothingDone());

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => null]), false);
check('where VirtueMart passes no title, the message is the page', $page['html'] === '<p>' . NOT_VALID . '</p>' && nothingDone());

shop('captured');
World::$siteSecret = '';
$page = returnPage(buyerQuery('pluginresponsereceived', [BuyerLinkProof::PARAM => hash_hmac('sha256', 'paymenthood-order|' . ORDER_NUMBER . '|' . ORDER_PASS, '')]));
check('a site with no secret refuses every proof, and logs it as an error', $page['title'] === NOT_VALID && nothingDone()
    && logged('the site has no secret'));

shop('captured');
$page = returnPage(buyerQuery('pluginresponsereceived', ['pm' => (string) World::OTHER_METHOD, BuyerLinkProof::PARAM => null]));
check('the return of another payment method is not this plugin\'s: it sets nothing', $page['taken'] === null && $page['title'] === 'Thank you for your order'
    && $page['html'] === '' && World::$headers === [] && nothingDone());

// ---------------------------------------------------------------------------------------------------------------------
section('The cancel page');

shop();
cancelPage(buyerQuery('pluginUserPaymentCancel'));
check('with its proof, an order waiting for payment is cancelled as VirtueMart does it', World::$userCancels === [ORDER_ID]
    && World::$statusUpdates === [[ORDER_ID, 'P', 'COM_VIRTUEMART_PAYMENT_CANCELLED_BY_SHOPPER paymenthood']]);
check('and the buyer is told so, with no 403', messages() === 'info:' . World::text('VMPAYMENT_PAYMENTHOOD_PAYMENT_CANCELLED')
    && !isset(World::$headers['status']));

foreach ([
    'without a proof'             => buyerQuery('pluginUserPaymentCancel', [BuyerLinkProof::PARAM => '']),
    'with a wrong proof'          => buyerQuery('pluginUserPaymentCancel', [BuyerLinkProof::PARAM => str_repeat('f', 64)]),
    'with another order\'s proof' => buyerQuery('pluginUserPaymentCancel', [BuyerLinkProof::PARAM => proofOf(OTHER_NUMBER, OTHER_PASS)]),
    'for another order'           => buyerQuery('pluginUserPaymentCancel', ['on' => OTHER_NUMBER]),
    'for no order'                => buyerQuery('pluginUserPaymentCancel', ['on' => '']),
] as $what => $query) {
    shop();
    cancelPage($query);
    check("$what: nothing is cancelled, the neutral message, HTTP 403", nothingDone()
        && World::$orders[ORDER_ID]->order_status === 'P' && World::$orders[OTHER_ID]->order_status === 'P'
        && messages() === 'warning:' . NOT_VALID && (World::$headers['status'] ?? '') === '403');
}

foreach (['C' => 'confirmed (paid)', 'R' => 'refunded', 'X' => 'cancelled already', 'S' => 'shipped', 'F' => 'completed'] as $status => $what) {
    shop();
    World::$orders[ORDER_ID]->order_status = $status;
    cancelPage(buyerQuery('pluginUserPaymentCancel'));
    check("with its proof, an order $what is not cancelled", World::$userCancels === [] && World::$statusUpdates === []
        && World::$orders[ORDER_ID]->order_status === $status && strpos(messages(), World::text('VMPAYMENT_PAYMENTHOOD_PAYMENT_CANCELLED')) === false
        && logged('Cancel by buyer ignored for order ' . ORDER_ID . ": status $status is not waiting for payment"));
}

shop();
World::$methods[World::METHOD_ID] = World::method(['status_pending' => 'U']);
World::$orders[ORDER_ID]->order_status = 'U';
cancelPage(buyerQuery('pluginUserPaymentCancel'));
check('the method\'s own pending status is waiting for payment too', World::$userCancels === [ORDER_ID]);

shop();
World::$methods[World::METHOD_ID] = World::method(['status_pending' => 'C']);
World::$orders[ORDER_ID]->order_status = 'C';
cancelPage(buyerQuery('pluginUserPaymentCancel'));
check('pending mapped to the status of a paid order: a paid order is still not cancelled', World::$userCancels === [] && World::$statusUpdates === []);

shop();
$taken = cancelPage(buyerQuery('pluginUserPaymentCancel', ['pm' => (string) World::OTHER_METHOD, BuyerLinkProof::PARAM => '']));
check('the cancel of another payment method is not this plugin\'s: it sets nothing', $taken === null && World::$messages === []
    && World::$headers === [] && nothingDone());

// ---------------------------------------------------------------------------------------------------------------------
section('The webhook');

const WEBHOOK_ID = 'msg_2Lh8cP1aZ7qR4vT9wX0yB3dF';

function captured(): string
{
    return json_encode(['eventType' => 'PaymentCaptured', 'payment' => ['referenceId' => (string) ORDER_ID, 'paymentId' => 'pay_0123456789',
        'paymentState' => 'Captured', 'transactionId' => 'tx_1']]);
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

/** One Paymenthood webhook to the notify address the pay step makes: with the active (sandbox) app's token by default. */
function webhook(string $body, array $headers, string $token = World::SANDBOX_WEBHOOK_TOKEN, bool $getallheadersOnly = false): array
{
    return notify(['on' => ORDER_NUMBER, 'pm' => (string) World::METHOD_ID], $body, ['Authorization' => 'Bearer ' . $token] + $headers,
        $getallheadersOnly);
}

/** The lines the signature check wrote. */
function signatureLines(): array
{
    return array_values(array_filter(World::$logs, static function (string $line): bool {
        return strpos($line, '[webhook.signature]') === 0;
    }));
}

/** A refused webhook: 401, no order read or changed, Paymenthood not asked, and one line in the log. */
function refusedUntouched(array $answer): bool
{
    return $answer[0] === 401 && $answer[1] === '{"received":false,"error":"unauthorized"}' && World::$orderReads === [] && nothingDone()
        && World::$orders[ORDER_ID]->order_status === 'P' && count(signatureLines()) === 1;
}

shop('captured');
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET));
check('signed with the active app\'s secret: taken, and the order is confirmed', $answer[0] === 200 && $answer[1] === '{"received":true}'
    && World::$orders[ORDER_ID]->order_status === 'C' && signatureLines() === []);

shop('captured');
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
check('a wrong token is refused before the signature is looked at', $answer[0] === 401 && logged('token mismatch') && signatureLines() === []
    && World::$orderReads === [] && nothingDone());

shop('captured');
$answer = webhook(captured(), signed(captured(), World::LIVE_SIGNING_SECRET));
check('signed with the other app\'s secret: refused, nothing about any order read or changed', refusedUntouched($answer));
check('the one log line gives the reason and says a rotated secret needs a new connect', strpos(signatureLines()[0] ?? '', 'signature mismatch') !== false
    && strpos(signatureLines()[0] ?? '', 'rotated') !== false && strpos(signatureLines()[0] ?? '', 'Connect to another license') !== false);

shop('captured');
$headers = signed(captured(), World::SANDBOX_SIGNING_SECRET);
$answer  = webhook(str_replace('"Captured"', '"Captured" ', captured()), $headers);
check('a body changed after it was signed: refused', refusedUntouched($answer) && strpos(signatureLines()[0] ?? '', 'mismatch') !== false);

$refund = json_encode(['eventType' => 'PaymentRefunded', 'payment' => ['referenceId' => (string) ORDER_ID, 'paymentState' => 'Refunded']]);
shop('captured');
World::$orders[ORDER_ID]->order_status = 'C';
$answer = webhook($refund, signed($refund, 'whsec_' . base64_encode('not the shop\'s secret, 32 bytes')));
check('a refund the API does not show yet, forged: the paid order stays paid', $answer[0] === 401 && World::$orders[ORDER_ID]->order_status === 'C'
    && World::$statusUpdates === [] && World::$httpCalls === []);
shop('captured');
World::$orders[ORDER_ID]->order_status = 'C';
$answer = webhook($refund, signed($refund, World::SANDBOX_SIGNING_SECRET));
check('the same refund signed by Paymenthood is taken from the body, as before', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'R');

shop('captured');
$answer = webhook(captured(), []);
check('no signature headers: refused as missing', refusedUntouched($answer) && strpos(signatureLines()[0] ?? '', 'signature missing') !== false);

shop('captured');
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET, time() - 400));
check('signed 400 s ago: refused, and the log gives the clock difference', refusedUntouched($answer)
    && preg_match('/signature outside_window \| clockDifference=\+40[0-2]s/', signatureLines()[0] ?? '') === 1);

shop('captured');
$answer = webhook(captured(), ['webhook-timestamp' => 'yesterday'] + signed(captured(), World::SANDBOX_SIGNING_SECRET));
check('a time that is no time: refused as malformed', refusedUntouched($answer) && strpos(signatureLines()[0] ?? '', 'signature malformed') !== false);

shop('captured');
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET), World::SANDBOX_WEBHOOK_TOKEN, true);
check('headers that only getallheaders() has are read there', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');

shop('captured');
World::$row->params = '{"sandbox":"0"}';
$answer = webhook(captured(), signed(captured(), World::LIVE_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
check('in live mode the live app\'s secret is the one', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');
shop('captured');
World::$row->params = '{"sandbox":"0"}';
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET), World::LIVE_WEBHOOK_TOKEN);
check('and the sandbox app\'s is refused', refusedUntouched($answer));

shop('captured');
World::$row->custom_data = json_encode(World::connection(false));
$answer = webhook(captured(), []);
check('a shop connected without a signing secret takes the token alone, as before', $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');
check('and each webhook says in the log that signatures are not checked, and how to fetch the secret', count(signatureLines()) === 1
    && strpos(signatureLines()[0], 'signature not checked') !== false && strpos(signatureLines()[0], 'Connect to another license, then the same license') !== false);

shop('captured');
$oldLink = buyerQuery('pluginresponsereceived');
unset($oldLink[BuyerLinkProof::PARAM]);
$page   = returnPage($oldLink);
$answer = webhook(captured(), signed(captured(), World::SANDBOX_SIGNING_SECRET));
check('a link made before this change is refused, and the webhook still settles its order', $page['title'] === NOT_VALID
    && $answer[0] === 200 && World::$orders[ORDER_ID]->order_status === 'C');

// ---------------------------------------------------------------------------------------------------------------------
section('A notify that is not this plugin\'s is left alone');

// VirtueMart's PayPal posts its IPN to task=notify with no pm at all.
$ipn = 'mc_gross=12.50&invoice=' . ORDER_NUMBER . '&payment_status=Completed&txn_id=8AB12345CD678901E';

foreach ([
    'without pm (an IPN of VirtueMart\'s PayPal)'                         => [[], $ipn, []],
    'without pm, even with this shop\'s token and a body Paymenthood signed' => [['on' => ORDER_NUMBER], captured(),
        ['Authorization' => 'Bearer ' . World::SANDBOX_WEBHOOK_TOKEN] + signed(captured(), World::SANDBOX_SIGNING_SECRET)],
    'with another plugin\'s pm'                                           => [['pm' => (string) World::OTHER_METHOD, 'on' => ORDER_NUMBER], $ipn, []],
    'with a pm that names no method'                                      => [['pm' => '99', 'on' => ORDER_NUMBER], $ipn, []],
    'with a pm that is no number'                                         => [['pm' => 'paypal'], $ipn, []],
    'with a pm in parts'                                                  => [['pm' => [(string) World::METHOD_ID]], $ipn, []],
] as $what => [$query, $body, $headers]) {
    shop('captured');
    [$status, $printed, $returned] = notify($query, $body, $headers);

    check("a notify $what: no output, no status code, no log line", $returned === null && $printed === ''
        && $status === UNTOUCHED_STATUS && World::$logs === []);
    check("a notify $what: no order read or changed", World::$orderReads === [] && nothingDone()
        && World::$orders[ORDER_ID]->order_status === 'P');
}

// ---------------------------------------------------------------------------------------------------------------------
section('Nothing secret is written down');

foreach ([World::LIVE_SIGNING_SECRET, World::SANDBOX_SIGNING_SECRET, World::LIVE_WEBHOOK_TOKEN, World::SANDBOX_WEBHOOK_TOKEN, World::LIVE_KEY,
    World::SANDBOX_KEY, World::SITE_SECRET, ORDER_PASS, OTHER_PASS, captured(), $refund] as $value) {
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

check(sprintf('no log line holds a proof, a secret, a token, a key, an order pass, a signature header or a body (%d lines, %d values)',
    count(World::$allLogs), count($secrets)) . ($found === [] ? '' : ': found ' . implode(', ', array_slice(array_unique($found), 0, 3))),
    $found === [] && count(World::$allLogs) > 50 && count($secrets) > 15);

echo "\n" . ($failures === 0 ? 'All checks passed.' : "$failures check(s) FAILED.") . "\n";
ob_end_flush();
$finished = true;

exit($failures === 0 ? 0 : 1);
