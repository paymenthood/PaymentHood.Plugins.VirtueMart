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
| Version | 2.0.13 |
| License | GNU General Public License v3 or later |

## Features

- Hosted-page checkout — PCI-friendly redirect flow.
- Multi-provider checkout — offer every provider you connect, in one place.
- One-click connect to a Paymenthood license — no manual API keys.
- Sandbox + Live credentials stored side by side; switch with one toggle.
- Server-to-server webhook with `Bearer`-token verification.
- Authoritative order-status sync (webhook, with a return-page re-check as a fallback).
- Per-method mapping of VirtueMart order states (pending / success / failed / refunded / cancelled).
- Accepted-currency restriction per payment method.
- Automatic update server for in-place upgrades.
- Supported-providers grid and the log file's location in the plugin settings.

## Installation

1. Install the plugin zip via **System → Install → Extensions** in Joomla.
2. Enable it at **System → Plugins → "VM Payment - Paymenthood"** (group `vmpayment`).
3. In **System → Plugins → Paymenthood**, click **Connect to Paymenthood**, sign in to the Paymenthood console and choose the license this shop belongs to — sandbox and live credentials (and the webhook secrets) are stored automatically. See [Connecting the shop](#connecting-the-shop).
4. In **VirtueMart → Shop → Payment Methods**, create a payment method that uses Paymenthood and, optionally, map order states and the accepted currency.

📖 Full step-by-step guide:
<https://www.paymenthood.com/integrations/virtuemart/>

## Connecting the shop

A Paymenthood **license** is one live app and one sandbox app. A shop is connected to exactly
one license: the one you choose on the Paymenthood console.

1. In **System → Plugins → Paymenthood**, click **Connect to Paymenthood**.
2. On the Paymenthood console, sign in, check that the shop's address is yours, choose one of
   your licenses (or create your first one) and confirm.
3. The browser returns to the plugin settings, which now show **Connected to license** and the
   license's name, with the license ID, the live app ID and the sandbox app ID, and a card for
   each app that opens its gateways on the console.

Once connected, the settings also offer:

- **Connect to another license** — runs the same steps again and replaces the connection.
  Choose the same license to get fresh keys for it.
- **Disconnect** — removes the stored license, app IDs, keys and webhook secrets. The shop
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
  their new place the first time it runs. Such a connection has no license name yet, so the
  settings show the license ID in its place until the shop is connected again.

## Configuration

- **Global** (*System → Plugins → Paymenthood*) — the license connection, sandbox/live toggle, supported-providers grid, and the log-file path.
- **Per method** (*VirtueMart → Shop → Payment Methods*) — accepted currency and the VirtueMart order states mapped to success / pending / failed / refunded / cancelled.

## Webhook

Paymenthood calls the plugin server-to-server with an `Authorization: Bearer <secret>`
header. A new secret is generated and registered for each app every time the shop is
connected; the handler verifies it, re-checks the authoritative payment state with Paymenthood, and
updates the order idempotently. Where a webhook can't reach the store (for example on
localhost), the plugin falls back to a status re-check on the buyer's return page.

## Log

The plugin writes to `plg_vmpayment_paymenthood.php` in Joomla's log folder
(*System → Global Configuration → Logging → Path to Log Folder*); the plugin settings show the
full path. Joomla starts the file with a line that stops PHP, so a web server never serves its
content. No key, secret or connect code is written to it. The call stack of an error is added
only while Joomla's **Debug System** is on. The plain-text log that earlier versions wrote
(`administrator/logs/plg_payment_paymenthood.log`) is deleted the first time the plugin logs.

## Support

- **Email:** support@paymenthood.com
- **Docs:** <https://docs.paymenthood.com>

## License

GNU General Public License v3 or later. See `LICENSE.txt`.

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 30+ payment providers through a single free, open-source plugin — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code.

- 🔌 **One integration, 30+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free & open-source** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [VirtueMart integration](https://www.paymenthood.com/integrations/virtuemart/) · [Docs](https://docs.paymenthood.com) · [All integrations](https://www.paymenthood.com/integrations/) · [Create a free account](https://console.paymenthood.com/auth/signup)
