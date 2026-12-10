<?php
/**
 * PaymentHood Currency Decimals
 *
 * How many decimals each currency has (its ISO 4217 minor unit: JPY none, EUR two, KWD three), and an amount in them,
 * both ways: one sent to PaymentHood as decimal text ("1234" of JPY, "12.50" of EUR) and one PaymentHood answers, read in
 * its currency's minor units. PaymentHood's merchant API version 2 refuses a value written with more decimals than its
 * currency has ("1234.00" of JPY), so nothing is sent in a fixed two. The table is the one PaymentHood keeps
 * (CurrencyMinorUnits): a change there is made here too.
 *
 * Pure: no I/O, no globals. tests/webhook-order-check.php checks it outside Joomla.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

defined('_JEXEC') or die;

final class CurrencyDecimals
{
    /** ISO 4217's currencies whose minor unit is not two decimals; every other currency has two. */
    private const NOT_TWO = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /** The decimals of a currency's ISO 4217 code, in any case. */
    public static function of(string $currency): int
    {
        return self::NOT_TWO[strtoupper(trim($currency))] ?? 2;
    }

    /**
     * An amount as PaymentHood takes it: decimal text in its currency's decimals ("1234" of JPY, "12.50" of EUR, "1.500" of
     * KWD), rounded once, half up, as VirtueMart shows the buyer the total: a fraction the currency cannot hold (a yen's,
     * of a tax) is rounded away (1234.5 yen is "1235"), and a third decimal of EUR too (12.505 is "12.51"), as two decimals
     * were before yen. The number is read at its 15 significant digits, which a double holds exactly, so its noise
     * (1233.9999999999998) is none and a large amount has none either.
     *
     * @param float|int|string $amount The shop's number
     */
    public static function format($amount, string $currency): string
    {
        $decimals = self::of($currency);
        $text     = sprintf('%.15G', (float) $amount);

        // Past 15 digits, or below 0.0001, a double writes an exponent: its fixed form, to more decimals than any currency has.
        if (stripos($text, 'E') !== false) {
            $text = rtrim(rtrim(sprintf('%.10F', (float) $amount), '0'), '.');
        }

        $negative           = $text[0] === '-';
        [$whole, $fraction] = explode('.', ltrim($text, '-')) + [1 => ''];
        $digits             = $whole . str_pad(substr($fraction, 0, $decimals), $decimals, '0');

        if (strlen($fraction) > $decimals && $fraction[$decimals] >= '5') {
            $i = strlen($digits) - 1;

            while ($i >= 0 && $digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
            }

            $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
        }

        $digits = str_pad(ltrim($digits, '0'), $decimals + 1, '0', STR_PAD_LEFT);
        $text   = $decimals === 0 ? $digits : substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);

        return $negative && trim($digits, '0') !== '' ? '-' . $text : $text;
    }

    /**
     * A value PaymentHood wrote in its currency's minor units (1234 of "1234" JPY, 1250 of "12.50" EUR), as a string of
     * digits ('0' for none): null unless it is a decimal string of digits with no more decimals than its currency has
     * (no sign, no exponent, no space).
     */
    public static function minorUnits(string $value, string $currency): ?string
    {
        $decimals = self::of($currency);
        $pattern  = '/\A([0-9]{1,15})' . ($decimals > 0 ? '(?:\.([0-9]{1,' . $decimals . '}))?' : '') . '\z/';

        if (preg_match($pattern, $value, $parts) !== 1) {
            return null;
        }

        $minor = ltrim($parts[1] . str_pad($parts[2] ?? '', $decimals, '0'), '0');

        return $minor === '' ? '0' : $minor;
    }

    /** Minor units ($minorUnits's digits) as decimal text in their currency's decimals: "2.50" of 250 EUR, "500" of 500 JPY. */
    public static function fromMinorUnits(string $minorUnits, string $currency): string
    {
        $decimals = self::of($currency);

        if ($decimals === 0) {
            return $minorUnits;
        }

        $padded = str_pad($minorUnits, $decimals + 1, '0', STR_PAD_LEFT);

        return substr($padded, 0, -$decimals) . '.' . substr($padded, -$decimals);
    }
}
