<?php
/**
 * Paymenthood Connection Store
 *
 * Where the shop's connection to a Paymenthood license is kept: the license, and for its live app and
 * its sandbox app the app id, the API key and the webhook secrets. It is one JSON value in the plugin's
 * own row of #__extensions, in the custom_data column, written whole or not at all.
 *
 * It is NOT in the params column, on purpose. The params are the settings form: Joomla prints every
 * field of that form into the admin page, takes it back on Save, and rewrites the whole column from
 * what was posted. A key kept there survives a Save only as a hidden form field, which puts it into
 * the page's HTML and lets the browser send it back. custom_data is no field of any form: Joomla's
 * Save loads the row, binds the form's fields and stores the row again, so it stays as it was.
 *
 * Versions up to 2.0.13 did keep the connection in the params. load() carries such a connection over
 * to custom_data the first time it runs after an update, so an updated shop stays connected.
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
     *   *_token                  the app's API key
     *   *_webhook_secret         the Bearer token the plugin registers with the app, and checks on each webhook
     *   *_webhook_signing_secret the secret Paymenthood signs the app's webhooks with, whose signature the plugin
     *                            checks on each webhook (Helper\WebhookSignature)
     */
    const KEYS = [
        'license_id',
        'license_name',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
        'live_webhook_signing_secret',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
        'sandbox_webhook_signing_secret',
    ];

    /** The values no connection is without. A stored value that lacks one of them is no connection. */
    const REQUIRED_KEYS = [
        'license_id',
        'live_app_id',
        'live_token',
        'sandbox_app_id',
        'sandbox_token',
    ];

    /**
     * Fields of the settings form in which versions up to 2.0.13 kept the connection. A connection is
     * whole only with all seven. load() carries a whole one over and then removes the fields from
     * the params; nothing else reads them.
     */
    const LEGACY_PARAMS = [
        'license_id',
        'sandbox_app_id',
        'sandbox_token',
        'sandbox_webhook_secret',
        'live_app_id',
        'live_token',
        'live_webhook_secret',
    ];

    /** custom_data is a TEXT column (65,535 bytes); a value that could not fit is not written at all. */
    const MAX_LENGTH = 60000;

    /**
     * The shop's connection, with every key of KEYS as a string, or [] when the shop is not connected.
     *
     * It also finishes an update from a version that kept the connection in the params: see
     * carryOverLegacy(). That happens once, at the first request that asks for the connection.
     */
    public static function load(): array
    {
        try {
            $row = self::readRow();
        } catch (\Throwable $e) {
            PaymentHelper::logThrowable('connection.read', $e);
            return [];
        }

        if ($row === null) {
            return [];
        }

        $customData = (string) ($row['custom_data'] ?? '');
        $connection = self::decode($customData);
        $legacy     = self::legacyValues((string) ($row['params'] ?? ''));

        return $legacy === [] ? $connection : self::carryOverLegacy($legacy, $connection, $customData);
    }

    /**
     * Store a connection in place of whatever was stored before. All of it or nothing:
     * returns false, and leaves the stored connection as it was, when a required value is missing.
     */
    public static function save(array $connection): bool
    {
        $json = self::encode($connection);

        if ($json === null || !self::write($json)) {
            return false;
        }

        // An older version's fields, should any still be there, are of the connection this one replaced.
        self::removeLegacyParams();

        return true;
    }

    /**
     * Remove the stored connection: the license, both app ids, both API keys and all webhook secrets.
     */
    public static function clear(): bool
    {
        // An older version's fields go first: left behind, they would be carried over again by the
        // next load() and undo the disconnect.
        return self::removeLegacyParams() && self::write('');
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

    // ── An older version's connection ────────────────────────────────────────

    /**
     * Deal with the connection fields a version up to 2.0.13 left in the params (the settings form).
     *
     * A whole old connection, while nothing is stored in the new place yet, is carried over: all of
     * it at once into custom_data, and the old fields are removed only after custom_data was read
     * back with it. Its license name was never stored, so it stays empty and the settings show the
     * license id in its place; the signing secrets were never given, so they stay empty too. The
     * webhook Bearer tokens are the ones the apps already send, so nothing has to be registered again.
     * Should the write be refused, the old fields stay for the next request and the shop goes on
     * with them: an update never takes a connected shop offline.
     *
     * Old fields that are no whole connection, and old fields beside a connection that is already
     * stored in the new place, are just removed.
     *
     * @param array  $legacy     The old fields found in the params
     * @param array  $connection The connection stored in the new place, [] when there is none
     * @param string $customData custom_data as it was read with them
     * @return array The connection to use
     */
    private static function carryOverLegacy(array $legacy, array $connection, string $customData): array
    {
        $whole   = $connection === [] ? self::wholeLegacyConnection($legacy) : [];
        $carried = false;

        if ($whole !== []) {
            $json = self::encode($whole);

            // Written only while custom_data is still what was read: a connect that completed in
            // the meantime is never overwritten with the old connection.
            if ($json !== null && self::write($json, $customData)) {
                $connection = $whole;
                $carried    = true;
                PaymentHelper::log(
                    sprintf(
                        'Connection of an older version carried over | licenseId=%s liveAppId=%s sandboxAppId=%s',
                        $whole['license_id'],
                        $whole['live_app_id'],
                        $whole['sandbox_app_id']
                    ),
                    'info',
                    'connection.carryover'
                );
            } else {
                // Either another request has stored a connection in the meantime, and that one
                // stands, or the write was refused.
                $connection = self::readStored();

                if ($connection === []) {
                    PaymentHelper::log(
                        'Connection of an older version could not be carried over - it stays in the params for the next request | licenseId=' . $whole['license_id'],
                        'error',
                        'connection.carryover'
                    );
                    return $whole;
                }
            }
        }

        // Only now do the old fields go.
        if (!self::removeLegacyParams()) {
            PaymentHelper::log('Connection fields of an older version could not be removed from the params', 'warning', 'connection.carryover');
        } elseif (!$carried) {
            PaymentHelper::log(
                'Connection fields of an older version removed from the params | reason=' . ($connection === [] ? 'incomplete' : 'replaced'),
                'info',
                'connection.carryover'
            );
        }

        return $connection;
    }

    /**
     * The old connection fields that the params hold, [] when they hold none.
     */
    private static function legacyValues(string $paramsJson): array
    {
        $params = json_decode($paramsJson, true);

        return is_array($params) ? array_intersect_key($params, array_flip(self::LEGACY_PARAMS)) : [];
    }

    /**
     * The connection that old fields make, in this store's keys, or [] unless all seven are there:
     * the license id, both app ids, both API keys and both webhook Bearer tokens.
     */
    private static function wholeLegacyConnection(array $legacy): array
    {
        foreach (self::LEGACY_PARAMS as $key) {
            if (!is_string($legacy[$key] ?? null) || $legacy[$key] === '') {
                return [];
            }
        }

        return [
            'license_id'                     => $legacy['license_id'],
            'license_name'                   => '',
            'live_app_id'                    => $legacy['live_app_id'],
            'live_token'                     => $legacy['live_token'],
            'live_webhook_secret'            => $legacy['live_webhook_secret'],
            'live_webhook_signing_secret'    => '',
            'sandbox_app_id'                 => $legacy['sandbox_app_id'],
            'sandbox_token'                  => $legacy['sandbox_token'],
            'sandbox_webhook_secret'         => $legacy['sandbox_webhook_secret'],
            'sandbox_webhook_signing_secret' => '',
        ];
    }

    /**
     * Take the old connection fields out of the params. Returns whether the params hold none (any more).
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

            // Only while the params are still what was read: a Save of the settings in the meantime
            // has dropped these fields itself, and its values must not be written over.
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

            return $after !== null && self::legacyValues((string) ($after['params'] ?? '')) === [];
        } catch (\Throwable $e) {
            // The statement's condition holds the old API keys, and a database error may quote its
            // statement: the error's class and place, never its message.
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
     * The connection that custom_data holds right now, [] when it holds none.
     */
    private static function readStored(): array
    {
        try {
            $row = self::readRow();
        } catch (\Throwable $e) {
            return [];
        }

        return self::decode((string) ($row['custom_data'] ?? ''));
    }

    /**
     * Write custom_data in one statement and confirm it by reading it back.
     *
     * @param string      $customData   The value to store
     * @param string|null $onlyIfStored When given: write only while custom_data still is this value
     */
    private static function write(string $customData, ?string $onlyIfStored = null): bool
    {
        try {
            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('custom_data') . ' = ' . $db->quote($customData))
                ->where($db->quoteName('element') . ' = ' . $db->quote('paymenthood'))
                ->where($db->quoteName('type')    . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder')  . ' = ' . $db->quote('vmpayment'));

            if ($onlyIfStored !== null) {
                $query->where($db->quoteName('custom_data') . ' = ' . $db->quote($onlyIfStored));
            }

            $db->setQuery($query);
            $db->execute();

            $stored = self::readRow();

            return $stored !== null && (string) ($stored['custom_data'] ?? '') === $customData;
        } catch (\Throwable $e) {
            // The statement holds the API keys, and a database error may quote its statement:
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
