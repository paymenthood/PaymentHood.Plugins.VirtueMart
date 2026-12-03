<?php
/**
 * PaymentHood Payment Table
 *
 * The plugin's table of VirtueMart (#__virtuemart_payment_plg_paymenthood), as far as a payment depends on it: the columns
 * versions since 2.2.0 added to it. VirtueMart adds a column a version brings only when one of the plugin's payment methods
 * is saved, and the update does it itself (script.php, whose list is the same); until the table has them all, no payment
 * starts, as none could be bound to its order.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

final class PaymentTable
{
    const NAME = '#__virtuemart_payment_plg_paymenthood';

    /** The columns added since 2.2.0, as the plugin's getTableSQLFields() defines them. */
    const ADDED_COLUMNS = [
        'paymenthood_app_id'       => 'varchar(64)',
        'paymenthood_revision'     => 'varchar(32)',
        'paymenthood_notes'        => 'varchar(255)',
        'paymenthood_cart_emptied' => 'varchar(32)',
    ];

    /**
     * The added columns the table lacks, [] where it has them all; null where there is no table yet (VirtueMart makes it,
     * whole, when the first payment method is saved) or it could not be read.
     */
    public static function missingColumns(): ?array
    {
        try {
            $db = Factory::getDbo();

            if (!in_array($db->replacePrefix(self::NAME), $db->getTableList(), true)) {
                return null;
            }

            return array_values(array_diff(array_keys(self::ADDED_COLUMNS), array_keys($db->getTableColumns(self::NAME))));
        } catch (\Throwable $e) {
            PaymentHelper::log('The columns of the plugin\'s table could not be read | exception=' . get_class($e), 'error', 'table.read');

            return null;
        }
    }
}
