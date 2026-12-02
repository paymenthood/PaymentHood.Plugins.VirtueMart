<?php
/**
 * The Joomla admin's dark theme, for the plugin's cards in it. Their dark styles are under [data-bs-theme="dark"],
 * which Joomla 5.1 and later put on <html> for a dark admin, and under [data-ph-dark], which only this script puts
 * there. Joomla 5.0's admin is dark wherever the system is (Bootstrap's media-query colour mode) and says so nowhere
 * on the page, so on Joomla 5.0 the script sets data-ph-dark while the system is dark, and follows it when it changes.
 * Joomla 4 has no dark admin, and a Joomla 5.1 admin set to light stays light on a dark system: neither gets it.
 */

declare(strict_types=1);

namespace PaymentHood\Plugin\Payment\Paymenthood\Helper;

use Joomla\CMS\Factory;

\defined('_JEXEC') or die;

final class AdminTheme
{
    public const SCRIPT = "(function(q){var s=function(){document.documentElement.toggleAttribute('data-ph-dark',q.matches);};"
        . "s();q.addEventListener('change',s);}(window.matchMedia('(prefers-color-scheme: dark)')));";

    /** Whether this Joomla's admin turns dark with the system and says nothing of it on the page: Joomla 5.0. */
    public static function followsSystem(string $version = JVERSION): bool
    {
        return version_compare($version, '5.0.0', '>=') && version_compare($version, '5.1.0', '<');
    }

    /** Puts the script in the page's head on Joomla 5.0, once, where a card of the plugin's is drawn. */
    public static function register(): void
    {
        static $registered = false;

        if ($registered || !self::followsSystem()) {
            return;
        }

        $registered = true;
        Factory::getApplication()->getDocument()->getWebAssetManager()->addInlineScript(self::SCRIPT);
    }
}
