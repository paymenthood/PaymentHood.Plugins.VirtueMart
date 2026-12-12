<?php
/**
 * PaymentHood Payment Plugin for VirtueMart
 *
 * VirtueMart vmpayment-group plugin (extends vmPSPlugin). Appears in
 * VirtueMart -> Shop -> Payment Methods and handles the hosted-redirect
 * checkout flow.
 *
 * Every call goes to PaymentHood's merchant API version 1
 * (https://www.paymenthood.com/developer/v1/), with the key of the active
 * app's shop (Service\ApiClient). A shop connected before 2.2.0 holds tokens
 * of the API the plugin used then, which no call is made with: it counts as
 * not connected until an admin connects it again.
 *
 * Redirect approach (plgVmConfirmedOrder):
 *   The order's payment is made (POST /v1/apps/{appId}/payments, the order id
 *   as its reference) and, once its reference, its status and its amount are
 *   the order's, bound to the order under a short lock of the order's row: a
 *   row of the plugin table with its id and its app, on an order of this
 *   plugin's method still waiting for its payment and bound to no payment yet,
 *   marked "pending" (status_pending) in the same lock where its payment is
 *   still open. It is the one payment whose events and returns change the
 *   order, and an order bound to one takes no other. Then a checkout session of
 *   it, and the buyer is sent to the session's https:// link with a server-side
 *   $app->redirect(). The cart is preserved (_confirmDone/_dataValidated = false
 *   + setCartIntoSession) so VirtueMart does NOT finalise/empty it before the
 *   buyer pays. The authoritative status change happens on return
 *   (plgVmOnPaymentResponseReceived) and through the shop's events
 *   (plgVmOnPaymentNotification): both read the order's payment from its app
 *   with a short timeout, outside any lock, then apply it under a short lock of
 *   the order's row, never from a read older than the one applied before,
 *   forward only. The return address, made of the site's public https://
 *   address, carries the proof that whoever opens it is the order's buyer
 *   (Helper\BuyerLinkProof); the page checks it before anything else, and
 *   without it does nothing with the order.
 *
 * Events approach:
 *   At the connect, each app's shop is subscribed to its payment events at
 *   VirtueMart's task=notify (view=vmplg), marked as this plugin's
 *   (ConnectService::EVENTS_PARAM). VirtueMart sends a notify to every payment
 *   plugin: one without the mark is another plugin's, and is left alone. An
 *   event is a CloudEvent naming a payment. Its Bearer token names the app
 *   whose subscription carries it; its Standard Webhooks signature is checked
 *   with that app's signing secret (Helper\WebhookSignature); only then is its
 *   body read, and its source must name that app (the sandbox app's events act
 *   only while the shop is in sandbox mode, the live app's always). The payment
 *   is read back from the API with that app's key, its reference names the
 *   order, and when it is the payment bound to the order, it is applied: the
 *   order's status is updated with updateStatusForOneOrder, under a short lock
 *   of the order's row, forward only, with the connection the event was
 *   authenticated with.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 * @copyright 2024-2026 OmegaHood LLC
 */

defined('_JEXEC') or die();

use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ApiClient;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectionStore;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectService;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ProviderList;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\AdminTheme;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\AssetVersion;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\BuyerLinkProof;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\CurrencyDecimals;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentTable;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\WebhookSignature;

class plgVmPaymentPaymenthood extends vmPSPlugin
{
    /** The largest order id a payment is made for: its reference, which an event names its order by, has nine digits at most. */
    const MAX_ORDER_ID = 999999999;

    /** @var array|null Cached active credentials (from global #__extensions params) */
    private $activeCredentials = null;

    /** @var array|null The plugin's settings and connection, as read once per request (ConnectionStore::read()) */
    private $settings = null;

    /** @var array<string, array> Per-request cache: the active app's gateways that take a currency (GET /v1/apps/{appId}/gateways) */
    private $currencyCache = [];

    /** @var array|null|false Per request: the plugin table's missing columns (Helper\PaymentTable), false before asked */
    private $missingColumns = false;

    /** @var array|null Per request: PaymentHood's list of providers (Service\ProviderList), null before asked */
    private $providers = null;

    /** @var bool Per request: whether the active app's gateways were refused as the app's, inactive (appInactive) */
    private $appInactive = false;

    /** @var bool Whether renderPluginName should append the provider icon strip */
    private $renderProviderIcons = false;

    function __construct(&$subject, $config)
    {
        parent::__construct($subject, $config);

        $this->_loggable   = true;
        $this->tableFields = array_keys($this->getTableSQLFields());
        $this->_tablepkey  = 'id';
        $this->_tableId    = 'id';

        $varsToPush = $this->getVarsToPush();
        $this->addVarsToPushCore($varsToPush, 1);
        $this->setConfigParameterable($this->_configTableFieldName, $varsToPush);
    }

    // =========================================================================
    // Plugin table
    // =========================================================================

    public function getVmPluginCreateTableSQL()
    {
        return $this->createTableSQL('PaymentHood Table');
    }

    function getTableSQLFields()
    {
        $SQLfields = array(
            'id'                          => 'int(11) UNSIGNED NOT NULL AUTO_INCREMENT',
            'virtuemart_order_id'         => 'int(1) UNSIGNED',
            'order_number'                => 'char(64)',
            'virtuemart_paymentmethod_id' => 'mediumint(1) UNSIGNED',
            'payment_name'                => 'varchar(5000)',
            'payment_order_total'         => 'decimal(15,5) NOT NULL DEFAULT \'0.00000\'',
            'payment_currency'            => 'char(3)',
            'email_currency'              => 'char(3)',
            'cost_per_transaction'        => 'decimal(10,2)',
            'cost_min_transaction'        => 'decimal(10,2)',
            'cost_percent_total'          => 'decimal(10,2)',
            'tax_id'                      => 'smallint(1)',
            'paymenthood_payment_id'      => 'varchar(64)',
            // The app the payment is of: the order's one payment is its id at this app. (A table made before 2.2.0 gets
            // this column and the three below from the update itself, script.php, or when a payment method is saved:
            // Helper\PaymentTable::ADDED_COLUMNS.)
            'paymenthood_app_id'          => 'varchar(64)',
            'paymenthood_transaction_id'  => 'varchar(128)',
            // The state decided on the payment's last read applied to the order, and that read's revision: no older
            // revision is applied after it.
            'paymenthood_payment_state'   => 'varchar(32)',
            'paymenthood_revision'        => 'varchar(32)',
            // The notes written in the order's history, by their kind, with what each said (JSON): each is written once.
            'paymenthood_notes'           => 'varchar(255)',
            // When the cart was emptied, on the order's first return as paid: never again on a later visit.
            'paymenthood_cart_emptied'    => 'varchar(32)',
            'paymenthood_fullresponse'    => 'text',
        );

        return $SQLfields;
    }

    function plgVmOnStoreInstallPaymentPluginTable($jplugin_id)
    {
        if ($jplugin_id != $this->_jid) {
            return false;
        }
        return $this->onStoreInstallPluginTable($jplugin_id);
    }

    // =========================================================================
    // Boilerplate triggers (delegate to base) — standard.php pattern
    // =========================================================================

    public function plgVmOnSelectCheckPayment(VirtueMartCart $cart, &$msg)
    {
        return $this->OnSelectCheck($cart);
    }

    public function plgVmDisplayListFEPayment(VirtueMartCart $cart, $selected, &$htmlIn)
    {
        // Render the provider icon strip inside the branded card only while building
        // the checkout payment-method list (not when the name is stored at confirm time).
        $this->renderProviderIcons = true;
        $result = $this->displayListFE($cart, $selected, $htmlIn);
        $this->renderProviderIcons = false;

        return $result;
    }

    public function plgVmOnSelectedCalculatePricePayment(VirtueMartCart $cart, array &$cart_prices, &$cart_prices_name)
    {
        return $this->onSelectedCalculatePrice($cart, $cart_prices, $cart_prices_name);
    }

    function plgVmgetPaymentCurrency($virtuemart_paymentmethod_id, &$paymentCurrencyId)
    {
        if (!($method = $this->getVmPluginMethod($virtuemart_paymentmethod_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($method->payment_element)) {
            return false;
        }
        $this->getPaymentCurrency($method);

        $paymentCurrencyId = $method->payment_currency;
        return;
    }

    function plgVmOnCheckAutomaticSelectedPayment(VirtueMartCart $cart, array $cart_prices, &$paymentCounter)
    {
        return $this->onCheckAutomaticSelected($cart, $cart_prices, $paymentCounter);
    }

    function plgVmgetEmailCurrency($virtuemart_paymentmethod_id, $virtuemart_order_id, &$emailCurrencyId)
    {
        if (!($method = $this->getVmPluginMethod($virtuemart_paymentmethod_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($method->payment_element)) {
            return false;
        }

        if (empty($method->email_currency)) {
            // nothing
        } else if ($method->email_currency == 'vendor') {
            $vendor_model = VmModel::getModel('vendor');
            $vendor       = $vendor_model->getVendor($method->virtuemart_vendor_id);
            $emailCurrencyId = $vendor->vendor_currency;
        } else if ($method->email_currency == 'payment') {
            $emailCurrencyId = $this->getPaymentCurrency($method);
        }
    }

    public function plgVmOnShowOrderFEPayment($virtuemart_order_id, $virtuemart_paymentmethod_id, &$payment_name)
    {
        return $this->onShowOrderFE($virtuemart_order_id, $virtuemart_paymentmethod_id, $payment_name);
    }

    function plgVmOnShowOrderPrintPayment($order_number, $method_id)
    {
        return $this->onShowOrderPrint($order_number, $method_id);
    }

    function plgVmDeclarePluginParamsPaymentVM3(&$data)
    {
        return $this->declarePluginParams('payment', $data);
    }

    function plgVmSetOnTablePluginParamsPayment($name, $id, &$table)
    {
        return $this->setOnTablePluginParams($name, $id, $table);
    }

    // -------------------------------------------------------------------------
    // Currency helpers (copied from standard.php — base signature differs)
    // -------------------------------------------------------------------------

    static function getPaymentCurrency(&$method, $selectedUserCurrency = false)
    {
        if (empty($method->payment_currency)) {
            $vendor_model = VmModel::getModel('vendor');
            $vendor       = $vendor_model->getVendor($method->virtuemart_vendor_id);
            $method->payment_currency = $vendor->vendor_currency;
            return $method->payment_currency;
        } else {

            $vendor_model      = VmModel::getModel('vendor');
            $vendor_currencies = $vendor_model->getVendorAndAcceptedCurrencies($method->virtuemart_vendor_id);

            if (!$selectedUserCurrency) {
                if ($method->payment_currency == -1) {
                    $mainframe = Factory::getApplication();
                    $selectedUserCurrency = $mainframe->getUserStateFromRequest("virtuemart_currency_id", 'virtuemart_currency_id', vRequest::getInt('virtuemart_currency_id', $vendor_currencies['vendor_currency']));
                } else {
                    $selectedUserCurrency = $method->payment_currency;
                }
            }

            $vendor_currencies['all_currencies'] = explode(',', $vendor_currencies['all_currencies']);
            if (in_array($selectedUserCurrency, $vendor_currencies['all_currencies'])) {
                $method->payment_currency = $selectedUserCurrency;
            } else {
                $method->payment_currency = $vendor_currencies['vendor_currency'];
            }

            return $method->payment_currency;
        }
    }

    function getEmailCurrency(&$method)
    {
        if (empty($method->email_currency) or $method->email_currency == 'vendor') {
            $vendor_model = VmModel::getModel('vendor');
            $vendor       = $vendor_model->getVendor($method->virtuemart_vendor_id);
            return $vendor->vendor_currency;
        } else if ($method->email_currency == 'payment') {
            return $this->getPaymentCurrency($method);
        }
        return '';
    }

    /**
     * Branded payment-method row for the checkout selection list.
     * The base renderer prints only the bare element name ("paymenthood"); this
     * shows the PaymentHood logo + a friendly title + a short description, using
     * inline styles so it renders without a frontend stylesheet. The merchant can
     * still override the title/description via the method's Payment Name / Description.
     */
    protected function renderPluginName($plugin)
    {
        // Idempotency: VirtueMart assigns this result back to $method->payment_name,
        // so if it is rendered again, return the already-branded markup unchanged
        // instead of nesting it.
        if (isset($plugin->payment_name) && strpos((string) $plugin->payment_name, 'ph-pay-method') !== false) {
            return $plugin->payment_name;
        }

        $logo    = AssetVersion::url('media/plg_vmpayment_paymenthood/images/logos/paymenthood-logo-light.png');
        $logoEsc = htmlspecialchars($logo, ENT_QUOTES, 'UTF-8');

        $configuredName = isset($plugin->payment_name) ? trim((string) $plugin->payment_name) : '';
        $title = ($configuredName !== '' && strtolower($configuredName) !== 'paymenthood')
            ? $configuredName
            : 'PaymentHood';
        $titleEsc = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

        $configuredDesc = isset($plugin->payment_desc) ? trim((string) $plugin->payment_desc) : '';
        $desc = $configuredDesc !== ''
            ? $configuredDesc
            : "You'll be redirected to PaymentHood to complete your payment.";
        $descEsc = htmlspecialchars($desc, ENT_QUOTES, 'UTF-8');

        // Live provider icons (credit card + connected providers) — only in the
        // frontend checkout list, never when the name is stored at confirm time,
        // and only of the gateways that take the method's payment currency.
        $iconsHtml = ($this->renderProviderIcons && !$this->needsSetup())
            ? $this->renderCheckoutMethodIcons($this->gatewaysFor($plugin))
            : '';

        // Sandbox badge — shown only when the active environment is sandbox; never in live.
        $sandboxBadge = '';
        if (!$this->needsSetup() && !empty($this->getActiveCredentials()['sandbox_flag'])) {
            $sandboxBadge = '<span style="display:inline-flex;align-items:center;gap:4px;margin-left:8px;'
                . 'padding:2px 8px;border-radius:6px;background:rgba(251,191,36,.15);'
                . 'border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:10px;font-weight:700;'
                . 'letter-spacing:.04em;text-transform:uppercase;vertical-align:middle">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:11px;height:11px;flex-shrink:0">'
                . '<path d="M12 9v4"/>'
                . '<path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214'
                . 'a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/>'
                . '<path d="M12 17h.01"/></svg>Sandbox</span>';
        }

        return '<span class="vmpayment_name ph-pay-method" '
            . 'style="position:relative;display:block;width:100%;'
            . 'box-sizing:border-box;text-align:left;line-height:1.35">'
            // PaymentHood logo — pinned to the top-right of the card, on a white plate of its own: it is drawn
            // for a white ground, and the site template may be dark.
            . '<img src="' . $logoEsc . '" alt="PaymentHood" '
            . 'style="position:absolute;top:0;right:0;height:22px;width:auto;max-width:110px;'
            . 'object-fit:contain;opacity:.85;padding:2px 6px;border-radius:4px;background:#fff">'
            // Title + description: pad right so the text clears the absolute logo.
            . '<span style="display:block;padding-right:120px">'
            . '<span style="display:block;font-size:11px;font-weight:500;color:#94a3b8">' . $titleEsc . $sandboxBadge . '</span>'
            . '<span style="display:block;font-size:11px;color:#94a3b8">' . $descEsc . '</span>'
            . '</span>'
            // Provider icons: full card width (NOT constrained by the logo padding).
            . $iconsHtml
            . '</span>';
    }

    /**
     * The provider icon strip of the gateways that take the order's currency ($gateways, gatewaysFor()'s), as each says a
     * payer pays through it on PaymentHood's checkout page (its waysToPay):
     *   - "card"          → one generic credit-card SVG tile, where any of them takes the page's card form.
     *   - "bankAccount"   → one generic bank SVG tile, "Bank account", where any of them takes a bank account typed on the
     *                       page, as the card's: no provider's tile for it.
     *   - "providerPage"  → one tile per provider whose gateway takes the provider's own page: its logo (logo, for the
     *                       tile's white ground, else darkLogo), or its name where it has none (the sandbox's Test provider).
     * A way of any other kind (one PaymentHood adds later) draws no tile.
     *
     * SVG icons are served by Azure Blob Storage which can return the wrong MIME
     * type (application/octet-stream); a tiny one-time JS helper re-wraps them as
     * image/svg+xml blobs so the <img> tags render. Icons are non-critical: any
     * failure renders nothing rather than blocking checkout.
     */
    private function renderCheckoutMethodIcons(array $gateways): string
    {
        $cards     = false;
        $banks     = false;
        $providers = [];

        foreach ($gateways as $gateway) {
            $ways     = self::waysToPay($gateway);
            $provider = is_array($gateway['provider'] ?? null) ? $gateway['provider'] : [];
            $type     = is_string($provider['type'] ?? null) ? $provider['type'] : '';
            $cards    = $cards || in_array('card', $ways, true);
            $banks    = $banks || in_array('bankAccount', $ways, true);

            // A provider is drawn once, by the first of its gateways that takes its own page.
            if ($type !== '' && !isset($providers[$type]) && in_array('providerPage', $ways, true)) {
                $providers[$type] = $provider;
            }
        }

        $tiles = '';

        if ($cards) {
            $tiles .= '<span class="ph-pm-cc" title="Credit/Debit Card">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="18"'
                . ' fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">'
                . '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/>'
                . '<line x1="1" y1="10" x2="23" y2="10"/>'
                . '<line x1="5" y1="15" x2="9" y2="15"/>'
                . '</svg></span>';
        }

        if ($banks) {
            $tiles .= '<span class="ph-pm-cc ph-pm-bank" title="Bank account" aria-label="Bank account">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="18"'
                . ' fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">'
                . '<path d="M3 10l9-6 9 6"/>'
                . '<line x1="5" y1="10" x2="5" y2="18"/><line x1="10" y1="10" x2="10" y2="18"/>'
                . '<line x1="14" y1="10" x2="14" y2="18"/><line x1="19" y1="10" x2="19" y2="18"/>'
                . '<line x1="3" y1="20" x2="21" y2="20"/>'
                . '</svg></span>';
        }

        foreach ($providers as $type => $provider) {
            $name    = is_string($provider['name'] ?? null) && $provider['name'] !== '' ? $provider['name'] : $type;
            $nameEsc = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

            // its logo for a light ground, else the one for a dark ground where that is missing, empty or refused here
            // (XSS guard: only an https:// or data:image/ address)
            $iconUrl = '';
            foreach ([$provider['logo'] ?? null, $provider['darkLogo'] ?? null] as $candidate) {
                if (is_string($candidate) && (strpos($candidate, 'https://') === 0 || strpos($candidate, 'data:image/') === 0)) {
                    $iconUrl = $candidate;
                    break;
                }
            }

            // A provider with no logo (the sandbox's Test provider) is named, as J2Commerce's and Phoca Cart's cards name it.
            $tiles .= $iconUrl !== ''
                ? '<img src="' . htmlspecialchars($iconUrl, ENT_QUOTES, 'UTF-8') . '" alt="' . $nameEsc . '" title="' . $nameEsc . '" '
                    . 'class="ph-pm-ico" loading="lazy" decoding="async">'
                : '<span class="ph-pm-cc ph-pm-name" title="' . $nameEsc . '">' . $nameEsc . '</span>';
        }

        if ($tiles === '') {
            return '';
        }

        $this->registerCheckoutIconAssets();

        return '<span class="ph-pm-icons">' . $tiles . '</span>';
    }

    /**
     * How a payer pays through a gateway on PaymentHood's checkout page, as it lists them (waysToPay: card, bankAccount,
     * providerPage, each a word): none for one the page does not offer.
     *
     * @return string[]
     */
    private static function waysToPay(array $gateway): array
    {
        $ways = is_array($gateway['waysToPay'] ?? null) ? $gateway['waysToPay'] : [];

        return array_values(array_filter($ways, static function ($way): bool {
            return is_string($way) && $way !== '';
        }));
    }

    /**
     * Register the icon-strip CSS and the Azure-SVG MIME fix JS once per page.
     */
    private function registerCheckoutIconAssets(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;

        $doc = Factory::getDocument();

        $doc->addStyleDeclaration(
            // Full-width row; tiles wrap only when they truly cannot fit.
            '.ph-pm-icons{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:10px;width:100%}'
            // Shared tile chrome. Fixed tile height + box-sizing so the inner logo
            // area is identical for every provider.
            . '.ph-pm-icons .ph-pm-ico,.ph-pm-icons .ph-pm-cc{display:inline-flex;align-items:center;'
            . 'justify-content:center;height:34px;box-sizing:border-box;background:#fff;border:1.5px solid #e2e8f0;'
            . 'border-radius:9px;box-shadow:0 1px 2px rgba(15,23,42,.06)}'
            // Logos: every icon renders at the SAME height (34px tile − 12px padding = 22px);
            // width follows the aspect ratio. This makes Stripe, Authorize.net, etc. visually equal.
            . '.ph-pm-icons img.ph-pm-ico{width:auto;max-width:96px;padding:6px 9px;object-fit:contain}'
            . '.ph-pm-icons .ph-pm-cc{padding:0 10px;color:#1e293b}'
            . '.ph-pm-icons .ph-pm-cc svg{height:22px;width:auto}'
            . '.ph-pm-icons .ph-pm-name{font-size:12px;font-weight:600;line-height:1}'
            // Mobile: same idea, scaled down (30px tile − 10px padding = 20px logo height).
            . '@media (max-width:480px){'
            . '.ph-pm-icons{gap:6px}'
            . '.ph-pm-icons .ph-pm-ico,.ph-pm-icons .ph-pm-cc{height:30px;border-radius:8px}'
            . '.ph-pm-icons img.ph-pm-ico{max-width:74px;padding:5px 7px}'
            . '.ph-pm-icons .ph-pm-cc{padding:0 8px}'
            . '.ph-pm-icons .ph-pm-cc svg{height:20px}'
            . '}'
        );

        // Azure Blob serves .svg as application/octet-stream; browsers refuse to
        // render those via <img>. Re-fetch each svg and re-wrap as image/svg+xml.
        $doc->addScriptDeclaration(
            '(function(){'
            . 'function fix(){'
            .   'if(!window.fetch||!window.Blob||!URL.createObjectURL){return;}'
            .   'document.querySelectorAll(".ph-pm-icons img.ph-pm-ico").forEach(function(img){'
            .     'var src=img.getAttribute("src")||"";'
            .     'if(!src||src.slice(0,5)==="blob:"||src.slice(0,5)==="data:"){return;}'
            .     'if(src.split("?")[0].toLowerCase().slice(-4)!==".svg"){return;}'
            .     'fetch(src,{mode:"cors",credentials:"omit"}).then(function(r){'
            .       'var ct=(r.headers.get("content-type")||"").toLowerCase();'
            .       'if(ct.indexOf("svg")!==-1){return null;}'
            .       'return r.text();'
            .     '}).then(function(text){'
            .       'if(!text){return;}'
            .       'var url=URL.createObjectURL(new Blob([text],{type:"image/svg+xml"}));'
            .       'if(img.getAttribute("src")===src){img.src=url;}'
            .     '}).catch(function(){});'
            .   '});'
            . '}'
            . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",fix);}else{fix();}'
            . '})();'
        );
    }

    // =========================================================================
    // Confirmed order — REDIRECT-TO-HOSTED-PAGE
    // =========================================================================

    function plgVmConfirmedOrder($cart, $order)
    {
        if (!($this->_currentMethod = $this->getVmPluginMethod($order['details']['BT']->virtuemart_paymentmethod_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($this->_currentMethod->payment_element)) {
            return false;
        }

        vmLanguage::loadJLang('com_virtuemart_orders', true);
        vmLanguage::loadJLang('com_virtuemart', true);

        $orderBT      = $order['details']['BT'];
        $orderId      = (int) $orderBT->virtuemart_order_id;
        $orderNumber  = (string) $orderBT->order_number;
        $methodId     = (int) $orderBT->virtuemart_paymentmethod_id;

        $notTaken = $this->whyNoPayment();

        if ($orderId < 1 || $notTaken !== '') {
            if ($orderId > 0 && !$this->needsSetup()) {
                $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - ' . $notTaken, 'warning', 'pay.setup');
            }
            vmInfo(vmText::_('VMPAYMENT_PAYMENTHOOD_NOT_CONFIGURED'));
            return false;
        }

        // The order's id is the payment's reference, which an event finds the order by: nine digits at most, which any PHP's
        // integer holds. An order of a larger id gets no payment its events could ever settle.
        if ($orderId > self::MAX_ORDER_ID) {
            $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - its id has more than nine digits, which no'
                . ' event of its payment could name', 'error', 'pay.reference');
            vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
            return false;
        }

        $creds = $this->getActiveCredentials();

        // The return address carries the buyer's proof, so it is made of the site's public https:// address alone, never of
        // the host this request names, which a visitor chooses.
        if ($creds['site_url'] === '') {
            $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - ' . ConnectService::whyNoSiteUrl($this->settings()['connection']),
                'error', 'pay.origin');
            vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
            return false;
        }

        // The proof that the return page is opened by this order's buyer. Without one no address for the buyer can
        // be made, so no payment is started: the page would refuse every return.
        $proof = BuyerLinkProof::make($orderNumber, (string) ($orderBT->order_pass ?? ''), $this->siteSecret());
        if ($proof === null) {
            $this->log(
                'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - '
                    . ($this->siteSecret() === ''
                        ? 'the site has no secret ($secret in configuration.php is empty), so no payment link can be proven'
                        : 'the order has no order pass, so no payment link can be proven'),
                'error',
                'pay.proof'
            );
            // vmError shows its first text to the shop's managers alone, its second to anybody else: the buyer.
            vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
            return false;
        }

        // The amount and the currency the buyer pays: the order's total in the method's payment currency, as VirtueMart's
        // own payment plugins charge it, and as the plugin-table row records it. (order_total is in the vendor's currency.)
        $due = $this->amountDue($this->_currentMethod, $orderBT->order_total, $orderBT->payment_currency_id);
        $this->getPaymentCurrency($this->_currentMethod, $orderBT->payment_currency_id);
        $currency_code_3 = $due['currency'];
        $email_currency  = $this->getEmailCurrency($this->_currentMethod);

        $payment_name = $this->renderPluginName($this->_currentMethod, $order);

        // ── The buyer's return address (view=vmplg) ─────────────────────────
        $Itemid    = (int) vRequest::getInt('Itemid', 0);
        $returnUrl = $creds['site_url'] . 'index.php?option=com_virtuemart&view=vmplg&task=pluginresponsereceived'
            . '&on=' . urlencode($orderNumber) . '&pm=' . $methodId . '&Itemid=' . $Itemid;

        $this->log('plgVmConfirmedOrder: order ' . $orderId . ' (' . $orderNumber . ') | returnUrl=' . $returnUrl, 'info', 'pay.entry');

        // Only now, after the log line: the proof is never written to the log.
        $returnUrl .= '&' . BuyerLinkProof::PARAM . '=' . $proof;

        // ── The order's payment ─────────────────────────────────────────────
        $vmOrder = $this->loadVmOrder($orderId);
        if (!$vmOrder) {
            $this->log('plgVmConfirmedOrder: could not load order ' . $orderId, 'error', 'pay.load');
            vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
            return false;
        }

        $request = $this->buildPaymentRequest($vmOrder, $due, $returnUrl);
        if ($request === null) {
            $this->log('plgVmConfirmedOrder: order amount is zero, order ' . $orderId, 'warning', 'pay.amount');
            vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
            return false;
        }

        // One payment per order: an order bound to a payment of another app (the store's mode switched since), or to one
        // an earlier version made, takes no other, so none is made for it.
        try {
            $bound = $this->recordedPayment($orderId);
        } catch (\Throwable $e) {
            $this->logFailure('pay.record', 'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - its payment row could not be read', $e);
            $this->refusePayment('uncertain');
            return false;
        }

        if ($bound !== null && $bound['app_id'] !== $creds['app_id']) {
            $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - it is bound to payment ' . $bound['payment_id']
                . ($bound['app_id'] !== '' ? ' of another app' : ', which an earlier version made') . ', and takes no other', 'warning', 'pay.record');
            $this->refusePayment('failed');
            return false;
        }

        $api     = $this->api();
        $payment = $this->orderPayment($api, $request, $orderId);

        if (!is_array($payment)) {
            $this->refusePayment($payment);
            return false;
        }

        // The payment passed its rules (the order's reference, a status this version knows, the order's amount): only now
        // is it bound to the order, under the order row's lock, with the order marked pending there where its payment is
        // still open, before the buyer goes anywhere. It is the one payment whose events and returns change the order.
        $status  = (string) $payment['status'];
        $binding = $this->bindPayment($orderBT, $methodId, $creds['app_id'], $payment, [
            'payment_name'        => $payment_name,
            'payment_currency'    => $currency_code_3,
            'email_currency'      => $email_currency,
            'payment_order_total' => $due['value'],
        ]);

        if ($binding !== 'bound' && !($binding === 'not_awaiting' && $status === 'captured')) {
            $this->log(
                'plgVmConfirmedOrder: the buyer is not sent to pay order ' . $orderId . ' - ' . [
                    'another'      => 'it is bound to another payment than ' . $payment['paymentId'] . ', and takes no other',
                    'not_ours'     => 'it is no longer paid with a PaymentHood payment method',
                    'not_awaiting' => 'it no longer waits for its payment (its status is past it, or it ended)',
                    'failed'       => 'its payment ' . $payment['paymentId'] . ' could not be bound to it, or the order marked pending',
                ][$binding],
                'error',
                'pay.record'
            );
            // A write not known to have happened is no refusal: the buyer may try again.
            $this->refusePayment($binding === 'failed' ? 'uncertain' : 'failed');
            return false;
        }

        if ($status === 'captured') {
            // Paid already (the order confirmed again before its payment's event came): the buyer goes to the order's
            // return page, which shows it, and no pending status is written over a paid order.
            $redirectUrl = $returnUrl;
        } elseif ($status === 'created' || $status === 'pending') {
            // Its checkout session: the link is the buyer's secret, never logged, and only ever an https:// page.
            $session     = $api->createCheckoutSession((string) $payment['paymentId']);
            $redirectUrl = ApiClient::checkoutUrl($session);

            if ($redirectUrl === '') {
                $this->log('plgVmConfirmedOrder: no checkout session for order ' . $orderId . ' (none made, or its link is no https:// address)',
                    'error', 'pay.session');
                $this->refusePayment(ApiClient::isAppInactive($session) ? 'inactive' : 'uncertain');
                return false;
            }
        } elseif ($status === 'authorized') {
            // Being captured: not paid yet, and it takes no new session. The return page shows it as pending.
            $redirectUrl = $returnUrl;
        } else {
            // Failed, canceled or expired: the order's reference names a payment that has ended, and is taken by no
            // other. Its event ends the order.
            $this->log("plgVmConfirmedOrder: no payment started for order {$orderId} - its payment has ended ({$status})", 'warning', 'pay.create');
            $this->refusePayment('failed');
            return false;
        }

        // ── Preserve the cart and redirect the buyer to the checkout ────────
        // 2 = don't delete the cart, don't send email and don't redirect (VM-side).
        $cart->_confirmDone   = false;
        $cart->_dataValidated = false;
        $cart->setCartIntoSession();

        $this->log(
            'plgVmConfirmedOrder: redirecting order ' . $orderId . ' to ' . ($redirectUrl === $returnUrl ? 'its return page' : 'its checkout'),
            'info',
            'pay.redirect'
        );

        $app = Factory::getApplication();
        $app->redirect($redirectUrl);

        return true;
    }

    /**
     * The order's payment: made now, or, where the order's reference names one already, that one. Returns the payment
     * (of the order's reference, in a status this version knows, of the order's amount), or why there is
     * none: 'inactive' (the app's project is unpaid or closed), 'currency' (no gateway of the app takes it), 'uncertain'
     * (no answer, or one that tells nothing: the buyer may try again), or 'failed'.
     *
     * @return array|string
     */
    private function orderPayment(ApiClient $api, array $request, int $orderId)
    {
        $reply = $api->createPayment($request);

        // 201 a new payment; 200 the order's own, its request sent again with the same input. Any other body of a 200 or a
        // 201 (none, null, not the order's payment, a status not known) tells nothing: the outcome is not known.
        if ($reply['status'] === 201 || $reply['status'] === 200) {
            if (self::isPaymentOf($reply['json'], $request['referenceId']) && self::statusKnown($reply['json'])
                && self::sameMoney($reply['json']['amount'] ?? null, $request['amount'])) {
                return $reply['json'];
            }

            $this->log(
                'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - PaymentHood answered ' . $reply['status']
                    . ' with no payment of the order\'s reference, status and amount to go on with',
                'error',
                'pay.create'
            );
            return 'uncertain';
        }

        if ($reply['status'] === 409 && ApiClient::problem($reply)['code'] === 'referenceConflict') {
            // The order was confirmed before, with other input: its payment is the one to go on with, unless the order's
            // total changed since. A payment of another amount is never taken for the order: its buyer would pay what the
            // order no longer costs.
            $payment = $api->findPayment($request['referenceId']);

            if ($payment === null) {
                $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - its reference names a payment that could not be read', 'error', 'pay.create');
                return 'uncertain';
            }

            if (!self::isPaymentOf($payment, $request['referenceId']) || !self::sameMoney($payment['amount'] ?? null, $request['amount'])) {
                $this->log(
                    'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - the payment its reference names is not'
                        . ' one of the order\'s total (made before the order\'s total changed), or not of its reference',
                    'error',
                    'pay.create'
                );
                return 'failed';
            }

            if (!self::statusKnown($payment)) {
                $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - its payment ' . $payment['paymentId']
                    . ' has a status this version does not know', 'error', 'pay.create');
                return 'uncertain';
            }

            $this->log('plgVmConfirmedOrder: order ' . $orderId . ' has its payment already, which it goes on with', 'info', 'pay.create');
            return $payment;
        }

        if (ApiClient::isAppInactive($reply)) {
            $this->log('plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - the app is inactive (its project is unpaid or closed)', 'warning', 'pay.create');
            return 'inactive';
        }

        if (ApiClient::isCurrencyRefusal($reply)) {
            $this->log(
                'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - no gateway of the ' . $this->getActiveCredentials()['mode']
                    . ' app takes ' . $request['amount']['currency'] . ': connect one that does in the PaymentHood console',
                'error',
                'pay.create'
            );
            return 'currency';
        }

        // No answer, a fault of PaymentHood's, or too many requests: nothing is known to have failed.
        $uncertain = $reply['status'] === 0 || $reply['status'] === 429 || $reply['status'] >= 500;

        $this->log(
            'plgVmConfirmedOrder: no payment started for order ' . $orderId . ' - PaymentHood '
                . ($uncertain ? 'gave no answer to go on with' : 'refused it') . ' (' . ApiClient::describe($reply) . ')',
            'error',
            'pay.create'
        );

        return $uncertain ? 'uncertain' : 'failed';
    }

    /**
     * Tell the buyer, and a shop manager, why no payment page opens. $why: orderPayment()'s answer, or 'uncertain'. An
     * outcome that is not known (a timeout, a lost answer, a session not made) is never told as a failure: the buyer
     * tries again, for the same order.
     */
    private function refusePayment(string $why): void
    {
        switch ($why) {
            case 'inactive':
                vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_SERVICE_UNAVAILABLE_MSG'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
                return;

            case 'currency':
                vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_CURRENCY_NOT_TAKEN_MANAGER'), 'VMPAYMENT_PAYMENTHOOD_CURRENCY_NOT_TAKEN');
                return;

            case 'uncertain':
                vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), 'VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED');
                return;

            default:
                vmError(vmText::_('VMPAYMENT_PAYMENTHOOD_PAYMENT_ERROR_CREATE_FAILED'), 'VMPAYMENT_PAYMENTHOOD_PAYMENT_NOT_STARTED');
        }
    }

    /** Whether a payment's money object is the request's: the same amount, as a strict decimal string, in the same currency. */
    private static function sameMoney($a, array $b): bool
    {
        $minor = self::minorUnitsOf($a);

        return $minor !== null && $a['currency'] === $b['currency'] && $minor === self::minorUnitsOf($b);
    }

    // =========================================================================
    // Payment response received (buyer returns from hosted page)
    // =========================================================================

    /**
     * @param string      $html            The page's content, below its title
     * @param string|null $paymentResponse The page's title ("Thank you for your order"), where VirtueMart passes it
     */
    function plgVmOnPaymentResponseReceived(&$html, &$paymentResponse = null)
    {
        vmLanguage::loadJLang('com_virtuemart_orders', true);
        vmLanguage::loadJLang('com_virtuemart', true);

        $paymentmethod_id = vRequest::getInt('pm', 0);
        $order_number     = vRequest::getString('on', '');
        $order_number     = is_string($order_number) ? $order_number : '';

        $this->log("Return from hosted page | pm={$paymentmethod_id} on={$order_number}", 'info', 'return.entry');

        if (!($this->_currentMethod = $this->getVmPluginMethod($paymentmethod_id))) {
            return null; // Another method was selected, do nothing
        }
        if (!$this->selectedThisElement($this->_currentMethod->payment_element)) {
            return null;
        }

        // The buyer's proof before anything else: without it no status is synced, no order shown, no cart emptied.
        $order  = $this->buyerOrder($order_number, 'Return');
        $method = null;

        if ($order !== null) {
            // The order's own payment method sets its statuses (its billing record), never the method the address names.
            $method = $this->getVmPluginMethod((int) ($order['details']['BT']->virtuemart_paymentmethod_id ?? 0));

            if (!$method || !$this->selectedThisElement($method->payment_element)) {
                $this->log('Return: refused for order ' . (int) $order['details']['BT']->virtuemart_order_id . ' - it is not paid with a PaymentHood payment method', 'warning', 'return.method');
                $order = null;
            }
        }

        if ($order === null) {
            $message = htmlspecialchars($this->refuseBuyerPage(), ENT_QUOTES, 'UTF-8');

            // The message in place of the page's title, where VirtueMart passes it: no "Thank you for your order".
            if ($paymentResponse !== null) {
                $paymentResponse = $message;
                $html            = '';
            } else {
                $html = '<p>' . $message . '</p>';
            }

            return true;
        }

        $this->_currentMethod = $method;
        $virtuemart_order_id  = (int) $order['details']['BT']->virtuemart_order_id;

        // The order's bound payment, read from its app with its app's key (authoritative), then applied under a short lock
        // of the order's row. An uncertain lookup (a failure, an empty answer, a status not known, a read older than the
        // one applied, or one of no revision after one with) is never acted on: the card shows the order as it is here.
        $payment   = null;
        $decided   = '';
        $app       = null;
        $uncertain = false;

        if (!$this->needsSetup()) {
            [$payment, $decided, $app, $uncertain] = $this->returnLookup($virtuemart_order_id);
        }

        // The order as it is now: paid where it is confirmed, or past that (shipped, completed) with its payment decided paid.
        $orderModel = VmModel::getModel('orders');
        $order      = $orderModel->getOrder($virtuemart_order_id);
        $status     = (string) ($order['details']['BT']->order_status ?? '');
        $awaiting   = $this->isAwaitingPayment($status);
        $ended      = in_array($status, [$this->getStatusCode('refunded', 'R'), $this->getStatusCode('failed', 'X'),
            $this->getStatusCode('cancelled', 'X')], true);

        // The payment's state as known: the one decided on the payment as just read, else the order's own, its status and
        // the state its payment row last decided. Only a decided "paid" (its capture covers the order) is shown as paid.
        $state = $decided !== '' ? $decided : ($ended ? 'failed' : $this->appliedState($virtuemart_order_id));
        $paid  = $status === $this->getStatusCode('success', 'C') || (!$awaiting && !$ended && $state === 'paid');

        // A new checkout session ("Continue Payment") for a payment its buyer has not paid yet, of an order still waiting
        // for it here, at an app whose events reach the shop. Its link is the buyer's secret, shown on this page alone, and
        // only ever an https:// page.
        $redirectUrl = '';

        if ($awaiting && $payment !== null && in_array($payment['status'], ['created', 'pending'], true)) {
            if ($app['events']) {
                $redirectUrl = ApiClient::checkoutUrl($this->api($app['app_id'], $app['token'])->createCheckoutSession($payment['paymentId']));
            } else {
                $this->log('Return: no new checkout session for order ' . $virtuemart_order_id . ' - the ' . $app['mode']
                    . ' app\'s shop is not subscribed to its events: connect again', 'warning', 'return.session');
            }

            $uncertain = $uncertain || $redirectUrl === '';
        }

        $cardState = $state;
        if ($paid) {
            $cardState = 'paid';
        } elseif ($cardState === 'paid') {
            // Decided paid, but not confirmed here (an order taken back to waiting by hand, say): not shown as done.
            $cardState = 'pending';
        }

        $amount       = isset($order['details']['BT']->order_total) ? (float) $order['details']['BT']->order_total : 0.0;
        $currencyCode = $this->resolveCurrencyCode($order);

        // The Sandbox badge is the payment's: its bound app's kind, never the store's mode.
        $html = $this->renderResultCard($cardState, $virtuemart_order_id, $amount, $currencyCode, $redirectUrl,
            $app !== null && $app['mode'] === 'sandbox', $awaiting && $uncertain);

        // The cart is emptied once, on the order's first return as paid, as VirtueMart's own payment plugins do on a
        // completed payment: a later visit leaves the buyer's new cart alone. A buyer whose payment is still open, or could
        // not be read, keeps it to pay.
        if ($paid && $this->claimCartEmptying($virtuemart_order_id)) {
            VirtueMartCart::getCart()->emptyCart();
        }

        return true;
    }

    /**
     * The return page's lookup of the order's bound payment: read from its app (as the connection of this request has
     * it), with the short timeout, outside any lock; then applied under a short lock of the order's row (applyPayment()).
     *
     * @return array [the payment as read and applied, else null; the state decided on it, '' where none; its app
     *               (appOf()'s), null where the order has none bound or the app is gone; whether the lookup was uncertain]
     */
    private function returnLookup(int $orderId): array
    {
        $settings = $this->settings();

        try {
            $bound = $this->recordedPayment($orderId);
        } catch (\Throwable $e) {
            $this->logFailure('return.read', 'Return: the payment of order ' . $orderId . ' could not be read', $e);
            return [null, '', null, true];
        }

        if ($bound === null) {
            $this->log('Return: order ' . $orderId . ' has no payment recorded', 'info', 'return.read');
            return [null, '', null, false];
        }

        $app = self::appOf($settings['connection'], $bound['app_id']);

        if ($app === null) {
            $this->log('Return: the payment of order ' . $orderId . ' is of an app the shop is no longer connected to', 'warning', 'return.read');
            return [null, '', null, false];
        }

        if (!self::appActs($app, self::isSandboxMode($settings['params']))) {
            $this->log('Return: the payment of order ' . $orderId . ' is a sandbox payment, which changes no order while the store is live', 'warning', 'return.read');
            return [null, '', $app, false];
        }

        $reply = $this->api($app['app_id'], $app['token'])->getPayment($bound['payment_id']);

        if ($reply['status'] !== 200 || !self::isPayment($reply['json'], $bound['payment_id'])) {
            $this->log('Return: the payment of order ' . $orderId . ' could not be read (HTTP ' . $reply['status'] . ', or no payment of its id)', 'warning', 'return.read');
            return [null, '', $app, true];
        }

        try {
            $applied = $this->applyPayment($orderId, 'ReturnReceived', $app, $reply['json']);
        } catch (\Throwable $e) {
            $this->logFailure('return.update', 'Return: order ' . $orderId . ' could not be updated', $e);
            return [null, '', $app, true];
        }

        if ($applied['outcome'] !== 'applied') {
            $this->log('Return: nothing applied to order ' . $orderId . ' - ' . $applied['reason'], 'warning', 'return.read');
            return [null, '', $app, true];
        }

        return [$reply['json'], $applied['state'], $app, false];
    }

    /**
     * Claim the emptying of the order's cart, on its payment row: true for the first claim alone (the row had none, and
     * now has its time), so the cart is emptied once whatever the visits. False for an order with no payment row, or a
     * claim not written.
     */
    private function claimCartEmptying(int $orderId): bool
    {
        try {
            $bound = $this->recordedPayment($orderId);

            if ($bound === null || $bound['cart_emptied'] !== '') {
                return false;
            }

            $db    = Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName($this->_tablename))
                ->set($db->quoteName('paymenthood_cart_emptied') . ' = ' . $db->quote(gmdate('Y-m-d H:i:s')))
                ->where($db->quoteName('id') . ' = ' . $bound['row'])
                ->where('(' . $db->quoteName('paymenthood_cart_emptied') . ' IS NULL OR ' . $db->quoteName('paymenthood_cart_emptied')
                    . ' = ' . $db->quote('') . ')');
            $db->setQuery($query);
            $db->execute();

            return $db->getAffectedRows() === 1;
        } catch (\Throwable $e) {
            $this->logFailure('return.cart', 'Return: the emptying of the cart of order ' . $orderId . ' could not be recorded', $e);
            return false;
        }
    }

    // =========================================================================
    // Payment events — task=notify, marked as this plugin's
    // =========================================================================

    /**
     * An event of one of the shop's two apps: a CloudEvent naming a payment, which is read back from the API with that
     * app's key, and applied to its order under a short lock of the order's row when it is the payment bound to the order
     * (applyPayment()), all of it with the connection the event was authenticated with. PaymentHood sends any answer but
     * 2xx again (a live shop's event for 10 days; then it shows as failed in PaymentHood's console, whose Send all now sends
     * the shop's failed events again), so: 200 when it was processed, and when the store will never act on it (logged as
     * skipped); 400 or 401 when it is malformed or not authenticated; 5xx when it may be taken later. Each refusal or skip
     * is logged in one line, with its reason alone: never a token, a secret, a header or the body.
     */
    function plgVmOnPaymentNotification()
    {
        // Only a notify marked as the plugin's events address is ours. VirtueMart sends task=notify to every payment
        // plugin, so any other is another plugin's (the IPN of VirtueMart's PayPal, say): left alone, with no output, no
        // status code and no log line.
        if (vRequest::getString(ConnectService::EVENTS_PARAM, '') !== '1') {
            return null;
        }

        // Entry log: proves the event reached the shop. An event that was sent but left no such line never arrived
        // (its delivery, the address, the routing), whatever the lines below would say.
        $this->log(sprintf(
            'Event received | reqMethod=%s remoteIp=%s hasAuth=%d',
            $_SERVER['REQUEST_METHOD'] ?? '?',
            $_SERVER['REMOTE_ADDR'] ?? '?',
            (isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) ? 1 : 0
        ), 'info', 'event.entry');

        // The connection, read strictly: a database that fails is a 500, which PaymentHood retries, never "not connected".
        try {
            $settings = ConnectionStore::read(true);
        } catch (\Throwable $e) {
            $this->logFailure('event.auth', 'Event not taken yet: the connection could not be read', $e);
            return $this->answerEvent(500, 'not_processed');
        }

        // ── The app whose events carry this Bearer token ────────────────────
        $app = $this->eventApp($settings, $this->bearerToken());
        if ($app === null) {
            return $this->answerEvent(401, 'unauthorized');
        }

        // ── The signature, before the body is read for anything ─────────────
        // Signed are the body's bytes as they came, so it is read raw and checked before it is parsed.
        $rawBody = (string) file_get_contents('php://input');

        if (!$this->acceptEventSignature($app, $rawBody)) {
            return $this->answerEvent(401, 'unauthorized');
        }

        // ── The event ───────────────────────────────────────────────────────
        $event   = json_decode($rawBody, true);
        $eventId = is_array($event) && is_string($event['id'] ?? null) ? $event['id'] : '';

        if (!self::isCloudEvent($event)) {
            $this->log('Event refused: its body is no CloudEvent 1.0 (an id, a specversion of 1.0, a type and a source) | app=' . $app['mode'], 'warning', 'event.body');
            return $this->answerEvent(400, 'not_an_event');
        }

        // Its source names its app: the one whose token and signing secret it carries, whatever mode the shop is in. The
        // merchant API writes /apps/{appId}; an event made before its version 1, which a person may send again from the
        // console for as long as PaymentHood keeps it, /v2/apps/{appId}. Both are taken, for good.
        if (!in_array($event['source'], self::eventSources($app['app_id']), true)) {
            $this->log('Event refused: its source is not the ' . $app['mode'] . ' app, whose token it carries | id=' . $eventId, 'warning', 'event.body');
            return $this->answerEvent(400, 'another_app');
        }

        // A payment's event names its payment, which is checked before anything is skipped: a malformed event is refused as
        // such, whatever the store would do with a well-formed one.
        $paymentId = is_array($event['data'] ?? null) ? ($event['data']['paymentId'] ?? null) : null;
        if (strncmp($event['type'], 'payment.', strlen('payment.')) === 0
            && (!is_string($paymentId) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $paymentId) !== 1)) {
            $this->log('Event refused: it names no payment | id=' . $eventId, 'warning', 'event.body');
            return $this->answerEvent(400, 'no_payment');
        }

        // A test event shows the subscription works; a type this plugin does not act on is skipped, as more will come.
        if ($event['type'] !== 'payment.updated') {
            $this->log('Event taken, nothing to do | type=' . $event['type'] . ' app=' . $app['mode'] . ' id=' . $eventId, 'info', 'event.type');
            return $this->answerEvent(200);
        }

        // A sandbox payment never changes an order while the store takes live payments; the live app's always may. An event
        // the store will never act on is answered 200, skipped: any other answer is only sent again.
        if (!self::appActs($app, self::isSandboxMode($settings['params']))) {
            $this->log('Event skipped: a sandbox event changes no order while the store is in live mode | id=' . $eventId, 'info', 'event.mode');
            return $this->answerEvent(200);
        }

        // ── The payment, read back: an event tells that it changed, the payment tells what ──
        $reply = $this->api($app['app_id'], $app['token'])->getPayment($paymentId);

        if ($reply['status'] === 404) {
            $this->log('Event skipped: payment ' . $paymentId . ' is none of the ' . $app['mode'] . ' app\'s shop | id=' . $eventId, 'warning', 'event.verify');
            return $this->answerEvent(200);
        }

        if ($reply['status'] !== 200) {
            $this->log('Event not taken yet: payment ' . $paymentId . ' could not be read (HTTP ' . $reply['status'] . '), so PaymentHood sends it again | id=' . $eventId, 'error', 'event.verify');
            return $this->answerEvent(503, 'payment_not_read');
        }

        // A payment of that id, with its reference: a payment answered without one is no answer to act on.
        if (!self::isPayment($reply['json'], $paymentId) || !is_string($reply['json']['referenceId'] ?? null)) {
            $this->log('Event not taken yet: the answer for payment ' . $paymentId . ' is no payment of that id with its reference | id=' . $eventId, 'error', 'event.verify');
            return $this->answerEvent(502, 'payment_not_understood');
        }

        $payment = $reply['json'];

        // Its reference is the order's id, as the pay step made it: a reference of any other kind names no order here.
        // Nine digits at most, which any PHP's integer holds.
        $referenceId = $payment['referenceId'];
        $orderId     = preg_match('/\A[1-9][0-9]{0,8}\z/', $referenceId) === 1 ? (int) $referenceId : 0;
        $order       = $orderId > 0 ? VmModel::getModel('orders')->getOrder($orderId) : null;
        $orderBT     = $order['details']['BT'] ?? null;

        if (!is_object($orderBT) || (int) ($orderBT->virtuemart_order_id ?? 0) !== $orderId) {
            $this->log('Event skipped: the reference of payment ' . $paymentId . ' names no order of this shop | id=' . $eventId, 'warning', 'event.resolve');
            return $this->answerEvent(200);
        }

        // The order's own payment method sets its statuses: one of this plugin's.
        $method = $this->getVmPluginMethod((int) ($orderBT->virtuemart_paymentmethod_id ?? 0));
        if (!$method || !$this->selectedThisElement($method->payment_element)) {
            $this->log('Event skipped: order ' . $orderId . ' is not paid with a PaymentHood payment method | id=' . $eventId, 'warning', 'event.resolve');
            return $this->answerEvent(200);
        }
        $this->_currentMethod = $method;

        // Applied under a short lock of the order's row, where the order's binding, the revision it applied, what it is
        // owed and its status are read again: the event's payment must be the one bound to it, of its reference, and no
        // older than what it applied. The app is the event's, from the connection it was authenticated with.
        try {
            $applied = $this->applyPayment($orderId, 'Event', $app, $payment);
        } catch (\Throwable $e) {
            $this->logFailure('event.update', 'Event not taken yet: order ' . $orderId . ' could not be updated', $e);
            return $this->answerEvent(500, 'not_processed');
        }

        switch ($applied['outcome']) {
            case 'applied':
                return $this->answerEvent(200);

            case 'not_bound':
                // The event came before the pay step's binding (the two run at once): it is taken when sent again.
                $this->log('Event not taken yet: ' . $applied['reason'] . ' | id=' . $eventId, 'warning', 'event.resolve');
                return $this->answerEvent(503, 'not_recorded_yet');

            case 'not_understood':
            case 'unordered':
                // An answer of another reference, or one of no revision the order's could be weighed against: PaymentHood's
                // next answer may be one to act on.
                $this->log('Event not taken yet: ' . $applied['reason'] . ' | id=' . $eventId, 'error', 'event.verify');
                return $this->answerEvent(502, 'payment_not_understood');

            default:
                // Another payment than the order's, an order no longer of this plugin's method, a status this version does
                // not know, or a read older than the one applied: never to be acted on. An older read is expected, logged as
                // information: a payment's events come close together, and the first one's read already took the newest.
                $level = $applied['outcome'] === 'stale' ? 'info' : 'warning';
                $this->log('Event skipped: ' . $applied['reason'] . ' | id=' . $eventId, $level, 'event.resolve');
                return $this->answerEvent(200);
        }
    }

    /**
     * Answer an event: its status, and {"received":true} for one taken, {"received":false,"error":...} for any other.
     */
    private function answerEvent(int $status, string $error = ''): bool
    {
        http_response_code($status);
        echo json_encode($status >= 200 && $status < 300 ? ['received' => true] : ['received' => false, 'error' => $error]);

        return true;
    }

    /** The token of the request's "Authorization: Bearer" header, '' where it has none. */
    private function bearerToken(): string
    {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if ($authHeader === '' && function_exists('getallheaders')) {
            $headers    = getallheaders();
            $authHeader = (string) ($headers['Authorization'] ?? $headers['authorization'] ?? '');
        }

        return stripos($authHeader, 'Bearer ') === 0 ? substr($authHeader, 7) : '';
    }

    /**
     * The app whose events carry $token as their Bearer token, with its key and its signing secret: each app's shop was
     * subscribed with a token of its own at the connect. Null for none of them, and whenever the shop holds no connection
     * of shops' keys, or tokens of before 2.2.0 anywhere, which no call is made with. Both apps' tokens are compared, a
     * match or not, each in constant time.
     *
     * @param array $settings ConnectionStore::read()
     * @return array|null appOf()'s
     */
    private function eventApp(array $settings, string $token): ?array
    {
        $connection = $settings['connection'];

        if ($settings['legacy'] !== [] || !ConnectionStore::isUsable($connection)) {
            $this->log(
                'Event refused: unauthorized - the shop is not connected to PaymentHood'
                    . ($connection !== [] || $settings['legacy'] !== [] ? ' (connected by an earlier version: Reconnect to PaymentHood in the plugin settings)' : ''),
                'warning',
                'event.auth'
            );
            return null;
        }

        $found = null;

        foreach (['live', 'sandbox'] as $mode) {
            $matches = PaymentHelper::validateWebhookToken($connection[$mode . '_webhook_secret'], $token);

            // The credentials are those of the app whose token matched, by its kind, never looked up again by an id.
            if ($matches && $found === null) {
                $found = self::appOfMode($connection, $mode);
            }
        }

        if ($found === null) {
            $this->log('Event refused: unauthorized - token mismatch', 'warning', 'event.auth');
        }

        return $found;
    }

    /**
     * Whether an event carries the Standard Webhooks signature of its app's signing secret. A refusal is logged in one
     * line, with its reason alone: never the secret, a header or the body. An event is never taken unsigned: a connect
     * stores no app without its secret.
     */
    private function acceptEventSignature(array $app, string $rawBody): bool
    {
        $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
        $headers    = WebhookSignature::readHeaders($_SERVER, is_array($allHeaders) ? $allHeaders : []);
        $result     = WebhookSignature::verify(
            $app['signing_secret'],
            $headers['id'],
            $headers['timestamp'],
            $headers['signature'],
            $rawBody,
            time(),
            $clockDifference
        );

        if ($result === WebhookSignature::VALID) {
            return true;
        }

        $line = 'Event refused: unauthorized - signature ' . $result . ' | app=' . $app['mode'];
        if ($result === WebhookSignature::OUTSIDE_WINDOW) {
            $line .= sprintf(
                ' | clockDifference=%+ds (the shop\'s clock minus the signed time; at most %ds either way is taken)',
                $clockDifference,
                WebhookSignature::TOLERANCE_SECONDS
            );
        } elseif ($result === WebhookSignature::MISMATCH) {
            $line .= ' | a signing secret rotated at the PaymentHood console fails every event until the shop is'
                . ' connected again (Connect to another project, then the same project)';
        }
        $this->log($line, 'warning', 'event.signature');

        return false;
    }

    /**
     * The sources an event of an app may name: /apps/{appId}, as the merchant API writes it, and /v2/apps/{appId}, as an
     * event made before its version 1 names it.
     *
     * @return string[]
     */
    private static function eventSources(string $appId): array
    {
        return ['/apps/' . $appId, '/v2/apps/' . $appId];
    }

    /** Whether a body is a CloudEvent this plugin reads: of specversion 1.0, with an id, a type and a source, each a string. */
    private static function isCloudEvent($event): bool
    {
        if (!is_array($event) || ($event['specversion'] ?? null) !== '1.0') {
            return false;
        }

        foreach (['id', 'type', 'source'] as $attribute) {
            if (!is_string($event[$attribute] ?? null) || $event[$attribute] === '') {
                return false;
            }
        }

        return true;
    }

    // =========================================================================
    // A buyer's pages: the proof that the address is the buyer's
    // =========================================================================

    /**
     * The order named in the address of a buyer's page (on), when the address also carries the proof that it is
     * that order's buyer's (BuyerLinkProof): VirtueMart's order (getOrder()), or null. Why it is null is logged
     * with the order, never the proof.
     *
     * @param mixed  $orderNumber The order number as it came in the address
     * @param string $page        The page, for the log
     */
    private function buyerOrder($orderNumber, string $page): ?array
    {
        $orderNumber = is_string($orderNumber) ? $orderNumber : '';
        $orderId     = $orderNumber !== '' ? (int) VirtueMartModelOrders::getOrderIdByOrderNumber($orderNumber) : 0;

        if ($orderId < 1) {
            $this->log("{$page}: refused - no order " . ($orderNumber !== '' ? $orderNumber : '(none)'), 'warning', 'buyer.proof');
            return null;
        }

        $order      = VmModel::getModel('orders')->getOrder($orderId);
        $orderBT    = $order['details']['BT'] ?? null;
        $proof      = vRequest::getString(BuyerLinkProof::PARAM, '');
        $siteSecret = $this->siteSecret();

        if ($siteSecret === '') {
            // Fail closed: with no secret no proof can be told from a forged one.
            $this->log("{$page}: refused for order {$orderId} - the site has no secret (\$secret in configuration.php is empty)", 'error', 'buyer.proof');
            return null;
        }

        if ($proof === '' || $proof === null) {
            $this->log("{$page}: refused for order {$orderId} - the address has no proof", 'warning', 'buyer.proof');
            return null;
        }

        if (!is_object($orderBT)
            || !BuyerLinkProof::matches($proof, (string) ($orderBT->order_number ?? ''), (string) ($orderBT->order_pass ?? ''), $siteSecret)) {
            $this->log("{$page}: refused for order {$orderId} - the proof is wrong", 'warning', 'buyer.proof');
            return null;
        }

        return $order;
    }

    /**
     * Answer a buyer's page whose address carries no valid proof: HTTP 403. Returns the message to show, which tells
     * nothing of the order.
     */
    private function refuseBuyerPage(): string
    {
        Factory::getApplication()->setHeader('status', 403, true);

        return vmText::_('VMPAYMENT_PAYMENTHOOD_LINK_NOT_VALID');
    }

    /**
     * Whether an order of the current method still waits for its payment: in the method's pending status, or in
     * VirtueMart's own (P, the status an order is made in), and in none of the statuses a payment ends in (which the
     * merchant may have mapped to the same code). Shipped, completed and every other status are past it.
     */
    private function isAwaitingPayment(string $status): bool
    {
        $ended = [
            $this->getStatusCode('success', 'C'),
            $this->getStatusCode('refunded', 'R'),
            $this->getStatusCode('failed', 'X'),
            $this->getStatusCode('cancelled', 'X'),
        ];

        return in_array($status, [$this->getStatusCode('pending', 'P'), 'P'], true) && !in_array($status, $ended, true);
    }

    /**
     * Joomla's own secret ($secret in configuration.php), the key of every buyer's proof: '' on a site without one.
     */
    private function siteSecret(): string
    {
        return (string) Factory::getApplication()->get('secret', '');
    }

    // =========================================================================
    // Back-office order display ("View in PaymentHood" card)
    // =========================================================================

    public function plgVmOnShowOrderBEPayment($virtuemart_order_id, $method_id)
    {
        if (!$this->selectedThisByMethodId($method_id)) {
            return null; // Another method was selected, do nothing
        }
        if (!($this->_currentMethod = $this->getVmPluginMethod($method_id))) {
            return false;
        }
        if ($this->needsSetup()) {
            return '';
        }

        // The payment the pay step recorded for the order, with its app; for an order with none, its payment at the
        // active app by its reference, the order id (server-side; back-office, trusted).
        try {
            $recorded = $this->recordedPayment((int) $virtuemart_order_id);
        } catch (\Throwable $e) {
            $this->logFailure('order.card', 'The payment of order ' . (int) $virtuemart_order_id . ' could not be read', $e);
            $recorded = null;
        }

        $paymentId = $recorded['payment_id'] ?? '';
        $appId     = $recorded['app_id'] ?? '';

        if ($paymentId === '') {
            $payment   = $this->api()->findPayment((string) $virtuemart_order_id);
            $paymentId = is_string($payment['paymentId'] ?? null) ? $payment['paymentId'] : '';
            $appId     = $this->getActiveCredentials()['app_id'];
        }

        if ($paymentId === '' || $appId === '') {
            return '';
        }

        // The payment on the console, which opens it by its id, at the app it is of.
        $consoleUrl = ApiClient::CONSOLE_URL . '/apps/' . rawurlencode($appId) . '/payments/' . rawurlencode($paymentId);

        $logoLight  = htmlspecialchars(AssetVersion::url('media/plg_vmpayment_paymenthood/images/logos/paymenthood-logo-light.png'), ENT_QUOTES, 'UTF-8');
        $logoDark   = htmlspecialchars(AssetVersion::url('media/plg_vmpayment_paymenthood/images/logos/paymenthood-logo-dark.png'), ENT_QUOTES, 'UTF-8');
        $paymentEsc = htmlspecialchars($paymentId, ENT_QUOTES, 'UTF-8');
        $consoleEsc = htmlspecialchars($consoleUrl, ENT_QUOTES, 'UTF-8');

        // The light artwork, unless the admin itself is dark: the card is the admin's, dark only where Joomla 5.1
        // and later say so on <html> (data-bs-theme), and Joomla 5.0 through AdminTheme's script (data-ph-dark);
        // Joomla 4 has no dark admin. The system's dark mode alone put the light artwork on a light card there.
        AdminTheme::register();
        $doc = Factory::getDocument();
        $doc->addStyleDeclaration(
            '.ph-od-logo{height:52px;width:auto;max-width:230px;object-fit:contain;vertical-align:middle}'
            . '.ph-od-logo--dk{display:none}'
            . '[data-bs-theme="dark"] .ph-od-logo--lt,[data-ph-dark] .ph-od-logo--lt{display:none}'
            . '[data-bs-theme="dark"] .ph-od-logo--dk,[data-ph-dark] .ph-od-logo--dk{display:inline-block}'
        );

        return '<div id="ph-od-card" '
            . 'class="card p-3 d-flex flex-row justify-content-between align-items-center gap-3">'
            . '<div class="d-flex align-items-center gap-3">'
            . '<div><img src="' . $logoLight . '" alt="PaymentHood" class="ph-od-logo ph-od-logo--lt">'
            . '<img src="' . $logoDark . '" alt="" aria-hidden="true" class="ph-od-logo ph-od-logo--dk"></div>'
            . '<div><div class="fw-bold">PaymentHood</div>'
            . '<div class="text-muted small">Payment ID: <strong>' . $paymentEsc . '</strong></div></div></div>'
            . '<a href="' . $consoleEsc . '" target="_blank" rel="noopener noreferrer" '
            . 'class="btn btn-sm btn-outline-primary">' . vmText::_('VMPAYMENT_PAYMENTHOOD_VIEW_IN_CONSOLE') . '</a>'
            . '</div>';
    }

    // =========================================================================
    // Conditions (a connection, a gateway for the currency, publish up/down)
    // =========================================================================

    protected function checkConditions($cart, $method, $cart_prices)
    {
        // A shop with no connection, one with tokens of before 2.2.0 that no call is made with, one whose active app's shop
        // was not subscribed to its events, or one whose plugin table lacks a column a payment is bound with takes no
        // payment: the checkout does not offer the method.
        $notTaken = $this->whyNoPayment();

        if ($notTaken !== '') {
            if (!$this->needsSetup()) {
                $this->log('Checkout: the method is not offered - ' . $notTaken, 'warning', 'checkout.setup');
            }

            return false;
        }

        if (!empty($method->publishup)) {
            $nowDate    = Factory::getDate();
            $publish_up = Factory::getDate($method->publishup);
            if ($publish_up->toUnix() > $nowDate->toUnix()) {
                return false;
            }
        }
        if (!empty($method->publishdown)) {
            $nowDate      = Factory::getDate();
            $publish_down = Factory::getDate($method->publishdown);
            if ($publish_down->toUnix() <= $nowDate->toUnix()) {
                return false;
            }
        }

        // Nor where no gateway of the app takes the currency the order would be paid in.
        if (!$this->takesCurrency($method)) {
            return false;
        }

        return parent::checkConditions($cart, $method, $cart_prices);
    }

    /**
     * Whether a gateway of the active app takes the method's payment currency, the one the order is paid in, and is one
     * PaymentHood's checkout page offers: with a way to pay through it there (waysToPay). With none, the payer would land
     * on a page with no way to pay. Gateways that cannot be read take none: the checkout offers no payment that could not
     * start.
     */
    private function takesCurrency($method): bool
    {
        foreach ($this->gatewaysFor($method) as $gateway) {
            if (self::waysToPay($gateway) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The active app's gateways that take the method's payment currency, the one the order is paid in
     * (GET /v1/apps/{appId}/gateways?currency=...), each with its provider and its ways to pay, asked once per currency and
     * request; [] where none does, or they could not be read. An app that takes no payments (its project unpaid or closed)
     * is refused there, appInactive, as at a payment's start: it has none, and the log says it is inactive.
     */
    private function gatewaysFor($method): array
    {
        $method = clone $method;
        $code   = (string) shopFunctions::getCurrencyByID(self::getPaymentCurrency($method), 'currency_code_3');

        // an app found inactive takes no payment in any currency for the rest of the request
        if ($this->appInactive) {
            return [];
        }

        if (!array_key_exists($code, $this->currencyCache)) {
            $reply    = $code !== '' ? $this->api()->listGateways($code) : null;
            $gateways = $reply !== null ? ApiClient::gatewaysOf($reply) : null;

            $this->currencyCache[$code] = $gateways ?? [];
            $offered                    = array_filter($this->currencyCache[$code], static function (array $gateway): bool {
                return self::waysToPay($gateway) !== [];
            });

            if ($reply !== null && ApiClient::isAppInactive($reply)) {
                $this->appInactive = true;
                $this->log('Checkout: the method is not offered - the ' . $this->getActiveCredentials()['mode']
                    . ' app is inactive (its project is unpaid or closed)', 'warning', 'checkout.inactive');
            } elseif ($offered === []) {
                $this->log(
                    'Checkout: the method is not offered - ' . ($gateways === null ? 'the gateways of the app could not be read'
                        : ($gateways === [] ? 'no gateway of the app takes ' . $code
                            : 'no gateway of the app that takes ' . $code . ' is offered on PaymentHood\'s checkout page (none has a way to pay there)')),
                    'info',
                    'checkout.currency'
                );
            }
        }

        return $this->currencyCache[$code];
    }

    // =========================================================================
    // Order status update (forward only, under a short lock of the order's row)
    // =========================================================================

    /**
     * Apply a payment, as its caller read it from PaymentHood (with the short timeout, outside any lock), to its order,
     * under a short lock of the order's row. Under the lock: the order of one of this plugin's payment methods; the payment
     * the one bound to it, at its app, of the order's reference, in a status this version knows; its revision no older
     * than the one the order applied, and, once it applied one, a revision at all; then what the order is owed now (its
     * total as the locked row has it, in the payment currency) and the change from its status (decide()), written, or the
     * reason for none given. Each change goes forward from what the order is now, so an event and the buyer's return, or
     * two events, never both make it, and the buyer is notified once of each; the payment row (the state decided, the
     * read's revision, the notes written) is written last.
     *
     * @param array $app     The payment's app, from the connection the caller was authenticated with (appOf()'s)
     * @param array $payment The payment as read (isPayment()'s)
     * @return array ['outcome' => 'applied', or why nothing was: 'not_ours', 'not_bound', 'another', 'not_understood',
     *               'unknown_status', 'unordered', 'stale'; 'reason' => why, for the log; 'state' => the state decided,
     *               '' where none was]
     * @throws \Throwable when the order, its status, its history or its payment row could not be read or written
     *                    (rolled back: an event answers 500)
     */
    private function applyPayment(int $orderId, string $trigger, array $app, array $payment): array
    {
        $result    = ['outcome' => '', 'reason' => '', 'state' => ''];
        $paymentId = (string) $payment['paymentId'];
        $revision  = is_string($payment['revision'] ?? null) ? $payment['revision'] : '';

        // The name a status change's comment gives the payment's provider, read before the lock: nothing is asked of
        // PaymentHood under it.
        $providerName = $this->providerNameOf($payment);

        $this->underOrderLock($orderId, function (array $locked) use ($orderId, $trigger, $app, $payment, $paymentId, $revision, $providerName,
            &$result): void {
            $skip = static function (string $outcome, string $reason) use (&$result): void {
                $result['outcome'] = $outcome;
                $result['reason']  = $reason;
            };

            // The order's own payment method sets its statuses: one of this plugin's.
            $method = $this->getVmPluginMethod($locked['virtuemart_paymentmethod_id']);
            if (!$method || !$this->selectedThisElement($method->payment_element)) {
                $skip('not_ours', 'order ' . $orderId . ' is not paid with a PaymentHood payment method');
                return;
            }
            $this->_currentMethod = $method;

            // The payment bound to the order: the one payment whose events and returns change it.
            $bound = $this->recordedPayment($orderId);
            if ($bound === null) {
                $skip('not_bound', 'order ' . $orderId . ' has no payment recorded yet');
                return;
            }

            if ($bound['payment_id'] !== $paymentId || $bound['app_id'] !== $app['app_id']) {
                $skip('another', 'payment ' . $paymentId . ' is not the payment order ' . $orderId . ' recorded (' . $bound['payment_id']
                    . '), so it changes nothing');
                return;
            }

            if (($payment['referenceId'] ?? null) !== (string) $orderId) {
                $skip('not_understood', 'payment ' . $paymentId . ' was read with another reference than order ' . $orderId);
                return;
            }

            if (!self::statusKnown($payment)) {
                $skip('unknown_status', 'payment ' . $paymentId . ' has a status this version does not know, so it changes nothing');
                return;
            }

            // The revision the order applied orders the reads: an older one is never applied, and once one was, a read of
            // none (or of one that is no number) cannot be weighed against it.
            if (self::isRevision($bound['revision']) && !self::isRevision($revision)) {
                $skip('unordered', 'payment ' . $paymentId . ' was read with no revision to weigh against the one order ' . $orderId
                    . ' applied (' . $bound['revision'] . ')');
                return;
            }

            if (self::isOlderRevision($revision, $bound['revision'])) {
                $skip('stale', 'payment ' . $paymentId . ' was read at revision ' . $revision . ', older than the one order ' . $orderId
                    . ' applied (' . $bound['revision'] . '), so it changes nothing');
                return;
            }

            // What the order is owed now: its total as the locked row has it, in the payment currency, as the pay step
            // charges it.
            $due     = $this->amountDue($method, $locked['order_total'], $locked['payment_currency_id']);
            $state   = self::stateOf($payment, $due['currency']);
            $current = $locked['order_status'];

            [$newStatus, $note, $decided, $notes, $reason] = $this->decide($state, $current, $payment, $due, $bound['notes'], $bound['state']);

            $this->log(
                sprintf('%s: order %d in status %s, payment %s in state %s (status %s, revision %s) -> %s', $trigger, $orderId, $current,
                    $paymentId, $decided, $payment['status'], $revision !== '' ? $revision : 'none',
                    $newStatus !== null ? 'status ' . $newStatus : ($note !== null ? 'a note' : 'nothing: ' . $reason)),
                'info',
                'sync.map'
            );

            $orders = VmModel::getModel('orders');

            if ($newStatus !== null) {
                if ($orders->updateStatusForOneOrder($orderId, [
                    'order_status'      => $newStatus,
                    'customer_notified' => 1,
                    'comments'          => $this->statusComment($trigger, $decided, $payment, $providerName),
                ], true) === false) {
                    throw new \RuntimeException('The order\'s status was not written.');
                }
            } elseif ($note !== null) {
                // A note in the order's history, its status as it is, the buyer not told. The notes kept on the payment row
                // say it was written (once): they are saved below only after the history holds it, which VirtueMart does
                // not tell, so it is read back by its comment.
                $before = $this->lastHistoryId($orderId);

                if ($orders->updateStatusForOneOrder($orderId, [
                    'order_status'      => $current,
                    'customer_notified' => 0,
                    'comments'          => $note,
                ], false) === false || !$this->historyHolds($orderId, $before, $note)) {
                    throw new \RuntimeException('The note was not written in the order\'s history.');
                }
            }

            if (!$this->updatePaymentRow($bound['row'], $decided, $payment, $notes)) {
                throw new \RuntimeException('The order\'s payment row was not written.');
            }

            $result = ['outcome' => 'applied', 'reason' => '', 'state' => $decided];
        });

        return $result;
    }

    /**
     * Bind the order to its payment under a short lock of the order's row, and mark the order pending there where its
     * payment is still open (created, pending, authorized): all of it or nothing. Only for an order of one of this plugin's
     * payment methods, still waiting for its payment, bound to no payment yet (then a row of the plugin table with the
     * payment's id and app) or to this one already (nothing new). The pay step calls it only once the payment passed its
     * rules: the order's reference, a status this version knows, the order's amount.
     *
     * @return string 'bound', or why not: 'not_ours' (the order is no longer paid with one of this plugin's methods),
     *                'another' (it is bound to another payment), 'not_awaiting' (its status is past waiting for its
     *                payment, or ended), 'failed' (a write declined or not read back: none of it is kept)
     */
    private function bindPayment(object $orderBT, int $methodId, string $appId, array $payment, array $fields): string
    {
        $orderId = (int) $orderBT->virtuemart_order_id;
        $outcome = 'failed';

        try {
            $this->underOrderLock($orderId, function (array $locked) use ($orderBT, $orderId, $methodId, $appId, $payment, $fields, &$outcome): void {
                $method = $this->getVmPluginMethod($locked['virtuemart_paymentmethod_id']);
                if (!$method || !$this->selectedThisElement($method->payment_element)) {
                    $outcome = 'not_ours';
                    return;
                }

                $bound = $this->recordedPayment($orderId);

                if ($bound !== null && ($bound['payment_id'] !== $payment['paymentId'] || $bound['app_id'] !== $appId)) {
                    $outcome = 'another';
                    return;
                }

                if (!$this->isAwaitingPayment($locked['order_status'])) {
                    $outcome = 'not_awaiting';
                    return;
                }

                if ($bound === null) {
                    // Nothing is applied yet: the state, the revision and the notes are left to the first apply, but for
                    // the mark that the order is not paid yet, so the legacy reading of a row with none (decide()) is for
                    // rows from before 2.2.1 alone.
                    $this->storePSPluginInternalData($fields + [
                        'virtuemart_order_id'         => $orderId,
                        'order_number'                => (string) $orderBT->order_number,
                        'virtuemart_paymentmethod_id' => $methodId,
                        'cost_per_transaction'        => $this->_currentMethod->cost_per_transaction,
                        'cost_min_transaction'        => isset($this->_currentMethod->cost_min_transaction) ? $this->_currentMethod->cost_min_transaction : 0,
                        'cost_percent_total'          => $this->_currentMethod->cost_percent_total,
                        'tax_id'                      => $this->_currentMethod->tax_id,
                        'paymenthood_payment_id'      => (string) $payment['paymentId'],
                        'paymenthood_app_id'          => $appId,
                        'paymenthood_payment_state'   => '',
                        'paymenthood_revision'        => '',
                        'paymenthood_notes'           => '{"paid":"0"}',
                        'paymenthood_cart_emptied'    => '',
                        'paymenthood_fullresponse'    => self::kept($payment),
                    ]);

                    // VirtueMart's table swallows its own errors: the binding is what the row reads back.
                    $bound = $this->recordedPayment($orderId);

                    if ($bound === null || $bound['payment_id'] !== $payment['paymentId'] || $bound['app_id'] !== $appId) {
                        throw new \RuntimeException('The order\'s payment row was not written.');
                    }
                }

                // A payment still open: the order is marked as waiting for it before the buyer goes to pay. A write declined
                // keeps none of the binding, and sends the buyer nowhere.
                if (in_array($payment['status'], ['created', 'pending', 'authorized'], true)
                    && VmModel::getModel('orders')->updateStatusForOneOrder($orderId, [
                        'order_status'      => $this->getStatusCode('pending', 'P'),
                        'customer_notified' => 0,
                        'comments'          => 'Awaiting PaymentHood payment.',
                    ], false) === false) {
                    throw new \RuntimeException('The order was not marked pending.');
                }

                $outcome = 'bound';
            });
        } catch (\Throwable $e) {
            $this->logFailure('pay.record', 'The payment of order ' . $orderId . ' could not be bound to it', $e);
            return 'failed';
        }

        return $outcome;
    }

    /** The id of the order's latest history entry, 0 where it has none. */
    private function lastHistoryId(int $orderId): int
    {
        $db = Factory::getDbo();

        return (int) $db->setQuery(
            'SELECT MAX(' . $db->quoteName('virtuemart_order_history_id') . ') FROM ' . $db->quoteName('#__virtuemart_order_histories')
            . ' WHERE ' . $db->quoteName('virtuemart_order_id') . ' = ' . $orderId
        )->loadResult();
    }

    /**
     * Whether an entry of the order's history written after entry $before holds the note, by its comment: VirtueMart
     * writes the entry of a status update without telling whether it did. (It keeps a comment with its line breaks as
     * <br />.)
     */
    private function historyHolds(int $orderId, int $before, string $note): bool
    {
        $db       = Factory::getDbo();
        $comments = $db->setQuery(
            'SELECT ' . $db->quoteName('comments') . ' FROM ' . $db->quoteName('#__virtuemart_order_histories')
            . ' WHERE ' . $db->quoteName('virtuemart_order_id') . ' = ' . $orderId
            . ' AND ' . $db->quoteName('virtuemart_order_history_id') . ' > ' . $before
        )->loadColumn();

        foreach ((array) $comments as $comment) {
            $comment = html_entity_decode(preg_replace('#<br\s*/?>#i', '', (string) $comment), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            if (trim($comment) === trim($note)) {
                return true;
            }
        }

        return false;
    }

    /** The state the order's payment row last decided, as the return page shows it: 'paid', else 'pending'. */
    private function appliedState(int $orderId): string
    {
        try {
            $bound = $this->recordedPayment($orderId);
        } catch (\Throwable $e) {
            return 'pending';
        }

        return ($bound['state'] ?? '') === 'paid' ? 'paid' : 'pending';
    }

    /**
     * Whether a payment's revision is older than the one applied: decimal strings both, as the merchant API writes them
     * (its change time, in ticks), compared as numbers of any length. Any other revision, or none, is not compared.
     */
    private static function isOlderRevision(string $revision, string $applied): bool
    {
        if (!self::isRevision($revision) || !self::isRevision($applied)) {
            return false;
        }

        $revision = ltrim($revision, '0');
        $applied  = ltrim($applied, '0');

        return strlen($revision) !== strlen($applied) ? strlen($revision) < strlen($applied) : strcmp($revision, $applied) < 0;
    }

    private static function isRevision($value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{1,32}\z/', $value) === 1;
    }

    /**
     * What a payment's state does to its order in its current status, and what is kept of it: [new status or null, note or
     * null, the state decided (kept on the payment row), the notes as they are to be kept, why neither status nor note].
     *
     * Whether the order took its payment as paid is the plugin's own mark among the notes ('paid'): '0' when the pay step
     * binds the payment, '1' once the plugin itself confirms the order for it, never from the order's status alone, which
     * the merchant may change by hand; a row from before 2.2.1 has none, so its last decided state, or a status past
     * waiting and not ended, tells (and is marked). Each goes forward, from a status the order can be in before it:
     *   paid              the success status: only for an order still waiting for its payment, only where the captured
     *                     amount covers what the order is owed now, in its currency (a capture that does not, none, short
     *                     or in another currency, is decided pending, never paid), and only once: an order the plugin
     *                     confirmed for the payment never runs its success again, though a person put it back to waiting
     *   refunded          an order paid: the refunded status (a refund in full), from any other, one cancelled by hand too;
     *                     an order never paid that still waits for its payment: the cancelled status, as its payment did not
     *                     go through; any other: its status as it is, the refund noted once
     *   dispute_lost      an order paid: the failed status, but for one refunded, failed or cancelled already; one never
     *                     paid that still waits for its payment: the cancelled status; any other: its status as it is, the
     *                     lost dispute noted once
     *   failed, expired   the failed status; canceled, the cancelled status: only for an order still waiting for its payment
     *   dispute_open, partially_refunded, held   a note in the order's history, its status as it is
     *   pending           nothing yet; an authorized payment held for review is noted
     * A note tells what the payment captured, its refund, its dispute with the dispute's reason, and why it is held: each
     * part once for what it tells, the dispute's while it is open or lost, the hold's while the payment is held for that
     * reason (a dispute beside it too); an amount refunded once. A status change's comment tells the refund and the dispute,
     * so they are marked told with it, and the never paid order a refund cancelled gets no second line of it.
     *
     * @param array  $due     amountDue()'s: what the order is owed now
     * @param array  $notes   The notes the order's payment row keeps: each kind's value when its part was told, and 'paid'
     * @param string $applied The state the order's payment row last decided ('' before the first)
     */
    private function decide(string $state, string $current, array $payment, array $due, array $notes, string $applied): array
    {
        $success    = $this->getStatusCode('success', 'C');
        $refunded   = $this->getStatusCode('refunded', 'R');
        $failed     = $this->getStatusCode('failed', 'X');
        $cancelled  = $this->getStatusCode('cancelled', 'X');
        $awaiting   = $this->isAwaitingPayment($current);
        $isEnded    = in_array($current, [$refunded, $failed, $cancelled], true);
        $notWaiting = "its status {$current} is not waiting for payment";

        $paid          = isset($notes['paid']) ? $notes['paid'] === '1' : ($applied === 'paid' || (!$awaiting && !$isEnded));
        $notes['paid'] = $paid ? '1' : '0';

        $hold = self::holdOf($payment, $state);

        if (!in_array($payment['dispute']['status'] ?? null, ['open', 'lost'], true)) {
            unset($notes['dispute']);
        }

        if ($hold === null) {
            unset($notes['hold']);
        }

        $reversal = self::disputeNote($payment) + self::refundNote($payment);
        $parts    = $reversal + self::holdNote($payment, $hold);

        switch ($state) {
            case 'paid':
                $short = self::shortOfOrder($payment, $due);

                if ($short !== '') {
                    return [null, null, 'pending', $notes, $short];
                }

                // Confirmed once: an order the plugin confirmed for this payment never runs its success again (its mails,
                // stock), though a person put it back to waiting; and only the plugin's own confirmation marks it paid.
                if ($paid) {
                    return [null, null, 'paid', $notes, 'it was confirmed for this payment already, and is never confirmed again'];
                }

                if (!$awaiting) {
                    return [null, null, 'paid', $notes, $notWaiting];
                }

                $notes['paid'] = '1';

                return [$success, null, 'paid', $notes, ''];

            case 'refunded':
                $to = $paid ? ($current !== $refunded ? $refunded : null) : ($awaiting ? $cancelled : null);

                return $to !== null ? [$to, null, $state, self::marked($notes, $reversal), ''] : self::noteOnce($notes, $parts, $state);

            case 'dispute_lost':
                $to = $isEnded ? null : ($paid ? $failed : ($awaiting ? $cancelled : null));

                return $to !== null ? [$to, null, $state, self::marked($notes, $reversal), ''] : self::noteOnce($notes, $parts, $state);

            case 'failed':
            case 'expired':
                return $awaiting ? [$failed, null, $state, $notes, ''] : [null, null, $state, $notes, $notWaiting];

            case 'canceled':
                return $awaiting ? [$cancelled, null, $state, $notes, ''] : [null, null, $state, $notes, $notWaiting];

            case 'dispute_open':
            case 'partially_refunded':
            case 'held':
                return self::noteOnce($notes, $parts, $state);

            default:
                return $parts !== [] ? self::noteOnce($notes, $parts, 'pending') : [null, null, 'pending', $notes, 'it changes nothing yet'];
        }
    }

    /** The notes with these parts marked told, as a status change's comment tells them. */
    private static function marked(array $notes, array $parts): array
    {
        foreach ($parts as $kind => [$value]) {
            $notes[$kind] = $value;
        }

        return $notes;
    }

    /**
     * Why a payment is held back, as its note tells it, or null: held for review ('review', an authorized payment too);
     * and of a capture that its state notes, a refund on its way ('refund'), an outcome not known yet ('unknown'), or, held
     * for none of these, 'other'.
     */
    private static function holdOf(array $payment, string $state): ?string
    {
        return match (true) {
            ($payment['review']['status'] ?? null) === 'held'                       => 'review',
            !in_array($state, ['held', 'dispute_open', 'partially_refunded'], true) => null,
            ($payment['pendingOperation'] ?? null) === 'refund'                     => 'refund',
            ($payment['lastOperationResult'] ?? null) === 'unknown'                 => 'unknown',
            $state === 'held'                                                       => 'other',
            default                                                                 => null,
        };
    }

    /**
     * One note of the parts not written yet, each kind once for each value of it (the dispute's state, the amount refunded,
     * why the payment is held): decide()'s answer, with each value kept among the notes only where its part is written.
     *
     * @param array $parts kind => [its value, its sentence]
     */
    private static function noteOnce(array $notes, array $parts, string $state): array
    {
        $sentences = [];

        foreach ($parts as $kind => [$value, $sentence]) {
            // 2.2.0 kept an open dispute as 'open', with no reason: the same dispute, its value taken up silently.
            $told = ($notes[$kind] ?? null) === $value
                || ($kind === 'dispute' && ($notes[$kind] ?? null) === 'open' && strncmp($value, 'open ', 5) === 0);

            if (!$told) {
                $sentences[] = $sentence;
            }

            $notes[$kind] = $value;
        }

        return $sentences === [] ? [null, null, $state, $notes, 'noted already'] : [null, implode(' ', $sentences), $state, $notes, ''];
    }

    /**
     * The note of a dispute open or lost, and the value it is told once for: its state and its reason (a short hash of it,
     * the notes' column being short; '-' for none, so a bare 'open' is 2.2.0's alone), so a reason given later is told too.
     * The note names what the payment captured, and the dispute's reason where it is given. None for any other.
     */
    private static function disputeNote(array $payment): array
    {
        $status = $payment['dispute']['status'] ?? null;

        if (!in_array($status, ['open', 'lost'], true)) {
            return [];
        }

        $reason = self::told($payment['dispute']['reason'] ?? null);
        $key    = $status === 'open' ? 'VMPAYMENT_PAYMENTHOOD_NOTE_DISPUTE_OPEN' : 'VMPAYMENT_PAYMENTHOOD_NOTE_DISPUTE_LOST';
        $value  = $status . ' ' . ($reason !== '' ? substr(md5($reason), 0, 8) : '-');

        return ['dispute' => [$value, vmText::sprintf($key, $payment['paymentId'], self::amountOf($payment['capturedAmount'] ?? null))
            . ($reason !== '' ? ' ' . vmText::sprintf('VMPAYMENT_PAYMENTHOOD_NOTE_DISPUTE_REASON', $reason) : '')]];
    }

    /** The note of what was refunded, beside what was captured; none where no amount above zero is told in the strict form. */
    private static function refundNote(array $payment): array
    {
        $minor = self::minorUnitsOf($payment['refundedAmount'] ?? null);

        if ($minor === null || $minor === '0') {
            return [];
        }

        $amount = self::money($payment['refundedAmount']);

        return ['refund' => [$amount, vmText::sprintf('VMPAYMENT_PAYMENTHOOD_NOTE_REFUND', $amount, $payment['paymentId'],
            self::amountOf($payment['capturedAmount'] ?? null))]];
    }

    /**
     * The note of a payment held back for this reason (holdOf()'s), and the value it is told once for: the reason and what
     * the payment captured ('-' for none), so a hold of an authorized payment that is captured while it holds is told
     * again, with what was captured. The note names what it captured, or for an authorized payment held for review, what
     * was authorized. None where it is not held.
     */
    private static function holdNote(array $payment, ?string $hold): array
    {
        if ($hold === null) {
            return [];
        }

        $captured = $payment['capturedAmount'] ?? null;
        $value    = $hold . ' ' . (self::minorUnitsOf($captured) !== null ? self::money($captured) : '-');

        if ($hold === 'review' && ($payment['status'] ?? null) !== 'captured') {
            return ['hold' => [$value, vmText::sprintf('VMPAYMENT_PAYMENTHOOD_NOTE_HOLD_REVIEW_AUTHORIZED', $payment['paymentId'],
                self::amountOf($payment['amount'] ?? null))]];
        }

        $key = ['review' => 'VMPAYMENT_PAYMENTHOOD_NOTE_HOLD_REVIEW', 'refund' => 'VMPAYMENT_PAYMENTHOOD_NOTE_HOLD_REFUND',
            'unknown' => 'VMPAYMENT_PAYMENTHOOD_NOTE_HOLD_UNKNOWN', 'other' => 'VMPAYMENT_PAYMENTHOOD_NOTE_HOLD'][$hold];

        return ['hold' => [$value, vmText::sprintf($key, $payment['paymentId'], self::amountOf($captured))]];
    }

    /** An amount as a note says it, "12.50 EUR"; where it is none in the strict form, "not told". */
    private static function amountOf($money): string
    {
        return self::minorUnitsOf($money) !== null ? self::money($money) : vmText::_('VMPAYMENT_PAYMENTHOOD_NOTE_NO_AMOUNT');
    }

    /** A text PaymentHood tells (a dispute's reason), in letters, digits, spaces and . , _ : - alone, 100 at most; '' for none. */
    private static function told($text): string
    {
        return is_string($text) ? trim(substr((string) preg_replace('/[^A-Za-z0-9 .,_:-]/', '', $text), 0, 100)) : '';
    }

    /**
     * The name a status change's comment gives a payment's provider, as it writes it ("Stripe", "Authorize.Net"): from
     * PaymentHood's list of providers (Service\ProviderList, which the site keeps an hour, read with the short timeout where
     * it is not kept), else, where the list can't be read or names it not, its word ("stripe"); '' for a payment that names
     * none. Asked only of a payment whose read may change its order's status (captured, or ended unpaid): the comment of a
     * status change alone names it. Its caller asks before the order's row is locked.
     */
    private function providerNameOf(array $payment): string
    {
        $type = self::told($payment['provider']['type'] ?? null);

        if ($type === '' || !in_array($payment['status'] ?? null, ['captured', 'failed', 'canceled', 'expired'], true)) {
            return $type;
        }

        if ($this->providers === null) {
            try {
                $this->providers = ProviderList::read([$this, 'log'], true);
            } catch (\Throwable $e) {
                $this->logFailure('sync.provider', 'The providers\' names could not be read', $e);
                $this->providers = [];
            }
        }

        // A name in letters, digits, spaces and . , _ : - ( ) alone, as a comment of the order's history takes it.
        $name = trim(substr((string) preg_replace('/[^A-Za-z0-9 .,_:()-]/', '', ProviderList::nameOf($type, $this->providers)), 0, 100));

        return $name !== '' ? $name : $type;
    }

    /**
     * The comment of a status change: the state, what was captured and refunded, the dispute with its reason, the provider
     * (by its name, providerNameOf()'s), its transaction id and the payment.
     */
    private function statusComment(string $trigger, string $state, array $payment, string $provider): string
    {
        $transactionId = is_string($payment['provider']['transactionId'] ?? null) ? $payment['provider']['transactionId'] : '';
        $captured      = self::minorUnitsOf($payment['capturedAmount'] ?? null) !== null ? self::money($payment['capturedAmount']) : '';
        $refunded      = !in_array(self::minorUnitsOf($payment['refundedAmount'] ?? null), [null, '0'], true) ? self::money($payment['refundedAmount']) : '';
        $dispute       = self::told($payment['dispute']['status'] ?? null);
        $reason        = self::told($payment['dispute']['reason'] ?? null);

        return "Status changed by PaymentHood {$trigger}. State: {$state}."
            . ($captured !== '' ? " Captured: {$captured}." : '')
            . ($refunded !== '' ? " Refunded: {$refunded}." : '')
            . ($dispute !== '' ? " Dispute: {$dispute}" . ($reason !== '' ? ", reason: {$reason}" : '') . '.' : '')
            . ($provider !== '' ? " Provider: {$provider}." : '')
            . ($transactionId !== '' ? " TxID: {$transactionId}." : '')
            . ' PaymentID: ' . $payment['paymentId'] . '.';
    }

    /**
     * Run $change with the order's row as it is now (its status, its payment method, its total and its payment
     * currency), read under the lock of the row (SELECT ... FOR UPDATE, in a transaction), so what it decides on is what
     * it writes over. Nothing is asked of PaymentHood under it: the lock is short. The change commits with the lock's
     * release; a failure rolls it back and is thrown.
     *
     * @param callable $change fn(array $locked): void
     */
    private function underOrderLock(int $orderId, callable $change): void
    {
        $db = Factory::getDbo();
        $db->transactionStart();

        try {
            $row = $db->setQuery(
                'SELECT ' . implode(', ', $db->quoteName(['order_status', 'virtuemart_paymentmethod_id', 'order_total', 'payment_currency_id']))
                . ' FROM ' . $db->quoteName('#__virtuemart_orders')
                . ' WHERE ' . $db->quoteName('virtuemart_order_id') . ' = ' . $orderId . ' FOR UPDATE'
            )->loadAssoc();

            if (!is_array($row)) {
                throw new \RuntimeException('Order ' . $orderId . ' was not found.');
            }

            $change([
                'order_status'                => (string) ($row['order_status'] ?? ''),
                'virtuemart_paymentmethod_id' => (int) ($row['virtuemart_paymentmethod_id'] ?? 0),
                'order_total'                 => (string) ($row['order_total'] ?? '0'),
                'payment_currency_id'         => (int) ($row['payment_currency_id'] ?? 0),
            ]);
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();
            throw $e;
        }
    }

    /** The statuses of a payment of the merchant API; any other, or none, is one this version does not know. */
    private const STATUSES = ['created', 'pending', 'authorized', 'captured', 'failed', 'canceled', 'expired'];

    /** Whether a payment's status is one of the merchant API's that this version knows. */
    private static function statusKnown(array $payment): bool
    {
        return is_string($payment['status'] ?? null) && in_array($payment['status'], self::STATUSES, true);
    }

    /**
     * What a payment is for its order, whose currency is $currency:
     *   'paid'                captured and ready to fulfil (no review hold, refund, open or lost dispute, or unknown outcome)
     *   'refunded'            captured, and refunded in full
     *   'dispute_lost'        captured, with a lost dispute
     *   'dispute_open'        captured, with an open dispute (a part refunded beside it too)
     *   'partially_refunded'  captured, with a part refunded
     *   'held'                captured, and held back otherwise (held for review, a refund on its way, an outcome a person
     *                         checks, a refund that can't be weighed), which changes no status
     *   'failed', 'canceled', 'expired'  ended unpaid
     *   'pending'             not paid yet (created, pending, authorized), which changes nothing yet
     *   'unknown'             a status this version does not know, or none: nothing is done with it
     * A refund is weighed against the captured amount alone, both in the order's currency and in the strict form of
     * the merchant API's money (minorUnitsOf()): one that is not tells nothing of the whole, and moves nothing.
     */
    private static function stateOf(array $payment, string $currency): string
    {
        if (!self::statusKnown($payment)) {
            return 'unknown';
        }

        $status = $payment['status'];

        if ($status === 'captured') {
            $captured = self::minorUnitsIn($payment['capturedAmount'] ?? null, $currency);
            $refunded = self::minorUnitsIn($payment['refundedAmount'] ?? null, $currency);
            $dispute  = is_array($payment['dispute'] ?? null) ? ($payment['dispute']['status'] ?? null) : null;
            $refund   = $captured !== null && $refunded !== null ? $refunded : '0';

            if ($refund !== '0' && $captured !== '0' && self::compareMinorUnits($refund, $captured) >= 0) {
                return 'refunded';
            }

            if ($dispute === 'lost') {
                return 'dispute_lost';
            }

            if ($dispute === 'open') {
                return 'dispute_open';
            }

            if ($refund !== '0') {
                return 'partially_refunded';
            }

            return ($payment['readyForFulfillment'] ?? false) === true ? 'paid' : 'held';
        }

        return in_array($status, ['failed', 'canceled', 'expired'], true) ? $status : 'pending';
    }

    /**
     * Why a payment's captured amount does not cover what the order is owed now, '' where it does: in the order's
     * currency, at least its total in it. A payment with no captured amount in the strict form covers nothing.
     *
     * @param array $due amountDue()'s
     */
    private static function shortOfOrder(array $payment, array $due): string
    {
        $captured = $payment['capturedAmount'] ?? null;
        $minor    = self::minorUnitsOf($captured);

        if ($minor === null) {
            return 'the payment has no captured amount (a decimal string of no more decimals than its currency has, in a currency)';
        }

        if ($captured['currency'] !== $due['currency']) {
            return 'the captured amount is in ' . $captured['currency'] . ', not in ' . $due['currency'] . ', which the order is owed in';
        }

        $owed = self::minorUnitsOf($due);

        return $owed !== null && $owed !== '0' && self::compareMinorUnits($minor, $owed) >= 0
            ? ''
            : 'the captured amount does not cover what the order is owed now, ' . $due['value'] . ' ' . $due['currency'];
    }

    /**
     * What an order is owed: its total (in the vendor's currency) in the method's payment currency for the order, as the
     * pay step charges it. ['value' => decimal text in the payment currency's decimals (Helper\CurrencyDecimals: "1234" of
     * JPY, "12.50" of EUR), 'currency' => its ISO 4217 code]
     *
     * In the vendor's own currency it is the order's total, in another payment currency VirtueMart's conversion at its
     * rate; either rounded once, half up, to the payment currency's decimals, as the buyer is shown it
     * (CurrencyDecimals::format(): a yen fraction a tax left, 1234.5, is "1235").
     *
     * @param mixed $orderTotal        The order's order_total
     * @param mixed $paymentCurrencyId The order's payment_currency_id
     */
    private function amountDue($method, $orderTotal, $paymentCurrencyId): array
    {
        $method = clone $method;
        self::getPaymentCurrency($method, $paymentCurrencyId);
        $currency = (string) shopFunctions::getCurrencyByID($method->payment_currency, 'currency_code_3');
        $vendor   = VmModel::getModel('vendor')->getVendorAndAcceptedCurrencies($method->virtuemart_vendor_id);
        $value    = (int) $method->payment_currency === (int) ($vendor['vendor_currency'] ?? 0)
            ? (float) $orderTotal
            : (float) (vmPSPlugin::getAmountInCurrency($orderTotal, $method->payment_currency)['value'] ?? 0);

        return ['value' => CurrencyDecimals::format($value, $currency), 'currency' => $currency];
    }

    /**
     * A money object's amount in its currency's minor units (cents of EUR, yen of JPY), as a string of digits ('0' for
     * none): null unless it is the merchant API's strict form, a value that is a decimal string of digits with no more
     * decimals than its currency has (no sign, no exponent, never a number) and a currency of three capitals.
     */
    private static function minorUnitsOf($money): ?string
    {
        if (!is_array($money) || !is_string($money['value'] ?? null) || !is_string($money['currency'] ?? null)
            || preg_match('/\A[A-Z]{3}\z/', $money['currency']) !== 1) {
            return null;
        }

        return CurrencyDecimals::minorUnits($money['value'], $money['currency']);
    }

    /** minorUnitsOf() of a money object in $currency alone, else null. */
    private static function minorUnitsIn($money, string $currency): ?string
    {
        return is_array($money) && ($money['currency'] ?? null) === $currency ? self::minorUnitsOf($money) : null;
    }

    /**
     * -1, 0 or 1 as minor units $a are fewer than, as many as, or more than minor units $b of the same currency
     * (minorUnitsOf()'s, of any length).
     */
    private static function compareMinorUnits(string $a, string $b): int
    {
        return strlen($a) !== strlen($b) ? (strlen($a) < strlen($b) ? -1 : 1) : (strcmp($a, $b) <=> 0);
    }

    /** A money object in the strict form as a note says it, in its currency's decimals: "2.50 EUR", "500 JPY". */
    private static function money(array $money): string
    {
        return CurrencyDecimals::fromMinorUnits((string) self::minorUnitsOf($money), $money['currency']) . ' ' . $money['currency'];
    }

    /** Whether an answer is a payment of this id, with its status. */
    private static function isPayment($json, string $paymentId): bool
    {
        return is_array($json) && ($json['paymentId'] ?? null) === $paymentId && is_string($json['status'] ?? null) && $json['status'] !== '';
    }

    /** Whether an answer is a payment with this reference: an id, a status and the reference. */
    private static function isPaymentOf($json, string $referenceId): bool
    {
        return is_array($json) && is_string($json['paymentId'] ?? null) && $json['paymentId'] !== ''
            && ($json['referenceId'] ?? null) === $referenceId && is_string($json['status'] ?? null) && $json['status'] !== '';
    }

    /**
     * Read a per-method status code from the current method's vmconfig params.
     */
    private function getStatusCode(string $key, string $default): string
    {
        $field = 'status_' . $key;
        if (!empty($this->_currentMethod) && !empty($this->_currentMethod->{$field})) {
            return (string) $this->_currentMethod->{$field};
        }
        return $default;
    }

    // =========================================================================
    // The order's payment, recorded on the plugin table
    // =========================================================================

    /**
     * The payment bound to the order: the latest row of the plugin table for the order that names one, or null. A failure
     * to read throws: "none yet" and "could not be read" are not the same answer.
     *
     * @return array|null ['row' => int, 'payment_id' => string, 'app_id' => string, 'state' => string (the state last
     *                    decided, '' before the first), 'revision' => string (its read's revision, '' where none),
     *                    'notes' => array (each kind's value when its note was written), 'cart_emptied' => string ('' until
     *                    the cart was emptied), 'owed' => float, 'currency' => string]
     */
    private function recordedPayment(int $orderId): ?array
    {
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['id', 'paymenthood_payment_id', 'paymenthood_app_id', 'paymenthood_payment_state',
                'paymenthood_revision', 'paymenthood_notes', 'paymenthood_cart_emptied', 'payment_order_total', 'payment_currency']))
            ->from($db->quoteName($this->_tablename))
            ->where($db->quoteName('virtuemart_order_id') . ' = ' . $orderId)
            ->where($db->quoteName('paymenthood_payment_id') . ' <> ' . $db->quote(''))
            ->order($db->quoteName('id') . ' DESC')
            ->setLimit(1);
        $db->setQuery($query);
        $row = $db->loadAssoc();

        if (!is_array($row)) {
            return null;
        }

        $notes = json_decode((string) ($row['paymenthood_notes'] ?? ''), true);

        return [
            'row'          => (int) $row['id'],
            'payment_id'   => (string) $row['paymenthood_payment_id'],
            'app_id'       => (string) ($row['paymenthood_app_id'] ?? ''),
            'state'        => (string) ($row['paymenthood_payment_state'] ?? ''),
            'revision'     => (string) ($row['paymenthood_revision'] ?? ''),
            'notes'        => is_array($notes) ? array_filter($notes, 'is_string') : [],
            'cart_emptied' => (string) ($row['paymenthood_cart_emptied'] ?? ''),
            'owed'         => (float) ($row['payment_order_total'] ?? 0),
            'currency'     => (string) ($row['payment_currency'] ?? ''),
        ];
    }

    /**
     * Write what was applied on the order's payment row: the state decided, the read's revision (where it is one, as
     * the merchant API writes them), the notes written, the provider's transaction id, the payment as kept.
     */
    private function updatePaymentRow(int $rowId, string $decided, array $payment, array $notes): bool
    {
        $db    = Factory::getDbo();
        $query = $db->getQuery(true)
            ->update($db->quoteName($this->_tablename))
            ->set($db->quoteName('paymenthood_payment_state') . ' = ' . $db->quote($decided))
            ->set($db->quoteName('paymenthood_notes') . ' = ' . $db->quote($notes === [] ? '' : (string) json_encode($notes, JSON_UNESCAPED_SLASHES)))
            ->set($db->quoteName('paymenthood_fullresponse') . ' = ' . $db->quote(self::kept($payment)))
            ->where($db->quoteName('id') . ' = ' . $rowId);

        if (self::isRevision($payment['revision'] ?? null)) {
            $query->set($db->quoteName('paymenthood_revision') . ' = ' . $db->quote($payment['revision']));
        }

        $transactionId = $payment['provider']['transactionId'] ?? null;
        if (is_string($transactionId) && $transactionId !== '') {
            $query->set($db->quoteName('paymenthood_transaction_id') . ' = ' . $db->quote($transactionId));
        }

        $db->setQuery($query);

        return $db->execute() !== false;
    }

    /**
     * The payment as the plugin table keeps it: its JSON, with no secret of a form the plugin knows in it, a link
     * carrying the buyer's proof among them.
     */
    private static function kept(array $payment): string
    {
        return PaymentHelper::scrub((string) json_encode($payment, JSON_UNESCAPED_SLASHES));
    }

    // =========================================================================
    // API factory + credentials (global #__extensions params)
    // =========================================================================

    /**
     * The client of an app: the active app's, unless another app's id and key are given (an event's, a payment's).
     */
    private function api(?string $appId = null, ?string $key = null): ApiClient
    {
        if ($appId === null || $key === null) {
            $creds = $this->getActiveCredentials();
            $appId = $creds['app_id'];
            $key   = $creds['token'];
        }

        return new ApiClient((string) $appId, (string) $key, [$this, 'log']);
    }

    /** The plugin's global settings and its connection, read once per request (ConnectionStore::read()). */
    private function settings(): array
    {
        if ($this->settings === null) {
            $this->settings = ConnectionStore::read();
        }

        return $this->settings;
    }

    /**
     * The active (sandbox/live) app, as the settings form's sandbox choice names it: its id and its shop's key, whether
     * the connection is one to take payments with, and the site's public address.
     */
    public function getActiveCredentials(): array
    {
        if ($this->activeCredentials !== null) {
            return $this->activeCredentials;
        }

        $settings   = $this->settings();
        $connection = $settings['connection'];
        $isSandbox  = self::isSandboxMode($settings['params']);
        $prefix     = $isSandbox ? 'sandbox_' : 'live_';

        $this->activeCredentials = [
            'mode'         => $isSandbox ? 'sandbox' : 'live',
            'app_id'       => (string) ($connection[$prefix . 'app_id'] ?? ''),
            'token'        => (string) ($connection[$prefix . 'token'] ?? ''),
            'usable'       => $settings['legacy'] === [] && ConnectionStore::isUsable($connection),
            'events'       => ($connection[$prefix . 'events'] ?? '') === '1',
            'site_url'     => ConnectService::siteUrl($connection),
            'sandbox_flag' => $isSandbox,
        ];

        return $this->activeCredentials;
    }

    /**
     * Whether the shop has no connection to make a call with: none, or none of shops' keys whole (both keys, both events'
     * tokens and both signing secrets), or tokens of before 2.2.0 left anywhere, which no call is made with.
     */
    public function needsSetup(): bool
    {
        $creds = $this->getActiveCredentials();
        return !$creds['usable'] || $creds['app_id'] === '';
    }

    /**
     * Why the checkout does not offer PaymentHood and no payment may start, '' where it may: a connection to make calls
     * with, whose active app's shop the connect subscribed to its events, and a plugin table with every column a payment is
     * bound and applied with. Where the events step failed, no payment starts until a connect redoes it: a payment whose
     * events never reach the shop changes its order only if the buyer comes back.
     */
    private function whyNoPayment(): string
    {
        if ($this->needsSetup()) {
            return 'the shop is not connected to PaymentHood';
        }

        if (!$this->getActiveCredentials()['events']) {
            return 'the ' . $this->getActiveCredentials()['mode'] . ' app\'s shop is not subscribed to its events: connect again';
        }

        if ($this->missingColumns === false) {
            $this->missingColumns = PaymentTable::missingColumns();
        }

        if ($this->missingColumns !== []) {
            return 'the plugin\'s table ' . ($this->missingColumns === null ? 'is not there, or could not be read'
                : 'lacks the columns ' . implode(', ', $this->missingColumns)) . ': save one of its payment methods, which adds them';
        }

        return '';
    }

    /** Whether the settings form's sandbox choice is on: a store not set takes sandbox payments. */
    private static function isSandboxMode(array $params): bool
    {
        return (int) ($params['sandbox'] ?? 1) === 1;
    }

    /**
     * The app of a connection with this id: appOfMode()'s, or null for an app it is not connected to (any more).
     */
    private static function appOf(array $connection, string $appId): ?array
    {
        foreach (['live', 'sandbox'] as $mode) {
            if ($appId !== '' && ($connection[$mode . '_app_id'] ?? '') === $appId) {
                return self::appOfMode($connection, $mode);
            }
        }

        return null;
    }

    /**
     * The app of a connection of a kind: ['mode' => 'live'|'sandbox', 'app_id', 'token' (its shop's key),
     * 'signing_secret', 'events' (whether the connect subscribed its shop to its events)].
     */
    private static function appOfMode(array $connection, string $mode): array
    {
        return [
            'mode'           => $mode,
            'app_id'         => (string) ($connection[$mode . '_app_id'] ?? ''),
            'token'          => (string) ($connection[$mode . '_token'] ?? ''),
            'signing_secret' => (string) ($connection[$mode . '_webhook_signing_secret'] ?? ''),
            'events'         => ($connection[$mode . '_events'] ?? '') === '1',
        ];
    }

    /** Whether an app's payments may change orders: the live app's always, the sandbox app's in sandbox mode alone. */
    private static function appActs(array $app, bool $sandboxMode): bool
    {
        return $app['mode'] === 'live' || $sandboxMode;
    }

    /**
     * Log an unexpected failure by its class and place alone: a database or an HTTP error's message may quote its
     * statement or its request.
     */
    private function logFailure(string $stage, string $what, \Throwable $e): void
    {
        $this->log(sprintf('%s | exception=%s at=%s:%d', $what, get_class($e), basename($e->getFile()), $e->getLine()), 'error', $stage);
    }

    // =========================================================================
    // VirtueMart order DB helpers
    // =========================================================================

    /**
     * The order with its buyer, as the bill-to address names them: what the payment's customer is made of.
     */
    private function loadVmOrder(int $orderId): ?object
    {
        try {
            $db    = Factory::getDbo();
            $order = $db->setQuery(
                'SELECT o.*, ui.first_name, ui.last_name, ui.email, ui.phone_1'
                . ' FROM `#__virtuemart_orders` o'
                . ' LEFT JOIN `#__virtuemart_order_userinfos` ui'
                . '   ON ui.virtuemart_order_id = o.virtuemart_order_id AND ui.address_type = \'BT\''
                . ' WHERE o.`virtuemart_order_id` = ' . (int) $orderId
            )->loadObject();
            return $order ?: null;
        } catch (\Exception $e) {
            $this->log('loadVmOrder error: ' . $e->getMessage(), 'error', 'order.load');
            return null;
        }
    }

    /**
     * Resolve the currency code (3-letter) from a VM order array.
     */
    private function resolveCurrencyCode(array $order): string
    {
        if (!empty($order['details']['BT']->order_currency)) {
            $code = shopFunctions::getCurrencyByID((int) $order['details']['BT']->order_currency, 'currency_code_3');
            if ($code) {
                return (string) $code;
            }
        }
        if (!empty($order['details']['BT']->user_currency_id)) {
            $code = shopFunctions::getCurrencyByID((int) $order['details']['BT']->user_currency_id, 'currency_code_3');
            if ($code) {
                return (string) $code;
            }
        }
        return 'USD';
    }

    /**
     * The order's payment request (POST /v1/apps/{appId}/payments): the order's id as its reference and as its order,
     * what it is owed in the payment currency (amountDue()'s), automatic capture, its customer, and the buyer's return
     * address. null for an order of nothing to pay.
     *
     * The customer is the shop's own id of the buyer: USER-<VirtueMart user id>, or for a guest guest-<order id>, the same
     * at each try of the order, so the order's request sent again is the same input. With it go the names, the e-mail and
     * the telephone of the bill-to address; the telephone only in E.164, which is the one form PaymentHood keeps. Every
     * field PaymentHood does not know is refused, so nothing else is sent.
     */
    private function buildPaymentRequest(object $order, array $due, string $returnUrl): ?array
    {
        $orderId = (int) ($order->virtuemart_order_id ?? 0);

        if ((float) $due['value'] <= 0) {
            return null;
        }

        $userId   = (int) ($order->virtuemart_user_id ?? 0);
        $customer = ['customerId' => $userId > 0 ? 'USER-' . $userId : 'guest-' . $orderId];

        foreach (['givenName' => 'first_name', 'familyName' => 'last_name', 'email' => 'email'] as $field => $column) {
            $value = trim((string) ($order->$column ?? ''));
            if ($value !== '') {
                $customer[$field] = $value;
            }
        }

        $telephone = PaymentHelper::e164((string) ($order->phone_1 ?? ''));
        if ($telephone !== null) {
            $customer['telephone'] = $telephone;
        }

        return [
            'referenceId' => (string) $orderId,
            // In the currency's own decimals: "1234" of JPY, "12.50" of EUR.
            'amount'      => ['value' => $due['value'], 'currency' => $due['currency']],
            'captureMode' => 'automatic',
            'customer'    => $customer,
            'order'       => ['id' => (string) $orderId, 'description' => 'Order #' . $orderId],
            'returnUrl'   => $returnUrl,
        ];
    }

    // =========================================================================
    // Frontend result card rendering (ported from the original plugin)
    // =========================================================================

    /**
     * @param string $paymentState  The payment's state (stateOf()), 'paid' only for an order confirmed here, '' where none
     *                              was read
     * @param string $redirectUrl   A checkout session's link, for the "Continue Payment" of a payment not paid yet
     * @param bool   $pageNotOpened Whether the payment page could not be opened for an order still waiting for its
     *                              payment (its payment not read, or no session made): the buyer is asked to try again,
     *                              never told it failed
     */
    private function renderResultCard(
        string $paymentState,
        int    $orderId,
        float  $amount,
        string $currencyCode,
        string $redirectUrl,
        bool   $isSandbox,
        bool   $pageNotOpened = false
    ): string {
        $isConfirmed = ($paymentState === 'paid');
        $isFailed    = in_array($paymentState, ['failed', 'canceled', 'expired', 'dispute_lost', 'refunded'], true);

        if ($isConfirmed) {
            $gradFrom  = '#0f172a'; $gradTo = '#1e3a5f';
            $title     = 'Payment Successful';
            $subtitle  = 'Your transaction has been completed';
            $badgeBg   = 'linear-gradient(135deg,#0f172a 0%,#1e3a5f 100%)';
            $dotColor  = '#34d399';
            $badgeText = 'Confirmed';
            $iconPath  = '<polyline points="20 6 9 17 4 12"/>';
        } elseif ($isFailed) {
            $gradFrom  = '#0f172a'; $gradTo = '#1e3a5f';
            $title     = 'Payment Failed';
            $subtitle  = 'Your transaction could not be completed';
            $badgeBg   = '#dc2626';
            $dotColor  = '#fca5a5';
            $badgeText = 'Failed';
            $iconPath  = '<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>';
        } else {
            $gradFrom  = '#0f172a'; $gradTo = '#1e3a5f';
            $title     = 'Payment Pending';
            $subtitle  = 'Your payment is awaiting confirmation';
            $badgeBg   = '#f59e0b';
            $dotColor  = '#fde68a';
            $badgeText = 'Pending';
            $iconPath  = '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>';
        }

        $amountFmt   = number_format($amount, CurrencyDecimals::of($currencyCode));
        $currEsc     = htmlspecialchars(strtoupper($currencyCode), ENT_QUOTES, 'UTF-8');
        $titleEsc    = htmlspecialchars($title,    ENT_QUOTES, 'UTF-8');
        $subtitleEsc = htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8');
        $badgeEsc    = htmlspecialchars($badgeText, ENT_QUOTES, 'UTF-8');

        $sandboxHtml = '';
        if ($isSandbox) {
            $sandboxHtml = '<span class="phrc-sandbox">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                . ' stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
                . '<path d="M12 9v4"/>'
                . '<path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214'
                . 'a1.914 1.914 0 0 0 1.636-2.87L13.637 3.59a1.914 1.914 0 0 0-3.274 0z"/>'
                . '<path d="M12 17h.01"/></svg>Sandbox</span>';
        }

        // "Continue Payment" only makes sense for a payment not paid yet, which got a checkout session.
        // Hide it for terminal states: paid, failed, canceled, expired, a lost dispute, refunded.
        $isTerminal  = $isConfirmed || $isFailed;
        $continueBtn = '';
        if (!$isTerminal && $redirectUrl !== '') {
            $rlEsc = htmlspecialchars($redirectUrl, ENT_QUOTES, 'UTF-8');
            $continueBtn = '<div class="phrc-actions"><a href="' . $rlEsc . '" class="phrc-continue">'
                . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                . ' stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">'
                . '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/></svg>Continue Payment</a></div>';
        } elseif (!$isTerminal && $pageNotOpened) {
            // Nothing is known to have failed: the buyer tries again, for the same order.
            $continueBtn = '<div class="phrc-actions"><p class="phrc-sub" style="color:#475569">'
                . htmlspecialchars(vmText::_('VMPAYMENT_PAYMENTHOOD_PAGE_NOT_OPENED'), ENT_QUOTES, 'UTF-8') . '</p></div>';
        }

        // Embed the logo as base64 so it always loads (no URL / scheme / cache issues).
        // The "dark" variant is the white logo, for the dark gradient header.
        $logoFile = JPATH_PLUGINS . '/vmpayment/paymenthood/media/images/logos/paymenthood-logo-dark.png';
        $logoImg  = is_file($logoFile)
            ? '<img class="phrc-logo" alt="PaymentHood" src="data:image/png;base64,'
                . base64_encode((string) file_get_contents($logoFile)) . '">'
            : '';

        $css = '<style>'
            . '.phrc{max-width:380px;margin:24px auto;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;border-radius:16px;border:1px solid #cbd5e1;box-shadow:0 10px 30px rgba(15,23,42,.12);overflow:hidden;text-align:center;box-sizing:border-box}'
            . '.phrc *{box-sizing:border-box}'
            . '.phrc-top{padding:24px 22px 18px;background:linear-gradient(135deg,var(--phrc-gf) 0%,var(--phrc-gt) 100%)}'
            . '.phrc-logo{height:24px;width:auto;max-width:150px;object-fit:contain;display:block;margin:0 auto 14px}'
            . '.phrc-check{width:46px;height:46px;background:rgba(255,255,255,.15);border:2px solid rgba(255,255,255,.3);border-radius:50%;display:inline-flex;align-items:center;justify-content:center;margin-bottom:10px}'
            . '.phrc-check svg{width:24px;height:24px;stroke:#fff;fill:none}'
            . '.phrc-h{font-size:17px;font-weight:700;color:#fff;margin:0}'
            . '.phrc-sub{font-size:12.5px;color:rgba(255,255,255,.72);margin:5px 0 0}'
            . '.phrc-body{padding:20px 22px}'
            . '.phrc-amt{font-size:27px;font-weight:800;color:#111827;margin:0 0 2px;letter-spacing:-.5px}'
            . '.phrc-cur{font-size:11px;color:#6b7280;text-transform:uppercase;letter-spacing:1px;font-weight:600;margin-bottom:16px}'
            . '.phrc-rows{border-top:1px solid #f1f5f9;padding-top:12px;text-align:left}'
            . '.phrc-row{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid #f4f6f9}'
            . '.phrc-row:last-child{border-bottom:none}'
            . '.phrc-lbl{font-size:12.5px;color:#94a3b8;font-weight:500}'
            . '.phrc-val{font-size:13px;color:#1e293b;font-weight:600;text-align:right}'
            . '.phrc-badge{display:inline-flex;align-items:center;gap:6px;margin-top:18px;color:#fff;font-size:12.5px;font-weight:600;padding:7px 16px;border-radius:20px}'
            . '.phrc-dot{width:7px;height:7px;border-radius:50%;animation:phrc-p 2s infinite}'
            . '@keyframes phrc-p{0%,100%{opacity:1}50%{opacity:.3}}'
            . '.phrc-actions{margin-top:22px;padding-top:18px;border-top:1px solid #f1f5f9}'
            . '.phrc-continue{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:11px 24px;border-radius:12px;background:linear-gradient(135deg,#1d4ed8 0%,#0f172a 100%);color:#fff;font-size:13.5px;font-weight:700;text-decoration:none}'
            . '.phrc-continue svg{width:16px;height:16px}'
            . '.phrc-sandbox{display:inline-flex;align-items:center;gap:4px;margin-right:6px;padding:3px 8px;border-radius:6px;background:rgba(251,191,36,.15);border:1px solid rgba(251,191,36,.4);color:#b45309;font-size:10px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}'
            . '.phrc-sandbox svg{width:11px;height:11px;flex-shrink:0}'
            . '</style>';

        return $css
            . '<div class="phrc" style="--phrc-gf:' . $gradFrom . ';--phrc-gt:' . $gradTo . '">'
            . '<div class="phrc-top">'
            . $logoImg
            . '<div class="phrc-check"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">' . $iconPath . '</svg></div>'
            . '<h3 class="phrc-h">' . $titleEsc . '</h3>'
            . '<p class="phrc-sub">' . $subtitleEsc . '</p>'
            . '</div>'
            . '<div class="phrc-body">'
            . '<p class="phrc-amt">' . $amountFmt . '</p>'
            . '<p class="phrc-cur">' . $currEsc . '</p>'
            . '<div class="phrc-rows">'
            . '<div class="phrc-row"><span class="phrc-lbl">Order ID</span><span class="phrc-val">' . $sandboxHtml . '#' . $orderId . '</span></div>'
            . '<div class="phrc-row"><span class="phrc-lbl">Date</span><span class="phrc-val">' . date('Y-m-d H:i') . '</span></div>'
            . '<div class="phrc-row"><span class="phrc-lbl">Payment Method</span><span class="phrc-val">PaymentHood</span></div>'
            . '</div>'
            . '<div class="phrc-badge" style="background:' . $badgeBg . '">'
            . '<span class="phrc-dot" style="background:' . $dotColor . '"></span>' . $badgeEsc
            . '</div>'
            . $continueBtn
            . '</div></div>';
    }

    // =========================================================================
    // Logging
    // =========================================================================

    /**
     * Write one structured event line to the plugin log (see PaymentHelper::log):
     * plg_vmpayment_paymenthood.php in Joomla's log folder.
     */
    public function log(string $message, string $level = 'info', string $stage = ''): void
    {
        PaymentHelper::log($message, $level, $stage);
    }
}
