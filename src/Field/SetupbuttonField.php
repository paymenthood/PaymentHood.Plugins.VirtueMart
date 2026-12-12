<?php
/**
 * PaymentHood Admin Setup Field
 * Renders: connect card (not connected), the connected project with its gateway status cards, or, for a connection made
 * before 2.2.0, the notice to connect again.
 * Runs the admin's connect actions: Connect, the return from PaymentHood's console, Disconnect.
 *
 * @license GNU General Public License version 3 or later; see LICENSE.txt
 */

namespace PaymentHood\Plugin\Payment\Paymenthood\Field;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\AdminTheme;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\AssetVersion;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentHelper;
use PaymentHood\Plugin\Payment\Paymenthood\Helper\PaymentTable;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ApiClient;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectionStore;
use PaymentHood\Plugin\Payment\Paymenthood\Service\ConnectService;

class SetupbuttonField extends FormField
{
    protected $type = 'Setupbutton';

    /** POST field that names the admin's action: 'connect' or 'disconnect' */
    const TASK_PARAM = 'paymenthood_task';

    public function getLabel(): string
    {
        return '';
    }

    public function getInput(): string
    {
        // An admin's action or the return from the console comes first. It always ends in a
        // redirect, so a plain rendering of this page starts nothing and changes nothing.
        $this->handleConnectRequest();

        $this->loadAssets();

        $logoLight = AssetVersion::url('media/plg_vmpayment_paymenthood/images/logos/paymenthood-logo-light.png');
        $logoDark  = AssetVersion::url('media/plg_vmpayment_paymenthood/images/logos/paymenthood-logo-dark.png');

        // Connection state MUST come from the database (the single source of truth), NOT from
        // $this->form->getValue(): the com_plugins edit form is bound from per-session user-state
        // that differs between domains (e.g. localhost vs. an HTTPS tunnel have separate
        // cookies/sessions), which made the same plugin show "connected" on one URL and
        // "disconnected" on the other. The connection is no field of this form at all: its keys
        // must not be printed into the page. Tokens of before 2.2.0 anywhere, in the connection or
        // among the params of a version up to 2.0.13, are a connection to make again.
        $stored     = ConnectionStore::read();
        $connection = $stored['connection'];

        $html = $this->renderLocalhostWarning();

        if ($connection === [] && $stored['legacy'] === []) {
            $html .= $this->renderDisconnectedCard($logoLight, $logoDark);
        } else {
            $usable = $stored['legacy'] === [] && ConnectionStore::isUsable($connection);
            $html  .= $this->renderConnectedCard($logoLight, $logoDark,
                $connection !== [] ? $connection : ConnectionStore::legacyConnection($stored['legacy']), $usable);
        }

        return $html;
    }

    // ── Connect actions ──────────────────────────────────────────────────────

    /**
     * Run the admin's connect action, if this request is one, and redirect.
     *
     * CRITICAL: payment-group plugins are NOT imported on the com_plugins admin pages (only the
     * `system` group is), so the plugin's own class never runs here. This field DOES run here, and
     * only here: Joomla shows this page to a logged-in administrator who may manage and edit
     * plugins and who opened this plugin for editing. So the admin's actions are handled from here:
     *
     *   - POST paymenthood_task=connect     start a connect, then go to PaymentHood's console
     *   - POST paymenthood_task=disconnect  remove the connection
     *   - GET  …&paymenthood_state=…        the console sent the browser back: complete the connect
     *
     * ConnectService checks the client, the user, the right and the form token again for itself.
     * Every action ends in a redirect to the plain settings address, so no code or state stays in
     * the address bar and a reload repeats nothing.
     */
    private function handleConnectRequest(): void
    {
        $app   = Factory::getApplication();
        $input = $app->getInput();

        $task       = self::requestString($input->post, self::TASK_PARAM);
        $isCallback = $input->get->get(ConnectService::STATE_PARAM, null, 'raw') !== null;

        if ($task === 'connect') {
            $result = (new ConnectService())->start();
        } elseif ($task === 'disconnect') {
            $result = (new ConnectService())->disconnect();
        } elseif ($task === '' && $isCallback) {
            $result = (new ConnectService())->complete(
                self::requestString($input->get, ConnectService::STATE_PARAM),
                self::requestString($input->get, 'projectId'),
                self::requestString($input->get, 'authorizationCode'),
                self::requestString($input->get, 'error') !== ''
            );
        } else {
            return;
        }

        foreach ($result['messages'] as $message) {
            $app->enqueueMessage($message['text'], $message['type']);
        }

        if ($result['redirect'] !== '') {
            $app->redirect($result['redirect']);
            return;
        }

        $settingsUrl = ConnectService::settingsUrl();
        $app->redirect(Route::_($settingsUrl !== '' ? $settingsUrl : 'index.php?option=com_plugins&view=plugins', false));
    }

    /**
     * A request value exactly as it was sent, or '' when it is missing or not a single value.
     */
    private static function requestString($source, string $name): string
    {
        $value = $source->get($name, '', 'raw');

        return is_string($value) ? $value : '';
    }

    /**
     * Attributes of the element that holds the action buttons: where setupbutton.js posts an action
     * to, and the name of Joomla's form token it sends along. The token is the one every admin form
     * of this session already carries; the server checks it before it does anything.
     */
    private function actionAttributes(): string
    {
        $settingsUrl = ConnectService::settingsUrl();

        if ($settingsUrl === '') {
            return '';
        }

        return ' data-ph-action-url="' . htmlspecialchars(Route::_($settingsUrl, false), ENT_QUOTES, 'UTF-8') . '"'
            . ' data-ph-token="' . htmlspecialchars(Session::getFormToken(), ENT_QUOTES, 'UTF-8') . '"';
    }

    // ── Asset loading ────────────────────────────────────────────────────────

    private function loadAssets(): void
    {
        $doc = Factory::getApplication()->getDocument();
        $doc->addStyleSheet(AssetVersion::url('media/plg_vmpayment_paymenthood/css/setupbutton.css'));
        $doc->addStyleSheet(AssetVersion::url('media/plg_vmpayment_paymenthood/css/providers.css'));
        $doc->addScript(AssetVersion::url('media/plg_vmpayment_paymenthood/js/setupbutton.js'));
        AdminTheme::register();
    }

    // ── Localhost / private-network warning ──────────────────────────────────

    private function renderLocalhostWarning(): string
    {
        $isLocalhost = PaymentHelper::isLocalhostUrl(Uri::root())
            || PaymentHelper::isLocalhostUrl('http://' . ($_SERVER['HTTP_HOST'] ?? '') . '/');

        if (!$isLocalhost) {
            return '';
        }

        $title = self::text('PLG_VMPAYMENT_PAYMENTHOOD_LOCALHOST_TITLE');
        $text  = self::text('PLG_VMPAYMENT_PAYMENTHOOD_LOCALHOST_TEXT');
        $link  = self::text('PLG_VMPAYMENT_PAYMENTHOOD_LOCALHOST_LINK');

        // Self-contained (inline style + sized SVG) so the light-yellow design and
        // small icon render correctly even if the external CSS is cached or stale.
        return <<<HTML
<style>
  #ph-localhost-warn {
    display: flex; gap: 12px;
    width: 100%; max-width: 720px; margin: 0 0 16px;
    padding: 14px 16px;
    border-radius: 14px;
    background: #fffbeb;
    border: 1.5px solid #f59e0b;
    box-sizing: border-box;
  }
  #ph-localhost-warn p      { margin: 4px 0 10px; font-size: 13px; line-height: 1.55; color: #78350f; }
  #ph-localhost-warn strong { color: #92400e; }
  #ph-localhost-warn a      { font-size: 13px; font-weight: 600; color: #b45309; text-decoration: underline; }
  #ph-localhost-warn-title  { font-size: 13px; font-weight: 700; color: #92400e; margin: 0; }
</style>
<div id="ph-localhost-warn">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;width:20px;height:20px;color:#b45309;margin-top:1px" aria-hidden="true">
        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
        <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
    </svg>
    <div>
        <p id="ph-localhost-warn-title">{$title}</p>
        <p>{$text}</p>
        <a href="https://www.paymenthood.com/docs/test-your-checkout/#local-store" target="_blank" rel="noopener noreferrer">{$link}</a>
    </div>
</div>
HTML;
    }

    // ── Disconnected card ────────────────────────────────────────────────────

    private function renderDisconnectedCard(string $logoLight, string $logoDark): string
    {
        $logoLightEsc = htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8');
        $logoDarkEsc  = htmlspecialchars($logoDark,  ENT_QUOTES, 'UTF-8');
        $actionAttrs  = $this->actionAttributes();

        // The button is no link to the console: it posts the "connect" action (setupbutton.js),
        // and only that request makes a state and sends the browser on.
        return <<<HTML
<div class="card mb-3 ph-card-disconnected ph-is-loading">
    <div class="card-header ph-card-disconnected-header d-flex align-items-center gap-3 fw-semibold p-3">
        <div class="ph-logo-wrap">
            <img src="{$logoLightEsc}" class="ph-logo ph-logo--on-light" alt="PaymentHood" loading="eager" decoding="async">
            <img src="{$logoDarkEsc}"  class="ph-logo ph-logo--on-dark"  alt="" aria-hidden="true" loading="eager" decoding="async">
        </div>
        <span class="ph-card-disconnected-title">Action required: connect your PaymentHood account</span>
    </div>
    <div class="card-body ph-card-disconnected-body p-3">
        <p class="mb-3">This plugin is not connected yet. Click the button below to sign in to your PaymentHood account and choose the project this shop belongs to.</p>
        <div class="ph-connect-actions"{$actionAttrs}>
            <button type="button" class="btn btn-primary" data-ph-task="connect">
                &#128279;&nbsp;Connect to PaymentHood
            </button>
        </div>
    </div>
</div>
HTML;
    }

    // ── Connected card (project, app ids, gateway status cards, actions) ─────

    /**
     * @param array $connection The stored connection (ConnectionStore::load()), or what the settings name of a version
     *                          up to 2.0.13's (ConnectionStore::legacyConnection()). Only the project's name and the three
     *                          ids are printed; the keys are used on the server alone, to ask each app for its state.
     * @param bool  $usable     Whether it is a connection of shops' keys and no tokens of before 2.2.0 are left
     *                          anywhere. One that is not gets the notice to connect again in place of the gateway
     *                          cards, and no call is made with its tokens.
     */
    private function renderConnectedCard(string $logoLight, string $logoDark, array $connection, bool $usable): string
    {
        $logoLightEsc = htmlspecialchars($logoLight, ENT_QUOTES, 'UTF-8');
        $logoDarkEsc  = htmlspecialchars($logoDark,  ENT_QUOTES, 'UTF-8');
        $actionAttrs  = $this->actionAttributes();

        $projectId    = $connection['project_id'];
        $projectName  = $connection['project_name'] !== '' ? $connection['project_name'] : $projectId;
        $sandboxAppId = $connection['sandbox_app_id'];
        $liveAppId    = $connection['live_app_id'];

        $projectNameEsc  = htmlspecialchars($projectName,  ENT_QUOTES, 'UTF-8');
        $projectIdEsc    = htmlspecialchars($projectId,    ENT_QUOTES, 'UTF-8');
        $liveAppIdEsc    = htmlspecialchars($liveAppId,    ENT_QUOTES, 'UTF-8');
        $sandboxAppIdEsc = htmlspecialchars($sandboxAppId, ENT_QUOTES, 'UTF-8');

        if ($usable) {
            $title   = 'Connected to project <strong>' . $projectNameEsc . '</strong>';
            $notice  = '';
            $cards   = '<div class="ph-gateway-apps">';

            // A plugin table without a column this version binds and applies payments with keeps the method off the
            // checkout until it has them: the admin is told how to add them.
            $missing = PaymentTable::missingColumns();

            if (is_array($missing) && $missing !== []) {
                $notice .= '<div class="alert alert-danger ph-table-not-ready" role="alert">'
                    . htmlspecialchars(Text::sprintf('PLG_VMPAYMENT_PAYMENTHOOD_TABLE_NOT_READY', implode(', ', $missing)), ENT_QUOTES, 'UTF-8')
                    . '</div>';
            }

            // the shop's currency: an app's setup is complete once a gateway of it takes it, as the checkout asks
            $currency = ConnectService::shopCurrency();

            foreach (['sandbox' => $sandboxAppId, 'live' => $liveAppId] as $mode => $appId) {
                $eventsSet = ($connection[$mode . '_events'] ?? '') === '1';
                $cards    .= $this->renderGatewayCard($mode, $appId,
                    $this->getGatewayState($appId, $connection[$mode . '_token'], $currency), $eventsSet, $currency);

                // A step of the connect that failed stays in view until a connect redoes it: till then the app takes no
                // payment, as it would hear of one only when the buyer comes back.
                if (!$eventsSet) {
                    $notice .= '<div class="alert alert-warning ph-events-not-set" role="alert">'
                        . sprintf(self::text('PLG_VMPAYMENT_PAYMENTHOOD_EVENTS_NOT_SET'), self::text($mode === 'sandbox'
                            ? 'PLG_VMPAYMENT_PAYMENTHOOD_SANDBOX' : 'PLG_VMPAYMENT_PAYMENTHOOD_LIVE'))
                        . '</div>';
                }
            }

            $cards  .= '</div>';
            $connect = 'Connect to another project';
        } else {
            $title   = self::text('PLG_VMPAYMENT_PAYMENTHOOD_RECONNECT_TITLE');
            $notice  = '<div class="alert alert-warning ph-reconnect" role="alert">'
                . sprintf(self::text('PLG_VMPAYMENT_PAYMENTHOOD_RECONNECT_NOTICE'), '<strong>' . $projectNameEsc . '</strong>')
                . '</div>';
            $cards   = '';
            $connect = self::text('PLG_VMPAYMENT_PAYMENTHOOD_RECONNECT_TITLE');
        }

        $disconnectConfirm = htmlspecialchars(
            'Disconnect this shop from PaymentHood? It takes no PaymentHood payments until it is connected again.',
            ENT_QUOTES,
            'UTF-8'
        );

        return <<<HTML
<div class="card mb-3 ph-card-connected">
    <div class="card-header ph-card-connected-header d-flex align-items-center gap-3 fw-semibold p-3">
        <div class="ph-logo-wrap">
            <img src="{$logoLightEsc}" class="ph-logo ph-logo--on-light" alt="PaymentHood" loading="eager" decoding="async">
            <img src="{$logoDarkEsc}"  class="ph-logo ph-logo--on-dark"  alt="" aria-hidden="true" loading="eager" decoding="async">
        </div>
        <span class="ph-card-connected-title">{$title}</span>
    </div>
    <div class="card-body p-3">
        {$notice}
        <dl class="ph-connection-details">
            <dt>Project ID</dt>
            <dd>{$projectIdEsc}</dd>
            <dt>Live app ID</dt>
            <dd>{$liveAppIdEsc}</dd>
            <dt>Sandbox app ID</dt>
            <dd>{$sandboxAppIdEsc}</dd>
        </dl>
        {$cards}
        <div class="ph-connect-actions"{$actionAttrs}>
            <button type="button" class="btn btn-outline-primary" data-ph-task="connect">{$connect}</button>
            <button type="button" class="btn btn-outline-danger" data-ph-task="disconnect" data-ph-confirm="{$disconnectConfirm}">Disconnect</button>
        </div>
    </div>
</div>
HTML;
    }

    // ── Gateway state check via API ──────────────────────────────────────────

    /**
     * An app's state, for its card, as its key's own calls find it (GET /v1/apps/{appId}, then its gateways):
     *   'inactive'      its project is unpaid or closed (isActive false, or a refusal coded appInactive)
     *   'refused'       the key was refused (401): the shop connects again
     *   'unknown'       PaymentHood did not answer, or answered otherwise (an answer that does not say whether the app is
     *                   active among them): no state is shown as ready on it
     *   'ready'         active, with a gateway (GET /v1/apps/{appId}/gateways) that takes the shop's currency, where it is
     *                   known, and that PaymentHood's checkout page offers (a way to pay through it there), as the
     *                   checkout asks
     *   'not_offered'   active, with such gateways, none of which the checkout page offers: the checkout does not offer
     *                   PaymentHood
     *   'incomplete'    active, with no gateway (an empty list; the app's isSetupCompleted waits for a first captured
     *                   payment too, so it is no sign of a gateway)
     *   'disconnected'  no shop's key, as no token of before 2.2.0 is ever sent anywhere
     */
    private function getGatewayState(string $appId, string $key, string $currency = ''): string
    {
        if ($appId === '' || !ApiClient::isKey($key)) {
            return 'disconnected';
        }

        try {
            $api   = new ApiClient($appId, $key, [PaymentHelper::class, 'log']);
            $reply = $api->getApp();

            if (ApiClient::isAppInactive($reply)) {
                return 'inactive';
            }

            if ($reply['status'] === 401) {
                return 'refused';
            }

            // An answer that does not say whether the app is active (an empty object, say) tells nothing: never ready.
            if ($reply['status'] !== 200 || !is_array($reply['json']) || !is_bool($reply['json']['isActive'] ?? null)) {
                return 'unknown';
            }

            if ($reply['json']['isActive'] === false) {
                return 'inactive';
            }

            // The shop's currency known, the setup is complete once a gateway of the app takes it, as the checkout asks; else
            // once the app has a gateway at all. Either one the checkout page offers, with a way to pay through it there. An
            // app that takes no payments is refused there too (appInactive), its project unpaid or closed meanwhile.
            $listed   = $api->listGateways($currency);
            $gateways = ApiClient::gatewaysOf($listed);

            if (ApiClient::isAppInactive($listed)) {
                return 'inactive';
            }

            if ($gateways === null) {
                return 'unknown';
            }

            foreach ($gateways as $gateway) {
                foreach (is_array($gateway['waysToPay'] ?? null) ? $gateway['waysToPay'] : [] as $way) {
                    if (is_string($way) && $way !== '') {
                        return 'ready';
                    }
                }
            }

            return $gateways !== [] ? 'not_offered' : 'incomplete';
        } catch (\Throwable $e) {
            // The settings show whatever happens here, and nothing as ready.
            return 'unknown';
        }
    }

    // ── Individual gateway card ──────────────────────────────────────────────

    /**
     * @param bool $eventsSet Whether the connect subscribed the app's shop to its events: a card of one it did not says
     *                        so, beside the app's state
     */
    private function renderGatewayCard(string $mode, string $appId, string $state, bool $eventsSet, string $currency = ''): string
    {
        $isSandbox = ($mode === 'sandbox');

        // Icon SVG
        $icon = $isSandbox
            ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2v6.5L4.5 18a2 2 0 0 0 1.7 3h11.6a2 2 0 0 0 1.7-3L14 8.5V2"/><path d="M9 2h6"/><path d="M7 14h10"/></svg>'
            : '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"/></svg>';

        $title    = $isSandbox ? 'Sandbox' : 'Live';
        $subtitle = $isSandbox
            ? 'Test environment for trial transactions'
            : 'Production environment for real payments';

        // where no gateway takes the shop's currency, or none that does is offered at checkout, the card names it
        $statusLabel = in_array($state, ['incomplete', 'not_offered'], true) && $currency !== ''
            ? htmlspecialchars(Text::sprintf($state === 'incomplete' ? 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_NO_CURRENCY'
                : 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_NOT_OFFERED_IN', $currency), ENT_QUOTES, 'UTF-8')
            : self::text(match ($state) {
            'ready'       => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_READY',
            'incomplete'  => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_INCOMPLETE',
            'not_offered' => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_NOT_OFFERED',
            'inactive'    => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_INACTIVE',
            'refused'     => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_REFUSED',
            'unknown'     => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAY_UNKNOWN',
            default       => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAYS_NOT_CONNECTED',
        });

        $eventsLabel = $eventsSet || $state === 'disconnected'
            ? ''
            : '<div class="ph-gateway-card__status ph-gateway-card__events"><span class="ph-gateway-card__dot"></span><span>'
                . self::text('PLG_VMPAYMENT_PAYMENTHOOD_EVENTS_STEP_FAILED') . '</span></div>';

        $btnText = self::text(match ($state) {
            'ready', 'unknown' => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAYS_MANAGE',
            'inactive'         => 'PLG_VMPAYMENT_PAYMENTHOOD_OPEN_BILLING',
            default            => 'PLG_VMPAYMENT_PAYMENTHOOD_GATEWAYS_SETUP',
        });

        $btnClass = match ($state) {
            'ready'                     => 'btn btn-sm btn-primary ph-gateway-card__action',
            'incomplete', 'not_offered' => 'btn btn-sm btn-warning ph-gateway-card__action',
            default                     => 'btn btn-sm btn-outline-secondary ph-gateway-card__action',
        };

        if ($state !== 'disconnected' && $state !== 'refused' && $appId !== '') {
            $page   = $state === 'inactive' ? 'billing' : 'gateways';
            $btnUrl = htmlspecialchars(ApiClient::CONSOLE_URL . '/apps/' . rawurlencode($appId) . '/' . $page, ENT_QUOTES, 'UTF-8');
            $action = '<a class="' . $btnClass . '" href="' . $btnUrl . '" target="_blank" rel="noopener noreferrer">' . $btnText . '</a>';
        } else {
            // No link of its own: connecting is the card's own action below, a POST with the form token.
            $action = '';
        }

        return <<<HTML
<div class="ph-gateway-card ph-gateway-card--{$mode} ph-gateway-card--{$state} ph-is-loading">
    <div class="ph-gateway-card__accent"></div>
    <div class="ph-gateway-card__body">
        <div class="ph-gateway-card__head">
            <span class="ph-gateway-card__icon">{$icon}</span>
            <div class="ph-gateway-card__title-wrap">
                <div class="ph-gateway-card__title">{$title}</div>
                <div class="ph-gateway-card__subtitle">{$subtitle}</div>
            </div>
        </div>
        <div class="ph-gateway-card__status">
            <span class="ph-gateway-card__dot"></span>
            <span>{$statusLabel}</span>
        </div>
        {$eventsLabel}
        {$action}
    </div>
</div>
HTML;
    }

    /** A language string, HTML-safe. */
    private static function text(string $key): string
    {
        return htmlspecialchars(Text::_($key), ENT_QUOTES, 'UTF-8');
    }
}
