<?php
/**
 * PaymentHood Webhook Signature
 *
 * PaymentHood signs every webhook as the Standard Webhooks specification has it: the headers webhook-id,
 * webhook-timestamp and webhook-signature, the last one holding "v1," and the base64 of the HMAC-SHA256 of
 * "{webhook-id}.{webhook-timestamp}.{body}", keyed with the app's signing secret. This checks one.
 *
 * Pure: no I/O, no globals, the clock is passed in. tests/webhook-order-check.php checks it outside Joomla.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

defined('_JEXEC') or die;

final class WebhookSignature
{
    /** How far the signed time may be from the shop's clock, either way, in seconds. */
    const TOLERANCE_SECONDS = 300;

    const VALID          = 'valid';
    const MISSING        = 'missing';
    const MALFORMED      = 'malformed';
    const OUTSIDE_WINDOW = 'outside_window';
    const MISMATCH       = 'mismatch';

    /** The headers by the names the specification gives them, under the keys verify() is called with. */
    const HEADERS = [
        'id'        => 'webhook-id',
        'timestamp' => 'webhook-timestamp',
        'signature' => 'webhook-signature',
    ];

    /**
     * The three headers of a request, null for one it lacks: as PHP puts them into $_SERVER (HTTP_WEBHOOK_ID and so
     * on), and where $_SERVER lacks one, from getallheaders() by its name in any case.
     *
     * @param array $server     $_SERVER
     * @param array $allHeaders What getallheaders() returned, [] where there is no such function
     * @return array ['id' => ?string, 'timestamp' => ?string, 'signature' => ?string]
     */
    public static function readHeaders(array $server, array $allHeaders): array
    {
        $byName = [];
        foreach ($allHeaders as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $byName[strtolower($name)] = $value;
            }
        }

        $headers = [];
        foreach (self::HEADERS as $key => $name) {
            $value = $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;

            $headers[$key] = is_string($value) && $value !== '' ? $value : ($byName[$name] ?? null);
        }

        return $headers;
    }

    /**
     * Whether a webhook is signed with $secret. One of:
     *   VALID          a v1 signature of the header is the one of this secret, id, time and body
     *   MISSING        a header is not there, or empty
     *   MALFORMED      the time is not a number of seconds (digits, at most 12), or the signature header has no v1 entry
     *   OUTSIDE_WINDOW signed more than TOLERANCE_SECONDS before or after $now
     *   MISMATCH       no v1 signature is the one of this secret: another secret signed it (one rotated at the
     *                  console, say), or the id, the time or the body is not what was signed
     *
     * @param string      $secret          The app's signing secret as stored (see key())
     * @param string|null $id              The webhook-id header
     * @param string|null $timestamp       The webhook-timestamp header
     * @param string|null $signature       The webhook-signature header: entries "<version>,<base64>", a space between
     * @param string      $rawBody         The body exactly as read from php://input: decoded and encoded again, JSON
     *                                     changes its bytes and nothing matches
     * @param int         $now             The shop's clock, in Unix seconds
     * @param int|null    $clockDifference Set to $now minus the signed time once that could be read, for the log of
     *                                     an OUTSIDE_WINDOW refusal; null before
     */
    public static function verify(
        string $secret,
        ?string $id,
        ?string $timestamp,
        ?string $signature,
        string $rawBody,
        int $now,
        ?int &$clockDifference = null
    ): string {
        $clockDifference = null;

        if ($id === null || $id === '' || $timestamp === null || $timestamp === '' || $signature === null || trim($signature) === '') {
            return self::MISSING;
        }

        // Entries of other versions are not this check's to read.
        $presented = [];
        foreach (preg_split('/ +/', trim($signature)) as $entry) {
            $parts = explode(',', $entry, 2);
            if (count($parts) === 2 && $parts[0] === 'v1' && $parts[1] !== '') {
                $presented[] = $parts[1];
            }
        }

        if (preg_match('/^[0-9]{1,12}$/D', $timestamp) !== 1 || $presented === []) {
            return self::MALFORMED;
        }

        $clockDifference = $now - (int) $timestamp;
        if (abs($clockDifference) > self::TOLERANCE_SECONDS) {
            return self::OUTSIDE_WINDOW;
        }

        // An empty secret is a key anyone has: it verifies nothing.
        if ($secret === '') {
            return self::MISMATCH;
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, self::key($secret), true));

        // Every entry is compared, a match or not, so the time taken tells nothing of which one matched.
        $matched = false;
        foreach ($presented as $candidate) {
            $matched = hash_equals($expected, $candidate) || $matched;
        }

        return $matched ? self::VALID : self::MISMATCH;
    }

    /**
     * The HMAC key a signing secret stands for, as PaymentHood's server reads one (WebhookSigningSecrets.GetStandardKey):
     * the secret without a leading "whsec_", base64 or base64url, padded, decoded strictly. A secret that is neither,
     * or that stands for no bytes, is its own key: its bytes as they are, "whsec_" and all.
     */
    public static function key(string $secret): string
    {
        $encoded = strncmp($secret, 'whsec_', 6) === 0 ? substr($secret, 6) : $secret;
        $encoded = strtr($encoded, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);

        $key = base64_decode($encoded, true);

        return is_string($key) && $key !== '' ? $key : $secret;
    }
}
