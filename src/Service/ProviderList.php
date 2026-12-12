<?php
/**
 * PaymentHood Provider List
 *
 * Every provider PaymentHood offers (GET /v1/providers: each one's word, name and logos), kept an hour in the site's own
 * Joomla cache, as long as PaymentHood says a store may keep it: the settings' grid shows it, and an order's comment names a
 * payment's provider by it. Never a file of the system's temp folder, which other sites of a shared server may share and
 * write. Only a list that shows a logo is kept the hour: one read while PaymentHood sent no logos would show an empty grid
 * for as long. A read that failed, or gave such a list, is kept a minute, so the events of the shop's payments, each a
 * request of its own, do not ask again each time. A cache that fails in any way leaves things as they would be without
 * one. (2.2 kept the console API's list, of other fields, under another key, which is not read.)
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Service;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

final class ProviderList
{
    /** Where the list is kept in Joomla's cache */
    const CACHE_GROUP = 'plg_vmpayment_paymenthood';
    const CACHE_ID    = 'providers';

    /** Minutes the list is kept */
    const LIFETIME = 60;

    /** Where a read that failed, or gave no logo, is kept, with its time, and the seconds it is kept */
    const FAILED_ID      = 'providers_failed';
    const FAILED_SECONDS = 60;

    /**
     * The list: as kept, else read from PaymentHood, and kept an hour where it shows a logo, else a minute; [] where it
     * can't be read.
     *
     * @param callable|null $logger fn(string $message, string $level, string $stage), PaymentHelper::log's
     * @param bool          $quick  Whether a read waits as briefly as a read an order waits on (an event's, a buyer's return)
     */
    public static function read(?callable $logger = null, bool $quick = false): array
    {
        $cache = null;

        try {
            $cache = Factory::getCache(self::CACHE_GROUP, 'output');
            $cache->setCaching(true);
            $cache->setLifeTime(self::LIFETIME);

            $kept = $cache->get(self::CACHE_ID);
            $kept = is_string($kept) ? json_decode($kept, true) : null;

            if (is_array($kept) && self::hasLogo($kept)) {
                return $kept;
            }

            // a read that failed within the minute: as it gave, with no read again
            $failed = $cache->get(self::FAILED_ID);
            $failed = is_string($failed) ? json_decode($failed, true) : null;
            $age    = is_array($failed) && is_int($failed['at'] ?? null) ? time() - $failed['at'] : -1;

            if ($age >= 0 && $age < self::FAILED_SECONDS && is_array($failed['providers'] ?? null)) {
                return $failed['providers'];
            }
        } catch (\Throwable $e) {
            $cache = null;
        }

        $client    = new ApiClient('', '', $logger);
        $providers = $quick ? $client->fetchProviders(ApiClient::READ_CONNECT_TIMEOUT, ApiClient::READ_TIMEOUT) : $client->fetchProviders();

        if ($cache !== null) {
            try {
                if (self::hasLogo($providers)) {
                    $cache->store((string) json_encode($providers, JSON_UNESCAPED_SLASHES), self::CACHE_ID);
                } else {
                    $cache->store((string) json_encode(['at' => time(), 'providers' => $providers], JSON_UNESCAPED_SLASHES), self::FAILED_ID);
                }
            } catch (\Throwable $e) {
                // A cache that can't be written costs a read the next time, nothing more.
            }
        }

        return $providers;
    }

    /** The name of the provider of this word in the list, as it writes it ("Stripe" of "stripe"), or the word where it names none. */
    public static function nameOf(string $type, array $providers): string
    {
        foreach ($providers as $provider) {
            if (is_array($provider) && ($provider['type'] ?? null) === $type && is_string($provider['name'] ?? null) && $provider['name'] !== '') {
                return $provider['name'];
            }
        }

        return $type;
    }

    /** Whether a list has a provider with a logo that may be shown: the grid shows a provider by its logo alone. */
    public static function hasLogo(array $providers): bool
    {
        foreach ($providers as $provider) {
            if (is_array($provider) && (self::isSafeLogo($provider['logo'] ?? null) || self::isSafeLogo($provider['darkLogo'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a logo's address may be shown: an https:// or data:image/ one alone. */
    public static function isSafeLogo($url): bool
    {
        return is_string($url) && (strpos($url, 'https://') === 0 || strpos($url, 'data:image/') === 0);
    }
}
