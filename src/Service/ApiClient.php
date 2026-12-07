<?php
/**
 * PaymentHood API Client
 *
 * Every call the plugin makes to PaymentHood: its merchant API version 2 (https://www.paymenthood.com/developer/v2/), with
 * the key of one app's shop ("ph_live_..." or "ph_sandbox_..."), and on the console API the connect, the shop's event
 * subscription, the retirement of the shop's key at a disconnect and the two anonymous reads that the settings and the
 * checkout list show.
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

    /** The console API: the connect, a shop's event subscription and its key's retirement, the providers and the checkout methods */
    const CONSOLE_API_URL = 'https://console-api.paymenthood.com/api';

    /** The merchant API's origin: version 2's paths start at /v2/apps/{appId} */
    const MERCHANT_API_URL = 'https://merchant-api.paymenthood.com';

    /** The merchant API whose keys a connect asks for */
    const API_VERSION = 2;

    /** What a key of the merchant API version 2 starts with; a token of version 1 does not */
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

    /** @var string The app the calls are for, '' for the console calls that name none */
    private $appId;

    /** @var string The app's key, '' for the anonymous calls */
    private $key;

    /** @var callable|null fn(string $message, string $level, string $stage), PaymentHelper::log's */
    private $logger;

    public function __construct(string $appId, string $key, ?callable $logger = null)
    {
        $this->appId  = $appId;
        $this->key    = $key;
        $this->logger = $logger;
    }

    /** Whether a stored token is a key of the merchant API version 2: no call is made with a token of version 1. */
    public static function isKey(string $token): bool
    {
        return strlen($token) > strlen(self::KEY_PREFIX) && strncmp($token, self::KEY_PREFIX, strlen(self::KEY_PREFIX)) === 0;
    }

    /**
     * The mode a key of version 2 is of, by its own prefix ('live' for "ph_live_...", 'sandbox' for "ph_sandbox_..."),
     * whatever slot of the connection it sits in; '' for anything else, which is sent nowhere: a token of version 1, a key of
     * no known mode, or one not of a key's form (visible ASCII alone, as it goes into a header).
     */
    public static function keyMode(string $token): string
    {
        return strlen($token) <= 8192 && preg_match('/\Aph_(live|sandbox)_[\x21-\x7E]+\z/', $token, $match) === 1 ? $match[1] : '';
    }

    // ── The console API ──────────────────────────────────────────────────────

    /**
     * Complete a connect: trade the console's authorization code (it lives one minute), together with the code verifier
     * this shop kept, for the project and a key of the merchant API version 2 of each of its two apps' shops.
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
            self::CONSOLE_API_URL . '/projects/' . rawurlencode($projectId) . '/connections',
            ['codeVerifier' => $codeVerifier, 'apiVersion' => self::API_VERSION],
            $authorizationCode,
            [$authorizationCode, $codeVerifier],
            'createConnection',
            false
        );

        return ['code' => $reply['status'], 'data' => is_array($reply['json']) ? $reply['json'] : null];
    }

    /**
     * Subscribe the app's shop to its payment events: PaymentHood posts each change of the shop's payments to $url, with
     * "Authorization: Bearer $token". The address and its token are set together, in place of any set before.
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function setEventSubscription(string $shopId, string $url, string $token): array
    {
        return $this->send(
            'PUT',
            $this->eventSubscriptionUrl($shopId),
            ['url' => $url, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $token],
            $this->key,
            [$token],
            'setEventSubscription'
        );
    }

    /**
     * End the app's shop's payment events (an address of none), for a shop the shop forgets: with the short timeouts, and
     * nothing logged here, as the caller logs its own line (no answer's words in it).
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function endEventSubscription(string $shopId): array
    {
        return $this->send('PUT', $this->eventSubscriptionUrl($shopId), ['url' => null], $this->key, [], 'endEventSubscription', false,
            self::RETIRE_CONNECT_TIMEOUT, self::RETIRE_TIMEOUT, false);
    }

    /**
     * Retire the key this client holds, at PaymentHood: the key that calls retires itself. 204 when it is retired now or was
     * already (asked again, it is 204 again); 401 when PaymentHood takes no such key from this server; anything else, or no
     * answer, tells nothing, and only 204 is retired. With the short timeouts, and nothing logged here, as the caller logs
     * its own line.
     *
     * @return array ['status' => HTTP status, 0 when PaymentHood did not answer; 'json' => the decoded answer, or null]
     */
    public function retireKey(): array
    {
        return $this->send('DELETE', self::CONSOLE_API_URL . '/shop-keys/current', null, $this->key, [], 'retireKey', false,
            self::RETIRE_CONNECT_TIMEOUT, self::RETIRE_TIMEOUT, false);
    }

    private function eventSubscriptionUrl(string $shopId): string
    {
        return self::CONSOLE_API_URL . '/apps/' . rawurlencode($this->appId) . '/shops/' . rawurlencode($shopId) . '/event-subscription';
    }

    /**
     * The app's checkout methods (the card, and each provider with its icons): display only, and empty for an app with no
     * gateway. An anonymous read of the console API: the key is not sent. null when it fails.
     */
    public function fetchCheckoutMethods(): ?array
    {
        if ($this->appId === '') {
            return null;
        }

        $reply = $this->send(
            'GET',
            self::CONSOLE_API_URL . '/apps/' . rawurlencode($this->appId) . '/payment-profiles/payment-checkout-methods',
            null,
            '',
            [],
            'fetchCheckoutMethods'
        );

        return $reply['status'] === 200 && is_array($reply['json']) ? $reply['json'] : null;
    }

    /** Every provider PaymentHood supports, with its icons, for the settings: an anonymous read. [] when it fails. */
    public function fetchProviders(): array
    {
        $reply = $this->send('GET', self::CONSOLE_API_URL . '/apps/providers', null, '', [], 'fetchProviders');

        return $reply['status'] === 200 && is_array($reply['json']) ? $reply['json'] : [];
    }

    // ── The merchant API version 2 ───────────────────────────────────────────

    /** The app: isActive, isSetupCompleted, isSandbox, projectEndTime, and the key's shop and scopes. */
    public function getApp(): array
    {
        return $this->merchant('GET', '', null, 'getApp');
    }

    /** The app's gateways that take a payment in the currency (ISO 4217), or null when they could not be read. */
    public function listProfiles(string $currency): ?array
    {
        $reply = $this->merchant('GET', '/payment-profiles?' . http_build_query(['currency' => $currency], '', '&', PHP_QUERY_RFC3986),
            null, 'listProfiles');

        return $reply['status'] === 200 && is_array($reply['json']) ? $reply['json'] : null;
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
     * A refusal's problem (RFC 9457): its status, and the code, detail and trace id it names ('' where it names none). The
     * console API answers its own refusals with a type name and a message, read as the code and the detail.
     *
     * @return array ['status' => int, 'code' => string, 'detail' => string, 'traceId' => string]
     */
    public static function problem(array $reply): array
    {
        $json = is_array($reply['json'] ?? null) ? $reply['json'] : [];
        $text = static function (array $names) use ($json): string {
            foreach ($names as $name) {
                if (isset($json[$name]) && is_string($json[$name]) && $json[$name] !== '') {
                    return $json[$name];
                }
            }

            return '';
        };

        return [
            'status'  => (int) ($reply['status'] ?? 0),
            'code'    => $text(['code', 'typeName', 'TypeName']),
            'detail'  => $text(['detail', 'message', 'Message']),
            'traceId' => $text(['traceId']),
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

    /** A call to /v2/apps/{appId}{path} with the app's key. */
    private function merchant(string $method, string $path, $body, string $what, int $connectTimeout = self::CONNECT_TIMEOUT,
        int $timeout = self::TIMEOUT): array
    {
        return $this->send($method, self::MERCHANT_API_URL . '/v2/apps/' . rawurlencode($this->appId) . $path, $body, $this->key, [], $what,
            true, $connectTimeout, $timeout);
    }

    /**
     * Every call the plugin makes goes through here. One that carries a credential in its Authorization header (an app's
     * key, or the connect's code) goes through Joomla's curl or stream transport alone, told to follow no redirect, so the
     * credential reaches PaymentHood's own address alone: a 3xx is the call's answer, a failure as any other. Joomla's
     * socket transport follows any redirect with the request's headers, whatever it is told, so such a call is never made
     * with it: where neither of the others is there, the call is not made, and answers as PaymentHood not reached (0).
     *
     * @param array|\stdClass|null $body        Sent as JSON; null sends none
     * @param string               $bearer      The Authorization header's token, '' for none
     * @param string[]             $secrets     Values no log line shows, beside the key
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
            $credential = $bearer !== '';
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
