<?php
/**
 * PaymentHood Providers Overview Field
 * Renders: 5-column grid of the providers' logos, from the merchant API's list of providers, which anyone may read, as the
 * site keeps it an hour (Service\ProviderList)
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Form\FormField;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ProviderList;

class ProvidersoverviewField extends FormField
{
    protected $type = 'Providersoverview';

    // NOTE: getLabel() is intentionally NOT overridden — the field renders its
    // manifest label ("Supported Gateways") in the standard Joomla control-label
    // column, aligned with the "Sandbox Mode" field and the other rows.

    public function getInput(): string
    {
        return $this->renderGrid(ProviderList::read([PaymentHelper::class, 'log']));
    }

    /** A value the list holds as text, '' for one that is none (null where a provider has no such logo). */
    private static function text($value): string
    {
        return is_string($value) ? $value : '';
    }

    // ── Grid HTML ────────────────────────────────────────────────────────────

    private function renderGrid(array $providers): string
    {
        if (empty($providers)) {
            return '<div class="ph-providers-card">'
                . '<p class="ph-providers-empty">The supported gateways can\'t be shown right now.</p>'
                . '</div>';
        }

        $tiles      = '';
        $shownLogos = [];
        foreach ($providers as $provider) {
            if (!is_array($provider)) {
                continue;
            }

            // Its name as it writes it ("Authorize.Net"), else its word; its logo for a light background and its logo for a dark one.
            $name      = self::text($provider['name'] ?? null) !== '' ? self::text($provider['name']) : self::text($provider['type'] ?? null);
            $lightLogo = self::text($provider['logo'] ?? null);
            $darkLogo  = self::text($provider['darkLogo'] ?? null);

            // Security: only allow https:// or data: URIs
            $lightLogo = ProviderList::isSafeLogo($lightLogo) ? $lightLogo : '';
            $darkLogo  = ProviderList::isSafeLogo($darkLogo) ? $darkLogo : '';

            if ($lightLogo === '' && $darkLogo === '') {
                continue;
            }

            $defaultSrc  = $lightLogo !== '' ? $lightLogo : $darkLogo;

            // One logo per brand: a type whose logo another type showed is left out (Tap's two types share one).
            if (isset($shownLogos[$defaultSrc])) {
                continue;
            }
            $shownLogos[$defaultSrc] = true;
            $fallbackSrc = $lightLogo !== '' ? $darkLogo : '';

            $nameEsc        = htmlspecialchars($name,        ENT_QUOTES, 'UTF-8');
            $defaultSrcEsc  = htmlspecialchars($defaultSrc,  ENT_QUOTES, 'UTF-8');
            $lightLogoEsc   = htmlspecialchars($lightLogo,   ENT_QUOTES, 'UTF-8');
            $darkLogoEsc    = htmlspecialchars($darkLogo,    ENT_QUOTES, 'UTF-8');
            $fallbackSrcEsc = htmlspecialchars($fallbackSrc, ENT_QUOTES, 'UTF-8');

            $tiles .= <<<HTML
<div class="ph-provider-item ph-is-loading" title="{$nameEsc}">
    <img
        src="{$defaultSrcEsc}"
        data-light-src="{$lightLogoEsc}"
        data-dark-src="{$darkLogoEsc}"
        data-fallback-src="{$fallbackSrcEsc}"
        class="ph-provider-art"
        alt="{$nameEsc}"
        loading="eager"
        decoding="async"
        onerror="if(this.dataset.fallbackSrc&amp;&amp;this.dataset.fallbackSrc!==this.src){this.src=this.dataset.fallbackSrc;this.dataset.fallbackSrc=''}"
    >
</div>
HTML;
        }

        if ($tiles === '') {
            return '<div class="ph-providers-card">'
                . '<p class="ph-providers-empty">The supported gateways can\'t be shown right now.</p>'
                . '</div>';
        }

        return '<div class="ph-providers-card">'
            . '<div class="ph-providers-grid">' . $tiles . '</div>'
            . '</div>';
    }
}
