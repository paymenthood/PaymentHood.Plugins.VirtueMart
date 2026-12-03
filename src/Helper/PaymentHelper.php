<?php
/**
 * PaymentHood Payment Helper
 * Shared utilities — webhook token validation, URL helpers, logging.
 * NOTE: Order status sync is handled directly in paymenthood.php (syncVmOrderStatus)
 *       because it depends on plugin params and VirtueMart tables.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;

class PaymentHelper
{
    /** Joomla log category of every line this plugin writes */
    const LOG_CATEGORY = 'plg_vmpayment_paymenthood';

    /**
     * The plugin's log file, in Joomla's log folder. The name ends in .php on purpose: Joomla starts
     * such a log with a die() line, so a web server that reaches the folder never serves its content.
     */
    const LOG_FILE = 'plg_vmpayment_paymenthood.php';

    /**
     * The log of versions up to 2.0.13, relative to JPATH_ADMINISTRATOR: a plain .log file in a folder
     * the web server may serve, with an admin's form token and connect codes in it.
     */
    const LEGACY_LOG_FILE = '/logs/plg_payment_paymenthood.log';

    /** @var bool Whether this request has registered the plugin's logger with Joomla */
    private static $loggerRegistered = false;

    /**
     * Detect if URL is localhost or private IP (used for webhook delivery warning)
     */
    public static function isLocalhostUrl(string $url): bool
    {
        $host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($host);
            return ($long & 0xFF000000) === 0x0A000000   // 10.0.0.0/8
                || ($long & 0xFFF00000) === 0xAC100000   // 172.16.0.0/12
                || ($long & 0xFFFF0000) === 0xC0A80000   // 192.168.0.0/16
                || ($long & 0xFF000000) === 0x7F000000;  // 127.0.0.0/8
        }

        return false;
    }

    /**
     * Validate webhook Bearer token using constant-time comparison
     */
    public static function validateWebhookToken(string $storedSecret, string $receivedToken): bool
    {
        if ($storedSecret === '' || $receivedToken === '') {
            return false;
        }

        return hash_equals($storedSecret, $receivedToken);
    }

    /**
     * A text with every secret of a form the plugin knows cut out: a key of the merchant API version 2, a signing secret,
     * a Bearer token, a buyer's proof and a checkout session's link. The last guard of the log and of the payment the
     * plugin table keeps: a value that came back in a refusal's detail, a transport error or an answer is never kept whole.
     */
    public static function scrub(string $text): string
    {
        return (string) preg_replace(
            [
                '/\bph_(live|sandbox)_[A-Za-z0-9_\-]+/',
                '/\bwhsec_[A-Za-z0-9+\/=_\-]+/',
                '/\b(Bearer)\s+[^\s"\'<>,;]+/i',
                '/(' . preg_quote(BuyerLinkProof::PARAM, '/') . '=)[^&\s"\'<>#]*/i',
                '#(\\\\?/sessions\\\\?/)[^\s"\'<>?&\#/\\\\]+#',
            ],
            ['ph_$1_[removed]', 'whsec_[removed]', '$1 [removed]', '$1[removed]', '$1[removed]'],
            $text
        );
    }

    /**
     * A telephone number in E.164 (+ and up to 15 digits), the one form PaymentHood keeps; null for any other. VirtueMart
     * keeps it as the buyer typed it, so spaces, dots, dashes and brackets are dropped first.
     */
    public static function e164(string $phone): ?string
    {
        $phone = (string) preg_replace('/[\s.()\-]/', '', $phone);

        return preg_match('/\A\+[1-9][0-9]{1,14}\z/', $phone) === 1 ? $phone : null;
    }

    /**
     * Format currency amount with symbol
     */
    public static function formatCurrency(float $amount, string $currencyCode): string
    {
        $symbols = [
            'USD' => '$', 'EUR' => '€', 'GBP' => '£',
            'JPY' => '¥', 'CAD' => '$', 'AUD' => '$',
        ];

        $symbol = $symbols[strtoupper($currencyCode)] ?? $currencyCode;

        return $symbol . number_format($amount, 2);
    }

    /**
     * Write one structured event line to the plugin log, through Joomla's logger.
     * Line: date/time, priority, then "[stage] message".
     * See INTEGRATION_GUIDE.md Section 21 (Logging & Observability Standard).
     *
     * Never pass in an authorization code, a code verifier, a connect state, an API key, a webhook
     * token or signing secret, or a whole callback address or query string. Project and app ids are fine.
     */
    public static function log(string $message, string $level = 'info', string $stage = ''): void
    {
        $stageTag = $stage !== '' ? '[' . $stage . '] ' : '';

        // One event, one line: a value that came in with a request cannot start a line of its own. No secret of a known
        // form, whatever line quotes it.
        $line = $stageTag . self::scrub(str_replace(["\r", "\n"], ' ', $message));

        try {
            self::registerLogger();
            Log::add($line, self::logPriority($level), self::LOG_CATEGORY);
        } catch (\Throwable $e) {
            // If Joomla's log cannot be written (permissions), never lose the event, and never break a
            // payment over it: fall back to PHP's error_log (Apache/PHP error log) so it is still visible.
            @error_log('[' . self::LOG_CATEGORY . '] [' . strtoupper($level) . '] ' . $line);
        }
    }

    /**
     * Full path of the plugin's log file, in the log folder of Joomla's global configuration.
     */
    public static function logFilePath(): string
    {
        $folder = (string) Factory::getApplication()->get('log_path', JPATH_ADMINISTRATOR . '/logs');

        return rtrim($folder, '/\\') . '/' . self::LOG_FILE;
    }

    /**
     * Delete the plain-text log that versions up to 2.0.13 wrote (see LEGACY_LOG_FILE).
     * Returns whether the file is gone.
     */
    public static function removeLegacyLogFile(): bool
    {
        $legacy = JPATH_ADMINISTRATOR . self::LEGACY_LOG_FILE;

        if (!is_file($legacy)) {
            return true;
        }

        @unlink($legacy);
        clearstatcache(true, $legacy);

        return !is_file($legacy);
    }

    /**
     * Log a caught throwable: message, class + file:line at ERROR, the call stack at DEBUG.
     * Not for a failure of a call that was given a key or a code: a database or HTTP error's message
     * may quote the statement or the request. Log such a failure by its class alone.
     */
    public static function logThrowable(string $stage, \Throwable $e): void
    {
        self::log(
            sprintf('%s | exception=%s at=%s:%d', $e->getMessage(), get_class($e), $e->getFile(), $e->getLine()),
            'error',
            $stage
        );
        self::log('stacktrace: ' . self::traceWithoutArguments($e), 'debug', $stage);
    }

    /**
     * Give the plugin's log category its own file with Joomla, once per request.
     */
    private static function registerLogger(): void
    {
        if (self::$loggerRegistered) {
            return;
        }
        self::$loggerRegistered = true;

        self::removeLegacyLogFile();

        // DEBUG lines (the call stack of a caught error) are written only while Joomla's own
        // debug mode is on; the plugin has no debug setting of its own.
        $priorities = (defined('JDEBUG') && JDEBUG) ? Log::ALL : Log::ALL & ~Log::DEBUG;

        Log::addLogger(
            ['text_file' => self::LOG_FILE, 'text_entry_format' => "{DATETIME}\t{PRIORITY}\t{MESSAGE}"],
            $priorities,
            [self::LOG_CATEGORY]
        );
    }

    private static function logPriority(string $level): int
    {
        switch (strtolower($level)) {
            case 'error':
                return Log::ERROR;
            case 'warning':
                return Log::WARNING;
            case 'debug':
                return Log::DEBUG;
            default:
                return Log::INFO;
        }
    }

    /**
     * The call stack as file:line and function names alone. getTraceAsString() also prints the start
     * of every argument, and an argument may be an API key or a connect code.
     */
    private static function traceWithoutArguments(\Throwable $e): string
    {
        $frames = [];

        foreach ($e->getTrace() as $index => $frame) {
            $frames[] = sprintf(
                '#%d %s:%s %s%s%s()',
                $index,
                $frame['file'] ?? '[internal]',
                $frame['line'] ?? '?',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'] ?? ''
            );
        }

        return implode(' ', $frames);
    }
}
