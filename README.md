# Paymenthood — VirtueMart Payment Plugin

A VirtueMart payment plugin that integrates **Paymenthood** checkout with
**VirtueMart on Joomla 4 / 5**. Shoppers can pay with any provider you connect in your
Paymenthood dashboard, and you switch providers without changing your store.

| Item | Value |
| --- | --- |
| Joomla | 4.x / 5.x |
| VirtueMart | 4.x |
| PHP | 8.0+ |
| Plugin | `plg_vmpayment_paymenthood` (group `vmpayment`) |
| Namespace | `PaymentHood\Plugin\Payment\Paymenthood` |
| Version | 2.1.1 |
| License | GNU General Public License v3 or later |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider checkout — offer every provider you connect, in one place.
- One-click connect to a Paymenthood project — no manual API keys.
- Sandbox + Live credentials stored side by side; switch with one toggle.
- Server-to-server webhook, checked by its `Bearer` token and its Standard Webhooks signature.
- Return and cancel pages that act on an order only for its buyer.
- Authoritative order-status sync (webhook, with a return-page re-check as a fallback).
- Per-method mapping of VirtueMart order states (pending / success / failed / refunded / cancelled).
- Accepted-currency restriction per payment method.
- Automatic update server for in-place upgrades.
- Supported-providers grid and the log file's location in the plugin settings.

## Installation

1. Install the plugin zip via **System → Install → Extensions** in Joomla.
2. Enable it at **System → Plugins → "VM Payment - Paymenthood"** (group `vmpayment`).
3. In **System → Plugins → Paymenthood**, click **Connect to Paymenthood**, sign in to the Paymenthood console and choose the project this shop belongs to — sandbox and live credentials (and the webhook secrets) are stored automatically. See [Connecting the shop](#connecting-the-shop).
4. In **VirtueMart → Shop → Payment Methods**, create a payment method that uses Paymenthood and, optionally, map order states and the accepted currency.

📖 Full step-by-step guide:
<https://www.paymenthood.com/integrations/virtuemart/>

## Connecting the shop

A Paymenthood **project** is one live app and one sandbox app. A shop is connected to exactly
one project: the one you choose on the Paymenthood console.

1. In **System → Plugins → Paymenthood**, click **Connect to Paymenthood**.
2. On the Paymenthood console, sign in, check that the shop's address is yours, choose one of
   your projects (or create your first one) and confirm.
3. The browser returns to the plugin settings, which now show **Connected to project** and the
   project's name, with the project ID, the live app ID and the sandbox app ID, and a card for
   each app that opens its gateways on the console.

Once connected, the settings also offer:

- **Connect to another project** — runs the same steps again and replaces the connection.
  Choose the same project to get fresh keys for it.
- **Disconnect** — removes the stored project, app IDs, keys and webhook secrets. The shop
  takes no Paymenthood payments until it is connected again.

Good to know:

- The shop's administrator must be opened over `https://` (`http://` works on `localhost` and
  `127.0.0.1` only). Behind a reverse proxy or a tunnel, turn on Joomla's **Force HTTPS** so the
  site knows its `https://` address.
- Only a logged-in administrator who may edit plugins can connect or disconnect, and a connect
  must be finished within 15 minutes of pressing the button, in the same browser session.
- Connecting does not change the **Sandbox Mode** switch.
- The API keys and webhook secrets stay on the server. They are not part of the settings form,
  so they are never printed into the page, and saving the plugin's other settings leaves them
  as they are.
- A shop that was connected with an earlier version of the plugin stays connected after the
  update. Earlier versions kept the keys among the form's settings; the plugin moves them to
  their new place the first time it runs. Such a connection has no project name yet, so the
  settings show the project ID in its place until the shop is connected again.

## Configuration

- **Global** (*System → Plugins → Paymenthood*) — the project connection, sandbox/live toggle, supported-providers grid, and the log-file path.
- **Per method** (*VirtueMart → Shop → Payment Methods*) — accepted currency and the VirtueMart order states mapped to success / pending / failed / refunded / cancelled.

## Webhook

Paymenthood calls the plugin server-to-server with an `Authorization: Bearer <secret>`
header. A new secret is generated and registered for each app every time the shop is
connected. Each webhook is also signed as the Standard Webhooks specification says
(`webhook-id`, `webhook-timestamp`, `webhook-signature`), with the app's signing secret, which
the shop receives when it connects.

The handler checks the token of the active app (sandbox or live), then the signature with that
app's signing secret, and that it was made at most 5 minutes from the shop's clock. Only then
does it read the webhook. One that fails gets HTTP 401 and changes nothing, and the log says
why. It then re-checks the authoritative payment state with Paymenthood, and updates the order
idempotently. Where a webhook can't reach the store (for example on localhost), the plugin
falls back to a status re-check on the buyer's return page.

- VirtueMart passes every payment plugin's notifications to every payment plugin. One that
  does not name a Paymenthood payment method (`pm`), such as an IPN of VirtueMart's PayPal, is
  left alone: no answer, no status code, no log line.
- A shop connected by an earlier version has no signing secret: its webhooks are checked by
  their token alone, and the log says so for each. Connect again (**Connect to another
  project**, then the same project) to fetch the secret.
- A signing secret rotated at the Paymenthood console fails every webhook until the shop is
  connected again the same way.
- Keep the server's clock right: a webhook signed more than 5 minutes off is refused.

## The buyer's pages

The return page (the result card) and the cancel page take the order from their address. The
addresses the plugin makes for the buyer also carry a proof: an HMAC of the order number and
the order's own pass (VirtueMart's `order_pass`), keyed with the site's secret (`$secret` in
Joomla's `configuration.php`). Both pages check it before anything else. Without it they show
"This payment link is not valid. Please return to the shop." with HTTP 403, and do nothing with
the order: no status synced or changed, no order shown, no cart emptied. A link made by an
earlier version has no proof and is refused; the webhook still settles its order.

The cancel page cancels only an order still in the method's pending status, never one paid,
confirmed, refunded or cancelled already. A site whose secret is empty starts no Paymenthood
payment, as none of its links could be proven.

## Log

The plugin writes to `plg_vmpayment_paymenthood.php` in Joomla's log folder
(*System → Global Configuration → Logging → Path to Log Folder*); the plugin settings show the
full path. Joomla starts the file with a line that stops PHP, so a web server never serves its
content. No key, secret or connect code is written to it. The call stack of an error is added
only while Joomla's **Debug System** is on. The plain-text log that earlier versions wrote
(`administrator/logs/plg_payment_paymenthood.log`) is deleted the first time the plugin logs.

## Development

The plugin's own checks run with plain PHP, with no Joomla:

```
php tests/webhook-order-check.php
php tests/asset-version-check.php
php tests/manifest-check.php
php tests/admin-theme-check.php
```

Every stylesheet, script and image the plugin serves gets its address from `AssetVersion::url()`, which adds the file's version (`?v=`, its time, which an install or an update writes anew), so a shop's caches and its visitors' browsers take the new files with the update. `tests/asset-version-check.php` fails when an address is written by hand.

The admin cards (the connection, the providers and the order's PaymentHood card) are dark exactly where the Joomla admin is: under `[data-bs-theme="dark"]`, which Joomla 5.1 and later put on `<html>`, and under `[data-ph-dark]`, which `AdminTheme`'s script puts there on Joomla 5.0, whose dark admin follows the system and says nothing on the page. Joomla 4 has no dark admin. `tests/admin-theme-check.php` fails when a card follows the system's dark mode itself, misses Joomla 5.0, or loads the styles without the script.

## Releasing

A release raises `<version>` in `paymenthood.xml` and the table above, tags the commit `v<version>` and attaches the plugin's zip, `paymenthood-virtuemart.zip`, to its GitHub release; the zip is the tagged files without `tests/`:

```
git archive --format=zip -o paymenthood-virtuemart.zip v<version> -- . ':(exclude).git*' ':(exclude)tests'
```

Joomla learns of the release from the update server the manifest names, <https://www.paymenthood.com/updates/joomla/plg_vmpayment_paymenthood.xml>. The website builds it from `_data/integrations/virtuemart.yml`: the release raises `software.version` there and puts the zip's SHA-256 in `joomla_update.sha256`, which Joomla checks before it installs the update. `php tests/manifest-check.php` fails when the manifest names another update server, or when the README's table and the manifest differ.

## Support

- **Email:** support@paymenthood.com
- **Installation guide:** <https://www.paymenthood.com/integrations/virtuemart/installation/>
- **Developers:** <https://www.paymenthood.com/developer/>

## License

GNU General Public License v3 or later. See `LICENSE.txt`.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [VirtueMart integration](https://www.paymenthood.com/integrations/virtuemart/) · [Developers](https://www.paymenthood.com/developer/) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://www.paymenthood.com/pricing/)
