<?php
/**
 * PaymentHood Payment Plugin for VirtueMart: what an install or an update does beside copying the files.
 *
 * VirtueMart makes a payment plugin's table, and adds a column a later version brings, only when one of the plugin's
 * payment methods is saved. A shop that updates the plugin and saves no payment method would keep a table without the
 * columns this version reads and writes for every order, and could start no payment: the checkout does not offer the
 * method until the table has them (src/Helper/PaymentTable.php, whose list this is). So the install or update adds them
 * itself, where the table is there and they are not. A table that is not there yet is made whole when the first payment
 * method is saved.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 * @copyright 2024-2026 OmegaHood LLC
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

class PlgVmpaymentPaymenthoodInstallerScript
{
    /** The plugin's table, as VirtueMart names it. */
    const TABLE = '#__virtuemart_payment_plg_paymenthood';

    /** The columns versions since 2.2.0 added to the table, as getTableSQLFields() defines them. */
    const COLUMNS = [
        'paymenthood_app_id'       => 'varchar(64)',
        'paymenthood_revision'     => 'varchar(32)',
        'paymenthood_notes'        => 'varchar(255)',
        'paymenthood_cart_emptied' => 'varchar(32)',
    ];

    /**
     * @param string $type   'install', 'update' or 'discover_install'
     * @param mixed  $parent Joomla's installer adapter
     */
    public function postflight($type, $parent): bool
    {
        if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
            return true;
        }

        try {
            $db = Factory::getDbo();

            if (!in_array($db->replacePrefix(self::TABLE), $db->getTableList(), true)) {
                return true;
            }

            $columns = $db->getTableColumns(self::TABLE);

            foreach (self::COLUMNS as $name => $definition) {
                if (!array_key_exists($name, $columns)) {
                    $db->setQuery('ALTER TABLE ' . $db->quoteName(self::TABLE) . ' ADD ' . $db->quoteName($name) . ' ' . $definition)->execute();
                }
            }
        } catch (\Throwable $e) {
            // Saving a payment method of the plugin has VirtueMart add them; until then the checkout does not offer it. (A
            // database error may quote its statement: its class alone is shown.)
            $language = Factory::getLanguage();
            $language->load('plg_vmpayment_paymenthood', JPATH_ADMINISTRATOR) || $language->load('plg_vmpayment_paymenthood', __DIR__);

            Factory::getApplication()->enqueueMessage(Text::sprintf('PLG_VMPAYMENT_PAYMENTHOOD_TABLE_NOT_UPDATED', get_class($e)), 'warning');
        }

        return true;
    }
}
