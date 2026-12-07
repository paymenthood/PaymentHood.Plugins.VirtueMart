<?php
/**
 * PaymentHood Connect Service
 *
 * Connects the shop to the PaymentHood project its admin chooses on PaymentHood's console, and
 * disconnects it. A project is one live app and one sandbox app; the shop is connected to exactly one.
 *
 *   start()      An admin pressed Connect. A state and a secret (the code verifier) are made and kept
 *                in the admin's session as the pending connect, with the site's address as this
 *                request of the admin's has it; the browser goes to the console with the return
 *                address, the secret's hash (the code challenge) and the merchant API whose keys the
 *                shop takes (version 2).
 *   complete()   The console sent the browser back with a project id and a one-minute code. The
 *                pending connect is checked and used up, the code and the secret are traded for a key
 *                of each of the project's two apps' shops, and the answer is stored whole or not at
 *                all. Once it is stored, the connection it replaced has its keys retired at
 *                PaymentHood, as a disconnect does. Then each shop is subscribed to its payment
 *                events, at the shop's events address:
 *                an app whose subscription failed takes no payment until a connect sets it.
 *   disconnect() An admin pressed Disconnect. Each shop's event subscription is ended and its key retired at
 *                PaymentHood, then the stored connection is removed, whatever PaymentHood answered, where it is
 *                still the one read at the start (a newer one is kept).
 *
 * PaymentHood gives keys only to the party that shows the secret behind the challenge a code was
 * made for, so a code that was not made for this shop's own pending connect connects nothing.
 *
 * Every entry checks for itself that it runs in the administrator, for a logged-in user who may
 * change a plugin's settings, whatever page calls it. Nothing here writes a code, the verifier, the
 * state, a key or a secret to the log or into a message.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;

class ConnectService
{
    /** Query parameter of the return address that carries the pending connect's state */
    const STATE_PARAM = 'paymenthood_state';

    /**
     * Query parameter that marks VirtueMart's notify address as this plugin's events address. VirtueMart sends a notify to
     * every payment plugin; one without it is another plugin's.
     */
    const EVENTS_PARAM = 'paymenthood_events';

    /** Where the pending connect is kept in the admin's session */
    const SESSION_KEY = 'plg_vmpayment_paymenthood_pending_connect';

    /** Seconds a pending connect may wait for the console's answer */
    const PENDING_LIFETIME = 900;

    /**
     * Start a connect. Call it only for an admin's own request to connect: a POST with Joomla's form
     * token, which is checked here (and is not what goes to PaymentHood: the state is made here).
     *
     * @return array ['redirect' => the console address to send the browser to, '' when refused;
     *                'messages' => [['type' => Joomla message type, 'text' => HTML-safe text], ...]]
     */
    public function start(): array
    {
        $refusal = $this->refusal(true);

        if ($refusal !== '') {
            return self::result('error', $refusal);
        }

        try {
            $settingsUrl = self::settingsUrl();

            if ($settingsUrl === '') {
                PaymentHelper::log('Connect not started: the plugin has no row in #__extensions', 'error', 'connect.start');
                return self::result('error', 'The connect could not be started: the plugin\'s record was not found.');
            }

            // Where the console sends the browser back to: the plugin's settings in this administrator.
            // Uri::base() is Joomla's own idea of its address ($live_site of configuration.php when it
            // is set); no forwarding header is read here.
            $returnUrl = Uri::base() . $settingsUrl;

            if (!self::isAllowedReturnUrl($returnUrl)) {
                PaymentHelper::log('Connect not started: the administrator is not served over https', 'warning', 'connect.start');
                return self::result(
                    'error',
                    'PaymentHood can be connected only when the shop\'s administrator is opened over https:// '
                    . '(http:// is accepted on localhost and 127.0.0.1 alone). Behind a proxy or a tunnel, '
                    . 'set Joomla\'s "Force HTTPS" so that the site knows its https:// address.'
                );
            }

            $state         = bin2hex(random_bytes(32));
            $codeVerifier  = self::base64Url(random_bytes(32));
            $codeChallenge = self::base64Url(hash('sha256', $codeVerifier, true));

            // The pending connect: one at a time, so a new start replaces an older one. It stays on
            // the server, in the session of the admin who started it. With it, the site's address as
            // this request has it (a POST of an admin who may edit plugins, with Joomla's form token):
            // the connect fixes it, where Joomla has no https:// Live Site, never the callback's host.
            $app    = Factory::getApplication();
            $userId = (int) $app->getIdentity()->id;

            $app->getSession()->set(self::SESSION_KEY, json_encode([
                'state'        => $state,
                'codeVerifier' => $codeVerifier,
                'userId'       => $userId,
                'created'      => time(),
                'siteUrl'      => rtrim(Uri::root(), '/') . '/',
            ]));

            PaymentHelper::log('Connect started | user=' . $userId, 'info', 'connect.start');

            // The shop's currency: where no gateway of the project's sandbox app takes it, the connect adds the Test provider
            // in it, so a test order works at once in any currency, as in USD.
            $currency = self::shopCurrency();

            return [
                'redirect' => ApiClient::CONSOLE_URL . '/connect'
                    . '?returnUrl=' . rawurlencode($returnUrl . '&' . self::STATE_PARAM . '=' . $state)
                    . '&codeChallenge=' . $codeChallenge
                    . ($currency !== '' ? '&currency=' . $currency : '')
                    . '&apiVersion=' . ApiClient::API_VERSION,
                'messages' => [],
            ];
        } catch (\Throwable $e) {
            self::logFailure('connect.start', 'Connect not started', $e);
            return self::result('error', 'The connect could not be started. Please try again.');
        }
    }

    /**
     * Complete a connect: the browser came back from the console to the plugin's settings.
     *
     * The checks, in this order, each ending with nothing stored:
     *   1. the administrator, a logged-in user who may change a plugin's settings;
     *   2. a pending connect of this session, started by this user, not older than 15 minutes;
     *   3. the state of the address equals the pending connect's state;
     *   4. the project id is a GUID and the authorization code is not empty.
     * Then the pending connect is used up, and only after that PaymentHood is called.
     *
     * @param string $state             The paymenthood_state of the address
     * @param string $projectId         The projectId the console added
     * @param string $authorizationCode The authorizationCode the console added
     * @param bool   $cancelled         Whether the console sent an error instead (the admin pressed Cancel)
     * @return array As start(), with 'redirect' always ''
     */
    public function complete(string $state, string $projectId, string $authorizationCode, bool $cancelled): array
    {
        // 1. The administrator, a logged-in user with the right.
        $refusal = $this->refusal(false);

        if ($refusal !== '') {
            return self::result('error', $refusal);
        }

        // A key of the connection this one replaces that PaymentHood did not retire: told beside the connect's result, whatever
        // it is.
        $oldWarnings = [];

        try {
            $userId = (int) Factory::getApplication()->getIdentity()->id;

            // 2. The pending connect of this session.
            $pending = $this->readPending();

            if ($pending === null || $pending['userId'] !== $userId) {
                $this->clearPending();
                PaymentHelper::log('Connect callback refused: no pending connect | user=' . $userId, 'warning', 'connect.callback');
                return self::result('error', 'No connect is waiting in this session. Press Connect to start again.');
            }

            $age = time() - $pending['created'];

            if ($age < 0 || $age > self::PENDING_LIFETIME) {
                $this->clearPending();
                PaymentHelper::log('Connect callback refused: the pending connect has expired | user=' . $userId, 'warning', 'connect.callback');
                return self::result('error', 'The connect was not finished within 15 minutes. Press Connect to start again.');
            }

            // 3. The state. A link that does not carry it leaves the pending connect as it is.
            if (!hash_equals($pending['state'], $state)) {
                PaymentHelper::log('Connect callback refused: the state does not match | user=' . $userId, 'warning', 'connect.callback');
                return self::result('error', 'This link is not the answer to the connect that was started here. Nothing was changed.');
            }

            // From here on the state has been used, and the pending connect ends with this request
            // however it goes on: a callback can be used once.
            if ($cancelled) {
                $this->clearPending();
                PaymentHelper::log('Connect cancelled on the console | user=' . $userId, 'info', 'connect.callback');
                return self::result('notice', 'Connecting to PaymentHood was cancelled. Nothing was changed.');
            }

            // 4. The project id and the authorization code.
            if (!self::isGuid($projectId) || !self::isToken($authorizationCode)) {
                $this->clearPending();
                PaymentHelper::log('Connect callback refused: no valid project id or code | user=' . $userId, 'warning', 'connect.callback');
                return self::result('error', 'PaymentHood\'s answer was incomplete. Nothing was changed. Press Connect to try again.');
            }

            // Use the pending connect up before the server is called.
            $codeVerifier = $pending['codeVerifier'];
            $siteUrl      = $pending['siteUrl'];
            $this->clearPending();

            $client = new ApiClient('', '', [PaymentHelper::class, 'log']);
            $answer = $client->createConnection($projectId, $authorizationCode, $codeVerifier);

            if ($answer['code'] !== 200) {
                PaymentHelper::log(
                    sprintf('Connect refused by PaymentHood - nothing stored | projectId=%s http=%d', $projectId, $answer['code']),
                    'warning',
                    'connect.exchange'
                );
                return self::result('error', self::exchangeFailureMessage($answer));
            }

            $connection = self::readAnswer($answer['data'], $projectId);

            if ($connection === null) {
                PaymentHelper::log('Connect answer incomplete - nothing stored | projectId=' . $projectId, 'error', 'connect.exchange');
                return self::result('error', 'PaymentHood\'s answer was not understood. Nothing was changed. Press Connect to try again.');
            }

            // The Bearer token each shop's events will carry: a new one at every connect, so none is
            // carried over from the project that was connected before.
            $connection['live_webhook_secret']    = bin2hex(random_bytes(32));
            $connection['sandbox_webhook_secret'] = bin2hex(random_bytes(32));

            // The site's address as the admin's request that started the connect had it, fixed now: where Joomla has no
            // https:// Live Site, the buyer's return address and the events address are made of it, never of the host a
            // buyer's request names (siteUrl()). The events are not subscribed yet.
            $connection['site_url']       = $siteUrl;
            $connection['live_events']    = '';
            $connection['sandbox_events'] = '';

            // What this connect replaces, read just before the new connection is stored, with no call between: its keys
            // are retired below, with what was read here.
            $stored   = ConnectionStore::read();
            $previous = $stored['connection'];

            // All together and only now, in place of whatever was connected before.
            if (!ConnectionStore::save($connection)) {
                PaymentHelper::log('Connection not saved | projectId=' . $connection['project_id'], 'error', 'connect.save');
                return self::result('error', 'The connection could not be saved. Press Connect to try again.');
            }

            PaymentHelper::log(
                sprintf(
                    'Connected | projectId=%s liveAppId=%s sandboxAppId=%s previousProjectId=%s user=%d',
                    $connection['project_id'],
                    $connection['live_app_id'],
                    $connection['sandbox_app_id'],
                    $previous['project_id'] ?? '(none)',
                    $userId
                ),
                'info',
                'connect.done'
            );

            // The connection this one replaced (another project's, or this project's own at a reconnect) has its keys
            // retired as a disconnect retires them, so none the shop forgot stays valid at PaymentHood. Only once the new
            // one is stored: a connect that fails before then leaves the old connection working, with its keys.
            $oldWarnings = self::retireConnection($stored['credentials'], $connection, 'connect.replace');

            // Subscribe each app's shop to its payment events, with the shop's own key: the events address and the
            // Bearer token its events carry. The connection is stored by now. A subscription that failed is a step the
            // admin redoes by connecting again: kept with the connection, so the settings go on saying so, and the app
            // takes no payment until then (a payment whose events never reach the shop changes its order only if the
            // buyer comes back).
            // Only to an https:// address of the site's own: PaymentHood refuses any other, so none is asked for.
            $siteUrl   = self::siteUrl($connection);
            $eventsUrl = $siteUrl !== '' ? self::eventsUrl($siteUrl) : '';
            $errors    = [];

            if ($eventsUrl === '') {
                PaymentHelper::log('Events not subscribed: ' . self::whyNoSiteUrl($connection), 'warning', 'connect.events');
            }

            foreach (['sandbox', 'live'] as $mode) {
                $ok = false;

                if ($eventsUrl !== '') {
                    try {
                        $api   = new ApiClient($connection[$mode . '_app_id'], $connection[$mode . '_token'], [PaymentHelper::class, 'log']);
                        $reply = $api->setEventSubscription($connection[$mode . '_shop_id'], $eventsUrl, $connection[$mode . '_webhook_secret']);
                        $ok    = $reply['status'] === 200;
                    } catch (\Throwable $e) {
                        self::logFailure('connect.events', 'Event subscription failed unexpectedly', $e);
                    }

                    PaymentHelper::log(
                        'Events subscribed | env=' . $mode . ' url=' . $eventsUrl . ' ok=' . ($ok ? 1 : 0),
                        $ok ? 'info' : 'warning',
                        'connect.events'
                    );
                }

                $connection[$mode . '_events'] = $ok ? '1' : '';

                if (!$ok) {
                    // The likeliest cause where the site knows no https:// address of its own: PaymentHood refuses any other.
                    $https = $eventsUrl !== ''
                        ? ''
                        : ' ' . Text::_('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_HTTPS');

                    $errors[] = [
                        'type' => 'error',
                        'text' => htmlspecialchars(Text::sprintf('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_EVENTS_FAILED', self::modeName($mode)) . $https,
                            ENT_QUOTES, 'UTF-8'),
                    ];
                }
            }

            if (($connection['live_events'] === '1' || $connection['sandbox_events'] === '1') && !ConnectionStore::save($connection)) {
                // The connection stays as first stored, both steps failed: no app takes a payment until a connect.
                PaymentHelper::log('Events subscribed, but not recorded with the connection | projectId=' . $connection['project_id'], 'error', 'connect.events');

                return self::withWarnings(
                    self::result('error', htmlspecialchars(Text::_('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_NOT_SAVED_WHOLE'), ENT_QUOTES, 'UTF-8')),
                    $oldWarnings
                );
            }

            // A subscription that failed is told as the error it is, and no success beside it.
            if ($errors !== []) {
                return self::withWarnings(['redirect' => '', 'messages' => $errors], $oldWarnings);
            }

            // The admin is told what the connect did to a connection that was there before.
            $text = 'Connected to project "' . htmlspecialchars(self::projectLabel($connection), ENT_QUOTES, 'UTF-8') . '".';

            if ($previous !== [] && strcasecmp($previous['project_id'], $connection['project_id']) === 0) {
                $text .= ' It was connected to this project before; its keys were replaced with new ones.';
            } elseif ($previous !== []) {
                $text .= ' This replaced the connection to project "'
                    . htmlspecialchars(self::projectLabel($previous), ENT_QUOTES, 'UTF-8') . '".';
            }

            return self::withWarnings(self::result('message', $text), $oldWarnings);
        } catch (\Throwable $e) {
            $this->clearPending();
            self::logFailure('connect.error', 'Connect failed unexpectedly', $e);
            return self::withWarnings(self::result('error', 'Connecting failed unexpectedly. See the PaymentHood log for details.'), $oldWarnings);
        }
    }

    /**
     * Disconnect the shop: retire both apps' keys at PaymentHood, then remove the stored project, both app ids, both keys,
     * both shop ids and all the events' secrets. Call it only for an admin's own request: a POST with Joomla's form token,
     * checked here.
     *
     * @return array As start(), with 'redirect' always ''; after the disconnect's own message, a warning for each app whose
     *               key PaymentHood did not retire
     */
    public function disconnect(): array
    {
        $refusal = $this->refusal(true);

        if ($refusal !== '') {
            return self::result('error', $refusal);
        }

        try {
            $userId = (int) Factory::getApplication()->getIdentity()->id;

            // One read, before any call: every call is made with what it holds, and the connection is removed only where
            // it is still that one. PaymentHood unreachable never keeps the shop connected, and the admin is told of each
            // key or shop's events it did not confirm.
            $stored   = ConnectionStore::read();
            $current  = $stored['connection'];
            $warnings = self::retireConnection($stored['credentials'], [], 'connect.disconnect');

            // A connect that is still waiting for the console must not bring a connection back.
            $this->clearPending();

            $cleared = ConnectionStore::clearIfStill($stored['credentials']);

            if ($cleared === ConnectionStore::REPLACED) {
                PaymentHelper::log('Disconnect left a newer connection as it is | user=' . $userId, 'warning', 'connect.disconnect');
                return self::withWarnings(
                    self::result('warning', htmlspecialchars(Text::_('PLG_VMPAYMENT_PAYMENTHOOD_DISCONNECT_CONNECTED_AGAIN'), ENT_QUOTES, 'UTF-8')),
                    $warnings
                );
            }

            if ($cleared !== ConnectionStore::CLEARED) {
                PaymentHelper::log('Disconnect failed: the connection could not be removed | user=' . $userId, 'error', 'connect.disconnect');
                return self::withWarnings(self::result('error', 'The connection could not be removed. Please try again.'), $warnings);
            }

            PaymentHelper::log(
                sprintf('Disconnected | projectId=%s user=%d', $current['project_id'] ?? '(none)', $userId),
                'info',
                'connect.disconnect'
            );

            return self::withWarnings(
                self::result('message', 'Disconnected from PaymentHood. The shop takes no PaymentHood payments until it is connected again.'),
                $warnings
            );
        } catch (\Throwable $e) {
            self::logFailure('connect.disconnect', 'Disconnect failed unexpectedly', $e);
            return self::result('error', 'Disconnecting failed unexpectedly. See the PaymentHood log for details.');
        }
    }

    /**
     * The plugin's settings in the administrator, relative to the administrator's index.php, without
     * anything of a connect in it. '' when the plugin's row is not found.
     *
     * IMPORTANT: it is the edit VIEW (view=plugin&layout=edit), NOT the controller task
     * (task=plugin.edit). A task answers with a redirect to the view and DROPS every other query
     * parameter, so the state, the project id and the code the console adds to the return address
     * would never arrive. Joomla shows the view only to the admin who has opened this plugin for
     * editing, which is the admin who pressed Connect.
     */
    public static function settingsUrl(): string
    {
        $extensionId = ConnectionStore::extensionId();

        return $extensionId > 0
            ? 'index.php?option=com_plugins&view=plugin&layout=edit&extension_id=' . $extensionId
            : '';
    }

    /**
     * The address PaymentHood posts the shop's events to, for both apps: VirtueMart's notify task, which goes to every
     * payment plugin, marked as this plugin's (EVENTS_PARAM). It names no order and no payment method: an event names its
     * payment, and the payment its order.
     *
     * @param string $siteUrl The site's public address (siteUrl())
     */
    public static function eventsUrl(string $siteUrl): string
    {
        return $siteUrl . 'index.php?option=com_virtuemart&view=vmplg&task=notify&tmpl=component&' . self::EVENTS_PARAM . '=1';
    }

    /**
     * The site's public address (its root, with a trailing slash) for an address a buyer or PaymentHood is given: Joomla's
     * Live Site where it is an https:// address, else the one the connect fixed (the site's address as the admin's request
     * that started the connect had it) where that is one. Never the host a request names, which a visitor chooses. ''
     * where neither is (whyNoSiteUrl() says why): no payment starts, and no shop is subscribed to its events.
     */
    public static function siteUrl(array $connection): string
    {
        $liveSite = self::liveSite();

        if ($liveSite !== '') {
            return $liveSite;
        }

        $fixed = (string) ($connection['site_url'] ?? '');

        return self::isHttpsUrl($fixed) ? rtrim($fixed, '/') . '/' : '';
    }

    /** Why siteUrl() is '', for the log. */
    public static function whyNoSiteUrl(array $connection): string
    {
        $fixed = (string) ($connection['site_url'] ?? '');

        return ($fixed === ''
            ? 'the site\'s public address is not known (Joomla has no https:// Live Site, and no connect fixed one)'
            : 'the site\'s address the connect fixed, ' . $fixed . ', is no https:// address, and Joomla has no https:// Live Site')
            . ': set Joomla\'s Live Site to the site\'s https:// address, or Force HTTPS, and connect again';
    }

    /**
     * Joomla's Live Site ($live_site in configuration.php), with a trailing slash, where it is an https:// address with a
     * host; '' where it is not set, or is not one.
     */
    private static function liveSite(): string
    {
        $liveSite = trim((string) Factory::getApplication()->get('live_site', ''));

        return self::isHttpsUrl($liveSite) ? rtrim($liveSite, '/') . '/' : '';
    }

    /** Whether an address is an absolute https:// one, with a host. */
    private static function isHttpsUrl(string $url): bool
    {
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https' && (string) parse_url($url, PHP_URL_HOST) !== '';
    }

    /** An app's kind, as the settings name it. */
    private static function modeName(string $mode): string
    {
        return Text::_($mode === 'sandbox' ? 'PLG_VMPAYMENT_PAYMENTHOOD_SANDBOX' : 'PLG_VMPAYMENT_PAYMENTHOOD_LIVE');
    }

    // ── Retiring a connection the shop forgets ───────────────────────────────

    /**
     * For each key of version 2 of a connection the shop is about to forget (the stored one at a disconnect, the one a
     * connect replaced), whatever slot it sits in: its shop's event subscription is ended, so PaymentHood stops posting
     * events the shop no longer takes, and then the key is retired, so it does not stay valid at PaymentHood once the shop
     * no longer has it. Anything else in a slot (a token of version 1, a key of no known mode or form) is sent nowhere.
     * Every key's mode and form are settled before the first call.
     *
     * @param array  $credentials The connection forgotten, as ConnectionStore::read()'s 'credentials', read once
     * @param array  $next        The connection that replaced it, [] for none. A shop it subscribes is not ended (its new
     *                            subscription replaces the old one; ending it would drop its events), and a key of it is
     *                            never retired.
     * @param string $stage       The log's stage
     * @return array A warning for each shop's events and each key PaymentHood did not confirm ended or retired
     */
    private static function retireConnection(array $credentials, array $next, string $stage): array
    {
        $slots = [];

        foreach (['sandbox', 'live'] as $slot) {
            $key   = (string) ($credentials[$slot]['token'] ?? '');
            $appId = (string) ($credentials[$slot]['app_id'] ?? '');
            $mode  = ApiClient::keyMode($key);

            if ($mode === '') {
                if ($key !== '') {
                    PaymentHelper::log('Key not sent | slot=' . $slot . ' appId=' . $appId . ' status=none reason=not_a_v2_key', 'info', $stage);
                }

                continue;
            }

            $slots[] = ['key' => $key, 'mode' => $mode, 'appId' => $appId, 'shopId' => (string) ($credentials[$slot]['shop_id'] ?? '')];
        }

        $warnings = [];

        foreach ($slots as $slot) {
            $api   = new ApiClient($slot['appId'], $slot['key'], [PaymentHelper::class, 'log']);
            $where = 'env=' . $slot['mode'] . ' appId=' . $slot['appId'];

            if (self::subscribes($next, $slot['appId'], $slot['shopId'])) {
                PaymentHelper::log('Events kept | ' . $where . ' status=none reason=subscribed_again', 'info', $stage);
            } elseif (!self::endEvents($api, $slot['appId'], $slot['shopId'], $where, $stage)) {
                $warnings[] = self::warning('PLG_VMPAYMENT_PAYMENTHOOD_DISCONNECT_EVENTS_NOT_STOPPED', $slot['mode'], $slot['appId'], $slot['shopId']);
            }

            if ($next !== [] && in_array($slot['key'], [(string) ($next['live_token'] ?? ''), (string) ($next['sandbox_token'] ?? '')], true)) {
                PaymentHelper::log('Key kept | ' . $where . ' status=none reason=held_by_the_new_connection', 'info', $stage);
            } elseif (!self::retireKey($api, $where, $stage)) {
                $warnings[] = self::warning('PLG_VMPAYMENT_PAYMENTHOOD_DISCONNECT_KEY_NOT_RETIRED', $slot['mode'], $slot['appId'], $slot['shopId']);
            }
        }

        return $warnings;
    }

    /** Whether $connection (a connection being stored, [] for none) subscribes the shop of that app and id to its events. */
    private static function subscribes(array $connection, string $appId, string $shopId): bool
    {
        foreach (['live', 'sandbox'] as $mode) {
            if ($connection !== [] && $appId !== '' && $shopId !== ''
                && strcasecmp($appId, (string) ($connection[$mode . '_app_id'] ?? '')) === 0
                && strcasecmp($shopId, (string) ($connection[$mode . '_shop_id'] ?? '')) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * End a shop's events: whether PaymentHood confirmed it (200). Not asked where the app or the shop is not known. One log
     * line either way: the status and the plugin's own reason, nothing PaymentHood or the transport said.
     */
    private static function endEvents(ApiClient $api, string $appId, string $shopId, string $where, string $stage): bool
    {
        if ($appId === '' || $shopId === '') {
            PaymentHelper::log('Events not ended | ' . $where . ' status=none reason=' . ($appId === '' ? 'no_app_id' : 'no_shop_id'), 'warning', $stage);

            return false;
        }

        try {
            $status = $api->endEventSubscription($shopId)['status'];
        } catch (\Throwable $e) {
            self::logFailure($stage, 'Ending the event subscription failed unexpectedly', $e);
            $status = 0;
        }

        if ($status === 200) {
            PaymentHelper::log('Events ended | ' . $where . ' status=200 reason=ended', 'info', $stage);

            return true;
        }

        PaymentHelper::log('Events not ended | ' . $where . ' status=' . $status . ' reason=' . self::failureReason($status), 'warning', $stage);

        return false;
    }

    /**
     * Retire a key at PaymentHood: whether it confirmed it (204). One log line either way, with the app's id: the status and
     * the plugin's own reason, nothing PaymentHood or the transport said.
     */
    private static function retireKey(ApiClient $api, string $where, string $stage): bool
    {
        try {
            $status = $api->retireKey()['status'];
        } catch (\Throwable $e) {
            self::logFailure($stage, 'Retiring the key failed unexpectedly', $e);
            $status = 0;
        }

        if ($status === 204) {
            PaymentHelper::log('Key retired | ' . $where . ' status=204 reason=retired', 'info', $stage);

            return true;
        }

        PaymentHelper::log('Key not retired | ' . $where . ' status=' . $status . ' reason=' . self::failureReason($status), 'warning', $stage);

        return false;
    }

    /** The plugin's own word for a call of the retire routine that was not confirmed, by its status alone. */
    private static function failureReason(int $status): string
    {
        if ($status === 0) {
            return 'unreachable';
        }

        return $status === 401 || $status === 403 ? 'refused' : 'unexpected_status';
    }

    /** A result (result()'s form) with the warnings of keys not retired after its own messages. */
    private static function withWarnings(array $result, array $warnings): array
    {
        $result['messages'] = array_merge($result['messages'], $warnings);

        return $result;
    }

    /**
     * The admin's warning of a key, or of a shop's events, PaymentHood did not confirm retired or ended, as HTML (Joomla
     * shows a message as it is), in the words the five plugins share, named by the key's own mode. It links the shop on the
     * console, where either is done by hand, or the console's apps where the app or the shop is not known; it says nothing
     * of PaymentHood's answer.
     */
    private static function warning(string $textKey, string $mode, string $appId, string $shopId): array
    {
        $page = $appId !== '' && $shopId !== ''
            ? ApiClient::CONSOLE_URL . '/apps/' . rawurlencode($appId) . '/shops/' . rawurlencode($shopId)
            : ApiClient::CONSOLE_URL . '/apps';
        $link = '<a href="' . htmlspecialchars($page, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">'
            . htmlspecialchars(Text::_('PLG_VMPAYMENT_PAYMENTHOOD_DISCONNECT_SHOP_PAGE'), ENT_QUOTES, 'UTF-8') . '</a>';

        return [
            'type' => 'warning',
            'text' => sprintf(
                htmlspecialchars(Text::_($textKey), ENT_QUOTES, 'UTF-8'),
                htmlspecialchars(self::modeName($mode), ENT_QUOTES, 'UTF-8'),
                $link
            ),
        ];
    }

    // ── Who may run this ─────────────────────────────────────────────────────

    /**
     * Why the current request may not change the connection, or '' when it may: the administrator
     * client, a logged-in user who may manage and edit plugins and, for an action that changes
     * something by itself, a POST that carries Joomla's form token.
     */
    private function refusal(bool $requireFormToken): string
    {
        $app = Factory::getApplication();

        if (!$app->isClient('administrator')) {
            PaymentHelper::log('Connect request refused: not the administrator', 'warning', 'connect.guard');
            return 'You are not allowed to change this plugin\'s connection.';
        }

        $user = $app->getIdentity();

        if (!$user || $user->guest || (int) $user->id < 1
            || !$user->authorise('core.manage', 'com_plugins')
            || !$user->authorise('core.edit', 'com_plugins')) {
            PaymentHelper::log('Connect request refused: no logged-in user with the right to edit plugins', 'warning', 'connect.guard');
            return 'You are not allowed to change this plugin\'s connection.';
        }

        if ($requireFormToken && ($app->getInput()->getMethod() !== 'POST' || !Session::checkToken('post'))) {
            PaymentHelper::log('Connect request refused: no valid form token | user=' . (int) $user->id, 'warning', 'connect.guard');
            return 'The request could not be confirmed. Reload the page and try again.';
        }

        return '';
    }

    // ── The pending connect ──────────────────────────────────────────────────

    /**
     * The pending connect of this session (state, codeVerifier, userId, created, siteUrl), or null.
     */
    private function readPending(): ?array
    {
        $raw = Factory::getApplication()->getSession()->get(self::SESSION_KEY, '');

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $pending = json_decode($raw, true);

        if (!is_array($pending)
            || !is_string($pending['state'] ?? null) || $pending['state'] === ''
            || !is_string($pending['codeVerifier'] ?? null) || $pending['codeVerifier'] === ''
            || !is_int($pending['userId'] ?? null)
            || !is_int($pending['created'] ?? null)
            || !is_string($pending['siteUrl'] ?? null) || !in_array(strtolower((string) parse_url($pending['siteUrl'], PHP_URL_SCHEME)), ['http', 'https'], true)
            || (string) parse_url($pending['siteUrl'], PHP_URL_HOST) === '') {
            return null;
        }

        return $pending;
    }

    private function clearPending(): void
    {
        Factory::getApplication()->getSession()->remove(self::SESSION_KEY);
    }

    // ── The answer of POST /api/projects/{projectId}/connections ─────────────

    /**
     * The connection an answer holds, in ConnectionStore's keys (without the events' Bearer tokens),
     * or null unless the answer is whole: the project that was asked for, and exactly one live app
     * and one sandbox app, of two ids, each with its id, its shop's id, its shop's key of the merchant API
     * version 2 (ph_live_... for the live app, ph_sandbox_... for the sandbox app) and the secret its
     * shop's events are signed with. An answer of version 1's tokens is no whole answer: the shop
     * makes no call with one.
     */
    private static function readAnswer($data, string $projectId): ?array
    {
        if (!is_array($data)) {
            return null;
        }

        $answerProjectId = $data['projectId'] ?? null;
        $projectName     = $data['projectName'] ?? null;
        $apps            = $data['apps'] ?? null;

        if (!is_string($answerProjectId) || !self::isGuid($answerProjectId) || strcasecmp($answerProjectId, $projectId) !== 0) {
            return null;
        }

        if (!is_string($projectName) || !is_array($apps)) {
            return null;
        }

        $connection = [
            'project_id'   => $answerProjectId,
            'project_name' => $projectName,
        ];

        // Every app must be whole, no two of one kind, and in the end one of each kind.
        foreach ($apps as $app) {
            if (!is_array($app) || !is_bool($app['isSandbox'] ?? null)) {
                return null;
            }

            $prefix        = $app['isSandbox'] ? 'sandbox_' : 'live_';
            $appId         = $app['appId'] ?? null;
            $shopId        = $app['shopId'] ?? null;
            $key           = $app['apiKey'] ?? null;
            $signingSecret = $app['webhookSigningSecret'] ?? null;

            if (isset($connection[$prefix . 'app_id'])) {
                return null;
            }

            if (!is_string($appId) || !self::isToken($appId)
                || !is_string($shopId) || !self::isGuid($shopId)
                || !is_string($key) || !self::isToken($key) || strncmp($key, 'ph_' . $prefix, strlen('ph_' . $prefix)) !== 0
                || !is_string($signingSecret) || !self::isToken($signingSecret)) {
                return null;
            }

            $connection[$prefix . 'app_id']                 = $appId;
            $connection[$prefix . 'token']                  = $key;
            $connection[$prefix . 'shop_id']                = $shopId;
            $connection[$prefix . 'webhook_signing_secret'] = $signingSecret;
        }

        // Two apps, never one under both kinds: an event's app is found by its kind, and its id names it to PaymentHood.
        return isset($connection['live_app_id'], $connection['sandbox_app_id'])
            && strcasecmp($connection['live_app_id'], $connection['sandbox_app_id']) !== 0 ? $connection : null;
    }

    /**
     * What to tell the admin when PaymentHood did not answer 200.
     */
    private static function exchangeFailureMessage(array $answer): string
    {
        switch ($answer['code']) {
            case 401:
                return 'Paymenthood\'s authorization ran out before it was used: it lives one minute. Press Connect to try again.';

            case 403:
                return 'PaymentHood refused the connection: the authorization was not made for this shop\'s request, '
                    . 'or is for another project. Nothing was changed.';

            case 409:
                return htmlspecialchars(Text::_('PLG_VMPAYMENT_PAYMENTHOOD_CONNECT_CODE_USED'), ENT_QUOTES, 'UTF-8');

            case 400:
                if (self::isProjectClosed($answer['data'])) {
                    return 'This project is closed. Press Connect and choose another project.';
                }
                break;
        }

        return 'PaymentHood could not be reached, or it refused the request. Nothing was changed. Press Connect to try again.';
    }

    private static function isProjectClosed($data): bool
    {
        if (!is_array($data)) {
            return false;
        }

        foreach (['typeName', 'TypeName', 'typeFullName', 'TypeFullName'] as $key) {
            if (is_string($data[$key] ?? null) && str_ends_with($data[$key], 'ProjectClosedException')) {
                return true;
            }
        }

        return false;
    }

    // ── Small helpers ────────────────────────────────────────────────────────

    /**
     * https, or http on the computer itself (localhost, 127.0.0.1) where a shop is being built.
     */
    private static function isAllowedReturnUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host   = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === '') {
            return false;
        }

        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true);
    }

    private static function isGuid(string $value): bool
    {
        return preg_match('/^[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $value) === 1;
    }

    /**
     * A non-empty value of visible ASCII characters: what a code, a key or an app id is. It goes into
     * an Authorization header or an address, where a space or a line break has no place.
     */
    private static function isToken(string $value): bool
    {
        return strlen($value) <= 8192 && preg_match('/^[\x21-\x7E]+$/D', $value) === 1;
    }

    /** How a stored connection's project is named to the admin: by its name, or by its id when it has none */
    private static function projectLabel(array $connection): string
    {
        return $connection['project_name'] !== '' ? $connection['project_name'] : $connection['project_id'];
    }

    /** base64url without padding */
    /**
     * The shop's currency, its vendor's (VirtueMart's main vendor), as its ISO 4217 code in capitals; '' where it can't be
     * read. VirtueMart's classes are loaded as its own extensions load them, where the request has not.
     */
    public static function shopCurrency(): string
    {
        try {
            $config = defined('JPATH_ADMINISTRATOR') ? JPATH_ADMINISTRATOR . '/components/com_virtuemart/helpers/config.php' : '';
            if ((!class_exists('VmModel') || !class_exists('shopFunctions')) && $config !== '' && is_file($config)) {
                require_once $config;
                \VmConfig::loadConfig();
            }

            if (!class_exists('VmModel') || !class_exists('shopFunctions')) {
                return '';
            }

            $vendor = \VmModel::getModel('vendor')->getVendor(1);
            $code   = \shopFunctions::getCurrencyByID((int) ($vendor->vendor_currency ?? 0), 'currency_code_3');
        } catch (\Throwable $e) {
            return '';
        }

        // a code that is no text is none
        $code = is_string($code) ? strtoupper(trim($code)) : '';

        return preg_match('/^[A-Z]{3}$/D', $code) === 1 ? $code : '';
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function result(string $type, string $text): array
    {
        return ['redirect' => '', 'messages' => [['type' => $type, 'text' => $text]]];
    }

    /**
     * Log an unexpected failure by its class and place alone: its message may quote a request or a
     * statement that holds a code or a key.
     */
    private static function logFailure(string $stage, string $what, \Throwable $e): void
    {
        PaymentHelper::log(
            sprintf('%s | exception=%s at=%s:%d', $what, get_class($e), basename($e->getFile()), $e->getLine()),
            'error',
            $stage
        );
    }
}
