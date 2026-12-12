<?php
/**
 * PaymentHood API Client
 *
 * Every call the plugin makes to PaymentHood, all of them to its merchant API version 1
 * (https://www.paymenthood.com/developer/v1/): the payments, the app and its gateways, the shop's event subscription and
 * the retirement of the shop's key, with the key of one app's shop ("ph_live_..." or "ph_sandbox_..."); the connect's
 * trade of its code, which is its own proof; and the providers, which anyone may read.
 *
 * Every call has a connect timeout and a total timeout. A refusal is logged by its problem (RFC 9457: its status, code,
 * detail and trace id), never with the key, a token, a code or an answer that could hold one.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Http\HttpFactory;

class ApiClient
{
    /** PaymentHood's console, where an admin connects the shop and manages its gateways */
    const CONSOLE_URL = 'https://console.paymenthood.com';

    /** The merchant API's origin: version 1's paths start at /v1/apps/{appId} (a connect's trade at /v1/projects/{projectId}) */
    const MERCHANT_API_URL = 'https://merchant-api.paymenthood.com';

    /** The connect's protocol, which the console's connect page and the trade of its code are told: 3 */
    const API_VERSION = 3;

    /** What a shop's key starts with; a token a connect before 2.2.0 stored, of the API the plugin used then, does not */
    const KEY_PREFIX = 'ph_';

    /** Seconds to connect, and for a whole call */
    const CONNECT_TIMEOUT = 10;
    const TIMEOUT         = 30;

    /** The same for a read of a payment that an event or a buyer's return applies: short, as the order waits on it */
    const READ_CONNECT_TIMEOUT = 5;
    const READ_TIMEOUT         = 10;

    /**
     * The same for a call of a disconnect, or of a connect's retiring of the keys it replaces (a shop's events' end, a key's
     * retirement): short, as they run one after another while the admin waits, and a host that ends the request sooner
     * would leave the shop's connection stored with keys retired already.
     */
    const RETIRE_CONNECT_TIMEOUT = 5;
    const RETIRE_TIMEOUT         = 10;

    /** @var string The app the calls are for, '' for the calls that name none (the connect's trade, the providers) */
    private $appId;

    /** @var string The app's key, '' for the calls made with none (the connect's trade, the providers) */
    private $key;

    /** @var callable|null fn(string $message, string $level, string $stage), PaymentHelper::log's */
    private $logger;

    public function __construct(string $appId, string $key, ?callable $logger = null)
    {
        $this->appId  = $appId;
        $this->key    = $key;
        $this->logger = $logger;
    }

    /** Whether a stored token is a shop's key: no call is made with a token a connect before 2.2.0 stored. */
    public static function isKey(string $token): bool
    {
        return strlen($token) > strlen(self::KEY_PREFIX) && strncmp($token, self::KEY_PREFIX, strlen(self::KEY_PREFIX)) === 0;
    }

    /**
     * The mode a shop's key is of, by its own prefix ('live' for "ph_live_...", 'sandbox' for "ph_sandbox_..."), whatever
     * slot of the connection it sits in; '' for anything else, which is sent nowhere: a token a connect before 2.2.0 stored,
     * a key of no known mode, or one not of a key's form (visible ASCII alone, as it goes into a header).
     */
    public static function keyMode(string $token): string
    {
        return strlen($token) <= 8192 && preg_match('/\Aph_(live|sandbox)_[\x21-\x7E]+\z/', $token, $match) === 1 ? $match[1] : '';
    }

    // ── The connect ──────────────────────────────────────────────────────────

    /**
     * Complete a connect: trade the console's authorization code (it lives one minute, and works once), together with the
     * code verifier this shop kept, for the project and a key of each of its two apps' shops
     * (POST /v1/projects/{projectId}/connections). No key goes with it: the code, in the body, is the request's own proof,
     * so it is sent as a key is, through curl or stream alone, following no redirect (send()).
     *
     * Only the HTTP status of a refusal is logged: the request holds the code and the verifier, and the answer the keys
     * and the signing secrets.
     *
     * @return array ['code' => HTTP status, 0 when PaymentHood did not answer; 'data' => the decoded answer, or null]
     */
    public function createConnection(string $projectId, string $authorizationCode, string $codeVerifier): array
    {
        $reply = $this->send(
            'POST',
            self::MERCHANT_API_URL . '/v1/projects/' . rawurlencode($projectId) . '/connections',
            ['authorizationCode' => $authorizationCode, 'codeVerifier' => $codeVerifier, 'apiVersion' => self::API_VERSION],
            '',
            [$authorizationCode, $codeVerifier],
            'createConnection',
            false
        );

        return ['code' => $reply['status'], 'data' => is_array($reply['json']) ? $reply['json'] : null];
    }

    // ── The key's own shop: its events and the key itself ────────────────────

    /**
     * Subscribe the key's own shop to its payment events (PUT /v1/apps/{appId}/event-subscription): PaymentHood posts each
     * change of the shop's payments to $url, with "Authorization: Bearer $token". The address and its token are set
     * together, in place of any set before.
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function setEventSubscription(string $url, string $token): array
    {
        return $this->send(
            'PUT',
            $this->appUrl('/event-subscription'),
            ['url' => $url, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $token],
            $this->key,
            [$token],
            'setEventSubscription'
        );
    }

    /**
     * The key's own shop's event subscription (GET /v1/apps/{appId}/event-subscription): the address its events go to, none
     * where it has none, never the header sent with them. Read before a subscription is ended, as two installations may share
     * the shop (a store and its staging copy, each with its own key): with the short timeouts, and nothing logged here, as the
     * caller logs its own line (no answer's words in it).
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function getEventSubscription(): array
    {
        return $this->send('GET', $this->appUrl('/event-subscription'), null, $this->key, [], 'getEventSubscription', false,
            self::RETIRE_CONNECT_TIMEOUT, self::RETIRE_TIMEOUT, false);
    }

    /**
     * End the payment events of the key's own shop (an address of none), for a shop the shop forgets: with the short
     * timeouts, and nothing logged here, as the caller logs its own line (no answer's words in it).
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function endEventSubscription(): array
    {
        return $this->send('PUT', $this->appUrl('/event-subscription'), ['url' => null], $this->key, [], 'endEventSubscription', false,
            self::RETIRE_CONNECT_TIMEOUT, self::RETIRE_TIMEOUT, false);
    }

    /**
     * Retire the key this client holds, at PaymentHood (DELETE /v1/apps/{appId}/key): the key that calls retires itself. 204
     * when it is retired now or was already (asked again, it is 204 again); 401 when PaymentHood takes no such key; 403 under
     * another app's id, the key kept; anything else, or no answer, tells nothing, and only 204 is retired. With the short
     * timeouts, and nothing logged here, as the caller logs its own line.
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function retireKey(): array
    {
        return $this->send('DELETE', $this->appUrl('/key'), null, $this->key, [], 'retireKey', false,
            self::RETIRE_CONNECT_TIMEOUT, self::RETIRE_TIMEOUT, false);
    }

    // ── The providers ────────────────────────────────────────────────────────

    /**
     * Every provider PaymentHood offers (GET /v1/providers): its word, its name and its logos. Anyone may read it: no key is
     * sent. [] when it fails. Service\ProviderList keeps it.
     *
     * @param int $connectTimeout The connect's timeout: READ_CONNECT_TIMEOUT where an order waits on the read
     * @param int $timeout        The whole call's: READ_TIMEOUT where an order waits on the read
     */
    public function fetchProviders(int $connectTimeout = self::CONNECT_TIMEOUT, int $timeout = self::TIMEOUT): array
    {
        $reply = $this->send('GET', self::MERCHANT_API_URL . '/v1/providers', null, '', [], 'fetchProviders', true, $connectTimeout, $timeout);

        return $reply['status'] === 200 && is_array($reply['json']) ? $reply['json'] : [];
    }

    // ── The app, its gateways and its payments ───────────────────────────────

    /** The app: isActive, isSetupCompleted, isSandbox, projectEndTime, and the key's shop and scopes. */
    public function getApp(): array
    {
        return $this->merchant('GET', '', null, 'getApp');
    }

    /**
     * The app's gateways (GET /v1/apps/{appId}/gateways), those that take a payment in the currency (ISO 4217) where one is
     * named, else all of them: each with its provider (provider: type, name, logo, darkLogo) and how a payer pays through
     * it on the checkout page (waysToPay: card, bankAccount, providerPage). gatewaysOf() reads the list of the reply; an app
     * that takes no payments (its project unpaid or closed) is refused, isAppInactive().
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function listGateways(string $currency = ''): array
    {
        $query = $currency !== '' ? '?' . http_build_query(['currency' => $currency], '', '&', PHP_QUERY_RFC3986) : '';

        return $this->merchant('GET', '/gateways' . $query, null, 'listGateways');
    }

    /**
     * The gateways a reply of listGateways() lists, or null where they could not be read: a refusal, no answer, or an answer
     * that is no list.
     *
     * @return array[]|null
     */
    public static function gatewaysOf(array $reply): ?array
    {
        $list = $reply['json'] ?? null;

        return ($reply['status'] ?? 0) === 200 && is_array($list) && array_keys($list) === array_keys(array_values($list))
            ? array_values(array_filter($list, 'is_array'))
            : null;
    }

    /** A payment: 201 a new one, 200 the one its reference names where the input is the same, 409 referenceConflict. */
    public function createPayment(array $request): array
    {
        return $this->merchant('POST', '/payments', $request, 'createPayment');
    }

    /** A payment by its id, read with the short timeouts: an event or a buyer's return applies it to its order. */
    public function getPayment(string $paymentId): array
    {
        return $this->merchant('GET', '/payments/' . rawurlencode($paymentId), null, 'getPayment', self::READ_CONNECT_TIMEOUT, self::READ_TIMEOUT);
    }

    /**
     * The payment a reference names, null for none or when it could not be read: a reference is unique in the shop.
     */
    public function findPayment(string $referenceId): ?array
    {
        $reply = $this->merchant(
            'GET',
            '/payments?' . http_build_query(['referenceId' => $referenceId, 'pageSize' => 1], '', '&', PHP_QUERY_RFC3986),
            null,
            'findPayment'
        );

        $payments = $reply['status'] === 200 && is_array($reply['json']['payments'] ?? null) ? $reply['json']['payments'] : [];
        $first    = reset($payments);

        return is_array($first) ? $first : null;
    }

    /**
     * A new checkout session of an open payment: its url takes the payer to the payment's checkout page. The url is the
     * payer's secret: it is never logged, and goes to the payer alone.
     */
    public function createCheckoutSession(string $paymentId): array
    {
        return $this->merchant('POST', '/payments/' . rawurlencode($paymentId) . '/checkout-sessions', new \stdClass(), 'createCheckoutSession');
    }

    /**
     * A new checkout session's link: the url of a 201, where it is an absolute https:// address with a host (nothing else
     * is a page to send the payer to, or to show as a link), else ''.
     */
    public static function checkoutUrl(array $sessionReply): string
    {
        $url = $sessionReply['json']['url'] ?? null;

        return $sessionReply['status'] === 201 && is_string($url) && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && (string) parse_url($url, PHP_URL_HOST) !== '' && strpbrk($url, " \t\r\n") === false ? $url : '';
    }

    // ── Refusals ─────────────────────────────────────────────────────────────

    /**
     * A refusal's problem (RFC 9457): its status, and the code, detail and trace id it names ('' where it names none).
     *
     * @return array ['status' => int, 'code' => string, 'detail' => string, 'traceId' => string]
     */
    public static function problem(array $reply): array
    {
        $json = is_array($reply['json'] ?? null) ? $reply['json'] : [];
        $text = static function (string $name) use ($json): string {
            return isset($json[$name]) && is_string($json[$name]) ? $json[$name] : '';
        };

        return [
            'status'  => (int) ($reply['status'] ?? 0),
            'code'    => $text('code'),
            'detail'  => $text('detail'),
            'traceId' => $text('traceId'),
        ];
    }

    /** Whether PaymentHood refused the call because the app is inactive (its project unpaid or closed). */
    public static function isAppInactive(array $reply): bool
    {
        $problem = self::problem($reply);

        return $problem['status'] >= 400 && $problem['code'] === 'appInactive';
    }

    /** Whether PaymentHood refused a payment because no gateway of the app takes its currency. */
    public static function isCurrencyRefusal(array $reply): bool
    {
        $problem = self::problem($reply);

        return $problem['status'] >= 400 && $problem['code'] === 'invalidPaymentProfile';
    }

    /** A refusal in one line, for the log: its trace id is what PaymentHood's support finds it by. */
    public static function describe(array $reply): string
    {
        $problem = self::problem($reply);

        if ($problem['status'] === 0) {
            return 'PaymentHood did not answer';
        }

        return 'HTTP ' . $problem['status']
            . ($problem['code'] !== '' ? ' ' . $problem['code'] : '')
            . ($problem['detail'] !== '' ? ': ' . $problem['detail'] : '')
            . ($problem['traceId'] !== '' ? ' (trace id ' . $problem['traceId'] . ')' : '');
    }

    // ── Sending ──────────────────────────────────────────────────────────────

    /** The address of a path of the client's app: /v1/apps/{appId}{path}. */
    private function appUrl(string $path): string
    {
        return self::MERCHANT_API_URL . '/v1/apps/' . rawurlencode($this->appId) . $path;
    }

    /** A call to /v1/apps/{appId}{path} with the app's key. */
    private function merchant(string $method, string $path, $body, string $what, int $connectTimeout = self::CONNECT_TIMEOUT,
        int $timeout = self::TIMEOUT): array
    {
        return $this->send($method, $this->appUrl($path), $body, $this->key, [], $what, true, $connectTimeout, $timeout);
    }

    /**
     * Every call the plugin makes goes through here. One that carries a credential (an app's key in its Authorization
     * header, or the connect's code and verifier in its body: whatever is sent with a secret of its own) goes through
     * Joomla's curl or stream transport alone, told to follow no redirect, so the credential reaches PaymentHood's own
     * address alone: a 3xx is the call's answer, a failure as any other. Joomla's socket transport follows any redirect with
     * the request's headers, whatever it is told, so such a call is never made with it: where neither of the others is
     * there, the call is not made, and answers as PaymentHood not reached (0).
     *
     * @param array|\stdClass|null $body        Sent as JSON; null sends none
     * @param string               $bearer      The Authorization header's token, '' for none
     * @param string[]             $secrets     The credentials the request carries beside the key: no log line shows them
     * @param bool                 $explain     Whether a refusal's problem goes into the log (false: its status alone)
     * @param bool                 $logFailures Whether a failure is logged here (false: the caller logs its own line)
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    private function send(string $method, string $url, $body, string $bearer, array $secrets, string $what, bool $explain = true,
        int $connectTimeout = self::CONNECT_TIMEOUT, int $timeout = self::TIMEOUT, bool $logFailures = true): array
    {
        $headers = ['Accept' => 'application/json'];

        if ($bearer !== '') {
            $headers['Authorization'] = 'Bearer ' . $bearer;
        }

        $data = null;

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $data = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        }

        try {
            $credential = $bearer !== '' || $secrets !== [];
            $http       = HttpFactory::getHttp(self::httpOptions($connectTimeout, $timeout, !$credential), $credential ? ['curl', 'stream'] : null);

            switch ($method) {
                case 'GET':
                    $response = $http->get($url, $headers, $timeout);
                    break;
                case 'POST':
                    $response = $http->post($url, $data, $headers, $timeout);
                    break;
                case 'PUT':
                    $response = $http->put($url, $data, $headers, $timeout);
                    break;
                case 'DELETE':
                    $response = $http->delete($url, $headers, $timeout, $data);
                    break;
                default:
                    throw new \InvalidArgumentException('No such method: ' . $method);
            }

            $status = (int) $response->code;
            $text   = (string) $response->body;
        } catch (\Throwable $e) {
            // A transport error names the host or the timeout; should one ever quote the request, its secrets go first.
            if ($logFailures) {
                $this->log($what . ': PaymentHood did not answer - ' . get_class($e) . ': ' . $e->getMessage(), 'error', $secrets);
            }

            return ['status' => 0, 'json' => null];
        }

        $reply = ['status' => $status, 'json' => $text !== '' ? json_decode($text, true) : null];

        if ($logFailures && ($status < 200 || $status > 299)) {
            $this->log(
                $what . ': refused - ' . ($explain ? self::describe($reply) : 'HTTP ' . $status),
                $status >= 500 ? 'error' : 'warning',
                $secrets
            );
        }

        return $reply;
    }

    /**
     * Joomla's curl transport takes a call's one timeout as its connect timeout and its total timeout alike: the connect
     * gets its own here. (Without curl, Joomla's other transports take the total alone.) Its curl and stream transports
     * follow a redirect unless follow_location is false.
     */
    private static function httpOptions(int $connectTimeout, int $timeout, bool $followRedirects = true): array
    {
        $options = defined('CURLOPT_CONNECTTIMEOUT') && defined('CURLOPT_TIMEOUT')
            ? ['transport.curl' => [CURLOPT_CONNECTTIMEOUT => $connectTimeout, CURLOPT_TIMEOUT => $timeout]]
            : [];

        if (!$followRedirects) {
            $options['follow_location'] = false;
        }

        return $options;
    }

    /**
     * Log a line, the key and the call's secrets cut out of it first: a failed call's error may quote the request, and
     * neither may reach the log.
     */
    private function log(string $message, string $level, array $secrets = []): void
    {
        foreach (array_merge([$this->key], $secrets) as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_replace($secret, '[removed]', $message);
            }
        }

        if ($this->logger !== null) {
            call_user_func($this->logger, $message, $level, 'api');
        }
    }
}
