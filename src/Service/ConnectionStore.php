<?php
/**
 * PaymentHood Connection Store
 *
 * Where the shop's connection to a PaymentHood project is kept: the project, the site's public address the connect fixed,
 * and for its live app and its sandbox app the app id, the key of the app's shop, the shop's id, the secrets of its events
 * and whether the shop was subscribed to them. It is one JSON value in the plugin's own row of #__extensions, in the
 * custom_data column, written whole or not at all.
 *
 * It is NOT in the params column, on purpose. The params are the settings form: Joomla prints every field of that form
 * into the admin page, takes it back on Save, and rewrites the whole column from what was posted. A key kept there
 * survives a Save only as a hidden form field, which puts it into the page's HTML and lets the browser send it back.
 * custom_data is no field of any form: Joomla's Save loads the row, binds the form's fields and stores the row again, so
 * it stays as it was.
 *
 * Tokens of the API the plugin used before 2.2.0 are no connection: a connection made before 2.2.0 (in custom_data, whole
 * or damaged), or the one a version up to 2.0.13 left in the params, is read only to be named as one to connect again
 * (isUsable(), read()['legacy']); nothing is carried over, and a connect or a disconnect removes the params' old values.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;

class ConnectionStore
{
    /**
     * Every value of a stored connection.
     *   site_url                 the site's public address (its root, with a trailing slash) as the admin's request that
     *                            started the connect had it: where Joomla has no https:// Live Site, the buyer's return
     *                            address and the events address are made of it, never of a buyer's request's host
     *   *_token                  the key of the app's shop ("ph_live_..." / "ph_sandbox_..."), or a token of the API before
     *                            it that a connect before 2.2.0 stored, which no call is made with
     *   *_shop_id                the shop the key is of, in its app
     *   *_webhook_secret         the Bearer token the shop's events carry: the plugin sets it with the event subscription
     *                            at the connect, and checks it on each event
     *   *_webhook_signing_secret the secret PaymentHood signs the shop's events with, whose signature the plugin checks on
     *                            each event (Helper\WebhookSignature)
     *   *_events                 '1' when the connect subscribed the shop to its events, '' when that step failed: the
     *                            app takes no payment until the admin connects again, which redoes it
     */
    const KEYS = [
        'project_id',
        'project_name',
        'site_url',
        'live_app_id',
        'live_token',
        'live_shop_id',
        'live_webhook_secret',
        'live_webhook_signing_secret',
        'live_events',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_shop_id',
        'sandbox_webhook_secret',
        'sandbox_webhook_signing_secret',
        'sandbox_events',
    ];

    /**
     * The values no connection is without. A stored value that lacks one of them is no connection. (A connection made
     * before 2.2.0 has no shop ids: it is still read, to be named as one to connect again.)
     */
    const REQUIRED_KEYS = [
        'project_id',
        'live_app_id',
        'live_token',
        'sandbox_app_id',
        'sandbox_token',
    ];

    /** The settings form's fields in which versions up to 2.0.13 kept their connection: tokens of the API before 2.2.0. */
    const LEGACY_PARAMS = [
        'project_id',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
    ];

    /** custom_data is a TEXT column (65,535 bytes); a value that could not fit is not written at all. */
    const MAX_LENGTH = 60000;

    /** clearIfStill()'s outcomes */
    const CLEARED  = 'cleared';
    const REPLACED = 'replaced';
    const FAILED   = 'failed';

    /**
     * The shop's connection, with every key of KEYS as a string, or [] when none is stored (or it could not be read).
     */
    public static function load(): array
    {
        return self::read()['connection'];
    }

    /**
     * The plugin's row read once: the connection as load() gives it, the old connection values a version up to 2.0.13
     * left in the params (non-empty ones; [] for none), and the params themselves (the settings form: sandbox mode).
     *
     * @param bool $strict Whether a failure to read throws (an event answers 500, never "not connected"); else it is
     *                     logged and read as nothing stored
     * @return array ['connection' => array, 'legacy' => array, 'params' => array, 'credentials' => credentials()]
     */
    public static function read(bool $strict = false): array
    {
        try {
            $row = self::readRow();
        } catch (\Throwable $e) {
            if ($strict) {
                throw $e;
            }

            PaymentHelper::logThrowable('connection.read', $e);
            return ['connection' => [], 'legacy' => [], 'params' => [], 'credentials' => self::credentials('')];
        }

        $params = json_decode((string) ($row['params'] ?? ''), true);
        $params = is_array($params) ? $params : [];

        $customData = $row === null ? '' : (string) ($row['custom_data'] ?? '');
        $connection = self::decode($customData);

        return [
            'connection'  => $connection,
            // A stored value that is no whole connection, but still holds a token of before 2.2.0, is one to make again too.
            'legacy'      => self::legacyValues($params) + ($connection === [] ? self::survivingTokens($customData) : []),
            'params'      => $params,
            'credentials' => self::credentials($customData),
        ];
    }

    /**
     * What the stored value holds for each slot, whole connection or not: its token, app id and shop id ('' for one it
     * lacks). A disconnect, and a connect that replaces a connection, retire every shop's key among them where its shop's
     * events come to this site, so a key a damaged value still holds does not stay valid at PaymentHood once the shop forgets
     * it.
     *
     * @return array ['live' => ['token' => string, 'app_id' => string, 'shop_id' => string], 'sandbox' => [...]]
     */
    private static function credentials(string $json): array
    {
        $data        = $json !== '' ? json_decode($json, true) : null;
        $data        = is_array($data) ? $data : [];
        $credentials = [];

        foreach (['live', 'sandbox'] as $slot) {
            foreach (['token', 'app_id', 'shop_id'] as $value) {
                $credentials[$slot][$value] = is_string($data[$slot . '_' . $value] ?? null) ? $data[$slot . '_' . $value] : '';
            }
        }

        return $credentials;
    }

    /** Whether two credentials() describe the same connection: the same keys and app ids in each slot. */
    private static function sameCredentials(array $one, array $other): bool
    {
        foreach (['live', 'sandbox'] as $slot) {
            foreach (['token', 'app_id'] as $value) {
                if (($one[$slot][$value] ?? '') !== ($other[$slot][$value] ?? '')) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Whether credentials() hold no token at all. */
    private static function noCredentials(array $credentials): bool
    {
        return ($credentials['live']['token'] ?? '') === '' && ($credentials['sandbox']['token'] ?? '') === '';
    }

    /**
     * What a stored value that is no whole connection (damaged, or cut short) still holds of one an earlier version made: a
     * token of before 2.2.0 (a live or sandbox token that is no shop's key), with the project and the app ids beside it,
     * for the settings to name as one to connect again. [] where it holds no such token.
     */
    private static function survivingTokens(string $json): array
    {
        $data = $json !== '' ? json_decode($json, true) : null;

        if (!is_array($data)) {
            return [];
        }

        $found = [];

        foreach (['live_token', 'sandbox_token'] as $key) {
            $token = $data[$key] ?? null;

            if (is_string($token) && $token !== '' && !ApiClient::isKey($token)) {
                $found[$key] = $token;
            }
        }

        if ($found === []) {
            return [];
        }

        foreach (['project_id', 'live_app_id', 'sandbox_app_id'] as $key) {
            if (is_string($data[$key] ?? null) && $data[$key] !== '') {
                $found[$key] = $data[$key];
            }
        }

        return $found;
    }

    /**
     * Whether a connection is one the plugin calls PaymentHood with: both apps' ids, both shops' keys (each of its own
     * kind), both events' Bearer tokens and both signing secrets. A connection made before 2.2.0 is not, and no call is
     * made with its tokens.
     */
    public static function isUsable(array $connection): bool
    {
        foreach (['live', 'sandbox'] as $mode) {
            foreach (['_app_id', '_webhook_secret', '_webhook_signing_secret'] as $value) {
                if ((string) ($connection[$mode . $value] ?? '') === '') {
                    return false;
                }
            }

            if (strncmp((string) ($connection[$mode . '_token'] ?? ''), 'ph_' . $mode . '_', strlen('ph_' . $mode . '_')) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the settings name of an old connection in the params: its project and its app ids, nothing else.
     */
    public static function legacyConnection(array $legacy): array
    {
        $connection = array_fill_keys(self::KEYS, '');

        foreach (['project_id', 'live_app_id', 'sandbox_app_id'] as $key) {
            $connection[$key] = (string) ($legacy[$key] ?? '');
        }

        return $connection;
    }

    /**
     * Store a connection in place of whatever was stored before, an old connection of the params included. All of it or
     * nothing: returns false, and leaves the stored connection as it was, when a required value is missing or the old
     * values could not be removed.
     */
    public static function save(array $connection): bool
    {
        $json = self::encode($connection);

        return $json !== null && self::removeLegacyParams() && self::write($json);
    }

    /**
     * Remove the stored connection: the project, both app ids, keys, shop ids and the events' secrets, and an old
     * connection of the params too.
     */
    public static function clear(): bool
    {
        return self::removeLegacyParams() && self::write('');
    }

    /**
     * Remove the stored connection, as clear() does, only where it is still the one $snapshot (credentials(), as read()
     * gave them at a disconnect's start) describes: read again here, from the database, and written only where it is
     * still what was read. A connect that stored a newer connection while the disconnect called PaymentHood keeps it.
     *
     * @return string CLEARED; REPLACED where a newer connection is stored, left as it is; FAILED where it could not be read
     *                or written
     */
    public static function clearIfStill(array $snapshot): string
    {
        try {
            $row = self::readRow();
        } catch (\Throwable $e) {
            PaymentHelper::logThrowable('connection.read', $e);
            return self::FAILED;
        }

        if ($row === null) {
            return self::FAILED;
        }

        $customData = (string) ($row['custom_data'] ?? '');
        $current    = self::credentials($customData);

        // Nothing stored (another disconnect cleared it) is no newer connection.
        if (!self::sameCredentials($current, $snapshot) && !self::noCredentials($current)) {
            return self::REPLACED;
        }

        if (self::removeLegacyParams() && self::write('', $customData)) {
            return self::CLEARED;
        }

        // The write took nothing where a connect stored a newer connection between the read and the write.
        try {
            $after = self::readRow();
        } catch (\Throwable $e) {
            return self::FAILED;
        }

        $credentials = self::credentials((string) ($after['custom_data'] ?? ''));

        return $after !== null && !self::sameCredentials($credentials, $snapshot) && !self::noCredentials($credentials)
            ? self::REPLACED
            : self::FAILED;
    }

    /**
     * The plugin's extension_id in #__extensions, or 0 when its row is not found.
     */
    public static function extensionId(): int
    {
        static $id = null;

        if ($id !== null) {
            return $id;
        }

        try {
            $row = self::readRow();
            $id  = (int) ($row['extension_id'] ?? 0);
        } catch (\Throwable $e) {
            $id = 0;
        }

        return $id;
    }

    // ── An old connection of the params ──────────────────────────────────────

    /** The old connection values that the params hold, the non-empty ones. */
    private static function legacyValues(array $params): array
    {
        return array_filter(
            array_intersect_key($params, array_flip(self::LEGACY_PARAMS)),
            static function ($value): bool {
                return $value !== '' && $value !== null;
            }
        );
    }

    /**
     * Take the old connection fields out of the params, only while the params are still what was read: a Save of the
     * settings in the meantime has dropped them itself, and its values are not written over. Whether none is left.
     */
    private static function removeLegacyParams(): bool
    {
        try {
            $row = self::readRow();

            if ($row === null) {
                return false;
            }

            $paramsJson = (string) ($row['params'] ?? '');
            $params     = json_decode($paramsJson, true);

            if (!is_array($params) || array_intersect_key($params, array_flip(self::LEGACY_PARAMS)) === []) {
                return true;
            }

            $cleaned = array_diff_key($params, array_flip(self::LEGACY_PARAMS));
            $json    = $cleaned === [] ? '{}' : json_encode($cleaned);

            if (!is_string($json)) {
                return false;
            }

            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = ' . $db->quote($json))
                ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
                ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder')  . ' = ' . $db->quote('vmpayment'))
                ->where($db->quoteName('params')  . ' = ' . $db->quote($paramsJson));
            $db->setQuery($query);
            $db->execute();

            $after = self::readRow();

            return $after !== null && array_intersect_key((array) json_decode((string) ($after['params'] ?? ''), true),
                array_flip(self::LEGACY_PARAMS)) === [];
        } catch (\Throwable $e) {
            // The statement's condition holds the old tokens, and a database error may quote its statement: the error's
            // class and place, never its message.
            PaymentHelper::log(
                sprintf('Could not rewrite the params | exception=%s at=%s:%d', get_class($e), basename($e->getFile()), $e->getLine()),
                'error',
                'connection.write'
            );
            return false;
        }
    }

    // ── Reading and writing custom_data ──────────────────────────────────────

    /**
     * The connection as the JSON that is stored, or null unless it is whole: every value a string,
     * none of the required ones empty.
     */
    private static function encode(array $connection): ?string
    {
        $clean = [];

        foreach (self::KEYS as $key) {
            $value = $connection[$key] ?? '';
            if (!is_string($value)) {
                return null;
            }
            $clean[$key] = $value;
        }

        foreach (self::REQUIRED_KEYS as $key) {
            if ($clean[$key] === '') {
                return null;
            }
        }

        $json = json_encode($clean);

        return is_string($json) && strlen($json) <= self::MAX_LENGTH ? $json : null;
    }

    private static function decode(string $json): array
    {
        if ($json === '') {
            return [];
        }

        $data = json_decode($json, true);

        if (!is_array($data)) {
            return [];
        }

        $connection = [];

        foreach (self::KEYS as $key) {
            $value = $data[$key] ?? '';
            if (!is_string($value)) {
                return [];
            }
            $connection[$key] = $value;
        }

        foreach (self::REQUIRED_KEYS as $key) {
            if ($connection[$key] === '') {
                return [];
            }
        }

        return $connection;
    }

    /**
     * Write custom_data in one statement and confirm it by reading it back.
     *
     * @param string|null $expected Where given, the statement writes only while custom_data is still this value
     */
    private static function write(string $customData, ?string $expected = null): bool
    {
        try {
            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('custom_data') . ' = ' . $db->quote($customData))
                ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
                ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder')  . ' = ' . $db->quote('vmpayment'));

            if ($expected !== null) {
                $query->where($db->quoteName('custom_data') . ' = ' . $db->quote($expected));
            }

            $db->setQuery($query);
            $db->execute();

            $stored = self::readRow();

            return $stored !== null && (string) ($stored['custom_data'] ?? '') === $customData;
        } catch (\Throwable $e) {
            // The statement holds the keys, and a database error may quote its statement:
            // the error's class and place, never its message.
            PaymentHelper::log(
                sprintf('Could not write the connection | exception=%s at=%s:%d', get_class($e), basename($e->getFile()), $e->getLine()),
                'error',
                'connection.write'
            );
            return false;
        }
    }

    /**
     * The plugin's row of #__extensions (extension_id, params, custom_data), or null when there is none.
     */
    private static function readRow(): ?array
    {
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['extension_id', 'params', 'custom_data']))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
            ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder')  . ' = ' . $db->quote('vmpayment'));
        $db->setQuery($query);
        $row = $db->loadAssoc();

        return is_array($row) ? $row : null;
    }
}
