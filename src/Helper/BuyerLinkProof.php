<?php
/**
 * Paymenthood Buyer Link Proof
 *
 * The proof that an address the plugin made for an order's buyer (the return page, the cancel) is that buyer's: the
 * HMAC-SHA256, in hex, of "paymenthood-order|{order number}|{order pass}", keyed with the Joomla site's own secret.
 * VirtueMart has no such proof of its own. Without the site's secret nobody can make one, and one made for an order
 * proves nothing for another, so an order number alone shows, syncs or cancels nothing. The order pass is
 * VirtueMart's own secret of the order: with it in, even a site secret that got out makes no proof by itself.
 *
 * Pure: no I/O, no globals. tests/webhook-order-check.php checks it outside Joomla.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

defined('_JEXEC') or die;

final class BuyerLinkProof
{
    /** The address parameter that carries the proof. */
    const PARAM = 'paymenthood_proof';

    /**
     * The proof for an order, or null when it cannot be made: on a site with no secret, or for an order without a
     * number or a pass. A link is then refused, never made without one.
     */
    public static function make(string $orderNumber, string $orderPass, string $siteSecret): ?string
    {
        if ($orderNumber === '' || $orderPass === '' || $siteSecret === '') {
            return null;
        }

        return hash_hmac('sha256', 'paymenthood-order|' . $orderNumber . '|' . $orderPass, $siteSecret);
    }

    /**
     * Whether $proof, as it came in the address (a string, or anything else a visitor sends), is the proof for this
     * order. False whenever make() gives none.
     */
    public static function matches($proof, string $orderNumber, string $orderPass, string $siteSecret): bool
    {
        $expected = self::make($orderNumber, $orderPass, $siteSecret);

        return $expected !== null && is_string($proof) && hash_equals($expected, $proof);
    }
}
