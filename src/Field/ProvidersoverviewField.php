<?php
/**
 * PaymentHood Providers Overview Field
 * Renders: 5-column provider icon grid fetched from public API (cached 24h)
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ApiClient;

class ProvidersoverviewField extends FormField
{
    protected $type = 'Providersoverview';

    // NOTE: getLabel() is intentionally NOT overridden — the field renders its
    // manifest label ("Supported Gateways") in the standard Joomla control-label
    // column, aligned with the "Sandbox Mode" field and the other rows.

    public function getInput(): string
    {
        $providers = $this->fetchProviders();
        return $this->renderGrid($providers);
    }

    // ── Provider fetch with 24-hour file cache ───────────────────────────────

    private function fetchProviders(): array
    {
        // Kept 24 hours, as JSON, in the site's own cache: never a file of the system's temp folder, which other sites of a
        // shared server may share and write. Only a list that shows a logo is kept: one fetched while PaymentHood sent no
        // icons showed an empty wall for a day. A cache that fails in any way leaves the page as it would be without one.
        $cache = null;

        try {
            $cache = Factory::getCache('plg_vmpayment_paymenthood', 'output');
            $cache->setCaching(true);
            $cache->setLifeTime(24 * 60);

            $cached = $cache->get('providers_v2');
            $cached = is_string($cached) ? json_decode($cached, true) : null;
            if (is_array($cached) && $this->hasIcon($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            $cache = null;
        }

        // Fetch from public API (no authentication required)
        $data = (new ApiClient('', '', [PaymentHelper::class, 'log']))->fetchProviders();

        if ($cache !== null && $this->hasIcon($data)) {
            try {
                $cache->store((string) json_encode($data, JSON_UNESCAPED_SLASHES), 'providers_v2');
            } catch (\Throwable $e) {
                // A cache that can't be written costs a fetch on the next page, nothing more.
            }
        }

        return $data;
    }

    /** Whether a list has a provider with a logo the wall can show: it shows a provider by its logo alone. */
    private function hasIcon(array $providers): bool
    {
        foreach ($providers as $provider) {
            if (is_array($provider) && ($this->isSafeIconUrl((string) ($provider['iconUri1'] ?? ''))
                    || $this->isSafeIconUrl((string) ($provider['iconUri2'] ?? '')))) {
                return true;
            }
        }

        return false;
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

            $name     = (string) ($provider['provider'] ?? '');
            $iconUri1 = (string) ($provider['iconUri1'] ?? '');
            $iconUri2 = (string) ($provider['iconUri2'] ?? '');

            // Security: only allow https:// or data: URIs
            $iconUri1 = $this->isSafeIconUrl($iconUri1) ? $iconUri1 : '';
            $iconUri2 = $this->isSafeIconUrl($iconUri2) ? $iconUri2 : '';

            if ($iconUri1 === '' && $iconUri2 === '') {
                continue;
            }

            $defaultSrc  = $iconUri1 !== '' ? $iconUri1 : $iconUri2;

            // One logo per brand: a type whose logo another type showed is left out (Tap's two types share one).
            if (isset($shownLogos[$defaultSrc])) {
                continue;
            }
            $shownLogos[$defaultSrc] = true;
            $fallbackSrc = $iconUri1 !== '' ? $iconUri2 : '';

            $nameEsc        = htmlspecialchars($name,        ENT_QUOTES, 'UTF-8');
            $defaultSrcEsc  = htmlspecialchars($defaultSrc,  ENT_QUOTES, 'UTF-8');
            $iconUri1Esc    = htmlspecialchars($iconUri1,     ENT_QUOTES, 'UTF-8');
            $iconUri2Esc    = htmlspecialchars($iconUri2,     ENT_QUOTES, 'UTF-8');
            $fallbackSrcEsc = htmlspecialchars($fallbackSrc,  ENT_QUOTES, 'UTF-8');

            $tiles .= <<<HTML
<div class="ph-provider-item ph-is-loading" title="{$nameEsc}">
    <img
        src="{$defaultSrcEsc}"
        data-light-src="{$iconUri1Esc}"
        data-dark-src="{$iconUri2Esc}"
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

    private function isSafeIconUrl(string $url): bool
    {
        return $url !== ''
            && (str_starts_with($url, 'https://')
                || str_starts_with($url, 'data:image/'));
    }
}
