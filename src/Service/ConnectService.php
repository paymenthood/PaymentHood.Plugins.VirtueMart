<?php
/**
 * Paymenthood Connect Service
 *
 * Connects the shop to the Paymenthood project its admin chooses on Paymenthood's console, and
 * disconnects it. A project is one live app and one sandbox app; the shop is connected to exactly one.
 *
 *   start()      An admin pressed Connect. A state and a secret (the code verifier) are made and kept
 *                in the admin's session as the pending connect; the browser goes to the console with
 *                the return address and the secret's hash (the code challenge).
 *   complete()   The console sent the browser back with a project id and a one-minute code. The
 *                pending connect is checked and used up, the code and the secret are traded for the
 *                project's two apps, and the answer is stored whole or not at all.
 *   disconnect() An admin pressed Disconnect. The stored connection is removed.
 *
 * Paymenthood gives keys only to the party that shows the secret behind the challenge a code was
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
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;

class ConnectService
{
    const PANEL_URL           = 'https://console.paymenthood.com';
    const PAYMENT_APP_API_URL = 'https://console-api.paymenthood.com';
    const PAYMENT_API_URL     = 'https://merchant-api.paymenthood.com';

    /** Query parameter of the return address that carries the pending connect's state */
    const STATE_PARAM = 'paymenthood_state';

    /** Where the pending connect is kept in the admin's session */
    const SESSION_KEY = 'plg_vmpayment_paymenthood_pending_connect';

    /** Seconds a pending connect may wait for the console's answer */
    const PENDING_LIFETIME = 900;

    /**
     * Start a connect. Call it only for an admin's own request to connect: a POST with Joomla's form
     * token, which is checked here (and is not what goes to Paymenthood: the state is made here).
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
                    'Paymenthood can be connected only when the shop\'s administrator is opened over https:// '
                    . '(http:// is accepted on localhost and 127.0.0.1 alone). Behind a proxy or a tunnel, '
                    . 'set Joomla\'s "Force HTTPS" so that the site knows its https:// address.'
                );
            }

            $state         = bin2hex(random_bytes(32));
            $codeVerifier  = self::base64Url(random_bytes(32));
            $codeChallenge = self::base64Url(hash('sha256', $codeVerifier, true));

            // The pending connect: one at a time, so a new start replaces an older one. It stays on
            // the server, in the session of the admin who started it.
            $app    = Factory::getApplication();
            $userId = (int) $app->getIdentity()->id;

            $app->getSession()->set(self::SESSION_KEY, json_encode([
                'state'        => $state,
                'codeVerifier' => $codeVerifier,
                'userId'       => $userId,
                'created'      => time(),
            ]));

            PaymentHelper::log('Connect started | user=' . $userId, 'info', 'connect.start');

            return [
                'redirect' => self::PANEL_URL . '/connect'
                    . '?returnUrl=' . rawurlencode($returnUrl . '&' . self::STATE_PARAM . '=' . $state)
                    . '&codeChallenge=' . $codeChallenge,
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
     * Then the pending connect is used up, and only after that Paymenthood is called.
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
                return self::result('notice', 'Connecting to Paymenthood was cancelled. Nothing was changed.');
            }

            // 4. The project id and the authorization code.
            if (!self::isGuid($projectId) || !self::isToken($authorizationCode)) {
                $this->clearPending();
                PaymentHelper::log('Connect callback refused: no valid project id or code | user=' . $userId, 'warning', 'connect.callback');
                return self::result('error', 'Paymenthood\'s answer was incomplete. Nothing was changed. Press Connect to try again.');
            }

            // Use the pending connect up before the server is called.
            $codeVerifier = $pending['codeVerifier'];
            $this->clearPending();

            $client = new ApiClient(self::PAYMENT_APP_API_URL, self::PAYMENT_API_URL, '', '', [PaymentHelper::class, 'log']);
            $answer = $client->createConnection($projectId, $authorizationCode, $codeVerifier);

            if ($answer['code'] !== 200) {
                PaymentHelper::log(
                    sprintf('Connect refused by Paymenthood - nothing stored | projectId=%s http=%d', $projectId, $answer['code']),
                    'warning',
                    'connect.exchange'
                );
                return self::result('error', self::exchangeFailureMessage($answer));
            }

            $connection = self::readAnswer($answer['data'], $projectId);

            if ($connection === null) {
                PaymentHelper::log('Connect answer incomplete - nothing stored | projectId=' . $projectId, 'error', 'connect.exchange');
                return self::result('error', 'Paymenthood\'s answer was not understood. Nothing was changed. Press Connect to try again.');
            }

            // The Bearer token each app's webhooks will carry: a new one at every connect, so none is
            // carried over from the project that was connected before.
            $connection['live_webhook_secret']    = bin2hex(random_bytes(32));
            $connection['sandbox_webhook_secret'] = bin2hex(random_bytes(32));

            // All together and only now, in place of whatever was connected before.
            $previous = ConnectionStore::load();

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

            // The admin is told what the connect did to a connection that was there before.
            $text = 'Connected to project "' . htmlspecialchars(self::projectLabel($connection), ENT_QUOTES, 'UTF-8') . '".';

            if ($previous !== [] && strcasecmp($previous['project_id'], $connection['project_id']) === 0) {
                $text .= ' It was connected to this project before; its keys were replaced with new ones.';
            } elseif ($previous !== []) {
                $text .= ' This replaced the connection to project "'
                    . htmlspecialchars(self::projectLabel($previous), ENT_QUOTES, 'UTF-8') . '".';
            }

            $messages = [['type' => 'message', 'text' => $text]];

            // Register the webhook Bearer token with each app, with the app's own key. The connection
            // is stored by now: whatever goes wrong here is a warning beside it, never "not connected".
            foreach (['sandbox', 'live'] as $mode) {
                try {
                    $api = new ApiClient(
                        self::PAYMENT_APP_API_URL,
                        self::PAYMENT_API_URL,
                        $connection[$mode . '_app_id'],
                        $connection[$mode . '_token'],
                        [PaymentHelper::class, 'log']
                    );
                    $ok = $api->registerWebhookSecret($connection[$mode . '_webhook_secret']);
                } catch (\Throwable $e) {
                    self::logFailure('connect.webhook', 'Webhook registration failed unexpectedly', $e);
                    $ok = false;
                }

                PaymentHelper::log('Webhook secret registered | env=' . $mode . ' ok=' . ($ok ? 1 : 0), $ok ? 'info' : 'warning', 'connect.webhook');

                if (!$ok) {
                    $messages[] = [
                        'type' => 'warning',
                        'text' => 'The webhook of the ' . $mode . ' app could not be registered, so its payments are confirmed only '
                            . 'when the buyer returns to the shop. Press "Connect to another project" and choose the same project to try again.',
                    ];
                }
            }

            return ['redirect' => '', 'messages' => $messages];
        } catch (\Throwable $e) {
            $this->clearPending();
            self::logFailure('connect.error', 'Connect failed unexpectedly', $e);
            return self::result('error', 'Connecting failed unexpectedly. See the Paymenthood log for details.');
        }
    }

    /**
     * Disconnect the shop: remove the stored project, both app ids, both API keys and all webhook
     * secrets. Call it only for an admin's own request: a POST with Joomla's form token, checked here.
     *
     * @return array As start(), with 'redirect' always ''
     */
    public function disconnect(): array
    {
        $refusal = $this->refusal(true);

        if ($refusal !== '') {
            return self::result('error', $refusal);
        }

        try {
            $userId  = (int) Factory::getApplication()->getIdentity()->id;
            $current = ConnectionStore::load();

            // A connect that is still waiting for the console must not bring a connection back.
            $this->clearPending();

            if (!ConnectionStore::clear()) {
                PaymentHelper::log('Disconnect failed: the connection could not be removed | user=' . $userId, 'error', 'connect.disconnect');
                return self::result('error', 'The connection could not be removed. Please try again.');
            }

            PaymentHelper::log(
                sprintf('Disconnected | projectId=%s user=%d', $current['project_id'] ?? '(none)', $userId),
                'info',
                'connect.disconnect'
            );

            return self::result('message', 'Disconnected from Paymenthood. The shop takes no Paymenthood payments until it is connected again.');
        } catch (\Throwable $e) {
            self::logFailure('connect.disconnect', 'Disconnect failed unexpectedly', $e);
            return self::result('error', 'Disconnecting failed unexpectedly. See the Paymenthood log for details.');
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
     * The pending connect of this session (state, codeVerifier, userId, created), or null.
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
            || !is_int($pending['created'] ?? null)) {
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
     * The connection an answer holds, in ConnectionStore's keys (without the webhook Bearer tokens),
     * or null unless the answer is whole: the project that was asked for, and exactly one live app
     * and one sandbox app, each with an app id and an API key.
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
            $token         = $app['authorizationCode'] ?? null;
            $signingSecret = $app['webhookSigningSecret'] ?? '';

            if (isset($connection[$prefix . 'app_id'])) {
                return null;
            }

            if (!is_string($appId) || !self::isToken($appId) || !is_string($token) || !self::isToken($token) || !is_string($signingSecret)) {
                return null;
            }

            $connection[$prefix . 'app_id']                 = $appId;
            $connection[$prefix . 'token']                  = $token;
            $connection[$prefix . 'webhook_signing_secret'] = $signingSecret;
        }

        return isset($connection['live_app_id'], $connection['sandbox_app_id']) ? $connection : null;
    }

    /**
     * What to tell the admin when Paymenthood did not answer 200.
     */
    private static function exchangeFailureMessage(array $answer): string
    {
        switch ($answer['code']) {
            case 401:
                return 'Paymenthood\'s authorization ran out before it was used: it lives one minute. Press Connect to try again.';

            case 403:
                return 'Paymenthood refused the connection: the authorization was not made for this shop\'s request, '
                    . 'or is for another project. Nothing was changed.';

            case 400:
                if (self::isProjectClosed($answer['data'])) {
                    return 'This project is closed. Press Connect and choose another project.';
                }
                break;
        }

        return 'Paymenthood could not be reached, or it refused the request. Nothing was changed. Press Connect to try again.';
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
